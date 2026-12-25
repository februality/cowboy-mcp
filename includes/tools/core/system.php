<?php
defined( 'ABSPATH' ) || exit;

/**
 * Validate and normalize the arguments before either execution or a central
 * preview (the previews run outside the handler's try/catch). A digit-only
 * post_id string becomes an int; anything else that is not a positive integer
 * is rejected, so a bad id never falls through to a site-wide replace.
 */
function cowboy_mcp_search_replace_normalize_args( array $args ): array|WP_Error {
    foreach ( [ 'search', 'replace' ] as $key ) {
        if ( ! array_key_exists( $key, $args ) ) {
            continue;
        }
        if ( ! is_string( $args[ $key ] ) && ! is_int( $args[ $key ] ) && ! is_float( $args[ $key ] ) ) {
            return new WP_Error( 'invalid_params', "{$key} must be a string.", [ 'code' => -32602 ] );
        }
        $args[ $key ] = (string) $args[ $key ];
    }
    // The replacement lands in post_content with no kses pass (SQL REPLACE()), so it
    // may not carry script-capable markup the search text did not already hold. The
    // handler also judges every affected row (a split handler can be assembled from
    // innocent-looking halves).
    if ( isset( $args['search'], $args['replace'] ) && empty( $args['allow_unfiltered_html'] )
        && Cowboy_MCP_Security::script_capable_count( $args['replace'] ) > Cowboy_MCP_Security::script_capable_count( $args['search'] ) ) {
        return new WP_Error( 'unfiltered_html_blocked', 'The replacement adds script-capable markup (a script/iframe/style tag, an inline event handler or a javascript: URL). Pass allow_unfiltered_html: true to permit it.' );
    }
    if ( array_key_exists( 'post_id', $args ) ) {
        $id = $args['post_id'];
        if ( is_string( $id ) && $id !== '' && ctype_digit( $id ) ) {
            $id = (int) $id;
        }
        if ( ! is_int( $id ) || $id <= 0 ) {
            return new WP_Error( 'invalid_params', 'post_id must be a positive integer.', [ 'code' => -32602 ] );
        }
        $args['post_id'] = $id;
    }
    return $args;
}

/**
 * Whether replacing $search with $replace in $old adds script-capable markup. Only
 * a window around each occurrence is compared (the text outside every window is
 * identical before and after), so a site-wide replace over thousands of long posts
 * costs a few hundred bytes per occurrence, not two scans of every post.
 */
function cowboy_mcp_search_replace_adds_markup( string $old, string $search, string $replace ): bool {
    if ( '' === $search ) {
        return false;
    }
    $pad    = 256;
    $new    = str_replace( $search, $replace, $old );
    $delta  = strlen( $replace ) - strlen( $search );
    $offset = 0;
    for ( $i = 0; false !== ( $p = strpos( $old, $search, $offset ) ); $i++ ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.FoundInWhileCondition
        $np    = $p + $i * $delta;
        $o     = substr( $old, max( 0, $p - $pad ), min( $p, $pad ) + strlen( $search ) + $pad );
        $n     = substr( $new, max( 0, $np - $pad ), min( $np, $pad ) + strlen( $replace ) + $pad );
        if ( Cowboy_MCP_Security::script_capable_count( $n ) > Cowboy_MCP_Security::script_capable_count( $o ) ) {
            return true;
        }
        $offset = $p + strlen( $search );
    }
    return false;
}

/** WHERE clause shared by the handler and the dry-run preview. */
function cowboy_mcp_search_replace_where( array $a ): string {
    global $wpdb;
    $type       = $a['post_type'] ?? 'any';
    $conditions = [ $wpdb->prepare( 'post_content LIKE %s', '%' . $wpdb->esc_like( $a['search'] ) . '%' ) ];
    if ( $type !== 'any' ) {
        $conditions[] = $wpdb->prepare( 'post_type = %s', $type );
    }
    if ( array_key_exists( 'post_id', $a ) ) {
        $conditions[] = $wpdb->prepare( 'ID = %d', $a['post_id'] );
    }
    // A site-wide replace leaves sent emails and (masking on) form submissions alone: their old content
    // would otherwise reach the change journal, which wp_list_changes previews.
    $gated = Cowboy_MCP_Privacy::gated_post_types();
    $in    = implode( ',', array_fill( 0, count( $gated ), '%s' ) );
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- $in is a run of %s placeholders, one per type.
    $conditions[] = $wpdb->prepare( "post_type NOT IN ({$in})", ...$gated );
    return 'WHERE ' . implode( ' AND ', $conditions );
}

/**
 * Dry-run plan for a post_id-scoped search-replace: read the target row only —
 * no updates, cache invalidation or rollback capture.
 */
function cowboy_mcp_search_replace_plan( array $a ): array {
    global $wpdb;
    $select_sql = $wpdb->prepare( 'SELECT post_content FROM %i', $wpdb->posts ) . ' ' . cowboy_mcp_search_replace_where( $a );
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
    $content = $wpdb->get_var( $select_sql );
    return [
        'post_id'             => $a['post_id'],
        'matched_posts'       => $content !== null ? 1 : 0,
        // LIKE follows the column collation; REPLACE() is case-sensitive, so count
        // what REPLACE() would actually change. An empty search changes nothing.
        'matched_occurrences' => $content !== null && $a['search'] !== '' ? substr_count( $content, $a['search'] ) : 0,
    ];
}

return [
    'tools' => [
        Cowboy_MCP_Tools::tool( 'wp_site_info', '[System] Get comprehensive site information: WP version, active theme/plugins, PHP info, permalink structure, etc.', [], [ 'title' => 'Site Info', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ], [
            'type' => 'object',
            'properties' => [
                'name'               => [ 'type' => 'string' ],
                'description'        => [ 'type' => 'string' ],
                'url'                => [ 'type' => 'string' ],
                'admin_url'          => [ 'type' => 'string' ],
                'wp_version'         => [ 'type' => 'string' ],
                'php_version'        => [ 'type' => 'string' ],
                'mysql_version'      => [ 'type' => 'string' ],
                'multisite'          => [ 'type' => 'boolean' ],
                'permalink_structure'=> [ 'type' => 'string' ],
                'timezone'           => [ 'type' => 'string' ],
                'language'           => [ 'type' => 'string' ],
                'active_theme'       => [ 'type' => 'object', 'properties' => [
                    'name' => [ 'type' => 'string' ], 'slug' => [ 'type' => 'string' ],
                    'version' => [ 'type' => 'string' ], 'parent' => [ 'type' => 'string' ],
                ] ],
                'active_plugins'     => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
                'post_types'         => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
                'taxonomies'         => [ 'type' => 'array', 'items' => [ 'type' => 'string' ] ],
                'uploads_dir'        => [ 'type' => 'string' ],
                'uploads_url'        => [ 'type' => 'string' ],
                'debug_mode'         => [ 'type' => 'boolean' ],
                'memory_limit'       => [ 'type' => 'string' ],
                'max_upload_size'    => [ 'type' => 'string' ],
                'cowboy_mcp'         => [ 'type' => [ 'object', 'null' ], 'properties' => [
                    'safe_mode' => [ 'type' => 'boolean' ], 'power_mode' => [ 'type' => 'boolean' ],
                    'undo_journal' => [ 'type' => 'boolean' ], 'dry_run_default' => [ 'type' => 'boolean' ],
                    'mask_personal_data' => [ 'type' => 'boolean' ],
                    'access_level' => [ 'type' => 'string', 'description' => 'The calling connection\'s level. Absent for a credential with no connection row, such as a personal key.' ],
                ] ],
            ],
        ]),

        Cowboy_MCP_Tools::tool( 'wp_server_hints', '[System] Get where this site runs on the server: WordPress folder, server hostname and address, and the PHP user. Read-only. Used to pre-fill server access forms.', [], [ 'title' => 'Server Hints', 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ], [
            'type' => 'object',
            'properties' => [
                'wp_path'     => [ 'type' => 'string', 'description' => 'WordPress folder on the server (ABSPATH, no trailing slash)' ],
                'hostname'    => [ 'type' => [ 'string', 'null' ], 'description' => 'Server hostname' ],
                'server_addr' => [ 'type' => [ 'string', 'null' ], 'description' => 'Address the web server answered on' ],
                'php_user'    => [ 'type' => [ 'string', 'null' ], 'description' => 'OS user PHP runs as' ],
            ],
        ]),

        Cowboy_MCP_Tools::tool( 'wp_cli', '[System] Execute a WP-CLI command on the server. Blocked commands: db drop, db clean, db reset, db import, db export, db dump, site empty, core download, eval, eval-file, config set, config create, config add, config update, config edit, shell, package install. In safe mode every command, reads included, needs confirm: true. When auto-checkpointing is enabled, a DB checkpoint is taken automatically before mutating commands (response includes checkpoint_id); read commands (list/get/search/info/...) skip it.', [
            'command' => [ 'type' => 'string', 'description' => 'WP-CLI command without "wp" prefix (e.g. "cache flush", "rewrite flush", "plugin list")', 'required' => true ],
        ], [ 'title' => 'WP-CLI Command', 'readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false ], [
            'type' => 'object',
            'properties' => [
                'command' => [ 'type' => 'string', 'description' => 'The full command that was executed' ],
                'output'  => [ 'type' => 'string', 'description' => 'Command output' ],
            ],
        ]),

        Cowboy_MCP_Tools::tool( 'wp_search_replace', '[System] Search and replace text across post content in the database. Updates in batches to avoid locking.', [
            'search'    => [ 'type' => 'string',  'description' => 'Text to search for', 'required' => true ],
            'replace'   => [ 'type' => 'string',  'description' => 'Replacement text', 'required' => true ],
            'post_type' => [ 'type' => 'string',  'description' => 'Limit to post type', 'default' => 'any' ],
            'post_id'   => [ 'type' => 'integer', 'description' => 'Limit to a single post or page ID (combined with post_type when supplied)', 'minimum' => 1 ],
            'dry_run'   => [ 'type' => 'boolean', 'description' => 'Preview without making changes. Left out, the call previews unless confirm: true is sent; dry_run: false runs it.' ],
            'limit'     => [ 'type' => 'integer', 'description' => 'Max posts to update per call (default 1000)', 'default' => 1000 ],
            'allow_unfiltered_html' => [ 'type' => 'boolean', 'description' => 'Permit a replacement that adds script-capable markup (script/iframe/style tags, inline event handlers, javascript: URLs) to post content. Off by default: that markup runs for every visitor and admin who views the post.', 'default' => false ],
        ], [ 'title' => 'Search and Replace', 'readOnlyHint' => false, 'destructiveHint' => true, 'idempotentHint' => false, 'openWorldHint' => false ]),

    ],
    'handlers' => [
        'wp_site_info' => function ( array $a = [] ): array {
            $theme     = wp_get_theme();
            $languages = Cowboy_MCP_Polylang::site();

            return [
                'name'               => get_bloginfo( 'name' ),
                'description'        => get_bloginfo( 'description' ),
                'url'                => home_url(),
                'admin_url'          => admin_url(),
                'wp_version'         => get_bloginfo( 'version' ),
                'php_version'        => phpversion(),
                'mysql_version'      => $GLOBALS['wpdb']->db_version(),
                'multisite'          => is_multisite(),
                'permalink_structure'=> get_option( 'permalink_structure' ),
                'timezone'           => wp_timezone_string(),
                'language'           => get_locale(),
            ] + ( $languages ? [ 'multilingual' => $languages ] : [] ) + [
                'active_theme'       => [
                    'name'    => $theme->get( 'Name' ),
                    'slug'    => $theme->get_stylesheet(),
                    'version' => $theme->get( 'Version' ),
                    'parent'  => $theme->parent() ? $theme->parent()->get_stylesheet() : null,
                ],
                'active_plugins'     => array_values( get_option( 'active_plugins', [] ) ),
                'post_types'         => array_keys( get_post_types( [ 'public' => true ] ) ),
                'taxonomies'         => array_keys( get_taxonomies( [ 'public' => true ] ) ),
                'uploads_dir'        => wp_upload_dir()['basedir'],
                'uploads_url'        => wp_upload_dir()['baseurl'],
                'debug_mode'         => defined( 'WP_DEBUG' ) && WP_DEBUG,
                'memory_limit'       => WP_MEMORY_LIMIT,
                'max_upload_size'    => size_format( wp_max_upload_size() ),
                // Guarded: right after a WP-CLI update the web server can briefly run the old loader, which does
                // not load mcp-settings.php yet (seen 2026-11-28, ~3 s of fatals).
                'cowboy_mcp'         => function_exists( 'cowboy_mcp_guardrails' ) ? cowboy_mcp_guardrails() : null,
            ];
        },

        'wp_server_hints' => function ( array $a = [] ): array {
            $hostname = gethostname();

            $php_user = null;
            if ( function_exists( 'posix_geteuid' ) && function_exists( 'posix_getpwuid' ) ) {
                $pw = posix_getpwuid( posix_geteuid() );
                if ( is_array( $pw ) && isset( $pw['name'] ) && is_string( $pw['name'] ) && '' !== $pw['name'] ) {
                    $php_user = $pw['name'];
                }
            }

            $addr = isset( $_SERVER['SERVER_ADDR'] ) && is_string( $_SERVER['SERVER_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_ADDR'] ) ) : '';

            return [
                'wp_path'     => untrailingslashit( ABSPATH ),
                'hostname'    => is_string( $hostname ) && '' !== $hostname ? $hostname : null,
                'server_addr' => '' !== $addr ? $addr : null,
                'php_user'    => $php_user,
            ];
        },

        'wp_cli' => function ( array $a ) {
            // Check if WP-CLI is available.
            $wp_cli = shell_exec( 'which wp 2>/dev/null' );
            if ( empty( $wp_cli ) ) {
                return new WP_Error( 'wp_cli_missing', 'WP-CLI is not installed on this server.' );
            }

            $command  = $a['command'] ?? '';
            $settings = Cowboy_MCP_Tools::get_settings();

            // All wp_cli safety gates (global flags, the always-blocked subcommand list,
            // the cowboy_mcp_ option-write guard, the db query|search SQL blocklist, and
            // the safe-mode allowlist) are evaluated in Cowboy_MCP_Security::wp_cli_gate().
            // They match against a tokenized argv-style word sequence rather than the raw
            // string, and the command that runs is rebuilt from those same tokens
            // (cli_shell_command()), so quoting cannot make the shell read it differently
            // (e.g. `option update 'cowboy_mcp_settings' x` is the unquoted form to both).
            // See cli_tokens()/wp_cli_gate() for the full rationale.
            $gate = Cowboy_MCP_Security::wp_cli_gate(
                $command,
                Cowboy_MCP_Security::power_mode_enabled(),
                ! empty( $settings['safe_mode'] ),
                ! empty( $a['confirm'] )
            );
            if ( null !== $gate['code'] ) {
                $error_data = 'confirmation_required' === $gate['code']
                    ? [ 'suggestion' => 'Safe commands include: cache, cron, db query, export, help, plugin list, post list, theme list, etc.' ]
                    : [];
                return new WP_Error( $gate['code'], $gate['message'], $error_data );
            }

            // Auto-checkpoint before mutating-looking commands (fail-open).
            // INVARIANT: no error/early-return path may exist between this call and the
            // handler's final return — commit() must run for this call so it clears
            // Cowboy_MCP_Rollback::$last_checkpoint_id; a post-checkpoint early return
            // would leak the id into a later call's journal row within the same request.
            $checkpoint_id = class_exists( 'Cowboy_MCP_Checkpoint' )
                ? Cowboy_MCP_Checkpoint::maybe_auto_checkpoint( $command )
                : null;

            // Run the words the gate judged, each escapeshellarg()'d (never the raw
            // string through escapeshellcmd(), which /bin/sh then re-parses
            // differently). In Power mode the caller may pass their own --path.
            $full   = Cowboy_MCP_Security::cli_shell_command( $command, Cowboy_MCP_Compat::wp_root() );
            $output = shell_exec( $full );

            $response = [
                'command' => 'wp ' . $command,
                'output'  => Cowboy_MCP_Security::scrub_cli_output( (string) ( $output ?: '(no output)' ) ),
            ];
            if ( $checkpoint_id !== null ) {
                $response['checkpoint_id']   = $checkpoint_id;
                $response['checkpoint_note'] = 'A DB checkpoint was taken before this command. Restore with wp_restore_checkpoint if it went wrong.';
            }
            return $response;
        },

        'wp_search_replace' => function ( array $a ) {
            global $wpdb;

            $a = cowboy_mcp_search_replace_normalize_args( $a );
            if ( is_wp_error( $a ) ) {
                return $a;
            }

            $search  = $a['search'];
            $replace = $a['replace'];
            // Left out, dry_run previews unless the caller confirmed (safe mode's "resend with confirm: true").
            $dry_run = (bool) ( $a['dry_run'] ?? empty( $a['confirm'] ) );

            $where_sql = cowboy_mcp_search_replace_where( $a );

            // Scoped calls report the same occurrence count as the preview, read
            // before any update so an executed call says what it replaced.
            $plan = array_key_exists( 'post_id', $a ) ? cowboy_mcp_search_replace_plan( $a ) : null;

            $count_sql = $wpdb->prepare( "SELECT COUNT(*) FROM %i", $wpdb->posts ) . " $where_sql";
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
            $count = (int) $wpdb->get_var( $count_sql );
            $limit = min( max( (int) ( $a['limit'] ?? 1000 ), 1 ), 10000 );

            $updated = 0;
            if ( ! $dry_run && $count > 0 ) {
                // Capture the affected rows first (row-level undo), then update those
                // exact IDs in batches. LIMIT applies to the capture query.
                $select_sql = $wpdb->prepare( "SELECT ID, post_content FROM %i", $wpdb->posts )
                    . " $where_sql " . $wpdb->prepare( "ORDER BY ID LIMIT %d", $limit );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
                $targets = $wpdb->get_results( $select_sql, ARRAY_A ) ?: [];

                // REPLACE() is case-sensitive and non-overlapping, like str_replace() / strpos().
                // On an Oxygen Classic site no replacement may leave one of Oxygen's elements in a text, whatever was allowed.
                if ( function_exists( 'cowboy_mcp_oxygen_content_guard' ) ) {
                    foreach ( $targets as $t ) {
                        $new = str_replace( $search, $replace, (string) $t['post_content'] );
                        $why = $new === $t['post_content'] ? null : cowboy_mcp_oxygen_content_guard( $new, cowboy_mcp_oxygen_known_data( (string) $t['post_content'] ) );
                        if ( null !== $why ) {
                            return new WP_Error( 'unsafe_oxygen_content', "Post #{$t['ID']} was refused: {$why}. Nothing was changed." );
                        }
                    }
                }
                if ( empty( $a['allow_unfiltered_html'] ) ) {
                    foreach ( $targets as $t ) {
                        if ( cowboy_mcp_search_replace_adds_markup( (string) $t['post_content'], $search, $replace ) ) {
                            return new WP_Error( 'unfiltered_html_blocked', "Replacing in post #{$t['ID']} would add script-capable markup to it. Nothing was changed. Pass allow_unfiltered_html: true to permit it." );
                        }
                    }
                }

                foreach ( array_chunk( array_column( $targets, 'ID' ), 500 ) as $chunk ) {
                    $ids_sql    = implode( ',', array_map( 'intval', $chunk ) );
                    $update_sql = $wpdb->prepare(
                        "UPDATE %i SET post_content = REPLACE(post_content, %s, %s)",
                        $wpdb->posts, $search, $replace
                    ) . " WHERE ID IN ({$ids_sql})";
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
                    $rows = $wpdb->query( $update_sql );
                    if ( $rows === false ) break;
                    $updated += $rows;
                }
                foreach ( array_column( $targets, 'ID' ) as $pid ) {
                    clean_post_cache( (int) $pid );
                }

                if ( class_exists( 'Cowboy_MCP_Rollback' ) ) {
                    // Re-read actual post-update content so the journal reflects reality,
                    // not a predicted str_replace() — a broken chunk loop must not lie
                    // about rows it never reached.
                    $target_ids = array_map( 'intval', array_column( $targets, 'ID' ) );
                    $after_map  = [];
                    if ( $target_ids ) {
                        $ids_sql   = implode( ',', $target_ids );
                        $after_sql = $wpdb->prepare( "SELECT ID, post_content FROM %i", $wpdb->posts )
                            . " WHERE ID IN ({$ids_sql})";
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
                        $after_rows = $wpdb->get_results( $after_sql, ARRAY_A ) ?: [];
                        foreach ( $after_rows as $r ) {
                            $after_map[ (int) $r['ID'] ] = $r['post_content'];
                        }
                    }

                    Cowboy_MCP_Rollback::add_rows( array_map( fn( $r ) => [
                        'table'  => $wpdb->posts,
                        'pk_col' => 'ID',
                        'pk_val' => (int) $r['ID'],
                        'col'    => 'post_content',
                        'old'    => $r['post_content'],
                        'new'    => $after_map[ (int) $r['ID'] ] ?? $r['post_content'],
                    ], $targets ) );
                }
            }

            $response = [
                'search'         => $search,
                'replace'        => $replace,
                'matched_posts'  => $count,
                'updated_posts'  => $updated,
                'limit'          => $limit,
                'dry_run'        => $dry_run,
                'executed'       => ! $dry_run,
            ];
            if ( $dry_run ) {
                $response['note'] = 'Preview only, nothing changed. Resend with dry_run: false (and confirm: true while safe mode is on) to apply it.';
            }
            if ( $plan !== null ) {
                $response = [ 'post_id' => $plan['post_id'] ] + $response;
                $response['matched_occurrences'] = $plan['matched_occurrences'];
            }
            return $response;
        },

    ],
];
