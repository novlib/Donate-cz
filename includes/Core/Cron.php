<?php
/**
 * Scheduled maintenance.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

use DonateCZ\Banking\BankSync;
use DonateCZ\Banking\BankTokenMonitor;
use DonateCZ\Banking\FioApiProvider;
use DonateCZ\Banking\StandingOrderMonitor;
use DonateCZ\Banking\TransferScheduler;
use DonateCZ\Repositories\BankTransactionStore;
use DonateCZ\Payments\PendingPayments;
use DonateCZ\Payments\ReminderScheduler;
use DonateCZ\Payments\RenewalScheduler;
use DonateCZ\Payments\SubscriptionService;
use DonateCZ\Portal\TokenStore;
use DonateCZ\Donors\DonorPrivacy;
use DonateCZ\Receipts\AnnualReceipts;
use DonateCZ\Security\RateLimiter;
use DonateCZ\Payments\WebhookQueue;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Emails\MailQueue;
use DonateCZ\Emails\Mailer;
use DonateCZ\Core\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * WP-Cron tasks. The heartbeat lets the system status page warn when cron
 * does not run (spec 7.9).
 */
final class Cron {

	public const DAILY            = 'dcz_daily_maintenance';
	public const RENEWALS         = 'dcz_charge_renewals';
	public const HEARTBEAT_OPTION = 'dcz_cron_heartbeat';
	public const RENEWALS_OPTION  = 'dcz_renewals_last_run';
	public const PENDING          = 'dcz_check_pending';
	public const PENDING_OPTION   = 'dcz_pending_last_run';
	public const PENDING_SCHEDULE = 'dcz_pending';
	public const BANK             = 'dcz_fetch_bank';
	public const BANK_SCHEDULE    = 'dcz_bank';

	/**
	 * The hourly renewal task counts as late after this many seconds.
	 */
	public const RENEWALS_LATE = 7200;

	/**
	 * Every hook the plugin schedules (cleared on deactivation).
	 */
	public const HOOKS = array( self::DAILY, self::RENEWALS, self::PENDING, self::BANK );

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
		add_action( self::PENDING, array( $this, 'run_pending' ) );
		if ( false === wp_next_scheduled( self::PENDING ) ) {
			wp_schedule_event( time() + 120, self::PENDING_SCHEDULE, self::PENDING );
		}
		add_action( self::BANK, array( $this, 'run_bank' ) );
		if ( false === wp_next_scheduled( self::BANK ) ) {
			wp_schedule_event( time() + 600, self::BANK_SCHEDULE, self::BANK );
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
		// The payer's name, account and message of bank movements (decision 4. 12. 2026).
		$this->container->get( BankTransactionStore::class )->forget_counterparties( gmdate( 'Y-m-d H:i:s', time() - max( 30, (int) $settings->get( 'bank_retention_days' ) ) * DAY_IN_SECONDS ) );
		$this->container->get( TokenStore::class )->prune( gmdate( 'Y-m-d H:i:s' ) );
		$this->container->get( OptionStore::class )->set( self::HEARTBEAT_OPTION, time(), false );
		// Postponed and inactive-donor anonymization (OPEN-QUESTIONS 109, 111).
		$this->container->get( DonorPrivacy::class )->run();
		// Warnings before the bank token expires (14 and 3 days, spec 7.10).
		$this->container->get( BankTokenMonitor::class )->run();
	}

	/**
	 * Bank movements: download and matching (every 15 minutes by default).
	 * Skipped without a token and in safe mode; the provider keeps the
	 * limit of one request per 30 seconds per token.
	 */
	public function run_bank(): void {
		if ( $this->container->get( SafeMode::class )->is_active() || ! $this->container->get( FioApiProvider::class )->is_configured() ) {
			return;
		}
		$this->container->get( BankSync::class )->run();
	}

	/**
	 * Hourly: charges due monthly payments the plugin collects itself
	 * (not in safe mode, spec 8.2).
	 */
	public function run_renewals(): void {
		if ( $this->container->get( SafeMode::class )->is_active() ) {
			return;
		}
		$this->container->get( OptionStore::class )->set( self::RENEWALS_OPTION, time(), false );
		$this->container->get( RenewalScheduler::class )->run();
		// Monthly donations paid by hand: reminder e-mails with a payment link (spec 8.3).
		$this->container->get( ReminderScheduler::class )->run();
		// Bank transfers that have not arrived: one reminder, then abandonment (spec 7.10).
		$this->container->get( TransferScheduler::class )->run();
		// Standing orders: past due 7 days after a missed payment, cancelled after two.
		$this->container->get( StandingOrderMonitor::class )->run();
		// Gateways that refused to cancel a replaced or duplicate monthly donation are asked again.
		$this->container->get( SubscriptionService::class )->retry_cancellations();
		// January: annual donation receipts for the previous year, in batches (spec 10).
		$this->container->get( AnnualReceipts::class )->run();
	}

	/**
	 * Adds the plugin's intervals (cron_schedules filter).
	 *
	 * Hooked in donate-cz.php on every request, before anything else of the
	 * plugin: WordPress rejects an event whose interval is unknown
	 * (invalid_schedule), and the filter may run before init, during
	 * activation, in safe mode or when WP-CLI lists events. So it needs no
	 * container and reads the two settings straight from the option. Pending
	 * payments: 5 to 15 minutes (default 10); bank: 15 to 1440 (default 15).
	 *
	 * @param mixed $schedules Registered schedules.
	 * @return array<mixed>
	 */
	public static function schedules( mixed $schedules ): array {
		$schedules = is_array( $schedules ) ? $schedules : array();
		$stored    = get_option( Settings::OPTION, array() );
		$stored    = is_array( $stored ) ? $stored : array();
		$pending   = max( 5, min( 15, (int) ( $stored['pending_check_minutes'] ?? 10 ) ) );
		$bank      = max( 15, min( 1440, (int) ( $stored['bank_fetch_interval'] ?? 15 ) ) );
		// Translations load on init; WordPress 6.7+ warns about earlier loading.
		$translate = did_action( 'init' ) > 0;

		$schedules[ self::BANK_SCHEDULE ]    = array(
			'interval' => $bank * MINUTE_IN_SECONDS,
			/* translators: %d: number of minutes. */
			'display'  => sprintf( $translate ? __( 'Every %d minutes (Donate CZ, bank)', 'donate-cz' ) : 'Every %d minutes (Donate CZ, bank)', $bank ),
		);
		$schedules[ self::PENDING_SCHEDULE ] = array(
			'interval' => $pending * MINUTE_IN_SECONDS,
			/* translators: %d: number of minutes. */
			'display'  => sprintf( $translate ? __( 'Every %d minutes (Donate CZ)', 'donate-cz' ) : 'Every %d minutes (Donate CZ)', $pending ),
		);
		return $schedules;
	}

	/**
	 * Pending payments: status queries and abandonment (spec 7.9).
	 */
	public function run_pending(): void {
		// Failed e-mails need no tables, so they are retried in safe mode too.
		$this->container->get( MailQueue::class )->retry_with( $this->container->get( Mailer::class ), time() );
		if ( $this->container->get( SafeMode::class )->is_active() ) {
			return;
		}
		$queue = $this->container->get( WebhookQueue::class );
		if ( $queue->count() > 0 ) {
			$processor = $this->container->get( PaymentProcessor::class );
			$result    = $queue->drain( static fn( NormalizedEvent $event ): string => $processor->process( $event ), time() );
			$this->container->get( Logger::class )->info( 'webhook', 'Queued notifications processed.', $result );
		}
		$this->container->get( OptionStore::class )->set( self::PENDING_OPTION, time(), false );
		$this->container->get( PendingPayments::class )->run();
	}

	/**
	 * Health of the pending-payments task for the system status.
	 *
	 * @param int|false $next     Next scheduled run.
	 * @param int       $last_run Last run, 0 = never.
	 * @param int       $interval Interval in seconds.
	 * @param int       $now      Unix time.
	 * @return array{0: string, 1: string}
	 */
	public static function pending_health( int|false $next, int $last_run, int $interval, int $now ): array {
		if ( false === $next ) {
			return array( 'warning', __( 'The task that checks pending payments is not scheduled. Deactivate and activate the plugin.', 'donate-cz' ) );
		}
		$late = max( 1800, 3 * $interval );
		if ( $next < $now - $late || ( $last_run > 0 && $last_run < $now - $late - $interval ) ) {
			return array( 'warning', __( 'WP-Cron is late, so payments that are only confirmed by a status query (GP webpay, ČSOB) are recorded late. Set up a system cron job (GATEWAYS.md).', 'donate-cz' ) );
		}
		if ( 0 === $last_run ) {
			return array( 'ok', __( 'Scheduled, not run yet.', 'donate-cz' ) );
		}
		/* translators: %s: date and time. */
		return array( 'ok', sprintf( __( 'Last run: %s', 'donate-cz' ), (string) wp_date( 'j. n. Y H:i', $last_run ) ) );
	}

	/**
	 * Health of the hourly renewal task for the system status (owner
	 * decision, OPEN-QUESTIONS 59): monthly GoPay payments are charged only
	 * when WP-Cron runs.
	 *
	 * @param int|false $next     Next scheduled run (wp_next_scheduled()).
	 * @param int       $last_run Last run, 0 = never.
	 * @param bool      $disabled Whether DISABLE_WP_CRON is set.
	 * @param int       $now      Unix time.
	 * @return array{0: string, 1: string} Status (ok, warning) and message.
	 */
	public static function renewals_health( int|false $next, int $last_run, bool $disabled, int $now ): array {
		if ( false === $next ) {
			return array( 'warning', __( 'The hourly task that charges monthly payments is not scheduled. Deactivate and activate the plugin.', 'donate-cz' ) );
		}
		$late = $next < $now - self::RENEWALS_LATE || ( $last_run > 0 && $last_run < $now - self::RENEWALS_LATE - HOUR_IN_SECONDS );
		if ( $late ) {
			$message = __( 'WP-Cron is late, so monthly payments the plugin charges itself (GoPay) are delayed. Set up a system cron job as described in the plugin documentation (GATEWAYS.md).', 'donate-cz' );
			if ( $disabled ) {
				$message .= ' ' . __( 'DISABLE_WP_CRON is set, but the system cron job does not seem to run.', 'donate-cz' );
			}
			return array( 'warning', $message );
		}
		if ( 0 === $last_run ) {
			return array( 'ok', __( 'Scheduled, not run yet.', 'donate-cz' ) );
		}
		/* translators: %s: date and time. */
		return array( 'ok', sprintf( __( 'Last run: %s', 'donate-cz' ), (string) wp_date( 'j. n. Y H:i', $last_run ) ) );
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
