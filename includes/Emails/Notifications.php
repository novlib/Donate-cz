<?php
/**
 * E-mails triggered by payment events.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Emails;

use DonateCZ\Campaigns\CampaignSource;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\PaymentMethod;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the donor and administrator e-mails.
 *
 * Only verified payment events trigger e-mails (dcz_donation_paid,
 * dcz_donation_refunded), so the form cannot be used to send messages to
 * arbitrary addresses (spec 23.1). Failed payments send nothing in M3.
 */
final class Notifications {

	/**
	 * Constructor.
	 *
	 * @param EmailSettings            $emails     Templates.
	 * @param Mailer                   $mailer     Sending.
	 * @param DonationStore            $store      Donors.
	 * @param CampaignSource           $campaigns  Campaigns.
	 * @param Settings                 $settings   Organization name, contact e-mail.
	 * @param \Closure(string): string $format_date UTC datetime → local date for donors.
	 * @param \Closure(int): string    $admin_link  Donation ID → administration URL.
	 * @param string                   $site_name   Site name.
	 */
	public function __construct(
		private EmailSettings $emails,
		private Mailer $mailer,
		private DonationStore $store,
		private CampaignSource $campaigns,
		private Settings $settings,
		private \Closure $format_date,
		private \Closure $admin_link,
		private string $site_name,
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'dcz_donation_paid', array( $this, 'donation_paid' ) );
		add_action( 'dcz_donation_refunded', array( $this, 'donation_refunded' ), 10, 2 );
	}

	/**
	 * A donation was paid.
	 *
	 * @param Donation $donation Donation.
	 */
	public function donation_paid( Donation $donation ): void {
		$values = $this->values( $donation );
		$this->send_template( EmailSettings::DONOR_RECEIVED, array( $values['donor_email'] ), $values );
		$this->send_template( EmailSettings::ADMIN_NEW, $this->emails->admin_recipients( $this->admin_fallback() ), $values );
	}

	/**
	 * A donation was (partly) refunded.
	 *
	 * @param Donation $donation Donation.
	 * @param int      $amount   Newly refunded amount in haléře.
	 */
	public function donation_refunded( Donation $donation, int $amount ): void {
		$values                  = $this->values( $donation );
		$values['refund_amount'] = Money::of( $amount, $donation->amount->currency )->format();
		$this->send_template( EmailSettings::DONOR_REFUND, array( $values['donor_email'] ), $values );
	}

	/**
	 * Sends a test message of a template with sample values.
	 *
	 * @param string $template Template ID.
	 * @param string $to       Recipient.
	 */
	public function send_test( string $template, string $to ): bool {
		$values = array(
			'donor_salutation'  => self::salutation(),
			'donor_first_name'  => 'Jana',
			'donor_last_name'   => 'Nováková',
			'donor_full_name'   => 'Jana Nováková',
			'donor_email'       => 'jana@example.org',
			'donor_message'     => __( 'Good luck!', 'donate-cz' ),
			'amount'            => Money::of( 50000 )->format(),
			'refund_amount'     => Money::of( 50000 )->format(),
			'campaign_title'    => __( 'Sample campaign', 'donate-cz' ),
			'donation_date'     => ( $this->format_date )( gmdate( 'Y-m-d H:i:s' ) ),
			'donation_id'       => '00000000-0000-4000-8000-000000000000',
			'payment_method'    => PaymentMethod::label( PaymentMethod::CARD ),
			'organization_name' => $this->organization(),
			'site_name'         => $this->site_name,
			'admin_link'        => ( $this->admin_link )( 0 ),
		);
		return $this->send_template( $template, array( $to ), $values, true );
	}

	/**
	 * Renders and sends a template to recipients.
	 *
	 * @param string                $template   Template ID.
	 * @param list<string>          $recipients Recipients.
	 * @param array<string, string> $values     Tag values.
	 * @param bool                  $force      Send even if the template is disabled (test).
	 */
	private function send_template( string $template, array $recipients, array $values, bool $force = false ): bool {
		$definition = $this->emails->template( $template );
		if ( ( ! $definition['enabled'] && ! $force ) || '' === $definition['body'] ) {
			return false;
		}
		$subject = SmartTags::subject( $definition['subject'], $values );
		$html    = EmailLayout::render( $subject, SmartTags::html( $definition['body'], $values ), $this->footer() );
		$text    = SmartTags::text( $definition['body'], $values );

		$sent = false;
		foreach ( $recipients as $to ) {
			if ( '' !== $to ) {
				$sent = $this->mailer->send( $to, $subject, $html, $text, $template ) || $sent;
			}
		}
		return $sent;
	}

	/**
	 * Tag values of a donation.
	 *
	 * @param Donation $donation Donation.
	 * @return array<string, string>
	 */
	public function values( Donation $donation ): array {
		$donor    = null === $donation->donor_id ? null : $this->store->find_donor( $donation->donor_id );
		$first    = (string) ( $donor['first_name'] ?? '' );
		$last     = (string) ( $donor['last_name'] ?? '' );
		$campaign = $this->campaigns->find( $donation->campaign_id );

		return array(
			'donor_salutation'  => self::salutation(),
			'donor_first_name'  => $first,
			'donor_last_name'   => $last,
			'donor_full_name'   => trim( $first . ' ' . $last ),
			'donor_email'       => (string) ( $donor['email'] ?? '' ),
			'donor_message'     => $donation->message,
			'amount'            => $donation->charged_amount()->format(),
			'refund_amount'     => '',
			'campaign_title'    => null === $campaign ? $this->organization() : $campaign->title,
			'donation_date'     => ( $this->format_date )( $donation->paid_at ?? $donation->created_at ),
			'donation_id'       => $donation->public_id,
			'payment_method'    => '' === $donation->gateway_method ? '' : PaymentMethod::label( $donation->gateway_method ),
			'organization_name' => $this->organization(),
			'site_name'         => $this->site_name,
			'admin_link'        => ( $this->admin_link )( $donation->id ),
		);
	}

	/**
	 * Salutation. Czech names are not declined automatically (spec 14.3).
	 */
	public static function salutation(): string {
		return __( 'Hello,', 'donate-cz' );
	}

	/**
	 * Organization name (falls back to the site name).
	 */
	private function organization(): string {
		$name = (string) $this->settings->get( 'organization_name' );
		return '' !== $name ? $name : $this->site_name;
	}

	/**
	 * Recipient of administrator e-mails when none is configured.
	 */
	private function admin_fallback(): string {
		return (string) $this->settings->get( 'contact_email' );
	}

	/**
	 * Footer: organization, company ID and address.
	 */
	private function footer(): string {
		$parts = array_filter(
			array(
				$this->organization(),
				/* translators: %s: company ID (IČO). */
				'' !== (string) $this->settings->get( 'organization_ico' ) ? sprintf( __( 'Company ID %s', 'donate-cz' ), (string) $this->settings->get( 'organization_ico' ) ) : '',
				(string) $this->settings->get( 'organization_address' ),
			)
		);
		return EmailSettings::line( implode( ' · ', $parts ), 400 );
	}
}
