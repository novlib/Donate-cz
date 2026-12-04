<?php
/**
 * Annual receipts in January.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Receipts;

defined( 'ABSPATH' ) || exit;

use DonateCZ\Core\OptionStore;
use DonateCZ\Domain\Mode;

/**
 * Issues the annual receipts for the previous year in batches with a
 * stored cursor (donor ID), so a run can stop at any point and the next
 * one continues. Issuing is idempotent: a donation already on a valid
 * receipt is never included again.
 *
 * From the set day in January (default the 10th) the hourly cron runs it
 * by itself when receipts are sent automatically (OPEN-QUESTIONS 100,
 * 107). With manual sending the cron only reminds the administrators,
 * once a year by e-mail and on the admin screens; the administrator
 * starts it on the Receipts page (at any time).
 */
final class AnnualReceipts {

	public const OPTION = 'dcz_annual_receipts';

	/**
	 * Donors per batch.
	 */
	public const BATCH = 25;

	/**
	 * Batches in one cron run.
	 */
	private const CRON_BATCHES = 4;

	/**
	 * Constructor.
	 *
	 * @param ReceiptService  $service  Receipts.
	 * @param ReceiptDelivery $delivery Sending (automatic or not).
	 * @param OptionStore     $options  Cursor storage.
	 * @param \Closure(): int $clock    Unix time.
	 * @param \DateTimeZone   $zone     Site time zone.
	 */
	public function __construct(
		private ReceiptService $service,
		private ReceiptDelivery $delivery,
		private OptionStore $options,
		private \Closure $clock,
		private \DateTimeZone $zone
	) {
	}

	/**
	 * Progress of a year.
	 *
	 * @param int $year Tax year.
	 * @return array{year: int, after: int, issued: int, skipped: int, done: bool, reminded: bool}
	 */
	public function state( int $year ): array {
		$all   = $this->options->get( self::OPTION, array() );
		$state = is_array( $all ) && is_array( $all[ $year ] ?? null ) ? $all[ $year ] : array();
		return array(
			'year'     => $year,
			'after'    => max( 0, (int) ( $state['after'] ?? 0 ) ),
			'issued'   => max( 0, (int) ( $state['issued'] ?? 0 ) ),
			'skipped'  => max( 0, (int) ( $state['skipped'] ?? 0 ) ),
			'done'     => (bool) ( $state['done'] ?? false ),
			'reminded' => (bool) ( $state['reminded'] ?? false ),
		);
	}

	/**
	 * Whether the annual run is due now (January, from the set day).
	 */
	public function due(): bool {
		$local = ( new \DateTimeImmutable( '@' . ( $this->clock )() ) )->setTimezone( $this->zone );
		return '1' === $local->format( 'n' ) && (int) $local->format( 'j' ) >= $this->delivery->annual_day() && $this->service->enabled();
	}

	/**
	 * Whether the administrators should be reminded on the admin screens:
	 * the run is due, sending is manual and the year is not finished.
	 */
	public function needs_attention(): bool {
		return $this->due() && ! $this->delivery->automatic() && ! $this->state( $this->previous_year() )['done'];
	}

	/**
	 * The year January's run is for (the previous local year).
	 */
	public function previous_year(): int {
		return (int) ( new \DateTimeImmutable( '@' . ( $this->clock )() ) )->setTimezone( $this->zone )->format( 'Y' ) - 1;
	}

	/**
	 * Hourly cron: in January, continue the previous year's receipts.
	 */
	public function run(): void {
		if ( ! $this->due() ) {
			return;
		}
		$year = $this->previous_year();
		if ( ! $this->delivery->automatic() ) {
			$state = $this->state( $year );
			if ( ! $state['done'] && ! $state['reminded'] && $this->delivery->remind_annual( $year ) ) {
				$state['reminded'] = true;
				$this->save( $state );
			}
			return;
		}
		for ( $i = 0; $i < self::CRON_BATCHES; $i++ ) {
			if ( $this->step( $year )['done'] ) {
				return;
			}
		}
	}

	/**
	 * One batch (cron or the administrator).
	 *
	 * @param int  $year    Tax year.
	 * @param bool $restart Start again from the first donor (finds donors added later; nothing is issued twice).
	 * @return array{year: int, after: int, issued: int, skipped: int, done: bool, reminded: bool}
	 */
	public function step( int $year, bool $restart = false ): array {
		$state = $this->state( $year );
		if ( $restart ) {
			$state['after'] = 0;
			$state['done']  = false;
		}
		if ( $state['done'] ) {
			return $state;
		}
		$batch             = $this->service->annual_batch( $year, $state['after'], self::BATCH, Mode::Live );
		$state['after']    = $batch['last'];
		$state['issued']  += $batch['issued'];
		$state['skipped'] += $batch['skipped'];
		$state['done']     = $batch['done'];
		$this->save( $state );
		return $state;
	}

	/**
	 * Stores a year's progress (keeps the last five years).
	 *
	 * @param array{year: int, after: int, issued: int, skipped: int, done: bool, reminded: bool} $state Progress.
	 */
	private function save( array $state ): void {
		$all = $this->options->get( self::OPTION, array() );
		$all = is_array( $all ) ? $all : array();

		$all[ $state['year'] ] = array(
			'after'    => $state['after'],
			'issued'   => $state['issued'],
			'skipped'  => $state['skipped'],
			'done'     => $state['done'],
			'reminded' => $state['reminded'],
		);
		krsort( $all );
		$this->options->set( self::OPTION, array_slice( $all, 0, 5, true ), false );
	}
}
