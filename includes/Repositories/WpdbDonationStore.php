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
use DonateCZ\Domain\TotalsScope;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;

defined( 'ABSPATH' ) || exit;

/**
 * All queries go through $wpdb->prepare() or $wpdb's insert/update helpers;
 * table names come from the Schema whitelist.
 */
final class WpdbDonationStore implements DonationStore {

	/**
	 * Donor columns the public form may fill.
	 */
	private const DONOR_FIELDS = array( 'first_name', 'last_name', 'company', 'ico', 'dic', 'phone', 'street', 'city', 'zip', 'country', 'birth_date' );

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
		$row = $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE email = %s AND status = 'active' ORDER BY id ASC LIMIT 1", $email ), ARRAY_A );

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
	 * Counted totals by the rule of the administration (TotalsScope): of a
	 * campaign, of a donor, or of all donations when both are 0.
	 *
	 * @param TotalsScope $scope       Which donations count.
	 * @param int         $campaign_id Campaign ID; 0 = any.
	 * @param int         $donor_id    Donor ID; 0 = any.
	 * @return array{amount: int, count: int, test_count: int, first: string, last: string}
	 */
	public function totals( TotalsScope $scope, int $campaign_id = 0, int $donor_id = 0 ): array {
		$table = $this->t( 'donations' );
		$net   = TotalsScope::net_sql();
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name and fixed fragments of TotalsScope.
		$row = $this->db->get_row(
			$this->db->prepare(
				"SELECT COUNT(*) AS cnt, COALESCE(SUM({$net}), 0) AS amount, COALESCE(SUM(CASE WHEN mode = 'test' THEN 1 ELSE 0 END), 0) AS test_cnt, MIN(paid_at) AS first_paid, MAX(paid_at) AS last_paid
				FROM {$table} WHERE " . $scope->where_sql() . ' AND ( %d = 0 OR campaign_id = %d ) AND ( %d = 0 OR donor_id = %d )',
				$campaign_id,
				$campaign_id,
				$donor_id,
				$donor_id
			),
			ARRAY_A
		);
		// phpcs:enable
		return array(
			'amount'     => (int) ( $row['amount'] ?? 0 ),
			'count'      => (int) ( $row['cnt'] ?? 0 ),
			'test_count' => (int) ( $row['test_cnt'] ?? 0 ),
			'first'      => (string) ( $row['first_paid'] ?? '' ),
			'last'       => (string) ( $row['last_paid'] ?? '' ),
		);
	}

	/**
	 * Latest paid donations for the public donor list (renewals of monthly
	 * donations aside, so a monthly donor appears once per start).
	 *
	 * @param int  $campaign_id Campaign (0 = all).
	 * @param Mode $mode        Payment mode.
	 * @param int  $limit       Rows (1-100).
	 * @return list<array{first_name: string, last_name: string, company: string, donor_status: string, anonymous: bool, amount: int, currency: string, paid_at: string}>
	 */
	public function recent_public_donations( int $campaign_id, Mode $mode, int $limit ): array {
		$donations = $this->t( 'donations' );
		$donors    = $this->t( 'donors' );
		$campaign  = $campaign_id > 0 ? ' AND d.campaign_id = %d' : '';
		$values    = array( $mode->value );
		if ( $campaign_id > 0 ) {
			$values[] = $campaign_id;
		}
		$values[] = max( 1, min( 100, $limit ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table names; the campaign condition is a fixed placeholder.
		$rows = $this->db->get_results(
			$this->db->prepare(
				"SELECT d.amount, d.fee_covered_amount, d.refunded_amount, d.currency, d.paid_at, d.is_anonymous, p.first_name, p.last_name, p.company, p.status AS donor_status FROM {$donations} d LEFT JOIN {$donors} p ON p.id = d.donor_id WHERE d.mode = %s AND d.status IN ('paid', 'partially_refunded') AND d.type <> 'recurring_renewal' AND d.paid_at IS NOT NULL{$campaign} ORDER BY d.paid_at DESC, d.id DESC LIMIT %d",
				$values
			),
			ARRAY_A
		);
		// phpcs:enable
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[] = self::public_row( (array) $row );
		}
		return $out;
	}

	/**
	 * Normalized row of the public donor list.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return array{first_name: string, last_name: string, company: string, donor_status: string, anonymous: bool, amount: int, currency: string, paid_at: string}
	 */
	public static function public_row( array $row ): array {
		$amount = (int) ( $row['amount'] ?? 0 );
		$net    = $amount + (int) ( $row['fee_covered_amount'] ?? 0 ) - (int) ( $row['refunded_amount'] ?? 0 );
		return array(
			'first_name'   => (string) ( $row['first_name'] ?? '' ),
			'last_name'    => (string) ( $row['last_name'] ?? '' ),
			'company'      => (string) ( $row['company'] ?? '' ),
			'donor_status' => (string) ( $row['donor_status'] ?? '' ),
			'anonymous'    => (bool) ( $row['is_anonymous'] ?? false ),
			'amount'       => max( 0, min( $amount, $net ) ),
			'currency'     => (string) ( $row['currency'] ?? 'CZK' ),
			'paid_at'      => (string) ( $row['paid_at'] ?? '' ),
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

	/**
	 * Finds a donation by the gateway's payment ID.
	 *
	 * @param string $gateway    Gateway ID.
	 * @param string $payment_id Payment ID at the gateway.
	 */
	public function find_donation_by_gateway_payment( string $gateway, string $payment_id ): ?Donation {
		if ( '' === $payment_id ) {
			return null;
		}
		$table = $this->t( 'donations' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$row = $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE gateway = %s AND gateway_payment_id = %s ORDER BY id ASC LIMIT 1", $gateway, $payment_id ), ARRAY_A );
		return is_array( $row ) ? Donation::from_row( $row ) : null;
	}

	/**
	 * Donations of a donor, newest first.
	 *
	 * @param int $donor_id Donor ID.
	 * @param int $limit    Maximum rows.
	 * @return list<Donation>
	 */
	public function donor_donations( int $donor_id, int $limit ): array {
		$table = $this->t( 'donations' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM {$table} WHERE donor_id = %d ORDER BY created_at DESC, id DESC LIMIT %d", $donor_id, max( 1, $limit ) ), ARRAY_A );
		return array_map( static fn( array $row ): Donation => Donation::from_row( $row ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Pending donations with a gateway payment in a time window.
	 *
	 * @param string $created_from UTC datetime.
	 * @param string $created_to   UTC datetime.
	 * @param int    $limit        Maximum rows.
	 * @return list<Donation>
	 */
	public function pending_donations( string $created_from, string $created_to, int $limit ): array {
		$table = $this->t( 'donations' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM {$table} WHERE status = 'pending' AND gateway_payment_id IS NOT NULL AND created_at BETWEEN %s AND %s ORDER BY COALESCE(updated_at, created_at) ASC, id ASC LIMIT %d", $created_from, $created_to, max( 1, $limit ) ), ARRAY_A );
		return array_map( static fn( array $row ): Donation => Donation::from_row( $row ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Old pending one-time and first monthly payments.
	 *
	 * @param string $created_before UTC datetime.
	 * @param int    $limit          Maximum rows.
	 * @return list<Donation>
	 */
	public function stale_donations( string $created_before, int $limit ): array {
		$table = $this->t( 'donations' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM {$table} WHERE status = 'pending' AND type IN ('one_time', 'recurring_initial') AND created_at < %s ORDER BY created_at ASC, id ASC LIMIT %d", $created_before, max( 1, $limit ) ), ARRAY_A );
		return array_map( static fn( array $row ): Donation => Donation::from_row( $row ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Whether a variable symbol is used by a donation or a subscription.
	 *
	 * @param string $variable_symbol Variable symbol.
	 */
	public function variable_symbol_taken( string $variable_symbol ): bool {
		foreach ( array( 'donations', 'subscriptions' ) as $name ) {
			$table = $this->t( $name );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
			if ( null !== $this->db->get_var( $this->db->prepare( "SELECT id FROM {$table} WHERE variable_symbol = %s LIMIT 1", $variable_symbol ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Donation with a variable symbol.
	 *
	 * @param string $variable_symbol Variable symbol.
	 */
	public function find_donation_by_variable_symbol( string $variable_symbol ): ?Donation {
		$table = $this->t( 'donations' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$row = $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE variable_symbol = %s LIMIT 1", $variable_symbol ), ARRAY_A );
		return is_array( $row ) ? Donation::from_row( $row ) : null;
	}

	/**
	 * Subscription with a variable symbol.
	 *
	 * @param string $variable_symbol Variable symbol.
	 */
	public function find_subscription_by_variable_symbol( string $variable_symbol ): ?Subscription {
		$table = $this->t( 'subscriptions' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$row = $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE variable_symbol = %s LIMIT 1", $variable_symbol ), ARRAY_A );
		return is_array( $row ) ? Subscription::from_row( $row ) : null;
	}

	/**
	 * Donations awaiting a bank transfer created before a time.
	 *
	 * @param string $created_before UTC datetime, exclusive.
	 * @param int    $limit          Maximum rows.
	 * @return list<Donation>
	 */
	public function awaiting_transfers( string $created_before, int $limit ): array {
		$table = $this->t( 'donations' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM {$table} WHERE status = 'awaiting_transfer' AND created_at < %s ORDER BY created_at ASC, id ASC LIMIT %d", $created_before, max( 1, $limit ) ), ARRAY_A );
		return array_map( static fn( array $row ): Donation => Donation::from_row( $row ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Active donor ID for an e-mail address.
	 *
	 * @param string $email Normalized e-mail.
	 */
	public function find_donor_by_email( string $email ): ?int {
		if ( '' === $email ) {
			return null;
		}
		$table = $this->t( 'donors' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$id = $this->db->get_var( $this->db->prepare( "SELECT id FROM {$table} WHERE email = %s AND status = 'active' ORDER BY id ASC LIMIT 1", $email ) );
		return null === $id ? null : (int) $id;
	}

	/**
	 * Inserts a subscription.
	 *
	 * @param Subscription $subscription Subscription.
	 * @throws \RuntimeException On a database error.
	 */
	public function insert_subscription( Subscription $subscription ): int {
		if ( false === $this->db->insert( $this->t( 'subscriptions' ), $subscription->to_row() ) ) {
			throw new \RuntimeException( 'Subscription could not be saved.' );
		}
		$id = (int) $this->db->insert_id;
		self::status_changed( $subscription, '' );
		return $id;
	}

	/**
	 * Saves a subscription.
	 *
	 * @param Subscription $subscription Subscription.
	 * @throws \RuntimeException On a database error.
	 */
	public function update_subscription( Subscription $subscription ): void {
		$table    = $this->t( 'subscriptions' );
		$previous = (string) $this->db->get_var( $this->db->prepare( "SELECT status FROM {$table} WHERE id = %d", $subscription->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		if ( false === $this->db->update( $table, $subscription->to_row(), array( 'id' => $subscription->id ) ) ) {
			throw new \RuntimeException( 'Subscription could not be updated.' );
		}
		if ( $previous !== $subscription->status->value ) {
			self::status_changed( $subscription, $previous );
		}
	}

	/**
	 * Announces a status change of a subscription, wherever it was made
	 * (OPEN-QUESTIONS 118: the history makes churn exact later).
	 *
	 * @param Subscription $subscription Saved subscription.
	 * @param string       $previous     Previous status ('' = new).
	 */
	public static function status_changed( Subscription $subscription, string $previous ): void {
		/**
		 * Fires after the status of a monthly donation changed in the database.
		 *
		 * @param Subscription $subscription Subscription.
		 * @param string       $previous     Previous status ('' when it was created).
		 */
		do_action( 'dcz_subscription_status_changed', $subscription, $previous );
	}

	/**
	 * Finds a subscription by public ID.
	 *
	 * @param string $public_id UUID.
	 */
	public function find_subscription( string $public_id ): ?Subscription {
		if ( ! Uuid::is_valid( $public_id ) ) {
			return null;
		}
		$table = $this->t( 'subscriptions' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$row = $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE public_id = %s", $public_id ), ARRAY_A );
		return is_array( $row ) ? Subscription::from_row( $row ) : null;
	}

	/**
	 * Finds a subscription by internal ID.
	 *
	 * @param int $id ID.
	 */
	public function find_subscription_by_id( int $id ): ?Subscription {
		$table = $this->t( 'subscriptions' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$row = $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE id = %d", $id ), ARRAY_A );
		return is_array( $row ) ? Subscription::from_row( $row ) : null;
	}

	/**
	 * Finds a subscription by the gateway's subscription ID.
	 *
	 * @param string $gateway         Gateway ID.
	 * @param string $subscription_id Gateway subscription ID.
	 */
	public function find_subscription_by_gateway_id( string $gateway, string $subscription_id ): ?Subscription {
		if ( '' === $subscription_id ) {
			return null;
		}
		$table = $this->t( 'subscriptions' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$row = $this->db->get_row( $this->db->prepare( "SELECT * FROM {$table} WHERE gateway = %s AND gateway_subscription_id = %s ORDER BY id ASC LIMIT 1", $gateway, $subscription_id ), ARRAY_A );
		return is_array( $row ) ? Subscription::from_row( $row ) : null;
	}

	/**
	 * Payments of a subscription, newest first.
	 *
	 * @param int $subscription_id Subscription ID.
	 * @return list<Donation>
	 */
	public function subscription_donations( int $subscription_id ): array {
		$table = $this->t( 'donations' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM {$table} WHERE subscription_id = %d ORDER BY id DESC LIMIT 240", $subscription_id ), ARRAY_A );
		return array_map( static fn( array $row ): Donation => Donation::from_row( $row ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Running subscriptions whose next payment is due.
	 *
	 * @param RenewalMode $mode  Renewal mode.
	 * @param string      $now   UTC datetime.
	 * @param int         $limit Batch size.
	 * @return list<Subscription>
	 */
	public function due_subscriptions( RenewalMode $mode, string $now, int $limit ): array {
		$table = $this->t( 'subscriptions' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM {$table} WHERE mode_of_renewal = %s AND status IN ('active', 'past_due') AND next_payment_at IS NOT NULL AND next_payment_at <= %s ORDER BY next_payment_at ASC LIMIT %d", $mode->value, $now, max( 1, $limit ) ), ARRAY_A );
		return array_map( static fn( array $row ): Subscription => Subscription::from_row( $row ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Subscriptions of a donor, newest first.
	 *
	 * @param int $donor_id Donor ID.
	 * @return list<Subscription>
	 */
	public function donor_subscriptions( int $donor_id ): array {
		$table = $this->t( 'subscriptions' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		$rows = $this->db->get_results( $this->db->prepare( "SELECT * FROM {$table} WHERE donor_id = %d ORDER BY id DESC LIMIT 100", $donor_id ), ARRAY_A );
		return array_map( static fn( array $row ): Subscription => Subscription::from_row( $row ), is_array( $rows ) ? $rows : array() );
	}

	/**
	 * One page of subscriptions, newest first.
	 *
	 * @param string $status   Status filter ('' = all; validated against the enum).
	 * @param int    $page     Page.
	 * @param int    $per_page Rows per page.
	 * @return array{items: list<Subscription>, total: int}
	 */
	public function subscription_page( string $status, int $page, int $per_page ): array {
		$table    = $this->t( 'subscriptions' );
		$status   = null === SubscriptionStatus::tryFrom( $status ) ? '' : $status;
		$per_page = max( 1, min( 100, $per_page ) );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Whitelisted table name.
		if ( '' === $status ) {
			$rows  = $this->db->get_results( $this->db->prepare( "SELECT * FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d", $per_page, $offset ), ARRAY_A );
			$total = $this->db->get_var( "SELECT COUNT(*) FROM {$table}" );
		} else {
			$rows  = $this->db->get_results( $this->db->prepare( "SELECT * FROM {$table} WHERE status = %s ORDER BY id DESC LIMIT %d OFFSET %d", $status, $per_page, $offset ), ARRAY_A );
			$total = $this->db->get_var( $this->db->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = %s", $status ) );
		}
		// phpcs:enable
		return array(
			'items' => array_map( static fn( array $row ): Subscription => Subscription::from_row( $row ), is_array( $rows ) ? $rows : array() ),
			'total' => (int) $total,
		);
	}
}
