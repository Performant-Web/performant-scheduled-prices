import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearChanges, removeProducts, seedProducts } from './utils/lab';
import { wpCli } from './utils/debug-log';

// SPEC §12 F13: choose a CSV file, preview it, confirm the valid rows.
const SCREEN = '/wp-admin/admin.php?page=performant-scheduled-prices&view=schedule';

// The screen reads dates in store time, so the spec takes its base date from the store, not from the runner's clock.
let storeDate = '';

function dateIn( days: number ): string {
	return new Date( Date.parse( storeDate + 'T00:00:00Z' ) + days * 86400000 ).toISOString().slice( 0, 10 );
}

function changeCount(): string {
	return wpCli( 'eval \'global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}perfsp_changes" );\'' ).trim().split( '\n' ).pop() ?? '';
}

test.describe( 'CSV import on the schedule screen', () => {
	test.beforeAll( () => {
		storeDate = wpCli( 'eval \'echo wp_date( "Y-m-d", time() + 30 * DAY_IN_SECONDS );\'' ).trim().split( '\n' ).pop() ?? '';
		clearChanges();
		removeProducts();
	} );
	test.afterAll( () => {
		clearChanges();
		removeProducts();
	} );

	test( 'previews a file, refuses one row, confirms the rest', async ( { page } ) => {
		const lab = seedProducts();
		const sku = wpCli( `eval 'echo wc_get_product( ${ lab.batch[ 0 ] } )->get_sku();'` ).trim().split( '\n' ).pop();
		const csv = [
			'product,new_price,run_at',
			`${ lab.simple },12.00,`,
			`${ sku },15.00,${ dateIn( 2 ) } 10:30`,
			'NO-SUCH-SKU,9.00,',
		];

		await page.goto( SCREEN );
		await page.getByLabel( 'Or import a CSV file' ).setInputFiles( {
			name: 'prices.csv',
			mimeType: 'text/csv',
			buffer: Buffer.from( csv.join( '\n' ) ),
		} );
		await expect( page.locator( '#perfsp-import-name' ) ).toContainText( 'prices.csv, read when you press Preview' );
		await page.getByLabel( 'Date' ).fill( dateIn( 1 ) );
		await page.getByLabel( 'Time', { exact: true } ).fill( '09:00' );
		const before = changeCount();
		await page.getByRole( 'button', { name: 'Preview' } ).click();

		await expect( page.locator( '#perfsp-preview-panel tbody tr' ) ).toHaveCount( 2 );
		await expect( page.locator( '#perfsp-preview-panel thead' ) ).toContainText( 'When' );
		await expect( page.locator( '#perfsp-refused' ) ).toContainText( 'NO-SUCH-SKU' );
		await expect( page.locator( '#perfsp-refused' ) ).toContainText( 'No product with this id or SKU.' );
		expect( changeCount() ).toBe( before );

		await page.getByRole( 'button', { name: 'Confirm' } ).click();
		await expect( page.getByText( '2 price changes scheduled.' ) ).toBeVisible();
		const rows = page.locator( 'table.wp-list-table tbody tr' );
		await expect( rows ).toHaveCount( 2 );
		// The SKU row kept its own time; the id row had none and took the screen's 09:00.
		await expect( rows.filter( { hasText: '10:30' } ) ).toHaveCount( 1 );
		await expect( rows.filter( { hasText: '09:00' } ) ).toHaveCount( 1 );
	} );
} );
