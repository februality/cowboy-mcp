<?php
defined( 'ABSPATH' ) || exit;

/* ================================================================
 *  Guard — return empty unless the Redirection plugin is active and
 *  its database is installed.
 * ================================================================ */

if ( ! Cowboy_MCP_Tools::domain_available( __FILE__ ) ) {
    return [ 'tools' => [], 'handlers' => [] ];
}

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/match.php';
require_once __DIR__ . '/checks.php';

$cowboy_mcp_redirects_ro = [
    'readOnlyHint'    => true,
    'destructiveHint' => false,
    'idempotentHint'  => true,
    'openWorldHint'   => false,
];

return [
    'tools'    => [
        Cowboy_MCP_Tools::tool( 'wp_redirects_list', '[Redirects] List the redirect rules of the Redirection plugin: source, target, HTTP code, hits and last hit, plus a summary of redirect groups. Use search to find rules by source, target or title, and not_hit_since to find unused ones. To see what actually happens to a URL (rule order, regex, chains), use wp_redirects_check_url.', [
            'search'        => [ 'type' => 'string', 'description' => 'Text to find in the source, target or title, e.g. `/blog/`' ],
            'group_id'      => [ 'type' => 'integer', 'description' => 'Only rules in this group (ids are in the groups summary)' ],
            'enabled'       => [ 'type' => 'boolean', 'description' => 'true: only active rules; false: only switched-off rules' ],
            'code'          => [ 'type' => 'integer', 'description' => 'Only rules with this HTTP code, e.g. 301 or 410' ],
            'regex'         => [ 'type' => 'boolean', 'description' => 'true: only regular-expression rules; false: only plain ones' ],
            'not_hit_since' => [ 'type' => 'string', 'description' => 'Date (YYYY-MM-DD): only rules with no hit since then, including rules never hit' ],
            'orderby'       => [ 'type' => 'string', 'description' => '`source`, `hits`, `last_hit` (default newest first)', 'enum' => [ 'source', 'hits', 'last_hit' ] ],
            'order'         => [ 'type' => 'string', 'description' => '`asc` or `desc`', 'enum' => [ 'asc', 'desc' ] ],
            'page'          => [ 'type' => 'integer', 'description' => 'Page number from 1', 'default' => 1, 'minimum' => 1 ],
            'per_page'      => [ 'type' => 'integer', 'description' => 'Up to 200 per page (default 50)', 'default' => 50, 'minimum' => 1, 'maximum' => 200 ],
        ], [ 'title' => 'List Redirects' ] + $cowboy_mcp_redirects_ro ),

        Cowboy_MCP_Tools::tool( 'wp_redirects_check_url', '[Redirects] Show what happens when someone opens one or more URLs on this site: which redirect rule matches first (rule order, regex and query handling included), where it leads, and the whole chain to the final URL, flagging loops and protected paths. Read-only: it does not count a hit or write to the log. Use it to answer \'why does this URL go there?\' and to check URLs before and after creating redirects.', [
            'urls' => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'minItems' => 1, 'maxItems' => 50, 'required' => true, 'description' => '1–50 paths or full URLs on this site, e.g. `["/old-page", "https://example.com/shop?id=4"]`' ],
        ], [ 'title' => 'Check Redirect for URL' ] + $cowboy_mcp_redirects_ro ),

        Cowboy_MCP_Tools::tool( 'wp_redirects_get_404s', "[Redirects] List the URLs visitors opened that returned 'not found', from Redirection's 404 log, grouped by URL with hit count, last seen and top referrers. covered_by is the redirect that now handles the URL, if any. Use it to find broken links worth redirecting, then create redirects with wp_redirects_create. Redirection keeps 404s for a limited number of days (shown in logging), so older hits are gone.", [
            'since'          => [ 'type' => 'string', 'description' => 'Dates (YYYY-MM-DD), inclusive, site timezone: first day' ],
            'until'          => [ 'type' => 'string', 'description' => 'Dates (YYYY-MM-DD), inclusive, site timezone: last day' ],
            'search'         => [ 'type' => 'string', 'description' => 'Text to find in the URL' ],
            'uncovered_only' => [ 'type' => 'boolean', 'description' => 'true: only URLs no redirect handles yet' ],
            'page'           => [ 'type' => 'integer', 'description' => 'Page number from 1', 'default' => 1, 'minimum' => 1 ],
            'per_page'       => [ 'type' => 'integer', 'description' => 'Up to 200 per page (default 50)', 'default' => 50, 'minimum' => 1, 'maximum' => 200 ],
        ], [ 'title' => 'List 404 Log' ] + $cowboy_mcp_redirects_ro ),
    ],

    'handlers' => [
        'wp_redirects_list' => function ( array $a ) {
            global $wpdb;

            $where = [];
            $args  = [];

            $search = isset( $a['search'] ) ? trim( (string) $a['search'] ) : '';
            if ( $search !== '' ) {
                $like    = '%' . $wpdb->esc_like( $search ) . '%';
                $where[] = '( url LIKE %s OR action_data LIKE %s OR title LIKE %s )';
                array_push( $args, $like, $like, $like );
            }
            if ( isset( $a['group_id'] ) ) {
                $where[] = 'group_id = %d';
                $args[]  = (int) $a['group_id'];
            }
            if ( isset( $a['enabled'] ) ) {
                $where[] = $a['enabled'] ? "status = 'enabled'" : "status = 'disabled'";
            }
            if ( isset( $a['code'] ) ) {
                $where[] = 'action_code = %d';
                $args[]  = (int) $a['code'];
            }
            if ( isset( $a['regex'] ) ) {
                $where[] = $a['regex'] ? 'regex = 1' : 'regex = 0';
            }
            if ( isset( $a['not_hit_since'] ) && $a['not_hit_since'] !== '' ) {
                $since = (string) $a['not_hit_since'];
                $dt    = DateTime::createFromFormat( '!Y-m-d', $since, wp_timezone() );
                if ( ! $dt || $dt->format( 'Y-m-d' ) !== $since ) {
                    return new WP_Error( 'invalid_params', 'not_hit_since must be a date in YYYY-MM-DD format, e.g. 2026-01-01.' );
                }
                // Site-local midnight -> UTC -> DB time (Redirection writes last_access with NOW()).
                $db_since = gmdate( 'Y-m-d H:i:s', $dt->getTimestamp() + cowboy_mcp_redirects_db_offset() );
                $where[]  = "( last_access < %s OR last_access <= '1970-01-01 00:00:00' )";
                $args[]   = $db_since;
            }

            $order_cols = [ 'source' => 'url', 'hits' => 'last_count', 'last_hit' => 'last_access' ];
            $orderby    = $order_cols[ $a['orderby'] ?? '' ] ?? null;
            $direction  = isset( $a['order'] ) ? ( strtolower( (string) $a['order'] ) === 'asc' ? 'ASC' : 'DESC' ) : ( ( $a['orderby'] ?? '' ) === 'source' ? 'ASC' : 'DESC' );
            $order_sql  = $orderby ? "{$orderby} {$direction}, id DESC" : "id {$direction}";

            $per_page = max( 1, min( 200, (int) ( $a['per_page'] ?? 50 ) ) );
            $page     = max( 1, (int) ( $a['page'] ?? 1 ) );
            $where_sql = $where ? 'WHERE ' . implode( ' AND ', $where ) : '';

            $count_sql = "SELECT COUNT(*) FROM {$wpdb->prefix}redirection_items {$where_sql}";
            // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
            $total = (int) ( $args ? $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) : $wpdb->get_var( $count_sql ) );
            $rows_sql = "SELECT * FROM {$wpdb->prefix}redirection_items {$where_sql} ORDER BY {$order_sql} LIMIT %d, %d";
            $rows     = $wpdb->get_results( $wpdb->prepare( $rows_sql, array_merge( $args, [ ( $page - 1 ) * $per_page, $per_page ] ) ) );
            // phpcs:enable

            $redirects = [];
            foreach ( (array) $rows as $row ) {
                $redirects[] = cowboy_mcp_redirects_shape( new Red_Item( $row ), (string) $row->last_access );
            }

            return [
                'redirects' => $redirects,
                'total'     => $total,
                'page'      => $page,
                'groups'    => cowboy_mcp_redirects_groups(),
            ];
        },

        'wp_redirects_check_url' => function ( array $a ) {
            $urls = $a['urls'] ?? null;
            if ( ! is_array( $urls ) || count( $urls ) < 1 || count( $urls ) > 50 ) {
                return new WP_Error( 'invalid_params', 'urls must be a list of 1 to 50 paths or full URLs on this site, e.g. ["/old-page"].' );
            }
            $shape   = static fn( array $row ): array => cowboy_mcp_redirects_shape( new Red_Item( $row ), (string) ( $row['last_access'] ?? '' ) );
            $results = [];
            $failed  = [];
            foreach ( array_values( $urls ) as $url ) {
                $relative = is_string( $url ) ? cowboy_mcp_redirects_relative( $url ) : new WP_Error( 'invalid_params', 'Each URL must be a string, e.g. /old-page.' );
                if ( is_wp_error( $relative ) ) {
                    $failed[]  = $relative->get_error_message();
                    $results[] = [ 'url' => is_scalar( $url ) ? (string) $url : '', 'error' => $relative->get_error_message() ];
                    continue;
                }
                $trace                = cowboy_mcp_redirects_trace( $relative );
                $trace['url']         = $url;
                $trace['match']       = $trace['match'] ? $shape( $trace['match'] ) : null;
                $trace['conditional'] = array_map( $shape, $trace['conditional'] );
                $results[]            = $trace;
            }
            if ( count( $failed ) === count( $results ) ) {
                return new WP_Error( 'invalid_params', implode( ' ', array_unique( $failed ) ) );
            }
            return [ 'results' => $results ];
        },

        'wp_redirects_get_404s' => static function ( array $a ) {
            $r = cowboy_mcp_redirects_404s( $a );
            return is_wp_error( $r ) ? new WP_Error( 'invalid_params', $r->get_error_message() ) : $r;
        },
    ],
];
