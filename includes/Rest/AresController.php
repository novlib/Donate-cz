<?php
/**
 * REST endpoint for ARES lookups.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Rest;

use DonateCZ\Core\Settings;
use DonateCZ\Donors\AresLookup;
use DonateCZ\Http\HttpError;
use DonateCZ\Security\RateLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * GET /donate-cz/v1/ares/{ico}: company name and address for the form.
 * Available only when the administrator enabled it; limited per IP so the
 * site cannot be used to query ARES in bulk.
 */
final class AresController {

	public const ROUTE = '/ares/(?P<ico>\d{8})';

	public const LIMIT = 20;

	public const WINDOW = 600;

	/**
	 * Constructor.
	 *
	 * @param Settings               $settings Settings.
	 * @param \Closure(): AresLookup $ares     Lookup (resolved when needed).
	 * @param RateLimiter            $limiter  Rate limiter.
	 * @param \Closure(): string     $ip_hash  Hashed client IP.
	 * @param \Closure(): int        $clock    Unix time.
	 */
	public function __construct(
		private Settings $settings,
		private \Closure $ares,
		private RateLimiter $limiter,
		private \Closure $ip_hash,
		private \Closure $clock
	) {
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Route.
	 */
	public function register_routes(): void {
		register_rest_route(
			RestApi::NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'lookup' ),
				'permission_callback' => array( $this, 'enabled' ),
				'args'                => array(
					'ico' => array(
						'type'              => 'string',
						'required'          => true,
						'validate_callback' => static fn( mixed $value ): bool => AresLookup::valid_ico( $value ),
					),
				),
			)
		);
	}

	/**
	 * Permission: only when the lookup is enabled in the settings.
	 */
	public function enabled(): bool {
		return (bool) $this->settings->get( 'ares_lookup' );
	}

	/**
	 * The lookup.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function lookup( \WP_REST_Request $request ): \WP_REST_Response {
		if ( ! $this->limiter->hit( 'ares:ip', ( $this->ip_hash )(), self::LIMIT, self::WINDOW, ( $this->clock )() ) ) {
			return self::json( array( 'code' => 'rate_limited' ), 429 );
		}
		$ico = (string) $request->get_param( 'ico' );
		if ( ! AresLookup::valid_ico( $ico ) ) {
			return self::json( array( 'code' => 'invalid' ), 400 );
		}
		try {
			$company = ( $this->ares )()->find( $ico );
		} catch ( HttpError $e ) {
			unset( $e );
			return self::json( array( 'code' => 'unavailable' ), 502 );
		}
		if ( null === $company ) {
			return self::json( array( 'code' => 'not_found' ), 404 );
		}
		return self::json( array( 'ok' => true ) + $company, 200 );
	}

	/**
	 * JSON response that is never cached.
	 *
	 * @param array<string, mixed> $data   Data.
	 * @param int                  $status Status.
	 */
	private static function json( array $data, int $status ): \WP_REST_Response {
		$response = new \WP_REST_Response( $data, $status );
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}
}
