<?php
/**
 * Forms built from blocks (M12 F7): rendering, server validation and
 * storage of the form's own fields. Spec 23.1: XSS through form settings,
 * manipulated requests (fields that are not in the form, invalid values).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Forms;

use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Domain\Campaign;
use DonateCZ\Domain\Mode;
use DonateCZ\Forms\FormBlock;
use DonateCZ\Forms\FormDefaults;
use DonateCZ\Forms\FormSchema;
use DonateCZ\Frontend\FormRenderer;
use DonateCZ\Frontend\ProgressRenderer;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\WpTestCase;

final class FormBuilderFlowTest extends WpTestCase {

	private DonationFlow $f;

	protected function setUp(): void {
		parent::setUp();
		$this->f = new DonationFlow();
	}

	/**
	 * Gives campaign 7 a form.
	 *
	 * @param list<FormBlock>      $blocks Blocks.
	 * @param array<string, mixed> $attrs  Wrapper attributes.
	 */
	private function form( array $blocks, array $attrs = array() ): Campaign {
		$campaign = $this->f->campaigns->find( 7 );
		$this->assertNotNull( $campaign );
		// Through the stored form, as the repository loads it.
		$campaign->form = FormSchema::from_array( FormSchema::of( $blocks, $attrs )->to_array() );
		return $campaign;
	}

	/**
	 * Block helper.
	 *
	 * @param string               $type  Type.
	 * @param array<string, mixed> $attrs Attributes.
	 */
	private static function b( string $type, array $attrs = array() ): FormBlock {
		return new FormBlock( $type, $attrs );
	}

	/**
	 * Renders campaign 7.
	 *
	 * @param string $layout stepper or single.
	 */
	private function render( string $layout = 'stepper' ): string {
		$progress = new ProgressRenderer( new ProgressService( $this->f->store, Mode::Test ), 'https://example.org/wp-json/donate-cz/v1/' );
		$renderer = new FormRenderer( $this->f->settings, $this->f->routing, $this->f->gateways, $progress, 'https://example.org/wp-json/donate-cz/v1/', false );
		return $renderer->render( $this->f->campaigns->find( 7 ), $renderer->parse_args( array( 'layout' => $layout ) ), DonationFlow::NOW );
	}

	/**
	 * Custom fields used by several tests.
	 *
	 * @return list<FormBlock>
	 */
	private static function fields(): array {
		return array(
			self::b( 'amount' ),
			self::b(
				'text',
				array(
					'fieldKey'     => 'member',
					'label'        => 'Member number',
					'required'     => true,
					'pattern'      => '[0-9]{4}',
					'errorMessage' => 'Four digits, please.',
					'help'         => 'On your card.',
					'width'        => 50,
					'className'    => 'my-field',
					'customCss'    => 'color: red',
				)
			),
			self::b(
				'select',
				array(
					'fieldKey' => 'shirt',
					'label'    => 'T-shirt',
					'options'  => array(
						array(
							'label' => 'Small',
							'value' => 's',
						),
						array(
							'label' => 'Large',
							'value' => 'l',
						),
					),
				)
			),
			self::b(
				'number',
				array(
					'fieldKey' => 'guests',
					'label'    => 'Guests',
					'min'      => '1',
					'max'      => '5',
				)
			),
			self::b(
				'checkbox',
				array(
					'fieldKey' => 'volunteer',
					'label'    => 'I want to volunteer',
				)
			),
			self::b(
				'date',
				array(
					'fieldKey' => 'visit',
					'label'    => 'Visit',
					'mode'     => 'datetime-local',
				)
			),
			self::b( 'url', array( 'fieldKey' => 'web' ) ),
			self::b( 'page-break', array( 'label' => 'About you' ) ),
			self::b( 'donor-name' ),
			self::b( 'email', array( 'errorMessage' => 'Need your e-mail.' ) ),
			self::b( 'payment-methods' ),
			self::b( 'consent' ),
			self::b( 'donate-button', array( 'text' => 'Give now' ) ),
		);
	}

	public function test_default_form_keeps_the_three_steps_and_fields(): void {
		$html = $this->render();
		$this->assertSame( 3, substr_count( $html, 'data-dcz-step-indicator=' ) );
		foreach ( array( 'Amount', 'Your details', 'Payment', 'Choose your gift' ) as $text ) {
			$this->assertStringContainsString( '>' . $text . '<', $html );
		}
		foreach ( array( 'amount_choice', 'first_name', 'last_name', 'email', 'phone', 'method', 'consent', 'website' ) as $name ) {
			$this->assertStringContainsString( 'name="' . $name . '"', $html, $name );
		}
		$this->assertStringContainsString( 'data-dcz-step-count="3"', $html );
		$this->assertStringNotContainsString( 'data-dcz-custom', $html );
	}

	public function test_custom_fields_steps_and_styles_are_rendered_escaped(): void {
		$this->form( self::fields(), array( 'firstLabel' => 'Gift <b>' ) );
		$html = $this->render();

		$this->assertSame( 2, substr_count( $html, 'data-dcz-step-indicator=' ) );
		$this->assertStringContainsString( '<span class="dcz-steps__label">Gift</span>', $html, 'Labels are plain text.' );
		$this->assertStringContainsString( '<span class="dcz-steps__label">About you</span>', $html );
		$this->assertMatchesRegularExpression( '#<div class="dcz-block dcz-block--text dcz-w-50 my-field" id="(dcz-\d+-b\d+)">#', $html );
		preg_match( '#class="dcz-block dcz-block--text dcz-w-50 my-field" id="(dcz-\d+-b\d+)"#', $html, $m );
		$this->assertStringContainsString( '<style>#' . $m[1] . '{color: red}</style>', $html, 'Custom CSS applies to its block only.' );
		$this->assertMatchesRegularExpression( '#<input type="text" id="dcz-\d+-field_member" name="field_member" data-dcz-custom="member" required aria-required="true" data-dcz-message="Four digits, please." aria-describedby="dcz-\d+-field_member-error dcz-\d+-field_member-help" maxlength="500" pattern="\[0-9\]\{4\}" value="">#', $html );
		$this->assertStringContainsString( '<option value="l">Large</option>', $html );
		$this->assertMatchesRegularExpression( '#type="number"[^>]+min="1" max="5" step="any"#', $html );
		$this->assertStringContainsString( 'type="datetime-local"', $html );
		$this->assertStringContainsString( '>Give now</button>', $html );
		$this->assertStringContainsString( 'data-dcz-message="Need your e-mail."', $html );
		$this->assertStringNotContainsString( 'name="phone"', $html, 'Blocks that are not in the form are not shown.' );
	}

	public function test_content_blocks_cannot_inject_markup(): void {
		$this->form(
			array(
				self::b( 'heading', array( 'text' => 'Hello' ) ),
				self::b( 'paragraph', array( 'text' => "Line 1\nLine 2" ) ),
				self::b( 'html', array( 'content' => '<p>Safe</p><script>alert(1)</script><img src=x onerror=alert(2)>' ) ),
				self::b(
					'image',
					array(
						'url' => 'https://example.org/a.jpg',
						'alt' => '"><x',
					)
				),
				self::b(
					'text',
					array(
						'fieldKey'    => 'a',
						'label'       => '"><script>alert(3)</script>',
						'placeholder' => '"><b>',
						'customCss'   => 'color:red}</style><script>alert(4)</script>',
					)
				),
			)
		);
		$html = $this->render();
		$this->assertStringContainsString( '<h3 class="dcz-form-heading">Hello</h3>', $html );
		$this->assertStringContainsString( 'Line 1<br>', $html );
		$this->assertStringContainsString( '<p>Safe</p>', $html );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( 'onerror', $html );
		$this->assertStringNotContainsString( '<x', $html );
		$this->assertStringNotContainsString( '</style><', preg_replace( '#</style></form>|</style><p class="dcz-status#', '', $html ) ?? '' );
	}

	public function test_custom_fields_are_validated_and_stored_with_their_labels(): void {
		$this->form( self::fields() );
		$this->f->with_stripe();
		$donation = $this->f->stripe_donation(
			array(
				'fields' => array(
					'member'    => '1234',
					'shirt'     => 'l',
					'guests'    => '2',
					'volunteer' => true,
					'visit'     => '2027-01-31T18:30',
					'web'       => 'https://example.org/me',
					'injected'  => 'not in the form',
				),
			)
		);
		$this->assertSame(
			array(
				array(
					'key'   => 'member',
					'label' => 'Member number',
					'value' => '1234',
				),
				array(
					'key'   => 'shirt',
					'label' => 'T-shirt',
					'value' => 'Large',
				),
				array(
					'key'   => 'guests',
					'label' => 'Guests',
					'value' => '2',
				),
				array(
					'key'   => 'volunteer',
					'label' => 'I want to volunteer',
					'value' => 'Yes',
				),
				array(
					'key'   => 'visit',
					'label' => 'Visit',
					'value' => '2027-01-31T18:30',
				),
				array(
					'key'   => 'web',
					'label' => 'web',
					'value' => 'https://example.org/me',
				),
			),
			$donation->form_fields,
			'Fields that are not in the form are ignored; select values are stored as the label the donor saw.'
		);
		$reloaded = $this->f->store->find_donation( $donation->public_id );
		$this->assertSame( $donation->form_fields, $reloaded?->form_fields );
	}

	public function test_invalid_custom_values_are_refused(): void {
		$this->form( self::fields() );
		$cases = array(
			'field_member' => array( array( 'member' => '' ), 'Four digits, please.' ),
			'field_shirt'  => array( array( 'shirt' => 'xl' ), 'Four digits, please.' ),
			'field_guests' => array( array( 'guests' => '9' ), '' ),
			'field_visit'  => array( array( 'visit' => '2027-02-30T10:00' ), '' ),
			'field_web'    => array( array( 'web' => 'javascript:alert(1)' ), '' ),
		);
		foreach ( $cases as $error => [ $fields, $message ] ) {
			// A fresh flow each time: the rate limits would stop repeated attempts.
			$this->f = new DonationFlow();
			$this->form( self::fields() );
			$input   = $this->f->input( array( 'fields' => $fields + array( 'member' => '1234' ) ) );
			$outcome = $this->f->service->create( $input, str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
			$this->assertSame( 422, $outcome->status, $error );
			$this->assertArrayHasKey( $error, (array) ( $outcome->body['fields'] ?? array() ), $error );
			if ( 'field_member' === $error ) {
				$this->assertSame( $message, ( (array) $outcome->body['fields'] )[ $error ] );
			}
		}
		$this->f = new DonationFlow();
		$this->form( self::fields() );
		$input   = $this->f->input( array( 'fields' => array( 'member' => '12a4' ) ) );
		$outcome = $this->f->service->create( $input, str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 'Four digits, please.', ( (array) $outcome->body['fields'] )['field_member'] ?? '', 'The pattern is checked on the server.' );

		$input   = $this->f->input( array( 'fields' => 'not an object' ) );
		$outcome = $this->f->service->create( $input, str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 422, $outcome->status );
	}

	public function test_optional_core_fields_follow_the_form_not_the_request(): void {
		$this->form(
			array(
				self::b( 'amount' ),
				self::b( 'donor-name' ),
				self::b( 'email' ),
				self::b(
					'phone',
					array(
						'required'     => true,
						'errorMessage' => 'Phone, please.',
					)
				),
				self::b( 'comment', array( 'maxLength' => 10 ) ),
				self::b( 'payment-methods' ),
				self::b( 'consent' ),
			)
		);
		$outcome = $this->f->service->create( $this->f->input( array( 'message' => 'Hello world!' ) ), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 'Phone, please.', ( (array) $outcome->body['fields'] )['phone'] ?? '' );
		$this->assertArrayHasKey( 'message', (array) ( $outcome->body['fields'] ?? array() ), 'The comment block limits the length.' );

		$this->f->with_stripe();
		$donation = $this->f->stripe_donation(
			array(
				'phone'           => '+420 777 123 456',
				'message'         => 'Hi',
				'anonymous'       => true,
				'dedication_type' => 'in_memory',
				'dedication_name' => 'Someone',
				'cover_fees'      => true,
			)
		);
		$this->assertSame( 'Hi', $donation->message );
		$this->assertFalse( $donation->is_anonymous, 'No anonymous block: the flag is ignored.' );
		$this->assertSame( '', $donation->dedication_name, 'No dedication block: nothing is stored.' );
		$this->assertSame( 0, $donation->fee_covered_amount, 'No cover-fees block: no fee.' );
	}

	public function test_default_form_follows_the_old_campaign_settings(): void {
		$campaign = $this->f->campaigns->add(
			8,
			array(
				'allow_message'    => false,
				'allow_anonymous'  => false,
				'allow_dedication' => true,
			)
		);
		$form     = $campaign->form();
		$this->assertFalse( $form->has( 'comment' ) );
		$this->assertFalse( $form->has( 'anonymous' ) );
		$this->assertTrue( $form->has( 'dedication' ) );
		$this->assertEquals( FormDefaults::for_campaign( $campaign )->to_array(), $form->to_array() );
	}
}
