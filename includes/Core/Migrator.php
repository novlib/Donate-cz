<?php
/**
 * Versioned database migrations.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Runs forward-only, idempotent migrations keyed by an integer schema
 * version stored in "dcz_db_version" (spec 3, 22.1).
 */
final class Migrator {

	public const VERSION_OPTION = 'dcz_db_version';

	public const UP_TO_DATE = 'up_to_date';
	public const MIGRATED   = 'migrated';
	public const LOCKED     = 'locked';
	public const FAILED     = 'failed';

	/**
	 * Migrations by version.
	 *
	 * @var array<int, callable(): void>
	 */
	private array $migrations;

	/**
	 * Clock.
	 *
	 * @var \Closure(): int
	 */
	private \Closure $clock;

	/**
	 * Constructor.
	 *
	 * @param OptionStore                  $options    Storage.
	 * @param MigrationLock                $lock       Lock against concurrent runs.
	 * @param SafeMode                     $safe_mode  Safe mode switch.
	 * @param array<int, callable(): void> $migrations Migrations by version (> 0).
	 * @param (\Closure(): int)|null       $clock      Clock.
	 */
	public function __construct(
		private OptionStore $options,
		private MigrationLock $lock,
		private SafeMode $safe_mode,
		array $migrations,
		?\Closure $clock = null
	) {
		ksort( $migrations );
		$this->migrations = $migrations;
		$this->clock      = $clock ?? static fn(): int => time();
	}

	/**
	 * Installed schema version.
	 */
	public function current_version(): int {
		return (int) $this->options->get( self::VERSION_OPTION, 0 );
	}

	/**
	 * Latest schema version known to the code.
	 */
	public function target_version(): int {
		return array() === $this->migrations ? 0 : (int) array_key_last( $this->migrations );
	}

	/**
	 * Whether migrations are pending.
	 */
	public function is_pending(): bool {
		return $this->current_version() < $this->target_version();
	}

	/**
	 * Runs pending migrations.
	 *
	 * Each migration bumps the stored version right after it succeeds, so a
	 * failure leaves the version at the last good step. On failure the plugin
	 * enters safe mode; a later successful run leaves it.
	 *
	 * @return string One of the class result constants.
	 */
	public function run(): string {
		if ( ! $this->is_pending() ) {
			return self::UP_TO_DATE;
		}
		if ( ! $this->lock->acquire() ) {
			return self::LOCKED;
		}

		$version = 0;
		try {
			// Another request may have finished while this one waited.
			$current = $this->current_version();
			foreach ( $this->migrations as $version => $migration ) {
				if ( $version <= $current ) {
					continue;
				}
				$migration();
				$this->options->set( self::VERSION_OPTION, $version, true );
			}
			$this->safe_mode->clear();
			return self::MIGRATED;
		} catch ( \Throwable $e ) {
			$this->safe_mode->enter( $e->getMessage(), $version, ( $this->clock )() );
			return self::FAILED;
		} finally {
			$this->lock->release();
		}
	}
}
