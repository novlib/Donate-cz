<?php
/**
 * Gateway credentials.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Core\Settings;
use DonateCZ\Payments\GatewayInterface;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Rest\RestApi;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the settings_fields() of every gateway (spec 2.5).
 *
 * Secrets are stored encrypted, shown masked and never echoed back; an
 * empty field keeps the stored value, deleting needs an explicit checkbox.
 * Values defined as wp-config.php constants cannot be changed here.
 */
final class GatewaysPage {

	public const SLUG   = 'donate-cz-gateways';
	public const ACTION = 'dcz_save_gateways';

	/**
	 * Constructor.
	 *
	 * @param Settings                    $settings Secret storage.
	 * @param \Closure(): GatewayRegistry $gateways Registry factory.
	 * @param AuditLog                    $audit    Audit log.
	 */
	public function __construct(
		private Settings $settings,
		private \Closure $gateways,
		private AuditLog $audit,
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_save' ) );
	}

	/**
	 * Webhook URL of a gateway.
	 *
	 * @param string $gateway_id Gateway ID.
	 */
	public static function webhook_url( string $gateway_id ): string {
		return rest_url( RestApi::NAMESPACE . '/webhook/' . $gateway_id );
	}

	/**
	 * Gateways that have settings.
	 *
	 * @return array<string, GatewayInterface>
	 */
	private function configurable(): array {
		return array_filter( ( $this->gateways )()->all(), static fn( GatewayInterface $g ): bool => array() !== $g->settings_fields() );
	}

	/**
	 * Renders the page.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Payment gateways', 'donate-cz' ) . '</h1>';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display flag only.
		if ( isset( $_GET['updated'] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Settings saved.', 'donate-cz' ) . '</p></div>';
		}
		/* translators: %s: current payment mode (Test or Live). */
		echo '<p>' . esc_html( sprintf( __( 'Current payment mode: %s. Keys of the other mode are kept for later.', 'donate-cz' ), 'live' === $this->settings->get( 'mode' ) ? __( 'Live', 'donate-cz' ) : __( 'Test', 'donate-cz' ) ) ) . '</p>';
		echo '<p>' . esc_html__( 'Secrets are stored encrypted. Leave a field empty to keep the stored value. Values can also be defined in wp-config.php as constants (for example DCZ_STRIPE_LIVE_SECRET_KEY); a constant wins.', 'donate-cz' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::ACTION );

		foreach ( $this->configurable() as $id => $gateway ) {
			$status = $gateway->is_configured() ? __( 'Ready', 'donate-cz' ) : __( 'Not configured', 'donate-cz' );
			echo '<h2>' . esc_html( $gateway->label() ) . ' <span class="dcz-badge">' . esc_html( $status ) . '</span></h2>';
			$url = self::webhook_url( $id );
			echo '<p><label for="dcz-webhook-' . esc_attr( $id ) . '">' . esc_html__( 'Webhook URL', 'donate-cz' ) . '</label><br>';
			echo '<input type="url" class="large-text code" id="dcz-webhook-' . esc_attr( $id ) . '" value="' . esc_attr( $url ) . '" readonly> ';
			echo '<button type="button" class="button" data-dcz-copy="dcz-webhook-' . esc_attr( $id ) . '" data-dcz-copied="' . esc_attr__( 'Copied', 'donate-cz' ) . '">' . esc_html__( 'Copy', 'donate-cz' ) . '</button></p>';

			echo '<table class="form-table" role="presentation"><tbody>';
			foreach ( $gateway->settings_fields() as $field ) {
				$this->render_field( $id, $field );
			}
			echo '</tbody></table>';
		}
		if ( array() === $this->configurable() ) {
			echo '<p>' . esc_html__( 'No gateway with settings is available.', 'donate-cz' ) . '</p>';
		} else {
			submit_button();
		}
		echo '</form></div>';
	}

	/**
	 * One secret field.
	 *
	 * @param string                                                               $gateway Gateway ID.
	 * @param array{key: string, type: string, label: string, description: string} $field   Field.
	 */
	private function render_field( string $gateway, array $field ): void {
		if ( 'secret' !== $field['type'] || ! self::belongs_to( $gateway, $field['key'] ) ) {
			return;
		}
		$key    = $field['key'];
		$id     = 'dcz-secret-' . $key;
		$source = $this->settings->secret_source( $key );

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ) . '</label></th><td>';
		if ( 'constant' === $source ) {
			echo '<input type="text" class="regular-text" id="' . esc_attr( $id ) . '" value="' . esc_attr( $this->settings->masked_secret( $key ) ) . '" disabled> ';
			echo '<p class="description">' . esc_html__( 'Defined in wp-config.php.', 'donate-cz' ) . '</p>';
		} else {
			echo '<input type="password" class="regular-text" id="' . esc_attr( $id ) . '" name="dcz_secrets[' . esc_attr( $key ) . ']" value="" autocomplete="new-password" spellcheck="false" placeholder="' . esc_attr( $this->settings->masked_secret( $key ) ) . '">';
			if ( 'database' === $source ) {
				echo ' <label><input type="checkbox" name="dcz_delete[]" value="' . esc_attr( $key ) . '"> ' . esc_html__( 'Delete', 'donate-cz' ) . '</label>';
			}
		}
		if ( '' !== $field['description'] ) {
			echo '<p class="description">' . esc_html( $field['description'] ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * Saves the form.
	 */
	public function handle_save(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Secrets are validated per known key in save() and must not be altered by sanitizing.
		$secrets = isset( $_POST['dcz_secrets'] ) && is_array( $_POST['dcz_secrets'] ) ? wp_unslash( $_POST['dcz_secrets'] ) : array();
		$delete  = isset( $_POST['dcz_delete'] ) && is_array( $_POST['dcz_delete'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['dcz_delete'] ) ) : array();

		$changed = $this->save( $secrets, $delete );
		if ( array() !== $changed ) {
			$this->audit->record( 'gateways.secrets_updated', 'settings', '', array( 'changed' => $changed ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&updated=1' ) );
		exit;
	}

	/**
	 * Stores submitted secrets of known fields only.
	 *
	 * @param array<mixed> $secrets Submitted values by key.
	 * @param array<mixed> $delete  Keys to delete.
	 * @return list<string> Changed keys (never values).
	 */
	public function save( array $secrets, array $delete ): array {
		$changed = array();
		foreach ( $this->configurable() as $gateway ) {
			foreach ( $gateway->settings_fields() as $field ) {
				$key = $field['key'];
				if ( 'secret' !== $field['type'] || ! self::belongs_to( $gateway->id(), $key ) || 'constant' === $this->settings->secret_source( $key ) ) {
					continue;
				}
				if ( in_array( $key, $delete, true ) ) {
					$this->settings->delete_secret( $key );
					$changed[] = $key;
					continue;
				}
				$value = $secrets[ $key ] ?? '';
				// Secrets are single tokens: no whitespace or control characters, bounded length.
				if ( is_string( $value ) && 1 === preg_match( '/^[\x21-\x7E]{1,500}$/D', trim( $value ) ) && $this->settings->set_secret( $key, trim( $value ) ) ) {
					$changed[] = $key;
				}
			}
		}
		return $changed;
	}

	/**
	 * Gateways may only define secrets with their own prefix.
	 *
	 * @param string $gateway Gateway ID.
	 * @param string $key     Secret name.
	 */
	private static function belongs_to( string $gateway, string $key ): bool {
		return str_starts_with( $key, $gateway . '_' ) && 1 === preg_match( '/^[a-z0-9_]{3,64}$/D', $key );
	}
}
