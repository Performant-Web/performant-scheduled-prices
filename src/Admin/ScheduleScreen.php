<?php
/**
 * The Schedule view: find products, enter prices, pick a time, preview, confirm.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Admin;

use Performant\ScheduledPrices\Change\Planner;
use Performant\ScheduledPrices\Time\StoreTime;

/**
 * SPEC §9 component 12. Prints the shell; assets/js/schedule-screen.js does the rest through the REST routes.
 * Nothing is stored before Confirm.
 */
final class ScheduleScreen {

	/**
	 * Whether this request is the Schedule view.
	 */
	public static function is_current_view(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view switch.
		return isset( $_GET['view'] ) && 'schedule' === $_GET['view'];
	}

	/**
	 * Load the script (Schedule view only, SPEC §10).
	 */
	public static function enqueue(): void {
		wp_enqueue_script(
			'perfsp-schedule-screen',
			plugins_url( 'assets/js/schedule-screen.js', PERFSP_FILE ),
			array( 'wp-api-fetch', 'wp-i18n', 'wp-a11y' ),
			PERFSP_VERSION,
			true
		);
		wp_add_inline_script(
			'perfsp-schedule-screen',
			'window.perfspSchedule = ' . wp_json_encode(
				array(
					'maxItems'   => Planner::MAX_ITEMS,
					'pendingUrl' => admin_url( 'admin.php?page=' . ListScreen::SLUG ),
					'text'       => self::strings(),
				)
			) . ';',
			'before'
		);
	}

	/**
	 * Print the view's markup.
	 */
	public static function render(): void {
		$zone = StoreTime::zone_name();
		echo '<div id="perfsp-schedule" class="perfsp-schedule">';
		echo '<div id="perfsp-messages" aria-live="polite"></div>';
		echo '<div id="perfsp-edit">';
		echo '<h2>' . esc_html__( 'Schedule price changes', 'performant-scheduled-prices-for-woocommerce' ) . '</h2>';
		echo '<p><label for="perfsp-search">' . esc_html__( 'Find products by name or SKU', 'performant-scheduled-prices-for-woocommerce' ) . '</label><br>';
		echo '<input type="search" id="perfsp-search" class="regular-text" autocomplete="off"></p>';
		echo '<div id="perfsp-results"></div>';
		self::render_term_controls();
		self::render_import_controls();
		self::render_rule_controls();
		echo '<table class="wp-list-table widefat fixed striped" id="perfsp-batch" hidden><thead><tr>';
		foreach ( array( __( 'Product', 'performant-scheduled-prices-for-woocommerce' ), __( 'Current price', 'performant-scheduled-prices-for-woocommerce' ), __( 'New price', 'performant-scheduled-prices-for-woocommerce' ), '' ) as $head ) {
			echo '<th scope="col">' . esc_html( $head ) . '</th>';
		}
		echo '</tr></thead><tbody></tbody></table>';
		/* translators: %s: the store's time zone name, such as America/Toronto. */
		$label = sprintf( __( 'Store time (%s)', 'performant-scheduled-prices-for-woocommerce' ), $zone );
		echo '<p><label for="perfsp-date">' . esc_html__( 'Date', 'performant-scheduled-prices-for-woocommerce' ) . '</label> ';
		echo '<input type="date" id="perfsp-date"> ';
		echo '<label for="perfsp-time">' . esc_html__( 'Time', 'performant-scheduled-prices-for-woocommerce' ) . '</label> ';
		echo '<input type="time" id="perfsp-time"> <span class="description">' . esc_html( $label ) . '</span></p>';
		echo '<p><button type="button" class="button button-primary" id="perfsp-preview" disabled>' . esc_html__( 'Preview', 'performant-scheduled-prices-for-woocommerce' ) . '</button></p>';
		echo '</div>';
		echo '<div id="perfsp-preview-panel" hidden></div>';
		echo '</div>';
	}

	/**
	 * The category and tag search, the chosen term and the one price a term takes (F12).
	 */
	private static function render_term_controls(): void {
		echo '<p><label for="perfsp-term-search">' . esc_html__( 'Or choose a category or tag', 'performant-scheduled-prices-for-woocommerce' ) . '</label><br>';
		echo '<input type="search" id="perfsp-term-search" class="regular-text" autocomplete="off"></p>';
		echo '<div id="perfsp-term-results"></div>';
		echo '<div id="perfsp-term-chosen" hidden><p><strong id="perfsp-term-name"></strong> ';
		echo '<button type="button" class="button-link" id="perfsp-term-clear">' . esc_html__( 'Clear', 'performant-scheduled-prices-for-woocommerce' ) . '</button></p>';
		echo '<p><label for="perfsp-term-price">' . esc_html__( 'One new price for every product', 'performant-scheduled-prices-for-woocommerce' ) . '</label> ';
		echo '<input type="text" id="perfsp-term-price" class="small-text" inputmode="decimal" autocomplete="off"></p></div>';
	}

	/**
	 * The file input for a CSV import and the line shown once a file is chosen (F13).
	 */
	private static function render_import_controls(): void {
		echo '<p><label for="perfsp-import-file">' . esc_html__( 'Or import a CSV file', 'performant-scheduled-prices-for-woocommerce' ) . '</label><br>';
		echo '<input type="file" id="perfsp-import-file" accept=".csv,text/csv" aria-describedby="perfsp-import-help"><br>';
		echo '<span class="description" id="perfsp-import-help">' . esc_html__( 'Columns: product (an id or a SKU), new_price, and run_at (YYYY-MM-DD HH:MM, store time) if a row has its own time. Up to 200 rows and 1 MB.', 'performant-scheduled-prices-for-woocommerce' ) . '</span></p>';
		echo '<p id="perfsp-import-chosen" hidden><span id="perfsp-import-name"></span> ';
		echo '<button type="button" class="button-link" id="perfsp-import-clear">' . esc_html__( 'Clear', 'performant-scheduled-prices-for-woocommerce' ) . '</button></p>';
	}

	/**
	 * The rule choices: the select's label and the note the preview shows for a row (F11).
	 *
	 * @return array<string, array{label: string, note: string}>
	 */
	private static function rule_choices(): array {
		return array(
			''              => array(
				'label' => __( 'Type each price', 'performant-scheduled-prices-for-woocommerce' ),
				'note'  => '',
			),
			'raise_percent' => array(
				'label' => __( 'Raise by %', 'performant-scheduled-prices-for-woocommerce' ),
				/* translators: %s: the percentage the owner typed, such as 10. */
				'note'  => __( 'Raise by %s %', 'performant-scheduled-prices-for-woocommerce' ),
			),
			'lower_percent' => array(
				'label' => __( 'Lower by %', 'performant-scheduled-prices-for-woocommerce' ),
				/* translators: %s: the percentage the owner typed, such as 10. */
				'note'  => __( 'Lower by %s %', 'performant-scheduled-prices-for-woocommerce' ),
			),
			'raise_amount'  => array(
				'label' => __( 'Raise by amount', 'performant-scheduled-prices-for-woocommerce' ),
				/* translators: %s: the amount the owner typed, such as 2.50. */
				'note'  => __( 'Raise by %s', 'performant-scheduled-prices-for-woocommerce' ),
			),
			'lower_amount'  => array(
				'label' => __( 'Lower by amount', 'performant-scheduled-prices-for-woocommerce' ),
				/* translators: %s: the amount the owner typed, such as 2.50. */
				'note'  => __( 'Lower by %s', 'performant-scheduled-prices-for-woocommerce' ),
			),
		);
	}

	/**
	 * The "New prices" fieldset: one rule for the whole batch; rows left empty take it (F11).
	 */
	private static function render_rule_controls(): void {
		echo '<fieldset id="perfsp-rules"><legend>' . esc_html__( 'New prices', 'performant-scheduled-prices-for-woocommerce' ) . '</legend>';
		echo '<label for="perfsp-rule-type">' . esc_html__( 'Rule', 'performant-scheduled-prices-for-woocommerce' ) . '</label> ';
		echo '<select id="perfsp-rule-type">';
		foreach ( self::rule_choices() as $type => $choice ) {
			echo '<option value="' . esc_attr( $type ) . '">' . esc_html( $choice['label'] ) . '</option>';
		}
		echo '</select> ';
		echo '<span id="perfsp-rule-value-wrap" hidden><label for="perfsp-rule-value">' . esc_html__( 'By', 'performant-scheduled-prices-for-woocommerce' ) . '</label> ';
		echo '<input type="text" id="perfsp-rule-value" class="small-text" inputmode="decimal" autocomplete="off"></span>';
		echo '</fieldset>';
	}

	/**
	 * The words the script shows.
	 *
	 * @return array<string, mixed>
	 */
	private static function strings(): array {
		return array(
			'termKinds' => array(
				'product_cat' => __( 'category', 'performant-scheduled-prices-for-woocommerce' ),
				'product_tag' => __( 'tag', 'performant-scheduled-prices-for-woocommerce' ),
			),
			/* translators: 1: term name, 2: category or tag, 3: number of products. */
			'termLine'  => __( '%1$s (%2$s, %3$s products)', 'performant-scheduled-prices-for-woocommerce' ),
			'noTerms'   => __( 'No categories or tags found.', 'performant-scheduled-prices-for-woocommerce' ),
			'choose'    => __( 'Choose', 'performant-scheduled-prices-for-woocommerce' ),
			/* translators: %s: the left-out counts, such as "1 not published". */
			'leftOut'   => __( '%1$s left out: %2$s', 'performant-scheduled-prices-for-woocommerce' ),
			/* translators: 1: ticked rows, 2: rows that can be ticked. */
			'ticked'    => __( '%1$s of %2$s ticked', 'performant-scheduled-prices-for-woocommerce' ),
			'include'   => __( 'Include', 'performant-scheduled-prices-for-woocommerce' ),
			'fromRule'  => __( 'From the rule', 'performant-scheduled-prices-for-woocommerce' ),
			'rules'     => array_map( static fn( array $choice ): string => $choice['note'], self::rule_choices() ),
			/* translators: %s: the name of the chosen file. */
			'fileName'  => __( '%s, read when you press Preview', 'performant-scheduled-prices-for-woocommerce' ),
			'when'      => __( 'When', 'performant-scheduled-prices-for-woocommerce' ),
			'skipped'   => __( 'Not imported:', 'performant-scheduled-prices-for-woocommerce' ),
			/* translators: 1: line number in the file, 2: the product as written there, 3: the reason. */
			'skipLine'  => __( 'Line %1$s, %2$s: %3$s', 'performant-scheduled-prices-for-woocommerce' ),
			'add'       => __( 'Add', 'performant-scheduled-prices-for-woocommerce' ),
			'remove'    => __( 'Remove', 'performant-scheduled-prices-for-woocommerce' ),
			'waiting'   => __( 'Has a change waiting. A new one must come after it.', 'performant-scheduled-prices-for-woocommerce' ),
			'full'      => __( 'A batch can hold up to 200 products.', 'performant-scheduled-prices-for-woocommerce' ),
			'onSale'    => __( 'On sale:', 'performant-scheduled-prices-for-woocommerce' ),
			'noResults' => __( 'No products found.', 'performant-scheduled-prices-for-woocommerce' ),
			'oldNew'    => __( 'Change', 'performant-scheduled-prices-for-woocommerce' ),
			'product'   => __( 'Product', 'performant-scheduled-prices-for-woocommerce' ),
			'notes'     => __( 'Notes', 'performant-scheduled-prices-for-woocommerce' ),
			'confirm'   => __( 'Confirm', 'performant-scheduled-prices-for-woocommerce' ),
			'back'      => __( 'Back to edit', 'performant-scheduled-prices-for-woocommerce' ),
			'retry'     => __( 'Retry', 'performant-scheduled-prices-for-woocommerce' ),
			'changed'   => __( 'Changed since the preview', 'performant-scheduled-prices-for-woocommerce' ),
			'failed'    => __( 'That did not work.', 'performant-scheduled-prices-for-woocommerce' ),
			'notSaved'  => __( 'These were not scheduled:', 'performant-scheduled-prices-for-woocommerce' ),
			'continue'  => __( 'Go to the Pending tab', 'performant-scheduled-prices-for-woocommerce' ),
			'needPrice' => __( 'Enter a new price for every product.', 'performant-scheduled-prices-for-woocommerce' ),
			'needWhen'  => __( 'Choose a date and a time.', 'performant-scheduled-prices-for-woocommerce' ),
		);
	}

	/**
	 * The "N price changes scheduled." notice on the Pending tab.
	 */
	public static function scheduled_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Picks a number to show only.
		$count = isset( $_GET['perfsp_scheduled'] ) ? absint( $_GET['perfsp_scheduled'] ) : 0;
		if ( $count > 0 ) {
			/* translators: %s: number of price changes. */
			$message = sprintf( _n( '%s price change scheduled.', '%s price changes scheduled.', $count, 'performant-scheduled-prices-for-woocommerce' ), number_format_i18n( $count ) );
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
		}
	}
}
