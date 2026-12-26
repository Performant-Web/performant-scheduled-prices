<?php
/**
 * REST: the diagnostics text for the Copy diagnostics button.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Rest;

use Performant\ScheduledPrices\Admin\Diagnostics;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Part of SPEC §9 component 14. Read only; the page itself builds nothing, so the list screen's query budget is untouched.
 */
final class DiagnosticsController {

	/**
	 * Register the route.
	 *
	 * @param non-falsy-string $route_namespace Route namespace.
	 */
	public static function register( string $route_namespace ): void {
		register_rest_route(
			$route_namespace,
			'/diagnostics',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get' ),
				'permission_callback' => array( Routes::class, 'permission' ),
			)
		);
	}

	/**
	 * The diagnostics text.
	 */
	public static function get(): WP_REST_Response {
		return new WP_REST_Response( array( 'text' => Diagnostics::text() ) );
	}
}
