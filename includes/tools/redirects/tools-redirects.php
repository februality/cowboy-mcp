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

/** One redirect's fields: create's items, and the patch wp_redirects_update takes (spec, verbatim). */
$cowboy_mcp_redirects_fields = [
    'source'                => [ 'type' => 'string', 'description' => 'Path to redirect from, e.g. `/old-page`. A full URL on this site is reduced to its path. With `regex: true`, a regular expression without delimiters matched against the path, e.g. `^/blog/(\d+)/(.*)$`' ],
    'target'                => [ 'type' => 'string', 'description' => 'Where to send visitors: a path on this site (`/new-page`) or a full http(s) URL. With regex, `$1`, `$2` insert the captured parts. Leave out for codes 404 and 410' ],
    'code'                  => [ 'type' => 'integer', 'description' => "301 permanent (default), 302 temporary, 307 or 308; or 404 'not found' / 410 'gone' to answer instead of redirecting" ],
    'regex'                 => [ 'type' => 'boolean', 'description' => 'true when source is a regular expression (default false). Regex sources must start with ^ (e.g. ^/old/(.*)$).' ],
    'query'                 => [ 'type' => 'string', 'description' => "How a query string (`?a=b`) is matched: `exact` (only that query), `ignore` (any query, dropped), `pass` (any query, passed on to the target). Default: Redirection's site setting" ],
    'case_sensitive'        => [ 'type' => 'boolean', 'description' => "true: /Page and /page are different. Default: Redirection's site setting" ],
    'ignore_trailing_slash' => [ 'type' => 'boolean', 'description' => "true: /page and /page/ match the same rule. Default: Redirection's site setting" ],
    'title'                 => [ 'type' => 'string', 'description' => 'Note shown in wp-admin, e.g. "Moved during 2026 redesign"' ],
    'group_id'              => [ 'type' => 'integer', 'description' => "Group to put the rule in (writable groups are marked in wp_redirects_list). Default: Redirection's default group" ],
    'enabled'               => [ 'type' => 'boolean', 'description' => 'false saves the rule switched off (default true)' ],
    'example_url'           => [ 'type' => 'string', 'description' => 'Optional, regex rules only: a real path the pattern should catch, e.g. `/blog/2019/hello`. Used to check for loops and for earlier rules that would catch it first' ],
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

        Cowboy_MCP_Tools::tool( 'wp_redirects_get_404s', "[Redirects] List the URLs visitors opened that returned 'not found', from Redirection's 404 log, grouped by URL with hit count, last seen and top referrers. covered_by is the redirect that now handles the URL, if any. Use it to find broken links worth redirecting, then create redirects with wp_redirects_create. Redirection keeps 404s for a limited number of days (shown in logging), so older hits are gone. While personal details are masked, email addresses and phone numbers in URLs and referrers are masked.", [
            'since'          => [ 'type' => 'string', 'description' => 'Dates (YYYY-MM-DD), inclusive, site timezone: first day' ],
            'until'          => [ 'type' => 'string', 'description' => 'Dates (YYYY-MM-DD), inclusive, site timezone: last day' ],
            'search'         => [ 'type' => 'string', 'description' => 'Text to find in the URL' ],
            'uncovered_only' => [ 'type' => 'boolean', 'description' => 'true: only URLs no redirect handles yet' ],
            'page'           => [ 'type' => 'integer', 'description' => 'Page number from 1', 'default' => 1, 'minimum' => 1 ],
            'per_page'       => [ 'type' => 'integer', 'description' => 'Up to 200 per page (default 50)', 'default' => 50, 'minimum' => 1, 'maximum' => 200 ],
        ], [ 'title' => 'List 404 Log' ] + $cowboy_mcp_redirects_ro ),

        Cowboy_MCP_Tools::tool( 'wp_redirects_create', "[Redirects] Create one or more redirects (up to 100 per call). Each sends visitors from a source path to a target, or answers 404 or 410 for removed pages. All items are checked first and nothing is saved if any fails; the error lists each problem. Refused: rules that would catch the home page, login, wp-admin, the REST API or this plugin's sign-in addresses; invalid regex; redirect loops; Apache or Nginx groups. The result warns when an earlier rule already catches the source, since the new rule would then never apply. Use code 302 while testing: browsers remember a 301, so an undo cannot reach visitors who already followed it. Run wp_redirects_check_url on the source first: if Redirection monitors post changes, it may already have added a redirect when a slug changed. Undo with wp_undo_change.", [
            'redirects' => [
                'type'        => 'array',
                'description' => 'List of 1–100 redirects, each with the fields below',
                'minItems'    => 1,
                'maxItems'    => 100,
                'required'    => true,
                'items'       => [
                    'type'       => 'object',
                    'required'   => [ 'source' ],
                    'properties' => $cowboy_mcp_redirects_fields,
                ],
            ],
        ], [
            'title'           => 'Create Redirects',
            'readOnlyHint'    => false,
            'destructiveHint' => false,
            'idempotentHint'  => false,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_redirects_update', '[Redirects] Change an existing redirect. Send only the fields to change; the others keep their stored values. enabled: false switches a rule off without deleting it, and is allowed also for rules that break the checks, unless the same call changes code or the rule is in an Apache or Nginx group. A changed source or target is checked like a new rule. Rules with conditions (match_type other than url: login state, cookie, referrer, user agent and so on) can only be enabled, disabled, retitled or moved to another group here; edit their conditions in wp-admin › Redirection.', [
            'redirect_id' => [ 'type' => 'integer', 'required' => true, 'description' => 'Id of the rule, from wp_redirects_list or wp_redirects_check_url' ],
        ] + $cowboy_mcp_redirects_fields, [
            'title'           => 'Update Redirect',
            'readOnlyHint'    => false,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_redirects_delete', '[Redirects] Delete one redirect. To stop a rule without losing it, use wp_redirects_update with enabled: false instead. Undo with wp_undo_change restores it under the same id.', [
            'redirect_id' => [ 'type' => 'integer', 'required' => true, 'description' => 'Id of the rule, from wp_redirects_list or wp_redirects_check_url' ],
        ], [
            'title'           => 'Delete Redirect',
            'readOnlyHint'    => false,
            'destructiveHint' => true,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),
    ],

    'handlers' => [
        'wp_redirects_list' => function ( array $a ) {
            global $wpdb;
            $bad = Cowboy_MCP_Tools::string_args_error( $a, [ 'search', 'not_hit_since', 'orderby', 'order' ] );
            if ( $bad ) {
                return $bad;
            }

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
            $shape      = static fn( array $row ): array => cowboy_mcp_redirects_shape( new Red_Item( $row ), (string) ( $row['last_access'] ?? '' ) );
            $results    = [];
            $failed     = [];
            $regex_rows = cowboy_mcp_redirects_regex_rows(); // once for every URL and hop
            foreach ( array_values( $urls ) as $url ) {
                $relative = is_string( $url ) ? cowboy_mcp_redirects_relative( $url ) : new WP_Error( 'invalid_params', 'Each URL must be a string, e.g. /old-page.' );
                if ( is_wp_error( $relative ) ) {
                    $failed[]  = $relative->get_error_message();
                    $results[] = [ 'url' => is_scalar( $url ) ? (string) $url : '', 'error' => $relative->get_error_message() ];
                    continue;
                }
                $trace                = cowboy_mcp_redirects_trace( $relative, [], $regex_rows );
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

        // Checked in PRE_DISPATCH (cowboy_mcp_redirects_check_create()), which adds _normalized / _warnings.
        'wp_redirects_create' => static fn( array $a ) => cowboy_mcp_redirects_create( $a ),
        'wp_redirects_update' => static fn( array $a ) => cowboy_mcp_redirects_update( $a ),
        'wp_redirects_delete' => static fn( array $a ) => cowboy_mcp_redirects_delete( $a ),
    ],
];
