<?php
/**
 * Server-side validation of a donation request.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Donations;

use DonateCZ\Domain\Campaign;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\PaymentMethod;
use DonateCZ\Forms\CustomFields;
use DonateCZ\Forms\FormOffer;
use DonateCZ\Forms\FormBlock;
use DonateCZ\Payments\FeeCalculator;

defined( 'ABSPATH' ) || exit;

/**
 * Validates and normalizes the submitted form (spec 6.1, 23.1 "amount
 * manipulation"). Nothing the browser sends is trusted: the campaign, its
 * limits, the method, its gateway and the fee are always recomputed here.
 * Which optional fields exist, and the rules of the form's own fields,
 * come from the campaign's form (M12 F7), never from the request.
 */
final class DonationValidator {

	public const DEDICATION_TYPES = array( 'in_honor', 'in_memory' );

	/**
	 * Validated values.
	 *
	 * @var array<string, mixed>
	 */
	private array $data = array();

	/**
	 * Errors by field.
	 *
	 * @var array<string, string>
	 */
	private array $errors = array();

	/**
	 * Constructor.
	 *
	 * @param Campaign                                                                                                 $campaign            Campaign.
	 * @param list<array{id: string, label: string, gateway: string, min: int, max: int, fee_bp: int, fee_fixed: int}> $methods             Methods available for the chosen frequency.
	 * @param int                                                                                                      $card_min_amount     Minimum card amount in haléře (spec 23.2).
	 * @param bool                                                                                                     $recurring_available Monthly donations can be processed.
	 * @param bool                                                                                                     $marketing_enabled   The marketing consent checkbox is shown.
	 * @param bool                                                                                                     $receipts_enabled    The organization may issue receipts (setting).
	 * @param bool                                                                                                     $birth_date_enabled  The optional date of birth field is shown (setting).
	 */
	public function __construct(
		private Campaign $campaign,
		private array $methods,
		private int $card_min_amount,
		private bool $recurring_available,
		private bool $marketing_enabled = false,
		private bool $receipts_enabled = true,
		private bool $birth_date_enabled = false,
	) {
	}

	/**
	 * Validates input.
	 *
	 * @param array<string, mixed> $input Decoded request body.
	 * @param int                  $now   Unix time.
	 * @return bool Whether the input is valid.
	 */
	public function validate( array $input, int $now ): bool {
		$this->data   = array();
		$this->errors = array();
		$c            = $this->campaign;
		$form         = $c->form();
		$offer        = FormOffer::of( $c );

		if ( ! $c->accepts_donations( $now ) ) {
			$this->errors['campaign'] = __( 'This campaign does not accept donations at the moment.', 'donate-cz' );
			return false;
		}

		// Frequency.
		$frequency = self::str( $input, 'frequency' );
		if ( ! in_array( $frequency, $offer->frequencies, true ) ) {
			$this->errors['frequency'] = __( 'Choose how often you want to give.', 'donate-cz' );
		} elseif ( 'monthly' === $frequency && ! $this->recurring_available ) {
			$this->errors['frequency'] = __( 'Monthly donations are not available yet. Please choose a one-time donation.', 'donate-cz' );
		}
		$this->data['frequency'] = $frequency;

		// Amount (integer haléře; no floats, no strings with decimals). A fixed
		// amount or one taken from another field never comes from the request.
		$amount = $input['amount'] ?? null;
		if ( 'fixed' === $offer->amount_type ) {
			$amount = $offer->fixed;
		} elseif ( 'field' === $offer->amount_type ) {
			$fields = is_array( $input['fields'] ?? null ) ? $input['fields'] : array();
			$value  = $fields[ $offer->amount_field ] ?? null;
			$value  = is_string( $value ) || is_int( $value ) ? str_replace( ' ', '', (string) $value ) : '';
			$amount = 1 === preg_match( '/^\d{1,10}$/D', $value ) ? (int) $value * 100 : null;
		}
		if ( is_string( $amount ) && 1 === preg_match( '/^\d{1,13}$/D', $amount ) ) {
			$amount = (int) $amount;
		}
		$min     = $offer->min;
		$max     = $offer->max;
		$offered = $offer->donor_chooses() && in_array( $amount, $offer->amounts, true );
		if ( ! is_int( $amount ) || $amount <= 0 || $amount > Money::MAX_AMOUNT ) {
			$this->errors['amount'] = __( 'Enter the amount you want to give.', 'donate-cz' );
			$amount                 = 0;
		} elseif ( 0 !== $amount % 100 ) {
			$this->errors['amount'] = __( 'Enter the amount in whole crowns.', 'donate-cz' );
		} elseif ( $offered || 'fixed' === $offer->amount_type ) {
			// An offered or fixed amount is always accepted.
			$amount = (int) $amount;
		} elseif ( $offer->donor_chooses() && ! $offer->custom ) {
			$this->errors['amount'] = __( 'Choose one of the offered amounts.', 'donate-cz' );
		} elseif ( $amount < $min ) {
			/* translators: %s: minimum amount, e.g. "100 Kč". */
			$this->errors['amount'] = sprintf( __( 'The minimum donation is %s.', 'donate-cz' ), Money::of( $min )->format() );
		} elseif ( $amount > $max ) {
			/* translators: %s: maximum amount, e.g. "100 000 Kč". */
			$this->errors['amount'] = sprintf( __( 'The maximum donation is %s.', 'donate-cz' ), Money::of( $max )->format() );
		}
		$this->data['amount'] = $amount;

		// Method: must be offered right now, for this campaign.
		$method_id = self::str( $input, 'method' );
		$override  = (array) $c->get( 'methods_override' );
		$method    = null;
		foreach ( $this->methods as $candidate ) {
			if ( $candidate['id'] === $method_id && $offer->allows_method( $method_id, array_values( array_filter( $override, 'is_string' ) ) ) ) {
				$method = $candidate;
				break;
			}
		}
		if ( null === $method ) {
			$this->errors['method'] = __( 'Choose a payment method.', 'donate-cz' );
		} elseif ( ! isset( $this->errors['amount'] ) ) {
			if ( PaymentMethod::is_card( $method['id'] ) && $amount < $this->card_min_amount ) {
				/* translators: %s: minimum amount, e.g. "100 Kč". */
				$this->errors['amount'] = sprintf( __( 'The minimum card payment is %s.', 'donate-cz' ), Money::of( $this->card_min_amount )->format() );
			} elseif ( $method['min'] > 0 && $amount < $method['min'] ) {
				/* translators: %s: minimum amount, e.g. "100 Kč". */
				$this->errors['amount'] = sprintf( __( 'The minimum for this payment method is %s.', 'donate-cz' ), Money::of( $method['min'] )->format() );
			} elseif ( $method['max'] > 0 && $amount > $method['max'] ) {
				/* translators: %s: maximum amount, e.g. "100 000 Kč". */
				$this->errors['amount'] = sprintf( __( 'The maximum for this payment method is %s.', 'donate-cz' ), Money::of( $method['max'] )->format() );
			}
		}
		$this->data['method'] = $method['id'] ?? '';
		// Monthly donation set up by the form: its name at the gateway and its end.
		$this->data['plan_name']    = $offer->plan_name;
		$this->data['installments'] = 'monthly' === $frequency ? $offer->stop_after : 0;
		$this->data['gateway']      = $method['gateway'] ?? '';

		// Covered fees are computed from the method's fee settings, never taken from input.
		$this->data['fee'] = 0;
		if ( null !== $method && $form->has( 'cover-fees' ) && self::flag( $input, 'cover_fees' ) && ! isset( $this->errors['amount'] ) ) {
			$this->data['fee'] = FeeCalculator::covered_fee( $amount, $method['fee_bp'], $method['fee_fixed'] );
		}

		// Donor.
		$name = $form->first( 'donor-name' );
		$this->text( $input, 'first_name', 100, true, self::message( $name, __( 'Enter your first name.', 'donate-cz' ) ) );
		$this->text( $input, 'last_name', 100, true, self::message( $name, __( 'Enter your last name.', 'donate-cz' ) ) );

		$email = strtolower( trim( self::str( $input, 'email' ) ) );
		if ( '' === $email || strlen( $email ) > 191 || ! is_email( $email ) || sanitize_email( $email ) !== $email ) {
			$this->errors['email'] = self::message( $form->first( 'email' ), __( 'Enter a valid e-mail address.', 'donate-cz' ) );
		}
		$this->data['email'] = $email;

		$phone_block = $form->first( 'phone' );
		$phone       = null === $phone_block ? '' : self::str( $input, 'phone' );
		if ( '' === trim( $phone ) && null !== $phone_block && $phone_block->attr( 'required', false ) ) {
			$this->errors['phone'] = self::message( $phone_block, __( 'Enter your phone number.', 'donate-cz' ) );
		} elseif ( '' !== $phone && 1 !== preg_match( '/^\+?[0-9 ]{6,20}$/D', $phone ) ) {
			$this->errors['phone'] = self::message( $phone_block, __( 'Enter a valid phone number.', 'donate-cz' ) );
		}
		$this->data['phone'] = preg_replace( '/\s+/', ' ', trim( $phone ) ) ?? '';

		$this->text( $input, 'company', 200, false, '' );
		$ico = preg_replace( '/\s+/', '', self::str( $input, 'ico' ) ) ?? '';
		if ( '' !== $ico && ! \DonateCZ\Core\Settings::is_valid_ico( $ico ) ) {
			$this->errors['ico'] = __( 'Enter a valid company ID (8 digits).', 'donate-cz' );
		}
		$this->data['ico'] = $ico;

		// Tax receipt: address is required for the receipt.
		$receipt                   = $this->receipts_enabled && (bool) $c->get( 'tax_receipt_enabled' ) && $form->has( 'tax-receipt' ) && self::flag( $input, 'tax_receipt' );
		$this->data['tax_receipt'] = $receipt;
		// The address block asks for the address always; without it only a receipt needs one.
		$address = $form->first( 'address' );
		$needs   = $receipt || ( null !== $address && (bool) $address->attr( 'required', false ) );
		$this->text( $input, 'street', 200, $needs, __( 'Enter your street and house number.', 'donate-cz' ) );
		$this->text( $input, 'city', 100, $needs, __( 'Enter your city.', 'donate-cz' ) );
		$zip = preg_replace( '/\s+/', '', self::str( $input, 'zip' ) ) ?? '';
		if ( ( $needs || '' !== $zip ) && 1 !== preg_match( '/^\d{5}$/D', $zip ) ) {
			$this->errors['zip'] = __( 'Enter a valid postal code (5 digits).', 'donate-cz' );
		}
		$this->data['zip'] = $zip;

		// Optional date of birth for the receipt (setting, off by default).
		$this->data['birth_date'] = '';
		$birth                    = $receipt && $this->birth_date_enabled ? self::str( $input, 'birth_date' ) : '';
		if ( '' !== $birth ) {
			if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $birth, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || (int) $m[1] < 1900 || $birth > gmdate( 'Y-m-d', $now ) ) {
				$this->errors['birth_date'] = __( 'Enter a valid date of birth.', 'donate-cz' );
			} else {
				$this->data['birth_date'] = $birth;
			}
		}

		// Optional extras, only where the campaign allows them.
		$this->data['anonymous'] = $form->has( 'anonymous' ) && self::flag( $input, 'anonymous' );

		$this->data['message'] = '';
		$comment               = $form->first( 'comment' );
		if ( null !== $comment ) {
			$max = (int) $comment->attr( 'maxLength', 0 );
			$this->text( $input, 'message', $max > 0 ? $max : 1000, (bool) $comment->attr( 'required', false ), self::message( $comment, __( 'This field is required.', 'donate-cz' ) ), true );
		}

		$this->data['dedication_type'] = '';
		$this->data['dedication_name'] = '';
		if ( $form->has( 'dedication' ) ) {
			$type = self::str( $input, 'dedication_type' );
			if ( in_array( $type, self::DEDICATION_TYPES, true ) ) {
				$this->data['dedication_type'] = $type;
				$this->text( $input, 'dedication_name', 191, true, __( 'Enter the name of the person you dedicate the gift to.', 'donate-cz' ) );
			}
		}

		// Consents.
		if ( ! self::flag( $input, 'consent' ) ) {
			$this->errors['consent'] = self::message( $form->first( 'consent' ), __( 'Please agree to the processing of your personal data.', 'donate-cz' ) );
		}
		$this->data['marketing'] = $this->marketing_enabled && $form->has( 'marketing' ) && self::flag( $input, 'marketing' );

		// The form's own fields.
		$custom               = CustomFields::validate( $form, $input['fields'] ?? array() );
		$this->data['fields'] = $custom['values'];
		$this->errors        += $custom['errors'];

		// Context.
		$source                    = $input['source_page'] ?? 0;
		$this->data['source_page'] = is_int( $source ) || ( is_string( $source ) && ctype_digit( $source ) ) ? max( 0, (int) $source ) : 0;
		$this->data['utm']         = self::utm( $input['utm'] ?? array() );

		return array() === $this->errors;
	}

	/**
	 * Validated values.
	 *
	 * @return array<string, mixed>
	 */
	public function data(): array {
		return $this->data;
	}

	/**
	 * Errors by field.
	 *
	 * @return array<string, string>
	 */
	public function errors(): array {
		return $this->errors;
	}

	/**
	 * Error text of a block: its own message, else the default.
	 *
	 * @param FormBlock|null $block   Block.
	 * @param string         $fallback Default message.
	 */
	private static function message( ?FormBlock $block, string $fallback ): string {
		$custom = null === $block ? '' : $block->text( 'errorMessage' );
		return '' !== $custom ? $custom : $fallback;
	}

	/**
	 * Validates a plain text field.
	 *
	 * @param array<string, mixed> $input     Input.
	 * @param string               $key       Field.
	 * @param int                  $max       Maximum characters.
	 * @param bool                 $required  Required.
	 * @param string               $error     Error when missing.
	 * @param bool                 $multiline Keep line breaks.
	 */
	private function text( array $input, string $key, int $max, bool $required, string $error, bool $multiline = false ): void {
		$raw   = self::str( $input, $key );
		$value = self::clean( $raw, $multiline );
		if ( $required && '' === $value ) {
			$this->errors[ $key ] = $error;
		} elseif ( mb_strlen( $value ) > $max ) {
			/* translators: %d: maximum number of characters. */
			$this->errors[ $key ] = sprintf( _n( 'Use at most %d character.', 'Use at most %d characters.', $max, 'donate-cz' ), $max );
		}
		$this->data[ $key ] = mb_substr( $value, 0, $max );
	}

	/**
	 * Plain text: valid UTF-8, no tags, no control characters, trimmed.
	 *
	 * @param string $value     Value.
	 * @param bool   $multiline Keep line breaks.
	 */
	public static function clean( string $value, bool $multiline = false ): string {
		if ( ! mb_check_encoding( $value, 'UTF-8' ) ) {
			return '';
		}
		$value = $multiline ? sanitize_textarea_field( $value ) : sanitize_text_field( $value );
		$value = (string) preg_replace( $multiline ? '/[\x00-\x09\x0B\x0C\x0E-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u' : '/[\x00-\x1F\x7F\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $value );
		return trim( $value );
	}

	/**
	 * Scalar input as string ('' for arrays, objects and null).
	 *
	 * @param array<string, mixed> $input Input.
	 * @param string               $key   Key.
	 */
	private static function str( array $input, string $key ): string {
		$value = $input[ $key ] ?? '';
		return is_string( $value ) || is_int( $value ) ? (string) $value : '';
	}

	/**
	 * Boolean input (true, 1, "1", "on", "true").
	 *
	 * @param array<string, mixed> $input Input.
	 * @param string               $key   Key.
	 */
	private static function flag( array $input, string $key ): bool {
		return in_array( $input[ $key ] ?? false, array( true, 1, '1', 'on', 'true' ), true );
	}

	/**
	 * UTM parameters: known keys only, short plain text.
	 *
	 * @param mixed $utm Input.
	 * @return array<string, string>
	 */
	private static function utm( mixed $utm ): array {
		$out = array();
		foreach ( array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content' ) as $key ) {
			if ( is_array( $utm ) && isset( $utm[ $key ] ) && is_string( $utm[ $key ] ) ) {
				$value = mb_substr( self::clean( $utm[ $key ] ), 0, 100 );
				if ( '' !== $value ) {
					$out[ $key ] = $value;
				}
			}
		}
		return $out;
	}
}
