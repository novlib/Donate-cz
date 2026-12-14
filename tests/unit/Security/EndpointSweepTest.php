<?php
/**
 * Every registered endpoint against every role (spec 23.11).
 *
 * Threat model rows (spec 23.1): privilege escalation (permission_callback
 * on every REST route, capability on every admin action), CSRF (nonce on
 * every admin action). A new endpoint makes these tests fail until it is
 * classified here.
 *
 * Roles: anonymous visitor, donor (signed in to the portal, no WordPress
 * account), editor (WordPress user without plugin capabilities) and
 * administrator.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Security;

use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Mode;
use DonateCZ\Donors\AresLookup;
use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Payments\PayLink;
use DonateCZ\Rest\AresController;
use DonateCZ\Rest\PayLinkController;
use DonateCZ\Rest\RestApi;
use DonateCZ\Rest\WebhookController;
use DonateCZ\Rest\Admin\DashboardController;
use DonateCZ\Rest\Admin\ListsController;
use DonateCZ\Payments\SubscriptionService;
use DonateCZ\Reports\Reports;
use DonateCZ\Tests\Support\ArrayOptionStore;
use DonateCZ\Tests\Support\MemoryReportStore;
use DonateCZ\Core\ClientIp;
use DonateCZ\Security\RedirectGuard;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\WpTestCase;

final class EndpointSweepTest extends WpTestCase {

	/**
	 * Public REST routes and why they need no WordPress login.
	 */
	private const PUBLIC_ROUTES = array(
		'donate-cz/v1/session'                        => 'Anti-spam token for the form; rate limited.',
		'donate-cz/v1/donations'                      => 'Creates a donation; session token, honeypot, rate limits, card guard.',
		'donate-cz/v1/donations/(?P<id>[0-9a-f-]{36})/status' => 'Status by unguessable UUID, no personal data.',
		'donate-cz/v1/campaigns/(?P<id>\d+)/progress' => 'Public campaign totals.',
		'donate-cz/v1/return/(?P<gateway>[a-z][a-z0-9_]{1,31})' => 'Donor returns from the gateway; never changes state.',
		WebhookController::class                      => 'Gateway notifications; verified by the gateway adapter.',
		PayLinkController::class                      => 'Signed, expiring pay link from an e-mail; rate limited.',
	);

	/**
	 * Administration routes (M11): capability; each also needs the REST nonce.
	 */
	private const ADMIN_ROUTES = array(
		'donate-cz/v1/admin/dashboard'     => Capabilities::VIEW_DONATIONS,
		'donate-cz/v1/admin/donations'     => Capabilities::VIEW_DONATIONS,
		'donate-cz/v1/admin/subscriptions' => Capabilities::VIEW_DONATIONS,
		'donate-cz/v1/admin/subscriptions/(?P<id>[0-9a-f-]{36})/cancel' => Capabilities::MANAGE_DONATIONS,
		'donate-cz/v1/admin/donors'        => Capabilities::VIEW_DONATIONS,
		'donate-cz/v1/admin/donors/tags'   => Capabilities::MANAGE_DONORS,
	);

	/**
	 * WordPress users of each role.
	 *
	 * @return array<string, array{0: int, 1: array<string, bool>}>
	 */
	public static function roles(): array {
		$admin = array( 'manage_options' => true );
		foreach ( Capabilities::all() as $cap ) {
			$admin[ $cap ] = true;
		}
		return array(
			'anonymous'     => array( 0, array() ),
			'donor'         => array( 0, array() ),
			'editor'        => array(
				5,
				array(
					'read'              => true,
					'edit_posts'        => true,
					'edit_others_posts' => true,
					'publish_pages'     => true,
					'upload_files'      => true,
				),
			),
			'administrator' => array( 1, $admin ),
		);
	}

	private function as_role( string $role ): void {
		[ \DczWpState::$user_id, \DczWpState::$user_caps ] = self::roles()[ $role ];
		$_COOKIE = 'donor' === $role ? array( 'dcz_portal' => str_repeat( 'a', 64 ) ) : array();
	}

	/**
	 * Registers every REST route of the plugin.
	 *
	 * @param bool $ares ARES lookup enabled.
	 * @throws \LogicException Never; the ARES lookup is not called here.
	 */
	private function register_routes( bool $ares ): void {
		\DczWpState::$rest_routes = array();
		$f                        = new DonationFlow();
		$f->settings->update( array( 'ares_lookup' => $ares ) );
		( new RestApi( $f->settings, $f->service, $f->store, $f->campaigns, new ProgressService( $f->store, Mode::Test ), $f->gateways, $f->processor, $f->tokens, $f->limiter, new ClientIp( str_repeat( 'i', 64 ) ), static fn(): int => DonationFlow::NOW, static fn(): RedirectGuard => new RedirectGuard( array( 'example.org' ) ) ) )->register_routes();
		( new WebhookController( $f->gateways, $f->processor, $f->logger, $f->limiter, static fn(): string => 'ip', static fn(): int => DonationFlow::NOW ) )->register_routes();
		( new PayLinkController( new PayLink( str_repeat( 'k', 32 ), 'https://example.org/pay', static fn(): int => DonationFlow::NOW ), $f->store, $f->service, $f->limiter, static fn(): string => 'ip', static fn(): int => DonationFlow::NOW, 'https://example.org/' ) )->register_routes();
		$reports = new MemoryReportStore( $f->store );
		( new DashboardController( new Reports( $reports, new ArrayOptionStore() ), $reports, static fn(): array => array(), static fn(): array => array(), static fn(): string => '', static fn( string $utc ): string => $utc, static fn(): int => DonationFlow::NOW, new \DateTimeZone( 'Europe/Prague' ), Mode::Test ) )->register_routes();
		$empty = static fn(): array => array(
			'rows'  => array(),
			'total' => 0,
		);
		( new ListsController( $empty, $empty, $f->store, $f->subscriptions(), static fn(): string => '', static fn( string $utc ): string => $utc, static fn(): int => 0 ) )->register_routes();
		( new AresController( $f->settings, static fn(): AresLookup => throw new \LogicException( 'No lookup in this test.' ), $f->limiter, static fn(): string => 'ip', static fn(): int => DonationFlow::NOW ) )->register_routes();
	}

	public function test_every_rest_route_is_classified_and_does_not_depend_on_the_role(): void {
		$this->register_routes( false );
		$routes   = \DczWpState::$rest_routes;
		$expected = array_merge(
			array_keys( array_filter( self::PUBLIC_ROUTES, static fn( string $k ): bool => ! class_exists( $k ), ARRAY_FILTER_USE_KEY ) ),
			array( RestApi::ROUTE_NAMESPACE . WebhookController::ROUTE, RestApi::ROUTE_NAMESPACE . PayLinkController::ROUTE, RestApi::ROUTE_NAMESPACE . '/ares/(?P<ico>\d{8})' ),
			array_keys( self::ADMIN_ROUTES )
		);
		sort( $expected );
		$actual = array_keys( $routes );
		sort( $actual );
		$this->assertSame( $expected, $actual, 'A new REST route must be classified in this test.' );

		foreach ( array_keys( self::roles() ) as $role ) {
			$this->as_role( $role );
			foreach ( array_diff_key( $routes, self::ADMIN_ROUTES ) as $route => $args ) {
				$this->assertNotSame( '__return_true', $args['permission_callback'], $route );
				$allowed = (bool) call_user_func( $args['permission_callback'], new \WP_REST_Request( 'GET', '/' . $route ) );
				if ( str_contains( $route, '/ares/' ) ) {
					$this->assertFalse( $allowed, "ARES is off by default for $role." );
				} else {
					$this->assertTrue( $allowed, "$route is public by design ($role)." );
				}
			}
		}

		// Opt-in ARES: public for everyone, still rate limited (AresLookupTest).
		$this->register_routes( true );
		foreach ( array_keys( self::roles() ) as $role ) {
			$this->as_role( $role );
			$this->assertTrue( (bool) call_user_func( \DczWpState::$rest_routes[ RestApi::ROUTE_NAMESPACE . '/ares/(?P<ico>\d{8})' ]['permission_callback'], new \WP_REST_Request( 'GET', '/' ) ) );
		}
	}

	public function test_admin_rest_routes_need_the_capability_and_the_nonce(): void {
		$this->register_routes( false );
		$valid = \DczWpState::$valid_nonce . ':wp_rest';
		foreach ( self::ADMIN_ROUTES as $route => $capability ) {
			$this->assertStringStartsWith( 'donate-cz/v1/admin/', $route );
			$check = \DczWpState::$rest_routes[ $route ]['permission_callback'];
			foreach ( array_keys( self::roles() ) as $role ) {
				$this->as_role( $role );
				foreach ( array( null, 'forged', $valid ) as $nonce ) {
					$request = new \WP_REST_Request( 'GET', '/' . $route );
					if ( null !== $nonce ) {
						$request->set_header( 'X-WP-Nonce', $nonce );
					}
					$expected = 'administrator' === $role && $valid === $nonce;
					$this->assertSame( $expected, (bool) call_user_func( $check, $request ), "$route, $role, nonce " . ( $nonce ?? 'none' ) );
				}
			}
			$this->as_role( 'editor' );
			\DczWpState::$user_caps[ $capability ] = true;
			$request                               = new \WP_REST_Request( 'GET', '/' . $route );
			$request->set_header( 'X-WP-Nonce', $valid );
			$this->assertTrue( (bool) call_user_func( $check, $request ), "$route needs only $capability." );
		}
	}

	/**
	 * Every admin-post handler in the plugin.
	 *
	 * @return array<string, array{class: class-string, method: string, nopriv: bool, file: string}>
	 */
	private static function admin_handlers(): array {
		$root     = str_replace( '\\', '/', dirname( __DIR__, 3 ) );
		$handlers = array();
		$files    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root . '/includes', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			$path = str_replace( '\\', '/', (string) $file );
			if ( ! str_ends_with( $path, '.php' ) ) {
				continue;
			}
			$source = (string) file_get_contents( $path );
			// Handlers of this class, or of a class of the same folder created in place
			// (Admin.php: array( new ToolsPage( ... ), 'handle_...' )).
			if ( 0 === preg_match_all( "/add_action\(\s*'admin_post_(nopriv_)?'\s*\.\s*[A-Za-z]+::[A-Z_]+,\s*array\(\s*(?:\\\$this|new ([A-Z][A-Za-z]+)\([^)]*\)),\s*'([a-z_]+)'\s*\)/", $source, $matches, PREG_SET_ORDER ) ) {
				continue;
			}
			$own = 'DonateCZ\\' . str_replace( '/', '\\', substr( $path, strlen( $root . '/includes/' ), -4 ) );
			foreach ( $matches as $m ) {
				$class = '' === $m[2] ? $own : substr( $own, 0, (int) strrpos( $own, '\\' ) + 1 ) . $m[2];
				$key   = $class . '::' . $m[3];
				if ( ! isset( $handlers[ $key ] ) ) {
					$handlers[ $key ] = array(
						'class'  => $class,
						'method' => $m[3],
						'nopriv' => false,
						'file'   => $path,
					);
				}
				$handlers[ $key ]['nopriv'] = $handlers[ $key ]['nopriv'] || '' !== $m[1];
			}
		}
		ksort( $handlers );
		return $handlers;
	}

	/**
	 * Source of a method and of the private methods it calls directly.
	 *
	 * @param class-string $owner  Class.
	 * @param string       $method Method.
	 */
	private static function body( string $owner, string $method ): string {
		$lines  = file( (string) ( new \ReflectionClass( $owner ) )->getFileName() );
		$read   = static function ( \ReflectionMethod $m ) use ( $lines ): string {
			return implode( '', array_slice( (array) $lines, $m->getStartLine() - 1, $m->getEndLine() - $m->getStartLine() + 1 ) );
		};
		$source = $read( new \ReflectionMethod( $owner, $method ) );
		if ( preg_match_all( '/\$this->([a-z_]+)\(|self::([a-z_]+)\(/', $source, $calls ) > 0 ) {
			foreach ( array_filter( array_merge( $calls[1], $calls[2] ) ) as $called ) {
				if ( method_exists( $owner, $called ) ) {
					$source .= $read( new \ReflectionMethod( $owner, $called ) );
				}
			}
		}
		return $source;
	}

	public function test_every_admin_action_checks_a_nonce_and_a_capability(): void {
		$handlers = self::admin_handlers();
		$this->assertCount( 29, $handlers, 'A new admin-post handler must be reviewed and counted here (M11b: subscription cancel moved to REST; M11c: Stripe connect; 1.0.6: update check; 1.0.7: recalculate totals; 1.0.8: receipt template save, preview, reset; add-on manager).' );
		$this->assertArrayHasKey( 'DonateCZ\Admin\ReceiptTemplatePage::handle_preview', $handlers );
		$this->assertArrayHasKey( 'DonateCZ\\Admin\\ToolsPage::handle_recalculate_totals', $handlers );
		foreach ( $handlers as $key => $handler ) {
			$body = self::body( $handler['class'], $handler['method'] );
			if ( $handler['nopriv'] ) {
				// The donor portal serves visitors: its own CSRF token and portal session instead of a WordPress login.
				$this->assertSame( 'DonateCZ\\Portal\\DonorPortal::handle_post', $key, 'Only the portal may accept anonymous admin-post requests.' );
				$this->assertMatchesRegularExpression( '/csrf|verify/i', $body, $key );
				continue;
			}
			$this->assertMatchesRegularExpression( '/check_admin_referer\(|wp_verify_nonce\(/', $body, "$key must verify a nonce." );
			$this->assertMatchesRegularExpression( '/current_user_can\(/', $body, "$key must check a capability." );
		}
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function unprivileged(): array {
		return array(
			'anonymous' => array( 'anonymous' ),
			'donor'     => array( 'donor' ),
			'editor'    => array( 'editor' ),
		);
	}

	/**
	 * Calls every privileged admin-post handler without a nonce. Handlers
	 * are built without their dependencies: a handler that touches a
	 * service before checking the request fails this test.
	 *
	 * @dataProvider unprivileged
	 *
	 * @param string $role Role.
	 */
	public function test_admin_actions_refuse_unprivileged_requests( string $role ): void {
		$this->as_role( $role );
		foreach ( self::admin_handlers() as $key => $handler ) {
			if ( $handler['nopriv'] ) {
				continue;
			}
			$_POST    = array( 'do' => 'pause' );
			$_GET     = array( 'id' => '1' );
			$_REQUEST = array();
			$object   = ( new \ReflectionClass( $handler['class'] ) )->newInstanceWithoutConstructor();
			try {
				$object->{$handler['method']}();
				$this->fail( "$key ran for $role." );
			} catch ( \DczWpDieException $e ) {
				$this->assertContains( $e->status, array( 400, 403 ), $key );
			} catch ( \DczRedirectException $e ) {
				$this->fail( "$key redirected ($role) instead of refusing: " . $e->getMessage() );
			}
		}
	}
}
