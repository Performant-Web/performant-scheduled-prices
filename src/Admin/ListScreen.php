<?php
/**
 * The admin screen: WooCommerce → Scheduled Prices, with the Pending and Log tabs.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Admin;

use DateTimeImmutable;
use DateTimeZone;
use Performant\ScheduledPrices\Csv\Exporter;
use Performant\ScheduledPrices\Rest\ChangesController;
use Performant\ScheduledPrices\Store\ChangeTable;

/**
 * SPEC §9 component 13. Server-rendered native tables so the lists work without JavaScript; assets/js/list-screen.js
 * only adds Cancel and Undo. Rows are shaped by ChangesController, the same code path as GET /changes.
 */
final class ListScreen {

	public const SLUG        = 'performant-scheduled-prices';
	public const KEEP_OPTION = 'perfsp_keep_data';
	public const PER_PAGE    = 20;

	/** Days the skipped-rows notice looks back. */
	private const NOTICE_DAYS = 7;

	/** Skipped rows named in the notice. */
	private const NOTICE_ROWS = 5;

	/**
	 * The page's hook suffix, set when the menu is added.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/**
	 * Add the submenu under WooCommerce.
	 */
	public static function register_menu(): void {
		$title  = __( 'Scheduled Prices', 'performant-scheduled-prices-for-woocommerce' );
		$suffix = add_submenu_page(
			'woocommerce',
			$title,
			$title,
			'manage_woocommerce', // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
			self::SLUG,
			array( self::class, 'render' )
		);

		self::$hook = is_string( $suffix ) ? $suffix : '';
	}

	/**
	 * Without WooCommerce: keep the page at its usual URL, with no parent menu, saying changes are waiting.
	 */
	public static function register_unavailable_menu(): void {
		$title = __( 'Scheduled Prices', 'performant-scheduled-prices-for-woocommerce' );
		add_submenu_page(
			'', // No parent: the page is reachable by URL only.
			$title,
			$title,
			'manage_woocommerce', // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability, kept on the role.
			self::SLUG,
			array( self::class, 'render_unavailable' )
		);
	}

	/**
	 * The page while WooCommerce is not loaded: only the count of waiting changes.
	 */
	public static function render_unavailable(): void {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-scheduled-prices-for-woocommerce' ), 403 );
		}
		$count = ChangeTable::count( ChangeTable::WAITING );
		echo '<div class="wrap perfsp-list"><h1>' . esc_html__( 'Scheduled Prices', 'performant-scheduled-prices-for-woocommerce' ) . '</h1><p>';
		echo esc_html(
			sprintf(
				/* translators: %d: number of changes waiting. */
				_n(
					"WooCommerce isn't active, so scheduled prices can't be applied. %d change is waiting. It applies on WooCommerce's next scheduler run after it is active again; an overdue one applies then too, unless you cancel it.",
					"WooCommerce isn't active, so scheduled prices can't be applied. %d changes are waiting. They apply on WooCommerce's next scheduler run after it is active again; overdue ones apply then too, unless you cancel them.",
					$count,
					'performant-scheduled-prices-for-woocommerce'
				),
				$count
			)
		);
		echo '</p></div>';
	}

	/**
	 * Load the script on our page only (SPEC §10).
	 *
	 * @param string $hook_suffix The admin page's hook suffix.
	 */
	public static function enqueue( string $hook_suffix ): void {
		if ( '' === self::$hook || self::$hook !== $hook_suffix ) {
			return;
		}
		if ( ScheduleScreen::is_current_view() ) {
			ScheduleScreen::enqueue();
			return;
		}
		wp_enqueue_script(
			'perfsp-list-screen',
			plugins_url( 'assets/js/list-screen.js', PERFSP_FILE ),
			array( 'wp-api-fetch', 'wp-i18n', 'wp-a11y' ),
			PERFSP_VERSION,
			true
		);
		wp_add_inline_script(
			'perfsp-list-screen',
			'window.perfspList = ' . wp_json_encode(
				array(
					'undone'     => self::status_label( ChangeTable::UNDONE ),
					'retry'      => __( 'Retry', 'performant-scheduled-prices-for-woocommerce' ),
					'cancelDone' => __( 'The change was cancelled.', 'performant-scheduled-prices-for-woocommerce' ),
					'undoDone'   => __( 'The old price was put back.', 'performant-scheduled-prices-for-woocommerce' ),
					'copied'     => __( 'Copied.', 'performant-scheduled-prices-for-woocommerce' ),
					'copyFailed' => __( 'Could not copy. The same text is under Tools → Site Health → Info.', 'performant-scheduled-prices-for-woocommerce' ),
					'failed'     => __( 'That did not work.', 'performant-scheduled-prices-for-woocommerce' ),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Print the page.
	 */
	public static function render(): void {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-scheduled-prices-for-woocommerce' ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view switches.
		$log = isset( $_GET['tab'] ) && 'log' === $_GET['tab'];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		$base  = admin_url( 'admin.php?page=' . self::SLUG );

		echo '<div class="wrap perfsp-list"><h1 class="wp-heading-inline">' . esc_html__( 'Scheduled Prices', 'performant-scheduled-prices-for-woocommerce' ) . '</h1>';
		echo ' <a href="' . esc_url( $base . '&view=schedule' ) . '" class="page-title-action">' . esc_html__( 'Schedule', 'performant-scheduled-prices-for-woocommerce' ) . '</a><hr class="wp-header-end">';
		echo '<h2 class="nav-tab-wrapper">';
		echo '<a href="' . esc_url( $base ) . '" class="nav-tab' . ( $log ? '' : ' nav-tab-active' ) . '">' . esc_html__( 'Pending', 'performant-scheduled-prices-for-woocommerce' ) . '</a>';
		echo '<a href="' . esc_url( $base . '&tab=log' ) . '" class="nav-tab' . ( $log ? ' nav-tab-active' : '' ) . '">' . esc_html__( 'Log', 'performant-scheduled-prices-for-woocommerce' ) . '</a></h2>';
		self::settings_notice();
		ScheduleScreen::scheduled_notice();

		if ( ScheduleScreen::is_current_view() ) {
			ScheduleScreen::render();
		} elseif ( $log ) {
			self::table( ChangeTable::SETTLED, 'DESC', $paged, true );
			LogSettings::render();
		} else {
			self::skipped_notice( $base . '&tab=log' );
			self::table( ChangeTable::WAITING, 'ASC', $paged, false );
			Diagnostics::render_button();
		}
		echo '</div>';
	}

	/**
	 * The "Settings saved." or refusal notice after the settings form.
	 */
	private static function settings_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Picks a fixed message only.
		$state = isset( $_GET['perfsp_settings'] ) ? sanitize_key( wp_unslash( $_GET['perfsp_settings'] ) ) : '';
		if ( 'saved' === $state ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'performant-scheduled-prices-for-woocommerce' ) . '</p></div>';
		} elseif ( 'invalid' === $state ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Enter a whole number of days from 1 to 3650. Nothing was saved.', 'performant-scheduled-prices-for-woocommerce' ) . '</p></div>';
		}
	}

	/**
	 * Warn about changes skipped in the last seven days. Nothing is stored; it clears itself.
	 *
	 * @param string $log_url The Log tab's URL.
	 */
	private static function skipped_notice( string $log_url ): void {
		$cutoff = ( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) )->modify( '-' . self::NOTICE_DAYS . ' days' )->format( 'Y-m-d H:i:s' );
		$rows   = ChangeTable::query(
			array(
				'statuses' => array( ChangeTable::SKIPPED ),
				'orderby'  => 'run_at_gmt',
				'order'    => 'DESC',
				'per_page' => self::NOTICE_ROWS,
			)
		);
		$rows   = array_filter(
			$rows,
			static function ( array $row ) use ( $cutoff ): bool {
				return (string) $row['run_at_gmt'] >= $cutoff;
			}
		);
		if ( ! $rows ) {
			return;
		}
		echo '<div class="notice notice-warning inline" data-perfsp-notice><p>' . esc_html__( 'Some scheduled changes were skipped:', 'performant-scheduled-prices-for-woocommerce' ) . '</p><ul>';
		foreach ( $rows as $row ) {
			echo '<li>' . esc_html( $row['product_name'] . ': ' . $row['reason'] ) . '</li>';
		}
		echo '</ul><p><a href="' . esc_url( $log_url ) . '">' . esc_html__( 'See the log', 'performant-scheduled-prices-for-woocommerce' ) . '</a></p></div>';
	}

	/**
	 * One page of rows as a native table, with its pagination.
	 *
	 * @param string[] $statuses Statuses to list.
	 * @param string   $order    ASC or DESC by due time.
	 * @param int      $paged    The page number.
	 * @param bool     $log      Whether this is the Log tab.
	 */
	private static function table( array $statuses, string $order, int $paged, bool $log ): void {
		$total = ChangeTable::count( $statuses );
		$rows  = $total ? ChangesController::shape_many(
			ChangeTable::query(
				array(
					'statuses' => $statuses,
					'orderby'  => 'run_at_gmt',
					'order'    => $order,
					'per_page' => self::PER_PAGE,
					'page'     => $paged,
				)
			)
		) : array();
		self::export_button( $log, (bool) $rows );
		if ( ! $rows ) {
			echo '<p class="perfsp-empty">' . esc_html( $log ? __( 'The log is empty.', 'performant-scheduled-prices-for-woocommerce' ) : __( 'No price changes are waiting.', 'performant-scheduled-prices-for-woocommerce' ) ) . '</p>';
			if ( ! $log ) {
				echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG . '&view=schedule' ) ) . '">' . esc_html__( 'Schedule', 'performant-scheduled-prices-for-woocommerce' ) . '</a></p>';
			}
			return;
		}
		echo '<table class="wp-list-table widefat fixed striped"><thead><tr>';
		foreach ( self::headings( $log ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo $log ? self::log_row( $row ) : self::pending_row( $row ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in the builders.
		}
		echo '</tbody></table>';
		$links = paginate_links(
			array(
				'base'    => add_query_arg( 'paged', '%#%' ),
				'format'  => '',
				'current' => $paged,
				'total'   => (int) ceil( $total / self::PER_PAGE ),
			)
		);
		if ( $links ) {
			echo '<div class="tablenav bottom"><div class="tablenav-pages">' . wp_kses_post( $links ) . '</div></div>';
		}
	}

	/**
	 * The Export CSV link above the table, or a disabled button when there is nothing to export.
	 *
	 * @param bool $log      Whether this is the Log tab.
	 * @param bool $has_rows Whether the tab has rows.
	 */
	private static function export_button( bool $log, bool $has_rows ): void {
		echo '<div class="tablenav top"><div class="alignright actions">';
		if ( $has_rows ) {
			echo '<a class="button" href="' . esc_url( ExportAction::url( $log ? Exporter::LOG : Exporter::PENDING ) ) . '">' . esc_html__( 'Export CSV', 'performant-scheduled-prices-for-woocommerce' ) . '</a>';
		} else {
			echo '<button type="button" class="button" disabled>' . esc_html__( 'Export CSV', 'performant-scheduled-prices-for-woocommerce' ) . '</button> <span class="description">' . esc_html__( 'There is nothing to export.', 'performant-scheduled-prices-for-woocommerce' ) . '</span>';
		}
		echo '</div><br class="clear"></div>';
	}

	/**
	 * The column headings. Each one is a literal __() call so string extraction (wp i18n make-pot) finds it.
	 *
	 * @param bool $log Whether this is the Log tab.
	 * @return string[]
	 */
	private static function headings( bool $log ): array {
		if ( ! $log ) {
			return array(
				__( 'Product', 'performant-scheduled-prices-for-woocommerce' ),
				__( 'Price', 'performant-scheduled-prices-for-woocommerce' ),
				__( 'Due', 'performant-scheduled-prices-for-woocommerce' ),
				__( 'Status', 'performant-scheduled-prices-for-woocommerce' ),
				'',
			);
		}
		return array(
			__( 'Product', 'performant-scheduled-prices-for-woocommerce' ),
			/* translators: Column heading: the regular price before the change. */
			__( 'Old', 'performant-scheduled-prices-for-woocommerce' ),
			/* translators: Column heading: the regular price after the change. */
			__( 'New', 'performant-scheduled-prices-for-woocommerce' ),
			/* translators: Column heading: when the change was due to run. */
			__( 'Due', 'performant-scheduled-prices-for-woocommerce' ),
			/* translators: Column heading: when the change actually ran. */
			__( 'Ran', 'performant-scheduled-prices-for-woocommerce' ),
			__( 'Scheduled by', 'performant-scheduled-prices-for-woocommerce' ),
			__( 'Status', 'performant-scheduled-prices-for-woocommerce' ),
			__( 'Reason', 'performant-scheduled-prices-for-woocommerce' ),
			'',
		);
	}

	/**
	 * A Pending row.
	 *
	 * @param array<string, mixed> $row A shaped row.
	 */
	private static function pending_row( array $row ): string {
		$status = esc_html( self::status_label( (string) $row['status'], (bool) $row['needs_a_look'] ) );
		if ( $row['overdue'] ) {
			$status .= '<br><em>' . esc_html__( 'Overdue: runs on the next scheduler tick.', 'performant-scheduled-prices-for-woocommerce' ) . '</em>';
		}
		if ( $row['needs_a_look'] ) {
			$status .= '<br><em>' . esc_html__( "This change started but didn't finish. Check the product's price. It won't be applied again.", 'performant-scheduled-prices-for-woocommerce' ) . '</em>';
		}
		return '<tr data-id="' . (int) $row['id'] . '">'
			. '<td>' . self::product( $row ) . '</td>'
			. '<td><span dir="ltr">' . esc_html( $row['old_price'] . ' → ' . $row['new_price'] ) . '</span></td>'
			. '<td>' . esc_html( $row['when'] ) . '</td>'
			. '<td data-col="status">' . $status . '</td>'
			. '<td data-col="actions">' . ( $row['can_cancel'] ? self::button( 'cancel', (int) $row['id'], __( 'Cancel', 'performant-scheduled-prices-for-woocommerce' ), '' ) : '' ) . '</td></tr>';
	}

	/**
	 * A Log row.
	 *
	 * @param array<string, mixed> $row A shaped row.
	 */
	private static function log_row( array $row ): string {
		$undo = '';
		if ( $row['can_undo'] ) {
			/* translators: %s: the price that will be put back. */
			$confirm = sprintf( __( 'Put the old price back (%s)?', 'performant-scheduled-prices-for-woocommerce' ), $row['old_price'] );
			$undo    = self::button( 'undo', (int) $row['id'], __( 'Undo', 'performant-scheduled-prices-for-woocommerce' ), $confirm );
		}
		return '<tr data-id="' . (int) $row['id'] . '">'
			. '<td>' . self::product( $row ) . '</td>'
			. '<td>' . esc_html( $row['old_price'] ) . '</td>'
			. '<td>' . esc_html( $row['new_price'] ) . '</td>'
			. '<td>' . esc_html( $row['when'] ) . '</td>'
			. '<td>' . esc_html( $row['ran'] ?? '—' ) . '</td>'
			. '<td>' . esc_html( $row['scheduled_by'] ) . '</td>'
			. '<td data-col="status">' . esc_html( self::status_label( (string) $row['status'] ) ) . '</td>'
			. '<td data-col="reason">' . esc_html( $row['reason'] ) . '</td>'
			. '<td data-col="actions">' . $undo . '</td></tr>';
	}

	/**
	 * The product name, linked when it still exists.
	 *
	 * @param array<string, mixed> $row A shaped row.
	 */
	private static function product( array $row ): string {
		$name = esc_html( $row['product_name'] );
		return $row['edit_url'] ? '<a href="' . esc_url( $row['edit_url'] ) . '">' . $name . '</a>' : $name;
	}

	/**
	 * A Cancel or Undo button the script picks up.
	 *
	 * @param string $action  cancel or undo.
	 * @param int    $id      The row id.
	 * @param string $label   Button text.
	 * @param string $confirm Question to ask first, or empty.
	 */
	private static function button( string $action, int $id, string $label, string $confirm ): string {
		return '<button type="button" class="button" data-perfsp-action="' . esc_attr( $action ) . '" data-id="' . $id . '"'
			. ( $confirm ? ' data-confirm="' . esc_attr( $confirm ) . '"' : '' ) . '>' . esc_html( $label ) . '</button>';
	}

	/**
	 * The words for a status.
	 *
	 * @param string $status       The stored status.
	 * @param bool   $needs_a_look Whether an applying row is stuck.
	 */
	public static function status_label( string $status, bool $needs_a_look = false ): string {
		if ( $needs_a_look ) {
			return __( 'Needs a look', 'performant-scheduled-prices-for-woocommerce' );
		}
		$labels = array(
			ChangeTable::PENDING   => __( 'Scheduled', 'performant-scheduled-prices-for-woocommerce' ),
			ChangeTable::APPLYING  => __( 'Applying', 'performant-scheduled-prices-for-woocommerce' ),
			ChangeTable::APPLIED   => __( 'Applied', 'performant-scheduled-prices-for-woocommerce' ),
			ChangeTable::SKIPPED   => __( 'Skipped', 'performant-scheduled-prices-for-woocommerce' ),
			ChangeTable::CANCELLED => __( 'Cancelled', 'performant-scheduled-prices-for-woocommerce' ),
			ChangeTable::UNDONE    => __( 'Undone', 'performant-scheduled-prices-for-woocommerce' ),
		);
		return $labels[ $status ] ?? $status;
	}
}
