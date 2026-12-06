<?php
/**
 * Report queries over the donation tables.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Repositories;

use DonateCZ\Core\Schema;
use DonateCZ\Domain\TotalsScope;

defined( 'ABSPATH' ) || exit;

/**
 * Aggregations in SQL on indexed columns (mode, paid_at; status,
 * created_at); only table names and whitelisted columns are interpolated,
 * every value goes through $wpdb->prepare().
 *
 * phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Whitelisted table and column names.
 */
final class WpdbReportStore implements ReportStore {

	/**
	 * Grouped columns.
	 */
	private const COLUMNS = array(
		'campaign' => 'campaign_id',
		'gateway'  => 'gateway',
		'method'   => 'gateway_method',
		'page'     => 'source_page_id',
	);

	/**
	 * Constructor.
	 *
	 * @param \wpdb $db Database.
	 */
	public function __construct( private \wpdb $db ) {
	}

	/**
	 * Donations table.
	 */
	private function donations(): string {
		return Schema::table( $this->db->prefix, 'donations' );
	}

	/**
	 * WHERE of counted donations paid in a period (placeholders: from, to).
	 *
	 * @param TotalsScope $scope Which donations count.
	 */
	private static function paid( TotalsScope $scope ): string {
		return $scope->where_sql() . ' AND paid_at >= %s AND paid_at < %s';
	}

	/**
	 * Totals of the period.
	 *
	 * @param string      $from From.
	 * @param string      $to   To.
	 * @param TotalsScope $scope Which donations count.
	 * @return array{count: int, sum: int, donors: int, one_time_count: int, one_time_sum: int, recurring_count: int, recurring_sum: int, test_count: int}
	 */
	public function paid_summary( string $from, string $to, TotalsScope $scope ): array {
		$net = TotalsScope::net_sql();
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT COUNT(*) AS n, COALESCE(SUM({$net}), 0) AS total, COUNT(DISTINCT donor_id) AS donors,
				SUM(CASE WHEN type = 'one_time' THEN 1 ELSE 0 END) AS one_n, SUM(CASE WHEN mode = 'test' THEN 1 ELSE 0 END) AS test_n, SUM(CASE WHEN mode = 'test' THEN 1 ELSE 0 END) AS test_n, COALESCE(SUM(CASE WHEN type = 'one_time' THEN {$net} ELSE 0 END), 0) AS one_total
				FROM {$this->donations()} WHERE " . self::paid( $scope ),
				$from,
				$to
			),
			ARRAY_A
		);
		$row = is_array( $row ) ? $row : array();
		$n   = (int) ( $row['n'] ?? 0 );
		$sum = (int) ( $row['total'] ?? 0 );
		$one = (int) ( $row['one_n'] ?? 0 );
		$ots = (int) ( $row['one_total'] ?? 0 );
		return array(
			'count'           => $n,
			'sum'             => $sum,
			'donors'          => (int) ( $row['donors'] ?? 0 ),
			'one_time_count'  => $one,
			'one_time_sum'    => $ots,
			'recurring_count' => $n - $one,
			'recurring_sum'   => $sum - $ots,
			'test_count'      => (int) ( $row['test_n'] ?? 0 ),
		);
	}

	/**
	 * Median net donation.
	 *
	 * @param string      $from From.
	 * @param string      $to   To.
	 * @param TotalsScope $scope Which donations count.
	 */
	public function median( string $from, string $to, TotalsScope $scope ): int {
		$n = (int) $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM {$this->donations()} WHERE " . self::paid( $scope ), $from, $to ) );
		if ( 0 === $n ) {
			return 0;
		}
		$net    = TotalsScope::net_sql();
		$values = $this->db->get_col(
			$this->db->prepare(
				"SELECT {$net} AS v FROM {$this->donations()} WHERE " . self::paid( $scope ) . ' ORDER BY v ASC LIMIT %d OFFSET %d',
				$from,
				$to,
				0 === $n % 2 ? 2 : 1,
				intdiv( $n - 1, 2 )
			)
		);
		return self::middle( array_map( 'intval', $values ) );
	}

	/**
	 * The median from the one or two middle values.
	 *
	 * @param array<int> $values Middle values.
	 */
	public static function middle( array $values ): int {
		$values = array_values( $values );
		return match ( count( $values ) ) {
			0       => 0,
			1       => $values[0],
			default => (int) round( ( $values[0] + $values[1] ) / 2 ),
		};
	}

	/**
	 * Totals per UTC hour.
	 *
	 * @param string      $from From.
	 * @param string      $to   To.
	 * @param TotalsScope $scope Which donations count.
	 * @return list<array{hour: string, count: int, sum: int}>
	 */
	public function hourly( string $from, string $to, TotalsScope $scope ): array {
		$net  = TotalsScope::net_sql();
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT DATE_FORMAT(paid_at, '%%Y-%%m-%%d %%H:00:00') AS h, COUNT(*) AS n, SUM({$net}) AS total FROM {$this->donations()} WHERE " . self::paid( $scope ) . ' GROUP BY h ORDER BY h',
				$from,
				$to
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'hour'  => (string) $row['h'],
				'count' => (int) $row['n'],
				'sum'   => (int) $row['total'],
			);
		}
		return $out;
	}

	/**
	 * Totals by a dimension.
	 *
	 * @param string      $dimension Dimension.
	 * @param string      $from      From.
	 * @param string      $to        To.
	 * @param TotalsScope $scope Which donations count.
	 * @param int         $limit     Rows.
	 * @return list<array{key: string, count: int, sum: int}>
	 */
	public function breakdown( string $dimension, string $from, string $to, TotalsScope $scope, int $limit ): array {
		$net = TotalsScope::net_sql();
		if ( str_starts_with( $dimension, 'utm_' ) && in_array( $dimension, self::DIMENSIONS, true ) ) {
			// UTM is a JSON column: group the raw values, then by the key in PHP.
			$rows    = $this->db->get_results(
				$this->db->prepare( "SELECT utm AS k, COUNT(*) AS n, SUM({$net}) AS total FROM {$this->donations()} WHERE " . self::paid( $scope ) . ' GROUP BY utm', $from, $to ),
				ARRAY_A
			);
			$grouped = array();
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$key                      = self::utm_value( null === $row['k'] ? null : (string) $row['k'], $dimension );
				$grouped[ $key ]['count'] = ( $grouped[ $key ]['count'] ?? 0 ) + (int) $row['n'];
				$grouped[ $key ]['sum']   = ( $grouped[ $key ]['sum'] ?? 0 ) + (int) $row['total'];
			}
			return self::top( $grouped, $limit );
		}
		$column = self::COLUMNS[ $dimension ] ?? 'campaign_id';
		$rows   = $this->db->get_results(
			$this->db->prepare(
				"SELECT COALESCE({$column}, '') AS k, COUNT(*) AS n, SUM({$net}) AS total FROM {$this->donations()} WHERE " . self::paid( $scope ) . ' GROUP BY k ORDER BY total DESC LIMIT %d',
				$from,
				$to,
				$limit
			),
			ARRAY_A
		);
		$out    = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'key'   => (string) $row['k'],
				'count' => (int) $row['n'],
				'sum'   => (int) $row['total'],
			);
		}
		return $out;
	}

	/**
	 * A UTM value from the stored JSON ('' when missing).
	 *
	 * @param string|null $json Stored column.
	 * @param string      $key  utm_source or utm_campaign.
	 */
	public static function utm_value( ?string $json, string $key ): string {
		$data = null === $json || '' === $json ? null : json_decode( $json, true );
		return is_array( $data ) && is_string( $data[ $key ] ?? null ) ? mb_substr( $data[ $key ], 0, 100 ) : '';
	}

	/**
	 * Largest groups first.
	 *
	 * @param array<string, array{count?: int, sum?: int}> $grouped Groups.
	 * @param int                                          $limit   Rows.
	 * @return list<array{key: string, count: int, sum: int}>
	 */
	public static function top( array $grouped, int $limit ): array {
		$out = array();
		foreach ( $grouped as $key => $values ) {
			$out[] = array(
				'key'   => (string) $key,
				'count' => (int) ( $values['count'] ?? 0 ),
				'sum'   => (int) ( $values['sum'] ?? 0 ),
			);
		}
		usort( $out, static fn( array $a, array $b ): int => array( $b['sum'], $a['key'] ) <=> array( $a['sum'], $b['key'] ) );
		return array_slice( $out, 0, $limit );
	}

	/**
	 * New and returning donors.
	 *
	 * @param string      $from From.
	 * @param string      $to   To.
	 * @param TotalsScope $scope Which donations count.
	 * @return array{new_donors: int, new_sum: int, returning_donors: int, returning_sum: int}
	 */
	public function donor_split( string $from, string $to, TotalsScope $scope ): array {
		$net = TotalsScope::net_sql();
		$t   = $this->donations();
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT SUM(CASE WHEN f.first_paid >= %s THEN 1 ELSE 0 END) AS new_n, SUM(CASE WHEN f.first_paid >= %s THEN p.total ELSE 0 END) AS new_total,
				SUM(CASE WHEN f.first_paid < %s THEN 1 ELSE 0 END) AS ret_n, SUM(CASE WHEN f.first_paid < %s THEN p.total ELSE 0 END) AS ret_total
				FROM (SELECT donor_id, SUM({$net}) AS total FROM {$t} WHERE " . self::paid( $scope ) . " GROUP BY donor_id) p
				JOIN (SELECT donor_id, MIN(paid_at) AS first_paid FROM {$t} WHERE " . $scope->where_sql() . ' GROUP BY donor_id) f ON f.donor_id = p.donor_id',
				$from,
				$from,
				$from,
				$from,
				$from,
				$to
			),
			ARRAY_A
		);
		$row = is_array( $row ) ? $row : array();
		return array(
			'new_donors'       => (int) ( $row['new_n'] ?? 0 ),
			'new_sum'          => (int) ( $row['new_total'] ?? 0 ),
			'returning_donors' => (int) ( $row['ret_n'] ?? 0 ),
			'returning_sum'    => (int) ( $row['ret_total'] ?? 0 ),
		);
	}

	/**
	 * Top donors.
	 *
	 * @param string      $from  From.
	 * @param string      $to    To.
	 * @param TotalsScope $scope Which donations count.
	 * @param int         $limit Rows.
	 * @return list<array{donor_id: int, count: int, sum: int}>
	 */
	public function top_donors( string $from, string $to, TotalsScope $scope, int $limit ): array {
		$net  = TotalsScope::net_sql();
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT donor_id, COUNT(*) AS n, SUM({$net}) AS total FROM {$this->donations()} WHERE donor_id IS NOT NULL AND " . self::paid( $scope ) . ' GROUP BY donor_id ORDER BY total DESC, donor_id ASC LIMIT %d',
				$from,
				$to,
				$limit
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'donor_id' => (int) $row['donor_id'],
				'count'    => (int) $row['n'],
				'sum'      => (int) $row['total'],
			);
		}
		return $out;
	}

	/**
	 * Created donations by status and gateway.
	 *
	 * @param string      $from From.
	 * @param string      $to   To.
	 * @param TotalsScope $scope Which donations count.
	 * @return list<array{status: string, gateway: string, reason: string, count: int}>
	 */
	public function created_statuses( string $from, string $to, TotalsScope $scope ): array {
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT status, gateway, failure_code, COUNT(*) AS n FROM {$this->donations()} WHERE " . $scope->mode_sql() . " AND created_at >= %s AND created_at < %s AND type <> 'recurring_renewal' GROUP BY status, gateway, failure_code",
				$from,
				$to
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'status'  => (string) $row['status'],
				'gateway' => (string) $row['gateway'],
				'reason'  => (string) $row['failure_code'],
				'count'   => (int) $row['n'],
			);
		}
		return $out;
	}

	/**
	 * Monthly donation figures.
	 *
	 * @param string      $from From.
	 * @param string      $to   To.
	 * @param TotalsScope $scope Which donations count.
	 * @return array{active: int, mrr: int, new: int, cancelled: int, active_at_start: int}
	 */
	public function subscriptions( string $from, string $to, TotalsScope $scope ): array {
		$t   = Schema::table( $this->db->prefix, 'subscriptions' );
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT SUM(CASE WHEN status IN ('active','past_due') THEN 1 ELSE 0 END) AS active_n,
				COALESCE(SUM(CASE WHEN status IN ('active','past_due') AND currency = 'CZK' THEN amount ELSE 0 END), 0) AS mrr,
				SUM(CASE WHEN status <> 'pending' AND created_at >= %s AND created_at < %s THEN 1 ELSE 0 END) AS new_n,
				SUM(CASE WHEN cancelled_at >= %s AND cancelled_at < %s THEN 1 ELSE 0 END) AS cancelled_n,
				SUM(CASE WHEN status <> 'pending' AND created_at < %s AND (cancelled_at IS NULL OR cancelled_at >= %s) THEN 1 ELSE 0 END) AS start_n
				FROM {$t} WHERE " . $scope->mode_sql(),
				$from,
				$to,
				$from,
				$to,
				$from,
				$from
			),
			ARRAY_A
		);
		$row = is_array( $row ) ? $row : array();
		return array(
			'active'          => (int) ( $row['active_n'] ?? 0 ),
			'mrr'             => (int) ( $row['mrr'] ?? 0 ),
			'new'             => (int) ( $row['new_n'] ?? 0 ),
			'cancelled'       => (int) ( $row['cancelled_n'] ?? 0 ),
			'active_at_start' => (int) ( $row['start_n'] ?? 0 ),
		);
	}

	/**
	 * All-time totals.
	 *
	 * @param TotalsScope $scope Which donations count.
	 * @return array{donors: int, sum: int}
	 */
	public function lifetime( TotalsScope $scope ): array {
		$net = TotalsScope::net_sql();
		$row = $this->db->get_row(
			"SELECT COUNT(DISTINCT donor_id) AS donors, COALESCE(SUM({$net}), 0) AS total FROM {$this->donations()} WHERE " . $scope->where_sql(),
			ARRAY_A
		);
		return array(
			'donors' => (int) ( is_array( $row ) ? $row['donors'] : 0 ),
			'sum'    => (int) ( is_array( $row ) ? $row['total'] : 0 ),
		);
	}

	/**
	 * Donations in a status.
	 *
	 * @param string      $status Status.
	 * @param TotalsScope $scope Which donations count.
	 */
	public function count_status( string $status, TotalsScope $scope ): int {
		return (int) $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM {$this->donations()} WHERE status = %s AND " . $scope->mode_sql(), $status ) );
	}
}
