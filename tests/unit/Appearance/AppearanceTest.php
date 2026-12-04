<?php
/**
 * Appearance presets, their CSS and the admin page (M8, spec 13.2).
 *
 * Threat model rows (spec 23.1): XSS and CSS injection through preset
 * values, names, the theme attribute and custom CSS (nothing may close the
 * style element or load code); CSRF and privilege escalation on the
 * appearance page and its preview (nonce, capability; custom CSS only for
 * users with edit_css).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Appearance;

use DonateCZ\Admin\AppearancePage;
use DonateCZ\Appearance\Appearance;
use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Core\AuditLog;
use DonateCZ\Core\Capabilities;
use DonateCZ\Domain\Mode;
use DonateCZ\Frontend\Assets;
use DonateCZ\Frontend\FormRenderer;
use DonateCZ\Frontend\Preview;
use DonateCZ\Frontend\ProgressRenderer;
use DonateCZ\Frontend\Shortcodes;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\MemoryTableWriter;
use DonateCZ\Tests\Support\WpTestCase;

final class AppearanceTest extends WpTestCase {

	private const API = 'https://example.org/wp-json/donate-cz/v1/';
	private const XSS = '"></style><script>alert(1)</script>';

	private DonationFlow $f;
	private Appearance $look;

	protected function setUp(): void {
		parent::setUp();
		$this->f    = new DonationFlow();
		$this->look = new Appearance( $this->f->options );
	}

	private function page(): AppearancePage {
		return new AppearancePage( $this->look, $this->f->settings, $this->f->campaigns, new AuditLog( new MemoryTableWriter(), static fn(): int => 1, static fn(): string => '' ) );
	}

	private function shortcodes(): Shortcodes {
		$progress = new ProgressRenderer( new ProgressService( $this->f->store, Mode::Test ), self::API, $this->look );
		$form     = new FormRenderer( $this->f->settings, $this->f->routing, $this->f->gateways, $progress, self::API, static fn(): bool => Preview::is_active(), false, $this->look );
		return new Shortcodes( $this->f->settings, $this->f->campaigns, $form, $progress, new Assets( $this->f->settings, fn(): string => $this->look->css() ), static fn(): int => DonationFlow::NOW );
	}

	public function test_defaults_exist_and_compile_to_css_variables(): void {
		$all = $this->look->all();
		$this->assertSame( array( Appearance::DEFAULT_ID ), array_keys( $all['presets'] ) );
		$css = $this->look->css();
		$this->assertStringStartsWith( '.dcz-root{--dcz-color-primary:#0b5cad;', $css );
		$this->assertStringContainsString( '--dcz-radius:8px;', $css );
		$this->assertStringContainsString( '--dcz-max-width:40rem;', $css );
		$this->assertStringContainsString( '--dcz-font-family:inherit;', $css );
		$this->assertStringContainsString( '.dcz-dark .dcz-root,.dcz-root.dcz-dark{--dcz-color-bg:#1d2327;', $css );
		$this->assertStringNotContainsString( 'prefers-color-scheme', $css, 'Automatic dark mode is opt-in.' );
	}

	public function test_preset_values_cannot_inject_css_or_markup(): void {
		$clean = Appearance::sanitize_preset(
			array(
				'name'            => '<b>Bad</b>' . self::XSS,
				'primary'         => 'red;}body{display:none',
				'text'            => '#123456</style>',
				'border'          => 'url(javascript:alert(1))',
				'radius'          => '9999',
				'font_size'       => '-5',
				'form_width'      => '12;}',
				'progress_height' => '1',
				'font_family'     => 'Arial;}body{display:none}',
				'shadow'          => '0 0 0 red;}',
				'amount_style'    => 'tiles dcz-x',
				'spacing'         => array( 'compact' ),
			)
		);
		$this->assertSame( '#0b5cad', $clean['primary'] );
		$this->assertSame( '#1d2327', $clean['text'] );
		$this->assertSame( '#8c8f94', $clean['border'] );
		$this->assertSame( 32, $clean['radius'] );
		$this->assertSame( 12, $clean['font_size'] );
		$this->assertSame( 40, $clean['form_width'], 'Not a number: the default.' );
		$this->assertSame( 'inherit', $clean['font_family'] );
		$this->assertSame( 4, $clean['progress_height'] );
		$this->assertSame( 'none', $clean['shadow'] );
		$this->assertSame( 'tiles', $clean['amount_style'] );
		$this->assertSame( 'normal', $clean['spacing'] );
		$this->assertStringNotContainsString( '<', (string) $clean['name'] );

		$css = Appearance::preset_css( 'x', $clean );
		foreach ( array( '<', 'javascript', 'display:none', 'url(' ) as $bad ) {
			$this->assertStringNotContainsString( $bad, $css );
		}
	}

	public function test_font_stacks_allow_names_but_nothing_that_ends_the_declaration(): void {
		$this->assertSame( 'Georgia, "Times New Roman", serif', Appearance::font( 'Georgia, "Times New Roman", serif' ) );
		$this->assertSame( 'Šumava Sans', Appearance::font( 'Šumava Sans' ) );
		foreach ( array( 'Arial;', 'Arial}', 'a{', '"unclosed', 'x\\66', 'Arial</style>', 'a/**/b', str_repeat( 'a', 121 ) ) as $bad ) {
			$this->assertSame( 'inherit', Appearance::font( $bad ), $bad );
		}
	}

	public function test_custom_css_cannot_close_the_style_element_or_load_code(): void {
		$this->look->save(
			array(
				'custom_css' => ".dcz-root > .dcz-card { color: red }\n</style><script>alert(1)</script>"
					. "\n@import url(https://evil.example/x.css);\n.a { width: expression(alert(1)); background: url(javascript:alert(1)); behavior: url(x.htc); -moz-binding: url(x) }",
			)
		);
		$css = $this->look->css();
		$this->assertStringContainsString( '.dcz-root > .dcz-card { color: red }', $css, 'The child combinator stays.' );
		$this->assertStringNotContainsString( '<', $css );
		foreach ( array( '@import', 'expression(', 'javascript:', 'behavior:', '-moz-binding' ) as $bad ) {
			$this->assertStringNotContainsString( $bad, $css );
		}
		$this->assertLessThanOrEqual( Appearance::MAX_CSS, strlen( Appearance::sanitize_css( str_repeat( 'a', Appearance::MAX_CSS + 50 ) ) ) );
	}

	public function test_custom_css_written_around_the_page_is_cleaned_when_printed(): void {
		// Stored directly (another plugin, a database import), not through save().
		$this->f->options->set(
			Appearance::OPTION,
			array(
				'presets'    => array( 'default' => array( 'name' => '</style><b>' ) ),
				'custom_css' => '.a{}</style><script>alert(1)</script><style>.b>.c{color:red}',
			)
		);
		$css = ( new Appearance( $this->f->options ) )->css();
		$this->assertStringNotContainsString( '<', $css );
		$this->assertStringNotContainsString( '</style', strtolower( $css ) );
		$this->assertStringContainsString( '.b>.c{color:red}', $css );
	}

	public function test_presets_are_scoped_and_limited(): void {
		$presets = array( 'default' => array( 'primary' => '#000000' ) );
		for ( $i = 0; $i < 30; $i++ ) {
			$presets[ 'Preset ' . $i ] = array( 'primary' => '#ff0000' );
		}
		$presets['"><b'] = array();
		$this->look->save( array( 'presets' => $presets ) );
		$all = $this->look->all();
		$this->assertCount( Appearance::MAX_PRESETS, $all['presets'] );
		$this->assertSame( 'Default', $all['presets']['default']['name'] );
		$this->assertArrayHasKey( 'preset-0', $all['presets'] );
		foreach ( array_keys( $all['presets'] ) as $id ) {
			$this->assertMatchesRegularExpression( '/^[a-z0-9-]{1,32}$/D', (string) $id );
		}
		$css = $this->look->css();
		$this->assertStringContainsString( '.dcz-root{--dcz-color-primary:#000000;', $css );
		$this->assertStringContainsString( '.dcz-root.dcz-theme-preset-0{--dcz-color-primary:#ff0000;', $css );
	}

	public function test_automatic_dark_mode_uses_the_media_query(): void {
		$css = Appearance::preset_css(
			'night',
			Appearance::sanitize_preset(
				array(
					'dark_mode'       => 'auto',
					'dark_background' => '#000000',
				)
			)
		);
		$this->assertStringContainsString( '@media (prefers-color-scheme:dark){.dcz-root.dcz-theme-night{--dcz-color-bg:#000000;', $css );
		$this->assertStringContainsString( '.dcz-dark .dcz-root.dcz-theme-night,.dcz-root.dcz-theme-night.dcz-dark{', $css );
	}

	public function test_theme_attribute_selects_the_preset_classes(): void {
		$this->look->save(
			array(
				'presets' => array(
					'compact' => array(
						'name'               => 'Compact',
						'amount_style'       => 'pills',
						'steps_style'        => 'none',
						'spacing'            => 'compact',
						'button_style'       => 'outline',
						'progress_animation' => '0',
					),
				),
			)
		);
		$this->assertSame( 'dcz-theme-compact dcz-v-noanim dcz-v-buttons-outline dcz-v-amounts-pills dcz-v-steps-none dcz-v-spacing-compact', $this->look->classes( 'compact' ) );
		$this->assertSame( '', $this->look->classes( 'missing' ), 'Unknown presets use the default one.' );
		$this->assertSame( '', $this->look->classes( Appearance::DEFAULT_ID ) );

		$sc   = $this->shortcodes();
		$html = $sc->form(
			array(
				'id'    => '7',
				'theme' => 'compact',
			)
		);
		$this->assertMatchesRegularExpression( '/class="dcz-root dcz-form-wrap [^"]*dcz-theme-compact dcz-v-noanim[^"]*"/', $html );

		$html = $sc->form(
			array(
				'id'    => '7',
				'theme' => self::XSS,
			)
		);
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( 'dcz-theme-', $html );

		$this->assertStringContainsString(
			'dcz-theme-compact',
			$sc->button(
				array(
					'id'    => '7',
					'theme' => 'compact',
				)
			)
		);
		$this->assertStringContainsString(
			'dcz-theme-compact',
			$sc->progress(
				array(
					'id'    => '7',
					'theme' => 'compact',
				)
			)
		);
	}

	public function test_assets_print_the_preset_css_with_the_stylesheet(): void {
		$this->look->save( array( 'presets' => array( 'default' => array( 'primary' => '#112233' ) ) ) );
		( new Assets( $this->f->settings, fn(): string => $this->look->css() ) )->register_assets();
		$this->assertStringContainsString( '--dcz-color-primary:#112233;', implode( '', \DczWpState::$inline_styles[ Assets::HANDLE ] ?? array() ) );
	}

	public function test_page_form_edits_copies_and_deletes_presets(): void {
		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		$page                   = $this->page();

		$this->look->save(
			$page->sanitize(
				array(
					'preset_id' => 'default',
					'preset'    => array( 'primary' => '#222222' ),
					'new_name'  => 'Na tmavé',
				)
			)
		);
		$all = $this->look->all();
		$this->assertSame( '#0b5cad', $all['presets']['default']['primary'], 'Save as new keeps the edited preset.' );
		$this->assertSame( '#222222', $all['presets']['na-tmave']['primary'] );
		$this->assertSame( 'Na tmavé', $all['presets']['na-tmave']['name'] );

		$this->look->save(
			$page->sanitize(
				array(
					'preset_id' => 'na-tmave',
					'preset'    => array(
						'name'   => 'Dark',
						'radius' => '0',
					),
				)
			)
		);
		$this->assertSame( 0, $this->look->preset( 'na-tmave' )['radius'] );
		$this->assertSame( 'Dark', $this->look->preset( 'na-tmave' )['name'] );

		$this->look->save(
			$page->sanitize(
				array(
					'preset_id' => 'default',
					'delete'    => '1',
				)
			)
		);
		$this->assertTrue( $this->look->exists( 'default' ), 'The default preset cannot be deleted.' );
		$this->look->save(
			$page->sanitize(
				array(
					'preset_id' => 'na-tmave',
					'delete'    => '1',
				)
			)
		);
		$this->assertFalse( $this->look->exists( 'na-tmave' ) );
	}

	public function test_custom_css_changes_only_with_the_edit_css_capability(): void {
		$this->look->save( array( 'custom_css' => '.a{color:red}' ) );
		$page = $this->page();

		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		$this->look->save(
			$page->sanitize(
				array(
					'preset_id'  => 'default',
					'custom_css' => '.b{color:blue}',
				)
			)
		);
		$this->assertSame( '.a{color:red}', $this->look->all()['custom_css'] );

		\DczWpState::$user_caps = array(
			Capabilities::MANAGE_SETTINGS => true,
			AppearancePage::CSS_CAP       => true,
		);
		$this->look->save(
			$page->sanitize(
				array(
					'preset_id'  => 'default',
					'custom_css' => '.b{color:blue}',
				)
			)
		);
		$this->assertSame( '.b{color:blue}', $this->look->all()['custom_css'] );
	}

	public function test_page_and_preview_require_capability_and_nonce(): void {
		$page = $this->page();
		try {
			ob_start();
			$page->render();
			$this->fail( 'Expected wp_die().' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status );
		} finally {
			ob_end_clean();
		}

		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		try {
			$page->handle_preview();
			$this->fail( 'Expected wp_die().' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status, 'No nonce.' );
		}

		$_REQUEST['_wpnonce']   = 'valid-nonce:' . AppearancePage::PREVIEW_ACTION;
		\DczWpState::$user_caps = array( Capabilities::VIEW_DONATIONS => true );
		try {
			$page->handle_preview();
			$this->fail( 'Expected wp_die().' );
		} catch ( \DczWpDieException $e ) {
			$this->assertSame( 403, $e->status, 'No capability.' );
		}
	}

	public function test_page_escapes_preset_names_and_offers_custom_css_only_to_css_editors(): void {
		$this->look->save( array( 'presets' => array( 'evil' => array( 'name' => self::XSS ) ) ) );
		\DczWpState::$user_caps = array( Capabilities::MANAGE_SETTINGS => true );
		$_GET['preset']         = 'evil';

		ob_start();
		$this->page()->render();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringContainsString( 'name="dcz_appearance[preset_id]" value="evil"', $html );
		$this->assertStringContainsString( 'data-dcz-fields="', $html );
		$this->assertStringContainsString( '_wpnonce=valid-nonce%3A' . AppearancePage::PREVIEW_ACTION, $html );
		$this->assertStringNotContainsString( 'dcz_appearance[custom_css]', $html );

		\DczWpState::$user_caps[ AppearancePage::CSS_CAP ] = true;
		ob_start();
		$this->page()->render();
		$this->assertStringContainsString( 'dcz_appearance[custom_css]', (string) ob_get_clean() );
	}

	public function test_preview_renders_the_real_form_that_cannot_be_submitted(): void {
		$this->look->save( array( 'presets' => array( 'night' => array( 'name' => 'Night' ) ) ) );
		$this->shortcodes()->register();
		( new Assets( $this->f->settings, fn(): string => $this->look->css() ) )->register_assets();

		$html = $this->page()->preview_document( 'night' );
		$this->assertStringStartsWith( '<!DOCTYPE html>', $html );
		$this->assertStringContainsString( 'dcz-form-wrap', $html );
		$this->assertStringContainsString( 'dcz-theme-night', $html );
		$this->assertMatchesRegularExpression( '/data-dcz-submit disabled/', $html );
		$this->assertStringContainsString( 'noindex', $html );
		$this->assertStringContainsString( '.dcz-root.dcz-theme-night{', $html, 'Preset CSS is printed.' );
		$this->assertEmpty( \DczWpState::$filters['dcz_is_preview'] ?? array(), 'The preview filter is removed afterwards.' );
	}

	public function test_script_fields_match_the_server_css(): void {
		$fields = AppearancePage::script_fields();
		$this->assertSame( array_keys( Appearance::fields() ), array_keys( $fields ) );
		$this->assertSame( Appearance::css_value( 'choice', 'soft' ), $fields['shadow']['map']['soft'] );
		$this->assertSame( 'amounts', $fields['amount_style']['variant'] );
		$this->assertTrue( $fields['dark_background']['dark'] );
		foreach ( array_keys( Appearance::fields() ) as $key ) {
			$this->assertArrayHasKey( $key, AppearancePage::labels() );
		}
		foreach ( Appearance::fields() as $field ) {
			foreach ( $field['choices'] ?? array() as $choice ) {
				$this->assertArrayHasKey( $choice, AppearancePage::choice_labels() );
			}
		}
	}
}
