<?php
/**
 * Multilingual sites.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\I18n;

use DonateCZ\Domain\Campaign;

defined( 'ABSPATH' ) || exit;

/**
 * Polylang and WPML support (spec 16).
 *
 * - Texts the administrator enters (consents, e-mail templates, the e-mail
 *   footer) are registered with the language plugin and translated in the
 *   current language at output.
 * - Campaigns are translatable posts. Every translation shares the
 *   settings, the goal and the totals of the original campaign (default
 *   language): donations always store the original's ID, so progress and
 *   reports do not split by language. Title, description, excerpt and
 *   image come from the translation in the current language.
 * - Pages chosen in the settings (thank-you, portal, terms, privacy) are
 *   replaced by their translation in the current language.
 * - The donor's language comes from the page with the form, is checked
 *   against the site's languages and stored with the donation; e-mails to
 *   the donor are rendered in it (switch_to_locale()).
 */
final class Multilingual {

	/**
	 * Adapter or its factory (resolved on first use).
	 *
	 * @var LanguagePlugin|\Closure(): LanguagePlugin
	 */
	private LanguagePlugin|\Closure $plugin;

	/**
	 * Constructor.
	 *
	 * @param LanguagePlugin|\Closure(): LanguagePlugin $plugin Adapter, or a factory called on first use.
	 * @param (\Closure(): string)|null                 $locale Current locale (default determine_locale()).
	 */
	public function __construct(
		LanguagePlugin|\Closure $plugin,
		private ?\Closure $locale = null
	) {
		$this->plugin = $plugin;
	}

	/**
	 * The active language plugin, detected on first use: Polylang and WPML
	 * load their API after this plugin boots.
	 */
	public static function detect(): self {
		return new self( static fn(): LanguagePlugin => self::detect_plugin() );
	}

	/**
	 * Adapter of the active language plugin.
	 */
	public static function detect_plugin(): LanguagePlugin {
		if ( PolylangLanguage::available() ) {
			return new PolylangLanguage();
		}
		if ( WpmlLanguage::available() ) {
			return new WpmlLanguage();
		}
		return new NoLanguagePlugin();
	}

	/**
	 * The adapter.
	 */
	private function plugin(): LanguagePlugin {
		if ( $this->plugin instanceof \Closure ) {
			$this->plugin = ( $this->plugin )();
		}
		return $this->plugin;
	}

	/**
	 * Hooks: translatable campaigns and string registration in the
	 * administration.
	 *
	 * @param \Closure(): array<string, array{0: string, 1: bool}> $strings Texts to register (name => [text, multiline]).
	 */
	public function register( \Closure $strings ): void {
		// Polylang: campaigns are translatable (WPML: wpml-config.xml). Harmless without Polylang.
		add_filter( 'pll_get_post_types', array( self::class, 'polylang_post_types' ) );
		add_action(
			'admin_init',
			function () use ( $strings ): void {
				$this->register_strings( $strings() );
			}
		);
	}

	/**
	 * Adds campaigns to Polylang's translatable post types.
	 *
	 * @param mixed $types Post types.
	 * @return mixed
	 */
	public static function polylang_post_types( mixed $types ): mixed {
		if ( is_array( $types ) ) {
			$types[ Campaign::POST_TYPE ] = Campaign::POST_TYPE;
		}
		return $types;
	}

	/**
	 * Registers texts with the language plugin (empty texts are skipped).
	 *
	 * @param array<string, array{0: string, 1: bool}> $strings Name => [text, multiline].
	 */
	public function register_strings( array $strings ): void {
		foreach ( $strings as $name => $string ) {
			if ( '' !== trim( $string[0] ) ) {
				$this->plugin()->register_string( (string) $name, $string[0], $string[1] );
			}
		}
	}

	/**
	 * Name of the language plugin.
	 */
	public function plugin_name(): string {
		return $this->plugin()->name();
	}

	/**
	 * Current locale.
	 */
	public function current(): string {
		return null === $this->locale ? determine_locale() : (string) ( $this->locale )();
	}

	/**
	 * A text in the current language.
	 *
	 * @param string $name  Registered name.
	 * @param string $value Text in the default language.
	 */
	public function text( string $name, string $value ): string {
		return '' === $value ? '' : $this->plugin()->translate_string( $name, $value, $this->current() );
	}

	/**
	 * A page (or other post) in the current language.
	 *
	 * @param int    $id   Post ID.
	 * @param string $type Post type.
	 */
	public function post( int $id, string $type = 'page' ): int {
		return $id > 0 ? $this->plugin()->post_in( $id, $type, $this->current() ) : $id;
	}

	/**
	 * Original (default language) of a post.
	 *
	 * @param int    $id   Post ID.
	 * @param string $type Post type.
	 */
	public function original( int $id, string $type ): int {
		return $id > 0 ? $this->plugin()->post_in( $id, $type, '' ) : $id;
	}

	/**
	 * Locales a donor may use: the language plugin's languages, else the
	 * installed WordPress languages, the site locale and en_US.
	 *
	 * @return list<string>
	 */
	public function locales(): array {
		$locales = $this->plugin()->locales();
		if ( array() === $locales ) {
			$locales = array_merge( function_exists( 'get_available_languages' ) ? get_available_languages() : array(), array( get_locale(), 'en_US' ) );
		}
		return array_values( array_unique( array_filter( $locales, static fn( string $l ): bool => 1 === preg_match( '/^[a-z]{2,3}(_[A-Z]{2})?(_[a-z0-9]+)?$/D', $l ) ) ) );
	}

	/**
	 * A locale sent by the browser, if the site has that language.
	 *
	 * @param mixed  $raw      Submitted locale.
	 * @param string $fallback Used otherwise.
	 */
	public function valid_locale( mixed $raw, string $fallback ): string {
		return is_string( $raw ) && in_array( $raw, $this->locales(), true ) ? $raw : $fallback;
	}

	/**
	 * Runs a callback in a locale (translations, dates, language plugin).
	 *
	 * @template T
	 * @param string        $locale   Locale ('' = current).
	 * @param \Closure(): T $callback Callback.
	 * @return T
	 */
	public static function with_locale( string $locale, \Closure $callback ): mixed {
		if ( '' === $locale || ! function_exists( 'switch_to_locale' ) || determine_locale() === $locale ) {
			return $callback();
		}
		$switched = switch_to_locale( $locale );
		try {
			return $callback();
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}
}
