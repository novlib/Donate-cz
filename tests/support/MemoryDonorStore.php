<?php
/**
 * In-memory donor store over the in-memory donation and receipt stores.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Support;

use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\TotalsScope;
use DonateCZ\Repositories\DonorScrub;
use DonateCZ\Repositories\DonorStore;
use DonateCZ\Repositories\WpdbDonorStore;

/**
 * Mirrors WpdbDonorStore on the arrays of MemoryDonationStore and
 * MemoryReceiptStore, so services can be tested end to end.
 */
final class MemoryDonorStore implements DonorStore {

	/** Every donor column with its default. */
	private const DEFAULTS = array(
		'public_id'            => '',
		'email'                => '',
		'first_name'           => '',
		'last_name'            => '',
		'company'              => '',
		'ico'                  => '',
		'dic'                  => '',
		'phone'                => '',
		'street'               => '',
		'city'                 => '',
		'zip'                  => '',
		'country'              => 'CZ',
		'birth_date'           => '',
		'annual_receipt'       => '0',
		'status'               => 'active',
		'tags'                 => '',
		'marketing_consent'    => '0',
		'consent_at'           => '',
		'consent_text_version' => '',
		'anonymize_after'      => '',
		'created_at'           => '2027-01-01 00:00:00',
		'updated_at'           => '',
	);

	/** @var array<int, array{id: int, donor: int, user_id: int, text: string, created_at: string}> */
	public array $notes = array();

	/** @var array<int, int> Token rows: token ID => donor ID. */
	public array $tokens = array();

	/** @var array<int, array{donation_id: int, counterparty_name: string, message: string}> */
	public array $bank = array();

	public function __construct( private MemoryDonationStore $donations, private MemoryReceiptStore $receipts ) {
	}

	public function find( int $id ): ?array {
		if ( ! isset( $this->donations->donors[ $id ] ) ) {
			return null;
		}
		$row = array_map( static fn( $v ): string => (string) $v, $this->donations->donors[ $id ] + self::DEFAULTS );
		if ( '' === $row['public_id'] ) {
			$row['public_id']                            = 'donor-' . $id;
			$this->donations->donors[ $id ]['public_id'] = $row['public_id'];
		}
		return array( 'id' => (string) $id ) + $row;
	}

	public function id_by_public_id( string $public_id ): ?int {
		foreach ( array_keys( $this->donations->donors ) as $id ) {
			if ( ( $this->find( $id )['public_id'] ?? '' ) === $public_id ) {
				return $id;
			}
		}
		return null;
	}

	public function update( int $id, array $fields, string $now ): void {
		foreach ( $fields as $column => $value ) {
			if ( in_array( $column, WpdbDonorStore::COLUMNS, true ) ) {
				$this->donations->donors[ $id ][ $column ] = $value;
			}
		}
		$this->donations->donors[ $id ]['updated_at'] = $now;
	}

	public function lifetime( int $id, ?TotalsScope $scope = null ): array {
		$scope = $scope ?? TotalsScope::live();
		$out   = array(
			'count'  => 0,
			'totals' => array(),
			'first'  => '',
			'last'   => '',
		);
		foreach ( $this->donations->donations as $row ) {
			if ( $id !== (int) $row['donor_id'] || ! $scope->includes( (string) $row['mode'] )
				|| ! in_array( $row['status'], array( DonationStatus::Paid->value, DonationStatus::PartiallyRefunded->value ), true ) ) {
				continue;
			}
			$currency                   = (string) $row['currency'];
			$out['totals'][ $currency ] = ( $out['totals'][ $currency ] ?? 0 ) + TotalsScope::net( $row );
			++$out['count'];
			$paid         = (string) $row['paid_at'];
			$out['first'] = '' === $out['first'] || $paid < $out['first'] ? $paid : $out['first'];
			$out['last']  = $paid > $out['last'] ? $paid : $out['last'];
		}
		return $out;
	}

	public function notes( int $id ): array {
		$out = array();
		foreach ( array_reverse( $this->notes ) as $note ) {
			if ( $id === $note['donor'] ) {
				$out[] = array(
					'id'         => $note['id'],
					'user_id'    => $note['user_id'],
					'text'       => $note['text'],
					'created_at' => $note['created_at'],
				);
			}
		}
		return $out;
	}

	public function add_note( int $id, int $user_id, string $text, string $now ): void {
		$note_id                 = count( $this->notes ) + 1;
		$this->notes[ $note_id ] = array(
			'id'         => $note_id,
			'donor'      => $id,
			'user_id'    => $user_id,
			'text'       => $text,
			'created_at' => $now,
		);
	}

	public function refresh_summary( int $id = 0 ): void {
		foreach ( array_keys( $this->donations->donors ) as $donor ) {
			if ( $id > 0 && $id !== (int) $donor ) {
				continue;
			}
			$sum = array(
				'total_donated'     => 0,
				'donations_count'   => 0,
				'first_donation_at' => null,
				'last_donation_at'  => null,
			);
			foreach ( $this->donations->donations as $row ) {
				if ( (int) $donor !== (int) $row['donor_id'] || Mode::Live->value !== $row['mode'] || 'CZK' !== $row['currency']
					|| ! in_array( $row['status'], array( DonationStatus::Paid->value, DonationStatus::PartiallyRefunded->value ), true ) ) {
					continue;
				}
				$sum['total_donated']    += max( 0, (int) $row['amount'] + (int) $row['fee_covered_amount'] - (int) $row['refunded_amount'] );
				$sum['donations_count']  += 1;
				$paid                     = (string) $row['paid_at'];
				$sum['first_donation_at'] = null === $sum['first_donation_at'] || $paid < $sum['first_donation_at'] ? $paid : $sum['first_donation_at'];
				$sum['last_donation_at']  = null === $sum['last_donation_at'] || $paid > $sum['last_donation_at'] ? $paid : $sum['last_donation_at'];
			}
			$this->donations->donors[ $donor ] = $sum + $this->donations->donors[ $donor ];
		}
	}

	public function reassign( int $from, int $to ): void {
		foreach ( $this->donations->donations as $key => $row ) {
			if ( $from === (int) $row['donor_id'] ) {
				$this->donations->donations[ $key ]['donor_id'] = $to;
			}
		}
		foreach ( $this->donations->subscriptions as $key => $row ) {
			if ( $from === (int) $row['donor_id'] ) {
				$this->donations->subscriptions[ $key ]['donor_id'] = $to;
			}
		}
		foreach ( $this->receipts->rows as $key => $row ) {
			if ( $from === (int) $row['donor_id'] ) {
				$this->receipts->rows[ $key ]['donor_id'] = $to;
			}
		}
		foreach ( $this->notes as $key => $note ) {
			if ( $from === $note['donor'] ) {
				$this->notes[ $key ]['donor'] = $to;
			}
		}
		foreach ( $this->tokens as $key => $donor ) {
			if ( $from === $donor ) {
				$this->tokens[ $key ] = $to;
			}
		}
		$this->refresh_summary( $to );
	}

	public function delete( int $id ): void {
		unset( $this->donations->donors[ $id ] );
	}

	public function scrub_activity( int $id ): void {
		$ids = array();
		foreach ( $this->donations->donations as $key => $row ) {
			if ( $id === (int) $row['donor_id'] ) {
				$ids[] = (int) $key;
				$this->donations->donations[ $key ]['message']         = null;
				$this->donations->donations[ $key ]['dedication_name'] = '';
				$this->donations->donations[ $key ]['dedication_type'] = '';
				$this->donations->donations[ $key ]['form_fields']     = null;
				$this->donations->donations[ $key ]['ip_hash']         = '';
				$this->donations->donations[ $key ]['utm']             = null;
			}
		}
		foreach ( $this->bank as $key => $row ) {
			if ( in_array( $row['donation_id'], $ids, true ) ) {
				$this->bank[ $key ]['counterparty_name'] = '';
				$this->bank[ $key ]['message']           = '';
			}
		}
		$this->notes  = array_filter( $this->notes, static fn( array $n ): bool => $id !== $n['donor'] );
		$this->tokens = array_filter( $this->tokens, static fn( int $d ): bool => $id !== $d );
	}

	public function scrub_receipts( int $id ): array {
		$paths = array();
		foreach ( $this->receipts->rows as $key => $row ) {
			if ( $id !== (int) $row['donor_id'] ) {
				continue;
			}
			$data                                 = is_string( $row['data'] ) ? json_decode( $row['data'], true ) : $row['data'];
			$this->receipts->rows[ $key ]['data'] = (string) json_encode( DonorScrub::receipt_data( is_array( $data ) ? $data : array() ) );
			if ( '' !== (string) $row['pdf_path'] ) {
				$paths[] = (string) $row['pdf_path'];
			}
			$this->receipts->rows[ $key ]['pdf_path'] = '';
		}
		return $paths;
	}

	public function due_anonymization( string $now, int $limit ): array {
		$ids = array();
		foreach ( array_keys( $this->donations->donors ) as $id ) {
			$row = $this->find( $id );
			if ( null !== $row && '' !== $row['anonymize_after'] && $row['anonymize_after'] <= $now && 'anonymized' !== $row['status'] ) {
				$ids[] = $id;
			}
		}
		return array_slice( $ids, 0, $limit );
	}

	public function inactive( string $before, int $limit ): array {
		$ids = array();
		foreach ( array_keys( $this->donations->donors ) as $id ) {
			$row = $this->find( $id );
			if ( null === $row || 'active' !== $row['status'] || $row['created_at'] >= $before ) {
				continue;
			}
			foreach ( $this->donations->donations as $donation ) {
				if ( $id === (int) $donation['donor_id'] && (string) $donation['created_at'] >= $before ) {
					continue 2;
				}
			}
			$ids[] = $id;
		}
		return array_slice( $ids, 0, $limit );
	}

	public function ids_by_email( string $email ): array {
		$email = strtolower( trim( $email ) );
		$ids   = array();
		foreach ( array_keys( $this->donations->donors ) as $id ) {
			if ( ( $this->donations->donors[ $id ]['email'] ?? '' ) === $email ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	public function tag_columns(): array {
		$out = array();
		foreach ( $this->donations->donors as $row ) {
			$tags = (string) ( $row['tags'] ?? '' );
			if ( '' !== $tags ) {
				$out[] = $tags;
			}
		}
		return $out;
	}
}
