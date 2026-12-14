<?php
/**
 * Migration 13 and the stored form of a campaign (M12 F7, owner's choice:
 * every campaign is converted at once).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Forms;

use DonateCZ\Campaigns\CampaignRepository;
use DonateCZ\Core\DatabaseMigrations;
use DonateCZ\Domain\Campaign;
use DonateCZ\Forms\FormDefaults;
use DonateCZ\Forms\FormSchema;
use DonateCZ\Forms\FormSync;
use DonateCZ\Tests\Support\WpTestCase;

final class FormMigrationTest extends WpTestCase {

	/**
	 * Writes a post content like the migration does.
	 */
	private static function writer(): \Closure {
		return static function ( int $id, string $content ): void {
			\DczWpState::$posts[ $id ]->post_content = $content;
		};
	}

	public function test_campaigns_are_converted_once_and_keep_their_description(): void {
		\DczWpState::add_post( 51, Campaign::POST_TYPE, 'publish', 'Roof', "<!-- wp:paragraph -->\n<p>Our <strong>roof</strong> leaks.</p>\n<!-- /wp:paragraph -->" );
		\DczWpState::$meta[51][ Campaign::META_KEY ] = (string) wp_json_encode(
			Campaign::sanitize(
				array(
					'allow_message'    => false,
					'allow_dedication' => true,
				)
			)
		);
		\DczWpState::add_post( 52, Campaign::POST_TYPE, 'trash', 'Old', '' );
		\DczWpState::add_post( 53, Campaign::POST_TYPE, 'draft', 'Has a description already', 'Old text' );
		\DczWpState::$meta[53][ Campaign::DESCRIPTION_META ] = 'Kept';
		\DczWpState::add_post( 54, 'page', 'publish', 'Page', 'Not a campaign' );

		DatabaseMigrations::campaign_forms( self::writer() );
		$after = \DczWpState::$posts[51]->post_content;
		DatabaseMigrations::campaign_forms( self::writer() ); // Running twice changes nothing.

		$this->assertSame( $after, \DczWpState::$posts[51]->post_content );
		$this->assertStringStartsWith( '<!-- wp:dcz-form/form ', $after );
		$this->assertSame( "<!-- wp:paragraph -->\n<p>Our <strong>roof</strong> leaks.</p>\n<!-- /wp:paragraph -->", get_post_meta( 51, Campaign::DESCRIPTION_META, true ), 'The description moves to its own field.' );

		$repo     = new CampaignRepository();
		$campaign = $repo->find( 51 );
		$this->assertNotNull( $campaign );
		$this->assertNotNull( $campaign->form, 'The form is stored.' );
		$this->assertFalse( $campaign->form()->has( 'comment' ), 'The form matches the old settings.' );
		$this->assertTrue( $campaign->form()->has( 'dedication' ) );
		$this->assertStringContainsString( 'leaks', $campaign->description );

		$this->assertStringStartsWith( '<!-- wp:dcz-form/form ', \DczWpState::$posts[52]->post_content, 'Campaigns in the trash too.' );
		$this->assertSame( '', get_post_meta( 52, Campaign::DESCRIPTION_META, true ), 'An empty content is no description.' );
		$this->assertSame( 'Kept', get_post_meta( 53, Campaign::DESCRIPTION_META, true ), 'An existing description is not overwritten.' );
		$this->assertSame( 'Not a campaign', \DczWpState::$posts[54]->post_content );
		$this->assertArrayHasKey( 13, ( new \ReflectionClass( DatabaseMigrations::class ) )->newInstanceWithoutConstructor()->all() );
	}

	public function test_saving_the_content_stores_or_removes_the_form(): void {
		$post               = \DczWpState::add_post( 60, Campaign::POST_TYPE, 'draft', 'New', '' );
		$post->post_content = str_replace( '<!-- wp:dcz-form/email {"lock":{"remove":true}} /-->', '<!-- wp:dcz-form/email {"label":"Your e-mail <b>","lock":{"remove":true}} /-->', FormDefaults::markup( FormDefaults::for_campaign() ) );
		FormSync::on_save( 60, $post );

		$stored = FormSchema::from_array( json_decode( (string) get_post_meta( 60, Campaign::FORM_META, true ), true ) );
		$this->assertNotNull( $stored );
		$this->assertSame( 'Your e-mail', $stored->first( 'email' )?->text( 'label' ), 'Sanitized when stored.' );

		$post->post_content = '<!-- wp:paragraph --><p>No form</p><!-- /wp:paragraph -->';
		FormSync::on_save( 60, $post );
		$this->assertSame( '', get_post_meta( 60, Campaign::FORM_META, true ), 'Without a form block the default form is used.' );
		$this->assertNull( ( new CampaignRepository() )->find( 60 )?->form );
	}

	public function test_hooks_and_editor_wiring(): void {
		( new FormSync() )->register();
		$this->assertArrayHasKey( 'save_post_' . Campaign::POST_TYPE, \DczWpState::$filters );

		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/includes/Admin/CampaignEditor.php' );
		$this->assertStringContainsString( 'update_post_meta( $post_id, Campaign::DESCRIPTION_META, wp_slash( wp_kses_post( wp_unslash( $_POST[ self::DESCRIPTION_FIELD ] ) ) ) );', $source, 'The description is filtered like post content.' );
		$this->assertStringContainsString( 'update_post_meta( (int) $new_id, Campaign::DESCRIPTION_META', $source, 'A copy keeps the description.' );
		$this->assertStringContainsString( '<custom-field action="translate">_dcz_description</custom-field>', (string) file_get_contents( dirname( __DIR__, 3 ) . '/wpml-config.xml' ) );
	}
}
