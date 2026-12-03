<?php
/**
 * Health of the hourly renewal task (system status, OPEN-QUESTIONS 59).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Core;

use DonateCZ\Core\Cron;
use DonateCZ\Tests\Support\WpTestCase;

final class CronHealthTest extends WpTestCase {

	private const NOW = 1798761600;

	public function test_on_time_task_is_ok(): void {
		$this->assertSame( 'ok', Cron::renewals_health( self::NOW + 1800, self::NOW - 1800, false, self::NOW )[0] );
		$this->assertSame( 'ok', Cron::renewals_health( self::NOW + 1800, 0, false, self::NOW )[0], 'Not run yet after activation.' );
	}

	public function test_missing_schedule_is_reported(): void {
		$this->assertSame( 'warning', Cron::renewals_health( false, self::NOW - 600, false, self::NOW )[0] );
	}

	public function test_pending_payments_task_health(): void {
		$this->assertSame( 'ok', Cron::pending_health( self::NOW + 300, self::NOW - 300, 600, self::NOW )[0] );
		$this->assertSame( 'ok', Cron::pending_health( self::NOW + 300, 0, 600, self::NOW )[0] );
		$this->assertSame( 'warning', Cron::pending_health( false, self::NOW - 300, 600, self::NOW )[0] );
		list( $status, $message ) = Cron::pending_health( self::NOW - 3600, self::NOW - 4000, 600, self::NOW );
		$this->assertSame( 'warning', $status );
		$this->assertStringContainsString( 'system cron', $message );
		$this->assertSame( 'warning', Cron::pending_health( self::NOW + 300, self::NOW - 7200, 600, self::NOW )[0], 'Scheduled, but nothing ran.' );
	}

	public function test_late_task_is_reported_with_the_cron_hint(): void {
		list( $status, $message ) = Cron::renewals_health( self::NOW - Cron::RENEWALS_LATE - 1, self::NOW - 4 * 3600, false, self::NOW );
		$this->assertSame( 'warning', $status );
		$this->assertStringContainsString( 'system cron', $message );
		$this->assertStringNotContainsString( 'DISABLE_WP_CRON', $message );

		list( $status, $message ) = Cron::renewals_health( self::NOW + 600, self::NOW - 5 * 3600, true, self::NOW );
		$this->assertSame( 'warning', $status, 'Scheduled, but nothing ran for hours.' );
		$this->assertStringContainsString( 'DISABLE_WP_CRON', $message );
	}
}
