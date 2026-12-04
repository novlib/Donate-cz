<?php
/**
 * What anonymization leaves of a donor.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Repositories;

defined( 'ABSPATH' ) || exit;

/**
 * Shared by the database and the in-memory store, so both anonymize the
 * same columns (OPEN-QUESTIONS 109).
 */
final class DonorScrub {

	/**
	 * Donor columns after a full anonymization. The e-mail becomes a unique
	 * address that can never match a real donor again.
	 *
	 * @param string $public_id Donor public ID.
	 * @return array<string, string>
	 */
	public static function anonymized( string $public_id ): array {
		return array(
			'email'                => 'anonymized-' . $public_id . '@anonymized.invalid',
			'first_name'           => '',
			'last_name'            => '',
			'company'              => '',
			'ico'                  => '',
			'dic'                  => '',
			'phone'                => '',
			'street'               => '',
			'city'                 => '',
			'zip'                  => '',
			'birth_date'           => '',
			'annual_receipt'       => '0',
			'tags'                 => '',
			'marketing_consent'    => '0',
			'consent_at'           => '',
			'consent_text_version' => '',
			'anonymize_after'      => '',
			'status'               => 'anonymized',
		);
	}

	/**
	 * Donor columns while the receipts must be kept: only what a receipt
	 * needs stays (name, company, IČO, address, e-mail, date of birth).
	 *
	 * @param string $anonymize_after UTC time of the full anonymization.
	 * @return array<string, string>
	 */
	public static function restricted( string $anonymize_after ): array {
		return array(
			'phone'                => '',
			'annual_receipt'       => '0',
			'tags'                 => '',
			'marketing_consent'    => '0',
			'consent_at'           => '',
			'consent_text_version' => '',
			'anonymize_after'      => $anonymize_after,
			'status'               => 'restricted',
		);
	}

	/**
	 * A receipt snapshot without the donor's personal data.
	 *
	 * @param array<mixed> $data Snapshot.
	 * @return array<mixed>
	 */
	public static function receipt_data( array $data ): array {
		$data['donor']      = array(
			'name'       => '',
			'company'    => '',
			'ico'        => '',
			'address'    => '',
			'birth_date' => '',
		);
		$data['anonymized'] = true;
		return $data;
	}
}
