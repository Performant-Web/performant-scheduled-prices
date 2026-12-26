import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearChanges, editPrice, removeProducts, seedProducts, LabProducts } from './utils/lab';
import { wpCli } from './utils/debug-log';

// SPEC §12 P2/F2: search, enter prices, preview (stores nothing), confirm.
const SCREEN = '/wp-admin/admin.php?page=performant-scheduled-prices&view=schedule';

function dateIn( days: number ): string {
	const d = new Date( Date.now() + days * 86400000 );
	return d.toISOString().slice( 0, 10 );
}

async function addProduct( page, term: string, price: string ) {
	await page.getByLabel( 'Find products by name or SKU' ).fill( term );
	const result = page.locator( '#perfsp-results li' ).first();
	await result.getByRole( 'button', { name: 'Add' } ).click();
	await page.locator( '#perfsp-batch tbody tr' ).last().locator( 'input' ).fill( price );
	await page.getByLabel( 'Find products by name or SKU' ).fill( '' );
}

test.describe( 'Schedule screen', () => {
	let lab: LabProducts;

	test.beforeAll( () => {
		lab = seedProducts();
	} );
	test.afterAll( () => {
		clearChanges();
		removeProducts();
	} );
	test.beforeEach( () => clearChanges() );

	test( 'previews without saving, then confirms', async ( { page } ) => {
		await page.goto( SCREEN );
		await addProduct( page, 'LAB-SIMPLE', '12.00' );
		await addProduct( page, 'LAB-VARIABLE-M', '22.00' );
		await page.getByLabel( 'Date' ).fill( dateIn( 2 ) );
		await page.getByLabel( 'Time', { exact: true } ).fill( '09:00' );
		await page.getByRole( 'button', { name: 'Preview' } ).click();

		const rows = page.locator( '#perfsp-preview-panel tbody tr' );
		await expect( rows ).toHaveCount( 2 );
		await expect( rows.first() ).toContainText( '10.00 → 12.00' );
		await expect( rows.last() ).toContainText( '21.00 → 22.00' );
		await expect( page.locator( '#perfsp-preview-panel h2' ) ).toContainText( '2 products change on' );
		expect( wpCli( 'eval \'echo count( \\Performant\\ScheduledPrices\\Store\\ChangeTable::query( array( "statuses" => array( "pending" ) ) ) );\'' ).trim().split( '\n' ).pop() ).toBe( '0' );

		await page.getByRole( 'button', { name: 'Confirm' } ).click();
		await expect( page.getByText( '2 price changes scheduled.' ) ).toBeVisible();
		await expect( page.locator( 'table.wp-list-table tbody tr' ) ).toHaveCount( 2 );
	} );

	test( 'refuses a time in the past', async ( { page } ) => {
		await page.goto( SCREEN );
		await addProduct( page, 'LAB-SIMPLE', '12.00' );
		await page.getByLabel( 'Date' ).fill( dateIn( -2 ) );
		await page.getByLabel( 'Time', { exact: true } ).fill( '09:00' );
		await page.getByRole( 'button', { name: 'Preview' } ).click();
		await expect( page.locator( '#perfsp-messages' ).getByText( 'Choose a time in the future.' ) ).toBeVisible();
	} );

	test( 'after a stale preview, the re-shown prices can be confirmed', async ( { page } ) => {
		await page.goto( SCREEN );
		await addProduct( page, 'LAB-SIMPLE', '12.00' );
		await page.getByLabel( 'Date' ).fill( dateIn( 2 ) );
		await page.getByLabel( 'Time', { exact: true } ).fill( '09:00' );
		await page.getByRole( 'button', { name: 'Preview' } ).click();
		const rows = page.locator( '#perfsp-preview-panel tbody tr' );
		await expect( rows.first() ).toContainText( '10.00 → 12.00' );

		// The owner's regular price moves after the preview: the first Confirm is refused as stale.
		editPrice( lab.simple, '11.00' );
		await page.getByRole( 'button', { name: 'Confirm' } ).click();
		await expect( rows.first() ).toContainText( '11.00 → 12.00' );
		await expect( rows.first() ).toContainText( 'Changed since the preview' );

		// The second Confirm must go through with the prices now shown, not be refused again.
		await page.getByRole( 'button', { name: 'Confirm' } ).click();
		await expect( page.getByText( '1 price change scheduled.' ) ).toBeVisible();
		await expect( page.locator( 'table.wp-list-table tbody tr' ) ).toHaveCount( 1 );
	} );
} );
