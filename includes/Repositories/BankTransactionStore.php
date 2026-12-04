<?php
/**
 * Persistence of bank movements.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Repositories;

use DonateCZ\Banking\BankTransaction;

defined( 'ABSPATH' ) || exit;

/**
 * Stored incoming movements (table dcz_bank_transactions).
 */
interface BankTransactionStore {

	/**
	 * Stores a movement unless the same one (provider, account, external ID)
	 * is stored already: the same bank movement is never processed twice.
	 *
	 * @param BankTransaction $transaction Movement.
	 * @param string          $now         UTC datetime.
	 * @return int|null New ID, null for a duplicate.
	 */
	public function insert( BankTransaction $transaction, string $now ): ?int;

	/**
	 * Saves the matching result (status, donation, reason).
	 *
	 * @param BankTransaction $transaction Stored movement.
	 */
	public function update( BankTransaction $transaction ): void;

	/**
	 * Movement by ID.
	 *
	 * @param int $id ID.
	 */
	public function find( int $id ): ?BankTransaction;

	/**
	 * Newest movements, optionally of one status.
	 *
	 * @param int    $limit  Maximum rows.
	 * @param string $status Status, '' = all.
	 * @return list<BankTransaction>
	 */
	public function recent( int $limit, string $status = '' ): array;

	/**
	 * Number of movements per status.
	 *
	 * @return array<string, int>
	 */
	public function counts(): array;

	/**
	 * Erases the payer's name, account and message of movements stored
	 * before a time (retention, owner decision 4. 12. 2026, point 5).
	 *
	 * @param string $before UTC datetime.
	 * @return int Rows changed.
	 */
	public function forget_counterparties( string $before ): int;
}
