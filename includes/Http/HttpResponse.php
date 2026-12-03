<?php
/**
 * HTTP response.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Status, headers and body of a response.
 */
final class HttpResponse {

	/**
	 * Constructor.
	 *
	 * @param int                   $status  HTTP status.
	 * @param string                $body    Raw body.
	 * @param array<string, string> $headers Lower-case header names.
	 */
	public function __construct(
		public readonly int $status,
		public readonly string $body,
		public readonly array $headers = array(),
	) {
	}

	/**
	 * Whether the status is 2xx.
	 */
	public function ok(): bool {
		return $this->status >= 200 && $this->status < 300;
	}

	/**
	 * Body decoded as a JSON object (empty array for anything else).
	 *
	 * @return array<string, mixed>
	 */
	public function json(): array {
		$data = json_decode( $this->body, true, 64 );
		return is_array( $data ) && ! array_is_list( $data ) ? $data : array();
	}
}
