<?php
defined( 'ABSPATH' ) || exit;

/* ================================================================
 *  Redirection matching engine — a side-effect-free re-run of the
 *  plugin's front-end lookup (Red_Item::get_for_matched_url() + the
 *  first half of get_match()). Never call Red_Item::get_match(): it
 *  fires redirection_visit, which counts a hit and writes a log row.
 *
 *  Paths are server-relative ("/blog/old-page?x=1"), as Redirection
 *  sees REQUEST_URI and stores sources: on a subfolder install they
 *  include the home path. The protected list is expressed below the
 *  home path (core files also below the siteurl path) and prefixed
 *  with it.
 *
 *  Row shape (candidates(), first_match(), resolve_target(), trace()):
 *  an associative array with the {prefix}redirection_items columns, as
 *  $wpdb->get_results( …, ARRAY_A ) returns them. $extra_rows (rules
 *  of the current call that are not saved yet) use the same keys with
 *  values in their stored form: action_data a plain target string for
 *  match_type url (serialized for the others), match_data the JSON
 *  string. id 0 / absent = unsaved (sorts after saved rows of the same
 *  position, in the order given); the id of a saved row = stands in
 *  for that row (an update). status defaults to enabled; position is
 *  what Redirection would store (COUNT of the group's items on
 *  create). match_url is computed when absent. Objects are cast.
 * ================================================================ */

/**
 * True when $host (and $port, when the URL names one) is this site's, ignoring a leading www. on
 * either side. Ports 80 and 443 count as one (an http/https switch); any other port must be home's
 * (localhost:9999 is another server than localhost:8890).
 */
function cowboy_mcp_redirects_is_own_host( string $host, ?int $port = null ): bool {
    $strip = static function ( string $h ): string {
        $h = strtolower( rtrim( $h, '.' ) );
        return str_starts_with( $h, 'www.' ) ? substr( $h, 4 ) : $h;
    };
    $home = wp_parse_url( home_url() );
    $own  = is_array( $home ) ? (string) ( $home['host'] ?? '' ) : '';
    if ( $own === '' || $strip( $host ) !== $strip( $own ) ) {
        return false;
    }
    $norm = static fn( ?int $p ): ?int => ( null === $p || 80 === $p || 443 === $p ) ? null : $p;
    return $norm( $port ) === $norm( isset( $home['port'] ) ? (int) $home['port'] : null );
}

/**
 * A path or full URL → server-relative path + query (fragment dropped, not decoded).
 * A full http(s) URL on this site (or its www. variant) loses scheme and host;
 * one on another host is a WP_Error `foreign_host`.
 *
 * @return string|WP_Error
 */
function cowboy_mcp_redirects_relative( string $url ) {
    $given = trim( $url );
    $url   = $given;
    $hash  = strpos( $url, '#' );
    if ( $hash !== false ) {
        $url = substr( $url, 0, $hash );
    }
    if ( $url === '' ) {
        return new WP_Error( 'invalid_params', 'Empty URL. Give a path on this site, e.g. /old-page.' );
    }
    if ( str_starts_with( $url, '//' ) || preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $url ) ) {
        $parts  = wp_parse_url( str_starts_with( $url, '//' ) ? 'http:' . $url : $url );
        $scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
        if ( ! in_array( $scheme, [ 'http', 'https' ], true ) || empty( $parts['host'] ) ) {
            return new WP_Error( 'invalid_params', sprintf( '%s is not a web address. Give a path on this site (e.g. /old-page) or a full http(s) URL on this site.', $given ) );
        }
        if ( ! cowboy_mcp_redirects_is_own_host( (string) $parts['host'], isset( $parts['port'] ) ? (int) $parts['port'] : null ) ) {
            return new WP_Error(
                'foreign_host',
                sprintf(
                    '%1$s is on another site (%2$s). Give a path on this site, e.g. /old-page, or a full URL on %3$s.',
                    $given,
                    (string) $parts['host'] . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' ),
                    (string) wp_parse_url( home_url(), PHP_URL_HOST ) . ( wp_parse_url( home_url(), PHP_URL_PORT ) ? ':' . (int) wp_parse_url( home_url(), PHP_URL_PORT ) : '' )
                )
            );
        }
        $path = (string) ( $parts['path'] ?? '' );
        $url  = ( $path === '' ? '/' : $path ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
    }
    return str_starts_with( $url, '/' ) ? $url : '/' . $url;
}

/**
 * The protected path a URL hits, prefixed with the home path (for messages), or null.
 * Compared case-insensitively after Redirection's normalisation (Red_Url_Match: path only,
 * decoded, no trailing slash, lower case), so `/WP-LOGIN.PHP/` and `/wp-login.php?x=1` hit.
 * The home page `/` is protected only without a query string.
 * Core files (/wp-login.php, /wp-admin…, /xmlrpc.php, /wp-cron.php, /wp-signup.php, /wp-activate.php)
 * are protected below both the WordPress (siteurl) path and the home path, since they differ on
 * installs with WordPress in its own directory (Bedrock: home /, siteurl /wp). The home page,
 * /wp-json, rest_route= and the sign-in paths are home-relative.
 * The plain OAuth fallbacks /authorize, /token and /register are not protected: they are ordinary
 * page slugs on many sites, and Cowboy answers them only when the request carries its own marker.
 */
function cowboy_mcp_redirects_protected( string $relative ): ?string {
    $home  = cowboy_mcp_redirects_home_path();
    $qpos  = strpos( $relative, '?' );
    $path  = $qpos === false ? $relative : substr( $relative, 0, $qpos );
    $query = $qpos === false ? '' : substr( $relative, $qpos + 1 );
    // Redirection's escaped query (Red_Url_Path::get_query_before()): a `\?` ahead of any plain `?`
    // starts the query too, so `/wp-login.php\?` is the path /wp-login.php with an empty query.
    if ( $qpos !== false && $qpos > 0 && $relative[ $qpos - 1 ] === '\\' ) {
        $path = substr( $relative, 0, $qpos - 1 );
    }

    if ( stripos( rawurldecode( $query ), 'rest_route=' ) !== false ) {
        return $home . '/?rest_route=';
    }

    $norm = ( new Red_Url_Match( $path === '' ? '/' : $path ) )->get_url();
    // The normalised path below $base ('/' for $base itself), or null when it lies outside $base.
    $below = static function ( string $base ) use ( $norm ): ?string {
        if ( $base === '' ) {
            return $norm;
        }
        $base_norm = ( new Red_Url_Match( $base ) )->get_url();
        if ( $norm === $base_norm ) {
            return '/';
        }
        return str_starts_with( $norm, $base_norm . '/' ) ? substr( $norm, strlen( $base_norm ) ) : null;
    };

    foreach ( array_unique( [ cowboy_mcp_redirects_site_path(), $home ] ) as $base ) {
        $rest = $below( $base );
        if ( $rest === null ) {
            continue;
        }
        if ( $rest === '/wp-admin' || str_starts_with( $rest, '/wp-admin/' ) ) {
            return $base . '/wp-admin';
        }
        if ( in_array( $rest, cowboy_mcp_redirects_core_files(), true ) ) {
            return $base . $rest;
        }
    }

    $rest = $below( $home );
    if ( $rest === null ) {
        return null; // outside the home path: none of the home-relative entries apply
    }
    $hit      = null;
    $rest_hit = cowboy_mcp_redirects_rest_hit( $rest );
    if ( $rest === '/' ) {
        // The bare home page only: a source like /?page_id=12 never catches it (Redirection requires
        // the source's query parameters), so it stays allowed. Regex probes still include /?x=1.
        $hit = $query === '' ? '/' : null;
    } elseif ( $rest_hit !== null ) {
        $hit = $rest_hit;
    } elseif ( $rest === strtolower( Cowboy_MCP_OAuth_Address::SITE_AUTHORIZE_PATH ) ) {
        $hit = $rest;
    } elseif ( Cowboy_MCP_OAuth::is_signin_path( $rest ) && ! in_array( $rest, [ '/authorize', '/token', '/register' ], true ) ) {
        $hit = $rest;
    }
    return $hit === null ? null : $home . $hit;
}

/**
 * Home-relative path of the REST API from rest_url() (so a custom rest_url_prefix counts), normalised
 * like Red_Url_Match (lower case, no trailing slash); null when the REST API is reached by query
 * (?rest_route=, plain permalinks), which protected() covers on its own.
 */
function cowboy_mcp_redirects_rest_path(): ?string {
    $parts = wp_parse_url( rest_url() );
    if ( ! is_array( $parts ) || ! empty( $parts['query'] ) ) {
        return null;
    }
    $path = (string) ( $parts['path'] ?? '' );
    $norm = ( new Red_Url_Match( $path === '' ? '/' : $path ) )->get_url();
    $home = cowboy_mcp_redirects_home_path();
    if ( $home !== '' ) {
        $home_norm = ( new Red_Url_Match( $home ) )->get_url();
        if ( ! str_starts_with( $norm, $home_norm . '/' ) ) {
            return null;
        }
        $norm = substr( $norm, strlen( $home_norm ) );
    }
    return $norm === '/' ? null : $norm;
}

/** REST prefixes below the home path: /wp-json, rest_url()'s path, and both behind /index.php (PATH_INFO). */
function cowboy_mcp_redirects_rest_prefixes(): array {
    $prefixes = [ '/wp-json' ];
    $custom   = cowboy_mcp_redirects_rest_path();
    if ( $custom !== null ) {
        $prefixes[] = $custom;
    }
    foreach ( $prefixes as $prefix ) {
        $prefixes[] = '/index.php' . $prefix;
    }
    return array_values( array_unique( $prefixes ) );
}

/** The REST prefix a normalised home-relative path falls under, or null. */
function cowboy_mcp_redirects_rest_hit( string $rest ): ?string {
    foreach ( cowboy_mcp_redirects_rest_prefixes() as $prefix ) {
        if ( $rest === $prefix || str_starts_with( $rest, $prefix . '/' ) ) {
            return $prefix;
        }
    }
    return null;
}

/** Core entry files protected below both the siteurl and the home path (lower case, as normalised). */
function cowboy_mcp_redirects_core_files(): array {
    return [ '/wp-login.php', '/xmlrpc.php', '/wp-cron.php', '/wp-signup.php', '/wp-activate.php' ];
}

/**
 * Every protected path in four forms (as is, trailing slash toggled, with a query, upper-cased),
 * prefixed with the home path (core files and /wp-admin also with the siteurl path): the probe list
 * regex sources are tested against. The core paths also come with the login-flow queries WordPress
 * itself sends (redirect_to, logout, lost password…) and a generic one. Memoised per request, keyed
 * on the home, siteurl and REST addresses.
 *
 * @return string[]
 */
function cowboy_mcp_redirects_probe_paths(): array {
    static $memo = [];
    $key = home_url() . '|' . site_url() . '|' . rest_url();
    if ( isset( $memo[ $key ] ) ) {
        return $memo[ $key ];
    }
    $home  = cowboy_mcp_redirects_home_path();
    $bases = [
        '/', '/wp-admin', '/wp-login.php', '/?rest_route=/', '/xmlrpc.php', '/wp-cron.php',
        '/wp-signup.php', '/wp-activate.php', Cowboy_MCP_OAuth_Address::SITE_AUTHORIZE_PATH,
        '/cowboy-mcp-oauth/authorize', '/cowboy-mcp-oauth/hub',
        '/.well-known/oauth-protected-resource', '/.well-known/oauth-authorization-server',
        '/.well-known/openid-configuration',
    ];
    // The REST API by query (plain permalinks: rest_url() is /index.php?rest_route=/), and this
    // plugin's endpoint in every REST form, so a pattern aimed at the endpoint alone is caught too.
    $bases[] = '/index.php?rest_route=/';
    foreach ( array_merge( cowboy_mcp_redirects_rest_prefixes(), [ '/?rest_route=', '/index.php?rest_route=' ] ) as $prefix ) {
        $bases[] = $prefix . '/cowboy-mcp/v1/endpoint';
    }
    $bases = array_merge( $bases, cowboy_mcp_redirects_rest_prefixes() );
    // Real REST routes (a pattern can require a route below the prefix), by path and by query.
    foreach ( array_merge( cowboy_mcp_redirects_rest_prefixes(), [ '/?rest_route=', '/index.php?rest_route=' ] ) as $prefix ) {
        $bases[] = $prefix . '/wp/v2/posts';
        $bases[] = $prefix . '/wp/v2/users/me?_locale=user';
    }
    if ( $home === '' ) {
        // RFC 9728 / RFC 8414 path-insertion forms, served only at the domain root.
        $endpoint = untrailingslashit( (string) wp_parse_url( rest_url( 'cowboy-mcp/v1/endpoint' ), PHP_URL_PATH ) );
        if ( $endpoint !== '' ) {
            $bases[] = '/.well-known/oauth-protected-resource' . $endpoint;
        }
        $site = Cowboy_MCP_OAuth_Address::site_issuer();
        $site = $site ? untrailingslashit( (string) wp_parse_url( $site, PHP_URL_PATH ) ) : '';
        if ( $site !== '' ) {
            $bases[] = '/.well-known/oauth-authorization-server' . $site;
        }
    }

    $fulls = array_map( static fn( string $base ): string => $home . $base, $bases );
    $site  = cowboy_mcp_redirects_site_path();
    // Screens below /wp-admin (a pattern can require a file name or a query there).
    $admin_pages = [
        '/wp-admin/admin-ajax.php', '/wp-admin/admin-post.php', '/wp-admin/index.php', '/wp-admin/profile.php',
        '/wp-admin/plugins.php', '/wp-admin/options-general.php', '/wp-admin/post.php?post=1&action=edit',
        '/wp-admin/admin.php?page=cowboy-mcp',
    ];
    foreach ( array_unique( [ $home, $site ] ) as $base ) {
        foreach ( $admin_pages as $page ) {
            $fulls[] = $base . $page;
        }
    }
    if ( $site !== $home ) {
        foreach ( array_merge( [ '/wp-admin' ], cowboy_mcp_redirects_core_files() ) as $core ) {
            $fulls[] = $site . $core;
        }
    }

    $out = [];
    foreach ( $fulls as $full ) {
        $qpos  = strpos( $full, '?' );
        $path  = $qpos === false ? $full : substr( $full, 0, $qpos );
        $query = $qpos === false ? '' : substr( $full, $qpos );
        $out[] = $full;
        $toggled = str_ends_with( $path, '/' ) ? substr( $path, 0, -1 ) : $path . '/';
        if ( $toggled !== '' ) {
            $out[] = $toggled . $query;
        }
        $out[] = $query === '' ? $path . '?x=1' : $full . '&x=1';
        $out[] = strtoupper( $full );
    }

    // wp_login_url() and auth_redirect() send redirect_to as a full URL, encoded or not. The rest are
    // the queries core really sends, in its parameter order: the password-reset link
    // (retrieve_password()), the logout link (wp_logout_url()), the language switcher, the
    // privacy-request confirmation (wp_send_user_request()) and spawn_cron()'s %.22F timestamp.
    // Each also comes with one more parameter after it, so a pattern needing a longer query is caught.
    $admin   = admin_url();
    $key     = 'AbCdEf0123456789GhIj';
    $queries = [
        '?redirect_to=%2Fwp-admin%2F&reauth=1', '?redirect_to=/wp-admin/&reauth=1', '?action=logout',
        '?action=lostpassword', '?action=rp', '?loggedout=true', '?interim-login=1', '?cmcp_probe=1',
        '?redirect_to=' . rawurlencode( $admin ) . '&reauth=1', '?redirect_to=' . $admin . '&reauth=1',
        '?action=resetpass', '?action=register', '?action=postpass', '?action=confirmaction',
        '?checkemail=confirm', '?checkemail=registered', '?doing_wp_cron=1765432100.1234567890', '?rsd',
        "?login=admin&key={$key}&action=rp", "?login=admin&key={$key}&action=rp&wp_lang=en_US",
        "?action=rp&key={$key}&login=admin", '?action=lostpassword&error=expiredkey',
        '?action=logout&_wpnonce=0a1b2c3d4e', '?action=logout&redirect_to=%2F&_wpnonce=0a1b2c3d4e',
        '?wp_lang=en_US', "?action=confirmaction&request_id=1&confirm_key={$key}",
        '?doing_wp_cron=1765432100.1234567890123456789012', '?redirect_to=%2F&interim-login=1&wp_lang=en_US',
    ];
    foreach ( array_unique( [ $home, $site ] ) as $base ) {
        foreach ( array_merge( [ '/wp-admin', '/wp-admin/' ], cowboy_mcp_redirects_core_files() ) as $core ) {
            foreach ( $queries as $q ) {
                $out[] = $base . $core . $q;
                $out[] = $base . $core . $q . '&x=1';
            }
        }
    }
    $memo[ $key ] = array_values( array_unique( $out ) );
    return $memo[ $key ];
}

/** match_url as Redirection's sanitizer computes it (redirect-sanitizer.php: 'regex', or Red_Url_Match with/without params). */
function cowboy_mcp_redirects_match_url( array $row ): string {
    $item = new Red_Item( $row );
    if ( $item->is_regex() ) {
        return 'regex';
    }
    $match = new Red_Url_Match( $item->get_url() );
    return $item->source_flags && $item->source_flags->is_query_exact_order() ? $match->get_url_with_params() : $match->get_url();
}

/**
 * Every enabled regex row (match_url 'regex'), the part of Redirection's lookup that is the same for
 * every URL. Callers that look up many URLs in one go (the write checks, check_url, the 404 log) load
 * it once and pass it to candidates() / first_match() / trace().
 *
 * @return array[] Rows.
 */
function cowboy_mcp_redirects_regex_rows(): array {
    global $wpdb;
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Redirection's own table; value prepared.
    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}redirection_items WHERE match_url = 'regex' AND status = 'enabled' LIMIT %d", 20000 ), ARRAY_A );
    return is_array( $rows ) ? $rows : [];
}

/**
 * Enabled rows Redirection would consider for a (decoded) request path, in its order: position, then id.
 * The query mirrors get_for_matched_url(): match_url IN (path, path+query, 'regex'). It does not
 * join groups (a disabled group cascades to its items) and reads the database, not the redirect cache.
 *
 * @param string       $relative   Decoded server-relative path + query.
 * @param array[]      $extra_rows Unsaved rows, same shape (see file header).
 * @param array[]|null $regex_rows Preloaded cowboy_mcp_redirects_regex_rows(): only the plain rows (indexed
 *                                 match_url lookup) are then read here. Null reads both, as before.
 * @return array[] Rows.
 */
function cowboy_mcp_redirects_candidates( string $relative, array $extra_rows = [], ?array $regex_rows = null ): array {
    global $wpdb;
    $match   = new Red_Url_Match( $relative );
    $without = $match->get_url();
    $with    = $match->get_url_with_params();

    if ( $regex_rows === null ) {
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Redirection's own table; values prepared.
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}redirection_items WHERE match_url IN (%s, %s, 'regex') AND status = 'enabled' LIMIT %d", $without, $with, 20000 ), ARRAY_A );
    } else {
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Redirection's own table; values prepared.
        $plain = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}redirection_items WHERE match_url IN (%s, %s) AND status = 'enabled' LIMIT %d", $without, $with, 20000 ), ARRAY_A );
        $rows  = array_merge( is_array( $plain ) ? $plain : [], $regex_rows );
    }

    $list = [];
    foreach ( (array) $rows as $row ) {
        $list[ 'id:' . (int) $row['id'] ] = $row;
    }
    $keys = [ strtolower( $without ), strtolower( $with ) ];
    foreach ( array_values( $extra_rows ) as $n => $row ) {
        $row = (array) $row;
        $id  = (int) ( $row['id'] ?? 0 );
        if ( $id > 0 ) {
            unset( $list[ 'id:' . $id ] ); // the unsaved version stands in for the stored one
        }
        $row['status'] = (string) ( $row['status'] ?? 'enabled' );
        if ( $row['status'] !== 'enabled' ) {
            continue;
        }
        $row['match_url'] = isset( $row['match_url'] ) && is_string( $row['match_url'] ) && $row['match_url'] !== '' ? $row['match_url'] : cowboy_mcp_redirects_match_url( $row );
        if ( $row['match_url'] !== 'regex' && ! in_array( strtolower( $row['match_url'] ), $keys, true ) ) {
            continue;
        }
        $list[ 'extra:' . $n ] = $row;
    }

    $list = array_values( $list );
    usort(
        $list,
        static function ( array $a, array $b ): int {
            $pa = (int) ( $a['position'] ?? 0 );
            $pb = (int) ( $b['position'] ?? 0 );
            if ( $pa !== $pb ) {
                return $pa <=> $pb;
            }
            $ia = (int) ( $a['id'] ?? 0 ) ?: PHP_INT_MAX;
            $ib = (int) ( $b['id'] ?? 0 ) ?: PHP_INT_MAX;
            return $ia <=> $ib; // equal (two unsaved rows) keeps input order: usort is stable on PHP 8
        }
    );
    return $list;
}

/**
 * A row's Red_Item and the Red_Url of its source. Regex rows come back for every URL a call looks up,
 * so theirs are kept for the request, keyed by id and reused only while the row is identical (an
 * unsaved version of a stored rule has the same id but other values). Both objects are stateless here.
 *
 * @return array{0: Red_Item, 1: Red_Url}
 */
function cowboy_mcp_redirects_red( array $row ): array {
    static $memo = [];
    $id   = (int) ( $row['id'] ?? 0 );
    $keep = $id > 0 && ! empty( $row['regex'] );
    if ( $keep && isset( $memo[ $id ] ) && $memo[ $id ][0] === $row ) {
        return $memo[ $id ][1];
    }
    $item = new Red_Item( $row );
    $pair = [ $item, new Red_Url( $item->get_url() ) ];
    if ( $keep ) {
        $memo[ $id ] = [ $row, $pair ];
    }
    return $pair;
}

/**
 * The first rule that would fire for a (decoded) request path, without running it.
 * Each candidate's source is tested with the pure Red_Url::is_match(). Rules with another
 * match_type (login, cookie, referrer…) whose source matches go into `conditional`: they may or
 * may not fire depending on the visitor, and the search goes on. A redirect rule whose target
 * resolves empty is skipped, as Redirection skips it.
 *
 * @param string       $relative   Decoded server-relative path + query.
 * @param array[]      $extra_rows Unsaved rows, same shape (see file header).
 * @param array[]|null $regex_rows Preloaded enabled regex rows (see candidates()); null reads them.
 * @return array{match: array|null, conditional: array[]}
 */
function cowboy_mcp_redirects_first_match( string $relative, array $extra_rows = [], ?array $regex_rows = null ): array {
    $conditional = [];
    foreach ( cowboy_mcp_redirects_candidates( $relative, $extra_rows, $regex_rows ) as $row ) {
        [ $item, $source ] = cowboy_mcp_redirects_red( $row );
        if ( $item->source_flags === null || ! $source->is_match( $relative, $item->source_flags ) ) {
            continue;
        }
        if ( $item->get_match_type() !== 'url' ) {
            $conditional[] = $row;
            continue;
        }
        if ( $item->action === null || $item->match === null ) {
            continue; // unknown action or matcher: get_match() returns false
        }
        if ( $item->action->needs_target() && cowboy_mcp_redirects_resolve_target( $row, $relative ) === null ) {
            continue;
        }
        return [ 'match' => $row, 'conditional' => $conditional ];
    }
    return [ 'match' => null, 'conditional' => $conditional ];
}

/**
 * Where a rule sends a (decoded) request path: regex back-references applied by Red_Regex
 * (same '@…@s' delimiter rule as matching), Redirection's guard against a capture producing
 * //other-host, and `pass` query handling. Null for rules without a target (error, nothing,
 * random) or an empty target. The redirection_url_target filter (target shortcodes such as
 * [userid]) is not applied: third-party filters may have side effects.
 */
function cowboy_mcp_redirects_resolve_target( array $row, string $relative ): ?string {
    $item = cowboy_mcp_redirects_red( $row )[0];
    if ( $item->action === null || $item->match === null || $item->source_flags === null || ! $item->action->needs_target() ) {
        return null;
    }
    $target = $item->match->get_target_url( $relative, $item->get_url(), $item->source_flags, true );
    if ( ! is_string( $target ) || $target === '' ) {
        return null;
    }
    $target = Red_Url_Query::add_to_target( $target, $relative, $item->source_flags );
    return $target === '' ? null : (string) $target;
}

/** True where Redirection's front end never runs: its protected REST prefix, and wp-admin under the siteurl path (is_admin()). */
function cowboy_mcp_redirects_not_served( string $decoded ): bool {
    if ( function_exists( 'red_get_rest_api' ) ) {
        $rest = wp_parse_url( red_get_rest_api() );
        if ( is_array( $rest ) && isset( $rest['path'] ) ) {
            $prefix = $rest['path'] . ( isset( $rest['query'] ) ? '?' . $rest['query'] : '' );
            if ( str_starts_with( $decoded, $prefix ) ) {
                return true;
            }
        }
    }
    return str_starts_with( $decoded, cowboy_mcp_redirects_site_path() . '/wp-admin/' );
}

/**
 * What happens when a visitor opens a URL: the first matching rule, then each target on this site
 * looked up again, up to 10 hops. The URL is decoded once, as Redirection
 * decodes REQUEST_URI. `loop` is true when a hop leads back to a URL already visited (final_url is
 * then null). `final_code` is the HTTP code of a non-redirect rule (e.g. 410) answering the final
 * URL, else null. match / conditional are rows (see file header); hops are
 * {from, to, code, redirect_id}.
 *
 * @param string       $relative   Server-relative path + query (cowboy_mcp_redirects_relative()).
 * @param array[]      $extra_rows Unsaved rows, same shape (see file header).
 * @param array[]|null $regex_rows Preloaded enabled regex rows (see candidates()); null reads them on every hop.
 */
function cowboy_mcp_redirects_trace( string $relative, array $extra_rows = [], ?array $regex_rows = null ): array {
    $current = rawurldecode( $relative );
    $out     = [
        'url'         => $relative,
        'protected'   => cowboy_mcp_redirects_protected( $current ),
        'match'       => null,
        'final_url'   => $current,
        'final_code'  => null,
        'hops'        => [],
        'loop'        => false,
        'conditional' => [],
    ];
    $seen = [ $current => true ];

    while ( ! cowboy_mcp_redirects_not_served( $current ) ) {
        $found = cowboy_mcp_redirects_first_match( $current, $extra_rows, $regex_rows );
        if ( ! $out['hops'] ) {
            $out['match']       = $found['match'];
            $out['conditional'] = $found['conditional'];
        }
        $row = $found['match'];
        if ( $row === null ) {
            break;
        }
        $target = ( $row['action_type'] ?? '' ) === 'url' ? cowboy_mcp_redirects_resolve_target( $row, $current ) : null;
        if ( $target === null ) {
            $out['final_code'] = (int) ( $row['action_code'] ?? 0 ) ?: null; // error / nothing / pass / random answer here
            break;
        }
        if ( count( $out['hops'] ) >= 10 ) {
            break;
        }
        $out['hops'][]    = [
            'from'        => $current,
            'to'          => $target,
            'code'        => (int) ( $row['action_code'] ?? 0 ),
            'redirect_id' => (int) ( $row['id'] ?? 0 ) ?: null,
        ];
        $out['final_url'] = $target;

        $next = cowboy_mcp_redirects_relative( $target );
        if ( is_wp_error( $next ) ) {
            break; // leaves this site
        }
        $next = rawurldecode( $next );
        if ( isset( $seen[ $next ] ) ) {
            $out['loop']      = true;
            $out['final_url'] = null;
            break;
        }
        $seen[ $next ] = true;
        $current       = $next;
    }
    return $out;
}
