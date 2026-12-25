import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearChanges, editPrice, applyChange, makeDue, removeProducts, scheduleChange, seedProducts, type LabProducts } from './utils/lab';

// SPEC §12 P4, F6: Undo from the Log tab.
const LOG = '/wp-admin/admin.php?page=performant-scheduled-prices&tab=log';

test.describe( 'Undo', () => {
	let lab: LabProducts;

	test.beforeAll( () => {
		lab = seedProducts();
	} );
	test.afterAll( () => {
		clearChanges();
		removeProducts();
	} );
	test.beforeEach( () => clearChanges() );

	function applied( product: number ): void {
		const id = scheduleChange( product, '10.00', '12.00', 3600 );
		makeDue( id );
		applyChange( id );
	}

	test( 'undoes an applied change, once', async ( { page } ) => {
		editPrice( lab.simple, '10.00' );
		applied( lab.simple );
		await page.goto( LOG );
		const row = page.locator( 'table.wp-list-table tbody tr' ).first();
		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await row.getByRole( 'button', { name: 'Undo' } ).click();
		await expect( row.locator( '[data-col="status"]' ) ).toHaveText( 'Undone' );
		await expect( row.getByRole( 'button', { name: 'Undo' } ) ).toHaveCount( 0 );
		await page.reload();
		await expect( page.getByRole( 'button', { name: 'Undo' } ) ).toHaveCount( 0 );
	} );

	test( 'refuses after a hand edit', async ( { page } ) => {
		editPrice( lab.simple, '10.00' );
		applied( lab.simple );
		editPrice( lab.simple, '12.50' );
		await page.goto( LOG );
		const row = page.locator( 'table.wp-list-table tbody tr' ).first();
		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await row.getByRole( 'button', { name: 'Undo' } ).click();
		await expect( row.getByText( 'The price changed since (now 12.50).' ) ).toBeVisible();
		await expect( row.getByRole( 'button', { name: 'Retry' } ) ).toBeVisible();
	} );
} );
