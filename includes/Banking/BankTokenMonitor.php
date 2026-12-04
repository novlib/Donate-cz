<?php
/**
 * Expiry of the bank API token.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Banking;

use DonateCZ\Core\OptionStore;
use DonateCZ\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The Fio token is valid for at most 180 days (OPEN-QUESTIONS 92). The
 * administrator enters its expiry date (owner decision 4. 12. 2026,
 * point 1): an e-mail goes out 14 and again 3 days before the end and
 * when it has expired, each once per expiry date; the administration
 * shows a permanent notice from 14 days before, after the expiry and
 * while Fio refuses the token (HTTP 500).
 */
final class BankTokenMonitor {

	public const MAX_DAYS = 180;

	public const WARN_DAYS   = array( 14, 3 );
	public const NOTICE_DAYS = 14;

	public const STATE_OPTION = 'dcz_bank_token_warnings';

	public const PROBLEM_INVALID   = 'invalid';
	public const PROBLEM_EXPIRED   = 'expired';
	public const PROBLEM_EXPIRING  = 'expiring';
	public const PROBLEM_NO_EXPIRY = 'no_expiry';

	/**
	 * Constructor.
	 *
	 * @param Settings        $settings Settings (fio_token_expires).
	 * @param OptionStore     $options  Sent warnings.
	 * @param FioApiProvider  $provider Token and its state.
	 * @param \Closure(): int $clock    Unix time.
	 */
	public function __construct(
		private Settings $settings,
		private OptionStore $options,
		private FioApiProvider $provider,
		private \Closure $clock,
	) {
	}

	/**
	 * Days until the token expires (negative = expired), null when no date is set.
	 */
	public function days_left(): ?int {
		$expires = (string) $this->settings->get( 'fio_token_expires' );
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/D', $expires ) ) {
			return null;
		}
		$zone  = new \DateTimeZone( 'Europe/Prague' );
		$today = ( new \DateTimeImmutable( '@' . ( $this->clock )() ) )->setTimezone( $zone )->setTime( 0, 0 );
		$end   = new \DateTimeImmutable( $expires, $zone );
		return (int) $today->diff( $end )->format( '%r%a' );
	}

	/**
	 * The problem to show in the administration, null when none.
	 */
	public function problem(): ?string {
		if ( ! $this->provider->is_configured() ) {
			return null;
		}
		if ( ! empty( $this->provider->state()['token_invalid'] ) ) {
			return self::PROBLEM_INVALID;
		}
		$days = $this->days_left();
		if ( null === $days ) {
			return self::PROBLEM_NO_EXPIRY;
		}
		if ( $days < 0 ) {
			return self::PROBLEM_EXPIRED;
		}
		return $days <= self::NOTICE_DAYS ? self::PROBLEM_EXPIRING : null;
	}

	/**
	 * Daily: sends the due warning (dcz_bank_token_expiring) once.
	 *
	 * @return int|null Days left when a warning was sent.
	 */
	public function run(): ?int {
		$days = $this->days_left();
		if ( null === $days || ! $this->provider->is_configured() ) {
			return null;
		}
		$expires = (string) $this->settings->get( 'fio_token_expires' );
		$sent    = $this->options->get( self::STATE_OPTION, array() );
		$sent    = is_array( $sent ) && ( $sent['expires'] ?? '' ) === $expires ? $sent : array( 'expires' => $expires );

		$due = null;
		if ( $days < 0 ) {
			$due = 'expired';
		} else {
			foreach ( self::WARN_DAYS as $threshold ) {
				if ( $days <= $threshold ) {
					$due = (string) $threshold;
				}
			}
		}
		if ( null === $due || ! empty( $sent[ $due ] ) ) {
			return null;
		}
		// Thresholds passed together (e.g. a date entered 2 days ahead) send one e-mail.
		foreach ( self::WARN_DAYS as $threshold ) {
			if ( $days <= $threshold ) {
				$sent[ (string) $threshold ] = true;
			}
		}
		$sent[ $due ] = true;
		$this->options->set( self::STATE_OPTION, $sent, false );

		/**
		 * Fires when the bank API token is about to expire or has expired.
		 *
		 * @param int    $days    Days left (negative = expired).
		 * @param string $expires Expiry date (Y-m-d).
		 */
		do_action( 'dcz_bank_token_expiring', $days, $expires );
		return $days;
	}

	/**
	 * Validates an expiry date entered by the administrator: today up to 180 days ahead.
	 *
	 * @param string $date Date (Y-m-d).
	 * @param int    $now  Unix time.
	 */
	public static function valid_expiry( string $date, int $now ): bool {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return false;
		}
		$zone  = new \DateTimeZone( 'Europe/Prague' );
		$today = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $zone )->setTime( 0, 0 );
		$days  = (int) $today->diff( new \DateTimeImmutable( $date, $zone ) )->format( '%r%a' );
		return $days >= 0 && $days <= self::MAX_DAYS;
	}
}
