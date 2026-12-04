<?php
/**
 * Site-local calendar for receipts.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Receipts;

defined( 'ABSPATH' ) || exit;

/**
 * Dates are stored in UTC, but the tax year is the local calendar year: a
 * gift made on 1 January at 00:30 in Prague is 31 December in UTC and
 * still belongs to the new year.
 */
final class LocalTime {

	/**
	 * Constructor.
	 *
	 * @param \DateTimeZone $zone   Site time zone.
	 * @param string        $format Date format for the PDF.
	 */
	public function __construct( private \DateTimeZone $zone, private string $format = 'j. n. Y' ) {
	}

	/**
	 * UTC bounds of a local calendar year: [start, end).
	 *
	 * @param int $year Year.
	 * @return array{0: string, 1: string}
	 */
	public function year_bounds( int $year ): array {
		$utc   = new \DateTimeZone( 'UTC' );
		$start = ( new \DateTimeImmutable( sprintf( '%04d-01-01 00:00:00', $year ), $this->zone ) )->setTimezone( $utc );
		$end   = ( new \DateTimeImmutable( sprintf( '%04d-01-01 00:00:00', $year + 1 ), $this->zone ) )->setTimezone( $utc );
		return array( $start->format( 'Y-m-d H:i:s' ), $end->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * Local year of a UTC datetime or Unix time.
	 *
	 * @param string|int $utc UTC datetime or Unix time.
	 */
	public function year( string|int $utc ): int {
		return (int) $this->local( $utc )->format( 'Y' );
	}

	/**
	 * Local date for display.
	 *
	 * @param string|int $utc UTC datetime or Unix time.
	 */
	public function date( string|int $utc ): string {
		return $this->local( $utc )->format( $this->format );
	}

	/**
	 * Local date and time.
	 *
	 * @param string|int $utc UTC datetime or Unix time.
	 */
	private function local( string|int $utc ): \DateTimeImmutable {
		$time = is_int( $utc ) ? '@' . $utc : $utc . ' UTC';
		try {
			return ( new \DateTimeImmutable( $time ) )->setTimezone( $this->zone );
		} catch ( \Exception $e ) {
			unset( $e );
			return ( new \DateTimeImmutable( '@0' ) )->setTimezone( $this->zone );
		}
	}
}
