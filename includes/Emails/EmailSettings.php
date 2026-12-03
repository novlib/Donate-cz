<?php
/**
 * E-mail settings and templates.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Emails;

use DonateCZ\Core\OptionStore;

defined( 'ABSPATH' ) || exit;

/**
 * Sender settings and the editable templates (spec 14.3).
 *
 * Stored in the option "dcz_emails". Template bodies may contain the
 * limited HTML of wp_kses_post() and smart tags such as {amount}.
 */
final class EmailSettings {

	public const OPTION = 'dcz_emails';

	public const DONOR_RECEIVED = 'donor_donation_received';
	public const DONOR_REFUND   = 'donor_refund';
	public const ADMIN_NEW      = 'admin_new_donation';

	/**
	 * Cached sanitized option.
	 *
	 * @var array{from_name: string, from_email: string, reply_to: string, admin_recipients: string, templates: array<string, array{enabled: bool, subject: string, body: string}>}|null
	 */
	private ?array $cache = null;

	/**
	 * Constructor.
	 *
	 * @param OptionStore $options Options.
	 */
	public function __construct( private OptionStore $options ) {
	}

	/**
	 * Template definitions.
	 *
	 * @return array<string, array{recipient: string, label: string, subject: string, body: string, tags: list<string>}>
	 */
	public static function definitions(): array {
		$donation_tags = array( 'donor_salutation', 'donor_first_name', 'donor_last_name', 'donor_full_name', 'amount', 'campaign_title', 'donation_date', 'donation_id', 'payment_method', 'organization_name', 'site_name' );
		return array(
			self::DONOR_RECEIVED => array(
				'recipient' => 'donor',
				'label'     => __( 'Donor: donation received', 'donate-cz' ),
				/* translators: Default e-mail subject. {organization_name} is a placeholder, keep it. */
				'subject'   => __( 'Thank you for your donation to {organization_name}', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __( "{donor_salutation}\n\nthank you for your donation of {amount} to {campaign_title}. We have received your payment on {donation_date}.\n\nYour support means a lot to us.\n\n{organization_name}", 'donate-cz' ),
				'tags'      => $donation_tags,
			),
			self::DONOR_REFUND   => array(
				'recipient' => 'donor',
				'label'     => __( 'Donor: payment refunded', 'donate-cz' ),
				/* translators: Default e-mail subject. */
				'subject'   => __( 'Your donation has been refunded', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __( "{donor_salutation}\n\nwe have refunded {refund_amount} of your donation to {campaign_title}. Depending on your bank, the money will be back in your account within a few days.\n\n{organization_name}", 'donate-cz' ),
				'tags'      => array_merge( $donation_tags, array( 'refund_amount' ) ),
			),
			self::ADMIN_NEW      => array(
				'recipient' => 'admin',
				'label'     => __( 'Administrator: new donation', 'donate-cz' ),
				/* translators: Default e-mail subject. Words in curly brackets are placeholders, keep them. */
				'subject'   => __( 'New donation: {amount} for {campaign_title}', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __( "A new donation has been paid.\n\nDonor: {donor_full_name} ({donor_email})\nAmount: {amount}\nCampaign: {campaign_title}\nPayment method: {payment_method}\nMessage: {donor_message}\n\nDetails: {admin_link}", 'donate-cz' ),
				'tags'      => array_merge( $donation_tags, array( 'donor_email', 'donor_message', 'admin_link' ) ),
			),
		);
	}

	/**
	 * Default option value.
	 *
	 * @return array{from_name: string, from_email: string, reply_to: string, admin_recipients: string, templates: array<string, array{enabled: bool, subject: string, body: string}>}
	 */
	public static function defaults(): array {
		$templates = array();
		foreach ( self::definitions() as $id => $definition ) {
			$templates[ $id ] = array(
				'enabled' => true,
				'subject' => '',
				'body'    => '',
			);
		}
		return array(
			'from_name'        => '',
			'from_email'       => '',
			'reply_to'         => '',
			'admin_recipients' => '',
			'templates'        => $templates,
		);
	}

	/**
	 * Sanitized settings.
	 *
	 * @return array{from_name: string, from_email: string, reply_to: string, admin_recipients: string, templates: array<string, array{enabled: bool, subject: string, body: string}>}
	 */
	public function all(): array {
		if ( null === $this->cache ) {
			$this->cache = self::sanitize( $this->options->get( self::OPTION, array() ) );
		}
		return $this->cache;
	}

	/**
	 * Saves settings.
	 *
	 * @param mixed $input Raw values.
	 */
	public function save( mixed $input ): void {
		$this->options->set( self::OPTION, self::sanitize( $input ) );
		$this->cache = null;
	}

	/**
	 * Subject and body of a template (empty fields fall back to the defaults).
	 *
	 * @param string $id Template ID.
	 * @return array{enabled: bool, subject: string, body: string}
	 */
	public function template( string $id ): array {
		$definition = self::definitions()[ $id ] ?? null;
		$stored     = $this->all()['templates'][ $id ] ?? null;
		if ( null === $definition || null === $stored ) {
			return array(
				'enabled' => false,
				'subject' => '',
				'body'    => '',
			);
		}
		return array(
			'enabled' => $stored['enabled'],
			'subject' => '' !== $stored['subject'] ? $stored['subject'] : $definition['subject'],
			'body'    => '' !== $stored['body'] ? $stored['body'] : $definition['body'],
		);
	}

	/**
	 * Recipients of administrator e-mails (falls back to the given address).
	 *
	 * @param string $fallback Usually the contact e-mail or admin_email.
	 * @return list<string>
	 */
	public function admin_recipients( string $fallback ): array {
		$list = self::email_list( $this->all()['admin_recipients'] );
		if ( array() === $list && false !== filter_var( $fallback, FILTER_VALIDATE_EMAIL ) ) {
			$list = array( $fallback );
		}
		return $list;
	}

	/**
	 * Sanitizes the option.
	 *
	 * @param mixed $input Raw value.
	 * @return array{from_name: string, from_email: string, reply_to: string, admin_recipients: string, templates: array<string, array{enabled: bool, subject: string, body: string}>}
	 */
	public static function sanitize( mixed $input ): array {
		$input = is_array( $input ) ? $input : array();
		$out   = self::defaults();

		$out['from_name']        = self::line( $input['from_name'] ?? '', 100 );
		$out['from_email']       = self::email( $input['from_email'] ?? '' );
		$out['reply_to']         = self::email( $input['reply_to'] ?? '' );
		$out['admin_recipients'] = implode( ', ', array_slice( self::email_list( is_string( $input['admin_recipients'] ?? null ) ? $input['admin_recipients'] : '' ), 0, 10 ) );

		$templates = is_array( $input['templates'] ?? null ) ? $input['templates'] : array();
		foreach ( array_keys( $out['templates'] ) as $id ) {
			$row = is_array( $templates[ $id ] ?? null ) ? $templates[ $id ] : array();
			if ( array() === $row ) {
				continue;
			}
			$out['templates'][ $id ] = array(
				'enabled' => in_array( $row['enabled'] ?? false, array( true, 1, '1', 'on' ), true ),
				'subject' => self::line( $row['subject'] ?? '', 200 ),
				'body'    => is_string( $row['body'] ?? null ) ? mb_substr( trim( wp_kses_post( $row['body'] ) ), 0, 10000 ) : '',
			);
		}
		return $out;
	}

	/**
	 * One line of text without control characters (no header injection).
	 *
	 * @param mixed $value Value.
	 * @param int   $max   Maximum length.
	 */
	public static function line( mixed $value, int $max ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', wp_strip_all_tags( (string) $value ) );
		return mb_substr( trim( $value ), 0, $max );
	}

	/**
	 * A valid e-mail address or ''.
	 *
	 * @param mixed $value Value.
	 */
	private static function email( mixed $value ): string {
		$value = is_string( $value ) ? trim( $value ) : '';
		return false !== filter_var( $value, FILTER_VALIDATE_EMAIL ) && ! preg_match( '/[\r\n]/', $value ) ? $value : '';
	}

	/**
	 * Valid addresses from a comma separated list.
	 *
	 * @param string $value List.
	 * @return list<string>
	 */
	private static function email_list( string $value ): array {
		$out = array();
		foreach ( (array) preg_split( '/[,;\s]+/', $value, -1, PREG_SPLIT_NO_EMPTY ) as $item ) {
			$email = self::email( $item );
			if ( '' !== $email && ! in_array( $email, $out, true ) ) {
				$out[] = $email;
			}
		}
		return $out;
	}
}
