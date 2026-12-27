import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { APIRequestContext } from '@playwright/test';
import { securityProbe, testsCli, wpCli } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. The PR that adds an entry point
// (a REST route, an admin-ajax or admin-post action) lists it here and adds its refusals: anonymous, a
// subscriber with their own valid nonce, and the administrator with a missing or wrong one.
// tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's own nonce for an
// action (`nonce_for`).
const NS = '/performant-scheduled-prices/v1';
const ID = '/changes/999999';

// Every REST route of ours (SPEC §11). The route is the pattern WordPress registers; `url` and `body` make a
// request that passes argument validation, which WordPress runs before the permission check, so the refusal
// under test is the permission's.
const PREVIEW = { items: [ { product_id: 1, new_price: '9.99' } ], date: '2030-01-01', time: '10:00' };
const BATCH = { ...PREVIEW, batch_id: 'a'.repeat( 32 ), token: 'x', shown: { 1: '10.00' } };
type Entry = { route: string; method: 'GET' | 'POST'; url: string; body?: object };
const REST: Entry[] = [
	{ route: NS + '/products', method: 'GET', url: NS + '/products&search=a' },
	{ route: NS + '/terms', method: 'GET', url: NS + '/terms&search=a' },
	{ route: NS + '/preview', method: 'POST', url: NS + '/preview', body: PREVIEW },
	{ route: NS + '/batches', method: 'POST', url: NS + '/batches', body: BATCH },
	{ route: NS + '/changes', method: 'GET', url: NS + '/changes' },
	{ route: NS + '/changes/(?P<id>\\d+)/cancel', method: 'POST', url: NS + ID + '/cancel' },
	{ route: NS + '/changes/(?P<id>\\d+)/undo', method: 'POST', url: NS + ID + '/undo' },
	{ route: NS + '/diagnostics', method: 'GET', url: NS + '/diagnostics' },
];
const AJAX: string[] = [];
const ADMIN_POST = [ 'admin_post_perfsp_export', 'admin_post_perfsp_log_settings' ];
const SETTINGS_ACTION = 'perfsp_log_settings';
const EXPORT_ACTION = 'perfsp_export';
const EXPORT_URL = '/wp-admin/admin-post.php?action=' + EXPORT_ACTION + '&list=log';
const CSV = { name: 'prices.csv', mimeType: 'text/csv', buffer: Buffer.from( 'product_id,new_price\n1,9.99\n' ) };

const SUBSCRIBER = 'perfsp-subscriber';
const SUBSCRIBER_PASSWORD = 'perfsp-subscriber-pass';

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

function rowCount(): number {
	const out = wpCli( 'eval \'global $wpdb; echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM " . \\Performant\\ScheduledPrices\\Lifecycle\\Installer::table() );\'' );
	return Number( out.trim().split( '\n' ).pop() );
}

/** What the settings form saves: both options, so a refused save leaves them as they were. */
function settingsState(): string {
	const out = wpCli( 'eval \'echo wp_json_encode( array( get_option( \\Performant\\ScheduledPrices\\Store\\Retention::OPTION ), get_option( \\Performant\\ScheduledPrices\\Admin\\ListScreen::KEEP_OPTION ) ) );\'' );
	return out.trim().split( '\n' ).pop() ?? '';
}

function saveSettings( api: APIRequestContext, nonce?: string ) {
	const form: Record< string, string > = { action: SETTINGS_ACTION, retention_days: '5', keep_data: '1' };
	if ( nonce !== undefined ) {
		form._wpnonce = nonce;
	}
	return api.post( '/wp-admin/admin-post.php', { form, maxRedirects: 0 } );
}

function request( api: APIRequestContext, entry: Entry, nonce?: string ) {
	const headers = nonce === undefined ? {} : { 'X-WP-Nonce': nonce };
	const url = '/index.php?rest_route=' + entry.url;
	return entry.method === 'GET' ? api.get( url, { headers } ) : api.post( url, { headers, data: entry.body ?? {} } );
}

async function subscriberWithNonce( playwright: { request: { newContext: ( options: object ) => Promise< APIRequestContext > } }, baseURL: string | undefined, action: string ) {
	const subscriber = await playwright.request.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
	await subscriber.post( '/wp-login.php', {
		headers: { Cookie: 'wordpress_test_cookie=WP%20Cookie%20check' },
		form: { log: SUBSCRIBER, pwd: SUBSCRIBER_PASSWORD, 'wp-submit': 'Log In', testcookie: '1' },
		maxRedirects: 0,
	} );
	const probe = await subscriber.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=' + action );
	const nonce = ( ( await probe.json() ) as Probe ).nonce;
	expect( nonce, 'the subscriber is logged in and has a nonce' ).not.toBe( '' );
	return { subscriber, nonce };
}

test.describe( 'Org pain suite: our entry points', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
		testsCli( `wp user get ${ SUBSCRIBER } >/dev/null 2>&1 || wp user create ${ SUBSCRIBER } ${ SUBSCRIBER }@example.com --role=subscriber --user_pass=${ SUBSCRIBER_PASSWORD }` );
	} );

	test.afterAll( () => {
		securityProbe( 'off' );
		testsCli( `wp user delete ${ SUBSCRIBER } --yes >/dev/null 2>&1 || true` );
	} );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest.sort(), 'REST routes of ours (add them to this spec)' ).toEqual( REST.map( ( entry ) => entry.route ).sort() );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );

	test( 'REST routes refuse anonymous users', async ( { playwright, baseURL } ) => {
		const anonymous = await playwright.request.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const before = rowCount();
		for ( const entry of REST ) {
			const response = await request( anonymous, entry );
			expect( [ 401, 403 ], `${ entry.method } ${ entry.route } as anonymous` ).toContain( response.status() );
		}
		expect( rowCount(), 'nothing changed' ).toBe( before );
		await anonymous.dispose();
	} );

	test( 'REST routes refuse a subscriber with their own valid nonce', async ( { playwright, baseURL } ) => {
		const { subscriber, nonce } = await subscriberWithNonce( playwright, baseURL, 'wp_rest' );
		const before = rowCount();
		for ( const entry of REST ) {
			const response = await request( subscriber, entry, nonce );
			expect( response.status(), `${ entry.method } ${ entry.route } as a subscriber` ).toBe( 403 );
		}
		expect( rowCount(), 'nothing changed' ).toBe( before );
		await subscriber.dispose();
	} );

	test( 'REST routes refuse the administrator with a missing or wrong nonce', async ( { page } ) => {
		const before = rowCount();
		for ( const entry of REST ) {
			for ( const nonce of [ undefined, 'badnonce00' ] ) {
				const response = await request( page.request, entry, nonce );
				expect( [ 401, 403 ], `${ entry.method } ${ entry.route } with ${ nonce ?? 'no' } nonce` ).toContain( response.status() );
			}
		}
		expect( rowCount(), 'nothing changed' ).toBe( before );
	} );

	test( 'the multipart preview (CSV file) refuses anonymous users, a subscriber and a wrong nonce', async ( { playwright, baseURL, page } ) => {
		const anonymous = await playwright.request.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const { subscriber, nonce } = await subscriberWithNonce( playwright, baseURL, 'wp_rest' );
		const before = rowCount();
		const attempts: [ string, APIRequestContext, string | undefined, number[] ][] = [
			[ 'anonymous', anonymous, undefined, [ 401, 403 ] ],
			[ 'a subscriber with their own nonce', subscriber, nonce, [ 403 ] ],
			[ 'the administrator with a wrong nonce', page.request, 'badnonce00', [ 401, 403 ] ],
		];
		for ( const [ who, api, header, allowed ] of attempts ) {
			const headers = header === undefined ? {} : { 'X-WP-Nonce': header };
			const response = await api.post( '/index.php?rest_route=' + NS + '/preview', {
				headers,
				multipart: { file: CSV, date: '2030-01-01', time: '10:00' },
			} );
			expect( allowed, `POST /preview with a CSV file as ${ who }` ).toContain( response.status() );
		}
		expect( rowCount(), 'nothing changed' ).toBe( before );
		await anonymous.dispose();
		await subscriber.dispose();
	} );

	test( 'the export refuses anonymous users, a subscriber and a missing or wrong nonce, and serves the administrator with a valid one', async ( { playwright, baseURL, page } ) => {
		const anonymous = await playwright.request.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const { subscriber, nonce } = await subscriberWithNonce( playwright, baseURL, EXPORT_ACTION );
		const adminNonce = ( ( await ( await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=' + EXPORT_ACTION ) ).json() ) as Probe ).nonce;

		// Anonymous: WordPress answers 400 "Invalid action" before our code runs, since the export has no
		// admin_post_nopriv_ hook. That is still a refusal, so any 4xx passes; the headers check does the rest.
		const refused = [
			{ who: 'anonymous', api: anonymous, url: EXPORT_URL, allowed: [ 400, 401, 403 ] },
			{ who: 'a subscriber with their own nonce', api: subscriber, url: EXPORT_URL + '&_wpnonce=' + nonce, allowed: [ 403 ] },
			{ who: 'the administrator with no nonce', api: page.request, url: EXPORT_URL, allowed: [ 403 ] },
			{ who: 'the administrator with a wrong nonce', api: page.request, url: EXPORT_URL + '&_wpnonce=badnonce00', allowed: [ 403 ] },
		];
		for ( const { who, api, url, allowed } of refused ) {
			const response = await api.get( url, { maxRedirects: 0 } );
			expect( allowed, `export as ${ who }` ).toContain( response.status() );
			expect( response.headers()[ 'content-disposition' ] ?? '', `export as ${ who } sends no download` ).not.toContain( 'attachment' );
			expect( response.headers()[ 'content-type' ] ?? '', `export as ${ who } sends no CSV` ).not.toContain( 'text/csv' );
		}

		const allowed = await page.request.get( EXPORT_URL + '&_wpnonce=' + adminNonce, { maxRedirects: 0 } );
		expect( allowed.status(), 'positive control: the administrator with a valid nonce' ).toBe( 200 );
		expect( allowed.headers()[ 'content-type' ] ?? '' ).toContain( 'text/csv' );

		await anonymous.dispose();
		await subscriber.dispose();
	} );

	test( 'the settings form refuses anonymous users', async ( { playwright, baseURL } ) => {
		const anonymous = await playwright.request.newContext( { baseURL, storageState: { cookies: [], origins: [] } } );
		const before = settingsState();
		const response = await saveSettings( anonymous );
		expect( response.status(), 'admin-post as anonymous' ).toBeGreaterThanOrEqual( 400 );
		expect( settingsState(), 'nothing changed' ).toBe( before );
		await anonymous.dispose();
	} );

	test( 'the settings form refuses a subscriber with their own valid nonce', async ( { playwright, baseURL } ) => {
		const { subscriber, nonce } = await subscriberWithNonce( playwright, baseURL, SETTINGS_ACTION );
		const before = settingsState();
		const response = await saveSettings( subscriber, nonce );
		expect( response.status(), 'admin-post as a subscriber' ).toBe( 403 );
		expect( settingsState(), 'nothing changed' ).toBe( before );
		await subscriber.dispose();
	} );

	test( 'the settings form refuses the administrator with a missing or wrong nonce', async ( { page } ) => {
		const before = settingsState();
		for ( const nonce of [ undefined, 'badnonce00' ] ) {
			const response = await saveSettings( page.request, nonce );
			expect( response.status(), `admin-post with ${ nonce ?? 'no' } nonce` ).toBe( 403 );
		}
		expect( settingsState(), 'nothing changed' ).toBe( before );
	} );
} );
