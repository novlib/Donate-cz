<?php
/**
 * Stripe Billing: monthly donations through Checkout subscriptions.
 *
 * Threat model rows (spec 23.1): forged webhook (signature), renewal with
 * another amount, foreign subscription, refund of a subscription payment.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Payments;

use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\DonationType;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\SubscriptionStatus;
use DonateCZ\Payments\Gateways\StripeGateway;
use DonateCZ\Payments\NormalizedEvent;
use DonateCZ\Payments\PaymentProcessor;
use DonateCZ\Tests\Support\DonationFlow;
use DonateCZ\Tests\Support\WpTestCase;

final class StripeBillingTest extends WpTestCase {

	private DonationFlow $f;
	private StripeGateway $stripe;

	protected function setUp(): void {
		parent::setUp();
		$this->f      = new DonationFlow();
		$this->stripe = $this->f->with_stripe();
	}

	private function subscribe(): void {
		$this->f->http->reply(
			array(
				'id'       => 'cs_test_sub123',
				'url'      => 'https://checkout.stripe.com/c/pay/cs_test_sub123',
				'livemode' => false,
			)
		);
		$out = $this->f->service->create( $this->f->input( array( 'frequency' => 'monthly' ) ), str_repeat( 'a', 64 ), 'cs_CZ', DonationFlow::NOW );
		$this->assertSame( 200, $out->status, (string) json_encode( $out->body ) );
	}

	/**
	 * @param string               $type     Event type.
	 * @param string               $event_id Event ID.
	 * @param array<string, mixed> $invoice  Invoice overrides.
	 */
	private function invoice_event( string $type, string $event_id, array $invoice = array() ): string {
		$sub    = $this->f->store->only_subscription();
		$event  = array(
			'id'       => $event_id,
			'type'     => $type,
			'livemode' => false,
			'data'     => array(
				'object' => array_merge(
					array(
						'id'             => 'in_1' . substr( md5( $event_id ), 0, 10 ),
						'object'         => 'invoice',
						'amount_paid'    => $sub->amount->amount,
						'currency'       => 'czk',
						'billing_reason' => 'subscription_cycle',
						'parent'         => array(
							'type'                 => 'subscription_details',
							'subscription_details' => array(
								'subscription' => 'sub_1MowQVLkdIwHu7ix',
								'metadata'     => array( 'dcz_subscription' => $sub->public_id ),
							),
						),
					),
					$invoice
				),
			),
		);
		$result = '';
		foreach ( $this->stripe->handle_webhook( DonationFlow::stripe_request( $event ) ) as $normalized ) {
			$result = $this->f->processor->process( $normalized );
		}
		return $result;
	}

	public function test_checkout_runs_in_subscription_mode_with_an_inline_monthly_price(): void {
		$this->subscribe();
		$sub  = $this->f->store->only_subscription();
		$form = $this->f->http->form( 0 );
		$this->assertSame( 'subscription', $form['mode'] );
		$this->assertSame( 'month', $form['line_items'][0]['price_data']['recurring']['interval'] );
		$this->assertSame( (string) $sub->amount->amount, $form['line_items'][0]['price_data']['unit_amount'] );
		$this->assertSame( 'czk', $form['line_items'][0]['price_data']['currency'] );
		$this->assertSame( $sub->public_id, $form['subscription_data']['metadata']['dcz_subscription'] );
		$this->assertSame( 'dcz-subscription-' . $sub->public_id, $this->f->http->requests[0]['headers']['Idempotency-Key'] );
		$this->assertSame( SubscriptionStatus::Pending, $sub->status );
	}

	public function test_first_invoice_pays_the_initial_donation_then_cycles_renew(): void {
		$this->subscribe();
		$this->assertSame( PaymentProcessor::PROCESSED, $this->invoice_event( 'invoice.paid', 'evt_in1', array( 'billing_reason' => 'subscription_create' ) ) );
		$initial = $this->f->store->only();
		$this->assertSame( DonationType::RecurringInitial, $initial->type );
		$this->assertSame( DonationStatus::Paid, $initial->status );
		$this->assertStringStartsWith( 'in_', (string) $initial->gateway_payment_id );
		$this->assertSame( 'cs_test_sub123', $initial->gateway_extra['checkout_id'] ?? null );
		$sub = $this->f->store->only_subscription();
		$this->assertSame( SubscriptionStatus::Active, $sub->status );
		$this->assertSame( 'sub_1MowQVLkdIwHu7ix', $sub->gateway_subscription_id );

		$this->assertSame( PaymentProcessor::PROCESSED, $this->invoice_event( 'invoice.paid', 'evt_in2' ) );
		$this->assertCount( 2, $this->f->store->donations );
		$this->assertSame( 2, $this->f->store->only_subscription()->installments_paid );

		$this->assertSame( PaymentProcessor::ERROR, $this->invoice_event( 'invoice.paid', 'evt_in3', array( 'amount_paid' => 100 ) ), 'Another amount.' );
		$this->assertCount( 2, $this->f->store->donations );
	}

	public function test_completed_checkout_only_links_the_subscription(): void {
		$this->subscribe();
		$sub        = $this->f->store->only_subscription();
		$event      = DonationFlow::stripe_event(
			'checkout.session.completed',
			$this->f->store->only()->public_id,
			array(
				'id'           => 'cs_test_sub123',
				'mode'         => 'subscription',
				'subscription' => 'sub_1MowQVLkdIwHu7ix',
				'metadata'     => array( 'dcz_subscription' => $sub->public_id ),
			)
		);
		$normalized = $this->stripe->handle_webhook( DonationFlow::stripe_request( $event ) )[0];
		$this->assertSame( NormalizedEvent::SUBSCRIPTION_ACTIVATED, $normalized->type );
		$this->f->processor->process( $normalized );
		$this->assertSame( 'sub_1MowQVLkdIwHu7ix', $this->f->store->only_subscription()->gateway_subscription_id );
		$this->assertSame( DonationStatus::Pending, $this->f->store->only()->status, 'Money is recorded from invoice.paid only.' );
	}

	public function test_failed_invoice_and_deleted_subscription(): void {
		$this->subscribe();
		$this->invoice_event( 'invoice.paid', 'evt_in1', array( 'billing_reason' => 'subscription_create' ) );

		$this->invoice_event( 'invoice.payment_failed', 'evt_f1', array( 'amount_paid' => 0 ) );
		$this->assertSame( SubscriptionStatus::PastDue, $this->f->store->only_subscription()->status );

		$event = array(
			'id'       => 'evt_del',
			'type'     => 'customer.subscription.deleted',
			'livemode' => false,
			'data'     => array(
				'object' => array(
					'id'       => 'sub_1MowQVLkdIwHu7ix',
					'object'   => 'subscription',
					'status'   => 'canceled',
					'metadata' => array( 'dcz_subscription' => $this->f->store->only_subscription()->public_id ),
				),
			),
		);
		$this->f->processor->process( $this->stripe->handle_webhook( DonationFlow::stripe_request( $event ) )[0] );
		$this->assertSame( SubscriptionStatus::Cancelled, $this->f->store->only_subscription()->status );
	}

	public function test_failure_inside_checkout_is_not_dunning(): void {
		$this->subscribe();
		$this->assertSame(
			PaymentProcessor::IGNORED,
			$this->invoice_event(
				'invoice.payment_failed',
				'evt_f0',
				array(
					'billing_reason' => 'subscription_create',
					'amount_paid'    => 0,
				)
			)
		);
		$this->assertSame( SubscriptionStatus::Pending, $this->f->store->only_subscription()->status );
	}

	public function test_invoice_of_a_foreign_subscription_is_refused(): void {
		$this->subscribe();
		$this->invoice_event( 'invoice.paid', 'evt_in1', array( 'billing_reason' => 'subscription_create' ) );
		$result = $this->invoice_event(
			'invoice.paid',
			'evt_x',
			array(
				'parent' => array(
					'subscription_details' => array(
						'subscription' => 'sub_OTHER123',
						'metadata'     => array( 'dcz_subscription' => $this->f->store->only_subscription()->public_id ),
					),
				),
			)
		);
		$this->assertSame( PaymentProcessor::ERROR, $result );
		$this->assertCount( 1, $this->f->store->donations );
	}

	public function test_cancel_deletes_the_stripe_subscription(): void {
		$this->subscribe();
		$this->invoice_event( 'invoice.paid', 'evt_in1', array( 'billing_reason' => 'subscription_create' ) );
		$this->f->http->reply(
			array(
				'id'     => 'sub_1MowQVLkdIwHu7ix',
				'status' => 'canceled',
			)
		);
		$this->assertTrue( $this->stripe->cancel_subscription( $this->f->store->only_subscription() ) );
		$request = end( $this->f->http->requests );
		$this->assertSame( 'DELETE', $request['method'] );
		$this->assertSame( 'https://api.stripe.com/v1/subscriptions/sub_1MowQVLkdIwHu7ix', $request['url'] );
	}

	public function test_amount_change_updates_the_price_without_proration(): void {
		$this->subscribe();
		$this->invoice_event( 'invoice.paid', 'evt_in1', array( 'billing_reason' => 'subscription_create' ) );
		$sub = $this->f->store->only_subscription();
		$this->f->http->reply(
			array(
				'id'    => 'sub_1MowQVLkdIwHu7ix',
				'items' => array(
					'data' => array(
						array(
							'id'    => 'si_Na6dzxczY5fwHx',
							'price' => array(
								'id'      => 'price_1MowQULkdIwHu7ixraBm864M',
								'product' => 'prod_Na6dGcTsmU0I4R',
							),
						),
					),
				),
			)
		);
		$this->f->http->reply( array( 'id' => 'sub_1MowQVLkdIwHu7ix' ) );
		$this->assertTrue( $this->stripe->change_subscription_amount( $sub, Money::of( 80000 ) ) );

		$get = $this->f->http->requests[1];
		$this->assertSame( 'GET', $get['method'] );
		$this->assertSame( 'https://api.stripe.com/v1/subscriptions/sub_1MowQVLkdIwHu7ix', $get['url'] );
		$form = $this->f->http->form( 2 );
		$this->assertSame( 'si_Na6dzxczY5fwHx', $form['items'][0]['id'] );
		$this->assertSame( 'prod_Na6dGcTsmU0I4R', $form['items'][0]['price_data']['product'] );
		$this->assertSame( '80000', $form['items'][0]['price_data']['unit_amount'] );
		$this->assertSame( 'czk', $form['items'][0]['price_data']['currency'] );
		$this->assertSame( 'month', $form['items'][0]['price_data']['recurring']['interval'] );
		$this->assertSame( 'none', $form['proration_behavior'] );
		$this->assertStringStartsWith( 'dcz-amount-' . $sub->public_id . '-', $this->f->http->requests[2]['headers']['Idempotency-Key'] );
	}

	public function test_amount_change_is_refused_for_unexpected_subscriptions(): void {
		$this->subscribe();
		$this->invoice_event( 'invoice.paid', 'evt_in1', array( 'billing_reason' => 'subscription_create' ) );
		$sub = $this->f->store->only_subscription();
		$this->f->http->reply( array( 'items' => array( 'data' => array( array( 'id' => 'si_A' ), array( 'id' => 'si_B' ) ) ) ) );
		$this->assertFalse( $this->stripe->change_subscription_amount( $sub, Money::of( 80000 ) ), 'Two items.' );
		$this->f->http->reply( array( 'error' => array( 'code' => 'resource_missing' ) ), 404 );
		$this->assertFalse( $this->stripe->change_subscription_amount( $sub, Money::of( 80000 ) ) );
		$this->assertCount( 3, $this->f->http->requests, 'No update was sent.' );

		$sub->gateway_subscription_id = 'sub_../../customers';
		$this->assertFalse( $this->stripe->change_subscription_amount( $sub, Money::of( 80000 ) ) );
		$this->assertCount( 3, $this->f->http->requests );
	}

	public function test_refund_of_a_subscription_payment_uses_the_invoice_intent(): void {
		$this->subscribe();
		$this->invoice_event( 'invoice.paid', 'evt_in1', array( 'billing_reason' => 'subscription_create' ) );
		$donation = $this->f->store->only();
		$this->f->http->reply(
			array(
				'data' => array(
					array(
						'payment' => array(
							'type'           => 'payment_intent',
							'payment_intent' => 'pi_3MtwBwLkdIwHu7ix',
						),
					),
				),
			)
		);
		$this->f->http->reply(
			array(
				'id'     => 're_1',
				'status' => 'succeeded',
				'amount' => 10000,
			)
		);
		$result = $this->stripe->refund( $donation, 10000 );
		$this->assertTrue( $result->success );
		$this->assertStringContainsString( '/v1/invoice_payments?', $this->f->http->requests[1]['url'] );
		$this->assertSame( 'pi_3MtwBwLkdIwHu7ix', $this->f->http->form( 2 )['payment_intent'] );
	}
}
