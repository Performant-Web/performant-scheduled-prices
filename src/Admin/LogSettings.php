<?php
/**
 * The retention and keep-data boxes at the bottom of the Log tab.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Admin;

use Performant\ScheduledPrices\Store\Retention;

/**
 * Part of SPEC §9 "Admin UI": the only settings the plugin has. A form to admin-post.php.
 */
final class LogSettings {

	public const ACTION = 'perfsp_log_settings';

	/**
	 * Print the form.
	 */
	public static function render(): void {
		// One query for both options, which are not autoloaded (SPEC §10).
		wp_prime_option_caches( array( Retention::OPTION, ListScreen::KEEP_OPTION ) );
		echo '<h2>' . esc_html__( 'Log settings', 'performant-scheduled-prices-for-woocommerce' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION ) . '">';
		wp_nonce_field( self::ACTION );
		echo '<p><label>' . esc_html__( 'Keep log rows for', 'performant-scheduled-prices-for-woocommerce' ) . ' <input type="number" name="retention_days" min="1" max="' . (int) Retention::MAX_DAYS . '" value="' . (int) Retention::days() . '" class="small-text"> ' . esc_html__( 'days', 'performant-scheduled-prices-for-woocommerce' ) . '</label></p>';
		echo '<p><label><input type="checkbox" name="keep_data" value="1"' . checked( (bool) get_option( ListScreen::KEEP_OPTION, false ), true, false ) . '> ' . esc_html__( 'Keep the log and settings when the plugin is deleted', 'performant-scheduled-prices-for-woocommerce' ) . '</label></p>';
		submit_button( __( 'Save settings', 'performant-scheduled-prices-for-woocommerce' ) );
		echo '</form>';
	}

	/**
	 * The admin-post handler: check, save, redirect back.
	 */
	public static function handle(): void {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-scheduled-prices-for-woocommerce' ), 403 );
		}
		check_admin_referer( self::ACTION );
		// Nonce checked just above.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$saved = self::save( wp_unslash( $_POST ) );
		wp_safe_redirect(
			add_query_arg(
				'perfsp_settings',
				$saved ? 'saved' : 'invalid',
				admin_url( 'admin.php?page=' . ListScreen::SLUG . '&tab=log' )
			)
		);
		exit;
	}

	/**
	 * Save the two settings, or nothing when the days are not a whole number from 1 to 3650.
	 *
	 * @param array<string, mixed> $input The submitted fields.
	 * @return bool Whether it saved.
	 */
	public static function save( array $input ): bool {
		$days = $input['retention_days'] ?? '';
		if ( ! is_string( $days ) || 1 !== preg_match( '/^\d{1,4}$/', trim( $days ) ) ) {
			return false;
		}
		$days = (int) $days;
		if ( $days < 1 || $days > Retention::MAX_DAYS ) {
			return false;
		}
		update_option( Retention::OPTION, $days, false );
		// uninstall.php keeps data for any non-empty value, so unticked means no option at all.
		if ( empty( $input['keep_data'] ) ) {
			delete_option( ListScreen::KEEP_OPTION );
		} else {
			update_option( ListScreen::KEEP_OPTION, '1', false );
		}
		return true;
	}
}
