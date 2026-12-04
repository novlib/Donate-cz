<?php
/**
 * E-mails of monthly donations and the portal link (spec 8.4, 14.3).
 *
 * Threat model rows (spec 23.1): abuse of the portal to send e-mails to
 * arbitrary addresses (only known donors), forced templates.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Emails;

use DonateCZ\Domain\Donation;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Emails\EmailSettings;
use DonateCZ\Emails\Mailer;
use DonateCZ\Emails\Notifications;
use DonateCZ\Emails\SmartTags;
use DonateCZ\Payments\SubscriptionService;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\WpTestCase;

final class SubscriptionEmailsTest extends WpTestCase {

	private DonationFlow $f;
	private EmailSettings $emails;
	private Notifications $notifications;

	/** @var list<array{to: string, subject: string, html: string, text: string}> */
	private array $sent = array();

	protected function setUp(): void {
		parent::setUp();
		$this->f      = new DonationFlow();
		$this->emails = new EmailSettings( $this->f->options );
		$transport    = function ( string $to, string $subject, string $html, array $headers, string $text ): bool {
			$this->sent[] = array(
				'to'      => $to,
				'subject' => $subject,
				'html'    => $html,
				'text'    => $text,
			);
			return true;
		};
		$this->f->settings->update(
			array(
				'organization_name' => 'Spolek Střecha',
				'contact_email'     => 'office@example.org',
			)
		);
		$this->notifications = new Notifications(
			$this->emails,
			new Mailer( $this->emails, $this->f->logger, $transport, 'Example' ),
			$this->f->store,
			$this->f->campaigns,
			$this->f->settings,
			static fn( string $utc ): string => substr( $utc, 0, 10 ),
			static fn( int $id ): string => 'https://example.org/wp-admin/?d=' . $id,
			'Example',
			static fn( Subscription $s ): string => 'https://example.org/portal/?dcz_manage=' . $s->public_id . '&dcz_sig=abc',
			static fn( Donation $d ): string => 'https://example.org/wp-json/donate-cz/v1/pay/' . $d->public_id . '?dcz_sig=xyz'
		);
		$this->notifications->register();
	}

	private function clear_sent(): void {
		$this->sent = array();
	}

	/**
	 * @param array<string, mixed> $data Notification fields.
	 */
	private function deliver( array $data ): void {
		$body    = (string) json_encode( $data + array( 'mode' => 'test' ) );
		$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/webhook/mock' );
		$request->set_body( $body );
		$request->set_header( 'X-DCZ-Mock-Signature', $this->f->mock->sign( $body ) );
		foreach ( $this->f->mock->handle_webhook( $request ) as $event ) {
			$this->f->processor->process( $event );
		}
	}

	private function active(): Subscription {
		$this->f->service->create( $this->f->input( array( 'frequency' => 'monthly' ) ), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$initial = $this->f->store->only();
		$this->deliver(
			array(
				'event_id'   => 'evt_1',
				'status'     => 'paid',
				'donation'   => $initial->public_id,
				'payment_id' => $initial->gateway_payment_id,
				'amount'     => $initial->charged_amount()->amount,
				'currency'   => 'CZK',
			)
		);
		return $this->f->store->only_subscription();
	}

	/**
	 * @return list<string>
	 */
	private function subjects(): array {
		return array_map( static fn( array $m ): string => $m['to'] . ': ' . $m['subject'], $this->sent );
	}

	public function test_first_payment_sends_the_monthly_welcome_instead_of_a_receipt(): void {
		$sub = $this->active();
		$this->assertSame(
			array(
				'jana@example.org: Thank you for supporting Spolek Střecha every month',
				'office@example.org: New monthly donation: ' . $sub->amount->format() . ' for Campaign 7',
			),
			$this->subjects()
		);
		$this->assertStringContainsString( 'https://example.org/portal/?dcz_manage=' . $sub->public_id, $this->sent[0]['text'] );
		$this->assertStringContainsString( '<a style="color:#0b5cad;" href="https://example.org/portal/?dcz_manage=' . $sub->public_id . '&amp;dcz_sig=abc">', $this->sent[0]['html'] );
		$this->assertStringContainsString( substr( (string) $sub->next_payment_at, 0, 10 ), $this->sent[0]['text'] );
	}

	public function test_renewal_failure_and_cancellation_messages(): void {
		$sub = $this->active();
		$this->clear_sent();
		$this->deliver(
			array(
				'event_id'        => 'evt_2',
				'status'          => 'renewed',
				'subscription_id' => $sub->gateway_subscription_id,
				'payment_id'      => 'mock_pay_2',
				'amount'          => $sub->amount->amount,
				'currency'        => 'CZK',
			)
		);
		$this->assertSame( array( 'jana@example.org: Thank you for your monthly donation to Spolek Střecha' ), $this->subjects() );

		$this->clear_sent();
		$this->deliver(
			array(
				'event_id'        => 'evt_3',
				'status'          => 'renewal_failed',
				'subscription_id' => $sub->gateway_subscription_id,
			)
		);
		$this->assertSame(
			array(
				'jana@example.org: Your monthly donation could not be paid',
				'office@example.org: Monthly payment failed: Jana Nováková',
			),
			$this->subjects()
		);
		$this->assertStringContainsString( 'dcz_manage=', $this->sent[0]['text'], 'The donor gets a link to pay another way.' );

		// Every further failure: the donor again (with a link), the administrator not.
		$this->clear_sent();
		$this->deliver(
			array(
				'event_id'        => 'evt_3b',
				'status'          => 'renewal_failed',
				'subscription_id' => $sub->gateway_subscription_id,
			)
		);
		$this->assertSame( array( 'jana@example.org: Your monthly donation could not be paid' ), $this->subjects() );
		$this->assertStringContainsString( 'dcz_manage=', $this->sent[0]['text'] );

		$this->clear_sent();
		$this->deliver(
			array(
				'event_id'        => 'evt_4',
				'status'          => 'subscription_cancelled',
				'subscription_id' => $sub->gateway_subscription_id,
			)
		);
		$this->assertSame(
			array(
				'jana@example.org: Your monthly donation has been cancelled',
				'office@example.org: Monthly donation cancelled: Jana Nováková',
			),
			$this->subjects()
		);
		$this->assertStringContainsString( 'dcz_manage=' . $sub->public_id, $this->sent[0]['text'], 'A link to renew it.' );
		$this->assertSame( SubscriptionStatus::Cancelled, $this->f->store->only_subscription()->status );
	}

	public function test_replaced_monthly_donation_is_not_announced_as_cancelled(): void {
		$sub = $this->active();
		$this->clear_sent();
		$this->f->processor->subscriptions()->cancelled( $sub, SubscriptionService::REASON_REPLACED, '2027-01-01 00:00:00' );
		$this->assertSame( array(), $this->sent );
	}

	public function test_abandoned_monthly_donation_sends_nothing(): void {
		$this->f->service->create( $this->f->input( array( 'frequency' => 'monthly' ) ), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$sub = $this->f->store->only_subscription();
		$this->f->processor->subscriptions()->cancelled( $sub, 'donor', '2027-01-01 00:00:00' );
		$this->assertSame( array(), $this->sent );
	}

	public function test_portal_link_goes_only_to_a_known_donor_and_cannot_be_disabled(): void {
		$this->active();
		$this->clear_sent();
		$this->emails->save(
			array(
				'templates' => array(
					EmailSettings::DONOR_PORTAL_LINK => array( 'enabled' => '0' ),
				),
			)
		);
		$this->assertTrue( $this->notifications->send_portal_link( 1, 'https://example.org/portal/?dcz_login=' . str_repeat( 'a', 64 ) ) );
		$this->assertSame( 'jana@example.org', $this->sent[0]['to'] );
		$this->assertStringContainsString( 'dcz_login=' . str_repeat( 'a', 64 ), $this->sent[0]['text'] );
		$this->assertFalse( $this->notifications->send_portal_link( 99, 'https://example.org/' ), 'Unknown donor.' );
	}

	public function test_needs_attention_always_e_mails_the_administrator(): void {
		$sub = $this->active();
		$this->clear_sent();
		$this->emails->save(
			array(
				'templates' => array(
					EmailSettings::ADMIN_SUBSCRIPTION_ATTENTION => array( 'enabled' => '0' ),
				),
			)
		);
		do_action( 'dcz_subscription_needs_attention', $sub, SubscriptionService::ATTENTION_CANCEL_FAILED );
		$this->assertSame( array( 'office@example.org: Monthly donation requires action: Jana Nováková' ), $this->subjects(), 'Cannot be switched off.' );
		$this->assertStringContainsString( 'refused to cancel it several times', $this->sent[0]['text'] );
		$this->assertStringContainsString( 'page=donate-cz-subscriptions', $this->sent[0]['text'] );

		$this->clear_sent();
		do_action( 'dcz_subscription_needs_attention', $sub, SubscriptionService::ATTENTION_DUPLICATE );
		$this->assertStringContainsString( 'consider refunding', $this->sent[0]['text'] );
		$this->assertCount( 1, $this->sent, 'The donor is not told.' );
	}

	public function test_duplicate_monthly_donation_is_not_announced_as_cancelled(): void {
		$sub = $this->active();
		$this->clear_sent();
		$this->f->processor->subscriptions()->cancelled( $sub, SubscriptionService::REASON_DUPLICATE, '2027-01-01 00:00:00' );
		$this->assertSame( array(), $this->sent );
	}

	public function test_reminder_e_mail_carries_the_pay_link_and_cannot_be_disabled(): void {
		$sub = $this->active();
		$this->clear_sent();
		$this->emails->save( array( EmailSettings::DONOR_SUBSCRIPTION_REMINDER => array( 'enabled' => false ) ) );
		$renewal                       = $this->f->processor->subscriptions()->new_renewal( $sub, '2027-02-12 10:00:00' );
		$renewal->gateway_extra['due'] = '2027-02-15 10:00:00';
		$renewal->id                   = $this->f->store->insert_donation( $renewal );
		do_action( 'dcz_subscription_reminder', $sub, $renewal );

		$this->assertCount( 1, $this->sent );
		$this->assertSame( 'jana@example.org', $this->sent[0]['to'] );
		$this->assertStringContainsString( 'is due', $this->sent[0]['subject'] );
		$this->assertStringContainsString( '2027-02-15', $this->sent[0]['text'] );
		$this->assertStringContainsString( 'https://example.org/wp-json/donate-cz/v1/pay/' . $renewal->public_id . '?dcz_sig=xyz', $this->sent[0]['text'] );
		$this->assertStringContainsString( '<a style="color:#0b5cad;" href="https://example.org/wp-json/donate-cz/v1/pay/' . $renewal->public_id . '?dcz_sig=xyz">', $this->sent[0]['html'] );
	}

	public function test_every_template_uses_only_known_tags(): void {
		foreach ( EmailSettings::definitions() as $id => $definition ) {
			preg_match_all( '/\{([a-z_]+)\}/', $definition['subject'] . $definition['body'], $m );
			foreach ( $m[1] as $tag ) {
				$this->assertContains( $tag, SmartTags::TAGS, $id );
				$this->assertContains( $tag, $definition['tags'], $id . ' lists ' . $tag );
			}
		}
	}
}
