<?php
/**
 * HTTP client over the WordPress HTTP API.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Http;

defined( 'ABSPATH' ) || exit;

/**
 * Uses wp_safe_remote_request(): TLS verification on, no redirects, private
 * and local addresses refused (SSRF protection, spec 23.1).
 */
final class WpHttpClient implements HttpClient {

	/**
	 * Sends a request.
	 *
	 * @param string                $method  HTTP method.
	 * @param string                $url     Absolute https URL.
	 * @param array<string, string> $headers Request headers.
	 * @param string                $body    Raw body.
	 * @param int                   $timeout Seconds.
	 * @throws HttpError On transport failures or non-https URLs.
	 */
	public function request( string $method, string $url, array $headers = array(), string $body = '', int $timeout = 20 ): HttpResponse {
		if ( ! str_starts_with( $url, 'https://' ) ) {
			throw new HttpError( 'Only https URLs are allowed.' );
		}
		$args = array(
			'method'      => $method,
			'headers'     => $headers,
			'timeout'     => $timeout,
			'redirection' => 0,
			'sslverify'   => true,
			'user-agent'  => 'DonateCZ/' . ( defined( 'DCZ_VERSION' ) ? DCZ_VERSION : '0' ) . '; WordPress',
		);
		if ( '' !== $body ) {
			$args['body'] = $body;
		}

		$response = wp_safe_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			throw new HttpError( 'HTTP request failed: ' . $response->get_error_code() );
		}

		$raw     = wp_remote_retrieve_headers( $response );
		$raw     = is_array( $raw ) ? $raw : $raw->getAll();
		$headers = array();
		foreach ( $raw as $name => $value ) {
			$headers[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		}
		return new HttpResponse( (int) wp_remote_retrieve_response_code( $response ), (string) wp_remote_retrieve_body( $response ), $headers );
	}
}
