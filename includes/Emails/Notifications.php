<?php
/**
 * E-mails triggered by payment events.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Emails;

use DonateCZ\Banking\BankTransaction;
use DonateCZ\Banking\StandingOrderMonitor;
use DonateCZ\Banking\TransferInstructions;
use DonateCZ\Campaigns\CampaignSource;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Donation;
use DonateCZ\I18n\Multilingual;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\PaymentMethod;
use DonateCZ\Domain\Receipt;
use DonateCZ\Domain\RenewalMode;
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
	 * @param TransferInstructions|null           $transfers  Bank transfer details and QR payment.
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
		private ?TransferInstructions $transfers = null,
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
		add_action( 'dcz_transfer_awaiting', array( $this, 'transfer_awaiting' ), 10, 2 );
		add_action( 'dcz_transfer_reminder', array( $this, 'transfer_reminder' ), 10, 2 );
		add_action( 'dcz_bank_amount_mismatch', array( $this, 'bank_amount_mismatch' ), 10, 2 );
		add_action( 'dcz_bank_standing_order_mismatch', array( $this, 'bank_standing_order_mismatch' ), 10, 2 );
		add_action( 'dcz_bank_late_standing_order', array( $this, 'bank_late_standing_order' ), 10, 3 );
		add_action( 'dcz_bank_token_expiring', array( $this, 'bank_token_expiring' ), 10, 2 );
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
		$this->to_donor( $donation->locale, EmailSettings::DONOR_RECEIVED, fn(): array => $this->values( $donation ) );
		$values = $this->values( $donation );
		$this->send_template( EmailSettings::ADMIN_NEW, $this->emails->admin_recipients( $this->admin_fallback() ), $values );
	}

	/**
	 * The first monthly payment arrived.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Donation     $donation     First payment.
	 */
	public function subscription_activated( Subscription $subscription, Donation $donation ): void {
		$this->to_donor( $donation->locale, EmailSettings::DONOR_SUBSCRIPTION_STARTED, fn(): array => $this->subscription_values( $subscription, $donation ) );
		$values = $this->subscription_values( $subscription, $donation );
		$this->send_template( EmailSettings::ADMIN_SUBSCRIPTION_NEW, $this->emails->admin_recipients( $this->admin_fallback() ), $values );
	}

	/**
	 * A further monthly payment arrived.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param Donation     $donation     Renewal.
	 */
	public function subscription_renewed( Subscription $subscription, Donation $donation ): void {
		$this->to_donor( $this->subscription_locale( $subscription, $donation ), EmailSettings::DONOR_SUBSCRIPTION_RENEWED, fn(): array => $this->subscription_values( $subscription, $donation ) );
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
		$locale = $this->subscription_locale( $subscription, null );
		if ( RenewalMode::BankStandingOrder === $subscription->mode_of_renewal ) {
			$this->to_donor( $locale, EmailSettings::DONOR_STANDING_ORDER_MISSED, fn(): array => $this->subscription_values( $subscription, null ) + $this->standing_order_values( $subscription ) );
		} else {
			$this->to_donor( $locale, EmailSettings::DONOR_SUBSCRIPTION_FAILED, fn(): array => $this->subscription_values( $subscription, null ) );
		}
		$values = $this->subscription_values( $subscription, null );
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
		$locale = $this->subscription_locale( $subscription, null );
		if ( RenewalMode::BankStandingOrder === $subscription->mode_of_renewal ) {
			// The plugin cannot stop a standing order: the donor has to cancel it in the bank.
			$this->to_donor(
				$locale,
				EmailSettings::DONOR_STANDING_ORDER_ENDED,
				function () use ( $subscription ): array {
					$values                     = $this->subscription_values( $subscription, null );
					$values['attention_reason'] = StandingOrderMonitor::REASON === $subscription->cancel_reason
						? __( 'We have not received the last two payments of your standing order.', 'donate-cz' )
						: '';
					return $values + $this->standing_order_values( $subscription );
				}
			);
		} else {
			$this->to_donor( $locale, EmailSettings::DONOR_SUBSCRIPTION_CANCELLED, fn(): array => $this->subscription_values( $subscription, null ) );
		}
		$values = $this->subscription_values( $subscription, null );
		$this->send_template( EmailSettings::ADMIN_SUBSCRIPTION_CANCELLED, $this->emails->admin_recipients( $this->admin_fallback() ), $values );
	}

	/**
	 * A donation waits for a bank transfer: the payment details and the QR
	 * payment as a PNG attachment (e-mail clients do not show SVG). Only
	 * fixed texts and payment data are sent, never the donor's own words,
	 * and the form limits apply per address and IP (spec 23.1).
	 *
	 * @param Donation          $donation     Donation.
	 * @param Subscription|null $subscription Standing order, if any.
	 */
	public function transfer_awaiting( Donation $donation, ?Subscription $subscription = null ): void {
		$this->send_transfer( null === $subscription ? EmailSettings::DONOR_TRANSFER : EmailSettings::DONOR_STANDING_ORDER, $donation, $subscription );
	}

	/**
	 * The transfer has not arrived yet: the details once more.
	 *
	 * @param Donation          $donation     Donation.
	 * @param Subscription|null $subscription Standing order, if any.
	 */
	public function transfer_reminder( Donation $donation, ?Subscription $subscription = null ): void {
		$this->send_transfer( EmailSettings::DONOR_TRANSFER_REMINDER, $donation, $subscription );
	}

	/**
	 * Sends a transfer template with the QR attachment.
	 *
	 * @param string            $template     Template ID.
	 * @param Donation          $donation     Donation.
	 * @param Subscription|null $subscription Standing order, if any.
	 */
	private function send_transfer( string $template, Donation $donation, ?Subscription $subscription ): bool {
		return Multilingual::with_locale( $donation->locale, fn(): bool => $this->send_transfer_now( $template, $donation, $subscription ) );
	}

	/**
	 * Sends a transfer template in the current language.
	 *
	 * @param string            $template     Template ID.
	 * @param Donation          $donation     Donation.
	 * @param Subscription|null $subscription Standing order, if any.
	 */
	private function send_transfer_now( string $template, Donation $donation, ?Subscription $subscription ): bool {
		$symbol = null === $subscription ? $donation->variable_symbol : $subscription->variable_symbol;
		$data   = null === $this->transfers ? null : $this->transfers->for_donation( $donation, $symbol );
		if ( null === $data ) {
			return false;
		}
		$base   = $this->values( $donation );
		$values = array(
			'donor_salutation'  => $base['donor_salutation'],
			'amount'            => $data['amount'],
			'campaign_title'    => $base['campaign_title'],
			'donation_id'       => $base['donation_id'],
			'organization_name' => $base['organization_name'],
			'site_name'         => $base['site_name'],
			'bank_account'      => $data['account'],
			'iban'              => $data['iban'],
			'variable_symbol'   => $data['variable_symbol'],
			'transfer_message'  => $data['message'],
		);
		$png    = $this->transfers->png( $donation, $symbol );
		return $this->send_template( $template, array( $base['donor_email'] ), $values, false, '' === $png ? array() : array( 'qr-platba.png' => $png ) );
	}

	/**
	 * A movement has a donation's variable symbol but another amount.
	 *
	 * @param BankTransaction $transaction Movement.
	 * @param Donation        $donation    Donation.
	 */
	public function bank_amount_mismatch( BankTransaction $transaction, Donation $donation ): void {
		$base   = $this->values( $donation );
		$values = array(
			'variable_symbol'   => $transaction->variable_symbol,
			'amount'            => $base['amount'],
			'received_amount'   => Money::of( $transaction->amount, $transaction->currency )->format(),
			'campaign_title'    => $base['campaign_title'],
			'donation_id'       => $base['donation_id'],
			'admin_link'        => $base['admin_link'],
			'bank_link'         => admin_url( 'admin.php?page=donate-cz-bank' ),
			'organization_name' => $base['organization_name'],
			'site_name'         => $base['site_name'],
		);
		$this->send_template( EmailSettings::ADMIN_BANK_MISMATCH, $this->emails->admin_recipients( $this->admin_fallback() ), $values );
	}

	/**
	 * A standing order payment has another amount than the monthly donation.
	 *
	 * @param BankTransaction $transaction  Movement.
	 * @param Subscription    $subscription Monthly donation.
	 */
	public function bank_standing_order_mismatch( BankTransaction $transaction, Subscription $subscription ): void {
		$base   = $this->subscription_values( $subscription, null );
		$values = array(
			'variable_symbol'   => $transaction->variable_symbol,
			'amount'            => $base['amount'],
			'received_amount'   => Money::of( $transaction->amount, $transaction->currency )->format(),
			'campaign_title'    => $base['campaign_title'],
			'donation_id'       => $subscription->public_id,
			'admin_link'        => admin_url( 'admin.php?page=donate-cz-subscriptions' ),
			'bank_link'         => admin_url( 'admin.php?page=donate-cz-bank' ),
			'organization_name' => $base['organization_name'],
			'site_name'         => $base['site_name'],
		);
		$this->send_template( EmailSettings::ADMIN_BANK_MISMATCH, $this->emails->admin_recipients( $this->admin_fallback() ), $values );
	}

	/**
	 * Money from a standing order arrived after the monthly donation ended.
	 *
	 * @param BankTransaction $transaction  Movement.
	 * @param Subscription    $subscription Ended monthly donation.
	 * @param Donation        $donation     Recorded payment.
	 */
	public function bank_late_standing_order( BankTransaction $transaction, Subscription $subscription, Donation $donation ): void {
		$base   = $this->values( $donation );
		$values = array(
			'donor_full_name'   => $base['donor_full_name'],
			'donor_email'       => $base['donor_email'],
			'variable_symbol'   => (string) $subscription->variable_symbol,
			'received_amount'   => Money::of( $transaction->amount, $transaction->currency )->format(),
			'campaign_title'    => $base['campaign_title'],
			'donation_id'       => $base['donation_id'],
			'admin_link'        => $base['admin_link'],
			'bank_link'         => admin_url( 'admin.php?page=donate-cz-bank' ),
			'organization_name' => $base['organization_name'],
			'site_name'         => $base['site_name'],
		);
		$this->send_template( EmailSettings::ADMIN_BANK_LATE_PAYMENT, $this->emails->admin_recipients( $this->admin_fallback() ), $values );
	}

	/**
	 * Account and symbol of a standing order.
	 *
	 * @param Subscription $subscription Standing order.
	 * @return array<string, string>
	 */
	private function standing_order_values( Subscription $subscription ): array {
		$account = null === $this->transfers ? null : $this->transfers->account( $subscription->campaign_id );
		return array(
			'bank_account'    => null === $account ? '' : $account->local(),
			'iban'            => null === $account ? '' : $account->iban(),
			'variable_symbol' => (string) $subscription->variable_symbol,
		);
	}

	/**
	 * The bank token expires soon or has expired (always sent).
	 *
	 * @param int    $days    Days left (negative = expired).
	 * @param string $expires Expiry date.
	 */
	public function bank_token_expiring( int $days, string $expires ): void {
		$date   = ( $this->format_date )( $expires . ' 12:00:00' );
		$reason = $days < 0
			/* translators: %s: date. */
			? sprintf( __( 'The Fio bank token expired on %s.', 'donate-cz' ), $date )
			/* translators: 1: number of days, 2: date. */
			: sprintf( _n( 'The Fio bank token expires in %1$d day (%2$s).', 'The Fio bank token expires in %1$d days (%2$s).', $days, 'donate-cz' ), $days, $date );
		$this->send_template(
			EmailSettings::ADMIN_BANK_TOKEN,
			$this->emails->admin_recipients( $this->admin_fallback() ),
			array(
				'attention_reason'  => $reason,
				'bank_link'         => admin_url( 'admin.php?page=donate-cz-bank' ),
				'organization_name' => $this->organization(),
				'site_name'         => $this->site_name,
			)
		);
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
		$pay_link = $this->pay_link;
		$this->to_donor(
			$this->subscription_locale( $subscription, $renewal ),
			EmailSettings::DONOR_SUBSCRIPTION_REMINDER,
			function () use ( $subscription, $renewal, $pay_link ): array {
				$values                      = $this->subscription_values( $subscription, $renewal );
				$due                         = is_string( $renewal->gateway_extra['due'] ?? null ) ? $renewal->gateway_extra['due'] : (string) $subscription->next_payment_at;
				$values['next_payment_date'] = '' === $due ? '' : ( $this->format_date )( $due );
				$values['pay_link']          = $pay_link( $renewal );
				return $values;
			}
		);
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
	 * Security alert to the administrator (spec 23.10), always sent.
	 *
	 * @param string $reason Text of the alert (fixed texts, no visitor input).
	 * @param string $link   Admin screen with details.
	 */
	public function security_alert( string $reason, string $link ): bool {
		return $this->send_template(
			EmailSettings::ADMIN_SECURITY_ALERT,
			$this->emails->admin_recipients( $this->admin_fallback() ),
			array(
				'attention_reason'  => $reason,
				'admin_link'        => $link,
				'organization_name' => $this->organization(),
				'site_name'         => $this->site_name,
			)
		);
	}

	/**
	 * Sends a portal sign-in link to a known donor.
	 *
	 * @param int    $donor_id Donor.
	 * @param string $url      Sign-in URL with the one-time token.
	 * @param string $code     6-digit sign-in code.
	 */
	public function send_portal_link( int $donor_id, string $url, string $code = '' ): bool {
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
				'login_code'        => $code,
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
		$this->to_donor(
			$donation->locale,
			EmailSettings::DONOR_REFUND,
			function () use ( $donation, $amount ): array {
				$values                  = $this->values( $donation );
				$values['refund_amount'] = Money::of( $amount, $donation->amount->currency )->format();
				return $values;
			}
		);
	}

	/**
	 * Sends a test message of a template with sample values.
	 *
	 * @param string $template Template ID.
	 * @param string $to       Recipient.
	 */
	public function send_test( string $template, string $to ): bool {
		return $this->send_template( $template, array( $to ), $this->sample_values(), true );
	}

	/**
	 * HTML of a template with sample data, as it would be sent ('' = unknown
	 * template or empty body).
	 *
	 * @param string $template Template ID.
	 */
	public function preview( string $template ): string {
		if ( ! isset( EmailSettings::definitions()[ $template ] ) ) {
			return '';
		}
		$definition = $this->emails->template( $template );
		if ( '' === $definition['body'] ) {
			return '';
		}
		$values = $this->sample_values();
		return EmailLayout::render( SmartTags::subject( $definition['subject'], $values ), SmartTags::html( $definition['body'], $values ), $this->footer(), self::lang(), $this->emails->localized_look() );
	}

	/**
	 * Sample tag values for tests and previews.
	 *
	 * @return array<string, string>
	 */
	private function sample_values(): array {
		return array(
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
			'login_code'        => '123456',
			'cancel_reason'     => 'donor',
			'bank_account'      => '19-2000145399/0800',
			'iban'              => 'CZ65 0800 0000 1920 0014 5399',
			'variable_symbol'   => '1234567890',
			'transfer_message'  => __( 'Sample campaign', 'donate-cz' ),
			'received_amount'   => Money::of( 45000 )->format(),
			'bank_link'         => admin_url( 'admin.php?page=donate-cz-bank' ),
			'attention_reason'  => __( 'We have not received the last two payments of your standing order.', 'donate-cz' ),
		);
	}

	/**
	 * Sends a template to the donor in the donor's language (spec 16): the
	 * values are built after switching, so dates, labels and the campaign
	 * title are translated too.
	 *
	 * @param string                            $locale   Donor locale ('' = current).
	 * @param string                            $template Template ID.
	 * @param \Closure(): array<string, string> $values   Builds the tag values (with donor_email).
	 */
	private function to_donor( string $locale, string $template, \Closure $values ): bool {
		return Multilingual::with_locale(
			$locale,
			function () use ( $template, $values ): bool {
				$built = $values();
				return $this->send_template( $template, array( $built['donor_email'] ?? '' ), $built );
			}
		);
	}

	/**
	 * Language of a monthly donation: that of the given payment, else of
	 * its latest payment with a known language.
	 *
	 * @param Subscription  $subscription Subscription.
	 * @param Donation|null $donation     Payment, if known.
	 */
	private function subscription_locale( Subscription $subscription, ?Donation $donation ): string {
		if ( null !== $donation && '' !== $donation->locale ) {
			return $donation->locale;
		}
		$locale = '';
		foreach ( $this->store->subscription_donations( $subscription->id ) as $payment ) {
			$locale = '' !== $payment->locale ? $payment->locale : $locale;
		}
		return $locale;
	}

	/**
	 * Renders and sends a template to recipients.
	 *
	 * @param string                $template   Template ID.
	 * @param list<string>          $recipients Recipients.
	 * @param array<string, string> $values     Tag values.
	 * @param bool                  $force      Send even if the template is disabled (test).
	 * @param array<string, string> $attachments PNG attachments.
	 */
	private function send_template( string $template, array $recipients, array $values, bool $force = false, array $attachments = array() ): bool {
		$definition = $this->emails->template( $template );
		$enabled    = $definition['enabled'] || in_array( $template, EmailSettings::ALWAYS_SENT, true );
		if ( ( ! $enabled && ! $force ) || '' === $definition['body'] ) {
			return false;
		}
		$subject = SmartTags::subject( $definition['subject'], $values );
		$html    = EmailLayout::render( $subject, SmartTags::html( $definition['body'], $values ), $this->footer(), self::lang(), $this->emails->localized_look() );
		$text    = SmartTags::text( $definition['body'], $values );

		$sent = false;
		foreach ( $recipients as $to ) {
			if ( '' !== $to ) {
				$sent = $this->mailer->send( $to, $subject, $html, $text, $template, $attachments, ! $force ) || $sent;
			}
		}
		return $sent;
	}

	/**
	 * Language code for the html element of the current locale.
	 */
	private static function lang(): string {
		return strtolower( substr( determine_locale(), 0, 2 ) );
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
	 * E-mails about a receipt: the receipt itself (PDF attached) or its
	 * cancellation, to the donor or the administrators.
	 *
	 * @param string  $template EmailSettings::DONOR_RECEIPT, DONOR_RECEIPT_VOIDED or ADMIN_RECEIPT_VOIDED.
	 * @param Receipt $receipt  Receipt.
	 * @param string  $note     Extra sentence ({attention_reason}).
	 * @param string  $link     Download link ({receipt_link}).
	 * @param string  $pdf      PDF to attach ('' = none).
	 * @param bool    $force    Send even when the template is switched off (administrator action).
	 */
	public function receipt( string $template, Receipt $receipt, string $note = '', string $link = '', string $pdf = '', bool $force = false ): bool {
		$donor      = $this->store->find_donor( $receipt->donor_id );
		$first      = (string) ( $donor['first_name'] ?? '' );
		$last       = (string) ( $donor['last_name'] ?? '' );
		$values     = array(
			'donor_salutation'  => self::salutation(),
			'donor_first_name'  => $first,
			'donor_last_name'   => $last,
			'donor_full_name'   => trim( $first . ' ' . $last ),
			'donor_email'       => (string) ( $donor['email'] ?? '' ),
			'receipt_number'    => $receipt->number,
			'receipt_year'      => (string) $receipt->year,
			'receipt_link'      => $link,
			'receipts_link'     => admin_url( 'admin.php?page=donate-cz-receipts' ),
			'amount'            => Money::of( $receipt->total_amount, $receipt->currency )->format(),
			'attention_reason'  => $note,
			'organization_name' => $this->organization(),
			'site_name'         => $this->site_name,
		);
		$recipients = EmailSettings::ADMIN_RECEIPT_VOIDED === $template
			? $this->emails->admin_recipients( $this->admin_fallback() )
			: array( $values['donor_email'] );
		$name       = (string) preg_replace( '/[^a-z0-9-]+/', '-', strtolower( $receipt->number ) );
		return $this->send_template( $template, $recipients, $values, $force, '' === $pdf ? array() : array( 'potvrzeni-' . trim( $name, '-' ) . '.pdf' => $pdf ) );
	}

	/**
	 * Reminds the administrators to issue the annual receipts (manual sending).
	 *
	 * @param int $year Tax year.
	 */
	public function annual_receipts_due( int $year ): bool {
		return $this->send_template(
			EmailSettings::ADMIN_ANNUAL_RECEIPTS,
			$this->emails->admin_recipients( $this->admin_fallback() ),
			array(
				'receipt_year'      => (string) $year,
				'receipts_link'     => admin_url( 'admin.php?page=donate-cz-receipts' ),
				'organization_name' => $this->organization(),
				'site_name'         => $this->site_name,
			)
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
