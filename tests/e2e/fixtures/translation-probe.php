<?php
/**
 * Test-only translation probe for tests/e2e/org/textdomain.spec.ts (QUALITY §3). tests/ never ships (.distignore).
 *
 * The spec copies this file into the tests site's wp-content/mu-plugins and removes it afterwards. It
 * stands in for a translation file: for our text domain, the screen's heading "Scheduled Prices" comes
 * out as a fixed Spanish string, so the spec can see that the heading goes through translation.
 *
 * @package Performant\ScheduledPrices
 */

add_filter(
	'gettext',
	static function ( $translation, $text, $domain ) {
		if ( 'performant-scheduled-prices-for-woocommerce' === $domain && 'Scheduled Prices' === $text ) {
			return 'Precios programados';
		}
		return $translation;
	},
	10,
	3
);
