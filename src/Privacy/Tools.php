<?php
/**
 * WordPress privacy tools for the id of the user who scheduled a change.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Privacy;

use Performant\ScheduledPrices\Store\ChangeTable;

/**
 * Personal-data exporter, eraser and suggested policy text (SPEC §13, §15 9). The only personal data
 * is created_by; the eraser sets it to 0 and keeps the rows so the price log stays whole.
 */
final class Tools {

	/** Key of the exporter and eraser. */
	public const ID = 'performant-scheduled-prices';

	private const EXPORT_PAGE = 100;

	private const ERASE_BATCH = 500;

	/**
	 * Add the exporter.
	 *
	 * @param array<string, array<string, mixed>> $exporters Registered exporters.
	 * @return array<string, array<string, mixed>>
	 */
	public static function register_exporter( $exporters ): array {
		$exporters             = (array) $exporters;
		$exporters[ self::ID ] = array(
			'exporter_friendly_name' => __( 'Performant Scheduled Prices', 'performant-scheduled-prices-for-woocommerce' ),
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Add the eraser.
	 *
	 * @param array<string, array<string, mixed>> $erasers Registered erasers.
	 * @return array<string, array<string, mixed>>
	 */
	public static function register_eraser( $erasers ): array {
		$erasers             = (array) $erasers;
		$erasers[ self::ID ] = array(
			'eraser_friendly_name' => __( 'Performant Scheduled Prices', 'performant-scheduled-prices-for-woocommerce' ),
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * The changes this user scheduled, 100 per page.
	 *
	 * @param string $email Email address of the request.
	 * @param int    $page  Page, from 1.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public static function export( $email, $page = 1 ): array {
		$user = get_user_by( 'email', (string) $email );
		if ( ! $user ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}
		$rows  = ChangeTable::by_creator( (int) $user->ID, max( 1, (int) $page ), self::EXPORT_PAGE );
		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'group_id'    => 'perfsp-changes',
				'group_label' => __( 'Scheduled price changes', 'performant-scheduled-prices-for-woocommerce' ),
				'item_id'     => 'perfsp-change-' . $row['id'],
				'data'        => self::fields( $row ),
			);
		}
		return array(
			'data' => $items,
			'done' => count( $rows ) < self::EXPORT_PAGE,
		);
	}

	/**
	 * Set created_by to 0 on up to 500 of this user's rows; prices and rows stay.
	 *
	 * @param string $email Email address of the request.
	 * @param int    $page  Page, unused: each call takes the next rows still carrying the id.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}
	 */
	public static function erase( $email, $page = 1 ): array {
		unset( $page );
		$user    = get_user_by( 'email', (string) $email );
		$changed = $user ? ChangeTable::anonymise_creator( (int) $user->ID, self::ERASE_BATCH ) : 0;
		return array(
			'items_removed'  => $changed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => $changed < self::ERASE_BATCH,
		);
	}

	/**
	 * Suggest the privacy-policy paragraph, on admin_init.
	 */
	public static function add_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		wp_add_privacy_policy_content(
			__( 'Performant Scheduled Prices', 'performant-scheduled-prices-for-woocommerce' ),
			'<p>' . esc_html__( 'When a store manager schedules a price change, this plugin stores their WordPress user ID with the change so the log can show who scheduled it. It stores nothing about shoppers and sends nothing off the site.', 'performant-scheduled-prices-for-woocommerce' ) . '</p>'
		);
	}

	/**
	 * The exported name/value pairs of one row.
	 *
	 * @param array<string, mixed> $row A changes row.
	 * @return array<int, array{name: string, value: string}>
	 */
	private static function fields( array $row ): array {
		$pairs = array(
			__( 'Product', 'performant-scheduled-prices-for-woocommerce' )   => $row['product_name'],
			__( 'Old price', 'performant-scheduled-prices-for-woocommerce' ) => $row['old_price'],
			__( 'New price', 'performant-scheduled-prices-for-woocommerce' ) => $row['new_price'],
			__( 'Due (UTC)', 'performant-scheduled-prices-for-woocommerce' ) => $row['run_at_gmt'],
			__( 'Status', 'performant-scheduled-prices-for-woocommerce' )    => $row['status'],
		);
		$data  = array();
		foreach ( $pairs as $name => $value ) {
			$data[] = array(
				'name'  => (string) $name,
				'value' => (string) $value,
			);
		}
		return $data;
	}
}
