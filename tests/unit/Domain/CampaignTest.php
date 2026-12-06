<?php
/**
 * Campaign settings sanitization and derived state.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Domain;

use DonateCZ\Domain\Campaign;
use DonateCZ\Tests\Support\WpTestCase;

final class CampaignTest extends WpTestCase {

	private const NOW = 1_800_000_000; // 2027-01-15 08:00 UTC.

	public function test_defaults_are_valid_and_sanitize_is_idempotent(): void {
		$clean = Campaign::sanitize( array() );
		$this->assertSame( $clean, Campaign::sanitize( $clean ) );
		$this->assertSame( array( 20000, 50000, 100000, 200000 ), $clean['suggested_amounts'] );
		$this->assertSame( 'active', $clean['status'], 'The post status decides whether it is live.' );
	}

	public function test_unknown_keys_and_invalid_enums_are_dropped(): void {
		$clean = Campaign::sanitize(
			array(
				'type'      => 'evil',
				'status'    => array( 'active' ),
				'recurring' => 'weekly',
				'injected'  => '<script>',
			)
		);
		$this->assertSame( 'general', $clean['type'] );
		$this->assertSame( 'active', $clean['status'] );
		$this->assertSame( 'optional', $clean['recurring'] );
		$this->assertArrayNotHasKey( 'injected', $clean );
	}

	public function test_amount_limits_are_consistent(): void {
		$clean = Campaign::sanitize(
			array(
				'min_amount'        => 50000,
				'max_amount'        => 10000,
				'suggested_amounts' => array( 100, 50000, 70000, '90000', 'x', -5, 50000 ),
				'default_amount'    => 1,
			)
		);
		$this->assertSame( 50000, $clean['max_amount'], 'Max is raised to min.' );
		$this->assertSame( array( 50000 ), $clean['suggested_amounts'], 'Amounts outside the limits and duplicates are dropped.' );
		$this->assertSame( 50000, $clean['default_amount'] );
	}

	public function test_amount_list_in_crowns(): void {
		$this->assertSame( array( 20000, 100000, 150000 ), Campaign::parse_amount_list( '200; 1 000, 1500, abc, -5' ) );
	}

	public function test_text_fields_are_plain_text(): void {
		$clean = Campaign::sanitize(
			array(
				'thank_you_message'    => "<b>Díky</b>\x07 <script>alert(1)</script>",
				'success_redirect_url' => 'javascript:alert(1)',
			)
		);
		$this->assertSame( 'Díky alert(1)', $clean['thank_you_message'] );
		$this->assertSame( '', $clean['success_redirect_url'] );
	}

	public function test_custom_amount_is_forced_when_no_suggestions_remain(): void {
		$clean = Campaign::sanitize(
			array(
				'suggested_amounts'   => array(),
				'allow_custom_amount' => false,
			)
		);
		$this->assertTrue( $clean['allow_custom_amount'] );
	}

	public function test_frequency_follows_recurring_mode(): void {
		$forced = new Campaign( Campaign::sanitize( array( 'recurring' => 'forced_monthly' ) ) );
		$this->assertSame( array( 'monthly' ), $forced->frequencies() );
		$this->assertSame( 'monthly', $forced->get( 'default_frequency' ) );

		$none = new Campaign(
			Campaign::sanitize(
				array(
					'recurring'         => 'none',
					'default_frequency' => 'monthly',
				)
			)
		);
		$this->assertSame( array( 'once' ), $none->frequencies() );
		$this->assertSame( 'once', $none->get( 'default_frequency' ) );
	}

	public function test_dates_drive_the_effective_status(): void {
		$c            = new Campaign(
			Campaign::sanitize(
				array(
					'status'   => 'active',
					'start_at' => '2027-01-20',
					'end_at'   => '2027-02-01T12:30',
				)
			)
		);
		$c->published = true;
		$this->assertSame( '2027-02-01 12:30:00', $c->get( 'end_at' ) );
		$this->assertSame( 'scheduled', $c->effective_status( self::NOW ) );
		$this->assertFalse( $c->accepts_donations( self::NOW ) );

		$during = strtotime( '2027-01-25 00:00:00 UTC' );
		$this->assertTrue( $c->accepts_donations( $during ) );
		$this->assertSame( 8, $c->days_left( $during ) );

		$after = strtotime( '2027-02-02 00:00:00 UTC' );
		$this->assertSame( 'completed', $c->effective_status( $after ) );
		$this->assertSame( 0, $c->days_left( $after ) );
	}

	public function test_invalid_dates_are_dropped(): void {
		$clean = Campaign::sanitize(
			array(
				'start_at' => '2027-02-30',
				'end_at'   => 'tomorrow',
			)
		);
		$this->assertSame( '', $clean['start_at'] );
		$this->assertSame( '', $clean['end_at'] );
	}

	public function test_draft_or_unpublished_campaign_does_not_accept_donations(): void {
		$c = new Campaign( Campaign::sanitize( array( 'status' => 'active' ) ) );
		$this->assertFalse( $c->accepts_donations( self::NOW ), 'Not published.' );
		$c->published = true;
		$this->assertTrue( $c->accepts_donations( self::NOW ) );
		$c->settings['status'] = 'paused';
		$this->assertFalse( $c->accepts_donations( self::NOW ) );
	}

	public function test_legacy_draft_state_is_read_as_active(): void {
		$c = new Campaign( Campaign::sanitize( array( 'status' => 'draft' ) ) );
		$this->assertSame( 'active', $c->get( 'status' ) );
		$this->assertNotContains( 'draft', Campaign::STATUSES, 'Draft is a post status only.' );
		$this->assertFalse( $c->accepts_donations( self::NOW ), 'An unpublished post is not live.' );
		$c->published = true;
		$this->assertTrue( $c->accepts_donations( self::NOW ), 'Published means live.' );
	}

	public function test_methods_override_keeps_known_methods_only(): void {
		$clean = Campaign::sanitize( array( 'methods_override' => array( 'card', 'bitcoin', 'qr' ) ) );
		$this->assertSame( array( 'card', 'qr' ), $clean['methods_override'] );
	}
}
