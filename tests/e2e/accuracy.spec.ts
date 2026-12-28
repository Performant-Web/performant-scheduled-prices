import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { applyChange, clearChanges, editPrice, makeDue, removeProducts, scheduleChange, seedProducts, type LabProducts } from './utils/lab';
import { testsCli } from './utils/debug-log';

// Accuracy (release gate, QUALITY §8): what the Pending and Log tabs, the Undo confirmation and the
// skipped notice say, compared with the changes table and WooCommerce, read here by WP-CLI and never
// through the plugin's own helpers.
const PENDING = '/wp-admin/admin.php?page=performant-scheduled-prices';
const LOG = `${ PENDING }&tab=log`;

/** One SQL query on the site's database; the first column of the first row, as text. */
function sql( query: string ): string {
	const out = testsCli( `wp db query "${ query.replace( /"/g, '\\"' ).replace( /\{p\}/g, '$(wp db prefix)' ) }" --skip-column-names` );
	return out.trim().split( '\n' )[ 0 ].trim();
}

function countWhere( where: string ): number {
	return parseInt( sql( `SELECT COUNT(*) FROM {p}perfsp_changes WHERE ${ where }` ), 10 );
}

/** The product's price as WooCommerce reports it. */
function wcPrice( id: number ): string {
	return testsCli( `wp wc product get ${ id } --field=price --user=1` ).trim();
}

test.describe( 'Accuracy: the screens against the table and WooCommerce', () => {
	let lab: LabProducts;
	let appliedId: number;
	let skippedId: number;
	let pendingId: number;

	test.beforeAll( () => {
		lab = seedProducts();
	} );
	test.afterAll( () => {
		clearChanges();
		removeProducts();
	} );
	test.beforeEach( () => {
		clearChanges();
		editPrice( lab.simple, '10.00' );
		editPrice( lab.external, '25.00' );

		// Applied: simple, 10.00 → 12.00.
		appliedId = scheduleChange( lab.simple, '10.00', '12.00', 3600 );
		makeDue( appliedId );
		applyChange( appliedId );

		// Skipped: external, edited by hand to 26.00 before it ran.
		skippedId = scheduleChange( lab.external, '25.00', '27.00', 3600 );
		editPrice( lab.external, '26.00' );
		makeDue( skippedId );
		applyChange( skippedId );

		// Pending: on sale product, 10.00 → 11.00 in an hour.
		pendingId = scheduleChange( lab.on_sale, '10.00', '11.00', 3600 );

		// A skipped row older than the notice's seven days: the notice must leave it out.
		const old = scheduleChange( lab.on_sale, '10.00', '9.00', -10 * 86400 );
		testsCli( `wp eval '\\Performant\\ScheduledPrices\\Store\\ChangeTable::transition( ${ old }, "pending", "skipped", array( "reason" => "Old skip." ) );'` );
	} );
	test.afterEach( () => {
		clearChanges();
	} );

	test( 'the set-up is the state the other checks assume', () => {
		expect( sql( `SELECT status FROM {p}perfsp_changes WHERE id = ${ appliedId }` ) ).toBe( 'applied' );
		expect( sql( `SELECT status FROM {p}perfsp_changes WHERE id = ${ skippedId }` ) ).toBe( 'skipped' );
		expect( sql( `SELECT status FROM {p}perfsp_changes WHERE id = ${ pendingId }` ) ).toBe( 'pending' );
	} );

	test( 'Pending lists as many rows as the table has waiting', async ( { page } ) => {
		const waiting = countWhere( "status IN ('pending','applying')" );
		expect( waiting ).toBe( 1 );
		await page.goto( PENDING );
		await expect( page.locator( 'table.wp-list-table tbody tr' ) ).toHaveCount( waiting );
		await expect( page.locator( 'table.wp-list-table tbody tr' ).first() ).toContainText( '10.00 → 11.00' );
	} );

	test( 'Log lists as many rows as the table has settled, and the applied price is the product\'s', async ( { page } ) => {
		const settled = countWhere( "status IN ('applied','skipped','cancelled','undone')" );
		expect( settled ).toBe( 3 );
		await page.goto( LOG );
		const rows = page.locator( 'table.wp-list-table tbody tr' );
		await expect( rows ).toHaveCount( settled );

		const applied = page.locator( `tr[data-id="${ appliedId }"]` );
		await expect( applied.locator( '[data-col="status"]' ) ).toHaveText( 'Applied' );
		await expect( applied ).toContainText( sql( `SELECT new_price FROM {p}perfsp_changes WHERE id = ${ appliedId }` ) );
		expect( Number( wcPrice( lab.simple ) ) ).toBe( Number( sql( `SELECT new_price FROM {p}perfsp_changes WHERE id = ${ appliedId }` ) ) );
		await expect( applied ).toContainText( Number( wcPrice( lab.simple ) ).toFixed( 2 ) );

		// The skipped one left the hand-edited price alone.
		expect( Number( wcPrice( lab.external ) ) ).toBe( 26 );
		await expect( page.locator( `tr[data-id="${ skippedId }"] [data-col="status"]` ) ).toHaveText( 'Skipped' );
	} );

	test( 'the Undo confirmation names the old price in the row and the product holds the new one', async ( { page } ) => {
		const oldPrice = sql( `SELECT old_price FROM {p}perfsp_changes WHERE id = ${ appliedId }` );
		const newPrice = sql( `SELECT new_price FROM {p}perfsp_changes WHERE id = ${ appliedId }` );
		expect( Number( wcPrice( lab.simple ) ) ).toBe( Number( newPrice ) );

		await page.goto( LOG );
		const button = page.locator( `tr[data-id="${ appliedId }"]` ).getByRole( 'button', { name: 'Undo' } );
		await expect( button ).toHaveAttribute( 'data-confirm', `Put the old price back (${ oldPrice })?` );

		let asked = '';
		page.once( 'dialog', ( dialog ) => {
			asked = dialog.message();
			void dialog.accept();
		} );
		await button.click();
		await expect( page.locator( `tr[data-id="${ appliedId }"] [data-col="status"]` ) ).toHaveText( 'Undone' );
		expect( asked ).toContain( oldPrice );
		expect( Number( wcPrice( lab.simple ) ) ).toBe( Number( oldPrice ) );
		expect( sql( `SELECT status FROM {p}perfsp_changes WHERE id = ${ appliedId }` ) ).toBe( 'undone' );
	} );

	test( 'the skipped notice names the rows skipped in the last seven days, and no others', async ( { page } ) => {
		const recent = countWhere( "status = 'skipped' AND run_at_gmt >= UTC_TIMESTAMP() - INTERVAL 7 DAY" );
		expect( recent ).toBe( 1 );
		await page.goto( PENDING );
		const notice = page.locator( '[data-perfsp-notice]' );
		await expect( notice.locator( 'li' ) ).toHaveCount( recent );
		await expect( notice ).toContainText( sql( `SELECT product_name FROM {p}perfsp_changes WHERE id = ${ skippedId }` ) );
		await expect( notice ).not.toContainText( 'Old skip.' );
	} );
} );
