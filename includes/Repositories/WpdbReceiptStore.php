<?php
/**
 * Receipts in the WordPress database.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Repositories;

use DonateCZ\Core\Schema;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Receipt;
use DonateCZ\Receipts\ReceiptNumberTaken;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom tables with whitelisted names; every value goes through prepare().

/**
 * ReceiptStore over $wpdb.
 */
final class WpdbReceiptStore implements ReceiptStore {

	/**
	 * Donation states that count as given money.
	 */
	private const PAID = "'paid','partially_refunded'";

	/**
	 * Constructor.
	 *
	 * @param \wpdb $db Database.
	 */
	public function __construct( private \wpdb $db ) {
	}

	/**
	 * Table name.
	 *
	 * @param string $name Short name.
	 */
	private function t( string $name ): string {
		return Schema::table( $this->db->prefix, $name );
	}

	/**
	 * Inserts a receipt.
	 *
	 * @param Receipt $receipt Receipt.
	 * @throws ReceiptNumberTaken When the number or sequence exists.
	 * @throws \RuntimeException On another database error.
	 */
	public function insert( Receipt $receipt ): int {
		$suppress = $this->db->suppress_errors( true );
		$ok       = $this->db->insert( $this->t( 'receipts' ), $receipt->to_row() );
		$this->db->suppress_errors( $suppress );
		if ( false === $ok ) {
			if ( str_contains( (string) $this->db->last_error, 'Duplicate' ) ) {
				throw new ReceiptNumberTaken( 'Receipt number taken.' );
			}
			throw new \RuntimeException( 'Receipt could not be saved.' );
		}
		return (int) $this->db->insert_id;
	}

	/**
	 * Saves a receipt.
	 *
	 * @param Receipt $receipt Receipt.
	 * @throws \RuntimeException On a database error.
	 */
	public function update( Receipt $receipt ): void {
		if ( false === $this->db->update( $this->t( 'receipts' ), $receipt->to_row(), array( 'id' => $receipt->id ) ) ) {
			throw new \RuntimeException( 'Receipt could not be updated.' );
		}
	}

	/**
	 * Receipt by ID.
	 *
	 * @param int $id ID.
	 */
	public function find( int $id ): ?Receipt {
		$table = $this->t( 'receipts' );
		$row   = $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? Receipt::from_row( $row ) : null;
	}

	/**
	 * Receipt by public ID.
	 *
	 * @param string $public_id UUID.
	 */
	public function find_by_public_id( string $public_id ): ?Receipt {
		$table = $this->t( 'receipts' );
		$row   = $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE public_id = %s", $public_id ), ARRAY_A );
		return is_array( $row ) ? Receipt::from_row( $row ) : null;
	}

	/**
	 * Highest sequence of a series year.
	 *
	 * @param Mode $mode        Mode.
	 * @param int  $series_year Year of issue.
	 */
	public function max_sequence( Mode $mode, int $series_year ): int {
		$table = $this->t( 'receipts' );
		return (int) $this->db->get_var( $this->db->prepare( "SELECT MAX(sequence) FROM {$table} WHERE mode = %s AND series_year = %d", $mode->value, $series_year ) );
	}

	/**
	 * Receipts of a donor, newest first.
	 *
	 * @param int $donor_id Donor ID.
	 * @return list<Receipt>
	 */
	public function for_donor( int $donor_id ): array {
		$table = $this->t( 'receipts' );
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT * FROM {$table} WHERE donor_id = %d ORDER BY id DESC LIMIT 200", $donor_id ), ARRAY_A );
		return array_map( static fn( array $row ): Receipt => Receipt::from_row( $row ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Donors due an annual receipt.
	 *
	 * @param string $from     UTC start (inclusive).
	 * @param string $to       UTC end (exclusive).
	 * @param Mode   $mode     Mode.
	 * @param int    $after_id Donor ID to continue after.
	 * @param int    $limit    Batch size.
	 * @return list<int>
	 */
	public function annual_donors( string $from, string $to, Mode $mode, int $after_id, int $limit ): array {
		$donations = $this->t( 'donations' );
		$donors    = $this->t( 'donors' );
		$paid      = self::PAID;
		$ids       = $this->db->get_col(
			$this->db->prepare(
				"SELECT DISTINCT d.donor_id FROM {$donations} d INNER JOIN {$donors} o ON o.id = d.donor_id
				WHERE d.mode = %s AND d.status IN ({$paid}) AND d.paid_at >= %s AND d.paid_at < %s AND d.receipt_id IS NULL AND d.donor_id > %d AND o.status = 'active'
				AND ( o.annual_receipt = 1 OR EXISTS ( SELECT 1 FROM {$donations} r WHERE r.donor_id = d.donor_id AND r.mode = %s AND r.tax_receipt_requested = 1 AND r.paid_at >= %s AND r.paid_at < %s ) )
				ORDER BY d.donor_id ASC LIMIT %d",
				$mode->value,
				$from,
				$to,
				$after_id,
				$mode->value,
				$from,
				$to,
				$limit
			)
		);
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Paid donations of a donor in the period that are not on a receipt.
	 *
	 * @param int    $donor_id Donor ID.
	 * @param string $from     UTC start (inclusive).
	 * @param string $to       UTC end (exclusive).
	 * @param Mode   $mode     Mode.
	 * @return list<int>
	 */
	public function open_donations( int $donor_id, string $from, string $to, Mode $mode ): array {
		$donations = $this->t( 'donations' );
		$paid      = self::PAID;
		$ids       = $this->db->get_col(
			$this->db->prepare(
				"SELECT id FROM {$donations} WHERE donor_id = %d AND mode = %s AND status IN ({$paid}) AND paid_at >= %s AND paid_at < %s AND receipt_id IS NULL ORDER BY paid_at ASC, id ASC",
				$donor_id,
				$mode->value,
				$from,
				$to
			)
		);
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Valid receipts not e-mailed yet.
	 *
	 * @param int $limit Batch size.
	 * @return list<Receipt>
	 */
	public function unsent( int $limit ): array {
		$table = $this->t( 'receipts' );
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT * FROM {$table} WHERE sent_at IS NULL AND voided_at IS NULL ORDER BY id ASC LIMIT %d", $limit ), ARRAY_A );
		return array_map( static fn( array $row ): Receipt => Receipt::from_row( $row ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Number of valid unsent receipts.
	 */
	public function count_unsent(): int {
		$table = $this->t( 'receipts' );
		return (int) $this->db->get_var( "SELECT COUNT(*) FROM {$table} WHERE sent_at IS NULL AND voided_at IS NULL" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name only, no input.
	}

	/**
	 * Receipts of a year, newest first.
	 *
	 * @param int $year   Tax year (0 = all).
	 * @param int $offset Offset.
	 * @param int $limit  Page size.
	 * @return array{items: list<Receipt>, total: int}
	 */
	public function page( int $year, int $offset, int $limit ): array {
		$table = $this->t( 'receipts' );
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT * FROM {$table} WHERE (%d = 0 OR year = %d) ORDER BY id DESC LIMIT %d OFFSET %d", $year, $year, $limit, $offset ), ARRAY_A );
		$total = (int) $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM {$table} WHERE (%d = 0 OR year = %d)", $year, $year ) );
		return array(
			'items' => array_map( static fn( array $row ): Receipt => Receipt::from_row( $row ), is_array( $rows ) ? $rows : array() ),
			'total' => $total,
		);
	}

	/**
	 * Stores a donor's annual receipt choice.
	 *
	 * @param int  $donor_id Donor ID.
	 * @param bool $wanted   Choice.
	 */
	public function set_annual_receipt( int $donor_id, bool $wanted ): void {
		$this->db->update( $this->t( 'donors' ), array( 'annual_receipt' => $wanted ? 1 : 0 ), array( 'id' => $donor_id ), array( '%d' ), array( '%d' ) );
	}

	/**
	 * Whether a donor chose annual receipts.
	 *
	 * @param int $donor_id Donor ID.
	 */
	public function wants_annual_receipt( int $donor_id ): bool {
		$table = $this->t( 'donors' );
		return '1' === (string) $this->db->get_var( $this->db->prepare( "SELECT annual_receipt FROM {$table} WHERE id = %d", $donor_id ) );
	}
}
