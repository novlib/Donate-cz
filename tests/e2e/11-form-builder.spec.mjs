/**
 * The campaign form is built from blocks in the editor (M12 F7). A new
 * campaign starts with the default form; an own amount and a custom field
 * added in the editor appear in the form on a page.
 */
import { expect, test } from '@playwright/test';
import { watchErrors } from './helpers.mjs';

test.describe.configure( { mode: 'serial' } );

let formPage = '';

test( 'a new campaign gets the form blocks and saves an edited form', async ( {
	page,
} ) => {
	const errors = watchErrors( page );
	await page.goto( '/wp-admin/post-new.php?post_type=dcz_campaign' );
	await page.waitForFunction(
		() =>
			window.wp?.data?.select( 'core/block-editor' )?.getBlocks().length >
			0
	);

	const types = await page.evaluate( () =>
		window.wp.blocks
			.getBlockTypes()
			.map( ( type ) => type.name )
			.filter( ( name ) => name.startsWith( 'dcz-form/' ) )
	);
	expect( types ).toContain( 'dcz-form/form' );
	expect( types ).toContain( 'dcz-form/amount' );
	expect( types ).toContain( 'dcz-form/payment-methods' );

	const outline = await page.evaluate( () => {
		const blocks = window.wp.data.select( 'core/block-editor' ).getBlocks();
		return blocks.map( ( block ) => ( {
			name: block.name,
			lock: block.attributes.lock || null,
			inner: block.innerBlocks.map( ( inner ) => inner.name ),
		} ) );
	} );
	expect( outline ).toHaveLength( 1 );
	expect( outline[ 0 ].name ).toBe( 'dcz-form/form' );
	expect( outline[ 0 ].lock ).toEqual( { move: true, remove: true } );
	expect( outline[ 0 ].inner ).toEqual(
		expect.arrayContaining( [
			'dcz-form/amount',
			'dcz-form/donor-name',
			'dcz-form/email',
			'dcz-form/payment-methods',
			'dcz-form/consent',
			'dcz-form/donate-button',
		] )
	);

	const id = await page.evaluate( async () => {
		const { data, blocks } = window.wp;
		const editor = data.select( 'core/block-editor' );
		const form = editor.getBlocks()[ 0 ];
		const amount = form.innerBlocks.find(
			( block ) => block.name === 'dcz-form/amount'
		);
		data.dispatch( 'core/block-editor' ).updateBlockAttributes(
			amount.clientId,
			{
				layout: 'list',
				amounts: [
					{ amount: 300, label: 'School supplies', image: '' },
					{ amount: 900, label: '', image: '' },
				],
			}
		);
		const index = form.innerBlocks.findIndex(
			( block ) => block.name === 'dcz-form/payment-methods'
		);
		data.dispatch( 'core/block-editor' ).insertBlock(
			blocks.createBlock( 'dcz-form/text', {
				label: 'Member number',
				fieldKey: 'member',
			} ),
			index,
			form.clientId,
			false
		);
		data.dispatch( 'core/editor' ).editPost( {
			title: 'E2E form builder',
			status: 'publish',
		} );
		await data.dispatch( 'core/editor' ).savePost();
		return data.select( 'core/editor' ).getCurrentPostId();
	} );
	expect( id ).toBeGreaterThan( 0 );
	await page.waitForFunction(
		() =>
			! window.wp.data.select( 'core/editor' ).isSavingPost() &&
			! window.wp.data.select( 'core/editor' ).isEditedPostDirty()
	);

	// The stored content holds the form (and nothing the editor would warn about).
	const content = await page.evaluate( () =>
		window.wp.data
			.select( 'core/editor' )
			.getEditedPostAttribute( 'content' )
	);
	expect( content ).toContain( '<!-- wp:dcz-form/form' );
	expect( content ).toContain( '"fieldKey":"member"' );

	formPage = await page.evaluate(
		async ( campaign ) =>
			(
				await window.wp.apiFetch( {
					path: '/wp/v2/pages',
					method: 'POST',
					data: {
						title: 'E2E form builder',
						status: 'publish',
						content: `[donate_form id=${ campaign }]`,
					},
				} )
			).link,
		id
	);
	expect( formPage ).toMatch( /^http/ );
	expect( errors ).toEqual( [] );
} );

test( 'the form on the page has the own amounts and the custom field', async ( {
	browser,
} ) => {
	test.skip( ! formPage, 'The campaign was not saved.' );
	// A visitor, not the administrator.
	const context = await browser.newContext( {
		storageState: { cookies: [], origins: [] },
	} );
	const page = await context.newPage();
	const errors = watchErrors( page );
	await page.goto( formPage );
	const form = page.locator( '[data-dcz-form]' );
	await expect( form.locator( '.dcz-amounts--list' ) ).toHaveCount( 1 );
	await expect(
		form.getByRole( 'radio', { name: /300 Kč/ } )
	).toBeAttached();
	await expect( form ).toContainText( 'School supplies' );
	await expect( form.getByRole( 'radio', { name: /500 Kč/ } ) ).toHaveCount(
		0
	);
	await expect( form.locator( 'input[name="field_member"]' ) ).toBeAttached();
	await expect( form ).toContainText( 'Member number' );
	expect( errors ).toEqual( [] );
	await context.close();
} );
