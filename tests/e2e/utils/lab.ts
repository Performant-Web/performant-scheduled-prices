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

/** Remove every change row and its actions, so a spec starts from an empty list. */
export function clearChanges(): void {
	testsCli(
		`wp eval '
global $wpdb;
$wpdb->query( "DELETE FROM " . $wpdb->prefix . "perfsp_changes" );
as_unschedule_all_actions( "perfsp_apply_change", array(), "perfsp" );
'`
	);
}

/** Schedule a change the way the plugin stores it (row and action); `dueIn` is seconds from now. Returns the row id. */
export function scheduleChange( productId: number, oldPrice: string, newPrice: string, dueIn: number ): number {
	const out = testsCli(
		`wp eval '
$product = wc_get_product( ${ Math.trunc( productId ) } );
$due = time() + ( ${ Math.trunc( dueIn ) } );
$id = \\Performant\\ScheduledPrices\\Store\\ChangeTable::insert( array(
	"product_id" => $product->get_id(),
	"product_name" => $product->get_name(),
	"old_price" => "${ oldPrice }",
	"new_price" => "${ newPrice }",
	"run_at_gmt" => gmdate( "Y-m-d H:i:s", $due ),
	"store_tz" => "UTC",
	"created_by" => 1,
) );
as_schedule_single_action( $due, "perfsp_apply_change", array( $id ), "perfsp" );
echo $id;
'`
	);
	return parseInt( out.trim().split( '\n' ).pop() ?? '0', 10 );
}

/** Set a product's regular price by hand, as an owner editing it would. */
export function editPrice( productId: number, price: string ): void {
	testsCli(
		`wp eval '$p = wc_get_product( ${ Math.trunc( productId ) } ); $p->set_regular_price( "${ price }" ); $p->save();'`
	);
}

/** Run one change's action by hand (the lab's Action Scheduler has no WP-CLI runner here). */
export function applyChange( changeId: number ): void {
	testsCli( `wp eval '\\Performant\\ScheduledPrices\\Change\\Applier::on_action( ${ Math.trunc( changeId ) } );'` );
}
