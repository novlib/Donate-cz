<?php
/**
 * Creates donations from the public form.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Donations;

use DonateCZ\Campaigns\CampaignSource;
use DonateCZ\Core\Logger;
use DonateCZ\Core\Settings;
use DonateCZ\Core\Uuid;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\MonthlySchedule;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Portal\PortalAuth;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\MethodRouting;
use DonateCZ\Payments\PaymentContext;
use DonateCZ\Payments\PaymentResult;
use DonateCZ\Repositories\DonationStore;
use DonateCZ\Security\RateLimiter;
use DonateCZ\Security\SessionToken;

defined( 'ABSPATH' ) || exit;

/**
 * Order of checks: session token, honeypot and fill time, rate limits,
 * validation, then persistence and the gateway call. Cheap checks come
 * first so that bots cost as little as possible (spec 23.8).
 */
final class DonationService {

	public const WINDOW_SHORT = 600;
	public const WINDOW_LONG  = 3600;

	/**
	 * Constructor.
	 *
	 * @param Settings                                                 $settings  Settings.
	 * @param CampaignSource                                           $campaigns Campaigns.
	 * @param MethodRouting                                            $routing   Method routing.
	 * @param GatewayRegistry                                          $gateways  Gateways.
	 * @param DonationStore                                            $store     Storage.
	 * @param SessionToken                                             $tokens    Session tokens.
	 * @param RateLimiter                                              $limiter   Rate limiter.
	 * @param Logger                                                   $logger    Log.
	 * @param \Closure(Donation, array<string, mixed>): PaymentContext $context_factory Builds the gateway context (URLs, donor) from the donation and validated data.
	 */
	public function __construct(
		private Settings $settings,
		private CampaignSource $campaigns,
		private MethodRouting $routing,
		private GatewayRegistry $gateways,
		private DonationStore $store,
		private SessionToken $tokens,
		private RateLimiter $limiter,
		private Logger $logger,
		private \Closure $context_factory,
	) {
	}

	/**
	 * Creates a donation and starts the payment.
	 *
	 * @param array<string, mixed> $input   Decoded JSON body.
	 * @param string               $ip_hash Hashed client IP.
	 * @param string               $locale  Site locale.
	 * @param int                  $now     Unix time.
	 */
	public function create( array $input, string $ip_hash, string $locale, int $now ): DonationOutcome {
		$session = $this->tokens->verify( $input['token'] ?? null, $now );
		if ( null === $session ) {
			return DonationOutcome::error( 403, 'session_expired', __( 'Your session has expired. Please try again.', 'donate-cz' ) );
		}

		// Honeypot: the field is hidden from people, bots fill it.
		$honeypot = $input['website'] ?? '';
		if ( ! is_string( $honeypot ) || '' !== $honeypot ) {
			$this->logger->info( 'antispam', 'Honeypot triggered.' );
			return DonationOutcome::error( 400, 'rejected', __( 'The donation could not be submitted.', 'donate-cz' ) );
		}
		if ( $now - $session['issued_at'] < (int) $this->settings->get( 'honeypot_min_seconds' ) ) {
			$this->logger->info( 'antispam', 'Form submitted too fast.' );
			return DonationOutcome::error( 429, 'too_fast', __( 'Please wait a moment and try again.', 'donate-cz' ) );
		}

		// Rate limits (spec 23.2 point 2).
		$limit_ip = (int) $this->settings->get( 'rate_limit_ip' );
		$checks   = array(
			array( 'donation:global', 'site', (int) $this->settings->get( 'rate_limit_global' ), self::WINDOW_LONG ),
			array( 'donation:ip', $ip_hash, $limit_ip, self::WINDOW_SHORT ),
			array( 'donation:device', $session['device'], $limit_ip, self::WINDOW_SHORT ),
		);
		$email    = isset( $input['email'] ) && is_string( $input['email'] ) ? strtolower( trim( $input['email'] ) ) : '';
		if ( '' !== $email && is_email( $email ) ) {
			$checks[] = array( 'donation:email', $email, (int) $this->settings->get( 'rate_limit_email' ), self::WINDOW_SHORT );
		}
		foreach ( $checks as $check ) {
			if ( ! $this->limiter->hit( $check[0], $check[1], $check[2], $check[3], $now ) ) {
				$this->logger->warning( 'antispam', 'Rate limit exceeded.', array( 'bucket' => $check[0] ) );
				return DonationOutcome::error( 429, 'rate_limited', __( 'Too many attempts. Please try again later.', 'donate-cz' ) );
			}
		}

		// Campaign and validation.
		$campaign_id = $input['campaign'] ?? 0;
		$campaign    = is_int( $campaign_id ) || ( is_string( $campaign_id ) && ctype_digit( $campaign_id ) ) ? $this->campaigns->find( (int) $campaign_id ) : null;
		if ( null === $campaign ) {
			return DonationOutcome::error( 422, 'invalid', __( 'This campaign does not accept donations at the moment.', 'donate-cz' ), array( 'campaign' => __( 'This campaign does not accept donations at the moment.', 'donate-cz' ) ) );
		}
		$monthly   = 'monthly' === ( $input['frequency'] ?? '' );
		$validator = new DonationValidator(
			$campaign,
			$this->routing->available( $this->gateways, $monthly ),
			(int) $this->settings->get( 'card_min_amount' ) * 100,
			array() !== $this->routing->available( $this->gateways, true ),
			(bool) $this->settings->get( 'marketing_consent' )
		);
		if ( ! $validator->validate( $input, $now ) ) {
			return DonationOutcome::error( 422, 'invalid', __( 'Please check the highlighted fields.', 'donate-cz' ), $validator->errors() );
		}
		$data    = $validator->data();
		$gateway = $this->gateways->get( (string) $data['gateway'] );
		if ( null === $gateway ) {
			return DonationOutcome::error( 422, 'invalid', __( 'Choose a payment method.', 'donate-cz' ), array( 'method' => __( 'Choose a payment method.', 'donate-cz' ) ) );
		}

		// Persist.
		$utc      = gmdate( 'Y-m-d H:i:s', $now );
		$donor_id = $this->store->find_or_create_donor(
			array(
				'email'      => (string) $data['email'],
				'first_name' => (string) $data['first_name'],
				'last_name'  => (string) $data['last_name'],
				'company'    => (string) $data['company'],
				'ico'        => (string) $data['ico'],
				'phone'      => (string) $data['phone'],
				'street'     => (string) $data['street'],
				'city'       => (string) $data['city'],
				'zip'        => (string) $data['zip'],
			),
			$utc
		);

		$donation                        = new Donation( Money::of( (int) $data['amount'] ) );
		$donation->public_id             = Uuid::v4();
		$donation->campaign_id           = $campaign->id;
		$donation->donor_id              = $donor_id;
		$donation->fee_covered_amount    = (int) $data['fee'];
		$donation->status                = DonationStatus::Pending;
		$donation->type                  = $monthly ? DonationType::RecurringInitial : DonationType::OneTime;
		$donation->gateway               = $gateway->id();
		$donation->gateway_method        = (string) $data['method'];
		$donation->is_anonymous          = (bool) $data['anonymous'];
		$donation->message               = (string) $data['message'];
		$donation->dedication_type       = (string) $data['dedication_type'];
		$donation->dedication_name       = (string) $data['dedication_name'];
		$donation->tax_receipt_requested = (bool) $data['tax_receipt'];
		$donation->mode                  = $this->settings->mode();
		$donation->ip_hash               = $ip_hash;
		$donation->utm                   = $data['utm'];
		$donation->source_page_id        = $data['source_page'] > 0 ? (int) $data['source_page'] : null;
		$donation->locale                = $locale;
		// Form-level "redirect" attribute; validated against allowed hosts again when used.
		$redirect = $input['redirect'] ?? '';
		if ( is_string( $redirect ) && strlen( $redirect ) <= 500 && 1 === preg_match( '#^https?://[^\s<>"\'\\\\]+$#iD', $redirect ) ) {
			$donation->gateway_extra['redirect'] = $redirect;
		}
		$donation->created_at = $utc;

		// A monthly donation: a pending subscription whose first payment is this donation (spec 8.1).
		$subscription = null;
		if ( $monthly ) {
			$subscription                    = new Subscription( $donation->charged_amount() );
			$subscription->public_id         = Uuid::v4();
			$subscription->donor_id          = $donor_id;
			$subscription->campaign_id       = $campaign->id;
			$subscription->gateway           = $gateway->id();
			$subscription->gateway_method    = $donation->gateway_method;
			$subscription->mode_of_renewal   = $gateway->renewal_mode();
			$subscription->day_of_month      = MonthlySchedule::day_of( $utc );
			$subscription->mode              = $donation->mode;
			$subscription->status            = SubscriptionStatus::Pending;
			$subscription->created_at        = $utc;
			$subscription->manage_token_hash = PortalAuth::new_manage_nonce();
			$subscription->id                = $this->store->insert_subscription( $subscription );
			$donation->subscription_id       = $subscription->id;
		}

		$donation->id = $this->store->insert_donation( $donation );

		/**
		 * Fires after a donation was created (before the payment starts).
		 *
		 * @param Donation $donation Donation.
		 */
		do_action( 'dcz_donation_created', $donation );

		// Payment.
		try {
			$context = ( $this->context_factory )( $donation, $data );
			$result  = null === $subscription ? $gateway->create_payment( $donation, $context ) : $gateway->create_subscription( $subscription, $donation, $context );
		} catch ( \Throwable $e ) {
			$result = PaymentResult::error( 'exception', $e->getMessage() );
		}

		if ( $result->is_error() ) {
			$this->logger->error(
				'payments',
				'Payment could not be started.',
				array(
					'gateway' => $gateway->id(),
					'code'    => $result->error_code,
					'message' => $result->error_message,
				)
			);
			$donation->status     = DonationStatus::Failed;
			$donation->updated_at = $utc;
			$this->store->update_donation( $donation );
			if ( null !== $subscription ) {
				$subscription->status = SubscriptionStatus::Expired;
				$this->store->update_subscription( $subscription );
			}
			return DonationOutcome::error( 502, 'gateway_error', __( 'The payment could not be started. Please try again or choose another payment method.', 'donate-cz' ) );
		}

		if ( null !== $result->gateway_payment_id ) {
			$donation->gateway_payment_id = $result->gateway_payment_id;
			$donation->updated_at         = $utc;
			$this->store->update_donation( $donation );
		}
		if ( null !== $subscription && ( null !== $result->gateway_subscription_id || null !== $result->gateway_payment_id ) ) {
			$subscription->gateway_subscription_id    = $result->gateway_subscription_id;
			$subscription->gateway_initial_payment_id = $result->gateway_payment_id;
			$this->store->update_subscription( $subscription );
		}

		return DonationOutcome::success( $donation->public_id, $result );
	}
}
