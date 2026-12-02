<?php
/**
 * Admin actions require a nonce and a capability.
 *
 * Threats 23.1 "CSRF in the administration" and "Privilege escalation".
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Admin;

use DonateCZ\Admin\Admin;
use DonateCZ\Admin\SettingsPage;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Core\Container;
use DonateCZ\Core\Migrator;
use DonateCZ\Core\SafeMode;
use DonateCZ\Tests\Support\ArrayOptionStore;
use DonateCZ\Tests\Support\FakeLock;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;

final class AdminSecurityTest extends WpTestCase {

	private int $migrations_run = 0;
	private MemoryTableWriter $writer;

	private function admin(): Admin {
		$options      = new ArrayOptionStore();
		$this->writer = new MemoryTableWriter();
		$c            = new Container();
		$c->set(
			Migrator::class,
			fn(): Migrator => new Migrator(
				$options,
				new FakeLock(),
				new SafeMode( $options ),
				array(
					1 => function () {
						++$this->migrations_run;
					},
				)
			)
		);
		$c->set( AuditLog::class, fn(): AuditLog => new AuditLog( $this->writer, static fn(): int => \DczWpState::$user_id, static fn(): string => '' ) );
		return new Admin( $c );
	}

	public function test_retry_without_nonce_is_refused(): void {
		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		try {
			$this->admin()->handle_retry_migrations();
			$this->fail( 'Expected wp_die().' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
		$this->assertSame( 0, $this->migrations_run );
	}

	public function test_retry_with_nonce_but_without_capability_is_refused(): void {
		$_REQUEST['_wpnonce']   = 'valid-nonce:' . Admin::RETRY_ACTION;
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		try {
			$this->admin()->handle_retry_migrations();
			$this->fail( 'Expected wp_die().' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
		$this->assertSame( 0, $this->migrations_run );
	}

	public function test_retry_with_nonce_for_another_action_is_refused(): void {
		$_REQUEST['_wpnonce']   = 'valid-nonce:some_other_action';
		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		$this->expectException( \DczWpDieException::class );
		$this->admin()->handle_retry_migrations();
	}

	public function test_retry_with_nonce_and_capability_runs_and_is_audited(): void {
		$_REQUEST['_wpnonce']   = 'valid-nonce:' . Admin::RETRY_ACTION;
		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		\DczWpState::$user_id   = 3;
		$admin                  = $this->admin();
		try {
			$admin->handle_retry_migrations();
			$this->fail( 'Expected a redirect.' );
		} catch ( \DczRedirectException $e ) {
			$this->assertStringContainsString( 'page=' . Admin::TOOLS_SLUG, $e->getMessage() );
		}
		$this->assertSame( 1, $this->migrations_run );
		$this->assertSame( 'migrations.retried', $this->writer->rows['audit_log'][0]['action'] );
		$this->assertSame( 3, $this->writer->rows['audit_log'][0]['user_id'] );
	}

	public function test_settings_require_plugin_capability_not_manage_options(): void {
		$this->assertSame( Capabilities::MANAGE_SETTINGS, SettingsPage::capability() );
	}

	public function test_settings_audit_lists_changed_keys_without_values(): void {
		$changed = Admin::changed_keys(
			array(
				'mode'              => 'test',
				'organization_name' => 'A',
			),
			array(
				'mode'              => 'live',
				'organization_name' => 'A',
				'debug'             => true,
			)
		);
		$this->assertSame( array( 'debug', 'mode' ), $changed );
	}
}
