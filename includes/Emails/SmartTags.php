<?php
/**
 * Smart tags in e-mail templates.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * Replaces {tag} placeholders (spec 14.3).
 *
 * Values come partly from donors (names, messages), so they are escaped for
 * HTML and stripped of line breaks in subjects. Unknown tags stay visible so
 * that a typo in a template is noticed.
 */
final class SmartTags {

	/**
	 * All supported tags.
	 */
	public const TAGS = array(
		'donor_salutation',
		'donor_first_name',
		'donor_last_name',
		'donor_full_name',
		'donor_email',
		'donor_message',
		'amount',
		'refund_amount',
		'campaign_title',
		'donation_date',
		'donation_id',
		'payment_method',
		'organization_name',
		'site_name',
		'admin_link',
		'next_payment_date',
		'manage_link',
		'login_link',
		'login_code',
		'cancel_reason',
		'attention_reason',
		'pay_link',
		'bank_account',
		'iban',
		'variable_symbol',
		'transfer_message',
		'received_amount',
		'bank_link',
		'receipt_number',
		'receipt_year',
		'receipt_link',
		'receipts_link',
	);

	/**
	 * Tags holding URLs (rendered as links in HTML).
	 */
	public const LINK_TAGS = array( 'admin_link', 'manage_link', 'login_link', 'pay_link', 'bank_link', 'receipt_link', 'receipts_link' );

	/**
	 * Replaces tags in an HTML template body. Line breaks become paragraphs.
	 *
	 * @param string                $template Template (limited HTML, already sanitized).
	 * @param array<string, string> $values   Raw tag values.
	 */
	public static function html( string $template, array $values ): string {
		$escaped = array();
		foreach ( $values as $tag => $value ) {
			$escaped[ $tag ] = in_array( $tag, self::LINK_TAGS, true ) && '' !== $value
				? '<a href="' . esc_url( $value ) . '">' . esc_html( $value ) . '</a>'
				: nl2br( esc_html( $value ), false );
		}
		return wpautop( self::replace( $template, $escaped ) );
	}

	/**
	 * Replaces tags for the plain-text alternative.
	 *
	 * @param string                $template Template.
	 * @param array<string, string> $values   Raw tag values.
	 */
	public static function text( string $template, array $values ): string {
		$text = wp_strip_all_tags( str_ireplace( array( '<br>', '<br/>', '<br />', '</p>' ), "\n", $template ) );
		return trim( self::replace( $text, $values ) );
	}

	/**
	 * Replaces tags in a subject (one line, no HTML).
	 *
	 * @param string                $template Subject template.
	 * @param array<string, string> $values   Raw tag values.
	 */
	public static function subject( string $template, array $values ): string {
		$clean = array();
		foreach ( $values as $tag => $value ) {
			$clean[ $tag ] = EmailSettings::line( $value, 150 );
		}
		return EmailSettings::line( self::replace( $template, $clean ), 250 );
	}

	/**
	 * Replaces known tags.
	 *
	 * @param string                $template Template.
	 * @param array<string, string> $values   Values.
	 */
	private static function replace( string $template, array $values ): string {
		return (string) preg_replace_callback(
			'/\{([a-z_]{2,40})\}/',
			static fn( array $m ): string => in_array( $m[1], self::TAGS, true ) ? ( $values[ $m[1] ] ?? '' ) : $m[0],
			$template
		);
	}
}
