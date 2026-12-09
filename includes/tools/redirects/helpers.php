<?php
defined( 'ABSPATH' ) || exit;

/* ================================================================
 *  Redirection (John Godley) helpers — shape, groups, defaults.
 *  Legacy global class names (Red_Item, Red_Group, ...) work in both
 *  of the plugin's loader modes.
 * ================================================================ */

/** Group module ids → type label. Only module 1 (WordPress) is writable by agents. */
function cowboy_mcp_redirects_module_types(): array {
    return [ 1 => 'WordPress', 2 => 'Apache', 3 => 'Nginx' ];
}

/** Path of home_url() without a trailing slash ('' for root installs). */
function cowboy_mcp_redirects_home_path(): string {
    $path = wp_parse_url( home_url(), PHP_URL_PATH );
    return is_string( $path ) ? untrailingslashit( $path ) : '';
}

/** Path of site_url() (where WordPress itself lives) without a trailing slash ('' at the host root). */
function cowboy_mcp_redirects_site_path(): string {
    $path = wp_parse_url( site_url(), PHP_URL_PATH );
    return is_string( $path ) ? untrailingslashit( $path ) : '';
}

/**
 * Seconds the database session clock (MySQL NOW()) is ahead of UTC. Redirection writes last_access with NOW(),
 * so its datetime columns are in DB time: neither site-local nor necessarily UTC. Cached per request.
 */
function cowboy_mcp_redirects_db_offset(): int {
    static $offset = null;
    if ( $offset === null ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed query, no input.
        $offset = (int) $wpdb->get_var( 'SELECT TIMESTAMPDIFF( SECOND, UTC_TIMESTAMP(), NOW() )' );
    }
    return $offset;
}

/** Redirection DB-time datetime string -> ISO 8601 in the site timezone; null for never. */
function cowboy_mcp_redirects_db_time_iso( ?string $db_time ): ?string {
    if ( ! $db_time || $db_time <= '1970-01-01 00:00:00' ) {
        return null;
    }
    $utc = ( new DateTimeImmutable( $db_time, new DateTimeZone( 'UTC' ) ) )->getTimestamp() - cowboy_mcp_redirects_db_offset();
    return ( new DateTimeImmutable( '@' . $utc ) )->setTimezone( wp_timezone() )->format( 'c' );
}

/** Bump Redirection's cache key and drop in-request memos so reads after a write see fresh data. */
function cowboy_mcp_redirects_reset_caches(): void {
    if ( function_exists( 'red_set_options' ) && class_exists( 'Red_Options' ) ) {
        $options = Red_Options::get();
        if ( (int) ( $options['cache_key'] ?? 0 ) > 0 ) {
            red_set_options( [ 'cache_key' => time() ] );
        }
        Red_Options::reset();
    }
    if ( class_exists( 'Red_Group' ) ) {
        foreach ( cowboy_mcp_redirects_group_rows() as $row ) {
            Red_Group::get( (int) $row->id, true );
        }
    }
}

/** Raw group rows with their redirect counts. */
function cowboy_mcp_redirects_group_rows(): array {
    global $wpdb;
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed query on Redirection's own tables.
    $rows = $wpdb->get_results( "SELECT g.id, g.name, g.module_id, g.status, g.position, ( SELECT COUNT(*) FROM {$wpdb->prefix}redirection_items i WHERE i.group_id = g.id ) AS items FROM {$wpdb->prefix}redirection_groups g ORDER BY g.position ASC, g.id ASC" );
    return is_array( $rows ) ? $rows : [];
}

/** Redirection's default group for new rules: last_group_id if enabled and WordPress-type, else the first such group. */
function cowboy_mcp_redirects_default_group(): ?int {
    $last = (int) ( Red_Options::get()['last_group_id'] ?? 0 );
    $first = null;
    foreach ( cowboy_mcp_redirects_group_rows() as $row ) {
        if ( (int) $row->module_id !== 1 || $row->status !== 'enabled' ) {
            continue;
        }
        if ( (int) $row->id === $last ) {
            return $last;
        }
        $first ??= (int) $row->id;
    }
    return $first;
}

/** True when the group exists and sits in the WordPress module (the only one agents may write to). */
function cowboy_mcp_redirects_group_writable( int $group_id ): bool {
    foreach ( cowboy_mcp_redirects_group_rows() as $row ) {
        if ( (int) $row->id === $group_id ) {
            return (int) $row->module_id === 1;
        }
    }
    return false;
}

/** @return array[] Groups summary: id, name, type, enabled, redirects, default, writable. */
function cowboy_mcp_redirects_groups(): array {
    $types   = cowboy_mcp_redirects_module_types();
    $default = cowboy_mcp_redirects_default_group();
    $out     = [];
    foreach ( cowboy_mcp_redirects_group_rows() as $row ) {
        $out[] = [
            'id'        => (int) $row->id,
            'name'      => (string) $row->name,
            'type'      => $types[ (int) $row->module_id ] ?? 'Unknown',
            'enabled'   => $row->status === 'enabled',
            'redirects' => (int) $row->items,
            'default'   => (int) $row->id === $default,
            'writable'  => (int) $row->module_id === 1,
        ];
    }
    return $out;
}

/**
 * Agent-facing redirect shape (see the spec's "Redirect shape").
 *
 * @param Red_Item|array $item A Red_Item, or a Red_Item::to_json() array (reloaded by id).
 * @param string|null    $raw_last_access Raw last_access column (DB time) when the caller has the row; read by id otherwise.
 */
function cowboy_mcp_redirects_shape( $item, ?string $raw_last_access = null ): array {
    if ( is_array( $item ) ) {
        $loaded = Red_Item::get_by_id( (int) ( $item['id'] ?? 0 ) );
        if ( ! $loaded ) {
            return [];
        }
        $item = $loaded;
    }
    $json   = $item->to_json();
    $flags  = $json['match_data']['source'] ?? [];
    $action = $item->get_action_type();
    $data   = $json['action_data'];
    $target = is_array( $data ) ? ( $data['url'] ?? '' ) : (string) ( $data ?? '' );
    $gid    = $item->get_group_id();
    $group  = Red_Group::get( $gid );
    if ( $raw_last_access === null ) {
        global $wpdb;
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $raw_last_access = $wpdb->get_var( $wpdb->prepare( "SELECT last_access FROM {$wpdb->prefix}redirection_items WHERE id = %d", $item->get_id() ) );
    }

    $shape = [
        'id'                    => $item->get_id(),
        'source'                => $item->get_url(),
        'regex'                 => $item->is_regex(),
        'match_type'            => $item->get_match_type(),
        'target'                => $target === '' ? null : $target,
        'code'                  => $item->get_action_code(),
        'action'                => $action === 'url' ? 'redirect' : $action,
        'group'                 => [ 'id' => $gid, 'name' => $group ? $group->get_name() : '' ],
        'enabled'               => $item->is_enabled(),
        'title'                 => $item->get_title(),
        'hits'                  => $item->get_hits(),
        'last_hit'              => cowboy_mcp_redirects_db_time_iso( $raw_last_access ),
        'query'                 => (string) ( $flags['flag_query'] ?? 'exact' ),
        'case_sensitive'        => empty( $flags['flag_case'] ), // flag_case true = ignore case (Red_Source_Flags::is_ignore_case())
        'ignore_trailing_slash' => ! empty( $flags['flag_trailing'] ),
        'warnings'              => cowboy_mcp_redirects_stored_warnings( $item ),
    ];
    return $shape;
}

/**
 * Grouped 404 log (Redirection stores `created` in site-local time).
 * uncovered_only is applied before paging by scanning grouped URLs in chunks of 500.
 */
function cowboy_mcp_redirects_404s( array $args ): array|WP_Error {
    global $wpdb;
    $table  = $wpdb->prefix . 'redirection_404';
    $bounds = Cowboy_MCP_Tools::date_bounds(
        isset( $args['since'] ) ? (string) $args['since'] : null,
        isset( $args['until'] ) ? (string) $args['until'] : null,
        false
    );
    if ( is_wp_error( $bounds ) ) {
        return $bounds;
    }
    $where = [ '1=1' ];
    $vals  = [];
    if ( $bounds[0] !== null ) {
        $where[] = 'created >= %s';
        $vals[]  = $bounds[0];
    }
    if ( $bounds[1] !== null ) {
        $where[] = 'created <= %s';
        $vals[]  = $bounds[1];
    }
    $search = isset( $args['search'] ) ? trim( (string) $args['search'] ) : '';
    if ( $search !== '' ) {
        $where[] = 'url LIKE %s';
        $vals[]  = '%' . $wpdb->esc_like( $search ) . '%';
    }
    $where_sql = implode( ' AND ', $where );
    $per_page  = max( 1, min( 200, (int) ( $args['per_page'] ?? 50 ) ) );
    $page      = max( 1, (int) ( $args['page'] ?? 1 ) );
    $uncovered = ! empty( $args['uncovered_only'] );

    $covered_by = static function ( string $url ): ?int {
        $relative = cowboy_mcp_redirects_relative( $url );
        if ( is_wp_error( $relative ) ) {
            return null;
        }
        $found = cowboy_mcp_redirects_first_match( rawurldecode( $relative ) );
        return $found['match'] ? ( (int) ( $found['match']['id'] ?? 0 ) ?: null ) : null;
    };
    $fetch = static function ( int $offset, int $limit ) use ( $wpdb, $table, $where_sql, $vals ): array {
        $sql  = "SELECT url, COUNT(*) AS hits, MAX(created) AS last_seen FROM {$table} WHERE {$where_sql} GROUP BY url ORDER BY hits DESC, last_seen DESC, url ASC LIMIT %d, %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $vals, [ $offset, $limit ] ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        return is_array( $rows ) ? $rows : [];
    };

    if ( $uncovered ) {
        $kept   = [];
        $offset = 0;
        while ( true ) {
            $chunk = $fetch( $offset, 500 );
            foreach ( $chunk as $row ) {
                if ( $covered_by( (string) $row['url'] ) === null ) {
                    $row['covered_by'] = null;
                    $kept[]            = $row;
                }
            }
            if ( count( $chunk ) < 500 ) {
                break;
            }
            $offset += 500;
        }
        $total = count( $kept );
        $rows  = array_slice( $kept, ( $page - 1 ) * $per_page, $per_page );
    } else {
        $count_sql = "SELECT COUNT(DISTINCT url) FROM {$table} WHERE {$where_sql}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $total     = (int) ( $vals ? $wpdb->get_var( $wpdb->prepare( $count_sql, $vals ) ) : $wpdb->get_var( $count_sql ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $rows      = $fetch( ( $page - 1 ) * $per_page, $per_page );
        foreach ( $rows as &$row ) {
            $row['covered_by'] = $covered_by( (string) $row['url'] );
        }
        unset( $row );
    }

    $referrers = [];
    if ( $rows ) {
        $urls = array_column( $rows, 'url' );
        $in   = implode( ',', array_fill( 0, count( $urls ), '%s' ) );
        $sql  = "SELECT url, referrer, COUNT(*) AS n FROM {$table} WHERE {$where_sql} AND url IN ({$in}) AND referrer IS NOT NULL AND referrer <> '' GROUP BY url, referrer ORDER BY n DESC, referrer ASC"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $refs = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( $vals, $urls ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        foreach ( (array) $refs as $r ) {
            if ( count( $referrers[ $r['url'] ] ?? [] ) < 3 ) {
                $referrers[ $r['url'] ][] = (string) $r['referrer'];
            }
        }
    }

    $tz  = wp_timezone();
    $out = [];
    foreach ( $rows as $row ) {
        $out[] = [
            'url'           => (string) $row['url'],
            'count'         => (int) $row['hits'],
            'last_seen'     => ( new DateTimeImmutable( (string) $row['last_seen'], $tz ) )->format( 'c' ),
            'top_referrers' => $referrers[ $row['url'] ] ?? [],
            'covered_by'    => $row['covered_by'],
        ];
    }

    $expire = (int) ( Red_Options::get()['expire_404'] ?? 7 );
    return [
        'urls'    => $out,
        'total'   => $total,
        'page'    => $page,
        'logging' => [ 'enabled' => $expire >= 0, 'keeps_days' => $expire > 0 ? $expire : null ],
    ];
}

/** Per-item warnings from a check, as the agent sees them: [{item (1-based), messages}], items without warnings left out. */
function cowboy_mcp_redirects_warning_list( array $warnings ): array {
    $out = [];
    foreach ( array_values( $warnings ) as $k => $messages ) {
        if ( $messages ) {
            $out[] = [ 'item' => $k + 1, 'messages' => array_values( $messages ) ];
        }
    }
    return $out;
}

/** A normalised item (cowboy_mcp_redirects_check_create()) in Red_Item::create()'s detail format. */
function cowboy_mcp_redirects_create_detail( array $item ): array {
    return array_diff_key( $item, [ '_changed' => true, '_example_url' => true ] );
}

/**
 * Create the redirects PRE_DISPATCH checked (`_normalized`), all or nothing: when Redirection
 * refuses item k, items 0…k-1 are deleted again and its error is returned. Each created rule gets
 * its own undo journal row; with more than one they share a batch id (the caller's, e.g.
 * wp_batch_execute's, or a new one), so wp_undo_change { batch_id } undoes the whole call.
 */
function cowboy_mcp_redirects_create( array $a ): array|WP_Error {
    $items   = (array) ( $a['_normalized'] ?? [] );
    $created = [];
    global $wpdb;
    foreach ( array_values( $items ) as $k => $item ) {
        $red = Red_Item::create( cowboy_mcp_redirects_create_detail( $item ) );
        if ( is_wp_error( $red ) || ! $red ) {
            // "Unable to get newly added redirect": the insert worked but the re-read did not, so
            // the row exists under $wpdb->insert_id (the last insert, nothing ran in between).
            if ( is_wp_error( $red ) && $red->get_error_message() === 'Unable to get newly added redirect' && (int) $wpdb->insert_id > 0 ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Redirection's own table.
                $wpdb->delete( $wpdb->prefix . 'redirection_items', [ 'id' => (int) $wpdb->insert_id ], [ '%d' ] );
            }
            foreach ( $created as $done ) {
                $done->delete();
            }
            cowboy_mcp_redirects_reset_caches();
            $why = is_wp_error( $red ) ? $red->get_error_message() : 'unknown error';
            return new WP_Error( 'redirect_create_failed', sprintf( 'Nothing was saved: Redirection could not save item %d (%s): %s', $k + 1, (string) $item['url'], $why ) );
        }
        $created[] = $red;
    }
    cowboy_mcp_redirects_reset_caches();

    $prev = Cowboy_MCP_Rollback::$batch_id;
    if ( $prev === null && count( $created ) > 1 ) {
        Cowboy_MCP_Rollback::$batch_id = wp_generate_uuid4();
    }
    $batch      = Cowboy_MCP_Rollback::$batch_id;
    $shapes     = [];
    $change_ids = [];
    $warnings   = array_values( (array) ( $a['_warnings'] ?? [] ) );
    try {
        foreach ( $created as $k => $red ) {
            $id     = (int) $red->get_id();
            $stored = Red_Item::get_by_id( $id );
            if ( $stored ) {
                $shapes[] = cowboy_mcp_redirects_shape( $stored );
            }
            $change = Cowboy_MCP_Rollback::record_create( 'wp_redirects_create', 'redirect_row', (string) $id );
            if ( $change !== null ) {
                $change_ids[] = $change;
            } else {
                $warnings[ $k ]   = (array) ( $warnings[ $k ] ?? [] );
                $warnings[ $k ][] = "Created, but no undo entry was recorded for redirect #{$id}.";
            }
        }
    } finally {
        Cowboy_MCP_Rollback::$batch_id = $prev;
    }
    ksort( $warnings );
    return [
        'created'    => $shapes,
        'warnings'   => cowboy_mcp_redirects_warning_list( $warnings ),
        'change_ids' => $change_ids,
        'batch_id'   => $change_ids ? $batch : null,
    ];
}

/**
 * Dry-run plan for the write tools (call_tool()'s preview, after PRE_DISPATCH passed): what would
 * be stored, its group and the warnings, with nothing written. Null for tools without a plan.
 */
function cowboy_mcp_redirects_dry_run_plan( string $tool, array $a ): ?array {
    if ( $tool !== 'wp_redirects_create' ) {
        return null;
    }
    $placed = [];
    $would  = [];
    foreach ( array_values( (array) ( $a['_normalized'] ?? [] ) ) as $k => $item ) {
        $row          = cowboy_mcp_redirects_item_row( $item, null, $k, $placed );
        unset( $row['_cmcp_item'] );
        $shape        = cowboy_mcp_redirects_shape( new Red_Item( $row ), '' );
        $shape['id']  = null;
        $would[]      = $shape;
    }
    return [
        'resource'     => 'redirects',
        'description'  => sprintf( 'Would create %d redirect%s; nothing was saved.', count( $would ), count( $would ) === 1 ? '' : 's' ),
        'would_create' => $would,
        'warnings'     => cowboy_mcp_redirects_warning_list( (array) ( $a['_warnings'] ?? [] ) ),
    ];
}
