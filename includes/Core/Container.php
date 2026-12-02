<?php
/**
 * Minimal service container.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Lazily created shared services, keyed by class name.
 */
final class Container {

	/**
	 * Factories by service ID.
	 *
	 * @var array<string, \Closure(Container): object>
	 */
	private array $factories = array();

	/**
	 * Created services.
	 *
	 * @var array<string, object>
	 */
	private array $instances = array();

	/**
	 * Registers a factory (replacing an earlier one and its instance).
	 *
	 * @param string                      $id      Service ID (class name).
	 * @param \Closure(Container): object $factory Factory.
	 */
	public function set( string $id, \Closure $factory ): void {
		$this->factories[ $id ] = $factory;
		unset( $this->instances[ $id ] );
	}

	/**
	 * Whether a service is registered.
	 *
	 * @param string $id Service ID.
	 */
	public function has( string $id ): bool {
		return isset( $this->factories[ $id ] );
	}

	/**
	 * Returns the shared instance of a service.
	 *
	 * @template T of object
	 * @param class-string<T> $id Service ID.
	 * @return T
	 * @throws \LogicException When the service is unknown or has the wrong type.
	 */
	public function get( string $id ): object {
		if ( ! isset( $this->instances[ $id ] ) ) {
			if ( ! isset( $this->factories[ $id ] ) ) {
				throw new \LogicException( sprintf( 'Unknown service %s.', $id ) );
			}
			$this->instances[ $id ] = ( $this->factories[ $id ] )( $this );
		}
		$service = $this->instances[ $id ];
		if ( ! $service instanceof $id ) {
			throw new \LogicException( sprintf( 'Service %s has the wrong type.', $id ) );
		}
		return $service;
	}
}
