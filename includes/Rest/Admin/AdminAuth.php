<?php
/**
 * Access check of the administration REST routes.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Rest\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Every administration route needs a logged-in user with the capability and
 * a valid REST nonce (X-WP-Nonce, action wp_rest). The nonce is required even
 * when WordPress authenticated the request otherwise (application password),
 * so the routes serve only the plugin's own screens (spec M11, 23.1).
 */
final class AdminAuth {

	public const ROUTE_NAMESPACE = 'donate-cz/v1';

	/**
	 * Route prefix of every administration route.
	 */
	public const PREFIX = '/admin';

	/**
	 * Permission callback for a capability.
	 *
	 * @param string $capability Capability.
	 * @return \Closure(\WP_REST_Request<array<string, mixed>>): bool
	 */
	public static function requires( string $capability ): \Closure {
		return static fn( \WP_REST_Request $request ): bool => self::allowed( $request, $capability );
	}

	/**
	 * The request carries a valid REST nonce and the user has the capability.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request    Request.
	 * @param string                                 $capability Capability.
	 */
	public static function allowed( \WP_REST_Request $request, string $capability ): bool {
		$nonce = $request->get_header( 'X-WP-Nonce' );
		if ( ! is_string( $nonce ) || '' === $nonce || false === wp_verify_nonce( $nonce, 'wp_rest' ) ) {
			return false;
		}
		return get_current_user_id() > 0 && current_user_can( $capability );
	}
}
