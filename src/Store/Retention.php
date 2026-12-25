<?php
/**
 * Nightly clean-up of settled rows.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Store;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Removes settled rows older than the retention and any beyond the cap, in small batches (SPEC §9 component 10, §10).
 * Pending and applying rows are never deleted.
 */
final class Retention {

	public const OPTION       = 'perfsp_retention_days';
	public const DEFAULT_DAYS = 365;
	public const MAX_DAYS     = 3650;

	/** Settled rows kept at most; §10 budgets the list screen for this many. */
	public const CAP = 10000;

	/** Rows per DELETE statement. */
	public const BATCH = 500;

	/**
	 * Cron callback.
	 */
	public static function on_cleanup(): void {
		self::run();
	}

	/**
	 * Days to keep settled rows; anything but an integer from 1 to 3650 gives 365.
	 */
	public static function days(): int {
		$value = get_option( self::OPTION, self::DEFAULT_DAYS );
		if ( is_string( $value ) && 1 === preg_match( '/^\d+$/', $value ) ) {
			$value = (int) $value;
		}
		return is_int( $value ) && $value >= 1 && $value <= self::MAX_DAYS ? $value : self::DEFAULT_DAYS;
	}

	/**
	 * Delete old settled rows, then the oldest beyond the cap, until the time limit is reached.
	 *
	 * @param ?DateTimeImmutable $now        The current time; defaults to now.
	 * @param int                $time_limit Seconds to work; at least one batch runs when there is work.
	 * @return int Rows deleted.
	 */
	public static function run( ?DateTimeImmutable $now = null, int $time_limit = 20 ): int {
		if ( ! ChangeTable::exists() ) {
			return 0;
		}
		$now      = $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$cutoff   = $now->setTimezone( new DateTimeZone( 'UTC' ) )->modify( '-' . self::days() . ' days' )->format( 'Y-m-d H:i:s' );
		$deadline = microtime( true ) + $time_limit;
		$deleted  = 0;

		do {
			$batch    = ChangeTable::delete_settled_before( $cutoff, self::BATCH );
			$deleted += $batch;
		} while ( self::BATCH === $batch && microtime( true ) < $deadline );
		if ( self::BATCH === $batch ) {
			return $deleted; // Time is up; the rest waits for tomorrow night.
		}

		$excess = ChangeTable::count( ChangeTable::SETTLED ) - self::CAP;
		while ( $excess > 0 ) {
			$batch    = ChangeTable::delete_oldest_settled( min( self::BATCH, $excess ) );
			$deleted += $batch;
			$excess  -= self::BATCH;
			if ( 0 === $batch || microtime( true ) >= $deadline ) {
				break;
			}
		}
		return $deleted;
	}
}
