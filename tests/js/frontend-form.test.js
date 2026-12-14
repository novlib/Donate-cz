// Donation form built from blocks (M12 F7): each step is checked by what
// it contains, and the form's own fields are sent under "fields".
import { afterEach, beforeAll, describe, expect, it, vi } from 'vitest';

const config = {
	campaign: 7,
	min: 10000,
	max: 10000000,
	cardMin: 10000,
	currency: 'CZK',
	layout: 'stepper',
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
		email: 'E-mail.',
		consent: 'Consent.',
		method: 'Method.',
		amount: 'Amount.',
		fixErrors: 'Fix.',
	},
};

// The markup FormRenderer prints for: amount, member number, page break,
// name, e-mail, volunteer checkbox, payment methods, consent, button.
const markup = `
<div class="dcz-root dcz-form-wrap" data-dcz-form data-dcz-api="https://example.org/api/" data-dcz-config='${ JSON.stringify( config ) }'>
<form class="dcz-form" novalidate data-dcz-step-count="2">
<fieldset class="dcz-step" data-dcz-step="1"><legend class="dcz-step__title">Gift</legend><div class="dcz-blocks">
<div class="dcz-block dcz-block--amount"><label><input type="radio" name="amount_choice" value="50000" checked></label><input type="text" name="amount_custom" value=""><p data-dcz-error="amount" hidden></p></div>
<div class="dcz-block dcz-block--text"><input type="text" name="field_member" data-dcz-custom="member" required data-dcz-message="Four digits, please." pattern="[0-9]{4}" value=""><p data-dcz-error="field_member" hidden></p></div>
<div class="dcz-nav"><button type="button" data-dcz-next>Continue</button></div>
</div></fieldset>
<fieldset class="dcz-step" data-dcz-step="2" hidden><legend class="dcz-step__title">You</legend><div class="dcz-blocks">
<div class="dcz-block"><input type="text" name="first_name" required value="Jana"><input type="text" name="last_name" required value="Nováková"></div>
<div class="dcz-block"><input type="email" name="email" required value="jana@example.org"><p data-dcz-error="email" hidden></p></div>
<div class="dcz-block dcz-block--checkbox"><input type="checkbox" name="field_volunteer" data-dcz-custom="volunteer" value="1"></div>
<div class="dcz-block"><input type="radio" name="method" value="card" checked></div>
<div class="dcz-block"><input type="checkbox" name="consent" value="1" required><p data-dcz-error="consent" hidden></p></div>
<div class="dcz-block"><button type="submit" data-dcz-submit>Donate</button></div>
</div></fieldset>
<p data-dcz-status></p>
</form></div>`;

const error = ( name ) =>
	document.querySelector( `[data-dcz-error="${ name }"]` );
const step = ( n ) => document.querySelector( `[data-dcz-step="${ n }"]` );

describe( 'frontend form', () => {
	beforeAll( async () => {
		document.body.innerHTML = markup;
		await import( '../../assets/js/donate-cz.js' );
	} );

	afterEach( () => {
		vi.unstubAllGlobals();
	} );

	it( 'checks the own fields of the step before moving on', () => {
		const next = document.querySelector( '[data-dcz-next]' );
		const member = document.querySelector( '[name="field_member"]' );

		next.click();
		expect( error( 'field_member' ).textContent ).toBe(
			'Four digits, please.'
		);
		expect( step( 2 ).hidden ).toBe( true );

		member.value = '12a4';
		next.click();
		expect( error( 'field_member' ).textContent ).toBe(
			'Four digits, please.'
		);
		expect( step( 2 ).hidden ).toBe( true );

		member.value = '1234';
		next.click();
		expect( step( 2 ).hidden ).toBe( false );
		expect( step( 1 ).hidden ).toBe( true );
	} );

	it( 'sends the own fields and shows server errors in their step', async () => {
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
						Promise.resolve( {
							ok: false,
							message: 'Check it.',
							fields: { field_member: 'Unknown member.' },
						} ),
				} );
			} )
		);
		document.querySelector( '[name="field_volunteer"]' ).checked = true;
		const form = document.querySelector( 'form' );

		form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		expect( error( 'consent' ).textContent ).toBe( 'Consent.' );
		expect( bodies ).toHaveLength( 0 );

		document.querySelector( '[name="consent"]' ).checked = true;
		form.dispatchEvent( new Event( 'submit', { cancelable: true } ) );
		await vi.waitFor( () => expect( bodies ).toHaveLength( 1 ) );
		expect( bodies[ 0 ].fields ).toEqual( {
			member: '1234',
			volunteer: true,
		} );
		expect( bodies[ 0 ].amount ).toBe( 50000 );

		await vi.waitFor( () =>
			expect( error( 'field_member' ).textContent ).toBe(
				'Unknown member.'
			)
		);
		expect( step( 1 ).hidden ).toBe( false );
	} );
} );
