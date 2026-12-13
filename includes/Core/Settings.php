<?php
/**
 * Plugin settings and secret store.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

use DonateCZ\Banking\TransferInstructions;
use DonateCZ\Domain\Mode;
use DonateCZ\Receipts\Numbering;
use DonateCZ\I18n\Multilingual;

defined( 'ABSPATH' ) || exit;

/**
 * Typed settings in the "dcz_settings" option and encrypted secrets in
 * "dcz_secrets" (not autoloaded).
 *
 * Secrets: a wp-config.php constant DCZ_<NAME> wins over the database; saving
 * an empty value never overwrites a stored secret; the administration only
 * ever sees a masked value (spec 2.5, 14.2, 23.4, 23.6).
 */
final class Settings {

	/**
	 * Texts translated with Polylang or WPML (key => multi-line).
	 */
	public const TRANSLATABLE = array(
		'consent_text'      => false,
		'marketing_text'    => false,
		'receipt_form_info' => true,
	);

	public const OPTION         = 'dcz_settings';
	public const SECRETS_OPTION = 'dcz_secrets';
	public const VERSION_OPTION = 'dcz_settings_version';

	/**
	 * Structure version of the settings (spec 22.1, dcz_settings_version).
	 */
	public const VERSION = 1;

	private const MASK = '••••••••';

	/**
	 * Settings loaded for this request.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $cache = null;

	/**
	 * Resolves wp-config constants by name.
	 *
	 * @var \Closure(string): ?string
	 */
	private \Closure $constant_lookup;

	/**
	 * Constructor.
	 *
	 * @param OptionStore                      $options         Storage.
	 * @param Crypto                           $crypto          Encryption for secrets.
	 * @param (\Closure(string): ?string)|null $constant_lookup Constant resolver (tests inject one).
	 * @param Multilingual|null                $ml              Translations of texts and pages (Polylang, WPML).
	 */
	public function __construct(
		private OptionStore $options,
		private Crypto $crypto,
		?\Closure $constant_lookup = null,
		private ?Multilingual $ml = null
	) {
		$this->constant_lookup = $constant_lookup ?? static function ( string $name ): ?string {
			if ( ! defined( $name ) ) {
				return null;
			}
			$value = constant( $name );
			return is_scalar( $value ) ? (string) $value : null;
		};
	}

	/**
	 * Field definitions: type, default and constraints.
	 *
	 * Types: bool, int, string, text (multi-line), email, enum, page, ico,
	 * bank_account (Czech account or Czech IBAN), date (Y-m-d),
	 * receipt_number (Numbering pattern).
	 *
	 * @return array<string, array{type: string, default: mixed, choices?: list<string>, min?: int, max?: int, max_length?: int}>
	 */
	public static function schema(): array {
		return array(
			// General.
			'mode'                     => array(
				'type'    => 'enum',
				'default' => Mode::Test->value,
				'choices' => array( Mode::Test->value, Mode::Live->value ),
			),
			'organization_name'        => array(
				'type'       => 'string',
				'default'    => '',
				'max_length' => 200,
			),
			'organization_ico'         => array(
				'type'    => 'ico',
				'default' => '',
			),
			'organization_address'     => array(
				'type'       => 'text',
				'default'    => '',
				'max_length' => 500,
			),
			'contact_email'            => array(
				'type'    => 'email',
				'default' => '',
			),
			'default_campaign'         => array(
				'type'    => 'page',
				'default' => 0,
			),
			'thank_you_page'           => array(
				'type'    => 'page',
				'default' => 0,
			),
			'terms_page'               => array(
				'type'    => 'page',
				'default' => 0,
			),
			'portal_page'              => array(
				'type'    => 'page',
				'default' => 0,
			),
			'privacy_page'             => array(
				'type'    => 'page',
				'default' => 0,
			),
			// Form.
			'form_layout'              => array(
				'type'    => 'enum',
				'default' => 'stepper',
				'choices' => array( 'stepper', 'single' ),
			),
			'consent_text'             => array(
				'type'       => 'string',
				'default'    => '',
				'max_length' => 300,
			),
			'consent_version'          => array(
				'type'       => 'string',
				'default'    => '1',
				'max_length' => 20,
			),
			'marketing_consent'        => array(
				'type'    => 'bool',
				'default' => false,
			),
			'marketing_text'           => array(
				'type'       => 'string',
				'default'    => '',
				'max_length' => 300,
			),
			// Monthly donations (spec 8.4): retries of payments the plugin collects itself.
			'renewal_max_attempts'     => array(
				'type'    => 'int',
				'default' => 3,
				'min'     => 1,
				'max'     => 10,
			),
			'renewal_retry_days'       => array(
				'type'    => 'int',
				'default' => 3,
				'min'     => 1,
				'max'     => 14,
			),
			// PayPal plan price override: off until verified in the sandbox (OPEN-QUESTIONS 73).
			'paypal_price_override'    => array(
				'type'    => 'bool',
				'default' => false,
			),
			// Monthly donations paid by hand from a reminder e-mail (spec 8.3).
			'reminder_days_before'     => array(
				'type'    => 'int',
				'default' => 3,
				'min'     => 1,
				'max'     => 14,
			),
			'reminder_missed_limit'    => array(
				'type'    => 'int',
				'default' => 2,
				'min'     => 1,
				'max'     => 6,
			),
			// ČSOB OneClick monthly donations: off until oneclick/init is verified in the sandbox (OPEN-QUESTIONS).
			'csob_recurring'           => array(
				'type'    => 'bool',
				'default' => false,
			),
			// Pending payments check (spec 7.9).
			'pending_check_minutes'    => array(
				'type'    => 'int',
				'default' => 10,
				'min'     => 5,
				'max'     => 15,
			),
			'abandon_after_hours'      => array(
				'type'    => 'int',
				'default' => 24,
				'min'     => 1,
				'max'     => 168,
			),
			// Bank transfer and matching (spec 7.10).
			'bank_account'             => array(
				'type'    => 'bank_account',
				'default' => '',
			),
			'bank_name'                => array(
				'type'       => 'string',
				'default'    => '',
				'max_length' => 100,
			),
			'transfer_message'         => array(
				'type'       => 'string',
				'default'    => '',
				'max_length' => 60,
			),
			'variable_symbol_length'   => array(
				'type'    => 'int',
				'default' => 10,
				'min'     => 6,
				'max'     => 10,
			),
			'transfer_reminder_days'   => array(
				'type'    => 'int',
				'default' => 7,
				'min'     => 0,
				'max'     => 60,
			),
			'bank_fetch_interval'      => array(
				'type'    => 'int',
				'default' => 15,
				'min'     => 15,
				'max'     => 1440,
			),
			'fio_token_expires'        => array(
				'type'    => 'date',
				'default' => '',
			),
			'transfer_abandon_days'    => array(
				'type'    => 'int',
				'default' => 14,
				'min'     => 1,
				'max'     => 365,
			),
			// Anti-abuse (spec 6.2 and 23.2).
			'honeypot_min_seconds'     => array(
				'type'    => 'int',
				'default' => 3,
				'min'     => 0,
				'max'     => 60,
			),
			'rate_limit_ip'            => array(
				'type'    => 'int',
				'default' => 10,
				'min'     => 1,
				'max'     => 1000,
			),
			'rate_limit_email'         => array(
				'type'    => 'int',
				'default' => 3,
				'min'     => 1,
				'max'     => 100,
			),
			'rate_limit_global'        => array(
				'type'    => 'int',
				'default' => 60,
				'min'     => 1,
				'max'     => 100000,
			),
			'card_min_amount'          => array(
				'type'    => 'int',
				'default' => 100,
				'min'     => 1,
				'max'     => 100000,
			),
			// Card testing (spec 23.2, OPEN-QUESTIONS 140): hourly thresholds of suspicious activity.
			'card_ip_failures'         => array(
				'type'    => 'int',
				'default' => 3,
				'min'     => 1,
				'max'     => 1000,
			),
			'card_site_failures'       => array(
				'type'    => 'int',
				'default' => 10,
				'min'     => 1,
				'max'     => 100000,
			),
			'card_ip_emails'           => array(
				'type'    => 'int',
				'default' => 5,
				'min'     => 1,
				'max'     => 1000,
			),
			// Card testing (spec 23.2): failed card payments per hour that pause card payments (0 = never).
			'card_auto_pause'          => array(
				'type'    => 'int',
				'default' => 20,
				'min'     => 0,
				'max'     => 10000,
			),
			'blocked_email_domains'    => array(
				'type'       => 'text',
				'default'    => '',
				'max_length' => 5000,
			),
			'turnstile_site_key'       => array(
				'type'       => 'string',
				'default'    => '',
				'max_length' => 100,
			),
			'trusted_ip_header'        => array(
				'type'    => 'enum',
				'default' => 'off',
				'choices' => array( 'off', 'cf', 'xff' ),
			),
			// Receipts (spec 10). Empty texts fall back to translated defaults.
			'receipts_eligible'        => array(
				'type'    => 'bool',
				'default' => false,
			),
			'receipts_auto_send'       => array(
				'type'    => 'bool',
				'default' => true,
			),
			'receipt_number_format'    => array(
				'type'    => 'receipt_number',
				'default' => Numbering::DEFAULT_PATTERN,
			),
			'receipt_title'            => array(
				'type'       => 'string',
				'default'    => '',
				'max_length' => 120,
			),
			'receipt_purpose'          => array(
				'type'       => 'text',
				'default'    => '',
				'max_length' => 500,
			),
			'receipt_intro'            => array(
				'type'       => 'text',
				'default'    => '',
				'max_length' => 1500,
			),
			'receipt_footer'           => array(
				'type'       => 'text',
				'default'    => '',
				'max_length' => 1500,
			),
			'receipt_place'            => array(
				'type'       => 'string',
				'default'    => '',
				'max_length' => 100,
			),
			'receipt_signatory'        => array(
				'type'       => 'text',
				'default'    => '',
				'max_length' => 300,
			),
			'receipt_signature_image'  => array(
				'type'    => 'int',
				'default' => 0,
				'min'     => 0,
			),
			'receipt_logo_image'       => array(
				'type'    => 'int',
				'default' => 0,
				'min'     => 0,
			),
			'receipt_page_footer'      => array(
				'type'       => 'text',
				'default'    => '',
				'max_length' => 500,
			),
			'receipt_birth_date'       => array(
				'type'    => 'bool',
				'default' => false,
			),
			'ares_lookup'              => array(
				'type'    => 'bool',
				'default' => false,
			),
			'dashboard_widget'         => array(
				'type'    => 'bool',
				'default' => true,
			),
			'receipt_annual_day'       => array(
				'type'    => 'int',
				'default' => 10,
				'min'     => 1,
				'max'     => 31,
			),
			'receipt_form_info'        => array(
				'type'       => 'text',
				'default'    => '',
				'max_length' => 1500,
			),
			// Privacy and data.
			'log_retention_days'       => array(
				'type'    => 'int',
				'default' => 30,
				'min'     => 1,
				'max'     => 365,
			),
			'receipt_retention_years'  => array(
				'type'    => 'int',
				'default' => 10,
				'min'     => 1,
				'max'     => 50,
			),
			'donor_retention_enabled'  => array(
				'type'    => 'bool',
				'default' => false,
			),
			'donor_retention_years'    => array(
				'type'    => 'int',
				'default' => 10,
				'min'     => 1,
				'max'     => 50,
			),
			'bank_retention_days'      => array(
				'type'    => 'int',
				'default' => 365,
				'min'     => 30,
				'max'     => 3650,
			),
			'audit_retention_days'     => array(
				'type'    => 'int',
				'default' => 365,
				'min'     => 30,
				'max'     => 3650,
			),
			'delete_data_on_uninstall' => array(
				'type'    => 'bool',
				'default' => false,
			),
			// Advanced.
			// Updates from GitHub Releases (spec 22.3); DCZ_DISABLE_UPDATER also switches them off.
			'updater_enabled'          => array(
				'type'    => 'bool',
				'default' => true,
			),
			'updater_beta'             => array(
				'type'    => 'bool',
				'default' => false,
			),
			'debug'                    => array(
				'type'    => 'bool',
				'default' => false,
			),
			'load_assets_everywhere'   => array(
				'type'    => 'bool',
				'default' => false,
			),
		);
	}

	/**
	 * Default values.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array_map( static fn( array $field ): mixed => $field['default'], self::schema() );
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		if ( null === $this->cache ) {
			$stored      = $this->options->get( self::OPTION, array() );
			$this->cache = array_merge( self::defaults(), is_array( $stored ) ? array_intersect_key( $stored, self::schema() ) : array() );
		}
		return $this->cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting key.
	 * @return mixed
	 */
	public function get( string $key ): mixed {
		return $this->all()[ $key ] ?? null;
	}

	/**
	 * A text entered by the administrator, in the current language
	 * (Polylang or WPML translation, spec 16).
	 *
	 * @param string $key One of TRANSLATABLE.
	 */
	public function text( string $key ): string {
		$value = (string) $this->get( $key );
		return null === $this->ml || ! isset( self::TRANSLATABLE[ $key ] ) ? $value : $this->ml->text( $key, $value );
	}

	/**
	 * A page chosen in the settings, in the current language (0 = none).
	 *
	 * @param string $key Page setting (thank_you_page, portal_page, terms_page, privacy_page).
	 */
	public function page( string $key ): int {
		return $this->translated_page( (int) $this->get( $key ) );
	}

	/**
	 * Translation of a page in the current language.
	 *
	 * @param int $id Page ID.
	 */
	public function translated_page( int $id ): int {
		return null === $this->ml || $id <= 0 ? max( 0, $id ) : $this->ml->post( $id );
	}

	/**
	 * Texts to register with Polylang or WPML (name => [text, multiline]).
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function translatable_strings(): array {
		$out = array();
		foreach ( self::TRANSLATABLE as $key => $multiline ) {
			$out[ $key ] = array( (string) $this->get( $key ), $multiline );
		}
		return $out;
	}

	/**
	 * Current payment mode.
	 */
	public function mode(): Mode {
		return Mode::tryFrom( (string) $this->get( 'mode' ) ) ?? Mode::Test;
	}

	/**
	 * Updates settings (sanitized and merged with the current values).
	 *
	 * @param array<string, mixed> $values New values.
	 */
	public function update( array $values ): void {
		$this->options->set( self::OPTION, $this->sanitize( $values ) );
		$this->cache = null;
	}

	/**
	 * Drops the per-request cache (after an external update_option()).
	 */
	public function flush(): void {
		$this->cache = null;
	}

	/**
	 * Sanitizes submitted values and merges them with the stored ones.
	 *
	 * Unknown keys are dropped. Keys that were not submitted keep their
	 * current value, so a settings tab never wipes another tab. Booleans
	 * must be listed in $present_bools to be switched off (an unchecked
	 * checkbox is not submitted at all).
	 *
	 * @param mixed        $input         Submitted values.
	 * @param list<string> $present_bools Checkbox keys rendered in the submitted form.
	 * @return array<string, mixed>
	 */
	public function sanitize( mixed $input, array $present_bools = array() ): array {
		$input   = is_array( $input ) ? $input : array();
		$current = $this->all();
		$schema  = self::schema();
		$clean   = $current;

		foreach ( $schema as $key => $field ) {
			if ( 'bool' === $field['type'] ) {
				if ( array_key_exists( $key, $input ) ) {
					$clean[ $key ] = self::to_bool( $input[ $key ] );
				} elseif ( in_array( $key, $present_bools, true ) ) {
					$clean[ $key ] = false;
				}
				continue;
			}
			if ( array_key_exists( $key, $input ) ) {
				$clean[ $key ] = self::sanitize_field( $field, $input[ $key ], $current[ $key ] );
			}
		}

		return $clean;
	}

	/**
	 * Sanitizes one value according to its field definition.
	 *
	 * @param array{type: string, default: mixed, choices?: list<string>, min?: int, max?: int, max_length?: int} $field   Field definition.
	 * @param mixed                                                                                               $value   Submitted value.
	 * @param mixed                                                                                               $current Current value (kept when the input is invalid).
	 * @return mixed
	 */
	private static function sanitize_field( array $field, mixed $value, mixed $current ): mixed {
		if ( ! is_scalar( $value ) ) {
			return $current;
		}
		$value = (string) $value;

		switch ( $field['type'] ) {
			case 'int':
				if ( ! is_numeric( trim( $value ) ) ) {
					return $current;
				}
				return max( $field['min'] ?? PHP_INT_MIN, min( $field['max'] ?? PHP_INT_MAX, (int) $value ) );

			case 'enum':
				return in_array( $value, $field['choices'] ?? array(), true ) ? $value : $current;

			case 'email':
				$email = sanitize_email( $value );
				return '' === $email || is_email( $email ) ? $email : $current;

			case 'ico':
				$ico = preg_replace( '/\s+/', '', $value ) ?? '';
				return '' === $ico || self::is_valid_ico( $ico ) ? $ico : $current;

			case 'page':
				return absint( $value );

			case 'date':
				return '' === trim( $value ) || ( 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', trim( $value ), $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) ? trim( $value ) : $current;

			case 'bank_account':
				if ( '' === trim( $value ) ) {
					return '';
				}
				$parsed = TransferInstructions::account_of( sanitize_text_field( $value ) );
				return null === $parsed ? $current : $parsed->local();

			case 'text':
				return mb_substr( sanitize_textarea_field( $value ), 0, $field['max_length'] ?? 2000 );

			case 'receipt_number':
				$pattern = trim( sanitize_text_field( $value ) );
				return Numbering::valid( $pattern ) ? $pattern : $current;

			default:
				return mb_substr( sanitize_text_field( $value ), 0, $field['max_length'] ?? 500 );
		}
	}

	/**
	 * Validates a Czech company ID (IČO, 8 digits, modulo 11 check digit).
	 *
	 * @param string $ico Company ID.
	 */
	public static function is_valid_ico( string $ico ): bool {
		if ( 1 !== preg_match( '/^\d{8}$/', $ico ) ) {
			return false;
		}
		$sum = 0;
		for ( $i = 0; $i < 7; $i++ ) {
			$sum += (int) $ico[ $i ] * ( 8 - $i );
		}
		$check = ( 11 - ( $sum % 11 ) ) % 10;
		return (int) $ico[7] === $check;
	}

	/**
	 * Interprets checkbox-like values.
	 *
	 * @param mixed $value Value.
	 */
	private static function to_bool( mixed $value ): bool {
		return in_array( $value, array( true, 1, '1', 'on', 'yes', 'true' ), true );
	}

	/*
	 * ------------------------------------------------------------------
	 * Secrets
	 * ------------------------------------------------------------------
	 */

	/**
	 * Reads a secret: constant DCZ_<NAME> first, then the encrypted store.
	 *
	 * @param string $name Secret name, e.g. "stripe_test_secret_key".
	 */
	public function get_secret( string $name ): string {
		self::assert_secret_name( $name );
		$constant = ( $this->constant_lookup )( self::constant_name( $name ) );
		if ( null !== $constant && '' !== $constant ) {
			return $constant;
		}
		$stored = $this->stored_secrets();
		if ( ! isset( $stored[ $name ] ) ) {
			return '';
		}
		return $this->crypto->decrypt( $stored[ $name ] ) ?? '';
	}

	/**
	 * Stores a secret encrypted. An empty value changes nothing.
	 *
	 * @param string $name  Secret name.
	 * @param string $value Plain value.
	 * @return bool Whether the stored value changed.
	 */
	public function set_secret( string $name, string $value ): bool {
		self::assert_secret_name( $name );
		$value = trim( $value );
		if ( '' === $value || self::is_masked( $value ) ) {
			return false;
		}
		$stored          = $this->stored_secrets();
		$stored[ $name ] = $this->crypto->encrypt( $value );
		$this->options->set( self::SECRETS_OPTION, $stored, false );
		return true;
	}

	/**
	 * Deletes a stored secret (explicit action, never via an empty field).
	 *
	 * @param string $name Secret name.
	 */
	public function delete_secret( string $name ): void {
		self::assert_secret_name( $name );
		$stored = $this->stored_secrets();
		unset( $stored[ $name ] );
		$this->options->set( self::SECRETS_OPTION, $stored, false );
	}

	/**
	 * Where a secret comes from: "constant", "database" or "none".
	 *
	 * @param string $name Secret name.
	 */
	public function secret_source( string $name ): string {
		self::assert_secret_name( $name );
		$constant = ( $this->constant_lookup )( self::constant_name( $name ) );
		if ( null !== $constant && '' !== $constant ) {
			return 'constant';
		}
		return isset( $this->stored_secrets()[ $name ] ) ? 'database' : 'none';
	}

	/**
	 * Masked representation for the administration ("••••••••abcd").
	 *
	 * Only the last four characters of long secrets are revealed.
	 *
	 * @param string $name Secret name.
	 */
	public function masked_secret( string $name ): string {
		return self::mask( $this->get_secret( $name ) );
	}

	/**
	 * Masks a value.
	 *
	 * @param string $value Secret.
	 */
	public static function mask( string $value ): string {
		if ( '' === $value ) {
			return '';
		}
		return mb_strlen( $value ) >= 16 ? self::MASK . mb_substr( $value, -4 ) : self::MASK;
	}

	/**
	 * Whether a submitted value is the mask shown in the form (not a new secret).
	 *
	 * @param string $value Submitted value.
	 */
	public static function is_masked( string $value ): bool {
		return str_starts_with( $value, self::MASK );
	}

	/**
	 * Re-encrypts secrets stored with an older key. Returns the count.
	 */
	public function rotate_secrets(): int {
		$stored  = $this->stored_secrets();
		$rotated = 0;
		foreach ( $stored as $name => $encrypted ) {
			if ( ! $this->crypto->needs_rotation( $encrypted ) ) {
				continue;
			}
			$plain = $this->crypto->decrypt( $encrypted );
			if ( null !== $plain ) {
				$stored[ $name ] = $this->crypto->encrypt( $plain );
				++$rotated;
			}
		}
		if ( $rotated > 0 ) {
			$this->options->set( self::SECRETS_OPTION, $stored, false );
		}
		return $rotated;
	}

	/**
	 * Names of secrets that are stored but cannot be decrypted (key changed).
	 *
	 * @return list<string>
	 */
	public function unreadable_secrets(): array {
		$names = array();
		foreach ( $this->stored_secrets() as $name => $encrypted ) {
			if ( null === $this->crypto->decrypt( $encrypted ) ) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/**
	 * The wp-config constant name for a secret.
	 *
	 * @param string $name Secret name.
	 */
	public static function constant_name( string $name ): string {
		return 'DCZ_' . strtoupper( $name );
	}

	/**
	 * Whether a gateway has stored secrets ("<gateway>_test_…" or
	 * "<gateway>_live_…" names): the site has set it up. Nothing is
	 * decrypted. Other secrets that share the prefix (fio_token of the Fio
	 * bank API) do not count.
	 *
	 * @param string $gateway Gateway ID.
	 */
	public function has_gateway_secrets( string $gateway ): bool {
		foreach ( $this->stored_secrets() as $name => $value ) {
			if ( '' !== $value && ( str_starts_with( $name, $gateway . '_test_' ) || str_starts_with( $name, $gateway . '_live_' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Stored encrypted secrets.
	 *
	 * @return array<string, string>
	 */
	private function stored_secrets(): array {
		$stored = $this->options->get( self::SECRETS_OPTION, array() );
		if ( ! is_array( $stored ) ) {
			return array();
		}
		return array_filter( $stored, static fn( mixed $v, mixed $k ): bool => is_string( $k ) && is_string( $v ), ARRAY_FILTER_USE_BOTH );
	}

	/**
	 * Secret names are identifiers, never user input paths.
	 *
	 * @param string $name Secret name.
	 * @throws \InvalidArgumentException When the name is invalid.
	 */
	private static function assert_secret_name( string $name ): void {
		if ( 1 !== preg_match( '/^[a-z][a-z0-9_]{0,63}$/', $name ) ) {
			throw new \InvalidArgumentException( 'Invalid secret name.' );
		}
	}
}
