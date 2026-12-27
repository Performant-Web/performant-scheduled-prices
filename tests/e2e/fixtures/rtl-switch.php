<?php
/**
 * Test-only mu-plugin, copied in by tests/e2e/org/admin-visual.spec.ts and removed after it.
 *
 * Makes the admin right-to-left, as a Hebrew or Arabic site is: WordPress reads the text direction
 * from $wp_locale and from the style queue, so both are set here, early enough for the screens and
 * their RTL stylesheets.
 */
add_action(
	'admin_init',
	static function (): void {
		global $wp_locale;
		if ( $wp_locale instanceof WP_Locale ) {
			$wp_locale->text_direction = 'rtl';
		}
		wp_styles()->text_direction = 'rtl';
	},
	0
);
