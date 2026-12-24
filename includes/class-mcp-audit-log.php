<?php
/**
 * Cowboy MCP – Audit Log
 *
 * Structured audit logging to a custom DB table with auto-prune via daily cron.
 */

defined( 'ABSPATH' ) || exit;

class Cowboy_MCP_Audit_Log {

	/** @var string Cron hook name for daily cleanup. */
	const CRON_HOOK = 'cowboy_mcp_audit_log_cleanup';

	/** @var string[] Secret substrings; a field whose normalized key contains any is redacted. */
	private const REDACTED_KEY_PARTS = [ 'pass', 'pwd', 'pswd', 'secret', 'token', 'apikey', 'auth', 'bearer', 'nonce', 'salt', 'key', 'jwt', 'cookie', 'dsn', 'webhook' ];

	/** Argument keys that carry the VALUE of a named setting (`{name: …, value: …}`). */
	private const VALUE_FIELDS = [ 'value', 'meta_value', 'option_value', 'new_value' ];

	/** Argument keys that NAME the setting whose value sits beside them. */
	private const NAME_FIELDS = [ 'name', 'option', 'option_name', 'meta_key', 'key', 'field', 'setting' ];

	/**
	 * Get the full table name.
	 */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'cowboy_mcp_audit_log';
	}

	/**
	 * Register the daily cron hook for log pruning.
	 */
	public static function init(): void {
		add_action( self::CRON_HOOK, [ __CLASS__, 'prune' ] );
	}

	/**
	 * Create the audit log table.
	 *
	 * Uses a direct CREATE TABLE IF NOT EXISTS so it works in REST context
	 * without loading wp-admin/includes/upgrade.php (dbDelta). The schema is
	 * fixed; if it ever changes, add an explicit versioned migration here.
	 */
	public static function create_table(): void {
		global $wpdb;

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE IF NOT EXISTS {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			timestamp DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			key_id VARCHAR(12) DEFAULT NULL,
			key_label VARCHAR(255) DEFAULT NULL,
			event VARCHAR(50) NOT NULL,
			tool VARCHAR(100) DEFAULT NULL,
			args TEXT DEFAULT NULL,
			result_status VARCHAR(20) DEFAULT NULL,
			ip VARCHAR(45) DEFAULT NULL,
			session_id VARCHAR(64) DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY idx_timestamp (timestamp),
			KEY idx_key_id (key_id),
			KEY idx_event (event),
			KEY idx_tool (tool)
		) {$charset};";

		// Direct DDL — table name and charset come from trusted $wpdb internals,
		// not user input; the statement is idempotent (IF NOT EXISTS).
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query( $sql );
	}

	/**
	 * Log an event to the audit table.
	 *
	 * @param string $event  Event name (e.g. 'tool_call', 'auth_invalid_key').
	 * @param array  $context Contextual data — supports keys: key_id, key_label, tool, args, result_status, session_id, ip,
	 *                        plus the detail keys in DETAIL_KEYS, which are stored inside args (the gateway's inner tool,
	 *                        an error or exception message) so the Logs tab can show them.
	 */
	public static function log( string $event, array $context = [] ): ?int {
		global $wpdb;

		$args   = $context['args'] ?? null;
		$detail = array_filter( array_intersect_key( $context, array_flip( self::DETAIL_KEYS ) ), static fn( $v ) => is_scalar( $v ) && '' !== (string) $v );
		if ( $detail ) {
			$args = is_array( $args ) ? $args + $detail : ( null === $args ? $detail : $args );
		}
		if ( is_array( $args ) ) {
			$args = self::redact_sensitive( $args );
			$args = wp_json_encode( $args, JSON_UNESCAPED_SLASHES );
		} elseif ( $args !== null ) {
			$args = (string) $args;
		}

		$data = [
			'event'         => substr( $event, 0, 50 ),
			'key_id'        => substr( $context['key_id'] ?? '', 0, 12 ) ?: null,
			'key_label'     => isset( $context['key_label'] ) ? Cowboy_MCP_Compat::cut_text( (string) $context['key_label'], 255 ) : null,
			'tool'          => isset( $context['tool'] ) ? substr( $context['tool'], 0, 100 ) : null,
			'args'          => $args,
			'result_status' => isset( $context['result_status'] ) ? substr( $context['result_status'], 0, 20 ) : null,
			'ip'            => substr( $context['ip'] ?? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) ), 0, 45 ) ?: null,
			'session_id'    => isset( $context['session_id'] ) ? substr( $context['session_id'], 0, 64 ) : null,
		];

		$inserted = $wpdb->insert( self::table(), $data ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery

		// Fallback to error_log if DB insert fails.
		if ( false === $inserted ) {
			$entry = array_merge( [ 'event' => $event, 'timestamp' => gmdate( 'Y-m-d\TH:i:s\Z' ) ], $context );
			error_log( '[COWBOY_MCP] ' . wp_json_encode( $entry, JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			return null;
		}

		return (int) $wpdb->insert_id;
	}

	/** Context keys log() keeps in args: they say which tool a gateway call ran and why a call failed. */
	const DETAIL_KEYS = [ 'inner_tool', 'error', 'exception' ];

	/**
	 * Add detail keys (DETAIL_KEYS only) to an existing row's args, e.g. the error message on the
	 * tool_call row of a call that failed. Redacted like log(); existing keys are kept.
	 */
	public static function add_detail( ?int $id, array $detail ): void {
		global $wpdb;
		$detail = array_filter( array_intersect_key( $detail, array_flip( self::DETAIL_KEYS ) ), static fn( $v ) => is_scalar( $v ) && '' !== (string) $v );
		if ( ! $id || ! $detail ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$raw  = $wpdb->get_var( $wpdb->prepare( 'SELECT args FROM %i WHERE id = %d', self::table(), $id ) );
		$args = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : [];
		if ( ! is_array( $args ) ) {
			$args = [ 'args' => (string) $raw ];
		}
		$args = self::redact_sensitive( $args + $detail );
		$wpdb->update( self::table(), [ 'args' => wp_json_encode( $args, JSON_UNESCAPED_SLASHES ) ], [ 'id' => $id ], [ '%s' ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Stamp the outcome on an existing row. tool_call rows are written before the
	 * handler runs, so the dispatcher reports success / error / exception afterwards.
	 */
	public static function set_result( ?int $id, string $status ): void {
		global $wpdb;
		if ( ! $id ) {
			return;
		}
		$wpdb->update( self::table(), [ 'result_status' => substr( $status, 0, 20 ) ], [ 'id' => $id ], [ '%s' ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
	}

	/**
	 * Query the audit log with filtering and pagination.
	 *
	 * @param array $filters Supported keys: event, tool, key_id, date_from, date_to, per_page, page.
	 * @return array{entries: array, total: int, page: int, per_page: int}
	 */
	public static function query( array $filters = [] ): array {
		global $wpdb;

		$table    = self::table();
		$conditions = [];
		$per_page   = max( 1, min( 200, (int) ( $filters['per_page'] ?? 50 ) ) );
		$page       = max( 1, (int) ( $filters['page'] ?? 1 ) );
		$offset     = ( $page - 1 ) * $per_page;

		if ( ! empty( $filters['event'] ) ) {
			$conditions[] = $wpdb->prepare( 'event = %s', $filters['event'] );
		}
		if ( ! empty( $filters['tool'] ) ) {
			$conditions[] = $wpdb->prepare( 'tool = %s', $filters['tool'] );
		}
		if ( ! empty( $filters['key_id'] ) ) {
			$conditions[] = $wpdb->prepare( 'key_id = %s', $filters['key_id'] );
		}
		if ( ! empty( $filters['date_from'] ) ) {
			$conditions[] = $wpdb->prepare( 'timestamp >= %s', $filters['date_from'] . ' 00:00:00' );
		}
		if ( ! empty( $filters['date_to'] ) ) {
			$conditions[] = $wpdb->prepare( 'timestamp <= %s', $filters['date_to'] . ' 23:59:59' );
		}

		if ( ! empty( $filters['hide_duplicates'] ) ) {
			// The Logs tab's default view. A failed call writes a tool_call row marked error plus a
			// tool_error row; every cowboy_run call also writes the inner tool's own row; Doctor runs
			// write bookkeeping rows. Each stays reachable through the Event / Tool filters.
			if ( empty( $filters['event'] ) ) {
				$conditions[] = $wpdb->prepare( 'event <> %s', 'tool_error' );
				$conditions[] = $wpdb->prepare( 'event NOT LIKE %s', $wpdb->esc_like( 'doctor_' ) . '%' );
			}
			if ( empty( $filters['tool'] ) ) {
				$conditions[] = $wpdb->prepare( 'NOT (tool <=> %s AND result_status <=> %s)', 'cowboy_run', 'success' );
			}
		}
		$where_sql = ! empty( $conditions ) ? 'WHERE ' . implode( ' AND ', $conditions ) : '';

		// Count total.
		$count_sql = $wpdb->prepare( "SELECT COUNT(*) FROM %i", $table ) . " $where_sql";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$total = (int) $wpdb->get_var( $count_sql );

		// Fetch rows.
		$select_sql = $wpdb->prepare( "SELECT * FROM %i", $table ) . " $where_sql " . $wpdb->prepare( "ORDER BY timestamp DESC LIMIT %d OFFSET %d", $per_page, $offset );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$rows = $wpdb->get_results( $select_sql, ARRAY_A );

		// Decode JSON args for each row.
		foreach ( $rows as &$row ) {
			if ( ! empty( $row['args'] ) ) {
				$decoded = json_decode( $row['args'], true );
				if ( json_last_error() === JSON_ERROR_NONE ) {
					$row['args'] = $decoded;
				}
			}
		}

		return [
			'entries'  => $rows ?: [],
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
		];
	}

	/**
	 * Delete log entries older than a given number of days.
	 *
	 * @param int $days Number of days to retain. Default 30.
	 * @return int Number of rows deleted.
	 */
	public static function prune( int $days = 30 ): int {
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			"DELETE FROM %i WHERE timestamp < DATE_SUB(NOW(), INTERVAL %d DAY)",
			$table,
			$days
		) );
		return (int) $wpdb->rows_affected;
	}

	/**
	 * Remove all entries from the audit log.
	 *
	 * @return int Number of rows deleted.
	 */
	public static function clear(): int {
		global $wpdb;
		$table = self::table();
		$wpdb->query( $wpdb->prepare( "TRUNCATE TABLE %i", $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->rows_affected;
	}

	/**
	 * Strip sensitive values from args before logging.
	 */
	public static function redact_sensitive( array $args ): array {
		$named_secret = self::names_secret( $args );
		foreach ( $args as $key => &$value ) {
			// The key is judged before recursing: a secret-named entry hides its whole
			// subtree (`session_tokens => [...]`, `_application_passwords => [...]`).
			if ( self::key_is_sensitive( (string) $key )
				|| ( $named_secret && in_array( $key, self::VALUE_FIELDS, true ) ) ) {
				$value = '[REDACTED]';
			} elseif ( is_array( $value ) ) {
				$value = self::redact_sensitive( $value );
			} elseif ( 'download_url' === $key && is_string( $value ) ) {
				// Chat file links are signed: keep host and path, drop the signature.
				$value = preg_replace( '/[?#].*$/s', '?[REDACTED]', $value );
			} elseif ( is_string( $value ) && str_starts_with( ltrim( $value ), '{' ) && is_array( json_decode( $value, true ) ) ) {
				// An object sent as JSON text (some clients send `file` this way).
				$value = (string) wp_json_encode( self::redact_sensitive( json_decode( $value, true ) ), JSON_UNESCAPED_SLASHES );
			} elseif ( is_string( $value ) && is_serialized( $value ) && null !== ( $shown = self::redact_serialized( $value ) ) ) {
				$value = $shown;
			} elseif ( is_string( $value ) && class_exists( 'Cowboy_MCP_Security' ) ) {
				// Scrub Bearer tokens / raw MCP keys that slip through as free-text values.
				$value = Cowboy_MCP_Security::scrub_secrets( $value );
			}
		}
		return $args;
	}

	/**
	 * A serialized value (post meta, for example) as JSON text without its secrets. Null when it holds none or can't be
	 * read. One with references is not read: it can contain itself. Nor is what is serialized more than ten times over.
	 */
	private static function redact_serialized( string $text ): ?string {
		static $level = 0;
		$data = $level > 9 || preg_match( '/[;{]r:\d+;/i', $text ) ? null : self::without_objects( @unserialize( trim( $text ), [ 'allowed_classes' => false ] ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
		++$level;
		$shown = self::redact_sensitive( [ $data ] )[0]; // In a list, because it can be a string: a value serialized twice.
		--$level;
		if ( $shown === $data ) {
			return null;
		}
		return is_string( $shown ) ? $shown : (string) wp_json_encode( $shown, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR );
	}

	/** Objects as arrays, at any depth. A private property is called "\0Class\0name". */
	private static function without_objects( mixed $value ): mixed {
		if ( is_object( $value ) ) {
			$value = (array) $value;
			$value = array_combine( preg_replace( '/^\0.*\0/s', '', array_keys( $value ) ), $value );
		}
		return is_array( $value ) ? array_map( [ __CLASS__, 'without_objects' ], $value ) : $value;
	}

	/** Whether an argument map names a secret setting (`{name: "smtp_password", value: …}`). */
	private static function names_secret( array $args ): bool {
		foreach ( self::NAME_FIELDS as $field ) {
			$name = $args[ $field ] ?? null;
			if ( ! is_string( $name ) || '' === $name ) {
				continue;
			}
			if ( self::key_is_sensitive( $name )
				|| ( class_exists( 'Cowboy_MCP_Security' ) && Cowboy_MCP_Security::is_secret_bearing_option( $name ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a logged arg key looks like it carries a secret (camelCase-safe).
	 */
	private static function key_is_sensitive( string $key ): bool {
		$norm = preg_replace( '/[^a-z]/', '', strtolower( $key ) ); // apiKey -> apikey, access_token -> accesstoken
		// Names that only look like it: post/comment author fields, SEO keywords, and the
		// meta/option key a `{key, value}` pair names (its value is judged by names_secret()).
		$norm = str_replace( [ 'author', 'keyword', 'metakey', 'optionkey', 'metakeys' ], '', (string) $norm );
		if ( 'key' === $norm || 'keys' === $norm ) {
			return false;
		}
		foreach ( self::REDACTED_KEY_PARTS as $part ) {
			if ( $norm !== '' && str_contains( $norm, $part ) ) {
				return true;
			}
		}
		return false;
	}
}
