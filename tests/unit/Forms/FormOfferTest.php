<?php
/**
 * Options of the Amount and Payment methods blocks (M12 F7c). Spec 23.1:
 * manipulated amount, frequency and method; the server accepts exactly
 * what the form offers.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Forms;

use DonateCZ\Campaigns\ProgressService;
use DonateCZ\Domain\Campaign;
use DonateCZ\Domain\Mode;
use DonateCZ\Forms\FormBlock;
use DonateCZ\Forms\FormOffer;
use DonateCZ\Forms\FormSchema;
use DonateCZ\Frontend\FormRenderer;
use DonateCZ\Frontend\ProgressRenderer;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\WpTestCase;

final class FormOfferTest extends WpTestCase {

	private DonationFlow $f;

	protected function setUp(): void {
		parent::setUp();
		$this->f = new DonationFlow();
	}

	/**
	 * Gives campaign 7 a form with these Amount and Payment methods attributes.
	 *
	 * @param array<string, mixed> $amount  Amount block attributes.
	 * @param array<string, mixed> $payment Payment methods block attributes.
	 * @param list<FormBlock>      $extra   Blocks before the payment block.
	 */
	private function form( array $amount = array(), array $payment = array(), array $extra = array() ): Campaign {
		$campaign = $this->f->campaigns->find( 7 );
		$this->assertNotNull( $campaign );
		$blocks         = array_merge(
			array( new FormBlock( 'amount', $amount ) ),
			$extra,
			array(
				new FormBlock( 'donor-name', array() ),
				new FormBlock( 'email', array() ),
				new FormBlock( 'payment-methods', $payment ),
				new FormBlock( 'consent', array() ),
			)
		);
		$campaign->form = FormSchema::from_array( FormSchema::of( $blocks )->to_array() );
		return $campaign;
	}

	private function render(): string {
		$progress = new ProgressRenderer( new ProgressService( $this->f->store, Mode::Test ), 'https://example.org/wp-json/donate-cz/v1/' );
		$renderer = new FormRenderer( $this->f->settings, $this->f->routing, $this->f->gateways, $progress, 'https://example.org/wp-json/donate-cz/v1/', false );
		// Amounts are formatted with non-breaking spaces.
		return str_replace( array( "\u{00A0}", "\u{202F}" ), ' ', $renderer->render( $this->f->campaigns->find( 7 ), $renderer->parse_args( array( 'layout' => 'single' ) ), DonationFlow::NOW ) );
	}

	/**
	 * Errors of a refused donation.
	 *
	 * @param array<string, mixed> $overrides Input overrides.
	 * @return array<string, string>
	 */
	private function errors( array $overrides ): array {
		// A fresh flow with the same form: the rate limits would stop repeated attempts.
		$form    = $this->f->campaigns->find( 7 )?->form;
		$this->f = new DonationFlow();
		$this->form();
		$campaign = $this->f->campaigns->find( 7 );
		if ( null !== $campaign ) {
			$campaign->form = $form;
		}
		$outcome = $this->f->service->create( $this->f->input( $overrides ), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		return 200 === $outcome->status ? array() : (array) ( $outcome->body['fields'] ?? array( 'status' => (string) $outcome->status ) );
	}

	/**
	 * Config of the rendered form.
	 *
	 * @param string $html Form HTML.
	 * @return array<string, mixed>
	 */
	private static function config( string $html ): array {
		preg_match( '/data-dcz-config="([^"]*)"/', $html, $m );
		return (array) json_decode( html_entity_decode( $m[1] ?? '', ENT_QUOTES ), true );
	}

	public function test_without_options_the_campaign_settings_apply(): void {
		$campaign = $this->form();
		$offer    = FormOffer::of( $campaign );
		$this->assertSame( array( 20000, 50000, 100000, 200000 ), $offer->amounts );
		$this->assertSame( 10000, $offer->min );
		$this->assertSame( 10000000, $offer->max );
		$this->assertTrue( $offer->custom );
		$this->assertSame( array( 'once', 'monthly' ), $offer->frequencies );
		$this->assertSame( 50000, $offer->default_amount );
		$this->assertTrue( $offer->donor_chooses() );
		$this->assertTrue( $offer->allows_method( 'paypal', array() ) );
		$this->assertFalse( $offer->allows_method( 'paypal', array( 'card' ) ), 'The campaign limits the methods.' );
	}

	public function test_own_amounts_with_descriptions_images_and_layout(): void {
		$this->form(
			array(
				'amounts'       => array(
					array(
						'amount' => 50,
						'label'  => 'A meal <b>',
						'image'  => 'https://example.org/meal.jpg',
					),
					array(
						'amount' => 300,
						'label'  => 'A blanket',
						'image'  => 'javascript:alert(1)',
					),
				),
				'defaultAmount' => 300,
				'customAmount'  => 'hide',
				'layout'        => 'list',
				'columns'       => 2,
				'optionType'    => 'image',
			)
		);
		$html = $this->render();
		$this->assertStringContainsString( '<div class="dcz-amounts dcz-amounts--list dcz-amounts--cols-2" role="radiogroup"', $html );
		$this->assertStringContainsString( '<label class="dcz-amount dcz-amount--rich"><input type="radio" name="amount_choice" value="5000"> <img class="dcz-amount__image" src="https://example.org/meal.jpg" alt="" loading="lazy"><span>50 Kč</span><small class="dcz-amount__label">A meal</small></label>', $html );
		$this->assertStringContainsString( 'value="30000" checked', $html );
		$this->assertStringNotContainsString( 'javascript:', $html );
		$this->assertStringNotContainsString( 'name="amount_custom"', $html );

		// An offered amount is accepted as it is; nothing else is. The card minimum
		// (card testing protection, 100 Kč) still applies to an offered amount.
		$this->assertSame( array(), $this->errors( array( 'amount' => 30000 ) ) );
		$this->assertSame( array( 'amount' => 'The minimum card payment is 100 Kč.' ), str_replace( "\u{00A0}", ' ', $this->errors( array( 'amount' => 5000 ) ) ) );
		$this->assertArrayHasKey( 'amount', $this->errors( array( 'amount' => 50000 ) ) );
	}

	public function test_own_amount_limits_and_selection_icon(): void {
		$this->form(
			array(
				'customAmount' => 'show',
				'min'          => '250',
				'max'          => '3000',
				'optionType'   => 'icon',
				'icon'         => 'heart',
			)
		);
		$html = $this->render();
		$this->assertStringContainsString( 'dcz-amounts--icon dcz-amounts--icon-heart', $html );
		$this->assertStringContainsString( 'From 250 Kč to 3 000 Kč.', $html );
		$config = self::config( $html );
		$this->assertSame( 25000, $config['min'] );
		$this->assertSame( 300000, $config['max'] );

		$this->assertSame( array(), $this->errors( array( 'amount' => 20000 ) ), 'Suggested 200 Kč is offered, so it is accepted.' );
		$this->assertSame( array(), $this->errors( array( 'amount' => 25000 ) ) );
		$this->assertArrayHasKey( 'amount', $this->errors( array( 'amount' => 24000 ) ) );
		$this->assertArrayHasKey( 'amount', $this->errors( array( 'amount' => 310000 ) ) );
	}

	public function test_fixed_amount_ignores_the_request(): void {
		$this->form(
			array(),
			array(
				'amountType'  => 'fixed',
				'fixedAmount' => 750,
			)
		);
		$html = $this->render();
		$this->assertStringContainsString( '<p class="dcz-amount-fixed">Amount: 750 Kč</p>', $html );
		$this->assertStringNotContainsString( 'name="amount_choice"', $html );
		$this->assertSame( 'fixed', self::config( $html )['amountType'] );
		$this->assertSame( 75000, self::config( $html )['fixed'] );

		$this->f->with_stripe();
		$donation = $this->f->stripe_donation( array( 'amount' => 100 ) );
		$this->assertSame( 75000, $donation->amount->amount, 'A manipulated amount does not count.' );
	}

	public function test_amount_from_another_field(): void {
		$guests = new FormBlock(
			'number',
			array(
				'fieldKey' => 'tickets',
				'label'    => 'Ticket price',
				'required' => true,
			)
		);
		$this->form(
			array(),
			array(
				'amountType'  => 'field',
				'amountField' => 'tickets',
				'min'         => '200',
			),
			array( $guests )
		);
		$html = $this->render();
		$this->assertStringNotContainsString( 'name="amount_choice"', $html );
		$this->assertSame( 'tickets', self::config( $html )['field'] );
		$this->assertSame( 20000, self::config( $html )['min'] );

		$this->assertArrayHasKey( 'amount', $this->errors( array( 'fields' => array( 'tickets' => '150' ) ) ), 'Below the minimum.' );
		$this->assertArrayHasKey( 'amount', $this->errors( array( 'fields' => array( 'tickets' => '1.5' ) ) ) );
		$this->f->with_stripe();
		$donation = $this->f->stripe_donation(
			array(
				'amount' => 100,
				'fields' => array( 'tickets' => '450' ),
			)
		);
		$this->assertSame( 45000, $donation->amount->amount );

		// A field that is not a number or choice cannot give the amount.
		$this->form(
			array(),
			array(
				'amountType'  => 'field',
				'amountField' => 'nothing',
			)
		);
		$this->assertTrue( FormOffer::of( $this->f->campaigns->find( 7 ) ?? new Campaign() )->donor_chooses() );
	}

	public function test_type_of_payment_and_the_monthly_choice(): void {
		$this->form( array(), array( 'recurring' => 'once' ) );
		$this->assertStringContainsString( '<input type="hidden" name="frequency" value="once">', $this->render() );
		$this->assertArrayHasKey( 'frequency', $this->errors( array( 'frequency' => 'monthly' ) ) );

		$this->form( array(), array( 'recurring' => 'monthly' ) );
		$this->assertArrayHasKey( 'frequency', $this->errors( array( 'frequency' => 'once' ) ) );

		$this->form(
			array(),
			array(
				'recurring'      => 'both',
				'recurringPlace' => 'payment',
				'recurringStyle' => 'checkbox',
				'recurringLabel' => 'Give <b>every</b> month',
			)
		);
		$html    = $this->render();
		$check   = strpos( $html, 'name="frequency" value="monthly"' );
		$methods = strpos( $html, 'class="dcz-methods"' );
		$amounts = strpos( $html, 'class="dcz-amounts' );
		$this->assertNotFalse( $check );
		$this->assertGreaterThan( $amounts, $check, 'The choice moved to the payment block.' );
		$this->assertLessThan( $methods, $check );
		$this->assertStringContainsString( 'type="checkbox" id="', $html );
		$this->assertStringContainsString( '>Give every month</label>', $html );
		$this->assertSame( 1, substr_count( $html, 'data-dcz-error="frequency"' ) );
	}

	public function test_payment_methods_of_the_form(): void {
		$this->f->with_stripe();
		$this->form( array(), array( 'methods' => array( 'paypal', 'evil' ) ) );
		$campaign = $this->f->campaigns->find( 7 );
		$this->assertSame( array( 'paypal' ), FormOffer::of( $campaign ?? new Campaign() )->methods, 'Unknown methods are dropped.' );
		$html = $this->render();
		$this->assertStringNotContainsString( 'value="card"', $html, 'Card is not a method of this form.' );
		$this->assertArrayHasKey( 'method', $this->errors( array( 'method' => 'card' ) ) );

		$this->form( array(), array( 'methods' => array( 'card' ) ) );
		$this->assertStringContainsString( 'name="method" value="card"', $this->render() );
	}

	public function test_monthly_donation_stops_after_the_set_payments(): void {
		$this->form(
			array(),
			array(
				'stopAfter' => 6,
				'planName'  => 'Friends of the shelter',
			)
		);
		$this->f->with_stripe();
		$this->f->stripe_donation( array( 'frequency' => 'monthly' ) );
		$this->assertSame( 6, $this->f->store->only_subscription()->installments_total );

		$this->f = new DonationFlow();
		$this->form( array(), array( 'stopAfter' => 0 ) );
		$this->f->with_stripe();
		$this->f->stripe_donation( array( 'frequency' => 'monthly' ) );
		$this->assertNull( $this->f->store->only_subscription()->installments_total, '0 means until the donor stops it.' );
	}

	public function test_gateway_gets_the_plan_name_of_a_monthly_donation(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 3 ) . '/includes/Core/Plugin.php' );
		$this->assertStringContainsString( "description: DonationType::RecurringInitial === \$donation->type && is_string( \$data['plan_name'] ?? null ) && '' !== \$data['plan_name']", $source );

		$this->form( array(), array( 'planName' => 'Friends <b>of</b> the shelter' ) );
		$validator = new \DonateCZ\Donations\DonationValidator( $this->f->campaigns->find( 7 ) ?? new Campaign(), $this->f->routing->available( $this->f->gateways ), 10000, true );
		$validator->validate( $this->f->input(), DonationFlow::NOW );
		$this->assertSame( 'Friends of the shelter', $validator->data()['plan_name'] );
		$this->assertSame( 0, $validator->data()['installments'], 'Only monthly donations have instalments.' );
	}

	public function test_block_options_are_sanitized(): void {
		$form   = FormSchema::of(
			array(
				new FormBlock(
					'amount',
					array(
						'amounts'    => array( array( 'amount' => '1 000' ), array( 'amount' => -5 ), array( 'amount' => 'x' ), array( 'amount' => 1000 ), 20, array( 'amount' => 99999999999 ) ),
						'columns'    => 9,
						'layout'     => 'masonry',
						'optionType' => 'video',
					)
				),
				new FormBlock(
					'payment-methods',
					array(
						'stopAfter'   => 1000,
						'recurring'   => 'weekly',
						'planName'    => str_repeat( 'x', 300 ),
						'fixedAmount' => '0',
						'methods'     => 'card',
					)
				),
			)
		);
		$stored = FormSchema::from_array( $form->to_array() );
		$this->assertNotNull( $stored );
		$amount  = $stored->first( 'amount' );
		$payment = $stored->first( 'payment-methods' );
		$this->assertNotNull( $amount );
		$this->assertNotNull( $payment );
		$this->assertSame(
			array(
				array(
					'amount' => 1000,
					'label'  => '',
					'image'  => '',
				),
				array(
					'amount' => 20,
					'label'  => '',
					'image'  => '',
				),
			),
			$amount->attr( 'amounts' )
		);
		$this->assertSame( 4, $amount->attr( 'columns' ) );
		$this->assertNull( $amount->attr( 'layout' ) );
		$this->assertNull( $amount->attr( 'optionType' ) );
		$this->assertSame( 120, $payment->attr( 'stopAfter' ) );
		$this->assertNull( $payment->attr( 'recurring' ), 'Monthly only (owner decision).' );
		$this->assertSame( 100, mb_strlen( $payment->text( 'planName' ) ) );
		$this->assertNull( $payment->attr( 'fixedAmount' ) );
		$this->assertSame( array(), $payment->attr( 'methods' ) );
	}
}
