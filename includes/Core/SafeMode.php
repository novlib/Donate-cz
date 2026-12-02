<?php
/**
 * Safe mode after a failed migration.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * When a migration fails, the plugin keeps running in safe mode: new
 * features stay off, administrators see the error, and webhooks are still
 * accepted and queued so that no payment is lost (spec 22.1, 23.3).
 */
final class SafeMode {

	public const OPTION = 'dcz_safe_mode';

	/**
	 * Constructor.
	 *
	 * @param OptionStore $options Storage.
	 */
	public function __construct( private OptionStore $options ) {
	}

	/**
	 * Whether safe mode is on.
	 */
	public function is_active(): bool {
		return null !== $this->info();
	}

	/**
	 * Details of the failure.
	 *
	 * @return array{message: string, version: int, at: int}|null
	 */
	public function info(): ?array {
		$info = $this->options->get( self::OPTION, null );
		if ( ! is_array( $info ) || ! isset( $info['message'], $info['version'], $info['at'] ) ) {
			return null;
		}
		return array(
			'message' => (string) $info['message'],
			'version' => (int) $info['version'],
			'at'      => (int) $info['at'],
		);
	}

	/**
	 * Turns safe mode on.
	 *
	 * @param string $message Error message.
	 * @param int    $version Migration that failed.
	 * @param int    $time    Unix time.
	 */
	public function enter( string $message, int $version, int $time ): void {
		$this->options->set(
			self::OPTION,
			array(
				'message' => Redactor::text( $message ),
				'version' => $version,
				'at'      => $time,
			),
			true
		);
	}

	/**
	 * Turns safe mode off.
	 */
	public function clear(): void {
		if ( null !== $this->options->get( self::OPTION, null ) ) {
			$this->options->delete( self::OPTION );
		}
	}
}
