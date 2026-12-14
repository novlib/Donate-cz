<?php
/**
 * Server-side validation of the custom fields of a form.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Forms;

use DonateCZ\Donations\DonationValidator;

defined( 'ABSPATH' ) || exit;

/**
 * Checks the values of the form's own fields (spec 23.1: nothing the
 * browser sends is trusted). Only fields of the campaign's form are read;
 * anything else in the request is ignored. Each value is checked against
 * its block: required, length, pattern, type (number, URL, date) and, for
 * a select, the offered options.
 */
final class CustomFields {

	/**
	 * Default maximum length of a value.
	 */
	public const MAX_LENGTH = 500;

	/**
	 * Maximum length of a multi-line value.
	 */
	public const MAX_TEXTAREA = 2000;

	/**
	 * Validates the submitted values.
	 *
	 * @param FormSchema $form   Form.
	 * @param mixed      $values The "fields" object of the request (key => value).
	 * @return array{values: list<array{key: string, label: string, value: string}>, errors: array<string, string>}
	 */
	public static function validate( FormSchema $form, mixed $values ): array {
		$values = is_array( $values ) ? $values : array();
		$out    = array();
		$errors = array();
		foreach ( $form->custom_fields() as $field ) {
			$key   = $field->key();
			$raw   = $values[ $key ] ?? '';
			$error = null;
			$value = self::value( $field, is_string( $raw ) || is_int( $raw ) || is_bool( $raw ) ? $raw : '', $error );
			if ( null !== $error ) {
				$errors[ 'field_' . $key ] = $error;
				continue;
			}
			if ( '' !== $value ) {
				$out[] = array(
					'key'   => $key,
					'label' => '' !== $field->text( 'label' ) ? $field->text( 'label' ) : $key,
					'value' => $value,
				);
			}
		}
		return array(
			'values' => $out,
			'errors' => $errors,
		);
	}

	/**
	 * Normalized value of one field ('' when empty); sets $error when invalid.
	 *
	 * @param FormBlock       $field Field.
	 * @param string|int|bool $raw   Submitted value.
	 * @param string|null     $error Error (out).
	 */
	private static function value( FormBlock $field, string|int|bool $raw, ?string &$error ): string {
		$required = (bool) $field->attr( 'required', false );
		$custom   = $field->text( 'errorMessage' );
		$missing  = '' !== $custom ? $custom : __( 'This field is required.', 'donate-cz' );

		if ( 'checkbox' === $field->type ) {
			$checked = in_array( $raw, array( true, 1, '1', 'on', 'true' ), true );
			if ( $required && ! $checked ) {
				$error = $missing;
			}
			return $checked ? __( 'Yes', 'donate-cz' ) : '';
		}

		$value = DonationValidator::clean( (string) $raw, 'textarea' === $field->type );
		if ( '' === $value ) {
			if ( $required ) {
				$error = $missing;
			}
			return '';
		}

		$limit = 'textarea' === $field->type ? self::MAX_TEXTAREA : self::MAX_LENGTH;
		$max   = (int) $field->attr( 'maxLength', 0 );
		$max   = $max > 0 ? min( $max, $limit ) : $limit;
		if ( mb_strlen( $value ) > $max ) {
			/* translators: %d: maximum number of characters. */
			$error = sprintf( _n( 'Use at most %d character.', 'Use at most %d characters.', $max, 'donate-cz' ), $max );
			return '';
		}

		$invalid = '' !== $custom ? $custom : __( 'Enter a valid value.', 'donate-cz' );
		switch ( $field->type ) {
			case 'number':
				$min_attr = $field->text( 'min' );
				$max_attr = $field->text( 'max' );
				if ( ! is_numeric( $value ) || strlen( $value ) > 20 || ( '' !== $min_attr && (float) $value < (float) $min_attr ) || ( '' !== $max_attr && (float) $value > (float) $max_attr ) ) {
					$error = $invalid;
					return '';
				}
				break;
			case 'url':
				$url = esc_url_raw( $value, array( 'http', 'https' ) );
				if ( '' === $url || false === filter_var( $url, FILTER_VALIDATE_URL ) ) {
					$error = '' !== $custom ? $custom : __( 'Enter a valid web address (https://…).', 'donate-cz' );
					return '';
				}
				$value = $url;
				break;
			case 'date':
				if ( ! self::valid_date( $value, (string) $field->attr( 'mode', 'date' ) ) ) {
					$error = $invalid;
					return '';
				}
				break;
			case 'select':
				foreach ( (array) $field->attr( 'options', array() ) as $option ) {
					if ( is_array( $option ) && ( $option['value'] ?? null ) === $value ) {
						return (string) $option['label'];
					}
				}
				$error = $invalid;
				return '';
		}

		$pattern = $field->text( 'pattern' );
		if ( '' !== $pattern && true !== FormFields::match( $pattern, $value ) ) {
			$error = $invalid;
			return '';
		}
		return $value;
	}

	/**
	 * Whether a value is a valid date, time or both (HTML input formats).
	 *
	 * @param string $value Value.
	 * @param string $mode  date, time or datetime-local.
	 */
	private static function valid_date( string $value, string $mode ): bool {
		$time = '([01]\d|2[0-3]):[0-5]\d';
		$date = '(\d{4})-(\d{2})-(\d{2})';
		$re   = match ( $mode ) {
			'time'           => '/^' . $time . '$/D',
			'datetime-local' => '/^' . $date . 'T' . $time . '$/D',
			default          => '/^' . $date . '$/D',
		};
		if ( 1 !== preg_match( $re, $value, $m ) ) {
			return false;
		}
		return 'time' === $mode || checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}
}
