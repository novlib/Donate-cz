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
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Payments\SubscriptionService;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the donor and administrator e-mails.
 *
 * Only verified payment events trigger e-mails (dcz_donation_paid,
 * dcz_donation_refunded), so the form cannot be used to send messages to
 * arbitrary addresses (spec 23.1). Monthly donations have their own
 * messages (spec 8.4, 14.3); the portal link is sent only to an address
 * that already belongs to a donor.
 */
final class Notifications {

	/**
	 * Constructor.
	 *
	 * @param EmailSettings                       $emails     Templates.
	 * @param Mailer                              $mailer     Sending.
	 * @param DonationStore                       $store      Donors.
	 * @param CampaignSource                      $campaigns  Campaigns.
	 * @param Settings                            $settings   Organization name, contact e-mail.
	 * @param \Closure(string): string            $format_date UTC datetime → local date for donors.
	 * @param \Closure(int): string               $admin_link  Donation ID → administration URL.
	 * @param string                              $site_name   Site name.
	 * @param \Closure(Subscription): string|null $manage_link Subscription → signed management URL.
	 * @param \Closure(Donation): string|null     $pay_link   Reminder instalment → signed payment URL.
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
		private ?\Closure $manage_link = null,
		private ?\Closure $pay_link = null,
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'dcz_donation_paid', array( $this, 'donation_paid' ) );
		add_action( 'dcz_donation_refunded', array( $this, 'donation_refunded' ), 10, 2 );
		add_action( 'dcz_subscription_activated', array( $this, 'subscription_activated' ), 10, 2 );
		add_action( 'dcz_subscription_renewed', array( $this, 'subscription_renewed' ), 10, 2 );
		add_action( 'dcz_subscription_payment_failed', array( $this, 'subscription_payment_failed' ), 10, 3 );
		add_action( 'dcz_subscription_cancelled', array( $this, 'subscription_cancelled' ), 10, 2 );
		add_action( 'dcz_subscription_needs_attention', array( $this, 'subscription_needs_attention' ), 10, 2 );
		add_action( 'dcz_subscription_reminder', array( $this, 'subscription_reminder' ), 10, 2 );
	}

	/**
	 * A donation was paid.
	 *
	 * @param Donation $donation Donation.
	 */
	public function donation_paid( Donation $donation ): void {
		if ( null !== $donation->subscription_id ) {
			return; // Monthly payments: subscription_activated() and subscription_renewed().
		}
		$values = $this->values( $donation );
		$this->send_template( EmailSettings::DONOR_RECEIVED, array( $values['donor_email'] ), $values );
		$this->send_template( EmailSettings::ADMIN_NEW, $this->emails->admin_recipients( $this->admin_fallback() ), $values );
	}

	/**
	 * The first monthly payment arrived.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Donation     $donation     First payment.
	 */
	public function subscription_activated( Subscription $subscription, Donation $donation ): void {
		$values = $this->subscription_values( $subscription, $donation );
		$this->send_template( EmailSettings::DONOR_SUBSCRIPTION_STARTED, array( $values['donor_email'] ), $values );
		$this->send_template( EmailSettings::ADMIN_SUBSCRIPTION_NEW, $this->emails->admin_recipients( $this->admin_fallback() ), $values );
	}

	/**
	 * A further monthly payment arrived.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Donation     $donation     Renewal.
	 */
	public function subscription_renewed( Subscription $subscription, Donation $donation ): void {
		$values = $this->subscription_values( $subscription, $donation );
		$this->send_template( EmailSettings::DONOR_SUBSCRIPTION_RENEWED, array( $values['donor_email'] ), $values );
	}

	/**
	 * A monthly payment failed (spec 8.4). The donor is told after every
	 * failure (with a link to pay another way), the administrator only
	 * after the first one in a row.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param string       $reason       Machine reason.
	 * @param bool         $first        First failure in a row.
	 */
	public function subscription_payment_failed( Subscription $subscription, string $reason = '', bool $first = true ): void {
		unset( $reason );
		$values = $this->subscription_values( $subscription, null );
		$this->send_template( EmailSettings::DONOR_SUBSCRIPTION_FAILED, array( $values['donor_email'] ), $values );
		if ( $first ) {
			$this->send_template( EmailSettings::ADMIN_SUBSCRIPTION_FAILED, $this->emails->admin_recipients( $this->admin_fallback() ), $values );
		}
	}

	/**
	 * A monthly donation was cancelled. Nothing is sent for one that never
	 * started (the donor left the payment page) or one replaced by a new
	 * monthly donation (another card or amount). The donor's e-mail links
	 * to the management page, where the donation can be renewed.
	 *
	 * @param Subscription       $subscription Subscription.
	 * @param SubscriptionStatus $previous     Previous state.
	 */
	public function subscription_cancelled( Subscription $subscription, SubscriptionStatus $previous ): void {
		if ( SubscriptionStatus::Pending === $previous || in_array( $subscription->cancel_reason, array( SubscriptionService::REASON_REPLACED, SubscriptionService::REASON_DUPLICATE ), true ) ) {
			return;
		}
		$values = $this->subscription_values( $subscription, null );
		$this->send_template( EmailSettings::DONOR_SUBSCRIPTION_CANCELLED, array( $values['donor_email'] ), $values );
		$this->send_template( EmailSettings::ADMIN_SUBSCRIPTION_CANCELLED, $this->emails->admin_recipients( $this->admin_fallback() ), $values );
	}

	/**
	 * A monthly payment by hand is due (spec 8.3): link to pay it.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Donation     $renewal      Pending instalment.
	 */
	public function subscription_reminder( Subscription $subscription, Donation $renewal ): void {
		if ( null === $this->pay_link ) {
			return;
		}
		$values                      = $this->subscription_values( $subscription, $renewal );
		$due                         = is_string( $renewal->gateway_extra['due'] ?? null ) ? $renewal->gateway_extra['due'] : (string) $subscription->next_payment_at;
		$values['next_payment_date'] = '' === $due ? '' : ( $this->format_date )( $due );
		$values['pay_link']          = ( $this->pay_link )( $renewal );
		$this->send_template( EmailSettings::DONOR_SUBSCRIPTION_REMINDER, array( $values['donor_email'] ), $values );
	}

	/**
	 * A monthly donation requires the administrator (always sent).
	 *
	 * @param Subscription $subscription Subscription.
	 * @param string       $code         SubscriptionService::ATTENTION_* constant.
	 */
	public function subscription_needs_attention( Subscription $subscription, string $code ): void {
		$values                     = $this->subscription_values( $subscription, null );
		$values['admin_link']       = admin_url( 'admin.php?page=donate-cz-subscriptions' );
		$values['attention_reason'] = SubscriptionService::ATTENTION_DUPLICATE === $code
			? __( 'The donor started the same new monthly donation twice and paid both. The plugin cancelled the second one; consider refunding its first payment.', 'donate-cz' )
			: __( 'A newer monthly donation replaced this one, but the gateway refused to cancel it several times. Cancel it in the gateway administration, otherwise the donor is charged twice.', 'donate-cz' );
		$this->send_template( EmailSettings::ADMIN_SUBSCRIPTION_ATTENTION, $this->emails->admin_recipients( $this->admin_fallback() ), $values );
	}

	/**
	 * Sends a portal sign-in link to a known donor.
	 *
	 * @param int    $donor_id Donor.
	 * @param string $url      Sign-in URL with the one-time token.
	 */
	public function send_portal_link( int $donor_id, string $url ): bool {
		$donor = $this->store->find_donor( $donor_id );
		if ( null === $donor || '' === (string) ( $donor['email'] ?? '' ) ) {
			return false;
		}
		$first = (string) ( $donor['first_name'] ?? '' );
		$last  = (string) ( $donor['last_name'] ?? '' );
		return $this->send_template(
			EmailSettings::DONOR_PORTAL_LINK,
			array( (string) $donor['email'] ),
			array(
				'donor_salutation'  => self::salutation(),
				'donor_first_name'  => $first,
				'donor_last_name'   => $last,
				'donor_full_name'   => trim( $first . ' ' . $last ),
				'login_link'        => $url,
				'organization_name' => $this->organization(),
				'site_name'         => $this->site_name,
			)
		);
	}

	/**
	 * Tag values of a subscription (and the payment it is about).
	 *
	 * @param Subscription  $subscription Subscription.
	 * @param Donation|null $donation     Payment, if any.
	 * @return array<string, string>
	 */
	public function subscription_values( Subscription $subscription, ?Donation $donation ): array {
		if ( null === $donation ) {
			$donation                 = new Donation( $subscription->amount );
			$donation->id             = 0;
			$donation->public_id      = $subscription->public_id;
			$donation->donor_id       = $subscription->donor_id;
			$donation->campaign_id    = $subscription->campaign_id;
			$donation->gateway_method = $subscription->gateway_method;
			$donation->created_at     = $subscription->created_at;
		}
		$values                      = $this->values( $donation );
		$values['amount']            = $subscription->amount->format();
		$values['next_payment_date'] = null === $subscription->next_payment_at ? '' : ( $this->format_date )( $subscription->next_payment_at );
		$values['manage_link']       = null === $this->manage_link ? '' : ( $this->manage_link )( $subscription );
		$values['cancel_reason']     = $subscription->cancel_reason;
		return $values;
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
			'next_payment_date' => ( $this->format_date )( gmdate( 'Y-m-d H:i:s', time() + 30 * 86400 ) ),
			'manage_link'       => home_url( '/' ),
			'login_link'        => home_url( '/' ),
			'cancel_reason'     => 'donor',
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
		$enabled    = $definition['enabled'] || in_array( $template, EmailSettings::ALWAYS_SENT, true );
		if ( ( ! $enabled && ! $force ) || '' === $definition['body'] ) {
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
