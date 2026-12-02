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

defined( 'ABSPATH' ) || exit;

/**
 * Storage used by the donation flow. The WordPress implementation is
 * WpdbDonationStore; tests use an in-memory one.
 */
interface DonationStore {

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
	 * @param string $gateway  Gateway ID.
	 * @param string $event_id Gateway event ID.
	 * @param string $status   processed|ignored|error.
	 * @param string $error    Error (redacted, short).
	 * @param string $now      UTC datetime.
	 */
	public function finish_event( string $gateway, string $event_id, string $status, string $error, string $now ): void;

	/**
	 * Paid totals of a campaign.
	 *
	 * @param int  $campaign_id Campaign ID.
	 * @param Mode $mode        Payment mode.
	 * @return array{amount: int, count: int, donors: int}
	 */
	public function campaign_totals( int $campaign_id, Mode $mode ): array;
}
