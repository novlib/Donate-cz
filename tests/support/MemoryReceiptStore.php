<?php
/**
 * In-memory receipt store.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Receipt;
use DonateCZ\Receipts\ReceiptNumberTaken;
use DonateCZ\Repositories\ReceiptStore;

/**
 * Enforces the unique keys of dcz_receipts (number, public ID, series).
 */
final class MemoryReceiptStore implements ReceiptStore {

	/** @var array<int, array<string, mixed>> */
	public array $rows = array();

	/**
	 * Called before every insert (simulates a parallel request).
	 *
	 * @var \Closure(): void|null
	 */
	public ?\Closure $before_insert = null;

	public function __construct( private MemoryDonationStore $donations ) {
	}

	public function insert( Receipt $receipt ): int {
		if ( null !== $this->before_insert ) {
			$hook                = $this->before_insert;
			$this->before_insert = null;
			$hook();
		}
		$row = $receipt->to_row();
		foreach ( $this->rows as $existing ) {
			if ( $existing['number'] === $row['number'] || $existing['public_id'] === $row['public_id']
				|| ( $existing['mode'] === $row['mode'] && $existing['series_year'] === $row['series_year'] && $existing['sequence'] === $row['sequence'] ) ) {
				throw new ReceiptNumberTaken( 'Duplicate entry' );
			}
		}
		$id                = count( $this->rows ) + 1;
		$this->rows[ $id ] = array( 'id' => $id ) + $row;
		return $id;
	}

	public function update( Receipt $receipt ): void {
		$this->rows[ $receipt->id ] = array( 'id' => $receipt->id ) + $receipt->to_row();
	}

	public function find( int $id ): ?Receipt {
		return isset( $this->rows[ $id ] ) ? Receipt::from_row( $this->rows[ $id ] ) : null;
	}

	public function find_by_public_id( string $public_id ): ?Receipt {
		foreach ( $this->rows as $row ) {
			if ( $row['public_id'] === $public_id ) {
				return Receipt::from_row( $row );
			}
		}
		return null;
	}

	public function max_sequence( Mode $mode, int $series_year ): int {
		$max = 0;
		foreach ( $this->rows as $row ) {
			if ( $row['mode'] === $mode->value && $row['series_year'] === $series_year ) {
				$max = max( $max, (int) $row['sequence'] );
			}
		}
		return $max;
	}

	public function for_donor( int $donor_id ): array {
		$out = array();
		foreach ( array_reverse( $this->rows ) as $row ) {
			if ( $row['donor_id'] === $donor_id ) {
				$out[] = Receipt::from_row( $row );
			}
		}
		return $out;
	}

	public function annual_donors( string $from, string $to, Mode $mode, int $after_id, int $limit ): array {
		$ids = array();
		foreach ( $this->paid( $from, $to, $mode ) as $row ) {
			$donor = (int) $row['donor_id'];
			if ( null !== $row['receipt_id'] || $donor <= $after_id || 'anonymized' === ( $this->donations->donors[ $donor ]['status'] ?? 'active' ) ) {
				continue;
			}
			$wants = ! empty( $this->donations->donors[ $donor ]['annual_receipt'] );
			foreach ( $this->paid( $from, $to, $mode ) as $other ) {
				$wants = $wants || ( (int) $other['donor_id'] === $donor && ! empty( $other['tax_receipt_requested'] ) );
			}
			if ( $wants ) {
				$ids[ $donor ] = $donor;
			}
		}
		ksort( $ids );
		return array_slice( array_values( $ids ), 0, $limit );
	}

	public function open_donations( int $donor_id, string $from, string $to, Mode $mode ): array {
		$ids = array();
		foreach ( $this->paid( $from, $to, $mode ) as $row ) {
			if ( (int) $row['donor_id'] === $donor_id && null === $row['receipt_id'] ) {
				$ids[] = (int) $row['id'];
			}
		}
		return $ids;
	}

	public function unsent( int $limit ): array {
		$out = array();
		foreach ( $this->rows as $row ) {
			if ( null === $row['sent_at'] && null === $row['voided_at'] ) {
				$out[] = Receipt::from_row( $row );
			}
		}
		return array_slice( $out, 0, $limit );
	}

	public function count_unsent(): int {
		return count( $this->unsent( PHP_INT_MAX ) );
	}

	public function page( int $year, int $offset, int $limit ): array {
		$out = array();
		foreach ( array_reverse( $this->rows ) as $row ) {
			if ( 0 === $year || $row['year'] === $year ) {
				$out[] = Receipt::from_row( $row );
			}
		}
		return array(
			'items' => array_slice( $out, $offset, $limit ),
			'total' => count( $out ),
		);
	}

	public function set_annual_receipt( int $donor_id, bool $wanted ): void {
		if ( isset( $this->donations->donors[ $donor_id ] ) ) {
			$this->donations->donors[ $donor_id ]['annual_receipt'] = $wanted ? '1' : '0';
		}
	}

	public function wants_annual_receipt( int $donor_id ): bool {
		return '1' === ( $this->donations->donors[ $donor_id ]['annual_receipt'] ?? '0' );
	}

	/**
	 * Paid donations in a period.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function paid( string $from, string $to, Mode $mode ): array {
		$out = array();
		foreach ( $this->donations->donations as $row ) {
			$status = (string) $row['status'];
			$paid   = (string) ( $row['paid_at'] ?? '' );
			if ( in_array( $status, array( DonationStatus::Paid->value, DonationStatus::PartiallyRefunded->value ), true ) && $row['mode'] === $mode->value && $paid >= $from && $paid < $to && null !== $row['donor_id'] ) {
				$out[] = $row;
			}
		}
		return $out;
	}
}
