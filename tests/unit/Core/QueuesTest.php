<?php
/**
 * Safe mode webhook queue and e-mail retries (spec 22.1, 15; OPEN-QUESTIONS
 * 27, 46, 48).
 *
 * Threat model rows (spec 23.1): forged webhook (never queued), webhooks
 * during a database outage or migration (never lost), DoS (bounded queues),
 * secrets and personal data kept only as long as needed.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Core;

use DonateCZ\Core\OptionQueue;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Emails\EmailSettings;
use DonateCZ\Emails\Mailer;
use DonateCZ\Emails\MailQueue;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\WebhookQueue;
use DonateCZ\Rest\WebhookController;
use DonateCZ\Tests\Support\ArrayOptionStore;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryLock;
use DonateCZ\Tests\Support\WpTestCase;

final class QueuesTest extends WpTestCase {

	private ArrayOptionStore $options;

	protected function setUp(): void {
		parent::setUp();
		$this->options     = new ArrayOptionStore();
		MemoryLock::$held  = array();
		MemoryLock::$taken = array();
	}

	private function queue( string $option = 'dcz_test_queue', int $max = 3 ): OptionQueue {
		return new OptionQueue( $this->options, $option, static fn( string $name ): MemoryLock => new MemoryLock( $name ), $max );
	}

	public function test_option_queue_is_bounded_deduplicated_and_not_autoloaded(): void {
		$queue = $this->queue();
		$this->assertTrue( $queue->push( array( 'id' => 'a' ) ) );
		$this->assertTrue( $queue->push( array( 'id' => 'a' ) ), 'Same id: accepted, stored once.' );
		$this->assertTrue( $queue->push( array( 'id' => 'b' ) ) );
		$this->assertTrue( $queue->push( array( 'id' => 'c' ) ) );
		$this->assertFalse( $queue->push( array( 'id' => 'd' ) ), 'Full.' );
		$this->assertSame( 3, $queue->count() );
		$this->assertFalse( $this->options->autoload['dcz_test_queue'] );
	}

	public function test_option_queue_refuses_when_locked(): void {
		MemoryLock::$held['dcz_test_queue'] = true;
		$this->assertFalse( $this->queue()->push( array( 'id' => 'a' ) ) );
	}

	public function test_items_pushed_while_processing_are_kept(): void {
		$queue = $this->queue( 'dcz_test_queue', 10 );
		$queue->push( array( 'id' => 'a' ) );
		$queue->push(
			array(
				'id' => 'b',
				'n'  => 1,
			)
		);
		$handled = $queue->process(
			function ( array $item ) use ( $queue ): ?array {
				if ( 'a' === $item['id'] ) {
					$queue->push( array( 'id' => 'new' ) );
					return null;
				}
				return array( 'n' => 2 );
			},
			10
		);
		$this->assertSame( 2, $handled );
		$this->assertSame(
			array(
				array(
					'id' => 'b',
					'n'  => 2,
				),
				array( 'id' => 'new' ),
			),
			$queue->items()
		);
		$queue->process( static fn(): ?array => null, 10 );
		$this->assertArrayNotHasKey( 'dcz_test_queue', $this->options->values, 'Empty queue deletes the option.' );
	}

	public function test_events_survive_the_round_trip(): void {
		$event = new NormalizedEvent( 'stripe', 'evt_1', NormalizedEvent::PAYMENT_PAID, 'pub', 'pi_1', null, 50000, 'CZK', Mode::Live, null, 'hash', '', null, true, '' );
		$this->assertEquals( $event, WebhookQueue::from_array( WebhookQueue::to_array( $event ) ) );
		$this->assertNull( WebhookQueue::from_array( array( 'gateway' => 'stripe' ) ) );
		$this->assertNull(
			WebhookQueue::from_array(
				array(
					'gateway'  => 'stripe',
					'event_id' => 'x',
					'type'     => 'evil',
				)
			)
		);
	}

	public function test_safe_mode_queues_verified_webhooks_and_processes_them_later(): void {
		$f = new DonationFlow();
		$f->with_stripe();
		$d     = $f->stripe_donation();
		$queue = new WebhookQueue( new OptionQueue( $f->options, WebhookQueue::OPTION, static fn( string $name ): MemoryLock => new MemoryLock( $name ), WebhookQueue::MAX ) );
		$safe  = new WebhookController( $f->gateways, $f->processor, $f->logger, $f->limiter, static fn(): string => str_repeat( 'b', 64 ), static fn(): int => DonationFlow::NOW, $queue );

		// Forged notification: refused, nothing queued.
		$forged = $safe->handle( DonationFlow::stripe_request( DonationFlow::stripe_event( 'checkout.session.completed', $d->public_id ), 'whsec_attacker' ) );
		$this->assertSame( 400, $forged->get_status() );
		$this->assertSame( 0, $queue->count() );

		// Genuine notification: accepted and queued, the donation is not touched yet.
		$ok = $safe->handle( DonationFlow::stripe_request( DonationFlow::stripe_event( 'checkout.session.completed', $d->public_id ) ) );
		$this->assertSame( 200, $ok->get_status() );
		$this->assertSame( 1, $queue->count() );
		$this->assertSame( DonationStatus::Pending, $f->store->only()->status );
		$this->assertSame( array(), $f->store->events );

		// Redelivery while in safe mode is stored once.
		$safe->handle( DonationFlow::stripe_request( DonationFlow::stripe_event( 'checkout.session.completed', $d->public_id ) ) );
		$this->assertSame( 1, $queue->count() );

		// Long after the signature would have expired, the event is processed.
		$result = $queue->drain( static fn( NormalizedEvent $event ): string => $f->processor->process( $event ), DonationFlow::NOW + 3 * DAY_IN_SECONDS );
		$this->assertSame(
			array(
				'processed' => 1,
				'failed'    => 0,
			),
			$result
		);
		$this->assertSame( DonationStatus::Paid, $f->store->only()->status );
		$this->assertSame( 0, $queue->count() );
	}

	public function test_full_or_busy_queue_asks_the_gateway_to_retry(): void {
		$f = new DonationFlow();
		$f->with_stripe();
		$d                                        = $f->stripe_donation();
		$queue                                    = new WebhookQueue( new OptionQueue( $f->options, WebhookQueue::OPTION, static fn( string $name ): MemoryLock => new MemoryLock( $name ), WebhookQueue::MAX ) );
		$safe                                     = new WebhookController( $f->gateways, $f->processor, $f->logger, $f->limiter, static fn(): string => str_repeat( 'b', 64 ), static fn(): int => DonationFlow::NOW, $queue );
		MemoryLock::$held[ WebhookQueue::OPTION ] = true;
		$this->assertSame( 503, $safe->handle( DonationFlow::stripe_request( DonationFlow::stripe_event( 'checkout.session.completed', $d->public_id ) ) )->get_status() );
	}

	public function test_failed_events_stay_with_backoff(): void {
		$queue = new WebhookQueue( $this->queue( WebhookQueue::OPTION, 10 ) );
		$queue->push( new NormalizedEvent( 'stripe', 'evt_1', NormalizedEvent::PAYMENT_PAID ), 100 );
		$calls = 0;
		$fail  = static function () use ( &$calls ): void {
			++$calls;
			throw new \RuntimeException( 'Database is down.' );
		};
		$this->assertSame( 1, $queue->drain( $fail, 1000 )['failed'] );
		$this->assertSame( 0, $queue->drain( $fail, 1010 )['failed'], 'Not due yet.' );
		$this->assertSame( 1, $calls );
		$this->assertSame( 1, $queue->drain( $fail, 1000 + 3600 )['failed'] );
		$this->assertSame( 1, $queue->count(), 'Never dropped.' );
	}

	/**
	 * Mailer whose transport works or fails on demand.
	 *
	 * @param bool         $works Transport succeeds.
	 * @param MailQueue    $queue Retry queue.
	 * @param list<string> $sent  Sent messages (to|subject).
	 */
	private function mailer( bool &$works, MailQueue $queue, array &$sent ): Mailer {
		return new Mailer(
			new EmailSettings( $this->options ),
			( new DonationFlow() )->logger,
			static function ( string $to, string $subject ) use ( &$works, &$sent ): bool {
				if ( $works ) {
					$sent[] = $to . '|' . $subject;
				}
				return $works;
			},
			'Site',
			$queue,
			static fn(): int => 1000
		);
	}

	public function test_failed_e_mails_are_retried_with_backoff_and_then_dropped(): void {
		$queue  = new MailQueue( $this->queue( MailQueue::OPTION, MailQueue::MAX ) );
		$works  = false;
		$sent   = array();
		$mailer = $this->mailer( $works, $queue, $sent );
		$pdf    = "%PDF-1.4\nreceipt";

		$this->assertFalse( $mailer->send( 'jana@example.org', 'Thanks', '<p>Hi</p>', 'Hi', 'donor_thank_you', array( 'receipt.pdf' => $pdf ) ) );
		$this->assertSame( 1, $queue->count() );
		$this->assertSame(
			array(
				'sent'    => 0,
				'failed'  => 0,
				'dropped' => 0,
			),
			$queue->retry_with( $mailer, 1000 + 299 ),
			'Not due before 5 minutes.'
		);

		// Retries fail; they do not add new entries.
		$now = 1300;
		foreach ( array_slice( MailQueue::DELAYS, 1 ) as $delay ) {
			$this->assertSame( 1, $queue->retry_with( $mailer, $now )['failed'] );
			$this->assertSame( 1, $queue->count() );
			$now += $delay;
		}
		$this->assertSame( 1, $queue->retry_with( $mailer, $now )['dropped'] );
		$this->assertSame( 0, $queue->count() );
		$this->assertArrayNotHasKey( MailQueue::OPTION, $this->options->values, 'Personal data are not kept.' );
	}

	public function test_a_retry_sends_the_same_message_with_attachments(): void {
		$queue    = new MailQueue( $this->queue( MailQueue::OPTION, MailQueue::MAX ) );
		$works    = false;
		$sent     = array();
		$received = array();
		$mailer   = $this->mailer( $works, $queue, $sent );
		$mailer->send( 'jana@example.org', 'Thanks', '<p>Hi</p>', 'Hi', 'donor_thank_you', array( 'receipt.pdf' => "%PDF-1.4\nx" ) );

		$result = $queue->retry(
			static function ( string $to, string $subject, string $html, string $text, string $template, array $attachments ) use ( &$received ): bool {
				$received = array( $to, $subject, $html, $text, $template, $attachments );
				return true;
			},
			2000
		);
		$this->assertSame( 1, $result['sent'] );
		$this->assertSame( array( 'jana@example.org', 'Thanks', '<p>Hi</p>', 'Hi', 'donor_thank_you', array( 'receipt.pdf' => "%PDF-1.4\nx" ) ), $received );
		$this->assertSame( 0, $queue->count() );
	}

	public function test_mail_queue_limits_attachments_and_skips_test_sends(): void {
		$queue = new MailQueue( $this->queue( MailQueue::OPTION, MailQueue::MAX ) );
		$this->assertFalse( $queue->push( 'a@example.org', 's', 'h', 't', 'x', array( 'big.pdf' => str_repeat( 'a', MailQueue::MAX_ATTACHMENTS + 1 ) ), 1 ) );
		$works  = false;
		$sent   = array();
		$mailer = $this->mailer( $works, $queue, $sent );
		$mailer->send( 'a@example.org', 's', 'h', 't', 'x', array(), false );
		$this->assertSame( 0, $queue->count(), 'retry = false (test e-mail or a retry itself).' );
	}
}
