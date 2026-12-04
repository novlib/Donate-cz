<?php
/**
 * Adapter for a multilingual plugin.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\I18n;

defined( 'ABSPATH' ) || exit;

/**
 * The few things Donate CZ needs from Polylang, WPML or plain WordPress
 * (spec 16). Languages are identified by WordPress locales ("cs_CZ").
 */
interface LanguagePlugin {

	/**
	 * Short name for the system status ("polylang", "wpml", "none").
	 */
	public function name(): string;

	/**
	 * Locales of the site's languages ([] = not a multilingual site).
	 *
	 * @return list<string>
	 */
	public function locales(): array;

	/**
	 * Locale of the default language.
	 */
	public function default_locale(): string;

	/**
	 * Registers a text the administrator entered, so it can be translated.
	 *
	 * @param string $name      Stable name ("consent_text", "email_donor_refund_body").
	 * @param string $value     Text in the default language.
	 * @param bool   $multiline Multi-line text.
	 */
	public function register_string( string $name, string $value, bool $multiline ): void;

	/**
	 * Translation of a registered text (the text itself if none).
	 *
	 * @param string $name   Name used at registration.
	 * @param string $value  Text in the default language.
	 * @param string $locale Target locale.
	 */
	public function translate_string( string $name, string $value, string $locale ): string;

	/**
	 * ID of the post's translation in a language (the same ID if none).
	 *
	 * @param int    $id     Post ID.
	 * @param string $type   Post type.
	 * @param string $locale Target locale ('' = default language).
	 */
	public function post_in( int $id, string $type, string $locale ): int;
}
