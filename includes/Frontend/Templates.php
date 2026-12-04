<?php
/**
 * Overridable output templates.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Frontend;

defined( 'ABSPATH' ) || exit;

/**
 * Templates (spec 12.5): files in the plugin's templates/ folder, which a
 * theme can replace with {child theme or theme}/donate-cz/{name}.php.
 * Every output, with or without a file, passes through:
 *
 * - action dcz_template_before_{name} and dcz_template_after_{name}
 *   (their output is placed before and after the markup);
 * - filter dcz_template_{name} (the whole HTML and the arguments).
 *
 * Names use underscores in hooks: "campaign-card" → dcz_template_campaign_card.
 * Templates receive $args and must escape what they print, like the
 * plugin's own templates do.
 */
final class Templates {

	/**
	 * Constructor.
	 *
	 * @param string                   $plugin_dir Plugin templates directory.
	 * @param \Closure(): list<string> $theme_dirs Theme directories, child theme first.
	 */
	public function __construct(
		private string $plugin_dir,
		private \Closure $theme_dirs
	) {
	}

	/**
	 * With the active theme's directories.
	 */
	public static function from_wordpress(): self {
		return new self(
			dirname( DCZ_FILE ) . '/templates',
			static fn(): array => array_values( array_unique( array( get_stylesheet_directory(), get_template_directory() ) ) )
		);
	}

	/**
	 * Path of a template: the theme's copy, else the plugin's ('' = none).
	 *
	 * @param string $name Template name ([a-z0-9-]).
	 */
	public function locate( string $name ): string {
		if ( 1 !== preg_match( '/^[a-z0-9-]{1,40}$/D', $name ) ) {
			return '';
		}
		$found = '';
		foreach ( ( $this->theme_dirs )() as $dir ) {
			$file = rtrim( $dir, '/\\' ) . '/donate-cz/' . $name . '.php';
			if ( '' !== $dir && is_file( $file ) ) {
				$found = $file;
				break;
			}
		}
		if ( '' === $found && is_file( $this->plugin_dir . '/' . $name . '.php' ) ) {
			$found = $this->plugin_dir . '/' . $name . '.php';
		}
		/**
		 * Filters the template file (e.g. to load it from another plugin).
		 *
		 * @param string $found Absolute path or ''.
		 * @param string $name  Template name.
		 */
		$filtered = (string) apply_filters( 'dcz_template_path', $found, $name );
		// Only an existing file is used.
		return '' !== $filtered && is_file( $filtered ) ? $filtered : '';
	}

	/**
	 * Copies in the theme that are older than the plugin's templates
	 * (OPEN-QUESTIONS 123). A copy without @version counts as outdated.
	 *
	 * @return list<array{name: string, file: string, copy: string, current: string}>
	 */
	public function outdated(): array {
		$out   = array();
		$files = glob( $this->plugin_dir . '/*.php' );
		foreach ( false === $files ? array() : $files as $original ) {
			$name    = basename( $original, '.php' );
			$current = self::version( $original );
			if ( 'index' === $name || '' === $current ) {
				continue;
			}
			foreach ( ( $this->theme_dirs )() as $dir ) {
				$copy = rtrim( $dir, '/\\' ) . '/donate-cz/' . $name . '.php';
				if ( '' === $dir || ! is_file( $copy ) ) {
					continue;
				}
				$version = self::version( $copy );
				if ( '' === $version || version_compare( $version, $current, '<' ) ) {
					$out[] = array(
						'name'    => $name,
						'file'    => $copy,
						'copy'    => $version,
						'current' => $current,
					);
				}
				break;
			}
		}
		return $out;
	}

	/**
	 * The @version of a template ('' when missing).
	 *
	 * @param string $file File.
	 */
	public static function version( string $file ): string {
		$head = file_get_contents( $file, false, null, 0, 8192 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local template file.
		return is_string( $head ) && 1 === preg_match( '/@version\s+(\d+\.\d+\.\d+)/', $head, $m ) ? $m[1] : '';
	}

	/**
	 * Renders a template file with its hooks.
	 *
	 * @param string               $name Template name.
	 * @param array<string, mixed> $args Values for the template.
	 */
	public function render( string $name, array $args ): string {
		$file = $this->locate( $name );
		$html = '' === $file ? '' : self::include_file( $file, $args );
		return self::wrap( $name, $html, $args );
	}

	/**
	 * Applies the hooks to markup built in PHP.
	 *
	 * @param string               $name Output name.
	 * @param string               $html Markup.
	 * @param array<string, mixed> $args Values.
	 */
	public static function wrap( string $name, string $html, array $args = array() ): string {
		$hook   = str_replace( '-', '_', $name );
		$before = self::capture( 'before', $hook, $args );
		$after  = self::capture( 'after', $hook, $args );
		$html   = $before . $html . $after;
		/**
		 * Filters an output of the plugin (dcz_template_form, dcz_template_campaign_card, …).
		 *
		 * @param string               $html Markup.
		 * @param array<string, mixed> $args Values the markup was built from.
		 */
		return (string) apply_filters( 'dcz_template_' . $hook, $html, $args );
	}

	/**
	 * Output of the action dcz_template_{before|after}_{name}.
	 *
	 * @param string               $position before or after.
	 * @param string               $hook     Output name with underscores.
	 * @param array<string, mixed> $args     Values.
	 */
	private static function capture( string $position, string $hook, array $args ): string {
		ob_start();
		/**
		 * Fires before or after an output; echo escaped HTML.
		 *
		 * @param array<string, mixed> $args Values.
		 */
		do_action( 'dcz_template_' . $position . '_' . $hook, $args );
		return (string) ob_get_clean();
	}

	/**
	 * Includes a file in its own scope with only $args.
	 *
	 * @param string               $file File.
	 * @param array<string, mixed> $args Values.
	 */
	private static function include_file( string $file, array $args ): string {
		$level = ob_get_level();
		ob_start();
		try {
			// $args is read by the included template.
			( static function ( string $dcz_template_file, array $args ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed
				include $dcz_template_file;
			} )( $file, $args );
		} finally {
			$html = '';
			while ( ob_get_level() > $level ) {
				$html = (string) ob_get_clean() . $html;
			}
		}
		return trim( $html );
	}
}
