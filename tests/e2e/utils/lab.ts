import { testsCli, wpCli } from './debug-log';

// The lab (SPEC §12): fixed WooCommerce products, a store time zone and a way to make a change due now.
const FIXTURE = 'wp-content/plugins/performant-scheduled-prices-for-woocommerce/tests/fixtures/products/products.php';

export type LabProducts = {
	simple: number;
	on_sale: number;
	external: number;
	variable: number;
	variations: { S: number; M: number; L: number };
	grouped: number;
	no_price: number;
	batch: number[];
};

/** Create the lab's products (replacing an earlier set) and return their ids. */
export function seedProducts(): LabProducts {
	return JSON.parse( testsCli( `wp eval-file ${ FIXTURE } small` ).trim() ) as LabProducts;
}

/** Delete every product whose SKU starts with LAB-. */
export function removeProducts(): void {
	testsCli( `wp eval-file ${ FIXTURE } remove` );
}

/** Set the store time zone; returns the previous value for teardown. */
export function setStoreTimezone( zone: string ): string {
	const previous = testsCli( 'wp option get timezone_string' ).trim();
	wpCli( `option update timezone_string ${ zone }` );
	return previous;
}

/**
 * Make a scheduled change due: its row and its Action Scheduler action both move to one minute ago.
 * The per-change action is `perfsp_apply_change`, args `[ id ]`, group `perfsp`.
 */
export function makeDue( changeId: number ): void {
	const id = Math.trunc( changeId );
	testsCli(
		`wp eval '
global $wpdb;
$id = ${ id };
$past = time() - 60;
$wpdb->update( $wpdb->prefix . "perfsp_changes", array( "run_at_gmt" => gmdate( "Y-m-d H:i:s", $past ) ), array( "id" => $id ) );
as_unschedule_action( "perfsp_apply_change", array( $id ), "perfsp" );
as_schedule_single_action( $past, "perfsp_apply_change", array( $id ), "perfsp" );
'`
	);
}

/** Run the due changes, as Action Scheduler would. */
export function runDueChanges(): void {
	testsCli( 'wp action-scheduler run --group=perfsp --force' );
}
