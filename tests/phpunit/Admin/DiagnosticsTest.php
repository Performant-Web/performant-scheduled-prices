<?php
/**
 * Tests for Copy diagnostics.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Admin;

use Performant\ScheduledPrices\Admin\Diagnostics;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Store\ChangeTable;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers Admin\Diagnostics and its REST route (SPEC §9 components 14 and 17).
 */
class DiagnosticsTest extends WP_UnitTestCase {

	/**
	 * The administrator.
	 *
	 * @var int
	 */
	private $admin = 0;

	/**
	 * The administrator's email.
	 *
	 * @var string
	 */
	private $email = '';

	public function set_up() {
		parent::set_up();
		$this->email = 'secret-' . wp_generate_password( 8, false ) . '@example.org';
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		Installer::install();
		$this->admin = self::factory()->user->create(
			array(
				'role'         => 'administrator',
				'user_email'   => $this->email,
				'display_name' => 'Pat Secretname',
			)
		);
		get_userdata( $this->admin )->add_cap( 'manage_woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown
		wp_set_current_user( $this->admin );
	}

	public function tear_down() {
		wp_delete_user( $this->admin );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		parent::tear_down();
	}

	public function test_text_has_each_heading() {
		$text = Diagnostics::text();
		foreach ( array( 'WordPress:', 'PHP:', 'Database server:', 'Web server:', 'WooCommerce:', 'Plugin version:', 'perfsp_db_version:', 'Multisite:', 'Home:', 'Retention days:', 'Keep data on delete:', 'Store time zone:', 'Active plugins:', 'Theme:', 'Action Scheduler:', 'DISABLE_WP_CRON:', 'Changes pending:', 'Changes needing a look:', 'Changes overdue:', 'Last settled changes:', 'Problems detected:' ) as $heading ) {
			$this->assertStringContainsString( $heading, $text );
		}
	}

	public function test_an_overdue_pending_row_is_listed_as_a_problem() {
		$this->row( 'pending', '-1 day' );
		$text = Diagnostics::text();
		$this->assertStringContainsString( 'Changes overdue: 1', $text );
		$this->assertStringContainsString( "Changes are overdue: WooCommerce's scheduler hasn't run.", $text );
	}

	public function test_no_problem_when_nothing_is_overdue() {
		$this->row( 'pending', '+1 day' );
		$this->assertStringContainsString( 'Problems detected: none', Diagnostics::text() );
	}

	public function test_a_stuck_applying_row_needs_a_look() {
		$this->row( 'applying', '-1 day', gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ) );
		$text = Diagnostics::text();
		$this->assertStringContainsString( 'Changes needing a look: 1', $text );
		$this->assertStringContainsString( "A change started but didn't finish.", $text );
	}

	public function test_stuck_rows_are_counted_past_one_hundred() {
		$stuck = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );
		for ( $i = 0; $i < 101; $i++ ) {
			$this->row( 'applying', '-1 day', $stuck );
		}
		$this->assertStringContainsString( 'Changes needing a look: 101', Diagnostics::text() );
	}

	public function test_a_row_inside_the_stuck_window_is_not_counted() {
		$this->row( 'applying', '-1 day', gmdate( 'Y-m-d H:i:s', time() - 60 ) );
		$this->assertStringContainsString( 'Changes needing a look: 0', Diagnostics::text() );
	}

	public function test_settled_rows_are_listed_without_personal_data() {
		$this->row( 'applied', '-1 day', gmdate( 'Y-m-d H:i:s' ) );
		$text = Diagnostics::text();
		$this->assertStringContainsString( 'applied due', $text );
		$this->assertStringNotContainsString( $this->email, $text );
		$this->assertStringNotContainsString( 'Secretname', $text );
		$this->assertStringNotContainsString( 'created_by', $text );
		$this->assertStringNotContainsString( ABSPATH, $text );
		$this->assertStringContainsString( 'Home: http', $text );
		$this->assertStringNotContainsString( 'Home: ' . home_url() . '/', $text );
	}

	public function test_site_health_section_is_present() {
		$info = apply_filters( 'debug_information', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's filter.
		$this->assertArrayHasKey( 'performant-scheduled-prices', $info );
		$this->assertNotEmpty( $info['performant-scheduled-prices']['fields'] );
	}

	public function test_building_it_makes_no_http_request() {
		$calls  = 0;
		$filter = static function ( $pre ) use ( &$calls ) {
			++$calls;
			return $pre;
		};
		add_filter( 'pre_http_request', $filter );
		Diagnostics::text();
		remove_filter( 'pre_http_request', $filter );
		$this->assertSame( 0, $calls );
	}

	public function test_the_route_returns_the_text_to_managers_only() {
		do_action( 'rest_api_init' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's hook.
		$req = new WP_REST_Request( 'GET', '/performant-scheduled-prices/v1/diagnostics' );
		$res = rest_do_request( $req );
		$this->assertSame( 200, $res->get_status() );
		$this->assertStringContainsString( 'Plugin version:', $res->get_data()['text'] );

		wp_set_current_user( 0 );
		$this->assertSame( 403, rest_do_request( $req )->get_status() );
	}

	private function row( string $status, string $due, ?string $applied = null ): void {
		global $wpdb;
		$id  = ChangeTable::insert(
			array(
				'product_id'   => 1,
				'product_name' => 'Saved name',
				'old_price'    => '10.00',
				'new_price'    => '12.00',
				'run_at_gmt'   => gmdate( 'Y-m-d H:i:s', strtotime( $due ) ),
				'store_tz'     => 'UTC',
				'created_by'   => $this->admin,
			)
		);
		$set = array( 'status' => $status );
		if ( $applied ) {
			$set['applied_at_gmt'] = $applied;
		}
		$wpdb->update( Installer::table(), $set, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Installer::table() ); // phpcs:ignore WordPress.DB
	}
}
