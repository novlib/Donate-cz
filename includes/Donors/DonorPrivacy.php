<?php
/**
 * Donor anonymization, retention and the WordPress privacy tools.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Donors;

defined( 'ABSPATH' ) || exit;

use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Settings;
use DonateCZ\Domain\Money;
use DonateCZ\Receipts\ReceiptFiles;
use DonateCZ\Repositories\DonationStore;
use DonateCZ\Repositories\DonorScrub;
use DonateCZ\Repositories\DonorStore;
use DonateCZ\Repositories\ReceiptStore;

/**
 * Anonymization (OPEN-QUESTIONS 109, 111, 113; spec 14.4):
 * - donations and receipts are kept, so reports and the receipt series
 *   stay complete;
 * - what no receipt needs is removed at once (phone, messages,
 *   dedications, IP hashes, UTM, notes, tags, sign-in links, marketing
 *   consent, payer details of bank movements);
 * - a donor with receipts is "restricted": name, address and e-mail stay
 *   for the receipts, the donor can no longer sign in and a new donation
 *   creates a new donor;
 * - receipts are never changed or deleted automatically. The archiving
 *   period (setting, default 10 years) runs from the end of the year of
 *   the latest receipt; when it is over, the administration warns and
 *   an administrator finishes the anonymization by hand, which also
 *   scrubs the receipt snapshots and deletes the PDFs.
 *
 * TODO(donate-cz): the archiving period of receipts must be confirmed by a
 * tax adviser (OPEN-QUESTIONS 113).
 */
final class DonorPrivacy {

	public const ANONYMIZED = 'anonymized';
	public const RESTRICTED = 'restricted';
	public const MISSING    = 'missing';

	/**
	 * Reasons an administrator gives by hand (the only ones that may touch receipts).
	 */
	public const MANUAL = array( 'admin' );

	/**
	 * Donors per cron batch.
	 */
	private const BATCH = 50;

	/**
	 * Site time zone (the receipt year).
	 *
	 * @var \DateTimeZone
	 */
	private \DateTimeZone $zone;

	/**
	 * Constructor.
	 *
	 * @param DonorStore                    $donors     Donors.
	 * @param DonationStore                 $donations  Donations (export).
	 * @param ReceiptStore                  $receipts   Receipts.
	 * @param ReceiptFiles                  $files      PDF storage.
	 * @param Settings                      $settings   Retention settings.
	 * @param AuditLog                      $audit      Audit log.
	 * @param \Closure(): int               $clock      Unix time.
	 * @param \Closure(): list<string>|null $processors Names of the enabled payment gateways (privacy policy).
	 * @param \DateTimeZone|null            $zone       Site time zone (default Europe/Prague).
	 */
	public function __construct(
		private DonorStore $donors,
		private DonationStore $donations,
		private ReceiptStore $receipts,
		private ReceiptFiles $files,
		private Settings $settings,
		private AuditLog $audit,
		private \Closure $clock,
		private ?\Closure $processors = null,
		?\DateTimeZone $zone = null
	) {
		$this->zone = $zone ?? new \DateTimeZone( 'Europe/Prague' );
	}

	/**
	 * Hooks the WordPress privacy tools.
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'add_eraser' ) );
		add_action( 'admin_init', array( $this, 'policy_content' ) );
	}

	/**
	 * Anonymizes a donor as far as the receipts allow.
	 *
	 * @param int    $id     Donor ID.
	 * @param string $reason Why (admin, request, inactive).
	 * @return string self::ANONYMIZED, self::RESTRICTED or self::MISSING.
	 */
	public function anonymize( int $id, string $reason ): string {
		$donor = $this->donors->find( $id );
		if ( null === $donor ) {
			return self::MISSING;
		}
		if ( self::ANONYMIZED === ( $donor['status'] ?? '' ) ) {
			return self::ANONYMIZED;
		}
		$utc       = gmdate( 'Y-m-d H:i:s', ( $this->clock )() );
		$reason    = (string) preg_replace( '/[^a-z_]/', '', $reason );
		$public_id = (string) ( $donor['public_id'] ?? '' );
		$this->donors->scrub_activity( $id );

		$has_receipts = array() !== $this->receipts->for_donor( $id );
		$until        = $this->receipts_kept_until( $id );
		// Receipts are touched only by an administrator and only after the archiving period.
		if ( $has_receipts && ( $until > $utc || ! in_array( $reason, self::MANUAL, true ) ) ) {
			$this->donors->update( $id, DonorScrub::restricted( $until ), $utc );
			$this->audit->record(
				'donor.restricted',
				'donor',
				$public_id,
				array(
					'reason' => $reason,
					'until'  => $until,
				)
			);
			/**
			 * Fires when a donor's data was reduced to what the receipts need.
			 *
			 * @param int    $id    Donor ID.
			 * @param string $until UTC end of the archiving period.
			 */
			do_action( 'dcz_donor_restricted', $id, $until );
			return self::RESTRICTED;
		}

		if ( $has_receipts ) {
			foreach ( $this->donors->scrub_receipts( $id ) as $path ) {
				$this->files->delete( $path );
			}
		}
		$this->donors->update( $id, DonorScrub::anonymized( $public_id ), $utc );
		$this->audit->record(
			'donor.anonymized',
			'donor',
			$public_id,
			array(
				'reason'   => $reason,
				'receipts' => $has_receipts,
			)
		);
		/**
		 * Fires after a donor was anonymized.
		 *
		 * @param int $id Donor ID.
		 */
		do_action( 'dcz_donor_anonymized', $id );
		return self::ANONYMIZED;
	}

	/**
	 * UTC end of the archiving period of the donor's receipts: the end of
	 * the local year of the latest valid receipt (of any receipt when all
	 * are cancelled) plus the set number of years; '' without receipts.
	 *
	 * @param int $id Donor ID.
	 */
	public function receipts_kept_until( int $id ): string {
		$valid = '';
		$any   = '';
		foreach ( $this->receipts->for_donor( $id ) as $receipt ) {
			$any = max( $any, $receipt->issued_at );
			if ( $receipt->is_valid() ) {
				$valid = max( $valid, $receipt->issued_at );
			}
		}
		$last = '' !== $valid ? $valid : $any;
		if ( '' === $last ) {
			return '';
		}
		$years = max( 1, (int) $this->settings->get( 'receipt_retention_years' ) );
		$year  = (int) ( new \DateTimeImmutable( $last, new \DateTimeZone( 'UTC' ) ) )->setTimezone( $this->zone )->format( 'Y' );
		$end   = new \DateTimeImmutable( ( $year + 1 + $years ) . '-01-01 00:00:00', $this->zone );
		return $end->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Last local day of the archiving period ("2037-12-31") for messages.
	 *
	 * @param string $until UTC end from receipts_kept_until().
	 */
	public function archive_end( string $until ): string {
		if ( '' === $until ) {
			return '';
		}
		return ( new \DateTimeImmutable( $until, new \DateTimeZone( 'UTC' ) ) )->setTimezone( $this->zone )->modify( '-1 second' )->format( 'Y-m-d' );
	}

	/**
	 * Restricted donors whose archiving period is over (the administration
	 * warns about them; nothing is removed automatically).
	 */
	public function due_count(): int {
		return count( $this->donors->due_anonymization( gmdate( 'Y-m-d H:i:s', ( $this->clock )() ), 1000 ) );
	}

	/**
	 * Daily task: when switched on, anonymizes donors without a donation
	 * for the set number of years (restricted if they have receipts), and
	 * counts donors waiting for an administrator.
	 *
	 * @return array{due: int, inactive: int}
	 */
	public function run(): array {
		$now      = ( $this->clock )();
		$inactive = 0;
		if ( (bool) $this->settings->get( 'donor_retention_enabled' ) ) {
			$years  = max( 1, (int) $this->settings->get( 'donor_retention_years' ) );
			$before = strtotime( gmdate( 'Y-m-d H:i:s', $now ) . ' UTC -' . $years . ' years' );
			foreach ( $this->donors->inactive( gmdate( 'Y-m-d H:i:s', false === $before ? 0 : $before ), self::BATCH ) as $id ) {
				$this->anonymize( $id, 'inactive' );
				++$inactive;
			}
		}
		return array(
			'due'      => $this->due_count(),
			'inactive' => $inactive,
		);
	}

	/**
	 * Registers the exporter.
	 *
	 * @param mixed $exporters Exporters.
	 * @return array<mixed>
	 */
	public function add_exporter( mixed $exporters ): array {
		$exporters              = is_array( $exporters ) ? $exporters : array();
		$exporters['donate-cz'] = array(
			'exporter_friendly_name' => __( 'Donate CZ: donations', 'donate-cz' ),
			'callback'               => array( $this, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Registers the eraser.
	 *
	 * @param mixed $erasers Erasers.
	 * @return array<mixed>
	 */
	public function add_eraser( mixed $erasers ): array {
		$erasers              = is_array( $erasers ) ? $erasers : array();
		$erasers['donate-cz'] = array(
			'eraser_friendly_name' => __( 'Donate CZ: donations', 'donate-cz' ),
			'callback'             => array( $this, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Personal data of an e-mail address (WordPress exporter).
	 *
	 * @param string $email E-mail.
	 * @param int    $page  Page (all data fits on one).
	 * @return array{data: list<array{group_id: string, group_label: string, item_id: string, data: list<array{name: string, value: string}>}>, done: bool}
	 */
	public function export( string $email, int $page = 1 ): array {
		unset( $page );
		$items = array();
		foreach ( $this->donors->ids_by_email( $email ) as $id ) {
			$donor = $this->donors->find( $id );
			if ( null === $donor ) {
				continue;
			}
			$fields = array(
				'email'      => __( 'E-mail', 'donate-cz' ),
				'first_name' => __( 'First name', 'donate-cz' ),
				'last_name'  => __( 'Last name', 'donate-cz' ),
				'company'    => __( 'Company', 'donate-cz' ),
				'ico'        => __( 'Company ID', 'donate-cz' ),
				'phone'      => __( 'Phone', 'donate-cz' ),
				'street'     => __( 'Street and number', 'donate-cz' ),
				'city'       => __( 'City', 'donate-cz' ),
				'zip'        => __( 'Postal code', 'donate-cz' ),
				'birth_date' => __( 'Date of birth', 'donate-cz' ),
				'consent_at' => __( 'Marketing consent given', 'donate-cz' ),
			);
			$data   = array();
			foreach ( $fields as $column => $label ) {
				if ( '' !== (string) ( $donor[ $column ] ?? '' ) ) {
					$data[] = array(
						'name'  => $label,
						'value' => (string) $donor[ $column ],
					);
				}
			}
			$items[] = array(
				'group_id'    => 'dcz-donor',
				'group_label' => __( 'Donor', 'donate-cz' ),
				'item_id'     => 'dcz-donor-' . (string) ( $donor['public_id'] ?? $id ),
				'data'        => $data,
			);
			foreach ( $this->donations->donor_donations( $id, 1000 ) as $donation ) {
				$row = array(
					array(
						'name'  => __( 'Date', 'donate-cz' ),
						'value' => (string) ( $donation->paid_at ?? $donation->created_at ),
					),
					array(
						'name'  => __( 'Amount', 'donate-cz' ),
						'value' => $donation->charged_amount()->format(),
					),
					array(
						'name'  => __( 'Status', 'donate-cz' ),
						'value' => $donation->status->label(),
					),
				);
				if ( '' !== $donation->message ) {
					$row[] = array(
						'name'  => __( 'Message', 'donate-cz' ),
						'value' => $donation->message,
					);
				}
				if ( '' !== $donation->dedication_name ) {
					$row[] = array(
						'name'  => __( 'Dedication', 'donate-cz' ),
						'value' => $donation->dedication_name,
					);
				}
				foreach ( $donation->form_fields as $field ) {
					$row[] = array(
						'name'  => $field['label'],
						'value' => $field['value'],
					);
				}
				$items[] = array(
					'group_id'    => 'dcz-donations',
					'group_label' => __( 'Donations', 'donate-cz' ),
					'item_id'     => 'dcz-donation-' . $donation->public_id,
					'data'        => $row,
				);
			}
			foreach ( $this->receipts->for_donor( $id ) as $receipt ) {
				$items[] = array(
					'group_id'    => 'dcz-receipts',
					'group_label' => __( 'Donation receipts', 'donate-cz' ),
					'item_id'     => 'dcz-receipt-' . $receipt->public_id,
					'data'        => array(
						array(
							'name'  => __( 'Number', 'donate-cz' ),
							'value' => $receipt->number,
						),
						array(
							'name'  => __( 'Amount', 'donate-cz' ),
							'value' => Money::of( $receipt->total_amount, $receipt->currency )->format(),
						),
						array(
							'name'  => __( 'Issued', 'donate-cz' ),
							'value' => $receipt->issued_at,
						),
					),
				);
			}
		}
		return array(
			'data' => $items,
			'done' => true,
		);
	}

	/**
	 * Erases the data of an e-mail address (WordPress eraser).
	 *
	 * @param string $email E-mail.
	 * @param int    $page  Page (one is enough).
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public function erase( string $email, int $page = 1 ): array {
		unset( $page );
		$removed  = false;
		$retained = false;
		$messages = array();
		foreach ( $this->donors->ids_by_email( $email ) as $id ) {
			$result = $this->anonymize( $id, 'request' );
			if ( self::RESTRICTED === $result ) {
				$retained   = true;
				$removed    = true;
				$until      = (string) ( $this->donors->find( $id )['anonymize_after'] ?? '' );
				$messages[] = sprintf(
					/* translators: %s: date. */
					__( 'Donate CZ: the name, address and e-mail are kept because donation receipts must be archived until %s. Everything else was removed. Receipts are never deleted automatically; after that date the administrator is reminded to finish the anonymization.', 'donate-cz' ),
					$this->archive_end( $until )
				);
			} elseif ( self::ANONYMIZED === $result ) {
				$removed = true;
			}
		}
		return array(
			'items_removed'  => $removed,
			'items_retained' => $retained,
			'messages'       => $messages,
			'done'           => true,
		);
	}

	/**
	 * Suggested text for the privacy policy page (spec 14.4).
	 */
	public function policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content( __( 'Donate CZ', 'donate-cz' ), wp_kses_post( wpautop( esc_html( self::policy_text( null === $this->processors ? array() : ( $this->processors )() ) ), false ) ) );
	}

	/**
	 * The suggested text (plain, paragraphs separated by blank lines).
	 *
	 * @param list<string> $processors Enabled payment gateways.
	 */
	public static function policy_text( array $processors ): string {
		$gateways = array() === $processors
			? __( 'Payments are processed by the payment gateway you choose. We never see or store card numbers.', 'donate-cz' )
			: sprintf(
				/* translators: %s: comma-separated list of payment gateways. */
				__( 'Payments are processed by the payment gateway you choose: %s. We never see or store card numbers.', 'donate-cz' ),
				implode( ', ', $processors )
			);
		return implode(
			"\n\n",
			array(
				__( 'When you donate, we store your name, e-mail address and the details of the donation. If you ask for a donation receipt, we also store your address and, if you enter them, your company ID and date of birth. A phone number and a message are optional.', 'donate-cz' ),
				$gateways,
				__( 'We store your IP address only as a salted hash to protect the form against abuse. Donation receipts are archived for the period the law requires; you can ask for your data to be exported or erased, and data that is not needed for receipts is erased at once.', 'donate-cz' ),
			)
		);
	}
}
