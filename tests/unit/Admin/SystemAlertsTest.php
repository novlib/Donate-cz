<?php
/**
 * System alerts on the dashboard.
 *
 * Threat model row (spec 23.1): information disclosure: server details
 * (receipts folder, theme templates) only for users who manage settings.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Admin;

use DonateCZ\Admin\SystemAlerts;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Mode;
use DonateCZ\Tests\Support\WpTestCase;

final class SystemAlertsTest extends WpTestCase {

	/**
	 * @param array<string, mixed> $set Overrides.
	 */
	private function alerts( array $set = array() ): SystemAlerts {
		return new SystemAlerts(
			$set['mode'] ?? Mode::Live,
			static fn(): string => (string) ( $set['organization'] ?? 'Spolek' ),
			static fn(): bool => (bool) ( $set['gateway'] ?? true ),
			static fn(): bool => (bool) ( $set['token'] ?? false ),
			static fn(): int => (int) ( $set['due'] ?? 0 ),
			static fn(): int => (int) ( $set['failed'] ?? 0 ),
			static fn(): int => (int) ( $set['unmatched'] ?? 0 ),
			static fn(): array => $set['receipts'] ?? array( 'ok', 'Fine.' ),
			static fn(): int => (int) ( $set['templates'] ?? 0 ),
			static fn( string $page ): string => $set['url'] ?? 'https://example.org/wp-admin/admin.php?page=' . $page
		);
	}

	/**
	 * @param list<array{type: string, text: string, url: string}> $alerts Alerts.
	 * @return list<string>
	 */
	private static function texts( array $alerts ): array {
		return array_map( static fn( array $a ): string => $a['type'] . ': ' . $a['text'], $alerts );
	}

	public function test_nothing_to_report(): void {
		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		$this->assertSame( array(), $this->alerts()->all() );
	}

	public function test_server_details_only_for_settings_managers(): void {
		$set = array(
			'mode'      => Mode::Test,
			'receipts'  => array( 'warning', 'DCZ_RECEIPTS_DIR is <b>not</b> set.' ),
			'templates' => 2,
			'gateway'   => false,
		);

		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		$viewer                 = $this->alerts( $set )->all();
		$this->assertSame(
			array(
				'error: No payment gateway is set up, so donors cannot pay by card or bank button.',
				'warning: Test mode is on. No real payments are processed and the figures are test donations.',
			),
			self::texts( $viewer )
		);
		$this->assertSame( array( '', '' ), array_column( $viewer, 'url' ), 'No links to screens the user cannot open.' );

		\DczWpState::$user_caps = array(
			Capabilities::VIEW_DONATIONS  => true,
			Capabilities::MANAGE_SETTINGS => true,
		);
		$manager                = $this->alerts( $set )->all();
		$this->assertSame(
			array(
				'error: No payment gateway is set up, so donors cannot pay by card or bank button.',
				'warning: Test mode is on. No real payments are processed and the figures are test donations.',
				'warning: DCZ_RECEIPTS_DIR is not set.',
				'info: 2 template copies in the theme are older than the plugin.',
			),
			self::texts( $manager ),
			'Errors first; HTML is stripped.'
		);
		$this->assertStringContainsString( 'page=donate-cz-gateways', $manager[0]['url'] );
		$this->assertStringContainsString( 'page=donate-cz-tools', $manager[2]['url'] );
	}

	public function test_receipts_error_is_an_error(): void {
		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		$alerts                 = $this->alerts( array( 'receipts' => array( 'error', 'Receipt files can be downloaded from the web.' ) ) )->all();
		$this->assertSame( array( 'error: Receipt files can be downloaded from the web.' ), self::texts( $alerts ) );
	}

	public function test_bank_and_donor_alerts_follow_capabilities(): void {
		$set = array(
			'token'        => true,
			'unmatched'    => 3,
			'due'          => 1,
			'failed'       => 4,
			'organization' => ' ',
		);

		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		$viewer                 = $this->alerts( $set )->all();
		$this->assertNotContains( 'info: 3 bank movements are not matched to a donation.', self::texts( $viewer ), 'Bank data only for donation managers.' );
		$this->assertContains( 'info: 4 payments failed in the last 7 days.', self::texts( $viewer ) );

		\DczWpState::$user_caps = array(
			Capabilities::VIEW_DONATIONS   => true,
			Capabilities::MANAGE_DONATIONS => true,
			Capabilities::MANAGE_DONORS    => true,
		);
		$texts                  = self::texts( $this->alerts( $set )->all() );
		$this->assertSame(
			array(
				'warning: The organization name is not filled in. It appears in e-mails and on receipts.',
				'warning: The bank API token needs attention.',
				'warning: The archiving period of the receipts is over for 1 donor. Review the donor and finish the anonymization.',
				'info: 3 bank movements are not matched to a donation.',
				'info: 4 payments failed in the last 7 days.',
			),
			$texts
		);
	}

	public function test_links_must_be_http_urls(): void {
		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		$alerts                 = $this->alerts(
			array(
				'gateway' => false,
				'url'     => 'javascript:alert(1)',
			)
		)->all();
		$this->assertSame( '', $alerts[0]['url'] );
	}
}
