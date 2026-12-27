<?php
/**
 * REST: product search, preview and confirm.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Rest;

use Performant\ScheduledPrices\Change\CampaignResolver;
use Performant\ScheduledPrices\Change\Planner;
use Performant\ScheduledPrices\Change\RuleCalculator;
use Performant\ScheduledPrices\Change\Scheduler;
use Performant\ScheduledPrices\Change\Validator;
use Performant\ScheduledPrices\Csv\Importer;
use Performant\ScheduledPrices\Store\ChangeTable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The scheduling half of SPEC §9 component 14 (F1, F2). Accepts ids and numbers, never URLs or code (§13).
 */
final class ScheduleController {

	private const LIMIT = 20;

	/**
	 * Register the three routes.
	 *
	 * @param non-falsy-string $route_namespace Route namespace.
	 */
	public static function register( string $route_namespace ): void {
		register_rest_route(
			$route_namespace,
			'/products',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'search' ),
				'permission_callback' => array( Routes::class, 'permission' ),
				'args'                => array(
					'search' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);
		register_rest_route(
			$route_namespace,
			'/terms',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'terms' ),
				'permission_callback' => array( Routes::class, 'permission' ),
				'args'                => array(
					'search' => array(
						'type'      => 'string',
						'required'  => true,
						'minLength' => 1,
					),
				),
			)
		);
		register_rest_route(
			$route_namespace,
			'/preview',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'preview' ),
				'permission_callback' => array( Routes::class, 'permission' ),
				'args'                => self::when_args( false ) + array(
					'batch_id'  => array(
						'type'    => 'string',
						'pattern' => '^[A-Za-z0-9]{32}$',
					),
					'term'      => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => array( 'taxonomy', 'id' ),
						'properties'           => array(
							'taxonomy' => array(
								'type' => 'string',
								'enum' => CampaignResolver::TAXONOMIES,
							),
							'id'       => array(
								'type'    => 'integer',
								'minimum' => 1,
							),
						),
					),
					'new_price' => array(
						'type'      => 'string',
						'maxLength' => 32,
					),
					'rule'      => self::rule_schema(),
				),
			)
		);
		register_rest_route(
			$route_namespace,
			'/batches',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'confirm' ),
				'permission_callback' => array( Routes::class, 'permission' ),
				'args'                => self::when_args( true ) + array(
					'batch_id' => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[A-Za-z0-9]{32}$',
					),
					'token'    => array(
						'type'      => 'string',
						'required'  => true,
						'maxLength' => 128,
					),
					'shown'    => array(
						'type'                 => 'object',
						'required'             => true,
						'additionalProperties' => array(
							'type'      => 'string',
							'maxLength' => 32,
						),
					),
				),
			)
		);
	}

	/**
	 * GET /products?search=
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function search( WP_REST_Request $request ) {
		$term = trim( (string) $request->get_param( 'search' ) );
		if ( mb_strlen( $term ) < 2 ) {
			return new WP_Error( 'perfsp_search_short', __( 'Type at least 2 characters.', 'performant-scheduled-prices-for-woocommerce' ), array( 'status' => 400 ) );
		}
		$store    = \WC_Data_Store::load( 'product' ); // @phpstan-ignore class.notFound
		$found    = (array) $store->search_products( $term, '', true, true, self::LIMIT );
		$products = self::offered( array_map( 'intval', $found ) );
		$waiting  = ChangeTable::waiting_for_many( array_map( static fn( $p ) => $p->get_id(), $products ) );
		$out      = array();
		foreach ( $products as $product ) {
			$out[] = array(
				'id'            => $product->get_id(),
				'parent_id'     => $product->get_parent_id(),
				'name'          => $product->get_name(),
				'sku'           => $product->get_sku(),
				'regular_price' => (string) $product->get_regular_price( 'edit' ),
				'sale_price'    => (string) $product->get_sale_price( 'edit' ),
				'waiting'       => isset( $waiting[ $product->get_id() ] ),
			);
		}
		return new WP_REST_Response( $out, 200 );
	}

	/**
	 * POST /preview. Stores nothing.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function preview( WP_REST_Request $request ) {
		$items    = (array) $request->get_param( 'items' );
		$left_out = array();
		$refused  = null;
		$files    = $request->get_file_params();
		if ( ! empty( $files['file'] ) ) {
			$imported = self::imported( (array) $files['file'] );
			if ( is_wp_error( $imported ) ) {
				return self::with_status( $imported, 400 );
			}
			$items   = $imported['items'];
			$refused = $imported['refused'];
		}
		if ( $request->get_param( 'term' ) ) {
			$campaign = self::campaign_items( $request );
			if ( is_wp_error( $campaign ) ) {
				return self::with_status( $campaign, 400 );
			}
			$items    = $campaign['items'];
			$left_out = $campaign['left_out'];
		}
		$preview = Planner::preview(
			$items,
			(string) $request->get_param( 'date' ),
			(string) $request->get_param( 'time' ),
			$request->get_param( 'batch_id' ) ? (string) $request->get_param( 'batch_id' ) : null
		);
		if ( is_wp_error( $preview ) ) {
			return self::with_status( $preview, 400 );
		}
		if ( $request->get_param( 'term' ) ) {
			$preview['left_out'] = $left_out;
		}
		if ( null !== $refused ) {
			$preview['refused'] = $refused;
			// The script sends a row's own store time back to Confirm; rows keep the order of the items.
			foreach ( array_values( $items ) as $i => $item ) {
				if ( isset( $item['date'], $preview['rows'][ $i ] ) ) {
					$preview['rows'][ $i ]['date'] = (string) $item['date'];
					$preview['rows'][ $i ]['time'] = (string) ( $item['time'] ?? '' );
				}
			}
		}
		return new WP_REST_Response( $preview, 200 );
	}

	/**
	 * Read an uploaded file in place; it is never moved or stored.
	 *
	 * @param array<string, mixed> $file One entry of $_FILES.
	 * @return array{items: array<int, array<string, mixed>>, refused: array<int, array<string, mixed>>}|WP_Error
	 */
	private static function imported( array $file ) {
		$path = (string) ( $file['tmp_name'] ?? '' );
		// The filter lets tests stand in for PHP's upload check; nothing else should use it.
		if ( '' === $path || ! apply_filters( 'perfsp_is_uploaded_file', is_uploaded_file( $path ), $path ) ) {
			return new WP_Error( 'perfsp_import_refused', __( 'This doesn\'t look like a CSV file.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		return Importer::read( $path, (int) ( $file['size'] ?? 0 ) );
	}

	/**
	 * GET /terms?search=: up to 20 categories and tags by name.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response
	 */
	public static function terms( WP_REST_Request $request ) {
		$found = get_terms(
			array(
				'taxonomy'   => CampaignResolver::TAXONOMIES,
				'name__like' => trim( (string) $request->get_param( 'search' ) ),
				'hide_empty' => false,
				'number'     => self::LIMIT,
			)
		);
		$out   = array();
		foreach ( is_array( $found ) ? $found : array() as $term ) {
			$out[] = array(
				'id'       => $term->term_id,
				'taxonomy' => $term->taxonomy,
				'name'     => $term->name,
				'count'    => $term->count,
			);
		}
		return new WP_REST_Response( $out, 200 );
	}

	/**
	 * Turn a term and one price or rule into items, and the left-out list.
	 *
	 * @param WP_REST_Request $request The request.
	 * @return array{items:array<int,array<string,mixed>>,left_out:array<int,array<string,mixed>>}|WP_Error
	 */
	private static function campaign_items( WP_REST_Request $request ) {
		$term  = (array) $request->get_param( 'term' );
		$price = $request->get_param( 'new_price' );
		$rule  = $request->get_param( 'rule' );
		if ( ( null === $price ) === ( null === $rule ) ) {
			return new WP_Error( 'perfsp_term_price', __( 'Give either one price or a rule.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		$resolved = CampaignResolver::resolve( (string) $term['taxonomy'], (int) $term['id'] );
		if ( is_wp_error( $resolved ) ) {
			return $resolved;
		}
		$items = array();
		foreach ( $resolved['ids'] as $id ) {
			$items[] = array( 'product_id' => $id ) + ( null !== $rule ? array( 'rule' => $rule ) : array( 'new_price' => (string) $price ) );
		}
		$left_out = array();
		foreach ( $resolved['left_out'] as $reason => $count ) {
			$left_out[] = array(
				'reason' => (string) $reason,
				'count'  => $count,
			);
		}
		return array(
			'items'    => $items,
			'left_out' => $left_out,
		);
	}

	/**
	 * POST /batches
	 *
	 * @param WP_REST_Request $request The request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function confirm( WP_REST_Request $request ) {
		$input = array();
		foreach ( array( 'batch_id', 'date', 'time', 'items', 'token' ) as $key ) {
			$input[ $key ] = $request->get_param( $key );
		}
		$input['shown'] = array();
		foreach ( (array) $request->get_param( 'shown' ) as $id => $price ) {
			$input['shown'][ (int) $id ] = (string) $price;
		}
		$result = Scheduler::confirm( $input, get_current_user_id() );
		if ( is_wp_error( $result ) ) {
			$statuses = array(
				'perfsp_busy'         => 409,
				'perfsp_no_scheduler' => 503,
			);
			return self::with_status( $result, $statuses[ $result->get_error_code() ] ?? 400 );
		}
		if ( 'stale' === ( $result['status'] ?? '' ) ) {
			return new WP_Error(
				'perfsp_stale_preview',
				__( 'Prices changed since the preview. Check the marked rows and confirm again.', 'performant-scheduled-prices-for-woocommerce' ),
				array(
					'status'  => 409,
					'preview' => $result['preview'],
				)
			);
		}
		return new WP_REST_Response( $result, 201 );
	}

	/**
	 * Replace variable parents by their variations and drop what can't be scheduled.
	 *
	 * @param int[] $ids Found ids.
	 * @return \WC_Product[]
	 */
	private static function offered( array $ids ): array {
		$products = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product ) {
				continue;
			}
			$list = $product->is_type( 'variable' )
				? array_map( static fn( $child ) => wc_get_product( $child ), $product->get_children() )
				: array( $product );
			foreach ( $list as $candidate ) {
				if ( $candidate && Validator::is_offered( $candidate ) ) {
					$products[ $candidate->get_id() ] = $candidate;
				}
			}
		}
		return array_slice( array_values( $products ), 0, self::LIMIT );
	}

	/**
	 * Give an error a status.
	 *
	 * @param WP_Error $error  The error.
	 * @param int      $status HTTP status.
	 */
	private static function with_status( WP_Error $error, int $status ): WP_Error {
		$error->add_data( array( 'status' => $status ) );
		return $error;
	}

	/**
	 * Arguments shared by preview and confirm.
	 *
	 * @param bool $items_required Whether items must be given (a term can stand in for them).
	 * @return array<string, array<string, mixed>>
	 */
	private static function when_args( bool $items_required ): array {
		return array(
			'items' => array(
				'type'     => 'array',
				'required' => $items_required,
				'minItems' => 1,
				'maxItems' => Planner::MAX_ITEMS,
				'items'    => array(
					'oneOf' => array(
						self::item_schema(
							'new_price',
							array(
								'type'      => 'string',
								'maxLength' => 32,
							)
						),
						self::item_schema( 'rule', self::rule_schema() ),
					),
				),
			),
			'date'  => array(
				'type'     => 'string',
				'required' => true,
				'pattern'  => '^\d{4}-\d{2}-\d{2}$',
			),
			'time'  => array(
				'type'     => 'string',
				'required' => true,
				'pattern'  => '^\d{2}:\d{2}$',
			),
		);
	}

	/**
	 * Schema of a pricing rule.
	 *
	 * @return array<string, mixed>
	 */
	private static function rule_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'type', 'value' ),
			'properties'           => array(
				'type'  => array(
					'type' => 'string',
					'enum' => RuleCalculator::TYPES,
				),
				'value' => array(
					'type'      => 'string',
					'maxLength' => 32,
				),
			),
		);
	}

	/**
	 * Schema of one item: a product and either a fixed price or a rule.
	 *
	 * @param string               $key    new_price or rule.
	 * @param array<string, mixed> $schema Schema of that key.
	 * @return array<string, mixed>
	 */
	private static function item_schema( string $key, array $schema ): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'product_id', $key ),
			'properties'           => array(
				'product_id' => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				$key         => $schema,
				'date'       => array(
					'type'    => 'string',
					'pattern' => '^\d{4}-\d{2}-\d{2}$',
				),
				'time'       => array(
					'type'    => 'string',
					'pattern' => '^\d{2}:\d{2}$',
				),
			),
		);
	}
}
