<?php
/**
 * Result of a donation request.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Donations;

use DonateCZ\Payments\PaymentResult;

defined( 'ABSPATH' ) || exit;

/**
 * HTTP status and JSON body for the REST response. Messages are generic and
 * never echo input or gateway errors (spec 23.3).
 */
final class DonationOutcome {

	/**
	 * Constructor.
	 *
	 * @param int                  $status HTTP status.
	 * @param array<string, mixed> $body   Response body.
	 */
	private function __construct( public readonly int $status, public readonly array $body ) {
	}

	/**
	 * Error.
	 *
	 * @param int                   $status  HTTP status.
	 * @param string                $code    Machine code.
	 * @param string                $message Message for the donor.
	 * @param array<string, string> $fields  Errors by field.
	 */
	public static function error( int $status, string $code, string $message, array $fields = array() ): self {
		return new self(
			$status,
			array(
				'ok'      => false,
				'code'    => $code,
				'message' => $message,
				'fields'  => (object) $fields,
			)
		);
	}

	/**
	 * Payment started.
	 *
	 * @param string        $public_id Donation public ID.
	 * @param PaymentResult $result    Gateway result.
	 */
	public static function success( string $public_id, PaymentResult $result ): self {
		return new self(
			200,
			array(
				'ok'       => true,
				'donation' => $public_id,
				'action'   => $result->kind,
				'redirect' => $result->redirect_url,
				'data'     => (object) $result->data,
			)
		);
	}
}
