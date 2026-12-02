<?php
/**
 * Campaign progress with caching.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Campaigns;

use DonateCZ\Domain\Campaign;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * Computes raised amount, donors, percentage and days left. Totals are cached
 * (spec 12.4) and the cache is dropped when a donation of the campaign
 * changes state.
 */
final class ProgressService {

	public const CACHE_TTL = 300;

	/**
	 * Constructor.
	 *
	 * @param DonationStore                      $store Donations.
	 * @param Mode                               $mode  Current payment mode (test totals never mix with live).
	 * @param \Closure(string): mixed|null       $cache_get Cache reader (null = no cache).
	 * @param \Closure(string, mixed): void|null $cache_set Cache writer.
	 */
	public function __construct(
		private DonationStore $store,
		private Mode $mode,
		private ?\Closure $cache_get = null,
		private ?\Closure $cache_set = null,
	) {
	}

	/**
	 * Builds the service with WordPress transients.
	 *
	 * @param DonationStore $store Donations.
	 * @param Mode          $mode  Mode.
	 */
	public static function with_transients( DonationStore $store, Mode $mode ): self {
		return new self(
			$store,
			$mode,
			static fn( string $key ): mixed => get_transient( $key ),
			static function ( string $key, mixed $value ): void {
				set_transient( $key, $value, self::CACHE_TTL );
			}
		);
	}

	/**
	 * Cache key of a campaign.
	 *
	 * @param int  $campaign_id Campaign.
	 * @param Mode $mode        Mode.
	 */
	public static function cache_key( int $campaign_id, Mode $mode ): string {
		return 'dcz_progress_' . $mode->value . '_' . $campaign_id;
	}

	/**
	 * Drops the cached totals of a campaign.
	 *
	 * @param int $campaign_id Campaign.
	 */
	public static function invalidate( int $campaign_id ): void {
		foreach ( Mode::cases() as $mode ) {
			delete_transient( self::cache_key( $campaign_id, $mode ) );
		}
	}

	/**
	 * Progress of a campaign.
	 *
	 * @param Campaign $campaign Campaign.
	 * @param int      $now      Unix time.
	 * @return array{raised: int, raised_formatted: string, donations: int, donors: int, goal_type: string, goal: int, goal_formatted: string, percent: int, days_left: int|null, status: string}
	 */
	public function progress( Campaign $campaign, int $now ): array {
		$totals = $this->totals( $campaign->id );
		$goal   = (int) $campaign->get( 'goal_value' );
		$type   = (string) $campaign->get( 'goal_type' );

		$current = 'donations_count' === $type ? $totals['count'] : $totals['amount'];
		$percent = 'none' === $type || $goal <= 0 ? 0 : (int) min( 100, floor( $current * 100 / $goal ) );

		return array(
			'raised'           => $totals['amount'],
			'raised_formatted' => Money::of( $totals['amount'] )->format(),
			'donations'        => $totals['count'],
			'donors'           => $totals['donors'],
			'goal_type'        => $type,
			'goal'             => $goal,
			'goal_formatted'   => 'amount' === $type ? Money::of( $goal )->format() : (string) $goal,
			'percent'          => $percent,
			'days_left'        => $campaign->days_left( $now ),
			'status'           => $campaign->effective_status( $now ),
		);
	}

	/**
	 * Cached totals.
	 *
	 * @param int $campaign_id Campaign.
	 * @return array{amount: int, count: int, donors: int}
	 */
	private function totals( int $campaign_id ): array {
		$key    = self::cache_key( $campaign_id, $this->mode );
		$cached = null !== $this->cache_get ? ( $this->cache_get )( $key ) : null;
		if ( is_array( $cached ) && isset( $cached['amount'], $cached['count'], $cached['donors'] ) ) {
			return array(
				'amount' => (int) $cached['amount'],
				'count'  => (int) $cached['count'],
				'donors' => (int) $cached['donors'],
			);
		}
		$totals = $this->store->campaign_totals( $campaign_id, $this->mode );
		if ( null !== $this->cache_set ) {
			( $this->cache_set )( $key, $totals );
		}
		return $totals;
	}
}
