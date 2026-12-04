<?php
/**
 * Donor list for the administration and the export.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Repositories;

use DonateCZ\Core\Schema;

defined( 'ABSPATH' ) || exit;

/**
 * Filtered, sorted and paginated donors with lifetime figures (paid live
 * donations net of refunds). Filters and sorting are whitelisted before
 * any SQL is built; values go through $wpdb->prepare().
 */
final class DonorList {

	public const PER_PAGE = 20;

	public const STATUSES = array( 'active', 'restricted', 'anonymized' );

	/**
	 * Sortable columns: request key => SQL.
	 */
	public const SORTABLE = array(
		'name'    => 'p.last_name %1$s, p.first_name %1$s',
		'created' => 'p.created_at %1$s',
		'total'   => 'total %1$s',
		'last'    => 'last_paid %1$s',
	);

	/**
	 * Constructor.
	 *
	 * @param \wpdb $db Database.
	 */
	public function __construct( private \wpdb $db ) {
	}

	/**
	 * Validated filters from the request.
	 *
	 * @param array<string, mixed> $input Query parameters.
	 * @return array{status: string, tag: string, search: string, orderby: string, order: string, page: int, due: bool}
	 */
	public static function filters( array $input ): array {
		$string  = static fn( string $key ): string => isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? $input[ $key ] : '';
		$clean   = static fn( string $v, int $max ): string => mb_substr( trim( (string) preg_replace( '/[\x00-\x1F\x7F,]/u', '', $v ) ), 0, $max );
		$orderby = $string( 'orderby' );
		return array(
			'status'  => in_array( $string( 'status' ), self::STATUSES, true ) ? $string( 'status' ) : '',
			'tag'     => $clean( $string( 'tag' ), 40 ),
			'search'  => $clean( $string( 's' ), 100 ),
			'orderby' => isset( self::SORTABLE[ $orderby ] ) ? $orderby : 'created',
			'order'   => 'asc' === strtolower( $string( 'order' ) ) ? 'asc' : 'desc',
			'page'    => isset( $input['paged'] ) && is_scalar( $input['paged'] ) ? max( 1, min( 100000, (int) $input['paged'] ) ) : 1,
			'due'     => '1' === $string( 'due' ),
		);
	}

	/**
	 * WHERE clause with placeholders and its values.
	 *
	 * @param array{status: string, tag: string, search: string, orderby: string, order: string, page: int, due?: bool} $filters Filters.
	 * @param \Closure(string): string                                                                                  $like    Escapes a LIKE value.
	 * @return array{0: string, 1: list<string>}
	 */
	public static function where( array $filters, \Closure $like ): array {
		$sql    = array( '1=1' );
		$values = array();
		if ( '' !== $filters['status'] ) {
			$sql[]    = 'p.status = %s';
			$values[] = $filters['status'];
		}
		if ( ! empty( $filters['due'] ) ) {
			// Restricted donors whose receipt archiving period is over (OPEN-QUESTIONS 113).
			$sql[]    = "p.status = 'restricted' AND p.anonymize_after IS NOT NULL AND p.anonymize_after <= %s";
			$values[] = gmdate( 'Y-m-d H:i:s' );
		}
		if ( '' !== $filters['tag'] ) {
			$sql[]    = 'p.tags LIKE %s';
			$values[] = '%,' . $like( $filters['tag'] ) . ',%';
		}
		if ( '' !== $filters['search'] ) {
			$term     = '%' . $like( $filters['search'] ) . '%';
			$sql[]    = '(p.email LIKE %s OR p.first_name LIKE %s OR p.last_name LIKE %s OR p.company LIKE %s OR p.public_id = %s)';
			$values[] = $term;
			$values[] = $term;
			$values[] = $term;
			$values[] = $term;
			$values[] = $filters['search'];
		}
		return array( implode( ' AND ', $sql ), $values );
	}

	/**
	 * ORDER BY clause from whitelisted values only.
	 *
	 * @param array{orderby: string, order: string} $filters Filters.
	 */
	public static function order_by( array $filters ): string {
		$pattern = self::SORTABLE[ $filters['orderby'] ] ?? self::SORTABLE['created'];
		return sprintf( $pattern, 'asc' === $filters['order'] ? 'ASC' : 'DESC' ) . ', p.id DESC';
	}

	/**
	 * One page and the total count.
	 *
	 * @param array{status: string, tag: string, search: string, orderby: string, order: string, page: int, due?: bool} $filters Filters.
	 * @return array{rows: list<array<string, string|null>>, total: int}
	 */
	public function page( array $filters ): array {
		[ $from, $values ] = $this->from( $filters );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Whitelisted tables, columns and placeholders built by where().
		$count_sql = 'SELECT COUNT(*) ' . $from;
		$total     = (int) $this->db->get_var( array() === $values ? $count_sql : $this->db->prepare( $count_sql, $values ) );
		// phpcs:enable
		return array(
			'rows'  => $this->rows( $filters, ( $filters['page'] - 1 ) * self::PER_PAGE, self::PER_PAGE ),
			'total' => $total,
		);
	}

	/**
	 * Rows for a page or an export chunk.
	 *
	 * @param array{status: string, tag: string, search: string, orderby: string, order: string, page: int, due?: bool} $filters Filters.
	 * @param int                                                                                                       $offset  Offset.
	 * @param int                                                                                                       $limit   Limit.
	 * @return list<array<string, string|null>>
	 */
	public function rows( array $filters, int $offset, int $limit ): array {
		[ $from, $values ] = $this->from( $filters );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Whitelisted tables, columns and placeholders built by where().
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT p.id, p.public_id, p.email, p.first_name, p.last_name, p.company, p.ico, p.phone, p.street, p.city, p.zip, p.country, p.status, p.tags, p.marketing_consent, p.created_at, '
				. 'COALESCE(agg.n, 0) AS donations, COALESCE(agg.total, 0) AS total, agg.last_paid ' . $from
				. ' ORDER BY ' . self::order_by( $filters ) . ' LIMIT %d OFFSET %d',
				array_merge( $values, array( $limit, $offset ) )
			),
			ARRAY_A
		);
		// phpcs:enable
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * FROM … WHERE … with the lifetime aggregate.
	 *
	 * @param array{status: string, tag: string, search: string, orderby: string, order: string, page: int, due?: bool} $filters Filters.
	 * @return array{0: string, 1: list<string>}
	 */
	private function from( array $filters ): array {
		$donors             = Schema::table( $this->db->prefix, 'donors' );
		$donations          = Schema::table( $this->db->prefix, 'donations' );
		[ $where, $values ] = self::where( $filters, fn( string $v ): string => $this->db->esc_like( $v ) );
		$agg                = "SELECT donor_id, COUNT(*) AS n, SUM(amount + fee_covered_amount - refunded_amount) AS total, MAX(paid_at) AS last_paid FROM {$donations} WHERE status IN ('paid','partially_refunded') AND mode = 'live' AND currency = 'CZK' GROUP BY donor_id";
		return array( "FROM {$donors} p LEFT JOIN ({$agg}) agg ON agg.donor_id = p.id WHERE {$where}", $values );
	}
}
