<?php
/**
 * The atomic claim that lets only one run apply a change (SPEC §7, §9).
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Change;

use DateTimeImmutable;
use DateTimeZone;
use Performant\ScheduledPrices\Store\ChangeTable;

/**
 * Moves a row from pending to applying in one guarded UPDATE, and says which applying rows have stalled.
 * No hooks; the price check and the write belong to Change\Applier.
 */
final class Claim {

	/** Action Scheduler's default claim timeout, in seconds. */
	private const DEFAULT_TIMEOUT = 300;

	/**
	 * Claim a pending row for this run.
	 *
	 * @param int                    $change_id The row id.
	 * @param DateTimeImmutable|null $now       The claim time; defaults to now. Stored in applied_at_gmt.
	 * @return bool True only for the one run whose UPDATE changed the row.
	 */
	public static function claim( int $change_id, ?DateTimeImmutable $now = null ): bool {
		$now = $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		return ChangeTable::transition(
			$change_id,
			ChangeTable::PENDING,
			ChangeTable::APPLYING,
			array( 'applied_at_gmt' => $now->format( 'Y-m-d H:i:s' ) )
		);
	}

	/**
	 * Seconds an applying row may stay claimed before it is shown as "Needs a look": twice Action Scheduler's timeout.
	 *
	 * The timeout is Action Scheduler's own, so a row older than this belongs to a run that died (SPEC §15, 6).
	 */
	public static function stuck_after(): int {
		// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores, WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Action Scheduler's filter, which we read.
		$timeout = (int) apply_filters( 'action_scheduler_timeout_period', self::DEFAULT_TIMEOUT );
		return 2 * $timeout;
	}

	/**
	 * The GMT time before which a claim counts as stuck: the same cut-off as needs_a_look(), for a query to use.
	 *
	 * @param DateTimeImmutable $now The time to measure from.
	 * @return string 'Y-m-d H:i:s' in GMT.
	 */
	public static function stuck_before( DateTimeImmutable $now ): string {
		return $now->modify( '-' . self::stuck_after() . ' seconds' )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Whether a row is applying for longer than stuck_after(). Such a row is never applied again automatically.
	 *
	 * @param array<string, mixed>   $row The row, as ChangeTable returns it.
	 * @param DateTimeImmutable|null $now The time to compare with; defaults to now.
	 */
	public static function needs_a_look( array $row, ?DateTimeImmutable $now = null ): bool {
		if ( ChangeTable::APPLYING !== ( $row['status'] ?? '' ) || empty( $row['applied_at_gmt'] ) ) {
			return false;
		}
		$now     = $now ?? new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$claimed = new DateTimeImmutable( (string) $row['applied_at_gmt'], new DateTimeZone( 'UTC' ) );
		return $now->getTimestamp() - $claimed->getTimestamp() > self::stuck_after();
	}
}
