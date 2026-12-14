<?php
/**
 * Help, default value and width of the fixed form blocks; autosaves from
 * before the forms (M12 F7d).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Forms;

use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Core\DatabaseMigrations;
use DonateCZ\Domain\Campaign;
use DonateCZ\Domain\Mode;
use DonateCZ\Forms\FormBlock;
use DonateCZ\Forms\FormSchema;
use DonateCZ\Forms\FormSync;
use DonateCZ\Frontend\FormRenderer;
use DonateCZ\Frontend\ProgressRenderer;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\WpTestCase;

final class FormBlockOptionsTest extends WpTestCase {

	private DonationFlow $f;

	protected function setUp(): void {
		parent::setUp();
		$this->f = new DonationFlow();
	}

	/**
	 * Gives campaign 7 a form of these blocks (stored and read back like the meta).
	 *
	 * @param list<FormBlock> $blocks Blocks.
	 */
	private function form( array $blocks ): void {
		$campaign = $this->f->campaigns->find( 7 );
		$this->assertNotNull( $campaign );
		$campaign->form = FormSchema::from_array( FormSchema::of( $blocks )->to_array() );
	}

	private function render(): string {
		$progress = new ProgressRenderer( new ProgressService( $this->f->store, Mode::Test ), 'https://example.org/wp-json/donate-cz/v1/' );
		$renderer = new FormRenderer( $this->f->settings, $this->f->routing, $this->f->gateways, $progress, 'https://example.org/wp-json/donate-cz/v1/', false );
		return $renderer->render( $this->f->campaigns->find( 7 ), $renderer->parse_args( array( 'layout' => 'single' ) ), DonationFlow::NOW );
	}

	/**
	 * The input element of a field.
	 *
	 * @param string $html Form.
	 * @param string $name Field name.
	 */
	private static function input( string $html, string $name ): string {
		return preg_match( '/<input[^>]*name="' . preg_quote( $name, '/' ) . '"[^>]*>/', $html, $m ) ? $m[0] : '';
	}

	public function test_checkboxes_have_help_and_may_be_checked_by_default(): void {
		$this->form(
			array(
				new FormBlock( 'amount', array() ),
				new FormBlock( 'donor-name', array() ),
				new FormBlock( 'email', array() ),
				new FormBlock(
					'anonymous',
					array(
						'help'         => 'Only <b>the amount</b> is shown.',
						'defaultValue' => '1',
					)
				),
				new FormBlock( 'payment-methods', array( 'help' => 'Card is fastest.' ) ),
				new FormBlock(
					'consent',
					array(
						'help'         => 'We keep it for 10 years.',
						'defaultValue' => '1',
					)
				),
				new FormBlock(
					'marketing',
					array(
						'help'         => 'Once a month.',
						'defaultValue' => '1',
					)
				),
			)
		);
		$html = $this->render();

		$anonymous = self::input( $html, 'anonymous' );
		$this->assertStringContainsString( ' checked', $anonymous );
		$this->assertMatchesRegularExpression( '/aria-describedby="[^"]*-anonymous-error [^"]*-anonymous-help"/', $anonymous );
		$this->assertStringContainsString( 'Only the amount is shown.', $html, 'Help is plain text.' );
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringContainsString( 'Card is fastest.', $html );
		$this->assertStringContainsString( 'We keep it for 10 years.', $html );

		// GDPR: consents are never checked in advance.
		$this->assertStringNotContainsString( ' checked', self::input( $html, 'consent' ) );
		$this->assertStringNotContainsString( ' checked', self::input( $html, 'marketing' ) );
		$stored = FormSchema::from_array( FormSchema::of( array( new FormBlock( 'consent', array( 'defaultValue' => '1' ) ) ) )->to_array() );
		$this->assertNull( $stored?->first( 'consent' )?->attr( 'defaultValue' ), 'Not even stored.' );
	}

	public function test_unchecked_by_default_without_the_option(): void {
		$this->form(
			array(
				new FormBlock( 'amount', array() ),
				new FormBlock( 'donor-name', array() ),
				new FormBlock( 'email', array() ),
				new FormBlock( 'anonymous', array( 'defaultValue' => 'no' ) ),
				new FormBlock( 'payment-methods', array() ),
				new FormBlock( 'consent', array() ),
			)
		);
		$this->assertStringNotContainsString( ' checked', self::input( $this->render(), 'anonymous' ) );
	}

	public function test_own_error_message_of_the_name_block(): void {
		$this->form(
			array(
				new FormBlock( 'amount', array() ),
				new FormBlock(
					'donor-name',
					array(
						'errorMessage' => 'Tell us who you are.',
						'help'         => 'As on your ID.',
					)
				),
				new FormBlock( 'email', array() ),
				new FormBlock( 'payment-methods', array() ),
				new FormBlock( 'consent', array() ),
			)
		);
		$html = $this->render();
		$this->assertStringContainsString( 'data-dcz-message="Tell us who you are."', self::input( $html, 'first_name' ) );
		$this->assertStringContainsString( 'data-dcz-message="Tell us who you are."', self::input( $html, 'last_name' ) );
		$this->assertSame( 1, substr_count( $html, 'As on your ID.' ), 'The help is shown once.' );

		$outcome = $this->f->service->create( $this->f->input( array( 'first_name' => '' ) ), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 'Tell us who you are.', ( (array) ( $outcome->body['fields'] ?? array() ) )['first_name'] ?? null );
	}

	public function test_width_is_kept_for_the_fixed_blocks(): void {
		$stored = FormSchema::from_array(
			FormSchema::of(
				array(
					new FormBlock( 'donor-name', array( 'width' => '50' ) ),
					new FormBlock( 'donate-button', array( 'width' => '100' ) ),
					new FormBlock( 'image', array( 'width' => '75' ) ),
				)
			)->to_array()
		);
		$this->assertNotNull( $stored );
		$this->assertSame( 50, $stored->first( 'donor-name' )?->attr( 'width' ) );
		$this->assertSame( 100, $stored->first( 'donate-button' )?->attr( 'width' ) );
		$this->assertSame( 75, $stored->first( 'image' )?->attr( 'width' ) );
	}

	public function test_autosaves_from_before_the_forms_are_deleted(): void {
		$campaign                = new \WP_Post(
			(object) array(
				'ID'        => 500,
				'post_type' => Campaign::POST_TYPE,
			)
		);
		$autosave                = new \WP_Post(
			(object) array(
				'ID'          => 501,
				'post_type'   => 'revision',
				'post_status' => 'inherit',
				'post_name'   => '500-autosave-v1',
				'post_parent' => 500,
			)
		);
		$revision                = new \WP_Post(
			(object) array(
				'ID'          => 502,
				'post_type'   => 'revision',
				'post_status' => 'inherit',
				'post_name'   => '500-revision-v1',
				'post_parent' => 500,
			)
		);
		\DczWpState::$posts[500] = $campaign;
		\DczWpState::$posts[501] = $autosave;
		\DczWpState::$posts[502] = $revision;

		$this->assertSame( 1, FormSync::delete_autosaves( 500 ) );
		$this->assertArrayNotHasKey( 501, \DczWpState::$posts );
		$this->assertArrayHasKey( 502, \DczWpState::$posts, 'Revisions stay.' );

		$this->assertArrayHasKey( 14, ( new DatabaseMigrations( ( new \ReflectionClass( \wpdb::class ) )->newInstanceWithoutConstructor() ) )->all() );
	}
}
