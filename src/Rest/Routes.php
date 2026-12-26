<?php
/**
 * REST routes: registration and the shared permission check.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Rest;

use WP_Error;

/**
 * SPEC §9 component 14. Registered on rest_api_init only, so a front-end page load pays nothing (Must never 6).
 */
final class Routes {

	public const NAMESPACE = 'performant-scheduled-prices/v1';

	/**
	 * Register the routes.
	 */
	public static function register(): void {
		ScheduleController::register( self::NAMESPACE );
		ChangesController::register( self::NAMESPACE );
		DiagnosticsController::register( self::NAMESPACE );
	}

	/**
	 * Every route: the capability. A cookie request without a valid nonce is anonymous to WordPress, so it fails here too.
	 *
	 * @return true|WP_Error
	 */
	public static function permission() {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		if ( current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to do that.', 'performant-scheduled-prices-for-woocommerce' ),
			array( 'status' => 403 )
		);
	}
}
