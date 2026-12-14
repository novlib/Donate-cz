<?php
/**
 * What a form offers: amounts, limits, frequencies and payment methods.
 *
 * @package DonateCZ
 */

declare(strict_types=1);

namespace DonateCZ\Forms;

use DonateCZ\Domain\Campaign;

defined( 'ABSPATH' ) || exit;

/**
 * The one place where the campaign settings and the options of the Amount
 * and Payment methods blocks meet (M12 F7c). The renderer, the script
 * configuration and the validator all read this, so the server accepts
 * exactly what the form offers.
 *
 * Amounts are in haléře. A block option that is not set keeps the campaign
 * setting.
 */
final class FormOffer {

	/**
	 * Constructor.
	 *
	 * @param list<int>             $amounts        Offered amounts.
	 * @param array<int, string>    $labels         Descriptions by amount.
	 * @param array<int, string>    $images         Image URLs by amount.
	 * @param int                   $default_amount Preselected amount (0: none).
	 * @param bool                  $custom         Custom amount allowed.
	 * @param int                   $min            Smallest custom amount.
	 * @param int                   $max            Largest custom amount.
	 * @param string                $amount_type    '' (chosen by the donor), 'fixed' or 'field'.
	 * @param int                   $fixed          Fixed amount ('fixed').
	 * @param string                $amount_field   Key of the own field giving the amount in crowns ('field').
	 * @param list<string>          $frequencies    Offered frequencies (once, monthly).
	 * @param list<string>          $methods        Payment methods of the form ([]: all of the campaign).
	 * @param string                $plan_name      Name of the monthly donation at the gateway ('' : default).
	 * @param int                   $stop_after     Monthly payments after which the donation ends (0: never).
	 * @param array<string, string> $look           Presentation: layout, columns, optionType, icon, recurringPlace, recurringStyle, recurringLabel.
	 */
	private function __construct(
		public readonly array $amounts,
		public readonly array $labels,
		public readonly array $images,
		public readonly int $default_amount,
		public readonly bool $custom,
		public readonly int $min,
		public readonly int $max,
		public readonly string $amount_type,
		public readonly int $fixed,
		public readonly string $amount_field,
		public readonly array $frequencies,
		public readonly array $methods,
		public readonly string $plan_name,
		public readonly int $stop_after,
		public readonly array $look,
	) {
	}

	/**
	 * Offer of a campaign's form.
	 *
	 * @param Campaign $campaign Campaign.
	 */
	public static function of( Campaign $campaign ): self {
		$form    = $campaign->form();
		$amount  = $form->first( 'amount' ) ?? new FormBlock( 'amount', array() );
		$payment = $form->first( 'payment-methods' ) ?? new FormBlock( 'payment-methods', array() );

		$min = self::crowns( $amount->attr( 'min' ) ) ?? (int) $campaign->get( 'min_amount' );
		$max = self::crowns( $amount->attr( 'max' ) ) ?? (int) $campaign->get( 'max_amount' );
		$max = max( $min, $max );

		$labels = array();
		$images = array();
		$own    = (array) $amount->attr( 'amounts', array() );
		if ( array() !== $own ) {
			$amounts = array();
			foreach ( $own as $item ) {
				$value            = (int) $item['amount'] * 100;
				$amounts[]        = $value;
				$labels[ $value ] = (string) $item['label'];
				$images[ $value ] = (string) $item['image'];
			}
		} else {
			$amounts = array_map( 'intval', (array) $campaign->get( 'suggested_amounts' ) );
		}

		$custom = match ( $amount->text( 'customAmount' ) ) {
			'show'  => true,
			'hide'  => false,
			default => (bool) $campaign->get( 'allow_custom_amount' ),
		};
		if ( array() === $amounts ) {
			$custom = true; // Nothing to choose from: the donor writes the amount.
		}

		$default = (int) $amount->attr( 'defaultAmount', 0 ) * 100;
		if ( 0 === $default ) {
			$default = (int) $campaign->get( 'default_amount' );
		}
		if ( ! in_array( $default, $amounts, true ) && ! ( $custom && $default >= $min && $default <= $max ) ) {
			$default = $amounts[0] ?? 0;
		}

		$type  = $payment->text( 'amountType' );
		$fixed = (int) $payment->attr( 'fixedAmount', 0 ) * 100;
		$field = $payment->text( 'amountField' );
		if ( 'fixed' === $type && $fixed <= 0 ) {
			$type = '';
		}
		if ( 'field' === $type ) {
			$source = null;
			foreach ( $form->custom_fields() as $candidate ) {
				if ( $candidate->key() === $field && in_array( $candidate->type, array( 'number', 'select' ), true ) ) {
					$source = $candidate;
				}
			}
			if ( null === $source ) {
				$type = '';
			} else {
				// The amount comes from another field: its minimum is the payment block's.
				$min = self::crowns( $payment->attr( 'min' ) ) ?? $min;
				$max = max( $min, $max );
			}
		}

		$frequencies = match ( $payment->text( 'recurring' ) ) {
			'once'    => array( 'once' ),
			'monthly' => array( 'monthly' ),
			'both'    => array( 'once', 'monthly' ),
			default   => $campaign->frequencies(),
		};

		return new self(
			$amounts,
			$labels,
			$images,
			$default,
			$custom,
			$min,
			$max,
			$type,
			'fixed' === $type ? $fixed : 0,
			'field' === $type ? $field : '',
			$frequencies,
			(array) $payment->attr( 'methods', array() ),
			$payment->text( 'planName' ),
			(int) $payment->attr( 'stopAfter', 0 ),
			array(
				'layout'         => $amount->text( 'layout' ),
				'columns'        => (string) (int) $amount->attr( 'columns', 0 ),
				'optionType'     => $amount->text( 'optionType' ),
				'icon'           => $amount->text( 'icon' ),
				'recurringPlace' => $payment->text( 'recurringPlace' ),
				'recurringStyle' => $payment->text( 'recurringStyle' ),
				'recurringLabel' => $payment->text( 'recurringLabel' ),
			)
		);
	}

	/**
	 * Whether the donor picks the amount (not fixed, not from a field).
	 */
	public function donor_chooses(): bool {
		return '' === $this->amount_type;
	}

	/**
	 * Whether a payment method may be used by this form.
	 *
	 * @param string       $method   Method ID.
	 * @param list<string> $campaign Methods allowed by the campaign ([]: all).
	 */
	public function allows_method( string $method, array $campaign ): bool {
		$own = array() !== $this->methods ? $this->methods : $campaign;
		return array() === $own || in_array( $method, $own, true );
	}

	/**
	 * Haléře of a crowns attribute (null when not set).
	 *
	 * @param mixed $value Attribute (numeric string of crowns).
	 */
	private static function crowns( mixed $value ): ?int {
		return is_numeric( $value ) && (int) $value > 0 ? (int) $value * 100 : null;
	}
}
