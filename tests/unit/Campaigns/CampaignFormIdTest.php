<?php
/**
 * Campaigns as forms (M12, OPEN-QUESTIONS 183): form IDs, the migration,
 * [donate_cz_form id="…"], the shortcode column and the "Accepting
 * donations" switch.
 *
 * Threat model rows (spec 23.1): XSS (shortcode attribute, campaign title
 * in the column label), CSRF and privilege escalation (the switch is saved
 * only through the nonce- and capability-checked campaign save).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Campaigns;

use DonateCZ\Admin\CampaignEditor;
use DonateCZ\Campaigns\CampaignRepository;
use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Core\DatabaseMigrations;
use DonateCZ\Domain\Campaign;
use DonateCZ\Domain\Mode;
use DonateCZ\Frontend\Assets;
use DonateCZ\Frontend\FormRenderer;
use DonateCZ\Frontend\ProgressRenderer;
use DonateCZ\Frontend\Shortcodes;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryDonationStore;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;

final class CampaignFormIdTest extends WpTestCase {

	private CampaignRepository $repo;
	private CampaignEditor $editor;

	protected function setUp(): void {
		parent::setUp();
		$this->repo   = new CampaignRepository();
		$this->editor = new CampaignEditor(
			$this->repo,
			new ProgressService( new MemoryDonationStore(), Mode::Test ),
			new AuditLog( new MemoryTableWriter(), static fn(): int => 1, static fn(): string => '' )
		);
	}

	public function test_form_ids_are_six_characters_and_unique(): void {
		$this->assertTrue( Campaign::valid_form_id( 'a1b2c3' ) );
		foreach ( array( 'A1B2C3', 'a1b2c', 'a1b2c3d', 'a1b2c3"', "a1b2c3\n", 7, null ) as $bad ) {
			$this->assertFalse( Campaign::valid_form_id( $bad ), (string) json_encode( $bad ) );
		}
		for ( $i = 0; $i < 50; $i++ ) {
			$this->assertTrue( Campaign::valid_form_id( CampaignRepository::random_form_id() ) );
		}

		$ids = array();
		for ( $id = 1; $id <= 30; $id++ ) {
			\DczWpState::add_post( $id, Campaign::POST_TYPE, 'publish' );
			$ids[] = $this->repo->ensure_form_id( $id );
		}
		$this->assertCount( 30, array_unique( $ids ) );
		$this->assertSame( $ids[0], $this->repo->ensure_form_id( 1 ), 'A form ID never changes.' );
		$this->assertSame( $ids[4], $this->repo->find( 5 )?->form_id );
		$this->assertSame( 5, $this->repo->find_by_form_id( $ids[4] )?->id );
		$this->assertNull( $this->repo->find_by_form_id( 'zzzzzz' ) );
		$this->assertNull( $this->repo->find_by_form_id( '' ) );
	}

	public function test_only_campaigns_get_a_form_id(): void {
		\DczWpState::add_post( 40, 'page', 'publish' );
		$this->assertSame( '', $this->repo->ensure_form_id( 40 ) );
		$this->assertSame( '', $this->repo->ensure_form_id( 0 ) );
		$this->assertArrayNotHasKey( Campaign::FORM_ID_META, \DczWpState::$meta[40] ?? array() );

		\DczWpState::add_post( 41, Campaign::POST_TYPE, 'publish' );
		\DczWpState::$meta[41][ Campaign::FORM_ID_META ] = '<bad>';
		$this->assertSame( '', $this->repo->form_id( 41 ), 'A malformed stored value is ignored.' );
		$this->assertTrue( Campaign::valid_form_id( $this->repo->ensure_form_id( 41 ) ) );
	}

	public function test_a_trashed_campaign_is_not_found_by_its_form_id(): void {
		\DczWpState::add_post( 42, Campaign::POST_TYPE, 'trash' );
		\DczWpState::$meta[42][ Campaign::FORM_ID_META ] = 'trash1';
		$this->assertNull( $this->repo->find_by_form_id( 'trash1' ) );
	}

	public function test_migration_gives_every_existing_campaign_a_form_id(): void {
		foreach ( array(
			51 => 'publish',
			52 => 'draft',
			53 => 'private',
			54 => 'trash',
		) as $id => $status ) {
			\DczWpState::add_post( $id, Campaign::POST_TYPE, $status );
		}
		\DczWpState::$meta[51][ Campaign::FORM_ID_META ] = 'keep01';
		\DczWpState::add_post( 55, 'page', 'publish' );

		DatabaseMigrations::campaign_form_ids();
		DatabaseMigrations::campaign_form_ids(); // Running twice changes nothing.

		$this->assertSame( 'keep01', $this->repo->form_id( 51 ), 'An existing ID stays.' );
		foreach ( array( 52, 53, 54 ) as $id ) {
			$this->assertTrue( Campaign::valid_form_id( $this->repo->form_id( $id ) ), (string) $id );
		}
		$this->assertSame( '', $this->repo->form_id( 55 ) );
		$this->assertArrayHasKey( 12, ( new \ReflectionClass( DatabaseMigrations::class ) )->newInstanceWithoutConstructor()->all() );
	}

	public function test_new_and_duplicated_campaigns_get_their_own_id(): void {
		\DczWpState::add_post( 60, Campaign::POST_TYPE, 'auto-draft' );
		$this->editor->assign_form_id( 60, \DczWpState::$posts[60] );
		$first = $this->repo->form_id( 60 );
		$this->assertTrue( Campaign::valid_form_id( $first ) );

		\DczWpState::add_post( 61, 'post', 'draft' );
		$this->editor->assign_form_id( 61, \DczWpState::$posts[61] );
		$this->assertSame( '', $this->repo->form_id( 61 ) );

		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/includes/Admin/CampaignEditor.php' );
		$this->assertStringContainsString( '$this->campaigns->ensure_form_id( (int) $new_id );', $source, 'The duplicate gets a new ID.' );
		$this->assertStringNotContainsString( 'FORM_ID_META', $source, 'The editor never copies or writes the ID itself.' );
	}

	public function test_shortcode_field_and_column_are_escaped_and_copyable(): void {
		$this->assertSame( '[donate_cz_form id="a1b2c3"]', CampaignEditor::shortcode( 'a1b2c3' ) );
		$this->assertSame( '', CampaignEditor::shortcode( '"><x' ) );

		$html = CampaignEditor::shortcode_field( 'dcz-shortcode-5', 'a1b2c3', '"><script>alert(1)</script>' );
		$this->assertStringContainsString( 'value="[donate_cz_form id=&quot;a1b2c3&quot;]"', $html );
		$this->assertStringContainsString( 'data-dcz-copy="dcz-shortcode-5"', $html );
		$this->assertStringContainsString( 'readonly', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringNotContainsString( 'data-dcz-copy', CampaignEditor::shortcode_field( 'x', '', 'x' ) );

		$this->assertSame( 'title', array_keys( CampaignEditor::columns( array( 'title' => 'Title' ) ) )[0] );
		$this->assertArrayHasKey( 'dcz_shortcode', CampaignEditor::columns( array( 'title' => 'Title' ) ) );

		\DczWpState::add_post( 70, Campaign::POST_TYPE, 'publish', '"><script>alert(1)</script>' );
		\DczWpState::$meta[70][ Campaign::FORM_ID_META ] = 'col070';
		ob_start();
		$this->editor->render_column( 'dcz_shortcode', 70 );
		$cell = (string) ob_get_clean();
		$this->assertStringContainsString( 'id=&quot;col070&quot;', $cell );
		$this->assertStringNotContainsString( '<script>', $cell );
	}

	public function test_accepting_switch_sets_the_fundraising_state(): void {
		$utc = static fn( string $l ): string => $l;
		$this->assertSame(
			'active',
			CampaignEditor::from_form(
				array(
					'accepting'      => '1',
					'stopped_status' => 'completed',
				),
				$utc
			)['status']
		);
		$this->assertSame(
			'completed',
			CampaignEditor::from_form(
				array(
					'accepting'      => '0',
					'stopped_status' => 'completed',
				),
				$utc
			)['status']
		);
		$this->assertSame(
			'paused',
			CampaignEditor::from_form(
				array(
					'accepting'      => '0',
					'stopped_status' => 'active',
				),
				$utc
			)['status'],
			'Off never means active.'
		);
		$this->assertSame( 'paused', CampaignEditor::from_form( array( 'accepting' => array( '1' ) ), $utc )['status'] );
		$off = CampaignEditor::from_form( array( 'accepting' => '0' ), $utc );
		$this->assertArrayNotHasKey( 'accepting', $off );
		$this->assertArrayNotHasKey( 'stopped_status', $off );
		$this->assertSame( 'paused', $off['status'] );
		$this->assertSame( 'archived', CampaignEditor::from_form( array( 'status' => 'archived' ), $utc )['status'], 'Bulk/legacy status still works.' );
	}

	public function test_donations_need_publish_and_the_switch(): void {
		$now = 1_800_000_000;
		foreach ( array(
			array( true, 'active', true ),
			array( true, 'paused', false ),
			array( false, 'active', false ),
			array( false, 'paused', false ),
		) as [ $published, $status, $accepts ] ) {
			$c            = new Campaign( Campaign::sanitize( array( 'status' => $status ) ) );
			$c->published = $published;
			$this->assertSame( $accepts, $c->accepts_donations( $now ), ( $published ? 'published ' : 'draft ' ) . $status );
		}
	}

	public function test_meta_box_shows_the_shortcode_and_the_switch(): void {
		\DczWpState::$user_caps = array( Capabilities::MANAGE_CAMPAIGNS => true );
		\DczWpState::add_post( 80, Campaign::POST_TYPE, 'draft' );
		ob_start();
		$this->editor->render_meta_box( \DczWpState::$posts[80] );
		$html = (string) ob_get_clean();
		$id   = $this->repo->form_id( 80 );
		$this->assertTrue( Campaign::valid_form_id( $id ) );
		$this->assertStringContainsString( 'id=&quot;' . $id . '&quot;', $html );
		$this->assertStringContainsString( 'name="dcz_campaign[accepting]" value="1" role="switch"', $html );
		$this->assertMatchesRegularExpression( '/role="switch"[^>]*checked/', $html, 'A new campaign accepts donations.' );
		$this->assertStringNotContainsString( 'name="dcz_campaign[status]"', $html, 'One control for the state.' );
	}

	public function test_donate_cz_form_shortcode_renders_the_campaign_by_form_id(): void {
		$f                               = new DonationFlow();
		$progress                        = new ProgressRenderer( new ProgressService( $f->store, Mode::Test ), 'https://example.org/wp-json/donate-cz/v1/' );
		$form                            = new FormRenderer( $f->settings, $f->routing, $f->gateways, $progress, 'https://example.org/wp-json/donate-cz/v1/', false );
		$codes                           = new Shortcodes( $f->settings, $f->campaigns, $form, $progress, new Assets( $f->settings ), static fn(): int => DonationFlow::NOW );
		$f->campaigns->add( 9 )->form_id = 'abc123';
		$f->settings->update( array( 'default_campaign' => 7 ) );

		$codes->register();
		$this->assertArrayHasKey( 'donate_cz_form', \DczWpState::$shortcodes );
		$this->assertArrayHasKey( 'donate_form', \DczWpState::$shortcodes, 'The old shortcode keeps working.' );

		$html = $codes->campaign_form( array( 'id' => 'ABC123' ) );
		$this->assertStringContainsString( '&quot;campaign&quot;:9', $html );

		\DczWpState::$user_caps = array( 'edit_posts' => true );
		foreach ( array( 'zzz999', '"><script>alert(1)</script>', '7', '' ) as $bad ) {
			$out = $codes->campaign_form( array( 'id' => $bad ) );
			$this->assertStringNotContainsString( '&quot;campaign&quot;:7', $out, 'Never the default campaign: ' . $bad );
			$this->assertStringNotContainsString( '<script>', $out );
		}
		\DczWpState::$user_caps = array();
		$this->assertSame( '', trim( wp_strip_all_tags( $codes->campaign_form( array( 'id' => 'zzz999' ) ) ) ) );
	}
}
