<?php
/**
 * Simulated payment page of the mock gateway (development only).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Frontend;

use DonateCZ\Payments\Gateways\MockGateway;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Repositories\DonationStore;

defined( 'ABSPATH' ) || exit;

/**
 * Lets a developer choose "paid", "failed" or "cancelled". The choice is
 * delivered as a signed notification through MockGateway::handle_webhook(),
 * i.e. the same verification path a real gateway notification takes.
 *
 * Registered only when the mock gateway is enabled (WP_DEBUG or
 * DCZ_ENABLE_MOCK_GATEWAY) and refused in live mode.
 */
final class MockCheckout {

	public const QUERY_VAR = 'dcz_mock_checkout';

	/**
	 * Constructor.
	 *
	 * @param MockGateway      $gateway   Mock gateway.
	 * @param DonationStore    $store     Donations.
	 * @param PaymentProcessor $processor Processor.
	 */
	public function __construct(
		private MockGateway $gateway,
		private DonationStore $store,
		private PaymentProcessor $processor,
	) {
	}

	/**
	 * URL of the simulated payment page.
	 */
	public static function url(): string {
		return add_query_arg( self::QUERY_VAR, '1', home_url( '/' ) );
	}

	/**
	 * Hooks.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'maybe_render' ), 0 );
	}

	/**
	 * Renders the page or handles the choice.
	 */
	public function maybe_render(): void {
		// phpcs:disable WordPress.Security.NonceVerification -- The request is authorized by the HMAC signature of the donation ID.
		if ( ! isset( $_GET[ self::QUERY_VAR ] ) ) {
			return;
		}
		$public_id = isset( $_REQUEST['donation'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['donation'] ) ) : '';
		$signature = isset( $_REQUEST['sig'] ) ? sanitize_text_field( wp_unslash( (string) $_REQUEST['sig'] ) ) : '';
		$choice    = isset( $_POST['result'] ) ? sanitize_key( wp_unslash( (string) $_POST['result'] ) ) : '';
		$method    = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) : 'get';
		// phpcs:enable

		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Frame-Options: DENY' );
		header( 'Referrer-Policy: no-referrer' );

		$donation = $this->store->find_donation( $public_id );
		if ( ! $this->gateway->is_configured() || null === $donation || '' === $signature || ! hash_equals( $this->gateway->sign( $public_id ), $signature ) ) {
			wp_die( esc_html__( 'This payment link is not valid.', 'donate-cz' ), '', array( 'response' => 403 ) );
		}

		if ( 'post' === $method && in_array( $choice, array( 'paid', 'failed', 'cancelled' ), true ) ) {
			$this->deliver( $public_id, $choice );
			$return = add_query_arg( 'donation', $public_id, rest_url( 'donate-cz/v1/return/' . MockGateway::ID ) );
			if ( 'cancelled' === $choice ) {
				$return = add_query_arg( 'cancelled', '1', $return );
			}
			wp_safe_redirect( $return );
			exit;
		}

		$this->render( $public_id, $signature, $donation->charged_amount()->format() );
		exit;
	}

	/**
	 * Delivers a signed notification through the gateway's verification.
	 *
	 * @param string $public_id Donation public ID.
	 * @param string $status    paid|failed|cancelled.
	 */
	public function deliver( string $public_id, string $status ): string {
		$donation = $this->store->find_donation( $public_id );
		if ( null === $donation ) {
			return PaymentProcessor::ERROR;
		}
		$body    = (string) wp_json_encode(
			array(
				'event_id'   => 'evt_' . bin2hex( random_bytes( 12 ) ),
				'status'     => $status,
				'donation'   => $public_id,
				'payment_id' => $donation->gateway_payment_id ?? $this->gateway->payment_id( $public_id ),
				'amount'     => $donation->charged_amount()->amount,
				'currency'   => $donation->amount->currency,
				'mode'       => $donation->mode->value,
			)
		);
		$request = new \WP_REST_Request( 'POST', '/donate-cz/v1/webhook/' . MockGateway::ID );
		$request->set_body( $body );
		$request->set_header( MockGateway::SIGNATURE_HEADER, $this->gateway->sign( $body ) );

		$result = PaymentProcessor::ERROR;
		foreach ( $this->gateway->handle_webhook( $request ) as $event ) {
			$result = $this->processor->process( $event );
		}
		return $result;
	}

	/**
	 * Prints the page.
	 *
	 * @param string $public_id Donation.
	 * @param string $signature Signature.
	 * @param string $amount    Formatted amount.
	 */
	private function render( string $public_id, string $signature, string $amount ): void {
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php esc_html_e( 'Test payment', 'donate-cz' ); ?></title>
<style>body{font-family:system-ui,sans-serif;max-width:32rem;margin:3rem auto;padding:0 1rem;line-height:1.5}button{font:inherit;min-height:44px;padding:.5rem 1rem;margin:.25rem .25rem .25rem 0;cursor:pointer}.dcz-mock-note{background:#fff3cd;padding:.75rem;border-radius:4px}</style>
</head>
<body>
<h1><?php esc_html_e( 'Test payment', 'donate-cz' ); ?></h1>
<p class="dcz-mock-note"><?php esc_html_e( 'This is the development test gateway. No money is charged.', 'donate-cz' ); ?></p>
<p>
		<?php
		/* translators: %s: amount, e.g. "500 Kč". */
		echo esc_html( sprintf( __( 'Amount: %s', 'donate-cz' ), $amount ) );
		?>
</p>
<form method="post" action="<?php echo esc_url( add_query_arg( self::QUERY_VAR, '1', home_url( '/' ) ) ); ?>">
<input type="hidden" name="donation" value="<?php echo esc_attr( $public_id ); ?>">
<input type="hidden" name="sig" value="<?php echo esc_attr( $signature ); ?>">
<button type="submit" name="result" value="paid"><?php esc_html_e( 'Simulate successful payment', 'donate-cz' ); ?></button>
<button type="submit" name="result" value="failed"><?php esc_html_e( 'Simulate failed payment', 'donate-cz' ); ?></button>
<button type="submit" name="result" value="cancelled"><?php esc_html_e( 'Cancel payment', 'donate-cz' ); ?></button>
</form>
</body>
</html>
		<?php
	}
}
