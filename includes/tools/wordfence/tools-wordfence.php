<?php
defined( 'ABSPATH' ) || exit;

/* ================================================================
 *  Guard — return empty when Wordfence is not active.
 * ================================================================ */

if ( ! Cowboy_MCP_Tools::domain_available( __FILE__ ) ) {
    return [ 'tools' => [], 'handlers' => [] ];
}

/* ================================================================
 *  Helpers
 * ================================================================ */

/**
 * Validate an IP address (v4 or v6).
 */
function cowboy_mcp_wordfence_validate_ip( string $ip ): bool {
    return filter_var( $ip, FILTER_VALIDATE_IP ) !== false;
}

/**
 * Check if the given IP matches the current request IP (self-lockout prevention).
 */
function cowboy_mcp_wordfence_is_own_ip( string $ip ): bool {
    if ( class_exists( 'wfUtils' ) && method_exists( 'wfUtils', 'getIP' ) ) {
        $own = cowboy_mcp_wordfence_ip_bin( (string) wfUtils::getIP() );
        // Compared as addresses, not strings (`::ffff:1.2.3.4`, `001.002.003.004`, case).
        return null !== $own && $own === cowboy_mcp_wordfence_ip_bin( $ip );
    }
    return false;
}

/** An IPv4 or IPv6 address as 16 bytes (IPv4 mapped into ::ffff:0:0/96), or null. */
function cowboy_mcp_wordfence_ip_bin( string $ip ): ?string {
    $ip = trim( $ip, " []\t" );
    if ( preg_match( '/^\d{1,3}(\.\d{1,3}){3}$/', $ip ) ) {
        $ip = implode( '.', array_map( 'intval', explode( '.', $ip ) ) ); // leading zeros
    }
    $bin = @inet_pton( $ip );
    if ( false === $bin ) {
        return null;
    }
    return 4 === strlen( $bin ) ? str_repeat( "\0", 10 ) . "\xff\xff" . $bin : $bin;
}

/** Whether a Wordfence pattern IP range ("a - b" or CIDR) covers the caller's own IP. */
function cowboy_mcp_wordfence_range_has_own_ip( string $range ): bool {
    if ( ! class_exists( 'wfUtils' ) || ! method_exists( 'wfUtils', 'getIP' ) ) {
        return false;
    }
    $own = cowboy_mcp_wordfence_ip_bin( (string) wfUtils::getIP() );
    if ( null === $own ) {
        return false;
    }
    if ( str_contains( $range, '/' ) ) {
        [ $net, $bits ] = array_pad( explode( '/', $range, 2 ), 2, '' );
        $net_bin        = cowboy_mcp_wordfence_ip_bin( $net );
        if ( null === $net_bin || ! is_numeric( $bits ) ) {
            return false;
        }
        $bits = (int) $bits + ( str_contains( $net, ':' ) ? 0 : 96 );
        $mask = '';
        for ( $i = 0; $i < 16; $i++ ) {
            $mask .= chr( $bits >= 8 ? 0xFF : ( $bits > 0 ? ( 0xFF << ( 8 - $bits ) ) & 0xFF : 0 ) );
            $bits -= 8;
        }
        return ( $own & $mask ) === ( $net_bin & $mask );
    }
    $parts = array_map( 'trim', explode( '-', $range, 2 ) );
    $start = cowboy_mcp_wordfence_ip_bin( $parts[0] );
    $end   = cowboy_mcp_wordfence_ip_bin( $parts[1] ?? $parts[0] );
    return null !== $start && null !== $end && strcmp( $own, $start ) >= 0 && strcmp( $own, $end ) <= 0;
}

/**
 * Decode Wordfence's binary IP columns (16-byte IPv6-mapped values) to text,
 * recursively, in rows returned by Wordfence's own APIs (e.g. wfActivityReport).
 */
function cowboy_mcp_wordfence_decode_ips( mixed $data ): mixed {
    if ( is_object( $data ) ) {
        $data = get_object_vars( $data );
    }
    if ( ! is_array( $data ) ) {
        return $data;
    }
    foreach ( $data as $key => $value ) {
        if ( is_array( $value ) || is_object( $value ) ) {
            $data[ $key ] = cowboy_mcp_wordfence_decode_ips( $value );
        } elseif ( is_string( $key ) && strcasecmp( $key, 'IP' ) === 0 && is_string( $value )
            && in_array( strlen( $value ), [ 4, 16 ], true ) && filter_var( $value, FILTER_VALIDATE_IP ) === false
            && class_exists( 'wfUtils' ) && method_exists( 'wfUtils', 'inet_ntop' ) ) {
            $decoded = @wfUtils::inet_ntop( $value );
            if ( is_string( $decoded ) && $decoded !== '' ) {
                $data[ $key ] = $decoded;
            }
        }
    }
    return $data;
}

/**
 * Standardize a block row for output.
 */
function cowboy_mcp_wordfence_format_block( object $block ): array {
    $code = isset( $block->type ) ? (int) $block->type : 0;
    [ $group, $kind ] = cowboy_mcp_wordfence_block_kind( $code );
    $expiration = isset( $block->expiration ) ? (int) $block->expiration : null;

    $formatted = [
        'id'        => $block->id ?? null,
        'type'      => $group,
        'kind'      => $kind,
        'reason'    => $block->reason ?? '',
        'permanent' => 0 === $expiration,
    ];

    // wfBlock gives IP blocks a readable address; a raw table row holds it binary.
    if ( ! empty( $block->ip ) ) {
        $formatted['ip'] = (string) $block->ip;
    } elseif ( ! empty( $block->IP ) && class_exists( 'wfUtils' ) && method_exists( 'wfUtils', 'inet_ntop' ) ) {
        $formatted['ip'] = wfUtils::inet_ntop( $block->IP );
    }

    if ( ! empty( $block->blockedTime ) ) {
        $formatted['blocked_at'] = gmdate( 'Y-m-d H:i:s', (int) $block->blockedTime );
    }
    if ( null !== $expiration ) {
        $formatted['expires_at'] = 0 === $expiration ? 'never' : gmdate( 'Y-m-d H:i:s', $expiration );
    }

    // Country rule fields.
    if ( 'country' === $group && isset( $block->parameters ) && is_array( $block->parameters ) ) {
        $formatted['countries']   = array_values( (array) ( $block->parameters['countries'] ?? [] ) );
        $formatted['block_login'] = ! empty( $block->parameters['blockLogin'] );
        $formatted['block_site']  = ! empty( $block->parameters['blockSite'] );
    }

    // Pattern block fields.
    if ( ! empty( $block->ipRange ) )   $formatted['ip_range']   = $block->ipRange;
    if ( ! empty( $block->hostname ) )  $formatted['hostname']   = $block->hostname;
    if ( ! empty( $block->userAgent ) ) $formatted['user_agent'] = $block->userAgent;
    if ( ! empty( $block->referrer ) )  $formatted['referrer']   = $block->referrer;

    return $formatted;
}

/**
 * Wordfence's numeric block type (wfBlock::TYPE_*) as [ group, kind ]. The group is
 * what wp_wordfence_list_blocks filters on: ip, country or pattern.
 */
function cowboy_mcp_wordfence_block_kind( int $code ): array {
    return match ( $code ) {
        1       => [ 'ip', 'manual' ],
        2       => [ 'ip', 'wordfence_network_temporary' ],
        3       => [ 'country', 'country' ],
        4       => [ 'pattern', 'pattern' ],
        5       => [ 'ip', 'rate_limit_block' ],
        6       => [ 'ip', 'rate_limit_throttle' ],
        7       => [ 'ip', 'login_lockout' ],
        8       => [ 'ip', 'automatic_temporary' ],
        9       => [ 'ip', 'automatic_permanent' ],
        default => [ 'unknown', 'type_' . $code ],
    };
}

/**
 * Standardize a scan issue row for output.
 */
function cowboy_mcp_wordfence_format_issue( array $issue ): array {
    return [
        'id'            => $issue['id'] ?? null,
        'time'          => ! empty( $issue['time'] ) ? gmdate( 'Y-m-d H:i:s', (int) $issue['time'] ) : null,
        'status'        => $issue['status'] ?? 'new',
        'type'          => $issue['type'] ?? 'unknown',
        'severity'      => (int) ( $issue['severity'] ?? 0 ),
        'ignoreP'       => $issue['ignoreP'] ?? '0',
        'ignoreC'       => $issue['ignoreC'] ?? '0',
        'short_msg'     => $issue['shortMsg'] ?? '',
        'long_msg'      => $issue['longMsg'] ?? '',
        'data'          => ! empty( $issue['data'] ) ? ( is_string( $issue['data'] ) ? json_decode( $issue['data'], true ) : $issue['data'] ) : null,
    ];
}

/**
 * Standardize a traffic hit row for output.
 */
function cowboy_mcp_wordfence_format_hit( array $hit ): array {
    $ip = $hit['IP'] ?? '';
    if ( $ip !== '' && class_exists( 'wfUtils' ) && method_exists( 'wfUtils', 'inet_ntop' ) ) {
        // IP may be binary.
        $decoded = @wfUtils::inet_ntop( $ip );
        if ( $decoded !== false ) {
            $ip = $decoded;
        }
    }

    return [
        'id'         => $hit['id'] ?? null,
        'attack_log_time' => ! empty( $hit['attackLogTime'] ) ? gmdate( 'Y-m-d H:i:s', (float) $hit['attackLogTime'] ) : null,
        'ctime'      => ! empty( $hit['ctime'] ) ? gmdate( 'Y-m-d H:i:s', (float) $hit['ctime'] ) : null,
        'ip'         => $ip,
        'status_code'=> $hit['statusCode'] ?? null,
        'is_google'  => $hit['isGoogle'] ?? 0,
        // Password-reset keys, tokens and signed links in visitors' URLs are masked.
        'url'        => Cowboy_MCP_Security::redact_url_query( (string) ( $hit['URL'] ?? '' ) ),
        'referer'    => Cowboy_MCP_Security::redact_url_query( (string) ( $hit['referer'] ?? '' ) ),
        'user_agent' => $hit['UA'] ?? '',
        'action'     => $hit['action'] ?? '',
        'action_description' => $hit['actionDescription'] ?? '',
    ];
}

/**
 * Map user-facing scan type string to wfScanner constant.
 */
function cowboy_mcp_wordfence_get_scan_type_constant( string $type ): string|WP_Error {
    if ( ! class_exists( 'wfScanner' ) ) {
        return new WP_Error( 'wordfence_error', 'wfScanner class not available.' );
    }

    return match ( $type ) {
        'quick'            => defined( 'wfScanner::SCAN_TYPE_QUICK' ) ? wfScanner::SCAN_TYPE_QUICK : 'quick',
        'limited'          => defined( 'wfScanner::SCAN_TYPE_LIMITED' ) ? wfScanner::SCAN_TYPE_LIMITED : 'limited',
        'standard'         => defined( 'wfScanner::SCAN_TYPE_STANDARD' ) ? wfScanner::SCAN_TYPE_STANDARD : 'standard',
        'high_sensitivity' => defined( 'wfScanner::SCAN_TYPE_HIGH_SENSITIVITY' ) ? wfScanner::SCAN_TYPE_HIGH_SENSITIVITY : 'high-sensitivity',
        default            => new WP_Error( 'invalid_param', "Invalid scan type: {$type}. Allowed: quick, limited, standard, high_sensitivity." ),
    };
}

/* ================================================================
 *  Settings allowlist — keys that may be read/written.
 * ================================================================ */

$cowboy_mcp_wordfence_settings_allowlist = [
    // Firewall.
    'firewallEnabled', 'wafStatus', 'learningModeGracePeriodEnabled', 'learningModeGracePeriod',
    'wafRules', 'disableWAFIPBlocking', 'whitelistedIPs', 'bannedURLs',
    // Brute force.
    'loginSecurityEnabled', 'loginSec_maxFailures', 'loginSec_maxForgotPasswd',
    'loginSec_countFailMins', 'loginSec_lockoutMins', 'loginSec_strongPasswds',
    'loginSec_breachPasswds', 'loginSec_maskLoginErrors',
    // Scanning.
    'scheduleScan', 'scanType', 'scansEnabled_core', 'scansEnabled_coreUnknown',
    'scansEnabled_malware', 'scansEnabled_fileContents', 'scansEnabled_fileContentsGSB',
    'scansEnabled_posts', 'scansEnabled_comments', 'scansEnabled_passwds',
    'scansEnabled_diskSpace', 'scansEnabled_wafStatus', 'scansEnabled_options',
    'scansEnabled_dns', 'scan_include_extra', 'scan_exclude',
    'scansEnabled_oldVersions', 'scansEnabled_suspectedFiles', 'scansEnabled_heartbleed',
    // Blocking.
    'blockFakeBots', 'neverBlockBG', 'maxGlobalRequests', 'maxGlobalRequests_action',
    'maxRequestsCrawlers', 'maxRequestsCrawlers_action', 'max404Crawlers', 'max404Crawlers_action',
    'maxRequestsHumans', 'maxRequestsHumans_action', 'max404Humans', 'max404Humans_action',
    // Notifications.
    'alertOn_update', 'alertOn_scanIssues', 'alertOn_block', 'alertOn_loginLockout',
    'alertOn_lostPasswdForm', 'alertOn_adminLogin', 'alertOn_nonAdminLogin',
    'alert_maxHourly',
    // General.
    'liveTrafficEnabled', 'liveTraf_ignorePublishers', 'autoUpdate',
];

/* Protection-affecting keys: writing these can disable the firewall or brute-force
 * protection, so they require an explicit confirm:true even when safe mode is off. */
$cowboy_mcp_wordfence_guarded = [
    'firewallEnabled', 'wafStatus', 'disableWAFIPBlocking', 'loginSecurityEnabled',
    'loginSec_maxFailures', 'loginSec_maxForgotPasswd', 'loginSec_countFailMins', 'loginSec_lockoutMins',
];

/* ================================================================
 *  Settings category map — for grouped reads.
 * ================================================================ */

$cowboy_mcp_wordfence_settings_categories = [
    'firewall' => [
        'firewallEnabled', 'wafStatus', 'learningModeGracePeriodEnabled', 'learningModeGracePeriod',
        'disableWAFIPBlocking', 'whitelistedIPs', 'bannedURLs',
    ],
    'scanning' => [
        'scheduleScan', 'scanType', 'scansEnabled_core', 'scansEnabled_coreUnknown',
        'scansEnabled_malware', 'scansEnabled_fileContents', 'scansEnabled_fileContentsGSB',
        'scansEnabled_posts', 'scansEnabled_comments', 'scansEnabled_passwds',
        'scansEnabled_diskSpace', 'scansEnabled_wafStatus', 'scansEnabled_options',
        'scansEnabled_dns', 'scan_include_extra', 'scan_exclude',
        'scansEnabled_oldVersions', 'scansEnabled_suspectedFiles', 'scansEnabled_heartbleed',
    ],
    'blocking' => [
        'blockFakeBots', 'neverBlockBG', 'maxGlobalRequests', 'maxGlobalRequests_action',
        'maxRequestsCrawlers', 'maxRequestsCrawlers_action', 'max404Crawlers', 'max404Crawlers_action',
        'maxRequestsHumans', 'maxRequestsHumans_action', 'max404Humans', 'max404Humans_action',
    ],
    'login' => [
        'loginSecurityEnabled', 'loginSec_maxFailures', 'loginSec_maxForgotPasswd',
        'loginSec_countFailMins', 'loginSec_lockoutMins', 'loginSec_strongPasswds',
        'loginSec_breachPasswds', 'loginSec_maskLoginErrors',
    ],
    'notifications' => [
        'alertOn_update', 'alertOn_scanIssues', 'alertOn_block', 'alertOn_loginLockout',
        'alertOn_lostPasswdForm', 'alertOn_adminLogin', 'alertOn_nonAdminLogin',
        'alert_maxHourly',
    ],
];

/* ================================================================
 *  Tool definitions & handlers
 * ================================================================ */

return [
    'tools' => [

        /* ── Scanning ──────────────────────────────────────────── */

        Cowboy_MCP_Tools::tool( 'wp_wordfence_start_scan', '[Security] Trigger an asynchronous Wordfence security scan. Poll wp_wordfence_get_scan_status for progress.', [
            'type' => [ 'type' => 'string', 'description' => 'Scan type', 'enum' => [ 'quick', 'limited', 'standard', 'high_sensitivity' ], 'default' => 'standard' ],
        ], [
            'title'           => 'Start Wordfence Scan',
            'readOnlyHint'    => false,
            'destructiveHint' => true,
            'idempotentHint'  => false,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_wordfence_get_scan_status', '[Security] Get current Wordfence scan status: running state, progress, and last scan results.', [], [
            'title'           => 'Get Scan Status',
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_wordfence_list_scan_issues', '[Security] List Wordfence scan findings. Filter by status (new/ignoreP/ignoreC), type, or severity.', [
            'status'   => [ 'type' => 'string', 'description' => 'Filter by status: new, ignoreP, ignoreC', 'enum' => [ 'new', 'ignoreP', 'ignoreC' ] ],
            'type'     => [ 'type' => 'string', 'description' => 'Filter by issue type (e.g., file, knownfile, database, post)' ],
            'severity' => [ 'type' => 'integer', 'description' => 'Minimum severity level (1-10)' ],
            'limit'    => [ 'type' => 'integer', 'description' => 'Max issues to return', 'default' => 50 ],
            'offset'   => [ 'type' => 'integer', 'description' => 'Number of issues to skip', 'default' => 0 ],
        ], [
            'title'           => 'List Scan Issues',
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_wordfence_resolve_scan_issue', '[Security] Resolve a Wordfence scan issue: mark as permanently ignored (ignoreP), ignored until changed (ignoreC), or delete it.', [
            'issue_id' => [ 'type' => 'integer', 'description' => 'Scan issue ID', 'required' => true ],
            'action'   => [ 'type' => 'string', 'description' => 'Resolution action', 'enum' => [ 'ignoreP', 'ignoreC', 'delete' ], 'required' => true ],
        ], [
            'title'           => 'Resolve Scan Issue',
            'readOnlyHint'    => false,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_wordfence_delete_scan_issues', '[Security] Bulk delete all resolved/ignored scan issues.', [
            'status' => [ 'type' => 'string', 'description' => 'Delete issues with this status', 'enum' => [ 'ignoreP', 'ignoreC' ], 'required' => true ],
        ], [
            'title'           => 'Delete Scan Issues',
            'readOnlyHint'    => false,
            'destructiveHint' => true,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        /* ── Blocking ──────────────────────────────────────────── */

        Cowboy_MCP_Tools::tool( 'wp_wordfence_list_blocks', '[Security] List Wordfence IP, country, and pattern blocks. Filter by type.', [
            'type'   => [ 'type' => 'string', 'description' => 'Filter by block type', 'enum' => [ 'ip', 'country', 'pattern' ] ],
            'limit'  => [ 'type' => 'integer', 'description' => 'Max blocks to return', 'default' => 50 ],
            'offset' => [ 'type' => 'integer', 'description' => 'Number of blocks to skip', 'default' => 0 ],
        ], [
            'title'           => 'List Blocks',
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_wordfence_block_ip', '[Security] Block an IP address. Includes self-lockout prevention. Optionally set a duration in seconds (0 = permanent).', [
            'ip'       => [ 'type' => 'string', 'description' => 'IP address to block (IPv4 or IPv6)', 'required' => true ],
            'reason'   => [ 'type' => 'string', 'description' => 'Reason for blocking', 'default' => 'Blocked via MCP Bridge' ],
            'duration' => [ 'type' => 'integer', 'description' => 'Block duration in seconds (0 = permanent)', 'default' => 0 ],
        ], [
            'title'           => 'Block IP',
            'readOnlyHint'    => false,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_wordfence_unblock_ip', '[Security] Remove an IP block by IP address or block ID.', [
            'ip'       => [ 'type' => 'string', 'description' => 'IP address to unblock' ],
            'block_id' => [ 'type' => 'integer', 'description' => 'Block ID to remove' ],
        ], [
            'title'           => 'Unblock IP',
            'readOnlyHint'    => false,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_wordfence_block_country', '[Security] Add countries to Wordfence\'s country block rule. Wordfence keeps ONE rule: its login and site switches apply to every country in it, including countries already there. Never removes countries or switches blocking off; rule_countries in the result lists every country the rule now covers. Requires Wordfence Premium.', [
            'countries'  => [ 'type' => 'array', 'description' => 'Array of 2-letter country codes (ISO 3166-1 alpha-2)', 'items' => [ 'type' => 'string' ], 'required' => true ],
            'block_login' => [ 'type' => 'boolean', 'description' => 'true switches login blocking on for the whole rule (every country in it). false leaves the rule\'s current login setting as it is.', 'default' => true ],
            'block_site'  => [ 'type' => 'boolean', 'description' => 'true switches site-access blocking on for the whole rule, so countries already in it lose site access too. false leaves the rule\'s current site setting as it is.', 'default' => false ],
        ], [
            'title'           => 'Block Countries',
            'readOnlyHint'    => false,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_wordfence_block_pattern', '[Security] Create a pattern-based block: IP range, hostname, user agent, or referrer.', [
            'ip_range'   => [ 'type' => 'string', 'description' => 'IP range in CIDR or dash notation (e.g., 192.168.1.0/24 or 192.168.1.1-192.168.1.255)' ],
            'hostname'   => [ 'type' => 'string', 'description' => 'Hostname pattern to block' ],
            'user_agent' => [ 'type' => 'string', 'description' => 'User agent pattern to block' ],
            'referrer'   => [ 'type' => 'string', 'description' => 'Referrer pattern to block' ],
            'reason'     => [ 'type' => 'string', 'description' => 'Reason for blocking', 'default' => 'Pattern blocked via MCP Bridge' ],
        ], [
            'title'           => 'Block Pattern',
            'readOnlyHint'    => false,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        /* ── Firewall ──────────────────────────────────────────── */

        Cowboy_MCP_Tools::tool( 'wp_wordfence_firewall_status', '[Security] Get Wordfence firewall status: mode, WAF status, brute force protection, learning mode, and premium status.', [], [
            'title'           => 'Firewall Status',
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_wordfence_set_firewall_mode', '[Security] Set Wordfence firewall mode: enabled, learning, or disabled.', [
            'mode' => [ 'type' => 'string', 'description' => 'Firewall mode', 'enum' => [ 'enabled', 'learning', 'disabled' ], 'required' => true ],
        ], [
            'title'           => 'Set Firewall Mode',
            'readOnlyHint'    => false,
            'destructiveHint' => true,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        /* ── Live Traffic ──────────────────────────────────────── */

        Cowboy_MCP_Tools::tool( 'wp_wordfence_get_live_traffic', '[Security] Get recent Wordfence live traffic hits. Filter by IP, status code, or action.', [
            'ip'          => [ 'type' => 'string', 'description' => 'Filter by IP address' ],
            'status_code' => [ 'type' => 'integer', 'description' => 'Filter by HTTP status code' ],
            'action'      => [ 'type' => 'string', 'description' => 'Filter by action (e.g., loginOK, loginFailValidUsername, blocked:waf)' ],
            'limit'       => [ 'type' => 'integer', 'description' => 'Max hits to return', 'default' => 50 ],
            'offset'      => [ 'type' => 'integer', 'description' => 'Number of hits to skip', 'default' => 0 ],
        ], [
            'title'           => 'Get Live Traffic',
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_wordfence_get_login_attempts', '[Security] Get Wordfence login attempt history. Filter by action (loginOK/loginFailValidUsername/loginFailInvalidUsername) or IP/username.', [
            'action'   => [ 'type' => 'string', 'description' => 'Filter by login action', 'enum' => [ 'loginOK', 'loginFailValidUsername', 'loginFailInvalidUsername' ] ],
            'ip'       => [ 'type' => 'string', 'description' => 'Filter by IP address' ],
            'username' => [ 'type' => 'string', 'description' => 'Filter by username' ],
            'limit'    => [ 'type' => 'integer', 'description' => 'Max entries to return', 'default' => 50 ],
            'offset'   => [ 'type' => 'integer', 'description' => 'Number of entries to skip', 'default' => 0 ],
        ], [
            'title'           => 'Get Login Attempts',
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        /* ── Activity & Settings ──────────────────────────────── */

        Cowboy_MCP_Tools::tool( 'wp_wordfence_get_activity_report', '[Security] Get Wordfence activity summary: top blocked IPs, countries, failed logins, and attack counts.', [], [
            'title'           => 'Activity Report',
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_wordfence_get_settings', '[Security] Get Wordfence settings grouped by category: firewall, scanning, blocking, login, notifications. Specify a category or get all.', [
            'category' => [ 'type' => 'string', 'description' => 'Settings category to return', 'enum' => [ 'firewall', 'scanning', 'blocking', 'login', 'notifications' ] ],
        ], [
            'title'           => 'Get Wordfence Settings',
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),

        Cowboy_MCP_Tools::tool( 'wp_wordfence_update_settings', '[Security] Update Wordfence settings. Only allowlisted configuration keys are accepted; sensitive keys like apiKey and isPaid are blocked.', [
            'settings' => [ 'type' => 'object', 'description' => 'Key-value pairs of settings to update', 'required' => true ],
        ], [
            'title'           => 'Update Wordfence Settings',
            'readOnlyHint'    => false,
            'destructiveHint' => true,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ] ),
    ],

    'handlers' => [

        /* ── Scanning ──────────────────────────────────────────── */

        'wp_wordfence_start_scan' => function ( array $a ): array|WP_Error {
            if ( ! class_exists( 'wfConfig' ) || ! class_exists( 'wordfence' ) ) {
                return new WP_Error( 'wordfence_error', 'Wordfence classes not available.' );
            }

            $type = $a['type'] ?? 'standard';
            $scan_type = cowboy_mcp_wordfence_get_scan_type_constant( $type );
            if ( is_wp_error( $scan_type ) ) {
                return $scan_type;
            }

            // Check if scan is already running.
            if ( wfConfig::get( 'wf_scanRunning' ) ) {
                return new WP_Error( 'scan_running', 'A scan is already in progress. Use wp_wordfence_get_scan_status to check progress.' );
            }

            // Set scan type before starting.
            if ( class_exists( 'wfScanner' ) ) {
                $scanner = new wfScanner();
                if ( method_exists( $scanner, 'scanType' ) ) {
                    wfConfig::set( 'scanType', $scan_type );
                }
            }

            // Trigger the scan via Wordfence's AJAX callback.
            if ( method_exists( 'wordfence', 'ajax_startScan_callback' ) ) {
                // Buffer output since the callback may echo.
                ob_start();
                try {
                    wordfence::ajax_startScan_callback();
                } catch ( \Throwable $e ) {
                    ob_end_clean();
                    return new WP_Error( 'scan_error', 'Failed to start scan: ' . $e->getMessage() );
                }
                ob_end_clean();
            } else {
                return new WP_Error( 'wordfence_error', 'wordfence::ajax_startScan_callback() not available.' );
            }

            return [
                'triggered'  => true,
                'scan_type'  => $type,
                'message'    => 'Scan started asynchronously. Use wp_wordfence_get_scan_status to poll progress.',
            ];
        },

        'wp_wordfence_get_scan_status' => function ( array $a ): array|WP_Error {
            if ( ! class_exists( 'wfConfig' ) ) {
                return new WP_Error( 'wordfence_error', 'wfConfig class not available.' );
            }

            $running        = (bool) wfConfig::get( 'wf_scanRunning' );
            $last_completed = wfConfig::get( 'lastScanCompleted' );
            $last_failed    = wfConfig::get( 'lastScanFailureType' );
            $scan_stage     = wfConfig::get( 'wf_scanStageCount' );

            // Count open issues.
            global $wpdb;
            $issues_table = Cowboy_MCP_Compat::wordfence_table( 'wfIssues' );
            $open_count   = 0;
            if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $issues_table ) ) === $issues_table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                $open_count = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                    "SELECT COUNT(*) FROM %i WHERE status = 'new'",
                    $issues_table
                ) );
            }

            $status = [
                'running'             => $running,
                'last_completed'      => $last_completed ? gmdate( 'Y-m-d H:i:s', (int) $last_completed ) : null,
                'last_failure_type'   => $last_failed ?: null,
                'scan_stage'          => $scan_stage ?: null,
                'open_issues'         => $open_count,
            ];

            // Get current scan summary if available.
            $summary = wfConfig::get( 'wf_summaryItems' );
            if ( $summary ) {
                $decoded = is_string( $summary ) ? json_decode( $summary, true ) : $summary;
                if ( is_array( $decoded ) ) {
                    $status['summary'] = $decoded;
                }
            }

            return $status;
        },

        'wp_wordfence_list_scan_issues' => function ( array $a ): array|WP_Error {
            global $wpdb;
            $table = Cowboy_MCP_Compat::wordfence_table( 'wfIssues' );

            if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                return new WP_Error( 'wordfence_error', 'Wordfence issues table not found.' );
            }

            $conditions = [];

            if ( ! empty( $a['status'] ) ) {
                $conditions[] = $wpdb->prepare( 'status = %s', sanitize_text_field( $a['status'] ) );
            }
            if ( ! empty( $a['type'] ) ) {
                $conditions[] = $wpdb->prepare( 'type = %s', sanitize_text_field( $a['type'] ) );
            }
            if ( isset( $a['severity'] ) ) {
                $conditions[] = $wpdb->prepare( 'severity >= %d', (int) $a['severity'] );
            }

            $where_sql = ! empty( $conditions ) ? 'WHERE ' . implode( ' AND ', $conditions ) : '';
            $limit     = max( 1, min( 200, (int) ( $a['limit'] ?? 50 ) ) );
            $offset    = max( 0, (int) ( $a['offset'] ?? 0 ) );

            // Count total matching.
            $count_sql = $wpdb->prepare( "SELECT COUNT(*) FROM %i", $table ) . " $where_sql";
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
            $total = (int) $wpdb->get_var( $count_sql );

            // Fetch page.
            $select_sql = $wpdb->prepare( "SELECT * FROM %i", $table ) . " $where_sql " . $wpdb->prepare( "ORDER BY severity DESC, time DESC LIMIT %d OFFSET %d", $limit, $offset );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
            $rows = $wpdb->get_results( $select_sql, ARRAY_A );

            $issues = array_map( 'cowboy_mcp_wordfence_format_issue', $rows ?: [] );

            return [
                'total'  => $total,
                'offset' => $offset,
                'limit'  => $limit,
                'issues' => $issues,
            ];
        },

        'wp_wordfence_resolve_scan_issue' => function ( array $a ): array|WP_Error {
            global $wpdb;
            $table = Cowboy_MCP_Compat::wordfence_table( 'wfIssues' );

            $issue_id = (int) ( $a['issue_id'] ?? 0 );
            $action   = $a['action'] ?? '';

            if ( $issue_id <= 0 ) {
                return new WP_Error( 'invalid_param', 'issue_id must be a positive integer.' );
            }
            if ( ! in_array( $action, [ 'ignoreP', 'ignoreC', 'delete' ], true ) ) {
                return new WP_Error( 'invalid_param', 'action must be ignoreP, ignoreC, or delete.' );
            }

            // Verify issue exists.
            $exists = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE id = %d", $table, $issue_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            if ( ! $exists ) {
                return new WP_Error( 'not_found', "Scan issue #{$issue_id} not found." );
            }

            if ( $action === 'delete' ) {
                $wpdb->delete( $table, [ 'id' => $issue_id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            } else {
                $wpdb->update( $table, [ 'status' => $action ], [ 'id' => $issue_id ], [ '%s' ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
            }

            return [
                'resolved'  => true,
                'issue_id'  => $issue_id,
                'action'    => $action,
            ];
        },

        'wp_wordfence_delete_scan_issues' => function ( array $a ): array|WP_Error {
            global $wpdb;
            $table = Cowboy_MCP_Compat::wordfence_table( 'wfIssues' );

            $status = $a['status'] ?? '';
            if ( ! in_array( $status, [ 'ignoreP', 'ignoreC' ], true ) ) {
                return new WP_Error( 'invalid_param', 'status must be ignoreP or ignoreC.' );
            }

            $count = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                "SELECT COUNT(*) FROM %i WHERE status = %s",
                $table,
                $status
            ) );

            if ( $count === 0 ) {
                return [ 'deleted' => 0, 'status' => $status, 'message' => 'No matching issues to delete.' ];
            }

            $wpdb->delete( $table, [ 'status' => $status ], [ '%s' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

            return [
                'deleted' => $count,
                'status'  => $status,
            ];
        },

        /* ── Blocking ──────────────────────────────────────────── */

        'wp_wordfence_list_blocks' => function ( array $a ): array|WP_Error {
            if ( ! class_exists( 'wfBlock' ) ) {
                return new WP_Error( 'wordfence_error', 'wfBlock class not available.' );
            }

            $limit  = max( 1, min( 200, (int) ( $a['limit'] ?? 50 ) ) );
            $offset = max( 0, (int) ( $a['offset'] ?? 0 ) );

            $type_filter = ! empty( $a['type'] ) ? sanitize_text_field( $a['type'] ) : null;
            if ( null !== $type_filter && ! in_array( $type_filter, [ 'ip', 'country', 'pattern' ], true ) ) {
                return new WP_Error( 'invalid_param', 'type must be ip, country or pattern.' );
            }
            // Wordfence's numeric types in the requested group (empty = every type).
            $of_types = null === $type_filter ? [] : array_values( array_filter(
                range( 1, 9 ),
                fn( $code ) => cowboy_mcp_wordfence_block_kind( $code )[0] === $type_filter
            ) );

            $all_blocks = [];
            if ( method_exists( 'wfBlock', 'allBlocks' ) ) {
                foreach ( wfBlock::allBlocks( true, $of_types ) as $block ) {
                    $all_blocks[] = cowboy_mcp_wordfence_format_block( $block );
                }
            }

            $total  = count( $all_blocks );
            $paged  = array_slice( $all_blocks, $offset, $limit );

            return [
                'total'  => $total,
                'offset' => $offset,
                'limit'  => $limit,
                'blocks' => $paged,
            ];
        },

        'wp_wordfence_block_ip' => function ( array $a ): array|WP_Error {
            if ( ! class_exists( 'wfBlock' ) ) {
                return new WP_Error( 'wordfence_error', 'wfBlock class not available.' );
            }

            $ip = $a['ip'] ?? '';
            if ( ! cowboy_mcp_wordfence_validate_ip( $ip ) ) {
                return new WP_Error( 'invalid_param', 'Invalid IP address.' );
            }

            // Self-lockout prevention.
            if ( cowboy_mcp_wordfence_is_own_ip( $ip ) ) {
                return new WP_Error( 'self_lockout', 'Cannot block your own IP address. This would lock you out.' );
            }

            $reason   = sanitize_text_field( $a['reason'] ?? 'Blocked via MCP Bridge' );
            $duration = (int) ( $a['duration'] ?? 0 );
            if ( $duration < 0 ) {
                return new WP_Error( 'invalid_param', 'duration must be 0 (permanent) or a number of seconds.' );
            }

            if ( ! method_exists( 'wfBlock', 'createIP' ) ) {
                return new WP_Error( 'wordfence_error', 'wfBlock::createIP() not available.' );
            }
            $never_blocked = 'Wordfence did not block this address. It is in a range Wordfence never blocks (an allowlisted service or a private/internal range). Nothing was changed.';
            if ( method_exists( 'wfBlock', 'isWhitelisted' ) && wfBlock::isWhitelisted( $ip ) ) {
                return new WP_Error( 'wordfence_error', $never_blocked );
            }

            // Blocking an address again replaces its manual block (new reason and duration).
            // Wordfence's createIP() only updates blocks that expire, so a permanent one would be duplicated.
            if ( method_exists( 'wfBlock', 'findIPBlock' ) && method_exists( 'wfBlock', 'removeBlockIDs' ) ) {
                $existing = wfBlock::findIPBlock( $ip );
                if ( is_object( $existing ) && 1 === (int) $existing->type ) { // wfBlock::TYPE_IP_MANUAL
                    wfBlock::removeBlockIDs( [ (int) $existing->id ], false, false );
                }
            }

            // Wordfence's order: reason, IP, duration in seconds (0 = forever).
            wfBlock::createIP( $reason, $ip, $duration );

            // Wordfence silently skips addresses it never blocks; never answer blocked: true then.
            $block = method_exists( 'wfBlock', 'findIPBlock' ) ? wfBlock::findIPBlock( $ip ) : null;
            if ( false === $block ) {
                return new WP_Error( 'wordfence_error', $never_blocked );
            }

            $result = [
                'blocked'    => true,
                'ip'         => $ip,
                'reason'     => $reason,
                'duration'   => $duration === 0 ? 'permanent' : "{$duration} seconds",
            ];
            if ( is_object( $block ) ) {
                $formatted            = cowboy_mcp_wordfence_format_block( $block );
                $result['block_id']   = $formatted['id'];
                $result['expires_at'] = $formatted['expires_at'] ?? null;
            }
            return $result;
        },

        'wp_wordfence_unblock_ip' => function ( array $a ): array|WP_Error {
            if ( ! class_exists( 'wfBlock' ) ) {
                return new WP_Error( 'wordfence_error', 'wfBlock class not available.' );
            }

            $ip       = $a['ip'] ?? '';
            $block_id = isset( $a['block_id'] ) ? (int) $a['block_id'] : 0;

            if ( $ip === '' && $block_id <= 0 ) {
                return new WP_Error( 'invalid_param', 'Provide either ip or block_id.' );
            }

            if ( $ip !== '' ) {
                if ( ! cowboy_mcp_wordfence_validate_ip( $ip ) ) {
                    return new WP_Error( 'invalid_param', 'Invalid IP address.' );
                }
                if ( method_exists( 'wfBlock', 'unblockIP' ) ) {
                    wfBlock::unblockIP( $ip );
                } else {
                    return new WP_Error( 'wordfence_error', 'wfBlock::unblockIP() not available.' );
                }
                return [ 'unblocked' => true, 'ip' => $ip ];
            }

            if ( method_exists( 'wfBlock', 'removeBlockIDs' ) ) {
                wfBlock::removeBlockIDs( [ $block_id ] );
            } else {
                return new WP_Error( 'wordfence_error', 'wfBlock::removeBlockIDs() not available.' );
            }

            return [ 'unblocked' => true, 'block_id' => $block_id ];
        },

        'wp_wordfence_block_country' => function ( array $a ): array|WP_Error {
            if ( ! class_exists( 'wfConfig' ) || ! class_exists( 'wfBlock' ) || ! method_exists( 'wfBlock', 'createCountry' ) ) {
                return new WP_Error( 'wordfence_error', 'wfBlock::createCountry() not available.' );
            }

            // Premium check.
            if ( ! wfConfig::get( 'isPaid' ) ) {
                return new WP_Error( 'premium_required', 'Country blocking requires Wordfence Premium.' );
            }

            $countries = $a['countries'] ?? [];
            if ( ! is_array( $countries ) || empty( $countries ) ) {
                return new WP_Error( 'invalid_param', 'countries must be a non-empty array of 2-letter country codes.' );
            }

            // Validate country codes (2-char alpha).
            $valid_countries = [];
            foreach ( $countries as $code ) {
                $code = strtoupper( sanitize_text_field( (string) $code ) );
                if ( preg_match( '/^[A-Z]{2}$/', $code ) ) {
                    $valid_countries[] = $code;
                }
            }
            $valid_countries = array_values( array_unique( $valid_countries ) );

            if ( empty( $valid_countries ) ) {
                return new WP_Error( 'invalid_param', 'No valid 2-letter country codes provided.' );
            }

            // Wordfence keeps one country rule: its countries and switches apply together.
            // Merge into it the way Wordfence's Blocking page does, never switching anything off.
            $existing = method_exists( 'wfBlock', 'countryBlocks' ) ? wfBlock::countryBlocks( true ) : [];
            $rule     = $existing ? reset( $existing ) : null;
            $params   = ( $rule && is_array( $rule->parameters ) ) ? $rule->parameters : [];

            $block_login = ! empty( $a['block_login'] ?? true ) || ! empty( $params['blockLogin'] );
            $block_site  = ! empty( $a['block_site'] ?? false ) || ! empty( $params['blockSite'] );
            if ( ! $block_login && ! $block_site ) {
                return new WP_Error( 'invalid_param', 'Nothing to block: set block_login or block_site to true.' );
            }

            $merged = array_values( array_unique( array_merge( (array) ( $params['countries'] ?? [] ), $valid_countries ) ) );

            // Self-lockout prevention: never block site access from the caller's own country.
            if ( $block_site && class_exists( 'wfUtils' ) && method_exists( 'wfUtils', 'IP2Country' ) && method_exists( 'wfUtils', 'getIP' ) ) {
                $own_country = strtoupper( (string) wfUtils::IP2Country( (string) wfUtils::getIP() ) );
                if ( '' !== $own_country && in_array( $own_country, $merged, true ) ) {
                    return new WP_Error( 'self_lockout', "Cannot block site access from {$own_country}: this request comes from there and would be locked out." );
                }
            }

            $reason = ( $rule && '' !== (string) $rule->reason ) ? (string) $rule->reason : 'Blocked via MCP Bridge';
            wfBlock::createCountry( $reason, $block_login, $block_site, $merged );

            return [
                'blocked'        => true,
                'countries'      => $valid_countries,
                'block_login'    => $block_login,
                'block_site'     => $block_site,
                'rule_countries' => $merged,
                'total_blocked'  => count( $merged ),
            ];
        },

        'wp_wordfence_block_pattern' => function ( array $a ): array|WP_Error {
            if ( ! class_exists( 'wfBlock' ) ) {
                return new WP_Error( 'wordfence_error', 'wfBlock class not available.' );
            }

            $ip_range   = sanitize_text_field( $a['ip_range'] ?? '' );
            $hostname   = sanitize_text_field( $a['hostname'] ?? '' );
            $user_agent = sanitize_text_field( $a['user_agent'] ?? '' );
            $referrer   = sanitize_text_field( $a['referrer'] ?? '' );
            $reason     = sanitize_text_field( $a['reason'] ?? 'Pattern blocked via MCP Bridge' );

            if ( $ip_range === '' && $hostname === '' && $user_agent === '' && $referrer === '' ) {
                return new WP_Error( 'invalid_param', 'At least one pattern field is required: ip_range, hostname, user_agent, or referrer.' );
            }
            if ( $ip_range !== '' && cowboy_mcp_wordfence_range_has_own_ip( $ip_range ) ) {
                return new WP_Error( 'self_block', 'Refusing to block an IP range that includes the address this request comes from.' );
            }

            if ( method_exists( 'wfBlock', 'createPattern' ) ) {
                wfBlock::createPattern( $reason, $ip_range, $hostname, $user_agent, $referrer );
            } else {
                return new WP_Error( 'wordfence_error', 'wfBlock::createPattern() not available.' );
            }

            return [
                'blocked'    => true,
                'type'       => 'pattern',
                'ip_range'   => $ip_range ?: null,
                'hostname'   => $hostname ?: null,
                'user_agent' => $user_agent ?: null,
                'referrer'   => $referrer ?: null,
                'reason'     => $reason,
            ];
        },

        /* ── Firewall ──────────────────────────────────────────── */

        'wp_wordfence_firewall_status' => function ( array $a ): array|WP_Error {
            if ( ! class_exists( 'wfConfig' ) ) {
                return new WP_Error( 'wordfence_error', 'wfConfig class not available.' );
            }

            $status = [
                'firewall_enabled'      => (bool) wfConfig::get( 'firewallEnabled', false ),
                'waf_status'            => wfConfig::get( 'wafStatus', 'disabled' ),
                'learning_mode'         => (bool) wfConfig::get( 'learningModeGracePeriodEnabled', false ),
                'learning_mode_until'   => null,
                'brute_force_enabled'   => (bool) wfConfig::get( 'loginSecurityEnabled', false ),
                'max_login_failures'    => (int) wfConfig::get( 'loginSec_maxFailures', 20 ),
                'lockout_duration_mins' => (int) wfConfig::get( 'loginSec_lockoutMins', 5 ),
                'is_premium'            => (bool) wfConfig::get( 'isPaid', false ),
                'block_fake_bots'       => (bool) wfConfig::get( 'blockFakeBots', false ),
            ];

            $grace_period = wfConfig::get( 'learningModeGracePeriod' );
            if ( $grace_period ) {
                $status['learning_mode_until'] = gmdate( 'Y-m-d H:i:s', (int) $grace_period );
            }

            // WAF rules count if available.
            if ( class_exists( 'wfWAF' ) && method_exists( 'wfWAF', 'getInstance' ) ) {
                try {
                    $waf = wfWAF::getInstance();
                    if ( $waf && method_exists( $waf, 'getRules' ) ) {
                        $rules = $waf->getRules();
                        $status['waf_rules_count'] = is_array( $rules ) ? count( $rules ) : 0;
                    }
                } catch ( \Throwable $e ) {
                    // WAF may not be initialized in REST context.
                }
            }

            return $status;
        },

        'wp_wordfence_set_firewall_mode' => function ( array $a ): array|WP_Error {
            if ( ! class_exists( 'wfConfig' ) ) {
                return new WP_Error( 'wordfence_error', 'wfConfig class not available.' );
            }

            $mode = $a['mode'] ?? '';

            $waf_value = match ( $mode ) {
                'enabled'  => 'enabled',
                'learning' => 'learning-mode',
                'disabled' => 'disabled',
                default    => null,
            };

            if ( $waf_value === null ) {
                return new WP_Error( 'invalid_param', 'mode must be enabled, learning, or disabled.' );
            }

            wfConfig::set( 'wafStatus', $waf_value );

            if ( $mode === 'enabled' ) {
                wfConfig::set( 'firewallEnabled', 1 );
            } elseif ( $mode === 'disabled' ) {
                wfConfig::set( 'firewallEnabled', 0 );
            }

            return [
                'updated'    => true,
                'mode'       => $mode,
                'waf_status' => $waf_value,
            ];
        },

        /* ── Live Traffic ──────────────────────────────────────── */

        'wp_wordfence_get_live_traffic' => function ( array $a ): array|WP_Error {
            global $wpdb;
            $table = Cowboy_MCP_Compat::wordfence_table( 'wfHits' );

            if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                return new WP_Error( 'wordfence_error', 'Wordfence hits table not found. Live traffic may be disabled.' );
            }

            $conditions = [];

            if ( ! empty( $a['ip'] ) ) {
                if ( ! cowboy_mcp_wordfence_validate_ip( $a['ip'] ) ) {
                    return new WP_Error( 'invalid_param', 'Invalid IP address.' );
                }
                // Wordfence stores IPs as binary.
                if ( class_exists( 'wfUtils' ) && method_exists( 'wfUtils', 'inet_pton' ) ) {
                    $conditions[] = $wpdb->prepare( 'IP = %s', wfUtils::inet_pton( $a['ip'] ) );
                }
            }

            if ( isset( $a['status_code'] ) ) {
                $conditions[] = $wpdb->prepare( 'statusCode = %d', (int) $a['status_code'] );
            }

            if ( ! empty( $a['action'] ) ) {
                $conditions[] = $wpdb->prepare( 'action = %s', sanitize_text_field( $a['action'] ) );
            }

            $where_sql = ! empty( $conditions ) ? 'WHERE ' . implode( ' AND ', $conditions ) : '';
            $limit     = max( 1, min( 200, (int) ( $a['limit'] ?? 50 ) ) );
            $offset    = max( 0, (int) ( $a['offset'] ?? 0 ) );

            $select_sql = $wpdb->prepare( "SELECT * FROM %i", $table ) . " $where_sql " . $wpdb->prepare( "ORDER BY attackLogTime DESC LIMIT %d OFFSET %d", $limit, $offset );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
            $rows = $wpdb->get_results( $select_sql, ARRAY_A );

            $hits = array_map( 'cowboy_mcp_wordfence_format_hit', $rows ?: [] );

            return [
                'limit'  => $limit,
                'offset' => $offset,
                'hits'   => $hits,
            ];
        },

        'wp_wordfence_get_login_attempts' => function ( array $a ): array|WP_Error {
            global $wpdb;
            $table = Cowboy_MCP_Compat::wordfence_table( 'wfLogins' );

            if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                return new WP_Error( 'wordfence_error', 'Wordfence logins table not found.' );
            }

            $conditions = [];

            if ( ! empty( $a['action'] ) ) {
                $conditions[] = $wpdb->prepare( 'action = %s', sanitize_text_field( $a['action'] ) );
            }

            if ( ! empty( $a['ip'] ) ) {
                if ( ! cowboy_mcp_wordfence_validate_ip( $a['ip'] ) ) {
                    return new WP_Error( 'invalid_param', 'Invalid IP address.' );
                }
                if ( class_exists( 'wfUtils' ) && method_exists( 'wfUtils', 'inet_pton' ) ) {
                    $conditions[] = $wpdb->prepare( 'IP = %s', wfUtils::inet_pton( $a['ip'] ) );
                }
            }

            if ( ! empty( $a['username'] ) ) {
                $conditions[] = $wpdb->prepare( 'username = %s', sanitize_text_field( $a['username'] ) );
            }

            $where_sql = ! empty( $conditions ) ? 'WHERE ' . implode( ' AND ', $conditions ) : '';
            $limit     = max( 1, min( 200, (int) ( $a['limit'] ?? 50 ) ) );
            $offset    = max( 0, (int) ( $a['offset'] ?? 0 ) );

            $select_sql = $wpdb->prepare( "SELECT * FROM %i", $table ) . " $where_sql " . $wpdb->prepare( "ORDER BY ctime DESC LIMIT %d OFFSET %d", $limit, $offset );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,PluginCheck.Security.DirectDB.UnescapedDBParameter
            $rows = $wpdb->get_results( $select_sql, ARRAY_A );

            $logins = [];
            foreach ( $rows ?: [] as $row ) {
                $ip = $row['IP'] ?? '';
                if ( $ip !== '' && class_exists( 'wfUtils' ) && method_exists( 'wfUtils', 'inet_ntop' ) ) {
                    $decoded = @wfUtils::inet_ntop( $ip );
                    if ( $decoded !== false ) {
                        $ip = $decoded;
                    }
                }

                $logins[] = [
                    'id'       => $row['id'] ?? null,
                    'ctime'    => ! empty( $row['ctime'] ) ? gmdate( 'Y-m-d H:i:s', (float) $row['ctime'] ) : null,
                    'ip'       => $ip,
                    'username' => $row['username'] ?? '',
                    'action'   => $row['action'] ?? '',
                    'fail'     => (bool) ( $row['fail'] ?? false ),
                    'user_id'  => $row['userID'] ?? null,
                ];
            }

            return [
                'limit'  => $limit,
                'offset' => $offset,
                'logins' => $logins,
            ];
        },

        /* ── Activity & Settings ──────────────────────────────── */

        'wp_wordfence_get_activity_report' => function ( array $a ): array|WP_Error {
            // Try the wfActivityReport class first.
            if ( class_exists( 'wfActivityReport' ) ) {
                try {
                    $report = new wfActivityReport();
                    if ( method_exists( $report, 'getFullReport' ) ) {
                        $full = $report->getFullReport();
                        return is_array( $full ) ? cowboy_mcp_wordfence_decode_ips( $full ) : [ 'report' => $full ];
                    }
                } catch ( \Throwable $e ) {
                    // Fall through to manual aggregation.
                }
            }

            // Manual aggregation fallback.
            global $wpdb;
            $result = [];

            // Blocked attacks in last 7 days from wfHits.
            $hits_table = Cowboy_MCP_Compat::wordfence_table( 'wfHits' );
            if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $hits_table ) ) === $hits_table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                $seven_days_ago = time() - ( 7 * DAY_IN_SECONDS );
                $result['attacks_blocked_7d'] = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                    "SELECT COUNT(*) FROM %i WHERE action = 'blocked:waf' AND attackLogTime > %f",
                    $hits_table,
                    (float) $seven_days_ago
                ) );

                // Top blocked IPs.
                $top_ips = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                    "SELECT IP, COUNT(*) as cnt FROM %i WHERE action LIKE %s AND attackLogTime > %f GROUP BY IP ORDER BY cnt DESC LIMIT 10",
                    $hits_table,
                    'blocked%',
                    (float) $seven_days_ago
                ), ARRAY_A );

                $result['top_blocked_ips'] = [];
                foreach ( $top_ips ?: [] as $row ) {
                    $ip = $row['IP'] ?? '';
                    if ( $ip !== '' && class_exists( 'wfUtils' ) && method_exists( 'wfUtils', 'inet_ntop' ) ) {
                        $decoded = @wfUtils::inet_ntop( $ip );
                        if ( $decoded !== false ) {
                            $ip = $decoded;
                        }
                    }
                    $result['top_blocked_ips'][] = [ 'ip' => $ip, 'count' => (int) $row['cnt'] ];
                }
            }

            // Failed logins in last 7 days from wfLogins.
            $logins_table = Cowboy_MCP_Compat::wordfence_table( 'wfLogins' );
            if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $logins_table ) ) === $logins_table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                $seven_days_ago = time() - ( 7 * DAY_IN_SECONDS );
                $result['failed_logins_7d'] = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                    "SELECT COUNT(*) FROM %i WHERE fail = 1 AND ctime > %f",
                    $logins_table,
                    (float) $seven_days_ago
                ) );
                $result['successful_logins_7d'] = (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
                    "SELECT COUNT(*) FROM %i WHERE fail = 0 AND ctime > %f",
                    $logins_table,
                    (float) $seven_days_ago
                ) );
            }

            return $result;
        },

        'wp_wordfence_get_settings' => function ( array $a ) use ( $cowboy_mcp_wordfence_settings_categories ): array|WP_Error {
            if ( ! class_exists( 'wfConfig' ) ) {
                return new WP_Error( 'wordfence_error', 'wfConfig class not available.' );
            }

            $category = $a['category'] ?? null;

            if ( $category !== null ) {
                if ( ! isset( $cowboy_mcp_wordfence_settings_categories[ $category ] ) ) {
                    return new WP_Error( 'invalid_param', "Invalid category: {$category}. Allowed: " . implode( ', ', array_keys( $cowboy_mcp_wordfence_settings_categories ) ) );
                }
                $keys = $cowboy_mcp_wordfence_settings_categories[ $category ];
                $settings = [];
                foreach ( $keys as $key ) {
                    $settings[ $key ] = wfConfig::get( $key );
                }
                return [ 'category' => $category, 'settings' => $settings ];
            }

            // Return all categories.
            $all = [];
            foreach ( $cowboy_mcp_wordfence_settings_categories as $cat => $keys ) {
                $all[ $cat ] = [];
                foreach ( $keys as $key ) {
                    $all[ $cat ][ $key ] = wfConfig::get( $key );
                }
            }

            return [ 'settings' => $all ];
        },

        'wp_wordfence_update_settings' => function ( array $a ) use ( $cowboy_mcp_wordfence_settings_allowlist, $cowboy_mcp_wordfence_guarded ): array|WP_Error {
            if ( ! class_exists( 'wfConfig' ) ) {
                return new WP_Error( 'wordfence_error', 'wfConfig class not available.' );
            }

            $settings = $a['settings'] ?? [];
            if ( ! is_array( $settings ) || empty( $settings ) ) {
                return new WP_Error( 'invalid_param', 'settings must be a non-empty object of key-value pairs.' );
            }

            $allowed       = [];
            $rejected      = [];
            $needs_confirm = [];

            foreach ( $settings as $key => $value ) {
                $key = sanitize_text_field( $key );
                // Only allowlisted, scalar values may be written.
                if ( ! in_array( $key, $cowboy_mcp_wordfence_settings_allowlist, true ) || ! is_scalar( $value ) ) {
                    $rejected[] = $key;
                    continue;
                }
                // Protection-affecting keys need explicit confirm, even with safe mode off.
                if ( in_array( $key, $cowboy_mcp_wordfence_guarded, true ) && empty( $a['confirm'] ) ) {
                    $needs_confirm[] = $key;
                    continue;
                }
                $allowed[ $key ] = $value;
            }

            // Abort without applying anything if protection-affecting keys lack confirmation.
            if ( ! empty( $needs_confirm ) ) {
                return new WP_Error(
                    'confirmation_required',
                    'These settings can disable Wordfence protections and require confirm: true: ' . implode( ', ', $needs_confirm ) . '.'
                );
            }

            if ( empty( $allowed ) ) {
                return new WP_Error( 'no_changes', 'No valid settings keys provided. Rejected keys: ' . implode( ', ', $rejected ) );
            }

            $updated = [];
            foreach ( $allowed as $key => $value ) {
                wfConfig::set( $key, $value );
                $updated[ $key ] = $value;
            }

            $result = [
                'updated'  => true,
                'changes'  => $updated,
            ];
            if ( ! empty( $rejected ) ) {
                $result['rejected_keys'] = $rejected;
            }

            return $result;
        },
    ],
];
