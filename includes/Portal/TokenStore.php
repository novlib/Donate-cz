<?php
/**
 * Storage of portal login links and sessions.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Portal;

defined( 'ABSPATH' ) || exit;

/**
 * Only SHA-256 hashes of tokens are stored (spec 9, 23.1): a database leak
 * does not give access to the portal.
 */
interface TokenStore {

	/**
	 * Stores a token hash.
	 *
	 * @param string $purpose    PortalAuth::PURPOSE_*.
	 * @param string $hash       SHA-256 hex of the token.
	 * @param int    $donor_id   Donor.
	 * @param string $expires_at UTC datetime.
	 * @param string $now        UTC datetime.
	 */
	public function insert( string $purpose, string $hash, int $donor_id, string $expires_at, string $now ): void;

	/**
	 * Uses a single-use token: marks it used atomically and returns its
	 * donor, or null when it is unknown, expired or already used.
	 *
	 * @param string $purpose Purpose.
	 * @param string $hash    Token hash.
	 * @param string $now     UTC datetime.
	 */
	public function consume( string $purpose, string $hash, string $now ): ?int;

	/**
	 * Donor of a valid (unexpired, unused) token, or null.
	 *
	 * @param string $purpose Purpose.
	 * @param string $hash    Token hash.
	 * @param string $now     UTC datetime.
	 */
	public function find( string $purpose, string $hash, string $now ): ?int;

	/**
	 * Deletes a token (logout).
	 *
	 * @param string $hash Token hash.
	 */
	public function delete( string $hash ): void;

	/**
	 * Deletes all tokens of a donor (GDPR erasure).
	 *
	 * @param int $donor_id Donor.
	 */
	public function delete_for_donor( int $donor_id ): void;

	/**
	 * Deletes a donor's tokens of the given purposes (used or not).
	 *
	 * @param int          $donor_id Donor.
	 * @param list<string> $purposes Purposes.
	 */
	public function delete_purposes( int $donor_id, array $purposes ): void;

	/**
	 * Deletes expired and used tokens.
	 *
	 * @param string $now UTC datetime.
	 * @return int Deleted rows.
	 */
	public function prune( string $now ): int;
}
