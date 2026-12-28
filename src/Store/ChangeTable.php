<?php
/**
 * Data access for the changes table.
 *
 * @package Performant\ScheduledPrices
 */

namespace Performant\ScheduledPrices\Store;

use InvalidArgumentException;
use Performant\ScheduledPrices\Lifecycle\Installer;

/**
 * Insert, read and change the status of rows (SPEC §9 component 9). Deletes only settled rows, for Store\Retention; no hooks.
 */
final class ChangeTable {

	public const PENDING   = 'pending';
	public const APPLYING  = 'applying';
	public const APPLIED   = 'applied';
	public const SKIPPED   = 'skipped';
	public const CANCELLED = 'cancelled';
	public const UNDONE    = 'undone';

	public const WAITING = array( self::PENDING, self::APPLYING );
	public const SETTLED = array( self::APPLIED, self::SKIPPED, self::CANCELLED, self::UNDONE );

	/** Ids accepted by waiting_for_many() in one query. */
	private const MAX_IDS = 200;

	/** Longest product_name and reason. */
	private const TEXT_LENGTH = 200;

	/** The only columns transition() may set besides status. */
	private const TRANSITION_FIELDS = array( 'reason', 'applied_at_gmt', 'applied_old_price' );

	private const INT_COLUMNS = array( 'id', 'product_id', 'parent_id', 'created_by' );

	private const ORDER_COLUMNS = array( 'run_at_gmt', 'created_gmt', 'id' );

	/**
	 * Whether the table exists, once known.
	 *
	 * @var ?bool
	 */
	private static $exists = null;

	/**
	 * Whether the table exists, checked once per request.
	 */
	public static function exists(): bool {
		global $wpdb;
		if ( null === self::$exists ) {
			$table        = Installer::table();
			self::$exists = self::quietly(
				static function () use ( $wpdb, $table ) {
					return $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A schema check.
				}
			) === $table;
		}
		return self::$exists;
	}

	/**
	 * Add a pending row.
	 *
	 * @param array<string, mixed> $row product_id, new_price and run_at_gmt are required; unknown keys are ignored.
	 * @return int The new id, or 0 when the insert fails.
	 */
	public static function insert( array $row ): int {
		global $wpdb;
		foreach ( array( 'product_id', 'new_price', 'run_at_gmt' ) as $required ) {
			if ( ! isset( $row[ $required ] ) ) {
				return 0;
			}
		}
		$data = array(
			'product_id'        => (int) $row['product_id'],
			'parent_id'         => (int) ( $row['parent_id'] ?? 0 ),
			'product_name'      => mb_substr( (string) ( $row['product_name'] ?? '' ), 0, self::TEXT_LENGTH ),
			'old_price'         => (string) ( $row['old_price'] ?? '' ),
			'new_price'         => (string) $row['new_price'],
			'run_at_gmt'        => (string) $row['run_at_gmt'],
			'store_tz'          => (string) ( $row['store_tz'] ?? '' ),
			'status'            => self::PENDING,
			'reason'            => mb_substr( (string) ( $row['reason'] ?? '' ), 0, self::TEXT_LENGTH ),
			'applied_old_price' => (string) ( $row['applied_old_price'] ?? '' ),
			'batch_id'          => (string) ( $row['batch_id'] ?? '' ),
			'created_by'        => (int) ( $row['created_by'] ?? 0 ),
			'created_gmt'       => (string) ( $row['created_gmt'] ?? gmdate( 'Y-m-d H:i:s' ) ),
		);
		$done = self::quietly(
			static function () use ( $wpdb, $data ) {
				return $wpdb->insert( Installer::table(), $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- This class is the data layer.
			}
		);
		return $done ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * One row by id.
	 *
	 * @param int $id Row id.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		$rows = self::select( 'WHERE id = %d', array( $id ) );
		return $rows[0] ?? null;
	}

	/**
	 * The change before this one: same product, latest earlier run time, created no later (F10).
	 *
	 * @param array<string, mixed> $row A change row.
	 * @return array<string, mixed>|null
	 */
	public static function previous_for( array $row ): ?array {
		$tail = 'WHERE product_id = %d AND id <> %d AND run_at_gmt < %s AND created_gmt <= %s ORDER BY run_at_gmt DESC, id DESC LIMIT 1';
		$rows = self::select( $tail, array( (int) $row['product_id'], (int) $row['id'], (string) $row['run_at_gmt'], (string) $row['created_gmt'] ) );
		return $rows[0] ?? null;
	}

	/**
	 * The pending or applying row of a product or variation.
	 *
	 * @param int $product_id Product or variation id.
	 * @return array<string, mixed>|null
	 */
	public static function waiting_for( int $product_id ): ?array {
		$found = self::waiting_for_many( array( $product_id ) );
		return $found[ $product_id ] ?? null;
	}

	/**
	 * The pending or applying row due last for each of up to 200 products, in one query.
	 *
	 * @param int[] $product_ids Product or variation ids.
	 * @return array<int, array<string, mixed>> Keyed by product id.
	 */
	public static function waiting_for_many( array $product_ids ): array {
		$ids = array_slice( array_values( array_unique( array_map( 'intval', $product_ids ) ) ), 0, self::MAX_IDS );
		if ( ! $ids ) {
			return array();
		}
		$where = 'WHERE product_id IN (' . self::placeholders( count( $ids ), '%d' ) . ') AND status IN (%s, %s) ORDER BY run_at_gmt ASC, id ASC';
		$keyed = array();
		foreach ( self::select( $where, array_merge( $ids, self::WAITING ) ) as $row ) {
			$keyed[ $row['product_id'] ] = $row;
		}
		return $keyed;
	}

	/**
	 * Move a row from one status to another, only if it still has the first.
	 *
	 * @param int                  $id     Row id.
	 * @param string               $from   The status it must have now.
	 * @param string               $to     The status to give it.
	 * @param array<string, mixed> $fields Optional reason, applied_at_gmt, applied_old_price.
	 * @return bool True only when exactly one row changed.
	 * @throws InvalidArgumentException For any other field.
	 */
	public static function transition( int $id, string $from, string $to, array $fields = array() ): bool {
		global $wpdb;
		$unknown = array_diff( array_keys( $fields ), self::TRANSITION_FIELDS );
		if ( $unknown ) {
			throw new InvalidArgumentException( 'Cannot set: ' . esc_html( implode( ', ', $unknown ) ) );
		}
		if ( isset( $fields['reason'] ) ) {
			$fields['reason'] = mb_substr( (string) $fields['reason'], 0, self::TEXT_LENGTH );
		}
		// Table and column names go in as %i placeholders, never as interpolated text.
		$sets   = array( '%i = %s' );
		$values = array( 'status', $to );
		foreach ( $fields as $column => $value ) {
			$sets[]   = '%i = %s';
			$values[] = $column;
			$values[] = (string) $value;
		}
		$values[] = $id;
		$values[] = $from;
		array_unshift( $values, Installer::table() );
		$sql  = 'UPDATE %i SET ' . implode( ', ', $sets ) . ' WHERE id = %d AND status = %s';
		$done = self::quietly(
			static function () use ( $wpdb, $sql, $values ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- SET columns come from TRANSITION_FIELDS; table and values are prepared.
				return $wpdb->query( $wpdb->prepare( $sql, $values ) );
			}
		);
		return false !== $done && 1 === (int) $wpdb->rows_affected;
	}

	/**
	 * Rows by status, newest or oldest first, paged.
	 *
	 * @param array<string, mixed> $args statuses (required), product_id, orderby, order, per_page, page.
	 * @return array<int, array<string, mixed>>
	 */
	public static function query( array $args ): array {
		$statuses = array_values( array_intersect( (array) ( $args['statuses'] ?? array() ), array_merge( self::WAITING, self::SETTLED ) ) );
		if ( ! $statuses ) {
			return array();
		}
		$values = $statuses;
		$where  = 'WHERE status IN (' . self::placeholders( count( $statuses ), '%s' ) . ')';
		if ( ! empty( $args['product_id'] ) ) {
			$where   .= ' AND product_id = %d';
			$values[] = (int) $args['product_id'];
		}
		$orderby  = in_array( $args['orderby'] ?? '', self::ORDER_COLUMNS, true ) ? $args['orderby'] : 'run_at_gmt';
		$order    = 'DESC' === strtoupper( (string) ( $args['order'] ?? '' ) ) ? 'DESC' : 'ASC';
		$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$where   .= " ORDER BY {$orderby} {$order}, id {$order} LIMIT %d OFFSET %d";
		$values[] = $per_page;
		$values[] = ( $page - 1 ) * $per_page;
		return self::select( $where, $values );
	}

	/** Rows in one export page (SPEC §10). */
	public const EXPORT_PAGE_SIZE = 500;

	/**
	 * One page of up to 500 rows for the CSV export, one query.
	 *
	 * @param string[] $statuses Statuses to include.
	 * @param string   $order    ASC or DESC, for run_at_gmt and then id.
	 * @param int      $page     Page, from 1.
	 * @return array<int, array<string, mixed>> Empty past the end.
	 */
	public static function export_page( array $statuses, string $order, int $page ): array {
		$statuses = array_values( array_intersect( $statuses, array_merge( self::WAITING, self::SETTLED ) ) );
		if ( ! $statuses ) {
			return array();
		}
		$order  = 'DESC' === strtoupper( $order ) ? 'DESC' : 'ASC';
		$tail   = 'WHERE status IN (' . self::placeholders( count( $statuses ), '%s' ) . ") ORDER BY run_at_gmt {$order}, id {$order} LIMIT %d OFFSET %d";
		$values = array_merge( $statuses, array( self::EXPORT_PAGE_SIZE, ( max( 1, $page ) - 1 ) * self::EXPORT_PAGE_SIZE ) );
		return self::select( $tail, $values );
	}

	/**
	 * How many rows have any of these statuses.
	 *
	 * @param string[] $statuses Statuses.
	 */
	public static function count( array $statuses ): int {
		$counts = self::count_by_status();
		$total  = 0;
		foreach ( array_unique( $statuses ) as $status ) {
			$total += $counts[ $status ] ?? 0;
		}
		return $total;
	}

	/**
	 * How many pending rows are due before a time.
	 *
	 * @param string $gmt Cut-off, 'Y-m-d H:i:s' in GMT.
	 */
	public static function count_pending_before( string $gmt ): int {
		global $wpdb;
		$total = self::quietly(
			static function () use ( $wpdb, $gmt ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Table name and values are both prepared.
				return $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s AND run_at_gmt < %s', Installer::table(), self::PENDING, $gmt ) );
			}
		);
		return (int) $total;
	}

	/**
	 * How many applying rows were claimed before a time, i.e. are stuck (one COUNT, no rows loaded).
	 *
	 * @param string $before_gmt Cut-off, 'Y-m-d H:i:s' in GMT; see Claim::stuck_before().
	 */
	public static function count_stuck( string $before_gmt ): int {
		global $wpdb;
		$total = self::quietly(
			static function () use ( $wpdb, $before_gmt ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Table name and values are both prepared; NULL claim times never match.
				return $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = %s AND applied_at_gmt < %s', Installer::table(), self::APPLYING, $before_gmt ) );
			}
		);
		return (int) $total;
	}

	/**
	 * Rows per status, every status present.
	 *
	 * @return array<string, int>
	 */
	public static function count_by_status(): array {
		global $wpdb;
		$counts = array_fill_keys( array_merge( self::WAITING, self::SETTLED ), 0 );
		$rows   = self::quietly(
			static function () use ( $wpdb ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The table name is prepared as an identifier.
				return $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS total FROM %i GROUP BY status', Installer::table() ), ARRAY_A );
			}
		);
		foreach ( (array) $rows as $row ) {
			if ( isset( $counts[ $row['status'] ] ) ) {
				$counts[ $row['status'] ] = (int) $row['total'];
			}
		}
		return $counts;
	}

	/**
	 * Rows a user scheduled, by id, paged (for the privacy exporter).
	 *
	 * @param int $user_id  User id.
	 * @param int $page     Page, from 1.
	 * @param int $per_page Rows per page.
	 * @return array<int, array<string, mixed>>
	 */
	public static function by_creator( int $user_id, int $page, int $per_page ): array {
		$per_page = max( 1, $per_page );
		$offset   = ( max( 1, $page ) - 1 ) * $per_page;
		return self::select( 'WHERE created_by = %d ORDER BY id ASC LIMIT %d OFFSET %d', array( $user_id, $per_page, $offset ) );
	}

	/**
	 * Set created_by to 0 on up to $limit of a user's rows (for the privacy eraser). Nothing else changes.
	 *
	 * @param int $user_id User id, above 0.
	 * @param int $limit   Most rows to change.
	 * @return int Rows changed.
	 */
	public static function anonymise_creator( int $user_id, int $limit ): int {
		global $wpdb;
		if ( $user_id < 1 || $limit < 1 ) {
			return 0;
		}
		$done = self::quietly(
			static function () use ( $wpdb, $user_id, $limit ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Table name and values are both prepared.
				return $wpdb->query( $wpdb->prepare( 'UPDATE %i SET created_by = 0 WHERE created_by = %d ORDER BY id ASC LIMIT %d', Installer::table(), $user_id, $limit ) );
			}
		);
		return false === $done ? 0 : (int) $done;
	}

	/**
	 * Delete settled rows due before a time, oldest first.
	 *
	 * @param string $gmt   Cut-off, 'Y-m-d H:i:s' in GMT.
	 * @param int    $limit Most rows to delete.
	 * @return int Rows deleted.
	 */
	public static function delete_settled_before( string $gmt, int $limit ): int {
		$tail = 'WHERE status IN (' . self::placeholders( count( self::SETTLED ), '%s' ) . ') AND run_at_gmt < %s ORDER BY run_at_gmt ASC, id ASC LIMIT %d';
		return self::delete( $tail, array_merge( self::SETTLED, array( $gmt, $limit ) ) );
	}

	/**
	 * Delete the oldest settled rows by due time.
	 *
	 * @param int $limit Most rows to delete.
	 * @return int Rows deleted.
	 */
	public static function delete_oldest_settled( int $limit ): int {
		$tail = 'WHERE status IN (' . self::placeholders( count( self::SETTLED ), '%s' ) . ') ORDER BY run_at_gmt ASC, id ASC LIMIT %d';
		return self::delete( $tail, array_merge( self::SETTLED, array( $limit ) ) );
	}

	/**
	 * Run DELETE with a prepared tail.
	 *
	 * @param string                 $tail   WHERE … clause with placeholders, built here from allow-lists.
	 * @param array<int, int|string> $values Values for the placeholders.
	 * @return int Rows deleted.
	 */
	private static function delete( string $tail, array $values ): int {
		global $wpdb;
		if ( $values[ count( $values ) - 1 ] < 1 ) {
			return 0;
		}
		$sql  = "DELETE FROM %i {$tail}";
		$args = array_merge( array( Installer::table() ), $values );
		$done = self::quietly(
			static function () use ( $wpdb, $sql, $args ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Tail is built from allow-lists (statuses, ORDER_COLUMNS, ASC/DESC); table and values are prepared.
				return $wpdb->query( $wpdb->prepare( $sql, $args ) );
			}
		);
		return false === $done ? 0 : (int) $done;
	}

	/**
	 * Run SELECT * with a prepared tail and type the rows.
	 *
	 * @param string                 $tail   WHERE … clause with placeholders.
	 * @param array<int, int|string> $values Values for the placeholders.
	 * @return array<int, array<string, mixed>>
	 */
	private static function select( string $tail, array $values ): array {
		global $wpdb;
		$sql  = "SELECT * FROM %i {$tail}";
		$args = array_merge( array( Installer::table() ), $values );
		$rows = self::quietly(
			static function () use ( $wpdb, $sql, $args ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Tail is built from allow-lists (statuses, ORDER_COLUMNS, ASC/DESC); table and values are prepared.
				return $wpdb->get_results( $wpdb->prepare( $sql, $args ), ARRAY_A );
			}
		);
		return array_map( array( self::class, 'typed' ), (array) $rows );
	}

	/**
	 * Cast the integer columns; prices and times stay strings as stored.
	 *
	 * @param array<string, mixed> $row A database row.
	 * @return array<string, mixed>
	 */
	private static function typed( array $row ): array {
		foreach ( self::INT_COLUMNS as $column ) {
			$row[ $column ] = (int) $row[ $column ];
		}
		$row['applied_at_gmt'] = null === $row['applied_at_gmt'] ? null : (string) $row['applied_at_gmt'];
		return $row;
	}

	/**
	 * A comma list of placeholders.
	 *
	 * @param int    $count  How many.
	 * @param string $format %d or %s.
	 */
	private static function placeholders( int $count, string $format ): string {
		return implode( ', ', array_fill( 0, $count, $format ) );
	}

	/**
	 * Run a database call without PHP notices or printed errors, e.g. when the table is missing.
	 *
	 * @param callable $call The call.
	 * @return mixed
	 */
	private static function quietly( callable $call ) {
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		try {
			return $call();
		} finally {
			$wpdb->suppress_errors( $previous );
		}
	}
}
