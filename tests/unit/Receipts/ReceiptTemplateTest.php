<?php
/**
 * Receipt PDF template (M12, point 9): placeholders, logo, page footer,
 * the editor page, the preview and the reset.
 *
 * Threat model rows (spec 23.1): XSS / HTML injection into the PDF
 * (placeholder values and template texts are escaped), CSRF and privilege
 * escalation (save, preview and reset need the nonce and
 * dcz_manage_settings), forged receipts (the preview always carries the
 * TEST watermark), SSRF / local file disclosure (images are embedded from
 * the media library only, Dompdf loads nothing remote).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Receipts;

use DonateCZ\Admin\ReceiptTemplatePage;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Core\Settings;
use DonateCZ\Receipts\PdfRenderer;
use DonateCZ\Receipts\ReceiptTemplate;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;
use DonateCZ\Tests\Temp_Dir;

final class ReceiptTemplateTest extends WpTestCase {

	private DonationFlow $f;
	private MemoryTableWriter $audit_rows;
	private string $dir;

	protected function setUp(): void {
		parent::setUp();
		$this->f          = new DonationFlow();
		$this->audit_rows = new MemoryTableWriter();
		$this->dir        = Temp_Dir::create();
		$this->f->settings->update(
			array(
				'organization_name' => 'Spolek Žlutý kůň, z. s.',
				'organization_ico'  => '25596641',
			)
		);
	}

	protected function tearDown(): void {
		Temp_Dir::remove( $this->dir );
		parent::tearDown();
	}

	private function page(): ReceiptTemplatePage {
		return new ReceiptTemplatePage(
			$this->f->settings,
			fn(): PdfRenderer => new PdfRenderer( $this->dir . '/cache' ),
			static fn( int $id ): string => 5 === $id ? "\xFF\xD8\xFF\xE0" . str_repeat( 'a', 20 ) : '',
			new AuditLog( $this->audit_rows, static fn(): int => 1, static fn(): string => 'ip' ),
			static fn(): int => 1_800_000_000
		);
	}

	public function test_placeholders_are_filled_from_the_snapshot(): void {
		$s = ReceiptTemplate::sample( $this->f->settings->all(), 2026 );
		$this->assertSame(
			'Dear Jana Nováková, thanks for 3 000,00 Kč in 2026 (P-2026-0001, Spolek Žlutý kůň, z. s., 25596641). {unknown}',
			ReceiptTemplate::fill( 'Dear {donor_name}, thanks for {amount} in {year} ({receipt_number}, {organization_name}, {organization_ico}). {unknown}', $s )
		);
		$this->assertSame( "15. 3. 2026 – 500,00 Kč\n15. 6. 2026 – 1 000,00 Kč\n24. 12. 2026 – 1 500,00 Kč", ReceiptTemplate::fill( '{donation_list}', $s ) );
		$this->assertSame( "Květná 12\n602 00 Brno", ReceiptTemplate::fill( '{donor_address}', $s ) );
		$this->assertSame( '10. 1. 2027', ReceiptTemplate::fill( '{issue_date}', $s ) );
		$this->assertSame( 'no braces', ReceiptTemplate::fill( 'no braces', $s ) );
		foreach ( array_keys( ReceiptTemplate::placeholders() ) as $tag ) {
			$this->assertArrayHasKey( $tag, ReceiptTemplate::values( $s ), $tag );
		}
		unset( $s['year'] );
		$this->assertSame( '2027', ReceiptTemplate::fill( '{year}', $s ), 'Older snapshots: the year of issue.' );
	}

	public function test_template_texts_and_placeholder_values_are_escaped_in_the_pdf(): void {
		$s                  = ReceiptTemplate::sample( $this->f->settings->all(), 2026 );
		$s['donor']['name'] = '<script>alert(1)</script>';
		$s['intro']         = "Dear {donor_name},\n<b>thanks</b>";
		$s['title']         = 'Receipt {year} <i>x</i>';
		$s['page_footer']   = 'www.example.org | {organization_name}';
		$s['signatory']     = '{organization_name}';
		$html               = PdfRenderer::html( $s, '', PdfRenderer::image_uri( "\xFF\xD8\xFF\xE0aaaa" ) );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( '<b>thanks', $html );
		$this->assertStringContainsString( 'Dear &lt;script&gt;alert(1)&lt;/script&gt;,<br>', $html );
		$this->assertStringContainsString( '<h1>Receipt 2026 &lt;i&gt;x&lt;/i&gt;</h1>', $html );
		$this->assertStringContainsString( '<div class="page-footer">www.example.org | Spolek Žlutý kůň, z. s.</div>', $html );
		$this->assertStringContainsString( '<div class="logo"><img src="data:image/jpeg;base64,', $html );
		$this->assertStringContainsString( 'TEST – NOT VALID', $html, 'The sample is always a test.' );
		$this->assertStringNotContainsString( 'class="logo"', PdfRenderer::html( $s ), 'No logo without an image.' );
	}

	public function test_page_saves_resets_and_previews_with_nonce_and_capability(): void {
		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		$page                   = $this->page();
		$_POST                  = array(
			ReceiptTemplatePage::FIELD => array(
				'receipt_intro'      => "Dear {donor_name}\n<script>x</script>",
				'receipt_logo_image' => '5',
				'organization_name'  => 'Hijacked',
			),
		);
		try {
			$page->handle_save();
			$this->fail( 'Saved without a nonce.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( '', $this->f->settings->get( 'receipt_intro' ), 'Nothing saved without the nonce.' );
		}
		$_REQUEST['_wpnonce']   = \DczWpState::$valid_nonce . ':' . ReceiptTemplatePage::NONCE;
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		try {
			$page->handle_save();
			$this->fail( 'Saved without the capability.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		try {
			$page->handle_save();
		} catch ( \DczRedirectException $e ) {
			$this->assertStringContainsString( 'dcz_template=saved', $e->getMessage() );
		}
		$this->assertSame( "Dear {donor_name}\nx", $this->f->settings->get( 'receipt_intro' ), 'Plain text only.' );
		$this->assertSame( 5, $this->f->settings->get( 'receipt_logo_image' ) );
		$this->assertSame( 'Spolek Žlutý kůň, z. s.', $this->f->settings->get( 'organization_name' ), 'Only template keys are saved here.' );

		$pdf = $page->preview_pdf( array( 'receipt_intro' => 'Unsaved {year}' ) );
		$this->assertStringStartsWith( '%PDF-', $pdf );
		$this->assertSame( "Dear {donor_name}\nx", $this->f->settings->get( 'receipt_intro' ), 'The preview saves nothing.' );

		$this->f->settings->update( array( 'receipt_page_footer' => 'web' ) );
		try {
			$page->handle_reset();
		} catch ( \DczRedirectException $e ) {
			$this->assertStringContainsString( 'dcz_template=reset', $e->getMessage() );
		}
		foreach ( ReceiptTemplate::KEYS as $key ) {
			$this->assertSame( Settings::defaults()[ $key ], $this->f->settings->get( $key ), $key );
		}
		$this->assertSame( 'Spolek Žlutý kůň, z. s.', $this->f->settings->get( 'organization_name' ), 'Reset keeps the organization details.' );
		$actions = array_column( $this->audit_rows->rows['audit_log'] ?? array(), 'action' );
		$this->assertContains( 'receipt_template.updated', $actions );
		$this->assertContains( 'receipt_template.reset', $actions );
		$_POST    = array();
		$_REQUEST = array();
	}

	public function test_page_shows_the_fields_placeholders_and_actions(): void {
		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		$this->f->settings->update( array( 'receipt_footer' => '"><script>alert(1)</script>' ) );
		ob_start();
		$this->page()->render();
		$html = (string) ob_get_clean();
		foreach ( ReceiptTemplate::KEYS as $key ) {
			$this->assertStringContainsString( 'name="dcz_template[' . $key . ']"', $html, $key );
		}
		$this->assertStringContainsString( 'data-dcz-insert="{donation_list}" data-dcz-target="@last"', $html );
		$this->assertStringContainsString( 'value="' . ReceiptTemplatePage::PREVIEW . '" formtarget="_blank"', $html );
		$this->assertStringContainsString( 'form="dcz-template-reset" data-dcz-confirm=', $html );
		$this->assertStringNotContainsString( '<script>alert(1)', $html );
		$this->assertStringContainsString( 'Spolek Žlutý kůň, z. s.', $html, 'Organization details are shown.' );
	}

	public function test_template_fields_left_the_receipt_settings_and_the_page_is_hidden(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/includes/Admin/SettingsPage.php' );
		foreach ( array( 'receipt_intro', 'receipt_footer', 'receipt_signatory', 'receipt_signature_image', 'receipt_title' ) as $key ) {
			$this->assertStringNotContainsString( "'" . $key . "'", $source, $key );
		}
		$this->assertContains( ReceiptTemplatePage::SLUG, \DonateCZ\Admin\Admin::HIDDEN_PAGES );
		$this->assertSame( \DonateCZ\Admin\SettingsPage::RECEIPTS_SLUG, \DonateCZ\Admin\AdminShell::PARENT_PAGES[ ReceiptTemplatePage::SLUG ] );
	}
}
