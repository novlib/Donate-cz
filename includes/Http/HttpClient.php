<?php
/**
 * Outgoing HTTP requests.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Thin HTTP client used by gateway adapters (no SDKs, spec 2.3).
 *
 * Implementations never follow redirects to other hosts and never take the
 * target host from user input (SSRF, spec 23.1).
 */
interface HttpClient {

	/**
	 * Sends a request.
	 *
	 * @param string                $method  HTTP method.
	 * @param string                $url     Absolute https URL.
	 * @param array<string, string> $headers Request headers.
	 * @param string                $body    Raw body ('' for none).
	 * @param int                   $timeout Seconds.
	 * @throws HttpError On transport failures (DNS, TLS, timeout).
	 */
	public function request( string $method, string $url, array $headers = array(), string $body = '', int $timeout = 20 ): HttpResponse;
}
