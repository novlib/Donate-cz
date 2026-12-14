<?php
/**
 * Status badges: one colour map for PHP and React screens, not overridden.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Admin;

use DonateCZ\Admin\StatusBadge;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\SubscriptionStatus;
use PHPUnit\Framework\TestCase;

final class StatusBadgeTest extends TestCase {

	private const ROOT = __DIR__ . '/../../../';

	public function test_php_map_matches_the_react_component(): void {
		$js = (string) file_get_contents( self::ROOT . 'src/admin/components/StatusBadge.js' );
		preg_match_all( "/^\t(\w+): \[ '(\w+)', '(\w+)' \],$/m", $js, $m, PREG_SET_ORDER );
		$react = array();
		foreach ( $m as $row ) {
			$react[ $row[1] ] = array( $row[2], $row[3] );
		}
		self::assertNotEmpty( $react );
		self::assertSame( $react, StatusBadge::TONES );
	}

	public function test_every_donation_and_subscription_status_has_a_tone(): void {
		foreach ( array_merge( DonationStatus::cases(), SubscriptionStatus::cases() ) as $status ) {
			self::assertArrayHasKey( $status->value, StatusBadge::TONES, $status->value );
		}
	}

	public function test_design_colours(): void {
		self::assertSame( 'success', StatusBadge::tone( 'paid' )[0] );
		self::assertSame( 'warning', StatusBadge::tone( 'pending' )[0] );
		self::assertSame( 'error', StatusBadge::tone( 'failed' )[0] );
		self::assertSame( 'info', StatusBadge::tone( 'refunded' )[0] );
		self::assertSame( 'neutral', StatusBadge::tone( 'cancelled' )[0] );
		self::assertSame( 'neutral', StatusBadge::tone( 'unknown' )[0] );
	}

	public function test_html_has_icon_and_escaped_text(): void {
		$html = StatusBadge::html( 'paid', '<b>Paid</b>' );
		self::assertStringContainsString( 'class="dcz-badge dcz-badge--success"', $html );
		self::assertStringContainsString( '<svg class="dcz-icon"', $html );
		self::assertStringContainsString( '&lt;b&gt;Paid&lt;/b&gt;', $html );
		self::assertStringNotContainsString( '<b>', $html );
	}

	public function test_every_tone_has_css_and_no_other_stylesheet_overrides_badges(): void {
		$ui = (string) file_get_contents( self::ROOT . 'assets/css/admin-ui.css' );
		foreach ( array_unique( array_column( StatusBadge::TONES, 0 ) ) as $tone ) {
			self::assertStringContainsString( '.dcz-badge--' . $tone . ' {', $ui, $tone );
		}
		foreach ( array( 'assets/css/admin.css', 'assets/css/donate-cz.css' ) as $file ) {
			$css = (string) preg_replace( '#/\*.*?\*/#s', '', (string) file_get_contents( self::ROOT . $file ) );
			self::assertDoesNotMatchRegularExpression( '/\.dcz-badge\b/', $css, $file );
		}
	}
}
