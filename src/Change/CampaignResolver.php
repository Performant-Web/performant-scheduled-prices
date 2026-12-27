<?php
/**
 * Campaign resolver: the products and variations of a category or tag.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Change;

use WP_Error;
use WP_Query;

/**
 * SPEC §9 component 19 (F12). Reads only; it lists what can be scheduled and counts what is left out.
 */
final class CampaignResolver {

	public const TAXONOMIES = array( 'product_cat', 'product_tag' );

	/**
	 * Resolve a term to product and variation ids.
	 *
	 * @param string $taxonomy product_cat or product_tag.
	 * @param int    $term_id  Term id.
	 * @return array{ids:int[],left_out:array<string,int>}|WP_Error
	 */
	public static function resolve( string $taxonomy, int $term_id ) {
		$term = in_array( $taxonomy, self::TAXONOMIES, true ) ? get_term( $term_id, $taxonomy ) : null;
		if ( ! $term instanceof \WP_Term ) {
			return new WP_Error( 'perfsp_term_missing', __( 'That category or tag was not found.', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		$ids      = array();
		$left_out = array();
		foreach ( self::product_ids( $taxonomy, $term_id ) as $product_id ) {
			foreach ( self::offered( $product_id, $left_out ) as $id ) {
				$ids[ $id ] = $id;
			}
		}
		$ids   = array_values( $ids );
		$group = 'product_tag' === $taxonomy ? 'tag' : 'category';
		if ( count( $ids ) > Planner::MAX_ITEMS ) {
			$message = 'tag' === $group
				/* translators: %d: number of products */
				? __( 'This tag has %d products. Choose a smaller group or tag (limit 200).', 'performant-scheduled-prices-for-woocommerce' )
				/* translators: %d: number of products */
				: __( 'This category has %d products. Choose a smaller group or tag (limit 200).', 'performant-scheduled-prices-for-woocommerce' );
			return new WP_Error( 'perfsp_term_too_big', sprintf( $message, count( $ids ) ), array( 'left_out' => $left_out ) );
		}
		if ( ! $ids ) {
			$message = 'tag' === $group
				? __( 'There are no products we can schedule in this tag.', 'performant-scheduled-prices-for-woocommerce' )
				: __( 'There are no products we can schedule in this category.', 'performant-scheduled-prices-for-woocommerce' );
			return new WP_Error( 'perfsp_term_empty', $message, array( 'left_out' => $left_out ) );
		}
		return array(
			'ids'      => $ids,
			'left_out' => $left_out,
		);
	}

	/**
	 * Products in the term and its subcategories, trashed ones never read.
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param int    $term_id  Term id.
	 * @return int[]
	 */
	private static function product_ids( string $taxonomy, int $term_id ): array {
		$query = new WP_Query(
			array(
				'post_type'              => 'product',
				'post_status'            => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => true,
				'tax_query'              => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
					array(
						'taxonomy'         => $taxonomy,
						'field'            => 'term_id',
						'terms'            => array( $term_id ),
						'include_children' => true,
					),
				),
			)
		);
		return array_map( static fn( $id ): int => (int) ( $id instanceof \WP_Post ? $id->ID : $id ), (array) $query->posts );
	}

	/**
	 * The ids one product contributes; what it can't give is counted.
	 *
	 * @param int                $product_id Product id.
	 * @param array<string, int> $left_out   Counts by reason, added to.
	 * @return int[]
	 */
	private static function offered( int $product_id, array &$left_out ): array {
		$product = wc_get_product( $product_id );
		if ( ! $product ) {
			return array();
		}
		if ( 'publish' !== $product->get_status() ) {
			self::count( $left_out, __( 'not published', 'performant-scheduled-prices-for-woocommerce' ) );
			return array();
		}
		if ( ! $product->is_type( 'variable' ) ) {
			if ( Validator::is_offered( $product ) ) {
				return array( $product_id );
			}
			self::count( $left_out, __( "grouped or another type we can't schedule", 'performant-scheduled-prices-for-woocommerce' ) );
			return array();
		}
		$ids = array();
		foreach ( $product->get_children() as $child_id ) {
			$child = wc_get_product( $child_id );
			if ( $child && 'publish' === $child->get_status() && Validator::is_offered( $child ) ) {
				$ids[] = (int) $child_id;
			}
		}
		if ( ! $ids ) {
			self::count( $left_out, __( 'variable product with no variations', 'performant-scheduled-prices-for-woocommerce' ) );
		}
		return $ids;
	}

	/**
	 * Add one to a reason's count.
	 *
	 * @param array<string, int> $left_out Counts.
	 * @param string             $reason   Reason.
	 */
	private static function count( array &$left_out, string $reason ): void {
		$left_out[ $reason ] = ( $left_out[ $reason ] ?? 0 ) + 1;
	}
}
