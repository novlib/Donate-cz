<?php
/**
 * Single-language site.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\I18n;

defined( 'ABSPATH' ) || exit;

/**
 * No multilingual plugin: texts and posts are used as they are.
 */
final class NoLanguagePlugin implements LanguagePlugin {

	/**
	 * Name.
	 */
	public function name(): string {
		return 'none';
	}

	/**
	 * No language list.
	 *
	 * @return list<string>
	 */
	public function locales(): array {
		return array();
	}

	/**
	 * Site locale.
	 */
	public function default_locale(): string {
		return function_exists( 'get_locale' ) ? get_locale() : 'cs_CZ';
	}

	/**
	 * Nothing to register.
	 *
	 * @param string $name      Name.
	 * @param string $value     Text.
	 * @param bool   $multiline Multi-line.
	 */
	public function register_string( string $name, string $value, bool $multiline ): void {
	}

	/**
	 * The text itself.
	 *
	 * @param string $name   Name.
	 * @param string $value  Text.
	 * @param string $locale Locale.
	 */
	public function translate_string( string $name, string $value, string $locale ): string {
		return $value;
	}

	/**
	 * The post itself.
	 *
	 * @param int    $id     Post ID.
	 * @param string $type   Post type.
	 * @param string $locale Locale.
	 */
	public function post_in( int $id, string $type, string $locale ): int {
		return $id;
	}
}
