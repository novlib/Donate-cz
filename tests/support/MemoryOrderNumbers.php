<?php
/**
 * In-memory order numbers for unit tests.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use DonateCZ\Payments\OrderNumbers;

final class MemoryOrderNumbers implements OrderNumbers {

	/** @var array<int, array{0: int, 1: string}> */
	public array $numbers = array();

	public function __construct( public int $base = 1_800_000_000 ) {
	}

	public function next( int $donation_id, string $gateway, string $now ): int {
		unset( $now );
		$number                   = $this->base + count( $this->numbers ) + 1;
		$this->numbers[ $number ] = array( $donation_id, $gateway );
		return $number;
	}

	public function donation_id( int $number, string $gateway ): ?int {
		$row = $this->numbers[ $number ] ?? null;
		return null !== $row && $row[1] === $gateway ? $row[0] : null;
	}
}
