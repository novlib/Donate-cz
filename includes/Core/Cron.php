<?php
/**
 * Scheduled maintenance.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

use DonateCZ\Payments\RenewalScheduler;
use DonateCZ\Portal\TokenStore;
use DonateCZ\Security\RateLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron tasks. The heartbeat lets the system status page warn when cron
 * does not run (spec 7.9).
 */
final class Cron {

	public const DAILY            = 'dcz_daily_maintenance';
	public const RENEWALS         = 'dcz_charge_renewals';
	public const HEARTBEAT_OPTION = 'dcz_cron_heartbeat';

	/**
	 * Every hook the plugin schedules (cleared on deactivation).
	 */
	public const HOOKS = array( self::DAILY, self::RENEWALS );

	/**
	 * Constructor.
	 *
	 * @param Container $container Services.
	 */
	public function __construct( private Container $container ) {
	}

	/**
	 * Hooks the tasks and schedules missing events.
	 */
	public function register(): void {
		add_action( self::DAILY, array( $this, 'run_daily' ) );
		if ( false === wp_next_scheduled( self::DAILY ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::DAILY );
		}
		add_action( self::RENEWALS, array( $this, 'run_renewals' ) );
		if ( false === wp_next_scheduled( self::RENEWALS ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::RENEWALS );
		}
	}

	/**
	 * Daily maintenance: log retention and heartbeat.
	 */
	public function run_daily(): void {
		$settings = $this->container->get( Settings::class );
		$this->container->get( Logger::class )->prune( (int) $settings->get( 'log_retention_days' ) );
		$this->container->get( RateLimiter::class )->prune( time() );
		$this->container->get( AuditLog::class )->prune( (int) $settings->get( 'audit_retention_days' ) );
		$this->container->get( TokenStore::class )->prune( gmdate( 'Y-m-d H:i:s' ) );
		$this->container->get( OptionStore::class )->set( self::HEARTBEAT_OPTION, time(), false );
	}

	/**
	 * Hourly: charges due monthly payments the plugin collects itself
	 * (not in safe mode, spec 8.2).
	 */
	public function run_renewals(): void {
		if ( $this->container->get( SafeMode::class )->is_active() ) {
			return;
		}
		$this->container->get( RenewalScheduler::class )->run();
	}

	/**
	 * Removes all scheduled events.
	 */
	public static function unschedule_all(): void {
		foreach ( self::HOOKS as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}
	}
}
