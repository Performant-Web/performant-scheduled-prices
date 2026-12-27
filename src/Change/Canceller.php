<?php
/**
 * Cancels a waiting change and its action, and clears a row that needs a look (SPEC §9, F5).
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Change;

use DateTimeImmutable;
use DateTimeZone;
use Performant\ScheduledPrices\Store\ChangeTable;
use WP_Error;

/**
 * The service behind "Cancel". No hooks; the route and the button check the capability and nonce.
 * The row moves first, so an action that starts in between finds nothing to claim (SPEC §7, Must never 1).
 */
final class Canceller {

	/**
	 * Cancel a change.
	 *
	 * @param int                    $change_id The row id.
	 * @param DateTimeImmutable|null $now       The time to judge a stuck row by; defaults to now.
	 * @return true|WP_Error True when cancelled; otherwise why it could not be.
	 */
	public static function cancel( int $change_id, ?DateTimeImmutable $now = null ) {
		$row = ChangeTable::get( $change_id );
		if ( ! $row ) {
			return new WP_Error(
				'perfsp_not_found',
				__( 'That change no longer exists.', 'performant-scheduled-prices-for-woocommerce' ),
				array( 'status' => 404 )
			);
		}

		if ( ChangeTable::PENDING === $row['status'] ) {
			$later = ChangeTable::waiting_for( (int) $row['product_id'] );
			if ( $later && (string) $later['run_at_gmt'] > (string) $row['run_at_gmt'] ) {
				return self::chain_later();
			}
			return self::cancel_pending( $change_id );
		}

		$now = $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		if ( ChangeTable::APPLYING === $row['status'] && Claim::needs_a_look( $row, $now ) ) {
			return self::cancel_stuck( $change_id );
		}

		return self::not_pending();
	}

	/**
	 * Move a pending row to cancelled, then take its action down.
	 *
	 * @param int $change_id The row id.
	 * @return true|WP_Error
	 */
	private static function cancel_pending( int $change_id ) {
		if ( ! ChangeTable::transition( $change_id, ChangeTable::PENDING, ChangeTable::CANCELLED ) ) {
			return self::not_pending();
		}
		if ( function_exists( 'as_unschedule_action' ) ) {
			as_unschedule_action( Scheduler::HOOK, array( $change_id ), Scheduler::GROUP );
		}
		return true;
	}

	/**
	 * Move an applying row that stalled to cancelled. It is never applied again automatically (SPEC §9).
	 *
	 * The reason is set here, not in the log view, so the owner sees why the row ended.
	 *
	 * @param int $change_id The row id.
	 * @return true|WP_Error
	 */
	private static function cancel_stuck( int $change_id ) {
		$reason = __( "Cancelled after it didn't finish. Check the product's price.", 'performant-scheduled-prices-for-woocommerce' );
		if ( ! ChangeTable::transition( $change_id, ChangeTable::APPLYING, ChangeTable::CANCELLED, array( 'reason' => $reason ) ) ) {
			return self::not_pending();
		}
		return true;
	}

	/**
	 * The error for a row that is no longer waiting, or is still being applied.
	 */
	private static function not_pending(): WP_Error {
		return new WP_Error(
			'perfsp_not_pending',
			__( 'This change is no longer waiting.', 'performant-scheduled-prices-for-woocommerce' ),
			array( 'status' => 409 )
		);
	}

	/**
	 * The error for a change that has later waiting changes built on its price (SPEC F10).
	 */
	private static function chain_later(): WP_Error {
		return new WP_Error(
			'perfsp_chain_later',
			__( 'Cancel the later changes first.', 'performant-scheduled-prices-for-woocommerce' ),
			array( 'status' => 409 )
		);
	}
}
