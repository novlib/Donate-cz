<?php
/**
 * Polylang adapter.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\I18n;

defined( 'ABSPATH' ) || exit;

/**
 * Polylang public API: pll_register_string(), pll_translate_string(),
 * pll_get_post(), pll_languages_list() and pll_default_language(). Texts
 * appear in Languages → Translations, group "Donate CZ". Campaigns are made
 * translatable by Multilingual::register() (filter pll_get_post_types).
 *
 * TODO(donate-cz): verify on a live site with the plugin installed (OPEN-QUESTIONS 129).
 */
final class PolylangLanguage implements LanguagePlugin {

	public const GROUP = 'Donate CZ';

	/**
	 * Locale => language slug.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $slugs = null;

	/**
	 * Whether Polylang is active.
	 */
	public static function available(): bool {
		return function_exists( 'pll_register_string' ) && function_exists( 'pll_get_post' ) && function_exists( 'pll_languages_list' );
	}

	/**
	 * Name.
	 */
	public function name(): string {
		return 'polylang';
	}

	/**
	 * Locale => slug of the configured languages.
	 *
	 * @return array<string, string>
	 */
	private function slugs(): array {
		if ( null === $this->slugs ) {
			$locales     = (array) pll_languages_list( array( 'fields' => 'locale' ) );
			$slugs       = (array) pll_languages_list( array( 'fields' => 'slug' ) );
			$this->slugs = array();
			foreach ( $locales as $i => $locale ) {
				if ( is_string( $locale ) && is_string( $slugs[ $i ] ?? null ) ) {
					$this->slugs[ $locale ] = $slugs[ $i ];
				}
			}
		}
		return $this->slugs;
	}

	/**
	 * Locales.
	 *
	 * @return list<string>
	 */
	public function locales(): array {
		return array_keys( $this->slugs() );
	}

	/**
	 * Default locale.
	 */
	public function default_locale(): string {
		$locale = function_exists( 'pll_default_language' ) ? pll_default_language( 'locale' ) : false;
		return is_string( $locale ) && '' !== $locale ? $locale : get_locale();
	}

	/**
	 * Registers a text in Languages → Translations.
	 *
	 * @param string $name      Name.
	 * @param string $value     Text.
	 * @param bool   $multiline Multi-line.
	 */
	public function register_string( string $name, string $value, bool $multiline ): void {
		pll_register_string( $name, $value, self::GROUP, $multiline );
	}

	/**
	 * Translation of a text.
	 *
	 * @param string $name   Name (Polylang translates by the text itself).
	 * @param string $value  Text.
	 * @param string $locale Locale.
	 */
	public function translate_string( string $name, string $value, string $locale ): string {
		$slug = $this->slugs()[ $locale ] ?? '';
		if ( '' === $slug || ! function_exists( 'pll_translate_string' ) ) {
			return $value;
		}
		$translated = pll_translate_string( $value, $slug );
		return is_string( $translated ) && '' !== $translated ? $translated : $value;
	}

	/**
	 * Translation of a post.
	 *
	 * @param int    $id     Post ID.
	 * @param string $type   Post type.
	 * @param string $locale Locale ('' = default).
	 */
	public function post_in( int $id, string $type, string $locale ): int {
		$locale = '' === $locale ? $this->default_locale() : $locale;
		$slug   = $this->slugs()[ $locale ] ?? '';
		if ( $id <= 0 || '' === $slug ) {
			return $id;
		}
		$translated = pll_get_post( $id, $slug );
		return is_numeric( $translated ) && (int) $translated > 0 ? (int) $translated : $id;
	}
}
