<?php
/**
 * DonationStore on the custom tables.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Repositories;

use DonateCZ\Core\Schema;
use DonateCZ\Core\Uuid;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;

defined( 'ABSPATH' ) || exit;

/**
 * All queries go through $wpdb->prepare() or $wpdb's insert/update helpers;
 * table names come from the Schema whitelist.
 */
final class WpdbDonationStore implements DonationStore {

	/**
	 * Donor columns the public form may fill.
	 */
	private const DONOR_FIELDS = array( 'first_name', 'last_name', 'company', 'ico', 'dic', 'phone', 'street', 'city', 'zip', 'country' );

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
	 * Finds or creates a donor.
	 *
	 * @param array<string, string> $donor Sanitized fields.
	 * @param string                $now   UTC datetime.
	 * @throws \RuntimeException On a database error.
	 */
	public function find_or_create_donor( array $donor, string $now ): int {
		$table = $this->t( 'donors' );
		$email = $donor['email'] ?? '';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$row = $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE email = %s ORDER BY id ASC LIMIT 1", $email ), ARRAY_A );

		if ( is_array( $row ) ) {
			$fill = array();
			foreach ( self::DONOR_FIELDS as $field ) {
				if ( '' === (string) ( $row[ $field ] ?? '' ) && '' !== ( $donor[ $field ] ?? '' ) ) {
					$fill[ $field ] = $donor[ $field ];
				}
			}
			if ( array() !== $fill ) {
				$fill['updated_at'] = $now;
				$this->db->update( $table, $fill, array( 'id' => (int) $row['id'] ) );
			}
			return (int) $row['id'];
		}

		$insert = array(
			'public_id'  => Uuid::v4(),
			'email'      => $email,
			'created_at' => $now,
		);
		foreach ( self::DONOR_FIELDS as $field ) {
			if ( isset( $donor[ $field ] ) ) {
				$insert[ $field ] = $donor[ $field ];
			}
		}
		if ( false === $this->db->insert( $table, $insert ) ) {
			throw new \RuntimeException( 'Donor could not be saved.' );
		}
		return (int) $this->db->insert_id;
	}

	/**
	 * Inserts a donation.
	 *
	 * @param Donation $donation Donation.
	 * @throws \RuntimeException On a database error.
	 */
	public function insert_donation( Donation $donation ): int {
		if ( false === $this->db->insert( $this->t( 'donations' ), $donation->to_row() ) ) {
			throw new \RuntimeException( 'Donation could not be saved.' );
		}
		return (int) $this->db->insert_id;
	}

	/**
	 * Saves a donation.
	 *
	 * @param Donation $donation Donation.
	 * @throws \RuntimeException On a database error.
	 */
	public function update_donation( Donation $donation ): void {
		if ( false === $this->db->update( $this->t( 'donations' ), $donation->to_row(), array( 'id' => $donation->id ) ) ) {
			throw new \RuntimeException( 'Donation could not be updated.' );
		}
	}

	/**
	 * Finds a donation by public ID.
	 *
	 * @param string $public_id UUID.
	 */
	public function find_donation( string $public_id ): ?Donation {
		if ( ! Uuid::is_valid( $public_id ) ) {
			return null;
		}
		$table = $this->t( 'donations' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$row = $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE public_id = %s", $public_id ), ARRAY_A );
		return is_array( $row ) ? Donation::from_row( $row ) : null;
	}

	/**
	 * Records an event (INSERT IGNORE on the unique key gateway + event_id).
	 *
	 * @param string $gateway      Gateway.
	 * @param string $event_id     Event ID.
	 * @param string $type         Type.
	 * @param string $payload_hash Payload hash.
	 * @param string $now          UTC datetime.
	 */
	public function record_event( string $gateway, string $event_id, string $type, string $payload_hash, string $now ): bool {
		$table = $this->t( 'events' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$inserted = $this->db->query( $this->db->prepare( "INSERT IGNORE INTO {$table} (gateway, event_id, event_type, payload_hash, status, received_at) VALUES (%s, %s, %s, %s, 'received', %s)", $gateway, $event_id, $type, $payload_hash, $now ) );
		return 1 === $inserted;
	}

	/**
	 * Stores the outcome of an event.
	 *
	 * @param string   $gateway  Gateway.
	 * @param string   $event_id Event ID.
	 * @param string   $status   Status.
	 * @param string   $error       Error.
	 * @param string   $now         UTC datetime.
	 * @param int|null $donation_id Donation.
	 */
	public function finish_event( string $gateway, string $event_id, string $status, string $error, string $now, ?int $donation_id = null ): void {
		$this->db->update(
			$this->t( 'events' ),
			array(
				'status'       => $status,
				'error'        => mb_substr( $error, 0, 500 ),
				'processed_at' => $now,
				'donation_id'  => $donation_id,
			),
			array(
				'gateway'  => $gateway,
				'event_id' => $event_id,
			)
		);
	}

	/**
	 * Paid totals of a campaign.
	 *
	 * @param int  $campaign_id Campaign.
	 * @param Mode $mode        Mode.
	 * @return array{amount: int, count: int, donors: int}
	 */
	public function campaign_totals( int $campaign_id, Mode $mode ): array {
		$table    = $this->t( 'donations' );
		$statuses = array_map( static fn( DonationStatus $s ): string => $s->value, array_filter( DonationStatus::cases(), static fn( DonationStatus $s ): bool => $s->counts_as_income() ) );
		$in       = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Whitelisted table name; one placeholder per status.
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT COALESCE(SUM(LEAST(CAST(amount AS SIGNED), GREATEST(CAST(amount AS SIGNED) + CAST(fee_covered_amount AS SIGNED) - CAST(refunded_amount AS SIGNED), 0))), 0) AS amount, COUNT(*) AS cnt, COUNT(DISTINCT donor_id) AS donors FROM {$table} WHERE campaign_id = %d AND mode = %s AND status IN ({$in})",
				array_merge( array( $campaign_id, $mode->value ), $statuses )
			),
			ARRAY_A
		);
		// phpcs:enable
		return array(
			'amount' => (int) ( $row['amount'] ?? 0 ),
			'count'  => (int) ( $row['cnt'] ?? 0 ),
			'donors' => (int) ( $row['donors'] ?? 0 ),
		);
	}
	/**
	 * Removes a recorded event.
	 *
	 * @param string $gateway  Gateway.
	 * @param string $event_id Event ID.
	 */
	public function forget_event( string $gateway, string $event_id ): void {
		$this->db->delete(
			$this->t( 'events' ),
			array(
				'gateway'  => $gateway,
				'event_id' => $event_id,
			)
		);
	}

	/**
	 * Events of a donation, newest first.
	 *
	 * @param int $donation_id Donation ID.
	 * @return list<array{gateway: string, event_id: string, event_type: string, status: string, error: string, received_at: string}>
	 */
	public function donation_events( int $donation_id ): array {
		$table = $this->t( 'events' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT gateway, event_id, event_type, status, error, received_at FROM {$table} WHERE donation_id = %d ORDER BY id DESC LIMIT 100", $donation_id ), ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = array(
				'gateway'     => (string) $row['gateway'],
				'event_id'    => (string) $row['event_id'],
				'event_type'  => (string) $row['event_type'],
				'status'      => (string) $row['status'],
				'error'       => (string) $row['error'],
				'received_at' => (string) $row['received_at'],
			);
		}
		return $out;
	}

	/**
	 * Finds a donation by internal ID.
	 *
	 * @param int $id Donation ID.
	 */
	public function find_donation_by_id( int $id ): ?Donation {
		$table = $this->t( 'donations' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$row = $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? Donation::from_row( $row ) : null;
	}

	/**
	 * Donor fields.
	 *
	 * @param int $id Donor ID.
	 * @return array<string, string>|null
	 */
	public function find_donor( int $id ): ?array {
		$table = $this->t( 'donors' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$row = $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? array_map( static fn( $v ): string => (string) $v, $row ) : null;
	}
}
