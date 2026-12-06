<?php
/**
 * Verified updater (spec 22.3, 22.4).
 *
 * Threat model rows (spec 23.1): supply chain and update path (tampered
 * ZIP, wrong or missing signature, foreign key), SSRF (fixed hosts, checked
 * redirects), secret leak (token only to api.github.com, never after a
 * redirect), DoS (rate limit respected, size limits).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Updates;

use DonateCZ\Http\HttpResponse;
use DonateCZ\Tests\Support\ArrayOptionStore;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\FakeHttpClient;
use DonateCZ\Tests\Support\WpTestCase;
use DonateCZ\Updates\GitHubUpdater;
use DonateCZ\Updates\ReleaseSource;
use DonateCZ\Updates\ReleaseVerifier;

final class UpdaterTest extends WpTestCase {

	private const BASENAME = 'donate-cz/donate-cz.php';

	private FakeHttpClient $http;
	private ArrayOptionStore $options;
	private int $now       = 1_800_000_000;
	private string $token  = '';
	private bool $beta     = false;
	private string $public = '';
	private string $secret = '';
	private string $zip    = "PK\x03\x04 release bytes";

	protected function setUp(): void {
		parent::setUp();
		$this->http    = new FakeHttpClient();
		$this->options = new ArrayOptionStore();
		$pair          = sodium_crypto_sign_keypair();
		$this->public  = base64_encode( sodium_crypto_sign_publickey( $pair ) );
		$this->secret  = sodium_crypto_sign_secretkey( $pair );
	}

	private function source(): ReleaseSource {
		return new ReleaseSource( $this->http, $this->options, fn(): string => $this->token, fn(): int => $this->now );
	}

	/**
	 * @param list<string>|null $keys Public keys.
	 */
	private function updater( ?array $keys = null ): GitHubUpdater {
		return new GitHubUpdater( self::BASENAME, '1.0.0', $this->source(), new ReleaseVerifier( $keys ?? array( $this->public ) ), ( new DonationFlow() )->logger, fn(): bool => $this->beta );
	}

	/**
	 * A release as the API lists it.
	 *
	 * @param string $version    Version.
	 * @param bool   $prerelease Pre-release.
	 * @param string $body       Notes.
	 * @param int    $id         First asset ID.
	 * @return array<string, mixed>
	 */
	private static function release( string $version, bool $prerelease = false, string $body = '', int $id = 10 ): array {
		$zip    = 'donate-cz-' . $version . '.zip';
		$assets = array();
		foreach ( array( $zip, $zip . '.sig', $zip . '.sha256', 'donate-cz.zip' ) as $i => $name ) {
			$assets[] = array(
				'name'   => $name,
				'state'  => 'uploaded',
				'url'    => ReleaseSource::API . '/assets/' . ( $id + $i ),
				'digest' => null,
			);
		}
		return array(
			'tag_name'     => 'v' . $version,
			'draft'        => false,
			'prerelease'   => $prerelease,
			'html_url'     => 'https://github.com/' . ReleaseSource::REPOSITORY . '/releases/tag/v' . $version,
			'published_at' => '2026-12-04T10:00:00Z',
			'body'         => $body,
			'assets'       => $assets,
		);
	}

	/**
	 * @param list<array<string, mixed>> $releases Releases.
	 * @param string                     $etag     ETag.
	 */
	private function list_reply( array $releases, string $etag = '"abc"' ): void {
		$this->http->queue[] = new HttpResponse( 200, (string) json_encode( $releases ), array( 'etag' => $etag ) );
	}

	private function offer(): mixed {
		return $this->updater()->filter_update( false, array( 'Version' => '1.0.0' ), self::BASENAME );
	}

	public function test_offers_the_newest_stable_release_and_skips_invalid_ones(): void {
		$draft          = self::release( '9.0.0' );
		$draft['draft'] = true;
		$no_sig         = self::release( '8.0.0' );
		unset( $no_sig['assets'][1] );
		$no_sig['assets']            = array_values( $no_sig['assets'] );
		$foreign                     = self::release( '7.0.0' );
		$foreign['assets'][0]['url'] = 'https://evil.example/assets/1';
		$this->list_reply( array( $draft, $no_sig, $foreign, self::release( '1.2.0' ), self::release( '1.1.0' ), self::release( '2.0.0-beta.1', true ) ) );

		$offer = $this->offer();
		$this->assertIsArray( $offer );
		$this->assertSame( '1.2.0', $offer['version'] );
		$this->assertSame( ReleaseSource::API . '/assets/10', $offer['package'] );
		$this->assertStringContainsString( 'Back up the database', $offer['upgrade_notice'] );

		$request = $this->http->requests[0];
		$this->assertSame( ReleaseSource::API . '?per_page=30', $request['url'] );
		$this->assertArrayNotHasKey( 'Authorization', $request['headers'], 'No token configured, none sent.' );
	}

	public function test_beta_channel_offers_pre_releases(): void {
		$this->beta = true;
		$this->list_reply( array( self::release( '1.2.0' ), self::release( '2.0.0-beta.1', true ) ) );
		$this->assertSame( '2.0.0-beta.1', $this->offer()['version'] );
	}

	public function test_no_newer_release_offers_no_package(): void {
		$this->list_reply( array( self::release( '1.0.0' ), self::release( '0.9.0' ) ) );
		$offer = $this->offer();
		$this->assertSame( '1.0.0', $offer['version'] );
		$this->assertSame( '', $offer['package'] );
		$this->assertFalse( $this->updater()->filter_update( false, array(), 'other/other.php' ), 'Other plugins untouched.' );
	}

	public function test_cache_etag_and_rate_limit(): void {
		$this->list_reply( array( self::release( '1.1.0' ) ), '"v1"' );
		$this->offer();
		$this->offer();
		$this->assertCount( 1, $this->http->requests, 'Cached for 12 hours.' );

		$this->now          += ReleaseSource::TTL;
		$this->http->queue[] = new HttpResponse( 304, '' );
		$this->assertSame( '1.1.0', $this->offer()['version'] );
		$this->assertSame( '"v1"', $this->http->requests[1]['headers']['If-None-Match'] );

		$this->now          += ReleaseSource::TTL;
		$reset               = $this->now + 1800;
		$this->http->queue[] = new HttpResponse(
			403,
			'{"message":"API rate limit exceeded"}',
			array(
				'x-ratelimit-remaining' => '0',
				'x-ratelimit-reset'     => (string) $reset,
			)
		);
		$this->assertSame( '1.1.0', $this->offer()['version'], 'Errors fall back to the cache.' );
		$this->now += 1000;
		$this->offer();
		$this->assertCount( 3, $this->http->requests, 'No request before the reset time.' );
		$this->now = $reset + 61;
		$this->http->fail();
		$this->offer();
		$this->assertCount( 4, $this->http->requests );
	}

	public function test_failures_never_break_the_admin(): void {
		$this->http->fail();
		$this->assertFalse( $this->offer() );
		$this->now          += ReleaseSource::ERROR_TTL;
		$this->http->queue[] = new HttpResponse( 200, 'not json' );
		$this->assertFalse( $this->offer() );
	}

	/**
	 * Queues the three downloads of a package.
	 *
	 * @param string $zip       ZIP bytes served.
	 * @param string $checksum  .sha256 content.
	 * @param string $signature .sig content.
	 */
	private function downloads( string $zip, string $checksum, string $signature ): void {
		foreach ( array( $zip, $checksum, $signature ) as $body ) {
			$this->http->queue[] = new HttpResponse( 302, '', array( 'location' => 'https://release-assets.githubusercontent.com/github-production-release-asset/1/x?sig=abc' ) );
			$this->http->queue[] = new HttpResponse( 200, $body );
		}
	}

	private function signature( string $bytes ): string {
		return base64_encode( sodium_crypto_sign_detached( $bytes, $this->secret ) ) . "\n";
	}

	private function checksum( string $bytes ): string {
		return hash( 'sha256', $bytes ) . "  donate-cz-1.1.0.zip\n";
	}

	public function test_a_correctly_signed_package_is_installed(): void {
		$this->token = 'github_pat_' . bin2hex( random_bytes( 8 ) );
		$this->list_reply( array( self::release( '1.1.0' ) ) );
		$updater = $this->updater();
		$package = $updater->filter_update( false, array(), self::BASENAME )['package'];

		$this->downloads( $this->zip, $this->checksum( $this->zip ), $this->signature( $this->zip ) );
		$file = $updater->pre_download( false, $package );
		$this->assertIsString( $file );
		$this->assertSame( $this->zip, file_get_contents( $file ) );
		unlink( $file );

		// The token goes only to api.github.com, never to the storage host.
		foreach ( $this->http->requests as $request ) {
			$host = (string) wp_parse_url( $request['url'], PHP_URL_HOST );
			if ( 'api.github.com' === $host ) {
				$this->assertSame( 'Bearer ' . $this->token, $request['headers']['Authorization'] );
			} else {
				$this->assertSame( 'release-assets.githubusercontent.com', $host );
				$this->assertArrayNotHasKey( 'Authorization', $request['headers'] );
			}
		}
		$this->assertSame( 'application/octet-stream', $this->http->requests[1]['headers']['Accept'] );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function tampering(): array {
		return array(
			'zip changed after signing' => array( 'zip' ),
			'wrong checksum'            => array( 'checksum' ),
			'signature by another key'  => array( 'key' ),
			'missing signature'         => array( 'nosig' ),
			'garbage signature'         => array( 'garbage' ),
		);
	}

	/**
	 * @dataProvider tampering
	 *
	 * @param string $kind Kind of tampering.
	 */
	public function test_tampered_packages_are_refused( string $kind ): void {
		$this->list_reply( array( self::release( '1.1.0' ) ) );
		$updater = $this->updater();
		$package = $updater->filter_update( false, array(), self::BASENAME )['package'];

		$served    = $this->zip;
		$checksum  = $this->checksum( $this->zip );
		$signature = $this->signature( $this->zip );
		if ( 'zip' === $kind ) {
			$served   = $this->zip . 'evil';
			$checksum = $this->checksum( $served );
		} elseif ( 'checksum' === $kind ) {
			$checksum = str_repeat( '0', 64 ) . "  x\n";
		} elseif ( 'key' === $kind ) {
			$other     = sodium_crypto_sign_secretkey( sodium_crypto_sign_keypair() );
			$signature = base64_encode( sodium_crypto_sign_detached( $this->zip, $other ) );
		} elseif ( 'nosig' === $kind ) {
			$signature = '';
		} else {
			$signature = base64_encode( random_bytes( 64 ) );
		}
		$this->downloads( $served, $checksum, $signature );
		$result = $updater->pre_download( false, $package );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'dcz_update_verification', $result->get_error_code() );
	}

	public function test_the_owners_release_key_is_built_in(): void {
		$this->assertCount( 1, ReleaseVerifier::PUBLIC_KEYS );
		$this->assertTrue( ( new ReleaseVerifier() )->has_keys(), 'Without a valid built-in key no site could update.' );
		foreach ( ReleaseVerifier::PUBLIC_KEYS as $key ) {
			$this->assertSame( SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, strlen( (string) base64_decode( $key, true ) ) );
		}
		// A package signed by anyone else is refused by the built-in key.
		$this->assertSame( 'The package signature is not valid.', ( new ReleaseVerifier() )->check( $this->zip, $this->checksum( $this->zip ), $this->signature( $this->zip ) ) );
	}

	public function test_without_a_built_in_key_every_update_is_refused(): void {
		$verifier = new ReleaseVerifier( array() );
		$this->assertFalse( $verifier->has_keys() );
		$this->assertNotSame( '', $verifier->check( $this->zip, $this->checksum( $this->zip ), $this->signature( $this->zip ) ) );
		$this->assertFalse( ( new ReleaseVerifier( array( 'not-a-key', base64_encode( 'short' ) ) ) )->has_keys() );
	}

	public function test_github_digest_must_match_when_present(): void {
		$verifier = new ReleaseVerifier( array( $this->public ) );
		$this->assertSame( '', $verifier->check( $this->zip, $this->checksum( $this->zip ), $this->signature( $this->zip ), 'sha256:' . hash( 'sha256', $this->zip ) ) );
		$this->assertNotSame( '', $verifier->check( $this->zip, $this->checksum( $this->zip ), $this->signature( $this->zip ), 'sha256:' . str_repeat( 'a', 64 ) ) );
	}

	public function test_redirects_to_foreign_hosts_are_refused(): void {
		$this->list_reply( array( self::release( '1.1.0' ) ) );
		$updater = $this->updater();
		$package = $updater->filter_update( false, array(), self::BASENAME )['package'];
		foreach ( array( 'https://evil.example/zip', 'http://release-assets.githubusercontent.com/x', 'https://127.0.0.1/x', 'https://user:pw@github.com/x' ) as $location ) {
			$this->http->queue[] = new HttpResponse( 302, '', array( 'location' => $location ) );
			$result              = $updater->pre_download( false, $package );
			$this->assertInstanceOf( \WP_Error::class, $result, $location );
			$this->assertSame( 'dcz_update_download', $result->get_error_code() );
		}
		$this->assertCount( 5, $this->http->requests, 'Nothing was requested from a foreign host.' );
	}

	public function test_redirect_loops_and_oversized_downloads_stop(): void {
		$source = $this->source();
		for ( $i = 0; $i < 4; $i++ ) {
			$this->http->queue[] = new HttpResponse( 302, '', array( 'location' => ReleaseSource::API . '/assets/1' ) );
		}
		try {
			$source->download( ReleaseSource::API . '/assets/1' );
			$this->fail( 'Redirect loop.' );
		} catch ( \DonateCZ\Http\HttpError $e ) {
			$this->assertStringContainsString( 'redirects', $e->getMessage() );
		}
		$this->http->queue[] = new HttpResponse( 200, str_repeat( 'x', 5000 ) );
		try {
			$source->download( ReleaseSource::API . '/assets/1', 4096 );
			$this->fail( 'Too large.' );
		} catch ( \DonateCZ\Http\HttpError $e ) {
			$this->assertStringContainsString( 'too large', $e->getMessage() );
		}
		try {
			$source->download( 'https://github.com/evil/repo/releases/assets/1' );
			$this->fail( 'Foreign asset URL.' );
		} catch ( \DonateCZ\Http\HttpError $e ) {
			$this->assertStringContainsString( 'Unexpected', $e->getMessage() );
		}
	}

	public function test_unknown_packages_are_left_alone_or_refused(): void {
		$updater = $this->updater();
		$this->assertFalse( $updater->pre_download( false, 'https://downloads.wordpress.org/plugin/akismet.zip' ), 'Other plugins untouched.' );
		$result = $updater->pre_download( false, ReleaseSource::API . '/assets/999' );
		$this->assertInstanceOf( \WP_Error::class, $result );
	}

	public function test_major_updates_are_not_automatic_and_security_updates_are_highlighted(): void {
		$updater = $this->updater();
		$item    = (object) array(
			'plugin'      => self::BASENAME,
			'new_version' => '2.0.0',
		);
		$this->assertFalse( $updater->auto_update( true, $item ) );
		$item->new_version = '1.4.2';
		$this->assertTrue( $updater->auto_update( true, $item ) );
		$this->assertNull( $updater->auto_update( null, $item ), 'Site owner choice kept.' );
		$this->assertTrue(
			$updater->auto_update(
				true,
				(object) array(
					'plugin'      => 'other/other.php',
					'new_version' => '9.0.0',
				)
			)
		);

		$this->list_reply( array( self::release( '2.0.0', false, "### Security\n\n- Fixed an XSS." ) ) );
		$offer = $this->offer();
		$this->assertStringContainsString( 'Security update', $offer['upgrade_notice'] );
		$this->assertStringContainsString( 'not installed automatically', $offer['upgrade_notice'] );

		\DczWpState::$user_caps = array( 'update_plugins' => true );
		ob_start();
		$updater->security_notice();
		$this->assertStringContainsString( 'security update', (string) ob_get_clean() );
		\DczWpState::$user_caps = array();
		ob_start();
		$updater->security_notice();
		$this->assertSame( '', (string) ob_get_clean() );
	}

	public function test_allowed_hosts(): void {
		$this->assertSame( 'api.github.com', ReleaseSource::allowed_host( 'https://api.github.com/x' ) );
		$this->assertNull( ReleaseSource::allowed_host( 'https://api.github.com.evil.example/x' ) );
		$this->assertNull( ReleaseSource::allowed_host( 'https://api.github.com:8443/x' ) );
		$this->assertNull( ReleaseSource::allowed_host( 'ftp://github.com/x' ) );
		$this->assertNull( ReleaseSource::allowed_host( 'http://release-assets.githubusercontent.com/x' ), 'HTTPS only.' );
		$this->assertNull( ReleaseSource::allowed_host( 'https://github.com/novlib/Donate-cz/releases/download/v1.0.0/donate-cz.zip' ), 'github.com is never fetched.' );
		$this->assertSame( array( 'api.github.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com' ), ReleaseSource::ALLOWED_HOSTS, 'Only the hosts a download needs (OPEN-QUESTIONS 142).' );
		$this->assertNull( ReleaseSource::allowed_host( '' ) );
	}

	public function test_release_workflow_requires_and_checks_the_signature(): void {
		$workflow = (string) file_get_contents( dirname( __DIR__, 3 ) . '/.github/workflows/release.yml' );
		$this->assertStringContainsString( '::error::DCZ_SIGNING_SECRET_KEY is not set', $workflow );
		$this->assertStringNotContainsString( 'the release is NOT signed', $workflow );
		$this->assertStringContainsString( 'php bin/verify-release.php', $workflow );
		$this->assertStringContainsString( '.zip.sig"', $workflow );
		// The workflow checks with the key built into the plugin, so a release
		// signed with another key never gets published.
		$verify = (string) file_get_contents( dirname( __DIR__, 3 ) . '/bin/verify-release.php' );
		$this->assertStringContainsString( '( new DonateCZ\Updates\ReleaseVerifier() )->check(', $verify );
	}

	/**
	 * Runs the updater check the way WordPress does on Dashboard, Updates.
	 *
	 * @param bool $force "Check again" (force-check=1).
	 */
	private function offer_on_updates_screen( bool $force ): mixed {
		$offer = null;
		if ( $force ) {
			$_GET['force-check'] = '1';
		}
		\DczWpState::$user_caps = array( 'update_plugins' => true );
		add_action(
			'load-update-core.php',
			function () use ( &$offer ): void {
				$offer = $this->offer();
			}
		);
		do_action( 'load-update-core.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		unset( $_GET['force-check'], \DczWpState::$filters['load-update-core.php'] );
		return $offer;
	}

	public function test_a_release_published_after_a_check_is_offered_on_check_again(): void {
		$this->list_reply( array( self::release( '1.0.0' ) ), '"v1"' );
		$this->assertSame( '', $this->offer()['package'], 'Up to date at the first check.' );

		// 1.1.0 is published an hour later; the 12-hour cache still answers.
		$this->now += HOUR_IN_SECONDS;
		$this->list_reply( array( self::release( '1.1.0' ), self::release( '1.0.0' ) ), '"v2"' );
		$this->assertSame( '', $this->offer_on_updates_screen( false )['package'], 'Visiting the screen does not skip the cache (spec 22.3).' );
		$this->assertCount( 1, $this->http->requests );

		$offer = $this->offer_on_updates_screen( true );
		$this->assertSame( '1.1.0', $offer['version'], '"Check again" asks GitHub at once.' );
		$this->assertCount( 2, $this->http->requests );
		$this->assertSame( '"v1"', $this->http->requests[1]['headers']['If-None-Match'], 'Still a conditional request.' );

		$_GET['force-check']    = '1';
		\DczWpState::$user_caps = array( 'update_plugins' => true );
		$this->offer();
		unset( $_GET['force-check'] );
		$this->assertCount( 2, $this->http->requests, 'The flag counts only on Dashboard, Updates.' );
	}

	public function test_a_forced_check_respects_the_rate_limit_and_records_errors(): void {
		$this->http->queue[] = new HttpResponse( 403, '{}', array( 'x-ratelimit-reset' => (string) ( $this->now + 1800 ) ) );
		$this->offer();
		$status = $this->source()->status();
		$this->assertSame( $this->now, $status['checked_at'] );
		$this->assertStringContainsString( 'GitHub rate limit reached (HTTP 403)', $status['error'] );

		$this->assertFalse( $this->offer_on_updates_screen( true ), 'Nothing cached, nothing offered.' );
		$this->assertCount( 1, $this->http->requests, 'No request before the reset time, even when forced.' );

		$this->now += 1900;
		$this->list_reply( array( self::release( '1.1.0' ) ) );
		$this->assertSame( '1.1.0', $this->offer()['version'] );
		$this->assertSame( '', $this->source()->status()['error'], 'A successful check clears the error.' );
	}

	public function test_a_rejected_token_is_named_without_its_value(): void {
		$this->token         = 'github_pat_' . bin2hex( random_bytes( 8 ) );
		$this->http->queue[] = new HttpResponse( 401, '{"message":"Bad credentials"}' );
		$this->offer();
		$error = $this->source()->status()['error'];
		$this->assertStringContainsString( 'GitHub rejected DCZ_GITHUB_TOKEN (HTTP 401)', $error );
		$this->assertStringNotContainsString( $this->token, $error );
		$this->assertStringNotContainsString( $this->token, (string) wp_json_encode( $this->options->get( ReleaseSource::STATUS_OPTION ) ) );
	}

	public function test_check_now_verifies_the_newest_package_and_refreshes_wordpress(): void {
		$this->list_reply( array( self::release( '1.0.0' ) ), '"v1"' );
		$this->offer();
		$this->now += HOUR_IN_SECONDS;
		$this->list_reply( array( self::release( '1.1.0' ) ) );
		$this->downloads( $this->zip, $this->checksum( $this->zip ), $this->signature( $this->zip ) );

		$this->updater()->check_now();
		$status = $this->source()->status();
		$this->assertSame( '1.1.0', $status['verified_version'] );
		$this->assertSame( '', $status['verified_problem'] );
		$this->assertSame( $this->now, $status['verified_at'] );
		$this->assertSame( 1, did_action( 'delete_site_transient:update_plugins' ) );
		$this->assertSame( 1, did_action( 'wp_update_plugins' ) );
		$this->assertSame( '1.1.0', $this->updater()->cached_release()['version'] ?? '' );

		// A package that does not match its signature is reported.
		$this->now          += HOUR_IN_SECONDS;
		$this->http->queue[] = new HttpResponse( 304, '' );
		$this->downloads( $this->zip . 'x', $this->checksum( $this->zip . 'x' ), $this->signature( $this->zip ) );
		$this->updater()->check_now();
		$this->assertSame( 'The package signature is not valid.', $this->source()->status()['verified_problem'] );
	}

	public function test_updates_row_in_system_status(): void {
		$date   = static fn( int $time ): string => gmdate( 'Y-m-d H:i', $time );
		$status = array(
			'checked_at'       => 0,
			'error'            => '',
			'next_check'       => 0,
			'blocked_until'    => 0,
			'verified_version' => '',
			'verified_at'      => 0,
			'verified_problem' => '',
		);

		$off = \DonateCZ\Admin\ToolsPage::updates_row( true, $status, null, '1.0.5', $date );
		$this->assertSame( array( 'Updates', 'warning' ), array( $off[0], $off[1] ) );
		$this->assertStringContainsString( 'DCZ_DISABLE_UPDATER', $off[2] );

		$this->assertSame( 'warning', \DonateCZ\Admin\ToolsPage::updates_row( false, $status, null, '1.0.5', $date )[1], 'Never checked.' );

		$status['checked_at']       = 1_800_000_000;
		$status['verified_version'] = '1.0.6';
		$status['verified_at']      = 1_800_000_060;
		$row                        = \DonateCZ\Admin\ToolsPage::updates_row( false, $status, array( 'version' => '1.0.6' ), '1.0.5', $date );
		$this->assertSame( 'ok', $row[1] );
		$this->assertSame( 'Last check: 2027-01-15 08:00. Version 1.0.6 is available (installed 1.0.5). Signature and SHA-256 of 1.0.6: valid (checked 2027-01-15 08:01).', $row[2] );

		$status['error'] = 'GitHub returned HTTP 500.';
		$row             = \DonateCZ\Admin\ToolsPage::updates_row( false, $status, array( 'version' => '1.0.5' ), '1.0.5', $date );
		$this->assertSame( 'warning', $row[1] );
		$this->assertStringContainsString( 'Newest release 1.0.5, installed 1.0.5: up to date.', $row[2] );
		$this->assertStringContainsString( 'Last error: GitHub returned HTTP 500.', $row[2] );

		$status['verified_problem'] = 'The package signature is not valid.';
		$row                        = \DonateCZ\Admin\ToolsPage::updates_row( false, $status, array( 'version' => '1.0.6' ), '1.0.5', $date );
		$this->assertSame( 'error', $row[1] );
		$this->assertStringContainsString( 'Package 1.0.6 refused: The package signature is not valid.', $row[2] );
	}
}
