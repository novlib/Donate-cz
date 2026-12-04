<?php
/**
 * Secrets never reach logs, stored rows, queues or responses (spec 23.4, 23.11).
 *
 * Threat model rows (spec 23.1): secret leakage through logs, error
 * messages, the database and exports. The gateway is made to echo its own
 * credentials back, as some APIs do in error messages; every place the
 * plugin writes to is then scanned for them.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Security;

use DonateCZ\Core\OptionQueue;
use DonateCZ\Core\Settings;
use DonateCZ\Emails\MailQueue;
use DonateCZ\Payments\WebhookQueue;
use DonateCZ\Rest\WebhookController;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryLock;
use DonateCZ\Tests\Support\WpTestCase;

final class SecretLeakTest extends WpTestCase {

	/**
	 * Everything the plugin stored or returned, as one string.
	 *
	 * @param DonationFlow $f      Flow.
	 * @param mixed        $extra  Responses.
	 */
	private static function dump( DonationFlow $f, mixed $extra ): string {
		return (string) json_encode(
			array(
				$f->log->rows,
				$f->options->values,
				$f->store->donations,
				$f->store->donors,
				$f->store->events,
				$extra,
			),
			JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES
		);
	}

	private function assert_no_secrets( string $dump ): void {
		foreach ( array( DonationFlow::STRIPE_KEY, DonationFlow::STRIPE_WEBHOOK, 'abcdefghijklmnop', 'testsigningsecret', base64_encode( DonationFlow::STRIPE_KEY . ':' ) ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $dump, 'A secret leaked.' );
		}
	}

	public function test_gateway_errors_that_echo_the_key_are_redacted(): void {
		$f = new DonationFlow();
		$f->with_stripe();
		$f->http->reply(
			array(
				'error' => array(
					'type'    => 'invalid_request_error',
					'message' => 'Invalid API Key provided: ' . DonationFlow::STRIPE_KEY . ' (webhook ' . DonationFlow::STRIPE_WEBHOOK . ')',
				),
			),
			401
		);
		$failed = $f->service->create( $f->input(), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertNotSame( 200, $failed->status );

		$f->http->fail();
		$timeout = $f->service->create( $f->input( array( 'email' => 'petr@example.org' ) ), str_repeat( 'b', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertNotSame( 200, $timeout->status );

		$this->assertNotEmpty( $f->log->rows, 'The failures are logged.' );
		$this->assert_no_secrets( self::dump( $f, array( $failed->body, $timeout->body ) ) );
		$this->assertSame( 'Basic ' . base64_encode( DonationFlow::STRIPE_KEY . ':' ), $f->http->requests[0]['headers']['Authorization'] ?? '', 'The key goes only to the gateway.' );
	}

	public function test_forged_webhooks_and_queues_keep_no_secrets(): void {
		$f = new DonationFlow();
		$f->with_stripe();
		$d          = $f->stripe_donation();
		$queue      = new WebhookQueue( new OptionQueue( $f->options, WebhookQueue::OPTION, static fn( string $name ): MemoryLock => new MemoryLock( $name ), WebhookQueue::MAX ) );
		$controller = new WebhookController( $f->gateways, $f->processor, $f->logger, $f->limiter, static fn(): string => 'ip', static fn(): int => DonationFlow::NOW );

		// Attacker sends the real signing secret as the signature header and in the body.
		$request = DonationFlow::stripe_request( DonationFlow::stripe_event( 'checkout.session.completed', $d->public_id ), 'whsec_attacker' );
		$request->set_header( 'Stripe-Signature', 't=1,v1=' . DonationFlow::STRIPE_WEBHOOK );
		$request->set_body(
			(string) json_encode(
				array(
					'secret'  => DonationFlow::STRIPE_WEBHOOK,
					'api_key' => DonationFlow::STRIPE_KEY,
				)
			)
		);
		$response = $controller->handle( $request );
		$this->assertSame( 400, $response->get_status() );

		// A verified event in the safe mode queue keeps only the normalized event.
		$valid  = DonationFlow::stripe_request( DonationFlow::stripe_event( 'checkout.session.completed', $d->public_id ) );
		$stripe = $f->gateways->get( 'stripe' );
		$this->assertNotNull( $stripe );
		$events = $stripe->handle_webhook( $valid );
		$this->assertNotEmpty( $events );
		$this->assertTrue( $queue->push( $events[0], DonationFlow::NOW ) );

		$mail = new MailQueue( new OptionQueue( $f->options, MailQueue::OPTION, static fn( string $name ): MemoryLock => new MemoryLock( $name ), MailQueue::MAX ) );
		$this->assertTrue( $mail->push( 'jana@example.org', 'Hi', '<p>Hello</p>', 'Hello', 'receipt', array(), DonationFlow::NOW ) );

		$this->assert_no_secrets( self::dump( $f, array( $response->get_data(), $response->get_headers() ) ) );
	}

	public function test_stored_secrets_are_encrypted_and_masked(): void {
		$f = new DonationFlow();
		$f->with_stripe();
		$dump = self::dump( $f, array() );
		$this->assert_no_secrets( $dump );
		$names = \DonateCZ\Payments\Gateways\StripeGateway::secret_names( \DonateCZ\Domain\Mode::Test );
		$this->assertSame( DonationFlow::STRIPE_KEY, $f->settings->get_secret( $names['key'] ), 'Still readable by the plugin.' );
		$this->assertStringEndsWith( 'mnop', $f->settings->masked_secret( $names['key'] ) );
		$this->assertStringNotContainsString( 'abcdefghijkl', $f->settings->masked_secret( $names['key'] ) );
		$this->assertStringNotContainsString( 'abcdefghijkl', Settings::mask( DonationFlow::STRIPE_KEY ) );
	}
}
