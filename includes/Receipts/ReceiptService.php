<?php
/**
 * Issuing, cancelling and correcting receipts.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Receipts;

use DonateCZ\Campaigns\CampaignSource;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Lock;
use DonateCZ\Core\Logger;
use DonateCZ\Core\Settings;
use DonateCZ\Core\Uuid;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\Receipt;
use DonateCZ\Domain\ReceiptType;
use DonateCZ\Repositories\DonationStore;
use DonateCZ\Repositories\ReceiptStore;

defined( 'ABSPATH' ) || exit;

/**
 * Receipts for a tax deduction (spec 10, OPEN-QUESTIONS 97–100).
 *
 * - Offered only when the organization is eligible (setting) and the
 *   campaign offers receipts.
 * - A one-time donation the donor asked a receipt for gets a single
 *   receipt right after payment; monthly donations go on the annual
 *   receipt, which takes only paid donations of the year that are not on
 *   a valid receipt. A donation is never on two valid receipts:
 *   Donation::$receipt_id always points to its valid receipt or is null.
 * - One number series for all types, from 1 every year of issue, without
 *   gaps or duplicates: the number is taken under a database lock from
 *   the highest stored sequence, and the unique keys reject a duplicate
 *   (the next number is then tried). A receipt row is written before its
 *   PDF, so a failed PDF leaves no gap; the PDF is drawn again on demand.
 * - A refund cancels the receipt (nothing left) or replaces it with a
 *   corrected one for the remaining amount. Receipts are never deleted.
 *
 * TODO(donate-cz): the wording and required content of the receipt must
 * be approved by a tax adviser (spec ch. 21, OPEN-QUESTIONS 101).
 */
final class ReceiptService {

	public const LOCK = 'receipt_numbers';

	public const REASON_REFUND     = 'refund';
	public const REASON_ADMIN      = 'admin';
	public const REASON_CORRECTION = 'correction';

	/**
	 * Reasons the administrator chooses when cancelling (OPEN-QUESTIONS 108).
	 */
	public const ADMIN_REASONS = array( 'wrong_details', 'duplicate', 'not_a_donation', 'returned_outside', 'other' );

	/**
	 * Longest note kept with a cancellation (audit log only).
	 */
	public const NOTE_LENGTH = 200;

	/**
	 * Attempts when a parallel request took the number.
	 */
	private const ATTEMPTS = 5;

	/**
	 * Constructor.
	 *
	 * @param ReceiptStore           $receipts  Receipts.
	 * @param DonationStore          $donations Donations and donors.
	 * @param CampaignSource         $campaigns Campaigns (purpose, switch).
	 * @param Settings               $settings  Settings.
	 * @param ReceiptFiles           $files     PDF storage.
	 * @param PdfRenderer            $renderer  PDF renderer.
	 * @param LocalTime              $time      Site calendar.
	 * @param Logger                 $logger    Logger.
	 * @param \Closure(string): Lock $locks     Named database locks.
	 * @param \Closure(): int        $clock     Unix time.
	 * @param \Closure(int): string  $image     Bytes of an image attachment ('' = none).
	 * @param AuditLog|null          $audit     Audit log.
	 */
	public function __construct(
		private ReceiptStore $receipts,
		private DonationStore $donations,
		private CampaignSource $campaigns,
		private Settings $settings,
		private ReceiptFiles $files,
		private PdfRenderer $renderer,
		private LocalTime $time,
		private Logger $logger,
		private \Closure $locks,
		private \Closure $clock,
		private \Closure $image,
		private ?AuditLog $audit = null
	) {
	}

	/**
	 * Hooks the payment events.
	 */
	public function register(): void {
		add_action( 'dcz_donation_paid', array( $this, 'donation_paid' ) );
		add_action( 'dcz_donation_refunded', array( $this, 'donation_refunded' ), 10, 2 );
	}

	/**
	 * Whether receipts are offered at all.
	 */
	public function enabled(): bool {
		return (bool) $this->settings->get( 'receipts_eligible' );
	}

	/**
	 * Whether a campaign offers receipts.
	 *
	 * @param int $campaign_id Campaign ID.
	 */
	public function campaign_allows( int $campaign_id ): bool {
		$campaign = $this->campaigns->find( $campaign_id );
		return null !== $campaign && (bool) $campaign->get( 'tax_receipt_enabled' );
	}

	/**
	 * After payment: single receipt for a one-time donation with a request.
	 * Never throws, the payment is already recorded.
	 *
	 * @param Donation $donation Paid donation.
	 */
	public function donation_paid( Donation $donation ): void {
		if ( ! $this->enabled() || DonationType::OneTime !== $donation->type || ! $donation->tax_receipt_requested || null !== $donation->receipt_id ) {
			return;
		}
		try {
			$this->issue_single( $donation );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'receipts', 'Receipt could not be issued: ' . $e->getMessage(), array( 'donation' => $donation->public_id ) );
		}
	}

	/**
	 * After a refund: cancel or correct the receipt. Never throws.
	 *
	 * @param Donation $donation Refunded donation.
	 * @param int      $amount   Newly refunded amount (unused, the stored state counts).
	 */
	public function donation_refunded( Donation $donation, int $amount = 0 ): void {
		unset( $amount );
		if ( null === $donation->receipt_id ) {
			return;
		}
		try {
			$receipt = $this->receipts->find( $donation->receipt_id );
			if ( null !== $receipt && $receipt->is_valid() ) {
				$this->reissue( $receipt, self::REASON_REFUND );
			}
		} catch ( \Throwable $e ) {
			$this->logger->error( 'receipts', 'Receipt could not be corrected after a refund: ' . $e->getMessage(), array( 'donation' => $donation->public_id ) );
		}
	}

	/**
	 * Issues a single receipt.
	 *
	 * @param Donation $donation Donation.
	 * @throws ReceiptError When the donation cannot have a receipt.
	 */
	public function issue_single( Donation $donation ): Receipt {
		if ( null !== $donation->receipt_id ) {
			$existing = $this->receipts->find( $donation->receipt_id );
			if ( null !== $existing && $existing->is_valid() ) {
				throw new ReceiptError( ReceiptError::ALREADY );
			}
		}
		if ( null === self::net( $donation ) ) {
			throw new ReceiptError( ReceiptError::NOT_PAID );
		}
		if ( ! $this->campaign_allows( $donation->campaign_id ) ) {
			throw new ReceiptError( ReceiptError::CAMPAIGN );
		}
		return $this->issue( ReceiptType::Single, array( $donation ), null );
	}

	/**
	 * Issues the annual receipt(s) of a donor, one per currency.
	 *
	 * @param int  $donor_id Donor ID.
	 * @param int  $year     Local calendar year.
	 * @param Mode $mode     Live or test donations.
	 * @return list<Receipt> Issued receipts (empty when nothing is open).
	 * @throws ReceiptError When the donor's details are incomplete.
	 */
	public function issue_annual( int $donor_id, int $year, Mode $mode = Mode::Live ): array {
		[ $from, $to ] = $this->time->year_bounds( $year );
		$by_currency   = array();
		foreach ( $this->receipts->open_donations( $donor_id, $from, $to, $mode ) as $id ) {
			$donation = $this->donations->find_donation_by_id( $id );
			if ( null !== $donation && null !== self::net( $donation ) && $this->campaign_allows( $donation->campaign_id ) ) {
				$by_currency[ $donation->amount->currency ][] = $donation;
			}
		}
		$issued = array();
		foreach ( $by_currency as $items ) {
			$issued[] = $this->issue( ReceiptType::Annual, $items, null, $year );
		}
		return $issued;
	}

	/**
	 * One batch of annual receipts (cron and the admin action).
	 *
	 * @param int  $year     Local calendar year.
	 * @param int  $after_id Donor ID to continue after.
	 * @param int  $limit    Donors per batch.
	 * @param Mode $mode     Mode.
	 * @return array{issued: int, skipped: int, last: int, done: bool}
	 */
	public function annual_batch( int $year, int $after_id, int $limit = 25, Mode $mode = Mode::Live ): array {
		$result = array(
			'issued'  => 0,
			'skipped' => 0,
			'last'    => $after_id,
			'done'    => false,
		);
		if ( ! $this->enabled() ) {
			$result['done'] = true;
			return $result;
		}
		[ $from, $to ] = $this->time->year_bounds( $year );
		$donors        = $this->receipts->annual_donors( $from, $to, $mode, $after_id, $limit );
		foreach ( $donors as $donor_id ) {
			$result['last'] = $donor_id;
			try {
				$result['issued'] += count( $this->issue_annual( $donor_id, $year, $mode ) );
			} catch ( \Throwable $e ) {
				++$result['skipped'];
				$this->logger->warning( 'receipts', 'Annual receipt skipped: ' . $e->getMessage(), array( 'donor' => $donor_id ) );
			}
		}
		$result['done'] = count( $donors ) < $limit;
		return $result;
	}

	/**
	 * Cancels a receipt without replacement (administrator).
	 *
	 * @param Receipt $receipt Receipt.
	 * @param string  $reason  Reason code (kept on the receipt).
	 * @param string  $note    Administrator's note (audit log only, shortened).
	 * @throws ReceiptError When it is already cancelled.
	 */
	public function void( Receipt $receipt, string $reason = self::REASON_ADMIN, string $note = '' ): Receipt {
		if ( ! $receipt->is_valid() ) {
			throw new ReceiptError( ReceiptError::VOIDED );
		}
		$this->cancel( $receipt, $reason, $note );
		/**
		 * Fires after a receipt was cancelled without replacement.
		 *
		 * @param Receipt $receipt Cancelled receipt.
		 * @param string  $reason  Reason.
		 */
		do_action( 'dcz_receipt_voided', $receipt, $reason );
		return $receipt;
	}

	/**
	 * Cancels a receipt and issues a corrected one for what is left (after
	 * a refund, or after the administrator fixed donor details).
	 *
	 * @param Receipt $receipt Valid receipt.
	 * @param string  $reason  Reason.
	 * @return Receipt|null The corrected receipt, null when nothing is left (cancelled only).
	 * @throws ReceiptError When it is already cancelled.
	 */
	public function reissue( Receipt $receipt, string $reason = self::REASON_CORRECTION ): ?Receipt {
		if ( ! $receipt->is_valid() ) {
			throw new ReceiptError( ReceiptError::VOIDED );
		}
		$left = array();
		foreach ( $receipt->donation_ids as $id ) {
			$donation = $this->donations->find_donation_by_id( $id );
			if ( null !== $donation && null !== self::net( $donation ) ) {
				$left[] = $donation;
			}
		}
		if ( array() === $left ) {
			$this->void( $receipt, $reason );
			return null;
		}

		$corrected = $this->issue( $receipt->type, $left, $receipt, $receipt->year, $reason );
		/**
		 * Fires after a receipt was replaced by a corrected one.
		 *
		 * @param Receipt $corrected New receipt.
		 * @param Receipt $receipt   Cancelled receipt.
		 * @param string  $reason    Reason.
		 */
		do_action( 'dcz_receipt_corrected', $corrected, $this->receipts->find( $receipt->id ) ?? $receipt, $reason );
		return $corrected;
	}

	/**
	 * PDF bytes of a receipt; drawn again from the snapshot when missing.
	 *
	 * @param Receipt $receipt Receipt.
	 * @throws \RuntimeException When the PDF cannot be drawn.
	 */
	public function pdf( Receipt $receipt ): string {
		if ( ! empty( $receipt->data['anonymized'] ) ) {
			throw new \RuntimeException( 'The receipt was anonymized.' );
		}
		$bytes = '' === $receipt->pdf_path ? null : $this->files->read( $receipt->pdf_path );
		if ( null !== $bytes ) {
			return $bytes;
		}
		return $this->draw( $receipt );
	}

	/**
	 * A receipt by its public ID.
	 *
	 * @param string $public_id Public ID.
	 */
	public function find( string $public_id ): ?Receipt {
		return '' === $public_id ? null : $this->receipts->find_by_public_id( $public_id );
	}

	/**
	 * A cancellation note: one line of plain text, at most NOTE_LENGTH characters.
	 *
	 * @param string $note Raw note.
	 */
	public static function note( string $note ): string {
		$line = trim( (string) preg_replace( '/\s+/u', ' ', sanitize_text_field( $note ) ) );
		return mb_substr( $line, 0, self::NOTE_LENGTH );
	}

	/**
	 * Records who downloaded a receipt (spec 23.4).
	 *
	 * @param Receipt $receipt Receipt.
	 * @param string  $by      'donor' or 'admin'.
	 */
	public function downloaded( Receipt $receipt, string $by ): void {
		$this->audit?->record( 'receipt.downloaded', 'receipt', $receipt->public_id, array(), 'donor' === $by ? AuditLog::ACTOR_DONOR : null );
	}

	/**
	 * Whether a donor chose an annual receipt every year.
	 *
	 * @param int $donor_id Donor ID.
	 */
	public function wants_annual( int $donor_id ): bool {
		return $this->receipts->wants_annual_receipt( $donor_id );
	}

	/**
	 * Stores the donor's annual receipt choice.
	 *
	 * @param int  $donor_id Donor ID.
	 * @param bool $wanted   Choice.
	 */
	public function choose_annual( int $donor_id, bool $wanted ): void {
		$this->receipts->set_annual_receipt( $donor_id, $wanted );
		$this->audit?->record( 'donor.annual_receipt', 'donor', (string) $donor_id, array( 'wanted' => $wanted ), AuditLog::ACTOR_DONOR );
	}

	/**
	 * Receipts of a donor, newest first.
	 *
	 * @param int $donor_id Donor ID.
	 * @return list<Receipt>
	 */
	public function for_donor( int $donor_id ): array {
		return $this->receipts->for_donor( $donor_id );
	}

	/**
	 * Issues a single receipt for a paid donation at the administrator's
	 * request (also for a monthly donation or one without a request).
	 *
	 * @param Donation $donation Donation.
	 * @throws ReceiptError When it cannot be issued.
	 */
	public function issue_for_donation( Donation $donation ): Receipt {
		if ( ! $this->enabled() ) {
			throw new ReceiptError( ReceiptError::DISABLED );
		}
		return $this->issue_single( $donation );
	}

	/**
	 * File name offered for download.
	 *
	 * @param Receipt $receipt Receipt.
	 */
	public static function file_name( Receipt $receipt ): string {
		$number = (string) preg_replace( '/[^A-Za-z0-9._-]+/', '-', $receipt->number );
		return 'potvrzeni-' . trim( $number, '-' ) . '.pdf';
	}

	/**
	 * Net amount still given (charged minus refunded), null when the
	 * donation does not count (not paid, fully refunded).
	 *
	 * @param Donation $donation Donation.
	 */
	public static function net( Donation $donation ): ?int {
		if ( ! in_array( $donation->status, array( DonationStatus::Paid, DonationStatus::PartiallyRefunded ), true ) || null === $donation->paid_at ) {
			return null;
		}
		$net = $donation->charged_amount()->amount - $donation->refunded_amount;
		return $net > 0 ? $net : null;
	}

	/**
	 * Issues a receipt.
	 *
	 * @param ReceiptType    $type      Type.
	 * @param list<Donation> $items      Donations (same donor, mode and currency).
	 * @param Receipt|null   $replaces  Receipt being corrected (cancelled here).
	 * @param int|null       $year      Tax year (default: local year of the payment).
	 * @param string         $reason    Why $replaces is cancelled.
	 * @throws ReceiptError When the donor's details are incomplete or the donation is on a receipt already.
	 */
	private function issue( ReceiptType $type, array $items, ?Receipt $replaces, ?int $year = null, string $reason = self::REASON_CORRECTION ): Receipt {
		$first    = $items[0];
		$donor_id = $first->donor_id;
		$donor    = null === $donor_id ? null : $this->donations->find_donor( $donor_id );
		if ( null === $donor ) {
			throw new ReceiptError( ReceiptError::NO_DONOR );
		}
		$name = trim( ( $donor['first_name'] ?? '' ) . ' ' . ( $donor['last_name'] ?? '' ) );
		if ( ( '' === $name && '' === ( $donor['company'] ?? '' ) ) || '' === trim( $donor['street'] ?? '' ) || '' === trim( $donor['city'] ?? '' ) ) {
			throw new ReceiptError( ReceiptError::INCOMPLETE );
		}

		$now                   = ( $this->clock )();
		$receipt               = new Receipt();
		$receipt->public_id    = Uuid::v4();
		$receipt->type         = $type;
		$receipt->mode         = $first->mode;
		$receipt->donor_id     = $donor_id;
		$receipt->currency     = $first->amount->currency;
		$receipt->year         = $year ?? $this->time->year( (string) $first->paid_at );
		$receipt->series_year  = $this->time->year( $now );
		$receipt->issued_at    = gmdate( 'Y-m-d H:i:s', $now );
		$receipt->replaces_id  = $replaces?->id;
		$receipt->donation_ids = array_map( static fn( Donation $d ): int => $d->id, $items );
		$receipt->total_amount = array_sum( array_map( static fn( Donation $d ): int => (int) self::net( $d ), $items ) );
		$receipt->purpose      = $this->purpose( $items );
		$receipt->data         = $this->snapshot( $receipt, $items, $donor, $replaces );

		$lock = $this->lock();
		try {
			// Checked again under the lock: a parallel request may have issued one meanwhile.
			foreach ( $items as $donation ) {
				$current = $this->donations->find_donation_by_id( $donation->id );
				if ( null !== $current && null !== $current->receipt_id && $current->receipt_id !== $replaces?->id ) {
					throw new ReceiptError( ReceiptError::ALREADY );
				}
			}
			$this->number_and_insert( $receipt );
			if ( null !== $replaces ) {
				$this->cancel( $replaces, $reason );
			}
			foreach ( $items as $donation ) {
				$donation->receipt_id = $receipt->id;
				$this->donations->update_donation( $donation );
			}
		} finally {
			$lock->release();
		}

		try {
			$this->draw( $receipt );
		} catch ( \Throwable $e ) {
			// The receipt exists; the PDF is drawn again when it is downloaded or sent.
			$this->logger->error( 'receipts', 'Receipt PDF could not be drawn: ' . $e->getMessage(), array( 'receipt' => $receipt->number ) );
		}
		$this->audit?->record(
			'receipt.issued',
			'receipt',
			$receipt->public_id,
			array(
				'number' => $receipt->number,
				'type'   => $receipt->type->value,
			)
		);

		/**
		 * Fires after a receipt was issued (its PDF may still be missing).
		 *
		 * @param Receipt $receipt Receipt.
		 */
		do_action( 'dcz_receipt_issued', $receipt );
		return $receipt;
	}

	/**
	 * Takes the next free number and stores the receipt.
	 *
	 * @param Receipt $receipt Receipt without a number.
	 * @throws \RuntimeException When no number could be taken.
	 */
	private function number_and_insert( Receipt $receipt ): void {
		$pattern = (string) $this->settings->get( 'receipt_number_format' );
		for ( $attempt = 0; $attempt < self::ATTEMPTS; $attempt++ ) {
			$receipt->sequence       = $this->receipts->max_sequence( $receipt->mode, $receipt->series_year ) + 1;
			$receipt->number         = Numbering::format( $pattern, $receipt->series_year, $receipt->sequence, $receipt->mode );
			$receipt->data['number'] = $receipt->number;
			try {
				$receipt->id = $this->receipts->insert( $receipt );
				return;
			} catch ( ReceiptNumberTaken $e ) {
				unset( $e );
			}
		}
		throw new \RuntimeException( 'No free receipt number.' );
	}

	/**
	 * Marks a receipt cancelled and frees its donations (a corrected
	 * receipt takes the remaining ones right after).
	 *
	 * @param Receipt $receipt Receipt.
	 * @param string  $reason  Reason code.
	 * @param string  $note    Note for the audit log.
	 */
	private function cancel( Receipt $receipt, string $reason, string $note = '' ): void {
		$receipt->voided_at   = gmdate( 'Y-m-d H:i:s', ( $this->clock )() );
		$receipt->void_reason = substr( (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $reason ) ), 0, 40 );
		foreach ( $receipt->donation_ids as $id ) {
			$donation = $this->donations->find_donation_by_id( $id );
			if ( null !== $donation && $donation->receipt_id === $receipt->id ) {
				$donation->receipt_id = null;
				$this->donations->update_donation( $donation );
			}
		}
		$this->receipts->update( $receipt );
		$this->audit?->record(
			'receipt.voided',
			'receipt',
			$receipt->public_id,
			array(
				'number' => $receipt->number,
				'reason' => $receipt->void_reason,
				'note'   => self::note( $note ),
			)
		);
	}

	/**
	 * Draws and stores the PDF.
	 *
	 * @param Receipt $receipt Stored receipt.
	 * @return string PDF bytes.
	 * @throws \RuntimeException When it cannot be drawn or stored.
	 */
	private function draw( Receipt $receipt ): string {
		$data              = $receipt->data;
		$data['test']      = Mode::Test === $receipt->mode;
		$image             = (int) ( $data['signature_image'] ?? 0 );
		$logo              = (int) ( $data['logo_image'] ?? 0 );
		$bytes             = $this->renderer->render( $data, $image > 0 ? ( $this->image )( $image ) : '', $logo > 0 ? ( $this->image )( $logo ) : '' );
		$path              = $this->files->store( $bytes, $receipt->series_year );
		$receipt->pdf_path = $path;
		$this->receipts->update( $receipt );
		return $bytes;
	}

	/**
	 * Purpose: campaign purposes, else the default from the settings.
	 *
	 * @param list<Donation> $items Donations.
	 */
	private function purpose( array $items ): string {
		$purposes = array();
		foreach ( $items as $donation ) {
			$campaign = $this->campaigns->find( $donation->campaign_id );
			$purpose  = null === $campaign ? '' : trim( (string) $campaign->get( 'tax_receipt_purpose' ) );
			if ( '' !== $purpose ) {
				$purposes[ $purpose ] = $purpose;
			}
		}
		if ( array() === $purposes ) {
			$default = trim( (string) $this->settings->get( 'receipt_purpose' ) );
			// TODO(donate-cz): the default purpose must name a purpose of § 15 (1) ZDP that fits the organization (OPEN-QUESTIONS 101).
			$purposes[] = '' !== $default ? $default : __( 'Support of the public benefit activities of the recipient', 'donate-cz' );
		}
		return implode( "\n", $purposes );
	}

	/**
	 * Snapshot the PDF is drawn from.
	 *
	 * @param Receipt               $receipt  Receipt (number set later).
	 * @param list<Donation>        $items     Donations.
	 * @param array<string, string> $donor    Donor row.
	 * @param Receipt|null          $replaces Corrected receipt.
	 * @return array<string, mixed>
	 */
	private function snapshot( Receipt $receipt, array $items, array $donor, ?Receipt $replaces ): array {
		$title   = trim( (string) $this->settings->get( 'receipt_title' ) );
		$country = strtoupper( $donor['country'] ?? 'CZ' );
		$address = array_filter(
			array(
				trim( $donor['street'] ?? '' ),
				trim( trim( $donor['zip'] ?? '' ) . ' ' . trim( $donor['city'] ?? '' ) ),
				'' === $country || 'CZ' === $country ? '' : $country,
			),
			static fn( string $line ): bool => '' !== $line
		);
		$birth   = trim( $donor['birth_date'] ?? '' );
		$gifts   = array();
		foreach ( $items as $donation ) {
			$gifts[] = array(
				'date'   => $this->time->date( (string) $donation->paid_at ),
				'amount' => Money::of( (int) self::net( $donation ), $donation->amount->currency )->format( true ),
			);
		}
		return array(
			'title'           => '' !== $title ? $title : ( ReceiptType::Annual === $receipt->type
				/* translators: %d: year. */
				? sprintf( __( 'Annual donation receipt for %d', 'donate-cz' ), $receipt->year )
				: __( 'Donation receipt', 'donate-cz' ) ),
			'number'          => '',
			'replaces_number' => null === $replaces ? '' : $replaces->number,
			'organization'    => array(
				'name'    => (string) $this->settings->get( 'organization_name' ),
				'ico'     => (string) $this->settings->get( 'organization_ico' ),
				'address' => (string) $this->settings->get( 'organization_address' ),
			),
			'donor'           => array(
				'name'       => trim( ( $donor['first_name'] ?? '' ) . ' ' . ( $donor['last_name'] ?? '' ) ),
				'company'    => trim( $donor['company'] ?? '' ),
				'ico'        => trim( $donor['ico'] ?? '' ),
				'address'    => implode( "\n", $address ),
				'birth_date' => 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $birth, $m ) && '0000' !== $m[1] ? sprintf( '%d. %d. %s', (int) $m[3], (int) $m[2], $m[1] ) : '',
			),
			'donations'       => $gifts,
			'total'           => Money::of( $receipt->total_amount, $receipt->currency )->format( true ),
			'purpose'         => $receipt->purpose,
			'intro'           => (string) $this->settings->get( 'receipt_intro' ),
			'footer'          => (string) $this->settings->get( 'receipt_footer' ),
			'place'           => (string) $this->settings->get( 'receipt_place' ),
			'signatory'       => (string) $this->settings->get( 'receipt_signatory' ),
			'signature_image' => (int) $this->settings->get( 'receipt_signature_image' ),
			'logo_image'      => (int) $this->settings->get( 'receipt_logo_image' ),
			'page_footer'     => (string) $this->settings->get( 'receipt_page_footer' ),
			'year'            => (string) $receipt->year,
			'issued_date'     => $this->time->date( $receipt->issued_at ),
		);
	}

	/**
	 * Takes the numbering lock.
	 *
	 * @throws \RuntimeException When another request holds it too long.
	 */
	private function lock(): Lock {
		$lock = ( $this->locks )( self::LOCK );
		if ( ! $lock->acquire() ) {
			throw new \RuntimeException( 'The receipt numbering is locked by another request.' );
		}
		return $lock;
	}
}
