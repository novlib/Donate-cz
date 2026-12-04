<?php
/**
 * In-memory portal token store for tests.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use DonateCZ\Portal\TokenStore;

final class MemoryTokenStore implements TokenStore {

	/** @var array<string, array{purpose: string, donor_id: int, expires_at: string, used_at: string|null, created_at: string}> */
	public array $rows = array();

	public function insert( string $purpose, string $hash, int $donor_id, string $expires_at, string $now ): void {
		$this->rows[ $hash ] = array(
			'purpose'    => $purpose,
			'donor_id'   => $donor_id,
			'expires_at' => $expires_at,
			'used_at'    => null,
			'created_at' => $now,
		);
	}

	public function consume( string $purpose, string $hash, string $now ): ?int {
		$donor = $this->find( $purpose, $hash, $now );
		if ( null !== $donor ) {
			$this->rows[ $hash ]['used_at'] = $now;
		}
		return $donor;
	}

	public function find( string $purpose, string $hash, string $now ): ?int {
		$row = $this->rows[ $hash ] ?? null;
		if ( null === $row || $row['purpose'] !== $purpose || null !== $row['used_at'] || $row['expires_at'] <= $now ) {
			return null;
		}
		return $row['donor_id'];
	}

	public function delete( string $hash ): void {
		unset( $this->rows[ $hash ] );
	}

	public function delete_for_donor( int $donor_id ): void {
		$this->rows = array_filter( $this->rows, static fn( array $row ): bool => $row['donor_id'] !== $donor_id );
	}

	public function delete_purposes( int $donor_id, array $purposes ): void {
		$this->rows = array_filter( $this->rows, static fn( array $row ): bool => $row['donor_id'] !== $donor_id || ! in_array( $row['purpose'], $purposes, true ) );
	}

	public function prune( string $now ): int {
		$before     = count( $this->rows );
		$this->rows = array_filter( $this->rows, static fn( array $row ): bool => $row['expires_at'] > $now && null === $row['used_at'] );
		return $before - count( $this->rows );
	}
}
