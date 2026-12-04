<?php
/**
 * Aggregate queries for reports.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Repositories;

use DonateCZ\Domain\Mode;

defined( 'ABSPATH' ) || exit;

/**
 * Every figure counts paid and partially refunded donations in CZK of one
 * mode by their payment time, net of refunds (amount + covered fee −
 * refunded). Times are UTC, ranges half-open [from, to).
 */
interface ReportStore {

	public const DIMENSIONS = array( 'campaign', 'gateway', 'method', 'page', 'utm_source', 'utm_campaign' );

	/**
	 * Totals of the period.
	 *
	 * @param string $from From.
	 * @param string $to   To.
	 * @param Mode   $mode Mode.
	 * @return array{count: int, sum: int, donors: int, one_time_count: int, one_time_sum: int, recurring_count: int, recurring_sum: int}
	 */
	public function paid_summary( string $from, string $to, Mode $mode ): array;

	/**
	 * Median net donation (0 without donations).
	 *
	 * @param string $from From.
	 * @param string $to   To.
	 * @param Mode   $mode Mode.
	 */
	public function median( string $from, string $to, Mode $mode ): int;

	/**
	 * Totals per UTC hour ("Y-m-d H:00:00").
	 *
	 * @param string $from From.
	 * @param string $to   To.
	 * @param Mode   $mode Mode.
	 * @return list<array{hour: string, count: int, sum: int}>
	 */
	public function hourly( string $from, string $to, Mode $mode ): array;

	/**
	 * Totals by a dimension, largest first.
	 *
	 * @param string $dimension One of DIMENSIONS.
	 * @param string $from      From.
	 * @param string $to        To.
	 * @param Mode   $mode      Mode.
	 * @param int    $limit     Rows.
	 * @return list<array{key: string, count: int, sum: int}>
	 */
	public function breakdown( string $dimension, string $from, string $to, Mode $mode, int $limit ): array;

	/**
	 * New donors (first paid donation in the period) and returning donors.
	 *
	 * @param string $from From.
	 * @param string $to   To.
	 * @param Mode   $mode Mode.
	 * @return array{new_donors: int, new_sum: int, returning_donors: int, returning_sum: int}
	 */
	public function donor_split( string $from, string $to, Mode $mode ): array;

	/**
	 * Donors who gave most in the period.
	 *
	 * @param string $from  From.
	 * @param string $to    To.
	 * @param Mode   $mode  Mode.
	 * @param int    $limit Rows.
	 * @return list<array{donor_id: int, count: int, sum: int}>
	 */
	public function top_donors( string $from, string $to, Mode $mode, int $limit ): array;

	/**
	 * Donations created in the period by status, gateway and failure
	 * reason (any currency).
	 *
	 * @param string $from From.
	 * @param string $to   To.
	 * @param Mode   $mode Mode.
	 * @return list<array{status: string, gateway: string, reason: string, count: int}>
	 */
	public function created_statuses( string $from, string $to, Mode $mode ): array;

	/**
	 * Monthly donations: active now with MRR, new, cancelled and active at
	 * the start of the period.
	 *
	 * @param string $from From.
	 * @param string $to   To.
	 * @param Mode   $mode Mode.
	 * @return array{active: int, mrr: int, new: int, cancelled: int, active_at_start: int}
	 */
	public function subscriptions( string $from, string $to, Mode $mode ): array;

	/**
	 * All-time donors and their total.
	 *
	 * @param Mode $mode Mode.
	 * @return array{donors: int, sum: int}
	 */
	public function lifetime( Mode $mode ): array;

	/**
	 * Donations in a status (any time).
	 *
	 * @param string $status Status.
	 * @param Mode   $mode   Mode.
	 */
	public function count_status( string $status, Mode $mode ): int;
}
