<?php
/**
 * Scalar request parameters.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Rest;

defined( 'ABSPATH' ) || exit;

/**
 * Reads one request parameter as a scalar. A query such as ?donation[]=x
 * gives an array; casting it would raise a warning and yield "Array", so
 * anything that is not a scalar reads as empty.
 */
final class Param {

	/**
	 * A parameter as a string ('' when missing or not a scalar).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @param string                                 $name    Parameter.
	 */
	public static function text( \WP_REST_Request $request, string $name ): string {
		$value = $request->get_param( $name );
		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * A parameter as an integer (0 when missing or not a scalar).
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request Request.
	 * @param string                                 $name    Parameter.
	 */
	public static function int( \WP_REST_Request $request, string $name ): int {
		$value = $request->get_param( $name );
		return is_scalar( $value ) ? (int) $value : 0;
	}
}
