<?php
/**
 * Versioned migrations, locking and safe mode.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Core;

use DonateCZ\Core\Migrator;
use DonateCZ\Core\Plugin;
use DonateCZ\Core\SafeMode;
use DonateCZ\Tests\Support\ArrayOptionStore;
use DonateCZ\Tests\Support\FakeLock;
use PHPUnit\Framework\TestCase;

final class MigratorTest extends TestCase {

	private ArrayOptionStore $options;
	private FakeLock $lock;

	/** @var list<int> */
	private array $ran = array();

	protected function setUp(): void {
		$this->options = new ArrayOptionStore();
		$this->lock    = new FakeLock();
		$this->ran     = array();
	}

	/**
	 * @param array<int, callable(): void> $migrations Migrations by version.
	 */
	private function migrator( array $migrations ): Migrator {
		return new Migrator( $this->options, $this->lock, new SafeMode( $this->options ), $migrations, static fn(): int => 1000 );
	}

	/**
	 * @return array<int, callable(): void>
	 */
	private function three(): array {
		return array(
			3 => function () {
				$this->ran[] = 3;
			},
			1 => function () {
				$this->ran[] = 1;
			},
			2 => function () {
				$this->ran[] = 2;
			},
		);
	}

	public function test_runs_pending_migrations_in_order_and_stores_version(): void {
		$m = $this->migrator( $this->three() );
		$this->assertTrue( $m->is_pending() );
		$this->assertSame( Migrator::MIGRATED, $m->run() );
		$this->assertSame( array( 1, 2, 3 ), $this->ran );
		$this->assertSame( 3, $m->current_version() );
		$this->assertFalse( $this->lock->held, 'Lock is released.' );
	}

	public function test_second_run_does_nothing(): void {
		$m = $this->migrator( $this->three() );
		$m->run();
		$this->ran = array();
		$this->assertSame( Migrator::UP_TO_DATE, $m->run() );
		$this->assertSame( array(), $this->ran );
	}

	public function test_only_newer_migrations_run(): void {
		$this->options->set( Migrator::VERSION_OPTION, 2 );
		$this->migrator( $this->three() )->run();
		$this->assertSame( array( 3 ), $this->ran );
	}

	public function test_concurrent_run_is_skipped_while_locked(): void {
		$this->lock->available = false;
		$m                     = $this->migrator( $this->three() );
		$this->assertSame( Migrator::LOCKED, $m->run() );
		$this->assertSame( array(), $this->ran );
		$this->assertSame( 0, $m->current_version() );
	}

	public function test_failure_keeps_last_good_version_and_enters_safe_mode(): void {
		$migrations    = $this->three();
		$migrations[2] = static function () {
			throw new \RuntimeException( 'Table dcz_donations could not be created.' );
		};
		$m             = $this->migrator( $migrations );

		$this->assertSame( Migrator::FAILED, $m->run() );
		$this->assertSame( 1, $m->current_version() );
		$this->assertSame( array( 1 ), $this->ran );
		$this->assertFalse( $this->lock->held );

		$safe = new SafeMode( $this->options );
		$this->assertTrue( $safe->is_active() );
		$info = $safe->info();
		$this->assertNotNull( $info );
		$this->assertSame( 2, $info['version'] );
		$this->assertStringContainsString( 'could not be created', $info['message'] );
	}

	public function test_successful_retry_leaves_safe_mode(): void {
		$switch     = new \ArrayObject( array( 'fail' => true ) );
		$migrations = array(
			1 => static function () use ( $switch ) {
				if ( true === $switch['fail'] ) {
					throw new \RuntimeException( 'boom' );
				}
			},
		);
		$m          = $this->migrator( $migrations );
		$m->run();
		$this->assertTrue( ( new SafeMode( $this->options ) )->is_active() );

		$switch['fail'] = false;
		$this->assertSame( Migrator::MIGRATED, $m->run() );
		$this->assertFalse( ( new SafeMode( $this->options ) )->is_active() );
	}

	public function test_safe_mode_message_is_redacted(): void {
		$m = $this->migrator(
			array(
				1 => static function () {
					throw new \RuntimeException( 'Access denied for token sk_' . 'live_abcdefghijkl' );
				},
			)
		);
		$m->run();
		$info = ( new SafeMode( $this->options ) )->info();
		$this->assertNotNull( $info );
		$this->assertStringNotContainsString( 'sk_' . 'live_abcdefghijkl', $info['message'] );
	}

	public function test_failed_migrations_do_not_retry_on_every_request(): void {
		$this->assertTrue( Plugin::should_run_migrations( true, false, '1.0.0', '1.0.0' ) );
		$this->assertFalse( Plugin::should_run_migrations( false, false, '1.0.0', '1.0.0' ) );
		$this->assertFalse( Plugin::should_run_migrations( true, true, '1.0.0', '1.0.0' ), 'Safe mode: wait for the retry button.' );
		$this->assertTrue( Plugin::should_run_migrations( true, true, '1.0.0', '1.0.1' ), 'An update retries automatically.' );
	}

	public function test_corrupted_safe_mode_option_is_ignored(): void {
		$this->options->set( SafeMode::OPTION, 'garbage' );
		$this->assertFalse( ( new SafeMode( $this->options ) )->is_active() );
	}
}
