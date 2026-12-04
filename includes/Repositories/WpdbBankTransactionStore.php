<?php
/**
 * Bank movements in the WordPress database.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Repositories;

use DonateCZ\Banking\BankTransaction;
use DonateCZ\Core\Schema;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom table, no object cache for movements.

/**
 * BankTransactionStore over $wpdb; every query is prepared.
 */
final class WpdbBankTransactionStore implements BankTransactionStore {

	/**
	 * Constructor.
	 *
	 * @param \wpdb $db Database.
	 */
	public function __construct( private \wpdb $db ) {
	}

	/**
	 * Table name.
	 */
	private function table(): string {
		return Schema::table( $this->db->prefix, 'bank_transactions' );
	}

	/**
	 * Stores a new movement; the unique key drops duplicates.
	 *
	 * @param BankTransaction $transaction Movement.
	 * @param string          $now         UTC datetime.
	 * @throws \RuntimeException On a database error.
	 */
	public function insert( BankTransaction $transaction, string $now ): ?int {
		$row   = $transaction->to_row( $now );
		$table = $this->table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$sql    = $this->db->prepare( "INSERT IGNORE INTO {$table} (provider, account, external_id, booked_at, amount, currency, variable_symbol, constant_symbol, specific_symbol, message, counterparty_name, counterparty_account, status, donation_id, raw, created_at) VALUES (%s, %s, %s, %s, %d, %s, %s, %s, %s, %s, %s, %s, %s, NULL, NULL, %s)", $row['provider'], $row['account'], $row['external_id'], $row['booked_at'], $row['amount'], $row['currency'], $row['variable_symbol'], $row['constant_symbol'], $row['specific_symbol'], $row['message'], $row['counterparty_name'], $row['counterparty_account'], $row['status'], $row['created_at'] );
		$result = $this->db->query( (string) $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		if ( false === $result ) {
			throw new \RuntimeException( 'Bank movement could not be saved.' );
		}
		return $result > 0 ? (int) $this->db->insert_id : null;
	}

	/**
	 * Saves the matching result.
	 *
	 * @param BankTransaction $transaction Movement with ID.
	 */
	public function update( BankTransaction $transaction ): void {
		if ( null === $transaction->id ) {
			return;
		}
		$this->db->update(
			$this->table(),
			array(
				'status'      => $transaction->status,
				'donation_id' => $transaction->donation_id,
				'raw'         => $transaction->raw(),
			),
			array( 'id' => $transaction->id ),
			array( '%s', '%d', '%s' ), // Null values are written as NULL whatever the format.
			array( '%d' )
		);
	}

	/**
	 * Movement by ID.
	 *
	 * @param int $id ID.
	 */
	public function find( int $id ): ?BankTransaction {
		$table = $this->table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$row = $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? BankTransaction::from_row( $row ) : null;
	}

	/**
	 * Newest movements.
	 *
	 * @param int    $limit  Maximum rows.
	 * @param string $status Status, '' = all.
	 * @return list<BankTransaction>
	 */
	public function recent( int $limit, string $status = '' ): array {
		$table = $this->table();
		$limit = max( 1, min( 500, $limit ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$rows = '' === $status
			? $this->db->get_results( $this->db->prepare( "SELECT * FROM {$table} ORDER BY booked_at DESC, id DESC LIMIT %d", $limit ), ARRAY_A )
			: $this->db->get_results( $this->db->prepare( "SELECT * FROM {$table} WHERE status = %s ORDER BY booked_at DESC, id DESC LIMIT %d", $status, $limit ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array_map( static fn( array $row ): BankTransaction => BankTransaction::from_row( $row ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Erases the payer's name, account and message of older movements.
	 *
	 * @param string $before UTC datetime.
	 * @return int Rows changed.
	 */
	public function forget_counterparties( string $before ): int {
		$table = $this->table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$sql    = $this->db->prepare( "UPDATE {$table} SET counterparty_name = '', counterparty_account = '', message = '' WHERE created_at < %s AND (counterparty_name <> '' OR counterparty_account <> '' OR message <> '')", $before );
		$result = $this->db->query( (string) $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
		return is_int( $result ) ? $result : 0;
	}

	/**
	 * Number of movements per status.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array {
		$table = $this->table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name, no input.
		$rows = $this->db->get_results( "SELECT status, COUNT(*) AS n FROM {$table} GROUP BY status", ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (string) $row['status'] ] = (int) $row['n'];
		}
		return $out;
	}
}
