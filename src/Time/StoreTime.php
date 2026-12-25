<?php
/**
 * Store time: the owner's date and time to UTC, and stored UTC times back for display.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Time;

use DateTimeImmutable;
use DateTimeZone;
use WP_Error;

/**
 * Pure logic, no database, no hooks (SPEC §9 component 1; F1, F2, F8).
 */
final class StoreTime {

	/**
	 * The store's zone name as kept in the store_tz column.
	 */
	public static function zone_name(): string {
		return wp_timezone_string();
	}

	/**
	 * Turn a store-time date (Y-m-d) and time (H:i) into UTC.
	 *
	 * @param string        $date Y-m-d.
	 * @param string        $time H:i, 24-hour.
	 * @param ?DateTimeZone $zone Defaults to the store's zone.
	 * @return DateTimeImmutable|WP_Error
	 */
	public static function to_utc( string $date, string $time, ?DateTimeZone $zone = null ) {
		$zone  = $zone ?? wp_timezone();
		$error = new WP_Error( 'perfsp_time_invalid', __( 'Enter a date and a time.', 'performant-scheduled-prices-for-woocommerce' ) );

		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $d ) || ! preg_match( '/^([01]\d|2[0-3]):([0-5]\d)$/', $time, $t ) ) {
			return $error;
		}
		if ( ! checkdate( (int) $d[2], (int) $d[3], (int) $d[1] ) ) {
			return $error;
		}

		// The wall-clock time read as if it were UTC, so offsets can be tried against it.
		$local = ( new DateTimeImmutable( "$date $time:00", new DateTimeZone( 'UTC' ) ) )->getTimestamp();

		$valid = array();
		foreach ( self::nearby_offsets( $zone, $local ) as $offset ) {
			$instant = $local - $offset;
			if ( self::offset_at( $zone, $instant ) === $offset ) {
				$valid[] = $instant;
			}
		}

		if ( ! $valid ) {
			return self::skipped_error( $zone, $local );
		}

		// A repeated hour has two instants; the first one wins.
		return ( new DateTimeImmutable( '@' . min( $valid ) ) )->setTimezone( new DateTimeZone( 'UTC' ) );
	}

	/**
	 * The time must be strictly later than now.
	 *
	 * @param DateTimeImmutable  $utc The chosen time.
	 * @param ?DateTimeImmutable $now Defaults to the current time.
	 * @return true|WP_Error
	 */
	public static function check_future( DateTimeImmutable $utc, ?DateTimeImmutable $now = null ) {
		$now = $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		if ( $utc->getTimestamp() > $now->getTimestamp() ) {
			return true;
		}
		return new WP_Error( 'perfsp_time_past', __( 'Choose a time in the future.', 'performant-scheduled-prices-for-woocommerce' ) );
	}

	/**
	 * A stored UTC time (Y-m-d H:i:s) shown in the zone, e.g. "3 Jan 2027, 09:00".
	 *
	 * @param string        $gmt  Stored UTC time.
	 * @param ?DateTimeZone $zone Defaults to the store's current zone.
	 */
	public static function when( string $gmt, ?DateTimeZone $zone = null ): string {
		return (string) wp_date( 'j M Y, H:i', self::timestamp( $gmt ), $zone ?? wp_timezone() );
	}

	/**
	 * Like when(), with the UTC offset in effect at that instant, e.g. "3 Jan 2027, 09:00 (UTC-05:00)".
	 *
	 * @param string        $gmt  Stored UTC time.
	 * @param ?DateTimeZone $zone Defaults to the store's current zone.
	 */
	public static function when_with_offset( string $gmt, ?DateTimeZone $zone = null ): string {
		$zone = $zone ?? wp_timezone();
		return self::when( $gmt, $zone ) . ' (UTC' . wp_date( 'P', self::timestamp( $gmt ), $zone ) . ')';
	}

	/**
	 * Unix timestamp of a stored UTC time.
	 *
	 * @param string $gmt Y-m-d H:i:s in UTC.
	 */
	private static function timestamp( string $gmt ): int {
		return ( new DateTimeImmutable( $gmt, new DateTimeZone( 'UTC' ) ) )->getTimestamp();
	}

	/**
	 * UTC offset in seconds at an instant.
	 *
	 * @param DateTimeZone $zone    Zone.
	 * @param int          $instant Unix timestamp.
	 */
	private static function offset_at( DateTimeZone $zone, int $instant ): int {
		return $zone->getOffset( new DateTimeImmutable( '@' . $instant ) );
	}

	/**
	 * The offsets in force a day either side of a wall-clock time.
	 *
	 * @param DateTimeZone $zone  Zone.
	 * @param int          $local Wall-clock time as a UTC timestamp.
	 * @return int[]
	 */
	private static function nearby_offsets( DateTimeZone $zone, int $local ): array {
		return array_unique(
			array(
				self::offset_at( $zone, $local - DAY_IN_SECONDS * 2 ),
				self::offset_at( $zone, $local + DAY_IN_SECONDS * 2 ),
			)
		);
	}

	/**
	 * The error for a time that falls in the gap when clocks go forward.
	 *
	 * @param DateTimeZone $zone  Zone.
	 * @param int          $local Wall-clock time as a UTC timestamp.
	 */
	private static function skipped_error( DateTimeZone $zone, int $local ): WP_Error {
		$nearest = gmdate( 'H:i', $local );
		$utc     = new DateTimeZone( 'UTC' );
		$changes = $zone->getTransitions( $local - DAY_IN_SECONDS * 2, $local + DAY_IN_SECONDS * 2 );
		foreach ( array_slice( $changes, 1 ) as $change ) {
			$before = self::offset_at( $zone, $change['ts'] - 1 );
			// The gap runs from the old wall-clock time to the new one at the moment of change.
			if ( $local >= $change['ts'] + $before && $local < $change['ts'] + $change['offset'] ) {
				$nearest = gmdate( 'H:i', $change['ts'] + $change['offset'] );
				break;
			}
		}

		return new WP_Error(
			'perfsp_time_skipped',
			sprintf(
				/* translators: 1: date such as 14 Mar 2027, 2: time such as 03:00 */
				__( 'That time doesn\'t exist on %1$s because the clocks go forward. The nearest valid time is %2$s.', 'performant-scheduled-prices-for-woocommerce' ),
				wp_date( 'j M Y', $local, $utc ),
				$nearest
			),
			array( 'nearest' => $nearest )
		);
	}
}
