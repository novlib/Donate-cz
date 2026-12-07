<?php
/**
 * Persistence of donors, donations and gateway events.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Repositories;

use DonateCZ\Domain\Donation;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\TotalsScope;
use DonateCZ\Domain\Subscription;

defined( 'ABSPATH' ) || exit;

/**
 * Storage used by the donation flow. The WordPress implementation is
 * WpdbDonationStore; tests use an in-memory one.
 */
interface DonationStore extends SubscriptionStore {

	/**
	 * Returns the donor ID for an e-mail, creating the donor when missing.
	 *
	 * An existing donor's stored details are never overwritten from a public
	 * form (anyone can type someone else's e-mail); only empty fields are filled.
	 *
	 * @param array<string, string> $donor Sanitized donor fields (email, first_name, last_name, …).
	 * @param string                $now   UTC datetime.
	 */
	public function find_or_create_donor( array $donor, string $now ): int;

	/**
	 * Inserts a donation and returns its ID.
	 *
	 * @param Donation $donation Donation (without ID).
	 */
	public function insert_donation( Donation $donation ): int;

	/**
	 * Saves a donation.
	 *
	 * @param Donation $donation Donation with ID.
	 */
	public function update_donation( Donation $donation ): void;

	/**
	 * Finds a donation by its public ID.
	 *
	 * @param string $public_id UUID.
	 */
	public function find_donation( string $public_id ): ?Donation;

	/**
	 * Records a gateway event for idempotency.
	 *
	 * @param string $gateway      Gateway ID.
	 * @param string $event_id     Gateway event ID.
	 * @param string $type         Normalized type.
	 * @param string $payload_hash SHA-256 of the payload.
	 * @param string $now          UTC datetime.
	 * @return bool False when the event was already recorded (duplicate delivery).
	 */
	public function record_event( string $gateway, string $event_id, string $type, string $payload_hash, string $now ): bool;

	/**
	 * Stores the outcome of an event.
	 *
	 * @param string   $gateway  Gateway ID.
	 * @param string   $event_id Gateway event ID.
	 * @param string   $status   processed|ignored|error.
	 * @param string   $error       Error (redacted, short).
	 * @param string   $now         UTC datetime.
	 * @param int|null $donation_id Donation the event belongs to.
	 */
	public function finish_event( string $gateway, string $event_id, string $status, string $error, string $now, ?int $donation_id = null ): void;

	/**
	 * Removes a recorded event so that a redelivery is processed again
	 * (used when the event could not be applied for a temporary reason).
	 *
	 * @param string $gateway  Gateway ID.
	 * @param string $event_id Gateway event ID.
	 */
	public function forget_event( string $gateway, string $event_id ): void;

	/**
	 * Events of a donation, newest first.
	 *
	 * @param int $donation_id Donation ID.
	 * @return list<array{gateway: string, event_id: string, event_type: string, status: string, error: string, received_at: string}>
	 */
	public function donation_events( int $donation_id ): array;

	/**
	 * Finds a donation by its internal ID (administration only).
	 *
	 * @param int $id Donation ID.
	 */
	public function find_donation_by_id( int $id ): ?Donation;

	/**
	 * Donor fields.
	 *
	 * @param int $id Donor ID.
	 * @return array<string, string>|null
	 */
	public function find_donor( int $id ): ?array;

	/**
	 * Counted totals by the rule of the administration (TotalsScope): of a
	 * campaign, of a donor, or of all donations when both are 0.
	 *
	 * @param TotalsScope $scope       Which donations count.
	 * @param int         $campaign_id Campaign ID; 0 = any.
	 * @param int         $donor_id    Donor ID; 0 = any.
	 * @return array{amount: int, count: int, test_count: int, first: string, last: string}
	 */
	public function totals( TotalsScope $scope, int $campaign_id = 0, int $donor_id = 0 ): array;

	/**
	 * Paid totals of a campaign.
	 *
	 * @param int  $campaign_id Campaign ID.
	 * @param Mode $mode        Payment mode.
	 * @return array{amount: int, count: int, donors: int}
	 */
	public function campaign_totals( int $campaign_id, Mode $mode ): array;

	/**
	 * Latest paid donations for the public donor list (renewals of monthly
	 * donations aside, so a monthly donor appears once per start).
	 *
	 * @param int  $campaign_id Campaign (0 = all).
	 * @param Mode $mode        Payment mode.
	 * @param int  $limit       Rows (1-100).
	 * @return list<array{first_name: string, last_name: string, company: string, donor_status: string, anonymous: bool, amount: int, currency: string, paid_at: string}>
	 */
	public function recent_public_donations( int $campaign_id, Mode $mode, int $limit ): array;

	/**
	 * Finds a donation by the gateway's payment ID.
	 *
	 * @param string $gateway    Gateway ID.
	 * @param string $payment_id Payment ID at the gateway.
	 */
	public function find_donation_by_gateway_payment( string $gateway, string $payment_id ): ?Donation;

	/**
	 * Donations of a donor, newest first.
	 *
	 * @param int $donor_id Donor ID.
	 * @param int $limit    Maximum rows.
	 * @return list<Donation>
	 */
	public function donor_donations( int $donor_id, int $limit ): array;

	/**
	 * Active donor ID for an e-mail address.
	 *
	 * @param string $email Normalized e-mail.
	 */
	public function find_donor_by_email( string $email ): ?int;

	/**
	 * Pending donations with a gateway payment, created in a time window,
	 * least recently touched first (pending-payments check, spec 7.9).
	 *
	 * @param string $created_from UTC datetime, inclusive.
	 * @param string $created_to   UTC datetime, inclusive.
	 * @param int    $limit        Maximum rows.
	 * @return list<Donation>
	 */
	public function pending_donations( string $created_from, string $created_to, int $limit ): array;

	/**
	 * Pending one-time and first monthly payments created before a time
	 * (they are abandoned, spec 7.9). Monthly renewals are left to their
	 * schedulers.
	 *
	 * @param string $created_before UTC datetime, exclusive.
	 * @param int    $limit          Maximum rows.
	 * @return list<Donation>
	 */
	public function stale_donations( string $created_before, int $limit ): array;

	/**
	 * Whether a variable symbol is used by a donation or a subscription
	 * (OPEN-QUESTIONS 17: the generator checks both tables).
	 *
	 * @param string $variable_symbol Variable symbol.
	 */
	public function variable_symbol_taken( string $variable_symbol ): bool;

	/**
	 * Donation awaiting a bank transfer with a variable symbol.
	 *
	 * @param string $variable_symbol Variable symbol.
	 */
	public function find_donation_by_variable_symbol( string $variable_symbol ): ?Donation;

	/**
	 * Subscription with a variable symbol (standing orders).
	 *
	 * @param string $variable_symbol Variable symbol.
	 */
	public function find_subscription_by_variable_symbol( string $variable_symbol ): ?Subscription;

	/**
	 * Donations awaiting a bank transfer created before a time, oldest first.
	 *
	 * @param string $created_before UTC datetime, exclusive.
	 * @param int    $limit          Maximum rows.
	 * @return list<Donation>
	 */
	public function awaiting_transfers( string $created_before, int $limit ): array;
}
