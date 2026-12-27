<?php
/**
 * Change scheduler: Confirm stores the rows and schedules one action each.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Change;

use DateTimeImmutable;
use Performant\ScheduledPrices\Store\ChangeTable;
use Throwable;
use WP_Error;

/**
 * SPEC §9 component 4; F1, F2, §14. Stores rows and Action Scheduler actions; never applies a price.
 */
class Scheduler {

	public const HOOK  = 'perfsp_apply_change';
	public const GROUP = 'perfsp';

	/** Rows read per page when rescheduling. */
	private const PAGE = 100;

	/**
	 * Confirm a previewed batch.
	 *
	 * @param array<string, mixed> $input   batch_id, date, time, items, shown (old price by product id), token.
	 * @param int                  $user_id The administrator confirming.
	 * @param ?DateTimeImmutable   $now     Defaults to the current time.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function confirm( array $input, int $user_id, ?DateTimeImmutable $now = null ) {
		if ( ! static::scheduler_available() ) {
			return new WP_Error( 'perfsp_no_scheduler', __( 'WooCommerce\'s scheduler isn\'t available, so nothing was saved. Check that WooCommerce is active.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		global $wpdb;
		$lock = $wpdb->prefix . 'perfsp_schedule';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A named lock, not data.
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $lock, static::lock_wait() ) ) ) {
			return new WP_Error( 'perfsp_busy', __( 'Another batch is being saved. Try again in a moment.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		try {
			return self::confirm_locked( $input, $user_id, $now );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A named lock.
		}
	}

	/**
	 * Deactivation: take every action down; the rows stay pending (SPEC §14).
	 */
	public static function unschedule_all(): void {
		if ( static::scheduler_available() ) {
			as_unschedule_all_actions( self::HOOK );
		}
	}

	/**
	 * Activation: one action for each pending row that has none; overdue rows run on the next tick.
	 */
	public static function reschedule_pending(): void {
		if ( ! static::scheduler_available() ) {
			return;
		}
		$now  = time();
		$page = 1;
		do {
			$rows = ChangeTable::query(
				array(
					'statuses' => array( ChangeTable::PENDING ),
					'orderby'  => 'run_at_gmt',
					'order'    => 'ASC',
					'per_page' => self::PAGE,
					'page'     => $page,
				)
			);
			foreach ( $rows as $row ) {
				if ( ! as_has_scheduled_action( self::HOOK, array( $row['id'] ), self::GROUP ) ) {
					as_schedule_single_action( max( $now, self::timestamp( $row['run_at_gmt'] ) ), self::HOOK, array( $row['id'] ), self::GROUP, true );
				}
			}
			++$page;
			$full = count( $rows ) === self::PAGE;
		} while ( $full );
	}

	/**
	 * Seconds a confirm waits for another confirm to finish. Overridden in tests so a held lock answers at once.
	 */
	protected static function lock_wait(): int {
		return 5;
	}

	/**
	 * Whether Action Scheduler's functions exist. Overridden in tests.
	 */
	protected static function scheduler_available(): bool {
		return function_exists( 'as_schedule_single_action' ) && function_exists( 'as_unschedule_all_actions' );
	}

	/**
	 * Steps 3 to 7, with the lock held.
	 *
	 * @param array<string, mixed> $input   As confirm().
	 * @param int                  $user_id Administrator.
	 * @param ?DateTimeImmutable   $now     Time.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function confirm_locked( array $input, int $user_id, ?DateTimeImmutable $now ) {
		$shown   = array_map( 'strval', (array) ( $input['shown'] ?? array() ) );
		$token   = (string) ( $input['token'] ?? '' );
		$preview = Planner::preview(
			(array) ( $input['items'] ?? array() ),
			(string) ( $input['date'] ?? '' ),
			(string) ( $input['time'] ?? '' ),
			(string) ( $input['batch_id'] ?? '' ),
			$now
		);
		if ( is_wp_error( $preview ) ) {
			return $preview;
		}
		$stale = self::stale_preview( $preview, $shown, $token );
		if ( $stale ) {
			return array(
				'status'  => 'stale',
				'preview' => $stale,
			);
		}
		if ( ! Planner::verify( self::signed_input( $preview, self::valid_rows( $preview ) ), $token ) ) {
			return new WP_Error( 'perfsp_not_previewed', __( 'Preview the changes before confirming.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		return self::store( $preview, $user_id );
	}

	/**
	 * The preview marked with what changed since the owner looked, or null when nothing did.
	 *
	 * Only rows whose product is in $shown are compared here; a row missing from it is not flagged.
	 * confirm_locked() still covers that row: Planner::verify() signs each row's old_price, so a price
	 * that moved since the preview fails the token check.
	 *
	 * @param array<string, mixed> $preview Rebuilt preview.
	 * @param array<int, string>   $shown   Old prices as shown.
	 * @param string               $token   Token from the first preview.
	 * @return array<string, mixed>|null
	 */
	private static function stale_preview( array $preview, array $shown, string $token ): ?array {
		$marked  = Planner::mark_changed( $preview, $shown );
		$changed = false;
		foreach ( $marked['rows'] as $row ) {
			$changed = $changed || $row['changed'];
		}
		if ( $changed ) {
			return $marked;
		}
		// A row that now fails (a chain step landed after the preview) but was valid when the token was made.
		$late = array();
		foreach ( $marked['rows'] as $i => $row ) {
			if ( isset( $shown[ $row['product_id'] ] ) && $row['errors'] ) {
				$late[] = $i;
			}
		}
		if ( ! $late ) {
			return null;
		}
		$rows = self::valid_rows( $marked );
		foreach ( $late as $i ) {
			$rows[] = $marked['rows'][ $i ];
		}
		if ( ! Planner::verify( self::signed_input( $marked, $rows ), $token ) ) {
			return null;
		}
		foreach ( $late as $i ) {
			$marked['rows'][ $i ]['changed'] = true;
		}
		return $marked;
	}

	/**
	 * Insert the rows without errors and schedule one action each.
	 *
	 * @param array<string, mixed> $preview A verified preview.
	 * @param int                  $user_id Administrator.
	 * @return array<string, mixed>
	 */
	private static function store( array $preview, int $user_id ): array {
		$ids       = array();
		$not_saved = array();
		foreach ( $preview['rows'] as $row ) {
			if ( $row['errors'] ) {
				$not_saved[] = self::not_saved( $row, $row['errors'] );
				continue;
			}
			$id = self::store_row( $preview, $row, $user_id );
			if ( $id ) {
				$ids[] = $id;
			} else {
				$not_saved[] = self::not_saved( $row, array( __( 'Could not be scheduled.', 'performant-scheduled-prices-for-woocommerce' ) ) );
			}
		}
		return array(
			'status'     => 'saved',
			'saved'      => count( $ids ),
			'change_ids' => $ids,
			'not_saved'  => $not_saved,
			'summary'    => $preview['summary'],
		);
	}

	/**
	 * Insert one row and its action; cancel the row if the action cannot be made.
	 *
	 * @param array<string, mixed> $preview The preview.
	 * @param array<string, mixed> $row     A row without errors.
	 * @param int                  $user_id Administrator.
	 * @return int The row id, or 0 when not saved.
	 */
	private static function store_row( array $preview, array $row, int $user_id ): int {
		$id = ChangeTable::insert(
			array(
				'product_id'   => $row['product_id'],
				'parent_id'    => $row['parent_id'],
				'product_name' => $row['name'],
				'old_price'    => $row['old_price'],
				'new_price'    => $row['new_price'],
				'run_at_gmt'   => $row['run_at_gmt'] ?? $preview['run_at_gmt'],
				'store_tz'     => $preview['store_tz'],
				'batch_id'     => $preview['batch_id'],
				'created_by'   => $user_id,
			)
		);
		if ( ! $id ) {
			return 0;
		}
		try {
			$action = as_schedule_single_action( self::timestamp( $row['run_at_gmt'] ?? $preview['run_at_gmt'] ), self::HOOK, array( $id ), self::GROUP, true );
		} catch ( Throwable $e ) {
			$action = 0;
		}
		if ( ! $action ) {
			ChangeTable::transition( $id, ChangeTable::PENDING, ChangeTable::CANCELLED, array( 'reason' => __( 'Could not be scheduled.', 'performant-scheduled-prices-for-woocommerce' ) ) );
			return 0;
		}
		return $id;
	}

	/**
	 * A not-saved entry.
	 *
	 * @param array<string, mixed> $row    Preview row.
	 * @param string[]             $errors Why.
	 * @return array<string, mixed>
	 */
	private static function not_saved( array $row, array $errors ): array {
		return array(
			'product_id' => $row['product_id'],
			'name'       => $row['name'],
			'errors'     => $errors,
		);
	}

	/**
	 * Rows without errors.
	 *
	 * @param array<string, mixed> $preview Preview.
	 * @return array<int, array<string, mixed>>
	 */
	private static function valid_rows( array $preview ): array {
		return array_values( array_filter( $preview['rows'], static fn( array $row ): bool => ! $row['errors'] ) );
	}

	/**
	 * The input Planner::verify() wants.
	 *
	 * @param array<string, mixed>             $preview Preview.
	 * @param array<int, array<string, mixed>> $rows    Rows the token should cover.
	 * @return array<string, mixed>
	 */
	private static function signed_input( array $preview, array $rows ): array {
		return array(
			'batch_id'   => $preview['batch_id'],
			'run_at_gmt' => $preview['run_at_gmt'],
			'rows'       => $rows,
		);
	}

	/**
	 * UTC timestamp of a stored GMT datetime.
	 *
	 * @param string $gmt Y-m-d H:i:s in UTC.
	 */
	private static function timestamp( string $gmt ): int {
		return (int) strtotime( $gmt . ' UTC' );
	}
}
