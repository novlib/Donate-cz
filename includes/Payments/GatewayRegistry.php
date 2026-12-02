<?php
/**
 * Registry of available gateways.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Payments;

defined( 'ABSPATH' ) || exit;

/**
 * Holds gateway adapters by ID.
 */
final class GatewayRegistry {

	/**
	 * Gateways by ID.
	 *
	 * @var array<string, GatewayInterface>
	 */
	private array $gateways = array();

	/**
	 * Adds a gateway. IDs are lowercase identifiers used in webhook URLs.
	 *
	 * @param GatewayInterface $gateway Adapter.
	 * @throws \InvalidArgumentException When the ID is invalid or already taken.
	 */
	public function register( GatewayInterface $gateway ): void {
		$id = $gateway->id();
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{1,31}$/', $id ) ) {
			throw new \InvalidArgumentException( 'Invalid gateway ID.' );
		}
		if ( isset( $this->gateways[ $id ] ) ) {
			throw new \InvalidArgumentException( 'Gateway ID already registered.' );
		}
		$this->gateways[ $id ] = $gateway;
	}

	/**
	 * Gateway by ID.
	 *
	 * @param string $id Gateway ID.
	 */
	public function get( string $id ): ?GatewayInterface {
		return $this->gateways[ $id ] ?? null;
	}

	/**
	 * All registered gateways.
	 *
	 * @return array<string, GatewayInterface>
	 */
	public function all(): array {
		return $this->gateways;
	}

	/**
	 * Gateways whose credentials are complete for the current mode.
	 *
	 * @return array<string, GatewayInterface>
	 */
	public function configured(): array {
		return array_filter( $this->gateways, static fn( GatewayInterface $g ): bool => $g->is_configured() );
	}
}
