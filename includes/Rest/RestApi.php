<?php
/**
 * Public REST endpoints (namespace donate-cz/v1).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Rest;

use DonateCZ\Banking\TransferInstructions;
use DonateCZ\Campaigns\CampaignSource;
use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Core\ClientIp;
use DonateCZ\Core\Settings;
use DonateCZ\Core\Uuid;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Donations\DonationOutcome;
use DonateCZ\Donations\DonationService;
use DonateCZ\I18n\Multilingual;
use DonateCZ\I18n\NoLanguagePlugin;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Repositories\DonationStore;
use DonateCZ\Security\RateLimiter;
use DonateCZ\Security\RedirectGuard;
use DonateCZ\Security\SessionToken;

defined( 'ABSPATH' ) || exit;

/**
 * Every route has a permission_callback. The public ones are deliberately
 * open (anonymous donors use them) and protected inside by the session
 * token, rate limits, body size limits and schema validation (spec 23.4).
 */
final class RestApi {

	public const ROUTE_NAMESPACE = 'donate-cz/v1';

	/**
	 * Largest accepted donation request body (bytes).
	 */
	public const MAX_BODY = 16384;

	/**
	 * Constructor.
	 *
	 * @param Settings                  $settings  Settings.
	 * @param DonationService           $donations Donation creation.
	 * @param DonationStore             $store     Donations.
	 * @param CampaignSource            $campaigns Campaigns.
	 * @param ProgressService           $progress  Progress.
	 * @param GatewayRegistry           $gateways  Gateways.
	 * @param PaymentProcessor          $processor Payment state changes.
	 * @param SessionToken              $tokens    Session tokens.
	 * @param RateLimiter               $limiter   Rate limiter.
	 * @param ClientIp                  $ip        IP hashing.
	 * @param \Closure(): int           $clock     Unix time.
	 * @param \Closure(): RedirectGuard $redirects Redirect guard factory.
	 * @param TransferInstructions|null $transfers Bank transfer details (thank-you page).
	 * @param Multilingual|null         $ml        Languages of the site (donor locale).
	 */
	public function __construct(
		private Settings $settings,
		private DonationService $donations,
		private DonationStore $store,
		private CampaignSource $campaigns,
		private ProgressService $progress,
		private GatewayRegistry $gateways,
		private PaymentProcessor $processor,
		private SessionToken $tokens,
		private RateLimiter $limiter,
		private ClientIp $ip,
		private \Closure $clock,
		private \Closure $redirects,
		private ?TransferInstructions $transfers = null,
		private ?Multilingual $ml = null,
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_post_dispatch', array( $this, 'add_headers' ), 10, 3 );
	}

	/**
	 * Route definitions (also inspected by the security tests).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function routes(): array {
		return array(
			'/session'                                  => array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'session' ),
				'permission_callback' => array( $this, 'public_access' ),
			),
			'/donations'                                => array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'create_donation' ),
				'permission_callback' => array( $this, 'public_access' ),
			),
			'/donations/(?P<id>[0-9a-f-]{36})/status'   => array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'donation_status' ),
				'permission_callback' => array( $this, 'public_access' ),
				'args'                => array(
					'id' => array(
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => static fn( $value ): bool => Uuid::is_valid( $value ),
					),
				),
			),
			'/campaigns/(?P<id>\d+)/progress'           => array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'campaign_progress' ),
				'permission_callback' => array( $this, 'public_access' ),
				'args'                => array(
					'id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
				),
			),
			'/return/(?P<gateway>[a-z][a-z0-9_]{1,31})' => array(
				'methods'             => array( 'GET', 'POST' ), // GP webpay may return by POST.
				'callback'            => array( $this, 'payment_return' ),
				'permission_callback' => array( $this, 'public_access' ),
			),
		);
	}

	/**
	 * Registers the routes.
	 */
	public function register_routes(): void {
		foreach ( $this->routes() as $route => $args ) {
			register_rest_route( self::ROUTE_NAMESPACE, $route, $args );
		}
	}

	/**
	 * Permission callback of the public endpoints.
	 *
	 * Intentionally open: donors are anonymous. Each callback enforces its own
	 * protection (session token, rate limit, size limit, validation).
	 */
	public function public_access(): bool {
		return true;
	}

	/**
	 * Hashed IP of the current request.
	 */
	private function ip_hash(): string {
		return $this->ip->hash( ClientIp::detect( $_SERVER, (string) $this->settings->get( 'trusted_ip_header' ) ) );
	}

	/**
	 * GET /session: a fresh form token (never cached).
	 */
	public function session(): \WP_REST_Response {
		$now = ( $this->clock )();
		if ( ! $this->limiter->hit( 'session:ip', $this->ip_hash(), 60, 600, $now ) ) {
			return self::json( array( 'code' => 'rate_limited' ), 429 );
		}
		return self::json(
			array(
				'token'       => $this->tokens->issue( $now ),
				'expires_in'  => SessionToken::TTL,
				'min_seconds' => (int) $this->settings->get( 'honeypot_min_seconds' ),
			)
		);
	}

	/**
	 * POST /donations.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function create_donation( \WP_REST_Request $request ): \WP_REST_Response {
		$body = $request->get_body();
		if ( strlen( $body ) > self::MAX_BODY ) {
			return self::json( array( 'code' => 'too_large' ), 413 );
		}
		$type = (string) $request->get_header( 'content_type' );
		if ( ! str_starts_with( strtolower( $type ), 'application/json' ) ) {
			return self::json( array( 'code' => 'unsupported_media_type' ), 415 );
		}
		$input = json_decode( $body, true, 4 );
		if ( ! is_array( $input ) || array_is_list( $input ) ) {
			return self::json( array( 'code' => 'invalid_json' ), 400 );
		}

		// The form sends the language of its page; only the site's languages are accepted.
		$locale  = ( $this->ml ?? new Multilingual( new NoLanguagePlugin() ) )->valid_locale( $input['locale'] ?? null, determine_locale() );
		$outcome = Multilingual::with_locale(
			$locale,
			fn(): DonationOutcome => $this->donations->create( $input, $this->ip_hash(), $locale, ( $this->clock )() )
		);
		return self::json( $outcome->body, $outcome->status );
	}

	/**
	 * GET /donations/{id}/status: state for the thank-you message.
	 *
	 * Returns no personal data; the UUID is unguessable (spec 23.4).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function donation_status( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $this->limiter->hit( 'status:ip', $this->ip_hash(), 120, 600, ( $this->clock )() ) ) {
			return self::json( array( 'code' => 'rate_limited' ), 429 );
		}
		$donation = $this->store->find_donation( Param::text( $request, 'id' ) );
		if ( null === $donation ) {
			return self::json( array( 'code' => 'not_found' ), 404 );
		}
		$campaign = $this->campaigns->find( $donation->campaign_id );
		return self::json(
			array(
				'status'   => self::public_status( $donation->status ),
				'amount'   => $donation->charged_amount()->format(),
				'message'  => self::status_message( $donation->status, null === $campaign ? '' : (string) $campaign->get( 'thank_you_message' ) ),
				// Summary for [donate_thankyou]: nothing about the donor.
				'campaign' => null === $campaign || ! $campaign->published ? '' : $campaign->title,
				'monthly'  => DonationType::OneTime !== $donation->type,
				'receipt'  => $donation->tax_receipt_requested,
				'transfer' => $this->transfer( $donation ),
			)
		);
	}

	/**
	 * Bank details of a donation still waiting for the transfer (the
	 * organization's account, the symbol and the amount; no donor data).
	 *
	 * @param Donation $donation Donation.
	 * @return array<string, mixed>|null
	 */
	private function transfer( Donation $donation ): ?array {
		if ( null === $this->transfers || DonationStatus::AwaitingTransfer !== $donation->status ) {
			return null;
		}
		$subscription = null === $donation->subscription_id ? null : $this->store->find_subscription_by_id( $donation->subscription_id );
		$standing     = null !== $subscription && null !== $subscription->variable_symbol;
		$data         = $this->transfers->for_donation( $donation, $standing ? $subscription->variable_symbol : null );
		if ( null === $data ) {
			return null;
		}
		unset( $data['spayd'] );
		$data['standing_order'] = $standing;
		return $data;
	}

	/**
	 * GET /campaigns/{id}/progress (briefly cacheable).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function campaign_progress( \WP_REST_Request $request ): \WP_REST_Response {
		$campaign = $this->campaigns->find( absint( $request->get_param( 'id' ) ) );
		if ( null === $campaign || ! $campaign->published ) {
			return self::json( array( 'code' => 'not_found' ), 404 );
		}
		$response = self::json( $this->progress->progress( $campaign, ( $this->clock )() ) );
		$response->header( 'Cache-Control', 'public, max-age=60' );
		return $response;
	}

	/**
	 * GET or POST /return/{gateway}: the donor comes back from the gateway.
	 *
	 * The URL never changes the payment state by itself; the state is
	 * confirmed by an active status query (spec 6.1, 23.3).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function payment_return( \WP_REST_Request $request ): \WP_REST_Response {
		$gateway = $this->gateways->get( Param::text( $request, 'gateway' ) );
		$home    = home_url( '/' );
		if ( null === $gateway ) {
			return self::redirect( $home );
		}
		$return   = $gateway->handle_return( $request );
		$donation = '' === $return->donation_public_id ? null : $this->store->find_donation( $return->donation_public_id );
		if ( null === $donation || $donation->gateway !== $gateway->id() ) {
			return self::redirect( $home );
		}

		if ( $donation->status->is_open() ) {
			try {
				$this->processor->process( $gateway->fetch_status( $donation ) );
			} catch ( \Throwable $e ) {
				// The webhook or the pending-payments cron will finish the job.
				unset( $e );
			}
		}

		$redirect = is_string( $donation->gateway_extra['redirect'] ?? null ) ? $donation->gateway_extra['redirect'] : '';
		return self::redirect( add_query_arg( 'dcz_donation', $donation->public_id, $this->thank_you_url( $donation->campaign_id, $donation->source_page_id, $redirect ) ) );
	}

	/**
	 * Where the donor lands after the payment. Every candidate passes the
	 * redirect guard (own host or allowed_redirect_hosts), spec 23.1.
	 *
	 * @param int      $campaign_id Campaign.
	 * @param int|null $source_page Page with the form.
	 * @param string   $redirect    Form "redirect" attribute.
	 */
	public function thank_you_url( int $campaign_id, ?int $source_page, string $redirect = '' ): string {
		$guard    = ( $this->redirects )();
		$campaign = $this->campaigns->find( $campaign_id );
		$fallback = home_url( '/' );

		$candidates = array( $redirect );
		if ( null !== $campaign ) {
			$candidates[] = (string) $campaign->get( 'success_redirect_url' );
			$candidates[] = self::permalink( $this->settings->translated_page( (int) $campaign->get( 'thank_you_page_id' ) ) );
		}
		$candidates[] = self::permalink( $this->settings->page( 'thank_you_page' ) );
		$candidates[] = self::permalink( (int) $source_page );

		foreach ( $candidates as $url ) {
			if ( '' !== $url && $guard->is_allowed( $url ) ) {
				return $url;
			}
		}
		return $fallback;
	}

	/**
	 * Permalink of a published page or ''.
	 *
	 * @param int $page_id Page ID.
	 */
	private static function permalink( int $page_id ): string {
		if ( $page_id <= 0 || 'publish' !== get_post_status( $page_id ) ) {
			return '';
		}
		$url = get_permalink( $page_id );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * Status shown to the public.
	 *
	 * @param DonationStatus $status Status.
	 */
	private static function public_status( DonationStatus $status ): string {
		return match ( $status ) {
			DonationStatus::Paid, DonationStatus::PartiallyRefunded => 'paid',
			DonationStatus::Pending, DonationStatus::AwaitingTransfer => 'pending',
			DonationStatus::Refunded => 'refunded',
			default => 'failed',
		};
	}

	/**
	 * Message for the donor.
	 *
	 * @param DonationStatus $status   Status.
	 * @param string         $thankyou Campaign thank-you text.
	 */
	private static function status_message( DonationStatus $status, string $thankyou ): string {
		return match ( self::public_status( $status ) ) {
			'paid'    => '' !== $thankyou ? $thankyou : __( 'Thank you! Your donation has been received.', 'donate-cz' ),
			'pending' => __( 'We are waiting for the payment confirmation. You will receive an e-mail once the payment is completed.', 'donate-cz' ),
			default   => __( 'The payment was not completed. No money has been charged. You can try again.', 'donate-cz' ),
		};
	}

	/**
	 * Security headers on the plugin's REST responses (spec 23.7).
	 *
	 * @param mixed                                  $response Response.
	 * @param mixed                                  $server   Server.
	 * @param \WP_REST_Request<array<string, mixed>> $request  Request.
	 * @return mixed
	 */
	public function add_headers( mixed $response, mixed $server, \WP_REST_Request $request ): mixed {
		if ( ! $response instanceof \WP_REST_Response || ! str_starts_with( $request->get_route(), '/' . self::ROUTE_NAMESPACE . '/' ) ) {
			return $response;
		}
		$headers = $response->get_headers();
		if ( ! isset( $headers['Cache-Control'] ) ) {
			$response->header( 'Cache-Control', 'no-store, max-age=0' );
		}
		$response->header( 'X-Content-Type-Options', 'nosniff' );
		$response->header( 'Referrer-Policy', 'strict-origin-when-cross-origin' );
		return $response;
	}

	/**
	 * JSON response.
	 *
	 * @param array<string, mixed> $data   Body.
	 * @param int                  $status HTTP status.
	 */
	private static function json( array $data, int $status = 200 ): \WP_REST_Response {
		return new \WP_REST_Response( $data, $status );
	}

	/**
	 * Redirect response.
	 *
	 * @param string $url Target (already validated).
	 */
	private static function redirect( string $url ): \WP_REST_Response {
		$response = new \WP_REST_Response( null, 302 );
		$response->header( 'Location', esc_url_raw( $url ) );
		$response->header( 'Referrer-Policy', 'no-referrer' );
		return $response;
	}
}
