<?php
/**
 * The cs_CZ translation is complete and the compiled .mo is current.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit;

use DonateCZ\Dev\I18n_Catalog;
use PHPUnit\Framework\TestCase;

final class TranslationCatalogTest extends TestCase {

	private static function root(): string {
		return dirname( __DIR__, 2 );
	}

	/**
	 * @return list<string>
	 */
	private static function source_files(): array {
		$files = array( self::root() . '/donate-cz.php' );
		foreach ( array( 'includes', 'templates' ) as $dir ) {
			if ( ! is_dir( self::root() . '/' . $dir ) ) {
				continue;
			}
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::root() . '/' . $dir, \FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $file ) {
				/** @var \SplFileInfo $file */
				if ( 'php' === $file->getExtension() ) {
					$files[] = $file->getPathname();
				}
			}
		}
		return $files;
	}

	public static function setUpBeforeClass(): void {
		require_once self::root() . '/bin/src/class-i18n-catalog.php';
	}

	public function test_every_source_string_has_a_czech_translation(): void {
		$po      = I18n_Catalog::parse_po( (string) file_get_contents( self::root() . '/languages/donate-cz-cs_CZ.po' ) );
		$strings = I18n_Catalog::extract( self::source_files(), self::root() );
		$this->assertNotEmpty( $strings );

		$missing = array();
		foreach ( $strings as $key => $entry ) {
			$translations = $po[ $key ]['msgstr'] ?? array();
			$expected     = null === $entry['plural'] ? 1 : 3;
			if ( count( array_filter( $translations, static fn( string $s ): bool => '' !== $s ) ) < $expected ) {
				$missing[] = $entry['msgid'] . ' (' . $entry['refs'][0] . ')';
			}
		}
		$this->assertSame( array(), $missing, "Run: php bin/i18n.php missing\n" );
	}

	public function test_placeholders_are_kept_in_translations(): void {
		$po = I18n_Catalog::parse_po( (string) file_get_contents( self::root() . '/languages/donate-cz-cs_CZ.po' ) );
		foreach ( $po as $entry ) {
			if ( '' === $entry['msgid'] ) {
				continue;
			}
			preg_match_all( '/%(?:\d+\$)?[sd]/', $entry['msgid'], $source );
			foreach ( $entry['msgstr'] as $translation ) {
				preg_match_all( '/%(?:\d+\$)?[sd]/', $translation, $target );
				$this->assertEqualsCanonicalizing( array_unique( $source[0] ), array_unique( $target[0] ), $entry['msgid'] );
			}
		}
	}

	public function test_czech_plural_forms_header(): void {
		$po = I18n_Catalog::parse_po( (string) file_get_contents( self::root() . '/languages/donate-cz-cs_CZ.po' ) );
		$this->assertStringContainsString( 'nplurals=3; plural=(n==1) ? 0 : (n>=2 && n<=4) ? 1 : 2;', $po['']['msgstr'][0] );
	}

	public function test_compiled_mo_is_up_to_date(): void {
		$po       = I18n_Catalog::parse_po( (string) file_get_contents( self::root() . '/languages/donate-cz-cs_CZ.po' ) );
		$expected = I18n_Catalog::compile_mo( $po );
		$this->assertFileExists( self::root() . '/languages/donate-cz-cs_CZ.mo' );
		$this->assertSame( $expected, file_get_contents( self::root() . '/languages/donate-cz-cs_CZ.mo' ), 'Run: php bin/i18n.php compile' );
	}

	public function test_mo_format_is_readable(): void {
		$mo     = I18n_Catalog::compile_mo(
			array(
				''      => array(
					'msgid'   => '',
					'plural'  => null,
					'context' => null,
					'msgstr'  => array( "Language: cs_CZ\n" ),
				),
				'Hello' => array(
					'msgid'   => 'Hello',
					'plural'  => null,
					'context' => null,
					'msgstr'  => array( 'Ahoj' ),
				),
			)
		);
		$header = unpack( 'Vmagic/Vrev/Vcount/Vorig/Vtrans', $mo );
		$this->assertIsArray( $header );
		$this->assertSame( 0x950412de, $header['magic'] );
		$this->assertSame( 2, $header['count'] );
		$this->assertStringContainsString( "Hello\0", $mo );
		$this->assertStringContainsString( "Ahoj\0", $mo );
	}

	public function test_extractor_handles_context_plural_and_other_domains(): void {
		$file = tempnam( sys_get_temp_dir(), 'dcz' );
		file_put_contents(
			(string) $file,
			"<?php\n__( 'One', 'donate-cz' );\n_x( 'Post', 'verb', 'donate-cz' );\n_n( '%d gift', '%d gifts', \$n, 'donate-cz' );\n__( 'Core', 'default' );\n\$x->__( 'Method', 'donate-cz' );\n__( \$dynamic, 'donate-cz' );\n"
		);
		$found = I18n_Catalog::extract( array( (string) $file ) );
		unlink( (string) $file );

		$this->assertArrayHasKey( 'One', $found );
		$this->assertArrayHasKey( "verb\x04Post", $found );
		$this->assertSame( '%d gifts', $found['%d gift']['plural'] );
		$this->assertArrayNotHasKey( 'Core', $found );
		$this->assertArrayNotHasKey( 'Method', $found );
		$this->assertCount( 3, $found );
	}

	/**
	 * @return list<string>
	 */
	private static function js_files(): array {
		$files = array();
		$it    = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( self::root() . '/src/admin', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			/** @var \SplFileInfo $file */
			if ( 'js' === $file->getExtension() ) {
				$files[] = $file->getPathname();
			}
		}
		sort( $files );
		return $files;
	}

	public function test_every_admin_app_string_has_a_czech_translation_in_the_json(): void {
		$strings = I18n_Catalog::extract_js( self::js_files(), self::root() );
		$this->assertGreaterThan( 30, count( $strings ) );
		$po   = I18n_Catalog::parse_po( (string) file_get_contents( self::root() . '/languages/donate-cz-cs_CZ.po' ) );
		$json = self::root() . '/languages/donate-cz-cs_CZ-' . I18n_Catalog::SCRIPT_HANDLE . '.json';
		$this->assertFileExists( $json );
		$this->assertSame( I18n_Catalog::compile_json( $po, array_keys( $strings ), 'cs_CZ' ), file_get_contents( $json ), 'Run: php bin/i18n.php compile' );

		$data = json_decode( (string) file_get_contents( $json ), true );
		$this->assertIsArray( $data );
		$messages = $data['locale_data']['messages'];
		foreach ( $strings as $key => $entry ) {
			$this->assertArrayHasKey( $key, $messages, 'Missing Czech translation: ' . $entry['msgid'] . ' (' . $entry['refs'][0] . ')' );
			$this->assertCount( null === $entry['plural'] ? 1 : 3, array_filter( $messages[ $key ], static fn( string $s ): bool => '' !== $s ), $entry['msgid'] );
		}
		$this->assertSame( 'nplurals=3; plural=(n==1) ? 0 : (n>=2 && n<=4) ? 1 : 2;', $messages['']['plural-forms'] );
		$this->assertSame( 'cs_CZ', $messages['']['lang'] );
	}

	public function test_js_extractor_reads_wordpress_i18n_calls(): void {
		$file = tempnam( sys_get_temp_dir(), 'dcz' );
		file_put_contents(
			(string) $file,
			"import { __, _n, _x } from '@wordpress/i18n';\n"
			. "__( 'One', 'donate-cz' );\n"
			. "_x( 'Post', 'verb', 'donate-cz' );\n"
			. "sprintf(\n\t_n(\n\t\t'%1\$s gift, it\\'s \"ok\"',\n\t\t'%1\$s gifts',\n\t\tcount( items ),\n\t\t'donate-cz'\n\t),\n\tn\n);\n"
			. "__( \"Double \\u00e9\", 'donate-cz' );\n"
			. "__( 'Core', 'default' );\n"
			. "obj.__( 'Method', 'donate-cz' );\n"
			. "__( dynamic, 'donate-cz' );\n"
			. "__( `Template`, 'donate-cz' );\n"
		);
		$found = I18n_Catalog::extract_js( array( (string) $file ) );
		unlink( (string) $file );

		$this->assertArrayHasKey( 'One', $found );
		$this->assertArrayHasKey( "verb\x04Post", $found );
		$this->assertArrayHasKey( '%1$s gift, it\'s "ok"', $found );
		$this->assertSame( '%1$s gifts', $found['%1$s gift, it\'s "ok"']['plural'] );
		$this->assertStringEndsWith( ':5', $found['%1$s gift, it\'s "ok"']['refs'][0] );
		$this->assertArrayHasKey( "Double \u{00e9}", $found );
		$this->assertCount( 4, $found, 'Other domains, methods, variables and template literals are skipped.' );
	}
}
