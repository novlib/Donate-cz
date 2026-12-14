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
 *   and the next check sends If-None-Match with the stored ETag. A forced
 *   check (WordPress "Check again", Tools "Check for updates now") skips
 *   the 12 hours: until 1.0.5 a release published after a check was not
 *   offered for up to 12 hours, whatever the site owner did.
 * - The last check, its error and the last signature check are kept in
 *   STATUS_OPTION for Tools, System status (no secrets, no URLs with
 *   tokens: the token only travels in a header).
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

	/**
	 * A GitHub "owner/name".
	 */
	public const REPOSITORY_PATTERN = '#^[A-Za-z0-9-]{1,39}/[A-Za-z0-9._-]{1,100}$#D';

	public const OPTION = 'dcz_updater_cache';

	public const STATUS_OPTION = 'dcz_updater_status';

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
	 * @param string             $repository GitHub repository "owner/name" (Donate CZ or an add-on).
	 * @param string             $slug       Plugin slug: the ZIP is "<slug>-<version>.zip".
	 * @throws \InvalidArgumentException On a malformed repository or slug.
	 */
	public function __construct(
		private HttpClient $http,
		private OptionStore $options,
		private \Closure $token,
		private \Closure $clock,
		private string $repository = self::REPOSITORY,
		private string $slug = self::SLUG
	) {
		if ( 1 !== preg_match( self::REPOSITORY_PATTERN, $repository ) || 1 !== preg_match( '/^[a-z0-9-]{3,60}$/D', $slug ) ) {
			throw new \InvalidArgumentException( 'Invalid release repository or slug.' );
		}
	}

	/**
	 * GitHub repository "owner/name".
	 */
	public function repository(): string {
		return $this->repository;
	}

	/**
	 * Plugin slug.
	 */
	public function slug(): string {
		return $this->slug;
	}

	/**
	 * Releases API of the repository.
	 */
	public function api(): string {
		return self::api_of( $this->repository );
	}

	/**
	 * Releases API of a repository.
	 *
	 * @param string $repository "owner/name".
	 */
	public static function api_of( string $repository ): string {
		return 'https://api.github.com/repos/' . $repository . '/releases';
	}

	/**
	 * Cache option (Donate CZ keeps its original names).
	 */
	private function cache_option(): string {
		return self::SLUG === $this->slug ? self::OPTION : self::OPTION . '_' . str_replace( '-', '_', $this->slug );
	}

	/**
	 * Status option.
	 */
	private function status_option(): string {
		return self::SLUG === $this->slug ? self::STATUS_OPTION : self::STATUS_OPTION . '_' . str_replace( '-', '_', $this->slug );
	}

	/**
	 * Newest release, from the cache when it is fresh.
	 *
	 * @param bool $beta  Include pre-releases.
	 * @param bool $force Ask GitHub even when the cache is fresh (not while rate limited).
	 * @return array{version: string, tag: string, prerelease: bool, html_url: string, published_at: string, body: string, security: bool, zip: string, zip_digest: ?string, sig: string, sha256: string}|null
	 * @throws HttpError When GitHub cannot be reached or answers unexpectedly (and nothing is cached).
	 */
	public function latest( bool $beta, bool $force = false ): ?array {
		$best = null;
		foreach ( $this->releases( $force ) as $release ) {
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
		$this->options->delete( $this->cache_option() );
		$this->options->delete( $this->status_option() );
	}

	/**
	 * What Tools, System status shows: last check, its error, the next
	 * regular check and the last signature check.
	 *
	 * @return array{checked_at: int, error: string, next_check: int, blocked_until: int, verified_version: string, verified_at: int, verified_problem: string}
	 */
	public function status(): array {
		$status = $this->options->get( $this->status_option(), array() );
		$status = is_array( $status ) ? $status : array();
		$cache  = $this->cache();
		return array(
			'checked_at'       => (int) ( $status['checked_at'] ?? 0 ),
			'error'            => is_string( $status['error'] ?? null ) ? $status['error'] : '',
			'next_check'       => $cache['next_check'],
			'blocked_until'    => $cache['blocked_until'],
			'verified_version' => is_string( $status['verified_version'] ?? null ) ? $status['verified_version'] : '',
			'verified_at'      => (int) ( $status['verified_at'] ?? 0 ),
			'verified_problem' => is_string( $status['verified_problem'] ?? null ) ? $status['verified_problem'] : '',
		);
	}

	/**
	 * Remembers the result of a package check.
	 *
	 * @param string $version Version.
	 * @param string $problem '' when the package is valid, otherwise the reason.
	 */
	public function record_verification( string $version, string $problem ): void {
		$this->update_status(
			array(
				'verified_version' => $version,
				'verified_at'      => ( $this->clock )(),
				'verified_problem' => $problem,
			)
		);
	}

	/**
	 * Merges values into the stored status.
	 *
	 * @param array<string, int|string> $values Values.
	 */
	private function update_status( array $values ): void {
		$status = $this->options->get( $this->status_option(), array() );
		$this->options->set( $this->status_option(), array_merge( is_array( $status ) ? $status : array(), $values ), false );
	}

	/**
	 * Remembers a request to GitHub and its error ('' = none).
	 *
	 * @param string $error Error.
	 */
	private function record_check( string $error ): void {
		$this->update_status(
			array(
				'checked_at' => ( $this->clock )(),
				'error'      => $error,
			)
		);
	}

	/**
	 * Valid releases, refreshed when the cache is old.
	 *
	 * @return list<array{version: string, tag: string, prerelease: bool, html_url: string, published_at: string, body: string, security: bool, zip: string, zip_digest: ?string, sig: string, sha256: string}>
	 * @param bool $force Skip a fresh cache (never the rate limit).
	 * @throws HttpError When GitHub cannot be reached.
	 */
	private function releases( bool $force = false ): array {
		$cache = $this->cache();
		$now   = ( $this->clock )();
		if ( $now < $cache['blocked_until'] ) {
			if ( $force ) {
				throw new HttpError( 'GitHub rate limit reached; the next check is possible at ' . gmdate( 'Y-m-d H:i', $cache['blocked_until'] ) . ' UTC.' );
			}
			return $cache['releases'];
		}
		if ( ! $force && $now < $cache['next_check'] ) {
			return $cache['releases'];
		}
		$headers = array( 'Accept' => 'application/vnd.github+json' );
		if ( '' !== $cache['etag'] ) {
			$headers['If-None-Match'] = $cache['etag'];
		}
		try {
			$response = $this->get( $this->api() . '?per_page=30', $headers );
		} catch ( HttpError $e ) {
			$this->save( $cache['releases'], $cache['etag'], $now + self::ERROR_TTL );
			$this->record_check( $e->getMessage() );
			throw $e;
		}
		if ( 304 === $response->status ) {
			$this->save( $cache['releases'], $cache['etag'], $now + self::TTL );
			$this->record_check( '' );
			return $cache['releases'];
		}
		if ( 403 === $response->status || 429 === $response->status ) {
			$retry = self::retry_time( $response, $now );
			$this->save( $cache['releases'], $cache['etag'], $retry, $retry );
			$error = 'GitHub rate limit reached (HTTP ' . $response->status . '); the next check is possible at ' . gmdate( 'Y-m-d H:i', $retry ) . ' UTC.';
			$this->record_check( $error );
			throw new HttpError( $error );
		}
		$data = 200 === $response->status ? json_decode( $response->body, true ) : null;
		if ( ! is_array( $data ) || ! array_is_list( $data ) ) {
			$this->save( $cache['releases'], $cache['etag'], $now + self::ERROR_TTL );
			$error = 401 === $response->status && '' !== ( $this->token )()
				? 'GitHub rejected DCZ_GITHUB_TOKEN (HTTP 401). Renew the token in wp-config.php, or remove it: the repository is public.'
				: 'GitHub returned HTTP ' . $response->status . '.';
			$this->record_check( $error );
			throw new HttpError( $error );
		}
		$releases = array();
		foreach ( $data as $item ) {
			$release = is_array( $item ) ? self::parse( $item, $this->repository, $this->slug ) : null;
			if ( null !== $release ) {
				$releases[] = $release;
			}
		}
		$etag  = $response->headers['etag'] ?? '';
		$valid = 1 === preg_match( '/^(W\/)?"[\x21\x23-\x7E]{1,200}"$/D', $etag );
		$this->save( $releases, $valid ? $etag : '', $now + self::TTL );
		$this->record_check( '' );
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
		if ( 1 !== preg_match( '#^' . preg_quote( $this->api(), '#' ) . '/assets/\d{1,20}$#D', $url ) ) {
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
	 * @param array<mixed> $data       Release from the API.
	 * @param string       $repository Repository "owner/name".
	 * @param string       $slug       Plugin slug.
	 * @return array{version: string, tag: string, prerelease: bool, html_url: string, published_at: string, body: string, security: bool, zip: string, zip_digest: ?string, sig: string, sha256: string}|null
	 */
	public static function parse( array $data, string $repository = self::REPOSITORY, string $slug = self::SLUG ): ?array {
		$api = self::api_of( $repository );
		if ( false !== ( $data['draft'] ?? true ) ) {
			return null;
		}
		$tag = is_string( $data['tag_name'] ?? null ) ? $data['tag_name'] : '';
		if ( 1 !== preg_match( '/^v((?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)(?:-[0-9A-Za-z.-]{1,40})?)$/D', $tag, $m ) ) {
			return null;
		}
		$version    = $m[1];
		$prerelease = str_contains( $version, '-' ) || true === ( $data['prerelease'] ?? false );
		$zip_name   = $slug . '-' . $version . '.zip';
		$assets     = array();
		foreach ( is_array( $data['assets'] ?? null ) ? $data['assets'] : array() as $asset ) {
			if ( ! is_array( $asset ) || 'uploaded' !== ( $asset['state'] ?? '' ) || ! is_string( $asset['name'] ?? null ) || ! is_string( $asset['url'] ?? null ) ) {
				continue;
			}
			if ( 1 !== preg_match( '#^' . preg_quote( $api, '#' ) . '/assets/\d{1,20}$#D', $asset['url'] ) ) {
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
		$html_url = is_string( $data['html_url'] ?? null ) && str_starts_with( $data['html_url'], 'https://github.com/' . $repository . '/' ) ? $data['html_url'] : 'https://github.com/' . $repository . '/releases';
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
	 * @return array{releases: list<array{version: string, tag: string, prerelease: bool, html_url: string, published_at: string, body: string, security: bool, zip: string, zip_digest: ?string, sig: string, sha256: string}>, etag: string, next_check: int, blocked_until: int}
	 */
	private function cache(): array {
		$cache    = $this->options->get( $this->cache_option(), null );
		$releases = array();
		if ( is_array( $cache ) && is_array( $cache['releases'] ?? null ) ) {
			foreach ( $cache['releases'] as $release ) {
				if ( is_array( $release ) && isset( $release['version'], $release['zip'], $release['sig'], $release['sha256'] ) ) {
					$releases[] = $release;
				}
			}
		}
		return array(
			'releases'      => $releases,
			'etag'          => is_array( $cache ) && is_string( $cache['etag'] ?? null ) ? $cache['etag'] : '',
			'next_check'    => is_array( $cache ) ? (int) ( $cache['next_check'] ?? 0 ) : 0,
			'blocked_until' => is_array( $cache ) ? (int) ( $cache['blocked_until'] ?? 0 ) : 0,
		);
	}

	/**
	 * Saves the cache.
	 *
	 * @param list<array<string, mixed>> $releases   Releases.
	 * @param string                     $etag       ETag.
	 * @param int                        $next_check    Next regular request time.
	 * @param int                        $blocked_until No request at all before this time (rate limit).
	 */
	private function save( array $releases, string $etag, int $next_check, int $blocked_until = 0 ): void {
		$this->options->set(
			$this->cache_option(),
			array(
				'releases'      => $releases,
				'etag'          => $etag,
				'next_check'    => $next_check,
				'blocked_until' => $blocked_until,
			),
			false
		);
	}
}
