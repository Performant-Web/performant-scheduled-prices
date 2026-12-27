<?php
/**
 * Change planner: the preview rows, warnings and the signed preview token.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Change;

use Performant\ScheduledPrices\Store\ChangeTable;
use Performant\ScheduledPrices\Time\StoreTime;
use DateTimeImmutable;
use WP_Error;

/**
 * Builds the preview (SPEC §9 component 3; F1, F2). Reads only: it never writes anything.
 */
final class Planner {

	public const MAX_ITEMS = 200;

	/**
	 * Build the preview for a list of products and prices at one time.
	 *
	 * @param array<int, array<string, mixed>> $items    As the owner typed them: new_price or rule {type, value}.
	 * @param string                           $date     Y-m-d in store time.
	 * @param string                           $time     H:i in store time.
	 * @param ?string                          $batch_id Existing batch id, if any.
	 * @param ?DateTimeImmutable               $now      Defaults to the current time.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function preview( array $items, string $date, string $time, ?string $batch_id = null, ?DateTimeImmutable $now = null ) {
		if ( ! $items ) {
			return new WP_Error( 'perfsp_batch_empty', __( 'Add at least one product.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		if ( count( $items ) > self::MAX_ITEMS ) {
			return new WP_Error( 'perfsp_batch_too_big', __( 'A batch can hold up to 200 products.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		$utc = StoreTime::to_utc( $date, $time );
		if ( is_wp_error( $utc ) ) {
			return $utc;
		}
		$future = StoreTime::check_future( $utc, $now );
		if ( is_wp_error( $future ) ) {
			return $future;
		}

		$run_at   = $utc->format( 'Y-m-d H:i:s' );
		$rows     = self::rows( $items, $run_at, $now );
		$valid    = array_values( array_filter( $rows, static fn( array $row ): bool => ! $row['errors'] ) );
		$batch_id = $batch_id ?? wp_generate_password( 32, false, false );

		return array(
			'batch_id'    => $batch_id,
			'run_at_gmt'  => $run_at,
			'store_tz'    => StoreTime::zone_name(),
			'when'        => StoreTime::when_with_offset( $run_at ),
			'summary'     => self::summary( $valid ),
			'valid_count' => count( $valid ),
			'rows'        => $rows,
			'token'       => self::sign( $batch_id, $run_at, $valid ),
		);
	}

	/**
	 * Whether a token belongs to exactly this input.
	 *
	 * @param array<string, mixed> $preview_input batch_id, run_at_gmt and rows (product_id, old_price, new_price).
	 * @param string               $token         The token the preview gave.
	 */
	public static function verify( array $preview_input, string $token ): bool {
		$rows = array();
		foreach ( (array) ( $preview_input['rows'] ?? array() ) as $row ) {
			$rows[] = array(
				'product_id' => (int) ( $row['product_id'] ?? 0 ),
				'old_price'  => (string) ( $row['old_price'] ?? '' ),
				'new_price'  => (string) ( $row['new_price'] ?? '' ),
				'run_at_gmt' => (string) ( $row['run_at_gmt'] ?? '' ),
			);
		}
		$expected = self::sign( (string) ( $preview_input['batch_id'] ?? '' ), (string) ( $preview_input['run_at_gmt'] ?? '' ), $rows );
		return hash_equals( $expected, $token );
	}

	/**
	 * Flag the rows whose price is no longer the one the owner saw.
	 *
	 * @param array<string, mixed> $preview          A preview from preview().
	 * @param array<int, string>   $shown_old_prices Old price by product id, as shown.
	 * @return array<string, mixed>
	 */
	public static function mark_changed( array $preview, array $shown_old_prices ): array {
		foreach ( $preview['rows'] as $i => $row ) {
			$id = $row['product_id'];
			// A chained row's old price is the earlier row's new price, not what the owner saw.
			if ( ! empty( $row['chained'] ) ) {
				continue;
			}
			if ( isset( $shown_old_prices[ $id ] ) ) {
				$preview['rows'][ $i ]['changed'] = (string) $shown_old_prices[ $id ] !== $row['old_price'];
			}
		}
		return $preview;
	}

	/**
	 * One row per item, in order. Rows of one product are checked in time order, so a later one chains on an earlier one.
	 *
	 * @param array<int, array<string, mixed>> $items  The items; each may carry its own date and time.
	 * @param string                           $run_at UTC time of the batch.
	 * @param ?DateTimeImmutable               $now    Defaults to the current time.
	 * @return array<int, array<string, mixed>>
	 */
	private static function rows( array $items, string $run_at, ?DateTimeImmutable $now ): array {
		$items    = array_values( $items );
		$ids      = array_map( static fn( $item ): int => (int) $item['product_id'], $items );
		$original = ChangeTable::waiting_for_many( $ids );
		$waiting  = $original;
		$times    = array();
		$problems = array();
		foreach ( $items as $i => $item ) {
			list( $times[ $i ], $problems[ $i ] ) = self::item_time( $item, $run_at, $now );
		}
		$order = array_keys( $items );
		usort( $order, static fn( int $a, int $b ): int => array( $times[ $a ], $a ) <=> array( $times[ $b ], $b ) );
		$taken = array();
		$rows  = array();
		foreach ( $order as $i ) {
			$id      = $ids[ $i ];
			$at      = $times[ $i ];
			$key     = $id . '|' . $at;
			$twice   = isset( $taken[ $key ] );
			$checked = self::check( $id, $items[ $i ], $at, $twice ? $original : $waiting );
			$row     = self::row( $id, $checked );
			if ( isset( $items[ $i ]['rule'] ) ) {
				$row['rule'] = $items[ $i ]['rule'];
			}
			$row['run_at_gmt'] = $at;
			$row['when']       = StoreTime::when( $at );
			$row['chained']    = ! $twice && ( $waiting[ $id ] ?? null ) !== ( $original[ $id ] ?? null );
			$row['errors']     = array_merge( $row['errors'], $problems[ $i ] );
			if ( $twice ) {
				$row['errors'][] = __( 'Listed twice in this batch.', 'performant-scheduled-prices-for-woocommerce' );
			}
			$taken[ $key ] = true;
			if ( ! $row['errors'] ) {
				$waiting[ $id ] = array(
					'status'     => ChangeTable::PENDING,
					'new_price'  => $row['new_price'],
					'run_at_gmt' => $at,
				);
			}
			$rows[ $i ] = $row;
		}
		ksort( $rows );
		return array_values( $rows );
	}

	/**
	 * The UTC time of one item: its own date and time, else the batch's.
	 *
	 * @param array<string, mixed> $item   The item.
	 * @param string               $run_at UTC time of the batch.
	 * @param ?DateTimeImmutable   $now    Defaults to the current time.
	 * @return array{0: string, 1: string[]} The time and its problems.
	 */
	private static function item_time( array $item, string $run_at, ?DateTimeImmutable $now ): array {
		if ( ! isset( $item['date'] ) ) {
			return array( $run_at, array() );
		}
		$utc = StoreTime::to_utc( (string) $item['date'], (string) ( $item['time'] ?? '' ) );
		if ( ! is_wp_error( $utc ) ) {
			$future = StoreTime::check_future( $utc, $now );
			$utc    = is_wp_error( $future ) ? $future : $utc;
		}
		if ( is_wp_error( $utc ) ) {
			return array( $run_at, array( $utc->get_error_message() ) );
		}
		return array( $utc->format( 'Y-m-d H:i:s' ), array() );
	}

	/**
	 * Check one item; a rule item is first turned into a fixed price (F11).
	 *
	 * @param int                              $id      Product id.
	 * @param array<string, mixed>             $item    A fixed price or a rule item.
	 * @param string                           $run_at  UTC time of the batch.
	 * @param array<int, array<string, mixed>> $waiting Waiting rows by product id.
	 * @return array<string, mixed>
	 */
	private static function check( int $id, array $item, string $run_at, array $waiting ): array {
		if ( ! isset( $item['rule'] ) ) {
			return Validator::check_item( $id, (string) $item['new_price'], $run_at, $waiting );
		}
		$product = wc_get_product( $id );
		$last    = $waiting[ $id ] ?? null;
		$base    = $last && in_array( $last['status'], ChangeTable::WAITING, true )
			? (string) $last['new_price']
			: ( $product ? (string) $product->get_regular_price( 'edit' ) : '' );
		$price   = RuleCalculator::apply( $base, (string) $item['rule']['type'], (string) $item['rule']['value'] );
		if ( ! is_wp_error( $price ) ) {
			// check_item() reads the owner's format; give the price back in it.
			return Validator::check_item( $id, str_replace( '.', wc_get_price_decimal_separator(), $price ), $run_at, $waiting );
		}
		// An empty price lets check_item() report a missing product, so the product error stands without the rule's base error.
		$checked = Validator::check_item( $id, '', $run_at, $waiting );
		$empty   = __( 'Enter a new price.', 'performant-scheduled-prices-for-woocommerce' );
		$errors  = array_values( array_diff( $checked['errors'], array( $empty ) ) );
		if ( $checked['product'] || 'perfsp_rule_base' !== $price->get_error_code() ) {
			array_unshift( $errors, $price->get_error_message() );
		}
		$checked['errors'] = $errors;
		return $checked;
	}

	/**
	 * Build one row from a Validator result.
	 *
	 * @param int                  $id      Product id.
	 * @param array<string, mixed> $checked Result of Validator::check_item().
	 * @return array<string, mixed>
	 */
	private static function row( int $id, array $checked ): array {
		$product  = $checked['product'];
		$new      = (string) $checked['new_price'];
		$sale     = $product ? (string) $product->get_sale_price( 'edit' ) : '';
		$warnings = array();
		$errors   = $checked['errors'];
		if ( '' !== $sale ) {
			$warnings[] = __( 'On sale: the sale price stays as it is.', 'performant-scheduled-prices-for-woocommerce' );
			if ( '' !== $new && (float) $new <= (float) $sale ) {
				$errors[] = __( 'The sale price would be higher than this price', 'performant-scheduled-prices-for-woocommerce' );
			}
		}
		return array(
			'product_id' => $id,
			'parent_id'  => $product ? $product->get_parent_id() : 0,
			'name'       => $product ? $product->get_name() : '',
			'old_price'  => (string) $checked['old_price'],
			'new_price'  => $new,
			'sale_price' => $sale,
			'warnings'   => $warnings,
			'errors'     => $errors,
			'changed'    => false,
		);
	}

	/**
	 * The count line.
	 *
	 * @param array<int, array<string, mixed>> $valid Rows that can change.
	 */
	private static function summary( array $valid ): string {
		$count = count( $valid );
		if ( 0 === $count ) {
			return __( 'No product can change: fix the rows marked.', 'performant-scheduled-prices-for-woocommerce' );
		}
		$times = array_unique( array_column( $valid, 'run_at_gmt' ) );
		sort( $times );
		if ( count( $times ) > 1 ) {
			return sprintf(
				/* translators: 1: number of products, 2: first date and time, 3: last date and time */
				_n( '%1$s product changes between %2$s and %3$s', '%1$s products change between %2$s and %3$s', $count, 'performant-scheduled-prices-for-woocommerce' ),
				number_format_i18n( $count ),
				StoreTime::when( $times[0] ),
				StoreTime::when( $times[ count( $times ) - 1 ] )
			);
		}
		return sprintf(
			/* translators: 1: number of products, 2: date and time */
			_n( '%1$s product changes on %2$s', '%1$s products change on %2$s', $count, 'performant-scheduled-prices-for-woocommerce' ),
			number_format_i18n( $count ),
			StoreTime::when( $times[0] )
		);
	}

	/**
	 * HMAC over the batch, the time and the exact prices shown.
	 *
	 * @param string                           $batch_id Batch id.
	 * @param string                           $run_at   UTC time.
	 * @param array<int, array<string, mixed>> $rows     Rows without errors.
	 */
	private static function sign( string $batch_id, string $run_at, array $rows ): string {
		$list = array();
		foreach ( $rows as $row ) {
			$at     = (string) ( $row['run_at_gmt'] ?? '' );
			$list[] = array( (int) $row['product_id'], (string) $row['old_price'], (string) $row['new_price'], '' === $at ? $run_at : $at );
		}
		return hash_hmac( 'sha256', (string) wp_json_encode( array( $batch_id, $run_at, $list ) ), wp_salt( 'auth' ) );
	}
}
