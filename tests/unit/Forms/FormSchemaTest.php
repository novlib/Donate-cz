<?php
/**
 * Form schema of the builder (M12 F7): spec 23.1 XSS / injection through
 * block attributes written by a campaign editor.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Forms;

use DonateCZ\Domain\Campaign;
use DonateCZ\Forms\FormBlock;
use DonateCZ\Forms\FormDefaults;
use DonateCZ\Forms\FormFields;
use DonateCZ\Forms\FormSchema;
use DonateCZ\Tests\Support\WpTestCase;

final class FormSchemaTest extends WpTestCase {

	/**
	 * Parsed form block with inner blocks.
	 *
	 * @param list<array{0: string, 1?: array<string, mixed>}> $inner Inner blocks: type and attributes.
	 * @param array<string, mixed>                             $attrs Wrapper attributes.
	 * @return list<array<string, mixed>>
	 */
	private static function parsed( array $inner, array $attrs = array() ): array {
		return array(
			array(
				'blockName'   => 'core/paragraph',
				'attrs'       => array(),
				'innerBlocks' => array(),
			),
			array(
				'blockName'   => 'dcz-form/form',
				'attrs'       => $attrs,
				'innerBlocks' => array_map(
					static fn( array $b ): array => array(
						'blockName'   => str_contains( $b[0], '/' ) ? $b[0] : 'dcz-form/' . $b[0],
						'attrs'       => $b[1] ?? array(),
						'innerBlocks' => array(),
					),
					$inner
				),
			),
		);
	}

	/**
	 * Types in order.
	 *
	 * @param FormSchema $form Form.
	 * @return list<string>
	 */
	private static function types( FormSchema $form ): array {
		return array_map( static fn( FormBlock $b ): string => $b->type, $form->blocks() );
	}

	public function test_content_without_a_form_block_has_no_schema(): void {
		$this->assertNull( FormSchema::from_blocks( parse_blocks( '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' ) ) );
		$this->assertNull( FormSchema::from_array( 'nonsense' ) );
		$this->assertNull( FormSchema::from_array( array( 'blocks' => 'x' ) ) );
	}

	public function test_default_form_round_trips_through_block_markup(): void {
		$campaign = new Campaign(
			Campaign::sanitize(
				array(
					'allow_anonymous'  => false,
					'allow_message'    => true,
					'allow_dedication' => true,
				)
			)
		);
		$form     = FormDefaults::for_campaign( $campaign );
		$this->assertSame(
			array( 'amount', 'page-break', 'donor-name', 'email', 'phone', 'tax-receipt', 'comment', 'dedication', 'page-break', 'payment-methods', 'cover-fees', 'consent', 'marketing', 'donate-button' ),
			self::types( $form )
		);
		$markup = FormDefaults::markup( $form );
		$this->assertStringStartsWith( "<!-- wp:dcz-form/form {\"lock\":{\"move\":true,\"remove\":true}} -->\n<!-- wp:dcz-form/amount {\"lock\":{\"remove\":true}} /-->\n<!-- wp:dcz-form/page-break /-->\n", $markup );
		$this->assertEquals( $form->to_array(), FormSchema::from_blocks( parse_blocks( $markup ) )?->to_array() );

		// Attributes are escaped like serialize_block_attributes(): they cannot end the comment.
		$custom = FormSchema::of(
			array(
				new FormBlock(
					'text',
					array(
						'fieldKey' => 'note',
						'label'    => 'A -- B > & "q"',
					)
				),
			)
		);
		$markup = FormDefaults::markup( $custom );
		$this->assertStringNotContainsString( 'A -- B', $markup );
		$this->assertStringNotContainsString( 'B >', $markup );
		$this->assertSame( 'A -- B > & "q"', FormSchema::from_blocks( parse_blocks( $markup ) )?->first( 'text' )?->text( 'label' ) );
	}

	public function test_required_blocks_are_added_duplicates_dropped_and_the_button_comes_last(): void {
		$form = FormSchema::from_blocks(
			self::parsed(
				array(
					array( 'donate-button', array( 'text' => 'Give' ) ),
					array( 'email' ),
					array( 'email', array( 'label' => 'Second e-mail' ) ),
					array( 'core/paragraph' ),
					array( 'unknown-block' ),
					array( 'form' ),
					array( 'page-break' ),
				)
			)
		);
		$this->assertNotNull( $form );
		$this->assertSame( array( 'email', 'page-break', 'amount', 'donor-name', 'payment-methods', 'consent', 'donate-button' ), self::types( $form ), 'Missing blocks are added at the end.' );
		$this->assertSame( '', $form->first( 'email' )?->text( 'label' ), 'The first e-mail block wins.' );
		$this->assertSame( 'Give', $form->first( 'donate-button' )?->text( 'text' ) );
		$this->assertCount( 2, $form->steps() );

		$alone = FormSchema::from_blocks( self::parsed( array( array( 'amount' ), array( 'donor-name' ), array( 'email' ), array( 'payment-methods' ), array( 'consent' ), array( 'page-break' ), array( 'donate-button' ) ) ) );
		$this->assertCount( 1, $alone?->steps() ?? array(), 'A page break before the button would leave it alone in a step.' );
	}

	public function test_steps_split_at_page_breaks(): void {
		$form = FormSchema::from_blocks(
			self::parsed(
				array(
					array( 'page-break', array( 'label' => 'Ignored' ) ),
					array( 'amount' ),
					array( 'page-break', array( 'label' => 'You' ) ),
					array( 'page-break' ),
					array( 'donor-name' ),
					array( 'email' ),
				),
				array( 'firstLabel' => 'Gift' )
			)
		);
		$this->assertNotNull( $form );
		$steps = $form->steps();
		$this->assertCount( 2, $steps, 'Empty steps are dropped.' );
		$this->assertSame( 'Gift', $form->wrapper( 'firstLabel' ) );
		$this->assertSame( '', $steps[1]['break']?->text( 'label' ), 'The page break right before the step opens it.' );
		$this->assertSame( array( 'donor-name', 'email', 'payment-methods', 'consent', 'donate-button' ), array_map( static fn( FormBlock $b ): string => $b->type, $steps[1]['blocks'] ) );
	}

	public function test_custom_fields_get_unique_keys(): void {
		$form = FormSchema::from_blocks(
			self::parsed(
				array(
					array( 'text', array( 'label' => 'Číslo členství' ) ),
					array( 'text', array( 'label' => 'Číslo členství' ) ),
					array( 'checkbox', array( 'fieldKey' => 'Newsletter!!' ) ),
					array( 'select', array( 'label' => '123' ) ),
					array( 'number' ),
				)
			)
		);
		$this->assertNotNull( $form );
		$this->assertSame( array( 'cislo_clenstvi', 'cislo_clenstvi_2', 'newsletter', 'field_123', 'field' ), array_map( static fn( FormBlock $b ): string => $b->key(), $form->custom_fields() ) );

		$many = array();
		for ( $i = 0; $i < FormFields::MAX_CUSTOM + 5; $i++ ) {
			$many[] = array( 'text', array( 'label' => 'Field ' . $i ) );
		}
		$this->assertCount( FormFields::MAX_CUSTOM, FormSchema::from_blocks( self::parsed( $many ) )?->custom_fields() ?? array() );
	}

	public function test_attributes_are_sanitized(): void {
		$form = FormSchema::from_blocks(
			self::parsed(
				array(
					array(
						'text',
						array(
							'label'       => '<script>alert(1)</script>Name',
							'placeholder' => "a\x00b",
							'required'    => 'yes please',
							'width'       => 33,
							'maxLength'   => 999999,
							'pattern'     => '[0-9]{3',
							'className'   => 'ok "><x bad-class 9',
							'customCss'   => 'color: red; } body { display:none } </style><script>x</script> background: url(javascript:alert(1)); @import "x"; \\41',
							'onclick'     => 'alert(1)',
						),
					),
					array(
						'textarea',
						array(
							'pattern' => '\\d{3}-[A-Z]+',
						),
					),
					array( 'html', array( 'content' => '<p onclick="x()">Hi</p><script>alert(1)</script>' ) ),
					array( 'heading', array( 'level' => 9 ) ),
					array( 'image', array( 'url' => 'javascript:alert(1)' ) ),
					array(
						'select',
						array(
							'options' => array(
								array(
									'label' => 'One',
									'value' => '1',
								),
								'Two',
								array( 'label' => '' ),
								array(
									'label' => 'Again',
									'value' => '1',
								),
							),
						),
					),
					array( 'date', array( 'mode' => 'week' ) ),
				)
			)
		);
		$this->assertNotNull( $form );
		$text = $form->first( 'text' );
		$this->assertNotNull( $text );
		$this->assertStringNotContainsString( '<', $text->text( 'label' ) );
		$this->assertStringEndsWith( 'Name', $text->text( 'label' ) );
		$this->assertSame( 'ab', $text->text( 'placeholder' ) );
		$this->assertFalse( $text->attr( 'required' ), 'Only true, 1 and "1" mean required.' );
		$this->assertNull( $text->attr( 'width' ), 'Only 100, 75, 50 and 25.' );
		$this->assertSame( 5000, $text->attr( 'maxLength' ) );
		$this->assertNull( $text->attr( 'pattern' ), 'A pattern that does not compile is dropped.' );
		$this->assertSame( 'ok x bad-class 9', $text->text( 'className' ) );
		$this->assertNull( $text->attr( 'onclick' ), 'Unknown attributes are dropped.' );
		$css = $text->text( 'customCss' );
		foreach ( array( '{', '}', '<', '>', 'url(', '@', '\\', 'javascript:' ) as $bad ) {
			$this->assertStringNotContainsString( $bad, $css, $bad );
		}
		$this->assertStringContainsString( 'color: red;', $css );

		$this->assertSame( '\\d{3}-[A-Z]+', $form->first( 'textarea' )?->text( 'pattern' ) );
		$html = $form->first( 'html' )?->text( 'content' ) ?? '';
		$this->assertStringNotContainsString( 'script', $html );
		$this->assertStringNotContainsString( 'onclick', $html );
		$this->assertSame( 4, $form->first( 'heading' )?->attr( 'level' ) );
		$this->assertSame( '', $form->first( 'image' )?->text( 'url' ) );
		$this->assertSame(
			array(
				array(
					'label' => 'One',
					'value' => '1',
				),
				array(
					'label' => 'Two',
					'value' => 'Two',
				),
			),
			$form->first( 'select' )?->attr( 'options' )
		);
		$this->assertNull( $form->first( 'date' )?->attr( 'mode' ) );
	}

	public function test_stored_form_is_sanitized_again(): void {
		$form = FormSchema::from_array(
			array(
				'attrs'  => array( 'firstLabel' => '<b>Gift</b>' ),
				'blocks' => array(
					array(
						'type'  => 'text',
						'attrs' => array( 'label' => '<i>x</i>' ),
					),
					array( 'type' => 'evil' ),
					'not a block',
				),
			)
		);
		$this->assertNotNull( $form );
		$this->assertSame( 'Gift', $form->wrapper( 'firstLabel' ) );
		$this->assertSame( 'x', $form->first( 'text' )?->text( 'label' ) );
		$this->assertSame( array( 'text', 'amount', 'donor-name', 'email', 'payment-methods', 'consent', 'donate-button' ), self::types( $form ) );
	}

	public function test_pattern_match(): void {
		$this->assertTrue( FormFields::match( '[0-9]{3}', '123' ) );
		$this->assertFalse( FormFields::match( '[0-9]{3}', '1234' ), 'The whole value must match.' );
		$this->assertFalse( FormFields::match( 'a/b', 'a/c' ) );
		$this->assertTrue( FormFields::match( 'a/b', 'a/b' ), 'Slashes need no escaping.' );
		$this->assertNull( FormFields::match( '(', 'x' ) );
	}
}
