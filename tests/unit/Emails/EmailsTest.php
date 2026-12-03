<?php
/**
 * E-mails: templates, smart tags, headers and triggers.
 *
 * Threat model rows (spec 23.1): header / e-mail injection, XSS in e-mails,
 * abuse of the form to send e-mails (only verified payments send).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Emails;

use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Money;
use DonateCZ\Emails\EmailSettings;
use DonateCZ\Emails\Mailer;
use DonateCZ\Emails\Notifications;
use DonateCZ\Emails\SmartTags;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\WpTestCase;

final class EmailsTest extends WpTestCase {

	private DonationFlow $f;
	private EmailSettings $emails;
	private Notifications $notifications;

	/** @var list<array{to: string, subject: string, html: string, headers: list<string>, text: string}> */
	private array $sent = array();

	protected function setUp(): void {
		parent::setUp();
		$this->f      = new DonationFlow();
		$this->emails = new EmailSettings( $this->f->options );
		$transport    = function ( string $to, string $subject, string $html, array $headers, string $text ): bool {
			$this->sent[] = array(
				'to'      => $to,
				'subject' => $subject,
				'html'    => $html,
				'headers' => $headers,
				'text'    => $text,
			);
			return true;
		};
		$this->f->settings->update(
			array(
				'organization_name' => 'Spolek Střecha',
				'contact_email'     => 'office@example.org',
			)
		);
		$this->notifications = new Notifications(
			$this->emails,
			new Mailer( $this->emails, $this->f->logger, $transport, 'Example' ),
			$this->f->store,
			$this->f->campaigns,
			$this->f->settings,
			static fn( string $utc ): string => substr( $utc, 0, 10 ),
			static fn( int $id ): string => 'https://example.org/wp-admin/admin.php?page=donate-cz-donations&donation=' . $id,
			'Example'
		);
		$this->notifications->register();
	}

	/**
	 * Forgets the e-mails sent so far.
	 */
	private function clear_sent(): void {
		$this->sent = array();
	}

	/**
	 * Creates and pays a donation.
	 *
	 * @param array<string, mixed> $overrides Input overrides.
	 */
	private function pay( array $overrides = array() ): void {
		$this->f->service->create( $this->f->input( $overrides ), 'ip', 'cs_CZ', DonationFlow::NOW );
		$d = $this->f->store->only();
		$this->f->processor->process( $this->f->mock->fetch_status( $d ) ); // Pending: no e-mail.
		$this->assertSame( array(), $this->sent, 'Nothing is sent before the payment is confirmed.' );
		$checkout = new \DonateCZ\Frontend\MockCheckout( $this->f->mock, $this->f->store, $this->f->processor );
		$checkout->deliver( $d->public_id, 'paid' );
	}

	public function test_paid_donation_sends_donor_and_admin_mails(): void {
		$this->pay();
		$this->assertCount( 2, $this->sent );
		[ $donor, $admin ] = $this->sent;
		$this->assertSame( 'jana@example.org', $donor['to'] );
		$this->assertSame( 'Thank you for your donation to Spolek Střecha', $donor['subject'] );
		$this->assertStringContainsString( Money::of( 50000 )->format(), $donor['html'] );
		$this->assertStringContainsString( 'Hello,', $donor['text'] );
		$this->assertStringContainsString( '<html lang="cs">', $donor['html'] );
		$this->assertStringNotContainsString( '{', $donor['text'], 'No unreplaced tags.' );
		$this->assertSame( 'office@example.org', $admin['to'] );
		$this->assertStringContainsString( 'page=donate-cz-donations&amp;donation=1', $admin['html'] );
	}

	public function test_failed_payment_sends_nothing(): void {
		$this->f->service->create( $this->f->input(), 'ip', 'cs_CZ', DonationFlow::NOW );
		( new \DonateCZ\Frontend\MockCheckout( $this->f->mock, $this->f->store, $this->f->processor ) )->deliver( $this->f->store->only()->public_id, 'failed' );
		$this->assertSame( DonationStatus::Failed, $this->f->store->only()->status );
		$this->assertSame( array(), $this->sent );
	}

	public function test_donor_values_are_escaped_and_cannot_inject_headers(): void {
		$this->pay();
		$this->clear_sent();
		// Values as they could look after a validation bug or a data import.
		$this->f->store->donors[1]['first_name'] = '<img src=x onerror=alert(1)>';
		$donation                                = $this->f->store->only();
		$donation->message                       = "Hi\r\nBcc: victim@example.net {admin_link}";
		$this->emails->save(
			array(
				'templates' => array(
					EmailSettings::ADMIN_NEW => array(
						'enabled' => '1',
						'subject' => '{donor_first_name}: {donor_message}',
					),
				),
			)
		);
		$this->notifications->donation_paid( $donation );
		$admin = $this->sent[1];
		$this->assertStringNotContainsString( '<img', $admin['html'] );
		$this->assertStringNotContainsString( "\n", $admin['subject'] );
		$this->assertStringContainsString( '{admin_link}', $admin['html'], 'Donor text is not expanded as a tag.' );
		foreach ( $admin['headers'] as $header ) {
			$this->assertStringNotContainsString( 'victim', $header );
		}
	}

	public function test_disabled_templates_are_not_sent(): void {
		$this->emails->save(
			array(
				'templates' => array(
					EmailSettings::ADMIN_NEW => array( 'enabled' => '0' ),
				),
			)
		);
		$this->pay();
		$this->assertCount( 1, $this->sent );
		$this->assertSame( 'jana@example.org', $this->sent[0]['to'] );
	}

	public function test_custom_template_and_recipients(): void {
		$this->emails->save(
			array(
				'admin_recipients' => 'a@example.org, not-an-email, b@example.org',
				'templates'        => array(
					EmailSettings::DONOR_RECEIVED => array(
						'enabled' => '1',
						'subject' => "Díky {donor_first_name}\r\nBcc: x@example.net",
						'body'    => '<p>Díky za {amount}!</p><script>alert(1)</script>',
					),
				),
			)
		);
		$this->pay();
		$this->assertSame( 'Díky Jana Bcc: x@example.net', $this->sent[0]['subject'] );
		$this->assertStringNotContainsString( '<script>', $this->sent[0]['html'] );
		$this->assertStringContainsString( 'Díky za ' . Money::of( 50000 )->format() . '!', $this->sent[0]['text'] );
		$this->assertSame( array( 'a@example.org', 'b@example.org' ), array_column( array_slice( $this->sent, 1 ), 'to' ) );
	}

	public function test_sender_headers_are_sanitized(): void {
		$this->emails->save(
			array(
				'from_name'  => "Spolek\r\nBcc: evil@example.net",
				'from_email' => "office@example.org\r\nBcc: evil@example.net",
				'reply_to'   => 'reply@example.org',
			)
		);
		$mailer  = new Mailer( $this->emails, $this->f->logger, static fn(): bool => true, 'Example' );
		$headers = $mailer->headers();
		$this->assertSame( 'Content-Type: text/html; charset=UTF-8', $headers[0] );
		$this->assertSame( 'Reply-To: reply@example.org', $headers[1], 'Invalid sender address is dropped.' );
		foreach ( $headers as $header ) {
			$this->assertDoesNotMatchRegularExpression( '/[\r\n]/', $header );
		}

		$this->emails->save(
			array(
				'from_name'  => "Spolek \"<x>\"\r\nBcc: e@example.net",
				'from_email' => 'office@example.org',
			)
		);
		$this->assertSame( 'From: "Spolek  Bcc: e@example.net" <office@example.org>', $mailer->headers()[1] );
	}

	public function test_recipient_with_line_breaks_is_refused(): void {
		$mailer = new Mailer( $this->emails, $this->f->logger, static fn(): bool => true );
		$this->assertFalse( $mailer->send( "a@example.org\r\nBcc: b@example.org", 'S', '<p>x</p>', 'x', 't' ) );
		$this->assertFalse( $mailer->send( 'a@example.org, b@example.org', 'S', '<p>x</p>', 'x', 't' ) );
		$this->assertTrue( $mailer->send( 'a@example.org', 'S', '<p>x</p>', 'x', 't' ) );
	}

	public function test_failed_transport_is_logged_without_throwing(): void {
		$mailer = new Mailer(
			$this->emails,
			$this->f->logger,
			static function (): bool {
				throw new \RuntimeException( 'SMTP down' );
			}
		);
		$this->assertFalse( $mailer->send( 'a@example.org', 'S', '<p>x</p>', 'x', 'tpl' ) );
		$this->assertStringContainsString( 'E-mail could not be sent.', (string) json_encode( $this->f->log->rows ) );
		$this->assertStringNotContainsString( 'a@example.org', (string) json_encode( $this->f->log->rows ), 'Addresses are masked in the log.' );
	}

	public function test_refund_mail(): void {
		$this->pay();
		$this->clear_sent();
		$d = $this->f->store->only();
		$this->notifications->donation_refunded( $d, 20000 );
		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString( Money::of( 20000 )->format(), $this->sent[0]['text'] );
	}

	public function test_smart_tags(): void {
		$values = array(
			'amount'         => '500 Kč',
			'campaign_title' => 'A & B <i>',
		);
		$this->assertStringContainsString( '500 Kč for A &amp; B &lt;i&gt; {unknown}', SmartTags::html( '{amount} for {campaign_title} {unknown}', $values ) );
		$this->assertSame( "500 Kč\nA & B <i>", SmartTags::text( '{amount}<br>{campaign_title}', $values ) );
		$this->assertSame( '500 Kč', SmartTags::subject( "{amount}\r\n", $values ) );
	}

	public function test_test_send_uses_sample_data(): void {
		$this->assertTrue( $this->notifications->send_test( EmailSettings::ADMIN_NEW, 'me@example.org' ) );
		$this->assertSame( 'me@example.org', $this->sent[0]['to'] );
		$this->assertStringContainsString( 'Jana Nováková', $this->sent[0]['text'] );
	}

	public function test_settings_sanitize(): void {
		$clean = EmailSettings::sanitize(
			array(
				'from_email' => 'bad',
				'templates'  => array(
					'unknown'                     => array( 'enabled' => '1' ),
					EmailSettings::DONOR_RECEIVED => array(
						'enabled' => 'yes',
						'subject' => str_repeat( 'a', 500 ),
					),
				),
			)
		);
		$this->assertSame( '', $clean['from_email'] );
		$this->assertArrayNotHasKey( 'unknown', $clean['templates'] );
		$this->assertFalse( $clean['templates'][ EmailSettings::DONOR_RECEIVED ]['enabled'] );
		$this->assertSame( 200, mb_strlen( $clean['templates'][ EmailSettings::DONOR_RECEIVED ]['subject'] ) );
		$this->assertTrue( EmailSettings::sanitize( 'garbage' )['templates'][ EmailSettings::DONOR_REFUND ]['enabled'] );
	}
}
