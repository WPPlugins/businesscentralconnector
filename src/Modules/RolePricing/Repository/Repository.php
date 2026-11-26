<?php
/**
 * Base repository for the module's custom tables.
 *
 * @package BusinessCentralConnector
 */

namespace Synfynal\BusinessCentralConnector\Modules\RolePricing\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Shared CRUD plumbing for the five pricing tables.
 *
 * Every write goes through `$wpdb`'s insert/update/delete helpers (which bind
 * their values) and every read through `$wpdb->prepare()` — the module never
 * concatenates a value into SQL. Subclasses map rows to and from the plain data
 * objects in the Data namespace.
 */
abstract class Repository {

	/**
	 * WordPress database handle.
	 *
	 * @var \wpdb
	 */
	protected \wpdb $db;

	/**
	 * Constructor.
	 */
	public function __construct() {
		global $wpdb;

		$this->db = $wpdb;
	}

	/**
	 * Table suffix this repository owns, e.g. "bccentralconnector_price_lists".
	 *
	 * @return string
	 */
	abstract protected function table_suffix(): string;

	/**
	 * Fully-qualified table name.
	 *
	 * @return string
	 */
	public function table(): string {
		return $this->db->prefix . $this->table_suffix();
	}

	/**
	 * Primary key column.
	 *
	 * @return string
	 */
	protected function primary_key(): string {
		return 'id';
	}

	/**
	 * Columns holding money or percentages, normalized on ingest.
	 *
	 * @return string[]
	 */
	protected function amount_columns(): array {
		return array();
	}

	/**
	 * Timestamp columns this table carries.
	 *
	 * @return string[]
	 */
	protected function timestamp_columns(): array {
		return array( 'date_created', 'date_modified' );
	}

	/**
	 * Normalize a submitted amount to a fixed-precision decimal string.
	 *
	 * Called once, at the storage boundary, so the resolution engine never has
	 * to guess how a value was formatted (implementation plan D-7). Null is
	 * preserved — an absent amount is not zero.
	 *
	 * @param mixed $value Raw amount.
	 * @return string|null
	 */
	public static function format_amount( $value ): ?string {
		if ( null === $value || '' === $value ) {
			return null;
		}

		return (string) wc_format_decimal( $value, 4 );
	}

	/**
	 * Apply amount normalization to a row about to be written.
	 *
	 * @param array<string, mixed> $row Row data.
	 * @return array<string, mixed>
	 */
	protected function prepare_row( array $row ): array {
		foreach ( $this->amount_columns() as $column ) {
			if ( array_key_exists( $column, $row ) ) {
				$row[ $column ] = self::format_amount( $row[ $column ] );
			}
		}

		return $row;
	}

	/**
	 * Insert a row, stamping the timestamp columns.
	 *
	 * @param array<string, mixed> $row Row data.
	 * @return bool
	 */
	protected function insert_raw( array $row ): bool {
		$row = $this->prepare_row( $row );
		$now = current_time( 'mysql', true );

		foreach ( $this->timestamp_columns() as $column ) {
			$row[ $column ] = $now;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom module table; $wpdb->insert() binds its values.
		return false !== $this->db->insert( $this->table(), $row );
	}

	/**
	 * Insert a row into an auto-increment table.
	 *
	 * @param array<string, mixed> $row Row data.
	 * @return int Inserted id, or 0 on failure.
	 */
	protected function insert_row( array $row ): int {
		return $this->insert_raw( $row ) ? (int) $this->db->insert_id : 0;
	}

	/**
	 * Update a row by primary key, bumping `date_modified`.
	 *
	 * @param int|string           $key Primary key value.
	 * @param array<string, mixed> $row Row data.
	 * @return bool
	 */
	protected function update_row( $key, array $row ): bool {
		$row = $this->prepare_row( $row );

		unset( $row[ $this->primary_key() ] );
		$row['date_modified'] = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom module table; $wpdb->update() binds its values.
		$updated = $this->db->update( $this->table(), $row, array( $this->primary_key() => $key ) );

		return false !== $updated;
	}

	/**
	 * Delete a row by primary key.
	 *
	 * @param int|string $key Primary key value.
	 * @return bool
	 */
	public function delete( $key ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom module table; $wpdb->delete() binds its values.
		$deleted = $this->db->delete( $this->table(), array( $this->primary_key() => $key ) );

		return (bool) $deleted;
	}

	/**
	 * Fetch a row by primary key.
	 *
	 * @param int|string $key Primary key value.
	 * @return array<string, mixed>|null
	 */
	protected function get_row( $key ): ?array {
		return $this->find_row( array( $this->primary_key() => $key ) );
	}

	/**
	 * Fetch the first row matching an equality filter.
	 *
	 * Column names come from this module's own code, never from a request.
	 *
	 * @param array<string, scalar> $where Column => value pairs, ANDed together.
	 * @return array<string, mixed>|null
	 */
	protected function find_row( array $where ): ?array {
		// An empty filter must match nothing, not the first row in the table:
		// this is the natural-key lookup path, where a false match would hand a
		// push someone else's row (PRC-R-019).
		if ( array() === $where ) {
			return null;
		}

		$rows = $this->find_rows( $where, array( 'limit' => 1 ) );

		return $rows[0] ?? null;
	}

	/**
	 * Columns this repository will sort by.
	 *
	 * An allowlist rather than an escape: an ORDER BY identifier cannot be
	 * bound as a value, so the only safe source for one is a fixed set.
	 *
	 * @return string[]
	 */
	protected function sortable_columns(): array {
		return array( 'id', 'date_created', 'date_modified' );
	}

	/**
	 * Fetch rows matching a filter.
	 *
	 * An array value becomes an `IN (…)` clause, which is what the status
	 * filters need; a scalar becomes an equality test. A `null` value tests for
	 * `IS NULL` — the store-authored case, where the natural key is absent.
	 *
	 * @param array<string, mixed> $where Column => value pairs, ANDed together.
	 * @param array<string, mixed> $args  Optional `limit`, `offset`, `orderby`, `order`, `modified_after`.
	 * @return array<int, array<string, mixed>>
	 */
	protected function find_rows( array $where, array $args = array() ): array {
		list( $clause, $values ) = $this->where_clause( $where, $args );

		$sql = 'SELECT * FROM `' . esc_sql( $this->table() ) . '`' . $clause . $this->order_clause( $args );

		if ( isset( $args['limit'] ) ) {
			$sql     .= ' LIMIT %d OFFSET %d';
			$values[] = max( 1, (int) $args['limit'] );
			$values[] = max( 0, (int) ( $args['offset'] ?? 0 ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Custom module table; identifiers are internal allowlisted, values are bound.
		$rows = $this->db->get_results( array() === $values ? $sql : $this->db->prepare( $sql, $values ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Count rows matching a filter.
	 *
	 * @param array<string, mixed> $where Column => value pairs, ANDed together.
	 * @param array<string, mixed> $args  Optional `modified_after`.
	 * @return int
	 */
	protected function count_rows( array $where = array(), array $args = array() ): int {
		list( $clause, $values ) = $this->where_clause( $where, $args );

		$sql = 'SELECT COUNT(*) FROM `' . esc_sql( $this->table() ) . '`' . $clause;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared -- Custom module table; identifiers are internal, values are bound.
		return (int) $this->db->get_var( array() === $values ? $sql : $this->db->prepare( $sql, $values ) );
	}

	/**
	 * Update every row matching a filter, bumping `date_modified`.
	 *
	 * Zero rows affected is a legitimate outcome, so the database's own `false`
	 * is passed through rather than folded into it — a caller cannot otherwise
	 * tell "nothing matched" from "the write failed".
	 *
	 * @param array<string, scalar> $where Column => value pairs, ANDed together.
	 * @param array<string, mixed>  $row   Columns to set.
	 * @return int|false Rows affected, or false on failure.
	 */
	protected function update_where( array $where, array $row ) {
		$row = $this->prepare_row( $row );

		$row['date_modified'] = current_time( 'mysql', true );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom module table; $wpdb->update() binds its values.
		return $this->db->update( $this->table(), $row, $where );
	}

	/**
	 * Delete every row matching a filter.
	 *
	 * As with {@see self::update_where()}, the database's `false` is passed
	 * through: deleting nothing is not the same as failing to delete.
	 *
	 * @param array<string, scalar> $where Column => value pairs, ANDed together.
	 * @return int|false Rows affected, or false on failure.
	 */
	protected function delete_where( array $where ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom module table; $wpdb->delete() binds its values.
		return $this->db->delete( $this->table(), $where );
	}

	/**
	 * Build a WHERE clause and its bound values.
	 *
	 * @param array<string, mixed> $where Column => value pairs, ANDed together.
	 * @param array<string, mixed> $args  Optional `modified_after`, an inclusive GMT timestamp.
	 * @return array{0: string, 1: array<int, scalar>}
	 */
	private function where_clause( array $where, array $args = array() ): array {
		$conditions = array();
		$values     = array();

		// The delta-read filter every integrator sweeps on (spec §5.1).
		if ( ! empty( $args['modified_after'] ) ) {
			$conditions[] = '`date_modified` >= %s';
			$values[]     = (string) $args['modified_after'];
		}

		if ( array() === $where ) {
			return array() === $conditions
				? array( '', array() )
				: array( ' WHERE ' . implode( ' AND ', $conditions ), $values );
		}

		foreach ( $where as $column => $value ) {
			$column = '`' . esc_sql( $column ) . '`';

			if ( null === $value ) {
				$conditions[] = $column . ' IS NULL';
				continue;
			}

			if ( is_array( $value ) ) {
				if ( array() === $value ) {
					// An empty IN () is not valid SQL and matches nothing anyway.
					return array( ' WHERE 1 = 0', array() );
				}

				$conditions[] = $column . ' IN (' . implode( ', ', array_fill( 0, count( $value ), '%s' ) ) . ')';
				$values       = array_merge( $values, array_values( $value ) );
				continue;
			}

			$conditions[] = $column . ' = %s';
			$values[]     = $value;
		}

		return array( ' WHERE ' . implode( ' AND ', $conditions ), $values );
	}

	/**
	 * Build an ORDER BY clause from allowlisted arguments.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return string
	 */
	private function order_clause( array $args ): string {
		$orderby = (string) ( $args['orderby'] ?? '' );

		if ( ! in_array( $orderby, $this->sortable_columns(), true ) ) {
			$orderby = $this->primary_key();
		}

		$order = 'DESC' === strtoupper( (string) ( $args['order'] ?? '' ) ) ? 'DESC' : 'ASC';

		return ' ORDER BY `' . esc_sql( $orderby ) . '` ' . $order;
	}
}
