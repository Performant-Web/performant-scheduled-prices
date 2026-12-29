import { test, expect, type Locator, type Page } from '@wordpress/e2e-test-utils-playwright';
import { applyChange, clearChanges, editPrice, removeProducts, scheduleChange, seedProducts, type LabProducts } from '../utils/lab';
import { testsCli } from '../utils/debug-log';

// Org pain suite, admin-visual (QUALITY §3, design-guidance 10 and 12): screenshots of our three screens,
// left-to-right and then right-to-left, in the states the a11y spec checks. Times and dates on the screen
// change every run, so they are masked; the WordPress version in the footer is masked too.
// Baselines live in admin-visual.spec.ts-snapshots/ and are made by the `update-baselines` label
// (visual-baselines.yml), never by hand. The right-to-left fixture is a test-only mu-plugin that the
// spec copies in and removes again.

const SCREEN = '/wp-admin/admin.php?page=performant-scheduled-prices';
const PLUGIN_PATH = 'plugins/performant-scheduled-prices-for-woocommerce/';
const RTL_SRC = `wp-content/${ PLUGIN_PATH }tests/e2e/fixtures/rtl-switch.php`;
const RTL = 'wp-content/mu-plugins/perfsp-rtl-switch.php';

/**
 * Hide what changes between runs: the due date and time in the lists, the date and time inputs, the
 * WordPress version, and the preview's dates (its summary heading, its "when" line and its "when" cell).
 * The preview's dates follow the clock, so they are masked rather than fixed: a fixed clock would hide
 * the same problem in the tests instead of in the screen.
 */
function dynamicParts( page: Page ): Locator[] {
	return [
		page.locator( 'table.wp-list-table tbody td:nth-child(3)' ),
		page.locator( 'input[type="date"], input[type="time"]' ),
		page.locator( '#footer-upgrade' ),
		page.locator( '#perfsp-preview-panel h2' ),
		page.locator( '#perfsp-preview-panel p' ),
		// The batch preview has no tick column, so its "when" cell is the third one (schedule-screen.js, cells.splice).
		page.locator( '#perfsp-preview-panel tbody td:nth-child(3)' ),
	];
}

/** Compare the admin content area with its baseline, masking the dynamic parts. */
async function expectScreen( page: Page, name: string ): Promise< void > {
	await expect( page.locator( '#wpbody-content' ) ).toHaveScreenshot( `${ name }.png`, {
		mask: dynamicParts( page ),
		animations: 'disabled',
		maxDiffPixelRatio: 0.01,
	} );
}

/** The three states, each shot in the current text direction. `lab` is the product the schedule step uses. */
async function shootThreeScreens( page: Page, lab: LabProducts, suffix: string ): Promise< void > {
	await test.step( `pending ${ suffix }`, async () => {
		await page.goto( SCREEN );
		await expect( page.locator( 'table.wp-list-table tbody tr' ) ).toHaveCount( 1 );
		await expectScreen( page, `pending-${ suffix }` );
	} );
	await test.step( `log ${ suffix }`, async () => {
		await page.goto( `${ SCREEN }&tab=log` );
		await expect( page.locator( 'table.wp-list-table tbody tr' ) ).toHaveCount( 1 );
		await expectScreen( page, `log-${ suffix }` );
	} );
	await test.step( `schedule ${ suffix }`, async () => {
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
		await expectScreen( page, `schedule-preview-${ suffix }` );
		// Proof that the masks hide every date: one day later must give the same picture, so the same baseline.
		// Wait for the panel text to change, so the second shot is not of the stale preview.
		const panel = page.locator( '#perfsp-preview-panel' );
		const firstText = await panel.innerText();
		await panel.getByRole( 'button', { name: 'Back to edit' } ).click();
		const laterDay = new Date( Date.now() + 3 * 86400000 ).toISOString().slice( 0, 10 );
		await page.getByLabel( 'Date' ).fill( laterDay );
		await page.getByRole( 'button', { name: 'Preview' } ).click();
		await expect( panel ).not.toHaveText( firstText );
		await expect( page.locator( '#perfsp-preview-panel tbody tr' ) ).toHaveCount( 1 );
		await expectScreen( page, `schedule-preview-${ suffix }` );
	} );
}

/** One pending change, and one applied change for the Log: each screen then has one row, as the a11y spec's states do. */
function seedScreens( lab: LabProducts ): void {
	clearChanges();
	scheduleChange( lab.simple, '10.00', '12.00', 7200 );
	applyChange( scheduleChange( lab.simple, '10.00', '12.00', -600 ) );
}

test.describe( 'Org pain suite: admin visual, left-to-right', () => {
	let lab: LabProducts;

	test.beforeAll( () => {
		lab = seedProducts();
	} );
	test.afterAll( () => {
		clearChanges();
		removeProducts();
	} );

	test( 'our three screens in left-to-right', async ( { page } ) => {
		seedScreens( lab );
		await shootThreeScreens( page, lab, 'ltr' );
	} );
} );

test.describe( 'Org pain suite: admin visual, right-to-left', () => {
	let lab: LabProducts;

	test.beforeAll( () => {
		lab = seedProducts();
		testsCli( `mkdir -p wp-content/mu-plugins && cp ${ RTL_SRC } ${ RTL }` );
	} );
	test.afterAll( () => {
		testsCli( `rm -f ${ RTL }` );
		clearChanges();
		removeProducts();
	} );

	test( 'our three screens in right-to-left', async ( { page } ) => {
		seedScreens( lab );
		await page.goto( SCREEN );
		await expect( page.locator( 'html' ) ).toHaveAttribute( 'dir', 'rtl' );
		await shootThreeScreens( page, lab, 'rtl' );
	} );
} );
