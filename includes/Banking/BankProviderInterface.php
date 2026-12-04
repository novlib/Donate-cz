<?php
/**
 * Source of bank movements.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads new movements and returns them normalized (spec 7.10).
 * First implementation: Fio banka API (FioApiProvider).
 */
interface BankProviderInterface {

	/**
	 * Provider ID stored with each movement.
	 */
	public function id(): string;

	/**
	 * Whether the provider has what it needs (token, account).
	 */
	public function is_configured(): bool;

	/**
	 * New movements since the last download (incoming only).
	 *
	 * @param \Closure(list<BankTransaction>): void $store Saves the movements; throws when they could not be saved.
	 * @throws BankProviderError When the bank refused or could not be reached.
	 */
	public function fetch( \Closure $store ): int;
}
