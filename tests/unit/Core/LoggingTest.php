<?php
/**
 * Redactor, logger and audit log.
 *
 * Threat 23.1 "Secret leakage" (no secrets in logs) and "Insider abuse"
 * (audit trail of sensitive actions, without secret values).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Core;

use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Logger;
use DonateCZ\Core\Redactor;
use DonateCZ\Tests\Support\MemoryTableWriter;
use PHPUnit\Framework\TestCase;

final class LoggingTest extends TestCase {

	private const NOW = 1_796_000_000;

	public function test_sensitive_keys_are_redacted_recursively(): void {
		$clean = Redactor::context(
			array(
				'secret_key'    => 'sk_test_abc',
				'api_password'  => 'p',
				'Authorization' => 'Bearer x',
				'nested'        => array(
					'token'     => 'abc',
					'signature' => 'sig',
					'amount'    => 500,
				),
				'payload_hash'  => 'deadbeef',
				'iban'          => 'CZ6508000000192000145399',
				'birth_date'    => '1980-01-01',
				'status'        => 'paid',
			)
		);
		$this->assertSame( Redactor::REDACTED, $clean['secret_key'] );
		$this->assertSame( Redactor::REDACTED, $clean['api_password'] );
		$this->assertSame( Redactor::REDACTED, $clean['Authorization'] );
		$this->assertSame( Redactor::REDACTED, $clean['nested']['token'] );
		$this->assertSame( Redactor::REDACTED, $clean['nested']['signature'] );
		$this->assertSame( 500, $clean['nested']['amount'] );
		$this->assertSame( Redactor::REDACTED, $clean['payload_hash'] );
		$this->assertSame( Redactor::REDACTED, $clean['iban'] );
		$this->assertSame( Redactor::REDACTED, $clean['birth_date'] );
		$this->assertSame( 'paid', $clean['status'] );
	}

	public function test_secret_patterns_are_removed_from_free_text(): void {
		$text = Redactor::text(
			'key sk_' . 'live_4eC39HqLyjWDarjtT1zdp7dc whsec_abcdefghijklmnop Bearer abc.def.ghijk card 4242 4242 4242 4242 mail jana.novakova@example.cz'
		);
		foreach ( array( 'sk_live_4eC39', 'whsec_abc', 'abc.def.ghijk', '4242 4242', 'jana.novakova' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $text );
		}
		$this->assertStringContainsString( 'j***@example.cz', $text );
	}

	public function test_private_keys_and_control_characters_are_removed(): void {
		// Built at runtime so that the repository secret scan does not flag the fixture.
		$pem  = '-----BEGIN ' . 'PRIVATE KEY-----' . "\nMIIabc\n" . '-----END ' . 'PRIVATE KEY-----';
		$text = Redactor::text( $pem . " ok\x00\x07" );
		$this->assertStringNotContainsString( 'MIIabc', $text );
		$this->assertStringNotContainsString( "\x00", $text );
		$this->assertStringEndsWith( 'ok', $text );
	}

	public function test_long_strings_deep_nesting_and_objects_are_bounded(): void {
		$this->assertLessThanOrEqual( 1001, mb_strlen( Redactor::text( str_repeat( 'a', 5000 ) ) ) );
		$deep = array( 'a' => array( 'b' => array( 'c' => array( 'd' => array( 'e' => array( 'f' => 1 ) ) ) ) ) );
		$this->assertSame( array( Redactor::REDACTED ), Redactor::context( $deep )['a']['b']['c']['d']['e'] );
		$this->assertSame( 'stdClass', Redactor::context( array( 'o' => new \stdClass() ) )['o'] );
		$this->assertCount( 51, Redactor::context( range( 1, 100 ) ) );
	}

	public function test_logger_stores_redacted_entries_and_respects_level(): void {
		$writer = new MemoryTableWriter();
		$logger = new Logger( $writer, Logger::INFO, static fn(): int => self::NOW );

		$logger->debug( 'stripe', 'ignored' );
		$logger->error( 'Stripe!', 'Request failed for sk_' . 'test_abcdefghijk', array( 'secret' => 'x' ) );

		$this->assertCount( 1, $writer->rows['log'] );
		$row = $writer->rows['log'][0];
		$this->assertSame( 'error', $row['level'] );
		$this->assertSame( 'stripe', $row['source'] );
		$this->assertStringNotContainsString( 'sk_' . 'test_abcdefghijk', (string) $row['message'] );
		$this->assertStringNotContainsString( '"x"', (string) $row['context'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW ), $row['created_at'] );
	}

	public function test_logger_never_throws(): void {
		$writer       = new MemoryTableWriter();
		$writer->fail = true;
		( new Logger( $writer ) )->error( 'x', 'y' );
		$this->assertArrayNotHasKey( 'log', $writer->rows );
	}

	public function test_prune_deletes_old_entries(): void {
		$writer              = new MemoryTableWriter();
		$writer->rows['log'] = array(
			array( 'created_at' => gmdate( 'Y-m-d H:i:s', self::NOW - 40 * 86400 ) ),
			array( 'created_at' => gmdate( 'Y-m-d H:i:s', self::NOW - 10 * 86400 ) ),
		);
		$this->assertSame( 1, ( new Logger( $writer, Logger::INFO, static fn(): int => self::NOW ) )->prune( 30 ) );
		$this->assertCount( 1, $writer->rows['log'] );
	}

	public function test_audit_log_records_actor_ip_hash_and_no_secret_values(): void {
		$writer = new MemoryTableWriter();
		$audit  = new AuditLog( $writer, static fn(): int => 7, static fn(): string => str_repeat( 'a', 64 ), static fn(): int => self::NOW );

		$audit->record(
			'Settings.Updated',
			'settings',
			'',
			array(
				'changed' => array( 'stripe_secret' ),
				'secret'  => 'sk_live_xyz',
			)
		);

		$row = $writer->rows['audit_log'][0];
		$this->assertSame( 7, $row['user_id'] );
		$this->assertSame( AuditLog::ACTOR_USER, $row['actor_type'] );
		$this->assertSame( 'settings.updated', $row['action'] );
		$this->assertSame( str_repeat( 'a', 64 ), $row['ip_hash'] );
		$this->assertStringNotContainsString( 'sk_live_xyz', (string) $row['context'] );
		$this->assertStringContainsString( 'stripe_secret', (string) $row['context'] );
	}

	public function test_audit_log_system_actor_and_retention_minimum(): void {
		$writer = new MemoryTableWriter();
		$audit  = new AuditLog( $writer, static fn(): int => 0, static fn(): string => '', static fn(): int => self::NOW );
		$audit->record( 'cron.ran' );
		$this->assertSame( AuditLog::ACTOR_SYSTEM, $writer->rows['audit_log'][0]['actor_type'] );
		$this->assertNull( $writer->rows['audit_log'][0]['user_id'] );

		$writer->rows['audit_log'][] = array( 'created_at' => gmdate( 'Y-m-d H:i:s', self::NOW - 20 * 86400 ) );
		$this->assertSame( 0, $audit->prune( 1 ), 'Audit entries are kept at least 30 days.' );
	}
}
