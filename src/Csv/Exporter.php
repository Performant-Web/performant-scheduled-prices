<?php
/**
 * CSV exporter: the Pending list or the Log written to a stream.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Csv;

use InvalidArgumentException;
use Performant\ScheduledPrices\Admin\ListScreen;
use Performant\ScheduledPrices\Change\Claim;
use Performant\ScheduledPrices\Store\ChangeTable;

/**
 * SPEC §9 component 21; F14. Reads 500 rows at a time and writes each as it goes. Never writes a user id or batch id.
 */
final class Exporter {

	public const PENDING = 'pending';
	public const LOG     = 'log';

	/**
	 * Write a header and one line per change.
	 *
	 * @param resource $handle An open stream.
	 * @param string   $which   pending or log.
	 * @return int Data rows written.
	 * @throws InvalidArgumentException For any other list.
	 */
	public static function write( $handle, string $which ): int {
		if ( ! in_array( $which, array( self::PENDING, self::LOG ), true ) ) {
			throw new InvalidArgumentException( 'Unknown list.' );
		}
		$log      = self::LOG === $which;
		$statuses = $log ? ChangeTable::SETTLED : ChangeTable::WAITING;
		$order    = $log ? 'DESC' : 'ASC';
		fwrite( $handle, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- A stream we were given.
		self::line( $handle, self::header( $log ) );
		$count = 0;
		$page  = 1;
		$more  = true;
		while ( $more ) {
			$rows = ChangeTable::export_page( $statuses, $order, $page++ );
			$more = ChangeTable::EXPORT_PAGE_SIZE === count( $rows );
			foreach ( $rows as $row ) {
				self::line( $handle, self::cells( $row, $log ) );
				++$count;
			}
		}
		return $count;
	}

	/**
	 * The download's file name.
	 *
	 * @param string $which pending or log.
	 */
	public static function filename( string $which ): string {
		return 'scheduled-prices-' . ( self::LOG === $which ? 'log' : 'pending' ) . '-' . wp_date( 'Y-m-d' ) . '.csv';
	}

	/**
	 * Column names.
	 *
	 * @param bool $log Whether this is the Log.
	 * @return string[]
	 */
	private static function header( bool $log ): array {
		$head = array( 'product_id', 'product', 'old_price', 'new_price', 'run_at', 'run_at_utc', 'status' );
		return $log ? array_merge( $head, array( 'ran_at', 'ran_at_utc', 'reason' ) ) : $head;
	}

	/**
	 * One row's cells.
	 *
	 * @param array<string, mixed> $row A ChangeTable row.
	 * @param bool                 $log Whether this is the Log.
	 * @return string[]
	 */
	private static function cells( array $row, bool $log ): array {
		$zone  = wp_timezone();
		$run   = (string) $row['run_at_gmt'];
		$cells = array(
			(string) $row['product_id'],
			self::safe( (string) $row['product_name'] ),
			(string) $row['old_price'],
			(string) $row['new_price'],
			self::local( $run, $zone ),
			$run,
			ListScreen::status_label( (string) $row['status'], Claim::needs_a_look( $row ) ),
		);
		if ( ! $log ) {
			return $cells;
		}
		$ran = (string) ( $row['applied_at_gmt'] ?? '' );
		$ran = ( '' === $ran || 0 === strpos( $ran, '0000' ) ) ? '' : $ran;
		return array_merge( $cells, array( self::local( $ran, $zone ), $ran, self::safe( (string) $row['reason'] ) ) );
	}

	/**
	 * A stored UTC time in store time, Y-m-d H:i.
	 *
	 * @param string        $gmt  Stored time or empty.
	 * @param \DateTimeZone $zone Store zone.
	 */
	private static function local( string $gmt, \DateTimeZone $zone ): string {
		return '' === $gmt ? '' : (string) wp_date( 'Y-m-d H:i', ( new \DateTimeImmutable( $gmt, new \DateTimeZone( 'UTC' ) ) )->getTimestamp(), $zone );
	}

	/**
	 * Stop a spreadsheet reading text as a formula.
	 *
	 * @param string $text A name or reason.
	 */
	private static function safe( string $text ): string {
		return '' !== $text && false !== strpos( '=+-@', $text[0] ) ? "'" . $text : $text;
	}

	/**
	 * Write one CSV line.
	 *
	 * @param resource $handle The stream.
	 * @param string[] $cells  Cells.
	 */
	private static function line( $handle, array $cells ): void {
		fputcsv( $handle, $cells, ',', '"', '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fputcsv -- A stream we were given.
	}
}
