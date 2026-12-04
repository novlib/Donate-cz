<?php
/**
 * Payment method routing (spec 4).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

use DonateCZ\Core\OptionStore;
use DonateCZ\Domain\PaymentMethod;

use DonateCZ\Security\CardGuard;

defined( 'ABSPATH' ) || exit;

/**
 * Maps each method group to the gateway that serves it, with its limits and
 * fees. Stored in the option "dcz_payment_methods".
 *
 * Per method: enabled, gateway ("" = first configured gateway offering the
 * method), label, order, min and max (whole crowns, 0 = no limit), monthly
 * (allowed for monthly donations), fee_bp (basis points, 150 = 1.5 %),
 * fee_fixed (haléře).
 */
final class MethodRouting {

	public const OPTION = 'dcz_payment_methods';

	/**
	 * Per-request cache.
	 *
	 * @var array<string, array<string, mixed>>|null
	 */
	private ?array $cache = null;

	/**
	 * Constructor.
	 *
	 * @param OptionStore $options Storage.
	 */
	public function __construct( private OptionStore $options ) {
	}

	/**
	 * Default configuration of one method.
	 *
	 * @param string $method Method ID.
	 * @return array<string, mixed>
	 */
	public static function default_entry( string $method ): array {
		return array(
			'enabled'   => PaymentMethod::GATEWAY !== $method,
			'gateway'   => '',
			'label'     => '',
			'order'     => (int) array_search( $method, PaymentMethod::ids(), true ),
			'min'       => 0,
			'max'       => 0,
			'monthly'   => true,
			'fee_bp'    => 0,
			'fee_fixed' => 0,
		);
	}

	/**
	 * Configuration of all methods (defaults merged in).
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function all(): array {
		if ( null === $this->cache ) {
			$stored      = $this->options->get( self::OPTION, array() );
			$this->cache = self::sanitize( is_array( $stored ) ? $stored : array() );
		}
		return $this->cache;
	}

	/**
	 * Saves the configuration.
	 *
	 * @param mixed $input Submitted configuration.
	 */
	public function save( mixed $input ): void {
		$this->options->set( self::OPTION, self::sanitize( $input ) );
		$this->cache = null;
	}

	/**
	 * Sanitizes a submitted configuration. Unknown methods are dropped.
	 *
	 * @param mixed $input Submitted configuration.
	 * @return array<string, array<string, mixed>>
	 */
	public static function sanitize( mixed $input ): array {
		$input = is_array( $input ) ? $input : array();
		$out   = array();
		foreach ( PaymentMethod::ids() as $method ) {
			$row = isset( $input[ $method ] ) && is_array( $input[ $method ] ) ? $input[ $method ] : array();
			$d   = self::default_entry( $method );

			$int = static fn( string $key, int $max ): int => isset( $row[ $key ] ) && is_scalar( $row[ $key ] ) && is_numeric( $row[ $key ] ) ? max( 0, min( $max, (int) $row[ $key ] ) ) : (int) $d[ $key ];

			$gateway = isset( $row['gateway'] ) && is_string( $row['gateway'] ) && 1 === preg_match( '/^[a-z][a-z0-9_]{1,31}$/', $row['gateway'] ) ? $row['gateway'] : '';
			$label   = isset( $row['label'] ) && is_scalar( $row['label'] ) ? mb_substr( trim( wp_strip_all_tags( (string) $row['label'] ) ), 0, 80 ) : '';

			$entry = array(
				'enabled'   => array_key_exists( 'enabled', $row ) ? in_array( $row['enabled'], array( true, 1, '1', 'on' ), true ) : (bool) $d['enabled'],
				'gateway'   => $gateway,
				'label'     => $label,
				'order'     => $int( 'order', 99 ),
				'min'       => $int( 'min', 10_000_000 ),
				'max'       => $int( 'max', 10_000_000 ),
				'monthly'   => array_key_exists( 'monthly', $row ) ? in_array( $row['monthly'], array( true, 1, '1', 'on' ), true ) : (bool) $d['monthly'],
				'fee_bp'    => $int( 'fee_bp', 2000 ),
				'fee_fixed' => $int( 'fee_fixed', 100_000 ),
			);
			if ( $entry['max'] > 0 && $entry['max'] < $entry['min'] ) {
				$entry['max'] = $entry['min'];
			}
			$out[ $method ] = $entry;
		}
		return $out;
	}

	/**
	 * Methods a donor can use now, in display order.
	 *
	 * A method is offered only when it is enabled and a configured gateway
	 * that supports it serves it (spec 4).
	 *
	 * @param GatewayRegistry $registry Gateways.
	 * @param bool            $monthly  Only methods usable for monthly donations.
	 * @return list<array{id: string, label: string, gateway: string, min: int, max: int, fee_bp: int, fee_fixed: int}>
	 */
	public function available( GatewayRegistry $registry, bool $monthly = false ): array {
		$methods = array();
		// Emergency switch or automatic pause (spec 23.2 point 5): no card payments.
		$cards_paused = is_array( $this->options->get( CardGuard::PAUSE_OPTION, null ) );
		foreach ( $this->all() as $id => $entry ) {
			if ( ! $entry['enabled'] || ( $monthly && ! $entry['monthly'] ) || ( $cards_paused && PaymentMethod::is_card( (string) $id ) ) ) {
				continue;
			}
			$gateway = $this->resolve_gateway( $registry, $id, (string) $entry['gateway'], $monthly );
			if ( null === $gateway ) {
				continue;
			}
			$methods[] = array(
				'id'        => $id,
				'label'     => '' !== $entry['label'] ? (string) $entry['label'] : PaymentMethod::label( $id ),
				'gateway'   => $gateway->id(),
				'min'       => (int) $entry['min'] * 100,
				'max'       => (int) $entry['max'] * 100,
				'fee_bp'    => (int) $entry['fee_bp'],
				'fee_fixed' => (int) $entry['fee_fixed'],
				'order'     => (int) $entry['order'],
			);
		}
		usort( $methods, static fn( array $a, array $b ): int => $a['order'] <=> $b['order'] );
		return array_map(
			static function ( array $m ): array {
				unset( $m['order'] );
				return $m;
			},
			$methods
		);
	}

	/**
	 * Finds the gateway for a method.
	 *
	 * @param GatewayRegistry $registry Gateways.
	 * @param string          $method   Method ID.
	 * @param string          $chosen   Gateway chosen in the settings ("" = automatic).
	 * @param bool            $monthly  Gateway must support recurring payments.
	 */
	private function resolve_gateway( GatewayRegistry $registry, string $method, string $chosen, bool $monthly ): ?GatewayInterface {
		$candidates = '' === $chosen ? $registry->configured() : array_filter( array( $registry->get( $chosen ) ) );
		foreach ( $candidates as $gateway ) {
			if ( ! $gateway->is_configured() || ! in_array( $method, $gateway->methods(), true ) ) {
				continue;
			}
			if ( $monthly && ! in_array( GatewayInterface::FEATURE_RECURRING, $gateway->features(), true ) ) {
				continue;
			}
			return $gateway;
		}
		return null;
	}
}
