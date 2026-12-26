<?php
/**
 * Test-only mail logger for tests/e2e/org/no-email.spec.ts (QUALITY §3, SPEC §7 "no email on apply").
 * tests/ never ships (.distignore).
 *
 * The spec copies this file into the tests site's wp-content/mu-plugins and removes it, and its log,
 * afterwards. It doesn't stop any mail: it notes, on `pre_wp_mail`, the subject and every PHP file on
 * the call stack (relative to wp-content), so the spec can tell our calls from core's and other
 * plugins'. One JSON object per line in wp-content/perfsp-mail.jsonl.
 *
 * @package Performant\ScheduledPrices
 */

add_filter(
	'pre_wp_mail',
	static function ( $preempt, $atts ) {
		$callers  = array();
		$content  = wp_normalize_path( WP_CONTENT_DIR ) . '/';
		$includes = wp_normalize_path( ABSPATH );
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- naming the caller is this logger's job.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
			$file = wp_normalize_path( (string) ( $frame['file'] ?? '' ) );
			if ( '' === $file || __FILE__ === $frame['file'] ) {
				continue;
			}
			$callers[] = str_starts_with( $file, $content ) ? substr( $file, strlen( $content ) ) : str_replace( $includes, '', $file );
		}
		$line = array(
			'subject' => (string) ( $atts['subject'] ?? '' ),
			'callers' => array_values( array_unique( $callers ) ),
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- a test-only log.
		file_put_contents( WP_CONTENT_DIR . '/perfsp-mail.jsonl', wp_json_encode( $line ) . "\n", FILE_APPEND | LOCK_EX );
		// Nothing is sent: the mail is only noted, so the spec never reaches a mail server.
		return true;
	},
	PHP_INT_MAX,
	2
);
