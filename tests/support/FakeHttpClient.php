<?php
/**
 * Scripted HTTP client.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use DonateCZ\Http\HttpClient;
use DonateCZ\Http\HttpError;
use DonateCZ\Http\HttpResponse;

/**
 * Returns queued responses and records the requests.
 */
final class FakeHttpClient implements HttpClient {

	/** @var list<HttpResponse|HttpError> */
	public array $queue = array();

	/** @var list<array{method: string, url: string, headers: array<string, string>, body: string}> */
	public array $requests = array();

	/**
	 * Answers requests when the queue is empty (responses that depend on the request body).
	 *
	 * @var (\Closure(string): HttpResponse)|null
	 */
	public ?\Closure $responder = null;

	/**
	 * Queues a JSON response.
	 *
	 * @param array<string, mixed> $body   Body.
	 * @param int                  $status Status.
	 */
	public function reply( array $body, int $status = 200 ): self {
		$this->queue[] = new HttpResponse( $status, (string) json_encode( $body ) );
		return $this;
	}

	/**
	 * Queues a transport failure.
	 */
	public function fail(): self {
		$this->queue[] = new HttpError( 'timeout' );
		return $this;
	}

	public function request( string $method, string $url, array $headers = array(), string $body = '', int $timeout = 20 ): HttpResponse {
		$this->requests[] = array(
			'method'  => $method,
			'url'     => $url,
			'headers' => $headers,
			'body'    => $body,
		);
		$next             = array_shift( $this->queue );
		if ( null === $next && null !== $this->responder ) {
			return ( $this->responder )( $body );
		}
		if ( null === $next ) {
			throw new \LogicException( 'No scripted response for ' . $method . ' ' . $url );
		}
		if ( $next instanceof HttpError ) {
			throw $next;
		}
		return $next;
	}

	/**
	 * Decoded form body of a request.
	 *
	 * @param int $index Request index.
	 * @return array<mixed>
	 */
	public function form( int $index ): array {
		parse_str( $this->requests[ $index ]['body'], $out );
		return $out;
	}
}
