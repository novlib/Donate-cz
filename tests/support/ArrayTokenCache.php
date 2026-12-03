<?php
/**
 * In-memory access token cache for tests.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use DonateCZ\Http\TokenCache;

final class ArrayTokenCache implements TokenCache {

	/** @var array<string, array{token: string, ttl: int}> */
	public array $items = array();

	public function get( string $key ): ?string {
		return $this->items[ $key ]['token'] ?? null;
	}

	public function set( string $key, string $token, int $ttl ): void {
		$this->items[ $key ] = array(
			'token' => $token,
			'ttl'   => $ttl,
		);
	}

	public function delete( string $key ): void {
		unset( $this->items[ $key ] );
	}
}
