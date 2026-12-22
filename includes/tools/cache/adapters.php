<?php
/**
 * Cache layers: one adapter per page-cache, proxy, asset or CDN plugin.
 *
 * An adapter is [ id, label, layer, detect, version, purge_all, purge_post?, purge_url?, preload?, settings? ].
 * The list order is the purge order: asset caches first, then page caches, then proxies and hosts, then the CDN,
 * so an outer layer never refetches a page an inner layer still holds. Purge callables return true (purged),
 * 'requested' (asynchronous or remote: started, not confirmed), 'whole_cache' (the plugin widened a
 * single-page purge to everything) or a WP_Error. Every vendor call below was checked
 * against that plugin's own source (docs/superpowers/research/2026-12-13-integration-opportunities.md §3.1).
 */

defined( 'ABSPATH' ) || exit;

/** A plugin's Version header, read once per request (no wp-admin/includes). */
function cowboy_mcp_cache_header_version( string $main_file ): ?string {
    static $seen = [];
    if ( ! array_key_exists( $main_file, $seen ) ) {
        $path               = Cowboy_MCP_Compat::plugins_dir() . '/' . $main_file;
        $data               = is_readable( $path ) ? get_file_data( $path, [ 'v' => 'Version' ] ) : [ 'v' => '' ];
        $seen[ $main_file ] = '' !== $data['v'] ? $data['v'] : null;
    }
    return $seen[ $main_file ];
}

/** A registered ability by name, or null (WordPress < 6.9 or the plugin did not register it). */
function cowboy_mcp_cache_ability( string $name ): ?object {
    if ( ! function_exists( 'wp_has_ability' ) || ! function_exists( 'wp_get_ability' ) || ! wp_has_ability( $name ) ) {
        return null;
    }
    return wp_get_ability( $name );
}

/**
 * Run a vendor purge ability. An ability without an input schema takes null; one with a schema
 * takes the given array. A result that reports failure (success/deleted/cleared === false) is an error.
 */
function cowboy_mcp_cache_run_ability( string $name, array $input = [] ): bool|WP_Error {
    $ability = cowboy_mcp_cache_ability( $name );
    if ( ! $ability ) {
        return new WP_Error( 'ability_missing', "Ability {$name} is not registered." );
    }
    $result = $ability->execute( empty( $ability->get_input_schema() ) ? null : $input );
    if ( is_wp_error( $result ) ) {
        // Page caching switched off in the plugin: nothing to purge, not a failure.
        if ( in_array( $result->get_error_code(), [ 'jetpack_boost_page_cache_inactive' ], true ) ) {
            return new WP_Error( 'nothing_cached', $result->get_error_message() );
        }
        return $result;
    }
    foreach ( [ 'success', 'deleted', 'cleared', 'started' ] as $flag ) {
        if ( is_array( $result ) && array_key_exists( $flag, $result ) && false === $result[ $flag ] ) {
            $message = is_string( $result['message'] ?? null ) ? $result['message'] : "{$name} reported {$flag}: false.";
            return new WP_Error( 'purge_failed', $message );
        }
    }
    return true;
}

/**
 * NitroPack publishes its purge abilities only while its "AI Agent Access" setting is on (off by default).
 * Without them, a connected NitroPack is purged through nitropack_sdk_purge(), the function those abilities wrap.
 */
function cowboy_mcp_cache_nitropack_connected(): bool {
    return function_exists( 'nitropack_sdk_purge' ) && function_exists( 'get_nitropack' )
        && is_object( get_nitropack() ) && method_exists( get_nitropack(), 'isConnected' ) && get_nitropack()->isConnected();
}

function cowboy_mcp_cache_nitropack_purge( ?string $url ): bool|WP_Error {
    $ability = null === $url ? 'nitropack/purge-cache' : 'nitropack/purge-url';
    if ( null !== cowboy_mcp_cache_ability( $ability ) ) {
        return cowboy_mcp_cache_run_ability( $ability, null === $url ? [] : [ 'url' => $url ] );
    }
    if ( ! function_exists( 'nitropack_sdk_purge' ) ) {
        return new WP_Error( 'unsupported', 'This NitroPack version has no purge function Cowboy can call.' );
    }
    return nitropack_sdk_purge( $url, null, null === $url ? 'Full purge via Cowboy MCP' : 'URL purge via Cowboy MCP' )
        ? true
        : new WP_Error( 'purge_failed', 'NitroPack reported that the purge failed.' );
}

/** A purge that started but reports nothing back: 'requested', or the error it raised. */
function cowboy_mcp_cache_as_requested( mixed $result ): string|WP_Error {
    return is_wp_error( $result ) ? $result : 'requested';
}

/** The Cloudflare plugin's hooks object (a global its loader creates), or null. */
function cowboy_mcp_cache_cloudflare_hooks(): ?object {
    $hooks = $GLOBALS['cloudflareHooks'] ?? null; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.VariableNotSnakeCase
    return is_object( $hooks ) && method_exists( $hooks, 'purgeCacheEverything' ) ? $hooks : null;
}

/**
 * Whether the Cloudflare plugin would actually purge: signed in (API key or token saved, or set in wp-config)
 * and its WordPress cache setting or APO switched on. Its purge methods silently do nothing otherwise.
 */
function cowboy_mcp_cache_cloudflare_purges(): bool {
    $hooks = cowboy_mcp_cache_cloudflare_hooks();
    if ( ! $hooks ) {
        return false;
    }
    $key = defined( 'CLOUDFLARE_API_KEY' ) ? (string) constant( 'CLOUDFLARE_API_KEY' ) : '';
    if ( '' === $key && empty( get_option( 'cloudflare_api_key' ) ) ) {
        return false;
    }
    // The two checks are protected methods of the plugin's Hooks class; read them from inside it.
    $check = \Closure::bind(
        function (): ?bool {
            if ( ! method_exists( $this, 'isPluginSpecificCacheEnabled' ) || ! method_exists( $this, 'isAutomaticPlatformOptimizationEnabled' ) ) {
                return null;
            }
            return $this->isPluginSpecificCacheEnabled() || $this->isAutomaticPlatformOptimizationEnabled();
        },
        $hooks,
        get_class( $hooks )
    );
    return false !== $check(); // An unknown plugin version (null) counts as purging.
}

/** Option values by name, for a settings read (redacted by the caller). */
function cowboy_mcp_cache_options( array $names, bool $site = false ): array {
    $out = [];
    foreach ( $names as $name ) {
        $value = $site ? get_site_option( $name, null ) : get_option( $name, null );
        if ( null !== $value ) {
            $out[ $name ] = $value;
        }
    }
    return $out;
}

/** Whether an address of this site is its home page: the home path, by path alone (query and slashes aside). */
function cowboy_mcp_cache_url_is_home( string $url ): bool {
    $path = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );
    $home = rawurldecode( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
    return strtolower( rtrim( $path, '/' ) ) === strtolower( rtrim( $home, '/' ) );
}

/**
 * SiteGround: purge one address. Its helper sg_cachepress_purge_cache() also purges every address below
 * this one (Supercacher::purge_cache_request( $url, true )) and returns false on failure, so the
 * Supercacher is called directly with child paths off. Its file cache is purged with it, and
 * clears everything when the address is the home page.
 */
function cowboy_mcp_cache_siteground_purge_url( string $url ): bool|string|WP_Error {
    $supercacher = 'SiteGround_Optimizer\\Supercacher\\Supercacher';
    $options     = 'SiteGround_Optimizer\\Options\\Options';
    if ( ! method_exists( $supercacher, 'purge_cache_request' ) || ! method_exists( $options, 'is_enabled' ) ) {
        $result = sg_cachepress_purge_cache( $url ); // Older plugin: the helper is all there is.
        if ( null === $result ) {
            return new WP_Error( 'nothing_cached', 'SiteGround dynamic and file caching are both off.' );
        }
        return false === $result ? new WP_Error( 'purge_failed', 'SiteGround reported that the purge failed.' ) : true;
    }
    $file_cache = $options::is_enabled( 'siteground_optimizer_file_caching' );
    if ( ! $file_cache && ! $options::is_enabled( 'siteground_optimizer_enable_cache' ) ) {
        return new WP_Error( 'nothing_cached', 'SiteGround dynamic and file caching are both off.' );
    }
    $result = $supercacher::purge_cache_request( $url, false );
    if ( false === $result ) {
        return new WP_Error( 'purge_failed', 'SiteGround reported that the purge failed.' );
    }
    if ( null === $result ) {
        // SiteGround skips a home-page address with a query rather than purge its whole dynamic cache.
        return new WP_Error( 'nothing_cached', 'SiteGround does not purge the home page by an address with a query string; purge it without one.' );
    }
    return $file_cache && get_home_url( null, '/' ) === $url ? 'whole_cache' : true;
}

/** Every adapter Cowboy knows, in purge order. Built per call (cheap closures, no state). */
function cowboy_mcp_cache_adapters(): array {
    return [
        // ── Asset caches: minified CSS/JS shared by every page, so only a site-wide flush touches them.
        [
            'id'        => 'autoptimize',
            'label'     => 'Autoptimize',
            'layer'     => 'asset',
            'detect'    => fn() => class_exists( 'autoptimizeCache' ),
            'version'   => fn() => defined( 'AUTOPTIMIZE_PLUGIN_VERSION' ) ? AUTOPTIMIZE_PLUGIN_VERSION : null,
            // false = no propagation: Cowboy purges the page caches itself, and Autoptimize's
            // "cache purged" action would make the Cloudflare plugin purge the zone a second time.
            'purge_all' => fn() => autoptimizeCache::clearall( false ) ? true : new WP_Error( 'purge_failed', 'Autoptimize did not clear its cache (cache folder unavailable or clearing disabled by a filter).' ),
            'settings'  => fn() => cowboy_mcp_cache_options( [ 'autoptimize_js', 'autoptimize_css', 'autoptimize_html', 'autoptimize_optimize_logged', 'autoptimize_cache_nogzip' ] ),
        ],

        // ── Page caches.
        [
            'id'         => 'wp-rocket',
            'label'      => 'WP Rocket',
            'layer'      => 'page',
            'detect'     => fn() => function_exists( 'rocket_clean_domain' ),
            'version'    => fn() => defined( 'WP_ROCKET_VERSION' ) ? WP_ROCKET_VERSION : null,
            'purge_all'  => function () { rocket_clean_domain(); return true; },
            'purge_post' => function_exists( 'rocket_clean_post' ) ? function ( int $id ) { rocket_clean_post( $id ); return true; } : null,
            'purge_home' => function_exists( 'rocket_clean_home' ) ? function () { rocket_clean_home(); return true; } : null,
            'purge_url'  => function_exists( 'rocket_clean_files' ) ? function ( string $url ) {
                // The home page is the root of WP Rocket's cache folder: rocket_clean_files() would delete every
                // cached page, so it goes to rocket_clean_home() (as WP Rocket's own clear-url-cache ability does).
                // By path, whatever the query: a query of ignored parameters only (utm_*) maps to the root too.
                if ( cowboy_mcp_cache_url_is_home( $url ) ) {
                    if ( ! function_exists( 'rocket_clean_home' ) ) {
                        return new WP_Error( 'unsupported', 'This WP Rocket version has no home-page purge; use scope "all".' );
                    }
                    rocket_clean_home();
                    return true;
                }
                $r = rocket_clean_files( [ $url ] ); // 3.x: [ url => whether a cached copy was deleted ].
                return is_array( $r ) && false === ( $r[ $url ] ?? null ) ? new WP_Error( 'nothing_cached', 'WP Rocket held no cached copy of this address.' ) : true;
            } : null,
            'preload'    => function () {
                if ( function_exists( 'get_rocket_option' ) && ! get_rocket_option( 'manual_preload' ) ) {
                    return new WP_Error( 'unsupported', 'Preload is off in WP Rocket (Settings > WP Rocket > Preload).' );
                }
                if ( has_action( 'rocket_reset_preload' ) ) {
                    // 3.12+: rebuilds the preload queue from the sitemap (what WP Rocket's WPML integration fires).
                    do_action( 'rocket_reset_preload' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                } elseif ( function_exists( 'run_rocket_bot' ) ) {
                    run_rocket_bot(); // Before 3.12 (deprecated since).
                } else {
                    return new WP_Error( 'unsupported', 'This WP Rocket version offers no preload Cowboy can start.' );
                }
                return 'requested';
            },
            'settings'   => fn() => get_option( 'wp_rocket_settings', [] ),
        ],
        [
            'id'         => 'litespeed',
            'label'      => 'LiteSpeed Cache',
            'layer'      => 'page',
            'detect'     => fn() => class_exists( 'LiteSpeed_Cache_API' ) || defined( 'LSCWP_V' ),
            'version'    => fn() => defined( 'LSCWP_V' ) ? LSCWP_V : null,
            'purge_all'  => function () {
                if ( method_exists( 'LiteSpeed_Cache_API', 'purge_all' ) ) {
                    LiteSpeed_Cache_API::purge_all();
                } else {
                    do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                }
                return true;
            },
            'purge_post' => function ( int $id ) {
                if ( method_exists( 'LiteSpeed_Cache_API', 'purge_post' ) ) {
                    LiteSpeed_Cache_API::purge_post( $id );
                } else {
                    do_action( 'litespeed_purge_post', $id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                }
                return true;
            },
            'purge_url'  => function ( string $url ) {
                do_action( 'litespeed_purge_url', $url ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                return true;
            },
            'preload'    => function () {
                // LiteSpeed's own "Manually run" button: an async request to its crawler (Task::async_call()).
                if ( ! method_exists( 'LiteSpeed\\Task', 'async_call' ) ) {
                    return new WP_Error( 'unsupported', 'This LiteSpeed Cache version offers no crawler start Cowboy can call.' );
                }
                if ( ! apply_filters( 'litespeed_conf', 'crawler' ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
                    return new WP_Error( 'unsupported', 'The crawler is off in LiteSpeed Cache (LiteSpeed Cache > Crawler > General Settings).' );
                }
                \LiteSpeed\Task::async_call( 'crawler_force' );
                return 'requested';
            },
            'settings'   => function () {
                global $wpdb;
                $rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                    $wpdb->prepare( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s LIMIT %d", $wpdb->esc_like( 'litespeed.conf' ) . '%', 200 ),
                    ARRAY_A
                );
                // LiteSpeed's own never-shown list (Base::_conf_secret()): `hash` signs its ESI requests.
                $secret   = [ 'hash', 'api_key', 'cdn-cloudflare_email', 'cdn-cloudflare_key', 'object-user', 'object-pswd', 'crawler-cookies' ];
                $settings = [];
                foreach ( (array) $rows as $row ) {
                    $id              = str_replace( 'litespeed.conf.', '', $row['option_name'] );
                    $settings[ $id ] = in_array( $id, $secret, true ) && '' !== $row['option_value'] ? '[REDACTED]' : $row['option_value'];
                }
                return $settings;
            },
        ],
        [
            'id'         => 'w3tc',
            'label'      => 'W3 Total Cache',
            'layer'      => 'page',
            'detect'     => fn() => defined( 'W3TC_VERSION' ),
            'version'    => fn() => defined( 'W3TC_VERSION' ) ? W3TC_VERSION : null,
            'purge_all'  => function_exists( 'w3tc_flush_all' ) ? function () { w3tc_flush_all(); return true; } : fn() => new WP_Error( 'unsupported', 'w3tc_flush_all() is not available in this W3 Total Cache version.' ),
            'purge_post' => function_exists( 'w3tc_flush_post' ) ? function ( int $id ) { w3tc_flush_post( $id ); return true; } : null,
            'purge_url'  => function_exists( 'w3tc_flush_url' ) ? function ( string $url ) { w3tc_flush_url( $url ); return true; } : null,
            // W3TC keeps its configuration in a file (w3tc-config/master.php); read a few switches through its API.
            'settings'   => function () {
                if ( ! function_exists( 'w3tc_config' ) ) {
                    return [];
                }
                $config = w3tc_config();
                $out    = [];
                foreach ( [ 'pgcache.enabled', 'pgcache.engine', 'pgcache.lifetime', 'pgcache.cache.home', 'pgcache.reject.logged', 'minify.enabled', 'minify.engine', 'dbcache.enabled', 'objectcache.enabled', 'objectcache.engine', 'browsercache.enabled', 'cdn.enabled', 'cdn.engine', 'varnish.enabled' ] as $key ) {
                    $value = method_exists( $config, 'get' ) ? $config->get( $key ) : null;
                    if ( is_scalar( $value ) ) {
                        $out[ $key ] = $value;
                    }
                }
                return $out;
            },
        ],
        [
            'id'         => 'wp-super-cache',
            'label'      => 'WP Super Cache',
            'layer'      => 'page',
            // Caching switched off in its settings: nothing to purge.
            'detect'     => fn() => function_exists( 'wp_cache_clear_cache' ) && function_exists( 'wpsc_delete_post_cache' ) && ! empty( $GLOBALS['cache_enabled'] ),
            'version'    => fn() => cowboy_mcp_cache_header_version( 'wp-super-cache/wp-cache.php' ),
            'purge_all'  => function () {
                wp_cache_clear_cache( is_multisite() ? get_current_blog_id() : 0 );
                return true;
            },
            'purge_post' => fn( int $id ) => wpsc_delete_post_cache( $id ) ? true : new WP_Error( 'purge_failed', "WP Super Cache found no permalink for post #{$id}." ),
            'purge_url'  => function ( string $url ) {
                if ( str_contains( $url, '?' ) ) {
                    return new WP_Error( 'nothing_cached', 'WP Super Cache does not cache addresses with a query string.' );
                }
                return wpsc_delete_url_cache( $url ) ? true : new WP_Error( 'purge_failed', 'WP Super Cache could not map this address to its cache folder.' );
            },
            'preload'    => function () {
                if ( empty( $GLOBALS['wp_cache_preload_on'] ) || ! function_exists( 'wpsc_enable_preload' ) ) {
                    return new WP_Error( 'unsupported', 'Preload mode is off in WP Super Cache (Settings > WP Super Cache > Preload).' );
                }
                wpsc_enable_preload();
                return 'requested';
            },
            'settings'   => function () {
                $out = [];
                foreach ( [ 'cache_enabled', 'super_cache_enabled', 'wp_cache_mod_rewrite', 'cache_max_time', 'wp_cache_not_logged_in', 'wp_cache_mobile_enabled', 'wp_cache_preload_on', 'wp_cache_preload_interval' ] as $name ) {
                    if ( isset( $GLOBALS[ $name ] ) && is_scalar( $GLOBALS[ $name ] ) ) {
                        $out[ $name ] = $GLOBALS[ $name ];
                    }
                }
                return $out;
            },
        ],
        [
            'id'         => 'wp-fastest-cache',
            'label'      => 'WP Fastest Cache',
            'layer'      => 'page',
            'detect'     => fn() => function_exists( 'wpfc_clear_all_cache' ),
            'version'    => fn() => cowboy_mcp_cache_header_version( 'wp-fastest-cache/wpFastestCache.php' ),
            'purge_all'  => function () {
                $r = wpfc_clear_all_cache();
                // An array comes back only when WPFC_DISABLE_HOOK_CLEAR_ALL_CACHE switched the hook off.
                return is_array( $r ) ? new WP_Error( 'purge_failed', (string) ( $r['message'] ?? 'WP Fastest Cache refused the purge.' ) ) : true;
            },
            'purge_post' => function ( int $id ) { wpfc_clear_post_cache_by_id( $id ); return true; },
            'purge_url'  => function_exists( 'wpfc_clear_cache_by_url' ) ? function ( string $url ) { wpfc_clear_cache_by_url( $url ); return true; } : null,
            'settings'   => function () {
                $raw = get_option( 'WpFastestCache' );
                $decoded = is_string( $raw ) ? json_decode( $raw, true ) : null;
                return [ 'WpFastestCache' => is_array( $decoded ) ? $decoded : $raw ];
            },
        ],
        [
            'id'        => 'siteground',
            'label'     => 'SiteGround Speed Optimizer',
            'layer'     => 'page',
            'detect'    => fn() => function_exists( 'sg_cachepress_purge_everything' ),
            'version'   => fn() => defined( 'SiteGround_Optimizer\VERSION' ) ? constant( 'SiteGround_Optimizer\VERSION' ) : null,
            'purge_all' => function () { sg_cachepress_purge_everything(); return true; },
            'purge_url' => function_exists( 'sg_cachepress_purge_cache' ) ? 'cowboy_mcp_cache_siteground_purge_url' : null,
            'settings'  => fn() => cowboy_mcp_cache_options( [ 'siteground_optimizer_enable_cache', 'siteground_optimizer_file_caching', 'siteground_optimizer_enable_memcached', 'siteground_optimizer_autoflush_cache' ] ),
        ],
        [
            'id'         => 'wp-optimize',
            'label'      => 'WP-Optimize',
            'layer'      => 'page',
            'detect'     => fn() => class_exists( 'WPO_Page_Cache' ) && method_exists( 'WPO_Page_Cache', 'instance' ) && WPO_Page_Cache::instance()->is_enabled(),
            'version'    => fn() => defined( 'WPO_VERSION' ) ? WPO_VERSION : null,
            'purge_all'  => fn() => WPO_Page_Cache::instance()->purge() ? true : new WP_Error( 'purge_failed', 'WP-Optimize could not delete its cache folder.' ),
            'purge_post' => function ( int $id ) { WPO_Page_Cache::delete_single_post_cache( $id ); return true; },
            'purge_url'  => function ( string $url ) { WPO_Page_Cache::delete_cache_by_url( $url ); return true; },
            'settings'   => fn() => cowboy_mcp_cache_options( [ 'wpo_cache_config' ] ),
        ],
        [
            'id'        => 'breeze',
            'label'     => 'Breeze',
            'layer'     => 'page',
            'detect'    => fn() => (bool) has_action( 'breeze_clear_all_cache' )
                && ( ! method_exists( 'Breeze_Options_Reader', 'get_option_value' ) || ! empty( Breeze_Options_Reader::get_option_value( 'breeze-active' ) ) ),
            'version'   => fn() => defined( 'BREEZE_VERSION' ) ? BREEZE_VERSION : null,
            // Breeze's own purge also clears its minified files and Varnish, and restarts its preloader.
            'purge_all' => function () { do_action( 'breeze_clear_all_cache' ); return true; }, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            'settings'  => fn() => cowboy_mcp_cache_options( [ 'breeze_basic_settings', 'breeze_advanced_settings', 'breeze_file_settings' ] ),
        ],
        [
            'id'         => 'cache-enabler',
            'label'      => 'Cache Enabler',
            'layer'      => 'page',
            'detect'     => fn() => (bool) has_action( 'cache_enabler_clear_complete_cache' ),
            'version'    => fn() => cowboy_mcp_cache_header_version( 'cache-enabler/cache-enabler.php' ),
            'purge_all'  => function () { do_action( 'cache_enabler_clear_complete_cache' ); return true; }, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            'purge_post' => function ( int $id ) { do_action( 'cache_enabler_clear_page_cache_by_post', $id ); return true; }, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            'purge_url'  => function ( string $url ) { do_action( 'cache_enabler_clear_page_cache_by_url', $url ); return true; }, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            'settings'   => fn() => cowboy_mcp_cache_options( [ 'cache_enabler' ] ),
        ],
        [
            'id'         => 'hummingbird',
            'label'      => 'Hummingbird',
            'layer'      => 'page',
            'detect'     => fn() => (bool) has_action( 'wphb_clear_page_cache' ),
            'version'    => fn() => defined( 'WPHB_VERSION' ) ? WPHB_VERSION : null,
            'purge_all'  => function () { do_action( 'wphb_clear_page_cache' ); return true; }, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            'purge_post' => function ( int $id ) { do_action( 'wphb_clear_page_cache', $id ); return true; }, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            'settings'   => fn() => cowboy_mcp_cache_options( [ 'wphb_settings' ], true ),
        ],
        [
            // Its purge abilities are opt-in (SpeedyCache > AI abilities), so call the code behind them directly.
            'id'         => 'speedycache',
            'label'      => 'SpeedyCache',
            'layer'      => 'page',
            'detect'     => fn() => class_exists( '\\SpeedyCache\\Delete' ) && ! empty( $GLOBALS['speedycache']->options['status'] ),
            'version'    => fn() => defined( 'SPEEDYCACHE_VERSION' ) ? SPEEDYCACHE_VERSION : null,
            'purge_all'  => function () { \SpeedyCache\Delete::run( [] ); return true; },
            'purge_post' => function ( int $id ) { \SpeedyCache\Delete::cache( $id ); return true; },
            'purge_url'  => function ( string $url ) { \SpeedyCache\Delete::url( [ $url ] ); return true; },
            'preload'    => function () {
                if ( ! class_exists( '\\SpeedyCache\\Preload' ) ) {
                    return new WP_Error( 'unsupported', 'SpeedyCache preload is not available in this version.' );
                }
                \SpeedyCache\Preload::build_preload_list();
                return 'requested';
            },
        ],
        // Plugins that publish their own purge abilities: Cowboy calls those, so one flush covers them.
        [
            'id'        => 'jetpack-boost',
            'label'     => 'Jetpack Boost',
            'layer'     => 'page',
            'detect'    => fn() => null !== cowboy_mcp_cache_ability( 'jetpack-boost/clear-page-cache' ),
            'version'   => fn() => defined( 'JETPACK_BOOST_VERSION' ) ? JETPACK_BOOST_VERSION : null,
            'purge_all' => fn() => cowboy_mcp_cache_run_ability( 'jetpack-boost/clear-page-cache' ),
        ],
        [
            'id'        => 'nitropack',
            'label'     => 'NitroPack',
            'layer'     => 'page',
            'detect'    => fn() => null !== cowboy_mcp_cache_ability( 'nitropack/purge-cache' ) || cowboy_mcp_cache_nitropack_connected(),
            'version'   => fn() => cowboy_mcp_cache_header_version( 'nitropack/main.php' ),
            'purge_all' => fn() => cowboy_mcp_cache_nitropack_purge( null ),
            'purge_url' => fn( string $url ) => cowboy_mcp_cache_nitropack_purge( $url ),
        ],
        [
            'id'         => 'super-page-cache',
            'label'      => 'Super Page Cache',
            'layer'      => 'page',
            'detect'     => fn() => null !== cowboy_mcp_cache_ability( 'spc/purge-cache' )
                && ( ! method_exists( '\\SPC\\Services\\Settings_Store', 'is_cache_enabled' ) || \SPC\Services\Settings_Store::get_instance()->is_cache_enabled() ),
            'version'    => fn() => cowboy_mcp_cache_header_version( 'wp-cloudflare-page-cache/wp-cloudflare-super-page-cache.php' ),
            'purge_all'  => fn() => cowboy_mcp_cache_run_ability( 'spc/purge-cache', [ 'scope' => 'all' ] ),
            'purge_post' => fn( int $id ) => cowboy_mcp_cache_run_ability( 'spc/purge-cache', [ 'scope' => 'posts', 'post_ids' => [ $id ] ] ),
            'purge_url'  => fn( string $url ) => cowboy_mcp_cache_run_ability( 'spc/purge-cache', [ 'scope' => 'urls', 'urls' => [ $url ] ] ),
            'preload'    => function () {
                $r = cowboy_mcp_cache_run_ability( 'spc/start-preload' );
                // A preload already running is the warm-up that was asked for.
                return is_wp_error( $r ) && 'spc_preloader_running' === $r->get_error_code() ? 'requested' : cowboy_mcp_cache_as_requested( $r );
            },
        ],

        // ── Reverse proxies and host caches.
        [
            'id'        => 'nginx-helper',
            'label'     => 'Nginx Helper',
            'layer'     => 'proxy',
            'detect'    => function () {
                $admin = $GLOBALS['nginx_helper_admin'] ?? null;
                return is_object( $GLOBALS['nginx_purger'] ?? null ) && is_object( $admin ) && ! empty( $admin->options['enable_purge'] );
            },
            'version'   => fn() => cowboy_mcp_cache_header_version( 'nginx-helper/nginx-helper.php' ),
            'purge_all' => function () { do_action( 'rt_nginx_helper_purge_all' ); return 'requested'; }, // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound
            'purge_url' => function ( string $url ) { $GLOBALS['nginx_purger']->purge_url( $url ); return 'requested'; },
            'settings'  => fn() => cowboy_mcp_cache_options( [ 'rt_wp_nginx_helper_options' ], true ),
        ],
        [
            'id'        => 'proxy-cache-purge',
            'label'     => 'Proxy Cache Purge (Varnish)',
            'layer'     => 'proxy',
            'detect'    => fn() => class_exists( 'VarnishPurger' ) && method_exists( 'VarnishPurger', 'purge_url' ),
            'version'   => fn() => cowboy_mcp_cache_header_version( 'varnish-http-purge/varnish-http-purge.php' ),
            'purge_all' => function () { VarnishPurger::purge_url( VarnishPurger::the_home_url() . '/?vhp-regex' ); return 'requested'; },
            'purge_url' => function ( string $url ) { VarnishPurger::purge_url( $url ); return 'requested'; },
            // Not the extra purge header value: it can be a shared secret.
            'settings'  => fn() => cowboy_mcp_cache_options( [ 'vhp_varnish_ip', 'vhp_varnish_devmode', 'vhp_varnish_debug' ], true ),
        ],
        [
            'id'         => 'pantheon',
            'label'      => 'Pantheon Advanced Page Cache',
            'layer'      => 'proxy',
            // The pantheon_clear_edge_* functions exist only on Pantheon; elsewhere the plugin's calls are no-ops.
            'detect'     => fn() => function_exists( 'pantheon_wp_clear_edge_all' ) && function_exists( 'pantheon_clear_edge_all' ),
            'version'    => fn() => cowboy_mcp_cache_header_version( 'pantheon-advanced-page-cache/pantheon-advanced-page-cache.php' ),
            'purge_all'  => fn() => cowboy_mcp_cache_as_requested( pantheon_wp_clear_edge_all() ),
            'purge_post' => fn( int $id ) => cowboy_mcp_cache_as_requested( pantheon_wp_clear_edge_keys( [ 'post-' . $id ] ) ),
            'purge_url'  => fn( string $url ) => cowboy_mcp_cache_as_requested( pantheon_wp_clear_edge_paths( [ (string) wp_parse_url( $url, PHP_URL_PATH ) ?: '/' ] ) ),
        ],
        [
            'id'         => 'batcache',
            'label'      => 'Batcache',
            'layer'      => 'proxy',
            'detect'     => fn() => function_exists( 'batcache_clear_url' ) && is_object( $GLOBALS['batcache'] ?? null ),
            'version'    => fn() => null,
            'purge_all'  => function () {
                // Batcache keeps pages in the object cache under its own group.
                $group = (string) ( $GLOBALS['batcache']->group ?? 'batcache' );
                if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_group' ) ) {
                    wp_cache_flush_group( $group );
                } else {
                    wp_cache_flush();
                }
                return true;
            },
            'purge_post' => function ( int $id ) { batcache_post( $id ); return true; },
            'purge_url'  => function ( string $url ) { batcache_clear_url( $url ); return true; },
        ],
        [
            'id'         => 'wp-engine',
            'label'      => 'WP Engine page cache',
            'layer'      => 'proxy',
            'detect'     => fn() => class_exists( 'WpeCommon' ) && method_exists( 'WpeCommon', 'purge_varnish_cache' ),
            'version'    => fn() => null,
            // Documented by WP Engine (wpengine.com/support/cache, "Purge Cache with PHP"): no argument purges the
            // whole domain, a post ID purges only that post's URL. The same call WP Rocket, Hummingbird, NitroPack,
            // Autoptimize, WP-Optimize and Super Page Cache make.
            'purge_all'  => function () { WpeCommon::purge_varnish_cache(); return 'requested'; },
            'purge_post' => function ( int $id ) { WpeCommon::purge_varnish_cache( $id ); return 'requested'; },
        ],

        // ── CDN (remote; uses the credentials saved in the Cloudflare plugin).
        [
            'id'         => 'cloudflare',
            'label'      => 'Cloudflare',
            'layer'      => 'cdn',
            'detect'     => fn() => cowboy_mcp_cache_cloudflare_purges(),
            'version'    => fn() => cowboy_mcp_cache_header_version( 'cloudflare/cloudflare.php' ),
            // Remote and asynchronous: the plugin reports nothing back.
            'purge_all'  => function () { cowboy_mcp_cache_cloudflare_hooks()->purgeCacheEverything(); return 'requested'; },
            'purge_post' => function ( int $id ) {
                $hooks = cowboy_mcp_cache_cloudflare_hooks();
                if ( ! method_exists( $hooks, 'purgeCacheByRelevantURLs' ) ) {
                    return new WP_Error( 'unsupported', 'This Cloudflare plugin version has no per-post purge.' );
                }
                $hooks->purgeCacheByRelevantURLs( [ $id ] );
                return 'requested';
            },
        ],
    ];
}

/** The adapters active on this site, in purge order. */
function cowboy_mcp_cache_active(): array {
    $out = [];
    foreach ( cowboy_mcp_cache_adapters() as $adapter ) {
        try {
            if ( ( $adapter['detect'] )() ) {
                $out[] = $adapter;
            }
        } catch ( \Throwable $e ) {
            continue; // A half-loaded plugin is not an active layer.
        }
    }
    return $out;
}

/** The first page or proxy layer (the back-compat `provider`), or null. */
function cowboy_mcp_cache_primary( array $active ): ?array {
    foreach ( $active as $adapter ) {
        if ( in_array( $adapter['layer'], [ 'page', 'proxy' ], true ) ) {
            return $adapter;
        }
    }
    return null;
}

function cowboy_mcp_cache_version( array $adapter ): ?string {
    try {
        $v = ( $adapter['version'] )();
    } catch ( \Throwable $e ) {
        $v = null;
    }
    return null === $v || '' === $v ? null : (string) $v;
}

/** Public description of an active layer. */
function cowboy_mcp_cache_describe( array $adapter ): array {
    return [
        'id'         => $adapter['id'],
        'label'      => $adapter['label'],
        'layer'      => $adapter['layer'],
        'version'    => cowboy_mcp_cache_version( $adapter ),
        'purge_post' => ! empty( $adapter['purge_post'] ) || ! empty( $adapter['purge_url'] ),
        'purge_url'  => ! empty( $adapter['purge_url'] ),
        'preload'    => ! empty( $adapter['preload'] ),
    ];
}

/** Persistent object cache state (a separate layer: flushed only when no page cache exists, as before). */
function cowboy_mcp_cache_object_cache_info(): array {
    $info = [ 'persistent' => (bool) wp_using_ext_object_cache() ];
    $cache = $GLOBALS['wp_object_cache'] ?? null;
    if ( defined( 'WP_REDIS_VERSION' ) && is_object( $cache ) && method_exists( $cache, 'redis_status' ) ) {
        $info['provider']        = 'redis-cache';
        $info['version']         = (string) WP_REDIS_VERSION;
        $info['redis_connected'] = (bool) $cache->redis_status();
    }
    return $info;
}

/**
 * Run one scope against one adapter. Returns a result row.
 * Scope post/home/url use the adapter's narrowest purge; a page/proxy layer without one purges its whole cache
 * (cheap and local). The asset layer runs only for scope all (its files are shared by every page), and the CDN
 * never widens to its whole zone for a single page.
 */
function cowboy_mcp_cache_purge_one( array $adapter, string $scope, int $post_id, string $url ): array {
    $row  = [ 'id' => $adapter['id'], 'label' => $adapter['label'], 'layer' => $adapter['layer'] ];
    $plan = cowboy_mcp_cache_plan_one( $adapter, $scope, $url );
    if ( 'skip' === $plan['purge'] ) {
        return $row + [ 'result' => 'skipped', 'note' => $plan['note'] ];
    }
    $whole = 'whole_cache' === $plan['purge'];
    $call  = match ( $plan['purge'] ) {
        'post'  => fn() => ( $adapter['purge_post'] )( $post_id ),
        'home'  => fn() => ( $adapter['purge_home'] )(),
        'url'   => fn() => ( $adapter['purge_url'] )( $url ),
        default => fn() => ( $adapter['purge_all'] )(),
    };

    try {
        $result = $call();
    } catch ( \Throwable $e ) {
        $result = new WP_Error( 'purge_failed', $e->getMessage() );
    }

    if ( is_wp_error( $result ) ) {
        // 'nothing_cached': the layer holds nothing for this request (cache switched off, uncacheable address).
        return $row + [ 'result' => 'nothing_cached' === $result->get_error_code() ? 'skipped' : 'failed', 'note' => $result->get_error_message() ];
    }
    if ( $whole ) {
        return $row + [ 'result' => 'whole_cache', 'note' => 'This plugin has no single-page purge; its whole cache was cleared.' ];
    }
    if ( 'whole_cache' === $result ) {
        return $row + [ 'result' => 'whole_cache', 'note' => 'This plugin clears its whole cache when the home page is purged.' ];
    }
    if ( 'requested' === $result ) {
        return $row + [ 'result' => 'requested', 'note' => 'Purge sent; the plugin does not confirm the result.' ];
    }
    return $row + [ 'result' => 'purged' ];
}

/**
 * Which purge one layer would run for a scope, without running it: purge = all | post | home | url | whole_cache | skip.
 */
function cowboy_mcp_cache_plan_one( array $adapter, string $scope, string $url ): array {
    if ( 'all' !== $scope && 'asset' === $adapter['layer'] ) {
        return [ 'purge' => 'skip', 'note' => 'Asset cache is shared by every page; it is cleared only with scope "all".' ];
    }
    if ( 'all' === $scope ) {
        return [ 'purge' => 'all' ];
    }
    if ( 'post' === $scope && ! empty( $adapter['purge_post'] ) ) {
        return [ 'purge' => 'post' ];
    }
    if ( 'home' === $scope && ! empty( $adapter['purge_home'] ) ) {
        return [ 'purge' => 'home' ];
    }
    if ( ! empty( $adapter['purge_url'] ) && '' !== $url ) {
        return [ 'purge' => 'url' ];
    }
    if ( 'cdn' === $adapter['layer'] ) {
        return [ 'purge' => 'skip', 'note' => 'This CDN layer cannot purge a single page here; use scope "all" to purge the whole zone.' ];
    }
    return [ 'purge' => 'whole_cache' ];
}

/** Dry-run preview of wp_cache_flush (arguments already checked): what each active layer would do. */
function cowboy_mcp_cache_flush_plan( array $args ): array {
    $scope   = (string) ( $args['scope'] ?? 'all' );
    $post_id = 'post' === $scope ? (int) $args['post_id'] : 0;
    $url     = cowboy_mcp_cache_scope_url( $scope, $post_id, (string) ( $args['url'] ?? '' ) );
    $target  = match ( $scope ) {
        'post'  => "post #{$post_id}",
        'home'  => 'the front page',
        'url'   => $url,
        default => 'the whole site',
    };
    $layers = [];
    foreach ( cowboy_mcp_cache_active() as $adapter ) {
        $layers[] = [ 'id' => $adapter['id'], 'label' => $adapter['label'], 'layer' => $adapter['layer'] ] + cowboy_mcp_cache_plan_one( $adapter, $scope, $url );
    }
    $acting      = array_map( fn( $l ) => $l['label'], array_filter( $layers, fn( $l ) => 'skip' !== $l['purge'] ) );
    $parts = $acting ? [ "Would purge cache for {$target} on " . implode( ', ', $acting ) ] : [];
    if ( ! array_filter( $layers, fn( $l ) => 'asset' !== $l['layer'] ) ) {
        $parts[] = 'No page-cache plugin detected, so the WordPress object cache would be flushed';
    } elseif ( ! $acting ) {
        $parts[] = "No active cache layer can purge {$target}";
    }
    return [ 'description' => implode( '. ', $parts ) . '.', 'plan' => [ 'scope' => $scope, 'target' => $target, 'layers' => $layers ] ];
}

/** URL for scope post/home when an adapter only purges by URL. */
function cowboy_mcp_cache_scope_url( string $scope, int $post_id, string $url ): string {
    return match ( $scope ) {
        'post'  => (string) get_permalink( $post_id ),
        'home'  => home_url( '/' ),
        'url'   => $url,
        default => '',
    };
}

/** A parsed URL's port, or null when absent or the scheme's default (so http://x and http://x:80 match). */
function cowboy_mcp_cache_explicit_port( array $parts ): ?int {
    $port    = isset( $parts['port'] ) ? (int) $parts['port'] : null;
    $default = 'https' === strtolower( (string) ( $parts['scheme'] ?? '' ) ) ? 443 : 80;
    return $port === $default ? null : $port;
}

/**
 * Does a path on this site's host belong to this site? A WordPress in a subfolder, or a subdirectory multisite,
 * shares its host with other sites: the path must sit under the home path, and on multisite the network must
 * map it to this blog (the main site's "/" would otherwise cover every subsite).
 */
function cowboy_mcp_cache_url_is_this_site( string $path, string $domain ): bool {
    $path = '' === $path ? '/' : $path;
    $home = strtolower( rawurldecode( rtrim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' ) ) );
    $low  = strtolower( rawurldecode( $path ) );
    if ( '' !== $home && $low !== $home && ! str_starts_with( $low, $home . '/' ) ) {
        return false;
    }
    if ( is_multisite() && function_exists( 'get_site_by_path' ) ) {
        $site = get_site_by_path( $domain, $path );
        if ( $site && (int) $site->blog_id !== get_current_blog_id() ) {
            return false;
        }
    }
    return true;
}

/**
 * A full address of this site in one spelling (this site's scheme, host and port, no repeated slashes or
 * fragment), or a refusal. Also used by the Site Kit tools.
 */
function cowboy_mcp_own_site_url( string $url ): string|WP_Error {
    $parts  = wp_parse_url( $url );
    $home   = wp_parse_url( home_url() );
    $scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
    $host   = strtolower( (string) ( $parts['host'] ?? '' ) );
    $own    = strtolower( (string) ( $home['host'] ?? '' ) );
    $origin = $own . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
    // Same host AND port: purge plugins send requests to this address (Varnish, Nginx Helper).
    if ( ! is_array( $parts ) || ! in_array( $scheme, [ 'http', 'https' ], true ) || '' === $host || $host !== $own
        || isset( $parts['user'] ) || isset( $parts['pass'] )
        || cowboy_mcp_cache_explicit_port( $parts ) !== cowboy_mcp_cache_explicit_port( (array) $home ) ) {
        return new WP_Error( 'invalid_params', "url must be a full http(s) address on this site ({$origin})." );
    }
    // Some plugins map the path straight onto their cache folder and delete what they find there
    // (SiteGround's file cache followed "../" out of it); WP Fastest Cache dies on "..". Decode until stable.
    $plain = $url;
    for ( $i = 0; $i < 5 && rawurldecode( $plain ) !== $plain; $i++ ) {
        $plain = rawurldecode( $plain );
    }
    // "." segments too: cache plugins resolve them on disk, so /./ is the home page's folder (every
    // cached page below it) and /./sub1/ another site's.
    $plain_path = (string) wp_parse_url( $plain, PHP_URL_PATH );
    if ( rawurldecode( $plain ) !== $plain || str_contains( $plain, '..' ) || preg_match( '#(?:^|/)\.(?:/|$)#', $plain_path ) || false !== stripos( (string) ( $parts['path'] ?? '' ), '%2f' ) || preg_match( '/[\\\\*\x00-\x1f\x7f]/', $plain ) || str_contains( strtolower( $plain ), 'vhp-regex' ) ) {
        return new WP_Error( 'invalid_params', 'url must be a plain page address: no "." or ".." segments, encoded slashes, backslashes, wildcards, control characters, purge modifiers or repeated %-encoding.' );
    }
    // One spelling per address: this site's own scheme, host and port (plugins compare the address
    // with home_url() and map the rest onto cache folders), repeated slashes collapsed, no fragment.
    $path = preg_replace( '#/{2,}#', '/', (string) ( $parts['path'] ?? '' ) );
    $path = '' === $path ? '/' : $path;
    if ( ! cowboy_mcp_cache_url_is_this_site( $path, $origin )
        || ! cowboy_mcp_cache_url_is_this_site( (string) preg_replace( '#/{2,}#', '/', $plain_path ), $origin ) ) {
        return new WP_Error( 'invalid_params', 'url must be an address of this site (' . home_url( '/' ) . '), not another site on the same domain.' );
    }
    return $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' )
        . $path . ( isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '' );
}

/**
 * PRE_DISPATCH for wp_cache_flush: validates scope, post_id and url, so dry runs refuse what the handler refuses.
 */
function cowboy_mcp_cache_check_flush_args( array $args ): array|WP_Error {
    $scope = $args['scope'] ?? 'all';
    if ( ! is_string( $scope ) || ! in_array( $scope, [ 'all', 'post', 'home', 'url' ], true ) ) {
        return new WP_Error( 'invalid_params', 'scope must be "all", "post", "home" or "url".' );
    }
    if ( 'post' === $scope ) {
        // Whole numbers only: "12abc", true and 3351.9 are refused, not cut down to another post's ID.
        $raw     = $args['post_id'] ?? null;
        $post_id = is_bool( $raw ) ? false : filter_var( $raw, FILTER_VALIDATE_INT );
        if ( false === $post_id || $post_id <= 0 ) {
            return new WP_Error( 'invalid_params', 'post_id is required when scope is "post" (a positive whole number).' );
        }
        if ( ! get_post( $post_id ) ) {
            return new WP_Error( 'not_found', "Post #{$post_id} not found." );
        }
        $args['post_id'] = $post_id;
    }
    if ( 'url' === $scope ) {
        $url = is_string( $args['url'] ?? null ) ? trim( $args['url'] ) : '';
        if ( '' === $url ) {
            return new WP_Error( 'invalid_params', 'url is required when scope is "url".' );
        }
        $url = cowboy_mcp_own_site_url( $url );
        if ( is_wp_error( $url ) ) {
            return $url;
        }
        $args['url'] = $url;
    }
    return $args;
}
