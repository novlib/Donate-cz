<?php
/**
 * Database schema of the custom tables.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Core;

defined( 'ABSPATH' ) || exit;

/**
 * CREATE TABLE statements for dbDelta() (spec chapter 3).
 *
 * Conventions: money is BIGINT UNSIGNED in minor units (haléře), currency
 * CHAR(3) defaulting to CZK, all DATETIME columns are UTC. Indexed VARCHAR
 * columns stay at most 191 characters for utf8mb4 on older MySQL.
 * dbDelta() needs each column on its own line, two spaces after
 * "PRIMARY KEY" and KEY instead of INDEX.
 */
final class Schema {

	/**
	 * Table names without the "{prefix}dcz_" prefix.
	 */
	public const TABLES = array(
		'donors',
		'donations',
		'subscriptions',
		'events',
		'receipts',
		'bank_transactions',
		'notes',
		'log',
		'audit_log',
		'rate_limits',
		'tokens',
		'order_numbers',
	);

	/**
	 * Full table name for a whitelisted short name.
	 *
	 * @param string $wp_prefix $wpdb->prefix.
	 * @param string $table     Short name, e.g. "donations".
	 * @throws \InvalidArgumentException For unknown tables (never builds SQL from input).
	 */
	public static function table( string $wp_prefix, string $table ): string {
		if ( ! in_array( $table, self::TABLES, true ) ) {
			throw new \InvalidArgumentException( 'Unknown table.' );
		}
		return $wp_prefix . 'dcz_' . $table;
	}

	/**
	 * All CREATE TABLE statements, keyed by short table name.
	 *
	 * @param string $wp_prefix       $wpdb->prefix.
	 * @param string $charset_collate $wpdb->get_charset_collate().
	 * @return array<string, string>
	 */
	public static function create_statements( string $wp_prefix, string $charset_collate ): array {
		$t = static fn( string $name ): string => self::table( $wp_prefix, $name );
		$c = $charset_collate;

		return array(
			'donors'            => "CREATE TABLE {$t('donors')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  public_id char(36) NOT NULL,
  email varchar(191) NOT NULL DEFAULT '',
  first_name varchar(100) NOT NULL DEFAULT '',
  last_name varchar(100) NOT NULL DEFAULT '',
  company varchar(200) NOT NULL DEFAULT '',
  ico varchar(8) NOT NULL DEFAULT '',
  dic varchar(14) NOT NULL DEFAULT '',
  phone varchar(30) NOT NULL DEFAULT '',
  street varchar(200) NOT NULL DEFAULT '',
  city varchar(100) NOT NULL DEFAULT '',
  zip varchar(10) NOT NULL DEFAULT '',
  country char(2) NOT NULL DEFAULT 'CZ',
  birth_date date DEFAULT NULL,
  annual_receipt tinyint(1) NOT NULL DEFAULT 0,
  wp_user_id bigint(20) unsigned DEFAULT NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  tags text DEFAULT NULL,
  marketing_consent tinyint(1) NOT NULL DEFAULT 0,
  consent_at datetime DEFAULT NULL,
  consent_text_version varchar(20) NOT NULL DEFAULT '',
  total_donated bigint(20) unsigned NOT NULL DEFAULT 0,
  donations_count int(10) unsigned NOT NULL DEFAULT 0,
  first_donation_at datetime DEFAULT NULL,
  last_donation_at datetime DEFAULT NULL,
  anonymize_after datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY public_id (public_id),
  KEY email (email),
  KEY last_name (last_name),
  KEY wp_user_id (wp_user_id),
  KEY status (status),
  KEY anonymize_after (anonymize_after),
  KEY total_donated (total_donated),
  KEY last_donation_at (last_donation_at)
) {$c};",

			'donations'         => "CREATE TABLE {$t('donations')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  public_id char(36) NOT NULL,
  campaign_id bigint(20) unsigned NOT NULL DEFAULT 0,
  donor_id bigint(20) unsigned DEFAULT NULL,
  subscription_id bigint(20) unsigned DEFAULT NULL,
  amount bigint(20) unsigned NOT NULL,
  fee_covered_amount bigint(20) unsigned NOT NULL DEFAULT 0,
  currency char(3) NOT NULL DEFAULT 'CZK',
  status varchar(20) NOT NULL DEFAULT 'pending',
  type varchar(20) NOT NULL DEFAULT 'one_time',
  gateway varchar(32) NOT NULL DEFAULT '',
  gateway_method varchar(32) NOT NULL DEFAULT '',
  gateway_payment_id varchar(191) DEFAULT NULL,
  gateway_extra longtext DEFAULT NULL,
  variable_symbol varchar(10) DEFAULT NULL,
  is_anonymous tinyint(1) NOT NULL DEFAULT 0,
  message text DEFAULT NULL,
  dedication_type varchar(20) NOT NULL DEFAULT '',
  dedication_name varchar(191) NOT NULL DEFAULT '',
  form_fields text DEFAULT NULL,
  tax_receipt_requested tinyint(1) NOT NULL DEFAULT 0,
  receipt_id bigint(20) unsigned DEFAULT NULL,
  mode varchar(4) NOT NULL DEFAULT 'test',
  ip_hash char(64) NOT NULL DEFAULT '',
  utm text DEFAULT NULL,
  source_page_id bigint(20) unsigned DEFAULT NULL,
  locale varchar(20) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime DEFAULT NULL,
  paid_at datetime DEFAULT NULL,
  refunded_at datetime DEFAULT NULL,
  refunded_amount bigint(20) unsigned NOT NULL DEFAULT 0,
  failure_code varchar(64) NOT NULL DEFAULT '',
  failure_message varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY public_id (public_id),
  UNIQUE KEY variable_symbol (variable_symbol),
  KEY gateway_payment (gateway,gateway_payment_id),
  KEY campaign_status (campaign_id,status),
  KEY status_created (status,created_at),
  KEY donor_id (donor_id),
  KEY subscription_id (subscription_id),
  KEY created_at (created_at),
  KEY mode_paid (mode,paid_at)
) {$c};",

			'subscriptions'     => "CREATE TABLE {$t('subscriptions')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  public_id char(36) NOT NULL,
  donor_id bigint(20) unsigned NOT NULL,
  campaign_id bigint(20) unsigned NOT NULL DEFAULT 0,
  amount bigint(20) unsigned NOT NULL,
  currency char(3) NOT NULL DEFAULT 'CZK',
  billing_interval varchar(10) NOT NULL DEFAULT 'month',
  day_of_month tinyint(3) unsigned NOT NULL DEFAULT 1,
  status varchar(20) NOT NULL DEFAULT 'pending',
  gateway varchar(32) NOT NULL DEFAULT '',
  gateway_method varchar(32) NOT NULL DEFAULT '',
  gateway_subscription_id varchar(191) DEFAULT NULL,
  gateway_initial_payment_id varchar(191) DEFAULT NULL,
  mode_of_renewal varchar(32) NOT NULL DEFAULT 'reminder',
  variable_symbol varchar(10) DEFAULT NULL,
  installments_total int(10) unsigned DEFAULT NULL,
  installments_paid int(10) unsigned NOT NULL DEFAULT 0,
  end_at datetime DEFAULT NULL,
  next_payment_at datetime DEFAULT NULL,
  failed_attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
  mode varchar(4) NOT NULL DEFAULT 'test',
  manage_token_hash char(64) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  updated_at datetime DEFAULT NULL,
  cancelled_at datetime DEFAULT NULL,
  cancel_reason varchar(191) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY public_id (public_id),
  UNIQUE KEY variable_symbol (variable_symbol),
  KEY gateway_subscription (gateway,gateway_subscription_id),
  KEY donor_id (donor_id),
  KEY status_next (status,next_payment_at),
  KEY campaign_id (campaign_id)
) {$c};",

			'events'            => "CREATE TABLE {$t('events')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  gateway varchar(32) NOT NULL,
  event_id varchar(191) NOT NULL,
  event_type varchar(64) NOT NULL DEFAULT '',
  payload_hash char(64) NOT NULL DEFAULT '',
  status varchar(10) NOT NULL DEFAULT 'processed',
  error text DEFAULT NULL,
  received_at datetime NOT NULL,
  processed_at datetime DEFAULT NULL,
  donation_id bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY gateway_event (gateway,event_id),
  KEY received_at (received_at),
  KEY donation_id (donation_id)
) {$c};",

			'receipts'          => "CREATE TABLE {$t('receipts')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  public_id char(36) NOT NULL,
  number varchar(64) NOT NULL,
  type varchar(10) NOT NULL DEFAULT 'single',
  year smallint(5) unsigned NOT NULL,
  series_year smallint(5) unsigned NOT NULL DEFAULT 0,
  sequence int(10) unsigned NOT NULL DEFAULT 0,
  mode varchar(4) NOT NULL DEFAULT 'live',
  donor_id bigint(20) unsigned NOT NULL,
  donation_ids text NOT NULL,
  total_amount bigint(20) unsigned NOT NULL,
  currency char(3) NOT NULL DEFAULT 'CZK',
  purpose text DEFAULT NULL,
  pdf_path varchar(255) NOT NULL DEFAULT '',
  token_hash char(64) NOT NULL DEFAULT '',
  replaces_id bigint(20) unsigned DEFAULT NULL,
  data longtext DEFAULT NULL,
  issued_at datetime NOT NULL,
  sent_at datetime DEFAULT NULL,
  voided_at datetime DEFAULT NULL,
  void_reason varchar(191) NOT NULL DEFAULT '',
  PRIMARY KEY  (id),
  UNIQUE KEY number (number),
  UNIQUE KEY public_id (public_id),
  UNIQUE KEY series (mode,series_year,sequence),
  KEY donor_year (donor_id,year)
) {$c};",

			'bank_transactions' => "CREATE TABLE {$t('bank_transactions')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  provider varchar(20) NOT NULL,
  account varchar(64) NOT NULL DEFAULT '',
  external_id varchar(100) NOT NULL,
  booked_at datetime NOT NULL,
  amount bigint(20) unsigned NOT NULL,
  currency char(3) NOT NULL DEFAULT 'CZK',
  variable_symbol varchar(10) NOT NULL DEFAULT '',
  constant_symbol varchar(10) NOT NULL DEFAULT '',
  specific_symbol varchar(10) NOT NULL DEFAULT '',
  message varchar(255) NOT NULL DEFAULT '',
  counterparty_name varchar(191) NOT NULL DEFAULT '',
  counterparty_account varchar(64) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'unmatched',
  donation_id bigint(20) unsigned DEFAULT NULL,
  raw longtext DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY provider_account_external (provider,account,external_id),
  KEY variable_symbol (variable_symbol),
  KEY status (status),
  KEY donation_id (donation_id)
) {$c};",

			'notes'             => "CREATE TABLE {$t('notes')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  entity_type varchar(20) NOT NULL,
  entity_id bigint(20) unsigned NOT NULL,
  user_id bigint(20) unsigned DEFAULT NULL,
  text text NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY entity (entity_type,entity_id)
) {$c};",

			'log'               => "CREATE TABLE {$t('log')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  level varchar(10) NOT NULL,
  source varchar(64) NOT NULL DEFAULT '',
  message text NOT NULL,
  context longtext DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY level_created (level,created_at),
  KEY created_at (created_at)
) {$c};",

			'audit_log'         => "CREATE TABLE {$t('audit_log')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  user_id bigint(20) unsigned DEFAULT NULL,
  actor_type varchar(10) NOT NULL DEFAULT 'system',
  action varchar(64) NOT NULL,
  entity_type varchar(20) NOT NULL DEFAULT '',
  entity_id varchar(64) NOT NULL DEFAULT '',
  ip_hash char(64) NOT NULL DEFAULT '',
  context longtext DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY action_created (action,created_at),
  KEY entity (entity_type,entity_id),
  KEY created_at (created_at)
) {$c};",
			// Fixed-window counters for rate limits (spec 6.2, 23.2); bucket_key is a SHA-256 hash.
			'rate_limits'       => "CREATE TABLE {$t('rate_limits')} (
  bucket_key char(64) NOT NULL,
  hits int(10) unsigned NOT NULL DEFAULT 0,
  expires_at int(10) unsigned NOT NULL,
  PRIMARY KEY  (bucket_key),
  KEY expires_at (expires_at)
) {$c};",

			// Donor portal links and sessions: only SHA-256 hashes are stored (spec 9).
			'tokens'            => "CREATE TABLE {$t('tokens')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  purpose varchar(20) NOT NULL,
  token_hash char(64) NOT NULL,
  donor_id bigint(20) unsigned NOT NULL,
  expires_at datetime NOT NULL,
  used_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token_hash (token_hash),
  KEY donor_id (donor_id),
  KEY expires_at (expires_at)
) {$c};",
			// Numeric order numbers for gateways that need them (GP webpay ORDERNUMBER, ČSOB orderNo).
			'order_numbers'     => "CREATE TABLE {$t('order_numbers')} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  donation_id bigint(20) unsigned NOT NULL,
  gateway varchar(32) NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY donation_id (donation_id)
) {$c};",
		);
	}
}
