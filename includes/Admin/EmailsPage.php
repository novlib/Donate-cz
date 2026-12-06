<?php
/**
 * E-mail settings page.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Emails\EmailSettings;
use DonateCZ\Emails\Notifications;

defined( 'ABSPATH' ) || exit;

/**
 * Sender, templates with smart tags and a test send (spec 14.3).
 */
final class EmailsPage {

	public const SLUG        = 'donate-cz-emails';
	public const GROUP       = 'dcz_emails_group';
	public const TEST_ACTION = 'dcz_test_email';
	public const PREVIEW     = 'dcz_email_preview';

	/**
	 * Constructor.
	 *
	 * @param EmailSettings             $emails        Templates.
	 * @param \Closure(): Notifications $notifications Sender factory (built only when needed).
	 * @param AuditLog                  $audit         Audit log.
	 */
	public function __construct(
		private EmailSettings $emails,
		private \Closure $notifications,
		private AuditLog $audit,
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_filter( 'option_page_capability_' . self::GROUP, array( SettingsPage::class, 'capability' ) );
		add_action( 'admin_post_' . self::TEST_ACTION, array( $this, 'handle_test' ) );
		add_action( 'admin_post_' . self::PREVIEW, array( $this, 'handle_preview' ) );
		add_action( 'update_option_' . EmailSettings::OPTION, array( $this, 'audit_change' ) );
	}

	/**
	 * Registers the option.
	 */
	public function register_settings(): void {
		register_setting(
			self::GROUP,
			EmailSettings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( EmailSettings::class, 'sanitize' ),
				'default'           => EmailSettings::defaults(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Audit entry without values.
	 */
	public function audit_change(): void {
		$this->audit->record( 'emails.updated', 'settings' );
	}

	/**
	 * Renders the page.
	 */
	public function render(): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$settings = $this->emails->all();
		$name     = EmailSettings::OPTION;

		echo '<div class="wrap"><h1>' . esc_html__( 'E-mails', 'donate-cz' ) . '</h1>';
		settings_errors();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display flag only.
		$test = isset( $_GET['dcz_test'] ) ? sanitize_key( wp_unslash( $_GET['dcz_test'] ) ) : '';
		if ( 'sent' === $test ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'The test e-mail was sent to your address.', 'donate-cz' ) . '</p></div>';
		} elseif ( 'failed' === $test ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The test e-mail could not be sent. Check the log and your e-mail settings (an SMTP plugin is recommended).', 'donate-cz' ) . '</p></div>';
		}

		echo '<form method="post" action="options.php">';
		settings_fields( self::GROUP );
		$tabs = array( 'sender' => array( 'label' => __( 'Sender and look', 'donate-cz' ) ) );
		foreach ( EmailSettings::definitions() as $id => $definition ) {
			$tabs[ 'email-' . $id ] = array( 'label' => $definition['label'] );
		}
		Tabs::open( __( 'E-mails', 'donate-cz' ), $tabs );
		Tabs::panel( 'sender', __( 'Sender and look', 'donate-cz' ) );
		echo '<h3>' . esc_html__( 'Sender', 'donate-cz' ) . '</h3><table class="form-table" role="presentation"><tbody>';
		$this->text_row( $name . '[from_name]', 'dcz-from-name', __( 'Sender name', 'donate-cz' ), $settings['from_name'], __( 'Defaults to the site name.', 'donate-cz' ) );
		$this->text_row( $name . '[from_email]', 'dcz-from-email', __( 'Sender e-mail', 'donate-cz' ), $settings['from_email'], __( 'Use an address of your domain so that messages are not marked as spam. Empty: the WordPress default.', 'donate-cz' ), 'email' );
		$this->text_row( $name . '[reply_to]', 'dcz-reply-to', __( 'Reply-To', 'donate-cz' ), $settings['reply_to'], '', 'email' );
		$this->text_row( $name . '[admin_recipients]', 'dcz-admin-recipients', __( 'Administrator notifications to', 'donate-cz' ), $settings['admin_recipients'], __( 'Comma separated. Empty: the contact e-mail from the general settings.', 'donate-cz' ) );
		echo '</tbody></table>';

		$look = $settings['look'];
		echo '<h3>' . esc_html__( 'Look', 'donate-cz' ) . '</h3><table class="form-table" role="presentation"><tbody>';
		$this->text_row( $name . '[look][logo_url]', 'dcz-logo-url', __( 'Logo URL', 'donate-cz' ), $look['logo_url'], __( 'An HTTPS address of a PNG or JPG image, e.g. from the media library, ideally twice as wide as the logo width below (e.g. 320 px for 160 px). SVG is not shown by most mail clients. Many mail clients also hide images until the reader allows them, so the e-mail must make sense without the logo.', 'donate-cz' ), 'url' );
		echo '<tr><th scope="row"><label for="dcz-logo-width">' . esc_html__( 'Logo width (px)', 'donate-cz' ) . '</label></th><td><input type="number" class="small-text" id="dcz-logo-width" name="' . esc_attr( $name . '[look][logo_width]' ) . '" value="' . esc_attr( (string) $look['logo_width'] ) . '" min="40" max="300"></td></tr>';
		echo '<tr><th scope="row"><label for="dcz-accent">' . esc_html__( 'Accent colour (links, top line)', 'donate-cz' ) . '</label></th><td><input type="color" id="dcz-accent" name="' . esc_attr( $name . '[look][accent]' ) . '" value="' . esc_attr( $look['accent'] ) . '"></td></tr>';
		echo '<tr><th scope="row"><label for="dcz-mail-bg">' . esc_html__( 'Background colour', 'donate-cz' ) . '</label></th><td><input type="color" id="dcz-mail-bg" name="' . esc_attr( $name . '[look][background]' ) . '" value="' . esc_attr( $look['background'] ) . '"></td></tr>';
		$this->text_row( $name . '[look][footer_text]', 'dcz-footer-text', __( 'Footer text', 'donate-cz' ), $look['footer_text'], __( 'Shown under the organization details, e.g. a web address or a bank account. Plain text.', 'donate-cz' ) );
		echo '</tbody></table>';
		Tabs::end_panel();

		foreach ( EmailSettings::definitions() as $id => $definition ) {
			$stored = $settings['templates'][ $id ];
			$base   = $name . '[templates][' . $id . ']';
			Tabs::panel( 'email-' . $id, $definition['label'] );
			echo '<table class="form-table" role="presentation"><tbody>';
			if ( in_array( $id, EmailSettings::ALWAYS_SENT, true ) ) {
				echo '<tr><th scope="row">' . esc_html__( 'Enabled', 'donate-cz' ) . '</th><td>' . esc_html__( 'Always sent: the donor asked for it.', 'donate-cz' ) . '</td></tr>';
			} else {
				echo '<tr><th scope="row">' . esc_html__( 'Enabled', 'donate-cz' ) . '</th><td><input type="hidden" name="' . esc_attr( $base . '[enabled]' ) . '" value="0"><label><input type="checkbox" name="' . esc_attr( $base . '[enabled]' ) . '" value="1"' . checked( $stored['enabled'], true, false ) . '> ' . esc_html__( 'Send this e-mail', 'donate-cz' ) . '</label></td></tr>';
			}
			$this->text_row( $base . '[subject]', 'dcz-' . $id . '-subject', __( 'Subject', 'donate-cz' ), $stored['subject'], __( 'Empty: the default text.', 'donate-cz' ), 'text', $definition['subject'] );
			echo '<tr><th scope="row"><label for="dcz-' . esc_attr( $id ) . '-body">' . esc_html__( 'Text', 'donate-cz' ) . '</label></th><td>';
			echo '<textarea class="large-text" rows="10" id="dcz-' . esc_attr( $id ) . '-body" name="' . esc_attr( $base . '[body]' ) . '" placeholder="' . esc_attr( $definition['body'] ) . '">' . esc_textarea( $stored['body'] ) . '</textarea>';
			echo '<p class="description">' . esc_html__( 'Empty: the default text. Available tags:', 'donate-cz' ) . ' <code>' . esc_html( '{' . implode( '} {', $definition['tags'] ) . '}' ) . '</code></p></td></tr>';
			echo '</tbody></table>';
			Tabs::end_panel();
		}
		Tabs::close();
		Tabs::save_bar();
		echo '</form>';

		echo '<h2>' . esc_html__( 'Test e-mail', 'donate-cz' ) . '</h2><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::TEST_ACTION ) . '">';
		wp_nonce_field( self::TEST_ACTION );
		echo '<p><label for="dcz-test-template">' . esc_html__( 'Template', 'donate-cz' ) . '</label> <select id="dcz-test-template" name="template">';
		foreach ( EmailSettings::definitions() as $id => $definition ) {
			echo '<option value="' . esc_attr( $id ) . '">' . esc_html( $definition['label'] ) . '</option>';
		}
		echo '</select> ';
		submit_button( __( 'Send to my e-mail', 'donate-cz' ), 'secondary', 'submit', false );
		echo '</p><p class="description">' . esc_html__( 'Uses sample data. Save your changes first.', 'donate-cz' ) . '</p></form>';

		echo '<h2>' . esc_html__( 'Preview', 'donate-cz' ) . '</h2><form method="get" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" target="_blank">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::PREVIEW ) . '">';
		wp_nonce_field( self::PREVIEW, '_wpnonce', false );
		echo '<p><label for="dcz-preview-template">' . esc_html__( 'Template', 'donate-cz' ) . '</label> <select id="dcz-preview-template" name="template">';
		foreach ( EmailSettings::definitions() as $id => $definition ) {
			echo '<option value="' . esc_attr( $id ) . '">' . esc_html( $definition['label'] ) . '</option>';
		}
		echo '</select> ';
		submit_button( __( 'Show in a new tab', 'donate-cz' ), 'secondary', '', false );
		echo '</p><p class="description">' . esc_html__( 'Shows the saved template with sample data, nothing is sent.', 'donate-cz' ) . '</p></form></div>';
	}

	/**
	 * Text input row.
	 *
	 * @param string $name        Field name.
	 * @param string $id          Element ID.
	 * @param string $label       Label.
	 * @param string $value       Value.
	 * @param string $description Help text.
	 * @param string $type        Input type.
	 * @param string $placeholder Placeholder.
	 */
	private function text_row( string $name, string $id, string $label, string $value, string $description = '', string $type = 'text', string $placeholder = '' ): void {
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		echo '<input type="' . esc_attr( $type ) . '" class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" placeholder="' . esc_attr( $placeholder ) . '">';
		if ( '' !== $description ) {
			echo '<p class="description">' . esc_html( $description ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * Shows a template with sample data in the browser. The page may not
	 * run scripts or load anything but images (Content-Security-Policy).
	 */
	public function handle_preview(): void {
		check_admin_referer( self::PREVIEW );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified above.
		$template = isset( $_GET['template'] ) ? sanitize_key( wp_unslash( $_GET['template'] ) ) : '';
		$html     = ( $this->notifications )()->preview( $template );
		if ( '' === $html ) {
			wp_die( esc_html__( 'This template cannot be shown.', 'donate-cz' ), '', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		header( self::preview_csp() );
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built by EmailLayout from escaped parts.
		exit;
	}

	/**
	 * Content-Security-Policy header of the e-mail preview.
	 */
	public static function preview_csp(): string {
		return "Content-Security-Policy: default-src 'none'; img-src https: data:; style-src 'unsafe-inline'; base-uri 'none'; form-action 'none'; frame-ancestors 'self'";
	}

	/**
	 * Sends a test e-mail to the current user.
	 */
	public function handle_test(): void {
		check_admin_referer( self::TEST_ACTION );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$template = isset( $_POST['template'] ) ? sanitize_key( wp_unslash( $_POST['template'] ) ) : '';
		$sent     = isset( EmailSettings::definitions()[ $template ] )
			&& ( $this->notifications )()->send_test( $template, (string) wp_get_current_user()->user_email );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::SLUG . '&dcz_test=' . ( $sent ? 'sent' : 'failed' ) ) );
		exit;
	}
}
