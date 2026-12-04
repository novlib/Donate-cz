<?php
/**
 * Negative and fuzz tests of the public endpoints (spec 23.11).
 *
 * Threat model rows (spec 23.1): amount manipulation, XSS and injection
 * through form fields, DoS by malformed or oversized input, forged
 * webhooks, guessed status and pay-link IDs. Every hostile value must end
 * in a clean 4xx (or an accepted donation with server-side values), never
 * an exception, a 5xx or the input echoed back.
 *
 * The values are fixed (no random seed), so a failure is reproducible.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Security;

use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Core\ClientIp;
use DonateCZ\Domain\Mode;
use DonateCZ\Payments\PayLink;
use DonateCZ\Rest\PayLinkController;
use DonateCZ\Rest\RestApi;
use DonateCZ\Rest\WebhookController;
use DonateCZ\Security\RedirectGuard;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\WpTestCase;

final class PublicEndpointFuzzTest extends WpTestCase {

	private const MARKER = 'dczFUZZ';

	/** @var array<string, mixed> */
	private array $server_backup = array();

	protected function setUp(): void {
		parent::setUp();
		$this->server_backup    = $_SERVER;
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
	}

	protected function tearDown(): void {
		$_SERVER = $this->server_backup;
		parent::tearDown();
	}

	/**
	 * Hostile values; strings carry a marker to detect echoes.
	 *
	 * @return array<string, mixed>
	 */
	private static function hostile(): array {
		$m = self::MARKER;
		return array(
			'null'         => null,
			'true'         => true,
			'false'        => false,
			'zero'         => 0,
			'negative'     => -50000,
			'float'        => 500.5,
			'huge int'     => PHP_INT_MAX,
			'exp string'   => '1e9',
			'hex string'   => '0' . 'x1F4',
			'empty'        => '',
			'spaces'       => "   \t\n",
			'array'        => array( $m ),
			'object'       => array( 'a' => array( 'b' => array( 'c' => $m ) ) ),
			'script'       => '<script>' . $m . '</script>',
			'attribute'    => '"><img src=x onerror=' . $m . '>',
			'sql'          => "' OR 1=1; DROP TABLE wp_users; -- " . $m,
			'header'       => "x\r\nBcc: victim@example.net\r\nX-" . $m . ': 1',
			'null byte'    => "a\0" . $m,
			'path'         => '../../../../wp-config.php' . $m,
			'formula'      => '=HYPERLINK("http://evil.example/' . $m . '")',
			'unicode'      => "\u{202E}\u{0000}\u{FEFF}" . $m . "\u{1F4A9}",
			'invalid utf8' => "\xC3\x28\xA0\xA1" . $m,
			'long'         => str_repeat( 'A', 70000 ) . $m,
			'url'          => 'javascript:alert(1)//' . $m,
		);
	}

	private function api( DonationFlow $f ): RestApi {
		return new RestApi( $f->settings, $f->service, $f->store, $f->campaigns, new ProgressService( $f->store, Mode::Test ), $f->gateways, $f->processor, $f->tokens, $f->limiter, new ClientIp( str_repeat( 'i', 64 ) ), static fn(): int => DonationFlow::NOW, static fn(): RedirectGuard => new RedirectGuard( array( 'example.org' ) ) );
	}

	/**
	 * Sends a body to the create endpoint.
	 *
	 * @param RestApi $api  API.
	 * @param string  $body Raw body.
	 * @param string  $type Content type.
	 */
	private static function create( RestApi $api, string $body, string $type = 'application/json' ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/donations' );
		$request->set_header( 'Content-Type', $type );
		$request->set_body( $body );
		return $api->create_donation( $request );
	}

	private function assert_clean( \WP_REST_Response $response, string $label ): void {
		$this->assertLessThan( 500, $response->get_status(), $label );
		$out = (string) json_encode( array( $response->get_data(), $response->get_headers() ), JSON_INVALID_UTF8_SUBSTITUTE );
		$this->assertStringNotContainsString( self::MARKER, $out, "$label: input is echoed." );
	}

	public function test_hostile_values_in_every_form_field(): void {
		$fields = array_merge( array_keys( ( new DonationFlow() )->input() ), array( 'company', 'ico', 'street', 'city', 'zip', 'message', 'anonymous', 'receipt', 'birth_date', 'fee', 'cover_fee', 'redirect', 'source_page', 'currency', 'mode', 'status', 'gateway', 'id', 'donor_id' ) );
		$cases  = 0;
		foreach ( $fields as $field ) {
			foreach ( self::hostile() as $name => $value ) {
				$f        = new DonationFlow();
				$case     = "$field = $name";
				$response = self::create( $this->api( $f ), (string) json_encode( $f->input( array( $field => $value ) ), JSON_INVALID_UTF8_SUBSTITUTE ) );
				$this->assert_clean( $response, $case );
				++$cases;
				foreach ( $f->store->donations as $row ) {
					// Whatever was sent, a stored donation has server-side values only.
					$this->assertSame( 50000, (int) $row['amount'], $case );
					$this->assertSame( 'pending', $row['status'], $case );
					$this->assertSame( 'CZK', $row['currency'], $case );
					$this->assertSame( 'test', $row['mode'], $case );
					$this->assertStringNotContainsString( '<script', (string) json_encode( $row ), $case );
				}
			}
		}
		$this->assertGreaterThan( 600, $cases );
	}

	public function test_malformed_bodies(): void {
		$deep   = str_repeat( '[', 600 ) . str_repeat( ']', 600 );
		$bodies = array(
			'empty'        => '',
			'null'         => 'null',
			'number'       => '42',
			'string'       => '"' . self::MARKER . '"',
			'list'         => '[1,2,3]',
			'deep'         => $deep,
			'truncated'    => '{"amount": 500',
			'duplicate'    => '{"amount": 1, "amount": 50000}',
			'bom'          => "\u{FEFF}{}",
			'invalid utf8' => "{\"first_name\": \"\xC3\x28" . self::MARKER . '"}',
			'big'          => '{"x":"' . str_repeat( 'A', 200000 ) . '"}',
			'form'         => 'amount=1&first_name=' . self::MARKER,
		);
		foreach ( $bodies as $name => $body ) {
			$f = new DonationFlow();
			$this->assert_clean( self::create( $this->api( $f ), $body ), $name );
			$this->assert_clean( self::create( $this->api( $f ), $body, 'text/plain' ), "$name as text/plain" );
			$this->assertCount( 0, $f->store->donations, $name );
		}
	}

	public function test_hostile_ids_on_status_return_and_progress(): void {
		$f   = new DonationFlow();
		$api = $this->api( $f );
		foreach ( self::hostile() as $name => $value ) {
			$status = new \WP_REST_Request( 'GET', '/donate-cz/v1/donations/x/status' );
			$status->set_param( 'id', $value );
			$this->assert_clean( $api->donation_status( $status ), "status $name" );

			$progress = new \WP_REST_Request( 'GET', '/donate-cz/v1/campaigns/x/progress' );
			$progress->set_param( 'id', $value );
			$this->assert_clean( $api->campaign_progress( $progress ), "progress $name" );

			$return = new \WP_REST_Request( 'GET', '/donate-cz/v1/return/mock' );
			$return->set_param( 'gateway', is_string( $value ) ? $value : 'mock' );
			$return->set_param( 'donation', $value );
			$response = $api->payment_return( $return );
			$this->assertSame( 302, $response->get_status(), "return $name" );
			$this->assertSame( 'https://example.org/', $response->get_headers()['Location'], "return $name goes home" );
		}
	}

	public function test_hostile_webhooks_change_nothing(): void {
		$f = new DonationFlow();
		$f->with_stripe();
		$d          = $f->stripe_donation();
		$before     = $f->store->donations;
		$controller = new WebhookController( $f->gateways, $f->processor, $f->logger, $f->limiter, static fn(): string => 'ip', static fn(): int => DonationFlow::NOW );
		foreach ( array( 'stripe', 'mock', 'unknown', '' ) as $gateway ) {
			foreach ( self::hostile() as $name => $value ) {
				$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/webhook/' . $gateway );
				$request->set_param( 'gateway', $gateway );
				$request->set_header( 'Content-Type', 'application/json' );
				$request->set_header( 'Stripe-Signature', is_string( $value ) ? $value : 't=1,v1=00' );
				$request->set_body(
					(string) json_encode(
						array(
							'id'   => $value,
							'type' => 'checkout.session.completed',
							'data' => array(
								'object' => array(
									'client_reference_id' => $d->public_id,
									'amount_total'        => $value,
								),
							),
						),
						JSON_INVALID_UTF8_SUBSTITUTE
					)
				);
				$response = $controller->handle( $request );
				$this->assert_clean( $response, "$gateway $name" );
				$this->assertGreaterThanOrEqual( 400, $response->get_status(), "$gateway $name" );
			}
		}
		$this->assertSame( $before, $f->store->donations, 'No hostile webhook changes a donation.' );
	}

	public function test_hostile_pay_links_are_refused(): void {
		$f          = new DonationFlow();
		$controller = new PayLinkController( new PayLink( str_repeat( 'k', 32 ), 'https://example.org/pay', static fn(): int => DonationFlow::NOW ), $f->store, $f->service, $f->limiter, static fn(): string => 'ip', static fn(): int => DonationFlow::NOW, 'https://example.org/' );
		foreach ( self::hostile() as $name => $value ) {
			$request = new \WP_REST_Request( 'GET', '/donate-cz/v1/pay' );
			$request->set_param( 'donation', $value );
			$request->set_param( 'dcz_exp', $value );
			$request->set_param( 'dcz_sig', $value );
			$response = $controller->handle( $request );
			$this->assert_clean( $response, $name );
			$this->assertSame( 302, $response->get_status(), $name );
			$this->assertStringStartsWith( 'https://example.org/', $response->get_headers()['Location'], $name );
		}
		$this->assertCount( 0, $f->http->requests, 'No gateway is called for a forged link.' );
	}
}
