<?php
defined( 'ABSPATH' ) || exit;

/* ================================================================
 *  Write checks for wp_redirects_create / update / delete. They run
 *  from call_tool()'s PRE_DISPATCH, so a dry run refuses exactly what
 *  a real call refuses. See the spec's "Checks" section.
 *
 *  1 protected sources · 2 invalid regex · 3 loops · 4 writable
 *  groups · 5 conditional rules; plus warnings (chains, shadowed
 *  rules). What a call changes decides which checks run.
 *
 *  Agent-facing field names (source, target, code, regex, query,
 *  case_sensitive, ignore_trailing_slash, title, group_id, enabled)
 *  are mapped to Redirection's create()/update() detail format here.
 *  Rows passed to the matching engine use the stored form described
 *  in match.php; this file tags the rows of the current call with
 *  `_cmcp_item` (the item's index) so results can name them.
 * ================================================================ */

/** Fields one redirect item may carry. */
function cowboy_mcp_redirects_item_fields(): array {
    return [ 'source', 'target', 'code', 'regex', 'query', 'case_sensitive', 'ignore_trailing_slash', 'title', 'group_id', 'enabled', 'example_url' ];
}

/** array_is_list() for PHP 8.0. */
function cowboy_mcp_redirects_is_list( array $a ): bool {
    return $a === [] || array_keys( $a ) === range( 0, count( $a ) - 1 );
}

/**
 * Values that stay the same for one check (group rows, the default group), loaded once and reused
 * for every item. The check entry points and validate() start with a fresh memo (pass null), so a
 * later check never sees groups from before a write.
 */
function cowboy_mcp_redirects_check_memo( ?string $key, ?callable $load = null ): mixed {
    static $memo = [];
    if ( $key === null ) {
        $memo = [];
        return null;
    }
    if ( ! array_key_exists( $key, $memo ) ) {
        $memo[ $key ] = $load ? $load() : null;
    }
    return $memo[ $key ];
}

/** Codes agents may set: redirects (action url) and the two "answer here" codes (action error). */
function cowboy_mcp_redirects_codes(): array {
    return [ 301 => 'url', 302 => 'url', 303 => 'url', 307 => 'url', 308 => 'url', 404 => 'error', 410 => 'error' ];
}

/** A source as Redirection will store it (Red_Item_Sanitize::sanitize_url(): kses strip, leading /, rawurldecode). */
function cowboy_mcp_redirects_stored_url( string $url, bool $regex ): string {
    return (string) ( new Red_Item_Sanitize() )->sanitize_url( $url, $regex );
}

/**
 * PHP's reason a pattern fails to compile the way Redirection compiles it at runtime
 * (Red_Regex: '@' delimiters, @ escaped, s modifier, i when case-insensitive), or null.
 */
function cowboy_mcp_redirects_regex_error( string $pattern, bool $case_sensitive ): ?string {
    $regex   = '@' . str_replace( '@', '\\@', rawurldecode( $pattern ) ) . '@s' . ( $case_sensitive ? '' : 'i' );
    $message = null;
    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- captures preg's compile warning, restored below.
    set_error_handler(
        static function ( int $errno, string $errstr ) use ( &$message ): bool {
            $message = $errstr;
            return true;
        }
    );
    try {
        $result = preg_match( $regex, '' );
    } finally {
        restore_error_handler();
    }
    if ( $result !== false ) {
        return null;
    }
    if ( ! is_string( $message ) || $message === '' ) {
        $message = preg_last_error_msg();
    }
    return (string) preg_replace( '/^(?:preg_match\(\):\s*)?(?:Compilation failed:\s*)?/i', '', $message );
}

/** Why a protected path matters, for messages. $hit is what cowboy_mcp_redirects_protected() returned. */
function cowboy_mcp_redirects_protected_reason( string $hit ): string {
    $h    = strtolower( $hit );
    $rest = str_contains( $h, 'rest_route' ) || in_array( substr( $h, strlen( cowboy_mcp_redirects_home_path() ) ), cowboy_mcp_redirects_rest_prefixes(), true );
    return match ( true ) {
        str_contains( $h, 'wp-login.php' )                                      => 'the login page, so nobody could log in',
        str_contains( $h, '/wp-admin' )                                         => 'the dashboard (wp-admin), so nobody could manage the site',
        $rest                                                                   => 'the REST API, which the block editor, plugins and this connection need',
        str_contains( $h, 'xmlrpc.php' )                                        => 'xmlrpc.php, which apps and services use to reach the site',
        str_contains( $h, 'wp-cron.php' )                                       => 'wp-cron.php, which runs the site\'s scheduled tasks',
        str_contains( $h, 'wp-signup.php' ) || str_contains( $h, 'wp-activate.php' ) => 'the sign-up and account activation pages',
        str_contains( $h, '.well-known' ) || str_contains( $h, 'cowboy-mcp-oauth' ) => 'one of this plugin\'s sign-in addresses, so AI apps could no longer connect',
        rtrim( $h, '/' ) === strtolower( cowboy_mcp_redirects_home_path() )     => 'the home page, so visitors could never see it',
        default                                                                 => 'a protected WordPress address',
    };
}

/**
 * True for a plain source on the home path's /index.php that matches any query (query ignore or pass):
 * it also catches /index.php?rest_route=…, the REST API's address under plain permalinks.
 *
 * @param Red_Source_Flags|\Redirection\Url\SourceFlags $flags Redirection 5.11 returns the namespaced class from Red_Item::$source_flags.
 */
function cowboy_mcp_redirects_index_any_query( string $url, Red_Source_Flags|\Redirection\Url\SourceFlags $flags ): bool {
    if ( $flags->is_query_exact() || $flags->is_query_exact_order() ) {
        return false;
    }
    return ( new Red_Url_Match( $url ) )->get_url() === ( new Red_Url_Match( cowboy_mcp_redirects_home_path() . '/index.php' ) )->get_url();
}

/** What a conditional rule depends on, by Redirection match type. */
function cowboy_mcp_redirects_condition_label( string $type ): string {
    $labels = [
        'login'    => 'the visitor\'s login state',
        'role'     => 'the visitor\'s role',
        'referrer' => 'the referring page',
        'agent'    => 'the visitor\'s browser (user agent)',
        'cookie'   => 'a cookie',
        'header'   => 'a request header',
        'custom'   => 'a custom filter',
        'server'   => 'the server name',
        'ip'       => 'the visitor\'s IP address',
        'page'     => 'the page being a 404',
        'language' => 'the visitor\'s language',
    ];
    return $labels[ $type ] ?? "a '{$type}' condition";
}

/** Refusal message for a group agents may not write to, or null for a WordPress group (and, with $missing_ok, a deleted one). */
function cowboy_mcp_redirects_group_error( int $group_id, bool $missing_ok = false ): ?string {
    foreach ( cowboy_mcp_redirects_check_memo( 'groups', 'cowboy_mcp_redirects_group_rows' ) as $row ) {
        if ( (int) $row->id !== $group_id ) {
            continue;
        }
        $label = sprintf( "group %d '%s'", $group_id, (string) $row->name );
        $fix   = ' Use a WordPress group (see wp_redirects_list) or edit it in wp-admin › Redirection.';
        return match ( (int) $row->module_id ) {
            1       => null,
            2       => "Refused: {$label} writes the site's .htaccess file, which Cowboy MCP doesn't change." . $fix,
            3       => "Refused: {$label} is an Nginx group (rules exported for the server's configuration), which Cowboy MCP doesn't change." . $fix,
            default => "Refused: {$label} is not a WordPress group, so Cowboy MCP doesn't change it." . $fix,
        };
    }
    return $missing_ok ? null : "Refused: group {$group_id} does not exist. Pick a group from the groups summary of wp_redirects_list.";
}

/**
 * The first construct in a regex outside the safe subset regex sources may use, or null when
 * every part is in it. The subset: plain characters; a backslash followed by one digit, one of
 * d D w W s S h H v V b B, or one ASCII punctuation character (also inside [...]); POSIX
 * [:name:] classes; and groups opened by ( (?: (?= (?! . Everything else (\c, \K, \Q…\E, \x{…},
 * inline options, named groups, (*VERB) items, recursion, comments…) is refused, so every escape is
 * exactly two bytes and regex_branches() reads the structure as PCRE does. Lookbehinds are not in
 * the subset: Redirection's save turns their < into &lt; (or cuts the source there), and
 * normalize_item() refuses them with their own message before this runs.
 */
function cowboy_mcp_redirects_regex_unsafe( string $p ): ?string {
    $len      = strlen( $p );
    $in_class = false;
    for ( $i = 0; $i < $len; $i++ ) {
        $c = $p[ $i ];
        if ( $c === '\\' ) {
            $n = $p[ $i + 1 ] ?? '';
            if ( $n === '' || ! ( ctype_digit( $n ) || str_contains( 'dDwWsShHvVbB', $n ) || ctype_punct( $n ) ) ) {
                return preg_match( '/\G\\\\./su', $p, $m, 0, $i ) ? $m[0] : '\\' . $n;
            }
            $i++;
        } elseif ( $in_class ) {
            if ( $c === ']' ) {
                $in_class = false;
            } elseif ( $c === '[' && preg_match( '/\G\[:\^?[a-z]+:\]/', $p, $m, 0, $i ) ) {
                $i += strlen( $m[0] ) - 1;
            }
        } elseif ( $c === '[' ) {
            $in_class = true;
            $i       += ( $p[ $i + 1 ] ?? '' ) === '^' ? 1 : 0;
            $i       += ( $p[ $i + 1 ] ?? '' ) === ']' ? 1 : 0; // a leading ] is literal
        } elseif ( $c === '(' && ( $p[ $i + 1 ] ?? '' ) === '*' ) {
            preg_match( '/\G\(\*[^)]{0,30}\)?/', $p, $m, 0, $i );
            return $m[0];
        } elseif ( $c === '(' && ( $p[ $i + 1 ] ?? '' ) === '?' && ! preg_match( '/\G\(\?[:=!]/', $p, $m, 0, $i ) ) {
            preg_match( "/\\G\\(\\?[^)>:'|(]{0,30}[)>:'|(]?/", $p, $m, 0, $i );
            return $m[0];
        }
    }
    return null;
}

/**
 * The top-level alternatives of a regex: split at | outside groups, character classes (with a
 * leading ] and POSIX [:name:]) and escapes. Exact for patterns in the safe subset
 * (regex_unsafe() returns null), where every escape is two bytes; callers check that first.
 */
function cowboy_mcp_redirects_regex_branches( string $p ): array {
    $branches = [];
    $start    = 0;
    $depth    = 0;
    $len      = strlen( $p );
    for ( $i = 0; $i < $len; $i++ ) {
        $c = $p[ $i ];
        if ( $c === '\\' ) {
            $i++;
        } elseif ( $c === '[' ) {
            $i++;
            $i += ( $p[ $i ] ?? '' ) === '^' ? 1 : 0;
            $i += ( $p[ $i ] ?? '' ) === ']' ? 1 : 0; // a leading ] is literal
            for ( ; $i < $len && $p[ $i ] !== ']'; $i++ ) {
                if ( $p[ $i ] === '\\' ) {
                    $i++;
                } elseif ( $p[ $i ] === '[' && preg_match( '/\G\[:\^?[a-z]+:\]/', $p, $m, 0, $i ) ) {
                    $i += strlen( $m[0] ) - 1;
                }
            }
        } elseif ( $c === '(' ) {
            $depth++;
        } elseif ( $c === ')' ) {
            $depth = max( 0, $depth - 1 );
        } elseif ( $c === '|' && $depth === 0 ) {
            $branches[] = substr( $p, $start, $i - $start );
            $start      = $i + 1;
        }
    }
    $branches[] = (string) substr( $p, $start );
    return $branches;
}

/**
 * Whether every top-level alternative of a regex ends with an unescaped $ (so nothing of the URL
 * is left after the match). A pattern outside the safe subset is never counted: its last $ may
 * not be an anchor (\c$, (*ACCEPT)$).
 */
function cowboy_mcp_redirects_regex_ends_anchored( string $pattern ): bool {
    if ( cowboy_mcp_redirects_regex_unsafe( $pattern ) !== null ) {
        return false;
    }
    foreach ( cowboy_mcp_redirects_regex_branches( $pattern ) as $branch ) {
        if ( preg_match( '/(?<!\\\\)(?:\\\\\\\\)*\$$/', $branch ) !== 1 ) {
            return false;
        }
    }
    return true;
}

/** A redirect target with a path of its own: a relative path other than a bare /, or a full URL with / right after the host. */
function cowboy_mcp_redirects_target_has_path( string $target ): bool {
    if ( preg_match( '#^[a-z][a-z0-9+.\-]*:#i', $target ) ) {
        return preg_match( '#^https?://[^/?\#\\\\]+/#i', $target ) === 1;
    }
    return $target !== '/';
}

/** The literal start of a regex up to its first metacharacter ('' when it doesn't start with /). */
function cowboy_mcp_redirects_literal_prefix( string $pattern ): string {
    $p      = str_starts_with( $pattern, '^' ) ? substr( $pattern, 1 ) : $pattern;
    $len    = strcspn( $p, '\\.*+?()[]{}|$^' );
    $prefix = substr( $p, 0, $len );
    if ( $len < strlen( $p ) && in_array( $p[ $len ], [ '?', '*', '{' ], true ) ) {
        $prefix = substr( $prefix, 0, -1 ); // the quantifier makes the last literal optional
    }
    return str_starts_with( $prefix, '/' ) ? $prefix : '';
}

/**
 * The literal start of one regex alternative (after its ^), escaped punctuation unescaped: what
 * every URL it matches begins with. Stops at the first class, group or other metacharacter; a
 * character made optional by ?, * or {n,m} is left out. For patterns in the safe subset.
 */
function cowboy_mcp_redirects_literal_start( string $branch ): string {
    $p   = str_starts_with( $branch, '^' ) ? substr( $branch, 1 ) : $branch;
    $len = strlen( $p );
    $out = '';
    for ( $i = 0; $i < $len; ) {
        if ( $p[ $i ] === '\\' ) {
            $char = $p[ $i + 1 ] ?? '';
            if ( $char === '' || ! ctype_punct( $char ) ) {
                break; // \d, \w, \s…: a class, not a literal
            }
            $step = 2;
        } elseif ( strpbrk( $p[ $i ], '.*+?()[]{}|$^' ) !== false ) {
            break;
        } else {
            $char = $p[ $i ];
            $step = 1;
        }
        $next = $p[ $i + $step ] ?? '';
        if ( $next === '?' || $next === '*' || $next === '{' ) {
            break;
        }
        $out .= $char;
        if ( $next === '+' ) {
            break;
        }
        $i += $step;
    }
    return $out;
}

/**
 * Whether a regex source catches a protected path: [what it catches, the protected path] or null.
 * Two tests: the probe list (protected paths with the queries WordPress sends), and the literal
 * start of every alternative: a pattern whose fixed start is already a protected path (such as
 * ^/wp-login\.php\?login=) can only match URLs there, whatever shape of query it needs.
 *
 * @param Red_Source_Flags|\Redirection\Url\SourceFlags $flags Redirection 5.11 returns the namespaced class from Red_Item::$source_flags.
 * @return array{0: string, 1: string}|null
 */
function cowboy_mcp_redirects_regex_protected_hit( string $url, Red_Source_Flags|\Redirection\Url\SourceFlags $flags ): ?array {
    $source = new Red_Url( $url );
    $home   = cowboy_mcp_redirects_home_path();
    foreach ( cowboy_mcp_redirects_probe_paths() as $probe ) {
        if ( $source->is_match( $probe, $flags ) ) {
            return [ $probe, cowboy_mcp_redirects_protected( $probe ) ?? $home . '/' ];
        }
    }
    if ( cowboy_mcp_redirects_regex_unsafe( $url ) !== null ) {
        return null;
    }
    foreach ( cowboy_mcp_redirects_regex_branches( $url ) as $branch ) {
        $start = cowboy_mcp_redirects_literal_start( $branch );
        $hit   = $start === '' ? null : cowboy_mcp_redirects_protected( $start );
        // A start of / alone (or the home path) is any page, not the home page itself.
        if ( $hit !== null && $hit !== $home . '/' ) {
            return [ $start . '…', $hit ];
        }
    }
    return null;
}

/**
 * A target as Redirection's URL matcher stores it (URL_Match::save() → Red_Match::sanitize_url(),
 * after the sanitizer's trim): cut at the first CR/LF/TAB, Unicode control and format characters
 * (U+00AD, U+200B, U+FEFF…) removed. Null when it is not valid UTF-8 (Redirection would store '').
 * With $cut false nothing is cut: the raw stored bytes, as they run until Redirection re-saves the rule.
 */
function cowboy_mcp_redirects_stored_target( string $target, bool $cut = true ): ?string {
    $target = $cut ? (string) preg_replace( "/[\r\n\t].*?$/s", '', trim( $target ) ) : trim( $target );
    $clean  = preg_replace( '/[^\PC\s]/u', '', $target );
    return is_string( $clean ) ? $clean : null;
}

/**
 * A message when a redirect target is not allowed, or null. The target is judged as Redirection will
 * store it (cowboy_mcp_redirects_stored_target()), or with $cut false as the raw bytes. It must begin
 * with a literal path (/, not //) or a literal http(s)://host: a back-reference at the start or in the
 * host would let a visitor choose where the redirect leads (/go/https://evil.example → https://evil.example).
 */
function cowboy_mcp_redirects_target_error( string $target, bool $cut = true ): ?string {
    $stored = cowboy_mcp_redirects_stored_target( $target, $cut );
    if ( $stored === null ) {
        return 'Refused: the target is not valid UTF-8 text. Give a path such as /new-page or a full http(s) URL.';
    }
    if ( $stored === '' ) {
        return 'The target is empty once Redirection removes line breaks and invisible characters. Give a path such as /new-page or a full http(s) URL.';
    }
    $target = $stored;
    $label  = addcslashes( $target, "\0..\37\177" ); // a raw target may hold a tab or line break
    if ( preg_match( '/^(?:\$\{?\d|\\\\\d)/', $target ) ) {
        return "Refused: the target {$label} starts with a back-reference, so a visitor could choose where it leads (e.g. /go/https://evil.example). Start it with a path such as /new/\$1 or a full URL such as https://example.com/\$1.";
    }
    // Browsers read a backslash as a slash and drop control characters and spaces.
    $check = (string) preg_replace( '/[\x00-\x20\x7F]/', '', str_replace( '\\', '/', $target ) );
    if ( str_starts_with( $check, '//' ) ) {
        return "Refused: the target {$label} starts with //, which browsers read as another site. Give a path such as /new-page or a full https:// URL.";
    }
    if ( preg_match( '#^([a-z][a-z0-9+.\-]*):#i', $check, $m ) ) {
        if ( ! in_array( strtolower( $m[1] ), [ 'http', 'https' ], true ) ) {
            return "Refused: the target {$label} is not a web address (javascript:, data: and other schemes are not allowed). Give a path such as /new-page or a full http(s) URL.";
        }
        // The authority runs to the first /, ? or # (a backslash stays in it and is refused below).
        if ( ! preg_match( '#^https?://([^/?\#]+)#i', $target, $host ) ) {
            return "Refused: the target {$label} is not a valid URL. Give a path such as /new-page or a full URL such as https://example.com/page.";
        }
        if ( preg_match( '/\$\{?\d|\\\\\d/', $host[1] ) ) {
            return "Refused: the target {$label} builds its host from a back-reference, so a visitor could choose where it leads. Write the host out, e.g. https://example.com/\$1.";
        }
        // Ruling Z: the authority is allowlisted. wp_sanitize_redirect() deletes characters such as
        // %, quotes, | ^ < ` and controls, so https://%0a/$1 runs as https:///$1 and browsers read the
        // visitor's captured text as the host. Allowed: a host of ASCII letters, digits, . and -, or
        // Unicode letters and numbers, or a bracketed IPv6 literal; then an optional :port. No userinfo.
        // The /u match fails closed on invalid UTF-8; D keeps $ from passing a trailing line break.
        if ( preg_match( '/^(?:[\p{L}\p{N}.\-]+|\[[0-9A-Fa-f:.]+\])(?::[0-9]{1,5})?$/uD', $host[1] ) !== 1 ) {
            $shown = addcslashes( $host[1], "\0..\37\177" );
            return "Refused: the target {$label} uses the host {$shown}, which isn't a plain host name; use a full URL like https://example.com/path.";
        }
        return null;
    }
    if ( ! str_starts_with( $target, '/' ) ) {
        return "The target {$label} must be a path starting with / (e.g. /new-page) or a full http(s) URL.";
    }
    // After the leading /, the agent must write a fixed character that survives every later cleanup:
    // an ASCII character from [A-Za-z0-9._~-?#=&+] or a Unicode letter or number (percent-encoded by
    // wp_sanitize_redirect(), never a slash). Anything else could vanish after keep_target_relative()
    // has checked the target and turn /$1 into //evil.example: a captured value, a character that
    // wp_sanitize_redirect() strips (", <, ^, {, |, and $ as in /$$1), or a [shortcode] Redirection
    // expands to nothing. The /u match fails closed on invalid UTF-8. A percent-encoded non-ASCII
    // byte (%80–%FF: WordPress's own form for non-Latin slugs, /%D0%BF…) is fixed too: it never
    // decodes to a slash or a line break, and wp_sanitize_redirect() removes only %0a / %0d.
    if ( $target !== '/' ) {
        if ( preg_match( '/^\/(?:[A-Za-z0-9._~\-?#=&+]|[\p{L}\p{N}]|%[89A-Fa-f][0-9A-Fa-f])/u', $target ) !== 1 ) {
            return 'Refused: the target must start with a fixed path segment (e.g. /new/$1); a target that begins with a captured value can send visitors to another site.';
        }
    }
    return null;
}

/**
 * target_error() for a target already stored in a rule: judged both as Redirection re-saves it on any
 * change but `enabled` and as the raw bytes enable() leaves running (wp_sanitize_redirect() then strips
 * a tab or line break: /<TAB>/evil.example → //evil.example). Refusals name the stored target.
 */
function cowboy_mcp_redirects_stored_target_error( string $target ): ?string {
    $error = cowboy_mcp_redirects_target_error( $target ) ?? cowboy_mcp_redirects_target_error( $target, false );
    return $error === null ? null : (string) preg_replace( '/^(?:Refused: the|The) target /', "Refused: this rule's stored target ", $error, 1 );
}

/**
 * A stored target in both forms it can run in: the raw bytes enable() leaves running, and the cut copy
 * Redirection writes on any other change (cowboy_mcp_redirects_stored_target()). Checks that read the
 * URL (tail, pass proxy) run on each: https://partner.example<TAB>/x has a path as stored but is re-saved
 * as https://partner.example.
 */
function cowboy_mcp_redirects_target_forms( string $target ): array {
    return array_values( array_unique( [ trim( $target ), cowboy_mcp_redirects_stored_target( $target ) ?? trim( $target ) ] ) );
}

/**
 * The URL targets in a conditional rule's stored action_data (serialized by Redirection's matchers):
 * url (page), url_from / url_notfrom (the from/not-from matchers: referrer, agent, header, cookie,
 * custom, role, server, ip, language) and logged_in / logged_out (login). Empty values are left out.
 * Read the way the matchers' load() reads it (@unserialize(), trailing bytes ignored, no
 * is_serialized() gate). Null (fail closed) when non-empty action_data isn't an array or a target
 * key holds something other than a string: the caller can't tell what would run.
 */
function cowboy_mcp_redirects_conditional_targets( string $action_data ): ?array {
    if ( trim( $action_data ) === '' ) {
        return [];
    }
    // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- read as Redirection reads it (@unserialize); no objects allowed.
    $data = @unserialize( $action_data, [ 'allowed_classes' => false ] );
    if ( ! is_array( $data ) ) {
        return null;
    }
    $targets = [];
    foreach ( [ 'url', 'url_from', 'url_notfrom', 'logged_in', 'logged_out' ] as $key ) {
        if ( ! isset( $data[ $key ] ) ) {
            continue;
        }
        if ( ! is_string( $data[ $key ] ) ) {
            return null;
        }
        if ( trim( $data[ $key ] ) !== '' ) {
            $targets[] = trim( $data[ $key ] );
        }
    }
    return $targets;
}

/**
 * Refusal for a pass rule whose target is a full URL on another host, or null. Redirection's pass
 * action fetches such a URL server-side and echoes it (Pass_Action::process_external()), which
 * makes this site a proxy for another site's pages (spec anti-goal). Create never makes pass rules.
 * Ruling X: "this site" includes the port (a default port for the scheme counts as none), so a pass
 * to another service on the same machine (https://localhost:9999/) is refused too.
 */
function cowboy_mcp_redirects_pass_proxy_error( int $id, string $target ): ?string {
    if ( ! preg_match( '#^https?://#i', trim( $target ) ) ) {
        return null;
    }
    $port = static function ( string $url ): ?int {
        $parts = wp_parse_url( $url );
        if ( ! is_array( $parts ) || ! isset( $parts['port'] ) ) {
            return null;
        }
        $default = strtolower( (string) ( $parts['scheme'] ?? '' ) ) === 'https' ? 443 : 80;
        return (int) $parts['port'] === $default ? null : (int) $parts['port'];
    };
    if ( ! is_wp_error( cowboy_mcp_redirects_relative( trim( $target ) ) ) && $port( trim( $target ) ) === $port( home_url() ) ) {
        return null;
    }
    $shown = addcslashes( trim( $target ), "\0..\37\177" );
    return "Refused: rule #{$id} uses Redirection's pass action with {$shown}, which makes this site fetch and serve another site's page; disable or delete the rule, or edit it in wp-admin › Redirection.";
}

/**
 * Merge an agent's item over a stored record (update) or the defaults (create) and return it in
 * Redirection's create()/update() detail format, plus `_changed` (agent field names) and, for regex
 * items, `_example_url`. Defaults: code 301, regex false, enabled true, the default group, query /
 * case / trailing slash from Redirection's site settings. A same-site full URL source keeps its path
 * and query. Updates carry the stored position, match_data options and (for conditional rules)
 * leave action_data out, so Redirection keeps it as it is.
 *
 * @param array      $item   Agent fields.
 * @param array|null $stored Stored {prefix}redirection_items row (ARRAY_A) for an update.
 * @return array|WP_Error
 */
function cowboy_mcp_redirects_normalize_item( array $item, ?array $stored = null ): array|WP_Error {
    $bad = static fn( string $message ): WP_Error => new WP_Error( 'invalid_params', $message );

    $unknown = array_diff( array_keys( $item ), cowboy_mcp_redirects_item_fields() );
    if ( $unknown ) {
        return $bad( 'Unknown field(s): ' . implode( ', ', $unknown ) . '. A redirect takes: ' . implode( ', ', cowboy_mcp_redirects_item_fields() ) . '.' );
    }
    foreach ( [ 'regex', 'case_sensitive', 'ignore_trailing_slash', 'enabled' ] as $key ) {
        if ( array_key_exists( $key, $item ) && ! is_bool( $item[ $key ] ) ) {
            return $bad( "{$key} must be true or false." );
        }
    }
    foreach ( [ 'source', 'query', 'example_url' ] as $key ) {
        if ( array_key_exists( $key, $item ) && ! is_string( $item[ $key ] ) ) {
            return $bad( "{$key} must be a string." );
        }
    }
    foreach ( [ 'target', 'title' ] as $key ) {
        if ( array_key_exists( $key, $item ) && $item[ $key ] !== null && ! is_string( $item[ $key ] ) ) {
            return $bad( "{$key} must be a string." );
        }
    }
    foreach ( [ 'code', 'group_id' ] as $key ) {
        if ( array_key_exists( $key, $item ) && ! is_int( $item[ $key ] ) && ! ( is_string( $item[ $key ] ) && ctype_digit( $item[ $key ] ) ) ) {
            return $bad( "{$key} must be a number." );
        }
    }

    // Current values: the stored record, or the defaults for a new rule.
    $site = Red_Options::get();
    if ( $stored === null ) {
        if ( ! isset( $item['source'] ) ) {
            return $bad( 'source is required: the path to redirect from, e.g. /old-page.' );
        }
        $group = cowboy_mcp_redirects_check_memo( 'default_group', 'cowboy_mcp_redirects_default_group' );
        if ( $group === null && ! isset( $item['group_id'] ) ) {
            return new WP_Error( 'redirect_refused', 'Refused: there is no WordPress redirect group to put the rule in; create a group in wp-admin › Redirection, then try again.' );
        }
        $cur = [
            'source'                => null,
            'regex'                 => false,
            'query'                 => (string) ( $site['flag_query'] ?? 'exact' ),
            'case_sensitive'        => empty( $site['flag_case'] ),
            'ignore_trailing_slash' => ! empty( $site['flag_trailing'] ),
            'target'                => null,
            'code'                  => 301,
            'action_type'           => 'url',
            'title'                 => null,
            'group_id'              => (int) $group,
            'enabled'               => true,
            'match_type'            => 'url',
            'options'               => null,
        ];
    } else {
        $red   = new Red_Item( $stored );
        $flags = $red->source_flags ? $red->source_flags->get_json() : [];
        $data  = json_decode( (string) ( $stored['match_data'] ?? '' ), true );
        $cur   = [
            'source'                => (string) $stored['url'],
            'regex'                 => (bool) $stored['regex'],
            'query'                 => (string) ( $flags['flag_query'] ?? 'exact' ),
            'case_sensitive'        => empty( $flags['flag_case'] ),
            'ignore_trailing_slash' => ! empty( $flags['flag_trailing'] ),
            'target'                => ( $stored['match_type'] === 'url' && in_array( $stored['action_type'], [ 'url', 'pass' ], true ) && (string) $stored['action_data'] !== '' ) ? (string) $stored['action_data'] : null,
            'code'                  => (int) $stored['action_code'],
            'action_type'           => (string) $stored['action_type'],
            'title'                 => isset( $stored['title'] ) && $stored['title'] !== '' ? (string) $stored['title'] : null,
            'group_id'              => (int) $stored['group_id'],
            'enabled'               => $stored['status'] === 'enabled',
            'match_type'            => (string) $stored['match_type'],
            'options'               => is_array( $data ) && isset( $data['options'] ) && is_array( $data['options'] ) ? $data['options'] : null,
        ];
    }
    $new = $cur;

    $conditional = $cur['match_type'] !== 'url';
    if ( $conditional ) {
        // Only enabled, title and group_id may change (check 5). Anything else is listed in _changed
        // without being applied, so validate() refuses it with the conditional-rule message.
        $other = array_diff( array_keys( $item ), [ 'enabled', 'title', 'group_id', 'example_url' ] );
        $item  = array_intersect_key( $item, array_flip( [ 'enabled', 'title', 'group_id' ] ) );
    }

    if ( array_key_exists( 'regex', $item ) ) {
        $new['regex'] = $item['regex'];
    }

    if ( array_key_exists( 'source', $item ) ) {
        $source = trim( $item['source'] );
        if ( $source === '' ) {
            return $bad( 'source must not be empty: give the path to redirect from, e.g. /old-page.' );
        }
        if ( $new['regex'] ) {
            if ( preg_match( '#^\^?https?:#i', $source ) ) {
                return $bad( "A regex source is matched against the path only: leave out the scheme and host, e.g. ^/blog/(.*)$ instead of {$source}." );
            }
        } else {
            if ( str_starts_with( $source, '//' ) ) {
                return $bad( "The source {$source} must start with a single /, e.g. /old-page (// would be read as another site)." );
            }
            $relative = cowboy_mcp_redirects_relative( $source );
            if ( is_wp_error( $relative ) ) {
                if ( $relative->get_error_code() === 'foreign_host' ) {
                    return new WP_Error( 'redirect_refused', 'Refused: ' . $relative->get_error_message() . ' Redirection only redirects addresses on this site.' );
                }
                return $bad( $relative->get_error_message() );
            }
            $source = $relative;
        }
        $new['source'] = $source;
    }
    if ( $new['source'] === null || cowboy_mcp_redirects_stored_url( (string) $new['source'], $new['regex'] ) === '' ) {
        return $bad( 'source is not a usable path. Give the path to redirect from, e.g. /old-page.' );
    }
    // Red_Regex::replace() runs an unanchored preg_replace over the whole requested URL and keeps
    // the text before the match: `/go/(.*)` → `/new/$1` turns /$/evil.example/go/x into
    // /$/evil.example/new/x, and wp_sanitize_redirect() strips the $ (Location: //evil.example/…).
    // Judged below on the pattern Redirection runs, rawurldecoded: a source the agent sends (new rule,
    // changed source, regex switched on: $source_touched) as Redirection will store it. An untouched
    // source is judged twice, as the stored bytes and as Redirection re-saves them on any change but
    // `enabled` (Red_Item::update() re-runs sanitize_url(), which cuts at a tab or newline), and is
    // refused if either fails: SQL-imported `^/ok<TAB>|/go/(.*)` runs as stored until it is re-saved
    // as `^/ok`, and `^/go<TAB>$` is anchored as stored but re-saved as the unanchored `^/go`.
    $source_touched = $stored === null || $new['regex'] !== $cur['regex']
        || ( array_key_exists( 'source', $item ) && cowboy_mcp_redirects_stored_url( (string) $new['source'], $new['regex'] ) !== $cur['source'] );
    $runtimes       = [];
    $src_shown      = (string) $new['source'];
    if ( $new['regex'] && $source_touched ) {
        $runtimes[] = rawurldecode( cowboy_mcp_redirects_stored_url( (string) $new['source'], true ) );
    } elseif ( $new['regex'] ) {
        $raw        = (string) $stored['url'];
        $resaved    = cowboy_mcp_redirects_stored_url( $raw, true );
        $runtimes[] = rawurldecode( $raw );
        if ( rawurldecode( $resaved ) !== rawurldecode( $raw ) ) {
            $runtimes[] = rawurldecode( $resaved );
            $src_shown  = addcslashes( $raw, "\0..\37\177" ) . " (which Redirection re-saves as {$resaved} on any change but enabled)";
        }
    }
    if ( array_key_exists( 'query', $item ) ) {
        if ( ! in_array( $item['query'], [ 'exact', 'ignore', 'pass', 'exactorder' ], true ) ) {
            return $bad( 'query must be exact, ignore, pass or exactorder.' );
        }
        $new['query'] = $item['query'];
    }
    if ( $new['regex'] && $new['query'] !== 'exact' ) {
        if ( array_key_exists( 'query', $item ) ) {
            return $bad( 'query applies to plain sources only: a regex source is matched against the path and query string together. Leave query out, or match the query in the pattern.' );
        }
        $new['query'] = 'exact'; // what Red_Source_Flags forces for regex rules
    }
    foreach ( [ 'case_sensitive', 'ignore_trailing_slash', 'enabled' ] as $key ) {
        if ( array_key_exists( $key, $item ) ) {
            $new[ $key ] = $item[ $key ];
        }
    }
    if ( array_key_exists( 'title', $item ) ) {
        $title        = trim( (string) $item['title'] );
        $new['title'] = $title === '' ? null : $title;
    }
    if ( array_key_exists( 'group_id', $item ) ) {
        $new['group_id'] = (int) $item['group_id'];
    }

    if ( ! $conditional && array_key_exists( 'code', $item ) ) {
        $code  = (int) $item['code'];
        $codes = cowboy_mcp_redirects_codes();
        if ( ! isset( $codes[ $code ] ) ) {
            return $bad( "code {$code} is not supported. Use 301 (permanent), 302 (temporary), 303, 307 or 308 to redirect, or 404 / 410 to answer 'not found' / 'gone'." );
        }
        $new['code']        = $code;
        $new['action_type'] = $codes[ $code ];
    }

    // Regex safety, judged on the pattern Redirection runs. It applies to a source the agent sends
    // (new rule, changed source, regex switched on) and, Ruling T, to a stored source whenever the
    // result is an enabled rule that redirects: an agent must not switch on, retitle or retarget a
    // legacy unsafe rule written in wp-admin. Switching such a rule off, or deleting it, stays allowed.
    // Ruling V: Redirection's pass action builds its target with the same Red_Regex::replace().
    $redirect_action = in_array( $new['action_type'], [ 'url', 'pass' ], true );
    $redirecting     = $new['enabled'] && $redirect_action;

    $tail_open = false;
    foreach ( $runtimes as $runtime ) {
        $tail_open = $tail_open || ! cowboy_mcp_redirects_regex_ends_anchored( $runtime );
    }
    foreach ( ( $source_touched || $redirecting ) ? $runtimes : [] as $runtime ) {
        $src    = (string) $new['source'];
        $refuse = static fn( string $agent, string $stored_why, string $fix = 'change the source' ): WP_Error => new WP_Error(
            'redirect_refused',
            $source_touched ? $agent : "Refused: this rule's stored source {$src_shown} {$stored_why}; {$fix} or disable the rule (enabled: false)."
        );
        if ( $source_touched && preg_match( '/\(\?<[=!]/', $src ) ) {
            return new WP_Error( 'redirect_refused', "Refused: regex sources can't use lookbehinds ((?<= or (?<!): Redirection strips the < when it saves the rule. Use a lookahead such as (?!new/) or a plain group instead." );
        }
        // Only a safe subset is accepted (fail closed): escapes like \c or \K, verbs like
        // (*ACCEPT) and inline options can move or end the match where the checks below can't see.
        $unsafe = cowboy_mcp_redirects_regex_unsafe( $runtime );
        if ( $unsafe !== null ) {
            return $refuse(
                "Refused: regex sources may use only plain characters, classes like \\d \\w \\s, escaped punctuation like \\. or \\/, groups ( ) and (?: ), and lookaheads (?= ) and (?! ); remove {$unsafe}.",
                "uses {$unsafe}, which regex sources may not use (only plain characters, classes like \\d \\w \\s, escaped punctuation, groups ( ) and (?: ), and lookaheads), so it could send visitors to another site"
            );
        }
        if ( ! str_starts_with( $runtime, '^' ) ) {
            return $refuse(
                "Refused: a regex source must start with ^ (e.g. ^/old/(.*)$); without it the start of the visitor's URL is kept in front of the target and can send them to another site.",
                "doesn't start with ^, so the start of the visitor's URL is kept in front of the target and can send them to another site",
                'change the source (e.g. ^/old/(.*)$)'
            );
        }
        foreach ( cowboy_mcp_redirects_regex_branches( $runtime ) as $branch ) {
            if ( ! str_starts_with( $branch, '^' ) ) {
                return $refuse(
                    "Refused: a regex source must start with ^ in every alternative (e.g. ^/old-a|^/old-b, or ^/(?:old-a|old-b)$); without it the start of the visitor's URL is kept in front of the target and can send them to another site.",
                    "doesn't start with ^ in every alternative, so the start of the visitor's URL is kept in front of the target and can send them to another site",
                    'change the source (e.g. ^/(?:old-a|old-b)$)'
                );
            }
        }
    }

    if ( ! $conditional ) {
        $given_target = array_key_exists( 'target', $item ) ? trim( (string) $item['target'] ) : null;
        if ( $given_target !== null ) {
            // Checked and returned as Redirection will store it; invalid UTF-8 is refused below.
            $new['target'] = $given_target === '' ? null : ( cowboy_mcp_redirects_stored_target( $given_target ) ?? $given_target );
        }
        // The stored target is what's judged when the agent sends none and the action stays the same.
        // It is then checked only while the rule stays switched on, and refusals say the stored target is
        // the problem. When the action changes (code 301 on a pass rule) a carried-over target is checked
        // even if the patch also switches the rule off: the new action would store and use it.
        // A pass rule's target can't be sent here (refused below), so for pass only the stored one is judged.
        $stored_target = $stored !== null && $given_target === null && $new['action_type'] === $cur['action_type'];
        // A target carried over from the stored row, with or without an action change (code 301 on a
        // pass rule), is judged in both forms: raw, and as Redirection re-saves it on this update.
        $carried = $stored !== null && $given_target === null;
        if ( $redirect_action && ( $new['action_type'] === 'url' || $stored_target ) && ( ! $stored_target || $new['enabled'] ) ) {
            if ( $new['target'] === null ) {
                if ( $stored_target ) {
                    return new WP_Error( 'redirect_refused', "Refused: this rule has no stored target, so it can't redirect. Send a target (e.g. /new-page) or disable the rule (enabled: false)." );
                }
                return $bad( "A target is required for code {$new['code']}: where should visitors go? E.g. /new-page or https://example.com/page." );
            }
            $error = $carried ? cowboy_mcp_redirects_stored_target_error( (string) $new['target'] ) : cowboy_mcp_redirects_target_error( $new['target'] );
            if ( $error !== null ) {
                return new WP_Error( 'redirect_refused', $carried ? $error . ' Send a new target, or send enabled: false without changing code to switch the rule off.' : $error );
            }
            // A stored target is judged raw and as re-saved (a title-only update re-saves it cut).
            $forms = $carried ? cowboy_mcp_redirects_target_forms( (string) $new['target'] ) : [ (string) $new['target'] ];
            foreach ( $new['action_type'] === 'pass' ? $forms : [] as $form ) {
                $proxy = cowboy_mcp_redirects_pass_proxy_error( (int) $stored['id'], $form );
                if ( $proxy !== null ) {
                    return new WP_Error( 'redirect_refused', $proxy );
                }
            }
            $no_path = false;
            foreach ( $forms as $form ) {
                $no_path = $no_path || ! cowboy_mcp_redirects_target_has_path( $form );
            }
            // Red_Regex::replace() also keeps the text after the match: ^/go/ → / turns
            // /go/$/evil.example/x into //evil.example/x, and ^/go → https://partner.example turns
            // /go.evil.example/x into https://partner.example.evil.example/x. Unless every
            // alternative ends with $, the target needs a path of its own.
            // Ruling T: also for a stored source and target while the rule stays switched on.
            if ( $tail_open && ( $source_touched || $new['target'] !== $cur['target'] || $new['enabled'] ) && $no_path ) {
                if ( ! $source_touched && $given_target === null ) {
                    $tgt_shown = addcslashes( (string) $new['target'], "\0..\37\177" );
                    return new WP_Error( 'redirect_refused', "Refused: this rule's stored source {$src_shown} doesn't end with $ and its stored target {$tgt_shown} has no path (as stored or as Redirection re-saves it), so the rest of the visitor's URL is added after the target and can send them to another site; end the source with $, give the target a path (e.g. /new/), or disable the rule (enabled: false)." );
                }
                return new WP_Error( 'redirect_refused', "Refused: this regex source doesn't end with $, so the rest of the visitor's URL is added after the target and can send them to another site; end the source with $ (e.g. ^/old/.*$) or give the target a path (e.g. /new/ or https://example.com/)." );
            }
        } elseif ( $new['action_type'] === 'error' ) {
            if ( $given_target !== null && $given_target !== '' ) {
                return $bad( "Code {$new['code']} answers '" . ( $new['code'] === 410 ? 'gone' : 'not found' ) . "' itself, so it takes no target. Leave target out, or use 301 or 302 to redirect." );
            }
            $new['target'] = null;
        } elseif ( $given_target !== null ) {
            return $bad( "Rule #{$stored['id']} uses Redirection's '{$new['action_type']}' action. Send code with the target (301, 302, 307 or 308 to redirect), or edit it in wp-admin › Redirection." );
        }
    } elseif ( $redirecting ) {
        // Conditional rules keep their targets in action_data and run them through the same
        // Red_Regex::replace() (Red_Match::get_target_regex_url()), so while one stays switched on
        // every URL target gets the full target check (a `$1` target is a visitor-chosen redirect,
        // or a proxy for pass) plus the pass and tail checks. Only wp-admin can change them.
        $targets = cowboy_mcp_redirects_conditional_targets( (string) ( $stored['action_data'] ?? '' ) );
        if ( $targets === null ) {
            return new WP_Error( 'redirect_refused', "Refused: this rule's stored targets can't be read; disable or delete it, or edit it in wp-admin › Redirection." );
        }
        foreach ( $targets as $target ) {
            $error = cowboy_mcp_redirects_stored_target_error( $target );
            if ( $error !== null ) {
                return new WP_Error( 'redirect_refused', $error . ' Disable the rule (enabled: false) or edit it in wp-admin › Redirection.' );
            }
            foreach ( cowboy_mcp_redirects_target_forms( $target ) as $form ) {
                if ( $new['action_type'] === 'pass' ) {
                    $proxy = cowboy_mcp_redirects_pass_proxy_error( (int) $stored['id'], $form );
                    if ( $proxy !== null ) {
                        return new WP_Error( 'redirect_refused', $proxy );
                    }
                }
                if ( $tail_open && ! cowboy_mcp_redirects_target_has_path( $form ) ) {
                    $tgt_shown = addcslashes( $target, "\0..\37\177" );
                    return new WP_Error( 'redirect_refused', "Refused: this rule's stored source {$src_shown} doesn't end with $ and its stored target {$tgt_shown} has no path, so the rest of the visitor's URL is added after the target and can send them to another site; disable the rule (enabled: false) or edit it in wp-admin › Redirection." );
                }
            }
        }
    }

    $changed = [];
    if ( $stored === null ) {
        $changed = array_values( array_diff( array_keys( $item ), [ 'example_url' ] ) );
    } else {
        foreach ( [ 'regex', 'query', 'case_sensitive', 'ignore_trailing_slash', 'target', 'code', 'title', 'group_id', 'enabled' ] as $key ) {
            if ( $new[ $key ] !== $cur[ $key ] ) {
                $changed[] = $key;
            }
        }
        if ( array_key_exists( 'source', $item ) && cowboy_mcp_redirects_stored_url( (string) $new['source'], $new['regex'] ) !== $cur['source'] ) {
            array_unshift( $changed, 'source' );
        }
        if ( $conditional ) {
            $changed = array_values( array_unique( array_merge( $changed, $other ) ) );
        }
    }

    $detail = [
        'url'         => (string) $new['source'],
        'regex'       => $new['regex'],
        'match_type'  => $new['match_type'],
        'action_type' => $new['action_type'],
        'action_code' => $new['code'],
        'match_data'  => [
            'source' => [
                'flag_query'    => $new['query'],
                'flag_case'     => ! $new['case_sensitive'],
                'flag_trailing' => $new['ignore_trailing_slash'],
                'flag_regex'    => $new['regex'],
            ],
        ],
        'title'       => $new['title'],
        'group_id'    => $new['group_id'],
        'enabled'     => $new['enabled'],
    ];
    if ( $new['options'] !== null ) {
        $detail['match_data']['options'] = $new['options'];
    }
    if ( ! $conditional ) {
        // Redirection writes action_data only when given an array; [] clears it for actions without a target.
        $detail['action_data'] = in_array( $new['action_type'], [ 'url', 'pass' ], true ) ? [ 'url' => (string) $new['target'] ] : [];
    }
    if ( $stored !== null ) {
        $detail['position'] = (int) $stored['position']; // update() would otherwise reset it to 0
    }
    if ( $new['regex'] && isset( $item['example_url'] ) && trim( $item['example_url'] ) !== '' ) {
        $detail['_example_url'] = trim( $item['example_url'] );
    }
    $detail['_changed'] = $changed;
    return $detail;
}

/**
 * Stored-form row for a normalised item (see match.php), tagged with `_cmcp_item`.
 * A new rule's position is what Redirection's create() stores: the group's item count, plus the
 * items of this call already placed in that group.
 */
function cowboy_mcp_redirects_item_row( array $item, ?array $stored, int $index, array &$placed ): array {
    $regex = ! empty( $item['regex'] );
    $gid   = (int) $item['group_id'];
    if ( $stored !== null ) {
        $position = (int) $stored['position'];
    } else {
        if ( ! isset( $placed[ $gid ] ) ) {
            global $wpdb;
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Redirection's own table; value prepared.
            $placed[ $gid ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}redirection_items WHERE group_id = %d", $gid ) );
        }
        $position = $placed[ $gid ]++;
    }
    $conditional = ( $item['match_type'] ?? 'url' ) !== 'url';
    return [
        'id'          => $stored !== null ? (int) $stored['id'] : 0,
        'url'         => cowboy_mcp_redirects_stored_url( (string) $item['url'], $regex ),
        'regex'       => $regex ? 1 : 0,
        'match_type'  => (string) ( $item['match_type'] ?? 'url' ),
        'action_type' => (string) $item['action_type'],
        'action_code' => (int) $item['action_code'],
        'action_data' => $conditional ? ( $stored['action_data'] ?? null ) : ( $item['action_data']['url'] ?? null ),
        'match_data'  => (string) wp_json_encode( $item['match_data'], JSON_UNESCAPED_SLASHES ),
        'status'      => ! empty( $item['enabled'] ) ? 'enabled' : 'disabled',
        'group_id'    => $gid,
        'position'    => $position,
        'title'       => $item['title'] ?? null,
        '_cmcp_item'  => $index,
    ];
}

/** "rule #12 /a → /b", "item 3 /a → /b", or just "/a → /b" for the rule being checked. */
function cowboy_mcp_redirects_hop_label( array $hop, int $self ): string {
    $arrow = $hop['from'] . ' → ' . $hop['to'];
    $row   = $hop['row'];
    if ( isset( $row['_cmcp_item'] ) ) {
        return (int) $row['_cmcp_item'] === $self ? $arrow : 'item ' . ( (int) $row['_cmcp_item'] + 1 ) . ' ' . $arrow;
    }
    return 'the existing rule #' . (int) $row['id'] . ' ' . $arrow;
}

/**
 * Follow a rule's target through the rules Redirection would run, in its order (first_match():
 * every enabled stored rule, plain and regex, plus this call's rows), up to 20 steps, without
 * trace()'s 10-hop cap. This is a superset of a plain-rules-only walk: where a plain rule is what
 * Redirection runs the result is the same, and it also follows a stored regex rule's resolved
 * target, so every loop it finds is one visitors would really hit.
 *
 * @param array        $rows       This call's rows; the checked rule is the one tagged $self (forced enabled).
 * @param string       $from       The URL the checked rule catches (for labels).
 * @param string       $start      The checked rule's target.
 * @param array[]|null $regex_rows Preloaded enabled regex rows (cowboy_mcp_redirects_regex_rows()).
 * @return array{loop: bool, existing_loop: bool, hops: array[]}
 */
function cowboy_mcp_redirects_walk( array $rows, int $self, string $from, string $start, ?array $regex_rows = null ): array {
    $out     = [ 'loop' => false, 'existing_loop' => false, 'hops' => [ [ 'from' => $from, 'to' => $start, 'row' => $rows[ $self ] ] ] ];
    $current = $start;
    $seen    = [];
    for ( $step = 0; $step < 20; $step++ ) {
        $relative = cowboy_mcp_redirects_relative( $current );
        if ( is_wp_error( $relative ) ) {
            break; // leaves this site
        }
        $decoded = rawurldecode( $relative );
        if ( isset( $seen[ $decoded ] ) ) {
            $out['existing_loop'] = true;
            break;
        }
        $seen[ $decoded ] = true;
        if ( cowboy_mcp_redirects_not_served( $decoded ) ) {
            break;
        }
        $row = cowboy_mcp_redirects_first_match( $decoded, $rows, $regex_rows )['match'];
        if ( $row === null ) {
            break;
        }
        if ( isset( $row['_cmcp_item'] ) && (int) $row['_cmcp_item'] === $self ) {
            $out['loop'] = true;
            break;
        }
        $next = ( $row['action_type'] ?? '' ) === 'url' ? cowboy_mcp_redirects_resolve_target( $row, $decoded ) : null;
        if ( $next === null ) {
            break; // answered here (404, 410, pass…)
        }
        $out['hops'][] = [ 'from' => $decoded, 'to' => $next, 'row' => $row ];
        $current       = $next;
    }
    return $out;
}

/**
 * Run the checks on normalised items. Items of one create call are validated together: each one's
 * row joins the others' loop and shadow analysis.
 *
 * @param array $items   Normalised items keyed by their index in the call.
 * @param array $context {tool: create|update, stored: row|null, changed?: string[]} (changed defaults to each item's _changed).
 * @return array{errors: array<int,string>, warnings: array<int,string[]>}
 */
function cowboy_mcp_redirects_validate( array $items, array $context ): array {
    cowboy_mcp_redirects_check_memo( null );
    $regex_rows = cowboy_mcp_redirects_regex_rows(); // once for every loop step, shadow probe and item
    $stored     = $context['stored'] ?? null;
    $placed = [];
    $rows   = [];
    foreach ( $items as $k => $item ) {
        $rows[ $k ] = cowboy_mcp_redirects_item_row( $item, $stored, (int) $k, $placed );
    }
    $errors   = [];
    $warnings = [];
    foreach ( $items as $k => $item ) {
        $warnings[ $k ] = [];
        $changed        = $context['changed'] ?? ( $item['_changed'] ?? [] );
        $error          = cowboy_mcp_redirects_check_item( $item, $rows, (int) $k, (string) ( $context['tool'] ?? 'create' ), $stored, $changed, $warnings[ $k ], $regex_rows );
        if ( $error !== null ) {
            $errors[ $k ] = $error;
        }
    }
    return [ 'errors' => $errors, 'warnings' => $warnings ];
}

/** One item's checks; returns the refusal (first problem) or null, and adds warnings. */
function cowboy_mcp_redirects_check_item( array $item, array $rows, int $k, string $tool, ?array $stored, array $changed, array &$warnings, ?array $regex_rows = null ): ?string {
    // 4. Writable groups: the target group, and the stored row's group (when it still exists).
    $error = cowboy_mcp_redirects_group_error( (int) $item['group_id'] );
    if ( $error !== null ) {
        return $error;
    }
    if ( $stored !== null && (int) $stored['group_id'] !== (int) $item['group_id'] ) {
        $error = cowboy_mcp_redirects_group_error( (int) $stored['group_id'], true );
        if ( $error !== null ) {
            return $error;
        }
    }

    $reenable  = $stored !== null && in_array( 'enabled', $changed, true ) && ! empty( $item['enabled'] );
    $all       = $tool === 'create' || $reenable;
    $run_12    = $all || array_intersect( $changed, [ 'source', 'regex', 'query', 'case_sensitive', 'ignore_trailing_slash' ] );
    $run_3     = $run_12 || array_intersect( $changed, [ 'target', 'code' ] );
    $row       = $rows[ $k ];
    // Source forms checks 1–2 judge: the one Redirection stores on this call and, for an untouched stored
    // source that differs from it, the raw stored bytes too, as normalize_item() does for regex safety: an
    // enabled-only update leaves the raw bytes running, any other change re-saves them (cut at a tab or
    // newline). Then both are judged whenever the rule ends up switched on.
    $forms = [ (string) $row['url'] => '' ];
    if ( $stored !== null && ! empty( $item['enabled'] ) && ! array_intersect( $changed, [ 'source', 'regex' ] ) && (string) $stored['url'] !== (string) $row['url'] ) {
        $forms[ (string) $stored['url'] ] = ' (as stored)';
        $run_12                           = true;
    }
    $regex     = ! empty( $row['regex'] );
    $red       = new Red_Item( $row );
    $source    = new Red_Url( $row['url'] );
    $type      = (string) $row['match_type'];

    // 5. Conditional rules: only enabled, title and group_id here.
    if ( $type !== 'url' ) {
        $other = array_diff( $changed, [ 'enabled', 'title', 'group_id' ] );
        if ( $other ) {
            $id = $stored !== null ? (int) $stored['id'] : 0;
            return "Rule #{$id} depends on " . cowboy_mcp_redirects_condition_label( $type ) . '; only enabled, title and group_id can be changed here. Edit its conditions in wp-admin › Redirection.';
        }
        $run_3 = false; // its targets depend on the visitor
    }

    foreach ( $run_12 ? $forms : [] as $url => $as_stored ) {
        $url   = (string) $url;
        $shown = $as_stored === '' ? $url : addcslashes( $url, "\0..\37\177" );
        $fix   = $as_stored === '' ? '' : ' Send a new source, or disable the rule (enabled: false).';
        // 2. Invalid regex (before 1: a pattern that never compiles never matches a probe).
        if ( $regex ) {
            $reason = cowboy_mcp_redirects_regex_error( $url, ! $red->source_flags->is_ignore_case() );
            if ( $reason !== null ) {
                if ( $as_stored !== '' ) {
                    return "Refused: the stored source `{$shown}` is not a valid regular expression ({$reason}), and switched on it would run as stored." . $fix;
                }
                $as = $url !== trim( (string) $item['url'] ) ? " (as Redirection would save `{$item['url']}`)" : '';
                return "Refused: `{$url}`{$as} is not a valid regular expression ({$reason}). Redirection would save it and it would never match.";
            }
        }
        // 1. Protected sources.
        if ( $regex ) {
            $caught = cowboy_mcp_redirects_regex_protected_hit( $url, $red->source_flags );
            if ( $caught !== null ) {
                [ $probe, $hit ] = $caught;
                return "Refused: the source `{$shown}`{$as_stored} would also catch {$probe}, " . cowboy_mcp_redirects_protected_reason( $hit ) . '.' . ( $fix !== '' ? $fix : ' Narrow the pattern, e.g. `^/blog/(.*)$`.' );
            }
        } else {
            $hit = cowboy_mcp_redirects_protected( $url );
            if ( $hit !== null ) {
                $reason = cowboy_mcp_redirects_protected_reason( $hit );
                return ( ( new Red_Url_Match( $url ) )->get_url() === $hit ? "Refused: {$shown}{$as_stored} is {$reason}." : "Refused: the source {$shown}{$as_stored} would catch {$hit}, {$reason}." ) . ( $fix !== '' ? $fix : ' Choose a different source.' );
            }
            // /index.php matching any query (ignore, pass) also catches /index.php?rest_route=…,
            // the REST API's address on sites with plain permalinks.
            if ( cowboy_mcp_redirects_index_any_query( $url, $red->source_flags ) ) {
                $index = cowboy_mcp_redirects_home_path() . '/index.php';
                return "Refused: the source {$shown}{$as_stored} matches any query, so it would also catch {$index}?rest_route=…, "
                    . cowboy_mcp_redirects_protected_reason( cowboy_mcp_redirects_home_path() . '/?rest_route=' ) . '.'
                    . ( $fix !== '' ? $fix : ' Send query: exact.' );
            }
        }
    }

    // Probe for the loop walk of a regex rule and for shadowing: the source itself, or for a
    // regex its example_url / literal prefix, as long as the rule really catches it.
    $probe   = null;
    $example = null;
    if ( $regex ) {
        if ( isset( $item['_example_url'] ) ) {
            $rel = cowboy_mcp_redirects_relative( (string) $item['_example_url'] );
            if ( is_wp_error( $rel ) ) {
                return 'example_url must be a path on this site, e.g. /blog/2019/hello. ' . $rel->get_error_message();
            }
            $example = rawurldecode( $rel );
            if ( $source->is_match( $example, $red->source_flags ) ) {
                $probe = $example;
            } else {
                $warnings[] = "example_url {$item['_example_url']} is not caught by the source pattern, so it was not used to check for loops or earlier rules.";
                $example    = null;
            }
        } else {
            $prefix = cowboy_mcp_redirects_literal_prefix( $row['url'] );
            if ( $prefix !== '' && $source->is_match( $prefix, $red->source_flags ) ) {
                $probe = $prefix;
            }
        }
    } else {
        $probe = $row['url'];
    }

    // The checked rule takes part in its own analysis even when it is saved switched off.
    $analysis               = $rows;
    $analysis[ $k ]['status'] = 'enabled';

    // 3. Loops (rules that redirect).
    if ( $run_3 && $row['action_type'] === 'url' && is_string( $row['action_data'] ) && $row['action_data'] !== '' ) {
        $target = $row['action_data'];
        if ( $regex ) {
            // 3b. A regex rule whose target it catches again.
            // Back-references ($1, ${1}, \1) filled with sample values that fit the usual capture
            // classes: (.*) / ([^/]+) take a hyphenated word, (\d+) a number, ([a-z]+) / (\w+) / ([A-Z]+)
            // letters only, ([a-z0-9]+) both. `^/lr/([a-z]+)$` → `/lr/z$1` grows on every visit.
            $loops = false;
            foreach ( [ 'cmcp-sample', '1', 'cmcpsample', 'CMCP', 'cmcp1' ] as $fill ) {
                $sample = (string) preg_replace( '/\$\{?\d+\}?|\\\\\d+/', $fill, $target );
                $rel    = cowboy_mcp_redirects_relative( $sample );
                $loops  = $loops || ( ! is_wp_error( $rel ) && $source->is_match( rawurldecode( $rel ), $red->source_flags ) );
            }
            if ( $loops ) {
                return "Refused: `{$row['url']}` → `{$target}` redirects to a URL it catches again, so visitors would loop. Narrow the pattern so it no longer catches the target (e.g. a lookahead such as `(?!new/)`), or send the target elsewhere.";
            }
        }
        // 3a. Walk the chain from the target (a regex rule only from its example_url).
        $walk = null;
        if ( ! $regex ) {
            // The target as sent to a visitor of the source: query mode `pass` carries the source's
            // query along (`/a?x=1` → `/a` arrives as `/a?x=1` again).
            $sent = cowboy_mcp_redirects_resolve_target( $analysis[ $k ], (string) $row['url'] ) ?? $target;
            $walk = cowboy_mcp_redirects_walk( $analysis, $k, $row['url'], $sent, $regex_rows );
        } elseif ( $example !== null ) {
            $resolved = cowboy_mcp_redirects_resolve_target( $analysis[ $k ], $example );
            if ( $resolved !== null ) {
                $walk = cowboy_mcp_redirects_walk( $analysis, $k, $example, $resolved, $regex_rows );
            }
        }
        if ( $walk !== null ) {
            $first = $walk['hops'][0];
            if ( $walk['loop'] ) {
                if ( count( $walk['hops'] ) === 1 ) {
                    return "Refused: {$first['from']} → {$first['to']} leads straight back to a URL this rule catches, so visitors would loop. Point it at a different page.";
                }
                $others = array_map( static fn( array $hop ): string => cowboy_mcp_redirects_hop_label( $hop, $k ), array_slice( $walk['hops'], 1 ) );
                $change = $walk['hops'][1]['row'];
                $change = isset( $change['_cmcp_item'] ) ? 'item ' . ( (int) $change['_cmcp_item'] + 1 ) : '#' . (int) $change['id'];
                return "Refused: {$first['from']} → {$first['to']} and " . implode( ', then ', $others ) . " would send visitors in a loop. Point {$first['from']} at the final page instead, or change {$change}.";
            }
            $path = array_merge( [ $first['from'] ], array_column( $walk['hops'], 'to' ) );
            if ( $walk['existing_loop'] ) {
                $warnings[] = "The target {$first['to']} runs into an existing redirect loop (" . implode( ' → ', $path ) . ' → …). Fix that loop (see wp_redirects_check_url) or point this rule elsewhere.';
            } elseif ( count( $walk['hops'] ) >= 2 ) {
                $final      = end( $path );
                $warnings[] = 'This makes a redirect chain of ' . count( $walk['hops'] ) . ' hops: ' . implode( ' → ', $path ) . ". Point {$first['from']} straight at {$final} so visitors skip the extra redirects.";
            }
        }
    }

    // Shadowed rules (warning): an earlier rule already catches the probe.
    if ( $run_12 && $type === 'url' && $probe !== null ) {
        $match = cowboy_mcp_redirects_first_match( $probe, $analysis, $regex_rows )['match'];
        if ( $match !== null && ! ( isset( $match['_cmcp_item'] ) && (int) $match['_cmcp_item'] === $k ) ) {
            if ( isset( $match['_cmcp_item'] ) ) {
                $n          = (int) $match['_cmcp_item'] + 1;
                $warnings[] = "Item {$n} of this call ({$match['url']}) runs first and already catches {$probe}, so this rule will never apply. Remove or change one of the two.";
            } else {
                $id         = (int) $match['id'];
                $warnings[] = "Rule #{$id} (`{$match['url']}`) runs first and already catches {$probe}, so this rule will never apply. Change or disable #{$id}, or ask the owner to reorder the rules in wp-admin › Redirection.";
            }
        }
    }
    return null;
}

/** One WP_Error for every problem of a call: the item's own message, or the spec's batch form. */
function cowboy_mcp_redirects_refusal( array $problems, array $items ): WP_Error {
    ksort( $problems );
    if ( count( $items ) === 1 ) {
        return new WP_Error( 'redirect_refused', (string) reset( $problems ) );
    }
    $parts = [];
    foreach ( $problems as $k => $message ) {
        $source  = is_array( $items[ $k ] ?? null ) && isset( $items[ $k ]['source'] ) && is_scalar( $items[ $k ]['source'] ) ? (string) $items[ $k ]['source'] : '?';
        $parts[] = sprintf( 'item %d (%s): %s', (int) $k + 1, $source, rtrim( $message, '. ' ) );
    }
    return new WP_Error(
        'redirect_refused',
        sprintf( 'Nothing was saved. %d of %d redirects have problems: %s.', count( $problems ), count( $items ), implode( '; ', $parts ) )
    );
}

/** The stored row for a redirect_id argument, or a WP_Error. */
function cowboy_mcp_redirects_stored_row( $id ): array|WP_Error {
    if ( ! ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) || (int) $id < 1 ) {
        return new WP_Error( 'invalid_params', 'redirect_id must be the id of a redirect, from wp_redirects_list or wp_redirects_check_url.' );
    }
    global $wpdb;
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Redirection's own table; value prepared.
    $row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}redirection_items WHERE id = %d", (int) $id ), ARRAY_A );
    if ( ! is_array( $row ) ) {
        return new WP_Error( 'redirect_not_found', sprintf( 'Redirect #%d not found. Find ids with wp_redirects_list.', (int) $id ) );
    }
    return $row;
}

/**
 * PRE_DISPATCH for wp_redirects_create: all items normalised and checked before any write.
 * Returns the args plus `_normalized` (detail items) and `_warnings` (string[] per item, same order).
 */
function cowboy_mcp_redirects_check_create( array $a ): array|WP_Error {
    cowboy_mcp_redirects_check_memo( null );
    $list = $a['redirects'] ?? null;
    if ( ! is_array( $list ) || ! cowboy_mcp_redirects_is_list( $list ) || count( $list ) < 1 || count( $list ) > 100 ) {
        return new WP_Error( 'invalid_params', 'redirects must be a list of 1 to 100 redirects, e.g. [{"source":"/old-page","target":"/new-page"}].' );
    }
    $problems   = [];
    $normalized = [];
    foreach ( $list as $k => $item ) {
        if ( ! is_array( $item ) || ( $item !== [] && cowboy_mcp_redirects_is_list( $item ) ) ) {
            $problems[ $k ] = 'Each redirect must be an object such as {"source":"/old-page","target":"/new-page"}.';
            continue;
        }
        $n = cowboy_mcp_redirects_normalize_item( $item );
        if ( is_wp_error( $n ) ) {
            $problems[ $k ] = $n->get_error_message();
            continue;
        }
        $normalized[ $k ] = $n;
    }
    $checked   = cowboy_mcp_redirects_validate( $normalized, [ 'tool' => 'create', 'stored' => null ] );
    $problems += $checked['errors'];
    if ( $problems ) {
        return cowboy_mcp_redirects_refusal( $problems, $list );
    }
    $a['_normalized'] = array_values( $normalized );
    $a['_warnings']   = array_values( $checked['warnings'] );
    return $a;
}

/** PRE_DISPATCH for wp_redirects_update: the patch merged over the stored record, checked by what it changes. */
function cowboy_mcp_redirects_check_update( array $a ): array|WP_Error {
    cowboy_mcp_redirects_check_memo( null );
    $row = cowboy_mcp_redirects_stored_row( $a['redirect_id'] ?? null );
    if ( is_wp_error( $row ) ) {
        return $row;
    }
    $patch = [];
    foreach ( $a as $key => $value ) {
        if ( ! in_array( $key, [ 'redirect_id', 'dry_run', 'confirm' ], true ) && ! str_starts_with( (string) $key, '_' ) ) {
            $patch[ $key ] = $value;
        }
    }
    if ( ! array_diff( array_keys( $patch ), [ 'example_url' ] ) ) {
        return new WP_Error( 'invalid_params', 'Give at least one field to change: source, target, code, regex, query, case_sensitive, ignore_trailing_slash, title, group_id or enabled.' );
    }
    $n = cowboy_mcp_redirects_normalize_item( $patch, $row );
    if ( is_wp_error( $n ) ) {
        return $n;
    }
    $checked = cowboy_mcp_redirects_validate( [ $n ], [ 'tool' => 'update', 'stored' => $row, 'changed' => $n['_changed'] ] );
    if ( $checked['errors'] ) {
        return new WP_Error( 'redirect_refused', (string) reset( $checked['errors'] ) );
    }
    // An enabled stored rule that already catches a protected path (made in wp-admin, or before these
    // checks) may only be switched off or given a new source, which validate() checks in full like a new
    // rule; re-targeting, re-coding, regrouping or retitling it while it still catches the path is
    // refused (owner ruling 2026-12-11). A disabled one may be edited while it stays off; turning it on
    // without a new source is refused here too. Runs after validate() so its more specific refusals win.
    $changed = (array) $n['_changed'];
    $live    = 'enabled' === ( $row['status'] ?? '' ) || in_array( 'enabled', $changed, true );
    if ( $changed && $live && ! in_array( 'source', $changed, true ) && ! ( $changed === [ 'enabled' ] && false === $patch['enabled'] ) ) {
        foreach ( cowboy_mcp_redirects_stored_warnings( $row ) as $warning ) {
            if ( str_starts_with( $warning, 'catches a protected path: ' ) ) {
                $hit = substr( $warning, strlen( 'catches a protected path: ' ) );
                return new WP_Error( 'redirect_refused', 'Refused: rule #' . (int) $row['id'] . " catches {$hit}, " . cowboy_mcp_redirects_protected_reason( $hit ) . '. Switch it off (enabled: false, on its own) or give it a new source; to change it otherwise, ask the owner to edit it in wp-admin › Redirection.' );
            }
        }
    }
    $a['_normalized'] = [ $n ];
    $a['_warnings']   = [ $checked['warnings'][0] ];
    return $a;
}

/** PRE_DISPATCH for wp_redirects_delete: always allowed except in Apache / Nginx groups. `_normalized` = [ stored row ]. */
function cowboy_mcp_redirects_check_delete( array $a ): array|WP_Error {
    cowboy_mcp_redirects_check_memo( null );
    $row = cowboy_mcp_redirects_stored_row( $a['redirect_id'] ?? null );
    if ( is_wp_error( $row ) ) {
        return $row;
    }
    $error = cowboy_mcp_redirects_group_error( (int) $row['group_id'], true );
    if ( $error !== null ) {
        return new WP_Error( 'redirect_refused', $error );
    }
    $a['_normalized'] = [ $row ];
    $a['_warnings']   = [ [] ];
    return $a;
}

/**
 * Warnings for a stored rule, shown in the list / check-url shapes: rules that break today's checks.
 *
 * @param Red_Item|array $row A Red_Item or a stored row (ARRAY_A).
 * @return string[]
 */
function cowboy_mcp_redirects_stored_warnings( Red_Item|array $row ): array {
    $item     = is_array( $row ) ? new Red_Item( $row ) : $row;
    $flags    = $item->source_flags;
    $url      = (string) $item->get_url();
    $warnings = [];
    if ( $flags === null || $url === '' ) {
        return $warnings;
    }
    if ( $item->is_regex() ) {
        if ( cowboy_mcp_redirects_regex_error( $url, ! $flags->is_ignore_case() ) !== null ) {
            $warnings[] = 'invalid regex: never matches';
        } else {
            $caught = cowboy_mcp_redirects_regex_protected_hit( $url, $flags );
            if ( $caught !== null ) {
                $warnings[] = 'catches a protected path: ' . $caught[1];
            }
        }
    } else {
        $hit = cowboy_mcp_redirects_protected( $url );
        if ( $hit === null && cowboy_mcp_redirects_index_any_query( $url, $flags ) ) {
            $hit = cowboy_mcp_redirects_home_path() . '/index.php?rest_route=';
        }
        if ( $hit !== null ) {
            $warnings[] = 'catches a protected path: ' . $hit;
        }
    }
    if ( $item->get_match_type() !== 'url' ) {
        $warnings[] = 'conditional rule: depends on ' . cowboy_mcp_redirects_condition_label( (string) $item->get_match_type() );
    }
    return $warnings;
}
