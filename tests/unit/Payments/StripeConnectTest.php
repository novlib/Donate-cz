<?php
/**
 * Stripe set up from one key (OPEN-QUESTIONS 159).
 *
 * Threat model rows (spec 23.1): leak of secrets (the key and the signing
 * secret are stored encrypted and never returned, logged or rendered),
 * CSRF and privilege escalation (nonce and dcz_manage_settings before any
 * request to Stripe), SSRF (only fixed paths on api.stripe.com), webhook
 * forgery (the signing secret comes from Stripe itself, an endpoint without
 * a stored secret is deleted again).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Payments;

use DonateCZ\Admin\GatewaysPage;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Core\Crypto;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Mode;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\Gateways\StripeConnect;
use DonateCZ\Payments\Gateways\StripeGateway;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\FakeHttpClient;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;

final class StripeConnectTest extends WpTestCase {

	private const URL    = 'https://example.org/wp-json/donate-cz/v1/webhook/stripe';
	private const SITE   = 'site0123456789abcdef';
	private const KEY    = 'rk_' . 'test_' . 'newkey123456';
	private const SECRET = 'whsec_' . 'fromstripe12345';
	private const LIVE   = 'sk_' . 'live_' . 'livekey12345';

	private DonationFlow $f;
	private FakeHttpClient $http;

	protected function setUp(): void {
		parent::setUp();
		$this->f    = new DonationFlow();
		$this->http = new FakeHttpClient();
	}

	protected function tearDown(): void {
		$_POST    = array();
		$_REQUEST = array();
		parent::tearDown();
	}

	private function connect( ?Settings $settings = null ): StripeConnect {
		return new StripeConnect( $this->http, $settings ?? $this->f->settings, self::URL, self::SITE );
	}

	/**
	 * Scripted answers of a successful connection.
	 *
	 * @param array<string, mixed> $created Answer to the endpoint creation.
	 */
	private function script_success( array $created = array() ): void {
		$this->http->reply(
			array(
				'id'              => 'acct_1',
				'settings'        => array( 'dashboard' => array( 'display_name' => 'Spolek <b>Naděje</b>' ) ),
				'charges_enabled' => true,
			)
		);
		$this->http->reply(
			array(
				'data' => array(
					array(
						'id'       => 'we_old',
						'url'      => 'https://old.example.org/hook',
						'metadata' => array( StripeConnect::METADATA => self::SITE ),
					),
					array(
						'id'       => 'we_foreign',
						'url'      => 'https://shop.example.org/hook',
						'metadata' => array(),
					),
					array(
						'id'  => 'we_sameurl',
						'url' => self::URL,
					),
					array(
						'id'       => '../account',
						'url'      => self::URL,
						'metadata' => array(),
					),
				),
			)
		);
		$this->http->reply( array( 'deleted' => true ) );
		$this->http->reply( array( 'deleted' => true ) );
		$this->http->reply(
			$created + array(
				'id'     => 'we_new',
				'secret' => self::SECRET,
			)
		);
	}

	public function test_connect_creates_the_webhook_and_stores_both_secrets(): void {
		$this->script_success();
		$result = $this->connect()->connect( '  ' . self::KEY . ' ', Mode::Live );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( 'test', $result['mode'], 'The key decides the mode.' );
		$this->assertSame( 'Spolek Naděje', $result['account'] );
		$this->assertSame( 'we_new', $result['endpoint'] );
		$this->assertSame( self::KEY, $this->f->settings->get_secret( 'stripe_test_secret_key' ) );
		$this->assertSame( self::SECRET, $this->f->settings->get_secret( 'stripe_test_webhook_secret' ) );
		$encoded = (string) wp_json_encode( $result );
		$this->assertStringNotContainsString( self::KEY, $encoded );
		$this->assertStringNotContainsString( self::SECRET, $encoded );

		$calls = array_map( static fn( array $r ): string => $r['method'] . ' ' . $r['url'], $this->http->requests );
		$this->assertSame(
			array(
				'GET https://api.stripe.com/v1/account',
				'GET https://api.stripe.com/v1/webhook_endpoints?limit=100',
				'DELETE https://api.stripe.com/v1/webhook_endpoints/we_old',
				'DELETE https://api.stripe.com/v1/webhook_endpoints/we_sameurl',
				'POST https://api.stripe.com/v1/webhook_endpoints',
			),
			$calls,
			'Only endpoints of this site are deleted; an unexpected ID is never put into a path.'
		);
		foreach ( $this->http->requests as $request ) {
			$this->assertSame( 'Basic ' . base64_encode( self::KEY . ':' ), $request['headers']['Authorization'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP Basic.
		}
		$form = $this->http->form( 4 );
		$this->assertSame( self::URL, $form['url'] );
		$this->assertSame( StripeConnect::EVENTS, $form['enabled_events'] );
		$this->assertSame( array( StripeConnect::METADATA => self::SITE ), $form['metadata'] );
		$this->assertMatchesRegularExpression( '/^dcz-connect-[0-9a-f]{32}$/', $this->http->requests[4]['headers']['Idempotency-Key'] );
	}

	public function test_a_live_key_connects_the_live_mode(): void {
		$this->script_success();
		$result = $this->connect()->connect( self::LIVE, Mode::Test );
		$this->assertSame( 'live', $result['mode'] );
		$this->assertSame( self::LIVE, $this->f->settings->get_secret( 'stripe_live_secret_key' ) );
		$this->assertSame( self::SECRET, $this->f->settings->get_secret( 'stripe_live_webhook_secret' ) );
		$this->assertSame( '', $this->f->settings->get_secret( 'stripe_test_webhook_secret' ) );
	}

	public function test_an_empty_field_uses_the_saved_key(): void {
		$this->f->with_stripe();
		$this->script_success();
		$result = $this->connect()->connect( '', Mode::Test );
		$this->assertTrue( $result['ok'] );
		$this->assertSame( DonationFlow::STRIPE_KEY, $this->f->settings->get_secret( 'stripe_test_secret_key' ) );
		$this->assertSame( self::SECRET, $this->f->settings->get_secret( 'stripe_test_webhook_secret' ) );

		$this->assertSame( 'no_key', $this->connect()->connect( '', Mode::Live )['code'] );
	}

	public function test_invalid_keys_send_nothing(): void {
		foreach ( array( 'pk_test_abcdefghijk', 'sk_test_short', "sk_test_abcdefgh\nX", 'whsec_abcdefghijk', 'sk_test_abc/../x' ) as $key ) {
			$this->assertSame( 'invalid_key', $this->connect()->connect( $key, Mode::Test )['code'], $key );
		}
		$this->assertSame( array(), $this->http->requests );
	}

	public function test_refused_key_or_missing_permission_stores_nothing(): void {
		$this->http->reply( array( 'error' => array( 'type' => 'invalid_request_error' ) ), 401 );
		$this->assertSame( 'key_refused', $this->connect()->connect( self::KEY, Mode::Test )['code'] );

		// Restricted key: the account may not be readable, the webhooks are needed.
		$this->http->reply( array(), 403 )->reply( array(), 403 );
		$this->assertSame( 'permission', $this->connect()->connect( self::KEY, Mode::Test )['code'] );
		$this->assertCount( 3, $this->http->requests, 'No endpoint is created.' );
		$this->assertSame( '', $this->f->settings->get_secret( 'stripe_test_secret_key' ) );
		$this->assertSame( '', $this->f->settings->get_secret( 'stripe_test_webhook_secret' ) );
	}

	public function test_stripe_error_unexpected_answer_and_network_failure(): void {
		$this->http->reply( array() )->reply( array( 'data' => array() ) )->reply( array( 'error' => array( 'code' => 'url_invalid<script>' ) ), 400 );
		$this->assertSame( 'stripe_url_invalidscript', $this->connect()->connect( self::KEY, Mode::Test )['code'] );

		$this->http->reply( array() )->reply( array( 'data' => array() ) )->reply( array( 'id' => 'we_x' ) );
		$this->assertSame( 'unexpected_response', $this->connect()->connect( self::KEY, Mode::Test )['code'] );

		$this->http->fail();
		$this->assertSame( 'network', $this->connect()->connect( self::KEY, Mode::Test )['code'] );
		$this->assertSame( '', $this->f->settings->get_secret( 'stripe_test_webhook_secret' ) );
	}

	public function test_constants_are_never_overwritten(): void {
		$settings = new Settings( $this->f->options, new Crypto( 'test-key', array() ), static fn( string $name ): ?string => 'DCZ_STRIPE_TEST_WEBHOOK_SECRET' === $name ? 'whsec_' . 'fromconfig1234' : null );
		$this->assertSame( 'webhook_constant', $this->connect( $settings )->connect( self::KEY, Mode::Test )['code'] );

		$settings = new Settings( $this->f->options, new Crypto( 'test-key', array() ), static fn( string $name ): ?string => 'DCZ_STRIPE_TEST_SECRET_KEY' === $name ? self::KEY : null );
		$this->assertSame( 'key_constant', $this->connect( $settings )->connect( 'sk_' . 'test_' . 'otherkey1234', Mode::Test )['code'] );
		$this->assertSame( array(), $this->http->requests );

		$this->script_success();
		$this->assertTrue( $this->connect( $settings )->connect( '', Mode::Test )['ok'], 'The key from wp-config.php can connect.' );
		$this->assertSame( self::SECRET, $settings->get_secret( 'stripe_test_webhook_secret' ) );
	}

	public function test_disconnect_deletes_the_endpoint_and_the_stored_secrets(): void {
		$this->f->with_stripe();
		$this->http->reply(
			array(
				'data' => array(
					array(
						'id'       => 'we_mine',
						'metadata' => array( StripeConnect::METADATA => self::SITE ),
					),
					array( 'id' => 'we_foreign' ),
				),
			)
		)->reply( array( 'deleted' => true ) );
		$result = $this->connect()->disconnect( Mode::Test );
		$this->assertSame(
			array(
				'ok'   => true,
				'code' => 'disconnected',
				'mode' => 'test',
			),
			$result
		);
		$this->assertSame( 'DELETE https://api.stripe.com/v1/webhook_endpoints/we_mine', $this->http->requests[1]['method'] . ' ' . $this->http->requests[1]['url'] );
		$this->assertCount( 2, $this->http->requests );
		$this->assertSame( '', $this->f->settings->get_secret( 'stripe_test_secret_key' ) );
		$this->assertSame( '', $this->f->settings->get_secret( 'stripe_test_webhook_secret' ) );
	}

	public function test_the_events_are_the_ones_the_help_text_lists(): void {
		$stripe = $this->f->with_stripe();
		$help   = '';
		foreach ( $stripe->settings_fields() as $field ) {
			$help .= $field['description'];
		}
		foreach ( StripeConnect::EVENTS as $event ) {
			$this->assertStringContainsString( $event, $help );
		}
	}

	public function test_admin_action_needs_nonce_and_capability_and_audits_without_secrets(): void {
		$this->f->with_stripe();
		$rows  = new MemoryTableWriter();
		$page  = new GatewaysPage(
			$this->f->settings,
			fn(): GatewayRegistry => $this->f->gateways,
			new AuditLog( $rows, static fn(): int => 1, static fn(): string => '' ),
			null,
			null,
			fn(): StripeConnect => $this->connect()
		);
		$_POST = array(
			'do'         => 'connect',
			'stripe_key' => self::KEY,
		);
		try {
			$page->handle_connect();
			$this->fail( 'Missing nonce must stop the request.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
		$_REQUEST['_wpnonce'] = 'valid-nonce:' . GatewaysPage::CONNECT;
		try {
			$page->handle_connect();
			$this->fail( 'Missing capability must stop the request.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
		$this->assertSame( array(), $this->http->requests, 'Nothing is sent to Stripe before both checks.' );

		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		$this->script_success();
		try {
			$page->handle_connect();
			$this->fail( 'Expected a redirect.' );
		} catch ( \DczRedirectException $e ) {
			$this->assertStringEndsWith( 'page=' . GatewaysPage::SLUG . '#gateway-stripe', $e->getMessage() );
		}
		$this->assertSame( self::SECRET, $this->f->settings->get_secret( 'stripe_test_webhook_secret' ) );
		$this->assertSame( 'stripe.connected', $rows->rows['audit_log'][0]['action'] );
		$logged = (string) wp_json_encode( $rows->rows );
		$this->assertStringNotContainsString( self::KEY, $logged );
		$this->assertStringNotContainsString( self::SECRET, $logged );

		$html = $this->render( $page );
		$this->assertStringContainsString( 'Stripe is connected (Test mode, account Spolek Naděje).', $html );
		$this->assertStringContainsString( '<form id="dcz-stripe-connect" method="post"', $html );
		$this->assertStringContainsString( 'name="stripe_key" form="dcz-stripe-connect" value=""', $html );
		$this->assertStringContainsString( 'value="disconnect" data-dcz-confirm=', $html );
		$this->assertStringNotContainsString( self::KEY, $html );
		$this->assertStringNotContainsString( self::SECRET, $html );
		$this->assertStringNotContainsString( 'Stripe is connected', $this->render( $page ), 'The notice is shown once.' );
	}

	public function test_messages_never_echo_markup(): void {
		$text = GatewaysPage::connect_message(
			array(
				'ok'      => true,
				'code'    => 'connected',
				'mode'    => 'live',
				'account' => 'A',
				'charges' => false,
			)
		);
		$this->assertStringContainsString( 'Live mode, account A', $text );
		$this->assertStringContainsString( 'finish the account activation', $text );
		$this->assertStringContainsString( '(stripe_x)', GatewaysPage::connect_message( array( 'code' => 'stripe_x' ) ) );
	}

	/**
	 * Rendered Payments screen.
	 *
	 * @param GatewaysPage $page Page.
	 */
	private function render( GatewaysPage $page ): string {
		ob_start();
		$page->render();
		return (string) ob_get_clean();
	}
}
