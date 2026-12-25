<?php
/**
 * Tests for store time (SPEC §12 time-zones).
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Time;

use DateTimeImmutable;
use DateTimeZone;
use Performant\ScheduledPrices\Time\StoreTime;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers Time\StoreTime (F1, F2, F8).
 */
class StoreTimeTest extends WP_UnitTestCase {

	private function utc( $result ): string {
		$this->assertInstanceOf( DateTimeImmutable::class, $result );
		return $result->format( 'Y-m-d H:i:s' );
	}

	public function test_toronto_winter_to_utc(): void {
		$zone = new DateTimeZone( 'America/Toronto' );
		$utc  = StoreTime::to_utc( '2027-01-03', '09:00', $zone );
		$this->assertSame( '2027-01-03 14:00:00', $this->utc( $utc ) );
		$this->assertSame( '3 Jan 2027, 09:00 (UTC-05:00)', StoreTime::when_with_offset( '2027-01-03 14:00:00', $zone ) );
	}

	public function test_skipped_hour_is_refused_with_nearest_time(): void {
		$result = StoreTime::to_utc( '2027-03-14', '02:30', new DateTimeZone( 'America/Toronto' ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfsp_time_skipped', $result->get_error_code() );
		$this->assertSame( array( 'nearest' => '03:00' ), $result->get_error_data() );
		$this->assertStringContainsString( '14 Mar 2027', $result->get_error_message() );
		$this->assertStringContainsString( 'The nearest valid time is 03:00.', $result->get_error_message() );
	}

	public function test_repeated_hour_uses_first_occurrence(): void {
		$zone = new DateTimeZone( 'America/Toronto' );
		$utc  = StoreTime::to_utc( '2027-11-07', '01:30', $zone );
		$this->assertSame( '2027-11-07 05:30:00', $this->utc( $utc ) );
		$this->assertSame( '7 Nov 2027, 01:30 (UTC-04:00)', StoreTime::when_with_offset( '2027-11-07 05:30:00', $zone ) );
		$this->assertSame( '7 Nov 2027, 01:30 (UTC-05:00)', StoreTime::when_with_offset( '2027-11-07 06:30:00', $zone ) );
	}

	public function test_half_hour_zones(): void {
		$this->assertSame( '2027-01-03 03:30:00', $this->utc( StoreTime::to_utc( '2027-01-03', '09:00', new DateTimeZone( 'Asia/Kolkata' ) ) ) );
		$this->assertSame( '2027-01-03 03:30:00', $this->utc( StoreTime::to_utc( '2027-01-03', '09:00', new DateTimeZone( '+05:30' ) ) ) );
	}

	public function test_lord_howe_skipped_half_hour_is_refused_with_nearest_time(): void {
		// Lord Howe moves clocks by 30 minutes: 02:00 becomes 02:30 on 3 Oct 2027.
		$result = StoreTime::to_utc( '2027-10-03', '02:15', new DateTimeZone( 'Australia/Lord_Howe' ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfsp_time_skipped', $result->get_error_code() );
		$this->assertSame( array( 'nearest' => '02:30' ), $result->get_error_data() );
	}

	public function test_lord_howe_repeated_half_hour_uses_first_occurrence(): void {
		// Clocks go back from 02:00 to 01:30 on 4 Apr 2027; 01:45 happens twice.
		// The first occurrence is at +11:00, so 01:45 local is 14:45 UTC on 3 Apr.
		$utc = StoreTime::to_utc( '2027-04-04', '01:45', new DateTimeZone( 'Australia/Lord_Howe' ) );
		$this->assertSame( '2027-04-03 14:45:00', $this->utc( $utc ) );
	}

	public function test_fixed_offset_store_zone_name(): void {
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', 5.5 );
		$this->assertSame( '+05:30', StoreTime::zone_name() );
		$this->assertSame( '2027-01-03 03:30:00', $this->utc( StoreTime::to_utc( '2027-01-03', '09:00' ) ) );
	}

	public function test_display_follows_the_zone_passed(): void {
		$this->assertSame( '3 Jan 2027, 09:00', StoreTime::when( '2027-01-03 14:00:00', new DateTimeZone( 'America/Toronto' ) ) );
		$this->assertSame( '3 Jan 2027, 15:00', StoreTime::when( '2027-01-03 14:00:00', new DateTimeZone( 'Europe/Paris' ) ) );
	}

	public function test_check_future(): void {
		$now = new DateTimeImmutable( '2027-01-03 13:59:30', new DateTimeZone( 'UTC' ) );
		$this->assertTrue( StoreTime::check_future( new DateTimeImmutable( '2027-01-03 14:00:00', new DateTimeZone( 'UTC' ) ), $now ) );
		foreach ( array( '2027-01-03 13:59:00', '2027-01-03 13:00:00' ) as $past ) {
			$result = StoreTime::check_future( new DateTimeImmutable( $past, new DateTimeZone( 'UTC' ) ), $now );
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'perfsp_time_past', $result->get_error_code() );
			$this->assertSame( 'Choose a time in the future.', $result->get_error_message() );
		}
	}

	/**
	 * Input the owner can't have meant is refused.
	 *
	 * @dataProvider invalid_inputs
	 * @param string $date Date input.
	 * @param string $time Time input.
	 */
	public function test_invalid_input( string $date, string $time ): void {
		$result = StoreTime::to_utc( $date, $time, new DateTimeZone( 'UTC' ) );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'perfsp_time_invalid', $result->get_error_code() );
	}

	public function invalid_inputs(): array {
		return array(
			'bad day' => array( '2027-02-30', '09:00' ),
			'hour 25' => array( '2027-02-03', '25:00' ),
			'am/pm'   => array( '2027-02-03', '9:00 am' ),
			'empty'   => array( '', '' ),
		);
	}
}
