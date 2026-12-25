<?php
/**
 * Tests for the personal-data exporter, eraser and policy text.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Privacy;

use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Privacy\Tools;
use Performant\ScheduledPrices\Store\ChangeTable;
use WP_UnitTestCase;

/**
 * Covers Privacy\Tools (SPEC §13, §15 9).
 */
class ToolsTest extends WP_UnitTestCase {

	/**
	 * The shop manager's email, new per test: dropping the table commits, so users can outlive a test.
	 *
	 * @var string
	 */
	private $email = '';

	public function set_up() {
		parent::set_up();
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		Installer::install();
		$this->forget_exists();
		$this->email = 'manager-' . wp_generate_password( 8, false ) . '@example.com';
	}

	public function tear_down() {
		$this->drop_table();
		delete_option( Installer::VERSION_OPTION );
		parent::tear_down();
	}

	private function change( int $user_id, string $name = 'Mug', string $old_price = '10', string $new_price = '12' ): int {
		return ChangeTable::insert(
			array(
				'product_id'   => 7,
				'product_name' => $name,
				'old_price'    => $old_price,
				'new_price'    => $new_price,
				'run_at_gmt'   => '2030-06-01 12:00:00',
				'created_by'   => $user_id,
			)
		);
	}

	private function manager(): \WP_User {
		$id = self::factory()->user->create(
			array(
				'role'       => 'shop_manager',
				'user_email' => $this->email,
			)
		);
		return get_user_by( 'id', $id );
	}

	public function test_hooks_register_exporter_and_eraser() {
		$this->assertArrayHasKey( Tools::ID, apply_filters( 'wp_privacy_personal_data_exporters', array() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
		$this->assertArrayHasKey( Tools::ID, apply_filters( 'wp_privacy_personal_data_erasers', array() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook.
	}

	public function test_export_lists_the_users_changes_with_their_fields() {
		$user = $this->manager();
		$this->change( $user->ID, 'Mug', '10', '12' );
		$this->change( $user->ID, 'Cup', '4', '5' );
		$this->change( $user->ID, 'Bowl', '', '8' );
		$this->change( $user->ID + 1000, 'Other' );

		$result = Tools::export( $this->email, 1 );

		$this->assertTrue( $result['done'] );
		$this->assertCount( 3, $result['data'] );
		$item = $result['data'][0];
		$this->assertSame( 'perfsp-changes', $item['group_id'] );
		$this->assertSame( 'Scheduled price changes', $item['group_label'] );
		$values = array_column( $item['data'], 'value', 'name' );
		$this->assertSame(
			array(
				'Product'   => 'Mug',
				'Old price' => '10',
				'New price' => '12',
				'Due (UTC)' => '2030-06-01 12:00:00',
				'Status'    => 'pending',
			),
			$values
		);
	}

	public function test_export_pages_by_100() {
		$user = $this->manager();
		for ( $i = 0; $i < 101; $i++ ) {
			$this->change( $user->ID );
		}
		$first = Tools::export( $this->email, 1 );
		$this->assertCount( 100, $first['data'] );
		$this->assertFalse( $first['done'] );
		$second = Tools::export( $this->email, 2 );
		$this->assertCount( 1, $second['data'] );
		$this->assertTrue( $second['done'] );
	}

	public function test_unknown_email_returns_nothing_and_is_done() {
		$this->change( 1 );
		$this->assertSame(
			array(
				'data' => array(),
				'done' => true,
			),
			Tools::export( 'nobody@example.com', 1 )
		);
		$erased = Tools::erase( 'nobody@example.com', 1 );
		$this->assertFalse( $erased['items_removed'] );
		$this->assertTrue( $erased['done'] );
		$this->assertSame( 1, ChangeTable::get( 1 )['created_by'] );
	}

	public function test_erase_anonymises_only_that_users_rows_and_keeps_prices() {
		$user   = $this->manager();
		$mine   = array( $this->change( $user->ID ), $this->change( $user->ID ), $this->change( $user->ID ) );
		$other  = $this->change( $user->ID + 1000, 'Other', '3', '4' );
		$before = array();
		foreach ( array_merge( $mine, array( $other ) ) as $id ) {
			$before[ $id ] = ChangeTable::get( $id );
		}

		$result = Tools::erase( $this->email, 1 );

		$this->assertTrue( $result['items_removed'] );
		$this->assertFalse( $result['items_retained'] );
		$this->assertTrue( $result['done'] );
		foreach ( $mine as $id ) {
			$row = ChangeTable::get( $id );
			$this->assertSame( 0, $row['created_by'] );
			$this->assertSame( $before[ $id ]['old_price'], $row['old_price'] );
			$this->assertSame( $before[ $id ]['new_price'], $row['new_price'] );
		}
		$this->assertSame( $before[ $other ], ChangeTable::get( $other ) );
	}

	public function test_1200_rows_erase_over_three_calls() {
		global $wpdb;
		$user   = $this->manager();
		$table  = Installer::table();
		$values = array();
		for ( $i = 0; $i < 1200; $i++ ) {
			$values[] = $wpdb->prepare( "(7, 0, 'Mug', '10', '12', '2030-06-01 12:00:00', '', 'applied', '', '', '', %d, '2030-01-01 00:00:00')", $user->ID ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		$wpdb->query( "INSERT INTO {$table} (product_id, parent_id, product_name, old_price, new_price, run_at_gmt, store_tz, status, reason, applied_old_price, batch_id, created_by, created_gmt) VALUES " . implode( ',', $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery

		$first  = Tools::erase( $this->email, 1 );
		$second = Tools::erase( $this->email, 2 );
		$third  = Tools::erase( $this->email, 3 );

		$this->assertFalse( $first['done'] );
		$this->assertFalse( $second['done'] );
		$this->assertTrue( $third['done'] );
		$this->assertTrue( $third['items_removed'] );
		$this->assertSame( array(), ChangeTable::by_creator( $user->ID, 1, 100 ) );
	}

	public function test_policy_text_is_registered() {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		$this->assertNotFalse( has_action( 'admin_init', array( Tools::class, 'add_policy_content' ) ) );
		set_current_screen( 'dashboard' );
		// wp_add_privacy_policy_content() accepts text only during or after admin_init.
		global $wp_actions;
		$wp_actions['admin_init'] = ( $wp_actions['admin_init'] ?? 0 ) + 1; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Marks admin_init as fired without running its other callbacks.
		Tools::add_policy_content();
		$policies = \WP_Privacy_Policy_Content::get_suggested_policy_text();
		$texts    = implode( ' ', array_column( $policies, 'policy_text' ) );
		$this->assertStringContainsString( 'stores their WordPress user ID with the change', $texts );
		$this->assertStringContainsString( 'sends nothing off the site', $texts );
	}

	/**
	 * Clear ChangeTable's per-request table check.
	 */
	private function forget_exists(): void {
		$property = new \ReflectionProperty( ChangeTable::class, 'exists' );
		$property->setAccessible( true );
		$property->setValue( null, null );
	}

	private function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Installer::table() ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.SchemaChange
	}
}
