import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { clearDebugLog, readDebugLog, testsCli, wpCli } from '../utils/debug-log';

// Org pain suite, textdomain (QUALITY §3, SPEC §13): in a non-English locale, loading our screen makes no
// early text-domain loading notice (`_load_textdomain_just_in_time`) naming our text domain, and the screen's
// heading goes through translation. The test-only mu-plugin tests/e2e/fixtures/translation-probe.php
// stands in for a translation file; the locale is set with WP-CLI and reset afterwards.
const DOMAIN = 'performant-scheduled-prices-for-woocommerce';
const PLUGIN_PATH = 'plugins/performant-scheduled-prices-for-woocommerce/';
const PROBE_SRC = `wp-content/${ PLUGIN_PATH }tests/e2e/fixtures/translation-probe.php`;
const PROBE = 'wp-content/mu-plugins/perfsp-translation-probe.php';
const OUR_SCREEN = '/wp-admin/admin.php?page=performant-scheduled-prices';

test.describe( 'Org pain suite: text domain', () => {
	let previousLocale = '';

	test.beforeAll( () => {
		previousLocale = testsCli( 'wp option get WPLANG || true' ).trim();
		testsCli( `mkdir -p wp-content/mu-plugins && cp ${ PROBE_SRC } ${ PROBE }` );
		wpCli( 'option update WPLANG de_DE' );
	} );

	test.afterAll( () => {
		wpCli( previousLocale ? `option update WPLANG ${ previousLocale }` : 'option delete WPLANG' );
		testsCli( `rm -f ${ PROBE }` );
	} );

	test( 'a non-English locale loads our text domain without an early notice, and the heading is translated', async ( { page } ) => {
		clearDebugLog();
		const response = await page.goto( OUR_SCREEN );
		expect( response?.status(), 'our screen loads in de_DE' ).toBe( 200 );
		await expect( page.locator( 'h1', { hasText: 'Precios programados' } ) ).toBeVisible();

		const notices = readDebugLog()
			.split( '\n' )
			.filter( ( line ) => line.includes( '_load_textdomain_just_in_time' ) && line.includes( DOMAIN ) );
		expect( notices, 'early text-domain loading notices naming our domain' ).toEqual( [] );
	} );
} );
