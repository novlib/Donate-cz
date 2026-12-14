<?php
/**
 * Block editor of the donation form (M12 F7b).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Forms;

use DonateCZ\Domain\Campaign;
use DonateCZ\Forms\FormDefaults;
use DonateCZ\Forms\FormEditor;
use DonateCZ\Forms\FormFields;
use DonateCZ\Forms\FormSchema;
use DonateCZ\Tests\Support\WpTestCase;

final class FormEditorTest extends WpTestCase {

	/**
	 * Editor context of a post.
	 *
	 * @param string $type Post type.
	 */
	private static function context( string $type ): object {
		return (object) array( 'post' => \DczWpState::add_post( 70, $type, 'draft' ) );
	}

	public function test_every_form_type_is_registered_with_its_attributes(): void {
		( new FormEditor() )->register_blocks();
		$names = array_keys( \DczWpState::$blocks );
		$this->assertSame( array_map( static fn( string $t ): string => 'dcz-form/' . $t, FormFields::types() ), $names );

		foreach ( FormEditor::definitions() as $type => $definition ) {
			$block = \DczWpState::$blocks[ 'dcz-form/' . $type ];
			$this->assertSame( '', ( $block['render_callback'] )(), 'Never rendered from the content.' );
			$this->assertFalse( $block['supports']['html'] );
			$expected = array_values( array_diff( FormFields::attribute_names( $type ), array( 'className' ) ) );
			$this->assertSame( $expected, array_keys( $block['attributes'] ), $type . ': the editor keeps exactly what the server keeps.' );
			foreach ( $definition['controls'] as $control ) {
				$this->assertContains( $control['name'], FormFields::attribute_names( $type ), $type . ' has no control for an unknown attribute.' );
			}
			if ( 'form' === $type ) {
				$this->assertNull( $block['parent'] );
				$this->assertFalse( $block['supports']['inserter'], 'The wrapper comes from the template only.' );
				$this->assertSame( FormEditor::HANDLE, $block['editor_style'] );
				continue;
			}
			$this->assertSame( array( 'dcz-form/form' ), $block['parent'], 'Fields exist only inside the form.' );
			$this->assertSame( ! in_array( $type, FormFields::CORE, true ), $block['supports']['multiple'], $type );
		}
	}

	public function test_new_campaigns_start_with_the_default_form_and_locked_required_blocks(): void {
		$template = FormDefaults::template();
		$this->assertCount( 1, $template );
		[ $name, $attrs, $inner ] = $template[0];
		$this->assertSame( 'dcz-form/form', $name );
		$this->assertSame(
			array(
				'move'   => true,
				'remove' => true,
			),
			$attrs['lock']
		);
		$locked = array();
		foreach ( $inner as [ $block, $block_attrs ] ) {
			if ( isset( $block_attrs['lock'] ) ) {
				$locked[] = substr( $block, strlen( 'dcz-form/' ) );
			}
		}
		$this->assertSame( FormFields::REQUIRED, $locked );

		// The migrated markup has the same locks, which the server ignores.
		$markup = FormDefaults::markup( FormDefaults::for_campaign() );
		$this->assertStringStartsWith( '<!-- wp:dcz-form/form {"lock":{"move":true,"remove":true}} -->', $markup );
		$this->assertStringContainsString( '<!-- wp:dcz-form/email {"lock":{"remove":true}} /-->', $markup );
		$this->assertStringContainsString( '<!-- wp:dcz-form/phone /-->', $markup );
		$this->assertEquals( FormDefaults::for_campaign()->to_array(), FormSchema::from_blocks( parse_blocks( $markup ) )?->to_array() );
	}

	public function test_campaign_editor_offers_only_form_blocks_in_own_categories(): void {
		$campaign = self::context( Campaign::POST_TYPE );
		$page     = self::context( 'page' );

		$allowed = FormEditor::allowed_blocks( true, $campaign );
		$this->assertIsArray( $allowed );
		$this->assertContains( 'dcz-form/text', $allowed );
		$this->assertNotContains( 'core/paragraph', $allowed );
		$this->assertTrue( FormEditor::allowed_blocks( true, $page ), 'Other editors are not changed.' );
		$this->assertSame( array( 'core/paragraph' ), FormEditor::allowed_blocks( array( 'core/paragraph' ), $page ) );

		$categories = FormEditor::categories( array( array( 'slug' => 'text' ) ), $campaign );
		$this->assertSame( array( 'dcz-form', 'dcz-form-custom', 'dcz-form-content', 'text' ), array_column( $categories, 'slug' ) );
		$this->assertSame( array( array( 'slug' => 'text' ) ), FormEditor::categories( array( array( 'slug' => 'text' ) ), $page ) );
		$this->assertSame( array( array( 'slug' => 'text' ) ), FormEditor::categories( array( array( 'slug' => 'text' ) ), null ) );
	}

	public function test_editor_script_loads_only_for_campaigns(): void {
		$editor = new FormEditor();
		$editor->enqueue();
		\DczWpState::$screen = (object) array( 'post_type' => 'page' );
		$editor->enqueue();
		$this->assertSame( array(), \DczWpState::$enqueued );

		\DczWpState::$screen = (object) array( 'post_type' => Campaign::POST_TYPE );
		$editor->enqueue();
		$this->assertSame( array( 'script:' . FormEditor::HANDLE ), \DczWpState::$enqueued );
		$inline = implode( '', \DczWpState::$inline_scripts[ FormEditor::HANDLE ] ?? array() );
		$this->assertStringStartsWith( 'window.dczFormBuilder = {', $inline );
		$this->assertStringNotContainsString( '</script', $inline, 'Texts cannot end the script element.' );
		$config = json_decode( substr( $inline, strlen( 'window.dczFormBuilder = ' ), -1 ), true );
		$this->assertIsArray( $config );
		$this->assertSame( 'dcz-form/', $config['namespace'] );
		$this->assertSame( FormFields::types(), array_keys( $config['blocks'] ) );
	}

	public function test_editor_lists_the_active_payment_methods(): void {
		\DczWpState::$screen = (object) array( 'post_type' => Campaign::POST_TYPE );
		( new FormEditor( static fn(): array => array( 'card' => 'Card <b>' ) ) )->enqueue();
		$inline = implode( '', \DczWpState::$inline_scripts[ FormEditor::HANDLE ] ?? array() );
		$config = json_decode( substr( $inline, strlen( 'window.dczFormBuilder = ' ), -1 ), true );
		$this->assertIsArray( $config );
		$this->assertSame( array( 'card' => 'Card <b>' ), $config['methods'], 'Shown as text by the editor.' );
		$this->assertStringNotContainsString( '<b>', $inline, 'Escaped inside the script element.' );

		$controls = array_column( FormEditor::definitions()['payment-methods']['controls'], 'control', 'name' );
		$this->assertSame( 'methods', $controls['methods'] );
		$this->assertSame( 'number', $controls['stopAfter'] );
		$amount = array_column( FormEditor::definitions()['amount']['controls'], 'control', 'name' );
		$this->assertSame( 'amounts', $amount['amounts'] );
		$this->assertSame( 'text', array_column( FormEditor::definitions()['number']['controls'], 'control', 'name' )['min'], 'Decimal limits of a Number field stay text.' );
	}

	public function test_editor_files_exist_and_are_built(): void {
		$root = dirname( __DIR__, 3 );
		foreach ( array( 'assets/js/form-builder.js', 'assets/js/form-builder.min.js', 'assets/css/form-builder.css', 'assets/css/form-builder.min.css' ) as $file ) {
			$this->assertFileExists( $root . '/' . $file );
		}
		$source = (string) file_get_contents( $root . '/assets/js/form-builder.js' );
		$this->assertStringNotContainsString( 'dangerouslySetInnerHTML', $source, 'The editor never renders stored HTML.' );
		$this->assertStringNotContainsString( 'RawHTML', $source );
	}
}
