<?php
/**
 * Custom cron intervals are known on every request (no invalid_schedule).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Core;

use DonateCZ\Core\Cron;
use DonateCZ\Core\Settings;
use DonateCZ\Tests\Support\WpTestCase;

final class CronSchedulesTest extends WpTestCase {

	public function test_default_intervals_without_settings_or_container(): void {
		$schedules = Cron::schedules(
			array(
				'hourly' => array(
					'interval' => 3600,
					'display'  => 'Hourly',
				),
			)
		);

		$this->assertSame( 900, $schedules[ Cron::BANK_SCHEDULE ]['interval'] );
		$this->assertSame( 600, $schedules[ Cron::PENDING_SCHEDULE ]['interval'] );
		$this->assertArrayHasKey( 'hourly', $schedules, 'Other schedules are kept.' );
	}

	public function test_intervals_follow_the_settings_within_limits(): void {
		\DczWpState::$options[ Settings::OPTION ] = array(
			'pending_check_minutes' => 5,
			'bank_fetch_interval'   => 60,
		);
		$schedules                                = Cron::schedules( array() );
		$this->assertSame( 300, $schedules[ Cron::PENDING_SCHEDULE ]['interval'] );
		$this->assertSame( 3600, $schedules[ Cron::BANK_SCHEDULE ]['interval'] );

		\DczWpState::$options[ Settings::OPTION ] = array(
			'pending_check_minutes' => 1,
			'bank_fetch_interval'   => 1,
		);
		$schedules                                = Cron::schedules( 'not an array' );
		$this->assertSame( 300, $schedules[ Cron::PENDING_SCHEDULE ]['interval'] );
		$this->assertSame( 900, $schedules[ Cron::BANK_SCHEDULE ]['interval'] );
	}

	public function test_main_file_adds_the_filter_unconditionally_before_boot(): void {
		$main   = (string) file_get_contents( dirname( __DIR__, 3 ) . '/donate-cz.php' );
		$filter = strpos( $main, "add_filter( 'cron_schedules', array( \\DonateCZ\\Core\\Cron::class, 'schedules' ) );" );
		$this->assertIsInt( $filter );
		$this->assertLessThan( strpos( $main, "add_action( 'plugins_loaded'" ), $filter );
		// Top level of the file: the line starts at column 0, not inside an if or a hook.
		$this->assertStringContainsString( "\nadd_filter( 'cron_schedules'", $main );

		$cron = (string) file_get_contents( dirname( __DIR__, 3 ) . '/includes/Core/Cron.php' );
		$this->assertStringNotContainsString( "add_filter( 'cron_schedules'", $cron, 'Not again, conditionally, in Cron::register().' );
	}

	public function test_every_custom_schedule_used_by_the_plugin_is_provided(): void {
		$schedules = Cron::schedules( array() );
		$source    = (string) file_get_contents( dirname( __DIR__, 3 ) . '/includes/Core/Cron.php' );
		preg_match_all( '/wp_schedule_event\([^,]+,\s*self::([A-Z_]+_SCHEDULE)/', $source, $m );
		$this->assertNotEmpty( $m[1] );
		foreach ( $m[1] as $constant ) {
			$this->assertArrayHasKey( constant( Cron::class . '::' . $constant ), $schedules );
		}
	}
}
