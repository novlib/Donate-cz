<?php
/**
 * Block types of the form builder and the sanitizing of their attributes.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Forms;

use DonateCZ\Domain\Money;
use DonateCZ\Domain\PaymentMethod;
use DonateCZ\Donations\DonationValidator;

defined( 'ABSPATH' ) || exit;

/**
 * The one list of the blocks a donation form is built from (M12 F7).
 *
 * Block names are "dcz-form/<type>". Attributes come from the post content,
 * which any campaign editor can write: every attribute is checked here
 * against its own rule, unknown attributes and blocks are dropped. Nothing
 * from the content reaches the page without this.
 */
final class FormFields {

	/**
	 * Block namespace of the form builder.
	 */
	public const NAMESPACE_PREFIX = 'dcz-form/';

	/**
	 * Wrapper block: its inner blocks are the form.
	 */
	public const WRAPPER = 'form';

	/**
	 * Blocks with fixed meaning in the donation (each at most once).
	 */
	public const CORE = array( 'amount', 'donor-name', 'email', 'phone', 'address', 'tax-receipt', 'anonymous', 'comment', 'dedication', 'payment-methods', 'cover-fees', 'consent', 'marketing', 'donate-button' );

	/**
	 * Blocks every form has: missing ones are added at the end.
	 */
	public const REQUIRED = array( 'amount', 'donor-name', 'email', 'payment-methods', 'consent', 'donate-button' );

	/**
	 * Step separator of the multi-step layout.
	 */
	public const PAGE_BREAK = 'page-break';

	/**
	 * Content without a value.
	 */
	public const CONTENT = array( 'heading', 'paragraph', 'html', 'image' );

	/**
	 * Custom fields: type => HTML input type ('' = own markup).
	 */
	public const CUSTOM = array(
		'text'     => 'text',
		'textarea' => '',
		'number'   => 'number',
		'url'      => 'url',
		'date'     => 'date',
		'checkbox' => 'checkbox',
		'select'   => '',
	);

	/**
	 * Most custom fields of one form.
	 */
	public const MAX_CUSTOM = 30;

	/**
	 * Most blocks of one form.
	 */
	public const MAX_BLOCKS = 80;

	/**
	 * Field widths in per cent.
	 */
	public const WIDTHS = array( 100, 75, 50, 25 );

	/**
	 * Modes of the date field (HTML input types).
	 */
	public const DATE_MODES = array( 'date', 'time', 'datetime-local' );

	/**
	 * Most amounts offered by one form.
	 */
	public const MAX_AMOUNTS = 8;

	/**
	 * Most monthly payments a form can stop after.
	 */
	public const MAX_INSTALMENTS = 120;

	/**
	 * Choice attributes and their values ('' or missing is the default).
	 */
	public const ENUMS = array(
		'layout'         => array( 'grid', 'list' ),
		'customAmount'   => array( 'show', 'hide' ),
		'optionType'     => array( 'icon', 'image' ),
		'icon'           => array( 'check', 'radio', 'heart' ),
		'amountType'     => array( 'fixed', 'field' ),
		'recurring'      => array( 'once', 'monthly', 'both' ),
		'recurringPlace' => array( 'amount', 'payment' ),
		'recurringStyle' => array( 'choice', 'checkbox' ),
	);

	/**
	 * Presentation attributes every block with a wrapper has.
	 */
	private const STYLE = array( 'className', 'customCss' );

	/**
	 * Attributes of a custom field.
	 */
	private const FIELD = array( 'fieldKey', 'label', 'required', 'errorMessage', 'placeholder', 'help', 'defaultValue', 'pattern', 'maxLength', 'width' );

	/**
	 * Allowed attributes by type.
	 *
	 * @return array<string, list<string>>
	 */
	private static function allowed(): array {
		$field = array_merge( self::FIELD, self::STYLE );
		return array(
			'form'            => array( 'firstLabel', 'firstTitle' ),
			'amount'          => array_merge( array( 'layout', 'columns', 'amounts', 'defaultAmount', 'customAmount', 'min', 'max', 'optionType', 'icon' ), self::STYLE ),
			'donor-name'      => array_merge( array( 'firstLabel', 'lastLabel', 'help', 'errorMessage', 'width' ), self::STYLE ),
			'email'           => array_merge( array( 'label', 'placeholder', 'help', 'errorMessage', 'width' ), self::STYLE ),
			'phone'           => array_merge( array( 'label', 'placeholder', 'help', 'errorMessage', 'required', 'width' ), self::STYLE ),
			'address'         => array_merge( array( 'required', 'help', 'width' ), self::STYLE ),
			'tax-receipt'     => array_merge( array( 'label', 'help', 'defaultValue' ), self::STYLE ),
			'anonymous'       => array_merge( array( 'label', 'help', 'defaultValue' ), self::STYLE ),
			'comment'         => array_merge( array( 'label', 'placeholder', 'help', 'errorMessage', 'required', 'maxLength', 'width' ), self::STYLE ),
			'dedication'      => array_merge( array( 'label', 'help', 'width' ), self::STYLE ),
			'payment-methods' => array_merge( array( 'label', 'help', 'methods', 'amountType', 'fixedAmount', 'amountField', 'min', 'recurring', 'recurringPlace', 'recurringStyle', 'recurringLabel', 'planName', 'stopAfter' ), self::STYLE ),
			'cover-fees'      => array_merge( array( 'label', 'help', 'defaultValue' ), self::STYLE ),
			// Consents are never checked in advance (GDPR): no default value.
			'consent'         => array_merge( array( 'label', 'help', 'errorMessage' ), self::STYLE ),
			'marketing'       => array_merge( array( 'label', 'help' ), self::STYLE ),
			'donate-button'   => array_merge( array( 'text', 'width' ), self::STYLE ),
			'page-break'      => array( 'label', 'title' ),
			'heading'         => array_merge( array( 'text', 'level' ), self::STYLE ),
			'paragraph'       => array_merge( array( 'text' ), self::STYLE ),
			'html'            => array( 'content', 'className' ),
			'image'           => array_merge( array( 'id', 'url', 'alt', 'width' ), self::STYLE ),
			'text'            => $field,
			'textarea'        => $field,
			'number'          => array_merge( $field, array( 'min', 'max', 'step' ) ),
			'url'             => $field,
			'date'            => array_merge( array_values( array_diff( $field, array( 'pattern', 'maxLength', 'placeholder' ) ) ), array( 'mode' ) ),
			'checkbox'        => array_values( array_diff( $field, array( 'pattern', 'maxLength', 'placeholder' ) ) ),
			'select'          => array_merge( array_values( array_diff( $field, array( 'pattern', 'maxLength' ) ) ), array( 'options' ) ),
		);
	}

	/**
	 * Attributes a block type keeps.
	 *
	 * @param string $type Type.
	 * @return list<string>
	 */
	public static function attribute_names( string $type ): array {
		return self::allowed()[ $type ] ?? array();
	}

	/**
	 * JSON type of an attribute in the block editor.
	 *
	 * @param string $name Attribute.
	 */
	public static function attribute_type( string $name ): string {
		return match ( $name ) {
			'required' => 'boolean',
			'maxLength', 'width', 'level', 'id', 'columns', 'defaultAmount', 'fixedAmount', 'stopAfter' => 'integer',
			'options', 'amounts', 'methods' => 'array',
			default => 'string',
		};
	}

	/**
	 * All known types (block names without the namespace).
	 *
	 * @return list<string>
	 */
	public static function types(): array {
		return array_keys( self::allowed() );
	}

	/**
	 * Builds a sanitized block, or null for an unknown type.
	 *
	 * @param string $type  Type.
	 * @param mixed  $attrs Raw attributes.
	 */
	public static function block( string $type, mixed $attrs ): ?FormBlock {
		$allowed = self::allowed()[ $type ] ?? null;
		if ( null === $allowed ) {
			return null;
		}
		$raw = is_array( $attrs ) ? $attrs : array();
		$out = array();
		foreach ( $allowed as $name ) {
			if ( array_key_exists( $name, $raw ) ) {
				$value = self::attribute( $type, $name, $raw[ $name ] );
				if ( null !== $value ) {
					$out[ $name ] = $value;
				}
			}
		}
		return new FormBlock( $type, $out );
	}

	/**
	 * Sanitizes one attribute (null drops it).
	 *
	 * @param string $type  Block type.
	 * @param string $name  Attribute.
	 * @param mixed  $value Raw value.
	 * @return mixed
	 */
	private static function attribute( string $type, string $name, mixed $value ): mixed {
		switch ( $name ) {
			case 'required':
				return true === $value || 1 === $value || '1' === $value || 'true' === $value;
			case 'help':
				return self::text( $value, 1000, true );
			case 'text':
				return self::text( $value, 'paragraph' === $type ? 2000 : 200, 'paragraph' === $type );
			case 'defaultValue':
				return self::text( $value, 500, 'textarea' === $type );
			case 'fieldKey':
				return self::key( $value );
			case 'maxLength':
				$max = 'comment' === $type ? 1000 : 5000;
				return is_numeric( $value ) ? max( 0, min( $max, (int) $value ) ) : null;
			case 'width':
				return is_numeric( $value ) && in_array( (int) $value, self::WIDTHS, true ) ? (int) $value : null;
			case 'level':
				return is_numeric( $value ) ? max( 2, min( 4, (int) $value ) ) : null;
			case 'id':
				return is_numeric( $value ) ? max( 0, (int) $value ) : null;
			case 'min':
			case 'max':
			case 'step':
				return is_scalar( $value ) && is_numeric( $value ) && strlen( (string) $value ) <= 20 ? (string) ( 0 + $value ) : null;
			case 'mode':
				return is_string( $value ) && in_array( $value, self::DATE_MODES, true ) ? $value : null;
			case 'pattern':
				return self::pattern( $value );
			case 'className':
				return self::classes( $value );
			case 'customCss':
				return self::css( $value );
			case 'url':
				return is_string( $value ) && strlen( $value ) <= 2000 ? esc_url_raw( $value, array( 'http', 'https' ) ) : null;
			case 'content':
				return is_string( $value ) ? wp_kses_post( mb_substr( $value, 0, 20000 ) ) : null;
			case 'options':
				return self::options( $value );
			case 'amounts':
				return self::amounts( $value );
			case 'methods':
				return self::methods( $value );
			case 'columns':
				return is_numeric( $value ) ? max( 1, min( 4, (int) $value ) ) : null;
			case 'defaultAmount':
			case 'fixedAmount':
				return self::crowns( $value );
			case 'stopAfter':
				return is_numeric( $value ) ? max( 0, min( self::MAX_INSTALMENTS, (int) $value ) ) : null;
			case 'amountField':
				return self::key( $value );
			case 'planName':
				return self::text( $value, 100, false );
			case 'layout':
			case 'customAmount':
			case 'optionType':
			case 'icon':
			case 'amountType':
			case 'recurring':
			case 'recurringPlace':
			case 'recurringStyle':
				return is_string( $value ) && in_array( $value, self::ENUMS[ $name ], true ) ? $value : null;
			default:
				// Labels, titles, placeholders, error messages, alt text: one line of plain text.
				return self::text( $value, 200, false );
		}
	}

	/**
	 * Plain text ('' for anything but a string or number).
	 *
	 * @param mixed $value     Value.
	 * @param int   $max       Maximum characters.
	 * @param bool  $multiline Keep line breaks.
	 */
	public static function text( mixed $value, int $max, bool $multiline ): string {
		if ( ! is_string( $value ) && ! is_int( $value ) ) {
			return '';
		}
		return mb_substr( DonationValidator::clean( (string) $value, $multiline ), 0, $max );
	}

	/**
	 * Custom field key: a-z, 0-9 and "_", at most 40 characters ('' when invalid).
	 *
	 * @param mixed $value Value.
	 */
	public static function key( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$key = trim( (string) preg_replace( '/[^a-z0-9_]+/', '_', strtolower( remove_accents( $value ) ) ), '_' );
		return substr( $key, 0, 40 );
	}

	/**
	 * Input pattern, kept only when it compiles as a PCRE and a JavaScript
	 * pattern alike (no delimiters, lookbehind or modifiers needed).
	 *
	 * @param mixed $value Value.
	 */
	private static function pattern( mixed $value ): ?string {
		if ( ! is_string( $value ) || '' === $value || strlen( $value ) > 200 || 1 === preg_match( '/[\x00-\x1F]|\(\?[<P#]|\\\\[pPQEKAzZG]|(?<!\\\\)\{(?!\d+(?:,\d*)?\})/', $value ) ) {
			return null;
		}
		return null === self::match( $value, '' ) ? null : $value;
	}

	/**
	 * Whether a value matches a pattern as a whole.
	 *
	 * @param string $pattern Pattern from pattern().
	 * @param string $value   Value.
	 * @return bool|null Whether it matches; null for an invalid pattern.
	 */
	public static function match( string $pattern, string $value ): ?bool {
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- An invalid pattern is reported by the return value.
		$result = @preg_match( '/^(?:' . str_replace( '/', '\/', $pattern ) . ')$/Du', $value );
		return false === $result ? null : 1 === $result;
	}

	/**
	 * CSS classes: at most five valid class names.
	 *
	 * @param mixed $value Value.
	 */
	private static function classes( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$parts   = preg_split( '/\s+/', trim( $value ) );
		$classes = array_filter( array_map( 'sanitize_html_class', false === $parts ? array() : $parts ) );
		return implode( ' ', array_slice( array_values( array_unique( $classes ) ), 0, 5 ) );
	}

	/**
	 * Custom CSS: declarations for the block's own element only ("color:
	 * red; margin-top: 1em"). Braces, angle brackets, at-rules, escapes,
	 * comments and url()/expression() are removed, so the text can never
	 * leave its rule or the style element, nor load anything.
	 *
	 * @param mixed $value Value.
	 */
	public static function css( mixed $value ): string {
		if ( ! is_string( $value ) || ! mb_check_encoding( $value, 'UTF-8' ) ) {
			return '';
		}
		$css = (string) preg_replace( '#/\*.*?(\*/|$)#s', '', $value );
		$css = (string) preg_replace( '/(url|expression|image-set|image|element|attr|env|var)\s*\(|@|\\\\|[{}<>`]|javascript:|behavior|-moz-binding/i', '', $css );
		$css = (string) preg_replace( '/[\x00-\x1F\x7F]+/', ' ', $css );
		return mb_substr( trim( $css ), 0, 2000 );
	}

	/**
	 * Options of a select field: list of {label, value}, at most 50.
	 *
	 * @param mixed $value List of {label, value} or of strings.
	 * @return list<array{label: string, value: string}>
	 */
	private static function options( mixed $value ): array {
		$out  = array();
		$seen = array();
		foreach ( is_array( $value ) ? $value : array() as $option ) {
			$label = self::text( is_array( $option ) ? ( $option['label'] ?? '' ) : $option, 200, false );
			$val   = self::text( is_array( $option ) ? ( $option['value'] ?? '' ) : '', 100, false );
			$val   = '' === $val ? mb_substr( $label, 0, 100 ) : $val;
			if ( '' === $label || isset( $seen[ $val ] ) ) {
				continue;
			}
			$seen[ $val ] = true;
			$out[]        = array(
				'label' => $label,
				'value' => $val,
			);
			if ( count( $out ) >= 50 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Offered amounts of the amount block: list of {amount (whole crowns),
	 * label, image}, each amount once, at most MAX_AMOUNTS.
	 *
	 * @param mixed $value Raw list.
	 * @return list<array{amount: int, label: string, image: string}>
	 */
	private static function amounts( mixed $value ): array {
		$out  = array();
		$seen = array();
		foreach ( is_array( $value ) ? $value : array() as $item ) {
			$amount = self::crowns( is_array( $item ) ? ( $item['amount'] ?? null ) : $item );
			if ( null === $amount || isset( $seen[ $amount ] ) ) {
				continue;
			}
			$seen[ $amount ] = true;
			$image           = is_array( $item ) && is_string( $item['image'] ?? null ) && strlen( $item['image'] ) <= 2000 ? esc_url_raw( $item['image'], array( 'http', 'https' ) ) : '';
			$out[]           = array(
				'amount' => $amount,
				'label'  => self::text( is_array( $item ) ? ( $item['label'] ?? '' ) : '', 100, false ),
				'image'  => $image,
			);
			if ( count( $out ) >= self::MAX_AMOUNTS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Payment methods of a form: known method IDs, each once.
	 *
	 * @param mixed $value Raw list.
	 * @return list<string>
	 */
	private static function methods( mixed $value ): array {
		$ids = array_filter( is_array( $value ) ? $value : array(), 'is_string' );
		return array_values( array_intersect( PaymentMethod::ids(), $ids ) );
	}

	/**
	 * Whole crowns from 1 up to the largest donation (null when invalid).
	 *
	 * @param mixed $value Value.
	 */
	private static function crowns( mixed $value ): ?int {
		if ( is_string( $value ) ) {
			$value = str_replace( array( ' ', "\u{00A0}" ), '', $value );
		}
		if ( ! is_int( $value ) && ! ( is_string( $value ) && ctype_digit( $value ) ) ) {
			return null;
		}
		$crowns = (int) $value;
		return $crowns >= 1 && $crowns <= intdiv( Money::MAX_AMOUNT, 100 ) ? $crowns : null;
	}
}
