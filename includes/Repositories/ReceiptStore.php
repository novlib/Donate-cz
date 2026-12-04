<?php
/**
 * Receipt storage.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Repositories;

use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Receipt;
use DonateCZ\Receipts\ReceiptNumberTaken;

defined( 'ABSPATH' ) || exit;

/**
 * Receipts are inserted and updated, never deleted.
 */
interface ReceiptStore {

	/**
	 * Inserts a receipt.
	 *
	 * @param Receipt $receipt Receipt.
	 * @return int New ID.
	 * @throws ReceiptNumberTaken When the number or sequence exists.
	 * @throws \RuntimeException On another database error.
	 */
	public function insert( Receipt $receipt ): int;

	/**
	 * Saves a receipt.
	 *
	 * @param Receipt $receipt Receipt.
	 * @throws \RuntimeException On a database error.
	 */
	public function update( Receipt $receipt ): void;

	/**
	 * Receipt by ID.
	 *
	 * @param int $id ID.
	 */
	public function find( int $id ): ?Receipt;

	/**
	 * Receipt by public ID.
	 *
	 * @param string $public_id UUID.
	 */
	public function find_by_public_id( string $public_id ): ?Receipt;

	/**
	 * Highest sequence of a series year (0 = none yet).
	 *
	 * @param Mode $mode        Live or test series.
	 * @param int  $series_year Year of issue.
	 */
	public function max_sequence( Mode $mode, int $series_year ): int;

	/**
	 * Receipts of a donor, newest first.
	 *
	 * @param int $donor_id Donor ID.
	 * @return list<Receipt>
	 */
	public function for_donor( int $donor_id ): array;

	/**
	 * Donors due an annual receipt: they have a paid donation in the period
	 * that is not on a valid receipt, and they asked for a receipt on a
	 * donation of the period or chose annual receipts.
	 *
	 * @param string $from     UTC start (inclusive).
	 * @param string $to       UTC end (exclusive).
	 * @param Mode   $mode     Mode.
	 * @param int    $after_id Donor ID to continue after.
	 * @param int    $limit    Batch size.
	 * @return list<int> Donor IDs, ascending.
	 */
	public function annual_donors( string $from, string $to, Mode $mode, int $after_id, int $limit ): array;

	/**
	 * Paid donations of a donor in the period that are not on a receipt.
	 *
	 * @param int    $donor_id Donor ID.
	 * @param string $from     UTC start (inclusive).
	 * @param string $to       UTC end (exclusive).
	 * @param Mode   $mode     Mode.
	 * @return list<int> Donation IDs.
	 */
	public function open_donations( int $donor_id, string $from, string $to, Mode $mode ): array;

	/**
	 * Valid receipts not e-mailed yet.
	 *
	 * @param int $limit Batch size.
	 * @return list<Receipt>
	 */
	public function unsent( int $limit ): array;

	/**
	 * Number of valid receipts not e-mailed yet.
	 */
	public function count_unsent(): int;

	/**
	 * Receipts of a tax year for the administration, newest first.
	 *
	 * @param int $year   Tax year (0 = all).
	 * @param int $offset Offset.
	 * @param int $limit  Page size.
	 * @return array{items: list<Receipt>, total: int}
	 */
	public function page( int $year, int $offset, int $limit ): array;

	/**
	 * Whether a donor wants an annual receipt every year.
	 *
	 * @param int  $donor_id Donor ID.
	 * @param bool $wanted   Choice.
	 */
	public function set_annual_receipt( int $donor_id, bool $wanted ): void;

	/**
	 * Whether a donor chose annual receipts.
	 *
	 * @param int $donor_id Donor ID.
	 */
	public function wants_annual_receipt( int $donor_id ): bool;
}
