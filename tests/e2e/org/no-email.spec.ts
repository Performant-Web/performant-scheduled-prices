import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { applyChange, clearChanges, editPrice, makeDue, removeProducts, scheduleChange, seedProducts, type LabProducts } from '../utils/lab';
import { testsCli, wpCli } from '../utils/debug-log';
import { mainFlow, setPluginStatus } from '../utils/main-flow';

// Org pain suite, no-email (QUALITY §3, SPEC §7 "Not doing": no email on apply; v0.1 names no email, so the
// allowed list is empty). The test-only mu-plugin tests/e2e/fixtures/mail-logger.php notes every pre_wp_mail
// with its call stack. The main flow here is: log in, schedule a change, let it apply, undo it from the Log tab,
// and save the Log settings. Any wp_mail() call that comes from our files fails the spec.
const OURS = 'plugins/performant-scheduled-prices-for-woocommerce/';
const LOGGER_SRC = `wp-content/${ OURS }tests/e2e/fixtures/mail-logger.php`;
const LOGGER = 'wp-content/mu-plugins/perfsp-mail-logger.php';
const MAIL_LOG = 'wp-content/perfsp-mail.jsonl';
const LOG = '/wp-admin/admin.php?page=performant-scheduled-prices&tab=log';

type Mail = { subject: string; callers: string[] };

function mailLog(): Mail[] {
	const out = testsCli( `cat ${ MAIL_LOG } 2>/dev/null || true; rm -f ${ MAIL_LOG }` );
	return out.split( '\n' ).filter( ( line ) => line.trim() ).map( ( line ) => JSON.parse( line ) as Mail );
}

test.describe( 'Org pain suite: no email', () => {
	test.describe.configure( { timeout: 300_000 } );
	let lab: LabProducts;

	test.beforeAll( async ( { requestUtils } ) => {
		lab = seedProducts();
		await setPluginStatus( requestUtils, 'active' );
		testsCli( `mkdir -p wp-content/mu-plugins && cp ${ LOGGER_SRC } ${ LOGGER } && rm -f ${ MAIL_LOG }` );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		testsCli( `rm -f ${ LOGGER } ${ MAIL_LOG }` );
		clearChanges();
		removeProducts();
		await requestUtils.deleteAllPages();
	} );

	test( 'the main flow sends no wp_mail() call from our files', async ( { browser, page, admin, editor, requestUtils } ) => {
		clearChanges();
		editPrice( lab.simple, '10.00' );
		mailLog();

		// Positive control: a wp_mail() call from outside our plugin must reach the logger, so an empty
		// result below means "none", not "not recorded". Then the log is cleared for the flow.
		wpCli( 'eval \'wp_mail( "control@example.test", "control", "control" );\'' );
		const control = mailLog();
		expect( control.map( ( mail ) => mail.subject ), 'the logger records the control wp_mail() call' ).toEqual( [ 'control' ] );
		expect( control[ 0 ].callers.length, 'the control call names its callers' ).toBeGreaterThan( 0 );
		expect( control[ 0 ].callers.some( ( file ) => file.startsWith( OURS ) ), 'the control call comes from outside our plugin' ).toBe( false );

		await mainFlow( { browser, page, admin, editor, requestUtils } );

		// Schedule, apply, then undo from the Log tab (SPEC §12 F6).
		const id = scheduleChange( lab.simple, '10.00', '12.00', 3600 );
		makeDue( id );
		applyChange( id );

		await page.goto( LOG );
		const row = page.locator( 'table.wp-list-table tbody tr' ).first();
		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await row.getByRole( 'button', { name: 'Undo' } ).click();
		await expect( row.locator( '[data-col="status"]' ) ).toHaveText( 'Undone' );

		// Save the Log settings form (retention and keep-data are part of the Log tab).
		await page.goto( LOG );
		await page.getByLabel( 'Keep log rows for' ).fill( '90' );
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await expect( page.locator( '.notice', { hasText: 'Settings saved.' } ) ).toBeVisible();

		const fromOurs = mailLog().filter( ( mail ) => mail.callers.some( ( file ) => file.startsWith( OURS ) ) );
		expect( fromOurs, 'wp_mail() calls from our files (SPEC §7: no email; allowed list is empty)' ).toEqual( [] );
	} );
} );
