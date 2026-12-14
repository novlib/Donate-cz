<?php
/**
 * Campaign editor: conversion, nonce and capability checks.
 *
 * Threat model rows (spec 23.1): CSRF and privilege escalation in the admin.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Admin;

use DonateCZ\Admin\CampaignEditor;
use DonateCZ\Admin\SettingsPage;
use DonateCZ\Campaigns\CampaignPostType;
use DonateCZ\Campaigns\CampaignRepository;
use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Core\DatabaseMigrations;
use DonateCZ\Domain\Campaign;
use DonateCZ\Domain\Mode;
use DonateCZ\Tests\Support\MemoryDonationStore;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;

final class CampaignAdminTest extends WpTestCase {

	private CampaignRepository $repo;
	private CampaignEditor $editor;
	private MemoryTableWriter $audit_rows;

	protected function setUp(): void {
		parent::setUp();
		$this->repo       = new CampaignRepository();
		$this->audit_rows = new MemoryTableWriter();
		$this->editor     = new CampaignEditor(
			$this->repo,
			new ProgressService( new MemoryDonationStore(), Mode::Test ),
			new AuditLog( $this->audit_rows, static fn(): int => 1, static fn(): string => '' )
		);
		\DczWpState::add_post( 5, Campaign::POST_TYPE, 'publish', 'Na střechu' );
	}

	public function test_form_values_are_converted_to_haler_and_utc(): void {
		$out = CampaignEditor::from_form(
			array(
				'goal_type'         => 'amount',
				'goal_value'        => '250 000',
				'min_amount'        => '100',
				'max_amount'        => 'abc',
				'start_at'          => '2027-03-01T10:00',
				'end_at'            => 'not a date',
				'show_progress'     => '1',
				'suggested_amounts' => '200, 500',
			),
			static fn( string $local ): string => $local . ' UTC'
		);
		$this->assertSame( 25_000_000, $out['goal_value'] );
		$this->assertSame( 10000, $out['min_amount'] );
		$this->assertNull( $out['max_amount'] );
		$this->assertSame( '2027-03-01 10:00:00 UTC', $out['start_at'] );
		$this->assertSame( '', $out['end_at'] );
		$this->assertTrue( $out['show_progress'] );
		$this->assertFalse( $out['show_donor_count'], 'Unchecked boxes become false.' );
		$this->assertArrayNotHasKey( 'allow_message', $out, 'Message, anonymity and dedication are form blocks now.' );

		$count = CampaignEditor::from_form(
			array(
				'goal_type'  => 'donations_count',
				'goal_value' => '50',
			),
			static fn( string $l ): string => $l
		);
		$this->assertSame( '50', $count['goal_value'], 'Counts are not multiplied.' );
	}

	public function test_saved_settings_round_trip_as_sanitized_json(): void {
		$this->repo->save_settings(
			5,
			array(
				'status'     => 'active',
				'goal_value' => 100000,
				'evil'       => 'x',
			)
		);
		$raw = \DczWpState::$meta[5][ Campaign::META_KEY ];
		$this->assertIsString( $raw );
		$this->assertStringNotContainsString( 'evil', $raw );
		$this->assertStringStartsWith( '{', $raw, 'JSON, never serialized PHP.' );

		$campaign = $this->repo->find( 5 );
		$this->assertNotNull( $campaign );
		$this->assertSame( 'active', $campaign->get( 'status' ) );
		$this->assertSame( 'Na střechu', $campaign->title );
		$this->assertTrue( $campaign->published );
	}

	public function test_repository_ignores_other_post_types_and_corrupted_meta(): void {
		\DczWpState::add_post( 6, 'page' );
		$this->assertNull( $this->repo->find( 6 ) );
		$this->assertNull( $this->repo->find( 0 ) );
		$this->assertNull( $this->repo->find( 404 ) );

		\DczWpState::$meta[5][ Campaign::META_KEY ] = 'O:8:"stdClass":0:{}';
		$campaign                                   = $this->repo->find( 5 );
		$this->assertNotNull( $campaign );
		$this->assertSame( Campaign::defaults()['status'], $campaign->get( 'status' ) );
	}

	public function test_save_without_valid_nonce_changes_nothing(): void {
		\DczWpState::$user_caps = array(
			Capabilities::MANAGE_CAMPAIGNS => true,
			'edit_post'                    => true,
		);
		$_POST                  = array( CampaignEditor::FIELD => array( 'status' => 'active' ) );
		$this->editor->save( 5, get_post( 5 ) );
		$this->assertArrayNotHasKey( 5, \DczWpState::$meta );

		$_POST[ CampaignEditor::NONCE_FIELD ] = 'valid-nonce:dcz_save_campaign_6'; // Nonce of another post.
		$this->editor->save( 5, get_post( 5 ) );
		$this->assertArrayNotHasKey( 5, \DczWpState::$meta );
	}

	public function test_save_without_capability_changes_nothing(): void {
		\DczWpState::$user_caps = array( 'edit_post' => true );
		$_POST                  = array(
			CampaignEditor::NONCE_FIELD => 'valid-nonce:dcz_save_campaign_5',
			CampaignEditor::FIELD       => array( 'status' => 'active' ),
		);
		$this->editor->save( 5, get_post( 5 ) );
		$this->assertArrayNotHasKey( 5, \DczWpState::$meta );
	}

	public function test_save_with_nonce_and_capability_stores_and_audits(): void {
		\DczWpState::$user_caps = array(
			Capabilities::MANAGE_CAMPAIGNS => true,
			'edit_post'                    => true,
		);
		$_POST                  = array(
			CampaignEditor::NONCE_FIELD => 'valid-nonce:dcz_save_campaign_5',
			CampaignEditor::FIELD       => array(
				'status'     => 'active',
				'min_amount' => '200',
			),
		);
		$this->editor->save( 5, get_post( 5 ) );
		$campaign = $this->repo->find( 5 );
		$this->assertNotNull( $campaign );
		$this->assertSame( 'active', $campaign->get( 'status' ) );
		$this->assertSame( 20000, $campaign->get( 'min_amount' ) );
		$this->assertSame( 'campaign.updated', $this->audit_rows->rows['audit_log'][0]['action'] );
	}

	public function test_duplicate_requires_nonce_and_capability(): void {
		$_GET = array( 'post' => '5' );
		try {
			$this->editor->handle_duplicate();
			$this->fail( 'Missing nonce must stop the request.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}

		$_REQUEST['_wpnonce'] = 'valid-nonce:' . CampaignEditor::DUPLICATE_ACTION . '_5';
		try {
			$this->editor->handle_duplicate();
			$this->fail( 'Missing capability must stop the request.' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		}
	}

	public function test_bulk_status_requires_capability_and_known_status(): void {
		$this->repo->save_settings( 5, array( 'status' => 'active' ) );
		$this->assertSame( 'edit.php', $this->editor->handle_bulk_action( 'edit.php', 'dcz_status_paused', array( 5 ) ) );
		$this->assertSame( 'active', $this->status_of( 5 ) );

		\DczWpState::$user_caps = array(
			Capabilities::MANAGE_CAMPAIGNS => true,
			'edit_post'                    => true,
		);
		$this->editor->handle_bulk_action( 'edit.php', 'dcz_status_hacked', array( 5 ) );
		$this->assertSame( 'active', $this->status_of( 5 ) );

		$this->assertSame( 'edit.php?dcz_updated=1', $this->editor->handle_bulk_action( 'edit.php', 'dcz_status_paused', array( 5 ) ) );
		$this->assertSame( 'paused', $this->status_of( 5 ) );
	}

	/**
	 * The Status column shows the post status (the one source of truth);
	 * the Fundraising column is separate and empty for unpublished posts.
	 */
	public function test_list_columns_follow_the_post_status(): void {
		$columns = CampaignEditor::columns(
			array(
				'cb'    => '',
				'title' => 'Title',
				'date'  => 'Date',
			)
		);
		$this->assertSame( array( 'cb', 'title', 'dcz_shortcode', 'dcz_status', 'dcz_fundraising', 'dcz_raised', 'dcz_donations', 'date' ), array_keys( $columns ) );

		$cases = array(
			11 => array( 'publish', 'Published', 'Accepting donations' ),
			12 => array( 'draft', 'Draft', null ),
			13 => array( 'private', 'Private', null ),
			14 => array( 'trash', 'Trash', null ),
		);
		foreach ( $cases as $id => [ $post_status, $status_label, $fundraising ] ) {
			\DczWpState::add_post( $id, Campaign::POST_TYPE, $post_status, 'Kampaň ' . $id );
			// Old stored state "draft" must not leak into either column.
			\DczWpState::$meta[ $id ][ Campaign::META_KEY ] = '{"status":"draft"}';

			$this->assertSame( $status_label, $this->column( 'dcz_status', $id ), $post_status );
			$cell = $this->column( 'dcz_fundraising', $id );
			$this->assertStringNotContainsString( 'Draft', $cell, $post_status );
			if ( null !== $fundraising ) {
				$this->assertSame( $fundraising, $cell, $post_status );
			} else {
				$this->assertStringNotContainsString( 'Accepting donations', $cell, $post_status );
			}
		}

		$this->repo->save_settings( 11, array( 'status' => 'paused' ) );
		$this->assertSame( 'Paused', $this->column( 'dcz_fundraising', 11 ) );
		$this->assertSame( 'Published', $this->column( 'dcz_status', 11 ), 'Paused fundraising, still a published post.' );
	}

	public function test_migration_turns_the_old_draft_state_into_active_for_every_post_status(): void {
		$other = '{"status":"paused","goal_value":100}';
		foreach ( array(
			21 => 'publish',
			22 => 'draft',
			23 => 'private',
			24 => 'trash',
		) as $id => $post_status ) {
			\DczWpState::add_post( $id, Campaign::POST_TYPE, $post_status );
			\DczWpState::$meta[ $id ][ Campaign::META_KEY ] = '{"status":"draft","goal_value":500000}';
		}
		\DczWpState::add_post( 25, Campaign::POST_TYPE, 'publish' );
		\DczWpState::$meta[25][ Campaign::META_KEY ] = $other;

		DatabaseMigrations::campaign_draft_to_active();

		foreach ( array( 21, 22, 23, 24 ) as $id ) {
			$data = json_decode( (string) \DczWpState::$meta[ $id ][ Campaign::META_KEY ], true );
			$this->assertSame( 'active', $data['status'], (string) $id );
			$this->assertSame( 500000, $data['goal_value'], 'Other settings stay.' );
		}
		$this->assertSame( $other, \DczWpState::$meta[25][ Campaign::META_KEY ], 'Other states are untouched.' );
		$this->assertSame( 'Published', CampaignEditor::post_status_label( 'publish' ) );
		$this->assertSame( 'unknown', CampaignEditor::post_status_label( 'unknown' ) );
	}

	public function test_fundraising_states_and_bulk_actions_have_no_draft(): void {
		$this->repo->save_settings( 5, array( 'status' => 'paused' ) );
		$this->assertSame( 'paused', $this->repo->settings( 5 )['status'] );
		$this->assertNotContains( 'draft', array_keys( CampaignEditor::status_labels() ) );
		$this->assertArrayHasKey( 'dcz_status_paused', CampaignEditor::bulk_actions( array() ) );
		$this->assertSame( 'Fundraising: Ended', CampaignEditor::bulk_actions( array() )['dcz_status_completed'] );
	}

	/**
	 * Output of a list column.
	 *
	 * @param string $column  Column.
	 * @param int    $post_id Post.
	 */
	private function column( string $column, int $post_id ): string {
		ob_start();
		$this->editor->render_column( $column, $post_id );
		return (string) ob_get_clean();
	}

	public function test_post_type_capabilities_all_require_manage_campaigns(): void {
		foreach ( CampaignPostType::capabilities() as $cap => $mapped ) {
			if ( in_array( $cap, array( 'edit_post', 'read_post', 'delete_post' ), true ) ) {
				continue; // Meta capabilities, mapped by WordPress to the primitives below.
			}
			$this->assertSame( Capabilities::MANAGE_CAMPAIGNS, $mapped, $cap );
		}
	}

	public function test_method_table_conversion(): void {
		$out = SettingsPage::methods_from_form(
			array(
				'card' => array(
					'fee_percent'   => '1,5',
					'fee_fixed_czk' => '2.50',
				),
				'qr'   => array( 'fee_percent' => 'abc' ),
				5      => array(),
			)
		);
		$this->assertSame( 150, $out['card']['fee_bp'] );
		$this->assertSame( 250, $out['card']['fee_fixed'] );
		$this->assertSame( 0, $out['qr']['fee_bp'] );
		$this->assertCount( 2, $out );
	}

	/**
	 * Reads the stored status again (the repository is not pure).
	 *
	 * @phpstan-impure
	 */
	private function status_of( int $id ): string {
		$campaign = $this->repo->find( $id );
		$this->assertNotNull( $campaign );
		return (string) $campaign->get( 'status' );
	}
}
