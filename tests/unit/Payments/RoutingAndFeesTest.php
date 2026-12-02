<?php
/**
 * Payment method routing and covered fees.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Payments;

use DonateCZ\Domain\Mode;
use DonateCZ\Payments\FeeCalculator;
use DonateCZ\Payments\Gateways\MockGateway;
use DonateCZ\Payments\GatewayRegistry;
use DonateCZ\Payments\MethodRouting;
use DonateCZ\Tests\Support\ArrayOptionStore;
use DonateCZ\Tests\Support\WpTestCase;

final class RoutingAndFeesTest extends WpTestCase {

	private function registry( Mode $mode = Mode::Test ): GatewayRegistry {
		$registry = new GatewayRegistry();
		$registry->register( new MockGateway( str_repeat( 's', 64 ), 'https://example.org/?dcz_mock_checkout=1', $mode ) );
		return $registry;
	}

	public function test_fee_is_grossed_up_and_rounded_up(): void {
		// 500 Kč, 1.5 % + 2 Kč: total = ceil((50000 + 200) / 0.985) = 50965 → fee 965.
		$this->assertSame( 965, FeeCalculator::covered_fee( 50000, 150, 200 ) );
		$this->assertSame( 0, FeeCalculator::covered_fee( 50000, 0, 0 ) );
		$this->assertSame( 300, FeeCalculator::covered_fee( 10000, 0, 300 ) );

		// The organization always receives at least the intended amount.
		foreach ( array( 100, 9999, 10000, 123457, 99999999 ) as $amount ) {
			foreach ( array( array( 150, 0 ), array( 290, 250 ), array( 1999, 1000 ) ) as $fee ) {
				$extra   = FeeCalculator::covered_fee( $amount, $fee[0], $fee[1] );
				$charged = $amount + $extra;
				$net     = $charged - (int) ceil( $charged * $fee[0] / 10000 ) - $fee[1];
				$this->assertGreaterThanOrEqual( $amount - 1, $net, "amount {$amount}" );
			}
		}
	}

	public function test_fee_rejects_invalid_parameters(): void {
		$this->expectException( \InvalidArgumentException::class );
		FeeCalculator::covered_fee( 100, 10000, 0 );
	}

	public function test_defaults_offer_card_through_the_mock_gateway(): void {
		$routing   = new MethodRouting( new ArrayOptionStore() );
		$available = $routing->available( $this->registry() );
		$this->assertSame( array( 'card' ), array_column( $available, 'id' ) );
		$this->assertSame( 'mock', $available[0]['gateway'] );
	}

	public function test_mock_gateway_is_never_offered_in_live_mode(): void {
		$routing = new MethodRouting( new ArrayOptionStore() );
		$this->assertSame( array(), $routing->available( $this->registry( Mode::Live ) ) );
	}

	public function test_disabled_method_and_unknown_gateway_are_not_offered(): void {
		$options = new ArrayOptionStore();
		$routing = new MethodRouting( $options );
		$routing->save( array( 'card' => array( 'enabled' => '0' ) ) );
		$this->assertSame( array(), $routing->available( $this->registry() ) );

		$routing->save(
			array(
				'card' => array(
					'enabled' => '1',
					'gateway' => 'stripe',
				),
			)
		);
		$this->assertSame( array(), $routing->available( $this->registry() ), 'Gateway not registered.' );
	}

	public function test_sanitize_clamps_values_and_converts_limits(): void {
		$clean = MethodRouting::sanitize(
			array(
				'card'    => array(
					'enabled'   => '1',
					'gateway'   => 'Bad Gateway!',
					'label'     => '<b>Karta</b>',
					'min'       => '200',
					'max'       => '100',
					'fee_bp'    => '99999',
					'fee_fixed' => '-5',
					'order'     => 'x',
				),
				'bitcoin' => array( 'enabled' => '1' ),
			)
		);
		$this->assertArrayNotHasKey( 'bitcoin', $clean );
		$this->assertSame( '', $clean['card']['gateway'] );
		$this->assertSame( 'Karta', $clean['card']['label'] );
		$this->assertSame( 200, $clean['card']['max'], 'Max raised to min.' );
		$this->assertSame( 2000, $clean['card']['fee_bp'] );
		$this->assertSame( 0, $clean['card']['fee_fixed'] );
		$this->assertFalse( $clean['gateway']['enabled'], 'Single "pay via gateway" button is off by default.' );

		$routing = new MethodRouting( new ArrayOptionStore() );
		$routing->save( $clean );
		$card = $routing->available( $this->registry() )[0];
		$this->assertSame( 20000, $card['min'], 'Crowns become haléře.' );
		$this->assertSame( 'Karta', $card['label'] );
	}

	public function test_monthly_filter(): void {
		$routing = new MethodRouting( new ArrayOptionStore() );
		$routing->save( array( 'card' => array( 'monthly' => '0' ) ) );
		$this->assertSame( array(), $routing->available( $this->registry(), true ) );
		$this->assertCount( 1, $routing->available( $this->registry(), false ) );
	}
}
