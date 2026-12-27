import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { readFile } from 'fs/promises';
import { clearChanges, removeProducts, scheduleChange, seedProducts, type LabProducts } from './utils/lab';
import { testsCli } from './utils/debug-log';

// SPEC §12 F5: the Pending tab of WooCommerce → Scheduled Prices.
const SCREEN = '/wp-admin/admin.php?page=performant-scheduled-prices';

test.describe( 'Pending list', () => {
	let lab: LabProducts;

	test.beforeAll( () => {
		lab = seedProducts();
	} );
	test.afterAll( () => {
		clearChanges();
		removeProducts();
	} );
	test.beforeEach( () => clearChanges() );

	test( 'lists changes in due order and cancels one', async ( { page } ) => {
		scheduleChange( lab.simple, '10.00', '12.00', 7200 );
		scheduleChange( lab.on_sale, '20.00', '22.00', 3600 );
		await page.goto( SCREEN );
		const rows = page.locator( 'table.wp-list-table tbody tr' );
		await expect( rows ).toHaveCount( 2 );
		await expect( rows.first() ).toContainText( '20.00 → 22.00' );
		await rows.first().getByRole( 'button', { name: 'Cancel' } ).click();
		await expect( rows ).toHaveCount( 1 );
		await expect( rows.first() ).toContainText( '10.00 → 12.00' );
	} );

	test( 'marks an overdue row', async ( { page } ) => {
		scheduleChange( lab.simple, '10.00', '12.00', -600 );
		await page.goto( SCREEN );
		await expect( page.getByText( 'Overdue: runs on the next scheduler tick.' ) ).toBeVisible();
	} );

	test( 'says so when nothing is waiting, and offers Schedule', async ( { page } ) => {
		await page.goto( SCREEN );
		await expect( page.getByText( 'No price changes are waiting.' ) ).toBeVisible();
		await expect( page.getByRole( 'link', { name: 'Schedule' } ).first() ).toBeVisible();
	} );

	// SPEC F14: Export CSV on each tab sends a download, not a page. The unit tests cannot see the headers
	// or the streamed rows, so the browser checks them here.
	test( 'exports the Pending list as a CSV download', async ( { page } ) => {
		scheduleChange( lab.simple, '10.00', '12.00', 7200 );
		const name = testsCli( `wp post get ${ lab.simple } --field=post_title` ).trim();
		await page.goto( SCREEN );
		const download = page.waitForEvent( 'download' );
		await page.getByRole( 'link', { name: 'Export CSV' } ).click();
		const file = await download;
		expect( file.suggestedFilename() ).toMatch( /^scheduled-prices-pending-\d{4}-\d{2}-\d{2}\.csv$/ );
		const text = await readFile( ( await file.path() ) as string, 'utf8' );
		expect( text.startsWith( '﻿' ), 'UTF-8 byte order mark' ).toBe( true );
		expect( text.slice( 1 ).split( /\r?\n/ )[ 0 ] ).toBe( 'product_id,product,old_price,new_price,run_at,run_at_utc,status' );
		expect( text ).toContain( name );
	} );

	test( 'exports the Log as a CSV download', async ( { page } ) => {
		// A cancelled change is settled, so it is in the Log. Cancelling keeps the shop's prices unchanged.
		scheduleChange( lab.simple, '10.00', '12.00', 7200 );
		const name = testsCli( `wp post get ${ lab.simple } --field=post_title` ).trim();
		await page.goto( SCREEN );
		await page.locator( 'table.wp-list-table tbody tr' ).first().getByRole( 'button', { name: 'Cancel' } ).click();
		await page.goto( SCREEN + '&tab=log' );
		const download = page.waitForEvent( 'download' );
		await page.getByRole( 'link', { name: 'Export CSV' } ).click();
		const file = await download;
		expect( file.suggestedFilename() ).toMatch( /^scheduled-prices-log-\d{4}-\d{2}-\d{2}\.csv$/ );
		const text = await readFile( ( await file.path() ) as string, 'utf8' );
		expect( text.startsWith( '﻿' ), 'UTF-8 byte order mark' ).toBe( true );
		expect( text.slice( 1 ).split( /\r?\n/ )[ 0 ] ).toBe( 'product_id,product,old_price,new_price,run_at,run_at_utc,status,ran_at,ran_at_utc,reason' );
		expect( text ).toContain( name );
	} );

	test( 'refuses a customer', async ( { browser } ) => {
		testsCli( 'wp user get perfsp-customer >/dev/null 2>&1 || wp user create perfsp-customer perfsp-customer@example.com --role=customer --user_pass=perfsp-customer-pass' );
		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const page = await context.newPage();
		await page.goto( '/wp-login.php' );
		await page.locator( '#user_login' ).fill( 'perfsp-customer' );
		await page.locator( '#user_pass' ).fill( 'perfsp-customer-pass' );
		await page.locator( '#wp-submit' ).click();
		await page.goto( SCREEN );
		await expect( page.getByText( 'Sorry, you are not allowed to access this page.' ) ).toBeVisible();
		await context.close();
	} );
} );
