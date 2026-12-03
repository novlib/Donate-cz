<?php
/**
 * Monthly payment dates.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Domain;

defined( 'ABSPATH' ) || exit;

/**
 * Dates of monthly payments in UTC (spec 8.1): the same day every month,
 * or the last day of a month that is shorter (31 January → 28/29 February
 * → 31 March).
 */
final class MonthlySchedule {

	/**
	 * Date of the payment N months after a date, on the given day of month.
	 *
	 * @param string $from   UTC datetime "Y-m-d H:i:s".
	 * @param int    $day    Day of month (1–31).
	 * @param int    $months Months to add (default 1).
	 * @throws \InvalidArgumentException On an invalid date.
	 */
	public static function add_months( string $from, int $day, int $months = 1 ): string {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $from, new \DateTimeZone( 'UTC' ) );
		if ( false === $date ) {
			throw new \InvalidArgumentException( 'Invalid date.' );
		}
		$year  = (int) $date->format( 'Y' );
		$month = (int) $date->format( 'n' ) + $months;
		$year += intdiv( $month - 1, 12 );
		$month = 1 + ( ( $month + 11 ) % 12 );
		$last  = self::days_in_month( $year, $month );
		$day   = max( 1, min( 31, $day, $last ) );
		return sprintf( '%04d-%02d-%02d %s', $year, $month, $day, $date->format( 'H:i:s' ) );
	}

	/**
	 * Day of month of a UTC datetime.
	 *
	 * @param string $datetime UTC datetime.
	 */
	public static function day_of( string $datetime ): int {
		return max( 1, min( 31, (int) substr( $datetime, 8, 2 ) ) );
	}

	/**
	 * Number of days in a month.
	 *
	 * @param int $year  Year.
	 * @param int $month Month 1–12.
	 */
	private static function days_in_month( int $year, int $month ): int {
		return (int) ( new \DateTimeImmutable( sprintf( '%04d-%02d-01', $year, $month ), new \DateTimeZone( 'UTC' ) ) )->format( 't' );
	}
}
