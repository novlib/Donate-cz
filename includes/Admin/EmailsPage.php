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
		$groups = self::groups();
		$tabs   = array(
			'sender' => array( 'label' => __( 'Sender and look', 'donate-cz' ) ),
			'donor'  => array( 'label' => __( 'E-mails to donors', 'donate-cz' ) ),
			'admin'  => array( 'label' => __( 'E-mails to administrators', 'donate-cz' ) ),
		);
		Tabs::open( __( 'E-mails', 'donate-cz' ), $tabs );
		Tabs::panel( 'sender', __( 'Sender and look', 'donate-cz' ) );
		echo '<p>' . esc_html__( 'Shared by all e-mails of the plugin.', 'donate-cz' ) . '</p>';
		echo '<h3>' . esc_html__( 'Sender', 'donate-cz' ) . '</h3><table class="form-table" role="presentation"><tbody>';
		$this->text_row( $name . '[from_name]', 'dcz-from-name', __( 'Sender name', 'donate-cz' ), $settings['from_name'], __( 'Defaults to the site name.', 'donate-cz' ) );
		$this->text_row( $name . '[from_email]', 'dcz-from-email', __( 'Sender e-mail', 'donate-cz' ), $settings['from_email'], __( 'Use an address of your domain so that messages are not marked as spam. Empty: the WordPress default.', 'donate-cz' ), 'email' );
		$this->text_row( $name . '[reply_to]', 'dcz-reply-to', __( 'Reply-To', 'donate-cz' ), $settings['reply_to'], '', 'email' );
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

		Tabs::panel( 'donor', __( 'E-mails to donors', 'donate-cz' ) );
		$this->render_audience( 'donor', $groups['donor'], $settings );
		Tabs::end_panel();

		Tabs::panel( 'admin', __( 'E-mails to administrators', 'donate-cz' ) );
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->text_row( $name . '[admin_recipients]', 'dcz-admin-recipients', __( 'Administrator notifications to', 'donate-cz' ), $settings['admin_recipients'], __( 'Comma separated. Empty: the contact e-mail from the general settings.', 'donate-cz' ) );
		echo '</tbody></table>';
		$this->render_audience( 'admin', $groups['admin'], $settings );
		Tabs::end_panel();
		Tabs::close();
		Tabs::save_bar();
		echo '</form>';

		// Targets of the per-e-mail buttons (form="..."): they cannot be
		// nested in the settings form.
		echo '<form id="dcz-email-test" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::TEST_ACTION ) . '">';
		wp_nonce_field( self::TEST_ACTION );
		echo '</form>';
		echo '<form id="dcz-email-preview" method="get" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" target="_blank">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::PREVIEW ) . '">';
		wp_nonce_field( self::PREVIEW, '_wpnonce', false );
		echo '</form></div>';
	}

	/**
	 * E-mails of one recipient: a drop-down grouped by topic and the editor
	 * of the chosen e-mail. Without JavaScript every editor stays visible.
	 *
	 * @param string                      $audience donor or admin.
	 * @param array<string, list<string>> $groups   Group label => template IDs.
	 * @param array<string, mixed>        $settings Stored e-mail settings.
	 */
	private function render_audience( string $audience, array $groups, array $settings ): void {
		$definitions = EmailSettings::definitions();
		$select      = 'dcz-email-pick-' . $audience;
		echo '<div class="dcz-email-picker" data-dcz-email-picker>';
		echo '<p><label for="' . esc_attr( $select ) . '"><strong>' . esc_html__( 'E-mail to edit', 'donate-cz' ) . '</strong></label><br>';
		echo '<select id="' . esc_attr( $select ) . '" data-dcz-email-select>';
		foreach ( $groups as $group => $ids ) {
			echo '<optgroup label="' . esc_attr( $group ) . '">';
			foreach ( $ids as $id ) {
				echo '<option value="' . esc_attr( $id ) . '">' . esc_html( self::short_label( $definitions[ $id ]['label'] ) ) . '</option>';
			}
			echo '</optgroup>';
		}
		echo '</select></p>';
		foreach ( $groups as $ids ) {
			foreach ( $ids as $id ) {
				$this->render_template( $id, $definitions[ $id ], $settings['templates'][ $id ] );
			}
		}
		echo '</div>';
	}

	/**
	 * Editor of one e-mail with its state, tags, preview and test.
	 *
	 * @param string                                                                                     $id         Template ID.
	 * @param array{recipient: string, label: string, subject: string, body: string, tags: list<string>} $definition Definition.
	 * @param array{enabled: bool, subject: string, body: string}                                        $stored     Stored values.
	 */
	private function render_template( string $id, array $definition, array $stored ): void {
		$base   = EmailSettings::OPTION . '[templates][' . $id . ']';
		$always = in_array( $id, EmailSettings::ALWAYS_SENT, true );
		$custom = '' !== trim( $stored['subject'] ) || '' !== trim( $stored['body'] );
		$body   = 'dcz-' . $id . '-body';
		echo '<section class="dcz-email" data-dcz-email="' . esc_attr( $id ) . '" aria-labelledby="dcz-' . esc_attr( $id ) . '-title">';
		echo '<h3 id="dcz-' . esc_attr( $id ) . '-title">' . esc_html( $definition['label'] ) . '</h3>';
		echo '<p class="dcz-email__state">';
		if ( $always ) {
			echo esc_html__( 'Always sent', 'donate-cz' );
		} else {
			echo esc_html( $stored['enabled'] ? __( 'Enabled', 'donate-cz' ) : __( 'Disabled', 'donate-cz' ) );
		}
		echo ' · ' . esc_html( $custom ? __( 'Custom text', 'donate-cz' ) : __( 'Default text', 'donate-cz' ) ) . '</p>';
		echo '<table class="form-table" role="presentation"><tbody>';
		if ( $always ) {
			echo '<tr><th scope="row">' . esc_html__( 'Enabled', 'donate-cz' ) . '</th><td>' . esc_html__( 'Always sent: the donor asked for it.', 'donate-cz' ) . '</td></tr>';
		} else {
			echo '<tr><th scope="row">' . esc_html__( 'Enabled', 'donate-cz' ) . '</th><td><input type="hidden" name="' . esc_attr( $base . '[enabled]' ) . '" value="0"><label><input type="checkbox" name="' . esc_attr( $base . '[enabled]' ) . '" value="1"' . checked( $stored['enabled'], true, false ) . '> ' . esc_html__( 'Send this e-mail', 'donate-cz' ) . '</label></td></tr>';
		}
		$this->text_row( $base . '[subject]', 'dcz-' . $id . '-subject', __( 'Subject', 'donate-cz' ), $stored['subject'], __( 'Empty: the default text.', 'donate-cz' ), 'text', $definition['subject'] );
		echo '<tr><th scope="row"><label for="' . esc_attr( $body ) . '">' . esc_html__( 'Text', 'donate-cz' ) . '</label></th><td>';
		echo '<textarea class="large-text" rows="10" id="' . esc_attr( $body ) . '" name="' . esc_attr( $base . '[body]' ) . '" placeholder="' . esc_attr( $definition['body'] ) . '">' . esc_textarea( $stored['body'] ) . '</textarea>';
		echo '<p class="description">' . esc_html__( 'Empty: the default text. Available tags (click to insert):', 'donate-cz' ) . '</p><p class="dcz-email__tags">';
		foreach ( $definition['tags'] as $tag ) {
			echo '<button type="button" class="button button-small" data-dcz-insert="' . esc_attr( '{' . $tag . '}' ) . '" data-dcz-target="' . esc_attr( $body ) . '"><code>' . esc_html( '{' . $tag . '}' ) . '</code></button> ';
		}
		echo '</p></td></tr></tbody></table>';
		echo '<p class="dcz-email__actions">';
		echo '<button type="submit" class="button" form="dcz-email-preview" name="template" value="' . esc_attr( $id ) . '">' . esc_html__( 'Preview', 'donate-cz' ) . '</button> ';
		echo '<button type="submit" class="button" form="dcz-email-test" name="template" value="' . esc_attr( $id ) . '">' . esc_html__( 'Send a test to my e-mail', 'donate-cz' ) . '</button> ';
		echo '<button type="button" class="button-link" data-dcz-reset="' . esc_attr( $id ) . '" hidden>' . esc_html__( 'Restore the default text', 'donate-cz' ) . '</button>';
		echo '</p><p class="description">' . esc_html__( 'The preview and the test use the saved text with sample data. Save your changes first.', 'donate-cz' ) . '</p>';
		echo '</section>';
	}

	/**
	 * Label without the recipient prefix ("Donor: ", "Administrator: "),
	 * which the tab already says.
	 *
	 * @param string $label Label.
	 */
	public static function short_label( string $label ): string {
		$at = strpos( $label, ': ' );
		return false === $at ? $label : ucfirst( substr( $label, $at + 2 ) );
	}

	/**
	 * Templates by recipient and topic. A template missing here (added
	 * later) lands in "Other", so none is ever hidden.
	 *
	 * @return array{donor: array<string, list<string>>, admin: array<string, list<string>>}
	 */
	public static function groups(): array {
		$out    = array(
			'donor' => array(
				__( 'Donations', 'donate-cz' )         => array( EmailSettings::DONOR_RECEIVED, EmailSettings::DONOR_REFUND ),
				__( 'Bank transfer', 'donate-cz' )     => array( EmailSettings::DONOR_TRANSFER, EmailSettings::DONOR_TRANSFER_REMINDER ),
				__( 'Monthly donations', 'donate-cz' ) => array( EmailSettings::DONOR_SUBSCRIPTION_STARTED, EmailSettings::DONOR_SUBSCRIPTION_RENEWED, EmailSettings::DONOR_SUBSCRIPTION_REMINDER, EmailSettings::DONOR_SUBSCRIPTION_FAILED, EmailSettings::DONOR_SUBSCRIPTION_CANCELLED, EmailSettings::DONOR_STANDING_ORDER, EmailSettings::DONOR_STANDING_ORDER_MISSED, EmailSettings::DONOR_STANDING_ORDER_ENDED ),
				__( 'Receipts', 'donate-cz' )          => array( EmailSettings::DONOR_RECEIPT, EmailSettings::DONOR_RECEIPT_VOIDED ),
				__( 'Donor portal', 'donate-cz' )      => array( EmailSettings::DONOR_PORTAL_LINK ),
			),
			'admin' => array(
				__( 'Donations', 'donate-cz' )         => array( EmailSettings::ADMIN_NEW ),
				__( 'Monthly donations', 'donate-cz' ) => array( EmailSettings::ADMIN_SUBSCRIPTION_NEW, EmailSettings::ADMIN_SUBSCRIPTION_FAILED, EmailSettings::ADMIN_SUBSCRIPTION_CANCELLED, EmailSettings::ADMIN_SUBSCRIPTION_ATTENTION ),
				__( 'Bank transfers', 'donate-cz' )    => array( EmailSettings::ADMIN_BANK_MISMATCH, EmailSettings::ADMIN_BANK_LATE_PAYMENT, EmailSettings::ADMIN_BANK_TOKEN ),
				__( 'Receipts', 'donate-cz' )          => array( EmailSettings::ADMIN_RECEIPT_VOIDED, EmailSettings::ADMIN_ANNUAL_RECEIPTS ),
				__( 'Security', 'donate-cz' )          => array( EmailSettings::ADMIN_SECURITY_ALERT ),
			),
		);
		$listed = array_merge( ...array_values( $out['donor'] ), ...array_values( $out['admin'] ) );
		foreach ( EmailSettings::definitions() as $id => $definition ) {
			if ( ! in_array( $id, $listed, true ) ) {
				$out[ 'admin' === $definition['recipient'] ? 'admin' : 'donor' ][ __( 'Other', 'donate-cz' ) ][] = $id;
			}
		}
		return $out;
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
