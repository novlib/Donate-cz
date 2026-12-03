<?php
/**
 * Result of starting a payment.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * Redirect, inline data, bank transfer instructions or an error.
 */
final class PaymentResult {

	public const REDIRECT = 'redirect';
	public const INLINE   = 'inline';
	public const TRANSFER = 'transfer';
	public const ERROR    = 'error';
	public const STARTED  = 'started';

	/**
	 * Constructor.
	 *
	 * @param string               $kind               Result kind.
	 * @param string               $redirect_url       Gateway URL for redirects.
	 * @param array<string, mixed> $data               Inline or transfer data for the browser.
	 * @param string|null          $gateway_payment_id Payment ID at the gateway.
	 * @param string               $error_code         Machine error code.
	 * @param string               $error_message      Safe, translated message for the donor.
	 * @param string|null          $gateway_subscription_id Subscription ID at the gateway (monthly donations).
	 */
	private function __construct(
		public readonly string $kind,
		public readonly string $redirect_url = '',
		public readonly array $data = array(),
		public readonly ?string $gateway_payment_id = null,
		public readonly string $error_code = '',
		public readonly string $error_message = '',
		public readonly ?string $gateway_subscription_id = null,
	) {
	}

	/**
	 * Redirect the donor to the gateway.
	 *
	 * @param string      $url                Gateway URL (HTTPS).
	 * @param string|null $gateway_payment_id      Payment ID at the gateway.
	 * @param string|null $gateway_subscription_id Subscription ID at the gateway, when known now.
	 */
	public static function redirect( string $url, ?string $gateway_payment_id = null, ?string $gateway_subscription_id = null ): self {
		return new self( self::REDIRECT, $url, array(), $gateway_payment_id, '', '', $gateway_subscription_id );
	}

	/**
	 * A payment started without the donor (merchant-initiated renewal); its
	 * result arrives as a notification or status query.
	 *
	 * @param string $gateway_payment_id Payment ID at the gateway.
	 */
	public static function started( string $gateway_payment_id ): self {
		return new self( self::STARTED, '', array(), $gateway_payment_id );
	}

	/**
	 * Render an inline payment element.
	 *
	 * @param array<string, mixed> $data               Public data for the browser (never secrets).
	 * @param string|null          $gateway_payment_id Payment ID at the gateway.
	 */
	public static function inline( array $data, ?string $gateway_payment_id = null ): self {
		return new self( self::INLINE, '', $data, $gateway_payment_id );
	}

	/**
	 * Show bank transfer instructions.
	 *
	 * @param array<string, mixed> $data Account, VS, amount, QR.
	 */
	public static function transfer( array $data ): self {
		return new self( self::TRANSFER, '', $data );
	}

	/**
	 * The payment could not be started.
	 *
	 * @param string $code    Machine code for the log.
	 * @param string $message Safe message for the donor.
	 */
	public static function error( string $code, string $message ): self {
		return new self( self::ERROR, '', array(), null, $code, $message );
	}

	/**
	 * Whether the payment could not be started.
	 */
	public function is_error(): bool {
		return self::ERROR === $this->kind;
	}
}
