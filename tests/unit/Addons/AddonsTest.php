<?php
/**
 * Gateway add-ons: catalog, verified installs, the manager screen and
 * webhooks of add-on gateways that are not active (M12, point 5).
 *
 * Threat model rows (spec 23.1): supply chain and update path (an add-on
 * package is installed only with a valid signature, only from the
 * catalog's repository), CSRF and privilege escalation (every manager
 * action needs its nonce, dcz_manage_settings and the WordPress plugin
 * capability), lost payments (notifications of an inactive add-on gateway
 * get a temporary error so the gateway retries).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Addons;

use DonateCZ\Addons\AddonCatalog;
use DonateCZ\Addons\AddonManager;
use DonateCZ\Addons\LicenseGate;
use DonateCZ\Admin\AddonsPage;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Http\HttpResponse;
use DonateCZ\Rest\WebhookController;
use DonateCZ\Tests\Support\ArrayOptionStore;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\FakeHttpClient;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;
use DonateCZ\Updates\ReleaseSource;
use DonateCZ\Updates\ReleaseVerifier;

final class AddonsTest extends WpTestCase {

	private const REPO = 'novlib/donate-cz-gopay';
	private const SLUG = 'donate-cz-gopay';

	private FakeHttpClient $http;
	private ArrayOptionStore $options;
	private MemoryTableWriter $writer;
	private string $public = '';
	private string $secret = '';
	private string $zip    = "PK\x03\x04 add-on bytes";
	/** @var list<string> */
	private array $installed = array();
	/** @var array<string, bool> */
	private array $used = array();

	protected function setUp(): void {
		parent::setUp();
		$this->http    = new FakeHttpClient();
		$this->options = new ArrayOptionStore();
		$this->writer  = new MemoryTableWriter();
		$pair          = sodium_crypto_sign_keypair();
		$this->public  = base64_encode( sodium_crypto_sign_publickey( $pair ) );
		$this->secret  = sodium_crypto_sign_secretkey( $pair );
	}

	private function source( string $repository = self::REPO, string $slug = self::SLUG ): ReleaseSource {
		return new ReleaseSource( $this->http, $this->options, static fn(): string => '', static fn(): int => 1_800_000_000, $repository, $slug );
	}

	private function manager( string $install_error = '' ): AddonManager {
		return new AddonManager(
			fn( string $repository, string $slug ): ReleaseSource => $this->source( $repository, $slug ),
			new ReleaseVerifier( array( $this->public ) ),
			function ( string $file ) use ( $install_error ): string {
				$this->installed[] = (string) file_get_contents( $file );
				if ( '' === $install_error ) {
					\DczWpState::$plugins[ AddonCatalog::get( self::SLUG )['file'] ] = array( 'Version' => '1.0.0' );
				}
				return $install_error;
			},
			fn( string $gateway ): bool => $this->used[ $gateway ] ?? false,
			( new DonationFlow() )->logger,
			new AuditLog( $this->writer, static fn(): int => 1, static fn(): string => str_repeat( 'a', 64 ) )
		);
	}

	/**
	 * Queues the release list and the three downloads of one add-on release.
	 *
	 * @param string $repository Repository the assets claim to come from.
	 * @param string $signed     Bytes the signature covers.
	 */
	private function release_replies( string $repository = self::REPO, string $signed = '' ): void {
		$api    = ReleaseSource::api_of( $repository );
		$name   = self::SLUG . '-1.0.0.zip';
		$assets = array();
		foreach ( array( $name, $name . '.sig', $name . '.sha256' ) as $i => $file ) {
			$assets[] = array(
				'name'   => $file,
				'state'  => 'uploaded',
				'url'    => $api . '/assets/' . ( 20 + $i ),
				'digest' => null,
			);
		}
		$release             = array(
			'tag_name'     => 'v1.0.0',
			'draft'        => false,
			'prerelease'   => false,
			'html_url'     => 'https://github.com/' . $repository . '/releases/tag/v1.0.0',
			'published_at' => '2026-12-13T10:00:00Z',
			'body'         => '',
			'assets'       => $assets,
		);
		$this->http->queue[] = new HttpResponse( 200, (string) json_encode( array( $release ) ) );
		$this->http->queue[] = new HttpResponse( 200, $this->zip );
		$this->http->queue[] = new HttpResponse( 200, hash( 'sha256', $this->zip ) . '  ' . $name . "\n" );
		$this->http->queue[] = new HttpResponse( 200, base64_encode( sodium_crypto_sign_detached( '' !== $signed ? $signed : $this->zip, $this->secret ) ) );
	}

	public function test_catalog_lists_the_six_czech_gateways_outside_the_core(): void {
		$gateways = array_merge( ...array_column( AddonCatalog::all(), 'gateways' ) );
		$this->assertSame( array( 'gopay', 'comgate', 'thepay', 'pays', 'gpwebpay', 'fio', 'csob' ), $gateways );
		foreach ( array( 'stripe', 'paypal', 'transfer', 'mock' ) as $core ) {
			$this->assertNull( AddonCatalog::for_gateway( $core ), $core . ' stays in the core.' );
		}
		foreach ( AddonCatalog::all() as $slug => $addon ) {
			$this->assertSame( 'novlib/' . $slug, $addon['repository'] );
			$this->assertSame( $slug . '/' . $slug . '.php', $addon['file'] );
		}
	}

	public function test_release_source_of_an_add_on_uses_its_repository_and_own_cache(): void {
		$this->release_replies();
		$release = $this->source()->latest( false, true );
		$this->assertSame( '1.0.0', $release['version'] );
		$this->assertSame( 'https://api.github.com/repos/' . self::REPO . '/releases?per_page=30', $this->http->requests[0]['url'] );
		$this->assertArrayHasKey( 'dcz_updater_cache_donate_cz_gopay', $this->options->values );
		$this->assertArrayNotHasKey( ReleaseSource::OPTION, $this->options->values, 'The core update cache is untouched.' );
	}

	public function test_assets_of_another_repository_are_refused(): void {
		$this->release_replies( 'novlib/Donate-cz' );
		$this->assertNull( $this->source()->latest( false, true ), 'A release whose assets point elsewhere is skipped.' );
	}

	public function test_malformed_repository_is_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->source( 'novlib/../evil', self::SLUG );
	}

	public function test_install_verifies_the_signature_and_enable_activates(): void {
		$this->release_replies();
		$this->assertSame( '', $this->manager()->enable( self::SLUG ) );
		$this->assertSame( array( $this->zip ), $this->installed );
		$this->assertTrue( is_plugin_active( AddonCatalog::get( self::SLUG )['file'] ) );
		$actions = array_column( $this->writer->rows['audit_log'], 'action' );
		$this->assertSame( array( 'addon.installed', 'addon.activated' ), $actions );
	}

	public function test_tampered_package_is_never_installed(): void {
		$this->release_replies( self::REPO, 'other bytes' );
		$error = $this->manager()->install( self::SLUG );
		$this->assertStringContainsString( 'could not be verified', $error );
		$this->assertSame( array(), $this->installed, 'The installer never sees an unverified package.' );
	}

	public function test_unknown_add_on_and_failed_download_are_reported(): void {
		$this->assertSame( 'Unknown add-on.', $this->manager()->install( 'evil-plugin' ) );
		$this->http->fail();
		$this->assertStringContainsString( 'could not be downloaded', $this->manager()->install( self::SLUG ) );
		$this->assertSame( array(), $this->installed );
	}

	public function test_missing_lists_used_gateways_whose_add_on_is_inactive(): void {
		$this->used = array( 'gopay' => true );
		$this->assertSame( array( self::SLUG ), array_column( $this->manager()->missing(), 'slug' ) );
		$file                          = AddonCatalog::get( self::SLUG )['file'];
		\DczWpState::$plugins[ $file ] = array( 'Version' => '1.0.0' );
		\DczWpState::$active_plugins   = array( $file );
		$this->assertSame( array(), $this->manager()->missing() );
		$this->manager()->deactivate( self::SLUG );
		$this->assertCount( 1, $this->manager()->missing(), 'Deactivating brings the warning back.' );
	}

	public function test_gateway_secrets_detection_ignores_other_secrets(): void {
		$settings = ( new DonationFlow() )->settings;
		$settings->set_secret( 'fio_token', 'bank-api-token' );
		$this->assertFalse( $settings->has_gateway_secrets( 'fio' ), 'The Fio bank API token is not the GP webpay Fio profile.' );
		$settings->set_secret( 'fio_live_merchant_number', '123' );
		$this->assertTrue( $settings->has_gateway_secrets( 'fio' ) );
		$this->assertFalse( $settings->has_gateway_secrets( 'csob' ) );
	}

	public function test_licence_gate_never_blocks_free_add_ons_and_filters_are_validated(): void {
		$this->assertSame( LicenseGate::FREE, LicenseGate::status( self::SLUG ) );
		$this->assertTrue( LicenseGate::updates_allowed( self::SLUG ) );
		add_filter( 'dcz_addon_license_status', static fn(): string => 'bogus' );
		$this->assertSame( LicenseGate::MISSING, LicenseGate::status( self::SLUG ) );
		$this->assertFalse( LicenseGate::updates_allowed( self::SLUG ) );
	}

	public function test_webhook_of_an_inactive_add_on_gateway_asks_for_a_retry(): void {
		$f        = new DonationFlow();
		$webhooks = new WebhookController( $f->gateways, $f->processor, $f->logger, $f->limiter, static fn(): string => str_repeat( 'b', 64 ), static fn(): int => DonationFlow::NOW );
		$request  = new \WP_REST_Request( 'POST', '/donate-cz/v1/webhook/comgate' );
		$request->set_param( 'gateway', 'comgate' );
		$response = $webhooks->handle( $request );
		$this->assertSame( 503, $response->get_status() );
		$this->assertSame( '3600', $response->get_headers()['Retry-After'] );

		$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/webhook/nope' );
		$request->set_param( 'gateway', 'nope' );
		$this->assertSame( 404, $webhooks->handle( $request )->get_status() );
	}

	/**
	 * Posts a manager action.
	 *
	 * @param string $what  Action.
	 * @param string $slug  Add-on.
	 * @param bool   $nonce With a valid nonce.
	 */
	private function post( string $what, string $slug, bool $nonce = true ): void {
		$_POST    = array(
			'do'    => $what,
			'addon' => $slug,
		);
		$_REQUEST = array( '_wpnonce' => ( $nonce ? \DczWpState::$valid_nonce : 'bad' ) . ':' . AddonsPage::nonce( $what, $slug ) );
		( new AddonsPage( fn(): AddonManager => $this->manager() ) )->handle();
	}

	public function test_actions_need_nonce_and_both_capabilities(): void {
		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		try {
			$this->post( 'enable', self::SLUG );
			$this->fail( 'Installing needs install_plugins.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
		\DczWpState::$user_caps = array( 'install_plugins' => true );
		try {
			$this->post( 'enable', self::SLUG );
			$this->fail( 'Installing needs dcz_manage_settings.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
		\DczWpState::$user_caps = array(
			Capabilities::MANAGE_SETTINGS => true,
			'install_plugins'             => true,
		);
		try {
			$this->post( 'enable', self::SLUG, false );
			$this->fail( 'A bad nonce stops the action.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( array(), $this->installed );
		}
		try {
			$this->post( 'enable', 'evil-plugin' );
			$this->fail( 'Only catalog add-ons.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 404, $e->status );
		}
		$this->release_replies();
		try {
			$this->post( 'enable', self::SLUG );
		} catch ( \DczRedirectException $e ) {
			$this->assertStringContainsString( 'dcz_done=enable', $e->getMessage() );
		}
		$this->assertSame( array( $this->zip ), $this->installed );
	}

	public function test_failed_action_shows_the_error_only_from_the_server(): void {
		\DczWpState::$user_caps = array(
			Capabilities::MANAGE_SETTINGS => true,
			'install_plugins'             => true,
		);
		$this->http->fail();
		try {
			$this->post( 'install', self::SLUG );
			$this->fail( 'The handler redirects.' );
		} catch ( \DczRedirectException $e ) {
			$this->assertStringContainsString( 'dcz_error=1', $e->getMessage() );
			$this->assertStringNotContainsString( 'GitHub', $e->getMessage(), 'The message is not in the URL.' );
		}
		$_GET = array( 'dcz_error' => 'Attacker text' );
		ob_start();
		( new AddonsPage( fn(): AddonManager => $this->manager() ) )->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'could not be downloaded from GitHub', $html );
		$this->assertStringNotContainsString( 'Attacker text', $html );
	}
}
