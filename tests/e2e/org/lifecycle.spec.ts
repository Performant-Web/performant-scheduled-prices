import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, ourLogLines, readDebugLog, testsCli, wpCli } from '../utils/debug-log';
import { mainFlow, setPluginStatus } from '../utils/main-flow';

// Org pain suite, lifecycle (QUALITY §3 and §3.1, SPEC §14): activate → the main flow → deactivate →
// uninstall, with nothing of ours in debug.log and, after uninstall, nothing with our prefix left
// (tests/e2e/fixtures/leftovers.php). Uninstall runs uninstall.php through WP-CLI with --skip-delete:
// the plugin's folder is this checkout, which deleting would remove. A second run ticks "keep"
// (perfsp_keep_data) first and finds the table and options still there (SPEC F9).
function leftovers(): string[] {
	return JSON.parse( testsCli( 'wp eval-file wp-content/plugins/performant-scheduled-prices-for-woocommerce/tests/e2e/fixtures/leftovers.php' ) );
}

test.describe( 'Org pain suite: lifecycle', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.afterAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPages();
	} );

	const UNINSTALL = 'plugin uninstall performant-scheduled-prices-for-woocommerce --skip-delete';

	test( 'activate, use, deactivate and uninstall leaves nothing behind', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		wpCli( 'option delete perfsp_keep_data' );
		clearDebugLog();
		await mainFlow( { browser, page, admin, editor, requestUtils } );

		await setPluginStatus( requestUtils, 'inactive' );
		expect( wpCli( UNINSTALL ) ).toContain( 'Success' );

		expect( ourLogLines( readDebugLog() ), 'debug.log lines from our files' ).toEqual( [] );
		expect( leftovers(), 'nothing with our prefix after uninstall (QUALITY §3.1)' ).toEqual( [] );
	} );

	test( 'with keep ticked, uninstall leaves the table and options', async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		wpCli( 'option update perfsp_keep_data 1' );
		await setPluginStatus( requestUtils, 'inactive' );
		expect( wpCli( UNINSTALL ) ).toContain( 'Success' );

		const kept = leftovers();
		expect( kept, 'the table is kept' ).toContainEqual( expect.stringMatching( /^table:.*perfsp_changes$/ ) );
		expect( kept, 'the options are kept' ).toEqual( expect.arrayContaining( [ 'option:perfsp_db_version', 'option:perfsp_keep_data' ] ) );

		// Untick and uninstall again, so the next run starts clean.
		wpCli( 'option delete perfsp_keep_data' );
		expect( wpCli( UNINSTALL ) ).toContain( 'Success' );
		expect( leftovers(), 'nothing with our prefix once keep is unticked' ).toEqual( [] );
	} );
} );
