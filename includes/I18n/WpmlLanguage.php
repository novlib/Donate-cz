<?php
/**
 * WPML adapter.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\I18n;

defined( 'ABSPATH' ) || exit;

/**
 * WPML hook API: wpml_register_single_string, wpml_translate_single_string,
 * wpml_object_id, wpml_active_languages and wpml_default_language. Texts
 * appear in WPML → String Translation, domain "Donate CZ". The campaign
 * post type is declared translatable in wpml-config.xml.
 *
 * TODO(donate-cz): verify on a live site with the plugin installed (OPEN-QUESTIONS 129).
 */
final class WpmlLanguage implements LanguagePlugin {

	public const DOMAIN = 'Donate CZ';

	/**
	 * Locale => WPML language code.
	 *
	 * @var array<string, string>|null
	 */
	private ?array $codes = null;

	/**
	 * Whether WPML is active.
	 */
	public static function available(): bool {
		return defined( 'ICL_SITEPRESS_VERSION' );
	}

	/**
	 * Name.
	 */
	public function name(): string {
		return 'wpml';
	}

	/**
	 * Locale => code of the active languages.
	 *
	 * @return array<string, string>
	 */
	private function codes(): array {
		if ( null === $this->codes ) {
			$this->codes = array();
			$languages   = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
			foreach ( is_array( $languages ) ? $languages : array() as $language ) {
				if ( is_array( $language ) && is_string( $language['default_locale'] ?? null ) && is_string( $language['code'] ?? null ) ) {
					$this->codes[ $language['default_locale'] ] = $language['code'];
				}
			}
		}
		return $this->codes;
	}

	/**
	 * Locales.
	 *
	 * @return list<string>
	 */
	public function locales(): array {
		return array_keys( $this->codes() );
	}

	/**
	 * Default locale.
	 */
	public function default_locale(): string {
		$code   = apply_filters( 'wpml_default_language', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
		$locale = is_string( $code ) ? array_search( $code, $this->codes(), true ) : false;
		return is_string( $locale ) ? $locale : get_locale();
	}

	/**
	 * Registers a text for String Translation.
	 *
	 * @param string $name      Name.
	 * @param string $value     Text.
	 * @param bool   $multiline Multi-line (WPML decides itself).
	 */
	public function register_string( string $name, string $value, bool $multiline ): void {
		do_action( 'wpml_register_single_string', self::DOMAIN, $name, $value ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
	}

	/**
	 * Translation of a text.
	 *
	 * @param string $name   Name.
	 * @param string $value  Text.
	 * @param string $locale Locale.
	 */
	public function translate_string( string $name, string $value, string $locale ): string {
		$code = $this->codes()[ $locale ] ?? '';
		if ( '' === $code ) {
			return $value;
		}
		$translated = apply_filters( 'wpml_translate_single_string', $value, self::DOMAIN, $name, $code ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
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
		$code   = $this->codes()[ $locale ] ?? '';
		if ( $id <= 0 || '' === $code ) {
			return $id;
		}
		$translated = apply_filters( 'wpml_object_id', $id, $type, true, $code ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML API.
		return is_numeric( $translated ) && (int) $translated > 0 ? (int) $translated : $id;
	}
}
