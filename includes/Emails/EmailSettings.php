<?php
/**
 * E-mail settings and templates.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Emails;

use DonateCZ\Core\OptionStore;
use DonateCZ\I18n\Multilingual;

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

	public const DONOR_SUBSCRIPTION_STARTED   = 'donor_subscription_started';
	public const DONOR_SUBSCRIPTION_RENEWED   = 'donor_subscription_renewed';
	public const DONOR_SUBSCRIPTION_FAILED    = 'donor_subscription_payment_failed';
	public const DONOR_SUBSCRIPTION_CANCELLED = 'donor_subscription_cancelled';
	public const DONOR_SUBSCRIPTION_REMINDER  = 'donor_subscription_reminder';
	public const DONOR_PORTAL_LINK            = 'donor_portal_link';
	public const DONOR_TRANSFER               = 'donor_transfer_instructions';
	public const DONOR_STANDING_ORDER         = 'donor_standing_order_instructions';
	public const DONOR_TRANSFER_REMINDER      = 'donor_transfer_reminder';
	public const ADMIN_BANK_MISMATCH          = 'admin_bank_amount_mismatch';
	public const ADMIN_BANK_TOKEN             = 'admin_bank_token';
	public const ADMIN_BANK_LATE_PAYMENT      = 'admin_bank_late_payment';
	public const DONOR_STANDING_ORDER_MISSED  = 'donor_standing_order_missed';
	public const DONOR_STANDING_ORDER_ENDED   = 'donor_standing_order_ended';
	public const DONOR_RECEIPT                = 'donor_receipt';
	public const DONOR_RECEIPT_VOIDED         = 'donor_receipt_voided';
	public const ADMIN_RECEIPT_VOIDED         = 'admin_receipt_voided';
	public const ADMIN_ANNUAL_RECEIPTS        = 'admin_annual_receipts';
	public const ADMIN_SUBSCRIPTION_NEW       = 'admin_subscription_new';
	public const ADMIN_SUBSCRIPTION_FAILED    = 'admin_subscription_payment_failed';
	public const ADMIN_SUBSCRIPTION_CANCELLED = 'admin_subscription_cancelled';
	public const ADMIN_SUBSCRIPTION_ATTENTION = 'admin_subscription_attention';
	public const ADMIN_SECURITY_ALERT         = 'admin_security_alert';

	/**
	 * Templates that cannot be switched off (the donor asked for them).
	 */
	public const ALWAYS_SENT = array( self::DONOR_PORTAL_LINK, self::ADMIN_SUBSCRIPTION_ATTENTION, self::DONOR_SUBSCRIPTION_REMINDER, self::ADMIN_BANK_TOKEN, self::ADMIN_SECURITY_ALERT );

	/**
	 * Cached sanitized option.
	 *
	 * @var array{from_name: string, from_email: string, reply_to: string, admin_recipients: string, look: array{logo_url: string, logo_width: int, accent: string, background: string, footer_text: string}, templates: array<string, array{enabled: bool, subject: string, body: string}>}|null
	 */
	private ?array $cache = null;

	/**
	 * Constructor.
	 *
	 * @param OptionStore       $options Options.
	 * @param Multilingual|null $ml      Translations of the texts (Polylang, WPML).
	 */
	public function __construct( private OptionStore $options, private ?Multilingual $ml = null ) {
	}

	/**
	 * Texts to register with Polylang or WPML (name => [text, multiline]):
	 * the subjects and texts the administrator changed and the footer
	 * (the sender name is the organization name and stays as it is).
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function translatable_strings(): array {
		$all = $this->all();
		$out = array(
			'email_footer_text' => array( $all['look']['footer_text'], false ),
		);
		foreach ( $all['templates'] as $id => $template ) {
			$out[ 'email_' . $id . '_subject' ] = array( $template['subject'], false );
			$out[ 'email_' . $id . '_body' ]    = array( $template['body'], true );
		}
		return $out;
	}

	/**
	 * A stored text in the current language.
	 *
	 * @param string $name  Registered name.
	 * @param string $value Stored text.
	 */
	private function localized( string $name, string $value ): string {
		return null === $this->ml ? $value : $this->ml->text( $name, $value );
	}

	/**
	 * E-mail look with the footer text in the current language.
	 *
	 * @return array{logo_url: string, logo_width: int, accent: string, background: string, footer_text: string}
	 */
	public function localized_look(): array {
		$look                = $this->all()['look'];
		$look['footer_text'] = $this->localized( 'email_footer_text', $look['footer_text'] );
		return $look;
	}

	/**
	 * Template definitions.
	 *
	 * @return array<string, array{recipient: string, label: string, subject: string, body: string, tags: list<string>}>
	 */
	public static function definitions(): array {
		$donation_tags     = array( 'donor_salutation', 'donor_first_name', 'donor_last_name', 'donor_full_name', 'amount', 'campaign_title', 'donation_date', 'donation_id', 'payment_method', 'organization_name', 'site_name' );
		$subscription_tags = array_merge( $donation_tags, array( 'next_payment_date', 'manage_link' ) );
		// Sent before any payment, so without the donor's own words (spec 23.1).
		$transfer_tags = array( 'donor_salutation', 'amount', 'campaign_title', 'donation_id', 'organization_name', 'site_name', 'bank_account', 'iban', 'variable_symbol', 'transfer_message' );
		return array(
			self::DONOR_TRANSFER               => array(
				'recipient' => 'donor',
				'label'     => __( 'Donor: bank transfer details (with QR payment)', 'donate-cz' ),
				/* translators: Default e-mail subject. {organization_name} is a placeholder, keep it. */
				'subject'   => __( 'Payment details for your donation to {organization_name}', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __(
					'{donor_salutation}

thank you for choosing to support {campaign_title}. Please send {amount} by bank transfer:

Account: {bank_account}
IBAN: {iban}
Variable symbol: {variable_symbol}
Message for the recipient: {transfer_message}

You can also scan the attached QR payment in your banking app. Please always fill in the variable symbol, it lets us match your payment.

{organization_name}',
					'donate-cz'
				),
				'tags'      => $transfer_tags,
			),
			self::DONOR_STANDING_ORDER         => array(
				'recipient' => 'donor',
				'label'     => __( 'Donor: standing order details for a monthly donation', 'donate-cz' ),
				/* translators: Default e-mail subject. {organization_name} is a placeholder, keep it. */
				'subject'   => __( 'Standing order details for your monthly donation to {organization_name}', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __(
					'{donor_salutation}

thank you for your monthly donation to {campaign_title}. Please set up a monthly standing order of {amount} in your bank:

Account: {bank_account}
IBAN: {iban}
Variable symbol: {variable_symbol}
Message for the recipient: {transfer_message}

The variable symbol stays the same every month. The attached QR payment fills in the details of the first payment. You can change or cancel the standing order in your bank at any time.

{organization_name}',
					'donate-cz'
				),
				'tags'      => $transfer_tags,
			),
			self::ADMIN_BANK_MISMATCH          => array(
				'recipient' => 'admin',
				'label'     => __( 'Administrator: bank transfer with a different amount', 'donate-cz' ),
				/* translators: Default e-mail subject. {variable_symbol} is a placeholder, keep it. */
				'subject'   => __( 'Bank transfer with a different amount (VS {variable_symbol})', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __(
					'A bank transfer has the variable symbol of a donation, but another amount. The donation was not marked as paid.

Variable symbol: {variable_symbol}
Expected: {amount}
Received: {received_amount}
Campaign: {campaign_title}

Donation: {admin_link}
Bank transfers: {bank_link}',
					'donate-cz'
				),
				'tags'      => array( 'variable_symbol', 'amount', 'received_amount', 'campaign_title', 'donation_id', 'admin_link', 'bank_link', 'organization_name', 'site_name' ),
			),
			self::DONOR_STANDING_ORDER_MISSED  => array(
				'recipient' => 'donor',
				'label'     => __( 'Donor: standing order payment missing', 'donate-cz' ),
				/* translators: Default e-mail subject. */
				'subject'   => __( 'Your monthly donation by standing order has not arrived', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __( "{donor_salutation}\n\nwe have not received this month's payment of {amount} for your monthly donation to {campaign_title}. Please check your standing order in your bank:\n\nAccount: {bank_account}\nVariable symbol: {variable_symbol}\nAmount: {amount}\n\nIf the payment is on its way, please ignore this message. If you have ended the standing order on purpose, the monthly donation will end after the next missed payment. You can change or cancel it here: {manage_link}\n\n{organization_name}", 'donate-cz' ),
				'tags'      => array_merge( $subscription_tags, array( 'bank_account', 'iban', 'variable_symbol' ) ),
			),
			self::DONOR_STANDING_ORDER_ENDED   => array(
				'recipient' => 'donor',
				'label'     => __( 'Donor: monthly donation by standing order ended', 'donate-cz' ),
				/* translators: Default e-mail subject. */
				'subject'   => __( 'Your monthly donation by standing order has ended', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __( "{donor_salutation}\n\nyour monthly donation of {amount} to {campaign_title} has ended. {attention_reason}\n\nWe cannot stop a standing order for you: please cancel it in your internet banking (payments to account {bank_account} with variable symbol {variable_symbol}), otherwise the money will keep coming.\n\nThank you for your support so far. If you would like to give monthly again, you can renew it here: {manage_link}\n\n{organization_name}", 'donate-cz' ),
				'tags'      => array_merge( $donation_tags, array( 'manage_link', 'attention_reason', 'bank_account', 'iban', 'variable_symbol' ) ),
			),
			self::DONOR_RECEIPT                => array(
				'recipient' => 'donor',
				'label'     => __( 'Donor: donation receipt (PDF attached)', 'donate-cz' ),
				/* translators: Default e-mail subject. {receipt_number} is a placeholder, keep it. */
				'subject'   => __( 'Your donation receipt {receipt_number}', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __(
					'{donor_salutation}

thank you for your support. Attached is your donation receipt {receipt_number} for {amount}, which you can use for a tax deduction. {attention_reason}

You can also download it in your donor account: {receipt_link}

{organization_name}',
					'donate-cz'
				),
				'tags'      => array( 'donor_salutation', 'donor_first_name', 'donor_last_name', 'donor_full_name', 'receipt_number', 'receipt_year', 'receipt_link', 'amount', 'attention_reason', 'organization_name', 'site_name' ),
			),
			self::DONOR_RECEIPT_VOIDED         => array(
				'recipient' => 'donor',
				'label'     => __( 'Donor: donation receipt cancelled', 'donate-cz' ),
				/* translators: Default e-mail subject. {receipt_number} is a placeholder, keep it. */
				'subject'   => __( 'Donation receipt {receipt_number} has been cancelled', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __(
					'{donor_salutation}

your donation receipt {receipt_number} for {amount} is no longer valid because the donation was returned or corrected. Please do not use it for a tax deduction. {attention_reason}

{organization_name}',
					'donate-cz'
				),
				'tags'      => array( 'donor_salutation', 'donor_first_name', 'donor_last_name', 'donor_full_name', 'receipt_number', 'receipt_year', 'amount', 'attention_reason', 'organization_name', 'site_name' ),
			),
			self::ADMIN_RECEIPT_VOIDED         => array(
				'recipient' => 'admin',
				'label'     => __( 'Administrator: donation receipt cancelled or corrected', 'donate-cz' ),
				/* translators: Default e-mail subject. {receipt_number} is a placeholder, keep it. */
				'subject'   => __( 'Donation receipt {receipt_number} cancelled', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __(
					'Donation receipt {receipt_number} ({amount}) of {donor_full_name} ({donor_email}) was cancelled. {attention_reason}

Receipts: {receipts_link}',
					'donate-cz'
				),
				'tags'      => array( 'donor_full_name', 'donor_email', 'receipt_number', 'receipt_year', 'amount', 'attention_reason', 'receipts_link', 'organization_name', 'site_name' ),
			),
			self::ADMIN_ANNUAL_RECEIPTS        => array(
				'recipient' => 'admin',
				'label'     => __( 'Administrator: annual receipts are waiting', 'donate-cz' ),
				/* translators: Default e-mail subject. {receipt_year} is a placeholder, keep it. */
				'subject'   => __( 'Annual donation receipts for {receipt_year} are waiting for you', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __( "Receipts are not sent automatically, so the annual donation receipts for {receipt_year} have not been issued yet. Issue them and send them to the donors on the Receipts screen:\n\n{receipts_link}", 'donate-cz' ),
				'tags'      => array( 'receipt_year', 'receipts_link', 'organization_name', 'site_name' ),
			),
			self::ADMIN_BANK_LATE_PAYMENT      => array(
				'recipient' => 'admin',
				'label'     => __( 'Administrator: payment for an ended standing order', 'donate-cz' ),
				/* translators: Default e-mail subject. {variable_symbol} is a placeholder, keep it. */
				'subject'   => __( 'Payment for an ended standing order (VS {variable_symbol})', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __( "Money arrived from a standing order whose monthly donation has already ended. It was recorded as a donation of this monthly donation; the donor probably did not cancel the standing order in the bank. Consider contacting the donor or returning the money.\n\nDonor: {donor_full_name} ({donor_email})\nVariable symbol: {variable_symbol}\nReceived: {received_amount}\nCampaign: {campaign_title}\n\nDonation: {admin_link}\nBank transfers: {bank_link}", 'donate-cz' ),
				'tags'      => array( 'donor_full_name', 'donor_email', 'variable_symbol', 'received_amount', 'campaign_title', 'donation_id', 'admin_link', 'bank_link', 'organization_name', 'site_name' ),
			),
			self::ADMIN_BANK_TOKEN             => array(
				'recipient' => 'admin',
				'label'     => __( 'Administrator: bank token expires', 'donate-cz' ),
				/* translators: Default e-mail subject. */
				'subject'   => __( 'The Fio bank token expires soon', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __(
					'{attention_reason}

Without a valid token, bank transfers are not matched automatically. Extend the token in Fio internet banking (Settings → API) or create a new one and save it here:

{bank_link}',
					'donate-cz'
				),
				'tags'      => array( 'attention_reason', 'bank_link', 'organization_name', 'site_name' ),
			),
			self::ADMIN_SECURITY_ALERT         => array(
				'recipient' => 'admin',
				'label'     => __( 'Administrator: security alert', 'donate-cz' ),
				/* translators: Default e-mail subject. {site_name} is a placeholder, keep it. */
				'subject'   => __( 'Security alert from Donate CZ – {site_name}', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __(
					'{attention_reason}

Details are in the administration:

{admin_link}',
					'donate-cz'
				),
				'tags'      => array( 'attention_reason', 'admin_link', 'organization_name', 'site_name' ),
			),
			self::DONOR_TRANSFER_REMINDER      => array(
				'recipient' => 'donor',
				'label'     => __( 'Donor: reminder of an unpaid bank transfer', 'donate-cz' ),
				/* translators: Default e-mail subject. {organization_name} is a placeholder, keep it. */
				'subject'   => __( 'We have not received your donation to {organization_name} yet', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __(
					'{donor_salutation}

we have not received your bank transfer of {amount} for {campaign_title} yet. If you have already sent it, thank you, there is nothing more to do. Otherwise please use these details:

Account: {bank_account}
IBAN: {iban}
Variable symbol: {variable_symbol}
Message for the recipient: {transfer_message}

The QR payment is attached again.

{organization_name}',
					'donate-cz'
				),
				'tags'      => $transfer_tags,
			),
			self::DONOR_RECEIVED               => array(
				'recipient' => 'donor',
				'label'     => __( 'Donor: donation received', 'donate-cz' ),
				/* translators: Default e-mail subject. {organization_name} is a placeholder, keep it. */
				'subject'   => __( 'Thank you for your donation to {organization_name}', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __( "{donor_salutation}\n\nthank you for your donation of {amount} to {campaign_title}. We have received your payment on {donation_date}.\n\nYour support means a lot to us.\n\n{organization_name}", 'donate-cz' ),
				'tags'      => $donation_tags,
			),
			self::DONOR_REFUND                 => array(
				'recipient' => 'donor',
				'label'     => __( 'Donor: payment refunded', 'donate-cz' ),
				/* translators: Default e-mail subject. */
				'subject'   => __( 'Your donation has been refunded', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __( "{donor_salutation}\n\nwe have refunded {refund_amount} of your donation to {campaign_title}. Depending on your bank, the money will be back in your account within a few days.\n\n{organization_name}", 'donate-cz' ),
				'tags'      => array_merge( $donation_tags, array( 'refund_amount' ) ),
			),
			self::ADMIN_NEW                    => array(
				'recipient' => 'admin',
				'label'     => __( 'Administrator: new donation', 'donate-cz' ),
				/* translators: Default e-mail subject. Words in curly brackets are placeholders, keep them. */
				'subject'   => __( 'New donation: {amount} for {campaign_title}', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __( "A new donation has been paid.\n\nDonor: {donor_full_name} ({donor_email})\nAmount: {amount}\nCampaign: {campaign_title}\nPayment method: {payment_method}\nMessage: {donor_message}\n\nDetails: {admin_link}", 'donate-cz' ),
				'tags'      => array_merge( $donation_tags, array( 'donor_email', 'donor_message', 'admin_link' ) ),
			),
			self::DONOR_SUBSCRIPTION_STARTED   => array(
				'recipient' => 'donor',
				'label'     => __( 'Donor: monthly donation started', 'donate-cz' ),
				/* translators: Default e-mail subject. {organization_name} is a placeholder, keep it. */
				'subject'   => __( 'Thank you for supporting {organization_name} every month', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __( "{donor_salutation}\n\nthank you for your monthly donation of {amount} to {campaign_title}. We have received the first payment. The next one is due on {next_payment_date}.\n\nYou can change the amount or cancel the monthly donation at any time here: {manage_link}\n\n{organization_name}", 'donate-cz' ),
				'tags'      => $subscription_tags,
			),
			self::DONOR_SUBSCRIPTION_RENEWED   => array(
				'recipient' => 'donor',
				'label'     => __( 'Donor: monthly payment received', 'donate-cz' ),
				/* translators: Default e-mail subject. {organization_name} is a placeholder, keep it. */
				'subject'   => __( 'Thank you for your monthly donation to {organization_name}', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __( "{donor_salutation}\n\nwe have received your monthly donation of {amount} to {campaign_title} on {donation_date}. The next payment is due on {next_payment_date}.\n\nManage your monthly donation: {manage_link}\n\n{organization_name}", 'donate-cz' ),
				'tags'      => $subscription_tags,
			),
			self::DONOR_SUBSCRIPTION_REMINDER  => array(
				'recipient' => 'donor',
				'label'     => __( 'Donor: monthly payment reminder (payment by hand)', 'donate-cz' ),
				/* translators: Default e-mail subject. {organization_name} is a placeholder, keep it. */
				'subject'   => __( 'Your monthly donation to {organization_name} is due', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __(
					'{donor_salutation}

your monthly donation of {amount} to {campaign_title} is due on {next_payment_date}. This payment method has no automatic monthly payments, so please pay it here:

{pay_link}

To change the amount or stop the monthly donation, use this link: {manage_link}

{organization_name}',
					'donate-cz'
				),
				'tags'      => array_merge( $subscription_tags, array( 'pay_link' ) ),
			),
			self::DONOR_SUBSCRIPTION_FAILED    => array(
				'recipient' => 'donor',
				'label'     => __( 'Donor: monthly payment failed', 'donate-cz' ),
				/* translators: Default e-mail subject. */
				'subject'   => __( 'Your monthly donation could not be paid', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __( "{donor_salutation}\n\nthe payment of your monthly donation of {amount} to {campaign_title} did not go through. We will try again in a few days. To pay with another card, change the amount or cancel the monthly donation, use this link: {manage_link}\n\n{organization_name}", 'donate-cz' ),
				'tags'      => $subscription_tags,
			),
			self::DONOR_SUBSCRIPTION_CANCELLED => array(
				'recipient' => 'donor',
				'label'     => __( 'Donor: monthly donation cancelled', 'donate-cz' ),
				/* translators: Default e-mail subject. */
				'subject'   => __( 'Your monthly donation has been cancelled', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __( "{donor_salutation}\n\nyour monthly donation of {amount} to {campaign_title} has been cancelled and no further payments will be made. Thank you for your support so far.\n\nIf you would like to give monthly again, you can renew it here: {manage_link}\n\n{organization_name}", 'donate-cz' ),
				'tags'      => array_merge( $donation_tags, array( 'manage_link' ) ),
			),
			self::DONOR_PORTAL_LINK            => array(
				'recipient' => 'donor',
				'label'     => __( 'Donor: sign-in link to the donor portal', 'donate-cz' ),
				/* translators: Default e-mail subject. {organization_name} is a placeholder, keep it. */
				'subject'   => __( 'Your sign-in link – {organization_name}', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __( "{donor_salutation}\n\nuse this link to see your donations and manage your monthly donations. It works once and expires in 30 minutes: {login_link}\n\nOr enter this code on the page where you asked for the e-mail: {login_code}\n\nIf you did not ask for it, you can ignore this e-mail.\n\n{organization_name}", 'donate-cz' ),
				'tags'      => array( 'donor_salutation', 'donor_first_name', 'donor_last_name', 'donor_full_name', 'login_link', 'login_code', 'organization_name', 'site_name' ),
			),
			self::ADMIN_SUBSCRIPTION_NEW       => array(
				'recipient' => 'admin',
				'label'     => __( 'Administrator: new monthly donation', 'donate-cz' ),
				/* translators: Default e-mail subject. Words in curly brackets are placeholders, keep them. */
				'subject'   => __( 'New monthly donation: {amount} for {campaign_title}', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __( "A new monthly donation has started.\n\nDonor: {donor_full_name} ({donor_email})\nAmount: {amount} per month\nCampaign: {campaign_title}\nPayment method: {payment_method}\n\nDetails: {admin_link}", 'donate-cz' ),
				'tags'      => array_merge( $donation_tags, array( 'donor_email', 'admin_link' ) ),
			),
			self::ADMIN_SUBSCRIPTION_FAILED    => array(
				'recipient' => 'admin',
				'label'     => __( 'Administrator: monthly payment failed', 'donate-cz' ),
				/* translators: Default e-mail subject. Words in curly brackets are placeholders, keep them. */
				'subject'   => __( 'Monthly payment failed: {donor_full_name}', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __( "A monthly payment failed and the monthly donation is now past due.\n\nDonor: {donor_full_name} ({donor_email})\nAmount: {amount}\nCampaign: {campaign_title}\n\nDetails: {admin_link}", 'donate-cz' ),
				'tags'      => array_merge( $donation_tags, array( 'donor_email', 'admin_link' ) ),
			),
			self::ADMIN_SUBSCRIPTION_CANCELLED => array(
				'recipient' => 'admin',
				'label'     => __( 'Administrator: monthly donation cancelled', 'donate-cz' ),
				/* translators: Default e-mail subject. Words in curly brackets are placeholders, keep them. */
				'subject'   => __( 'Monthly donation cancelled: {donor_full_name}', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __( "A monthly donation has been cancelled ({cancel_reason}).\n\nDonor: {donor_full_name} ({donor_email})\nAmount: {amount} per month\nCampaign: {campaign_title}\n\nDetails: {admin_link}", 'donate-cz' ),
				'tags'      => array_merge( $donation_tags, array( 'donor_email', 'cancel_reason', 'admin_link' ) ),
			),
			self::ADMIN_SUBSCRIPTION_ATTENTION => array(
				'recipient' => 'admin',
				'label'     => __( 'Administrator: monthly donation requires action', 'donate-cz' ),
				/* translators: Default e-mail subject. Words in curly brackets are placeholders, keep them. */
				'subject'   => __( 'Monthly donation requires action: {donor_full_name}', 'donate-cz' ),
				/* translators: Default e-mail body. Words in curly brackets are placeholders, keep them. */
				'body'      => __(
					'A monthly donation requires your action.

{attention_reason}

Donor: {donor_full_name} ({donor_email})
Amount: {amount} per month
Campaign: {campaign_title}

Monthly donations: {admin_link}',
					'donate-cz'
				),
				'tags'      => array_merge( $donation_tags, array( 'donor_email', 'attention_reason', 'admin_link' ) ),
			),
		);
	}

	/**
	 * Default option value.
	 *
	 * @return array{from_name: string, from_email: string, reply_to: string, admin_recipients: string, look: array{logo_url: string, logo_width: int, accent: string, background: string, footer_text: string}, templates: array<string, array{enabled: bool, subject: string, body: string}>}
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
			'look'             => self::look( array() ),
			'templates'        => $templates,
		);
	}

	/**
	 * Sanitized settings.
	 *
	 * @return array{from_name: string, from_email: string, reply_to: string, admin_recipients: string, look: array{logo_url: string, logo_width: int, accent: string, background: string, footer_text: string}, templates: array<string, array{enabled: bool, subject: string, body: string}>}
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
			// Changed texts come from Polylang or WPML; the defaults from the plugin's translation.
			'subject' => '' !== $stored['subject'] ? $this->localized( 'email_' . $id . '_subject', $stored['subject'] ) : $definition['subject'],
			'body'    => '' !== $stored['body'] ? $this->localized( 'email_' . $id . '_body', $stored['body'] ) : $definition['body'],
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
	 * @return array{from_name: string, from_email: string, reply_to: string, admin_recipients: string, look: array{logo_url: string, logo_width: int, accent: string, background: string, footer_text: string}, templates: array<string, array{enabled: bool, subject: string, body: string}>}
	 */
	public static function sanitize( mixed $input ): array {
		$input = is_array( $input ) ? $input : array();
		$out   = self::defaults();

		$out['from_name']        = self::line( $input['from_name'] ?? '', 100 );
		$out['from_email']       = self::email( $input['from_email'] ?? '' );
		$out['reply_to']         = self::email( $input['reply_to'] ?? '' );
		$out['admin_recipients'] = implode( ', ', array_slice( self::email_list( is_string( $input['admin_recipients'] ?? null ) ? $input['admin_recipients'] : '' ), 0, 10 ) );
		$out['look']             = self::look( $input['look'] ?? array() );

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
	 * E-mail look (spec 14.3): logo over HTTPS, colours as #rrggbb and a
	 * plain-text footer line. Invalid values fall back to the defaults.
	 *
	 * @param mixed $input Raw values.
	 * @return array{logo_url: string, logo_width: int, accent: string, background: string, footer_text: string}
	 */
	public static function look( mixed $input ): array {
		$in    = is_array( $input ) ? $input : array();
		$color = static fn( mixed $v, string $fallback ): string => is_string( $v ) && 1 === preg_match( '/^#[0-9a-f]{6}$/iD', trim( $v ) ) ? strtolower( trim( $v ) ) : $fallback;
		$logo  = is_string( $in['logo_url'] ?? null ) ? esc_url_raw( trim( $in['logo_url'] ), array( 'https' ) ) : '';
		$logo  = str_starts_with( strtolower( $logo ), 'https://' ) ? $logo : '';
		$width = is_numeric( $in['logo_width'] ?? null ) ? (int) $in['logo_width'] : 160;
		return array(
			'logo_url'    => strlen( $logo ) <= 500 ? $logo : '',
			'logo_width'  => max( 40, min( 300, $width ) ),
			'accent'      => $color( $in['accent'] ?? null, '#0b5cad' ),
			'background'  => $color( $in['background'] ?? null, '#f4f5f7' ),
			'footer_text' => self::line( $in['footer_text'] ?? '', 300 ),
		);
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
