<?php
/**
 * SPEC §12 zero-queries: no query from our code on a front-end page or another admin page.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests;

use Performant\ScheduledPrices\Lifecycle\Installer;
use WP_UnitTestCase;

/**
 * Covers Must never 6 (SPEC §7, §12).
 */
class ZeroQueriesTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- WordPress's own constant.
		}
		update_option( 'perfsp_db_version', Installer::DB_VERSION, true );
		$GLOBALS['wpdb']->queries = array();
	}

	public function tear_down() {
		set_current_screen( 'front' );
		parent::tear_down();
	}

	public function test_a_front_end_page_runs_no_query_of_ours() {
		$this->go_to( home_url( '/' ) );

		$this->assertSame( array(), $this->our_queries() );
	}

	public function test_another_admin_page_runs_no_query_of_ours() {
		// Core's update checks call WordPress.org on admin_init; they are not ours and need the network.
		remove_action( 'admin_init', '_maybe_update_core' );
		remove_action( 'admin_init', '_maybe_update_plugins' );
		remove_action( 'admin_init', '_maybe_update_themes' );
		// Headers are already sent in a test run.
		remove_action( 'admin_init', 'send_frame_options_header' );
		remove_action( 'admin_init', 'wp_admin_headers' );
		set_current_screen( 'dashboard' );
		do_action( 'admin_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's action.

		$this->assertSame( array(), $this->our_queries() );
	}

	/**
	 * Queries whose call stack has a frame in our src/ (not the tests).
	 *
	 * @return string[]
	 */
	private function our_queries(): array {
		$ours = array();
		foreach ( (array) $GLOBALS['wpdb']->queries as $query ) {
			foreach ( explode( ', ', (string) $query[2] ) as $frame ) {
				if ( str_starts_with( $frame, 'Performant\\ScheduledPrices\\' ) && ! str_starts_with( $frame, 'Performant\\ScheduledPrices\\Tests\\' ) ) {
					$ours[] = $query[0];
					break;
				}
			}
		}
		return $ours;
	}
}
