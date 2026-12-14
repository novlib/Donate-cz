<?php
/**
 * Creates donations from the public form.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Donations;

use DonateCZ\Campaigns\CampaignSource;
use DonateCZ\Domain\Campaign;
use DonateCZ\Core\Logger;
use DonateCZ\Core\Settings;
use DonateCZ\Core\Uuid;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\MonthlySchedule;
use DonateCZ\Domain\PaymentMethod;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Forms\FormOffer;
use DonateCZ\Payments\GatewayInterface;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\Gateways\PayPalGateway;
use DonateCZ\Payments\MethodRouting;
use DonateCZ\Payments\PaymentContext;
use DonateCZ\Payments\PaymentResult;
use DonateCZ\Portal\PortalAuth;
use DonateCZ\Repositories\DonationStore;
use DonateCZ\Security\CardGuard;
use DonateCZ\Security\RateLimiter;
use DonateCZ\Security\Turnstile;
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
	 * Monthly PayPal amounts are whole tens of crowns (OPEN-QUESTIONS 62).
	 */
	public const PAYPAL_MONTHLY_STEP = 1000;

	/**
	 * An unfinished new monthly donation from the management page is offered
	 * again (same payment page) for this long instead of starting another one
	 * (OPEN-QUESTIONS 75).
	 */
	public const RESTART_REUSE_TTL = 3600;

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
	 * @param CardGuard|null                                           $guard     Card testing protection (spec 23.2).
	 * @param (\Closure(): Turnstile)|null                             $turnstile Turnstile client, built only when needed.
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
		private ?CardGuard $guard = null,
		private ?\Closure $turnstile = null,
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

		// Card testing (spec 23.2 points 3 and 4).
		if ( null !== $this->guard ) {
			if ( '' !== $email && $this->guard->blocked_email( $email ) ) {
				$message = __( 'Please use another e-mail address.', 'donate-cz' );
				return DonationOutcome::error( 422, 'invalid', $message, array( 'email' => $message ) );
			}
			$this->guard->record_attempt( $ip_hash, $email );
			if ( $this->guard->suspicious( $ip_hash ) ) {
				$turnstile = null === $this->turnstile ? null : ( $this->turnstile )();
				if ( ! $turnstile instanceof Turnstile || ! $turnstile->configured() ) {
					$this->logger->warning( 'antispam', 'Suspicious activity, new payment refused.' );
					return DonationOutcome::error( 429, 'suspended', __( 'We cannot accept the donation right now. Please try again in an hour or choose a bank transfer.', 'donate-cz' ) );
				}
				if ( ! $turnstile->verify( $input['captcha'] ?? null ) ) {
					$this->logger->info( 'antispam', 'Turnstile check required.' );
					return DonationOutcome::captcha( $turnstile->site_key() );
				}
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
			(bool) $this->settings->get( 'marketing_consent' ),
			(bool) $this->settings->get( 'receipts_eligible' ),
			(bool) $this->settings->get( 'receipt_birth_date' )
		);
		if ( ! $validator->validate( $input, $now ) ) {
			return DonationOutcome::error( 422, 'invalid', __( 'Please check the highlighted fields.', 'donate-cz' ), $validator->errors() );
		}
		$data    = $validator->data();
		$gateway = $this->gateways->get( (string) $data['gateway'] );
		if ( null === $gateway ) {
			return DonationOutcome::error( 422, 'invalid', __( 'Choose a payment method.', 'donate-cz' ), array( 'method' => __( 'Choose a payment method.', 'donate-cz' ) ) );
		}
		if ( $monthly && PayPalGateway::ID === $gateway->id() ) {
			$data = $this->round_for_paypal( $data, $campaign );
		}

		// Persist.
		$utc   = gmdate( 'Y-m-d H:i:s', $now );
		$donor = array(
			'email'      => (string) $data['email'],
			'first_name' => (string) $data['first_name'],
			'last_name'  => (string) $data['last_name'],
			'company'    => (string) $data['company'],
			'ico'        => (string) $data['ico'],
			'phone'      => (string) $data['phone'],
			'street'     => (string) $data['street'],
			'city'       => (string) $data['city'],
			'zip'        => (string) $data['zip'],
		);
		if ( '' !== (string) ( $data['birth_date'] ?? '' ) ) {
			// Only a real date: the column is DATE.
			$donor['birth_date'] = (string) $data['birth_date'];
		}
		$donor_id = $this->store->find_or_create_donor( $donor, $utc );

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
		$donation->form_fields           = $data['fields'];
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

		return $this->start( $donation, $gateway, $data, $utc );
	}

	/**
	 * Starts a new monthly donation from the management page: after a failed
	 * payment (another card), to change the amount where the gateway needs
	 * the donor's approval (PayPal), or to renew a cancelled one. Donor,
	 * campaign and payment method are taken from the old monthly donation;
	 * when the new one is paid, a running old one is cancelled
	 * (SubscriptionService). The caller verifies the signed link and limits
	 * the attempts.
	 *
	 * @param Subscription $old    Monthly donation to replace or renew.
	 * @param int|null     $amount New monthly amount in haléře (null = the same).
	 * @param string       $ip_hash Hashed client IP.
	 * @param string       $locale Site locale.
	 * @param int          $now    Unix time.
	 */
	public function restart( Subscription $old, ?int $amount, string $ip_hash, string $locale, int $now ): DonationOutcome {
		list( $campaign, $method ) = $this->monthly_context( $old );
		$donor                     = $this->store->find_donor( $old->donor_id );
		$gateway                   = null === $method ? null : $this->gateways->get( $method['gateway'] );
		if ( null === $campaign || null === $donor || null === $method || null === $gateway ) {
			return DonationOutcome::error( 422, 'unavailable', __( 'This monthly donation cannot be started again online. Please use the donation form.', 'donate-cz' ) );
		}

		$amount = $amount ?? $old->amount->amount;
		$error  = $this->amount_error( $campaign, $method, $amount );
		if ( null !== $error ) {
			return DonationOutcome::error( 422, 'invalid', $error, array( 'amount' => $error ) );
		}
		if ( PayPalGateway::ID === $gateway->id() ) {
			$amount = self::round_to_tens( $amount, $this->minimum( $campaign, $method ), (int) $campaign->get( 'max_amount' ) );
		}

		// The donor already started this and has not paid yet: same payment page again.
		$open = $this->open_restart( $old, $amount, $now );
		if ( null !== $open ) {
			return $open;
		}

		$utc      = gmdate( 'Y-m-d H:i:s', $now );
		$previous = null;
		foreach ( $this->store->subscription_donations( $old->id ) as $candidate ) {
			if ( DonationType::RecurringInitial === $candidate->type ) {
				$previous = $candidate;
			}
		}
		$donation                 = new Donation( Money::of( $amount, $old->amount->currency ) );
		$donation->public_id      = Uuid::v4();
		$donation->campaign_id    = $campaign->id;
		$donation->donor_id       = $old->donor_id;
		$donation->status         = DonationStatus::Pending;
		$donation->type           = DonationType::RecurringInitial;
		$donation->gateway        = $gateway->id();
		$donation->gateway_method = $old->gateway_method;
		$donation->mode           = $this->settings->mode();
		$donation->ip_hash        = $ip_hash;
		$donation->locale         = $locale;
		$donation->created_at     = $utc;
		if ( null !== $previous ) {
			$donation->is_anonymous          = $previous->is_anonymous;
			$donation->tax_receipt_requested = $previous->tax_receipt_requested;
			$donation->dedication_type       = $previous->dedication_type;
			$donation->dedication_name       = $previous->dedication_name;
			$donation->form_fields           = $previous->form_fields;
		}
		$donation->gateway_extra['restart_of'] = $old->public_id;
		if ( $old->status->is_running() ) {
			$donation->gateway_extra['replaces'] = $old->public_id;
		}

		$outcome  = $this->start(
			$donation,
			$gateway,
			array(
				'email'        => (string) ( $donor['email'] ?? '' ),
				'first_name'   => (string) ( $donor['first_name'] ?? '' ),
				'last_name'    => (string) ( $donor['last_name'] ?? '' ),
				'plan_name'    => FormOffer::of( $campaign )->plan_name,
				// A limited monthly donation keeps the payments it has left.
				'installments' => null === $old->installments_total ? 0 : max( 1, $old->installments_total - $old->installments_paid ),
			),
			$utc
		);
		$redirect = $outcome->body['redirect'] ?? '';
		if ( 200 === $outcome->status && is_string( $redirect ) && '' !== $redirect ) {
			// Remembered so that a repeated click reuses this payment page.
			$donation->gateway_extra['checkout_url'] = $redirect;
			$this->store->update_donation( $donation );
		}
		return $outcome;
	}

	/**
	 * An unpaid new monthly donation started from the same old one with the
	 * same amount in the last RESTART_REUSE_TTL seconds, as a redirect to its
	 * payment page.
	 *
	 * @param Subscription $old    Old monthly donation.
	 * @param int          $amount Amount in haléře.
	 * @param int          $now    Unix time.
	 */
	private function open_restart( Subscription $old, int $amount, int $now ): ?DonationOutcome {
		$since = gmdate( 'Y-m-d H:i:s', $now - self::RESTART_REUSE_TTL );
		foreach ( $this->store->donor_donations( $old->donor_id, 50 ) as $donation ) {
			$url = $donation->gateway_extra['checkout_url'] ?? null;
			if ( DonationType::RecurringInitial !== $donation->type || DonationStatus::Pending !== $donation->status || ( $donation->gateway_extra['restart_of'] ?? null ) !== $old->public_id ) {
				continue;
			}
			if ( $donation->amount->amount !== $amount || $donation->mode !== $this->settings->mode() || $donation->created_at < $since || ! is_string( $url ) || '' === $url ) {
				continue;
			}
			$subscription = null === $donation->subscription_id ? null : $this->store->find_subscription_by_id( $donation->subscription_id );
			if ( null !== $subscription && SubscriptionStatus::Pending === $subscription->status ) {
				return DonationOutcome::success( $donation->public_id, PaymentResult::redirect( $url ) );
			}
		}
		return null;
	}

	/**
	 * Starts the payment of a prepared donation (a monthly instalment from a
	 * reminder e-mail, spec 8.3) and returns the gateway URL, or null when
	 * it cannot be paid now. A click within RESTART_REUSE_TTL reuses the
	 * payment page already started.
	 *
	 * @param Donation $donation Pending donation.
	 * @param int      $now      Unix time.
	 */
	public function pay_prepared( Donation $donation, int $now ): ?string {
		if ( DonationStatus::Pending !== $donation->status || DonationType::RecurringRenewal !== $donation->type || $donation->mode !== $this->settings->mode() ) {
			return null;
		}
		$started = is_int( $donation->gateway_extra['checkout_at'] ?? null ) ? $donation->gateway_extra['checkout_at'] : 0;
		$url     = is_string( $donation->gateway_extra['checkout_url'] ?? null ) ? $donation->gateway_extra['checkout_url'] : '';
		if ( '' !== $url && $now - $started < self::RESTART_REUSE_TTL ) {
			return $url;
		}
		$gateway = $this->gateways->get( $donation->gateway );
		$donor   = null === $donation->donor_id ? null : $this->store->find_donor( $donation->donor_id );
		if ( null === $gateway || ! $gateway->is_configured() || null === $donor ) {
			return null;
		}
		$data = array(
			'email'      => (string) ( $donor['email'] ?? '' ),
			'first_name' => (string) ( $donor['first_name'] ?? '' ),
			'last_name'  => (string) ( $donor['last_name'] ?? '' ),
		);
		try {
			$result = $gateway->create_payment( $donation, ( $this->context_factory )( $donation, $data ) );
		} catch ( \Throwable $e ) {
			$result = PaymentResult::error( 'exception', $e->getMessage() );
		}
		if ( $result->is_error() || '' === (string) $result->redirect_url ) {
			$this->logger->error(
				'payments',
				'Payment of a monthly instalment could not be started.',
				array(
					'gateway' => $gateway->id(),
					'code'    => $result->error_code,
				)
			);
			return null;
		}
		$fresh = $this->store->find_donation( $donation->public_id ) ?? $donation;
		if ( null !== $result->gateway_payment_id ) {
			$fresh->gateway_payment_id = $result->gateway_payment_id;
		}
		$fresh->gateway_extra['checkout_url'] = (string) $result->redirect_url;
		$fresh->gateway_extra['checkout_at']  = $now;
		$fresh->updated_at                    = gmdate( 'Y-m-d H:i:s', $now );
		$this->store->update_donation( $fresh );
		return (string) $result->redirect_url;
	}

	/**
	 * Checks a new amount for a monthly donation.
	 *
	 * @param Subscription $subscription Monthly donation.
	 * @param int          $amount       Amount in haléře.
	 * @return string|null Error message, or null.
	 */
	public function monthly_amount_error( Subscription $subscription, int $amount ): ?string {
		list( $campaign, $method ) = $this->monthly_context( $subscription );
		if ( null === $campaign || null === $method ) {
			return __( 'This monthly donation cannot be started again online. Please use the donation form.', 'donate-cz' );
		}
		return $this->amount_error( $campaign, $method, $amount );
	}

	/**
	 * Campaign and monthly payment method of a monthly donation, as they are
	 * configured now (either may be null when no longer available).
	 *
	 * @param Subscription $subscription Monthly donation.
	 * @return array{0: Campaign|null, 1: array{id: string, label: string, gateway: string, min: int, max: int, fee_bp: int, fee_fixed: int}|null}
	 */
	private function monthly_context( Subscription $subscription ): array {
		$method = null;
		foreach ( $this->routing->available( $this->gateways, true ) as $candidate ) {
			if ( $candidate['id'] === $subscription->gateway_method ) {
				$method = $candidate;
			}
		}
		return array( $this->campaigns->find( $subscription->campaign_id ), $method );
	}

	/**
	 * Checks a monthly amount entered on the management page against the
	 * campaign, the payment method and the card minimum.
	 *
	 * @param Campaign                                                                                           $campaign Campaign.
	 * @param array{id: string, label: string, gateway: string, min: int, max: int, fee_bp: int, fee_fixed: int} $method Method.
	 * @param int                                                                                                $amount Amount in haléře.
	 * @return string|null Error message, or null.
	 */
	public function amount_error( Campaign $campaign, array $method, int $amount ): ?string {
		$max = (int) $campaign->get( 'max_amount' );
		if ( $method['max'] > 0 ) {
			$max = $max > 0 ? min( $max, $method['max'] ) : $method['max'];
		}
		$min = $this->minimum( $campaign, $method );
		if ( $amount <= 0 || $amount > Money::MAX_AMOUNT ) {
			return __( 'Enter the amount you want to give.', 'donate-cz' );
		}
		if ( 0 !== $amount % 100 ) {
			return __( 'Enter the amount in whole crowns.', 'donate-cz' );
		}
		if ( $amount < $min ) {
			/* translators: %s: minimum amount, e.g. "100 Kč". */
			return sprintf( __( 'The minimum donation is %s.', 'donate-cz' ), Money::of( $min )->format() );
		}
		if ( $max > 0 && $amount > $max ) {
			/* translators: %s: maximum amount, e.g. "100 000 Kč". */
			return sprintf( __( 'The maximum donation is %s.', 'donate-cz' ), Money::of( $max )->format() );
		}
		return null;
	}

	/**
	 * Lowest amount allowed for a campaign and method.
	 *
	 * @param Campaign                                                                                           $campaign Campaign.
	 * @param array{id: string, label: string, gateway: string, min: int, max: int, fee_bp: int, fee_fixed: int} $method Method.
	 */
	private function minimum( Campaign $campaign, array $method ): int {
		$min = max( (int) $campaign->get( 'min_amount' ), $method['min'] );
		if ( PaymentMethod::is_card( $method['id'] ) ) {
			$min = max( $min, (int) $this->settings->get( 'card_min_amount' ) * 100 );
		}
		return $min;
	}

	/**
	 * Rounds a monthly PayPal amount to whole tens of crowns (owner decision,
	 * OPEN-QUESTIONS 62), half up, staying within the limits.
	 *
	 * @param int $amount Amount in haléře.
	 * @param int $min    Minimum in haléře (0 = none).
	 * @param int $max    Maximum in haléře (0 = none).
	 */
	public static function round_to_tens( int $amount, int $min, int $max ): int {
		$step    = self::PAYPAL_MONTHLY_STEP;
		$rounded = intdiv( $amount + intdiv( $step, 2 ), $step ) * $step;
		if ( $rounded < $min ) {
			$rounded = intdiv( $min + $step - 1, $step ) * $step;
		}
		if ( $max > 0 && $rounded > $max ) {
			$rounded = intdiv( $max, $step ) * $step;
		}
		return max( $step, $rounded );
	}

	/**
	 * Rounds the validated amount of a monthly PayPal donation to whole tens.
	 * A covered fee is raised so that the charged total is a whole ten too.
	 *
	 * @param array<string, mixed> $data     Validated data.
	 * @param Campaign             $campaign Campaign.
	 * @return array<string, mixed>
	 */
	private function round_for_paypal( array $data, Campaign $campaign ): array {
		$min = (int) $campaign->get( 'min_amount' );
		foreach ( $this->routing->available( $this->gateways, true ) as $method ) {
			if ( $method['id'] === $data['method'] ) {
				$min = $this->minimum( $campaign, $method );
			}
		}
		$data['amount'] = self::round_to_tens( (int) $data['amount'], $min, (int) $campaign->get( 'max_amount' ) );
		$fee            = (int) $data['fee'];
		if ( $fee > 0 ) {
			$total       = $data['amount'] + $fee;
			$data['fee'] = $fee + ( intdiv( $total + self::PAYPAL_MONTHLY_STEP - 1, self::PAYPAL_MONTHLY_STEP ) * self::PAYPAL_MONTHLY_STEP - $total );
		}
		return $data;
	}

	/**
	 * Stores the donation (and for a monthly one its subscription) and starts
	 * the payment at the gateway.
	 *
	 * @param Donation             $donation Donation, not stored yet.
	 * @param GatewayInterface     $gateway  Gateway.
	 * @param array<string, mixed> $data     Donor data for the gateway (email, first_name, last_name).
	 * @param string               $utc      UTC datetime.
	 */
	private function start( Donation $donation, GatewayInterface $gateway, array $data, string $utc ): DonationOutcome {
		// A monthly donation: a pending subscription whose first payment is this donation (spec 8.1).
		$subscription = null;
		if ( DonationType::RecurringInitial === $donation->type ) {
			$subscription                    = new Subscription( $donation->charged_amount() );
			$subscription->public_id         = Uuid::v4();
			$subscription->donor_id          = $donation->donor_id;
			$subscription->campaign_id       = $donation->campaign_id;
			$subscription->gateway           = $gateway->id();
			$subscription->gateway_method    = $donation->gateway_method;
			$subscription->mode_of_renewal   = $gateway->renewal_mode();
			$subscription->day_of_month      = MonthlySchedule::day_of( $utc );
			$subscription->mode              = $donation->mode;
			$subscription->status            = SubscriptionStatus::Pending;
			$subscription->created_at        = $utc;
			$subscription->manage_token_hash = PortalAuth::new_manage_nonce();
			// The form may end the monthly donation after a number of payments (F7c).
			$installments                     = is_numeric( $data['installments'] ?? null ) ? (int) $data['installments'] : 0;
			$subscription->installments_total = $installments > 0 ? $installments : null;
			$subscription->id                 = $this->store->insert_subscription( $subscription );
			$donation->subscription_id        = $subscription->id;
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

		if ( PaymentResult::TRANSFER === $result->kind ) {
			$this->await_transfer( $donation, $subscription, $result, $utc );
		}

		return DonationOutcome::success( $donation->public_id, $result );
	}

	/**
	 * A bank transfer: the donation waits for the money under its variable
	 * symbol (a standing order uses the symbol of the subscription, so its
	 * payments carry no symbol of their own, OPEN-QUESTIONS 17).
	 *
	 * @param Donation          $donation     Donation.
	 * @param Subscription|null $subscription Monthly donation, if any.
	 * @param PaymentResult     $result       Transfer instructions.
	 * @param string            $utc          UTC datetime.
	 */
	private function await_transfer( Donation $donation, ?Subscription $subscription, PaymentResult $result, string $utc ): void {
		$symbol = is_string( $result->data['variable_symbol'] ?? null ) ? $result->data['variable_symbol'] : '';
		if ( null === $subscription ) {
			$donation->variable_symbol = $symbol;
		} else {
			$subscription->variable_symbol = $symbol;
			$this->store->update_subscription( $subscription );
		}
		// The initial state of a transfer donation (spec 7.10), set before
		// anyone could pay it; not a transition of a started card payment.
		$donation->status     = DonationStatus::AwaitingTransfer;
		$donation->updated_at = $utc;
		$this->store->update_donation( $donation );

		/**
		 * Fires when a donation starts waiting for a bank transfer (the
		 * donor gets the instructions by e-mail).
		 *
		 * @param Donation          $donation     Donation.
		 * @param Subscription|null $subscription Monthly donation (standing order), if any.
		 */
		do_action( 'dcz_transfer_awaiting', $donation, $subscription );
	}
}
