<?php
/**
 * Copy diagnostics: the support block, its button and its Site Health section.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Admin;

use DateTimeImmutable;
use DateTimeZone;
use Performant\ScheduledPrices\Change\Claim;
use Performant\ScheduledPrices\Lifecycle\Installer;
use Performant\ScheduledPrices\Store\ChangeTable;
use Performant\ScheduledPrices\Store\Retention;
use Performant\ScheduledPrices\Time\StoreTime;

/**
 * CORE C8. Plain text, nothing personal (SPEC §13), nothing sent anywhere (Must never 7): the owner copies it.
 */
final class Diagnostics {

	private const SETTLED_ROWS = 20;
	private const HOOK         = 'perfsp_apply_change';

	/**
	 * The diagnostics, one "Label: value" per line.
	 */
	public static function text(): string {
		$out = array();
		foreach ( self::lines() as $line ) {
			$out[] = $line[0] . ': ' . $line[1];
		}
		return implode( "\n", $out );
	}

	/**
	 * The "Copy diagnostics" section for the Pending tab: a button only; the text comes from the REST route on click.
	 */
	public static function render_button(): void {
		echo '<h2>' . esc_html__( 'Copy diagnostics', 'performant-scheduled-prices-for-woocommerce' ) . '</h2>';
		echo '<p>' . esc_html__( 'For support: copy this site\'s details and paste them into your message. Nothing is sent anywhere.', 'performant-scheduled-prices-for-woocommerce' ) . ' ';
		echo esc_html__( 'The same text is under Tools → Site Health → Info.', 'performant-scheduled-prices-for-woocommerce' ) . '</p>';
		echo '<p><button type="button" class="button" data-perfsp-copy-diagnostics>' . esc_html__( 'Copy diagnostics', 'performant-scheduled-prices-for-woocommerce' ) . '</button></p>';
	}

	/**
	 * The Site Health → Info section.
	 *
	 * @param mixed $info Core's sections.
	 * @return mixed
	 */
	public static function site_health( $info ) {
		if ( ! is_array( $info ) ) {
			return $info;
		}
		$fields = array();
		foreach ( self::lines() as $i => $line ) {
			$fields[ 'perfsp_' . $i ] = array(
				'label'   => $line[0],
				'value'   => $line[1],
				'private' => false,
			);
		}
		$info['performant-scheduled-prices'] = array(
			'label'  => __( 'Performant Scheduled Prices', 'performant-scheduled-prices-for-woocommerce' ),
			'fields' => $fields,
		);
		return $info;
	}

	/**
	 * Every line as array( label, value ).
	 *
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function lines(): array {
		global $wpdb;
		$now   = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
		$gmt   = $now->format( 'Y-m-d H:i:s' );
		$stats = ChangeTable::exists() ? ChangeTable::count_by_status() : array();
		$over  = ChangeTable::exists() ? ChangeTable::count_pending_before( $gmt ) : 0;
		$look  = self::needs_a_look_count( $now );
		$lines = array(
			array( 'WordPress', get_bloginfo( 'version' ) ),
			array( 'PHP', PHP_VERSION ),
			array( 'Database server', (string) $wpdb->db_version() ),
			array( 'Web server', self::web_server() ),
			array( 'WooCommerce', defined( 'WC_VERSION' ) ? (string) WC_VERSION : 'not active' ),
			array( 'Plugin version', PERFSP_VERSION ),
			array( 'perfsp_db_version', (string) get_option( Installer::VERSION_OPTION, '' ) ),
			array( 'Multisite', is_multisite() ? 'yes' : 'no' ),
			array( 'Home', self::home() ),
			array( 'Retention days', (string) Retention::days() ),
			array( 'Keep data on delete', get_option( ListScreen::KEEP_OPTION, false ) ? 'yes' : 'no' ),
			array( 'Store time zone', StoreTime::zone_name() ),
			array( 'Active plugins', self::plugins() ),
			array( 'Theme', self::theme() ),
		);
		$lines = array_merge( $lines, self::scheduler_lines( $now ) );
		foreach ( $stats as $status => $total ) {
			$lines[] = array( 'Changes ' . $status, (string) $total );
		}
		$lines[] = array( 'Changes needing a look', (string) $look );
		$lines[] = array( 'Changes overdue', (string) $over );
		$lines[] = array( 'Last settled changes', self::settled() );
		$lines[] = array( 'Problems detected', self::problems( $over, $look ) );
		return $lines;
	}

	/**
	 * Action Scheduler and cron lines.
	 *
	 * @param DateTimeImmutable $now Now, UTC.
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function scheduler_lines( DateTimeImmutable $now ): array {
		$has   = class_exists( 'ActionScheduler' ) && function_exists( 'as_get_scheduled_actions' );
		$lines = array( array( 'Action Scheduler', $has ? 'present' : 'missing' ) );
		if ( $has ) {
			$base    = array(
				'hook'   => self::HOOK,
				'status' => 'pending',
			);
			$lines[] = array( 'Pending actions', (string) self::count_actions( $base ) );
			$lines[] = array(
				'Past-due actions',
				(string) self::count_actions(
					array_merge(
						$base,
						array(
							'date'         => $now,
							'date_compare' => '<',
						)
					)
				),
			);
		}
		$lines[] = array( 'DISABLE_WP_CRON', defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ? 'set' : 'not set' );
		return $lines;
	}

	/**
	 * Count actions without loading them.
	 *
	 * @param array<string, mixed> $args Action Scheduler query args.
	 */
	private static function count_actions( array $args ): int {
		// @phpstan-ignore class.notFound (Action Scheduler ships with WooCommerce; checked by the caller.)
		return (int) \ActionScheduler::store()->query_actions( $args, 'count' );
	}

	/**
	 * Stuck applying rows.
	 *
	 * @param DateTimeImmutable $now Now, UTC.
	 */
	private static function needs_a_look_count( DateTimeImmutable $now ): int {
		if ( ! ChangeTable::exists() ) {
			return 0;
		}
		$rows = ChangeTable::query(
			array(
				'statuses' => array( ChangeTable::APPLYING ),
				'per_page' => 100,
			)
		);
		return count(
			array_filter(
				$rows,
				static function ( array $row ) use ( $now ): bool {
					return Claim::needs_a_look( $row, $now );
				}
			)
		);
	}

	/**
	 * The last settled rows, newest due first; no user ids or names.
	 */
	private static function settled(): string {
		$rows = ChangeTable::exists() ? ChangeTable::query(
			array(
				'statuses' => ChangeTable::SETTLED,
				'orderby'  => 'run_at_gmt',
				'order'    => 'DESC',
				'per_page' => self::SETTLED_ROWS,
			)
		) : array();
		if ( ! $rows ) {
			return 'none';
		}
		$out = array();
		foreach ( $rows as $row ) {
			$out[] = sprintf(
				'#%d product %d %s due %s ran %s reason: %s',
				$row['id'],
				$row['product_id'],
				$row['status'],
				$row['run_at_gmt'],
				$row['applied_at_gmt'] ? $row['applied_at_gmt'] : '-',
				'' === (string) $row['reason'] ? '-' : $row['reason']
			);
		}
		return "\n" . implode( "\n", $out );
	}

	/**
	 * Detected problems with their fixes.
	 *
	 * @param int $overdue Overdue pending rows.
	 * @param int $look    Rows needing a look.
	 */
	private static function problems( int $overdue, int $look ): string {
		$out = array();
		if ( $overdue > 0 ) {
			$out[] = "Changes are overdue: WooCommerce's scheduler hasn't run. Check that WP-Cron or a server cron runs.";
		}
		if ( $look > 0 ) {
			$out[] = "A change started but didn't finish. Check the product's price, then cancel the row.";
		}
		return $out ? "\n" . implode( "\n", $out ) : 'none';
	}

	/**
	 * Scheme and host only.
	 */
	private static function home(): string {
		$parts = wp_parse_url( home_url() );
		return ( $parts['scheme'] ?? '' ) . '://' . ( $parts['host'] ?? '' );
	}

	/**
	 * The web server software, as PHP reports it.
	 */
	private static function web_server(): string {
		$software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : '';
		return '' === $software ? 'unknown' : $software;
	}

	/**
	 * Active plugins, names and versions.
	 */
	private static function plugins(): string {
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all = get_plugins();
		$out = array();
		foreach ( $all as $file => $data ) {
			if ( is_plugin_active( $file ) ) {
				$out[] = $data['Name'] . ' ' . $data['Version'];
			}
		}
		return $out ? "\n" . implode( "\n", $out ) : 'none';
	}

	/**
	 * Theme name and version.
	 */
	private static function theme(): string {
		$theme = wp_get_theme();
		return $theme->get( 'Name' ) . ' ' . $theme->get( 'Version' );
	}
}
