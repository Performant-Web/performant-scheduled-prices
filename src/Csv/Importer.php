<?php
/**
 * CSV importer: a file of products, prices and optional times read into preview items.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Csv;

use Performant\ScheduledPrices\Change\Validator;
use Performant\ScheduledPrices\Time\StoreTime;
use WP_Error;

/**
 * SPEC §9 component 20; F13. Reads the file once and keeps nothing. Every cell is text and is never evaluated.
 */
final class Importer {

	public const MAX_BYTES = 1048576;
	public const MAX_ROWS  = 200;

	/**
	 * Read a file into items and refused rows.
	 *
	 * @param string $path Path of the uploaded file.
	 * @param int    $size Its size in bytes.
	 * @return array{items: array<int, array<string, string|int>>, refused: array<int, array<string, mixed>>}|WP_Error
	 */
	public static function read( string $path, int $size ) {
		if ( $size > self::MAX_BYTES ) {
			return self::refuse( __( 'The file is larger than 1 MB.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		$text = is_readable( $path ) ? file_get_contents( $path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A local upload, read once.
		if ( false === $text || false !== strpos( $text, "\0" ) || ! preg_match( '//u', $text ) ) {
			return self::refuse( __( 'This doesn\'t look like a CSV file.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		if ( 0 === strpos( $text, "\xEF\xBB\xBF" ) ) {
			$text = substr( $text, 3 );
		}
		$records = self::records( $text );
		$header  = array_map( 'strval', (array) reset( $records ) );
		unset( $records[ (int) key( $records ) ] );
		$columns = self::columns( $header );
		if ( ! isset( $columns['product'], $columns['new_price'] ) ) {
			return self::refuse( __( 'The file needs the columns product and new_price.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		if ( count( $records ) > self::MAX_ROWS ) {
			return self::refuse( __( 'The file has more than 200 rows.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		$items   = array();
		$refused = array();
		foreach ( $records as $line => $cells ) {
			$product = trim( (string) ( $cells[ $columns['product'] ] ?? '' ) );
			$result  = self::row( $product, $cells, $columns );
			if ( is_wp_error( $result ) ) {
				$refused[] = array(
					'line'    => $line,
					'product' => $product,
					'reason'  => $result->get_error_message(),
				);
			} else {
				$items[] = $result;
			}
		}
		return array(
			'items'   => $items,
			'refused' => $refused,
		);
	}

	/**
	 * The records of the file keyed by their line number; the first is the header. Blank lines are skipped.
	 *
	 * @param string $text The file's text, without a byte order mark.
	 * @return array<int, array<int, string>>
	 */
	private static function records( string $text ): array {
		$first     = strtok( $text, "\r\n" );
		$first     = false === $first ? '' : $first;
		$separator = substr_count( $first, ';' ) > substr_count( $first, ',' ) ? ';' : ',';
		$stream    = fopen( 'php://temp', 'r+' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- In memory.
		if ( ! $stream ) {
			return array();
		}
		fwrite( $stream, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- In memory.
		rewind( $stream );
		$records = array();
		$line    = 0;
		do {
			$cells = fgetcsv( $stream, 0, $separator, '"', '' );
			if ( false === $cells ) {
				break;
			}
			++$line;
			if ( array( null ) !== $cells ) {
				$records[ $line ] = array_map( 'strval', $cells );
			}
		} while ( true );
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- In memory.
		return $records;
	}

	/**
	 * Column positions by lower-case name.
	 *
	 * @param array<int, string> $header The header cells.
	 * @return array<string, int>
	 */
	private static function columns( array $header ): array {
		$columns = array();
		foreach ( $header as $i => $name ) {
			$name = strtolower( trim( $name ) );
			if ( in_array( $name, array( 'product', 'new_price', 'run_at' ), true ) && ! isset( $columns[ $name ] ) ) {
				$columns[ $name ] = $i;
			}
		}
		return $columns;
	}

	/**
	 * One data row to an item, or the reason it is refused.
	 *
	 * @param string             $product The product cell.
	 * @param array<int, string> $cells   The row.
	 * @param array<string, int> $columns Column positions.
	 * @return array<string, string|int>|WP_Error
	 */
	private static function row( string $product, array $cells, array $columns ) {
		$id = ctype_digit( $product ) ? (int) $product : (int) wc_get_product_id_by_sku( $product );
		if ( $id < 1 || ! wc_get_product( $id ) ) {
			return new WP_Error( 'perfsp_import_row', __( 'No product with this id or SKU.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		$found = Validator::check_product( $id );
		if ( is_wp_error( $found ) ) {
			return $found;
		}
		$price  = trim( (string) ( $cells[ $columns['new_price'] ] ?? '' ) );
		$parsed = Validator::parse_price( $price );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		$item   = array(
			'product_id' => $id,
			'new_price'  => $price,
		);
		$run_at = trim( (string) ( isset( $columns['run_at'] ) ? ( $cells[ $columns['run_at'] ] ?? '' ) : '' ) );
		if ( '' === $run_at ) {
			return $item;
		}
		if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2}) (\d{2}:\d{2})$/', $run_at, $m ) ) {
			return new WP_Error( 'perfsp_import_row', __( 'Enter a date and a time.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		$utc = StoreTime::to_utc( $m[1], $m[2] );
		if ( ! is_wp_error( $utc ) ) {
			$utc = StoreTime::check_future( $utc );
		}
		if ( is_wp_error( $utc ) ) {
			return $utc;
		}
		return $item + array(
			'date' => $m[1],
			'time' => $m[2],
		);
	}

	/**
	 * A whole-file refusal.
	 *
	 * @param string $message Why.
	 */
	private static function refuse( string $message ): WP_Error {
		return new WP_Error( 'perfsp_import_refused', $message, array( 'status' => 400 ) );
	}
}
