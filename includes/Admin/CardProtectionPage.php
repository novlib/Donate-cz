<?php
/**
 * Payment protection screen.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Core\Settings;
use DonateCZ\Security\CardGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Donate CZ → Payment protection (spec 23.2): the emergency switch for card
 * payments, the automatic pause threshold, blocked e-mail domains and the
 * Turnstile keys. Every change is written to the audit log.
 */
final class CardProtectionPage {

	public const SLUG   = 'donate-cz-protection';
	public const ACTION = 'dcz_card_protection';
	public const SECRET = 'turnstile_secret_key';

	/**
	 * Constructor.
	 *
	 * @param CardGuard         $guard    Card guard.
	 * @param Settings          $settings Settings.
	 * @param AuditLog          $audit    Audit log.
	 * @param SettingsPage|null $form     Settings tabs of the Security branch.
	 */
	public function __construct(
		private CardGuard $guard,
		private Settings $settings,
		private AuditLog $audit,
		private ?SettingsPage $form = null
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
		add_action( 'admin_notices', array( $this, 'paused_notice' ) );
	}

	/**
	 * Screen URL.
	 *
	 * @param string $notice Notice key.
	 */
	public static function url( string $notice = '' ): string {
		$url = admin_url( 'admin.php?page=' . self::SLUG );
		return '' === $notice ? $url : add_query_arg( 'dcz_notice', $notice, $url );
	}

	/**
	 * Warning on every admin screen while card payments are paused.
	 */
	public function paused_notice(): void {
		$state = $this->guard->pause_state();
		if ( null === $state || ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}
		$text = 'auto' === $state['reason']
			? __( 'Card payments are paused automatically because of many failed card payments (possible card testing).', 'donate-cz' )
			: __( 'Card payments are paused (emergency switch).', 'donate-cz' );
		echo '<div class="notice notice-error"><p><strong>' . esc_html( $text ) . '</strong> '
			. '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Payment protection', 'donate-cz' ) . '</a></p></div>';
	}

	/**
	 * The screen.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Security', 'donate-cz' ) . '</h1>';
		$this->render_notice();

		$state = $this->guard->pause_state();
		echo '<h2>' . esc_html__( 'Card payments', 'donate-cz' ) . '</h2>';
		if ( null === $state ) {
			echo '<p>' . esc_html__( 'Card payments are accepted.', 'donate-cz' ) . '</p>';
			$this->button( 'pause', __( 'Pause card payments', 'donate-cz' ), 'delete' );
		} else {
			echo '<p><strong>' . esc_html(
				sprintf(
					/* translators: %s: date and time. */
					__( 'Card payments are paused since %s. Donors can still give by bank transfer or other methods.', 'donate-cz' ),
					wp_date( 'j. n. Y H:i', $state['at'] )
				)
			) . '</strong></p>';
			$this->button( 'resume', __( 'Resume card payments', 'donate-cz' ), 'primary' );
		}

		$key_help = EncryptionKeyHelp::security_section(
			defined( 'DCZ_ENCRYPTION_KEY' ),
			current_user_can( EncryptionKeyHelp::CAPABILITY ),
			admin_url( 'admin.php?page=' . Admin::TOOLS_SLUG )
		);
		echo $key_help; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped when built.

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="do" value="settings">';
		wp_nonce_field( self::ACTION . '|settings' );
		$tabs = null !== $this->form ? $this->form->tab_labels( SettingsPage::SECURITY ) : array();
		$tabs = array_slice( $tabs, 0, 1, true ) + array( 'cards' => array( 'label' => __( 'Payment protection', 'donate-cz' ) ) ) + array_slice( $tabs, 1, null, true );
		Tabs::open( __( 'Security', 'donate-cz' ), $tabs );
		if ( null !== $this->form ) {
			Tabs::panel( 'abuse', $tabs['abuse']['label'] ?? '' );
			$this->form->render_tab( SettingsPage::SECURITY, 'abuse' );
			Tabs::end_panel();
		}
		Tabs::panel( 'cards', __( 'Payment protection', 'donate-cz' ) );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="dcz-auto-pause">' . esc_html__( 'Pause card payments after this many failed card payments in an hour', 'donate-cz' ) . '</label></th><td>'
			. '<input type="number" min="0" max="10000" id="dcz-auto-pause" name="card_auto_pause" value="' . esc_attr( (string) (int) $this->settings->get( 'card_auto_pause' ) ) . '" class="small-text"> '
			. '<p class="description">' . esc_html__( '0 = never pause automatically. Only live payments count. The administrator gets an e-mail.', 'donate-cz' ) . '</p></td></tr>';
		$fields = array(
			'card_ip_failures'   => array( __( 'Suspicious: failed card payments from one IP address in an hour', 'donate-cz' ), 1000 ),
			'card_site_failures' => array( __( 'Suspicious: failed card payments on the whole site in an hour', 'donate-cz' ), 100000 ),
			'card_ip_emails'     => array( __( 'Suspicious: different e-mail addresses from one IP address in an hour', 'donate-cz' ), 1000 ),
		);
		foreach ( $fields as $name => [ $label, $max ] ) {
			$id = 'dcz-' . str_replace( '_', '-', $name );
			echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>'
				. '<input type="number" min="1" max="' . esc_attr( (string) $max ) . '" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $this->guard->threshold( $name ) ) . '" class="small-text">'
				. ( 'card_ip_emails' === $name ? '<p class="description">' . esc_html(
					sprintf(
						/* translators: 1: default for one IP, 2: default for the site, 3: default for e-mail addresses. */
						__( 'When a limit is reached, the form asks for a Turnstile check (or refuses new payments without Turnstile). Only live payments count. Defaults: %1$d, %2$d and %3$d.', 'donate-cz' ),
						CardGuard::THRESHOLDS['card_ip_failures'],
						CardGuard::THRESHOLDS['card_site_failures'],
						CardGuard::THRESHOLDS['card_ip_emails']
					)
				) . '</p>' : '' )
				. '</td></tr>';
		}
		echo '<tr><th scope="row"><label for="dcz-blocked-domains">' . esc_html__( 'Blocked e-mail domains', 'donate-cz' ) . '</label></th><td>'
			. '<textarea id="dcz-blocked-domains" name="blocked_email_domains" rows="4" cols="40" class="code">' . esc_textarea( (string) $this->settings->get( 'blocked_email_domains' ) ) . '</textarea>'
			. '<p class="description">' . esc_html__( 'One domain per line, e.g. disposable e-mail services. Subdomains are blocked too.', 'donate-cz' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="dcz-turnstile-site">' . esc_html__( 'Cloudflare Turnstile site key', 'donate-cz' ) . '</label></th><td>'
			. '<input type="text" id="dcz-turnstile-site" name="turnstile_site_key" value="' . esc_attr( (string) $this->settings->get( 'turnstile_site_key' ) ) . '" class="regular-text code" autocomplete="off"></td></tr>';
		$source = $this->settings->secret_source( self::SECRET );
		echo '<tr><th scope="row"><label for="dcz-turnstile-secret">' . esc_html__( 'Cloudflare Turnstile secret key', 'donate-cz' ) . '</label></th><td>';
		if ( 'constant' === $source ) {
			echo '<p>' . esc_html__( 'Set in wp-config.php (DCZ_TURNSTILE_SECRET_KEY).', 'donate-cz' ) . '</p>';
		} else {
			echo '<input type="password" id="dcz-turnstile-secret" name="turnstile_secret_key" value="" class="regular-text code" autocomplete="new-password" placeholder="' . esc_attr( 'database' === $source ? __( 'Saved – leave empty to keep it', 'donate-cz' ) : '' ) . '">';
			if ( 'database' === $source ) {
				echo ' <label><input type="checkbox" name="turnstile_secret_delete" value="1"> ' . esc_html__( 'Delete', 'donate-cz' ) . '</label>';
			}
		}
		echo '<p class="description">' . esc_html__( 'When activity looks like card testing, the form asks for a Turnstile check; its script is loaded from challenges.cloudflare.com only then. Without the keys, new payments are refused for an hour instead.', 'donate-cz' ) . '</p></td></tr>';
		echo '</tbody></table>';
		echo '<h3>' . esc_html__( 'Recommendations', 'donate-cz' ) . '</h3><ul class="ul-disc">'
			. '<li>' . esc_html__( 'Turn on the fraud protection of your gateway (Stripe Radar and 3-D Secure, the antifraud tools of GoPay, Comgate and others).', 'donate-cz' ) . '</li>'
			. '<li>' . esc_html__( 'Keep the minimum card payment at 100 CZK or more (Settings → Security → Protection against abuse).', 'donate-cz' ) . '</li>'
			. '<li>' . esc_html__( 'If you use Cloudflare, add a bot rule for the page with the form.', 'donate-cz' ) . '</li></ul>';
		Tabs::end_panel();
		if ( null !== $this->form ) {
			Tabs::panel( 'privacy', $tabs['privacy']['label'] ?? '' );
			$this->form->render_tab( SettingsPage::SECURITY, 'privacy' );
			Tabs::end_panel();
		}
		Tabs::close();
		Tabs::save_bar();
		echo '</form>';
		echo '</div>';
	}

	/**
	 * A one-button form.
	 *
	 * @param string $action Action.
	 * @param string $label  Label.
	 * @param string $type   Button type.
	 */
	private function button( string $action, string $label, string $type ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '"><input type="hidden" name="do" value="' . esc_attr( $action ) . '">';
		wp_nonce_field( self::ACTION . '|' . $action );
		submit_button( $label, $type, 'submit', false );
		echo '</form>';
	}

	/**
	 * Result notice after a redirect.
	 */
	private function render_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only, whitelisted value.
		$key   = isset( $_GET['dcz_notice'] ) ? sanitize_key( wp_unslash( (string) $_GET['dcz_notice'] ) ) : '';
		$texts = array(
			'paused'  => __( 'Card payments are paused.', 'donate-cz' ),
			'resumed' => __( 'Card payments are accepted again.', 'donate-cz' ),
			'saved'   => __( 'Settings saved.', 'donate-cz' ),
		);
		if ( isset( $texts[ $key ] ) ) {
			echo '<div class="notice notice-success" role="status"><p>' . esc_html( $texts[ $key ] ) . '</p></div>';
		}
	}

	/**
	 * Form posts.
	 */
	public function handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce checked below for the chosen action.
		$do = isset( $_POST['do'] ) ? sanitize_key( wp_unslash( (string) $_POST['do'] ) ) : '';
		if ( ! in_array( $do, array( 'pause', 'resume', 'settings' ), true ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 400 ) );
		}
		check_admin_referer( self::ACTION . '|' . $do );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		wp_safe_redirect( self::url( $this->apply( $do, wp_unslash( $_POST ) ) ) );
		exit;
	}

	/**
	 * Carries out a checked action.
	 *
	 * @param string               $action pause, resume or settings.
	 * @param array<string, mixed> $post   Unslashed POST data.
	 * @return string Notice key.
	 */
	public function apply( string $action, array $post ): string {
		if ( 'pause' === $action ) {
			$this->guard->pause( 'manual', get_current_user_id() );
			$this->audit->record( 'card_payments.paused' );
			return 'paused';
		}
		if ( 'resume' === $action ) {
			$this->guard->resume();
			$this->audit->record( 'card_payments.resumed' );
			return 'resumed';
		}
		$this->settings->update(
			array(
				'card_auto_pause'       => $post['card_auto_pause'] ?? 0,
				'card_ip_failures'      => $post['card_ip_failures'] ?? '',
				'card_site_failures'    => $post['card_site_failures'] ?? '',
				'card_ip_emails'        => $post['card_ip_emails'] ?? '',
				'blocked_email_domains' => implode( "\n", CardGuard::domains( is_string( $post['blocked_email_domains'] ?? null ) ? $post['blocked_email_domains'] : '' ) ),
				'turnstile_site_key'    => is_string( $post['turnstile_site_key'] ?? null ) && 1 === preg_match( '/^[A-Za-z0-9_-]{0,100}$/D', trim( $post['turnstile_site_key'] ) ) ? trim( $post['turnstile_site_key'] ) : '',
			)
		);
		$secret_changed = false;
		if ( '1' === ( $post['turnstile_secret_delete'] ?? '' ) ) {
			$this->settings->delete_secret( self::SECRET );
			$secret_changed = true;
		} elseif ( is_string( $post['turnstile_secret_key'] ?? null ) && 1 === preg_match( '/^[A-Za-z0-9_-]{10,200}$/D', trim( $post['turnstile_secret_key'] ) ) ) {
			$secret_changed = $this->settings->set_secret( self::SECRET, trim( $post['turnstile_secret_key'] ) );
		}
		$this->form?->save_branch( SettingsPage::SECURITY, $post );
		// Values of secrets are never logged.
		$this->audit->record( 'card_protection.settings_changed', '', '', array( 'secret_changed' => $secret_changed ) );
		return 'saved';
	}
}
