<?php
/**
 * Cloudflare Turnstile.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Security;

use DonateCZ\Http\HttpClient;
use DonateCZ\Http\HttpError;

defined( 'ABSPATH' ) || exit;

/**
 * Server-side check of a Turnstile token (spec 23.2 point 3, OPEN-QUESTIONS
 * 137). Shown only when CardGuard finds suspicious activity.
 *
 * API (developers.cloudflare.com/turnstile/get-started/server-side-validation):
 * POST https://challenges.cloudflare.com/turnstile/v0/siteverify with the
 * form fields secret and response; the answer is JSON with success and
 * error-codes. Tokens are single use and valid for 300 seconds, at most
 * 2048 characters. The visitor's IP (remoteip) is optional and not sent.
 *
 * TODO(donate-cz): verify on a real site with Cloudflare's test keys (OPEN-QUESTIONS 141).
 */
final class Turnstile {

	public const VERIFY_URL = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

	public const SCRIPT_URL = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit';

	public const MAX_TOKEN = 2048;

	/**
	 * Constructor.
	 *
	 * @param HttpClient $http     HTTP client.
	 * @param string     $site_key Public site key ('' = not configured).
	 * @param string     $secret   Secret key ('' = not configured).
	 */
	public function __construct(
		private HttpClient $http,
		private string $site_key,
		private string $secret
	) {
	}

	/**
	 * Whether both keys are set.
	 */
	public function configured(): bool {
		return '' !== $this->site_key && '' !== $this->secret;
	}

	/**
	 * Public site key for the widget.
	 */
	public function site_key(): string {
		return $this->site_key;
	}

	/**
	 * Verifies a token from the form. Any failure (also a network error)
	 * counts as not verified.
	 *
	 * @param mixed $token Submitted token.
	 */
	public function verify( mixed $token ): bool {
		if ( ! $this->configured() || ! is_string( $token ) || '' === $token || strlen( $token ) > self::MAX_TOKEN || 1 !== preg_match( '/^[\x21-\x7E]+$/D', $token ) ) {
			return false;
		}
		try {
			$response = $this->http->request(
				'POST',
				self::VERIFY_URL,
				array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
				http_build_query(
					array(
						'secret'   => $this->secret,
						'response' => $token,
					),
					'',
					'&'
				),
				10
			);
		} catch ( HttpError $e ) {
			unset( $e );
			return false;
		}
		return $response->ok() && true === ( $response->json()['success'] ?? null );
	}
}
