import { beforeEach, describe, expect, it, vi } from 'vitest';

/**
 * Markup as rendered by includes/Admin/Tabs.php.
 *
 * @return {string} HTML.
 */
const page = () => `
<form method="post" action="options.php">
	<div class="dcz-intabs" data-dcz-tabs data-dcz-unsaved="unsaved changes">
		<div class="dcz-intabs__list" role="tablist" aria-label="General" data-dcz-tablist hidden>
			<button type="button" role="tab" id="dcz-tab-organization-button" aria-controls="dcz-tab-organization" aria-selected="false" tabindex="-1"><span>Organization</span><span class="dcz-intabs__dot"></span></button>
			<button type="button" role="tab" id="dcz-tab-form-button" aria-controls="dcz-tab-form" aria-selected="false" tabindex="-1"><span>Form</span><span class="dcz-intabs__dot"></span></button>
			<button type="button" role="tab" id="dcz-tab-advanced-button" aria-controls="dcz-tab-advanced" aria-selected="false" tabindex="-1"><span>Advanced</span><span class="dcz-intabs__dot"></span></button>
		</div>
		<section id="dcz-tab-organization" role="tabpanel"><input id="name" name="dcz_settings[organization_name]"></section>
		<section id="dcz-tab-form" role="tabpanel"><input id="version" name="dcz_settings[consent_version]" required></section>
		<section id="dcz-tab-advanced" role="tabpanel"><input id="debug" type="checkbox"></section>
	</div>
	<div class="dcz-savebar"><span data-dcz-savebar-text hidden>You have unsaved changes.</span><button type="submit">Save</button></div>
</form>`;

const load = async ( hash = '' ) => {
	window.history.replaceState(
		null,
		'',
		'/wp-admin/admin.php?page=donate-cz-settings' + hash
	);
	document.body.innerHTML = page();
	vi.resetModules();
	await import( '../../assets/js/admin.js' );
};
const tab = ( key ) => document.getElementById( `dcz-tab-${ key }-button` );
const panel = ( key ) => document.getElementById( `dcz-tab-${ key }` );

beforeEach( () => window.sessionStorage.clear() );

describe( 'settings tabs', () => {
	it( 'shows the tab list and only the first panel', async () => {
		await load();
		expect( document.querySelector( '[data-dcz-tablist]' ).hidden ).toBe(
			false
		);
		expect( tab( 'organization' ).getAttribute( 'aria-selected' ) ).toBe(
			'true'
		);
		expect( tab( 'organization' ).tabIndex ).toBe( 0 );
		expect( panel( 'organization' ).hidden ).toBe( false );
		expect( panel( 'form' ).hidden ).toBe( true );
		expect( panel( 'advanced' ).hidden ).toBe( true );
	} );

	it( 'opens the tab from the address and writes the chosen one', async () => {
		await load( '#advanced' );
		expect( panel( 'advanced' ).hidden ).toBe( false );
		tab( 'form' ).click();
		expect( panel( 'form' ).hidden ).toBe( false );
		expect( panel( 'advanced' ).hidden ).toBe( true );
		expect( window.location.hash ).toBe( '#form' );
	} );

	it( 'moves with the arrow keys, Home and End', async () => {
		await load();
		tab( 'organization' ).focus();
		const key = ( name ) =>
			document.querySelector( '[data-dcz-tablist]' ).dispatchEvent(
				new window.KeyboardEvent( 'keydown', {
					key: name,
					bubbles: true,
				} )
			);
		key( 'ArrowRight' );
		expect( document.activeElement ).toBe( tab( 'form' ) );
		key( 'End' );
		expect( document.activeElement ).toBe( tab( 'advanced' ) );
		key( 'ArrowRight' );
		expect( document.activeElement ).toBe( tab( 'organization' ) );
		key( 'ArrowLeft' );
		expect( panel( 'advanced' ).hidden ).toBe( false );
	} );

	it( 'marks the tab with an unsaved change and shows the note', async () => {
		await load();
		document
			.getElementById( 'debug' )
			.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );
		expect(
			tab( 'advanced' ).classList.contains( 'dcz-intabs__tab--dirty' )
		).toBe( true );
		expect( tab( 'advanced' ).textContent ).toContain(
			'(unsaved changes)'
		);
		expect(
			tab( 'form' ).classList.contains( 'dcz-intabs__tab--dirty' )
		).toBe( false );
		expect(
			document.querySelector( '[data-dcz-savebar-text]' ).hidden
		).toBe( false );
	} );

	it( 'opens the tab of a field the browser refuses', async () => {
		await load();
		document
			.getElementById( 'version' )
			.dispatchEvent( new window.Event( 'invalid' ) );
		expect( panel( 'form' ).hidden ).toBe( false );
	} );

	it( 'keeps the open tab across the save redirect', async () => {
		await load( '#advanced' );
		document
			.querySelector( 'form' )
			.dispatchEvent(
				new window.Event( 'submit', { cancelable: true } )
			);
		await load();
		expect( panel( 'advanced' ).hidden ).toBe( false );
		await load();
		expect( panel( 'organization' ).hidden ).toBe( false );
	} );
	it( 'ignores fields of another form and asks before a confirmed action', async () => {
		await load();
		const panelForm = panel( 'form' );
		panelForm.insertAdjacentHTML(
			'beforeend',
			'<input id="key" form="other"><button id="drop" type="button" data-dcz-confirm="Sure?">Drop</button>'
		);
		document.body.insertAdjacentHTML(
			'beforeend',
			'<form id="other"></form>'
		);
		document
			.getElementById( 'key' )
			.dispatchEvent( new window.Event( 'input', { bubbles: true } ) );
		expect(
			tab( 'form' ).classList.contains( 'dcz-intabs__tab--dirty' )
		).toBe( false );

		const confirm = vi.spyOn( window, 'confirm' ).mockReturnValue( false );
		const click = new window.MouseEvent( 'click', {
			bubbles: true,
			cancelable: true,
		} );
		document.getElementById( 'drop' ).dispatchEvent( click );
		expect( confirm ).toHaveBeenCalledWith( 'Sure?' );
		expect( click.defaultPrevented ).toBe( true );
		confirm.mockRestore();
	} );
} );
