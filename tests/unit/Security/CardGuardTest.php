<?php
/**
 * Card testing protection (spec 23.2).
 *
 * Threat model rows (spec 23.1): card testing (failed payment patterns,
 * Turnstile, emergency switch, automatic pause, alerts), CSRF and privilege
 * checks on the protection screen, secrets never in the audit log.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Security;

use DonateCZ\Admin\CardProtectionPage;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Donations\DonationService;
use DonateCZ\Http\HttpResponse;
use DonateCZ\Payments\PaymentContext;
use DonateCZ\Security\CardGuard;
use DonateCZ\Security\Turnstile;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\FakeHttpClient;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;

final class CardGuardTest extends WpTestCase {

	private DonationFlow $flow;
	private CardGuard $guard;
	private int $now = DonationFlow::NOW;

	/** @var list<array{0: string, 1: string}> */
	private array $alerts = array();

	private FakeHttpClient $captcha_http;
	private string $site_key = '';
	private string $secret   = '';

	protected function setUp(): void {
		parent::setUp();
		$this->flow         = new DonationFlow();
		$this->alerts       = array();
		$this->guard        = new CardGuard(
			$this->flow->limiter,
			$this->flow->options,
			$this->flow->settings,
			function ( string $kind, string $reason ): void {
				$this->alerts[] = array( $kind, $reason );
			},
			fn(): int => $this->now
		);
		$this->captcha_http = new FakeHttpClient();
	}

	private function service(): DonationService {
		$flow = $this->flow;
		return new DonationService(
			$flow->settings,
			$flow->campaigns,
			$flow->routing,
			$flow->gateways,
			$flow->store,
			$flow->tokens,
			$flow->limiter,
			$flow->logger,
			static fn( Donation $d, array $data ): PaymentContext => new PaymentContext( 'https://example.org/r', 'https://example.org/c', 'https://example.org/w', 'Donation', (string) $data['email'] ),
			$this->guard,
			fn(): Turnstile => new Turnstile( $this->captcha_http, $this->site_key, $this->secret )
		);
	}

	private function failed( string $ip = 'ip-a', Mode $mode = Mode::Live, string $method = 'card' ): void {
		$d                 = new Donation( Money::of( 10000 ) );
		$d->status         = DonationStatus::Failed;
		$d->mode           = $mode;
		$d->gateway_method = $method;
		$d->ip_hash        = $ip;
		$this->guard->donation_changed( $d );
	}

	private function with_turnstile(): void {
		$this->site_key = '1x00000000000000000000AA';
		$this->secret   = str_repeat( 'x', 35 );
	}

	public function test_failed_live_card_payments_make_an_ip_suspicious(): void {
		$this->failed();
		$this->failed();
		$this->assertFalse( $this->guard->suspicious( 'ip-a' ) );
		$this->failed();
		$this->assertTrue( $this->guard->suspicious( 'ip-a' ) );
		$this->assertFalse( $this->guard->suspicious( 'ip-b' ) );
	}

	public function test_test_mode_other_methods_and_other_statuses_do_not_count(): void {
		for ( $i = 0; $i < 30; $i++ ) {
			$this->failed( 'ip-a', Mode::Test );
			$this->failed( 'ip-a', Mode::Live, 'transfer' );
		}
		$d                 = new Donation( Money::of( 10000 ) );
		$d->status         = DonationStatus::Paid;
		$d->mode           = Mode::Live;
		$d->gateway_method = 'card';
		$d->ip_hash        = 'ip-a';
		$this->guard->donation_changed( $d );
		$this->assertFalse( $this->guard->suspicious( 'ip-a' ) );
		$this->assertFalse( $this->guard->paused() );
	}

	public function test_many_failures_on_the_site_make_everyone_suspicious_and_alert_once(): void {
		for ( $i = 0; $i < 12; $i++ ) {
			$this->failed( 'ip-' . $i );
		}
		$this->assertTrue( $this->guard->suspicious( 'ip-new' ) );
		$this->assertCount( 1, $this->alerts );
		$this->assertSame( 'suspicious', $this->alerts[0][0] );
	}

	public function test_counters_expire_after_the_window(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->failed();
		}
		$this->now += CardGuard::WINDOW;
		$this->assertFalse( $this->guard->suspicious( 'ip-a' ) );
	}

	public function test_automatic_pause_hides_card_payments_and_alerts(): void {
		$this->flow->settings->update( array( 'card_auto_pause' => 5 ) );
		for ( $i = 0; $i < 6; $i++ ) {
			$this->failed( 'ip-' . $i );
		}
		$this->assertTrue( $this->guard->paused() );
		$this->assertSame( 'auto', $this->guard->pause_state()['reason'] ?? '' );
		$this->assertSame( array( 'paused' ), array_column( $this->alerts, 0 ) );

		$ids = array_column( $this->flow->routing->available( $this->flow->gateways ), 'id' );
		$this->assertNotContains( 'card', $ids );

		$this->guard->resume();
		$this->assertContains( 'card', array_column( $this->flow->routing->available( $this->flow->gateways ), 'id' ) );
	}

	public function test_automatic_pause_can_be_switched_off(): void {
		$this->flow->settings->update( array( 'card_auto_pause' => 0 ) );
		for ( $i = 0; $i < 50; $i++ ) {
			$this->failed( 'ip-' . $i );
		}
		$this->assertFalse( $this->guard->paused() );
	}

	public function test_paused_card_payments_are_refused_by_the_api(): void {
		$this->guard->pause( 'manual', 1 );
		$outcome = $this->service()->create( $this->flow->input(), 'ip-a', 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 422, $outcome->status );
		$this->assertSame( array(), $this->flow->store->donations );
	}

	public function test_many_e_mail_addresses_from_one_ip_are_suspicious(): void {
		for ( $i = 0; $i < 4; $i++ ) {
			$this->guard->record_attempt( 'ip-a', 'person' . $i . '@example.org' );
			$this->guard->record_attempt( 'ip-a', 'person' . $i . '@example.org' );
		}
		$this->assertFalse( $this->guard->suspicious( 'ip-a' ) );
		$this->guard->record_attempt( 'ip-a', 'person9@example.org' );
		$this->assertTrue( $this->guard->suspicious( 'ip-a' ) );
	}

	public function test_suspicious_activity_without_turnstile_refuses_new_payments(): void {
		for ( $i = 0; $i < 3; $i++ ) {
			$this->failed();
		}
		$outcome = $this->service()->create( $this->flow->input(), 'ip-a', 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 429, $outcome->status );
		$this->assertSame( 'suspended', $outcome->body['code'] );
		$this->assertSame( array(), $this->captcha_http->requests );

		// Another visitor is not affected.
		$ok = $this->service()->create( $this->flow->input(), 'ip-b', 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $ok->status );
	}

	public function test_suspicious_activity_asks_for_turnstile_and_accepts_a_valid_token(): void {
		$this->with_turnstile();
		for ( $i = 0; $i < 3; $i++ ) {
			$this->failed();
		}
		$outcome = $this->service()->create( $this->flow->input(), 'ip-a', 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 403, $outcome->status );
		$this->assertSame( 'captcha_required', $outcome->body['code'] );
		$this->assertSame( '1x00000000000000000000AA', $outcome->body['captcha']['sitekey'] );
		$this->assertSame( Turnstile::SCRIPT_URL, $outcome->body['captcha']['script'] );
		$this->assertCount( 0, $this->captcha_http->requests, 'No token, no request to Cloudflare.' );

		$this->captcha_http->reply(
			array(
				'success'     => false,
				'error-codes' => array( 'invalid-input-response' ),
			)
		);
		$bad = $this->service()->create( $this->flow->input( array( 'captcha' => 'forged.token' ) ), 'ip-a', 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 'captcha_required', $bad->body['code'] );

		$this->captcha_http->reply( array( 'success' => true ) );
		$good = $this->service()->create( $this->flow->input( array( 'captcha' => 'XXXX.DUMMY.TOKEN.XXXX' ) ), 'ip-a', 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $good->status );

		$last = $this->captcha_http->form( 1 );
		$this->assertSame( Turnstile::VERIFY_URL, $this->captcha_http->requests[1]['url'] );
		$this->assertSame( 'XXXX.DUMMY.TOKEN.XXXX', $last['response'] );
		$this->assertSame( $this->secret, $last['secret'] );
		$this->assertArrayNotHasKey( 'remoteip', $last );
	}

	public function test_turnstile_rejects_bad_tokens_without_a_request_and_fails_closed(): void {
		$turnstile = new Turnstile( $this->captcha_http, 'site', 'secret' );
		foreach ( array( null, '', 123, array( 'x' ), str_repeat( 'a', Turnstile::MAX_TOKEN + 1 ), "a\nb", 'a b' ) as $token ) {
			$this->assertFalse( $turnstile->verify( $token ) );
		}
		$this->assertSame( array(), $this->captcha_http->requests );

		$this->captcha_http->fail();
		$this->assertFalse( $turnstile->verify( 'token' ), 'Network error fails closed.' );
		$this->captcha_http->queue[] = new HttpResponse( 500, '{"success":true}' );
		$this->assertFalse( $turnstile->verify( 'token' ) );
		$this->captcha_http->queue[] = new HttpResponse( 200, 'not json' );
		$this->assertFalse( $turnstile->verify( 'token' ) );
		$this->captcha_http->reply( array( 'success' => 'true' ) );
		$this->assertFalse( $turnstile->verify( 'token' ), 'Only boolean true counts.' );

		$this->assertFalse( ( new Turnstile( $this->captcha_http, '', 'secret' ) )->verify( 'token' ) );
	}

	public function test_blocked_e_mail_domains(): void {
		$this->assertSame( array( 'mailinator.com', 'trash.example' ), CardGuard::domains( "Mailinator.com\n@trash.example, bad_domain, nodot\nmailinator.com" ) );
		$this->flow->settings->update( array( 'blocked_email_domains' => "mailinator.com\ntrash.example" ) );
		$this->assertTrue( $this->guard->blocked_email( 'x@mailinator.com' ) );
		$this->assertTrue( $this->guard->blocked_email( 'x@sub.trash.example' ) );
		$this->assertFalse( $this->guard->blocked_email( 'x@notmailinator.com' ) );
		$this->assertFalse( $this->guard->blocked_email( 'x@example.org' ) );

		$outcome = $this->service()->create( $this->flow->input( array( 'email' => 'tester@MAILINATOR.com' ) ), 'ip-a', 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 422, $outcome->status );
		$this->assertArrayHasKey( 'email', (array) $outcome->body['fields'] );
	}

	public function test_protection_screen_requires_nonce_and_capability(): void {
		$audit = new MemoryTableWriter();
		$page  = new CardProtectionPage( $this->guard, $this->flow->settings, new AuditLog( $audit, static fn(): int => 1, static fn(): string => '' ) );

		$_POST                  = array( 'do' => 'pause' );
		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		try {
			$page->handle();
			$this->fail( 'Missing nonce must stop the action.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}

		$_POST                  = array( 'do' => 'pause' );
		$_REQUEST['_wpnonce']   = 'valid-nonce:' . CardProtectionPage::ACTION . '|pause';
		\DczWpState::$user_caps = array( Capabilities::MANAGE_DONATIONS => true );
		try {
			$page->handle();
			$this->fail( 'Without MANAGE_SETTINGS the action must stop.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
		$this->assertFalse( $this->guard->paused() );

		// A nonce for another action does not work.
		$_POST                  = array( 'do' => 'resume' );
		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		try {
			$page->handle();
			$this->fail( 'Nonce bound to the action.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}

		$_POST = array( 'do' => 'pause' );
		try {
			$page->handle();
		} catch ( \DczRedirectException $e ) {
			$this->assertStringContainsString( 'dcz_notice=paused', $e->getMessage() );
		}
		$this->assertTrue( $this->guard->paused() );
		$this->assertSame( 'card_payments.paused', $audit->rows['audit_log'][0]['action'] );
	}

	public function test_thresholds_have_the_approved_defaults_and_follow_the_settings(): void {
		foreach ( CardGuard::THRESHOLDS as $name => $default ) {
			$this->assertSame( $default, $this->guard->threshold( $name ), $name );
			$this->assertSame( $default, $this->flow->settings->get( $name ), 'Settings default matches ' . $name );
		}
		$this->assertSame( array( 3, 10, 5 ), array_values( CardGuard::THRESHOLDS ), 'Defaults approved in OPEN-QUESTIONS 140.' );

		$this->flow->settings->update(
			array(
				'card_ip_failures'   => '1',
				'card_site_failures' => '50',
				'card_ip_emails'     => '2',
			)
		);
		$this->failed();
		$this->assertTrue( $this->guard->suspicious( 'ip-a' ), 'One failure is enough with the threshold 1.' );
		$this->assertFalse( $this->guard->suspicious( 'ip-b' ) );

		$this->guard->record_attempt( 'ip-c', 'a@example.org' );
		$this->assertFalse( $this->guard->suspicious( 'ip-c' ) );
		$this->guard->record_attempt( 'ip-c', 'b@example.org' );
		$this->assertTrue( $this->guard->suspicious( 'ip-c' ) );

		for ( $i = 0; $i < 20; $i++ ) {
			$this->failed( 'ip-site-' . $i );
		}
		$this->assertFalse( $this->guard->suspicious( 'ip-new' ), '21 failures stay under the site threshold 50.' );
		$this->assertCount( 0, array_filter( $this->alerts, static fn( array $a ): bool => 'suspicious' === $a[0] ) );
	}

	public function test_protection_screen_saves_thresholds_within_limits(): void {
		$page = new CardProtectionPage( $this->guard, $this->flow->settings, new AuditLog( new MemoryTableWriter(), static fn(): int => 1, static fn(): string => '' ) );
		$page->apply(
			'settings',
			array(
				'card_auto_pause'    => '20',
				'card_ip_failures'   => '0',
				'card_site_failures' => '999999999',
				'card_ip_emails'     => '<script>',
			)
		);
		$this->assertSame( 1, $this->flow->settings->get( 'card_ip_failures' ), 'Never below 1.' );
		$this->assertSame( 100000, $this->flow->settings->get( 'card_site_failures' ) );
		$this->assertSame( 5, $this->flow->settings->get( 'card_ip_emails' ), 'Invalid input keeps the value.' );

		\DczWpState::$user_caps = array(
			'manage_options'      => true,
			'dcz_manage_settings' => true,
		);
		ob_start();
		try {
			$page->render();
		} finally {
			$html = (string) ob_get_clean();
		}
		$this->assertStringContainsString( 'name="card_ip_failures" value="1"', $html );
		$this->assertStringContainsString( 'name="card_site_failures" value="100000"', $html );
		$this->assertStringContainsString( 'name="card_ip_emails" value="5"', $html );
		$this->assertStringContainsString( 'id="dcz-encryption-key"', $html, 'Note on DCZ_ENCRYPTION_KEY for administrators.' );
	}

	public function test_settings_store_the_secret_encrypted_and_never_log_it(): void {
		$audit  = new MemoryTableWriter();
		$page   = new CardProtectionPage( $this->guard, $this->flow->settings, new AuditLog( $audit, static fn(): int => 1, static fn(): string => '' ) );
		$secret = '0x' . str_repeat( 'Ab', 16 );
		$page->apply(
			'settings',
			array(
				'card_auto_pause'       => '7',
				'blocked_email_domains' => "a.example\n<script>",
				'turnstile_site_key'    => 'site-4AAAAAAAB',
				'turnstile_secret_key'  => $secret,
			)
		);
		$this->assertSame( 7, $this->flow->settings->get( 'card_auto_pause' ) );
		$this->assertSame( 'a.example', $this->flow->settings->get( 'blocked_email_domains' ) );
		$this->assertSame( 'site-4AAAAAAAB', $this->flow->settings->get( 'turnstile_site_key' ) );
		$this->assertSame( $secret, $this->flow->settings->get_secret( CardProtectionPage::SECRET ) );
		$this->assertStringNotContainsString( $secret, (string) json_encode( $this->flow->options->values ) );
		$this->assertStringNotContainsString( $secret, (string) json_encode( $audit->rows ) );

		// An empty field keeps the secret, an invalid site key is dropped.
		$page->apply(
			'settings',
			array(
				'turnstile_site_key'   => '"><img>',
				'turnstile_secret_key' => '',
			)
		);
		$this->assertSame( $secret, $this->flow->settings->get_secret( CardProtectionPage::SECRET ) );
		$this->assertSame( '', $this->flow->settings->get( 'turnstile_site_key' ) );

		$page->apply( 'settings', array( 'turnstile_secret_delete' => '1' ) );
		$this->assertSame( '', $this->flow->settings->get_secret( CardProtectionPage::SECRET ) );
	}

	public function test_paused_notice_only_for_settings_managers(): void {
		$page = new CardProtectionPage( $this->guard, $this->flow->settings, new AuditLog( new MemoryTableWriter(), static fn(): int => 1, static fn(): string => '' ) );
		$this->guard->pause( 'auto' );
		ob_start();
		$page->paused_notice();
		$this->assertSame( '', (string) ob_get_clean() );
		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		ob_start();
		$page->paused_notice();
		$this->assertStringContainsString( 'possible card testing', (string) ob_get_clean() );
	}
}
