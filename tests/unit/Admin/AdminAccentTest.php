<?php
/**
 * Accent color from the admin color scheme, readable (WCAG AA).
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Admin;

use DonateCZ\Admin\AdminAccent;
use PHPUnit\Framework\TestCase;

final class AdminAccentTest extends TestCase {

	public function test_default_scheme_keeps_the_wordpress_blue(): void {
		$this->assertSame( '#2271b1', AdminAccent::for_scheme( 'fresh' ) );
		$this->assertSame( '#2271b1', AdminAccent::for_scheme( '' ) );
	}

	public function test_every_core_scheme_gives_at_least_4_5_to_1_on_white(): void {
		foreach ( array_keys( AdminAccent::SCHEMES ) as $scheme ) {
			$color = AdminAccent::for_scheme( $scheme );
			$rgb   = AdminAccent::rgb( $color );
			$this->assertNotNull( $rgb, $scheme );
			$this->assertGreaterThanOrEqual( 4.5, AdminAccent::contrast_with_white( $rgb ), $scheme . ' ' . $color );
		}
		$this->assertNotSame( '#a3b745', AdminAccent::for_scheme( 'ectoplasm' ), 'Too light colors are darkened.' );
	}

	public function test_schemes_of_other_plugins_and_invalid_colors(): void {
		$this->assertSame( '#123456', AdminAccent::for_scheme( 'custom', array( '#fff', '#eee', '#123456', '#000' ) ) );
		$this->assertSame( '#2271b1', AdminAccent::for_scheme( 'custom', array( '#fff' ) ) );
		$this->assertSame( '#2271b1', AdminAccent::readable( 'red;}body{display:none' ), 'Only hex colors reach the inline CSS.' );
		$this->assertSame( '#112233', AdminAccent::readable( '#123' ) );
		$this->assertMatchesRegularExpression( '/^#[0-9a-f]{6}$/', AdminAccent::readable( '#ffffff' ) );
	}
}
