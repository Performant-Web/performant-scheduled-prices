<?php
/**
 * The CSV download: admin-post.php?action=perfsp_export.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Admin;

use Performant\ScheduledPrices\Csv\Exporter;

/**
 * SPEC §9 component 22; F14. Checks the capability, the nonce and the list, in that order, before any header or row.
 */
final class ExportAction {

	public const ACTION = 'perfsp_export';

	/**
	 * The link the Export button on a tab points to.
	 *
	 * @param string $which pending or log.
	 */
	public static function url( string $which ): string {
		$args = array(
			'action' => self::ACTION,
			'list'   => $which,
		);
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), self::ACTION );
	}

	/**
	 * The admin-post callback: adds the download headers and the output stream, then exits.
	 */
	public static function run(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked in handle(); the value is compared with a fixed list.
		$which  = isset( $_GET['list'] ) && is_string( $_GET['list'] ) ? sanitize_key( wp_unslash( $_GET['list'] ) ) : '';
		$stream = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- The response body.
		if ( false === $stream ) {
			wp_die( esc_html__( 'The file could not be created.', 'performant-scheduled-prices-for-woocommerce' ), 500 );
		}
		self::handle(
			$which,
			$stream,
			static function () use ( $which ): void {
				nocache_headers();
				header( 'Content-Type: text/csv; charset=utf-8' );
				header( 'Content-Disposition: attachment; filename="' . Exporter::filename( $which ) . '"' );
				header( 'X-Content-Type-Options: nosniff' );
			}
		);
		fclose( $stream ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Check the request, then write the CSV. A refusal writes nothing.
	 *
	 * @param string        $which   The requested list.
	 * @param resource      $handle An open stream.
	 * @param callable|null $before Called once the request is allowed, before the first row (the headers).
	 */
	public static function handle( string $which, $handle, ?callable $before = null ): void {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to export these changes.', 'performant-scheduled-prices-for-woocommerce' ), 403 );
		}
		check_admin_referer( self::ACTION );
		if ( ! in_array( $which, array( Exporter::PENDING, Exporter::LOG ), true ) ) {
			wp_die( esc_html__( 'Unknown list.', 'performant-scheduled-prices-for-woocommerce' ), 400 );
		}
		if ( $before ) {
			$before();
		}
		Exporter::write( $handle, $which );
	}
}
