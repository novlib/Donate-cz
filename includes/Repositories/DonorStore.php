<?php
/**
 * Donor records for the administration and the privacy tools.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Repositories;

use DonateCZ\Domain\TotalsScope;

defined( 'ABSPATH' ) || exit;

/**
 * Donor rows are arrays of column => string (as $wpdb returns them).
 * Every method works on internal IDs; the administration looks donors up
 * by their public ID first.
 */
interface DonorStore {

	/**
	 * A donor row.
	 *
	 * @param int $id Donor ID.
	 * @return array<string, string>|null
	 */
	public function find( int $id ): ?array;

	/**
	 * A donor ID by public ID.
	 *
	 * @param string $public_id Public ID.
	 */
	public function id_by_public_id( string $public_id ): ?int;

	/**
	 * Updates columns of a donor (the caller whitelists and sanitizes them).
	 *
	 * @param int                   $id     Donor ID.
	 * @param array<string, string> $fields Column => value ('' for NULL in date columns).
	 * @param string                $now    UTC now.
	 */
	public function update( int $id, array $fields, string $now ): void;

	/**
	 * Lifetime figures from paid donations (net of refunds), per currency.
	 *
	 * @param int              $id    Donor ID.
	 * @param TotalsScope|null $scope Which modes count; null = live only.
	 * @return array{count: int, totals: array<string, int>, first: string, last: string}
	 */
	public function lifetime( int $id, ?TotalsScope $scope = null ): array;

	/**
	 * Notes about a donor, newest first.
	 *
	 * @param int $id Donor ID.
	 * @return list<array{id: int, user_id: int, text: string, created_at: string}>
	 */
	public function notes( int $id ): array;

	/**
	 * Adds a note.
	 *
	 * @param int    $id      Donor ID.
	 * @param int    $user_id Author.
	 * @param string $text    Plain text.
	 * @param string $now     UTC now.
	 */
	public function add_note( int $id, int $user_id, string $text, string $now ): void;

	/**
	 * Moves donations, monthly donations, receipts, notes and sign-in tokens
	 * from one donor to another.
	 *
	 * @param int $from Donor that goes away.
	 * @param int $to   Donor that stays.
	 */
	public function reassign( int $from, int $to ): void;

	/**
	 * Recomputes the stored summary columns (total_donated, donations_count,
	 * first_donation_at, last_donation_at) from the donations: paid and
	 * partially refunded live donations in CZK, net of refunds
	 * (OPEN-QUESTIONS 49).
	 *
	 * @param int $id Donor ID; 0 = every donor.
	 */
	public function refresh_summary( int $id = 0 ): void;

	/**
	 * Deletes a donor row (after reassign()).
	 *
	 * @param int $id Donor ID.
	 */
	public function delete( int $id ): void;

	/**
	 * Clears what no receipt needs: messages, dedications, IP hashes and
	 * UTM of the donor's donations, notes and sign-in tokens.
	 *
	 * @param int $id Donor ID.
	 */
	public function scrub_activity( int $id ): void;

	/**
	 * Removes the donor's personal data from receipt snapshots and returns
	 * the PDF paths to delete.
	 *
	 * @param int $id Donor ID.
	 * @return list<string> Stored PDF paths.
	 */
	public function scrub_receipts( int $id ): array;

	/**
	 * Donors whose postponed anonymization is due.
	 *
	 * @param string $now   UTC now.
	 * @param int    $limit Batch size.
	 * @return list<int>
	 */
	public function due_anonymization( string $now, int $limit ): array;

	/**
	 * Active donors with no donation since a time (by the latest donation,
	 * or the donor's creation when there is none).
	 *
	 * @param string $before UTC time.
	 * @param int    $limit  Batch size.
	 * @return list<int>
	 */
	public function inactive( string $before, int $limit ): array;

	/**
	 * Donor IDs with an e-mail address (WordPress privacy tools).
	 *
	 * @param string $email E-mail.
	 * @return list<int>
	 */
	public function ids_by_email( string $email ): array;

	/**
	 * Tag columns (",a,b,") of the donors that have tags.
	 *
	 * @return list<string>
	 */
	public function tag_columns(): array;
}
