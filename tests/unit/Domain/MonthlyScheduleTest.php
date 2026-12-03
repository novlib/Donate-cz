<?php
/**
 * Monthly due dates (spec 8.1: short months use their last day).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Domain;

use DonateCZ\Domain\MonthlySchedule;
use PHPUnit\Framework\TestCase;

final class MonthlyScheduleTest extends TestCase {

	/**
	 * @return array<string, array{0: string, 1: int, 2: int, 3: string}>
	 */
	public static function dates(): array {
		return array(
			'plain'                => array( '2027-03-15 10:00:00', 15, 1, '2027-04-15 10:00:00' ),
			'31st into February'   => array( '2027-01-31 08:30:00', 31, 1, '2027-02-28 08:30:00' ),
			'leap year'            => array( '2028-01-31 00:00:00', 31, 1, '2028-02-29 00:00:00' ),
			'back to the 31st'     => array( '2027-02-28 00:00:00', 31, 1, '2027-03-31 00:00:00' ),
			'30-day month'         => array( '2027-03-31 00:00:00', 31, 1, '2027-04-30 00:00:00' ),
			'year end'             => array( '2027-12-10 00:00:00', 10, 1, '2028-01-10 00:00:00' ),
			'several months'       => array( '2027-11-30 00:00:00', 30, 3, '2028-02-29 00:00:00' ),
			'twelve months'        => array( '2027-05-05 00:00:00', 5, 12, '2028-05-05 00:00:00' ),
			'day out of range low' => array( '2027-05-05 00:00:00', 0, 1, '2027-06-01 00:00:00' ),
		);
	}

	/**
	 * @dataProvider dates
	 */
	public function test_add_months( string $from, int $day, int $months, string $expected ): void {
		$this->assertSame( $expected, MonthlySchedule::add_months( $from, $day, $months ) );
	}

	public function test_day_of(): void {
		$this->assertSame( 31, MonthlySchedule::day_of( '2027-01-31 23:59:59' ) );
		$this->assertSame( 1, MonthlySchedule::day_of( '2027-02-01 00:00:00' ) );
	}

	public function test_invalid_date_is_rejected(): void {
		$this->expectException( \InvalidArgumentException::class );
		MonthlySchedule::add_months( 'tomorrow', 1 );
	}
}
