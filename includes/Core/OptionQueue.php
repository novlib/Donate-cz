<?php
/**
 * Small queue in a non-autoloaded option.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * A bounded list of items in one option, changed only under a lock so two
 * requests cannot overwrite each other's items. It does not need the
 * plugin's own tables, so it also works in safe mode (spec 22.1).
 *
 * Every item is an array with a unique string "id". Processing copies the
 * items, works without holding the lock and then applies the results
 * under the lock again, so new items pushed meanwhile are kept.
 */
final class OptionQueue {

	/**
	 * Constructor.
	 *
	 * @param OptionStore            $options Options.
	 * @param string                 $option  Option name.
	 * @param \Closure(string): Lock $lock    Lock factory.
	 * @param int                    $max     Maximum number of items.
	 */
	public function __construct(
		private OptionStore $options,
		private string $option,
		private \Closure $lock,
		private int $max
	) {
	}

	/**
	 * Items in order of arrival.
	 *
	 * @return list<array<string, mixed>>
	 */
	public function items(): array {
		$items = $this->options->get( $this->option, array() );
		if ( ! is_array( $items ) ) {
			return array();
		}
		$out = array();
		foreach ( $items as $item ) {
			if ( is_array( $item ) && isset( $item['id'] ) && is_string( $item['id'] ) ) {
				$out[] = $item;
			}
		}
		return $out;
	}

	/**
	 * Number of items.
	 */
	public function count(): int {
		return count( $this->items() );
	}

	/**
	 * Adds an item; an item with the same id is not added twice.
	 *
	 * @param array<string, mixed> $item Item with an "id".
	 * @return bool False when the queue is full or locked.
	 */
	public function push( array $item ): bool {
		return $this->locked(
			function () use ( $item ): bool {
				$items = $this->items();
				foreach ( $items as $existing ) {
					if ( $existing['id'] === $item['id'] ) {
						return true;
					}
				}
				if ( count( $items ) >= $this->max ) {
					return false;
				}
				$items[] = $item;
				$this->save( $items );
				return true;
			}
		);
	}

	/**
	 * Processes up to $limit items. The handler returns null to remove the
	 * item or an array to keep it (for example with a new attempt count).
	 *
	 * @param \Closure(array<string, mixed>): ?array<string, mixed> $handler Handler.
	 * @param int                                                   $limit   Maximum items.
	 * @return int Items handled.
	 */
	public function process( \Closure $handler, int $limit ): int {
		$results = array();
		foreach ( array_slice( $this->items(), 0, max( 0, $limit ) ) as $item ) {
			$results[ (string) $item['id'] ] = $handler( $item );
		}
		if ( array() === $results ) {
			return 0;
		}
		$this->locked(
			function () use ( $results ): bool {
				$items = array();
				foreach ( $this->items() as $item ) {
					if ( ! array_key_exists( $item['id'], $results ) ) {
						$items[] = $item;
					} elseif ( is_array( $results[ $item['id'] ] ) ) {
						$items[] = array( 'id' => $item['id'] ) + $results[ $item['id'] ];
					}
				}
				$this->save( $items );
				return true;
			}
		);
		return count( $results );
	}

	/**
	 * Deletes the queue.
	 */
	public function clear(): void {
		$this->options->delete( $this->option );
	}

	/**
	 * Saves items, deleting the option when empty.
	 *
	 * @param list<array<string, mixed>> $items Items.
	 */
	private function save( array $items ): void {
		if ( array() === $items ) {
			$this->options->delete( $this->option );
			return;
		}
		$this->options->set( $this->option, $items, false );
	}

	/**
	 * Runs a callback under the queue's lock.
	 *
	 * @param \Closure(): bool $callback Callback.
	 */
	private function locked( \Closure $callback ): bool {
		$lock = ( $this->lock )( $this->option );
		if ( ! $lock->acquire() ) {
			return false;
		}
		try {
			return $callback();
		} finally {
			$lock->release();
		}
	}
}
