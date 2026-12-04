<?php
/**
 * Appearance page with a live preview.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Core\AssetUrl;
use DonateCZ\Appearance\Appearance;
use DonateCZ\Campaigns\CampaignSource;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Core\Settings;
use DonateCZ\Frontend\Assets;

defined( 'ABSPATH' ) || exit;

/**
 * Appearance presets with a live preview of the real form at mobile,
 * tablet and desktop widths (spec 13.2).
 *
 * The preview is a same-origin iframe served by admin-post.php (nonce and
 * capability checked); the page script changes its CSS variables and
 * variant classes while the user edits, before anything is saved.
 */
final class AppearancePage {

	public const SLUG           = 'donate-cz-appearance';
	public const GROUP          = 'dcz_appearance_group';
	public const PREVIEW_ACTION = 'dcz_appearance_preview';
	public const CSS_CAP        = 'edit_css';

	/**
	 * Constructor.
	 *
	 * @param Appearance     $appearance Presets.
	 * @param Settings       $settings   Settings (default campaign).
	 * @param CampaignSource $campaigns  Campaigns for the preview.
	 * @param AuditLog       $audit      Audit log.
	 */
	public function __construct(
		private Appearance $appearance,
		private Settings $settings,
		private CampaignSource $campaigns,
		private AuditLog $audit,
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_filter( 'option_page_capability_' . self::GROUP, array( SettingsPage::class, 'capability' ) );
		add_action( 'admin_post_' . self::PREVIEW_ACTION, array( $this, 'handle_preview' ) );
		add_action( 'update_option_' . Appearance::OPTION, array( $this, 'audit_change' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Registers the option.
	 */
	public function register_settings(): void {
		register_setting(
			self::GROUP,
			Appearance::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => Appearance::sanitize( array() ),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Sanitizes the option: the page form edits one preset, anything else
	 * (a whole stored value) is sanitized as it is.
	 *
	 * @param mixed $input Raw value.
	 * @return array{presets: array<string, array<string, mixed>>, custom_css: string}
	 */
	public function sanitize( mixed $input ): array {
		if ( is_array( $input ) && array_key_exists( 'preset_id', $input ) ) {
			return Appearance::apply_edit( $this->appearance->all(), $input, current_user_can( self::CSS_CAP ) );
		}
		return Appearance::sanitize( $input );
	}

	/**
	 * Audit entry without values.
	 */
	public function audit_change(): void {
		$this->audit->record( 'appearance.updated', 'settings' );
	}

	/**
	 * Script of the page (only on this screen).
	 *
	 * @param string $hook_suffix Current screen.
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( ! str_ends_with( $hook_suffix, self::SLUG ) ) {
			return;
		}
		wp_enqueue_script(
			'dcz-appearance',
			AssetUrl::url( 'assets/js/appearance.js' ),
			array(),
			DCZ_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Field labels.
	 *
	 * @return array<string, string>
	 */
	public static function labels(): array {
		return array(
			'primary'            => __( 'Primary colour', 'donate-cz' ),
			'primary_contrast'   => __( 'Text on the primary colour', 'donate-cz' ),
			'secondary'          => __( 'Secondary colour', 'donate-cz' ),
			'text'               => __( 'Text', 'donate-cz' ),
			'muted'              => __( 'Secondary text', 'donate-cz' ),
			'background'         => __( 'Background', 'donate-cz' ),
			'surface'            => __( 'Surface (cards, chosen items)', 'donate-cz' ),
			'border'             => __( 'Borders', 'donate-cz' ),
			'error'              => __( 'Errors', 'donate-cz' ),
			'success'            => __( 'Success', 'donate-cz' ),
			'focus'              => __( 'Focus outline', 'donate-cz' ),
			'radius'             => __( 'Corner radius (px)', 'donate-cz' ),
			'shadow'             => __( 'Shadows', 'donate-cz' ),
			'font_size'          => __( 'Font size (px)', 'donate-cz' ),
			'font_family'        => __( 'Font family', 'donate-cz' ),
			'form_width'         => __( 'Maximum form width (rem)', 'donate-cz' ),
			'progress_height'    => __( 'Progress bar height (px)', 'donate-cz' ),
			'progress_animation' => __( 'Animate the progress bar', 'donate-cz' ),
			'button_style'       => __( 'Main button', 'donate-cz' ),
			'button_size'        => __( 'Button size', 'donate-cz' ),
			'amount_style'       => __( 'Preset amounts', 'donate-cz' ),
			'steps_style'        => __( 'Steps', 'donate-cz' ),
			'spacing'            => __( 'Spacing', 'donate-cz' ),
			'card_style'         => __( 'Campaign cards', 'donate-cz' ),
			'dark_mode'          => __( 'Dark mode', 'donate-cz' ),
			'dark_background'    => __( 'Background', 'donate-cz' ),
			'dark_surface'       => __( 'Surface', 'donate-cz' ),
			'dark_text'          => __( 'Text', 'donate-cz' ),
			'dark_muted'         => __( 'Secondary text', 'donate-cz' ),
			'dark_border'        => __( 'Borders', 'donate-cz' ),
			'dark_primary'       => __( 'Primary colour', 'donate-cz' ),
			'dark_contrast'      => __( 'Text on the primary colour', 'donate-cz' ),
		);
	}

	/**
	 * Labels of choices.
	 *
	 * @return array<string, string>
	 */
	public static function choice_labels(): array {
		return array(
			'none'     => _x( 'None', 'appearance', 'donate-cz' ),
			'soft'     => __( 'Soft', 'donate-cz' ),
			'strong'   => __( 'Strong', 'donate-cz' ),
			'filled'   => __( 'Filled', 'donate-cz' ),
			'outline'  => __( 'Outline', 'donate-cz' ),
			'small'    => __( 'Small', 'donate-cz' ),
			'medium'   => __( 'Medium', 'donate-cz' ),
			'large'    => __( 'Large', 'donate-cz' ),
			'tiles'    => __( 'Tiles', 'donate-cz' ),
			'pills'    => __( 'Pills', 'donate-cz' ),
			'list'     => __( 'List', 'donate-cz' ),
			'numbered' => __( 'Numbered', 'donate-cz' ),
			'bar'      => __( 'Bar without numbers', 'donate-cz' ),
			'compact'  => __( 'Compact', 'donate-cz' ),
			'normal'   => __( 'Normal', 'donate-cz' ),
			'roomy'    => __( 'Roomy', 'donate-cz' ),
			'bordered' => __( 'Border', 'donate-cz' ),
			'shadow'   => __( 'Shadow', 'donate-cz' ),
			'flat'     => __( 'Flat', 'donate-cz' ),
			'off'      => __( 'Only inside an element with the class dcz-dark', 'donate-cz' ),
			'auto'     => __( 'Follow the visitor\'s system setting', 'donate-cz' ),
		);
	}

	/**
	 * Field groups.
	 *
	 * @return array<string, string>
	 */
	public static function groups(): array {
		return array(
			'colors'   => __( 'Colours', 'donate-cz' ),
			'text'     => __( 'Text', 'donate-cz' ),
			'shape'    => __( 'Shape and size', 'donate-cz' ),
			'layout'   => __( 'Layout', 'donate-cz' ),
			'progress' => __( 'Progress bar', 'donate-cz' ),
			'dark'     => __( 'Dark mode', 'donate-cz' ),
		);
	}

	/**
	 * Field metadata for the live preview script.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function script_fields(): array {
		$out = array();
		foreach ( Appearance::fields() as $key => $field ) {
			$item = array(
				'type'    => $field['type'],
				'default' => $field['default'],
				'var'     => $field['var'] ?? '',
				'variant' => $field['variant'] ?? '',
				'dark'    => ! empty( $field['dark'] ),
			);
			if ( 'choice' === $field['type'] && isset( $field['var'] ) ) {
				$item['map'] = array();
				foreach ( $field['choices'] ?? array() as $choice ) {
					$item['map'][ $choice ] = Appearance::css_value( 'choice', $choice );
				}
			}
			$out[ $key ] = $item;
		}
		return $out;
	}

	/**
	 * Currently edited preset ID.
	 */
	private function current_id(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Selects what to show.
		$id = isset( $_GET['preset'] ) ? Appearance::id( sanitize_text_field( wp_unslash( $_GET['preset'] ) ) ) : Appearance::DEFAULT_ID;
		return $this->appearance->exists( $id ) ? $id : Appearance::DEFAULT_ID;
	}

	/**
	 * Renders the page.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$all    = $this->appearance->all();
		$id     = $this->current_id();
		$preset = $this->appearance->preset( $id );
		$name   = Appearance::OPTION;
		$labels = self::labels();
		$fields = Appearance::fields();

		echo '<div class="wrap dcz-appearance"><h1>' . esc_html__( 'Appearance', 'donate-cz' ) . '</h1>';
		settings_errors();
		echo '<p>' . esc_html__( 'Presets change the colours, sizes and layout of forms, buttons, progress bars and campaign blocks. The "Default" preset applies everywhere; another preset applies where you add theme="its ID" to a shortcode or choose it in a block.', 'donate-cz' ) . '</p>';

		echo '<nav class="dcz-presets" aria-label="' . esc_attr__( 'Presets', 'donate-cz' ) . '"><ul class="subsubsub">';
		$links = array();
		foreach ( $all['presets'] as $pid => $p ) {
			$url     = admin_url( 'admin.php?page=' . self::SLUG . '&preset=' . rawurlencode( (string) $pid ) );
			$current = (string) $pid === $id ? ' class="current" aria-current="page"' : '';
			$links[] = '<li><a href="' . esc_url( $url ) . '"' . $current . '>' . esc_html( (string) $p['name'] ) . '</a> <code>' . esc_html( (string) $pid ) . '</code></li>';
		}
		echo implode( ' | ', $links ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		echo '</ul></nav><br class="clear">';

		$preview = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::PREVIEW_ACTION . '&preset=' . rawurlencode( $id ) ), self::PREVIEW_ACTION );
		echo '<div class="dcz-appearance__layout" data-dcz-appearance data-dcz-fields="' . esc_attr( (string) wp_json_encode( self::script_fields() ) ) . '">';

		echo '<form method="post" action="options.php" class="dcz-appearance__form">';
		settings_fields( self::GROUP );
		echo '<input type="hidden" name="' . esc_attr( $name . '[preset_id]' ) . '" value="' . esc_attr( $id ) . '">';
		echo '<table class="form-table" role="presentation"><tbody>';
		if ( Appearance::DEFAULT_ID !== $id ) {
			echo '<tr><th scope="row"><label for="dcz-ap-name">' . esc_html__( 'Name', 'donate-cz' ) . '</label></th><td><input type="text" class="regular-text" id="dcz-ap-name" name="' . esc_attr( $name . '[preset][name]' ) . '" value="' . esc_attr( (string) $preset['name'] ) . '" maxlength="60"></td></tr>';
		}
		echo '</tbody></table>';

		foreach ( self::groups() as $group => $group_label ) {
			echo '<h2>' . esc_html( $group_label ) . '</h2>';
			if ( 'dark' === $group ) {
				echo '<p class="description">' . esc_html__( 'Dark colours apply inside any element with the class dcz-dark (for example a dark section of your theme) and, if you choose so, when the visitor\'s system uses a dark theme.', 'donate-cz' ) . '</p>';
			}
			echo '<table class="form-table" role="presentation"><tbody>';
			foreach ( $fields as $key => $field ) {
				if ( $group === $field['group'] ) {
					$this->field_row( $key, $field, $preset[ $key ] ?? $field['default'], $labels[ $key ] ?? $key );
				}
			}
			echo '</tbody></table>';
		}

		echo '<h2>' . esc_html__( 'Custom CSS', 'donate-cz' ) . '</h2>';
		if ( current_user_can( self::CSS_CAP ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'Custom CSS applies to all presets and can break the form or hide important information (amount, consents, errors). Test it on a phone and with the keyboard. Prefer the settings above, which survive plugin updates safely.', 'donate-cz' ) . '</p></div>';
			echo '<p><label for="dcz-ap-css" class="screen-reader-text">' . esc_html__( 'Custom CSS', 'donate-cz' ) . '</label><textarea id="dcz-ap-css" class="large-text code" rows="8" name="' . esc_attr( $name . '[custom_css]' ) . '" spellcheck="false">' . esc_textarea( $all['custom_css'] ) . '</textarea></p>';
		} else {
			echo '<p>' . esc_html__( 'Only users who may edit CSS of the site can change the custom CSS.', 'donate-cz' ) . '</p>';
		}

		echo '<p class="submit">';
		submit_button( __( 'Save preset', 'donate-cz' ), 'primary', 'submit', false );
		echo '</p><h2>' . esc_html__( 'New preset', 'donate-cz' ) . '</h2><p><label for="dcz-ap-new">' . esc_html__( 'Save the values above as a new preset named', 'donate-cz' ) . '</label> ';
		echo '<input type="text" id="dcz-ap-new" name="' . esc_attr( $name . '[new_name]' ) . '" maxlength="60" value=""> ';
		submit_button( __( 'Create preset', 'donate-cz' ), 'secondary', 'dcz-create', false );
		echo '</p><p class="description">' . esc_html__( 'The ID for the theme attribute is made from the name (lowercase letters, digits and hyphens). At most 20 presets.', 'donate-cz' ) . '</p>';
		if ( Appearance::DEFAULT_ID !== $id ) {
			echo '<p><label><input type="checkbox" name="' . esc_attr( $name . '[delete]' ) . '" value="1"> ' . esc_html__( 'Delete this preset when saving (shortcodes that use it fall back to the default preset)', 'donate-cz' ) . '</label></p>';
		}
		echo '</form>';

		echo '<div class="dcz-appearance__preview"><div class="dcz-appearance__toolbar" role="group" aria-label="' . esc_attr__( 'Preview width', 'donate-cz' ) . '">';
		foreach ( array(
			'375'  => __( 'Mobile', 'donate-cz' ),
			'768'  => __( 'Tablet', 'donate-cz' ),
			'1200' => __( 'Desktop', 'donate-cz' ),
		) as $width => $label ) {
			echo '<button type="button" class="button" data-dcz-width="' . esc_attr( (string) $width ) . '" aria-pressed="' . ( '375' === (string) $width ? 'true' : 'false' ) . '">' . esc_html( $label ) . '</button> ';
		}
		echo '<label><input type="checkbox" data-dcz-preview-dark> ' . esc_html__( 'Dark background', 'donate-cz' ) . '</label></div>';
		echo '<p class="description">' . esc_html__( 'The preview shows the real form with your unsaved changes. It cannot be submitted.', 'donate-cz' ) . '</p>';
		echo '<div class="dcz-appearance__frame"><iframe title="' . esc_attr__( 'Form preview', 'donate-cz' ) . '" src="' . esc_url( $preview ) . '" width="375" height="900" loading="lazy"></iframe></div></div>';
		echo '</div></div>';
	}

	/**
	 * One field row.
	 *
	 * @param string               $key   Field.
	 * @param array<string, mixed> $field Definition.
	 * @param mixed                $value Current value.
	 * @param string               $label Label.
	 */
	private function field_row( string $key, array $field, mixed $value, string $label ): void {
		$name = Appearance::OPTION . '[preset][' . $key . ']';
		$id   = 'dcz-ap-' . $key;
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		switch ( $field['type'] ) {
			case 'color':
				echo '<input type="color" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" data-dcz-field="' . esc_attr( $key ) . '">';
				break;
			case 'px':
			case 'rem':
				echo '<input type="number" class="small-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) (int) $value ) . '" min="' . esc_attr( (string) ( $field['min'] ?? 0 ) ) . '" max="' . esc_attr( (string) ( $field['max'] ?? 100 ) ) . '" step="1" data-dcz-field="' . esc_attr( $key ) . '">';
				break;
			case 'bool':
				echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="0"><input type="checkbox" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="1"' . checked( (bool) $value, true, false ) . ' data-dcz-field="' . esc_attr( $key ) . '">';
				break;
			case 'choice':
				$choices = self::choice_labels();
				echo '<select id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" data-dcz-field="' . esc_attr( $key ) . '">';
				foreach ( (array) ( $field['choices'] ?? array() ) as $choice ) {
					echo '<option value="' . esc_attr( (string) $choice ) . '"' . selected( $value, $choice, false ) . '>' . esc_html( $choices[ $choice ] ?? (string) $choice ) . '</option>';
				}
				echo '</select>';
				break;
			default:
				echo '<input type="text" class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '" data-dcz-field="' . esc_attr( $key ) . '">';
				echo '<p class="description">' . esc_html__( '"inherit" uses the font of your theme. Fonts are not downloaded: use a font your theme already loads, or a system font such as Georgia, serif.', 'donate-cz' ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * Preview document: the real form, button and progress bar of the
	 * default campaign rendered in preview mode (nothing can be submitted).
	 */
	public function handle_preview(): void {
		check_admin_referer( self::PREVIEW_ACTION );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$id = $this->current_id();
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex' );
		echo $this->preview_document( $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		exit;
	}

	/**
	 * Preview HTML.
	 *
	 * @param string $id Preset ID.
	 */
	public function preview_document( string $id ): string {
		$campaign_id = (int) $this->settings->get( 'default_campaign' );
		$campaign    = $campaign_id > 0 ? $this->campaigns->find( $campaign_id ) : null;
		if ( null === $campaign ) {
			$first    = $this->campaigns->published( 1 );
			$campaign = $first[0] ?? null;
		}

		$body = '';
		if ( null === $campaign ) {
			$body = '<p class="dcz-root dcz-notice">' . esc_html__( 'Create and publish a campaign to see the preview.', 'donate-cz' ) . '</p>';
		} else {
			$theme   = Appearance::DEFAULT_ID === $id ? '' : ' theme="' . $id . '"';
			$preview = static fn(): bool => true;
			add_filter( 'dcz_is_preview', $preview );
			$body   .= do_shortcode( '[donate_form id="' . $campaign->id . '"' . $theme . ']' );
			$body   .= do_shortcode( '[donate_progress id="' . $campaign->id . '"' . $theme . ']' );
			$body   .= '<p>' . do_shortcode( '[donate_button id="' . $campaign->id . '"' . $theme . ']' ) . '</p>';
			remove_filter( 'dcz_is_preview', $preview );
		}

		ob_start();
		wp_print_styles( array( Assets::HANDLE ) );
		$styles = (string) ob_get_clean();
		ob_start();
		wp_print_scripts( array( Assets::HANDLE ) );
		$scripts = (string) ob_get_clean();

		return '<!DOCTYPE html><html lang="' . esc_attr( get_bloginfo( 'language' ) ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
			. '<title>' . esc_html__( 'Form preview', 'donate-cz' ) . '</title>' . $styles . '</head>'
			. '<body class="dcz-preview-doc">' . $body . $scripts . '</body></html>';
	}
}
