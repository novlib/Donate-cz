<?php
/**
 * Entity row mapping.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Tests\Unit\Domain;

use DonateCZ\Core\Schema;
use DonateCZ\Domain\Donation;
use DonateCZ\Domain\DonationStatus;
use DonateCZ\Domain\Mode;
use DonateCZ\Domain\Money;
use DonateCZ\Domain\RenewalMode;
use DonateCZ\Domain\Row;
use DonateCZ\Domain\Subscription;
use DonateCZ\Domain\SubscriptionStatus;
use PHPUnit\Framework\TestCase;

final class EntityTest extends TestCase {

	public function test_donation_round_trip(): void {
		$d                     = new Donation( Money::of( 50000 ) );
		$d->public_id          = '0b8f9b8e-1c2d-4e5f-8a9b-0c1d2e3f4a5b';
		$d->campaign_id        = 12;
		$d->donor_id           = 3;
		$d->status             = DonationStatus::Paid;
		$d->gateway            = 'mock';
		$d->gateway_extra      = array( 'method' => 'card' );
		$d->variable_symbol    = '1234567890';
		$d->is_anonymous       = true;
		$d->message            = 'Díky!';
		$d->mode               = Mode::Live;
		$d->utm                = array( 'utm_source' => 'newsletter' );
		$d->created_at         = '2026-12-02 10:00:00';
		$d->refunded_amount    = 100;
		$d->fee_covered_amount = 750;

		$row       = $d->to_row();
		$row['id'] = '7';
		$copy      = Donation::from_row( $row );

		$this->assertSame( 7, $copy->id );
		$this->assertSame( $d->to_row(), $copy->to_row() );
	}

	public function test_donation_row_columns_exist_in_schema(): void {
		$sql = Schema::create_statements( 'wp_', '' )['donations'];
		foreach ( array_keys( ( new Donation( Money::of( 1 ) ) )->to_row() ) as $column ) {
			$this->assertMatchesRegularExpression( '/^  ' . $column . ' /m', $sql, $column );
		}
	}

	public function test_subscription_round_trip_and_columns(): void {
		$s                  = new Subscription( Money::of( 30000 ) );
		$s->public_id       = '9d1c2e3f-4a5b-4c6d-9e7f-8a9b0c1d2e3f';
		$s->donor_id        = 5;
		$s->status          = SubscriptionStatus::Active;
		$s->mode_of_renewal = RenewalMode::BankStandingOrder;
		$s->variable_symbol = '9876543210';
		$s->day_of_month    = 31;
		$s->created_at      = '2026-12-02 10:00:00';

		$copy = Subscription::from_row( $s->to_row() );
		$this->assertSame( $s->to_row(), $copy->to_row() );

		$sql = Schema::create_statements( 'wp_', '' )['subscriptions'];
		foreach ( array_keys( $s->to_row() ) as $column ) {
			$this->assertMatchesRegularExpression( '/^  ' . $column . ' /m', $sql, $column );
		}
	}

	public function test_unknown_status_falls_back_safely(): void {
		$d = Donation::from_row(
			array(
				'amount' => '100',
				'status' => 'hacked',
				'mode'   => 'prod',
			)
		);
		$this->assertSame( DonationStatus::Pending, $d->status );
		$this->assertSame( Mode::Test, $d->mode );
	}

	public function test_json_columns_never_unserialize_php_objects(): void {
		$payload = 'O:8:"stdClass":0:{}';
		$this->assertSame( array(), Row::json_array( array( 'x' => $payload ), 'x' ) );
		$this->assertSame( array( 'a' => 1 ), Row::json_array( array( 'x' => '{"a":1}' ), 'x' ) );
		$this->assertNull( Row::encode_json( array() ) );
	}
}
