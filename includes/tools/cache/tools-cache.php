<?php
defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/adapters.php';

$cowboy_mcp_cache_supported = 'WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache, WP Fastest Cache, SiteGround Speed Optimizer, WP-Optimize, Breeze, Cache Enabler, Hummingbird, SpeedyCache, Jetpack Boost, NitroPack, Super Page Cache, Autoptimize (CSS/JS), Nginx Helper, Proxy Cache Purge (Varnish), Pantheon, Batcache, WP Engine and Cloudflare';

$cowboy_mcp_cache_layer_schema = [
    'type'       => 'object',
    'properties' => [
        'id'     => [ 'type' => 'string' ],
        'label'  => [ 'type' => 'string' ],
        'layer'  => [ 'type' => 'string' ],
        'result' => [ 'type' => 'string' ],
        'note'   => [ 'type' => 'string' ],
    ],
];

return [
    'tools' => [
        Cowboy_MCP_Tools::tool( 'wp_cache_get_provider', "[Cache] List every cache layer active on this site ({$cowboy_mcp_cache_supported}) with its version and what it can purge, plus the persistent object cache. `provider` is the main page cache (\"none\" when there is none).", [], [
            'title'           => 'Get Cache Provider',
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ], [
            'type' => 'object',
            'properties' => [
                'provider'     => [ 'type' => 'string' ],
                'version'      => [ 'type' => [ 'string', 'null' ] ],
                'layers'       => [ 'type' => 'array', 'items' => [ 'type' => 'object' ] ],
                'object_cache' => [ 'type' => 'object' ],
            ],
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_cache_flush', "[Cache] Purge every cache layer on the site ({$cowboy_mcp_cache_supported}) and report one row per layer: purged, requested (sent, not confirmed), whole_cache (plugin has no single-page purge), skipped or failed. Cloudflare is purged through the Cloudflare plugin's saved account (a remote call), only while that plugin is signed in and its cache or APO setting is on. Scope: all (entire site), post (one post by ID), home (front page) or url (one address on this site). `flushed` is true only when a cache layer was actually purged; with no page cache plugin it is false and the WordPress object cache is flushed instead.", [
            'scope'   => [ 'type' => 'string', 'description' => 'What to purge', 'enum' => [ 'all', 'post', 'home', 'url' ], 'default' => 'all' ],
            'post_id' => [ 'type' => 'integer', 'description' => 'Post ID — required when scope is "post"' ],
            'url'     => [ 'type' => 'string', 'description' => 'Full address on this site — required when scope is "url"' ],
        ], [
            'title'           => 'Flush Cache',
            'readOnlyHint'    => false,
            'destructiveHint' => true,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ], [
            'type' => 'object',
            'properties' => [
                'flushed'  => [ 'type' => 'boolean' ],
                'scope'    => [ 'type' => 'string' ],
                'provider' => [ 'type' => 'string' ],
                'layers'   => [ 'type' => 'array', 'items' => $cowboy_mcp_cache_layer_schema ],
                'note'     => [ 'type' => 'string' ],
            ],
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_cache_preload', '[Cache] Start cache preloading (warm-up) on every active cache that offers it: WP Rocket (when its Preload is on), LiteSpeed Cache, WP Super Cache (when its Preload mode is on), SpeedyCache and Super Page Cache. Runs in the background; one row per layer.', [], [
            'title'           => 'Preload Cache',
            'readOnlyHint'    => false,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_cache_get_settings', '[Cache] Read the configuration of every active cache plugin (secrets redacted). `settings` is the main page cache\'s; `layers` holds each plugin\'s, keyed by id.', [], [
            'title'           => 'Get Cache Settings',
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ], [
            'type' => 'object',
            'properties' => [
                'provider' => [ 'type' => 'string' ],
                'version'  => [ 'type' => [ 'string', 'null' ] ],
                'settings' => [ 'type' => [ 'object', 'array' ] ],
                'layers'   => [ 'type' => [ 'object', 'array' ] ],
            ],
        ] ),
    ],

    'handlers' => [

        'wp_cache_get_provider' => function ( array $a ): array {
            $active  = cowboy_mcp_cache_active();
            $primary = cowboy_mcp_cache_primary( $active );
            return [
                'provider'     => $primary ? $primary['id'] : 'none',
                'version'      => $primary ? cowboy_mcp_cache_version( $primary ) : null,
                'layers'       => array_map( 'cowboy_mcp_cache_describe', $active ),
                'object_cache' => cowboy_mcp_cache_object_cache_info(),
            ];
        },

        'wp_cache_flush' => function ( array $a ): array|WP_Error {
            $a = cowboy_mcp_cache_check_flush_args( $a ); // Also run by PRE_DISPATCH; repeated for direct callers.
            if ( is_wp_error( $a ) ) {
                return $a;
            }
            $scope   = $a['scope'] ?? 'all';
            $post_id = 'post' === $scope ? (int) $a['post_id'] : 0;
            $url     = cowboy_mcp_cache_scope_url( $scope, $post_id, (string) ( $a['url'] ?? '' ) );

            $active  = cowboy_mcp_cache_active();
            $primary = cowboy_mcp_cache_primary( $active );
            $rows    = [];
            foreach ( $active as $adapter ) {
                $rows[] = cowboy_mcp_cache_purge_one( $adapter, $scope, $post_id, $url );
            }

            $acted   = array_filter( $rows, fn( $r ) => in_array( $r['result'], [ 'purged', 'requested', 'whole_cache' ], true ) );
            $failed  = array_filter( $rows, fn( $r ) => 'failed' === $r['result'] );
            $outer   = array_filter( $active, fn( $ad ) => 'asset' !== $ad['layer'] );
            $out     = [
                'flushed'  => (bool) $acted,
                'scope'    => $scope,
                'post_id'  => 'post' === $scope ? $post_id : null,
                'url'      => 'url' === $scope ? $url : null,
                'provider' => $primary ? $primary['id'] : 'none',
                'layers'   => $rows,
            ];

            if ( ! $outer ) {
                // No page cache to purge: flush what WordPress itself caches, and say plainly that pages were not purged.
                if ( 'post' === $scope ) {
                    clean_post_cache( $post_id );
                } else {
                    wp_cache_flush();
                    delete_expired_transients( true );
                }
                $out['page_cache']           = 'none';
                $out['object_cache_flushed'] = true;
                $out['object_cache']         = wp_using_ext_object_cache() ? 'persistent' : 'non-persistent';
                $out['note']                 = 'No page-cache plugin detected, so no page cache was purged. Flushed the WordPress object cache'
                    . ( 'post' === $scope ? ' for this post.' : ' and expired transients.' )
                    . ' If the host caches pages itself (server or CDN cache), purge it in the hosting panel.';
            } elseif ( $failed ) {
                $out['note'] = count( $failed ) . ' of ' . count( $rows ) . ' cache layers failed; see layers.';
            } elseif ( ! $acted ) {
                $out['note'] = 'Nothing was purged: no active cache layer had anything to purge for this scope; see layers.'
                    . ( 'all' === $scope ? '' : ' Scope "all" purges every layer.' );
            }
            return $out;
        },

        'wp_cache_preload' => function ( array $a ): array|WP_Error {
            $active  = cowboy_mcp_cache_active();
            $primary = cowboy_mcp_cache_primary( $active );
            $rows    = [];
            foreach ( $active as $adapter ) {
                if ( empty( $adapter['preload'] ) ) {
                    continue;
                }
                $row = [ 'id' => $adapter['id'], 'label' => $adapter['label'], 'layer' => $adapter['layer'] ];
                try {
                    $r = ( $adapter['preload'] )();
                } catch ( \Throwable $e ) {
                    $r = new WP_Error( 'preload_failed', $e->getMessage() );
                }
                $rows[] = is_wp_error( $r ) ? $row + [ 'result' => 'failed', 'note' => $r->get_error_message() ] : $row + [ 'result' => 'requested' ];
            }
            if ( ! $active ) {
                return new WP_Error( 'no_provider', 'No supported cache plugin detected.' );
            }
            if ( ! $rows ) {
                $names = implode( ', ', array_map( fn( $ad ) => $ad['label'], $active ) );
                return new WP_Error( 'unsupported', "None of the active caches ({$names}) offers a preload Cowboy can start; most of them rebuild pages on the next visit." );
            }
            $started = array_filter( $rows, fn( $r ) => 'requested' === $r['result'] );
            return [
                'preload_triggered' => (bool) $started,
                'provider'          => $primary ? $primary['id'] : 'none',
                'layers'            => $rows,
                'message'           => $started ? 'Cache preload started. This runs in the background.' : 'No preload could be started; see layers.',
            ];
        },

        'wp_cache_get_settings' => function ( array $a ): array|WP_Error {
            $active = cowboy_mcp_cache_active();
            if ( ! $active ) {
                return new WP_Error( 'no_provider', 'No supported cache plugin detected.' );
            }
            $layers = [];
            foreach ( $active as $adapter ) {
                if ( empty( $adapter['settings'] ) ) {
                    continue;
                }
                try {
                    // "Mask personal details" also masks emails and phone numbers (account emails, notification addresses).
                    $layers[ $adapter['id'] ] = Cowboy_MCP_Privacy::mask_strings( Cowboy_MCP_Security::redact_option_value( ( $adapter['settings'] )() ) );
                } catch ( \Throwable $e ) {
                    $layers[ $adapter['id'] ] = [ 'error' => 'Settings could not be read.' ];
                }
            }
            $primary = cowboy_mcp_cache_primary( $active ) ?? $active[0];
            return [
                'provider' => $primary['id'],
                'version'  => cowboy_mcp_cache_version( $primary ),
                'settings' => $layers[ $primary['id'] ] ?? [],
                'layers'   => $layers,
            ];
        },
    ],
];
