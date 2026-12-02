<?php
/**
 * Settings screen.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Core\Capabilities;
use DonateCZ\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Settings API screen. Saving goes through options.php, which checks the
 * nonce; the capability is dcz_manage_settings instead of manage_options.
 */
final class SettingsPage {

	public const GROUP = 'dcz_settings_group';

	/**
	 * Checkbox fields rendered on the page (an unchecked box is not submitted).
	 */
	private const CHECKBOXES = array( 'delete_data_on_uninstall', 'debug' );

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings.
	 */
	public function __construct( private Settings $settings ) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_filter( 'option_page_capability_' . self::GROUP, array( self::class, 'capability' ) );
	}

	/**
	 * Capability required to save the group.
	 */
	public static function capability(): string {
		return Capabilities::MANAGE_SETTINGS;
	}

	/**
	 * Registers the option and its fields.
	 */
	public function register_settings(): void {
		register_setting(
			self::GROUP,
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => fn( $input ): array => $this->settings->sanitize( $input, self::CHECKBOXES ),
				'default'           => Settings::defaults(),
				'show_in_rest'      => false,
			)
		);

		$page = Admin::SETTINGS_SLUG;

		add_settings_section( 'dcz_general', __( 'General', 'donate-cz' ), '__return_null', $page );
		$this->field( 'mode', __( 'Payment mode', 'donate-cz' ), 'dcz_general' );
		$this->field( 'organization_name', __( 'Organization name', 'donate-cz' ), 'dcz_general' );
		$this->field( 'organization_ico', __( 'Company ID (IČO)', 'donate-cz' ), 'dcz_general' );
		$this->field( 'organization_address', __( 'Registered address', 'donate-cz' ), 'dcz_general' );
		$this->field( 'contact_email', __( 'Contact e-mail', 'donate-cz' ), 'dcz_general' );

		add_settings_section( 'dcz_privacy', __( 'Privacy and data', 'donate-cz' ), '__return_null', $page );
		$this->field( 'log_retention_days', __( 'Keep the operational log (days)', 'donate-cz' ), 'dcz_privacy' );
		$this->field( 'audit_retention_days', __( 'Keep the audit log (days)', 'donate-cz' ), 'dcz_privacy' );
		$this->field( 'delete_data_on_uninstall', __( 'Delete all data on uninstall', 'donate-cz' ), 'dcz_privacy' );

		add_settings_section( 'dcz_advanced', __( 'Advanced', 'donate-cz' ), '__return_null', $page );
		$this->field( 'debug', __( 'Debug logging', 'donate-cz' ), 'dcz_advanced' );
	}

	/**
	 * Adds one field.
	 *
	 * @param string $key     Setting key.
	 * @param string $label   Label.
	 * @param string $section Section ID.
	 */
	private function field( string $key, string $label, string $section ): void {
		add_settings_field(
			'dcz_' . $key,
			$label,
			array( $this, 'render_field' ),
			Admin::SETTINGS_SLUG,
			$section,
			array(
				'key'       => $key,
				'label_for' => 'dcz_' . $key,
			)
		);
	}

	/**
	 * Renders one field.
	 *
	 * @param array{key: string} $args Field arguments.
	 */
	public function render_field( array $args ): void {
		$key    = $args['key'];
		$field  = Settings::schema()[ $key ];
		$value  = $this->settings->get( $key );
		$id     = 'dcz_' . $key;
		$name   = Settings::OPTION . '[' . $key . ']';
		$string = is_scalar( $value ) ? (string) $value : '';

		switch ( $field['type'] ) {
			case 'bool':
				printf(
					'<input type="checkbox" id="%1$s" name="%2$s" value="1" %3$s />',
					esc_attr( $id ),
					esc_attr( $name ),
					checked( (bool) $value, true, false )
				);
				break;

			case 'enum':
				printf( '<select id="%1$s" name="%2$s">', esc_attr( $id ), esc_attr( $name ) );
				foreach ( $field['choices'] ?? array() as $choice ) {
					printf( '<option value="%1$s" %2$s>%3$s</option>', esc_attr( $choice ), selected( $string, $choice, false ), esc_html( self::choice_label( $key, $choice ) ) );
				}
				echo '</select>';
				break;

			case 'text':
				printf( '<textarea id="%1$s" name="%2$s" rows="3" class="large-text">%3$s</textarea>', esc_attr( $id ), esc_attr( $name ), esc_textarea( $string ) );
				break;

			case 'int':
				printf(
					'<input type="number" id="%1$s" name="%2$s" value="%3$s" min="%4$d" max="%5$d" class="small-text" />',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( $string ),
					(int) ( $field['min'] ?? 0 ),
					(int) ( $field['max'] ?? PHP_INT_MAX )
				);
				break;

			default:
				printf(
					'<input type="%1$s" id="%2$s" name="%3$s" value="%4$s" class="regular-text" %5$s />',
					'email' === $field['type'] ? 'email' : 'text',
					esc_attr( $id ),
					esc_attr( $name ),
					esc_attr( $string ),
					'ico' === $field['type'] ? 'inputmode="numeric" pattern="[0-9]{8}" maxlength="8"' : ''
				);
		}

		$description = self::description( $key );
		if ( '' !== $description ) {
			printf( '<p class="description">%s</p>', esc_html( $description ) );
		}
	}

	/**
	 * Label of an enum choice.
	 *
	 * @param string $key    Setting key.
	 * @param string $choice Choice.
	 */
	private static function choice_label( string $key, string $choice ): string {
		if ( 'mode' === $key ) {
			return 'live' === $choice ? __( 'Live', 'donate-cz' ) : __( 'Test', 'donate-cz' );
		}
		return $choice;
	}

	/**
	 * Help text under a field.
	 *
	 * @param string $key Setting key.
	 */
	private static function description( string $key ): string {
		return match ( $key ) {
			'mode'                     => __( 'In test mode, gateways use their sandbox credentials and no real money is charged.', 'donate-cz' ),
			'delete_data_on_uninstall' => __( 'Warning: donations are accounting records. When checked, deleting the plugin permanently removes all donations, donors, receipts and settings.', 'donate-cz' ),
			'debug'                    => __( 'Logs more detail. Secrets and card data are never logged.', 'donate-cz' ),
			default                    => '',
		};
	}

	/**
	 * Renders the page.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Donate CZ settings', 'donate-cz' ) . '</h1>';
		settings_errors();
		echo '<form method="post" action="options.php">';
		settings_fields( self::GROUP );
		do_settings_sections( Admin::SETTINGS_SLUG );
		submit_button();
		echo '</form></div>';
	}
}
