<?php
/**
 * Operational log.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Writes to the dcz_log table. Everything passes through the Redactor and
 * logging never throws: a broken log must not break a payment.
 */
final class Logger {

	public const DEBUG   = 'debug';
	public const INFO    = 'info';
	public const WARNING = 'warning';
	public const ERROR   = 'error';

	private const LEVELS = array(
		self::DEBUG   => 0,
		self::INFO    => 1,
		self::WARNING => 2,
		self::ERROR   => 3,
	);

	/**
	 * Clock returning the current UTC time.
	 *
	 * @var \Closure(): int
	 */
	private \Closure $clock;

	/**
	 * Constructor.
	 *
	 * @param TableWriter            $writer    Storage.
	 * @param string                 $min_level Lowest level that is stored.
	 * @param (\Closure(): int)|null $clock     Clock (tests inject one).
	 */
	public function __construct( private TableWriter $writer, private string $min_level = self::INFO, ?\Closure $clock = null ) {
		$this->clock = $clock ?? static fn(): int => time();
	}

	/**
	 * Logs a debug message.
	 *
	 * @param string       $source  Component, e.g. "stripe".
	 * @param string       $message Message.
	 * @param array<mixed> $context Context (redacted before storing).
	 */
	public function debug( string $source, string $message, array $context = array() ): void {
		$this->log( self::DEBUG, $source, $message, $context );
	}

	/**
	 * Logs an informational message.
	 *
	 * @param string       $source  Component.
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 */
	public function info( string $source, string $message, array $context = array() ): void {
		$this->log( self::INFO, $source, $message, $context );
	}

	/**
	 * Logs a warning.
	 *
	 * @param string       $source  Component.
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 */
	public function warning( string $source, string $message, array $context = array() ): void {
		$this->log( self::WARNING, $source, $message, $context );
	}

	/**
	 * Logs an error.
	 *
	 * @param string       $source  Component.
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 */
	public function error( string $source, string $message, array $context = array() ): void {
		$this->log( self::ERROR, $source, $message, $context );
	}

	/**
	 * Stores a log entry when its level is high enough.
	 *
	 * @param string       $level   Level.
	 * @param string       $source  Component.
	 * @param string       $message Message.
	 * @param array<mixed> $context Context.
	 */
	public function log( string $level, string $source, string $message, array $context = array() ): void {
		if ( ! isset( self::LEVELS[ $level ] ) || self::LEVELS[ $level ] < ( self::LEVELS[ $this->min_level ] ?? 1 ) ) {
			return;
		}
		try {
			$context = Redactor::context( $context );
			$this->writer->insert(
				'log',
				array(
					'level'      => $level,
					'source'     => substr( (string) preg_replace( '/[^a-z0-9_.-]/', '', strtolower( $source ) ), 0, 64 ),
					'message'    => Redactor::text( $message ),
					'context'    => array() === $context ? null : (string) json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR ), // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Works without WordPress in tests.
					'created_at' => gmdate( 'Y-m-d H:i:s', ( $this->clock )() ),
				)
			);
		} catch ( \Throwable $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- Logging must never break the caller.
		}
	}

	/**
	 * Deletes entries older than the given number of days.
	 *
	 * @param int $days Retention in days.
	 */
	public function prune( int $days ): int {
		$before = gmdate( 'Y-m-d H:i:s', ( $this->clock )() - max( 1, $days ) * 86400 );
		return $this->writer->delete_older_than( 'log', $before );
	}

	/**
	 * All supported levels.
	 *
	 * @return list<string>
	 */
	public static function levels(): array {
		return array_keys( self::LEVELS );
	}
}
