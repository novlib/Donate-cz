<?php
/**
 * Donation list for the administration.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Repositories;

use DonateCZ\Core\Schema;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;

defined( 'ABSPATH' ) || exit;

/**
 * Filtered, sorted and paginated donations.
 *
 * Filters and sorting are whitelisted before any SQL is built; values go
 * through $wpdb->prepare() (spec 23.1, SQL injection).
 */
final class DonationList {

	public const PER_PAGE = 20;

	/**
	 * Sortable columns: request key => SQL column.
	 */
	public const SORTABLE = array(
		'date'   => 'd.created_at',
		'amount' => 'd.amount',
		'status' => 'd.status',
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
	 * The mode is never taken from the request: the list shows the donations
	 * of the site's payment mode only (TotalsScope, OPEN-QUESTIONS 180).
	 *
	 * @param array<string, mixed> $input Query parameters.
	 * @param Mode                 $site  Payment mode of the site.
	 * @return array{status: string, mode: string, campaign: int, search: string, orderby: string, order: string, page: int}
	 */
	public static function filters( array $input, Mode $site ): array {
		$string  = static fn( string $key ): string => isset( $input[ $key ] ) && is_string( $input[ $key ] ) ? $input[ $key ] : '';
		$status  = $string( 'status' );
		$orderby = $string( 'orderby' );
		$search  = (string) preg_replace( '/[\x00-\x1F\x7F]/u', '', $string( 's' ) );
		return array(
			'status'   => null !== DonationStatus::tryFrom( $status ) ? $status : '',
			'mode'     => $site->value,
			'campaign' => isset( $input['campaign'] ) && is_scalar( $input['campaign'] ) ? max( 0, (int) $input['campaign'] ) : 0,
			'search'   => mb_substr( trim( $search ), 0, 100 ),
			'orderby'  => isset( self::SORTABLE[ $orderby ] ) ? $orderby : 'date',
			'order'    => 'asc' === strtolower( $string( 'order' ) ) ? 'asc' : 'desc',
			'page'     => isset( $input['paged'] ) && is_scalar( $input['paged'] ) ? max( 1, min( 100000, (int) $input['paged'] ) ) : 1,
		);
	}

	/**
	 * WHERE clause with placeholders and its values.
	 *
	 * @param array{status: string, mode: string, campaign: int, search: string, orderby: string, order: string, page: int} $filters Filters.
	 * @param \Closure(string): string                                                                                      $like    Escapes a LIKE value.
	 * @return array{0: string, 1: list<int|string>}
	 */
	public static function where( array $filters, \Closure $like ): array {
		$sql    = array( '1=1' );
		$values = array();
		if ( '' !== $filters['status'] ) {
			$sql[]    = 'd.status = %s';
			$values[] = $filters['status'];
		}
		if ( '' !== $filters['mode'] ) {
			$sql[]    = 'd.mode = %s';
			$values[] = $filters['mode'];
		}
		if ( $filters['campaign'] > 0 ) {
			$sql[]    = 'd.campaign_id = %d';
			$values[] = $filters['campaign'];
		}
		if ( '' !== $filters['search'] ) {
			$term     = '%' . $like( $filters['search'] ) . '%';
			$sql[]    = '(dn.email LIKE %s OR dn.first_name LIKE %s OR dn.last_name LIKE %s OR d.public_id = %s OR d.variable_symbol = %s)';
			$values[] = $term;
			$values[] = $term;
			$values[] = $term;
			$values[] = $filters['search'];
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
		$column = self::SORTABLE[ $filters['orderby'] ] ?? self::SORTABLE['date'];
		return $column . ( 'asc' === $filters['order'] ? ' ASC' : ' DESC' ) . ', d.id DESC';
	}

	/**
	 * One page of rows and the total count.
	 *
	 * @param array{status: string, mode: string, campaign: int, search: string, orderby: string, order: string, page: int} $filters Filters.
	 * @return array{rows: list<array<string, string|null>>, total: int}
	 */
	public function page( array $filters ): array {
		$donations          = Schema::table( $this->db->prefix, 'donations' );
		$donors             = Schema::table( $this->db->prefix, 'donors' );
		[ $where, $values ] = self::where( $filters, fn( string $v ): string => $this->db->esc_like( $v ) );
		$from               = "FROM {$donations} d LEFT JOIN {$donors} dn ON dn.id = d.donor_id WHERE {$where}";

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Whitelisted tables, columns and placeholders built by where().
		$count_sql = 'SELECT COUNT(*) ' . $from;
		$total     = (int) $this->db->get_var( array() === $values ? $count_sql : $this->db->prepare( $count_sql, $values ) );
		$rows      = $this->db->get_results(
			$this->db->prepare(
				'SELECT d.id, d.public_id, d.campaign_id, d.amount, d.fee_covered_amount, d.currency, d.status, d.gateway, d.gateway_method, d.mode, d.created_at, d.paid_at, d.refunded_amount, d.is_anonymous, dn.email, dn.first_name, dn.last_name '
				. $from . ' ORDER BY ' . self::order_by( $filters ) . ' LIMIT %d OFFSET %d',
				array_merge( $values, array( self::PER_PAGE, ( $filters['page'] - 1 ) * self::PER_PAGE ) )
			),
			ARRAY_A
		);
		// phpcs:enable

		return array(
			'rows'  => is_array( $rows ) ? $rows : array(),
			'total' => $total,
		);
	}

	/**
	 * Rows for an export chunk (more columns than the list).
	 *
	 * @param array{status: string, mode: string, campaign: int, search: string, orderby: string, order: string, page: int} $filters Filters.
	 * @param int                                                                                                           $offset  Offset.
	 * @param int                                                                                                           $limit   Limit.
	 * @return list<array<string, string|null>>
	 */
	public function export_rows( array $filters, int $offset, int $limit ): array {
		$donations          = Schema::table( $this->db->prefix, 'donations' );
		$donors             = Schema::table( $this->db->prefix, 'donors' );
		[ $where, $values ] = self::where( $filters, fn( string $v ): string => $this->db->esc_like( $v ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Whitelisted tables, columns and placeholders built by where().
		$rows = $this->db->get_results(
			$this->db->prepare(
				'SELECT d.public_id, d.campaign_id, d.amount, d.fee_covered_amount, d.refunded_amount, d.currency, d.status, d.type, d.gateway, d.gateway_method, d.variable_symbol, d.mode, d.is_anonymous, d.tax_receipt_requested, d.created_at, d.paid_at, d.form_fields, dn.email, dn.first_name, dn.last_name, dn.company '
				. "FROM {$donations} d LEFT JOIN {$donors} dn ON dn.id = d.donor_id WHERE {$where} ORDER BY " . self::order_by( $filters ) . ' LIMIT %d OFFSET %d',
				array_merge( $values, array( $limit, $offset ) )
			),
			ARRAY_A
		);
		// phpcs:enable
		return is_array( $rows ) ? $rows : array();
	}
}
