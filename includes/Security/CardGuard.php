<?php
/**
 * Card testing protection.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Security;

use DonateCZ\Core\OptionStore;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\PaymentMethod;

defined( 'ABSPATH' ) || exit;

/**
 * Layered protection against card testing (spec 23.2), on top of the
 * minimum card amount and the rate limits in DonationService:
 *
 * - suspicious activity (3 failed card payments from one IP or 10 on the
 *   site in an hour, or 5 different e-mail addresses from one IP) requires
 *   a Turnstile check; without Turnstile keys new payments from that IP
 *   (or the whole site) are refused for the rest of the hour;
 * - optional list of blocked e-mail domains (disposable addresses);
 * - emergency switch "Pause card payments" and automatic pause after the
 *   configured number of failed card payments in an hour;
 * - an alert e-mail to the administrator at most once an hour per kind.
 *
 * Only live payments count, so testing in test mode never pauses payments.
 */
final class CardGuard {

	public const PAUSE_OPTION = 'dcz_card_pause';

	public const WINDOW = HOUR_IN_SECONDS;

	/**
	 * Hourly thresholds of suspicious activity: setting => default.
	 * Set on the Payment protection screen (OPEN-QUESTIONS 140).
	 */
	public const THRESHOLDS = array(
		'card_ip_failures'   => 3,
		'card_site_failures' => 10,
		'card_ip_emails'     => 5,
	);

	/**
	 * Constructor.
	 *
	 * @param RateLimiter                    $limiter  Counters.
	 * @param OptionStore                    $options  Pause state.
	 * @param Settings                       $settings Thresholds and blocked domains.
	 * @param \Closure(string, string): void $alert Sends an alert (kind, reason) to the administrator.
	 * @param \Closure(): int                $clock    Unix time.
	 */
	public function __construct(
		private RateLimiter $limiter,
		private OptionStore $options,
		private Settings $settings,
		private \Closure $alert,
		private \Closure $clock
	) {
	}

	/**
	 * Hooks: failed payments.
	 */
	public function register(): void {
		add_action( 'dcz_donation_status_changed', array( $this, 'donation_changed' ) );
	}

	/**
	 * Pause state.
	 *
	 * @return array{at: int, reason: string, user: int}|null
	 */
	public function pause_state(): ?array {
		$state = $this->options->get( self::PAUSE_OPTION, null );
		if ( ! is_array( $state ) || ! isset( $state['at'] ) ) {
			return null;
		}
		return array(
			'at'     => (int) $state['at'],
			'reason' => 'auto' === ( $state['reason'] ?? '' ) ? 'auto' : 'manual',
			'user'   => (int) ( $state['user'] ?? 0 ),
		);
	}

	/**
	 * Whether card payments are paused.
	 */
	public function paused(): bool {
		return null !== $this->pause_state();
	}

	/**
	 * Pauses card payments.
	 *
	 * @param string $reason "manual" or "auto".
	 * @param int    $user   User who paused (0 = automatic).
	 */
	public function pause( string $reason, int $user = 0 ): void {
		if ( $this->paused() ) {
			return;
		}
		$this->options->set(
			self::PAUSE_OPTION,
			array(
				'at'     => ( $this->clock )(),
				'reason' => 'auto' === $reason ? 'auto' : 'manual',
				'user'   => $user,
			)
		);
	}

	/**
	 * Resumes card payments.
	 */
	public function resume(): void {
		$this->options->delete( self::PAUSE_OPTION );
	}

	/**
	 * A live card payment failed: counts it and pauses card payments over
	 * the threshold.
	 *
	 * @param Donation $donation Donation.
	 */
	public function donation_changed( Donation $donation ): void {
		if ( DonationStatus::Failed !== $donation->status || Mode::Live !== $donation->mode || ! PaymentMethod::is_card( $donation->gateway_method ) ) {
			return;
		}
		$now = ( $this->clock )();
		$this->limiter->hit( 'card_fail:ip', $donation->ip_hash, PHP_INT_MAX, self::WINDOW, $now );
		$this->limiter->hit( 'card_fail:site', 'site', PHP_INT_MAX, self::WINDOW, $now );

		$threshold = (int) $this->settings->get( 'card_auto_pause' );
		if ( $threshold > 0 && ! $this->paused() && $this->limiter->exceeded( 'card_fail:site', 'site', $threshold, self::WINDOW, $now ) ) {
			$this->pause( 'auto' );
			/* translators: %d: number of failed payments. */
			$this->notify( 'paused', sprintf( __( 'Card payments were paused automatically: %d card payments failed within an hour, which looks like card testing. Check the donations and resume card payments in Donate CZ → Payment protection.', 'donate-cz' ), $threshold ) );
			return;
		}
		if ( $this->limiter->exceeded( 'card_fail:site', 'site', $this->threshold( 'card_site_failures' ), self::WINDOW, $now ) ) {
			$this->notify( 'suspicious', __( 'Many card payments failed within the last hour. The donation form now asks for a check (Turnstile), or refuses new payments if Turnstile is not set up.', 'donate-cz' ) );
		}
	}

	/**
	 * Notes an attempt to donate (distinct e-mail addresses per IP).
	 *
	 * @param string $ip_hash Hashed IP.
	 * @param string $email   Submitted e-mail (lower case).
	 */
	public function record_attempt( string $ip_hash, string $email ): void {
		if ( '' === $ip_hash || '' === $email ) {
			return;
		}
		$now = ( $this->clock )();
		// The first attempt of this address from this IP in the window counts once.
		if ( $this->limiter->hit( 'card_seen:ip_email', $ip_hash . '|' . $email, 1, self::WINDOW, $now ) ) {
			$this->limiter->hit( 'card_emails:ip', $ip_hash, PHP_INT_MAX, self::WINDOW, $now );
		}
	}

	/**
	 * Whether the activity from an IP (or on the whole site) is suspicious.
	 *
	 * @param string $ip_hash Hashed IP.
	 */
	public function suspicious( string $ip_hash ): bool {
		$now = ( $this->clock )();
		return $this->limiter->exceeded( 'card_fail:ip', $ip_hash, $this->threshold( 'card_ip_failures' ), self::WINDOW, $now )
			|| $this->limiter->exceeded( 'card_fail:site', 'site', $this->threshold( 'card_site_failures' ), self::WINDOW, $now )
			|| $this->limiter->exceeded( 'card_emails:ip', $ip_hash, $this->threshold( 'card_ip_emails' ), self::WINDOW, $now );
	}

	/**
	 * A threshold from the settings (at least 1).
	 *
	 * @param string $name Key of THRESHOLDS.
	 */
	public function threshold( string $name ): int {
		return max( 1, (int) $this->settings->get( $name ) );
	}

	/**
	 * Whether the e-mail's domain is on the blocked list.
	 *
	 * @param string $email E-mail.
	 */
	public function blocked_email( string $email ): bool {
		$at = strrpos( $email, '@' );
		if ( false === $at ) {
			return false;
		}
		$domain = strtolower( substr( $email, $at + 1 ) );
		foreach ( self::domains( (string) $this->settings->get( 'blocked_email_domains' ) ) as $blocked ) {
			if ( $domain === $blocked || str_ends_with( $domain, '.' . $blocked ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Domains from the settings text (one per line, commas allowed).
	 *
	 * @param string $text Text.
	 * @return list<string>
	 */
	public static function domains( string $text ): array {
		$out   = array();
		$parts = preg_split( '/[\s,;]+/', strtolower( $text ) );
		foreach ( false === $parts ? array() : $parts as $domain ) {
			$domain = ltrim( trim( $domain ), '@.' );
			if ( 1 === preg_match( '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$/D', $domain ) ) {
				$out[] = $domain;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Alerts the administrator at most once an hour per kind.
	 *
	 * @param string $kind   Alert kind.
	 * @param string $reason Text.
	 */
	private function notify( string $kind, string $reason ): void {
		if ( $this->limiter->hit( 'card_alert:' . $kind, 'site', 1, self::WINDOW, ( $this->clock )() ) ) {
			( $this->alert )( $kind, $reason );
		}
	}
}
