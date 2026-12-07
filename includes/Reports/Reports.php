<?php
/**
 * Report figures with caching.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Reports;

defined( 'ABSPATH' ) || exit;

use DonateCZ\Core\OptionStore;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\TotalsScope;
use DonateCZ\Repositories\ReportStore;

/**
 * Builds the report of a period (spec 11) from aggregate queries. Results
 * are cached for an hour under a version number that every change of a
 * donation or a monthly donation raises, so a payment shows up at once.
 */
final class Reports {

	public const VERSION_OPTION = 'dcz_reports_version';

	public const CACHE_TTL = 3600;

	public const TOP = 10;

	/**
	 * Statuses that count as a failed attempt.
	 */
	public const FAILED = array( 'failed', 'cancelled', 'abandoned' );

	/**
	 * Constructor.
	 *
	 * @param ReportStore                        $store     Queries.
	 * @param OptionStore                        $options   Cache version.
	 * @param \Closure(string): mixed|null       $cache_get Cache reader.
	 * @param \Closure(string, mixed): void|null $cache_set Cache writer.
	 */
	public function __construct(
		private ReportStore $store,
		private OptionStore $options,
		private ?\Closure $cache_get = null,
		private ?\Closure $cache_set = null
	) {
	}

	/**
	 * Hooks the cache invalidation.
	 */
	public function register(): void {
		foreach ( array( 'dcz_donation_status_changed', 'dcz_donation_refunded', 'dcz_subscription_activated', 'dcz_subscription_cancelled', 'dcz_subscription_completed', 'dcz_subscription_amount_changed', 'dcz_donors_merged', 'dcz_donor_anonymized' ) as $hook ) {
			add_action( $hook, array( $this, 'invalidate' ), 10, 0 );
		}
	}

	/**
	 * Makes every cached report stale.
	 */
	public function invalidate(): void {
		$this->options->set( self::VERSION_OPTION, $this->version() + 1, false );
	}

	/**
	 * Current cache version.
	 */
	private function version(): int {
		$value = $this->options->get( self::VERSION_OPTION, 0 );
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * The report of a period, compared with the previous one.
	 *
	 * @param Period      $period Period.
	 * @param TotalsScope $scope  Which donations count.
	 * @return array<string, mixed>
	 */
	public function report( Period $period, TotalsScope $scope ): array {
		$key = 'dcz_report_' . $this->version() . '_' . $scope->key() . '_' . $period->preset . '_' . $period->key();
		if ( null !== $this->cache_get ) {
			$cached = ( $this->cache_get )( $key );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}
		$report = $this->build( $period, $scope );
		if ( null !== $this->cache_set ) {
			( $this->cache_set )( $key, $report );
		}
		return $report;
	}

	/**
	 * Computes the report.
	 *
	 * @param Period      $period Period.
	 * @param TotalsScope $scope  Which donations count.
	 * @return array<string, mixed>
	 */
	public function build( Period $period, TotalsScope $scope ): array {
		$from     = $period->utc_from();
		$to       = $period->utc_to();
		$previous = $period->previous();
		$summary  = $this->store->paid_summary( $from, $to, $scope );
		$before   = $this->store->paid_summary( $previous->utc_from(), $previous->utc_to(), $scope );
		$subs     = $this->store->subscriptions( $from, $to, $scope );
		$lifetime = $this->store->lifetime( $scope );

		$statuses = $this->store->created_statuses( $from, $to, $scope );
		$started  = 0;
		$paid     = 0;
		$failed   = array();
		foreach ( $statuses as $row ) {
			$started += $row['count'];
			if ( in_array( $row['status'], array( DonationStatus::Paid->value, DonationStatus::PartiallyRefunded->value, DonationStatus::Refunded->value ), true ) ) {
				$paid += $row['count'];
			}
			if ( in_array( $row['status'], self::FAILED, true ) ) {
				$failed[] = $row;
			}
		}
		usort( $failed, static fn( array $a, array $b ): int => array( $b['count'], $a['status'], $a['gateway'], $a['reason'] ) <=> array( $a['count'], $b['status'], $b['gateway'], $b['reason'] ) );

		$breakdowns = array();
		foreach ( ReportStore::DIMENSIONS as $dimension ) {
			$breakdowns[ $dimension ] = $this->store->breakdown( $dimension, $from, $to, $scope, self::TOP );
		}

		return array(
			'from'          => $period->label_days()[0],
			'to'            => $period->label_days()[1],
			'summary'       => $summary + array(
				'average' => self::average( $summary['sum'], $summary['count'] ),
				'median'  => $this->store->median( $from, $to, $scope ),
			),
			'previous'      => $before + array(
				'average' => self::average( $before['sum'], $before['count'] ),
				'from'    => $previous->label_days()[0],
				'to'      => $previous->label_days()[1],
			),
			'series'        => $this->series( $period, $scope ),
			'subscriptions' => $subs + array(
				'churn' => $subs['active_at_start'] > 0 ? round( 100 * $subs['cancelled'] / $subs['active_at_start'], 1 ) : null,
			),
			'donors'        => $this->store->donor_split( $from, $to, $scope ),
			'top_donors'    => $this->store->top_donors( $from, $to, $scope, self::TOP ),
			'lifetime'      => $lifetime + array( 'average' => self::average( $lifetime['sum'], $lifetime['donors'] ) ),
			'funnel'        => array(
				'started' => $started,
				'paid'    => $paid,
				'rate'    => $started > 0 ? round( 100 * $paid / $started, 1 ) : null,
			),
			'failed'        => $failed,
			'breakdowns'    => $breakdowns,
		);
	}

	/**
	 * Chart series in local days or months.
	 *
	 * @param Period      $period Period.
	 * @param TotalsScope $scope  Which donations count.
	 * @return array{unit: string, points: list<array{key: string, count: int, sum: int}>}
	 */
	private function series( Period $period, TotalsScope $scope ): array {
		$buckets = $period->buckets();
		$points  = array_fill_keys(
			$buckets['keys'],
			array(
				'count' => 0,
				'sum'   => 0,
			)
		);
		foreach ( $this->store->hourly( $period->utc_from(), $period->utc_to(), $scope ) as $hour ) {
			$key = $period->bucket_of( $hour['hour'], $buckets['unit'] );
			if ( isset( $points[ $key ] ) ) {
				$points[ $key ]['count'] += $hour['count'];
				$points[ $key ]['sum']   += $hour['sum'];
			}
		}
		$out = array();
		foreach ( $points as $key => $values ) {
			$out[] = array( 'key' => (string) $key ) + $values;
		}
		return array(
			'unit'   => $buckets['unit'],
			'points' => $out,
		);
	}

	/**
	 * Percentage change, null when the previous value is zero.
	 *
	 * @param int $now    Current value.
	 * @param int $before Previous value.
	 */
	public static function change( int $now, int $before ): ?float {
		return 0 === $before ? null : round( 100 * ( $now - $before ) / $before, 1 );
	}

	/**
	 * Rounded average.
	 *
	 * @param int $sum   Sum.
	 * @param int $count Count.
	 */
	public static function average( int $sum, int $count ): int {
		return 0 === $count ? 0 : (int) round( $sum / $count );
	}
}
