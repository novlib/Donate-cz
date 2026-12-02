<?php
/**
 * Database schema.
 *
 * Threats 23.1 "Replay" (unique gateway + event_id), "Duplicate bank
 * transaction" (unique provider + account + external_id), "SQL injection"
 * (table names only from a whitelist) and 23.8 indexes.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Core;

use DonateCZ\Core\Schema;
use PHPUnit\Framework\TestCase;

final class SchemaTest extends TestCase {

	/** @var array<string, string> */
	private array $sql;

	protected function setUp(): void {
		$this->sql = Schema::create_statements( 'wp_', 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci' );
	}

	public function test_all_tables_from_the_specification_exist(): void {
		$this->assertSame( Schema::TABLES, array_keys( $this->sql ) );
		foreach ( array( 'donors', 'donations', 'subscriptions', 'events', 'receipts', 'bank_transactions', 'notes', 'log' ) as $required ) {
			$this->assertArrayHasKey( $required, $this->sql );
		}
	}

	public function test_statements_follow_dbdelta_rules(): void {
		foreach ( $this->sql as $table => $sql ) {
			$this->assertStringStartsWith( 'CREATE TABLE wp_dcz_' . $table . ' (', $sql );
			$this->assertMatchesRegularExpression(
				'/
  PRIMARY KEY  \((id|bucket_key)\),
/',
				$sql,
				$table . ': dbDelta needs two spaces after PRIMARY KEY.'
			);
			$this->assertStringNotContainsString( 'INDEX ', $sql, $table );
			$this->assertStringNotContainsString( '`', $sql, $table );
			$this->assertStringEndsWith( 'utf8mb4_unicode_ci;', $sql );
		}
	}

	public function test_money_columns_are_unsigned_bigint_and_currency_defaults_to_czk(): void {
		$money = array(
			'donations'         => array( 'amount', 'fee_covered_amount', 'refunded_amount' ),
			'subscriptions'     => array( 'amount' ),
			'receipts'          => array( 'total_amount' ),
			'bank_transactions' => array( 'amount' ),
			'donors'            => array( 'total_donated' ),
		);
		foreach ( $money as $table => $columns ) {
			foreach ( $columns as $column ) {
				$this->assertMatchesRegularExpression( '/^  ' . $column . ' bigint\(20\) unsigned NOT NULL/m', $this->sql[ $table ], "$table.$column" );
			}
			if ( 'donors' !== $table ) {
				$this->assertStringContainsString( "currency char(3) NOT NULL DEFAULT 'CZK'", $this->sql[ $table ], $table );
			}
		}
	}

	public function test_uniqueness_constraints_for_idempotency(): void {
		$this->assertStringContainsString( 'UNIQUE KEY gateway_event (gateway,event_id)', $this->sql['events'] );
		$this->assertStringContainsString( 'UNIQUE KEY provider_account_external (provider,account,external_id)', $this->sql['bank_transactions'] );
		$this->assertStringContainsString( 'UNIQUE KEY public_id (public_id)', $this->sql['donations'] );
		$this->assertStringContainsString( 'UNIQUE KEY variable_symbol (variable_symbol)', $this->sql['donations'] );
		$this->assertStringContainsString( 'UNIQUE KEY variable_symbol (variable_symbol)', $this->sql['subscriptions'] );
		$this->assertStringContainsString( 'UNIQUE KEY number (number)', $this->sql['receipts'] );
	}

	public function test_lookup_columns_are_indexed(): void {
		$this->assertStringContainsString( 'KEY gateway_payment (gateway,gateway_payment_id)', $this->sql['donations'] );
		$this->assertStringContainsString( 'KEY status_created (status,created_at)', $this->sql['donations'] );
		$this->assertStringContainsString( 'KEY created_at (created_at)', $this->sql['donations'] );
		$this->assertStringContainsString( 'KEY email (email)', $this->sql['donors'] );
		$this->assertStringContainsString( 'KEY variable_symbol (variable_symbol)', $this->sql['bank_transactions'] );
	}

	public function test_indexed_varchars_fit_utf8mb4_limits(): void {
		foreach ( $this->sql as $table => $sql ) {
			preg_match_all( '/^  (\w+) varchar\((\d+)\)/m', $sql, $m, PREG_SET_ORDER );
			foreach ( $m as $col ) {
				$this->assertLessThanOrEqual( 255, (int) $col[2], "$table.{$col[1]}" );
				if ( preg_match( '/KEY \w+ \([^)]*\b' . $col[1] . '\b/', $sql ) ) {
					$this->assertLessThanOrEqual( 191, (int) $col[2], "Indexed $table.{$col[1]}" );
				}
			}
		}
	}

	public function test_no_sensitive_columns_store_plain_tokens(): void {
		$this->assertStringContainsString( 'manage_token_hash char(64)', $this->sql['subscriptions'] );
		$this->assertStringContainsString( 'token_hash char(64)', $this->sql['receipts'] );
		$this->assertStringContainsString( 'ip_hash char(64)', $this->sql['donations'] );
		foreach ( $this->sql as $table => $sql ) {
			$this->assertDoesNotMatchRegularExpression( '/^  (\w+_)?(token|password|secret|ip|ip_address) /m', $sql, $table );
		}
	}

	public function test_table_name_whitelist(): void {
		$this->assertSame( 'wp_2_dcz_log', Schema::table( 'wp_2_', 'log' ) );
		$this->expectException( \InvalidArgumentException::class );
		Schema::table( 'wp_', 'users; DROP TABLE wp_users' );
	}
}
