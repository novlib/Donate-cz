<?php
/**
 * Donor records in $wpdb.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Repositories;

use DonateCZ\Core\Schema;
use DonateCZ\Domain\TotalsScope;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table names come from Schema::table() (whitelist); every value is a placeholder.
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Custom plugin tables.

/**
 * Donor queries; every value goes through $wpdb->prepare().
 */
final class WpdbDonorStore implements DonorStore {

	private const PAID = "'paid','partially_refunded'";

	/**
	 * Columns update() may write.
	 */
	public const COLUMNS = array( 'email', 'first_name', 'last_name', 'company', 'ico', 'dic', 'phone', 'street', 'city', 'zip', 'country', 'birth_date', 'annual_receipt', 'status', 'tags', 'marketing_consent', 'consent_at', 'consent_text_version', 'anonymize_after' );

	/**
	 * Date columns: '' is stored as NULL.
	 */
	private const NULLABLE = array( 'birth_date', 'consent_at', 'anonymize_after' );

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
	 * A donor row.
	 *
	 * @param int $id Donor ID.
	 * @return array<string, string>|null
	 */
	public function find( int $id ): ?array {
		$table = $this->t( 'donors' );
		$row   = $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? array_map( static fn( $v ): string => (string) $v, $row ) : null;
	}

	/**
	 * A donor ID by public ID.
	 *
	 * @param string $public_id Public ID.
	 */
	public function id_by_public_id( string $public_id ): ?int {
		$table = $this->t( 'donors' );
		$id    = $this->db->get_var( $this->db->prepare( "SELECT id FROM {$table} WHERE public_id = %s", $public_id ) );
		return null === $id ? null : (int) $id;
	}

	/**
	 * Updates whitelisted columns.
	 *
	 * @param int                   $id     Donor ID.
	 * @param array<string, string> $fields Column => value.
	 * @param string                $now    UTC now.
	 */
	public function update( int $id, array $fields, string $now ): void {
		$data = array();
		foreach ( $fields as $column => $value ) {
			if ( in_array( $column, self::COLUMNS, true ) ) {
				$data[ $column ] = in_array( $column, self::NULLABLE, true ) && '' === $value ? null : $value;
			}
		}
		if ( array() === $data ) {
			return;
		}
		$data['updated_at'] = $now;
		$this->db->update( $this->t( 'donors' ), $data, array( 'id' => $id ) );
	}

	/**
	 * Lifetime figures.
	 *
	 * @param int              $id    Donor ID.
	 * @param TotalsScope|null $scope Which modes count; null = live only.
	 * @return array{count: int, totals: array<string, int>, first: string, last: string}
	 */
	public function lifetime( int $id, ?TotalsScope $scope = null ): array {
		$modes = ( $scope ?? TotalsScope::live() )->mode_sql();
		$table = $this->t( 'donations' );
		$paid  = self::PAID;
		$rows  = $this->db->get_results(
			$this->db->prepare(
				'SELECT currency, COUNT(*) AS n, SUM(' . TotalsScope::net_sql() . ") AS total, MIN(paid_at) AS first_paid, MAX(paid_at) AS last_paid
				FROM {$table} WHERE donor_id = %d AND status IN ({$paid}) AND {$modes} GROUP BY currency",
				$id
			),
			ARRAY_A
		);
		$out   = array(
			'count'  => 0,
			'totals' => array(),
			'first'  => '',
			'last'   => '',
		);
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out['count']                              += (int) $row['n'];
			$out['totals'][ (string) $row['currency'] ] = (int) $row['total'];
			$out['first']                               = '' === $out['first'] || (string) $row['first_paid'] < $out['first'] ? (string) $row['first_paid'] : $out['first'];
			$out['last']                                = (string) $row['last_paid'] > $out['last'] ? (string) $row['last_paid'] : $out['last'];
		}
		return $out;
	}

	/**
	 * Notes, newest first.
	 *
	 * @param int $id Donor ID.
	 * @return list<array{id: int, user_id: int, text: string, created_at: string}>
	 */
	public function notes( int $id ): array {
		$table = $this->t( 'notes' );
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT id, user_id, text, created_at FROM {$table} WHERE entity_type = 'donor' AND entity_id = %d ORDER BY id DESC LIMIT 200", $id ), ARRAY_A );
		$out   = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'id'         => (int) $row['id'],
				'user_id'    => (int) $row['user_id'],
				'text'       => (string) $row['text'],
				'created_at' => (string) $row['created_at'],
			);
		}
		return $out;
	}

	/**
	 * Adds a note.
	 *
	 * @param int    $id      Donor ID.
	 * @param int    $user_id Author.
	 * @param string $text    Text.
	 * @param string $now     UTC now.
	 */
	public function add_note( int $id, int $user_id, string $text, string $now ): void {
		$this->db->insert(
			$this->t( 'notes' ),
			array(
				'entity_type' => 'donor',
				'entity_id'   => $id,
				'user_id'     => $user_id,
				'text'        => $text,
				'created_at'  => $now,
			)
		);
	}

	/**
	 * Moves related records to another donor.
	 *
	 * @param int $from Donor that goes away.
	 * @param int $to   Donor that stays.
	 */
	public function reassign( int $from, int $to ): void {
		foreach ( array( 'donations', 'subscriptions', 'receipts', 'tokens' ) as $name ) {
			$this->db->update( $this->t( $name ), array( 'donor_id' => $to ), array( 'donor_id' => $from ) );
		}
		$this->db->update(
			$this->t( 'notes' ),
			array( 'entity_id' => $to ),
			array(
				'entity_type' => 'donor',
				'entity_id'   => $from,
			)
		);
		$this->refresh_summary( $to );
	}

	/**
	 * Recomputes the stored summary columns in one statement.
	 *
	 * @param int $id Donor ID; 0 = every donor.
	 */
	public function refresh_summary( int $id = 0 ): void {
		$donors    = $this->t( 'donors' );
		$donations = $this->t( 'donations' );
		$paid      = self::PAID;
		$scope     = $id > 0 ? 'AND donor_id = %d' : 'AND donor_id > %d';
		$where     = $id > 0 ? 'p.id = %d' : 'p.id > %d';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- Plugin tables and fixed fragments; values are placeholders.
		$this->db->query(
			$this->db->prepare(
				"UPDATE {$donors} p LEFT JOIN (
					SELECT donor_id, COUNT(*) AS n, SUM(GREATEST(CAST(amount AS SIGNED) + CAST(fee_covered_amount AS SIGNED) - CAST(refunded_amount AS SIGNED), 0)) AS total, MIN(paid_at) AS first_paid, MAX(paid_at) AS last_paid
					FROM {$donations} WHERE status IN ({$paid}) AND mode = 'live' AND currency = 'CZK' {$scope} GROUP BY donor_id
				) agg ON agg.donor_id = p.id
				SET p.total_donated = COALESCE(agg.total, 0), p.donations_count = COALESCE(agg.n, 0), p.first_donation_at = agg.first_paid, p.last_donation_at = agg.last_paid
				WHERE {$where}",
				$id,
				$id
			)
		);
		// phpcs:enable
	}

	/**
	 * Deletes a donor row.
	 *
	 * @param int $id Donor ID.
	 */
	public function delete( int $id ): void {
		$this->db->delete( $this->t( 'donors' ), array( 'id' => $id ) );
	}

	/**
	 * Clears data no receipt needs.
	 *
	 * @param int $id Donor ID.
	 */
	public function scrub_activity( int $id ): void {
		$donations = $this->t( 'donations' );
		$this->db->query( $this->db->prepare( "UPDATE {$donations} SET message = NULL, dedication_name = '', dedication_type = '', form_fields = NULL, ip_hash = '', utm = NULL WHERE donor_id = %d", $id ) );
		$bank = $this->t( 'bank_transactions' );
		$this->db->query( $this->db->prepare( "UPDATE {$bank} SET counterparty_name = '', counterparty_account = '', message = '' WHERE donation_id IN (SELECT id FROM {$donations} WHERE donor_id = %d)", $id ) );
		$this->db->delete(
			$this->t( 'notes' ),
			array(
				'entity_type' => 'donor',
				'entity_id'   => $id,
			)
		);
		$this->db->delete( $this->t( 'tokens' ), array( 'donor_id' => $id ) );
	}

	/**
	 * Removes personal data from receipt snapshots.
	 *
	 * @param int $id Donor ID.
	 * @return list<string> PDF paths.
	 */
	public function scrub_receipts( int $id ): array {
		$table = $this->t( 'receipts' );
		$rows  = $this->db->get_results( $this->db->prepare( "SELECT id, data, pdf_path FROM {$table} WHERE donor_id = %d", $id ), ARRAY_A );
		$paths = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$data = json_decode( (string) $row['data'], true );
			$data = DonorScrub::receipt_data( is_array( $data ) ? $data : array() );
			$this->db->update(
				$table,
				array(
					'data'     => (string) wp_json_encode( $data ),
					'pdf_path' => '',
				),
				array( 'id' => (int) $row['id'] )
			);
			if ( '' !== (string) $row['pdf_path'] ) {
				$paths[] = (string) $row['pdf_path'];
			}
		}
		return $paths;
	}

	/**
	 * Donors whose postponed anonymization is due.
	 *
	 * @param string $now   UTC now.
	 * @param int    $limit Batch size.
	 * @return list<int>
	 */
	public function due_anonymization( string $now, int $limit ): array {
		$table = $this->t( 'donors' );
		$ids   = $this->db->get_col( $this->db->prepare( "SELECT id FROM {$table} WHERE anonymize_after IS NOT NULL AND anonymize_after <= %s AND status <> 'anonymized' ORDER BY id ASC LIMIT %d", $now, $limit ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Active donors without a donation since a time.
	 *
	 * @param string $before UTC time.
	 * @param int    $limit  Batch size.
	 * @return list<int>
	 */
	public function inactive( string $before, int $limit ): array {
		$donors    = $this->t( 'donors' );
		$donations = $this->t( 'donations' );
		$ids       = $this->db->get_col(
			$this->db->prepare(
				"SELECT p.id FROM {$donors} p WHERE p.status = 'active' AND p.created_at < %s
				AND NOT EXISTS (SELECT 1 FROM {$donations} d WHERE d.donor_id = p.id AND d.created_at >= %s)
				ORDER BY p.id ASC LIMIT %d",
				$before,
				$before,
				$limit
			)
		);
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Donor IDs with an e-mail address.
	 *
	 * @param string $email E-mail.
	 * @return list<int>
	 */
	public function ids_by_email( string $email ): array {
		$table = $this->t( 'donors' );
		$ids   = $this->db->get_col( $this->db->prepare( "SELECT id FROM {$table} WHERE email = %s ORDER BY id ASC", strtolower( trim( $email ) ) ) );
		return array_values( array_map( 'intval', $ids ) );
	}

	/**
	 * Tag columns of the donors that have tags.
	 *
	 * @return list<string>
	 */
	public function tag_columns(): array {
		$table = $this->t( 'donors' );
		$cols  = $this->db->get_col( "SELECT tags FROM {$table} WHERE tags IS NOT NULL AND tags <> '' LIMIT 100000" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- No values; table from the whitelist.
		return array_values( array_map( 'strval', $cols ) );
	}
}
