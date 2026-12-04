<?php
/**
 * Language plugin double.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use DonateCZ\I18n\LanguagePlugin;

/**
 * Two languages (cs_CZ default, en_US); translations set by the test.
 */
final class FakeLanguage implements LanguagePlugin {

	/** @var array<string, array{0: string, 1: bool}> Registered texts. */
	public array $registered = array();

	/** @var array<string, array<string, string>> locale => [name => translation]. */
	public array $strings = array();

	/** @var array<int, array<string, int>> post => [locale => translation]. */
	public array $posts = array();

	public function name(): string {
		return 'fake';
	}

	public function locales(): array {
		return array( 'cs_CZ', 'en_US' );
	}

	public function default_locale(): string {
		return 'cs_CZ';
	}

	public function register_string( string $name, string $value, bool $multiline ): void {
		$this->registered[ $name ] = array( $value, $multiline );
	}

	public function translate_string( string $name, string $value, string $locale ): string {
		return $this->strings[ $locale ][ $name ] ?? $value;
	}

	/**
	 * Translation group: every member maps to the same set.
	 *
	 * @param array<string, int> $group locale => post ID.
	 */
	public function link( array $group ): void {
		foreach ( $group as $id ) {
			$this->posts[ $id ] = $group;
		}
	}

	public function post_in( int $id, string $type, string $locale ): int {
		$locale = '' === $locale ? $this->default_locale() : $locale;
		return $this->posts[ $id ][ $locale ] ?? $id;
	}
}
