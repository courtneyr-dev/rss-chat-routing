// Uses the rss.chat panel in a real browser: chooses Include, saves a draft, reloads, and checks
// what came back. RSS Chat isn't connected to an account and the post stays a draft, so nothing
// is sent.
//
// Usage: node tests/minimum-editor.mjs <site address>
// Run by tests/minimum-editor.sh against the oldest supported WordPress.
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

// require() reads NODE_PATH, so this repository needs no package.json for one test.
const { chromium } = createRequire( import.meta.url )( 'playwright' );

const site = process.argv[ 2 ];
const browser = await chromium.launch();
const errors = [];
try {
	const page = await browser.newPage( { viewport: { width: 1440, height: 1200 } } );
	page.setDefaultTimeout( 15_000 );
	page.on( 'pageerror', ( error ) => errors.push( error.message ) );

	const include = page.getByRole( 'radio', { name: 'Include in RSS Chat' } );
	const openPanel = async ( path ) => {
		await page.goto( site + path );
		await page.waitForFunction( () => window.wp?.data?.select( 'core/editor' )?.getCurrentPostId() );
		await page.waitForFunction( () => window.wp.data.select( 'core/editor' ).__unstableIsEditorReady() );
		await page.evaluate( () =>
			window.wp.data.dispatch( 'core/edit-post' ).openGeneralSidebar( 'edit-post/document' )
		);
		const toggle = page.getByRole( 'button', { name: 'rss.chat', exact: true } );
		await toggle.waitFor();
		if ( ( await toggle.getAttribute( 'aria-expanded' ) ) !== 'true' ) {
			await toggle.click();
		}
		await include.waitFor();
	};

	await openPanel( '/wp-admin/post-new.php' );
	assert.equal( await include.isChecked(), false, 'A new post starts with no choice' );
	await include.check();
	await page.getByText( 'Included by this post’s override.' ).first().waitFor();

	const post = await page.evaluate( async () => {
		const { dispatch, select } = window.wp.data;
		dispatch( 'core/editor' ).editPost( { title: 'Oldest WordPress' } );
		dispatch( 'core/block-editor' ).insertBlocks(
			window.wp.blocks.createBlock( 'core/paragraph', { content: 'A sentence.' } )
		);
		await Promise.race( [
			dispatch( 'core/editor' ).savePost(),
			new Promise( ( resolve, reject ) =>
				setTimeout( () => reject( new Error( 'The post took over 30 seconds to save' ) ), 30_000 )
			),
		] );
		return {
			saved: select( 'core/editor' ).didPostSaveRequestSucceed(),
			id: select( 'core/editor' ).getCurrentPostId(),
		};
	} );
	assert.equal( post.saved, true, 'The post did not save' );

	await openPanel( `/wp-admin/post.php?post=${ post.id }&action=edit` );
	assert.equal( await include.isChecked(), true, 'The saved choice did not come back' );
	const blocks = await page.evaluate( () =>
		window.wp.data.select( 'core/block-editor' ).getBlocks().map( ( { name, isValid } ) => ( { name, isValid } ) )
	);
	assert.deepEqual( blocks, [ { name: 'core/paragraph', isValid: true } ] );
	assert.deepEqual( errors, [], 'JavaScript errors in the editor' );
} catch ( error ) {
	console.error( error.message, '\nJavaScript errors in the editor:', errors );
	process.exitCode = 1;
} finally {
	await browser.close();
}
