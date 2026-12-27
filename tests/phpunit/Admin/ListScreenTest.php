<?php
/**
 * Tests for the list screen and its settings form.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Admin;

use Performant\ScheduledPrices\Admin\ListScreen;
use Performant\ScheduledPrices\Admin\LogSettings;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Store\ChangeTable;
use Performant\ScheduledPrices\Store\Retention;
use Performant\ScheduledPrices\Tests\Lab\Products;
use WPDieException;
use WP_UnitTestCase;

/**
 * Covers Admin\ListScreen and Admin\LogSettings (SPEC §9, F5, F7, §10).
 */
class ListScreenTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Products::skip_without_woocommerce( $this );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		delete_option( Retention::OPTION );
		delete_option( ListScreen::KEEP_OPTION );
		Installer::install();
		$this->act_as( 'shop_manager' );
	}

	public function tear_down() {
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		delete_option( Retention::OPTION );
		delete_option( ListScreen::KEEP_OPTION );
		$_GET  = array();
		$_POST = array();
		parent::tear_down();
	}

	public function test_the_page_renders_for_a_shop_manager_and_is_refused_for_a_customer() {
		ChangeTable::insert( $this->change() );
		$html = $this->render( array() );
		$this->assertStringContainsString( 'Saved name', $html );
		$this->assertStringContainsString( '10.00 → 12.00', $html );
		$this->assertStringContainsString( 'data-perfsp-action="cancel"', $html );

		$this->assertStringContainsString( 'No price changes are waiting.', $this->render( array( 'paged' => 1 ), true ) );

		$this->act_as( 'customer' );
		$this->expectException( WPDieException::class );
		ListScreen::render();
	}

	/**
	 * In a right-to-left admin the bidi algorithm would show "old → new" backwards around the arrow unless the
	 * cell is isolated as left-to-right (admin-visual spec, right-to-left).
	 */
	public function test_the_price_arrow_stays_left_to_right_in_a_right_to_left_admin() {
		ChangeTable::insert( $this->change() );
		$html = $this->render( array() );
		$this->assertStringContainsString( '<span dir="ltr">10.00 → 12.00</span>', $html );
	}

	public function test_each_tab_links_to_its_export_when_it_has_rows_and_disables_it_when_empty() {
		ChangeTable::insert( $this->change() );
		$html = $this->render( array() );
		$this->assertMatchesRegularExpression( '/<a class="button" href="[^"]*list=pending[^"]*_wpnonce=/', $html );
		$this->assertStringNotContainsString( 'There is nothing to export.', $html );

		$id = ChangeTable::insert( $this->change() );
		ChangeTable::transition( $id, 'pending', 'applying' );
		ChangeTable::transition( $id, 'applying', 'applied' );
		$this->assertMatchesRegularExpression( '/<a class="button" href="[^"]*list=log[^"]*_wpnonce=/', $this->render( array( 'tab' => 'log' ) ) );

		$empty = $this->render( array( 'tab' => 'log' ), true );
		$this->assertStringContainsString( '<button type="button" class="button" disabled>Export CSV</button>', $empty );
		$this->assertStringContainsString( 'There is nothing to export.', $empty );
		$this->assertStringContainsString( 'There is nothing to export.', $this->render( array() ) );
	}

	public function test_without_woocommerce_the_page_says_how_many_changes_are_waiting() {
		global $wp_filter;
		unset( $wp_filter['perfsp_apply_change'] );
		\Performant\ScheduledPrices\Plugin::wire( false );
		$ids = array( ChangeTable::insert( $this->change() ), ChangeTable::insert( $this->change() ), ChangeTable::insert( $this->change() ) );
		ChangeTable::transition( $ids[2], 'pending', 'applying' );

		ob_start();
		ListScreen::render_unavailable();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'WooCommerce isn&#039;t active', $html );
		$this->assertStringContainsString( '3 changes are waiting', $html );

		do_action( 'perfsp_apply_change', $ids[0] );
		$this->assertSame( 'pending', ChangeTable::get( $ids[0] )['status'] );

		$this->act_as( 'customer' );
		$this->expectException( WPDieException::class );
		ListScreen::render_unavailable();
	}

	public function test_the_log_headings_go_through_gettext_as_literal_strings() {
		$id = ChangeTable::insert( $this->change() );
		ChangeTable::transition( $id, 'pending', 'skipped', array( 'reason' => 'Gone' ) );
		$marker = static function ( $translated, $text, $domain ) {
			return 'Scheduled by' === $text && 'performant-scheduled-prices-for-woocommerce' === $domain ? 'MARKER-HEADING' : $translated;
		};
		add_filter( 'gettext', $marker, 10, 3 );
		$html = $this->render( array( 'tab' => 'log' ) );
		remove_filter( 'gettext', $marker, 10 );
		$this->assertStringContainsString( '<th scope="col">MARKER-HEADING</th>', $html );
	}

	public function test_a_recent_skip_shows_the_notice() {
		$id = ChangeTable::insert( $this->change() );
		ChangeTable::transition( $id, 'pending', 'skipped', array( 'reason' => 'Product no longer exists' ) );
		$html = $this->render( array() );
		$this->assertStringContainsString( 'data-perfsp-notice', $html );
		$this->assertStringContainsString( 'Saved name: Product no longer exists', $html );
	}

	public function test_the_settings_are_saved_and_bad_input_is_refused() {
		$both = array(
			'retention_days' => '30',
			'keep_data'      => '1',
		);
		$this->assertTrue( LogSettings::save( $both ) );
		$this->assertSame( 30, Retention::days() );
		$this->assertSame( 1, (int) get_option( ListScreen::KEEP_OPTION ) );

		$this->assertFalse( LogSettings::save( array( 'retention_days' => '0' ) ) );
		$this->assertFalse( LogSettings::save( array( 'retention_days' => '5000' ) ) );
		$this->assertFalse( LogSettings::save( array( 'retention_days' => 'abc' ) ) );
		$this->assertSame( 30, Retention::days() );
		$this->assertSame( 1, (int) get_option( ListScreen::KEEP_OPTION ) );

		$this->assertTrue( LogSettings::save( array( 'retention_days' => '30' ) ) );
		$this->assertSame( 0, (int) get_option( ListScreen::KEEP_OPTION ) );
	}

	public function test_the_settings_handler_refuses_a_missing_nonce() {
		$_POST = array( 'retention_days' => '30' );
		try {
			LogSettings::handle();
			$this->fail( 'Expected the request to be refused.' );
		} catch ( WPDieException $e ) {
			$this->assertSame( Retention::DEFAULT_DAYS, Retention::days() );
		}
	}

	public function test_the_script_loads_on_our_page_only() {
		ListScreen::register_menu();
		ListScreen::enqueue( 'index.php' );
		$this->assertFalse( wp_script_is( 'perfsp-list-screen', 'enqueued' ) );
	}

	public function test_10000_rows_cost_6_queries_or_fewer_on_each_tab() {
		global $wpdb;
		$product = Products::simple();
		$table   = Installer::table();
		foreach ( array( 'pending', 'applied' ) as $status ) {
			for ( $chunk = 0; $chunk < 10; $chunk++ ) {
				$values = array();
				for ( $i = 0; $i < 1000; $i++ ) {
					$n        = $chunk * 1000 + $i;
					$values[] = $wpdb->prepare(
						"(%d, 0, %s, '10.00', '12.00', %s, 'UTC', %s, '', '', '', 1, %s)",
						$product,
						'Name ' . $n,
						gmdate( 'Y-m-d H:i:s', time() + 3600 + $n * 60 ),
						$status,
						gmdate( 'Y-m-d H:i:s' )
					);
				}
				// phpcs:ignore WordPress.DB
				$wpdb->query( "INSERT INTO {$table} (product_id, parent_id, product_name, old_price, new_price, run_at_gmt, store_tz, status, reason, applied_old_price, batch_id, created_by, created_gmt) VALUES " . implode( ',', $values ) );
			}
		}
		if ( ! defined( 'SAVEQUERIES' ) ) {
			define( 'SAVEQUERIES', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Core's constant.
		}
		foreach ( array( array(), array( 'tab' => 'log' ) ) as $get ) {
			wp_cache_flush();
			wp_get_current_user();
			current_user_can( 'manage_woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Core's own lookups, not ours.
			$wpdb->queries = array();
			$this->render( $get );
			$ours = array_filter(
				(array) $wpdb->queries,
				static function ( $query ) {
					// Core reloads the autoloaded options after the cache flush above; that is not ours.
					return false !== strpos( $query[2], 'ListScreen::' ) && false === strpos( $query[0], 'autoload IN' );
				}
			);
			$this->assertLessThanOrEqual( 6, count( $ours ), implode( "\n", wp_list_pluck( $ours, 0 ) ) );
		}
	}

	/**
	 * Render the page and return its HTML.
	 *
	 * @param array<string, mixed> $get   Query string.
	 * @param bool                 $wipe  Delete every row first.
	 */
	private function render( array $get, bool $wipe = false ): string {
		global $wpdb;
		if ( $wipe ) {
			$wpdb->query( 'DELETE FROM ' . Installer::table() ); // phpcs:ignore WordPress.DB
		}
		$_GET = $get;
		ob_start();
		ListScreen::render();
		return (string) ob_get_clean();
	}

	/**
	 * A pending change's columns.
	 *
	 * @return array<string, mixed>
	 */
	private function change(): array {
		return array(
			'product_id'   => Products::simple(),
			'product_name' => 'Saved name',
			'old_price'    => '10.00',
			'new_price'    => '12.00',
			'run_at_gmt'   => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
			'store_tz'     => 'UTC',
			'created_by'   => 1,
		);
	}

	/**
	 * Become a user with a role (and WooCommerce's capability for the shop manager).
	 *
	 * @param string $role The role.
	 */
	private function act_as( string $role ): void {
		$user = self::factory()->user->create( array( 'role' => $role ) );
		if ( 'shop_manager' === $role ) {
			get_userdata( $user )->add_cap( 'manage_woocommerce' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown
		}
		wp_set_current_user( $user );
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Installer::table() ); // phpcs:ignore WordPress.DB
	}
}
