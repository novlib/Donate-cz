<?php
/**
 * E-mail look: logo, colours, footer and the preview (M8, spec 14.3).
 *
 * Threat model rows (spec 23.1): XSS / CSS injection through the look
 * settings (logo URL, colours, footer text), CSRF and privilege escalation
 * on the preview, script execution in the previewed e-mail (strict CSP).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Emails;

use DonateCZ\Admin\EmailsPage;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Emails\EmailLayout;
use DonateCZ\Emails\EmailSettings;
use DonateCZ\Emails\Mailer;
use DonateCZ\Emails\Notifications;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;

final class EmailLookTest extends WpTestCase {

	private DonationFlow $f;
	private EmailSettings $emails;

	protected function setUp(): void {
		parent::setUp();
		$this->f      = new DonationFlow();
		$this->emails = new EmailSettings( $this->f->options );
	}

	private function notifications(): Notifications {
		return new Notifications(
			$this->emails,
			new Mailer( $this->emails, $this->f->logger, static fn(): bool => true, 'Example' ),
			$this->f->store,
			$this->f->campaigns,
			$this->f->settings,
			static fn( string $utc ): string => substr( $utc, 0, 10 ),
			static fn( int $id ): string => 'https://example.org/wp-admin/?d=' . $id,
			'Example'
		);
	}

	public function test_look_settings_are_sanitized(): void {
		$this->assertSame(
			array(
				'logo_url'    => '',
				'logo_width'  => 160,
				'accent'      => '#0b5cad',
				'background'  => '#f4f5f7',
				'footer_text' => '',
			),
			EmailSettings::look( null )
		);
		$look = EmailSettings::look(
			array(
				'logo_url'    => 'javascript:alert(1)',
				'logo_width'  => '5000',
				'accent'      => 'red;background:url(x)',
				'background'  => '#ABCDEF',
				'footer_text' => "<b>Web</b>\r\nBcc: x@example.org",
			)
		);
		$this->assertSame( '', $look['logo_url'] );
		$this->assertSame( 300, $look['logo_width'] );
		$this->assertSame( '#0b5cad', $look['accent'] );
		$this->assertSame( '#abcdef', $look['background'] );
		$this->assertSame( 'Web Bcc: x@example.org', $look['footer_text'] );
		$this->assertSame( '', EmailSettings::look( array( 'logo_url' => 'http://example.org/logo.png' ) )['logo_url'], 'HTTPS only.' );
		$this->assertSame( '', EmailSettings::look( array( 'logo_url' => '//example.org/logo.png' ) )['logo_url'], 'No protocol-relative URL.' );
		$this->assertSame( '', EmailSettings::look( array( 'logo_url' => 'data:image/png;base64,AAAA' ) )['logo_url'] );
		$this->assertSame( 'https://example.org/logo.png', EmailSettings::look( array( 'logo_url' => 'https://example.org/logo.png' ) )['logo_url'] );

		$this->emails->save( array( 'look' => array( 'accent' => '#112233' ) ) );
		$this->assertSame( '#112233', $this->emails->all()['look']['accent'] );
	}

	public function test_layout_uses_the_look_and_stays_safe_with_raw_values(): void {
		$html = EmailLayout::render(
			'Subject',
			'<p><a href="https://example.org/">link</a> <a style="color:red" href="https://example.org/2">own</a></p>',
			'Spolek',
			'cs',
			array(
				'logo_url'    => 'https://example.org/logo.png',
				'logo_width'  => 120,
				'accent'      => '#aa0000',
				'background'  => '#eeeeee',
				'footer_text' => 'www.example.org',
			)
		);
		$this->assertStringContainsString( '<img src="https://example.org/logo.png" width="120" alt=""', $html );
		$this->assertStringContainsString( '<a style="color:#aa0000;" href="https://example.org/">', $html );
		$this->assertStringContainsString( '<a style="color:red" href="https://example.org/2">', $html, 'Own link styles stay.' );
		$this->assertStringContainsString( 'background:#eeeeee;', $html );
		$this->assertStringContainsString( 'border-top:4px solid #aa0000;', $html );
		$this->assertStringContainsString( 'Spolek<br>www.example.org</p>', $html );

		// Unsanitized values passed directly are cleaned again.
		$html = EmailLayout::render(
			'S',
			'<p>x</p>',
			'',
			'cs',
			array(
				'logo_url'    => '"><script>alert(1)</script>',
				'accent'      => '#fff;"><script>',
				'footer_text' => '<script>alert(1)</script>',
			)
		);
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<img', $html );
	}

	public function test_preview_renders_saved_templates_with_sample_data(): void {
		$this->emails->save(
			array(
				'look'      => array( 'accent' => '#123456' ),
				'templates' => array(
					EmailSettings::DONOR_RECEIVED => array(
						'enabled' => true,
						'subject' => 'Díky {donor_first_name}',
						'body'    => 'Ahoj {donor_first_name}, děkujeme za {amount}.',
					),
				),
			)
		);
		$html = $this->notifications()->preview( EmailSettings::DONOR_RECEIVED );
		$this->assertStringContainsString( '<title>Díky Jana</title>', $html );
		$this->assertStringContainsString( 'Ahoj Jana, děkujeme za 500 Kč.', $html );
		$this->assertStringContainsString( '#123456', $html );
		$this->assertSame( '', $this->notifications()->preview( 'unknown' ) );
	}

	public function test_emails_page_has_three_tabs_and_a_drop_down_per_recipient(): void {
		$this->emails->save(
			array(
				'templates' => array(
					EmailSettings::DONOR_RECEIPT => array(
						'enabled' => true,
						'subject' => 'Potvrzení {receipt_number}',
						'body'    => '',
					),
				),
			)
		);
		$page                   = new EmailsPage( $this->emails, fn(): Notifications => $this->notifications(), new AuditLog( new MemoryTableWriter(), static fn(): int => 1, static fn(): string => '' ) );
		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		ob_start();
		$page->render();
		$html = (string) ob_get_clean();

		$this->assertSame( 3, substr_count( $html, 'role="tab"' ), 'Sender and look, donors, administrators.' );
		$this->assertSame( 1, substr_count( $html, 'id="dcz-email-pick-donor"' ) );
		$this->assertSame( 1, substr_count( $html, 'id="dcz-email-pick-admin"' ) );
		$this->assertSame( count( EmailSettings::definitions() ), substr_count( $html, '<section class="dcz-email"' ), 'One editor per e-mail.' );
		$this->assertStringContainsString( '<optgroup label="Receipts"><option value="donor_receipt">Donation receipt (PDF attached)</option>', $html );
		$this->assertStringContainsString( '<p class="dcz-email__state">Enabled · Custom text</p>', $html );
		$this->assertStringContainsString( '<p class="dcz-email__state">Always sent · Default text</p>', $html );
		$this->assertStringContainsString( 'form="dcz-email-test" name="template" value="donor_receipt"', $html );
		$this->assertStringContainsString( 'form="dcz-email-preview" name="template" value="donor_receipt"', $html );
		$this->assertStringContainsString( 'data-dcz-insert="{receipt_number}" data-dcz-target="dcz-donor_receipt-body"', $html );
		$this->assertSame( 1, substr_count( $html, 'id="dcz-email-test"' ) );
		$this->assertLessThan( strpos( $html, 'id="dcz-email-pick-admin"' ), strpos( $html, 'id="dcz-admin-recipients"' ), 'The recipients field is in the administrators tab.' );
		$this->assertGreaterThan( strpos( $html, 'id="dcz-email-pick-donor"' ), strpos( $html, 'id="dcz-admin-recipients"' ) );
		$this->assertStringNotContainsString( '<form', substr( $html, strpos( $html, 'action="options.php"' ), strpos( $html, '</form>' ) - strpos( $html, 'action="options.php"' ) ), 'No form nested in the settings form.' );
	}

	public function test_every_e_mail_is_in_exactly_one_group_of_its_recipient(): void {
		$groups = EmailsPage::groups();
		$seen   = array();
		foreach ( $groups as $audience => $topics ) {
			$this->assertArrayNotHasKey( 'Other', $topics, 'Every template has a topic.' );
			foreach ( $topics as $ids ) {
				foreach ( $ids as $id ) {
					$this->assertSame( $audience, EmailSettings::definitions()[ $id ]['recipient'], $id );
					$seen[] = $id;
				}
			}
		}
		$this->assertEqualsCanonicalizing( array_keys( EmailSettings::definitions() ), $seen );
		$this->assertSame( count( $seen ), count( array_unique( $seen ) ) );
		$this->assertSame( 'Sign-in link to the donor portal', EmailsPage::short_label( 'Donor: sign-in link to the donor portal' ) );
		$this->assertSame( 'No prefix', EmailsPage::short_label( 'No prefix' ) );
	}

	public function test_preview_requires_nonce_and_capability_and_forbids_scripts(): void {
		$page = new EmailsPage( $this->emails, fn(): Notifications => $this->notifications(), new AuditLog( new MemoryTableWriter(), static fn(): int => 1, static fn(): string => '' ) );

		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		try {
			$page->handle_preview();
			$this->fail( 'Expected wp_die().' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status, 'No nonce.' );
		}

		$_REQUEST['_wpnonce']   = 'valid-nonce:' . EmailsPage::PREVIEW;
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		try {
			$page->handle_preview();
			$this->fail( 'Expected wp_die().' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status, 'No capability.' );
		}

		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		$_GET['template']       = '../../etc';
		try {
			$page->handle_preview();
			$this->fail( 'Expected wp_die().' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 404, $e->status, 'Unknown template.' );
		}

		$csp = EmailsPage::preview_csp();
		$this->assertStringContainsString( "default-src 'none'", $csp );
		$this->assertStringNotContainsString( 'script-src', $csp );
		$this->assertStringContainsString( "form-action 'none'", $csp );
	}
}
