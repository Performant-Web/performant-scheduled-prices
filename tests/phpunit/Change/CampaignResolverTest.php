<?php
/**
 * Tests for the category and tag resolver.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Tests\Change;

use Performant\ScheduledPrices\Change\CampaignResolver;
use Performant\ScheduledPrices\Tests\Lab\Products;
use WP_UnitTestCase;

/**
 * Covers Change\CampaignResolver (SPEC §9 component 19, F12).
 */
class CampaignResolverTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		Products::skip_without_woocommerce( $this );
	}

	/**
	 * Put products in a new term.
	 *
	 * @param int[]  $ids      Product ids.
	 * @param string $taxonomy Taxonomy.
	 * @param int    $parent_id Parent term id.
	 */
	private function term_with( array $ids, string $taxonomy = 'product_cat', int $parent_id = 0 ): int {
		$term = self::factory()->term->create(
			array(
				'taxonomy' => $taxonomy,
				'parent'   => $parent_id,
			)
		);
		foreach ( $ids as $id ) {
			wp_set_object_terms( $id, array( $term ), $taxonomy, true );
		}
		return $term;
	}

	public function test_a_category_of_14_simple_products_resolves_to_14() {
		$ids  = Products::batch( 14 );
		$term = $this->term_with( $ids );
		$res  = CampaignResolver::resolve( 'product_cat', $term );
		$this->assertSame( $ids, $res['ids'] );
		$this->assertSame( array(), $res['left_out'] );
	}

	public function test_a_variable_product_gives_its_variations_not_the_parent() {
		$var  = Products::variable();
		$term = $this->term_with( array( $var['parent'] ), 'product_tag' );
		$res  = CampaignResolver::resolve( 'product_tag', $term );
		$this->assertEqualsCanonicalizing( array_values( $var['variations'] ), $res['ids'] );
		$this->assertNotContains( $var['parent'], $res['ids'] );
	}

	public function test_grouped_draft_and_trashed_products_are_left_out_with_counts() {
		$simple  = Products::simple();
		$grouped = Products::grouped( array( $simple ) );
		$draft   = Products::simple();
		wp_update_post(
			array(
				'ID'          => $draft,
				'post_status' => 'draft',
			)
		);
		$trashed = Products::simple();
		wp_trash_post( $trashed );
		$term = $this->term_with( array( $simple, $grouped, $draft, $trashed ) );
		$res  = CampaignResolver::resolve( 'product_cat', $term );
		$this->assertSame( array( $simple ), $res['ids'] );
		$this->assertSame( 1, array_values( $res['left_out'] )[0] );
		$this->assertSame( 2, count( $res['left_out'] ) );
		$this->assertSame( 2, array_sum( $res['left_out'] ), 'The trashed product is not counted.' );
	}

	public function test_a_product_in_a_subcategory_and_its_parent_is_listed_once() {
		$id     = Products::simple();
		$parent = $this->term_with( array( $id ) );
		$this->term_with( array( $id ), 'product_cat', $parent );
		$res = CampaignResolver::resolve( 'product_cat', $parent );
		$this->assertSame( array( $id ), $res['ids'] );
	}

	public function test_201_offered_rows_are_too_big_and_say_how_many() {
		$term = $this->term_with( Products::batch( 201 ) );
		$res  = CampaignResolver::resolve( 'product_cat', $term );
		$this->assertWPError( $res );
		$this->assertSame( 'perfsp_term_too_big', $res->get_error_code() );
		$this->assertStringContainsString( '201', $res->get_error_message() );
		$this->assertStringContainsString( 'category', $res->get_error_message() );
	}

	public function test_an_empty_category_is_refused_with_the_left_out_counts() {
		$grouped = Products::grouped( array() );
		$term    = $this->term_with( array( $grouped ) );
		$res     = CampaignResolver::resolve( 'product_cat', $term );
		$this->assertWPError( $res );
		$this->assertSame( 'perfsp_term_empty', $res->get_error_code() );
		$this->assertCount( 1, $res->get_error_data()['left_out'] );
	}
}
