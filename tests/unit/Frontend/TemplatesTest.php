<?php
/**
 * Overridable templates and their hooks (M8, spec 12.5).
 *
 * Threat model rows (spec 23.1): path traversal / local file inclusion
 * through template names and the path filter, XSS in shipped templates
 * (covered with the shortcodes in CampaignShortcodesTest), leaking output
 * buffers when a theme template fails.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Frontend;

use DonateCZ\Frontend\Templates;
use DonateCZ\Tests\Support\WpTestCase;

final class TemplatesTest extends WpTestCase {

	private string $theme = '';

	protected function setUp(): void {
		parent::setUp();
		$this->theme = sys_get_temp_dir() . '/dcz-theme-' . bin2hex( random_bytes( 6 ) );
		mkdir( $this->theme . '/donate-cz', 0777, true );
	}

	protected function tearDown(): void {
		foreach ( (array) glob( $this->theme . '/donate-cz/*' ) as $file ) {
			unlink( (string) $file );
		}
		rmdir( $this->theme . '/donate-cz' );
		rmdir( $this->theme );
		parent::tearDown();
	}

	private function templates(): Templates {
		return new Templates( dirname( __DIR__, 3 ) . '/templates', fn(): array => array( $this->theme ) );
	}

	/**
	 * Writes a theme template.
	 *
	 * @param string $name Name.
	 * @param string $php  Content.
	 */
	private function theme_file( string $name, string $php ): void {
		file_put_contents( $this->theme . '/donate-cz/' . $name . '.php', $php );
	}

	/**
	 * Arguments of the thank-you template.
	 *
	 * @return array<string, string>
	 */
	private function thankyou_args(): array {
		return array(
			'classes' => 'dcz-root dcz-thankyou',
			'api'     => 'https://example.org/wp-json/donate-cz/v1/',
			'config'  => '{"a":"<b>"}',
			'message' => 'Thanks <script>',
		);
	}

	public function test_plugin_template_is_used_and_escapes_its_values(): void {
		$html = $this->templates()->render( 'thankyou', $this->thankyou_args() );
		$this->assertStringStartsWith( '<div class="dcz-root dcz-thankyou" data-dcz-thankyou', $html );
		$this->assertStringContainsString( 'Thanks &lt;script&gt;', $html );
		$this->assertStringContainsString( 'data-dcz-config="{&quot;a&quot;:&quot;&lt;b&gt;&quot;}"', $html );
	}

	public function test_theme_copy_overrides_the_plugin_template(): void {
		$this->theme_file( 'thankyou', '<?php echo "THEME:" . esc_html( $args["message"] );' );
		$this->assertSame( 'THEME:Thanks &lt;script&gt;', $this->templates()->render( 'thankyou', $this->thankyou_args() ) );
	}

	public function test_template_sees_only_its_arguments(): void {
		$this->theme_file( 'thankyou', '<?php echo esc_html( implode( ",", array_keys( get_defined_vars() ) ) );' );
		$this->assertSame( 'dcz_template_file,args', $this->templates()->render( 'thankyou', $this->thankyou_args() ) );
	}

	public function test_names_cannot_leave_the_template_folders(): void {
		$t = $this->templates();
		foreach ( array( '../donate-cz', '../../wp-config', 'donors/../thankyou', 'Thankyou', 'thank you', 'thankyou.php', "thankyou\0", '' ) as $name ) {
			$this->assertSame( '', $t->locate( $name ), $name );
		}
		$this->assertStringEndsWith( 'templates/donors.php', str_replace( '\\', '/', $t->locate( 'donors' ) ) );
	}

	public function test_path_filter_can_only_point_to_an_existing_file(): void {
		$this->theme_file( 'other', '<?php echo "OTHER";' );
		add_filter( 'dcz_template_path', fn(): string => $this->theme . '/donate-cz/missing.php' );
		$this->assertSame( '', $this->templates()->locate( 'thankyou' ) );

		\DczWpState::$filters = array();
		add_filter( 'dcz_template_path', fn(): string => $this->theme . '/donate-cz/other.php' );
		$this->assertSame( 'OTHER', $this->templates()->render( 'thankyou', $this->thankyou_args() ) );
	}

	public function test_filters_and_actions_wrap_every_output(): void {
		add_action(
			'dcz_template_before_campaign_card',
			static function ( array $args ): void {
				echo '<p>before ' . esc_html( (string) $args['n'] ) . '</p>';
			}
		);
		add_action(
			'dcz_template_after_campaign_card',
			static function (): void {
				echo '<p>after</p>';
			}
		);
		$this->assertSame( '<p>before 1</p>X<p>after</p>', Templates::wrap( 'campaign-card', 'X', array( 'n' => 1 ) ) );

		add_filter( 'dcz_template_campaign_card', static fn( string $html, array $args ): string => strtoupper( $html ) . $args['n'], 10, 2 );
		$this->assertSame( '<P>BEFORE 1</P>X<P>AFTER</P>1', Templates::wrap( 'campaign-card', 'X', array( 'n' => 1 ) ) );
	}

	public function test_failing_theme_template_does_not_leave_output_buffers_open(): void {
		$this->theme_file( 'thankyou', '<?php ob_start(); echo "partial"; throw new RuntimeException( "broken" );' );
		$level = ob_get_level();
		try {
			$this->templates()->render( 'thankyou', $this->thankyou_args() );
			$this->fail( 'Expected the exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'broken', $e->getMessage() );
		}
		$this->assertSame( $level, ob_get_level() );
	}

	public function test_every_shipped_template_has_the_guard_and_a_version(): void {
		foreach ( (array) glob( dirname( __DIR__, 3 ) . '/templates/*.php' ) as $file ) {
			$code = (string) file_get_contents( (string) $file );
			$this->assertTrue( str_contains( $code, "defined( 'ABSPATH' ) || exit;" ) || str_contains( $code, 'Silence is golden' ), (string) $file );
			$this->assertStringNotContainsString( 'extract(', $code, (string) $file );
			if ( ! str_ends_with( (string) $file, 'index.php' ) ) {
				$this->assertMatchesRegularExpression( '/^ \* @version \d+\.\d+\.\d+$/m', $code, 'Version for OPEN-QUESTIONS 123: ' . $file );
			}
		}
	}
}
