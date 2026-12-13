<?php
/**
 * Payment links from reminder e-mails.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Rest;

use DonateCZ\Donations\DonationService;
use DonateCZ\Payments\PayLink;
use DonateCZ\Payments\ReminderScheduler;
use DonateCZ\Repositories\DonationStore;
use DonateCZ\Security\RateLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * GET /wp-json/donate-cz/v1/pay/{donation}?dcz_exp=…&dcz_sig=… (spec 8.3).
 *
 * No WordPress login: the signed link (PayLink) is the authorization and
 * only starts the payment of that one pending instalment of a running
 * monthly donation. Requests are rate limited per IP; refused links get a
 * neutral redirect without details.
 */
final class PayLinkController {

	public const ROUTE = '/pay/(?P<donation>[0-9a-f\-]{36})';

	public const LIMIT  = 20;
	public const WINDOW = 600;

	/**
	 * Constructor.
	 *
	 * @param PayLink            $links     Link signatures.
	 * @param DonationStore      $store     Donations.
	 * @param DonationService    $donations Starts the payment.
	 * @param RateLimiter        $limiter   Rate limits.
	 * @param \Closure(): string $ip_hash   Hashed IP of the request.
	 * @param \Closure(): int    $clock     Unix time.
	 * @param string             $fallback  Where refused links lead (site URL).
	 */
	public function __construct(
		private PayLink $links,
		private DonationStore $store,
		private DonationService $donations,
		private RateLimiter $limiter,
		private \Closure $ip_hash,
		private \Closure $clock,
		private string $fallback,
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Route definition (also inspected by the security tests).
	 *
	 * @return array<string, mixed>
	 */
	public function route(): array {
		return array(
			'methods'             => 'GET',
			'callback'            => array( $this, 'handle' ),
			'permission_callback' => array( $this, 'signed_link' ),
		);
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route( RestApi::ROUTE_NAMESPACE, self::ROUTE, $this->route() );
	}

	/**
	 * Permission callback: the signature is checked in handle().
	 */
	public function signed_link(): bool {
		return true;
	}

	/**
	 * Starts the payment and redirects to the gateway.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$now = ( $this->clock )();
		if ( ! $this->limiter->hit( 'pay_link', ( $this->ip_hash )(), self::LIMIT, self::WINDOW, $now ) ) {
			return self::redirect( add_query_arg( 'dcz_pay', 'limited', $this->fallback ) );
		}
		$public_id = $request->get_param( 'donation' );
		if ( ! $this->links->verify( $public_id, $request->get_param( 'dcz_exp' ), $request->get_param( 'dcz_sig' ) ) ) {
			return self::redirect( add_query_arg( 'dcz_pay', 'invalid', $this->fallback ) );
		}
		$donation     = $this->store->find_donation( (string) $public_id );
		$subscription = null === $donation || null === $donation->subscription_id ? null : $this->store->find_subscription_by_id( $donation->subscription_id );
		if ( null === $donation || null === $subscription || ! ReminderScheduler::is_open_reminder( $donation ) || ! $subscription->status->is_running() ) {
			// Already paid, missed or ended: nothing to pay.
			return self::redirect( add_query_arg( 'dcz_pay', 'unavailable', $this->fallback ) );
		}
		$url = $this->donations->pay_prepared( $donation, $now );
		return self::redirect( null === $url ? add_query_arg( 'dcz_pay', 'error', $this->fallback ) : $url );
	}

	/**
	 * Redirect response.
	 *
	 * @param string $url Target (gateway URL checked by its adapter, or the site).
	 */
	private static function redirect( string $url ): \WP_REST_Response {
		$response = new \WP_REST_Response( null, 302 );
		$response->header( 'Location', esc_url_raw( $url ) );
		$response->header( 'Referrer-Policy', 'no-referrer' );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
