<?php
/**
 * REST: the changes list, cancel and undo.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Rest;

use DateTimeImmutable;
use DateTimeZone;
use Performant\ScheduledPrices\Change\Canceller;
use Performant\ScheduledPrices\Change\Claim;
use Performant\ScheduledPrices\Change\Undoer;
use Performant\ScheduledPrices\Store\ChangeTable;
use Performant\ScheduledPrices\Time\StoreTime;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The listing half of SPEC §9 component 14 (F5 to F8). shape() is public so the list screen uses the same code path.
 */
final class ChangesController {

	/**
	 * Register the three routes.
	 *
	 * @param non-falsy-string $route_namespace Route namespace.
	 */
	public static function register( string $route_namespace ): void {
		register_rest_route(
			$route_namespace,
			'/changes',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'list_changes' ),
				'permission_callback' => array( Routes::class, 'permission' ),
				'args'                => array(
					'view'     => array(
						'type'    => 'string',
						'enum'    => array( 'pending', 'log' ),
						'default' => 'pending',
					),
					'page'     => array(
						'type'    => 'integer',
						'minimum' => 1,
						'default' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'minimum' => 1,
						'maximum' => 100,
						'default' => 20,
					),
				),
			)
		);
		foreach ( array(
			'cancel' => 'cancel',
			'undo'   => 'undo',
		) as $path => $method ) {
			register_rest_route(
				$route_namespace,
				'/changes/(?P<id>\d+)/' . $path,
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, $method ),
					'permission_callback' => array( Routes::class, 'permission' ),
					'args'                => array(
						'id' => array(
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						),
					),
				)
			);
		}
	}

	/**
	 * One page of the pending list or the log.
	 *
	 * @param WP_REST_Request $request The request.
	 */
	public static function list_changes( WP_REST_Request $request ): WP_REST_Response {
		$log      = 'log' === $request['view'];
		$statuses = $log ? ChangeTable::SETTLED : ChangeTable::WAITING;
		$per_page = (int) $request['per_page'];
		$total    = ChangeTable::count( $statuses );
		$rows     = ChangeTable::query(
			array(
				'statuses' => $statuses,
				'orderby'  => 'run_at_gmt',
				'order'    => $log ? 'DESC' : 'ASC',
				'per_page' => $per_page,
				'page'     => (int) $request['page'],
			)
		);
		$response = new WP_REST_Response( self::shape_many( $rows ) );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( $total / $per_page ) );
		return $response;
	}

	/**
	 * Cancel a change.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function cancel( WP_REST_Request $request ) {
		return self::respond( Canceller::cancel( (int) $request['id'] ), (int) $request['id'] );
	}

	/**
	 * Undo a change.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function undo( WP_REST_Request $request ) {
		return self::respond( Undoer::undo( (int) $request['id'] ), (int) $request['id'] );
	}

	/**
	 * The shaped row after a service call, or its error.
	 *
	 * @param true|WP_Error $result The service result.
	 * @param int           $id     The row id.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function respond( $result, int $id ) {
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$row = ChangeTable::get( $id );
		return new WP_REST_Response( $row ? self::shape_many( array( $row ) )[0] : null );
	}

	/**
	 * Shape rows with the posts and users primed once for the page.
	 *
	 * @param array<int, array<string, mixed>> $rows Rows from ChangeTable.
	 * @return array<int, array<string, mixed>>
	 */
	private static function shape_many( array $rows ): array {
		if ( ! $rows ) {
			return array();
		}
		$posts = array();
		$users = array();
		foreach ( $rows as $row ) {
			$posts[] = $row['parent_id'] ? $row['parent_id'] : $row['product_id'];
			$users[] = $row['created_by'];
		}
		$posts = array_values( array_filter( array_unique( $posts ) ) );
		$users = array_values( array_filter( array_unique( $users ) ) );
		if ( $posts ) {
			_prime_post_caches( $posts, false, false );
		}
		if ( $users ) {
			cache_users( $users );
		}
		$now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		return array_map(
			static function ( array $row ) use ( $now ): array {
				return self::shape( $row, $now );
			},
			$rows
		);
	}

	/**
	 * One row as the list shows it. Makes no query when the page's posts and users are cached.
	 *
	 * @param array<string, mixed> $row The row from ChangeTable.
	 * @param DateTimeImmutable    $now The time to judge overdue and stuck rows by.
	 * @return array<string, mixed>
	 */
	public static function shape( array $row, DateTimeImmutable $now ): array {
		$status = (string) $row['status'];
		$look   = Claim::needs_a_look( $row, $now );
		$ran    = ChangeTable::APPLIED === $status || ChangeTable::UNDONE === $status;
		return array(
			'id'             => (int) $row['id'],
			'product_id'     => (int) $row['product_id'],
			'parent_id'      => (int) $row['parent_id'],
			'product_name'   => (string) $row['product_name'],
			'edit_url'       => self::edit_url( (int) ( $row['parent_id'] ? $row['parent_id'] : $row['product_id'] ) ),
			'old_price'      => (string) $row['old_price'],
			'new_price'      => (string) $row['new_price'],
			'run_at_gmt'     => (string) $row['run_at_gmt'],
			'when'           => StoreTime::when_with_offset( (string) $row['run_at_gmt'] ),
			'applied_at_gmt' => $row['applied_at_gmt'],
			'ran'            => $ran && $row['applied_at_gmt'] ? StoreTime::when( (string) $row['applied_at_gmt'] ) : null,
			'status'         => $status,
			'reason'         => (string) $row['reason'],
			'scheduled_by'   => self::user_name( (int) $row['created_by'] ),
			'overdue'        => ChangeTable::PENDING === $status && $row['run_at_gmt'] < $now->format( 'Y-m-d H:i:s' ),
			'needs_a_look'   => $look,
			'can_cancel'     => ChangeTable::PENDING === $status || $look,
			'can_undo'       => ChangeTable::APPLIED === $status,
		);
	}

	/**
	 * The edit link, or null when the post is gone. Reads the object cache only.
	 *
	 * @param int $post_id The product or its parent.
	 */
	private static function edit_url( int $post_id ): ?string {
		if ( $post_id < 1 ) {
			return null;
		}
		// Cache only: a missing post is not cached, and asking get_post() would cost a query per deleted product.
		return wp_cache_get( $post_id, 'posts' ) ? admin_url( 'post.php?post=' . $post_id . '&action=edit' ) : null;
	}

	/**
	 * The scheduler's display name from the primed user cache.
	 *
	 * @param int $user_id The user id.
	 */
	private static function user_name( int $user_id ): string {
		$user = $user_id ? get_userdata( $user_id ) : false;
		return $user ? (string) $user->display_name : __( 'Deleted user', 'performant-scheduled-prices-for-woocommerce' );
	}
}
