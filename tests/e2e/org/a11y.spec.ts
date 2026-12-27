import path from 'node:path';
import { test, expect, type Page } from '@wordpress/e2e-test-utils-playwright';
import { applyChange, clearChanges, editPrice, removeProducts, scheduleChange, seedProducts, type LabProducts } from '../utils/lab';

// Org pain suite, a11y (QUALITY §3, STANDARDS §1 item 5): axe-core on each of our three screens, in the
// state a shop owner first meets it. Only #wpbody-content is checked, so WordPress's own chrome is out of
// scope. Serious and critical violations fail the spec; moderate and minor ones are attached to the report.
// axe-core comes from the dev image's node_modules (bin/dev links it into the plugin), not a new dependency.

const SCREEN = '/wp-admin/admin.php?page=performant-scheduled-prices';
const TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa' ];
const AXE = path.join( process.cwd(), 'node_modules/axe-core/axe.min.js' );

type Finding = { id: string; impact: string | null; help: string; nodes: string[] };

/** Run axe on the admin content area and return every violation, with the first few offending selectors. */
async function axeViolations( page: Page ): Promise< Finding[] > {
	await page.addScriptTag( { path: AXE } );
	return page.evaluate( async ( tags ) => {
		const axe = ( window as unknown as { axe: { run: ( context: string, options: object ) => Promise< { violations: any[] } > } } ).axe;
		const result = await axe.run( '#wpbody-content', { runOnly: { type: 'tag', values: tags } } );
		return result.violations.map( ( v ) => ( {
			id: v.id,
			impact: v.impact,
			help: v.help,
			nodes: v.nodes.slice( 0, 5 ).map( ( n: { target: string[] } ) => n.target.join( ' ' ) ),
		} ) );
	}, TAGS );
}

/** Check one screen: attach everything axe found, fail on serious or critical. */
async function expectNoSeriousViolations( page: Page, name: string ): Promise< void > {
	const found = await axeViolations( page );
	await test.info().attach( `axe-${ name }.json`, { body: JSON.stringify( found, null, 2 ), contentType: 'application/json' } );
	const failing = found.filter( ( v ) => v.impact === 'serious' || v.impact === 'critical' );
	expect( failing, `${ name }: no serious or critical violation` ).toEqual( [] );
}

test.describe( 'Org pain suite: accessibility', () => {
	let lab: LabProducts;

	test.beforeAll( () => {
		lab = seedProducts();
	} );
	test.afterAll( () => {
		clearChanges();
		removeProducts();
	} );
	test.beforeEach( () => clearChanges() );

	test( 'Pending screen with one pending change', async ( { page } ) => {
		scheduleChange( lab.simple, '10.00', '12.00', 7200 );
		await page.goto( SCREEN );
		await expect( page.locator( 'table.wp-list-table tbody tr' ) ).toHaveCount( 1 );
		await expectNoSeriousViolations( page, 'pending' );
	} );

	test( 'Log screen with one applied row and the Log settings form', async ( { page } ) => {
		const id = scheduleChange( lab.simple, '10.00', '12.00', -600 );
		applyChange( id );
		await page.goto( `${ SCREEN }&tab=log` );
		await expect( page.locator( 'table.wp-list-table tbody tr' ) ).toHaveCount( 1 );
		await expectNoSeriousViolations( page, 'log' );
	} );

	test( 'Schedule screen after a search and one Preview', async ( { page } ) => {
		editPrice( lab.simple, '10.00' );
		await page.goto( `${ SCREEN }&view=schedule` );
		await page.getByLabel( 'Find products by name or SKU' ).fill( 'LAB-SIMPLE' );
		await page.locator( '#perfsp-results li' ).first().getByRole( 'button', { name: 'Add' } ).click();
		await page.locator( '#perfsp-batch tbody tr' ).last().locator( 'input' ).fill( '12.00' );
		const day = new Date( Date.now() + 2 * 86400000 ).toISOString().slice( 0, 10 );
		await page.getByLabel( 'Date' ).fill( day );
		await page.getByLabel( 'Time', { exact: true } ).fill( '09:00' );
		await page.getByRole( 'button', { name: 'Preview' } ).click();
		await expect( page.locator( '#perfsp-preview-panel tbody tr' ) ).toHaveCount( 1 );
		await expectNoSeriousViolations( page, 'schedule-preview' );
	} );
} );
