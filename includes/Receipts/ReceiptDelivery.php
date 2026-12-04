<?php
/**
 * E-mail delivery of donation receipts.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Receipts;

defined( 'ABSPATH' ) || exit;

use DonateCZ\Core\Logger;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Receipt;
use DonateCZ\Emails\EmailSettings;
use DonateCZ\Emails\Notifications;
use DonateCZ\Repositories\ReceiptStore;

/**
 * Sends receipts to donors (OPEN-QUESTIONS 100):
 * - automatically right after they are issued, unless the "send
 *   automatically" setting is off (then the administrator sends them);
 * - a cancelled receipt is announced to the administrators and, when the
 *   donor already received it, to the donor (OPEN-QUESTIONS 98);
 * - a corrected receipt replaces the old one in the donor's mailbox.
 *
 * A receipt counts as sent once the e-mail was accepted (sent_at); a
 * failure leaves it unsent for the "Send unsent" action and never breaks
 * the payment that issued it.
 */
final class ReceiptDelivery {

	/**
	 * Constructor.
	 *
	 * @param ReceiptService     $service       Receipts.
	 * @param ReceiptStore       $receipts      Storage.
	 * @param Notifications      $notifications E-mails.
	 * @param Settings           $settings      Settings.
	 * @param Logger             $logger        Logger.
	 * @param \Closure(): string $portal_url  Donor portal URL ('' = none).
	 * @param \Closure(): int    $clock       Unix time.
	 */
	public function __construct(
		private ReceiptService $service,
		private ReceiptStore $receipts,
		private Notifications $notifications,
		private Settings $settings,
		private Logger $logger,
		private \Closure $portal_url,
		private \Closure $clock
	) {
	}

	/**
	 * Hooks the receipt events.
	 */
	public function register(): void {
		add_action( 'dcz_receipt_issued', array( $this, 'issued' ) );
		add_action( 'dcz_receipt_voided', array( $this, 'voided' ), 10, 2 );
		add_action( 'dcz_receipt_corrected', array( $this, 'corrected' ), 10, 3 );
	}

	/**
	 * Whether receipts go out without the administrator.
	 */
	public function automatic(): bool {
		return (bool) $this->settings->get( 'receipts_auto_send' );
	}

	/**
	 * A receipt was issued.
	 *
	 * @param Receipt $receipt Receipt.
	 */
	public function issued( Receipt $receipt ): void {
		if ( $this->automatic() ) {
			$this->send( $receipt );
		}
	}

	/**
	 * Sends a valid receipt to its donor with the PDF attached.
	 *
	 * @param Receipt $receipt Receipt.
	 * @param bool    $force   Send even when the e-mail template is switched off (administrator).
	 */
	public function send( Receipt $receipt, bool $force = false ): bool {
		if ( ! $receipt->is_valid() ) {
			return false;
		}
		try {
			$pdf = $this->service->pdf( $receipt );
		} catch ( \Throwable $e ) {
			$this->logger->error( 'receipts', 'Receipt could not be sent: ' . $e->getMessage(), array( 'receipt' => $receipt->number ) );
			return false;
		}

		$note     = '';
		$replaced = null === $receipt->replaces_id ? null : $this->receipts->find( $receipt->replaces_id );
		if ( null !== $replaced ) {
			/* translators: %s: number of the cancelled receipt. */
			$note = sprintf( __( 'This receipt replaces receipt %s, which is no longer valid.', 'donate-cz' ), $replaced->number );
		}

		if ( ! $this->notifications->receipt( EmailSettings::DONOR_RECEIPT, $receipt, $note, ( $this->portal_url )(), $pdf, $force ) ) {
			return false;
		}
		$receipt->sent_at = gmdate( 'Y-m-d H:i:s', ( $this->clock )() );
		$this->receipts->update( $receipt );
		return true;
	}

	/**
	 * A receipt was cancelled without replacement.
	 *
	 * @param Receipt $receipt Cancelled receipt.
	 * @param string  $reason  Reason code.
	 */
	public function voided( Receipt $receipt, string $reason ): void {
		$note = self::reason( $reason );
		if ( null !== $receipt->sent_at ) {
			$this->notifications->receipt( EmailSettings::DONOR_RECEIPT_VOIDED, $receipt, $note );
		}
		$this->notifications->receipt( EmailSettings::ADMIN_RECEIPT_VOIDED, $receipt, $note );
	}

	/**
	 * A receipt was replaced by a corrected one.
	 *
	 * @param Receipt $corrected New receipt.
	 * @param Receipt $receipt   Cancelled receipt.
	 * @param string  $reason    Reason code.
	 */
	public function corrected( Receipt $corrected, Receipt $receipt, string $reason ): void {
		$note = trim(
			self::reason( $reason ) . ' ' .
			/* translators: %s: number of the corrected receipt. */
			sprintf( __( 'It was replaced by the corrected receipt %s.', 'donate-cz' ), $corrected->number )
		);
		// With automatic sending the donor already got the corrected receipt, which says what it replaces.
		if ( null !== $receipt->sent_at && null === $corrected->sent_at ) {
			$this->notifications->receipt( EmailSettings::DONOR_RECEIPT_VOIDED, $receipt, $note );
		}
		$this->notifications->receipt( EmailSettings::ADMIN_RECEIPT_VOIDED, $receipt, $note );
	}

	/**
	 * Sends receipts that have not gone out yet (administrator action).
	 *
	 * @param int $limit Most receipts in one run.
	 * @return array{sent: int, failed: int, done: bool}
	 */
	public function send_unsent( int $limit = 20 ): array {
		$sent   = 0;
		$failed = 0;
		$items  = $this->receipts->unsent( $limit );
		foreach ( $items as $receipt ) {
			if ( $this->send( $receipt, true ) ) {
				++$sent;
			} else {
				++$failed;
			}
		}
		return array(
			'sent'   => $sent,
			'failed' => $failed,
			'done'   => count( $items ) < $limit || 0 === $sent,
		);
	}

	/**
	 * Day in January from which the annual run starts (setting, 1–31).
	 */
	public function annual_day(): int {
		return max( 1, min( 31, (int) $this->settings->get( 'receipt_annual_day' ) ) );
	}

	/**
	 * Reminds the administrators that annual receipts wait for them.
	 *
	 * @param int $year Tax year.
	 */
	public function remind_annual( int $year ): bool {
		return $this->notifications->annual_receipts_due( $year );
	}

	/**
	 * Sentence explaining a cancellation to the reader.
	 *
	 * @param string $reason Reason code.
	 */
	public static function reason( string $reason ): string {
		return match ( $reason ) {
			ReceiptService::REASON_REFUND     => __( 'The donation was refunded.', 'donate-cz' ),
			ReceiptService::REASON_CORRECTION => __( 'The details on the receipt were corrected.', 'donate-cz' ),
			'wrong_details'                   => __( 'The details on the receipt were not correct.', 'donate-cz' ),
			'duplicate'                       => __( 'The receipt was issued twice by mistake.', 'donate-cz' ),
			'not_a_donation'                  => __( 'The payment was not a donation.', 'donate-cz' ),
			'returned_outside'                => __( 'The donation was returned.', 'donate-cz' ),
			default                           => __( 'The receipt was cancelled by the administrator.', 'donate-cz' ),
		};
	}

	/**
	 * Labels of the reasons the administrator chooses from.
	 *
	 * @return array<string, string> Code => label.
	 */
	public static function admin_reasons(): array {
		return array(
			'wrong_details'    => __( 'Wrong donor or donation details', 'donate-cz' ),
			'duplicate'        => __( 'Issued twice by mistake', 'donate-cz' ),
			'not_a_donation'   => __( 'The payment is not a donation', 'donate-cz' ),
			'returned_outside' => __( 'Donation returned outside the plugin', 'donate-cz' ),
			'other'            => __( 'Other (see the note)', 'donate-cz' ),
		);
	}
}
