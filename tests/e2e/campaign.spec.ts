import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearChanges } from './utils/lab';
import { wpCli } from './utils/debug-log';

// SPEC §12 F12: choose a category, preview it, untick a row, confirm.
const SCREEN = '/wp-admin/admin.php?page=performant-scheduled-prices&view=schedule';
const TERM = 'Perfsp Campaign Lab';

function dateIn( days: number ): string {
	return new Date( Date.now() + days * 86400000 ).toISOString().slice( 0, 10 );
}

function pendingCount(): string {
	return wpCli( 'eval \'echo count( \\Performant\\ScheduledPrices\\Store\\ChangeTable::query( array( "statuses" => array( "pending" ) ) ) );\'' ).trim().split( '\n' ).pop() ?? '';
}

function seedCategory(): void {
	wpCli(
		'eval \'$t = wp_insert_term( "' + TERM + '", "product_cat" ); '
			+ 'foreach ( array( 1, 2, 3, 4 ) as $n ) { '
			+ '$p = new WC_Product_Simple(); $p->set_name( "Campaign lab " . $n ); $p->set_sku( "CAMP-LAB-" . $n ); '
			+ '$p->set_regular_price( "10.00" ); $p->set_status( 4 === $n ? "draft" : "publish" ); '
			+ '$p->set_category_ids( array( $t["term_id"] ) ); $p->save(); }\''
	);
}

function removeCategory(): void {
	wpCli(
		'eval \'foreach ( wc_get_products( array( "limit" => -1, "status" => "any", "sku" => "" ) ) as $p ) { '
			+ 'if ( 0 === strpos( (string) $p->get_sku(), "CAMP-LAB-" ) ) { $p->delete( true ); } } '
			+ '$t = get_term_by( "name", "' + TERM + '", "product_cat" ); if ( $t ) { wp_delete_term( $t->term_id, "product_cat" ); }\''
	);
}

test.describe( 'Campaign on the schedule screen', () => {
	test.beforeAll( () => {
		removeCategory();
		seedCategory();
	} );
	test.afterAll( () => {
		clearChanges();
		removeCategory();
	} );
	test.beforeEach( () => clearChanges() );

	test( 'chooses a category, unticks a row, confirms the rest', async ( { page } ) => {
		await page.goto( SCREEN );
		await page.getByLabel( 'Or choose a category or tag' ).fill( 'Campaign Lab' );
		await page.locator( '#perfsp-term-results li', { hasText: TERM } ).getByRole( 'button', { name: 'Choose' } ).click();
		await page.getByLabel( 'Rule', { exact: true } ).selectOption( 'raise_percent' );
		await page.getByLabel( 'By', { exact: true } ).fill( '10' );
		await page.getByLabel( 'Date' ).fill( dateIn( 2 ) );
		await page.getByLabel( 'Time', { exact: true } ).fill( '09:00' );
		await page.getByRole( 'button', { name: 'Preview' } ).click();

		const rows = page.locator( '#perfsp-preview-panel tbody tr' );
		await expect( rows ).toHaveCount( 3 );
		await expect( page.locator( '#perfsp-left-out' ) ).toContainText( '1 left out: 1 not published' );
		expect( pendingCount() ).toBe( '0' );

		await rows.first().getByRole( 'checkbox' ).uncheck();
		await expect( page.locator( '#perfsp-count' ) ).toContainText( '2 of 3 ticked' );
		await page.getByRole( 'button', { name: 'Confirm' } ).click();

		await expect( page.getByText( '2 price changes scheduled.' ) ).toBeVisible();
		await expect( page.locator( 'table.wp-list-table tbody tr' ) ).toHaveCount( 2 );
	} );
} );
