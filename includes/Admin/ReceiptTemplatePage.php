<?php
/**
 * Editor of the receipt PDF template.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Admin;

use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Core\Settings;
use DonateCZ\Receipts\PdfRenderer;
use DonateCZ\Receipts\ReceiptTemplate;

defined( 'ABSPATH' ) || exit;

/**
 * Texts, logo, stamp or signature and the page footer of the receipt PDF,
 * with placeholders, a PDF preview with sample data and a reset to the
 * defaults (M12, point 9). Settings → Receipts → PDF template.
 *
 * Every action needs dcz_manage_settings and its nonce (spec 23.4). The
 * preview uses the submitted values without saving them, always carries
 * the TEST watermark and is sent as an inline PDF that nothing caches.
 */
final class ReceiptTemplatePage {

	public const SLUG    = 'donate-cz-receipt-template';
	public const SAVE    = 'dcz_receipt_template_save';
	public const PREVIEW = 'dcz_receipt_template_preview';
	public const RESET   = 'dcz_receipt_template_reset';
	public const NONCE   = 'dcz_receipt_template';
	public const FIELD   = 'dcz_template';

	/**
	 * Constructor.
	 *
	 * @param Settings                $settings Settings.
	 * @param \Closure(): PdfRenderer $renderer PDF renderer (built only for the preview).
	 * @param \Closure(int): string   $image    Bytes of a media library image.
	 * @param AuditLog                $audit    Audit log.
	 * @param \Closure(): int         $clock    Unix time.
	 */
	public function __construct(
		private Settings $settings,
		private \Closure $renderer,
		private \Closure $image,
		private AuditLog $audit,
		private \Closure $clock,
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'admin_post_' . self::SAVE, array( $this, 'handle_save' ) );
		add_action( 'admin_post_' . self::PREVIEW, array( $this, 'handle_preview' ) );
		add_action( 'admin_post_' . self::RESET, array( $this, 'handle_reset' ) );
	}

	/**
	 * Page title.
	 */
	public static function title(): string {
		return __( 'PDF template of the receipt', 'donate-cz' );
	}

	/**
	 * Address of the page.
	 *
	 * @param string $flag Optional notice flag (saved, reset).
	 */
	public static function url( string $flag = '' ): string {
		return admin_url( 'admin.php?page=' . self::SLUG . ( '' === $flag ? '' : '&dcz_template=' . rawurlencode( $flag ) ) );
	}

	/**
	 * Switch between the receipt settings and the PDF template.
	 *
	 * @param string $current Current page slug.
	 */
	public static function render_views( string $current ): void {
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			return;
		}
		$views = array(
			SettingsPage::RECEIPTS_SLUG => __( 'Receipt settings', 'donate-cz' ),
			self::SLUG                  => self::title(),
		);
		echo '<nav class="dcz-ui dcz-views" aria-label="' . esc_attr__( 'Receipts', 'donate-cz' ) . '"><ul class="dcz-subtabs__list">';
		foreach ( $views as $slug => $label ) {
			$is = $slug === $current;
			echo '<li><a class="dcz-subtab' . ( $is ? ' is-current' : '' ) . '" href="' . esc_url( admin_url( 'admin.php?page=' . $slug ) ) . '"' . ( $is ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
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
		$s = $this->settings->all();
		echo '<div class="wrap dcz-receipt-template"><h1>' . esc_html( self::title() ) . '</h1>';
		self::render_views( self::SLUG );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display flag only.
		$flag = isset( $_GET['dcz_template'] ) ? sanitize_key( wp_unslash( $_GET['dcz_template'] ) ) : '';
		if ( 'saved' === $flag ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'The template has been saved. New receipts use it.', 'donate-cz' ) . '</p></div>';
		} elseif ( 'reset' === $flag ) {
			echo '<div class="notice notice-success"><p>' . esc_html__( 'The default template has been restored.', 'donate-cz' ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'The template is used for every new receipt, annual and one-time. Receipts that were already issued keep their texts; a corrected receipt uses the current template.', 'donate-cz' ) . '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::NONCE );
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row" colspan="2"><h2>' . esc_html__( 'Header', 'donate-cz' ) . '</h2></th></tr>';
		$this->image_row( 'receipt_logo_image', __( 'Logo', 'donate-cz' ), (int) $s['receipt_logo_image'], __( 'Shown at the top left. A JPEG image (PNG needs the GD extension), at most 1 MB.', 'donate-cz' ) );
		$this->text_row( 'receipt_title', __( 'Title', 'donate-cz' ), (string) $s['receipt_title'], false, __( 'Empty: "Donation receipt" (annual: "Annual donation receipt for <year>").', 'donate-cz' ) );
		$this->organization_row( $s );

		echo '<tr><th scope="row" colspan="2"><h2>' . esc_html__( 'Texts', 'donate-cz' ) . '</h2></th></tr>';
		$this->text_row( 'receipt_intro', __( 'Text above the details', 'donate-cz' ), (string) $s['receipt_intro'], true, __( 'E.g. a thank-you: Dear {donor_name}, thank you for your donations in {year}.', 'donate-cz' ) );
		$this->text_row( 'receipt_footer', __( 'Text below the details', 'donate-cz' ), (string) $s['receipt_footer'], true, __( 'E.g. a note on the tax deduction under § 15 (1) of the Income Tax Act.', 'donate-cz' ) );
		$this->placeholders_row();

		echo '<tr><th scope="row" colspan="2"><h2>' . esc_html__( 'Signature and footer', 'donate-cz' ) . '</h2></th></tr>';
		$this->text_row( 'receipt_place', __( 'Place of issue', 'donate-cz' ), (string) $s['receipt_place'], false );
		$this->text_row( 'receipt_signatory', __( 'Signed by', 'donate-cz' ), (string) $s['receipt_signatory'], true, __( 'E.g. a name and a function on two lines.', 'donate-cz' ) );
		$this->image_row( 'receipt_signature_image', __( 'Stamp or signature', 'donate-cz' ), (int) $s['receipt_signature_image'], __( 'A scan of the stamp or the signature. A JPEG image (PNG needs the GD extension), at most 1 MB.', 'donate-cz' ) );
		$this->text_row( 'receipt_page_footer', __( 'Page footer', 'donate-cz' ), (string) $s['receipt_page_footer'], true, __( 'Small text at the bottom of every page, e.g. a web address, a bank account or the registration of the organization.', 'donate-cz' ) );
		echo '</tbody></table>';

		echo '<p class="submit dcz-actions">';
		echo '<button type="submit" class="button button-primary" name="action" value="' . esc_attr( self::SAVE ) . '">' . esc_html__( 'Save template', 'donate-cz' ) . '</button> ';
		echo '<button type="submit" class="button" name="action" value="' . esc_attr( self::PREVIEW ) . '" formtarget="_blank">' . esc_html__( 'PDF preview', 'donate-cz' ) . '</button> ';
		echo '<button type="submit" class="button-link button-link-delete" form="dcz-template-reset" data-dcz-confirm="' . esc_attr__( 'Restore the default template? Your texts, logo and signature in the template will be removed.', 'donate-cz' ) . '">' . esc_html__( 'Restore defaults', 'donate-cz' ) . '</button>';
		echo '</p><p class="description">' . esc_html__( 'The preview uses the values in this form with sample data, also before you save them. It is marked TEST – NOT VALID.', 'donate-cz' ) . '</p>';
		echo '</form>';

		echo '<form id="dcz-template-reset" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::RESET ) . '">';
		wp_nonce_field( self::NONCE );
		echo '</form></div>';
	}

	/**
	 * A text or textarea row.
	 *
	 * @param string $key       Setting.
	 * @param string $label     Label.
	 * @param string $value     Value.
	 * @param bool   $multiline Textarea.
	 * @param string $help      Help.
	 */
	private function text_row( string $key, string $label, string $value, bool $multiline, string $help = '' ): void {
		$id   = 'dcz-template-' . $key;
		$name = self::FIELD . '[' . $key . ']';
		$desc = '' === $help ? '' : ' aria-describedby="' . esc_attr( $id ) . '-help"';
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td>';
		if ( $multiline ) {
			echo '<textarea class="large-text" rows="4" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" data-dcz-placeholder-field' . $desc . '>' . esc_textarea( $value ) . '</textarea>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $desc escaped above.
		} else {
			echo '<input type="text" class="regular-text" id="' . esc_attr( $id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '" data-dcz-placeholder-field' . $desc . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $desc escaped above.
		}
		if ( '' !== $help ) {
			echo '<p class="description" id="' . esc_attr( $id ) . '-help">' . esc_html( $help ) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * An image row: attachment ID with a media library picker.
	 *
	 * @param string $key   Setting.
	 * @param string $label Label.
	 * @param int    $value Attachment ID.
	 * @param string $help  Help.
	 */
	private function image_row( string $key, string $label, int $value, string $help ): void {
		$id    = 'dcz-template-' . $key;
		$thumb = $value > 0 ? (string) wp_get_attachment_image( $value, 'thumbnail', false, array( 'class' => 'dcz-media__preview' ) ) : '';
		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label></th><td><div class="dcz-media" data-dcz-media>';
		echo '<span class="dcz-media__thumb" data-dcz-media-thumb>' . wp_kses_post( $thumb ) . '</span> ';
		echo '<input type="number" class="small-text" min="0" step="1" id="' . esc_attr( $id ) . '" name="' . esc_attr( self::FIELD . '[' . $key . ']' ) . '" value="' . esc_attr( (string) $value ) . '" data-dcz-media-id aria-describedby="' . esc_attr( $id ) . '-help"> ';
		echo '<button type="button" class="button" data-dcz-media-choose data-dcz-media-title="' . esc_attr( $label ) . '" hidden>' . esc_html__( 'Choose image', 'donate-cz' ) . '</button> ';
		echo '<button type="button" class="button-link" data-dcz-media-remove hidden>' . esc_html__( 'Remove', 'donate-cz' ) . '</button>';
		echo '<p class="description" id="' . esc_attr( $id ) . '-help">' . esc_html( $help ) . ' ' . esc_html__( 'Attachment ID from the media library, 0 = none. The image is embedded in the PDF, never loaded from a URL.', 'donate-cz' ) . '</p>';
		echo '</div></td></tr>';
	}

	/**
	 * The organization details used in the header (edited in the general settings).
	 *
	 * @param array<string, mixed> $s Settings.
	 */
	private function organization_row( array $s ): void {
		$lines = array_filter( array( (string) $s['organization_name'], (string) $s['organization_address'], '' === (string) $s['organization_ico'] ? '' : 'IČO ' . (string) $s['organization_ico'] ) );
		echo '<tr><th scope="row">' . esc_html__( 'Organization details', 'donate-cz' ) . '</th><td>';
		echo array() === $lines ? '<p><em>' . esc_html__( 'Not filled in yet.', 'donate-cz' ) . '</em></p>' : '<p>' . nl2br( esc_html( implode( "\n", $lines ) ), false ) . '</p>';
		echo '<p class="description"><a href="' . esc_url( admin_url( 'admin.php?page=' . Admin::SETTINGS_SLUG ) ) . '">' . esc_html__( 'Edit the organization details in the general settings', 'donate-cz' ) . '</a></p></td></tr>';
	}

	/**
	 * Placeholders with insert buttons (into the last focused text field).
	 */
	private function placeholders_row(): void {
		echo '<tr><th scope="row">' . esc_html__( 'Placeholders', 'donate-cz' ) . '</th><td>';
		echo '<p class="description">' . esc_html__( 'Use them in the title, the texts, the signature and the page footer. Click one to insert it at the cursor of the last edited field.', 'donate-cz' ) . '</p>';
		echo '<table class="widefat striped dcz-placeholders"><tbody>';
		foreach ( ReceiptTemplate::placeholders() as $tag => $description ) {
			echo '<tr><td><button type="button" class="button button-small" data-dcz-insert="' . esc_attr( '{' . $tag . '}' ) . '" data-dcz-target="@last"><code>' . esc_html( '{' . $tag . '}' ) . '</code></button></td><td>' . esc_html( $description ) . '</td></tr>';
		}
		echo '</tbody></table></td></tr>';
	}

	/**
	 * Submitted template values (only the template keys).
	 *
	 * @return array<string, mixed>
	 */
	private static function submitted(): array {
		// Sanitized by Settings::sanitize(); the nonce is checked by the caller.
		$raw = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? wp_unslash( $_POST[ self::FIELD ] ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		return array_intersect_key( (array) $raw, array_flip( ReceiptTemplate::KEYS ) );
	}

	/**
	 * Saves the template.
	 */
	public function handle_save(): void {
		check_admin_referer( self::NONCE );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$this->settings->update( self::submitted() );
		$this->audit->record( 'receipt_template.updated', 'settings' );
		wp_safe_redirect( self::url( 'saved' ) );
		exit;
	}

	/**
	 * Restores the default template.
	 */
	public function handle_reset(): void {
		check_admin_referer( self::NONCE );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$this->settings->update( self::defaults() );
		$this->audit->record( 'receipt_template.reset', 'settings' );
		wp_safe_redirect( self::url( 'reset' ) );
		exit;
	}

	/**
	 * Default values of the template keys.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array_intersect_key( Settings::defaults(), array_flip( ReceiptTemplate::KEYS ) );
	}

	/**
	 * PDF of a sample receipt with the submitted (unsaved) values.
	 */
	public function handle_preview(): void {
		check_admin_referer( self::NONCE );
		if ( ! current_user_can( Capabilities::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}
		$bytes = $this->preview_pdf( self::submitted() );
		if ( '' === $bytes ) {
			wp_die( esc_html__( 'The PDF preview could not be created. Check the log and that the PDF library is installed.', 'donate-cz' ) );
		}
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="receipt-preview.pdf"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- PDF bytes.
		exit;
	}

	/**
	 * PDF bytes of the sample receipt ('' when it cannot be drawn).
	 *
	 * @param array<string, mixed> $values Submitted template values (not saved).
	 */
	public function preview_pdf( array $values ): string {
		$settings = $this->settings->sanitize( $values );
		$snapshot = ReceiptTemplate::sample( $settings, (int) gmdate( 'Y', ( $this->clock )() ) - 1 );
		$logo     = (int) $snapshot['logo_image'];
		$image    = (int) $snapshot['signature_image'];
		try {
			return ( $this->renderer )()->render( $snapshot, $image > 0 ? ( $this->image )( $image ) : '', $logo > 0 ? ( $this->image )( $logo ) : '' );
		} catch ( \Throwable $e ) {
			return '';
		}
	}
}
