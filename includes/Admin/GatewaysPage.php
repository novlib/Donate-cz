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
use DonateCZ\Core\KeyStore;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Mode;
use DonateCZ\Payments\Credentials;
use DonateCZ\Payments\GatewayInterface;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\Gateways\StripeConnect;
use DonateCZ\Payments\Gateways\StripeGateway;
use DonateCZ\Rest\RestApi;
use DonateCZ\Security\RsaKey;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the settings_fields() of every gateway (spec 2.5).
 *
 * Secrets are stored encrypted, shown masked and never echoed back; an
 * empty field keeps the stored value, deleting needs an explicit checkbox.
 * Values defined as wp-config.php constants cannot be changed here.
 *
 * Field types: "secret" (one token), "key" (a PEM key pasted into a text
 * area; only its fingerprint is ever shown, a key file named in wp-config.php
 * wins) and "info" (a read-only value such as a URL to report to the
 * gateway; the value is the description).
 */
final class GatewaysPage {

	public const SLUG   = 'donate-cz-gateways';
	public const ACTION = 'dcz_save_gateways';

	/**
	 * Stripe set up from one key (OPEN-QUESTIONS 159).
	 */
	public const CONNECT = 'dcz_stripe_connect';

	/**
	 * Constructor.
	 *
	 * @param Settings                         $settings Secret storage.
	 * @param \Closure(): GatewayRegistry      $gateways Registry factory.
	 * @param AuditLog                         $audit    Audit log.
	 * @param KeyStore|null                    $keys     Key files and stored keys.
	 * @param SettingsPage|null                $form     Settings tabs of the Payments branch.
	 * @param (\Closure(): StripeConnect)|null $connect Stripe set up from one key.
	 */
	public function __construct(
		private Settings $settings,
		private \Closure $gateways,
		private AuditLog $audit,
		private ?KeyStore $keys = null,
		private ?SettingsPage $form = null,
		private ?\Closure $connect = null,
	) {
		$this->keys ??= new KeyStore( $settings );
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_save' ) );
		add_action( 'admin_post_' . self::CONNECT, array( $this, 'handle_connect' ) );
	}

	/**
	 * Webhook URL of a gateway.
	 *
	 * @param string $gateway_id Gateway ID.
	 */
	public static function webhook_url( string $gateway_id ): string {
		return rest_url( RestApi::ROUTE_NAMESPACE . '/webhook/' . $gateway_id );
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
	 * State dot of a gateway tab, from the credentials of the current mode
	 * (stored or from wp-config.php). Whether the gateway is turned on in
	 * "Payment methods" does not matter here. Gateway tabs form the second row.
	 *
	 * @param list<array{key: string, label: string, state: string}> $credentials Credentials.
	 * @return array{status: string, status_label: string, status_title: string, row: int}
	 */
	public static function status_tab( array $credentials ): array {
		$status = Credentials::summary( $credentials );
		$label  = match ( $status ) {
			Credentials::READY   => __( 'Ready', 'donate-cz' ),
			Credentials::PARTIAL => __( 'Partly set up', 'donate-cz' ),
			default              => __( 'Not configured', 'donate-cz' ),
		};
		$details = array();
		if ( Credentials::READY === $status ) {
			$details[] = __( 'All details needed in the current payment mode are set.', 'donate-cz' );
		} elseif ( Credentials::NONE === $status ) {
			$details[] = __( 'No details of the current payment mode are set.', 'donate-cz' );
		} else {
			$missing = Credentials::labels( $credentials, Credentials::MISSING );
			$invalid = Credentials::labels( $credentials, Credentials::INVALID );
			if ( array() !== $missing ) {
				/* translators: %s: list of setting names. */
				$details[] = sprintf( __( 'Missing: %s.', 'donate-cz' ), implode( ', ', $missing ) );
			}
			if ( array() !== $invalid ) {
				/* translators: %s: list of setting names. */
				$details[] = sprintf( __( 'Unexpected format: %s.', 'donate-cz' ), implode( ', ', $invalid ) );
			}
		}
		return array(
			'status'       => $status,
			'status_label' => $label,
			'status_title' => $label . ': ' . implode( ' ', $details ),
			'row'          => 1,
		);
	}

	/**
	 * Views of Settings → Payments: gateways and methods, the Fio bank
	 * transfer screen (OPEN-QUESTIONS 181) and the add-ons (M12). Each link is shown only to users
	 * who may open it; with one view left there is no navigation.
	 *
	 * @param string $current Page slug of the current view.
	 */
	public static function render_views( string $current ): void {
		$views = array();
		if ( current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			$views[ self::SLUG ] = __( 'Gateways and payment methods', 'donate-cz' );
		}
		if ( current_user_can( Capabilities::MANAGE_DONATIONS ) ) {
			$views[ BankPage::SLUG ] = BankPage::title();
		}
		if ( current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			$views[ AddonsPage::SLUG ] = AddonsPage::title();
		}
		if ( count( $views ) < 2 ) {
			return;
		}
		echo '<nav class="dcz-ui dcz-views" aria-label="' . esc_attr__( 'Payments', 'donate-cz' ) . '"><ul class="dcz-subtabs__list">';
		foreach ( $views as $slug => $label ) {
			$aria = $slug === $current ? ' aria-current="page"' : '';
			echo '<li><a class="dcz-subtabs__tab" href="' . esc_url( admin_url( 'admin.php?page=' . $slug ) ) . '"' . $aria . '>' . esc_html( $label ) . '</a></li>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $aria is static.
		}
		echo '</ul></nav>';
	}

	/**
	 * Renders the page.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Payments', 'donate-cz' ) . '</h1>';
		self::render_views( self::SLUG );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display flag only.
		if ( isset( $_GET['updated'] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'Settings saved.', 'donate-cz' ) . '</p></div>';
		}
		$this->render_connect_notice();

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::ACTION );

		$tabs = null !== $this->form ? $this->form->tab_labels( SettingsPage::PAYMENTS ) : array();
		foreach ( $this->configurable() as $id => $gateway ) {
			$tabs[ 'gateway-' . $id ] = array( 'label' => $gateway->label() ) + self::status_tab( $gateway->credentials() );
		}
		Tabs::open( __( 'Payments', 'donate-cz' ), $tabs );
		$this->form?->render_panels( SettingsPage::PAYMENTS );

		foreach ( $this->configurable() as $id => $gateway ) {
			Tabs::panel( 'gateway-' . $id, $gateway->label() );
			/* translators: %s: current payment mode (Test or Live). */
			echo '<p>' . esc_html( sprintf( __( 'Current payment mode: %s. Keys of the other mode are kept for later.', 'donate-cz' ), 'live' === $this->settings->get( 'mode' ) ? __( 'Live', 'donate-cz' ) : __( 'Test', 'donate-cz' ) ) ) . '</p>';
			echo '<p>' . esc_html__( 'Secrets are stored encrypted. Leave a field empty to keep the stored value. Values can also be defined in wp-config.php as constants (for example DCZ_STRIPE_LIVE_SECRET_KEY); a constant wins.', 'donate-cz' ) . '</p>';
			$url = self::webhook_url( $id );
			echo '<p><label for="dcz-webhook-' . esc_attr( $id ) . '">' . esc_html__( 'Webhook URL', 'donate-cz' ) . '</label><br>';
			echo '<input type="url" class="large-text code" id="dcz-webhook-' . esc_attr( $id ) . '" value="' . esc_attr( $url ) . '" readonly> ';
			echo '<button type="button" class="button" data-dcz-copy="dcz-webhook-' . esc_attr( $id ) . '" data-dcz-copied="' . esc_attr__( 'Copied', 'donate-cz' ) . '">' . esc_html__( 'Copy', 'donate-cz' ) . '</button></p>';

			if ( StripeGateway::ID === $id && null !== $this->connect ) {
				$this->render_connect();
			}
			echo '<table class="form-table" role="presentation"><tbody>';
			foreach ( $gateway->settings_fields() as $field ) {
				$this->render_field( $id, $field );
			}
			echo '</tbody></table>';
			Tabs::end_panel();
		}
		Tabs::close();
		if ( array() === $tabs ) {
			echo '<p>' . esc_html__( 'No gateway with settings is available.', 'donate-cz' ) . '</p>';
		} else {
			Tabs::save_bar();
		}
		echo '</form>';
		if ( null !== $this->connect ) {
			// Separate form: the key and the buttons in the Stripe tab point to it (form attribute).
			echo '<form id="dcz-stripe-connect" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="' . esc_attr( self::CONNECT ) . '">';
			wp_nonce_field( self::CONNECT );
			echo '</form>';
		}
		echo '</div>';
	}

	/**
	 * Stripe: one key and a button instead of a manual webhook.
	 */
	private function render_connect(): void {
		$mode      = Mode::Live === Mode::tryFrom( (string) $this->settings->get( 'mode' ) ) ? Mode::Live : Mode::Test;
		$connected = 'database' === $this->settings->secret_source( StripeGateway::secret_names( $mode )['webhook'] );
		echo '<div class="dcz-connect">';
		echo '<h3>' . esc_html__( 'Connect with one key', 'donate-cz' ) . '</h3>';
		echo '<p>' . esc_html__( 'Paste a secret or restricted key from the Stripe dashboard (Developers → API keys) and press Connect. The plugin checks the key, creates the webhook of this site with the right events and saves its signing secret. A test key connects the test mode, a live key the live mode.', 'donate-cz' ) . '</p>';
		echo '<p class="dcz-connect__row"><label for="dcz-stripe-key">' . esc_html__( 'Secret or restricted key', 'donate-cz' ) . '</label> ';
		echo '<input type="password" class="regular-text code" id="dcz-stripe-key" name="stripe_key" form="dcz-stripe-connect" value="" autocomplete="new-password" spellcheck="false" placeholder="rk_… / sk_…"> ';
		echo '<button type="submit" class="button button-primary" form="dcz-stripe-connect" name="do" value="connect">' . esc_html__( 'Connect to Stripe', 'donate-cz' ) . '</button>';
		if ( $connected ) {
			echo ' <button type="submit" class="button delete" form="dcz-stripe-connect" name="do" value="disconnect" data-dcz-confirm="' . esc_attr__( 'Disconnect Stripe? The webhook is deleted in Stripe and the stored key and signing secret of the current mode are removed. Card payments through Stripe stop working.', 'donate-cz' ) . '">' . esc_html__( 'Disconnect', 'donate-cz' ) . '</button>';
		}
		echo '</p>';
		echo '<p class="description">' . esc_html__( 'Leave the key empty to connect with the key already saved. The key needs write access to Webhook Endpoints; you can remove that permission after connecting. The webhook can also be created by hand with the fields below.', 'donate-cz' ) . '</p>';
		echo '</div>';
	}

	/**
	 * Result of the last connect or disconnect of this user.
	 */
	private function render_connect_notice(): void {
		$key    = self::connect_transient();
		$result = get_transient( $key );
		if ( ! is_array( $result ) ) {
			return;
		}
		delete_transient( $key );
		$ok      = true === ( $result['ok'] ?? false );
		$message = self::connect_message( $result );
		echo '<div class="notice notice-' . ( $ok ? 'success' : 'error' ) . '" role="' . ( $ok ? 'status' : 'alert' ) . '"><p>' . esc_html( $message ) . '</p></div>';
	}

	/**
	 * Text of a connect result.
	 *
	 * @param array<string, mixed> $result Result of StripeConnect.
	 */
	public static function connect_message( array $result ): string {
		$mode = 'live' === ( $result['mode'] ?? '' ) ? __( 'Live', 'donate-cz' ) : __( 'Test', 'donate-cz' );
		$code = is_string( $result['code'] ?? null ) ? $result['code'] : '';
		if ( 'connected' === $code ) {
			$account = is_string( $result['account'] ?? null ) ? $result['account'] : '';
			$text    = '' !== $account
				/* translators: 1: payment mode (Test or Live), 2: name of the Stripe account. */
				? sprintf( __( 'Stripe is connected (%1$s mode, account %2$s). The webhook was created and its signing secret saved.', 'donate-cz' ), $mode, $account )
				/* translators: %s: payment mode (Test or Live). */
				: sprintf( __( 'Stripe is connected (%s mode). The webhook was created and its signing secret saved.', 'donate-cz' ), $mode );
			if ( isset( $result['charges'] ) && false === $result['charges'] && '' !== $account ) {
				$text .= ' ' . __( 'Stripe does not allow this account to accept payments yet; finish the account activation in the Stripe dashboard.', 'donate-cz' );
			}
			return $text;
		}
		if ( 'disconnected' === $code ) {
			/* translators: %s: payment mode (Test or Live). */
			return sprintf( __( 'Stripe is disconnected (%s mode).', 'donate-cz' ), $mode );
		}
		return match ( $code ) {
			'invalid_key'         => __( 'This is not a Stripe secret or restricted key. It starts with sk_ or rk_, followed by test_ or live_.', 'donate-cz' ),
			'no_key'              => __( 'Paste the key first: no key of the current mode is saved.', 'donate-cz' ),
			'key_refused'         => __( 'Stripe refused the key. Check that you copied the whole key and that it has not been deleted.', 'donate-cz' ),
			'permission'          => __( 'The key may not manage webhooks. Give the restricted key write access to Webhook Endpoints, or create the webhook by hand.', 'donate-cz' ),
			'webhook_constant'    => __( 'The webhook signing secret is set in wp-config.php. Remove the constant to connect automatically.', 'donate-cz' ),
			'key_constant'        => __( 'The key is set in wp-config.php. Leave the field empty to connect with it.', 'donate-cz' ),
			'network'             => __( 'Stripe could not be reached. Please try again later.', 'donate-cz' ),
			'storage'             => __( 'The keys could not be saved. Nothing was changed in Stripe.', 'donate-cz' ),
			'unexpected_response' => __( 'Stripe answered in an unexpected way. Please try again or create the webhook by hand.', 'donate-cz' ),
			/* translators: %s: error code from Stripe. */
			default               => sprintf( __( 'Stripe refused the request (%s). For a local site without HTTPS the webhook cannot be created; use the fields below.', 'donate-cz' ), substr( $code, 0, 60 ) ),
		};
	}

	/**
	 * Transient holding the last result for the current user.
	 */
	private static function connect_transient(): string {
		return 'dcz_stripe_connect_' . get_current_user_id();
	}

	/**
	 * Connect or disconnect Stripe (admin-post).
	 */
	public function handle_connect(): void {
		check_admin_referer( self::CONNECT );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) || null === $this->connect ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$do = isset( $_POST['do'] ) && is_string( $_POST['do'] ) ? sanitize_key( wp_unslash( $_POST['do'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A key must not be altered by sanitizing; StripeConnect accepts only the strict key format.
		$key = isset( $_POST['stripe_key'] ) && is_string( $_POST['stripe_key'] ) ? trim( wp_unslash( $_POST['stripe_key'] ) ) : '';
		set_transient( self::connect_transient(), $this->connect_result( $do, $key ), 300 );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '#gateway-stripe' ) );
		exit;
	}

	/**
	 * Carries out a checked connect or disconnect.
	 *
	 * @param string $action connect or disconnect.
	 * @param string $key    Pasted key ('' = the saved one).
	 * @return array<string, mixed> Result (never a secret).
	 */
	public function connect_result( string $action, string $key ): array {
		if ( null === $this->connect || ! in_array( $action, array( 'connect', 'disconnect' ), true ) ) {
			return array(
				'ok'   => false,
				'code' => 'stripe_error',
			);
		}
		$mode    = Mode::Live === Mode::tryFrom( (string) $this->settings->get( 'mode' ) ) ? Mode::Live : Mode::Test;
		$service = ( $this->connect )();
		$result  = 'connect' === $action ? $service->connect( $key, $mode ) : $service->disconnect( $mode );
		$this->audit->record(
			'connect' === $action ? 'stripe.connected' : 'stripe.disconnected',
			'settings',
			'',
			array(
				'ok'       => $result['ok'],
				'code'     => $result['code'],
				'mode'     => $result['mode'],
				'endpoint' => $result['endpoint'] ?? '',
			)
		);
		if ( $result['ok'] ) {
			$names = StripeGateway::secret_names( Mode::from( $result['mode'] ) );
			do_action( 'dcz_gateway_settings_changed', array( $names['key'], $names['webhook'] ) );
		}
		return $result;
	}

	/**
	 * One secret field.
	 *
	 * @param string                                                               $gateway Gateway ID.
	 * @param array{key: string, type: string, label: string, description: string} $field   Field.
	 */
	private function render_field( string $gateway, array $field ): void {
		if ( ! self::belongs_to( $gateway, $field['key'] ) ) {
			return;
		}
		if ( 'info' === $field['type'] ) {
			$this->render_info( $field );
			return;
		}
		if ( 'key' === $field['type'] ) {
			$this->render_key( $field );
			return;
		}
		if ( 'secret' !== $field['type'] ) {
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
	 * A read-only value (e.g. a URL the gateway needs to know).
	 *
	 * @param array{key: string, type: string, label: string, description: string} $field Field.
	 */
	private function render_info( array $field ): void {
		$id = 'dcz-info-' . $field['key'];
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ) . '</label></th><td>';
		echo '<input type="text" class="large-text code" id="' . esc_attr( $id ) . '" value="' . esc_attr( $field['description'] ) . '" readonly> ';
		echo '<button type="button" class="button" data-dcz-copy="' . esc_attr( $id ) . '" data-dcz-copied="' . esc_attr__( 'Copied', 'donate-cz' ) . '">' . esc_html__( 'Copy', 'donate-cz' ) . '</button>';
		echo '</td></tr>';
	}

	/**
	 * A PEM key: text area to paste a new one, fingerprint of the current one.
	 *
	 * @param array{key: string, type: string, label: string, description: string} $field Field.
	 */
	private function render_key( array $field ): void {
		$key         = $field['key'];
		$id          = 'dcz-key-' . $key;
		$source      = $this->keys?->source( $key ) ?? 'none';
		$fingerprint = RsaKey::fingerprint( $this->keys?->get( $key ) ?? '' );

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] ) . '</label></th><td>';
		if ( '' !== $fingerprint ) {
			/* translators: %s: key fingerprint (hex). */
			echo '<p><code>' . esc_html( sprintf( __( 'Fingerprint (SHA-256): %s', 'donate-cz' ), $fingerprint ) ) . '</code></p>';
		} elseif ( 'none' !== $source ) {
			echo '<p class="description"><strong>' . esc_html__( 'The key cannot be read. Check the file or paste the key again.', 'donate-cz' ) . '</strong></p>';
		}
		if ( KeyStore::SOURCE_FILE === $source ) {
			/* translators: %s: name of a wp-config.php constant. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Loaded from the file set in wp-config.php (%s).', 'donate-cz' ), KeyStore::file_constant( $key ) ) ) . '</p>';
		} elseif ( 'constant' === $source ) {
			echo '<p class="description">' . esc_html__( 'Defined in wp-config.php.', 'donate-cz' ) . '</p>';
		} else {
			echo '<textarea class="large-text code" rows="4" id="' . esc_attr( $id ) . '" name="dcz_secrets[' . esc_attr( $key ) . ']" autocomplete="off" spellcheck="false" placeholder="-----BEGIN …-----"></textarea>';
			if ( 'database' === $source ) {
				echo '<label><input type="checkbox" name="dcz_delete[]" value="' . esc_attr( $key ) . '"> ' . esc_html__( 'Delete', 'donate-cz' ) . '</label>';
			}
			/* translators: %s: name of a wp-config.php constant. */
			echo '<p class="description">' . esc_html( sprintf( __( 'Paste the key in PEM format; it is stored encrypted. Alternatively set the path to the key file in wp-config.php as %s (preferably outside the web root).', 'donate-cz' ), KeyStore::file_constant( $key ) ) ) . '</p>';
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

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only keys of the Payments branch are kept and Settings::sanitize() / MethodRouting::sanitize() validate each value.
		$this->form?->save_branch( SettingsPage::PAYMENTS, wp_unslash( $_POST ) );
		$changed = $this->save( $secrets, $delete );
		if ( array() !== $changed ) {
			$this->audit->record( 'gateways.secrets_updated', 'settings', '', array( 'changed' => $changed ) );

			/**
			 * Fires when gateway credentials change (administrator alert, spec 23.10).
			 *
			 * @param list<string> $changed Changed keys, never values.
			 */
			do_action( 'dcz_gateway_settings_changed', $changed );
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
				if ( ! in_array( $field['type'], array( 'secret', 'key' ), true ) || ! self::belongs_to( $gateway->id(), $key ) || in_array( $this->keys?->source( $key ), array( 'constant', KeyStore::SOURCE_FILE ), true ) ) {
					continue;
				}
				if ( in_array( $key, $delete, true ) ) {
					$this->settings->delete_secret( $key );
					$changed[] = $key;
					continue;
				}
				$value = $secrets[ $key ] ?? '';
				if ( 'key' === $field['type'] ) {
					// A key is accepted only as one well-formed PEM block.
					if ( is_string( $value ) && '' !== RsaKey::kind( $value ) && $this->settings->set_secret( $key, RsaKey::normalize( $value ) ) ) {
						$changed[] = $key;
					}
					continue;
				}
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
