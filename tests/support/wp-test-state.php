<?php
/**
 * Shared state and helper classes behind the WordPress shims.
 *
 * @package DonateCZ
 */

// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Commenting, Generic.Commenting.DocComment.MissingShort, WordPress.NamingConventions.PrefixAllGlobals

declare(strict_types=1);

/**
 * Shared mutable state of the shims, reset between tests by WpTestCase.
 */
final class DczWpState {
	/** @var array<string, mixed> */
	public static array $options = array();
	/** @var array<string, bool> */
	public static array $user_caps = array();
	public static int $user_id     = 0;
	/** @var array<string, \DczFakeRole> */
	public static array $roles = array();
	/** @var array<string, list<callable>> */
	public static array $filters = array();
	/** @var list<string> */
	public static array $redirects    = array();
	public static string $valid_nonce = 'valid-nonce';

	public static function reset(): void {
		self::$options   = array();
		self::$user_caps = array();
		self::$user_id   = 0;
		self::$roles     = array();
		self::$filters   = array();
		self::$redirects = array();
	}
}

/** Thrown by wp_die() so tests can assert on it. */
final class DczWpDieException extends \RuntimeException {
	public function __construct( string $message, public readonly int $status = 500 ) {
		parent::__construct( $message );
	}
}

/** Thrown by the exit-replacing helpers after a redirect. */
final class DczRedirectException extends \RuntimeException {
}

final class DczFakeRole {
	/** @param array<string, bool> $capabilities */
	public function __construct( public string $name, public array $capabilities = array() ) {
	}
	public function add_cap( string $cap, bool $grant = true ): void {
		$this->capabilities[ $cap ] = $grant;
	}
	public function remove_cap( string $cap ): void {
		unset( $this->capabilities[ $cap ] );
	}
	public function has_cap( string $cap ): bool {
		return ! empty( $this->capabilities[ $cap ] );
	}
}
