<?php
/**
 * Gateway notifications.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Rest;

use DonateCZ\Core\Logger;
use DonateCZ\Addons\AddonCatalog;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\InvalidNotification;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Payments\WebhookQueue;
use DonateCZ\Security\RateLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * POST /wp-json/donate-cz/v1/webhook/{gateway} (spec 2.5, 23.3), and GET for
 * gateways that notify with a bare payment ID (GoPay); those adapters verify
 * by querying the payment state.
 *
 * No WordPress authentication: every notification is verified by the
 * gateway adapter (signature or active status query). Responses never echo
 * the input or reveal why a notification was refused.
 */
final class WebhookController {

	public const ROUTE = '/webhook/(?P<gateway>[a-z][a-z0-9_]{1,31})';

	/**
	 * Largest accepted body (spec 23.3: 256 kB).
	 */
	public const MAX_BODY = 262144;

	/**
	 * Invalid notifications allowed per IP in 10 minutes before the IP is
	 * refused outright.
	 */
	public const INVALID_LIMIT = 30;

	private const CONTENT_TYPES = array( 'application/json', 'application/x-www-form-urlencoded' );

	/**
	 * Constructor.
	 *
	 * @param GatewayRegistry    $gateways  Gateways.
	 * @param PaymentProcessor   $processor State changes.
	 * @param Logger             $logger    Log.
	 * @param RateLimiter        $limiter   Counter of invalid notifications.
	 * @param \Closure(): string $ip_hash   Hashed IP of the request.
	 * @param \Closure(): int    $clock     Unix time.
	 * @param WebhookQueue|null  $queue     Safe mode: verified events are queued instead of processed (spec 22.1).
	 */
	public function __construct(
		private GatewayRegistry $gateways,
		private PaymentProcessor $processor,
		private Logger $logger,
		private RateLimiter $limiter,
		private \Closure $ip_hash,
		private \Closure $clock,
		private ?WebhookQueue $queue = null,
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
			'methods'             => 'GET, POST',
			'callback'            => array( $this, 'handle' ),
			'permission_callback' => array( $this, 'verified_by_gateway' ),
		);
	}

	/**
	 * Registers the route.
	 */
	public function register_routes(): void {
		register_rest_route( RestApi::ROUTE_NAMESPACE, self::ROUTE, $this->route() );
	}

	/**
	 * Permission callback: gateways cannot log in to WordPress. Authenticity
	 * is verified by the adapter in handle().
	 */
	public function verified_by_gateway(): bool {
		return true;
	}

	/**
	 * Handles one notification.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 */
	public function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$id      = Param::text( $request, 'gateway' );
		$gateway = $this->gateways->get( $id );
		if ( null === $gateway ) {
			if ( null !== AddonCatalog::for_gateway( $id ) ) {
				// The gateway's add-on is not active (yet): a temporary error makes the gateway send the notification again later.
				$response = self::reply( 503 );
				$response->header( 'Retry-After', '3600' );
				return $response;
			}
			return self::reply( 404 );
		}
		if ( strlen( $request->get_body() ) > self::MAX_BODY ) {
			return self::reply( 413 );
		}
		$type = strtolower( trim( explode( ';', (string) $request->get_header( 'content-type' ) )[0] ) );
		if ( ( 'GET' !== $request->get_method() || '' !== $request->get_body() ) && ! in_array( $type, self::CONTENT_TYPES, true ) ) {
			return self::reply( 415 );
		}

		$ip  = ( $this->ip_hash )();
		$now = ( $this->clock )();
		if ( $this->limiter->exceeded( 'webhook:invalid', $ip, self::INVALID_LIMIT, 600, $now ) ) {
			return self::reply( 429 );
		}

		try {
			$events = $gateway->handle_webhook( $request );
		} catch ( InvalidNotification $e ) {
			$this->limiter->hit( 'webhook:invalid', $ip, self::INVALID_LIMIT, 600, $now );

			/**
			 * Fires when a notification fails verification (audit log and alert, spec 23.10).
			 *
			 * @param string $gateway  Gateway ID.
			 * @param bool   $exceeded The limit of invalid notifications from this IP is reached.
			 */
			do_action( 'dcz_webhook_invalid', $gateway->id(), $this->limiter->exceeded( 'webhook:invalid', $ip, self::INVALID_LIMIT, 600, $now ) );
			$this->logger->warning(
				'webhook',
				'Refused an invalid notification.',
				array(
					'gateway' => $gateway->id(),
					'reason'  => $e->getMessage(),
					'ip_hash' => substr( $ip, 0, 12 ),
				)
			);
			return self::reply( 400 );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'webhook', 'Notification could not be verified.', self::error_context( $gateway->id(), $e ) );
			return self::reply( 500 );
		}

		if ( null !== $this->queue ) {
			foreach ( $events as $event ) {
				if ( ! $this->queue->push( $event, $now ) ) {
					// Queue full or busy: the gateway retries later.
					$this->logger->error( 'webhook', 'Safe mode: notification could not be queued.', array( 'gateway' => $gateway->id() ) );
					return self::reply( 503 );
				}
			}
			if ( array() !== $events ) {
				$this->logger->warning( 'webhook', 'Safe mode: notification queued.', array( 'gateway' => $gateway->id() ) );
			}
			return self::reply( 200 );
		}

		foreach ( $events as $event ) {
			try {
				$this->processor->process( $event );
			} catch ( \Throwable $e ) {
				// The gateway retries; the event was not marked as processed.
				$this->logger->error( 'webhook', 'Notification could not be processed.', self::error_context( $gateway->id(), $e ) );
				return self::reply( 500 );
			}
		}

		return self::reply( 200 );
	}

	/**
	 * Log context of an exception (class and message, never the payload).
	 *
	 * @param string     $gateway Gateway ID.
	 * @param \Throwable $e       Exception.
	 * @return array<string, string>
	 */
	private static function error_context( string $gateway, \Throwable $e ): array {
		return array(
			'gateway' => $gateway,
			'error'   => get_class( $e ) . ': ' . $e->getMessage(),
		);
	}

	/**
	 * Minimal response without details.
	 *
	 * @param int $status HTTP status.
	 */
	private static function reply( int $status ): \WP_REST_Response {
		return new \WP_REST_Response( array( 'received' => 200 === $status ), $status );
	}
}
