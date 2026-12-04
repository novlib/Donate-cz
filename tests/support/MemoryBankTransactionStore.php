<?php
/**
 * In-memory bank movements for tests.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use DonateCZ\Banking\BankTransaction;
use DonateCZ\Repositories\BankTransactionStore;

final class MemoryBankTransactionStore implements BankTransactionStore {

	/** @var array<int, array<string, mixed>> */
	public array $rows = array();

	public bool $fail = false;

	public function insert( BankTransaction $transaction, string $now ): ?int {
		if ( $this->fail ) {
			throw new \RuntimeException( 'Database is down.' );
		}
		foreach ( $this->rows as $row ) {
			if ( $row['provider'] === $transaction->provider && $row['account'] === $transaction->account && $row['external_id'] === $transaction->external_id ) {
				return null;
			}
		}
		$id                = count( $this->rows ) + 1;
		$this->rows[ $id ] = array( 'id' => $id ) + $transaction->to_row( $now );
		return $id;
	}

	public function update( BankTransaction $transaction ): void {
		if ( null === $transaction->id || ! isset( $this->rows[ $transaction->id ] ) ) {
			return;
		}
		$row                            = $transaction->to_row( (string) $this->rows[ $transaction->id ]['created_at'] );
		$this->rows[ $transaction->id ] = array( 'id' => $transaction->id ) + $row;
	}

	public function find( int $id ): ?BankTransaction {
		return isset( $this->rows[ $id ] ) ? BankTransaction::from_row( $this->rows[ $id ] ) : null;
	}

	public function recent( int $limit, string $status = '' ): array {
		$rows = array_filter( $this->rows, static fn( array $r ): bool => '' === $status || $r['status'] === $status );
		$rows = array_reverse( array_values( $rows ) );
		return array_slice( array_map( static fn( array $r ): BankTransaction => BankTransaction::from_row( $r ), $rows ), 0, $limit );
	}

	public function forget_counterparties( string $before ): int {
		$changed = 0;
		foreach ( $this->rows as $id => $row ) {
			if ( (string) $row['created_at'] < $before && ( '' !== $row['counterparty_name'] || '' !== $row['counterparty_account'] || '' !== $row['message'] ) ) {
				$this->rows[ $id ] = array_merge(
					$row,
					array(
						'counterparty_name'    => '',
						'counterparty_account' => '',
						'message'              => '',
					)
				);
				++$changed;
			}
		}
		return $changed;
	}

	public function counts(): array {
		$out = array();
		foreach ( $this->rows as $row ) {
			$out[ (string) $row['status'] ] = ( $out[ (string) $row['status'] ] ?? 0 ) + 1;
		}
		return $out;
	}
}
