<?php
/**
 * Booting on plugins_loaded, before WordPress creates $wp_rewrite.
 *
 * Regression test for the 1.0.0 fatal error "Call to a member function
 * using_index_permalinks() on null": rest_url() ran on plugins_loaded.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Core;

use DonateCZ\Admin\Admin;
use DonateCZ\Addons\GatewayContext;
use DonateCZ\Admin\DonationsPage;
use DonateCZ\Core\DatabaseMigrations;
use DonateCZ\Core\LazyUrl;
use DonateCZ\Core\Migrator;
use DonateCZ\Core\Plugin;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\PayLink;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Tests\Support\ReminderGateway;
use DonateCZ\Tests\Support\WpTestCase;

final class BootTest extends WpTestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->reset_instance();
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- The plugin reads these globals on boot.
		$GLOBALS['wp_version'] = '6.7';
		$GLOBALS['wpdb']       = ( new \ReflectionClass( \wpdb::class ) )->newInstanceWithoutConstructor();
		// phpcs:enable
		$migrations = ( new DatabaseMigrations( $GLOBALS['wpdb'] ) )->all();
		// Installed and up to date: booting runs no migration.
		\DczWpState::$options[ Migrator::VERSION_OPTION ] = (int) array_key_last( $migrations );
		\DczWpState::$options[ Plugin::VERSION_OPTION ]   = DCZ_VERSION;
		\DczWpState::$rewrite_ready                       = false;
	}

	protected function tearDown(): void {
		$this->reset_instance();
		unset( $GLOBALS['wpdb'], $GLOBALS['wp_version'] );
		parent::tearDown();
	}

	public function test_shims_fail_like_wordpress_before_rewrite_exists(): void {
		$this->expectException( \LogicException::class );
		rest_url( 'donate-cz/v1/' );
	}

	public function test_boot_on_plugins_loaded_needs_no_rewrite_and_defers_the_rest_to_init(): void {
		Plugin::boot();

		$init = array_values(
			array_filter(
				\DczWpState::$filters['init'] ?? array(),
				static fn( $callback ): bool => is_array( $callback ) && 'register_runtime' === $callback[1]
			)
		);
		$this->assertCount( 1, $init, 'Routes, shortcodes and gateways are registered on init.' );
		$this->assertSame( Plugin::instance(), $init[0][0] );
		$this->assertArrayNotHasKey( 'rest_api_init', \DczWpState::$filters, 'Nothing beyond plain filters is hooked before init.' );
		$this->assertArrayNotHasKey( 'dcz_loaded', \DczWpState::$filters );
	}

	/**
	 * The whole load order: plugins_loaded without $wp_rewrite, then init
	 * with it, in the front end and in the administration.
	 */
	public function test_full_boot_then_init_registers_everything(): void {
		foreach ( array( false, true ) as $admin ) {
			$this->setUp();
			\DczWpState::$is_admin = $admin;
			$loaded                = 0;
			add_action(
				'dcz_loaded',
				static function () use ( &$loaded ): void {
					++$loaded;
				}
			);

			Plugin::boot();
			$this->assertSame( 0, $loaded, 'dcz_loaded waits for init.' );
			\DczWpState::$rewrite_ready = true;
			do_action( 'init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.

			$this->assertArrayHasKey( 'dcz_campaign', \DczWpState::$post_types, 'Post type on the same init run.' );
			$this->assertArrayHasKey( 'rest_api_init', \DczWpState::$filters, 'REST routes are hooked.' );
			$this->assertSame( 1, $loaded );
			$this->assertSame( $admin, isset( \DczWpState::$filters['admin_menu'] ), 'Admin pages only in the administration.' );
		}
	}

	/**
	 * The 1.0.0 stack trace: Admin::register() → donations_page() →
	 * PaymentProcessor → create_gateways() → rest_url(). Services and the
	 * admin hooks must be creatable before $wp_rewrite exists; URLs are built
	 * on first use.
	 */
	public function test_gateways_processor_pay_link_and_admin_need_no_rewrite(): void {
		$url = null;
		add_action(
			'dcz_gateways',
			static function ( GatewayRegistry $registry, GatewayContext $context ) use ( &$url ): void {
				// What add-ons (ThePay, Pays) do: a notification URL when the gateway is created.
				$url = $context->rest_url( '/webhook/' . ReminderGateway::ID );
				$registry->register( new ReminderGateway() );
			},
			10,
			2
		);
		Plugin::boot();
		$c = Plugin::instance()->container();

		$gateways = $c->get( GatewayRegistry::class )->all();
		$this->assertArrayHasKey( ReminderGateway::ID, $gateways );
		$this->assertInstanceOf( LazyUrl::class, $url );
		$c->get( PaymentProcessor::class );
		$c->get( PayLink::class );

		\DczWpState::$is_admin = true;
		$admin                 = new Admin( $c );
		$admin->register();
		foreach ( array( 'admin_menu', 'admin_init' ) as $hook ) {
			$this->assertContains( array( $admin, 'register_pages' ), \DczWpState::$filters[ $hook ] ?? array(), $hook );
		}
		$this->assertArrayNotHasKey( 'admin_post_' . DonationsPage::REFUND_ACTION, \DczWpState::$filters, 'Screens are created on the first admin hook, not on register().' );

		// Later, with $wp_rewrite: the URLs are built from it.
		\DczWpState::$rewrite_ready = true;
		$this->assertSame( 'https://example.org/wp-json/donate-cz/v1/webhook/reminder', LazyUrl::resolve( $url ) );
		do_action( 'admin_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		$this->assertArrayHasKey( 'admin_post_' . DonationsPage::REFUND_ACTION, \DczWpState::$filters );
	}

	public function test_register_runtime_is_hooked_at_priority_zero(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/includes/Core/Plugin.php' );
		// Priority 0 keeps the init callbacks it adds (post type 10, blocks 20) in the same init run.
		$this->assertStringContainsString( "add_action( 'init', array( \$this, 'register_runtime' ), 0 );", $source );
	}

	private function reset_instance(): void {
		( new \ReflectionProperty( Plugin::class, 'instance' ) )->setValue( null, null );
	}
}
