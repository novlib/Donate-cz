<?php
/**
 * Campaign entity.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Domain;

use DonateCZ\Forms\FormDefaults;
use DonateCZ\Forms\FormSchema;

defined( 'ABSPATH' ) || exit;

/**
 * A fundraising campaign: the dcz_campaign post plus its settings (spec 3.1).
 *
 * Amounts are in haléře. All values pass through sanitize() before they are
 * stored, so a Campaign built from stored meta is always valid.
 */
final class Campaign {

	public const POST_TYPE = 'dcz_campaign';
	public const META_KEY  = '_dcz_campaign';

	/**
	 * Post meta with the form ID: six characters a-z and 0-9.
	 */
	public const FORM_ID_META = '_dcz_form_id';

	/**
	 * Post meta with the form built from the blocks of the content (JSON, FormSchema::to_array()).
	 */
	public const FORM_META = '_dcz_form';

	/**
	 * Post meta with the campaign description (HTML). Until 1.0.7 it was the
	 * post content, which now holds the form (migration 13).
	 */
	public const DESCRIPTION_META = '_dcz_description';

	/**
	 * Whether a string is a well-formed form ID.
	 *
	 * @param mixed $value Value.
	 */
	public static function valid_form_id( mixed $value ): bool {
		return is_string( $value ) && 1 === preg_match( '/^[a-z0-9]{6}$/D', $value );
	}

	public const TYPES = array( 'general', 'emergency', 'annual', 'tribute', 'community' );
	/**
	 * Whether the campaign takes donations ("Donations" in the editor). It is
	 * separate from the post status: only a published campaign is live, and
	 * the post status is the one source of truth for that. "draft" was a
	 * value here until 1.0.3 and is read as "active" (migration 11).
	 */
	public const STATUSES   = array( 'active', 'paused', 'completed', 'archived' );
	public const GOAL_TYPES = array( 'amount', 'donations_count', 'none' );
	public const RECURRING  = array( 'none', 'optional', 'forced_monthly' );
	public const FREQUENCY  = array( 'once', 'monthly' );

	/**
	 * Post ID.
	 *
	 * @var int
	 */
	public int $id = 0;

	/**
	 * Title.
	 *
	 * @var string
	 */
	public string $title = '';

	/**
	 * Description (HTML from DESCRIPTION_META; the renderer filters it).
	 *
	 * @var string
	 */
	public string $description = '';

	/**
	 * Whether the post is published.
	 *
	 * @var bool
	 */
	public bool $published = false;

	/**
	 * Form ID of the shortcode [donate_cz_form id="…"] (M12, OPEN-QUESTIONS 183).
	 *
	 * @var string
	 */
	public string $form_id = '';

	/**
	 * Post excerpt (plain text for campaign cards).
	 *
	 * @var string
	 */
	public string $excerpt = '';

	/**
	 * Featured image attachment ID (0 = none).
	 *
	 * @var int
	 */
	public int $image_id = 0;

	/**
	 * Form built in the editor (null: the default form, see form()).
	 *
	 * @var FormSchema|null
	 */
	public ?FormSchema $form = null;

	/**
	 * Settings (see defaults()).
	 *
	 * @var array<string, mixed>
	 */
	public array $settings;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $settings Sanitized settings.
	 */
	public function __construct( array $settings = array() ) {
		$this->settings = array_merge( self::defaults(), $settings );
	}

	/**
	 * Default settings of a new campaign.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'type'                  => 'general',
			'status'                => 'active',
			'goal_type'             => 'amount',
			'goal_value'            => 0,
			'start_at'              => '',
			'end_at'                => '',
			'show_progress'         => true,
			'show_donor_count'      => true,
			'show_days_left'        => true,
			'suggested_amounts'     => array( 20000, 50000, 100000, 200000 ),
			'default_amount'        => 50000,
			'min_amount'            => 10000,
			'max_amount'            => 10000000,
			'allow_custom_amount'   => true,
			'recurring'             => 'optional',
			'default_frequency'     => 'once',
			'tax_receipt_enabled'   => true,
			'tax_receipt_purpose'   => '',
			'allow_anonymous'       => true,
			'allow_message'         => true,
			'allow_dedication'      => false,
			'methods_override'      => array(),
			'thank_you_page_id'     => 0,
			'thank_you_message'     => '',
			'success_redirect_url'  => '',
			'bank_account_override' => '',
		);
	}

	/**
	 * Sanitizes submitted settings. Unknown keys are dropped, invalid values
	 * fall back to defaults, amount limits are made consistent.
	 *
	 * @param mixed $input Submitted settings.
	 * @return array<string, mixed>
	 */
	public static function sanitize( mixed $input ): array {
		$in  = is_array( $input ) ? $input : array();
		$d   = self::defaults();
		$out = array();

		$enum = static fn( string $key, array $allowed ): string => isset( $in[ $key ] ) && is_string( $in[ $key ] ) && in_array( $in[ $key ], $allowed, true ) ? $in[ $key ] : (string) $d[ $key ];
		$bool = static fn( string $key ): bool => array_key_exists( $key, $in ) ? in_array( $in[ $key ], array( true, 1, '1', 'on', 'yes', 'true' ), true ) : (bool) $d[ $key ];
		$int  = static fn( string $key, int $min, int $max ): int => isset( $in[ $key ] ) && is_scalar( $in[ $key ] ) && is_numeric( $in[ $key ] ) ? max( $min, min( $max, (int) $in[ $key ] ) ) : (int) $d[ $key ];
		$text = static fn( string $key, int $max ): string => isset( $in[ $key ] ) && is_scalar( $in[ $key ] ) ? mb_substr( trim( (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', wp_strip_all_tags( (string) $in[ $key ] ) ) ), 0, $max ) : (string) $d[ $key ];

		$out['type']                  = $enum( 'type', self::TYPES );
		$out['status']                = $enum( 'status', self::STATUSES );
		$out['goal_type']             = $enum( 'goal_type', self::GOAL_TYPES );
		$out['goal_value']            = $int( 'goal_value', 0, Money::MAX_AMOUNT );
		$out['start_at']              = self::sanitize_date( $in['start_at'] ?? '' );
		$out['end_at']                = self::sanitize_date( $in['end_at'] ?? '' );
		$out['show_progress']         = $bool( 'show_progress' );
		$out['show_donor_count']      = $bool( 'show_donor_count' );
		$out['show_days_left']        = $bool( 'show_days_left' );
		$out['min_amount']            = $int( 'min_amount', 100, Money::MAX_AMOUNT );
		$out['max_amount']            = $int( 'max_amount', 100, Money::MAX_AMOUNT );
		$out['allow_custom_amount']   = $bool( 'allow_custom_amount' );
		$out['recurring']             = $enum( 'recurring', self::RECURRING );
		$out['default_frequency']     = $enum( 'default_frequency', self::FREQUENCY );
		$out['tax_receipt_enabled']   = $bool( 'tax_receipt_enabled' );
		$out['tax_receipt_purpose']   = $text( 'tax_receipt_purpose', 500 );
		$out['allow_anonymous']       = $bool( 'allow_anonymous' );
		$out['allow_message']         = $bool( 'allow_message' );
		$out['allow_dedication']      = $bool( 'allow_dedication' );
		$out['thank_you_page_id']     = $int( 'thank_you_page_id', 0, PHP_INT_MAX );
		$out['thank_you_message']     = $text( 'thank_you_message', 1000 );
		$out['bank_account_override'] = $text( 'bank_account_override', 64 );

		$url                         = isset( $in['success_redirect_url'] ) && is_string( $in['success_redirect_url'] ) ? trim( $in['success_redirect_url'] ) : '';
		$out['success_redirect_url'] = 1 === preg_match( '#^https?://[^\s<>"\']+$#i', $url ) ? $url : '';

		if ( $out['min_amount'] > $out['max_amount'] ) {
			$out['max_amount'] = $out['min_amount'];
		}

		$amounts = $in['suggested_amounts'] ?? $d['suggested_amounts'];
		if ( is_string( $amounts ) ) {
			$amounts = self::parse_amount_list( $amounts );
		}
		$clean = array();
		foreach ( is_array( $amounts ) ? $amounts : array() as $amount ) {
			if ( is_int( $amount ) || ( is_string( $amount ) && ctype_digit( $amount ) ) ) {
				$value = (int) $amount;
				if ( $value >= $out['min_amount'] && $value <= $out['max_amount'] ) {
					$clean[] = $value;
				}
			}
		}
		$clean = array_values( array_unique( $clean ) );
		sort( $clean );
		$out['suggested_amounts'] = array_slice( $clean, 0, 8 );

		$default               = $int( 'default_amount', 0, Money::MAX_AMOUNT );
		$out['default_amount'] = in_array( $default, $out['suggested_amounts'], true ) || ( $out['allow_custom_amount'] && $default >= $out['min_amount'] && $default <= $out['max_amount'] )
			? $default
			: ( $out['suggested_amounts'][0] ?? $out['min_amount'] );

		if ( array() === $out['suggested_amounts'] && ! $out['allow_custom_amount'] ) {
			$out['allow_custom_amount'] = true;
		}
		if ( 'none' === $out['recurring'] ) {
			$out['default_frequency'] = 'once';
		} elseif ( 'forced_monthly' === $out['recurring'] ) {
			$out['default_frequency'] = 'monthly';
		}

		$methods                 = $in['methods_override'] ?? array();
		$out['methods_override'] = array_values( array_intersect( is_array( $methods ) ? array_map( 'strval', $methods ) : array(), PaymentMethod::ids() ) );

		return $out;
	}

	/**
	 * Parses "200, 500, 1 000" (crowns) into haléře.
	 *
	 * @param string $input Comma separated amounts in crowns.
	 * @return list<int>
	 */
	public static function parse_amount_list( string $input ): array {
		$amounts = array();
		foreach ( explode( ',', str_replace( ';', ',', $input ) ) as $part ) {
			try {
				$amounts[] = Money::parse( $part )->amount;
			} catch ( \InvalidArgumentException $e ) {
				continue;
			}
		}
		return $amounts;
	}

	/**
	 * Accepts "YYYY-MM-DD" or "YYYY-MM-DDTHH:MM" (site time is converted by the caller).
	 *
	 * @param mixed $value Value.
	 */
	private static function sanitize_date( mixed $value ): string {
		if ( ! is_string( $value ) ) {
			return '';
		}
		$value = trim( $value );
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::\d{2})?)?$/', $value, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}
		return sprintf( '%s-%s-%s %s:%s:00', $m[1], $m[2], $m[3], $m[4] ?? '00', $m[5] ?? '00' );
	}

	/**
	 * Setting value.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public function get( string $key ): mixed {
		return $this->settings[ $key ] ?? null;
	}

	/**
	 * Status after applying the start and end dates.
	 *
	 * @param int $now Unix time.
	 */
	public function effective_status( int $now ): string {
		$status = (string) $this->settings['status'];
		if ( 'active' !== $status ) {
			return $status;
		}
		$end = (string) $this->settings['end_at'];
		if ( '' !== $end && strtotime( $end . ' UTC' ) < $now ) {
			return 'completed';
		}
		$start = (string) $this->settings['start_at'];
		if ( '' !== $start && strtotime( $start . ' UTC' ) > $now ) {
			return 'scheduled';
		}
		return 'active';
	}

	/**
	 * Whether the campaign accepts donations now.
	 *
	 * @param int $now Unix time.
	 */
	public function accepts_donations( int $now ): bool {
		return $this->published && 'active' === $this->effective_status( $now );
	}

	/**
	 * The donation form: the one built in the editor, else the default form
	 * from the settings.
	 */
	public function form(): FormSchema {
		return $this->form ?? FormDefaults::for_campaign( $this );
	}

	/**
	 * Allowed frequencies.
	 *
	 * @return list<string>
	 */
	public function frequencies(): array {
		return match ( $this->settings['recurring'] ) {
			'none'           => array( 'once' ),
			'forced_monthly' => array( 'monthly' ),
			default          => array( 'once', 'monthly' ),
		};
	}

	/**
	 * Days until the end date (null when there is none).
	 *
	 * @param int $now Unix time.
	 */
	public function days_left( int $now ): ?int {
		$end = (string) $this->settings['end_at'];
		if ( '' === $end ) {
			return null;
		}
		$ts = strtotime( $end . ' UTC' );
		return false === $ts ? null : max( 0, (int) ceil( ( $ts - $now ) / 86400 ) );
	}
}
