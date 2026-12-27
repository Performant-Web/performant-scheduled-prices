<?php
/**
 * Dates for tests that reach the real clock, always ahead of today in store time.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Support;

/**
 * A fixed date in a test goes stale; these do not (QUALITY §8.1).
 */
final class Dates {

	/**
	 * A date and time the given days from now, in the store's time zone.
	 *
	 * @param int    $days Days ahead of today.
	 * @param string $time Time of day, H:i.
	 * @return array{date: string, time: string}
	 */
	public static function ahead( int $days, string $time = '09:00' ): array {
		return array(
			'date' => wp_date( 'Y-m-d', time() + $days * DAY_IN_SECONDS, wp_timezone() ),
			'time' => $time,
		);
	}

	/**
	 * The date part of ahead().
	 *
	 * @param int $days Days ahead of today.
	 * @return string
	 */
	public static function date( int $days = 30 ): string {
		return self::ahead( $days )['date'];
	}

	/**
	 * The UTC time ("Y-m-d H:i:s") of a store-time date and time.
	 *
	 * @param string $date Y-m-d.
	 * @param string $time H:i.
	 * @return string
	 */
	public static function gmt( string $date, string $time = '09:00' ): string {
		return get_gmt_from_date( $date . ' ' . $time . ':00' );
	}
}
