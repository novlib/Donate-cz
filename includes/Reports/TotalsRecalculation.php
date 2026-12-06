<?php
/**
 * One-off recalculation of cached totals.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Reports;

use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Core\Container;
use DonateCZ\Domain\Campaign;
use DonateCZ\Repositories\DonorStore;

defined( 'ABSPATH' ) || exit;

/**
 * The totals of the administration are counted from the donations
 * (TotalsScope), so only caches can be out of date: cached reports and
 * Dashboard figures, the cached public campaign progress and the donor
 * summary columns kept for older code. This clears and rebuilds them;
 * it runs after every plugin update and from Tools, System status.
 */
final class TotalsRecalculation {

	/**
	 * The admin-post action of the button in Tools.
	 */
	public const ACTION = 'dcz_recalculate_totals';

	/**
	 * Constructor.
	 *
	 * @param \Closure(): void       $reports   Drops cached reports.
	 * @param \Closure(): list<int>  $campaigns IDs of all campaigns.
	 * @param \Closure(int): void    $progress  Drops the cached progress of a campaign.
	 * @param \Closure(): DonorStore $donors    Donor store.
	 */
	public function __construct(
		private \Closure $reports,
		private \Closure $campaigns,
		private \Closure $progress,
		private \Closure $donors,
	) {
	}

	/**
	 * Built from the container.
	 *
	 * @param Container $c Container.
	 */
	public static function for_container( Container $c ): self {
		return new self(
			static function () use ( $c ): void {
				$c->get( Reports::class )->invalidate();
			},
			static function (): array {
				global $wpdb;
				$ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", Campaign::POST_TYPE ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Every campaign, any status, once per update.
				return array_values( array_map( 'intval', is_array( $ids ) ? $ids : array() ) );
			},
			static function ( int $id ): void {
				ProgressService::invalidate( $id );
			},
			static fn(): DonorStore => $c->get( DonorStore::class ),
		);
	}

	/**
	 * Clears the caches and refreshes the stored donor summaries.
	 *
	 * @return int Campaigns whose cached progress was dropped.
	 */
	public function run(): int {
		( $this->reports )();
		$ids = ( $this->campaigns )();
		foreach ( $ids as $id ) {
			( $this->progress )( $id );
		}
		( $this->donors )()->refresh_summary();
		return count( $ids );
	}
}
