<?php
/**
 * Releases from the GitHub API.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Updates;

use DonateCZ\Core\OptionStore;
use DonateCZ\Http\HttpClient;
use DonateCZ\Http\HttpError;
use DonateCZ\Http\HttpResponse;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the plugin's GitHub Releases (spec 22.3).
 *
 * - One request lists the releases; the parsed result is kept for 12 hours
 *   and the next check sends If-None-Match with the stored ETag.
 * - When GitHub reports the rate limit (403 or 429), no request is made
 *   before the reset time it gives.
 * - Only HTTPS and the hosts in ALLOWED_HOSTS. Redirects are followed by
 *   hand (at most 3) and checked against the list.
 * - DCZ_GITHUB_TOKEN (for a private repository) is sent only to
 *   api.github.com and never stored or logged; a redirect to another host
 *   drops the Authorization header.
 * - Nothing about the site or its donors is sent.
 */
final class ReleaseSource {

	public const REPOSITORY = 'novlib/Donate-cz';

	public const API = 'https://api.github.com/repos/' . self::REPOSITORY . '/releases';

	public const SLUG = 'donate-cz';

	public const OPTION = 'dcz_updater_cache';

	public const TTL = 12 * HOUR_IN_SECONDS;

	public const ERROR_TTL = HOUR_IN_SECONDS;

	public const MAX_PACKAGE = 20 * 1024 * 1024;

	/**
	 * Hosts the updater may talk to, only those a download of this
	 * repository needs (OPEN-QUESTIONS 142, approved 5. 12. 2026): the API,
	 * where every download starts, and the hosts it redirects to
	 * (release-assets.githubusercontent.com, checked 4. 12. 2026; earlier
	 * objects.githubusercontent.com, named in spec 22.3). github.com is only
	 * linked to, never fetched.
	 */
	public const ALLOWED_HOSTS = array( 'api.github.com', 'objects.githubusercontent.com', 'release-assets.githubusercontent.com' );

	/**
	 * Constructor.
	 *
	 * @param HttpClient         $http    HTTP client (no automatic redirects).
	 * @param OptionStore        $options Cache.
	 * @param \Closure(): string $token GitHub token ('' = none).
	 * @param \Closure(): int    $clock Unix time.
	 */
	public function __construct(
		private HttpClient $http,
		private OptionStore $options,
		private \Closure $token,
		private \Closure $clock
	) {
	}

	/**
	 * Newest release, from the cache when it is fresh.
	 *
	 * @param bool $beta Include pre-releases.
	 * @return array{version: string, tag: string, prerelease: bool, html_url: string, published_at: string, body: string, security: bool, zip: string, zip_digest: ?string, sig: string, sha256: string}|null
	 * @throws HttpError When GitHub cannot be reached or answers unexpectedly (and nothing is cached).
	 */
	public function latest( bool $beta ): ?array {
		$best = null;
		foreach ( $this->releases() as $release ) {
			if ( $release['prerelease'] && ! $beta ) {
				continue;
			}
			if ( null === $best || version_compare( $release['version'], $best['version'], '>' ) ) {
				$best = $release;
			}
		}
		return $best;
	}

	/**
	 * Cached release, without any request (for notices).
	 *
	 * @param bool $beta Include pre-releases.
	 * @return array{version: string, tag: string, prerelease: bool, html_url: string, published_at: string, body: string, security: bool, zip: string, zip_digest: ?string, sig: string, sha256: string}|null
	 */
	public function cached( bool $beta ): ?array {
		$best = null;
		foreach ( $this->cache()['releases'] as $release ) {
			if ( ( ! $release['prerelease'] || $beta ) && ( null === $best || version_compare( $release['version'], $best['version'], '>' ) ) ) {
				$best = $release;
			}
		}
		return $best;
	}

	/**
	 * Forgets the cache (after an update).
	 */
	public function clear(): void {
		$this->options->delete( self::OPTION );
	}

	/**
	 * Valid releases, refreshed when the cache is old.
	 *
	 * @return list<array{version: string, tag: string, prerelease: bool, html_url: string, published_at: string, body: string, security: bool, zip: string, zip_digest: ?string, sig: string, sha256: string}>
	 * @throws HttpError When GitHub cannot be reached.
	 */
	private function releases(): array {
		$cache = $this->cache();
		$now   = ( $this->clock )();
		if ( $now < $cache['next_check'] ) {
			return $cache['releases'];
		}
		$headers = array( 'Accept' => 'application/vnd.github+json' );
		if ( '' !== $cache['etag'] ) {
			$headers['If-None-Match'] = $cache['etag'];
		}
		try {
			$response = $this->get( self::API . '?per_page=30', $headers );
		} catch ( HttpError $e ) {
			$this->save( $cache['releases'], $cache['etag'], $now + self::ERROR_TTL );
			throw $e;
		}
		if ( 304 === $response->status ) {
			$this->save( $cache['releases'], $cache['etag'], $now + self::TTL );
			return $cache['releases'];
		}
		if ( 403 === $response->status || 429 === $response->status ) {
			$this->save( $cache['releases'], $cache['etag'], self::retry_time( $response, $now ) );
			throw new HttpError( 'GitHub rate limit reached.' );
		}
		$data = 200 === $response->status ? json_decode( $response->body, true ) : null;
		if ( ! is_array( $data ) || ! array_is_list( $data ) ) {
			$this->save( $cache['releases'], $cache['etag'], $now + self::ERROR_TTL );
			throw new HttpError( 'GitHub returned HTTP ' . $response->status . '.' );
		}
		$releases = array();
		foreach ( $data as $item ) {
			$release = is_array( $item ) ? self::parse( $item ) : null;
			if ( null !== $release ) {
				$releases[] = $release;
			}
		}
		$etag  = $response->headers['etag'] ?? '';
		$valid = 1 === preg_match( '/^(W\/)?"[\x21\x23-\x7E]{1,200}"$/D', $etag );
		$this->save( $releases, $valid ? $etag : '', $now + self::TTL );
		return $releases;
	}

	/**
	 * Downloads a release asset through the API (works for public and private repositories).
	 *
	 * @param string $url Asset API URL.
	 * @param int    $max Maximum size in bytes.
	 * @throws HttpError When the download fails or is too large.
	 */
	public function download( string $url, int $max = self::MAX_PACKAGE ): string {
		if ( 1 !== preg_match( '#^' . preg_quote( self::API, '#' ) . '/assets/\d{1,20}$#D', $url ) ) {
			throw new HttpError( 'Unexpected asset URL.' );
		}
		$response = $this->get( $url, array( 'Accept' => 'application/octet-stream' ), 120 );
		if ( 200 !== $response->status ) {
			throw new HttpError( 'Download failed with HTTP ' . $response->status . '.' );
		}
		if ( strlen( $response->body ) > $max ) {
			throw new HttpError( 'The download is too large.' );
		}
		return $response->body;
	}

	/**
	 * GET with manual, checked redirects.
	 *
	 * @param string                $url     URL.
	 * @param array<string, string> $headers Headers.
	 * @param int                   $timeout Timeout in seconds.
	 * @throws HttpError On a forbidden host or too many redirects.
	 */
	private function get( string $url, array $headers, int $timeout = 15 ): HttpResponse {
		// TODO(donate-cz): confirm that this API version stays supported (OPEN-QUESTIONS 144c).
		$headers['X-GitHub-Api-Version'] = '2022-11-28';
		for ( $hop = 0; $hop <= 3; $hop++ ) {
			$host = self::allowed_host( $url );
			if ( null === $host ) {
				throw new HttpError( 'Host not allowed for updates.' );
			}
			$send  = $headers;
			$token = ( $this->token )();
			if ( 'api.github.com' === $host && '' !== $token ) {
				$send['Authorization'] = 'Bearer ' . $token;
			}
			if ( 'api.github.com' !== $host ) {
				// Signed storage URLs reject API headers; they never get the token.
				unset( $send['X-GitHub-Api-Version'], $send['If-None-Match'] );
			}
			$response = $this->http->request( 'GET', $url, $send, '', $timeout );
			if ( ! in_array( $response->status, array( 301, 302, 303, 307, 308 ), true ) ) {
				return $response;
			}
			$url = (string) ( $response->headers['location'] ?? '' );
		}
		throw new HttpError( 'Too many redirects.' );
	}

	/**
	 * Host of an allowed HTTPS URL, or null.
	 *
	 * @param string $url URL.
	 */
	public static function allowed_host( string $url ): ?string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['port'] ) ) {
			return null;
		}
		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		return in_array( $host, self::ALLOWED_HOSTS, true ) ? $host : null;
	}

	/**
	 * When to ask again after a rate limit answer.
	 *
	 * @param HttpResponse $response Response.
	 * @param int          $now      Unix time.
	 */
	private static function retry_time( HttpResponse $response, int $now ): int {
		$retry = $response->headers['retry-after'] ?? '';
		if ( ctype_digit( $retry ) ) {
			return $now + min( 86400, max( 60, (int) $retry ) );
		}
		$reset = $response->headers['x-ratelimit-reset'] ?? '';
		if ( ctype_digit( $reset ) && (int) $reset > $now ) {
			return min( $now + 86400, (int) $reset + 60 );
		}
		return $now + self::ERROR_TTL;
	}

	/**
	 * A usable release: not a draft, a vX.Y.Z[-pre] tag and the three
	 * uploaded assets donate-cz-X.Y.Z.zip, .zip.sig and .zip.sha256.
	 *
	 * @param array<mixed> $data Release from the API.
	 * @return array{version: string, tag: string, prerelease: bool, html_url: string, published_at: string, body: string, security: bool, zip: string, zip_digest: ?string, sig: string, sha256: string}|null
	 */
	public static function parse( array $data ): ?array {
		if ( false !== ( $data['draft'] ?? true ) ) {
			return null;
		}
		$tag = is_string( $data['tag_name'] ?? null ) ? $data['tag_name'] : '';
		if ( 1 !== preg_match( '/^v((?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)(?:-[0-9A-Za-z.-]{1,40})?)$/D', $tag, $m ) ) {
			return null;
		}
		$version    = $m[1];
		$prerelease = str_contains( $version, '-' ) || true === ( $data['prerelease'] ?? false );
		$zip_name   = self::SLUG . '-' . $version . '.zip';
		$assets     = array();
		foreach ( is_array( $data['assets'] ?? null ) ? $data['assets'] : array() as $asset ) {
			if ( ! is_array( $asset ) || 'uploaded' !== ( $asset['state'] ?? '' ) || ! is_string( $asset['name'] ?? null ) || ! is_string( $asset['url'] ?? null ) ) {
				continue;
			}
			if ( 1 !== preg_match( '#^' . preg_quote( self::API, '#' ) . '/assets/\d{1,20}$#D', $asset['url'] ) ) {
				continue;
			}
			$assets[ $asset['name'] ] = array(
				'url'    => $asset['url'],
				'digest' => is_string( $asset['digest'] ?? null ) ? $asset['digest'] : null,
			);
		}
		foreach ( array( $zip_name, $zip_name . '.sig', $zip_name . '.sha256' ) as $needed ) {
			if ( ! isset( $assets[ $needed ] ) ) {
				return null;
			}
		}
		$html_url = is_string( $data['html_url'] ?? null ) && str_starts_with( $data['html_url'], 'https://github.com/' . self::REPOSITORY . '/' ) ? $data['html_url'] : 'https://github.com/' . self::REPOSITORY . '/releases';
		$time     = is_string( $data['published_at'] ?? null ) ? strtotime( $data['published_at'] ) : false;
		$body     = is_string( $data['body'] ?? null ) ? mb_substr( $data['body'], 0, 20000 ) : '';
		return array(
			'version'      => $version,
			'tag'          => $tag,
			'prerelease'   => $prerelease,
			'html_url'     => $html_url,
			'published_at' => false === $time ? '' : gmdate( 'Y-m-d H:i:s', $time ),
			'body'         => $body,
			// Security releases carry a "### Security" section in their notes (spec 23.10).
			'security'     => 1 === preg_match( '/^#{2,3}\s*Security\b/mi', $body ),
			'zip'          => $assets[ $zip_name ]['url'],
			'zip_digest'   => $assets[ $zip_name ]['digest'],
			'sig'          => $assets[ $zip_name . '.sig' ]['url'],
			'sha256'       => $assets[ $zip_name . '.sha256' ]['url'],
		);
	}

	/**
	 * Stored cache.
	 *
	 * @return array{releases: list<array{version: string, tag: string, prerelease: bool, html_url: string, published_at: string, body: string, security: bool, zip: string, zip_digest: ?string, sig: string, sha256: string}>, etag: string, next_check: int}
	 */
	private function cache(): array {
		$cache    = $this->options->get( self::OPTION, null );
		$releases = array();
		if ( is_array( $cache ) && is_array( $cache['releases'] ?? null ) ) {
			foreach ( $cache['releases'] as $release ) {
				if ( is_array( $release ) && isset( $release['version'], $release['zip'], $release['sig'], $release['sha256'] ) ) {
					$releases[] = $release;
				}
			}
		}
		return array(
			'releases'   => $releases,
			'etag'       => is_array( $cache ) && is_string( $cache['etag'] ?? null ) ? $cache['etag'] : '',
			'next_check' => is_array( $cache ) ? (int) ( $cache['next_check'] ?? 0 ) : 0,
		);
	}

	/**
	 * Saves the cache.
	 *
	 * @param list<array<string, mixed>> $releases   Releases.
	 * @param string                     $etag       ETag.
	 * @param int                        $next_check Next request time.
	 */
	private function save( array $releases, string $etag, int $next_check ): void {
		$this->options->set(
			self::OPTION,
			array(
				'releases'   => $releases,
				'etag'       => $etag,
				'next_check' => $next_check,
			),
			false
		);
	}
}
