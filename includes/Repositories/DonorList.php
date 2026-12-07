<?php
/**
 * Donor list for the administration and the export.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Repositories;

use DonateCZ\Core\Schema;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\TotalsScope;

defined( 'ABSPATH' ) || exit;

/**
 * Filtered, sorted and paginated donors with lifetime figures counted from
 * the donations by the rule of TotalsScope (the same as the donor detail,
 * Dashboard and Reports). Filters and sorting are whitelisted before any
 * SQL is built; values go through $wpdb->prepare().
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
	 * @param Mode                 $site  Payment mode of the site (default of "Include test donations").
	 * @return array{status: string, tag: string, search: string, orderby: string, order: string, page: int, due: bool, test: string}
	 */
	public static function filters( array $input, Mode $site = Mode::Live ): array {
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
			'test'    => TotalsScope::from_input( $input[ TotalsScope::QUERY_ARG ] ?? null, $site )->include_test ? '1' : '0',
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
		[ $from, $values ] = $this->from( $filters, true );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery -- Whitelisted tables, columns and placeholders built by where().
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT p.id, p.public_id, p.email, p.first_name, p.last_name, p.company, p.ico, p.phone, p.street, p.city, p.zip, p.country, p.status, p.tags, p.marketing_consent, p.created_at, '
				. 'COALESCE(s.n, 0) AS donations, COALESCE(s.total, 0) AS total, s.last_paid AS last_paid, COALESCE(s.test_n, 0) AS test_donations ' . $from
				. ' ORDER BY ' . self::order_by( $filters ) . ' LIMIT %d OFFSET %d',
				array_merge( $values, array( $limit, $offset ) )
			),
			ARRAY_A
		);
		// phpcs:enable
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Which donations count for a list.
	 *
	 * @param array{test?: string} $filters Filters.
	 */
	public static function scope( array $filters ): TotalsScope {
		return '1' === ( $filters['test'] ?? '0' ) ? TotalsScope::with_test() : TotalsScope::live();
	}

	/**
	 * Counted totals per donor, joined as "s" (fixed SQL of TotalsScope).
	 *
	 * @param array{test?: string} $filters Filters.
	 */
	private function totals_join( array $filters ): string {
		$donations = Schema::table( $this->db->prefix, 'donations' );
		$net       = TotalsScope::net_sql();
		return "LEFT JOIN (SELECT donor_id, COUNT(*) AS n, SUM({$net}) AS total, MAX(paid_at) AS last_paid, SUM(CASE WHEN mode = 'test' THEN 1 ELSE 0 END) AS test_n FROM {$donations} WHERE "
			. self::scope( $filters )->where_sql() . ' AND donor_id IS NOT NULL GROUP BY donor_id) s ON s.donor_id = p.id';
	}

	/**
	 * FROM … WHERE … of the donors (the totals are joined in rows()).
	 *
	 * @param array{status: string, tag: string, search: string, orderby: string, order: string, page: int, due?: bool, test?: string} $filters     Filters.
	 * @param bool                                                                                                                     $with_totals Join the counted totals.
	 * @return array{0: string, 1: list<string>}
	 */
	private function from( array $filters, bool $with_totals = false ): array {
		$donors             = Schema::table( $this->db->prefix, 'donors' );
		[ $where, $values ] = self::where( $filters, fn( string $v ): string => $this->db->esc_like( $v ) );
		$join               = $with_totals ? ' ' . $this->totals_join( $filters ) : '';
		return array( "FROM {$donors} p{$join} WHERE {$where}", $values );
	}
}
