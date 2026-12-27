<?php
/**
 * Cowboy MCP – DB Checkpoints
 *
 * Pure-PHP, prefix-scoped SQL dumps for opaque operations (wp_cli) and
 * session-level insurance. No mysqldump/shell dependency. Restore imports
 * into temp-prefixed tables and swaps atomically via RENAME TABLE (Task 12).
 */

defined( 'ABSPATH' ) || exit;

class Cowboy_MCP_Checkpoint {

	const TEMP_PREFIX = '_cmcp_restore_';
	const OLD_PREFIX  = '_cmcp_old_';

	/** Longest table name MySQL and MariaDB accept. */
	const MAX_TABLE_NAME = 64;

	/**
	 * Room to leave below MAX_TABLE_NAME for a name a RENAME will grow. InnoDB renames an unnamed
	 * key `<table>_ibfk_N` along with its table, so after `<table>` becomes `_cmcp_old_<table>` the
	 * key `_cmcp_old_<table>_ibfk_N` must still fit. `_ibfk_` (6) + up to 10 digits + one spare = 17.
	 */
	const KEY_NAME_ROOM = 17;

	/** The $wpdb placeholder esc_sql() leaves in place of `%` (found in pre-1.7.1 dumps). */
	const PLACEHOLDER_RE = '/\{[0-9a-f]{64}\}/';

	/**
	 * A foreign key in SHOW CREATE TABLE output (1 = the clause, 2 = its name, 3 = the table it points at).
	 * A string literal and a whole backticked identifier are each skipped first (`(*SKIP)(*FAIL)`), so a
	 * key-like run of text inside a default, a comment or a column name is never matched. Column lists are
	 * read as backticked names, so a column whose name holds a space or a `)` does not throw the match off.
	 */
	const FOREIGN_KEY_RE = "/'(?:[^'\\\\]|\\\\.|'')*+'(*SKIP)(*FAIL)|`(?:[^`]|``)*+`(*SKIP)(*FAIL)|,\s*(CONSTRAINT `((?:[^`]|``)+)` FOREIGN KEY \(\s*`(?:[^`]|``)++`(?:\s*,\s*`(?:[^`]|``)++`)*\s*\) REFERENCES ((?:`(?:[^`]|``)+`\.)?`(?:[^`]|``)+`) \(\s*`(?:[^`]|``)++`(?:\s*,\s*`(?:[^`]|``)++`)*\s*\)(?: ON (?:DELETE|UPDATE) (?:CASCADE|SET NULL|SET DEFAULT|RESTRICT|NO ACTION))*)/s";

	/** Max bytes per generated INSERT statement (~256 KB — far under max_allowed_packet). */
	const MAX_STMT = 262144;

	/** Rows fetched per SELECT while dumping. */
	const CHUNK_ROWS = 500;

	/** Largest prime below 2^52: sums of 52-bit row hashes stay below 2^53 (no float overflow on 64-bit PHP). */
	const FP_PRIME = 4503599627370449;

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'cowboy_mcp_checkpoints';
	}

	public static function init(): void {
		add_action( Cowboy_MCP_Audit_Log::CRON_HOOK, [ __CLASS__, 'cron_prune' ] );
	}

	public static function cron_prune(): void {
		self::prune_excess();
		// pre_restore/pre_repair checkpoints are exempt from the count cap but expire by age.
		$days = (int) ( Cowboy_MCP_Tools::get_settings()['undo_retention_days'] ?? 7 );
		foreach ( self::list_all() as $cp ) {
			if ( in_array( $cp['trigger_type'], [ 'pre_restore', 'pre_repair' ], true )
				&& strtotime( $cp['created'] ) < time() - $days * DAY_IN_SECONDS ) {
				self::delete( (int) $cp['id'] );
			}
		}
	}

	public static function create_table(): void {
		global $wpdb;
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql = "CREATE TABLE IF NOT EXISTS {$table} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			label VARCHAR(255) DEFAULT NULL,
			trigger_type VARCHAR(20) NOT NULL DEFAULT 'manual',
			file VARCHAR(255) NOT NULL,
			size_bytes BIGINT UNSIGNED DEFAULT 0,
			tables_count INT UNSIGNED DEFAULT 0,
			tables LONGTEXT DEFAULT NULL,
			checksums LONGTEXT DEFAULT NULL,
			wp_version VARCHAR(20) DEFAULT NULL,
			PRIMARY KEY  (id),
			KEY idx_created (created)
		) {$charset};";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query( $sql );
	}

	/**
	 * 1.7.1: add the checksums column to installs created before it existed.
	 * Returns true when the column exists afterwards. A failed ALTER (no ALTER
	 * privilege) is not retried for an hour, so it never costs every request.
	 */
	public static function maybe_upgrade_schema(): bool {
		global $wpdb;
		$table = self::table();
		if ( self::has_checksums_column( $table ) ) {
			return true;
		}
		if ( get_transient( 'cowboy_mcp_schema_retry' ) ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN checksums LONGTEXT DEFAULT NULL AFTER tables', $table ) );
		if ( self::has_checksums_column( $table ) ) {
			return true;
		}
		set_transient( 'cowboy_mcp_schema_retry', 1, HOUR_IN_SECONDS );
		return false;
	}

	private static function has_checksums_column( string $table ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,PluginCheck.Security.DirectDB.UnescapedDBParameter
		return null !== $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'checksums' ) );
	}

	/* ── Storage directory (web-denied) ────────────────────── */

	public static function dir(): string|WP_Error {
		$base = wp_upload_dir()['basedir'] ?? '';
		if ( $base === '' ) {
			return new WP_Error( 'checkpoint_failed', 'Uploads directory unavailable.' );
		}
		$dir = $base . '/cowboy-mcp/checkpoints';
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'checkpoint_failed', 'Could not create checkpoint directory.' );
		}
		// Deny web access (Apache 2.2 + 2.4 directives) + directory-listing guard.
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php // Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return $dir;
	}

	/* ── Table selection ───────────────────────────────────── */

	/**
	 * Live tables of this site (multisite: never other sites' or the network-wide ones),
	 * excluding the plugin's own bookkeeping tables.
	 */
	public static function site_tables(): array {
		global $wpdb;
		$tables = Cowboy_MCP_Compat::site_tables();
		$own    = [
			$wpdb->prefix . 'cowboy_mcp_audit_log',
			$wpdb->prefix . 'cowboy_mcp_undo_journal',
			$wpdb->prefix . 'cowboy_mcp_checkpoints',
		];
		return array_values( array_filter( $tables, function ( $t ) use ( $own ) {
			if ( in_array( $t, $own, true ) ) {
				return false;
			}
			// Never dump leftover temp/old tables from a previous restore.
			return ! str_starts_with( $t, self::TEMP_PREFIX ) && ! str_starts_with( $t, self::OLD_PREFIX );
		} ) );
	}

	/* ── Create (dump) ─────────────────────────────────────── */

	public static function create( string $label = '', string $trigger = 'manual' ): array|WP_Error {
		global $wpdb;
		$dir = self::dir();
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$tables = self::site_tables();
		if ( empty( $tables ) ) {
			return new WP_Error( 'checkpoint_failed', 'No site tables found to dump.' );
		}

		$fname = sprintf( 'checkpoint-%s-%s.sql.gz', gmdate( 'Ymd-His' ), strtolower( wp_generate_password( 16, false ) ) );
		$path  = $dir . '/' . $fname;
		$gz    = gzopen( $path, 'wb6' );
		if ( ! $gz ) {
			return new WP_Error( 'checkpoint_failed', 'Could not open checkpoint file for writing.' );
		}

		$counts = [];
		$sums   = [];
		try {
			foreach ( $tables as $t ) {
				$s            = 0;
				$counts[ $t ] = self::dump_table( $gz, $t, $s );
				$sums[ $t ]   = [ 'rows' => $counts[ $t ], 'sum' => $s ];
			}
		} catch ( \Throwable $e ) {
			gzclose( $gz );
			wp_delete_file( $path );
			return new WP_Error( 'checkpoint_failed', 'Dump failed: ' . $e->getMessage() );
		}
		gzclose( $gz );

		$record = [
			'label'        => Cowboy_MCP_Compat::cut_text( $label !== '' ? $label : 'Checkpoint', 255 ),
			'trigger_type' => substr( $trigger, 0, 20 ),
			'file'         => $fname,
			'size_bytes'   => filesize( $path ) ?: 0,
			'tables_count' => count( $tables ),
			'tables'       => wp_json_encode( $counts ),
			'checksums'    => wp_json_encode( $sums ),
			'wp_version'   => get_bloginfo( 'version' ),
		];
		$quiet = $wpdb->suppress_errors( true ); // a missing column is handled below, not printed into the response
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$ok = $wpdb->insert( self::table(), $record );
		$wpdb->suppress_errors( $quiet );
		if ( ! $ok ) {
			// Schema upgrade not applied yet (no checksums column): record it without
			// checksums — such a checkpoint restores through the legacy "rows" path.
			unset( $record['checksums'] );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$ok = $wpdb->insert( self::table(), $record );
		}
		$id = $ok ? (int) $wpdb->insert_id : 0;
		if ( $id <= 0 ) {
			wp_delete_file( $path );
			return new WP_Error( 'checkpoint_failed', 'Could not record the checkpoint: ' . $wpdb->last_error );
		}

		if ( ! in_array( $trigger, [ 'pre_restore', 'pre_repair' ], true ) ) {
			self::prune_excess();
		}

		return [
			'checkpoint_id' => $id,
			'label'         => $label !== '' ? $label : 'Checkpoint',
			'trigger'       => $trigger,
			'size_bytes'    => filesize( $path ) ?: 0,
			'tables_count'  => count( $tables ),
		];
	}

	/**
	 * Dump one table: DROP + single-line CREATE + batched multi-row INSERTs.
	 * esc_sql() escapes \n and \r, so every generated statement is one line —
	 * the restore reader is line-based; remove_placeholder_escape() undoes
	 * esc_sql()'s per-request `%` placeholder (WP >= 4.8.3) — without it every `%`
	 * lands in the dump as `{64 hex}` and survives into the restore request.
	 * Returns the row count.
	 */
	private static function dump_table( $gz, string $table, ?int &$sum = null ): int {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$create = $wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_N );
		if ( ! $create || empty( $create[1] ) ) {
			throw new \RuntimeException( esc_html( "SHOW CREATE TABLE failed for {$table}" ) );
		}
		gzwrite( $gz, "DROP TABLE IF EXISTS `{$table}`;\n" );
		gzwrite( $gz, preg_replace( '/\s*\n\s*/', ' ', $create[1] ) . ";\n" );

		$offset = 0;
		$total  = 0;
		$sum    = 0;
		$cols   = null;
		$bits   = self::bit_columns( $table );
		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` LIMIT %d OFFSET %d", self::CHUNK_ROWS, $offset ), ARRAY_A );
			if ( empty( $rows ) ) {
				break;
			}
			if ( $cols === null ) {
				$cols = '`' . implode( '`,`', array_keys( $rows[0] ) ) . '`';
			}
			$head   = "INSERT INTO `{$table}` ({$cols}) VALUES ";
			$stmt   = '';
			foreach ( $rows as $row ) {
				$sum  = ( $sum + self::row_fp( $row ) ) % self::FP_PRIME;
				$vals = [];
				foreach ( $row as $col => $v ) {
					if ( $v === null ) {
						$vals[] = 'NULL';
					} elseif ( isset( $bits[ $col ] ) ) {
						$vals[] = self::bit_literal( (string) $v );
					} else {
						$vals[] = "'" . $wpdb->remove_placeholder_escape( esc_sql( (string) $v ) ) . "'";
					}
				}
				$tuple = '(' . implode( ',', $vals ) . ')';
				if ( $stmt !== '' && strlen( $head . $stmt . ',' . $tuple ) > self::MAX_STMT ) {
					gzwrite( $gz, $head . $stmt . ";\n" );
					$stmt = '';
				}
				$stmt .= ( $stmt === '' ? '' : ',' ) . $tuple;
			}
			if ( $stmt !== '' ) {
				gzwrite( $gz, $head . $stmt . ";\n" );
			}
			$total  += count( $rows );
			$offset += self::CHUNK_ROWS;
		}
		return $total;
	}

	/** Names of the table's BIT columns (as keys), e.g. Ninja Forms' wp_nf3_* flags. */
	private static function bit_columns( string $table ): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$columns = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`", ARRAY_A );
		$bits    = [];
		foreach ( (array) $columns as $column ) {
			if ( isset( $column['Field'], $column['Type'] ) && str_starts_with( strtolower( (string) $column['Type'] ), 'bit' ) ) {
				$bits[ (string) $column['Field'] ] = true;
			}
		}
		return $bits;
	}

	/**
	 * A BIT value as an SQL literal. Quoted, MySQL/MariaDB read it as bytes: '0' is 0x30 and lands
	 * in a BIT(1) column as 1. mysqli returns BIT as decimal text ("0", "1"), written unquoted; raw
	 * bytes (another driver) become a hex literal.
	 */
	private static function bit_literal( string $v ): string {
		if ( $v !== '' && ctype_digit( $v ) ) {
			return ltrim( $v, '0' ) === '' ? '0' : ltrim( $v, '0' );
		}
		return $v === '' ? '0' : '0x' . bin2hex( $v );
	}

	/** Order-independent row hash over the raw values $wpdb returns (not the SQL). */
	private static function row_fp( array $row ): int {
		$parts = array_map( static fn( $v ) => $v === null ? "\x00N" : (string) $v, array_values( $row ) );
		return (int) hexdec( substr( hash( 'sha256', implode( "\x1f", $parts ) ), 0, 13 ) );
	}

	/** Same chunked SELECT as dump_table(), hashing instead of writing. */
	private static function table_fingerprint( string $table ): array {
		global $wpdb;
		$offset = 0;
		$rows   = 0;
		$sum    = 0;
		while ( true ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$chunk = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `{$table}` LIMIT %d OFFSET %d", self::CHUNK_ROWS, $offset ), ARRAY_A );
			if ( empty( $chunk ) ) {
				break;
			}
			foreach ( $chunk as $row ) {
				$sum = ( $sum + self::row_fp( $row ) ) % self::FP_PRIME;
			}
			$rows   += count( $chunk );
			$offset += self::CHUNK_ROWS;
		}
		return [ 'rows' => $rows, 'sum' => $sum ];
	}

	/** Columns that hold site content worth checking for $wpdb placeholders: full table name => pk + text columns. */
	public static function placeholder_columns(): array {
		global $wpdb;
		return [
			$wpdb->options     => [ 'pk' => 'option_id', 'cols' => [ 'option_value' ] ],
			$wpdb->postmeta    => [ 'pk' => 'meta_id',   'cols' => [ 'meta_value' ] ],
			$wpdb->posts       => [ 'pk' => 'ID',        'cols' => [ 'post_content', 'post_excerpt', 'post_title' ] ],
			$wpdb->termmeta    => [ 'pk' => 'meta_id',   'cols' => [ 'meta_value' ] ],
			$wpdb->usermeta    => [ 'pk' => 'umeta_id',  'cols' => [ 'meta_value' ] ],
			$wpdb->commentmeta => [ 'pk' => 'meta_id',   'cols' => [ 'meta_value' ] ],
		];
	}

	/** Rows (per column) still carrying a $wpdb placeholder in the live content tables. */
	public static function count_placeholders(): int {
		global $wpdb;
		$n = 0;
		foreach ( self::placeholder_columns() as $table => $spec ) {
			foreach ( $spec['cols'] as $col ) {
				// Identifiers are from placeholder_columns() (core tables), never input.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
				$n += (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `{$table}` WHERE `{$col}` REGEXP %s", '[{][0-9a-f]{64}[}]' ) );
			}
		}
		return $n;
	}

	/* ── Restore ───────────────────────────────────────────── */

	/**
	 * Options whose LIVE values survive a restore (bootstrap invariant). The sign-in address
	 * too: a restore must not move the advertised sign-in server (connected apps are bound to
	 * it, and automatic switching never moves it back), nor let an agent move it.
	 */
	private const PRESERVED_OPTIONS = [
		'cowboy_mcp_api_keys',
		'cowboy_mcp_settings',
		'cowboy_mcp_oauth_tokens',
		'cowboy_mcp_oauth_refresh',
		'cowboy_mcp_oauth_clients',
		'cowboy_mcp_client_info',
		'cowboy_mcp_oauth_address',
	];

	public static function restore( int $id, string $actor = 'mcp' ): array|WP_Error {
		global $wpdb;
		$row = self::get( $id );
		if ( ! $row ) {
			return new WP_Error( 'not_found', "Checkpoint #{$id} not found." );
		}
		$dir = self::dir();
		if ( is_wp_error( $dir ) ) {
			return $dir;
		}
		$path = $dir . '/' . $row['file'];
		if ( ! is_file( $path ) ) {
			return new WP_Error( 'checkpoint_failed', 'Checkpoint file is missing on disk.' );
		}
		$tables = array_keys( (array) json_decode( (string) $row['tables'], true ) );
		if ( empty( $tables ) ) {
			return new WP_Error( 'checkpoint_failed', 'Checkpoint has no recorded table list.' );
		}
		// Multisite main-site checkpoints from before 1.7.5 also hold every other site's tables
		// and the network-wide ones. Those are left out of the restore: only this site's come back.
		$skipped = array_values( array_filter( $tables, [ 'Cowboy_MCP_Compat', 'is_foreign_table' ] ) );
		$tables  = array_values( array_diff( $tables, $skipped ) );
		if ( empty( $tables ) ) {
			return new WP_Error( 'checkpoint_failed', 'Checkpoint holds none of this site\'s tables.' );
		}

		// 1. Safety net: checkpoint the CURRENT state first, so the restore is reversible.
		$pre = self::create( "Pre-restore safety checkpoint (before restoring #{$id})", 'pre_restore' );
		if ( is_wp_error( $pre ) ) {
			return new WP_Error( 'checkpoint_failed', 'Could not take the pre-restore checkpoint; aborting. ' . $pre->get_error_message() );
		}

		// 2. Snapshot live credential/settings options (re-applied after the swap).
		$preserved = [];
		foreach ( self::PRESERVED_OPTIONS as $opt ) {
			$preserved[ $opt ] = get_option( $opt, '__cmcp_absent__' );
		}

		// 3. Import into temp-prefixed tables. Only legacy dumps (no checksums) get the
		//    placeholder rewrite; 1.7.1+ dumps import byte-exact so they verify.
		$checksums = json_decode( (string) ( $row['checksums'] ?? '' ), true );
		$method    = is_array( $checksums ) && $checksums ? 'content' : 'rows';
		self::drop_prefixed( self::TEMP_PREFIX );
		$foreign_keys = [];
		$imported     = self::import_as_temp( $path, $tables, 'rows' === $method, $skipped, $foreign_keys );
		if ( is_wp_error( $imported ) ) {
			self::drop_prefixed( self::TEMP_PREFIX );
			return $imported;
		}
		$legacy_rewritten = (int) $imported;

		// 4. Verify row counts against the recorded manifest.
		$expected = array_diff_key( (array) json_decode( (string) $row['tables'], true ), array_flip( $skipped ) );
		foreach ( $expected as $t => $count ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$actual = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . self::work_table( self::TEMP_PREFIX, $t ) . '`' );
			if ( $actual !== (int) $count ) {
				self::drop_prefixed( self::TEMP_PREFIX );
				return new WP_Error( 'checkpoint_failed', "Row-count mismatch on {$t} ({$actual} vs {$count}); originals untouched." );
			}
		}

		// 4b. Content verification (checkpoints from 1.7.1 on): the imported rows must hash
		//     to exactly what was dumped, or the live tables are never touched.
		$total = array_sum( array_map( 'intval', $expected ) );
		if ( 'content' === $method ) {
			foreach ( $tables as $t ) {
				$want = $checksums[ $t ] ?? null;
				$got  = self::table_fingerprint( self::work_table( self::TEMP_PREFIX, $t ) );
				if ( ! is_array( $want ) || $got['rows'] !== (int) ( $want['rows'] ?? -1 ) || $got['sum'] !== (int) ( $want['sum'] ?? -1 ) ) {
					self::drop_prefixed( self::TEMP_PREFIX );
					return new WP_Error( 'checkpoint_verify_failed', "Restored data for {$t} does not match the checkpoint; originals untouched." );
				}
			}
		}

		// 4c. Bootstrap invariant, atomically: the live credential / settings rows go into the
		//     restored options table BEFORE the swap, so there is no moment (a request dying
		//     between swap and step 6) in which the checkpoint's old keys, scopes or
		//     power_mode are live. Step 6 re-applies them again through the options API.
		if ( in_array( $wpdb->options, $tables, true ) ) {
			foreach ( array_keys( $preserved ) as $opt ) {
				// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
				$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', self::work_table( self::TEMP_PREFIX, $wpdb->options ), $opt ) );
				$wpdb->query( $wpdb->prepare( 'INSERT INTO %i (option_name, option_value, autoload) SELECT option_name, option_value, autoload FROM %i WHERE option_name = %s', self::work_table( self::TEMP_PREFIX, $wpdb->options ), $wpdb->options, $opt ) );
				// phpcs:enable
			}
		}

		// Lift the request's limits before the guards and the swap: their information_schema lookups and
		// the key step must not be cut off. Aborting here (a guard failing) still leaves the live tables
		// untouched, so from this point it is safe to ignore a client disconnect. Both are guarded: a host
		// may list either in disable_functions, where calling it unguarded would fatal on PHP 8.
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Squiz.PHP.DiscouragedFunctions.Discouraged -- guarded by function_exists(); a restore must not time out mid-way.
		}

		// 4d. Every foreign key the dump carried must have been recognised and stripped from the temp
		//     tables; the keys go back by name after the swap. If any work table still has one — a name
		//     the pattern missed, or a database that let a duplicate name import — or the check itself
		//     fails, stop now, with the live tables untouched.
		$stray = self::work_tables_have_keys();
		if ( is_wp_error( $stray ) ) {
			self::drop_prefixed( self::TEMP_PREFIX );
			return $stray;
		}

		// 4e. Keys of tables outside the restore that point at a restored one (the swap would leave them
		//     on the old copy). A failed lookup, a key the pattern cannot read, or a child in another
		//     database all abort here, before anything live changes.
		$outside = self::outside_foreign_keys( $tables );
		if ( is_wp_error( $outside ) ) {
			self::drop_prefixed( self::TEMP_PREFIX );
			return $outside;
		}

		// 5. Atomic multi-table swap.
		$live  = self::site_tables();
		$pairs = [];
		foreach ( $tables as $t ) {
			if ( in_array( $t, $live, true ) ) {
				$pairs[] = '`' . $t . '` TO `' . self::work_table( self::OLD_PREFIX, $t ) . '`';
			}
			$pairs[] = '`' . self::work_table( self::TEMP_PREFIX, $t ) . '` TO `' . $t . '`';
		}
		self::drop_prefixed( self::OLD_PREFIX );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$swapped = $wpdb->query( 'RENAME TABLE ' . implode( ', ', $pairs ) );
		if ( $swapped === false ) {
			$err = $wpdb->last_error; // keep it: drop_prefixed() runs its own queries and would clear it
			self::drop_prefixed( self::TEMP_PREFIX );
			return new WP_Error( 'checkpoint_failed', 'RENAME TABLE swap failed; originals untouched. ' . $err );
		}

		$summary = sprintf( '%d tables, %s rows, %s', count( $tables ), number_format( $total ), 'content' === $method ? 'verified' : 'rows checked' );
		$pending = $foreign_keys || $outside; // keys still to put back

		// 6. The swap is done and the restore is committed. Record it in the ledger BEFORE the keys go
		//    back, with their outcome still open, so a request that dies while adding them leaves a trace
		//    that says keys may be missing. Step 7 completes the label once they are settled.
		$journal_id = null;
		if ( class_exists( 'Cowboy_MCP_Rollback' ) ) {
			$journal_id = Cowboy_MCP_Rollback::insert_row( [
				'tool'                => 'wp_restore_checkpoint',
				'action'              => 'update',
				'object_type'         => 'checkpoint',
				'object_id'           => (string) $id,
				'object_label'        => 'Database restore from checkpoint #' . $id . ' — ' . $summary . ( $pending ? ', foreign keys not yet put back' : '' ),
				'key_id'              => $actor,
				'status'              => Cowboy_MCP_Rollback::STATUS_NOT_UNDOABLE,
				'not_undoable_reason' => 'Whole-DB restore. To reverse it, restore pre-restore checkpoint #' . $pre['checkpoint_id'] . '.',
			] );
		}

		// 7. Give the live tables their foreign keys back, flush caches, re-apply the bootstrap options.
		$keys_failed = self::restore_foreign_keys( $foreign_keys, $outside );
		foreach ( self::keys_pointing_at_old() as $dangling ) {
			$keys_failed[] = $dangling; // a key missed everywhere else: removed so it cannot break every write
		}
		$orphans = self::count_outside_orphans( $outside );
		wp_cache_flush();
		foreach ( $preserved as $opt => $val ) {
			if ( '__cmcp_absent__' === $val ) {
				delete_option( $opt );
			} else {
				update_option( $opt, $val );
			}
		}

		if ( $keys_failed ) {
			$summary .= sprintf( ', %d foreign keys could not be put back', count( $keys_failed ) );
		}

		// Complete the ledger label now the keys are settled (so it no longer reads "not yet put back"
		// and names any that failed). If this update does not run — the request died during the keys —
		// the row still says the keys were open, which is the point.
		if ( null !== $journal_id && ( $pending || $keys_failed ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( $wpdb->prefix . 'cowboy_mcp_undo_journal', [ 'object_label' => Cowboy_MCP_Compat::cut_text( 'Database restore from checkpoint #' . $id . ' — ' . $summary, 255 ) ], [ 'id' => $journal_id ] );
		}

		// Scan after the journal row exists: a slow or failing scan must never lose the ledger entry.
		$found = self::count_placeholders();

		$result = [
			'restored'                  => true,
			'checkpoint_id'             => $id,
			'tables_count'              => count( $tables ),
			'pre_restore_checkpoint_id' => (int) $pre['checkpoint_id'],
			'verification'              => [
				'method'                        => $method,
				'tables'                        => count( $tables ),
				'rows'                          => $total,
				'placeholders_found'            => $found,
				'legacy_placeholders_rewritten' => $legacy_rewritten,
			],
			'summary'                   => $summary,
		];
		if ( $keys_failed ) {
			$result['foreign_keys_failed'] = $keys_failed;
		}
		if ( $orphans ) {
			$result['outside_rows_without_a_parent'] = $orphans;
		}
		if ( $skipped ) {
			$result['skipped_tables'] = count( $skipped );
			$result['note']           = 'This checkpoint also holds other network sites\' tables and the network-wide tables (taken before 1.7.5); only this site\'s tables were restored.';
		}
		return $result;
	}

	/**
	 * Stream the dump, rewriting table names to the temp prefix, executing line by line.
	 * Foreign keys are left out of the temp tables and collected in $foreign_keys (table => clauses).
	 */
	private static function import_as_temp( string $path, array $tables, bool $legacy, array $skip, array &$foreign_keys ): int|WP_Error {
		global $wpdb;
		$gz = gzopen( $path, 'rb' );
		if ( ! $gz ) {
			return new WP_Error( 'checkpoint_failed', 'Could not open checkpoint file.' );
		}
		// Longest names first so `wp_posts` never partially rewrites `wp_postsX`.
		usort( $tables, fn( $a, $b ) => strlen( $b ) <=> strlen( $a ) );
		$search  = array_map( fn( $t ) => "`{$t}`", $tables );
		$replace = array_map( fn( $t ) => '`' . self::work_table( self::TEMP_PREFIX, $t ) . '`', $tables );
		$rewritten = 0;
		$temp_map = [];
		foreach ( $tables as $t ) {
			$temp_map[ $t ] = self::work_table( self::TEMP_PREFIX, $t );
		}

		while ( ! gzeof( $gz ) ) {
			// Statements are single-line. Read WITHOUT a length: gzgets() with a length
			// pre-allocates a buffer of that size on every call (64 MB per line made
			// restores fatal at a 128 MB memory_limit on heavier sites). Without one it
			// reads to the next newline and allocates only what the line needs, so an
			// oversized single row (> MAX_STMT) still arrives whole.
			$line = gzgets( $gz );
			if ( $line === false ) {
				break;
			}
			$stmt = trim( $line );
			if ( $stmt === '' ) {
				continue;
			}
			// Statements of a table left out of this restore (see restore()) are not run at all.
			if ( $skip && preg_match( '/^(?:INSERT INTO|DROP TABLE IF EXISTS|CREATE TABLE) `([^`]+)`/', $stmt, $m ) && in_array( $m[1], $skip, true ) ) {
				continue;
			}
			if ( str_starts_with( $stmt, 'INSERT INTO ' ) || str_starts_with( $stmt, 'DROP TABLE IF EXISTS ' ) ) {
				// Data-bearing statements: rewrite only the leading identifier — a
				// backticked table name inside a row VALUE must never be touched.
				// Fail closed on an unmapped identifier: a tampered dump could smuggle
				// an unrecognized table reference that would otherwise execute as-is.
				$unknown = false;
				$stmt = preg_replace_callback(
					'/^(INSERT INTO|DROP TABLE IF EXISTS) `([^`]+)`/',
					function ( $m ) use ( $temp_map, &$unknown ) {
						if ( ! isset( $temp_map[ $m[2] ] ) ) {
							$unknown = true;
							return $m[0];
						}
						return $m[1] . ' `' . $temp_map[ $m[2] ] . '`';
					},
					$stmt
				);
				if ( $unknown ) {
					gzclose( $gz );
					return new WP_Error( 'checkpoint_failed', 'Checkpoint contains an unrecognized table reference; aborting restore (originals untouched).' );
				}
				if ( $legacy && str_starts_with( $stmt, 'INSERT INTO ' ) ) {
					// Dumps written before 1.7.1 carry the dump request's $wpdb placeholder for every %.
					$stmt       = preg_replace( self::PLACEHOLDER_RE, '%', $stmt, -1, $n );
					$rewritten += (int) $n;
				}
			} else {
				// dump_table() writes nothing but DROP / CREATE / INSERT, so anything else is
				// not ours: fail closed rather than execute it (stored content must never
				// become a statement, whatever escaping a db.php drop-in uses).
				if ( ! preg_match( '/^CREATE (?:TABLE|(?:ALGORITHM=\w+ )?(?:DEFINER=\S+ )?(?:SQL SECURITY \w+ )?VIEW) `([^`]+)`/', $stmt, $cm ) || ! isset( $temp_map[ $cm[1] ] ) ) {
					gzclose( $gz );
					return new WP_Error( 'checkpoint_failed', 'Checkpoint contains a statement this plugin never writes; aborting restore (originals untouched).' );
				}
				$found = self::foreign_keys( $stmt );
				if ( $found ) {
					$foreign_keys[ $cm[1] ] = $found;
					$stmt                   = (string) preg_replace( self::FOREIGN_KEY_RE, '', $stmt );
				}
				if ( str_starts_with( $stmt, 'CREATE TABLE ' ) ) {
					// Only the table's own name: a comment may mention another table.
					$stmt = 'CREATE TABLE `' . $temp_map[ $cm[1] ] . substr( $stmt, strlen( 'CREATE TABLE `' . $cm[1] ) );
				} else {
					// Views: whole-statement rewrite, so the tables they read follow the temp prefix too.
					$stmt = str_replace( $search, $replace, $stmt );
				}
			}
			// Generated by our own dump_table(); table names rewritten to temp prefix.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
			if ( $wpdb->query( rtrim( $stmt, ';' ) ) === false ) {
				gzclose( $gz );
				return new WP_Error( 'checkpoint_failed', 'Import failed: ' . $wpdb->last_error );
			}
		}
		gzclose( $gz );
		/**
		 * Fires after a checkpoint is imported into temp tables, before verification.
		 * Test seam; the harness tampers a temp row here.
		 */
		do_action( 'cowboy_mcp_checkpoint_imported' );
		return $rewritten;
	}

	/**
	 * Name of a table's temporary copy during a restore. A name that would not fit (WooCommerce's
	 * longest table on a long table prefix), or that leaves no room for a renamed key suffix, is
	 * hashed; the work prefix stays, so cleanup finds it.
	 */
	private static function work_table( string $prefix, string $table ): string {
		$name = $prefix . $table;
		return strlen( $name ) <= self::MAX_TABLE_NAME - self::KEY_NAME_ROOM ? $name : $prefix . md5( $table );
	}

	/** Foreign keys in a CREATE TABLE statement: name => [ clause, table it points at ]. */
	private static function foreign_keys( string $create ): array {
		preg_match_all( self::FOREIGN_KEY_RE, $create, $m, PREG_SET_ORDER );
		$keys = [];
		foreach ( $m as $k ) {
			$keys[ $k[2] ] = [ $k[1], trim( $k[3], '`' ) ];
		}
		return $keys;
	}

	/** This database's name (cached): what DATABASE() returns, to compare a schema against. */
	private static function current_database(): string {
		global $wpdb;
		static $db = null;
		if ( null === $db ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$db = (string) $wpdb->get_var( 'SELECT DATABASE()' );
		}
		return $db;
	}

	/**
	 * Guard before the swap: the import leaves the temp tables without foreign keys (they go back by
	 * name afterwards). If any still has one — a name FOREIGN_KEY_RE missed, or a database that lets a
	 * duplicate key name import — or the lookup itself fails, return a WP_Error so the restore stops
	 * with the live tables untouched, rather than drop a parent out from under a key that remains.
	 */
	private static function work_tables_have_keys(): bool|WP_Error {
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME LIKE %s', $wpdb->esc_like( self::TEMP_PREFIX ) . '%' ) );
		$err = $wpdb->last_error;
		$wpdb->suppress_errors( $quiet );
		if ( '' !== $err ) {
			return new WP_Error( 'checkpoint_failed', 'Could not check the imported tables for foreign keys; aborting restore (originals untouched).' );
		}
		if ( $rows ) {
			return new WP_Error( 'checkpoint_failed', 'A foreign key in the checkpoint was not recognised; aborting restore so the live tables are left untouched.' );
		}
		return true;
	}

	/**
	 * Foreign keys of tables that are not restored (made after the checkpoint, say) but point at one
	 * that is; the swap would leave them pointing at the old copy, so they are moved after it. The
	 * lookup is by the parent's schema, so it also sees a child in another database — which cannot be
	 * moved safely and aborts the restore. A failed lookup, or a key the pattern cannot read, aborts
	 * too; all of these return before anything live has changed.
	 */
	private static function outside_foreign_keys( array $tables ): array|WP_Error {
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( 'SELECT CONSTRAINT_SCHEMA AS child_schema, TABLE_NAME AS child, REFERENCED_TABLE_NAME AS parent FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE UNIQUE_CONSTRAINT_SCHEMA = DATABASE()', ARRAY_A );
		$err = $wpdb->last_error;
		$wpdb->suppress_errors( $quiet );
		if ( '' !== $err ) {
			return new WP_Error( 'checkpoint_failed', 'Could not read the database\'s foreign keys; aborting restore (originals untouched).' );
		}
		$listed = []; // same-database child => number of its keys into the tables being restored
		foreach ( (array) $rows as $row ) {
			if ( null === $row['parent'] || ! in_array( $row['parent'], $tables, true ) ) {
				continue;
			}
			if ( (string) $row['child_schema'] !== self::current_database() ) {
				return new WP_Error( 'checkpoint_failed', sprintf( 'A table in another database (%s.%s) has a foreign key to a table this checkpoint restores; restore refused so no key is left pointing at a dropped copy.', $row['child_schema'], $row['child'] ) );
			}
			if ( in_array( $row['child'], $tables, true ) ) {
				continue; // a key between two restored tables comes back from the dump
			}
			$listed[ $row['child'] ] = ( $listed[ $row['child'] ] ?? 0 ) + 1;
		}
		$out = [];
		foreach ( $listed as $child => $count ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
			$create = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $child ), ARRAY_N );
			$keys   = array_filter( self::foreign_keys( (string) ( $create[1] ?? '' ) ), fn( $k ) => in_array( $k[1], $tables, true ) );
			if ( count( $keys ) < $count ) {
				return new WP_Error( 'checkpoint_failed', sprintf( 'A foreign key on %s could not be read; aborting restore (originals untouched).', $child ) );
			}
			$out[ $child ] = $keys;
		}
		return $out;
	}

	/**
	 * After the keys are back, any live key still pointing at an `_cmcp_old_` table is one every earlier
	 * guard missed. The old table is gone, so that key refuses every write to its table: drop it and name
	 * it in the result rather than leave the table unusable. Normally finds nothing.
	 */
	private static function keys_pointing_at_old(): array {
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_NAME AS child, CONSTRAINT_NAME AS name FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME LIKE %s', $wpdb->esc_like( self::OLD_PREFIX ) . '%' ), ARRAY_A );
		$wpdb->suppress_errors( $quiet );
		$failed = [];
		foreach ( (array) $rows as $row ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$dropped  = false !== $wpdb->query( "ALTER TABLE `{$row['child']}` DROP FOREIGN KEY `{$row['name']}`" );
			$failed[] = $dropped
				? sprintf( '%s.%s referenced a replaced table and was removed', $row['child'], $row['name'] )
				: sprintf( '%s.%s references a replaced table and could not be removed (%s); that table may refuse writes', $row['child'], $row['name'], $wpdb->last_error );
		}
		return $failed;
	}

	/**
	 * Outside rows that now point at a parent the checkpoint did not have (an outside row added after it).
	 * The key is put back with checks off, so the row stays; this counts them for the result. Best-effort:
	 * any key it cannot resolve is skipped, and it never fails the restore.
	 */
	private static function count_outside_orphans( array $outside ): int {
		global $wpdb;
		if ( ! $outside ) {
			return 0;
		}
		$db    = self::current_database();
		$n     = 0;
		$quiet = $wpdb->suppress_errors( true );
		foreach ( $outside as $child => $keys ) {
			foreach ( array_keys( $keys ) as $name ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$cols = $wpdb->get_results( $wpdb->prepare( 'SELECT COLUMN_NAME AS col, REFERENCED_TABLE_NAME AS parent, REFERENCED_COLUMN_NAME AS pcol FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA = %s AND TABLE_NAME = %s AND CONSTRAINT_NAME = %s AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY ORDINAL_POSITION', $db, $child, $name ), ARRAY_A );
				if ( ! $cols ) {
					continue;
				}
				$parent = $cols[0]['parent'];
				$on     = [];
				$where  = [];
				foreach ( $cols as $c ) {
					$on[]    = 'p.`' . str_replace( '`', '``', $c['pcol'] ) . '` = c.`' . str_replace( '`', '``', $c['col'] ) . '`';
					$where[] = 'c.`' . str_replace( '`', '``', $c['col'] ) . '` IS NOT NULL';
				}
				// Identifiers come from information_schema (not input) and are backtick-escaped; no value is interpolated.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
				$n += (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . str_replace( '`', '``', $child ) . '` c LEFT JOIN `' . str_replace( '`', '``', $parent ) . '` p ON ' . implode( ' AND ', $on ) . ' WHERE ' . implode( ' AND ', $where ) . ' AND p.`' . str_replace( '`', '``', $cols[0]['pcol'] ) . '` IS NULL' );
			}
		}
		$wpdb->suppress_errors( $quiet );
		return $n;
	}

	/**
	 * After the swap: drop the old tables, then give the live ones their foreign keys back. Key names
	 * are unique in a database, so they are free only once the old tables are gone. Keys go back with
	 * checks off: a restored table's rows are the checkpoint's own and already consistent, while an
	 * outside table may hold a row added after the checkpoint whose parent is now gone — that row is
	 * kept (count_outside_orphans() reports it). Returns the keys that could not be added.
	 */
	private static function restore_foreign_keys( array $restored, array $outside ): array {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		foreach ( $outside as $table => $keys ) {
			foreach ( array_keys( $keys ) as $name ) {
				$wpdb->query( "ALTER TABLE `{$table}` DROP FOREIGN KEY `{$name}`" );
			}
		}
		self::drop_prefixed( self::OLD_PREFIX );
		$failed = [];
		$checks = (int) $wpdb->get_var( 'SELECT @@SESSION.foreign_key_checks' );
		$wpdb->query( 'SET SESSION foreign_key_checks = 0' );
		foreach ( $restored + $outside as $table => $keys ) {
			foreach ( $keys as $name => $key ) {
				if ( false === $wpdb->query( "ALTER TABLE `{$table}` ADD {$key[0]}" ) ) {
					$failed[] = "{$table}.{$name}: {$wpdb->last_error}";
				}
			}
		}
		$wpdb->query( 'SET SESSION foreign_key_checks = ' . $checks );
		// phpcs:enable
		return $failed;
	}

	/** Drop all tables carrying one of our work prefixes, whatever foreign keys they have. */
	private static function drop_prefixed( string $prefix ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) );
		if ( ! $tables ) {
			return;
		}
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$checks = (int) $wpdb->get_var( 'SELECT @@SESSION.foreign_key_checks' );
		$wpdb->query( 'SET SESSION foreign_key_checks = 0' );
		// phpcs:enable
		foreach ( $tables as $t ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
			$wpdb->query( "DROP TABLE IF EXISTS `{$t}`" );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query( 'SET SESSION foreign_key_checks = ' . $checks );
	}

	/* ── Listing / deletion / pruning ──────────────────────── */

	public static function list_all(): array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id DESC', self::table() ), ARRAY_A ) ?: [];
		foreach ( $rows as &$r ) {
			unset( $r['file'] ); // never expose storage paths
			$r['verifiable'] = ! empty( $r['checksums'] );
			unset( $r['checksums'] );
			$r['tables'] = json_decode( (string) $r['tables'], true );
		}
		unset( $r );
		return $rows;
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
		return $row ?: null;
	}

	public static function delete( int $id ): bool|WP_Error {
		global $wpdb;
		$row = self::get( $id );
		if ( ! $row ) {
			return new WP_Error( 'not_found', "Checkpoint #{$id} not found." );
		}
		$dir = self::dir();
		if ( ! is_wp_error( $dir ) && ! empty( $row['file'] ) && file_exists( $dir . '/' . $row['file'] ) ) {
			wp_delete_file( $dir . '/' . $row['file'] );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( self::table(), [ 'id' => $id ] );
		return true;
	}

	/**
	 * Enforce checkpoint_max, oldest first, and those somebody made on purpose only when no older automatic one is left;
	 * the newest one stays in any case. pre_restore checkpoints are exempt.
	 */
	public static function prune_excess(): int {
		$max     = max( 1, (int) ( Cowboy_MCP_Tools::get_settings()['checkpoint_max'] ?? 5 ) );
		$rows    = array_filter( self::list_all(), fn( $r ) => ! in_array( $r['trigger_type'], [ 'pre_restore', 'pre_repair' ], true ) );
		$old     = array_reverse( array_slice( $rows, 1 ) ); // list_all is newest-first
		$manual  = static fn( $r ) => 'manual' === $r['trigger_type'];
		$old     = array_merge( array_filter( $old, static fn( $r ) => ! $manual( $r ) ), array_filter( $old, $manual ) );
		$excess  = array_slice( $old, 0, max( 0, count( $rows ) - $max ) );
		$deleted = 0;
		foreach ( $excess as $r ) {
			if ( ! is_wp_error( self::delete( (int) $r['id'] ) ) ) {
				$deleted++;
			}
		}
		return $deleted;
	}

	/* ── wp_cli auto-checkpoint heuristic (used by Task 13) ── */

	/**
	 * Take a checkpoint before a mutating-looking wp_cli command. Fail-open:
	 * a checkpoint failure is audit-logged but never blocks the command.
	 */
	public static function maybe_auto_checkpoint( string $command ): ?int {
		if ( empty( Cowboy_MCP_Tools::get_settings()['auto_checkpoint_wp_cli'] ?? true ) ) {
			return null;
		}
		if ( self::command_is_read_only( $command ) ) {
			return null;
		}
		$result = self::create( 'Before wp_cli: ' . Cowboy_MCP_Compat::cut_text( $command, 180 ), 'auto_wp_cli' );
		if ( is_wp_error( $result ) ) {
			Cowboy_MCP_Auth::log( 'checkpoint_failed', [ 'tool' => 'wp_cli', 'error' => $result->get_error_message() ] );
			return null;
		}
		if ( class_exists( 'Cowboy_MCP_Rollback' ) ) {
			Cowboy_MCP_Rollback::$last_checkpoint_id = (int) $result['checkpoint_id'];
		}
		return (int) $result['checkpoint_id'];
	}

	/** Namespaces of WP-CLI's own commands, whose next word is always a subcommand or one of the groups below, never a free argument. */
	public const CLI_NAMESPACES = [
		'ability', 'block', 'cache', 'cap', 'cli', 'comment', 'config', 'connectors', 'core', 'cron', 'db', 'embed', 'font', 'icon', 'language',
		'maintenance-mode', 'menu', 'network', 'option', 'package', 'plugin', 'post', 'post-type', 'rewrite', 'role', 'sidebar', 'site',
		'site-health', 'super-admin', 'taxonomy', 'term', 'theme', 'transient', 'user', 'widget',
	];

	/** Groups inside those namespaces: the subcommand is one word later. */
	private const CLI_GROUPS = [
		'ability category', 'block binding', 'block pattern', 'block pattern-category', 'block style', 'block synced-pattern', 'block template', 'block type',
		'comment meta', 'cron event', 'cron schedule', 'embed cache', 'embed handler', 'embed provider', 'font collection', 'font face', 'font family',
		'language core', 'language plugin', 'language theme', 'menu item', 'menu location', 'network meta', 'post block', 'post meta', 'post revision', 'post term',
		'site meta', 'site option', 'term meta', 'theme mod', 'user application-password', 'user meta', 'user session', 'user signup', 'user term',
	];

	/**
	 * Whether a WP-CLI command only reads. Judged on the words WP-CLI gets (quotes read, flags aside) and on the exact place of the
	 * subcommand, so that "list" as a search word or inside a title is not one. Whatever is unknown or unclear counts as writing.
	 */
	public static function command_is_read_only( string $command ): bool {
		$t     = Cowboy_MCP_Security::cli_tokens( $command );
		$words = $t['positionals'];
		if ( $t['unterminated'] || preg_grep( '/^--(?:exec|require|ssh|http|config|prompt)(?:=|$)/i', $t['flags'] ) ) {
			return false;
		}
		if ( [] === $words || 'help' === $words[0] || [ 'cache', 'flush' ] === $words ) { // The object cache holds nothing of its own.
			return true;
		}
		if ( 'search-replace' === $words[0] ) {
			return self::command_is_dry_run( $t['flags'] ) && ! preg_grep( '/^--(?:export|log)(?:=|$)/i', $t['flags'] );
		}
		$read = [ 'list', 'get', 'search', 'info', 'count', 'path', 'version', 'status', 'check', 'size', 'exists', 'is-active', 'is-installed', 'verify-checksums' ];
		$at   = in_array( $words[0] . ' ' . ( $words[1] ?? '' ), self::CLI_GROUPS, true ) ? 2 : 1;
		return in_array( $words[0], self::CLI_NAMESPACES, true ) && in_array( $words[ $at ] ?? '', $read, true );
	}

	/** Whether --dry-run is on for certain: written plainly, and nothing else about it, as the last one would win. */
	public static function command_is_dry_run( array $flags ): bool {
		return [ '--dry-run' ] === array_values( array_unique( preg_grep( '/^--(?:no-)?dry-run/i', $flags ) ) );
	}

	/** Auto-checkpoint before a plugin/theme update (setting: auto_checkpoint_updates). Fail-open. */
	public static function maybe_update_checkpoint( string $label ): ?int {
		$s = Cowboy_MCP_Tools::get_settings();
		if ( isset( $s['auto_checkpoint_updates'] ) && empty( $s['auto_checkpoint_updates'] ) ) {
			return null;
		}
		$result = self::create( Cowboy_MCP_Compat::cut_text( $label, 190 ), 'auto_update' );
		if ( is_wp_error( $result ) ) {
			Cowboy_MCP_Auth::log( 'checkpoint_failed', [ 'tool' => 'installer', 'error' => $result->get_error_message() ] );
			return null;
		}
		return (int) $result['checkpoint_id'];
	}
}
