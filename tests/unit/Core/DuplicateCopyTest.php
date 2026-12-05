<?php
/**
 * A second copy of the plugin (e.g. folder _donate-cz) loads nothing.
 *
 * The test environment already defines DCZ_VERSION, exactly like a site
 * where another copy was loaded first.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Core;

use DonateCZ\Tests\Support\WpTestCase;

final class DuplicateCopyTest extends WpTestCase {

	public function test_second_copy_loads_nothing_and_warns_without_php_warnings(): void {
		$warnings = array();
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Collects warnings of the require below.
			static function ( int $errno, string $message ) use ( &$warnings ): bool {
				$warnings[] = $message;
				return true;
			}
		);
		try {
			require dirname( __DIR__, 3 ) . '/donate-cz.php';
		} finally {
			restore_error_handler();
		}

		$this->assertSame( array(), $warnings, 'No "Constant already defined" or other warnings.' );
		$this->assertArrayNotHasKey( 'plugins_loaded', \DczWpState::$filters, 'The second copy does not boot.' );
		$this->assertArrayNotHasKey( 'cron_schedules', \DczWpState::$filters );
		$this->assertCount( 1, \DczWpState::$filters['admin_notices'] ?? array() );

		\DczWpState::$user_caps['activate_plugins'] = true;
		ob_start();
		do_action( 'admin_notices' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		$notice = (string) ob_get_clean();
		$this->assertStringContainsString( 'notice-error', $notice );
		$this->assertStringContainsString( 'Donate CZ is installed twice', $notice );
	}

	public function test_notice_is_only_for_administrators(): void {
		require dirname( __DIR__, 3 ) . '/donate-cz.php';
		ob_start();
		do_action( 'admin_notices' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core hook.
		$this->assertSame( '', ob_get_clean() );
	}

	public function test_second_copy_refuses_activation(): void {
		require dirname( __DIR__, 3 ) . '/donate-cz.php';
		$this->expectException( \DczWpDieException::class );
		$this->expectExceptionMessage( 'Another copy of Donate CZ is already active' );
		do_action( 'activate_donate-cz/donate-cz.php' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WordPress.NamingConventions.ValidHookName.UseUnderscores -- Core hook named after the plugin file.
	}
}
