// Amount and Payment methods block options in the browser (M12 F7c):
// the "monthly" checkbox and an amount from another field.
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';

const config = {
	campaign: 7,
	min: 20000,
	max: 10000000,
	cardMin: 10000,
	currency: 'CZK',
	layout: 'single',
	amountType: 'field',
	fixed: 0,
	field: 'tickets',
	methods: [
		{
			id: 'card',
			feeBp: 0,
			feeFixed: 0,
			min: 0,
			max: 0,
			once: true,
			monthly: true,
		},
	],
	i18n: {
		required: 'Required.',
		invalid: 'Invalid.',
		amount: 'Amount.',
		amountMin: 'At least %s.',
		consent: 'Consent.',
		method: 'Method.',
		fixErrors: 'Fix.',
	},
};

const markup = `
<div data-dcz-form data-dcz-api="https://example.org/api/" data-dcz-config='${ JSON.stringify( config ) }'>
<form class="dcz-form" novalidate>
<fieldset class="dcz-step" data-dcz-step="1"><div class="dcz-blocks">
<div class="dcz-block"><input type="number" name="field_tickets" data-dcz-custom="tickets" value="150"><p data-dcz-error="field_tickets" hidden></p></div>
<div class="dcz-block dcz-block--amount"><p data-dcz-error="amount" hidden></p><p data-dcz-summary></p></div>
<div class="dcz-block"><input type="text" name="first_name" value="Jana"><input type="text" name="last_name" value="Nováková"><input type="email" name="email" value="jana@example.org"></div>
<div class="dcz-block"><div class="dcz-field--check"><input type="checkbox" name="frequency" value="monthly"></div>
<input type="radio" name="method" value="card" checked></div>
<div class="dcz-block"><input type="checkbox" name="consent" value="1" checked></div>
<div class="dcz-block"><button type="submit" data-dcz-submit>Donate</button></div>
</div></fieldset>
<p data-dcz-status></p>
</form></div>`;

const error = ( name ) =>
	document.querySelector( `[data-dcz-error="${ name }"]` );

describe( 'form offer in the browser', () => {
	beforeAll( async () => {
		document.body.innerHTML = markup;
		await import( '../../assets/js/donate-cz.js' );
	} );

	afterEach( () => {
		vi.unstubAllGlobals();
	} );

	it( 'takes the amount from the field and the frequency from the checkbox', async () => {
		const bodies = [];
		vi.stubGlobal(
			'fetch',
			vi.fn( ( url, options ) => {
				if ( url.endsWith( 'session' ) ) {
					return Promise.resolve( {
						status: 200,
						json: () =>
							Promise.resolve( {
								token: 'v1.t',
								min_seconds: 0,
							} ),
					} );
				}
				bodies.push( JSON.parse( options.body ) );
				return Promise.resolve( {
					status: 422,
					json: () =>
						Promise.resolve( { ok: false, message: 'Stop.' } ),
				} );
			} )
		);
		const form = document.querySelector( 'form' );

		form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		expect( error( 'amount' ).textContent ).toMatch( /^At least 200/ );
		expect( bodies ).toHaveLength( 0 );

		document.querySelector( '[name="field_tickets"]' ).value = '450';
		document.querySelector( '[name="frequency"]' ).checked = true;
		form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await vi.waitFor( () => expect( bodies ).toHaveLength( 1 ) );
		expect( bodies[ 0 ].amount ).toBe( 45000 );
		expect( bodies[ 0 ].frequency ).toBe( 'monthly' );
		expect( bodies[ 0 ].fields ).toEqual( { tickets: '450' } );

		document.querySelector( '[name="frequency"]' ).checked = false;
		form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await vi.waitFor( () => expect( bodies ).toHaveLength( 2 ) );
		expect( bodies[ 1 ].frequency ).toBe( 'once' );
	} );
} );
