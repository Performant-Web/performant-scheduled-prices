<?php
/**
 * Applies one scheduled change: claim, check the old price, write through the product object (SPEC §9).
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Change;

use DateTimeImmutable;
use Exception;
use Performant\ScheduledPrices\Cache\Refresher;
use Performant\ScheduledPrices\Store\ChangeTable;
use WC_Product;

/**
 * The callback of the perfsp_apply_change action. The row ends applied or skipped; nothing is backdated.
 * Only the regular price is written, and only with set_regular_price() and save() (Must never 4 and 5).
 */
final class Applier {

	public const APPLIED     = 'applied';
	public const SKIPPED     = 'skipped';
	public const NOT_CLAIMED = 'not_claimed';

	/**
	 * The perfsp_apply_change callback: runs the change and returns nothing.
	 *
	 * @param int $change_id The row id.
	 */
	public static function on_action( int $change_id ): void {
		self::run( $change_id );
	}

	/**
	 * Apply a change.
	 *
	 * @param int                    $change_id The row id.
	 * @param DateTimeImmutable|null $now       The claim time; defaults to now.
	 * @return string One of the class constants.
	 */
	public static function run( int $change_id, ?DateTimeImmutable $now = null ): string {
		if ( ! Claim::claim( $change_id, $now ) ) {
			return self::NOT_CLAIMED;
		}
		$row = ChangeTable::get( $change_id );
		if ( ! $row ) {
			return self::NOT_CLAIMED;
		}

		$product_id = (int) $row['product_id'];
		clean_post_cache( $product_id );
		$product = wc_get_product( $product_id );

		$before = ChangeTable::previous_for( $row );
		if ( $before && in_array( $before['status'], ChangeTable::WAITING, true ) ) {
			return self::put_back( $change_id );
		}

		if ( $before && in_array( $before['status'], array( ChangeTable::SKIPPED, ChangeTable::CANCELLED ), true ) ) {
			return self::skip( $change_id, 'The change before it did not apply' );
		}

		$reason = self::skip_reason( $product, $row );
		if ( null !== $reason ) {
			return self::skip( $change_id, $reason );
		}

		$current = (string) $product->get_regular_price( 'edit' );
		try {
			$product->set_regular_price( (string) $row['new_price'] );
			$product->save();
		} catch ( Exception $e ) {
			return self::skip( $change_id, 'Could not save: ' . $e->getMessage() );
		}

		ChangeTable::transition( $change_id, ChangeTable::APPLYING, ChangeTable::APPLIED, array( 'applied_old_price' => $current ) );
		Refresher::refresh( $product, $current, (string) $row['new_price'] );
		return self::APPLIED;
	}

	/**
	 * The change before this one has not run yet: back to pending, and look again in a minute (F10).
	 *
	 * @param int $change_id The row id.
	 */
	private static function put_back( int $change_id ): string {
		ChangeTable::transition( $change_id, ChangeTable::APPLYING, ChangeTable::PENDING );
		if ( function_exists( 'as_schedule_single_action' ) && ! self::has_pending_action( $change_id ) ) {
			// Not unique: the action running now has the same hook, group and args, and Action Scheduler's
			// unique insert refuses while it is in-progress (ActionScheduler_DBStore::build_where_clause_for_insert()).
			// The change would then stay pending with no action. The pending check keeps this to one action.
			as_schedule_single_action( time() + 60, Scheduler::HOOK, array( $change_id ), Scheduler::GROUP, false );
		}
		return self::NOT_CLAIMED;
	}

	/**
	 * Whether a pending Action Scheduler action already exists for this change row.
	 *
	 * @param int $change_id The row id.
	 */
	private static function has_pending_action( int $change_id ): bool {
		return ! empty(
			as_get_scheduled_actions(
				array(
					'hook'   => Scheduler::HOOK,
					'args'   => array( $change_id ),
					'group'  => Scheduler::GROUP,
					'status' => 'pending',
				),
				ARRAY_A
			)
		);
	}

	/**
	 * Why the change can't be applied, or null when it can.
	 *
	 * @param WC_Product|false|null $product The product, fresh from the database.
	 * @param array<string, mixed>  $row     The change row.
	 */
	private static function skip_reason( $product, array $row ): ?string {
		if ( ! $product instanceof WC_Product || self::is_trashed( $product ) ) {
			return 'Product no longer exists';
		}
		if ( ! in_array( $product->get_type(), Validator::TYPES, true ) ) {
			$types = wc_get_product_types();
			$type  = $product->get_type();
			return sprintf( 'Product type is now %s, which can\'t be scheduled', $types[ $type ] ?? $type );
		}
		$current = (string) $product->get_regular_price( 'edit' );
		if ( $current !== (string) $row['old_price'] ) {
			return sprintf(
				'Price was edited after scheduling (now %s, expected %s)',
				'' === $current ? 'none' : $current,
				'' === (string) $row['old_price'] ? 'none' : $row['old_price']
			);
		}
		$sale = (string) $product->get_sale_price( 'edit' );
		if ( '' !== $sale && (float) $row['new_price'] <= (float) $sale ) {
			return 'The sale price would be higher than this price';
		}
		return null;
	}

	/**
	 * Whether the product, or a variation's parent, is in the trash.
	 *
	 * @param WC_Product $product The product.
	 */
	public static function is_trashed( WC_Product $product ): bool {
		if ( 'trash' === $product->get_status( 'edit' ) ) {
			return true;
		}
		$parent_id = (int) $product->get_parent_id();
		if ( $parent_id > 0 ) {
			$parent = wc_get_product( $parent_id );
			return ! $parent || 'trash' === $parent->get_status( 'edit' );
		}
		return false;
	}

	/**
	 * Move the claimed row to skipped.
	 *
	 * @param int    $change_id The row id.
	 * @param string $reason    Why.
	 */
	private static function skip( int $change_id, string $reason ): string {
		ChangeTable::transition( $change_id, ChangeTable::APPLYING, ChangeTable::SKIPPED, array( 'reason' => $reason ) );
		return self::SKIPPED;
	}
}
