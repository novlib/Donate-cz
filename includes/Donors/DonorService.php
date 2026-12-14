<?php
/**
 * Donor administration: edits, tags, notes and merging duplicates.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Donors;

defined( 'ABSPATH' ) || exit;

use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Settings;
use DonateCZ\Repositories\DonorStore;

/**
 * The caller checks the nonce and the capability; this class validates
 * every value and records changes in the audit log (spec 5, item 4).
 */
final class DonorService {

	/**
	 * Editable fields: name => max length.
	 */
	public const FIELDS = array(
		'email'      => 191,
		'first_name' => 100,
		'last_name'  => 100,
		'company'    => 200,
		'ico'        => 8,
		'dic'        => 14,
		'phone'      => 30,
		'street'     => 200,
		'city'       => 100,
		'zip'        => 10,
		'country'    => 2,
		'birth_date' => 10,
	);

	public const MAX_TAGS    = 20;
	public const TAG_LENGTH  = 40;
	public const NOTE_LENGTH = 2000;

	/**
	 * Constructor.
	 *
	 * @param DonorStore      $donors Donors.
	 * @param AuditLog        $audit  Audit log.
	 * @param \Closure(): int $clock  Unix time.
	 */
	public function __construct(
		private DonorStore $donors,
		private AuditLog $audit,
		private \Closure $clock
	) {
	}

	/**
	 * Validates and stores the donor's details.
	 *
	 * @param int          $id    Donor ID.
	 * @param array<mixed> $input Unslashed form fields.
	 * @return array<string, string> Errors by field (empty = saved).
	 */
	public function update( int $id, array $input ): array {
		$donor = $this->donors->find( $id );
		if ( null === $donor || 'active' !== ( $donor['status'] ?? '' ) ) {
			return array( '' => __( 'Only active donors can be edited.', 'donate-cz' ) );
		}
		[ $values, $errors ] = self::validate( $input, (int) ( $this->clock )() );
		if ( array() !== $errors ) {
			return $errors;
		}
		$values['tags'] = self::tags_to_column( self::parse_tags( is_string( $input['tags'] ?? null ) ? $input['tags'] : '' ) );

		$changed = array_keys( array_diff_assoc( $values, array_intersect_key( $donor, $values ) ) );
		if ( array() === $changed ) {
			return array();
		}
		$this->donors->update( $id, $values, $this->now() );
		// Field names only: the audit log never holds the personal data itself.
		$this->audit->record( 'donor.updated', 'donor', (string) $donor['public_id'], array( 'fields' => $changed ) );
		/**
		 * Fires after an administrator changed a donor's details.
		 *
		 * @param int $id Donor ID.
		 */
		do_action( 'dcz_donor_updated', $id );
		return array();
	}

	/**
	 * Adds a note by the current user.
	 *
	 * @param int    $id      Donor ID.
	 * @param int    $user_id Author.
	 * @param string $text    Raw text.
	 */
	public function add_note( int $id, int $user_id, string $text ): bool {
		$text = trim( sanitize_textarea_field( $text ) );
		if ( '' === $text || null === $this->donors->find( $id ) ) {
			return false;
		}
		$this->donors->add_note( $id, $user_id, mb_substr( $text, 0, self::NOTE_LENGTH ), $this->now() );
		return true;
	}

	/**
	 * Merges a duplicate into the donor that stays: the duplicate's
	 * donations, monthly donations, receipts, notes and sign-in links move
	 * over, empty details are filled from it, tags are joined, and the
	 * duplicate is deleted.
	 *
	 * @param int $keep   Donor that stays.
	 * @param int $remove Duplicate.
	 * @return string '' when merged, otherwise an error message.
	 */
	public function merge( int $keep, int $remove ): string {
		$a = $this->donors->find( $keep );
		$b = $this->donors->find( $remove );
		if ( null === $a || null === $b || $keep === $remove ) {
			return __( 'Choose two different donors.', 'donate-cz' );
		}
		if ( 'active' !== ( $a['status'] ?? '' ) || 'active' !== ( $b['status'] ?? '' ) ) {
			return __( 'Only active donors can be merged.', 'donate-cz' );
		}

		$fill = array();
		foreach ( array_keys( self::FIELDS ) as $field ) {
			if ( 'email' !== $field && '' === (string) ( $a[ $field ] ?? '' ) && '' !== (string) ( $b[ $field ] ?? '' ) ) {
				$fill[ $field ] = (string) $b[ $field ];
			}
		}
		$tags = array_values( array_unique( array_merge( self::column_to_tags( (string) ( $a['tags'] ?? '' ) ), self::column_to_tags( (string) ( $b['tags'] ?? '' ) ) ) ) );
		if ( array() !== $tags ) {
			$fill['tags'] = self::tags_to_column( array_slice( $tags, 0, self::MAX_TAGS ) );
		}
		if ( '1' === ( $b['annual_receipt'] ?? '0' ) ) {
			$fill['annual_receipt'] = '1';
		}
		if ( '1' === ( $b['marketing_consent'] ?? '0' ) && '1' !== ( $a['marketing_consent'] ?? '0' ) ) {
			$fill['marketing_consent']    = '1';
			$fill['consent_at']           = (string) ( $b['consent_at'] ?? '' );
			$fill['consent_text_version'] = (string) ( $b['consent_text_version'] ?? '' );
		}

		$this->donors->reassign( $remove, $keep );
		if ( array() !== $fill ) {
			$this->donors->update( $keep, $fill, $this->now() );
		}
		$this->donors->delete( $remove );
		$this->audit->record(
			'donor.merged',
			'donor',
			(string) $a['public_id'],
			array( 'merged' => (string) $b['public_id'] )
		);
		/**
		 * Fires after two donors were merged.
		 *
		 * @param int $keep   Donor that stays.
		 * @param int $remove Deleted duplicate.
		 */
		do_action( 'dcz_donors_merged', $keep, $remove );
		return '';
	}

	/**
	 * Validates the editable fields.
	 *
	 * @param array<mixed> $input Unslashed fields.
	 * @param int          $now   Unix time.
	 * @return array{0: array<string, string>, 1: array<string, string>} Values and errors.
	 */
	public static function validate( array $input, int $now ): array {
		$values = array();
		$errors = array();
		foreach ( self::FIELDS as $field => $max ) {
			$raw              = is_string( $input[ $field ] ?? null ) ? $input[ $field ] : '';
			$values[ $field ] = mb_substr( trim( sanitize_text_field( $raw ) ), 0, $max );
		}
		$values['email']   = strtolower( sanitize_email( $values['email'] ) );
		$values['ico']     = (string) preg_replace( '/\s+/', '', $values['ico'] );
		$values['zip']     = (string) preg_replace( '/\s+/', '', $values['zip'] );
		$values['country'] = '' === $values['country'] ? 'CZ' : strtoupper( $values['country'] );

		if ( false === filter_var( $values['email'], FILTER_VALIDATE_EMAIL ) ) {
			$errors['email'] = __( 'Enter a valid e-mail address.', 'donate-cz' );
		}
		if ( '' !== $values['ico'] && ! Settings::is_valid_ico( $values['ico'] ) ) {
			$errors['ico'] = __( 'Enter a valid company ID (8 digits).', 'donate-cz' );
		}
		if ( '' !== $values['zip'] && 1 !== preg_match( '/^\d{5}$/D', $values['zip'] ) ) {
			$errors['zip'] = __( 'Enter a valid postal code (5 digits).', 'donate-cz' );
		}
		if ( 1 !== preg_match( '/^[A-Z]{2}$/D', $values['country'] ) ) {
			$errors['country'] = __( 'Enter a two-letter country code, e.g. CZ.', 'donate-cz' );
		}
		if ( '' !== $values['phone'] && 1 !== preg_match( '/^\+?[0-9 ]{6,20}$/D', $values['phone'] ) ) {
			$errors['phone'] = __( 'Enter a valid phone number.', 'donate-cz' );
		}
		$birth = $values['birth_date'];
		if ( '' !== $birth && ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $birth, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || (int) $m[1] < 1900 || $birth > gmdate( 'Y-m-d', $now ) ) ) {
			$errors['birth_date'] = __( 'Enter a valid date of birth.', 'donate-cz' );
		}
		return array( $values, $errors );
	}

	/**
	 * Most donors changed by one bulk tag action.
	 */
	public const BULK_LIMIT = 200;

	/**
	 * Adds and removes tags on several donors at once (the donor list).
	 * Only active donors change; tags compare without case; a donor keeps
	 * at most MAX_TAGS tags.
	 *
	 * @param list<string> $public_ids Public IDs of the donors.
	 * @param list<string> $add        Tags to add.
	 * @param list<string> $remove     Tags to remove.
	 * @return int Number of donors whose tags changed.
	 */
	public function bulk_tags( array $public_ids, array $add, array $remove ): int {
		$lower   = static fn( array $tags ): array => array_map( 'mb_strtolower', $tags );
		$drop    = $lower( $remove );
		$changed = 0;
		foreach ( array_slice( array_values( array_unique( $public_ids ) ), 0, self::BULK_LIMIT ) as $public_id ) {
			$id    = $this->donors->id_by_public_id( (string) $public_id );
			$donor = null === $id ? null : $this->donors->find( $id );
			if ( null === $id || null === $donor || 'active' !== ( $donor['status'] ?? '' ) ) {
				continue;
			}
			$before = self::column_to_tags( (string) ( $donor['tags'] ?? '' ) );
			$tags   = array_values( array_filter( $before, static fn( string $t ): bool => ! in_array( mb_strtolower( $t ), $drop, true ) ) );
			foreach ( $add as $tag ) {
				if ( ! in_array( mb_strtolower( $tag ), $lower( $tags ), true ) ) {
					$tags[] = $tag;
				}
			}
			$tags = array_slice( $tags, 0, self::MAX_TAGS );
			if ( $tags === $before ) {
				continue;
			}
			$this->donors->update( $id, array( 'tags' => self::tags_to_column( $tags ) ), $this->now() );
			/** This action is documented in includes/Donors/DonorService.php */
			do_action( 'dcz_donor_updated', $id );
			++$changed;
		}
		if ( $changed > 0 ) {
			$this->audit->record(
				'donor.tags_bulk',
				'donor',
				'',
				array(
					'donors' => $changed,
					'add'    => $add,
					'remove' => $remove,
				)
			);
		}
		return $changed;
	}

	/**
	 * Every tag in use with its number of donors, sorted by name.
	 *
	 * @return array<string, int>
	 */
	public function tag_counts(): array {
		$counts = array();
		$names  = array();
		foreach ( $this->donors->tag_columns() as $column ) {
			foreach ( self::column_to_tags( $column ) as $tag ) {
				$key            = mb_strtolower( $tag );
				$names[ $key ]  = $names[ $key ] ?? $tag;
				$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
			}
		}
		$out = array();
		foreach ( $counts as $key => $count ) {
			$out[ $names[ $key ] ] = $count;
		}
		uksort( $out, static fn( $a, $b ): int => strcasecmp( (string) $a, (string) $b ) );
		return $out;
	}

	/**
	 * Tags from a comma-separated input.
	 *
	 * @param string $raw Input.
	 * @return list<string>
	 */
	public static function parse_tags( string $raw ): array {
		$tags = array();
		foreach ( explode( ',', $raw ) as $tag ) {
			$tag = mb_substr( trim( (string) preg_replace( '/\s+/u', ' ', sanitize_text_field( $tag ) ) ), 0, self::TAG_LENGTH );
			if ( '' !== $tag && ! in_array( mb_strtolower( $tag ), array_map( 'mb_strtolower', $tags ), true ) ) {
				$tags[] = $tag;
			}
		}
		return array_slice( $tags, 0, self::MAX_TAGS );
	}

	/**
	 * Column value: ",a,b," so a tag can be matched exactly with LIKE.
	 *
	 * @param list<string> $tags Tags.
	 */
	public static function tags_to_column( array $tags ): string {
		return array() === $tags ? '' : ',' . implode( ',', $tags ) . ',';
	}

	/**
	 * Tags from the column.
	 *
	 * @param string $column Stored value.
	 * @return list<string>
	 */
	public static function column_to_tags( string $column ): array {
		return array_values( array_filter( explode( ',', $column ), static fn( string $t ): bool => '' !== $t ) );
	}

	/**
	 * UTC now.
	 */
	private function now(): string {
		return gmdate( 'Y-m-d H:i:s', ( $this->clock )() );
	}
}
