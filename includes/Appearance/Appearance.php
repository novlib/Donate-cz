<?php
/**
 * Appearance presets.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Appearance;

use DonateCZ\Core\OptionStore;

defined( 'ABSPATH' ) || exit;

/**
 * Named appearance presets (spec 13.2). Each preset is a set of CSS
 * variables plus a few layout variants, compiled into a small inline CSS
 * block; nothing has to be regenerated when a value changes.
 *
 * - The "default" preset styles every .dcz-root; other presets apply to
 *   roots with the class dcz-theme-{id} ([donate_form theme="id"]).
 * - Variants (amount tiles/pills/list, steps, buttons, spacing, card,
 *   animation) are classes dcz-v-* on the root.
 * - Dark colours apply under prefers-color-scheme when the preset asks
 *   for it, and always inside a parent with the class dcz-dark.
 */
final class Appearance {

	public const OPTION       = 'dcz_appearance';
	public const DEFAULT_ID   = 'default';
	public const MAX_PRESETS  = 20;
	public const MAX_CSS      = 20000;
	public const CLASS_PREFIX = 'dcz-theme-';

	/**
	 * Cached option.
	 *
	 * @var array{presets: array<string, array<string, mixed>>, custom_css: string}|null
	 */
	private ?array $cache = null;

	/**
	 * Constructor.
	 *
	 * @param OptionStore $options Options.
	 */
	public function __construct( private OptionStore $options ) {
	}

	/**
	 * Preset fields: type, default, CSS variable or variant, choices.
	 *
	 * Types: color, px (int with min/max), rem, choice, bool, font.
	 *
	 * @return array<string, array{type: string, default: string|int|bool, var?: string, min?: int, max?: int, choices?: list<string>, variant?: string, group: string, dark?: bool}>
	 */
	public static function fields(): array {
		$color = static fn( string $initial, string $property, string $group = 'colors' ): array => array(
			'type'    => 'color',
			'default' => $initial,
			'var'     => $property,
			'group'   => $group,
		);
		$dark  = static fn( string $initial, string $property ): array => array(
			'type'    => 'color',
			'default' => $initial,
			'var'     => $property,
			'group'   => 'dark',
			'dark'    => true,
		);
		return array(
			'primary'            => $color( '#0b5cad', '--dcz-color-primary' ),
			'primary_contrast'   => $color( '#ffffff', '--dcz-color-primary-contrast' ),
			'secondary'          => $color( '#0b5cad', '--dcz-color-secondary' ),
			'text'               => $color( '#1d2327', '--dcz-color-text' ),
			'muted'              => $color( '#50575e', '--dcz-color-muted' ),
			'background'         => $color( '#ffffff', '--dcz-color-bg' ),
			'surface'            => $color( '#f6f7f7', '--dcz-color-surface' ),
			'border'             => $color( '#8c8f94', '--dcz-color-border' ),
			'error'              => $color( '#b32d2e', '--dcz-color-error' ),
			'success'            => $color( '#00703c', '--dcz-color-success' ),
			'focus'              => $color( '#2271b1', '--dcz-color-focus' ),
			'radius'             => array(
				'type'    => 'px',
				'default' => 8,
				'min'     => 0,
				'max'     => 32,
				'var'     => '--dcz-radius',
				'group'   => 'shape',
			),
			'shadow'             => array(
				'type'    => 'choice',
				'default' => 'none',
				'choices' => array( 'none', 'soft', 'strong' ),
				'var'     => '--dcz-shadow',
				'group'   => 'shape',
			),
			'font_size'          => array(
				'type'    => 'px',
				'default' => 16,
				'min'     => 12,
				'max'     => 24,
				'var'     => '--dcz-font-size',
				'group'   => 'text',
			),
			'font_family'        => array(
				'type'    => 'font',
				'default' => 'inherit',
				'var'     => '--dcz-font-family',
				'group'   => 'text',
			),
			'form_width'         => array(
				'type'    => 'rem',
				'default' => 40,
				'min'     => 20,
				'max'     => 80,
				'var'     => '--dcz-max-width',
				'group'   => 'shape',
			),
			'progress_height'    => array(
				'type'    => 'px',
				'default' => 12,
				'min'     => 4,
				'max'     => 32,
				'var'     => '--dcz-progress-height',
				'group'   => 'progress',
			),
			'progress_animation' => array(
				'type'    => 'bool',
				'default' => true,
				'variant' => 'noanim',
				'group'   => 'progress',
			),
			'button_style'       => array(
				'type'    => 'choice',
				'default' => 'filled',
				'choices' => array( 'filled', 'outline' ),
				'variant' => 'buttons',
				'group'   => 'layout',
			),
			'button_size'        => array(
				'type'    => 'choice',
				'default' => 'medium',
				'choices' => array( 'small', 'medium', 'large' ),
				'variant' => 'size',
				'group'   => 'layout',
			),
			'amount_style'       => array(
				'type'    => 'choice',
				'default' => 'tiles',
				'choices' => array( 'tiles', 'pills', 'list' ),
				'variant' => 'amounts',
				'group'   => 'layout',
			),
			'steps_style'        => array(
				'type'    => 'choice',
				'default' => 'numbered',
				'choices' => array( 'numbered', 'bar', 'none' ),
				'variant' => 'steps',
				'group'   => 'layout',
			),
			'spacing'            => array(
				'type'    => 'choice',
				'default' => 'normal',
				'choices' => array( 'compact', 'normal', 'roomy' ),
				'variant' => 'spacing',
				'group'   => 'layout',
			),
			'card_style'         => array(
				'type'    => 'choice',
				'default' => 'bordered',
				'choices' => array( 'bordered', 'shadow', 'flat' ),
				'variant' => 'card',
				'group'   => 'layout',
			),
			'dark_mode'          => array(
				'type'    => 'choice',
				'default' => 'off',
				'choices' => array( 'off', 'auto' ),
				'group'   => 'dark',
			),
			'dark_background'    => $dark( '#1d2327', '--dcz-color-bg' ),
			'dark_surface'       => $dark( '#2c3338', '--dcz-color-surface' ),
			'dark_text'          => $dark( '#f0f0f1', '--dcz-color-text' ),
			'dark_muted'         => $dark( '#c3c4c7', '--dcz-color-muted' ),
			'dark_border'        => $dark( '#8c8f94', '--dcz-color-border' ),
			'dark_primary'       => $dark( '#72aee6', '--dcz-color-primary' ),
			'dark_contrast'      => $dark( '#1d2327', '--dcz-color-primary-contrast' ),
		);
	}

	/**
	 * Values of a preset at its defaults.
	 *
	 * @return array<string, string|int|bool>
	 */
	public static function defaults(): array {
		$out = array();
		foreach ( self::fields() as $name => $field ) {
			$out[ $name ] = $field['default'];
		}
		return $out;
	}

	/**
	 * Sanitizes one preset (unknown keys dropped, invalid values reset).
	 *
	 * @param mixed  $input Raw values.
	 * @param string $name  Display name.
	 * @return array<string, string|int|bool>
	 */
	public static function sanitize_preset( mixed $input, string $name = '' ): array {
		$in  = is_array( $input ) ? $input : array();
		$out = array( 'name' => self::name( '' !== $name ? $name : ( is_string( $in['name'] ?? null ) ? $in['name'] : '' ) ) );
		foreach ( self::fields() as $key => $field ) {
			$out[ $key ] = self::value( $field, $in[ $key ] ?? null );
		}
		return $out;
	}

	/**
	 * One sanitized value.
	 *
	 * @param array{type: string, default: string|int|bool, min?: int, max?: int, choices?: list<string>} $field Field.
	 * @param mixed                                                                                       $raw   Raw value.
	 */
	private static function value( array $field, mixed $raw ): string|int|bool {
		switch ( $field['type'] ) {
			case 'color':
				return is_string( $raw ) && 1 === preg_match( '/^#[0-9a-f]{6}$/iD', trim( $raw ) ) ? strtolower( trim( $raw ) ) : $field['default'];
			case 'px':
			case 'rem':
				return is_scalar( $raw ) && is_numeric( $raw ) ? max( (int) ( $field['min'] ?? 0 ), min( (int) ( $field['max'] ?? 100 ), (int) $raw ) ) : $field['default'];
			case 'choice':
				return is_string( $raw ) && in_array( $raw, $field['choices'] ?? array(), true ) ? $raw : $field['default'];
			case 'bool':
				return null === $raw ? (bool) $field['default'] : in_array( $raw, array( true, 1, '1', 'on', 'yes', 'true' ), true );
			case 'font':
				return self::font( is_string( $raw ) ? $raw : '' );
		}
		return $field['default'];
	}

	/**
	 * Font stack: "inherit" or family names (letters, digits, spaces,
	 * hyphens, commas and quotes); nothing that could end the declaration.
	 *
	 * @param string $raw Raw value.
	 */
	public static function font( string $raw ): string {
		$raw = trim( $raw );
		if ( '' === $raw || 1 !== preg_match( '/^[\p{L}\p{N} ,\'"-]{1,120}$/uD', $raw ) || substr_count( $raw, '"' ) % 2 || substr_count( $raw, "'" ) % 2 ) {
			return 'inherit';
		}
		return $raw;
	}

	/**
	 * Display name of a preset.
	 *
	 * @param string $raw Raw name.
	 */
	public static function name( string $raw ): string {
		return mb_substr( trim( (string) preg_replace( '/[\x00-\x1F\x7F<>]/u', '', wp_strip_all_tags( $raw ) ) ), 0, 60 );
	}

	/**
	 * Preset ID from a name or attribute ("Tmavý kompakt" → "tmavy-kompakt").
	 *
	 * @param string $raw Raw ID or name.
	 */
	public static function id( string $raw ): string {
		$ascii = function_exists( 'remove_accents' ) ? remove_accents( $raw ) : $raw;
		return substr( trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $ascii ) ), '-' ), 0, 32 );
	}

	/**
	 * Custom CSS without anything that could leave the style element or
	 * load code: no tags, no "<", no @import, expressions or script URLs.
	 *
	 * @param mixed $raw Raw CSS.
	 */
	public static function sanitize_css( mixed $raw ): string {
		$css = is_string( $raw ) ? $raw : '';
		// "<" is never needed in CSS and could close the style element; ">" (child combinator) stays.
		$css = str_replace( '<', '', wp_strip_all_tags( $css ) );
		$css = (string) preg_replace( '/@import\b|expression\s*\(|javascript\s*:|behavior\s*:|-moz-binding/i', '', $css );
		$css = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $css );
		return substr( trim( $css ), 0, self::MAX_CSS );
	}

	/**
	 * Sanitizes the whole option. The default preset always exists.
	 *
	 * @param mixed $input Raw option.
	 * @return array{presets: array<string, array<string, mixed>>, custom_css: string}
	 */
	public static function sanitize( mixed $input ): array {
		$in      = is_array( $input ) ? $input : array();
		$raw     = is_array( $in['presets'] ?? null ) ? $in['presets'] : array();
		$presets = array( self::DEFAULT_ID => self::sanitize_preset( $raw[ self::DEFAULT_ID ] ?? array(), __( 'Default', 'donate-cz' ) ) );
		foreach ( $raw as $id => $preset ) {
			$id = self::id( (string) $id );
			if ( '' === $id || self::DEFAULT_ID === $id || isset( $presets[ $id ] ) || count( $presets ) >= self::MAX_PRESETS ) {
				continue;
			}
			$clean          = self::sanitize_preset( $preset );
			$clean['name']  = '' !== $clean['name'] ? $clean['name'] : $id;
			$presets[ $id ] = $clean;
		}
		return array(
			'presets'    => $presets,
			'custom_css' => self::sanitize_css( $in['custom_css'] ?? '' ),
		);
	}

	/**
	 * Applies the appearance form to the stored option: edits, copies or
	 * deletes one preset. The custom CSS changes only for users who may
	 * edit CSS (capability edit_css); others keep the stored one.
	 *
	 * Form keys: preset_id, preset (values), new_name (save as a new
	 * preset), delete, custom_css.
	 *
	 * @param array{presets: array<string, array<string, mixed>>, custom_css: string} $current Stored option.
	 * @param array<mixed>                                                            $in      Form input.
	 * @param bool                                                                    $can_css May edit the custom CSS.
	 * @return array{presets: array<string, array<string, mixed>>, custom_css: string}
	 */
	public static function apply_edit( array $current, array $in, bool $can_css ): array {
		$presets = $current['presets'];
		$id      = self::id( is_string( $in['preset_id'] ?? null ) ? $in['preset_id'] : '' );
		$id      = isset( $presets[ $id ] ) ? $id : self::DEFAULT_ID;
		$values  = self::sanitize_preset( $in['preset'] ?? array() );
		$new     = is_string( $in['new_name'] ?? null ) ? self::name( $in['new_name'] ) : '';

		if ( ! empty( $in['delete'] ) ) {
			if ( self::DEFAULT_ID !== $id ) {
				unset( $presets[ $id ] );
			}
		} elseif ( '' !== $new ) {
			$new_id = self::id( $new );
			if ( '' !== $new_id && ! isset( $presets[ $new_id ] ) && count( $presets ) < self::MAX_PRESETS ) {
				$values['name']     = $new;
				$presets[ $new_id ] = $values;
			}
		} else {
			$values['name'] = '' !== $values['name'] ? $values['name'] : (string) ( $presets[ $id ]['name'] ?? $id );
			$presets[ $id ] = $values;
		}
		return self::sanitize(
			array(
				'presets'    => $presets,
				'custom_css' => $can_css ? ( $in['custom_css'] ?? '' ) : $current['custom_css'],
			)
		);
	}

	/**
	 * Current option.
	 *
	 * @return array{presets: array<string, array<string, mixed>>, custom_css: string}
	 */
	public function all(): array {
		if ( null === $this->cache ) {
			$this->cache = self::sanitize( $this->options->get( self::OPTION, array() ) );
		}
		return $this->cache;
	}

	/**
	 * Saves the option (sanitized).
	 *
	 * @param mixed $input Raw option.
	 */
	public function save( mixed $input ): void {
		$this->options->set( self::OPTION, self::sanitize( $input ) );
		$this->cache = null;
	}

	/**
	 * One preset, falling back to the default one.
	 *
	 * @param string $id Preset ID.
	 * @return array<string, mixed>
	 */
	public function preset( string $id ): array {
		$presets = $this->all()['presets'];
		return $presets[ $id ] ?? $presets[ self::DEFAULT_ID ];
	}

	/**
	 * Whether a preset exists.
	 *
	 * @param string $id Preset ID.
	 */
	public function exists( string $id ): bool {
		return isset( $this->all()['presets'][ $id ] );
	}

	/**
	 * Root classes of a preset: its theme class (not for the default) and
	 * its variant classes. Unknown IDs use the default preset.
	 *
	 * @param string $id Preset ID from the "theme" attribute.
	 */
	public function classes( string $id ): string {
		$id      = $this->exists( $id ) ? $id : self::DEFAULT_ID;
		$classes = self::variant_classes( $this->preset( $id ) );
		if ( self::DEFAULT_ID !== $id ) {
			array_unshift( $classes, self::CLASS_PREFIX . $id );
		}
		return implode( ' ', $classes );
	}

	/**
	 * Variant classes of preset values (defaults add none).
	 *
	 * @param array<string, mixed> $preset Preset values.
	 * @return list<string>
	 */
	public static function variant_classes( array $preset ): array {
		$out = array();
		foreach ( self::fields() as $key => $field ) {
			if ( ! isset( $field['variant'] ) ) {
				continue;
			}
			$value = $preset[ $key ] ?? $field['default'];
			if ( $value === $field['default'] ) {
				continue;
			}
			$out[] = 'bool' === $field['type'] ? 'dcz-v-' . $field['variant'] : 'dcz-v-' . $field['variant'] . '-' . $value;
		}
		return $out;
	}

	/**
	 * CSS declarations of a preset ("--dcz-color-primary:#0b5cad;…").
	 *
	 * @param array<string, mixed> $preset Preset values.
	 * @param bool                 $dark   Dark colours instead of the light ones.
	 */
	public static function declarations( array $preset, bool $dark = false ): string {
		$out = '';
		foreach ( self::fields() as $key => $field ) {
			if ( ! isset( $field['var'] ) || ( ! empty( $field['dark'] ) ) !== $dark ) {
				continue;
			}
			$value = self::value( $field, $preset[ $key ] ?? null );
			$out  .= $field['var'] . ':' . self::css_value( $field['type'], $value ) . ';';
		}
		return $out;
	}

	/**
	 * Value as CSS.
	 *
	 * @param string          $type  Field type.
	 * @param string|int|bool $value Sanitized value.
	 */
	public static function css_value( string $type, string|int|bool $value ): string {
		return match ( $type ) {
			'px'     => (int) $value . 'px',
			'rem'    => (int) $value . 'rem',
			'choice' => match ( $value ) {
				'soft'   => '0 1px 3px rgba(0,0,0,.12),0 4px 12px rgba(0,0,0,.06)',
				'strong' => '0 4px 12px rgba(0,0,0,.18),0 12px 32px rgba(0,0,0,.12)',
				default  => 'none',
			},
			default  => (string) $value,
		};
	}

	/**
	 * Compiled CSS of all presets and the custom CSS.
	 */
	public function css(): string {
		$css = '';
		foreach ( $this->all()['presets'] as $id => $preset ) {
			$css .= self::preset_css( (string) $id, $preset );
		}
		$custom = self::sanitize_css( $this->all()['custom_css'] );
		$css   .= '' === $custom ? '' : "\n/* Custom CSS */\n" . $custom;
		// Printed inside <style>: no "<" may reach it, so neither </style> nor any other tag can.
		return str_replace( '<', '', $css );
	}

	/**
	 * CSS of one preset.
	 *
	 * @param string               $id     Preset ID.
	 * @param array<string, mixed> $preset Values.
	 */
	public static function preset_css( string $id, array $preset ): string {
		$root = self::DEFAULT_ID === $id ? '.dcz-root' : '.dcz-root.' . self::CLASS_PREFIX . $id;
		$dark = self::declarations( $preset, true );
		$css  = $root . '{' . self::declarations( $preset ) . '}';
		if ( 'auto' === ( $preset['dark_mode'] ?? 'off' ) ) {
			$css .= '@media (prefers-color-scheme:dark){' . $root . '{' . $dark . '}}';
		}
		return $css . '.dcz-dark ' . $root . ',' . $root . '.dcz-dark{' . $dark . '}';
	}
}
