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
 * @param Red_Item|array $item A Red_Item, or a Red_Item::to_json() array (reloaded by id for exact timestamps).
 */
function cowboy_mcp_redirects_shape( $item ): array {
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
    $hit    = $item->get_last_hit();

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
        'last_hit'              => $hit > 0 ? gmdate( 'c', $hit ) : null,
        'query'                 => (string) ( $flags['flag_query'] ?? 'exact' ),
        'case_sensitive'        => ! empty( $flags['flag_case'] ),
        'ignore_trailing_slash' => ! empty( $flags['flag_trailing'] ),
        'warnings'              => [],
    ];
    if ( function_exists( 'cowboy_mcp_redirects_stored_warnings' ) ) {
        $shape['warnings'] = cowboy_mcp_redirects_stored_warnings( $item );
    }
    return $shape;
}
