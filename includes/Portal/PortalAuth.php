<?php
/**
 * Donor portal authentication.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Portal;

use DonateCZ\Domain\Subscription;
use DonateCZ\Repositories\DonationStore;
use DonateCZ\Security\RateLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * Magic links, sessions, CSRF tokens and signed management links (spec 9,
 * 8.5, 23.1). No WordPress account is needed.
 *
 * - A login link holds 256 random bits, is stored only as a hash, expires
 *   after 30 minutes and works once.
 * - Requests for a link are rate limited per IP and per address; whether
 *   the address is known is never revealed (the caller answers neutrally).
 * - A session token (cookie) is another random value stored as a hash.
 * - Portal forms carry an HMAC of the session and the action (CSRF): a
 *   foreign site knows neither.
 * - The management link in e-mails is an HMAC over the subscription, an
 *   expiry and its per-subscription nonce (manage_token_hash); replacing
 *   the nonce revokes all links sent before. It never opens a session:
 *   it only allows cancelling, changing the amount and paying anew for
 *   that one monthly donation (owner decision, OPEN-QUESTIONS 63). Every
 *   e-mail carries a freshly signed link.
 */
final class PortalAuth {

	public const PURPOSE_LOGIN   = 'login';
	public const PURPOSE_SESSION = 'session';
	public const PURPOSE_CODE    = 'code';

	/**
	 * Wrong codes per address within LINK_TTL; then the code is void
	 * (OPEN-QUESTIONS 126).
	 */
	public const LIMIT_CODE = 5;

	/**
	 * Code attempts per IP within LIMIT_IP_WINDOW (several addresses).
	 */
	public const LIMIT_CODE_IP = 20;

	public const LINK_TTL    = 1800;
	public const SESSION_TTL = 86400;
	public const MANAGE_TTL  = 2592000;

	public const LIMIT_IP          = 5;
	public const LIMIT_IP_WINDOW   = 900;
	public const LIMIT_MAIL        = 3;
	public const LIMIT_MAIL_WINDOW = 3600;

	public const LIMIT_MANAGE        = 10;
	public const LIMIT_MANAGE_IP     = 30;
	public const LIMIT_MANAGE_WINDOW = 3600;

	private const TOKEN = '/^[0-9a-f]{64}$/D';

	/**
	 * Constructor.
	 *
	 * @param TokenStore      $tokens  Token hashes.
	 * @param DonationStore   $store   Donors and subscriptions.
	 * @param RateLimiter     $limiter Rate limits.
	 * @param string          $key     Secret HMAC key (at least 32 bytes).
	 * @param \Closure(): int $clock   Unix time.
	 * @throws \InvalidArgumentException When the key is too short.
	 */
	public function __construct(
		private TokenStore $tokens,
		private DonationStore $store,
		private RateLimiter $limiter,
		private string $key,
		private \Closure $clock,
	) {
		if ( strlen( $key ) < 32 ) {
			throw new \InvalidArgumentException( 'Portal key is too short.' );
		}
	}

	/**
	 * Builds the key from the WordPress salts.
	 */
	public static function wordpress_key(): string {
		return hash_hmac( 'sha256', 'dcz-portal', wp_salt( 'auth' ) . wp_salt( 'secure_auth' ), true );
	}

	/**
	 * Requests a login link and code. Returns the raw token and code to
	 * e-mail, or null when nothing should be sent (unknown address, limit
	 * reached). The caller shows the same message in every case.
	 *
	 * @param string $email   Submitted address.
	 * @param string $ip_hash Hashed client IP.
	 * @return array{donor_id: int, token: string, code: string}|null
	 */
	public function request_link( string $email, string $ip_hash ): ?array {
		$now   = ( $this->clock )();
		$email = strtolower( trim( $email ) );
		if ( ! $this->limiter->hit( 'portal_ip', $ip_hash, self::LIMIT_IP, self::LIMIT_IP_WINDOW, $now ) ) {
			return null;
		}
		if ( false === filter_var( $email, FILTER_VALIDATE_EMAIL ) || strlen( $email ) > 191 ) {
			return null;
		}
		if ( ! $this->limiter->hit( 'portal_mail', $email, self::LIMIT_MAIL, self::LIMIT_MAIL_WINDOW, $now ) ) {
			return null;
		}
		$donor = $this->store->find_donor_by_email( $email );
		if ( null === $donor ) {
			return null;
		}
		return $this->issue( $donor, $now );
	}

	/**
	 * Stores a new sign-in link and code. A new e-mail replaces the
	 * donor's previous code, so only one code can be guessed at a time.
	 *
	 * @param int $donor Donor.
	 * @param int $now   Unix time.
	 * @return array{donor_id: int, token: string, code: string}
	 */
	private function issue( int $donor, int $now ): array {
		$token = self::random();
		$code  = str_pad( (string) random_int( 0, 999999 ), 6, '0', STR_PAD_LEFT );
		$this->tokens->delete_purposes( $donor, array( self::PURPOSE_CODE ) );
		$this->tokens->insert( self::PURPOSE_LOGIN, self::hash( $token ), $donor, self::utc( $now + self::LINK_TTL ), self::utc( $now ) );
		$this->tokens->insert( self::PURPOSE_CODE, $this->code_hash( $donor, $code ), $donor, self::utc( $now + self::LINK_TTL ), self::utc( $now ) );
		return array(
			'donor_id' => $donor,
			'token'    => $token,
			'code'     => $code,
		);
	}

	/**
	 * Signs in with the e-mail address and the 6-digit code from the
	 * e-mail (OPEN-QUESTIONS 126). The code is bound to the address and
	 * stored only as a keyed hash; after LIMIT_CODE wrong attempts it is
	 * void, and the IP limit stops trying many addresses.
	 *
	 * @param mixed  $email   Submitted address.
	 * @param mixed  $code    Submitted code.
	 * @param string $ip_hash Hashed client IP.
	 * @return array{session: string, error: string} error: '', 'invalid' or 'limited'.
	 */
	public function login_with_code( mixed $email, mixed $code, string $ip_hash ): array {
		$now     = ( $this->clock )();
		$invalid = array(
			'session' => '',
			'error'   => 'invalid',
		);
		if ( ! $this->limiter->hit( 'portal_code_ip', $ip_hash, self::LIMIT_CODE_IP, self::LIMIT_IP_WINDOW, $now ) ) {
			return array(
				'session' => '',
				'error'   => 'limited',
			);
		}
		$email = is_string( $email ) ? strtolower( trim( $email ) ) : '';
		$code  = is_string( $code ) ? (string) preg_replace( '/\s+/', '', $code ) : '';
		if ( false === filter_var( $email, FILTER_VALIDATE_EMAIL ) || strlen( $email ) > 191 || 1 !== preg_match( '/^\d{6}$/D', $code ) ) {
			return $invalid;
		}
		$donor = $this->store->find_donor_by_email( $email );
		if ( ! $this->limiter->hit( 'portal_code', $email, self::LIMIT_CODE, self::LINK_TTL, $now ) ) {
			if ( null !== $donor ) {
				$this->tokens->delete_purposes( $donor, array( self::PURPOSE_CODE ) );
			}
			return array(
				'session' => '',
				'error'   => 'limited',
			);
		}
		if ( null === $donor || $donor !== $this->tokens->consume( self::PURPOSE_CODE, $this->code_hash( $donor, $code ), self::utc( $now ) ) ) {
			return $invalid;
		}
		return array(
			'session' => $this->start_session( $donor, 'code' ),
			'error'   => '',
		);
	}

	/**
	 * Keyed hash of a code: a leaked token table does not reveal codes.
	 *
	 * @param int    $donor Donor.
	 * @param string $code  Code.
	 */
	private function code_hash( int $donor, string $code ): string {
		return hash_hmac( 'sha256', 'code|' . $donor . '|' . $code, $this->key );
	}

	/**
	 * Exchanges a login link for a session.
	 *
	 * @param mixed $token Token from the URL.
	 * @return string|null Raw session token, or null.
	 */
	public function login( mixed $token ): ?string {
		if ( ! is_string( $token ) || 1 !== preg_match( self::TOKEN, $token ) ) {
			return null;
		}
		$donor = $this->tokens->consume( self::PURPOSE_LOGIN, self::hash( $token ), self::utc( ( $this->clock )() ) );
		return null === $donor ? null : $this->start_session( $donor, 'link' );
	}

	/**
	 * Sends a sign-in link to the donor of a monthly donation (from the
	 * management page, without revealing the address). Same limits as
	 * request_link().
	 *
	 * @param Subscription $subscription Subscription.
	 * @param string       $ip_hash      Hashed client IP.
	 * @return array{donor_id: int, token: string, code: string}|null
	 */
	public function link_for_subscription( Subscription $subscription, string $ip_hash ): ?array {
		$now = ( $this->clock )();
		if ( ! $this->limiter->hit( 'portal_ip', $ip_hash, self::LIMIT_IP, self::LIMIT_IP_WINDOW, $now ) ) {
			return null;
		}
		if ( ! $this->limiter->hit( 'portal_donor', (string) $subscription->donor_id, self::LIMIT_MAIL, self::LIMIT_MAIL_WINDOW, $now ) ) {
			return null;
		}
		return $this->issue( $subscription->donor_id, $now );
	}

	/**
	 * Counts an action on the management page (per subscription and IP).
	 *
	 * @param Subscription $subscription Subscription.
	 * @param string       $ip_hash      Hashed client IP.
	 * @return bool False when the limit is reached.
	 */
	public function manage_hit( Subscription $subscription, string $ip_hash ): bool {
		$now = ( $this->clock )();
		return $this->limiter->hit( 'portal_manage_ip', $ip_hash, self::LIMIT_MANAGE_IP, self::LIMIT_MANAGE_WINDOW, $now )
			&& $this->limiter->hit( 'portal_manage', $subscription->public_id, self::LIMIT_MANAGE, self::LIMIT_MANAGE_WINDOW, $now );
	}

	/**
	 * The monthly donation a signed management link is for, or null.
	 *
	 * @param mixed $subscription_id Subscription public ID.
	 * @param mixed $expires         Expiry (Unix time).
	 * @param mixed $signature       Signature.
	 */
	public function managed_subscription( mixed $subscription_id, mixed $expires, mixed $signature ): ?Subscription {
		if ( ! is_string( $subscription_id ) || ! is_string( $signature ) || ! is_scalar( $expires ) || 1 !== preg_match( '/^\d{1,12}$/D', (string) $expires ) ) {
			return null;
		}
		if ( (int) $expires < ( $this->clock )() ) {
			return null;
		}
		$subscription = $this->store->find_subscription( $subscription_id );
		if ( null === $subscription || '' === $subscription->manage_token_hash ) {
			return null;
		}
		if ( ! hash_equals( $this->manage_signature( $subscription, (int) $expires ), $signature ) ) {
			return null;
		}
		return $subscription;
	}

	/**
	 * Query arguments of a management link (dcz_manage, dcz_exp, dcz_sig).
	 *
	 * @param Subscription $subscription Subscription.
	 * @return array<string, string>
	 */
	public function manage_args( Subscription $subscription ): array {
		$expires = ( $this->clock )() + self::MANAGE_TTL;
		return array(
			'dcz_manage' => $subscription->public_id,
			'dcz_exp'    => (string) $expires,
			'dcz_sig'    => $this->manage_signature( $subscription, $expires ),
		);
	}

	/**
	 * Donor of a session, or null.
	 *
	 * @param mixed $session Cookie value.
	 */
	public function donor( mixed $session ): ?int {
		if ( ! is_string( $session ) || 1 !== preg_match( self::TOKEN, $session ) ) {
			return null;
		}
		return $this->tokens->find( self::PURPOSE_SESSION, self::hash( $session ), self::utc( ( $this->clock )() ) );
	}

	/**
	 * Ends a session.
	 *
	 * @param mixed $session Cookie value.
	 */
	public function logout( mixed $session ): void {
		if ( is_string( $session ) && 1 === preg_match( self::TOKEN, $session ) ) {
			$this->tokens->delete( self::hash( $session ) );
		}
	}

	/**
	 * CSRF token of a portal action.
	 *
	 * @param string $session Session token.
	 * @param string $action  Action and its object, e.g. "cancel|{uuid}".
	 */
	public function csrf( string $session, string $action ): string {
		return hash_hmac( 'sha256', 'csrf|' . $action . '|' . $session, $this->key );
	}

	/**
	 * Verifies a CSRF token.
	 *
	 * @param string $session Session token.
	 * @param string $action  Action.
	 * @param mixed  $token   Submitted token.
	 */
	public function verify_csrf( string $session, string $action, mixed $token ): bool {
		return is_string( $token ) && hash_equals( $this->csrf( $session, $action ), $token );
	}

	/**
	 * A fresh per-subscription nonce for management links.
	 */
	public static function new_manage_nonce(): string {
		return self::random();
	}

	/**
	 * Starts a session for a donor.
	 *
	 * @param int    $donor_id Donor.
	 * @param string $method   "link" or "code".
	 */
	private function start_session( int $donor_id, string $method ): string {
		// The e-mail's link and code are both used up by signing in with either.
		$this->tokens->delete_purposes( $donor_id, array( self::PURPOSE_LOGIN, self::PURPOSE_CODE ) );
		$now   = ( $this->clock )();
		$token = self::random();
		$this->tokens->insert( self::PURPOSE_SESSION, self::hash( $token ), $donor_id, self::utc( $now + self::SESSION_TTL ), self::utc( $now ) );

		/**
		 * Fires when a donor signs in to the portal (audit log, spec 23.10).
		 *
		 * @param int    $donor_id Donor.
		 * @param string $method   "link" or "code".
		 */
		do_action( 'dcz_portal_login', $donor_id, $method );
		return $token;
	}

	/**
	 * Signature of a management link.
	 *
	 * @param Subscription $subscription Subscription.
	 * @param int          $expires      Expiry.
	 */
	private function manage_signature( Subscription $subscription, int $expires ): string {
		return hash_hmac( 'sha256', 'manage|' . $subscription->public_id . '|' . $expires . '|' . $subscription->manage_token_hash, $this->key );
	}

	/**
	 * 256 random bits as hex.
	 */
	private static function random(): string {
		return bin2hex( random_bytes( 32 ) );
	}

	/**
	 * Stored form of a token.
	 *
	 * @param string $token Raw token.
	 */
	public static function hash( string $token ): string {
		return hash( 'sha256', $token );
	}

	/**
	 * UTC datetime.
	 *
	 * @param int $time Unix time.
	 */
	private static function utc( int $time ): string {
		return gmdate( 'Y-m-d H:i:s', $time );
	}
}
