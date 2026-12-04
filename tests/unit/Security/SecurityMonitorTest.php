<?php
/**
 * Audit entries and alerts for security events (spec 23.10).
 *
 * Threat model rows (spec 23.1): privilege escalation (new privileged
 * account alert, role changes audited), forged webhook (failures audited
 * and alerted, log not floodable), insider abuse (gateway changes alerted).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Security;

use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Frontend\Templates;
use DonateCZ\Admin\ToolsPage;
use DonateCZ\Security\RateLimiter;
use DonateCZ\Security\SecurityMonitor;
use DonateCZ\Tests\Support\MemoryCounterStore;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;

final class SecurityMonitorTest extends WpTestCase {

	private MemoryTableWriter $audit;
	private SecurityMonitor $monitor;
	private int $now = 1_800_000_000;

	/** @var list<array{0: string, 1: string}> */
	private array $sent = array();

	protected function setUp(): void {
		parent::setUp();
		$this->audit   = new MemoryTableWriter();
		$this->sent    = array();
		$roles         = array(
			'administrator' => array( 'manage_options', 'edit_posts' ),
			'dcz_manager'   => array( Capabilities::MANAGE_DONATIONS, Capabilities::VIEW_DONATIONS ),
			'editor'        => array( 'edit_posts', 'edit_others_posts' ),
			'subscriber'    => array( 'read' ),
		);
		$this->monitor = new SecurityMonitor(
			new AuditLog( $this->audit, static fn(): int => 1, static fn(): string => 'iphash' ),
			new RateLimiter( new MemoryCounterStore(), 'salt' ),
			function ( string $reason, string $link ): void {
				$this->sent[] = array( $reason, $link );
			},
			static fn( string $role ): array => $roles[ $role ] ?? array(),
			fn(): int => $this->now
		);
	}

	/**
	 * @return list<string>
	 */
	private function actions(): array {
		return array_column( $this->audit->rows['audit_log'] ?? array(), 'action' );
	}

	public function test_hooks_are_registered(): void {
		$this->monitor->register();
		foreach ( array( 'dcz_portal_login', 'dcz_webhook_invalid', 'dcz_gateway_settings_changed', 'set_user_role', 'add_user_role', 'remove_user_role', 'granted_super_admin' ) as $hook ) {
			$this->assertArrayHasKey( $hook, \DczWpState::$filters, $hook );
		}
	}

	public function test_portal_login_is_audited_as_the_donor(): void {
		$this->monitor->portal_login( 42, 'code' );
		$row = $this->audit->rows['audit_log'][0];
		$this->assertSame( 'portal.login', $row['action'] );
		$this->assertSame( 'donor', $row['actor_type'] );
		$this->assertSame( '42', $row['entity_id'] );
		$this->assertSame( '{"method":"code"}', $row['context'] );
	}

	public function test_new_privileged_users_raise_an_alert(): void {
		$this->monitor->role_set( 7, 'subscriber', array() );
		$this->assertCount( 0, $this->sent );

		$this->monitor->role_set( 7, 'dcz_manager', array( 'subscriber' ) );
		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString( 'ID 7', $this->sent[0][0] );

		// Promotion between privileged roles is audited, but not alerted again.
		$this->monitor->role_set( 7, 'administrator', array( 'dcz_manager' ) );
		$this->assertCount( 1, $this->sent );

		$this->monitor->role_added( 8, 'administrator' );
		$this->assertCount( 2, $this->sent, 'Every new privileged account is reported.' );
		$this->monitor->role_removed( 8, 'administrator' );
		$this->monitor->super_admin( 9 );
		$this->assertCount( 3, $this->sent );

		$this->assertSame(
			array( 'user.role_set', 'user.role_set', 'alert.privileged_user', 'user.role_set', 'user.role_added', 'alert.privileged_user', 'user.role_removed', 'user.super_admin', 'alert.privileged_user' ),
			$this->actions()
		);
	}

	public function test_invalid_webhooks_are_audited_without_flooding_and_alerted_once_an_hour(): void {
		for ( $i = 0; $i < 50; $i++ ) {
			$this->monitor->webhook_invalid( 'stripe', $i >= 30 );
		}
		$this->assertSame( array( 'webhook.invalid', 'alert.webhook_invalid' ), $this->actions() );
		$this->assertCount( 1, $this->sent );
		$this->assertStringContainsString( '"stripe"', $this->sent[0][0] );

		$this->now += HOUR_IN_SECONDS;
		$this->monitor->webhook_invalid( "stripe<script>\n", true );
		$this->assertCount( 2, $this->sent );
		$this->assertStringNotContainsString( '<script>', $this->sent[1][0], 'Gateway ID is cleaned before it reaches the e-mail.' );
	}

	public function test_a_forged_webhook_reaches_the_audit_log(): void {
		$this->monitor->register();
		$f = new \DonateCZ\Tests\Support\DonationFlow();
		$f->with_stripe();
		$d          = $f->stripe_donation();
		$controller = new \DonateCZ\Rest\WebhookController( $f->gateways, $f->processor, $f->logger, $f->limiter, static fn(): string => str_repeat( 'b', 64 ), static fn(): int => \DonateCZ\Tests\Support\DonationFlow::NOW );
		$response   = $controller->handle( \DonateCZ\Tests\Support\DonationFlow::stripe_request( \DonateCZ\Tests\Support\DonationFlow::stripe_event( 'checkout.session.completed', $d->public_id ), 'whsec_attacker' ) );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( array( 'webhook.invalid' ), $this->actions() );
		$this->assertSame( 'stripe', $this->audit->rows['audit_log'][0]['entity_id'] );
	}

	public function test_gateway_changes_are_always_alerted_without_values(): void {
		$this->monitor->gateway_changed( array( 'stripe_live_secret_key', 'gopay_client_secret' ) );
		$this->monitor->gateway_changed( array( 'stripe_live_webhook_secret' ) );
		$this->assertCount( 2, $this->sent );
		$this->assertStringContainsString( 'stripe_live_secret_key, gopay_client_secret', $this->sent[0][0] );
	}

	public function test_outdated_template_copies_are_reported(): void {
		$base   = sys_get_temp_dir() . '/dcz-tpl-' . bin2hex( random_bytes( 4 ) );
		$plugin = $base . '/plugin';
		$theme  = $base . '/theme';
		mkdir( $plugin, 0777, true );
		mkdir( $theme . '/donate-cz', 0777, true );
		file_put_contents( $plugin . '/thankyou.php', "<?php\n/**\n * @version 1.2.0\n */\n" );
		file_put_contents( $plugin . '/share.php', "<?php\n/**\n * @version 1.0.0\n */\n" );
		file_put_contents( $plugin . '/donors.php', "<?php\n/**\n * @version 1.0.0\n */\n" );
		file_put_contents( $theme . '/donate-cz/thankyou.php', "<?php\n/**\n * @version 1.0.0\n */\n" );
		file_put_contents( $theme . '/donate-cz/share.php', "<?php\n/**\n * @version 1.0.0\n */\n" );
		file_put_contents( $theme . '/donate-cz/donors.php', "<?php\n// no version\n" );

		$outdated = ( new Templates( $plugin, static fn(): array => array( $theme ) ) )->outdated();
		$this->assertSame( array( 'donors', 'thankyou' ), array_column( $outdated, 'name' ) );
		$this->assertSame( '', $outdated[0]['copy'] );
		$this->assertSame( '1.0.0', $outdated[1]['copy'] );

		$row = ToolsPage::templates_row( $outdated );
		$this->assertSame( 'warning', $row[1] );
		$this->assertStringContainsString( 'thankyou.php (copy 1.0.0, plugin 1.2.0)', $row[2] );
		$this->assertSame( 'ok', ToolsPage::templates_row( array() )[1] );

		array_map( 'unlink', array_merge( (array) glob( $plugin . '/*' ), (array) glob( $theme . '/donate-cz/*' ) ) );
		rmdir( $theme . '/donate-cz' );
		rmdir( $theme );
		rmdir( $plugin );
		rmdir( $base );
	}

	public function test_the_plugins_own_templates_carry_a_version(): void {
		foreach ( (array) glob( dirname( __DIR__, 3 ) . '/templates/*.php' ) as $file ) {
			if ( 'index.php' !== basename( (string) $file ) ) {
				$this->assertMatchesRegularExpression( '/^\d+\.\d+\.\d+$/', Templates::version( (string) $file ), (string) $file );
			}
		}
	}
}
