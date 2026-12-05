<?php
/**
 * Period presets of the dashboard.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Reports;

use DonateCZ\Reports\Period;
use PHPUnit\Framework\TestCase;

final class PeriodTest extends TestCase {

	/**
	 * Monday 15 March 2027, 12:00 in Prague.
	 */
	private const NOW = 1_805_108_400;

	private static function period( string $preset ): Period {
		return Period::from_request( $preset, '', '', self::NOW, new \DateTimeZone( 'Europe/Prague' ) );
	}

	public function test_last_7_days_and_the_week_before(): void {
		$week = self::period( 'last7' );
		$this->assertSame( array( '2027-03-09', '2027-03-15' ), $week->label_days() );
		$this->assertSame( 7, $week->days() );
		$this->assertSame( array( '2027-03-02', '2027-03-08' ), $week->previous()->label_days() );
		$this->assertSame( '2027-03-08 23:00:00', $week->utc_from() );
	}

	public function test_last_12_months_including_this_one(): void {
		$year = self::period( 'last12m' );
		$this->assertSame( array( '2026-04-01', '2027-03-31' ), $year->label_days() );
		$this->assertSame( 'month', $year->buckets()['unit'] );
		$this->assertCount( 12, $year->buckets()['keys'] );
		$this->assertSame( array( '2025-04-01', '2026-03-31' ), $year->previous()->label_days() );
	}

	public function test_presets_are_listed(): void {
		foreach ( array( 'last7', 'last30', 'last12m' ) as $preset ) {
			$this->assertContains( $preset, Period::PRESETS );
			$this->assertSame( $preset, self::period( $preset )->preset );
		}
	}
}
