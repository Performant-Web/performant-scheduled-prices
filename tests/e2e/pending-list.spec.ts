import { test, expect } from '@wordpress/e2e-test-utils-playwright';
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
