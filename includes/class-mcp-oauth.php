<?php
/**
 * Cowboy MCP – OAuth 2.1 Authorization Server
 *
 * Self-contained OAuth 2.1 (authorization-code + PKCE) so Claude Desktop / web
 * custom connectors can connect this site with no terminal. OFF by default
 * (cowboy_mcp_settings['oauth_enabled']). Issued access tokens are validated by
 * Cowboy_MCP_Auth and act as the approving administrator.
 */

defined( 'ABSPATH' ) || exit;

class Cowboy_MCP_OAuth {

    const TOKENS_OPTION  = 'cowboy_mcp_oauth_tokens';
    const REFRESH_OPTION = 'cowboy_mcp_oauth_refresh';
    const CLIENTS_OPTION = 'cowboy_mcp_oauth_clients';
    const CODE_PREFIX    = 'cowboy_mcp_oauth_code_';
    const ACCESS_TTL     = 3600;
    const REFRESH_TTL    = 2592000;
    const CODE_TTL       = 60;
    const MAX_CLIENTS    = 100;
    /**
     * A metadata-document client_id is the vendor's public URL, the same for every
     * user of that app, so each Approve stores its own connection row under a fresh
     * key (`cimd_url` = the URL) and its tokens carry that key. Scope, Edit access,
     * Revoke and refresh-reuse revocation then act on one connection, never on every
     * connection of the vendor. Rows written before 1.7.6 are keyed by the URL.
     */
    const CIMD_GRANT_PREFIX = 'cimd_g_';
    /** Used refresh records kept per connection for reuse detection (see rotate_refresh_token()). */
    const MAX_USED_REFRESH = 20;
    /**
     * Seconds a just-used refresh token may come back and still get a new pair instead of
     * revoking the connection: an app whose refresh reply was lost retries, or two parallel
     * requests refresh with the same token. Filter `cowboy_mcp_oauth_refresh_grace` (0 = off).
     */
    const REFRESH_GRACE = 30;
    /** Extra pairs one used refresh token may get inside the grace window. */
    const MAX_GRACE_REUSES = 3;
    // Registration is unauthenticated by design (RFC 7591), so everything it stores is bounded.
    const MAX_CLIENT_NAME_LEN  = 100;
    const MAX_REDIRECT_URIS    = 10;  // VS Code registers six; leave headroom
    const MAX_REDIRECT_URI_LEN = 512;
    const REGISTER_RATE_LIMIT  = 20;  // per IP per minute; its own bucket, never the auth-failure one
    const HUB_RATE_LIMIT       = 20;  // per IP per minute, token and revoke together; its own bucket too
    /**
     * Safety lock: registration only answers while an administrator has "New
     * connections" switched on (Connections tab button; auto-off after 30 minutes;
     * also switched on when the connector itself is enabled). Everything an existing
     * connection uses (authorize, token, refresh, the MCP endpoint, recovery via
     * signed ids) ignores the lock.
     */
    const REGISTRATION_WINDOW    = 1800;
    const REGISTRATION_TRANSIENT = 'cowboy_mcp_oauth_reg_open';
    /**
     * Hosts an OAuth client may send the browser back to. Registration is open to
     * anyone, so without this an attacker registers "ChatGPT" with their own
     * redirect_uri and phishes an administrator's Approve click into admin tokens.
     * Subdomains match; loopback hosts may use plain http (CLI clients).
     * No multi-tenant host belongs here: a subdomain match on one (n8n cloud's
     * <tenant>.app.n8n.cloud) lets anyone who rents a tenant receive the code.
     * n8n cloud users add their own tenant host under Additional allowed hosts.
     * Muse: Meta's connector platform names https://muse.ai/api/hatch/oauth/callback as its connector
     * callback (MUSE_CONNECTOR_OAUTH_CALLBACK_URL, platform.muse.ai bundle, 2026-12-14) and keeps the older
     * agent.meta.ai one, which now 302s there. Both domains are registered to Meta Platforms, Inc.
     * Administrators extend the list in Settings (oauth_extra_redirect_hosts) or
     * via the cowboy_mcp_oauth_redirect_hosts filter; oauth_redirect_allowlist=false
     * restores the old any-host behaviour.
     */
    const DEFAULT_REDIRECT_HOSTS = [ 'chatgpt.com', 'openai.com', 'claude.ai', 'claude.com', 'anthropic.com', 'vscode.dev', 'cursor.com', 'perplexity.ai', 'perplexity.com', 'grok.com', 'mistral.ai', 'antigravity.google', 'oauth-redirect.googleusercontent.com', 'meta.ai', 'muse.ai' ]; // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- OAuth redirect-host allowlist entries (Gemini app and Muse callbacks), not asset URLs.
    const LOOPBACK_HOSTS         = [ 'localhost', '127.0.0.1', '::1' ];
    /**
     * Private-use redirect URIs accepted verbatim (RFC 8252 §7.1), mapped to the client slug.
     * Exact string match only - never a scheme or a pattern. Cursor desktop authorizes with
     * this URI, so dropping it broke Cursor's OAuth at /authorize (verified 2026-10-07).
     */
    const NATIVE_REDIRECT_URIS = [ 'cursor://anysphere.cursor-mcp/oauth/callback' => 'cursor' ];
    /** Display labels for the client slugs this plugin recognises (admin UI, Doctor, status strip). */
    const CLIENT_LABELS = [
        'claude'      => 'Claude',
        'chatgpt'     => 'ChatGPT',
        'claude-code' => 'Claude Code',
        'codex'       => 'Codex',
        'gemini-cli'  => 'Gemini CLI',
        'cursor'      => 'Grok Build', // renamed from Cursor 2026-11-30; slug, callbacks and DCR name unchanged
        'vscode'      => 'VS Code',
        'opencode'    => 'OpenCode',
        'mcp-remote'  => 'Claude Desktop', // the mcp-remote bridge is offered for Claude Desktop on local sites (DCR name "MCP CLI Client")
        'perplexity'  => 'Perplexity',
        'n8n'         => 'n8n',
        'grok'        => 'Grok',
        'lechat'      => 'Le Chat',
        'gemini-app'  => 'Gemini',
        'antigravity' => 'Antigravity',
        'muse'        => 'Muse',
        'muse-code'   => 'Muse Code',
        'openclaw'    => 'OpenClaw',
        'hermes'      => 'Hermes Agent',
        'kimi-code'   => 'Kimi Code',
        'minimax-code' => 'MiniMax Code',
        'deepseek-harness' => 'DeepSeek Harness',
        'zed'         => 'Zed',
        'cline'       => 'Cline',
        'goose'       => 'Goose',
        'amp'         => 'Amp',
        'kiro'        => 'Kiro',
        'qwen-code'   => 'Qwen Code',
        'kilo'        => 'Kilo Code',
        'raycast'     => 'Raycast',
        'windsurf'    => 'Windsurf',
    ];
    /** Registrations refused while the "New connections" window was closed (shown on the Connections tab and in the Doctor). */
    const BLOCKED_OPTION         = 'cowboy_mcp_oauth_blocked';
    const SIGNED_PREFIX = 'cmcp_client_s1_';
    const SIGNED_MAX_ID = 255; // whole id; longer registrations keep the legacy random id
    const SIGNED_SIG_LEN = 16; // bytes of HMAC-SHA256 kept (128-bit tag)
    /** Advertised only. A scope string grants nothing: mcp:settings comes from the consent tick alone. */
    const SCOPES_SUPPORTED = [ 'mcp', 'mcp:settings' ];

    /** Populated by validate_access_token() so Cowboy_MCP_Auth can log the connection. */
    public static array $last_token_context = [];

    public static function init(): void {
        add_action( 'init', [ __CLASS__, 'handle_root_requests' ] );
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
    }

    /* ── State ─────────────────────────────────────────────── */

    public static function is_enabled(): bool {
        if ( ! class_exists( 'Cowboy_MCP_Tools' ) ) {
            return false;
        }
        $s = Cowboy_MCP_Tools::get_settings();
        return ! empty( $s['enabled'] ) && ! empty( $s['oauth_enabled'] );
    }

    public static function issuer(): string {
        $home   = home_url();
        $scheme = wp_parse_url( $home, PHP_URL_SCHEME ) ?: 'https';
        $host   = wp_parse_url( $home, PHP_URL_HOST ) ?: '';
        $port   = wp_parse_url( $home, PHP_URL_PORT );
        $issuer = $scheme . '://' . $host;
        if ( $port ) {
            $issuer .= ':' . $port;
        }
        return $issuer;
    }

    public static function resource_url(): string {
        return rest_url( 'cowboy-mcp/v1/endpoint' );
    }

    /** RFC 8707 audience check, tolerant of a trailing slash (Perplexity sends one and keeps it at /token). */
    public static function resource_matches( string $resource ): bool {
        return untrailingslashit( $resource ) === untrailingslashit( self::resource_url() );
    }

    /**
     * Best-effort check that the desktop connector (which connects from
     * Anthropic's cloud) can actually reach this site: public HTTPS host.
     */
    public static function site_is_publicly_reachable(): bool {
        $home = home_url();
        if ( wp_parse_url( $home, PHP_URL_SCHEME ) !== 'https' ) {
            return false;
        }
        $host = (string) wp_parse_url( $home, PHP_URL_HOST );
        if ( $host === '' || $host === 'localhost' ) {
            return false;
        }
        if ( preg_match( '/\.(local|test|localhost|example|invalid)$/i', $host ) ) {
            return false;
        }
        if ( filter_var( $host, FILTER_VALIDATE_IP )
            && filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) === false ) {
            return false;
        }
        return true;
    }

    /**
     * Whether Claude's hosted apps (claude.ai, Claude Desktop's cloud connector) can use this
     * site's address: publicly reachable AND on the standard HTTPS port. "Claude can't connect
     * to a URL that specifies another port" (support.claude.com article 11175166). Advisory:
     * picks which Claude buttons the Connections tab offers, nothing else.
     */
    public static function claude_can_reach(): bool {
        if ( ! self::site_is_publicly_reachable() ) {
            return false;
        }
        $port = wp_parse_url( home_url(), PHP_URL_PORT );
        return null === $port || 443 === (int) $port;
    }

    /* ── Registration window (safety lock) ─────────────────── */

    /** Open (or extend) the registration window. Admin-context callers only. Returns the closing timestamp. */
    public static function open_registration_window(): int {
        $until = time() + self::REGISTRATION_WINDOW;
        set_transient( self::REGISTRATION_TRANSIENT, $until, self::REGISTRATION_WINDOW );
        return $until;
    }

    public static function close_registration_window(): void {
        delete_transient( self::REGISTRATION_TRANSIENT );
    }

    public static function registration_seconds_left(): int {
        $until = (int) get_transient( self::REGISTRATION_TRANSIENT );
        return max( 0, $until - time() );
    }

    public static function registration_open(): bool {
        /**
         * Filters whether Dynamic Client Registration currently answers. Return true
         * to keep it always open (automated provisioning); the default is the
         * 30-minute window an administrator switches on from the Connections tab.
         *
         * @param bool $open
         */
        return (bool) apply_filters( 'cowboy_mcp_oauth_registration_open', self::registration_seconds_left() > 0 );
    }

    /* ── Blocked registrations (closed window) ─────────────── */

    /** Human name for the app behind a redirect host. client_name is unverified, so never use it. */
    public static function app_label_for_host( string $host ): string {
        $host = strtolower( $host );
        $map  = [
            'chatgpt.com' => 'ChatGPT', 'openai.com' => 'ChatGPT',
            'claude.ai' => 'Claude', 'claude.com' => 'Claude', 'anthropic.com' => 'Claude',
            'vscode.dev' => 'VS Code', 'cursor.com' => 'Grok Build', 'perplexity.ai' => 'Perplexity', 'n8n.cloud' => 'n8n',
            'grok.com' => 'Grok', 'mistral.ai' => 'Le Chat', 'oauth-redirect.googleusercontent.com' => 'Gemini', 'antigravity.google' => 'Antigravity', 'meta.ai' => 'Muse', 'muse.ai' => 'Muse', 'hub.cowboymcp.com' => 'Cowboy Hub', // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- OAuth redirect-host allowlist entries (Gemini app and Muse callbacks), not asset URLs.
        ];
        foreach ( $map as $base => $label ) {
            if ( $host === $base || str_ends_with( $host, '.' . $base ) ) {
                return $label;
            }
        }
        if ( in_array( $host, self::LOOPBACK_HOSTS, true ) || '[::1]' === $host ) {
            return 'A desktop or terminal app';
        }
        $clean = substr( (string) preg_replace( '/[^a-z0-9.\-]/', '', $host ), 0, 100 );
        return '' !== $clean ? $clean : 'An unknown app';
    }

    public static function is_native_redirect_uri( string $uri ): bool {
        return isset( self::NATIVE_REDIRECT_URIS[ $uri ] );
    }

    /** Redirect-URI sanitizer: the exact native URIs pass verbatim; everything else must be http(s). */
    public static function sanitize_redirect_uri( string $uri ): string {
        return self::is_native_redirect_uri( $uri ) ? $uri : esc_url_raw( $uri, [ 'https', 'http' ] );
    }

    /**
     * Which known client a registration belongs to. Vendor hosts (any redirect URI) and the native
     * URIs are authoritative; client_name is consulted ONLY when every redirect URI is loopback,
     * because a terminal app has no other identity. Display and watch-matching only - never
     * allowlisting. null = unknown.
     */
    public static function client_slug_for_row( array $row ): ?string {
        $uris = array_values( array_filter( (array) ( $row['redirect_uris'] ?? [] ), 'is_string' ) );
        $host_map = [
            'chatgpt.com' => 'chatgpt', 'openai.com' => 'chatgpt',
            'claude.ai' => 'claude', 'claude.com' => 'claude', 'anthropic.com' => 'claude',
            'vscode.dev' => 'vscode', 'cursor.com' => 'cursor', 'perplexity.ai' => 'perplexity', 'n8n.cloud' => 'n8n',
            'grok.com' => 'grok', 'mistral.ai' => 'lechat', 'oauth-redirect.googleusercontent.com' => 'gemini-app', 'antigravity.google' => 'antigravity', 'meta.ai' => 'muse', 'muse.ai' => 'muse', // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- OAuth redirect-host allowlist entries (Gemini app and Muse callbacks), not asset URLs.
        ];
        $all_loopback = ! empty( $uris );
        foreach ( $uris as $u ) {
            if ( self::is_native_redirect_uri( $u ) ) {
                return self::NATIVE_REDIRECT_URIS[ $u ];
            }
            $host = strtolower( trim( (string) wp_parse_url( $u, PHP_URL_HOST ), '[]' ) );
            foreach ( $host_map as $base => $slug ) {
                if ( $host === $base || str_ends_with( $host, '.' . $base ) ) {
                    return $slug;
                }
            }
            if ( ! in_array( $host, self::LOOPBACK_HOSTS, true ) ) {
                $all_loopback = false;
            }
        }
        if ( ! $all_loopback ) {
            return null;
        }
        $name = strtolower( trim( (string) ( $row['client_name'] ?? '' ) ) );
        // OpenClaw registers as "OpenClaw MCP" on 127.0.0.1:8989 (bundle src/agents/mcp-oauth-provider.ts, 2026.10.4); Hermes Agent
        // as "Hermes Agent" (DCR) or through its CIMD document of the same name (tools/mcp_oauth.py) - both verified 2026-10-16.
        // Kimi Code 2.x registers as "kimi-code (<server name>)" on 127.0.0.1:<random>/callback (@moonshot-ai/kimi-code 2.7.0,
        // agent-core-v2 mcpCore/oauth); MiniMax Code as "MiniMax Code", by DCR or its CIMD document (@minimax-ai/code 0.7.8);
        // DeepSeek Harness as "DeepSeek Harness" (connector-plugin accounts and the experimental Connectors tab, 0.3.0-rc.2; packages/mcp/mcp-client oauth.ts) - all read
        // in source and checked against wp-env 2026-11-19.
        foreach ( [ 'claude code' => 'claude-code', 'codex' => 'codex', 'gemini cli' => 'gemini-cli', 'visual studio code' => 'vscode', 'cursor' => 'cursor', 'opencode' => 'opencode', 'openclaw' => 'openclaw', 'hermes' => 'hermes', 'kimi-code' => 'kimi-code', 'minimax code' => 'minimax-code', 'deepseek harness' => 'deepseek-harness', 'muse code' => 'muse-code', 'mcp cli' => 'mcp-remote', 'zed' => 'zed', 'cline' => 'cline', 'goose' => 'goose', 'amp' => 'amp', 'kiro' => 'kiro', 'qwen code' => 'qwen-code', 'kilo' => 'kilo', 'raycast' => 'raycast', 'windsurf' => 'windsurf', 'devin' => 'windsurf', 'n8n' => 'n8n' ] as $prefix => $slug ) {
            if ( str_starts_with( $name, $prefix ) ) {
                return $slug;
            }
        }
        return null;
    }

    /** Registry label for a client row, falling back to the host-based label. */
    public static function client_label_for_row( array $row ): string {
        $slug = self::client_slug_for_row( $row );
        if ( null !== $slug && isset( self::CLIENT_LABELS[ $slug ] ) ) {
            return self::CLIENT_LABELS[ $slug ];
        }
        $first = (string) ( ( (array) ( $row['redirect_uris'] ?? [] ) )[0] ?? '' );
        $host  = (string) wp_parse_url( $first, PHP_URL_HOST );
        return '' !== $host ? self::app_label_for_host( $host ) : 'An unknown app';
    }

    /** Record the clientInfo an OAuth connection presented (client_id resolved read-only from the token). */
    public static function stamp_client_info( string $access_id, array $info ): void {
        $tokens = get_option( self::TOKENS_OPTION, [] );
        $cid    = (string) ( $tokens[ $access_id ]['client_id'] ?? '' );
        if ( '' === $cid ) {
            return;
        }
        $clients = get_option( self::CLIENTS_OPTION, [] );
        if ( ! isset( $clients[ $cid ] ) ) {
            return;
        }
        // Side option only: the clients option is never rewritten from the endpoint.
        Cowboy_MCP_Auth::store_client_info( 'oauth', $cid, $info );
    }

    /** Slug from an MCP initialize clientInfo (names verified from each client's source, 2026-10-07; n8n 2.42.6 MCP Client Tool node, observed 2026-10-10; Muse Code 1.4.8 sends its internal name `tbh` / `0.1.0`, the Muse app `muse-custom-connector` / `1`, both observed 2026-10-14; OpenClaw's embedded runtime `openclaw-bundle-mcp` / `0.0.0`, 2026.10.4 source + live 2026-10-16. Hermes Agent sends `hermes-agent` (main 61cf5e6, live 2026-11-28; older builds passed none, so the generic SDK default `mcp` arrived and the row label won). Kimi Code 2.7.0 sends `kimi-code`, MiniMax Code 0.7.8 its runtime's `mavis-local-runtime-mcp` / `1.0.0`, DeepSeek Harness 0.2.2-rc.5 `dsh-mcp-client` (connection) or `dsh-mcp-probe` (manager test) - source, 2026-11-19). */
    public static function client_slug_for_info( $info ): ?string {
        if ( ! is_array( $info ) || empty( $info['name'] ) ) {
            return null;
        }
        $name = (string) $info['name'];
        $map  = [ 'claude-code' => 'claude-code', 'codex-mcp-client' => 'codex', 'gemini-cli-mcp-client' => 'gemini-cli', 'cursor-vscode' => 'cursor', 'opencode' => 'opencode', '@n8n/n8n-nodes-langchain.mcpClientTool' => 'n8n', 'tbh' => 'muse-code', 'muse-custom-connector' => 'muse', 'openclaw-bundle-mcp' => 'openclaw', 'hermes-agent' => 'hermes', 'kimi-code' => 'kimi-code', 'mavis-local-runtime-mcp' => 'minimax-code', 'dsh-mcp-client' => 'deepseek-harness', 'dsh-mcp-probe' => 'deepseek-harness' ];
        if ( isset( $map[ $name ] ) ) {
            return $map[ $name ];
        }
        if ( str_contains( $name, '(via mcp-remote' ) || str_starts_with( $name, 'mcp-remote' ) ) {
            return 'mcp-remote'; // the bridge rewrites the client's name to "<client> (via mcp-remote <v>)" and probes with "mcp-remote-fallback-test" (src/lib/utils.ts)
        }
        return str_starts_with( $name, 'Visual Studio Code' ) ? 'vscode' : null;
    }

    /** clientInfo names that carry no identity (SDK defaults): the Gemini app sends `mcp` / `0.1.0` (verified 2026-10-11). */
    const GENERIC_CLIENT_NAMES = [ 'mcp', 'mcp-client', 'example-client', 'client', 'connectors-manager' ]; // `connectors-manager` / `0.1.0` = Grok (verified 2026-10-12)

    /** Human name for a clientInfo: the registry label, else the client's own title/name (capped); null for a generic name. */
    public static function client_display_name( $info ): ?string {
        if ( ! is_array( $info ) || empty( $info['name'] ) ) {
            return null;
        }
        $slug = self::client_slug_for_info( $info );
        if ( null !== $slug ) {
            return self::CLIENT_LABELS[ $slug ];
        }
        $name = (string) ( $info['title'] ?? $info['name'] );
        if ( in_array( strtolower( trim( $name ) ), self::GENERIC_CLIENT_NAMES, true ) ) {
            return null;
        }
        return mb_substr( $name, 0, 40 );
    }

    /** Closed-window DCR: remember who tried (throttled, because this endpoint is unauthenticated). */
    private static function record_blocked_registration( array $body ): void {
        $ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );
        $rl = 'cowboy_mcp_rl_regblk_' . md5( $ip );
        if ( get_transient( $rl ) ) {
            return;
        }
        set_transient( $rl, 1, MINUTE_IN_SECONDS );
        $uri = '';
        foreach ( (array) ( $body['redirect_uris'] ?? [] ) as $u ) {
            if ( is_string( $u ) && wp_parse_url( $u, PHP_URL_HOST ) ) {
                $uri = $u;
                break;
            }
        }
        $host  = '' !== $uri ? strtolower( (string) wp_parse_url( $uri, PHP_URL_HOST ) ) : '';
        // Named from the redirect host only: anyone can send this request, and a
        // loopback registration's client_name ("Claude Code") is unverified, so it must
        // not put a trusted app's name on an admin notice that offers "Enable".
        $slug  = self::client_slug_for_row( [ 'client_name' => '', 'redirect_uris' => (array) ( $body['redirect_uris'] ?? [] ) ] );
        $app   = null !== $slug ? self::CLIENT_LABELS[ $slug ] : ( '' !== $host ? self::app_label_for_host( $host ) : 'An unknown app' );
        $allowlisted = '' !== $uri && self::redirect_uri_allowed( $uri );
        $now   = time();
        $store = get_option( self::BLOCKED_OPTION, [] );
        $store = is_array( $store ) ? $store : [];
        $list  = array_values( array_filter( (array) ( $store['attempts'] ?? [] ), static fn( $a ) => (int) ( $a['at'] ?? 0 ) > $now - DAY_IN_SECONDS ) );
        if ( $list && $list[0]['app'] === $app && $now - (int) $list[0]['at'] < MINUTE_IN_SECONDS ) {
            $list[0]['at'] = $now;
            ++$list[0]['count'];
        } else {
            array_unshift( $list, [ 'app' => $app, 'slug' => $slug, 'host' => preg_replace( '/[^a-z0-9.\-:\[\]]/', '', $host ), 'allowlisted' => $allowlisted, 'count' => 1, 'at' => $now ] );
        }
        $store['attempts'] = array_slice( $list, 0, 10 );
        update_option( self::BLOCKED_OPTION, $store, false );
        Cowboy_MCP_Auth::log( 'oauth_registration_blocked', [ 'args' => [ 'app' => $app, 'slug' => $slug, 'host' => $host, 'allowlisted' => $allowlisted ] ] );
    }

    /** Visible blocked attempts (last 24 h, after any dismissal), newest first. */
    public static function blocked_attempts(): array {
        $store = get_option( self::BLOCKED_OPTION, [] );
        if ( ! is_array( $store ) ) {
            return [];
        }
        $floor = max( (int) ( $store['cleared_at'] ?? 0 ), time() - DAY_IN_SECONDS );
        return array_values( array_filter( (array) ( $store['attempts'] ?? [] ), static fn( $a ) => (int) ( $a['at'] ?? 0 ) > $floor ) );
    }

    public static function clear_blocked_attempts(): void {
        $store = get_option( self::BLOCKED_OPTION, [] );
        if ( ! is_array( $store ) || empty( $store['attempts'] ) ) {
            return;
        }
        $store['cleared_at'] = time();
        update_option( self::BLOCKED_OPTION, $store, false );
    }

    /* ── Redirect-host allowlist ───────────────────────────── */

    public static function redirect_allowlist_enabled(): bool {
        if ( ! class_exists( 'Cowboy_MCP_Tools' ) ) {
            return true;
        }
        $s = Cowboy_MCP_Tools::get_settings();
        return ! isset( $s['oauth_redirect_allowlist'] ) || ! empty( $s['oauth_redirect_allowlist'] );
    }

    /** Administrator-added hosts (Settings), normalised. */
    public static function extra_redirect_hosts(): array {
        $s     = class_exists( 'Cowboy_MCP_Tools' ) ? Cowboy_MCP_Tools::get_settings() : [];
        $hosts = $s['oauth_extra_redirect_hosts'] ?? [];
        return self::sanitize_host_list( is_array( $hosts ) ? $hosts : [] );
    }

    /** Lower-case, strip scheme/path/port, keep only syntactically valid host names. */
    public static function sanitize_host_list( array $hosts ): array {
        $out = [];
        foreach ( $hosts as $h ) {
            $h = strtolower( trim( (string) $h ) );
            if ( $h === '' ) {
                continue;
            }
            if ( str_contains( $h, '://' ) ) {
                $h = (string) wp_parse_url( $h, PHP_URL_HOST );
            }
            $h = preg_replace( '~[/:].*$~', '', $h );
            if ( preg_match( '/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $h ) && ! in_array( $h, $out, true ) ) {
                $out[] = $h;
            }
        }
        return array_slice( $out, 0, 50 );
    }

    /**
     * 1.7.10 took n8n.cloud off DEFAULT_REDIRECT_HOSTS (one tenant could receive another's code).
     * So that an n8n cloud connection an administrator already approved keeps signing in again,
     * its exact tenant host (<tenant>.app.n8n.cloud) is added to the additional allowed hosts,
     * once, on the update from an earlier version. Only rows an administrator approved (Approve
     * sets last_used; a bare registration leaves it null), never n8n.cloud or app.n8n.cloud
     * themselves: an entry also matches its subdomains, which would let every tenant back in.
     *
     * @return string[] Hosts added (empty when nothing changed).
     */
    public static function keep_approved_n8n_cloud_hosts(): array {
        $clients = self::stored_option( self::CLIENTS_OPTION );
        $found   = [];
        foreach ( is_array( $clients ) ? $clients : [] as $row ) {
            if ( ! is_array( $row ) || empty( $row['last_used'] ) || ! empty( $row['rehydrated'] ) || ! empty( $row['cimd'] ) ) {
                continue;
            }
            foreach ( (array) ( $row['redirect_uris'] ?? [] ) as $uri ) {
                $host = strtolower( (string) wp_parse_url( (string) $uri, PHP_URL_HOST ) );
                if ( 'https' === strtolower( (string) wp_parse_url( (string) $uri, PHP_URL_SCHEME ) )
                    && preg_match( '/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.app\.n8n\.cloud$/', $host ) ) {
                    $found[] = $host;
                }
            }
        }
        if ( ! $found ) {
            return [];
        }
        $settings = self::stored_option( 'cowboy_mcp_settings' );
        $settings = is_array( $settings ) ? $settings : [];
        $before   = self::sanitize_host_list( is_array( $settings['oauth_extra_redirect_hosts'] ?? null ) ? $settings['oauth_extra_redirect_hosts'] : [] );
        $after    = self::sanitize_host_list( array_merge( $before, $found ) );
        $added    = array_values( array_diff( $after, $before ) );
        if ( ! $added ) {
            return [];
        }
        $settings['oauth_extra_redirect_hosts'] = $after;
        update_option( 'cowboy_mcp_settings', $settings );
        Cowboy_MCP_Tools::forget_settings();
        Cowboy_MCP_Auth::log( 'oauth_n8n_hosts_kept', [ 'args' => [ 'hosts' => $added ] ] );
        return $added;
    }

    /**
     * Whether a redirect_uri may receive an authorization code from this site.
     * Only ever loosened by the site's own administrator — never by a registrant.
     * The Hub's callback passes only as a pair with a Hub $client_id, so registration,
     * which passes a URI alone, cannot use it.
     */
    public static function redirect_uri_allowed( string $uri, string $client_id = '' ): bool {
        if ( self::is_native_redirect_uri( $uri ) ) {
            return true;
        }
        if ( Cowboy_MCP_Hub::is_hub_client( $client_id ) && Cowboy_MCP_Hub::is_hub_redirect( $uri ) ) {
            return true;
        }
        $scheme = strtolower( (string) wp_parse_url( $uri, PHP_URL_SCHEME ) );
        $host   = strtolower( trim( (string) wp_parse_url( $uri, PHP_URL_HOST ), '[]' ) );
        if ( $host === '' || ! in_array( $scheme, [ 'https', 'http' ], true ) ) {
            return false;
        }
        if ( ! self::redirect_allowlist_enabled() ) {
            return true;
        }
        if ( in_array( $host, self::LOOPBACK_HOSTS, true ) ) {
            return true; // CLI clients listen on a local port over plain http
        }
        $extra = self::extra_redirect_hosts();
        /**
         * Filters the redirect hosts accepted for OAuth clients (subdomains match).
         *
         * @param string[] $hosts Default vendor hosts plus administrator-added hosts.
         */
        $allowed = apply_filters( 'cowboy_mcp_oauth_redirect_hosts', array_merge( self::DEFAULT_REDIRECT_HOSTS, $extra ) );
        foreach ( (array) $allowed as $a ) {
            $a = strtolower( trim( (string) $a ) );
            if ( $a === '' ) {
                continue;
            }
            if ( $host === $a || str_ends_with( $host, '.' . $a ) ) {
                // Admin-added hosts may be internal http; vendor defaults must be https.
                return $scheme === 'https' || in_array( $a, $extra, true );
            }
        }
        return false;
    }

    /* ── Client ID Metadata Documents (CIMD) ───────────────── */

    const CIMD_MAX_ID_LEN    = 512;
    const CIMD_MAX_DOC_BYTES = 16384;   // draft §6.6 recommends ~5 KB; this is our own upper bound
    const CIMD_CACHE_MIN     = 300;     // seconds; Codex serves max-age=300
    const CIMD_CACHE_MAX     = DAY_IN_SECONDS;
    const CIMD_CACHE_PREFIX  = 'cowboy_mcp_cimd_';
    /**
     * Hosts whose Client ID Metadata Documents this site trusts (draft §6.4 trust policy):
     * only the vendors that actually publish one. Deliberately NOT the redirect-host list —
     * that includes multi-tenant hosts (n8n.cloud, vscode.dev) where any tenant could serve
     * a JSON document claiming to be "Claude Code". Administrators extend it with the same
     * extra-hosts setting as redirects, or via the cowboy_mcp_oauth_cimd_hosts filter.
     */
    // Hermes Agent (Nous Research) publishes https://nousresearch.github.io/hermes-agent/docs/oauth/client-metadata.json
    // and sends it as client_id whenever the server advertises CIMD (verified in tools/mcp_oauth.py, main 2026-10-16); it
    // falls back to DCR only on an invalid_client at the token endpoint, so refusing the host would dead-end every sign-in.
    // The host is the NousResearch GitHub Pages origin - a single owner, unlike github.io itself.
    // MiniMax Code (mcode 0.7.6+, @minimax-ai/code 0.7.8 package source, 2026-11-19) sends
    // https://agent.minimax.io/minimax-code/oauth/mcp-client.json whenever the server advertises CIMD, `iss` and `none`,
    // and never falls back to DCR once it has chosen CIMD - without this host its browser sign-in dead-ends. Newer versions
    // send the code.minimax.io address in CIMD_DOCUMENT_URLS; this host stays for the older ones.
    // OpenCode 2.x (2.4.2, verified live 2026-11-28) sends https://opencode.ai/oauth/opencode/client.json (JSON, `none`,
    // loopback redirects) whenever the server advertises CIMD - without this host its browser sign-in dead-ends. 1.x uses DCR.
    // Not hub.cowboymcp.com: the Hub's exact document address and callback pass on their own
    // (Cowboy_MCP_Hub::is_hub_client() / is_hub_redirect()); no other document or callback there does.
    const CIMD_DOCUMENT_HOSTS = [ 'claude.ai', 'claude.com', 'anthropic.com', 'chatgpt.com', 'openai.com', 'perplexity.ai', 'perplexity.com', 'nousresearch.github.io', 'agent.minimax.io', 'opencode.ai' ]; // Perplexity: https://www.perplexity.ai/.well-known/mcp-client.json (verified live 2026-10-12; no DCR any more)
    /**
     * Client ID Metadata Documents trusted by their exact address, on hosts this site does not
     * trust as a whole (the same idea as the Hub's exact-URL pass). Byte-for-byte match only.
     * VS Code sends its product.json `authClientIdMetadataUrl` as client_id whenever the server
     * advertises CIMD and it holds no stored registration (microsoft/vscode
     * src/vs/workbench/api/browser/mainThreadAuthentication.ts, 1.148.0 and 1.150.0); it registers
     * by DCR only after an invalid_client token response, which a refused /authorize never
     * reaches, so without this every VS Code browser sign-in dead-ends. vscode.dev stays off
     * CIMD_DOCUMENT_HOSTS: it serves the web editor's page for any other path, and nothing but
     * these two addresses is trusted there. Insiders publishes its own copy (verified 2026-12-14).
     * MiniMax Code sends the code.minimax.io address in newer versions (desktop app 3.1.29 and mcode
     * 0.9.2, both packages read 2026-12-23; the document says "MiniMax Code", `none`, loopback
     * redirect). Exact, because nothing else on that host needs to be trusted.
     * Hermes Agent sends the hermesagent.com address since v1.1.0 (tools/mcp/auth/flows.py, 2026-12-23; the
     * document says "Hermes Agent", `none`, the same loopback ports). Like before it registers only after an
     * invalid_client token response, so a refused /authorize dead-ends. Older versions send the
     * nousresearch.github.io address in CIMD_DOCUMENT_HOSTS.
     */
    const CIMD_DOCUMENT_URLS = [
        'https://vscode.dev/oauth/client-metadata.json',
        'https://insiders.vscode.dev/oauth/client-metadata.json',
        'https://code.minimax.io/minimax-code/oauth/mcp-client-code.json',
        'https://hermesagent.com/oauth/client-metadata.json',
    ];

    /**
     * Whether a client_id is a Client ID Metadata Document URL
     * (draft-ietf-oauth-client-id-metadata-document-00 §3): https, a host, a path
     * component, no fragment, no credentials, no dot segments.
     */
    public static function is_cimd_client_id( string $id ): bool {
        if ( $id === '' || strlen( $id ) > self::CIMD_MAX_ID_LEN || preg_match( '/[\s<>"\'\\\\]/', $id ) ) {
            return false;
        }
        $p = wp_parse_url( $id );
        if ( ! is_array( $p ) || strtolower( (string) ( $p['scheme'] ?? '' ) ) !== 'https' || empty( $p['host'] ) ) {
            return false;
        }
        if ( isset( $p['fragment'] ) || isset( $p['user'] ) || isset( $p['pass'] ) ) {
            return false;
        }
        $path = (string) ( $p['path'] ?? '' );
        if ( $path === '' || $path === '/' ) {
            return false;
        }
        foreach ( explode( '/', $path ) as $seg ) {
            if ( $seg === '.' || $seg === '..' ) {
                return false;
            }
        }
        return true;
    }

    /**
     * Trust policy (draft §6.4, MCP "Trust Policies"): a metadata document is fetched only
     * from a vendor that publishes one (CIMD_DOCUMENT_HOSTS) or an administrator-added host,
     * or from any host when the administrator has turned the allowlist off. Never loopback.
     * The host must be an entry or `www.` + an entry, never another subdomain: vendor domains
     * carry user content on subdomains (community.openai.com serves raw post text), and a
     * JSON document there could name itself "ChatGPT".
     * The Hub's exact document address, passed as $client_id, gets through on its own,
     * with the allowlist on or off; so do the exact addresses in CIMD_DOCUMENT_URLS.
     */
    public static function cimd_host_allowed( string $host, string $client_id = '' ): bool {
        $host = strtolower( trim( $host, '[]' ) );
        if ( $host === '' || in_array( $host, self::LOOPBACK_HOSTS, true ) ) {
            return false;
        }
        if ( Cowboy_MCP_Hub::is_hub_client( $client_id ) ) {
            return true;
        }
        if ( in_array( $client_id, self::CIMD_DOCUMENT_URLS, true ) && strtolower( (string) wp_parse_url( $client_id, PHP_URL_HOST ) ) === $host ) {
            return true;
        }
        if ( ! self::redirect_allowlist_enabled() ) {
            return true;
        }
        /**
         * Filters the hosts whose Client ID Metadata Documents are trusted. Each entry matches
         * that exact host and its `www.` form only, not other subdomains.
         *
         * @param string[] $hosts Vendor document hosts plus administrator-added hosts.
         */
        $allowed = apply_filters( 'cowboy_mcp_oauth_cimd_hosts', array_merge( self::CIMD_DOCUMENT_HOSTS, self::extra_redirect_hosts() ) );
        foreach ( (array) $allowed as $a ) {
            $a = strtolower( trim( (string) $a ) );
            if ( $a !== '' && ( $host === $a || $host === 'www.' . $a ) ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Fetch, validate and cache a Client ID Metadata Document. Returns a client row
     * (same shape as a DCR row, plus `cimd`) or a WP_Error. Error responses and invalid
     * documents are never cached (draft §4.4). Called only after an administrator is
     * logged in (handle_authorize), so an unauthenticated visitor can never make this
     * site fetch anything.
     *
     * @return array|WP_Error
     */
    public static function fetch_client_metadata( string $url ): array|WP_Error {
        if ( ! self::is_cimd_client_id( $url ) ) {
            return new WP_Error( 'cimd_id', 'Not a client metadata URL.' );
        }
        $host = (string) wp_parse_url( $url, PHP_URL_HOST );
        if ( ! self::cimd_host_allowed( $host, $url ) ) {
            return new WP_Error( 'cimd_host', $host );
        }
        /**
         * Short-circuits the fetch: return an array (treated as the raw JSON document) or a
         * WP_Error. Used to pin documents in automation and tests.
         *
         * @param null|array|WP_Error $pre
         * @param string              $url
         */
        $pre = apply_filters( 'cowboy_mcp_oauth_cimd_document', null, $url );
        $key = self::CIMD_CACHE_PREFIX . md5( $url );
        if ( null === $pre ) {
            // The cache row is an option (`_transient_cowboy_mcp_cimd_*`) and is only as
            // trustworthy as its HMAC: a row without this site's signature is ignored, so
            // nothing that can write options can forge a vendor's identity.
            $cached = get_transient( $key );
            if ( is_array( $cached ) && ( $cached['client_id'] ?? '' ) === $url && self::cimd_row_signed( $cached ) ) {
                return $cached;
            }
            $ssrf = Cowboy_MCP_Security::validate_url_ssrf( $url );
            if ( is_wp_error( $ssrf ) ) {
                return new WP_Error( 'cimd_ssrf', $ssrf->get_error_message() );
            }
            $res = wp_safe_remote_get( $url, [
                'timeout'             => 5,
                'redirection'         => 0,
                'limit_response_size' => self::CIMD_MAX_DOC_BYTES,
                'headers'             => [ 'Accept' => 'application/json' ],
                'user-agent'          => 'Cowboy MCP/' . COWBOY_MCP_VERSION . '; ' . home_url(),
            ] );
            if ( is_wp_error( $res ) ) {
                return new WP_Error( 'cimd_fetch', $res->get_error_message() );
            }
            $code = (int) wp_remote_retrieve_response_code( $res );
            if ( 200 !== $code ) {
                return new WP_Error( 'cimd_status', (string) $code );
            }
            // A document must be served as JSON (application/json or a +json type). A raw-text
            // view of user content (text/plain, text/html) is never an app's identity. A header sent
            // twice arrives as an array: every copy must be JSON.
            $types = self::response_header_values( $res, 'content-type' );
            foreach ( $types ?: [ '' ] as $type ) {
                $type = strtolower( trim( explode( ';', $type )[0] ) );
                if ( 'application/json' !== $type && ! str_ends_with( $type, '+json' ) ) {
                    return new WP_Error( 'cimd_type', '' !== $type ? substr( $type, 0, 100 ) : 'missing' );
                }
            }
            $body = (string) wp_remote_retrieve_body( $res );
            if ( strlen( $body ) >= self::CIMD_MAX_DOC_BYTES ) {
                return new WP_Error( 'cimd_too_large', (string) strlen( $body ) );
            }
            $doc = json_decode( $body, true );
            // A repeated list header means the same as one header with the values comma-joined (RFC 9110 §5.3).
            $ttl = self::cimd_cache_ttl( implode( ', ', self::response_header_values( $res, 'cache-control' ) ) );
        } else {
            if ( is_wp_error( $pre ) ) {
                return $pre;
            }
            $doc = $pre;
            $ttl = 0;
        }
        $row = self::validate_client_metadata( $url, $doc );
        if ( is_wp_error( $row ) ) {
            return $row;
        }
        if ( $ttl > 0 ) {
            set_transient( $key, self::cimd_sign_row( $row ), $ttl );
        }
        return $row;
    }

    /**
     * Every value of a response header as strings. wp_remote_retrieve_header() returns an
     * array when the header was sent more than once; [] when it is absent.
     *
     * @param array|WP_Error $res
     * @return string[]
     */
    private static function response_header_values( $res, string $name ): array {
        $value = wp_remote_retrieve_header( $res, $name );
        $list  = is_array( $value ) ? $value : ( '' === $value ? [] : [ $value ] );
        return array_values( array_map( 'strval', array_filter( $list, 'is_scalar' ) ) );
    }

    /** HMAC (site salt + issuer, see client_signing_key()) over the cached row's identity fields. */
    private static function cimd_sign_row( array $row ): array {
        unset( $row['sig'] );
        $row['sig'] = self::client_signature( (string) wp_json_encode( [ $row['client_id'] ?? '', $row['client_name'] ?? '', $row['redirect_uris'] ?? [], $row['token_endpoint_auth_method'] ?? '' ] ) );
        return $row;
    }

    private static function cimd_row_signed( array $row ): bool {
        $sig = (string) ( $row['sig'] ?? '' );
        if ( $sig === '' ) {
            return false;
        }
        return hash_equals( self::cimd_sign_row( $row )['sig'], $sig );
    }

    /** max-age clamped to [CIMD_CACHE_MIN, CIMD_CACHE_MAX]; no header = the minimum. */
    private static function cimd_cache_ttl( string $cache_control ): int {
        $ttl = self::CIMD_CACHE_MIN;
        if ( preg_match( '/max-age=(\d+)/i', $cache_control, $m ) ) {
            $ttl = (int) $m[1];
        }
        if ( stripos( $cache_control, 'no-store' ) !== false ) {
            $ttl = self::CIMD_CACHE_MIN;
        }
        return (int) max( self::CIMD_CACHE_MIN, min( self::CIMD_CACHE_MAX, $ttl ) );
    }

    /** Document → client row, or WP_Error (draft §4.1, MCP client-registration "MUST" list). */
    private static function validate_client_metadata( string $url, $doc ): array|WP_Error {
        if ( ! is_array( $doc ) ) {
            return new WP_Error( 'cimd_json', 'The client metadata document is not a JSON object.' );
        }
        if ( ( $doc['client_id'] ?? null ) !== $url ) {
            return new WP_Error( 'cimd_id_mismatch', 'client_id in the document does not match its URL.' );
        }
        // This server authenticates no client at the token endpoint (AS metadata advertises only
        // "none"; PKCE + the redirect host are the binding). A document qualifies when "none" is a
        // method the client can use: the singular `token_endpoint_auth_method` (draft §4.1), or the
        // list `token_endpoint_auth_methods_supported` that ChatGPT publishes since 2026-10 — there
        // the singular field is only a transitional preference ("private_key_jwt") and the client
        // picks from the intersection with the server's list, which here is {none}. A document
        // that cannot do "none" (draft §6.2 confidential client) is refused, as are shared secrets.
        $methods = [ (string) ( $doc['token_endpoint_auth_method'] ?? 'none' ) ];
        if ( isset( $doc['token_endpoint_auth_methods_supported'] ) && is_array( $doc['token_endpoint_auth_methods_supported'] ) ) {
            $methods = array_merge( $methods, array_filter( $doc['token_endpoint_auth_methods_supported'], 'is_string' ) );
        }
        if ( ! in_array( 'none', $methods, true ) || isset( $doc['client_secret'] ) || isset( $doc['client_secret_expires_at'] ) ) {
            return new WP_Error( 'cimd_auth_method', 'Only public clients (token_endpoint_auth_method "none", or "none" among token_endpoint_auth_methods_supported) are supported.' );
        }
        $uris = [];
        foreach ( (array) ( $doc['redirect_uris'] ?? [] ) as $u ) {
            if ( ! is_string( $u ) || strlen( $u ) > self::MAX_REDIRECT_URI_LEN ) {
                continue;
            }
            $u = self::sanitize_redirect_uri( $u );
            if ( $u !== '' && ! in_array( $u, $uris, true ) ) {
                $uris[] = $u;
            }
            if ( count( $uris ) >= self::MAX_REDIRECT_URIS ) {
                break;
            }
        }
        if ( empty( $uris ) ) {
            return new WP_Error( 'cimd_redirects', 'The client metadata document lists no usable redirect_uris.' );
        }
        $raw_name = $doc['client_name'] ?? '';
        $name     = sanitize_text_field( substr( is_string( $raw_name ) ? $raw_name : '', 0, 4 * self::MAX_CLIENT_NAME_LEN ) );
        $name     = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, self::MAX_CLIENT_NAME_LEN ) : substr( $name, 0, self::MAX_CLIENT_NAME_LEN );
        if ( $name === '' ) {
            $name = (string) wp_parse_url( $url, PHP_URL_HOST );
        }
        return [
            'client_id'                  => $url,
            'client_name'                => $name,
            'redirect_uris'              => $uris,
            'created'                    => time(),
            'last_used'                  => null,
            'token_endpoint_auth_method' => 'none',
            'cimd'                       => time(),
        ];
    }

    /**
     * redirect_uri match against a client's registered URIs (DCR row or metadata document):
     * exact, or - for loopback hosts - any port (RFC 8252 §7.3). The Claude Code and Codex
     * documents list the port-less form, and Muse Code reuses its registration on the next
     * `muse mcp login` with a fresh ephemeral port. Path, scheme and host still must match.
     */
    public static function redirect_matches( string $uri, array $registered ): bool {
        if ( in_array( $uri, $registered, true ) ) {
            return true;
        }
        $p = wp_parse_url( $uri );
        if ( ! is_array( $p ) || empty( $p['host'] ) ) {
            return false;
        }
        $host = strtolower( trim( (string) $p['host'], '[]' ) );
        if ( ! in_array( $host, self::LOOPBACK_HOSTS, true ) ) {
            return false;
        }
        $norm = static function ( array $q ): string {
            return strtolower( (string) ( $q['scheme'] ?? '' ) ) . '://' . strtolower( trim( (string) ( $q['host'] ?? '' ), '[]' ) ) . ( $q['path'] ?? '/' ) . ( isset( $q['query'] ) ? '?' . $q['query'] : '' );
        };
        $want = $norm( $p );
        foreach ( $registered as $r ) {
            $rp = is_string( $r ) ? wp_parse_url( $r ) : null;
            if ( is_array( $rp ) && ! empty( $rp['host'] ) && $norm( $rp ) === $want ) {
                return true;
            }
        }
        return false;
    }

    /* ── PKCE helpers ──────────────────────────────────────── */

    public static function base64url_encode( string $data ): string {
        return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' );
    }

    public static function base64url_decode( string $data ): ?string {
        $b64 = strtr( $data, '-_', '+/' );
        $b64 = str_pad( $b64, strlen( $b64 ) + ( 4 - strlen( $b64 ) % 4 ) % 4, '=' );
        $out = base64_decode( $b64, true );
        return ( false === $out ) ? null : $out;
    }

    public static function verify_pkce( string $verifier, string $challenge, string $method ): bool {
        // RFC 7636 §4.1: 43-128 unreserved characters (a short verifier is guessable).
        if ( $method !== 'S256' || $challenge === '' || ! preg_match( '/^[A-Za-z0-9._~-]{43,128}$/', $verifier ) ) {
            return false;
        }
        $computed = self::base64url_encode( hash( 'sha256', $verifier, true ) );
        return hash_equals( $challenge, $computed );
    }

    /* ── Token model ───────────────────────────────────────── */

    private static function random_id(): string {
        return bin2hex( random_bytes( 8 ) );
    }

    private static function random_secret(): string {
        return bin2hex( random_bytes( 32 ) );
    }

    /* ── Signed client ids ─────────────────────────────────── */

    /**
     * Key for self-describing client ids. Derived from the wp-config.php salts
     * (which a database overwrite — staging sync, backup restore — does not touch)
     * and bound to this site's issuer so an id minted on production does not
     * verify on a staging copy that shares the same salts.
     */
    private static function client_signing_key(): string {
        // Blog id too: subdirectory-multisite subsites share both salts and issuer().
        return hash_hmac( 'sha256', 'cowboy-mcp-oauth-client-v1|' . self::issuer() . '|' . get_current_blog_id(), wp_salt( 'auth' ), true );
    }

    private static function client_signature( string $body ): string {
        return self::base64url_encode( substr( hash_hmac( 'sha256', $body, self::client_signing_key(), true ), 0, self::SIGNED_SIG_LEN ) );
    }

    /** Returns null when the registration is too large to travel inside a 255-char client_id. */
    private static function mint_signed_client_id( string $name, array $redirect_uris, int $created ): ?string {
        // 'j' keeps ids unique: identical metadata in the same second must not share a row (and its tool_scope).
        $payload = wp_json_encode( [ 'n' => $name, 'r' => array_values( $redirect_uris ), 't' => $created, 'j' => bin2hex( random_bytes( 8 ) ) ], JSON_UNESCAPED_SLASHES );
        if ( ! is_string( $payload ) ) {
            return null;
        }
        $body = self::base64url_encode( $payload );
        $id   = self::SIGNED_PREFIX . $body . '.' . self::client_signature( $body );
        // Stay inside the most conservative client-side storage assumption (255 chars).
        return ( strlen( $id ) <= self::SIGNED_MAX_ID ) ? $id : null;
    }

    /**
     * Verify a self-describing client id and return the client record it encodes,
     * or null. Never touches the database.
     */
    public static function verify_signed_client_id( string $client_id ): ?array {
        if ( strlen( $client_id ) > self::SIGNED_MAX_ID || ! str_starts_with( $client_id, self::SIGNED_PREFIX ) ) {
            return null;
        }
        $parts = explode( '.', substr( $client_id, strlen( self::SIGNED_PREFIX ) ) );
        if ( count( $parts ) !== 2 || $parts[0] === '' || $parts[1] === '' ) {
            return null;
        }
        [ $body, $sig ] = $parts;
        if ( ! hash_equals( self::client_signature( $body ), $sig ) ) {
            return null;
        }
        $json = self::base64url_decode( $body );
        $data = is_string( $json ) ? json_decode( $json, true ) : null;
        if ( ! is_array( $data ) || ! is_string( $data['n'] ?? null ) || ! is_array( $data['r'] ?? null ) || empty( $data['r'] ) ) {
            return null;
        }
        foreach ( $data['r'] as $uri ) {
            if ( ! is_string( $uri ) || $uri === '' || self::sanitize_redirect_uri( $uri ) !== $uri ) {
                return null;
            }
        }
        return [
            'client_id'                  => $client_id,
            'client_name'                => sanitize_text_field( $data['n'] ),
            'redirect_uris'              => array_values( $data['r'] ),
            'created'                    => (int) ( $data['t'] ?? 0 ),
            'last_used'                  => null,
            'token_endpoint_auth_method' => 'none',
        ];
    }

    /**
     * Look a client up: stored row first, then a valid signature. With $rehydrate
     * the row is re-created from the signature. SECURITY: call with $rehydrate only
     * once a logged-in administrator is present (handle_authorize() does) — signed
     * ids never expire, so an unauthenticated caller must not be able to make this write.
     */
    public static function resolve_client( string $client_id, bool $rehydrate = false ): ?array {
        if ( $client_id === '' ) {
            return null;
        }
        $clients = get_option( self::CLIENTS_OPTION, [] );
        if ( ! empty( $clients[ $client_id ] ) ) {
            return $clients[ $client_id ];
        }
        $client = self::verify_signed_client_id( $client_id );
        if ( null === $client || ! $rehydrate ) {
            return $client;
        }
        // The tool scope lived on the lost row. Any token that outlived it (a refresh
        // token survives row eviction) would come back UNSCOPED = full access, so a
        // re-created client always starts with no tokens: the only way to a token is
        // the consent screen, which sets the scope again. revoke_connection() finds no
        // row here and just clears the client's access + refresh tokens.
        self::revoke_connection( $client_id );
        $client['rehydrated'] = time();
        self::add_client_row( $client_id, $client );
        Cowboy_MCP_Auth::log( 'oauth_client_rehydrated', [ 'client_name' => $client['client_name'] ] );
        return $client;
    }

    /**
     * Store a client row under the store lock, making room by pruning unused clients first.
     * With $cap, refuses (returns false) when the store is still full after pruning.
     */
    private static function add_client_row( string $key, array $row, bool $cap = false ): bool {
        return self::change_store( self::CLIENTS_OPTION, static function ( array &$clients ) use ( $key, $row, $cap ): bool {
            if ( count( $clients ) >= self::MAX_CLIENTS ) {
                $clients = self::prune_unused_clients( $clients );
            }
            if ( $cap && count( $clients ) >= self::MAX_CLIENTS ) {
                return false;
            }
            $clients[ $key ] = $row;
            return true;
        } );
    }

    public static function client_is_known( string $client_id ): bool {
        return null !== self::resolve_client( $client_id );
    }

    /** Whether a stored row (key) is a connection of the metadata-document client $client_id. */
    private static function row_belongs_to( string $row_key, string $client_id ): bool {
        if ( $row_key === $client_id ) {
            return true;
        }
        $clients = get_option( self::CLIENTS_OPTION, [] );
        return str_starts_with( $row_key, self::CIMD_GRANT_PREFIX ) && $client_id !== ''
            && (string) ( $clients[ $row_key ]['cimd_url'] ?? '' ) === $client_id;
    }

    /** Token endpoint: a stored or signed client, or a metadata-document URL with at least one connection here. */
    private static function client_known_for_tokens( string $client_id ): bool {
        if ( self::client_is_known( $client_id ) ) {
            return true;
        }
        if ( ! self::is_cimd_client_id( $client_id ) ) {
            return false;
        }
        foreach ( get_option( self::CLIENTS_OPTION, [] ) as $row ) {
            if ( is_array( $row ) && (string) ( $row['cimd_url'] ?? '' ) === $client_id ) {
                return true;
            }
        }
        return false;
    }

    /** Whether this Hub workspace has a connection row here. */
    private static function hub_row_exists( string $client_id ): bool {
        foreach ( get_option( self::CLIENTS_OPTION, [] ) as $key => $row ) {
            if ( is_array( $row ) && Cowboy_MCP_Hub::row_url( $row, (string) $key ) === $client_id ) {
                return true;
            }
        }
        return false;
    }

    /** The gate a connection answers to: a Hub row to the Hub's switches, any other row to Browser sign-in. */
    private static function connection_gate_open( string $row_key ): bool {
        $row = get_option( self::CLIENTS_OPTION, [] )[ $row_key ] ?? null;
        return is_array( $row ) && Cowboy_MCP_Hub::is_hub_row( $row, $row_key ) ? Cowboy_MCP_Hub::connections_on() : self::is_enabled();
    }

    /** Whether an access token's own connection may authenticate at all. The token itself is checked by validate_access_token(). */
    public static function token_gate_open( string $token ): bool {
        $id     = explode( '.', substr( $token, strlen( 'cmcp_at_' ) ), 2 )[0];
        $tokens = get_option( self::TOKENS_OPTION, [] );
        $rec    = is_array( $tokens ) ? ( $tokens[ $id ] ?? null ) : null;
        return self::connection_gate_open( is_array( $rec ) ? (string) ( $rec['client_id'] ?? '' ) : '' );
    }

    /* ── Store lock ────────────────────────────────────────── */

    /** Nesting depth of with_store_lock() in this request (the database lock is taken once). */
    private static int $store_lock_depth = 0;

    /**
     * Run $fn holding the lock every write to the token, refresh-token and client stores takes.
     * Each store is one option, so two requests that read, change and save it at the same
     * moment would otherwise drop each other's rows (seen as connections that need a reconnect
     * after simultaneous refreshes). MySQL/MariaDB GET_LOCK, named per database and options
     * table; released on the way out, and by the server if the request dies. Where it is not
     * available (an SQLite drop-in) or does not come within 5 s, $fn runs unlocked as before.
     *
     * @return mixed What $fn returns.
     */
    private static function with_store_lock( callable $fn ) {
        if ( self::$store_lock_depth > 0 ) {
            ++self::$store_lock_depth;
            try {
                return $fn();
            } finally {
                --self::$store_lock_depth;
            }
        }
        global $wpdb;
        $name = '|' . $wpdb->options . '|cowboy_mcp_oauth';
        $prev = $wpdb->suppress_errors( true );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- an advisory lock, not data
        $got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( SHA1( CONCAT( DATABASE(), %s ) ), %d )', $name, 5 ) );
        $wpdb->suppress_errors( $prev );
        self::$store_lock_depth = 1;
        try {
            return $fn();
        } finally {
            self::$store_lock_depth = 0;
            if ( '1' === (string) $got ) {
                $prev = $wpdb->suppress_errors( true );
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- an advisory lock, not data
                $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( SHA1( CONCAT( DATABASE(), %s ) ) )', $name ) );
                $wpdb->suppress_errors( $prev );
            }
        }
    }

    /**
     * One store as the database holds it now, not as this request (or the object cache) first
     * read it. The cache is primed with that value, so get_option() and update_option() that
     * follow in this request see it too.
     */
    private static function fresh_store( string $option ): array {
        global $wpdb;
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- must bypass the request's option cache
        $raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $option ) );
        if ( null === $raw ) {
            wp_cache_delete( $option, 'options' );
            return [];
        }
        wp_cache_set( $option, $raw, 'options' );
        $notoptions = wp_cache_get( 'notoptions', 'options' );
        if ( is_array( $notoptions ) && isset( $notoptions[ $option ] ) ) {
            unset( $notoptions[ $option ] );
            wp_cache_set( 'notoptions', $notoptions, 'options' );
        }
        $value = maybe_unserialize( $raw );
        return is_array( $value ) ? $value : [];
    }

    /**
     * Change one store under the lock, starting from what the database holds. $change receives
     * the array by reference (`function ( array &$rows )`); the option is written only when the
     * array changed.
     *
     * @return mixed What $change returns.
     */
    private static function change_store( string $option, callable $change ) {
        return self::with_store_lock( static function () use ( $option, $change ) {
            $rows   = self::fresh_store( $option );
            $before = $rows;
            $out    = $change( $rows );
            if ( $rows !== $before ) {
                update_option( $option, $rows, false );
            }
            return $out;
        } );
    }

    /* ── Tokens ────────────────────────────────────────────── */

    private static function revoke_token_record( string $access_id ): void {
        self::change_store( self::TOKENS_OPTION, static function ( array &$tokens ) use ( $access_id ) {
            unset( $tokens[ $access_id ] );
        } );
    }

    public static function prune_expired(): void {
        self::with_store_lock( static function () {
            $now = time();

            // client_id => last use recorded on an access token that is about to be dropped
            $carry = self::change_store( self::TOKENS_OPTION, static function ( array &$tokens ) use ( $now ) {
                $carry = [];
                foreach ( $tokens as $id => $t ) {
                    if ( (int) ( $t['expires'] ?? 0 ) < $now ) {
                        $cid = (string) ( $t['client_id'] ?? '' );
                        if ( '' !== $cid && ! empty( $t['last_used'] ) ) {
                            $carry[ $cid ] = max( (int) ( $carry[ $cid ] ?? 0 ), (int) $t['last_used'] );
                        }
                        unset( $tokens[ $id ] );
                    }
                }
                return $carry;
            } );
            if ( $carry ) {
                // Keep "Last used" on the Connections tab truthful after the hour-long access token
                // expires: the row remembers the last call until the client refreshes (seen live
                // 2026-10-12 — Gemini read "Never" an hour after its last tool run).
                self::change_store( self::CLIENTS_OPTION, static function ( array &$clients ) use ( $carry ) {
                    foreach ( $carry as $cid => $ts ) {
                        if ( isset( $clients[ $cid ] ) && is_array( $clients[ $cid ] ) && (int) ( $clients[ $cid ]['last_call'] ?? 0 ) < $ts ) {
                            $clients[ $cid ]['last_call'] = $ts; // not `last_used`: that one is the grant time and must keep reading "Never" until a real call
                        }
                    }
                } );
            }

            self::change_store( self::REFRESH_OPTION, static function ( array &$refresh ) use ( $now ) {
                foreach ( $refresh as $id => $r ) {
                    if ( (int) ( $r['expires'] ?? 0 ) < $now ) {
                        unset( $refresh[ $id ] );
                    }
                }
            } );
        } );
    }

    /** A scope string grants nothing, so it may claim nothing: mcp:settings needs the row's consent tick. */
    private static function clamp_scope( ?string $scope, bool $manage_settings ): ?string {
        $words = preg_split( '/\s+/', (string) $scope, -1, PREG_SPLIT_NO_EMPTY ) ?: [];
        if ( $manage_settings || ! in_array( 'mcp:settings', $words, true ) ) {
            return $scope;
        }
        return implode( ' ', array_diff( $words, [ 'mcp:settings' ] ) ) ?: 'mcp';
    }

    public static function issue_authorization_code( array $ctx ): string {
        $code = bin2hex( random_bytes( 32 ) );
        set_transient( self::CODE_PREFIX . $code, $ctx, self::CODE_TTL );
        return $code;
    }

    /**
     * Issue an access+refresh token pair bound to a user, client, and audience.
     *
     * @param bool $rotated True when issued by redeeming a refresh token (the client was
     *                      active then); false for the initial authorization-code grant.
     * @return array{access_token:string,refresh_token:string,expires_in:int,scope:?string,cowboy_grant?:array}
     */
    public static function issue_tokens( int $user_id, string $client_id, string $aud, ?string $scope = 'mcp', bool $rotated = false ): array {
        $now = time();

        $row   = get_option( self::CLIENTS_OPTION, [] )[ $client_id ] ?? [];
        $hub   = is_array( $row ) && Cowboy_MCP_Hub::is_hub_row( $row, $client_id );
        $scope = self::clamp_scope( $scope, $hub && ! empty( $row['manage_settings'] ) );
        if ( $hub ) {
            // A Hub connection's scope is its row's, whatever was asked for, and a clamp never adds a word.
            $scope = empty( $row['manage_settings'] ) ? 'mcp' : 'mcp mcp:settings';
        }

        $at_id     = self::random_id();
        $at_secret = self::random_secret();
        $rt_id     = self::random_id();
        $rt_secret = self::random_secret();

        $access = [
            'id'          => $at_id,
            'secret_hash' => hash( 'sha256', $at_secret ),
            'user_id'     => $user_id,
            'client_id'   => $client_id,
            'aud'         => $aud,
            'scope'       => $scope,
            'created'     => $now,
            'expires'     => $now + self::ACCESS_TTL,
            'last_used'   => null,
            'refresh_id'  => $rt_id,
        ];
        $refresh = [
            'id'          => $rt_id,
            'secret_hash' => hash( 'sha256', $rt_secret ),
            'user_id'     => $user_id,
            'client_id'   => $client_id,
            'aud'         => $aud,
            'scope'       => $scope,
            'created'     => $now,
            'expires'     => $now + self::REFRESH_TTL,
            'access_id'   => $at_id,
            'used'        => false,
            'rotated'     => $rotated,
        ];
        self::with_store_lock( static function () use ( $at_id, $access, $rt_id, $refresh ) {
            self::prune_expired();
            self::change_store( self::TOKENS_OPTION, static function ( array &$tokens ) use ( $at_id, $access ) {
                $tokens[ $at_id ] = $access;
            } );
            self::change_store( self::REFRESH_OPTION, static function ( array &$rows ) use ( $rt_id, $refresh ) {
                $rows[ $rt_id ] = $refresh;
            } );
        } );

        $issued = [
            'access_token'  => 'cmcp_at_' . $at_id . '.' . $at_secret,
            'refresh_token' => 'cmcp_rt_' . $rt_id . '.' . $rt_secret,
            'expires_in'    => self::ACCESS_TTL,
            'scope'         => $scope,
        ];
        if ( $hub ) {
            $issued['cowboy_grant'] = [
                'access_level'    => (string) ( $row['tool_scope']['mode'] ?? 'full' ),
                'manage_settings' => ! empty( $row['manage_settings'] ),
                // What this Approve approved, so a refresh, which is no Approve, never says yes.
                'power_mode'      => ! $rotated && ! empty( $row['power_mode_approved'] ),
            ];
        }
        return $issued;
    }

    /**
     * Validate an OAuth access token. Returns the bound user_id or WP_Error.
     * Populates self::$last_token_context for audit logging.
     */
    public static function validate_access_token( string $token ): int|WP_Error {
        if ( ! str_starts_with( $token, 'cmcp_at_' ) ) {
            return new WP_Error( 'invalid_token', 'Not an OAuth access token.' );
        }
        $parts = explode( '.', substr( $token, strlen( 'cmcp_at_' ) ), 2 );
        if ( count( $parts ) !== 2 ) {
            return new WP_Error( 'invalid_token', 'Malformed access token.' );
        }
        [ $id, $secret ] = $parts;

        $tokens = get_option( self::TOKENS_OPTION, [] );
        if ( empty( $tokens[ $id ] ) ) {
            return new WP_Error( 'invalid_token', 'Unknown access token.' );
        }
        $rec = $tokens[ $id ];

        if ( ! hash_equals( (string) $rec['secret_hash'], hash( 'sha256', $secret ) ) ) {
            return new WP_Error( 'invalid_token', 'Access token mismatch.' );
        }
        if ( time() > (int) $rec['expires'] ) {
            return new WP_Error( 'expired_token', 'Access token expired.' );
        }
        if ( ! self::resource_matches( (string) ( $rec['aud'] ?? '' ) ) ) {
            return new WP_Error( 'invalid_token', 'Access token audience mismatch.' );
        }

        // Fail closed: the bound user must still exist and remain an administrator.
        $user = get_user_by( 'id', (int) $rec['user_id'] );
        if ( ! $user || ! Cowboy_MCP_Security::user_is_plugin_admin( $user ) ) {
            self::revoke_token_record( $id );
            return new WP_Error( 'revoked_token', 'Bound user no longer authorized.' );
        }

        // Throttle last_used writes (≤ once/min). Written onto the record as stored NOW,
        // not this request's copy, so a token revoked meanwhile is never written back.
        $now = time();
        if ( empty( $rec['last_used'] ) || ( $now - (int) $rec['last_used'] ) >= 60 ) {
            self::change_store( self::TOKENS_OPTION, static function ( array &$tokens ) use ( $id, $now ) {
                if ( isset( $tokens[ $id ] ) && is_array( $tokens[ $id ] ) ) {
                    $tokens[ $id ]['last_used'] = $now;
                }
            } );
        }

        $clients = get_option( self::CLIENTS_OPTION, [] );
        if ( empty( $clients[ $rec['client_id'] ] ) ) {
            // The client registration behind this token is gone (revoked/pruned) —
            // fail closed rather than authenticating with an unscoped/stale context.
            self::revoke_token_record( $id );
            return new WP_Error( 'revoked_token', 'Client registration no longer exists.' );
        }
        $tool_scope = $clients[ $rec['client_id'] ]['tool_scope'] ?? null;
        self::$last_token_context = [
            'key_id'     => 'oauth_' . $id,
            'key_label'  => $clients[ $rec['client_id'] ]['client_name'] ?? ( 'OAuth: ' . $rec['client_id'] ),
            'key_prefix' => 'cmcp_at',
            'scope'      => is_array( $tool_scope ) ? $tool_scope : null,
            'client_id'  => (string) $rec['client_id'],
        ];

        return (int) $rec['user_id'];
    }

    /**
     * Look a refresh token up: `cmcp_rt_<id>.<secret>`, the id in REFRESH_OPTION and the
     * secret matching its hash. Shared by rotate_refresh_token() and the /token fallback marker.
     *
     * @return array{0:string,1:array,2:array}|WP_Error [ id, record, every refresh record ]
     */
    private static function refresh_record( string $token ): array|WP_Error {
        if ( ! str_starts_with( $token, 'cmcp_rt_' ) ) {
            return new WP_Error( 'invalid_grant', 'Not a refresh token.' );
        }
        $parts = explode( '.', substr( $token, strlen( 'cmcp_rt_' ) ), 2 );
        if ( count( $parts ) !== 2 ) {
            return new WP_Error( 'invalid_grant', 'Malformed refresh token.' );
        }
        [ $id, $secret ] = $parts;

        $refresh = get_option( self::REFRESH_OPTION, [] );
        if ( ! is_array( $refresh ) || empty( $refresh[ $id ] ) || ! is_array( $refresh[ $id ] ) ) {
            return new WP_Error( 'invalid_grant', 'Unknown refresh token.' );
        }
        $rec = $refresh[ $id ];

        if ( ! hash_equals( (string) ( $rec['secret_hash'] ?? '' ), hash( 'sha256', $secret ) ) ) {
            return new WP_Error( 'invalid_grant', 'Refresh token mismatch.' );
        }
        return [ $id, $rec, $refresh ];
    }

    /**
     * Exchange a refresh token for a new pair, rotating (single-use) the old one.
     * Reuse of an already-used refresh token revokes the whole connection.
     *
     * @return array{access_token:string,refresh_token:string,expires_in:int,scope:?string,cowboy_grant?:array}|WP_Error
     */
    public static function rotate_refresh_token( string $token, string $client_id ): array|WP_Error {
        // One refresh at a time per site, judged on the stored records as they are now: two
        // requests with the same token can no longer both pass the "used" check, and a
        // rotation can no longer drop the pair another connection was just issued.
        return self::with_store_lock( static function () use ( $token, $client_id ) {
            self::fresh_store( self::REFRESH_OPTION ); // primes the cache refresh_record() reads
            $found = self::refresh_record( $token );
            if ( is_wp_error( $found ) ) {
                return $found;
            }
            [ $id, $rec ] = $found;
            if ( $client_id !== '' && ! self::row_belongs_to( (string) $rec['client_id'], $client_id ) ) {
                return new WP_Error( 'invalid_grant', 'Client mismatch.' );
            }
            // Before anything that burns or revokes: a closed gate leaves the token exactly as it was.
            if ( ! self::connection_gate_open( (string) $rec['client_id'] ) ) {
                return new WP_Error( 'invalid_grant', 'This connection is not enabled.' );
            }
            if ( time() > (int) $rec['expires'] ) {
                self::change_store( self::REFRESH_OPTION, static function ( array &$refresh ) use ( $id ) {
                    unset( $refresh[ $id ] );
                } );
                return new WP_Error( 'invalid_grant', 'Refresh token expired.' );
            }
            $grace = false;
            if ( ! empty( $rec['used'] ) ) {
                if ( ! self::within_refresh_grace( $rec ) ) {
                    // Replay → revoke the whole connection.
                    $name = self::connection_name( (string) $rec['client_id'] ); // before the row goes
                    self::revoke_connection( (string) $rec['client_id'] );
                    Cowboy_MCP_Auth::log( 'oauth_refresh_reuse_revoked', [ 'args' => [ 'client_name' => $name ] ] );
                    return new WP_Error( 'invalid_grant', 'Refresh token reuse detected; connection revoked.' );
                }
                $grace = true;
            }

            $user = get_user_by( 'id', (int) $rec['user_id'] );
            if ( ! $user || ! Cowboy_MCP_Security::user_is_plugin_admin( $user ) ) {
                self::change_store( self::REFRESH_OPTION, static function ( array &$refresh ) use ( $id ) {
                    unset( $refresh[ $id ] );
                } );
                if ( ! empty( $rec['access_id'] ) ) {
                    self::revoke_token_record( (string) $rec['access_id'] );
                }
                return new WP_Error( 'invalid_grant', 'Bound user no longer permitted.' );
            }

            if ( $grace ) {
                // The same token again within seconds of its first use: the app lost the reply,
                // or sent two requests at once. It gets another pair; the pair issued first stays
                // valid. Reuse after the window still revokes the connection.
                self::change_store( self::REFRESH_OPTION, static function ( array &$refresh ) use ( $id ) {
                    if ( isset( $refresh[ $id ] ) ) {
                        $refresh[ $id ]['grace_reuses'] = (int) ( $refresh[ $id ]['grace_reuses'] ?? 0 ) + 1;
                    }
                } );
                Cowboy_MCP_Auth::log( 'oauth_refresh_grace', [ 'args' => [ 'client_name' => self::connection_name( (string) $rec['client_id'] ), 'seconds' => time() - (int) $rec['used_at'] ] ] );
            } else {
                // Single-use: mark old refresh used, drop its access token, issue a new pair.
                // used=true records are intentionally retained until TTL expiry — do NOT prune them early;
                // they are the replay-detection proof that a token was already consumed.
                $rec_client = (string) $rec['client_id'];
                self::change_store( self::REFRESH_OPTION, static function ( array &$refresh ) use ( $id, $rec_client ) {
                    $refresh[ $id ]['used']    = true;
                    $refresh[ $id ]['used_at'] = time();
                    // Bounded: a connection that refreshes in a loop must not grow this option until
                    // writes fail. Only its newest used records are kept for reuse detection; an older
                    // replayed token is simply unknown (still refused).
                    $used = array_filter( $refresh, static fn( $r ) => ! empty( $r['used'] ) && ( $r['client_id'] ?? '' ) === $rec_client );
                    if ( count( $used ) > self::MAX_USED_REFRESH ) {
                        uasort( $used, static fn( $a, $b ) => (int) ( $b['created'] ?? 0 ) <=> (int) ( $a['created'] ?? 0 ) );
                        foreach ( array_slice( array_keys( $used ), self::MAX_USED_REFRESH ) as $old ) {
                            unset( $refresh[ $old ] );
                        }
                    }
                } );
                if ( ! empty( $rec['access_id'] ) ) {
                    self::revoke_token_record( (string) $rec['access_id'] );
                }
            }

            return self::issue_tokens( (int) $rec['user_id'], (string) $rec['client_id'], (string) $rec['aud'], (string) $rec['scope'], true );
        } );
    }

    /** Seconds a used refresh token may come back (REFRESH_GRACE, filter `cowboy_mcp_oauth_refresh_grace`, 0–300). */
    public static function refresh_grace_seconds(): int {
        return max( 0, min( 300, (int) apply_filters( 'cowboy_mcp_oauth_refresh_grace', self::REFRESH_GRACE ) ) );
    }

    /** A used refresh record that may still be exchanged: used moments ago, not too many times. */
    private static function within_refresh_grace( array $rec ): bool {
        $grace = self::refresh_grace_seconds();
        if ( $grace <= 0 || empty( $rec['used_at'] ) ) {
            return false; // records used before the grace window existed carry no used_at
        }
        $since = time() - (int) $rec['used_at'];
        return $since >= 0 && $since <= $grace && (int) ( $rec['grace_reuses'] ?? 0 ) < self::MAX_GRACE_REUSES;
    }

    /** Display name of a connection row, for audit entries. */
    private static function connection_name( string $row_key ): string {
        $clients = get_option( self::CLIENTS_OPTION, [] );
        return (string) ( $clients[ $row_key ]['client_name'] ?? $row_key );
    }

    /**
     * List active connections (one row per client that holds at least one token).
     *
     * @return array<int,array{client_id:string,client_name:string,user:string,created:int,last_used:int}>
     */
    public static function list_connections(): array {
        self::prune_expired();
        $clients = get_option( self::CLIENTS_OPTION, [] );
        $tokens  = get_option( self::TOKENS_OPTION, [] );

        // Access tokens live an hour; an idle connection may hold only a refresh token
        // and must still be listed (and revocable) until that expires too.
        $refresh = get_option( self::REFRESH_OPTION, [] );

        $by_client = [];
        foreach ( array_merge( array_values( $tokens ), array_values( $refresh ) ) as $t ) {
            $cid = $t['client_id'] ?? '';
            // Tokens of a deleted client are rejected at validation: nothing to list or manage.
            if ( $cid === '' || ! isset( $clients[ $cid ] ) ) {
                continue;
            }
            if ( empty( $by_client[ $cid ] ) ) {
                $by_client[ $cid ] = [
                    'user_id'   => (int) $t['user_id'],
                    'last_used' => self::token_last_activity( $t ),
                    'created'   => (int) $t['created'],
                ];
            } else {
                $by_client[ $cid ]['last_used'] = max( $by_client[ $cid ]['last_used'], self::token_last_activity( $t ) );
                $by_client[ $cid ]['created']   = min( $by_client[ $cid ]['created'], (int) $t['created'] );
            }
        }

        $out = [];
        foreach ( $by_client as $cid => $info ) {
            $user  = get_user_by( 'id', $info['user_id'] );
            $out[] = [
                'client_id'   => $cid,
                'client_name' => $clients[ $cid ]['client_name'] ?? __( 'Unknown client', 'cowboy-mcp' ),
                'user'        => $user ? $user->user_login : '—',
                'created'     => (int) ( $clients[ $cid ]['created'] ?? $info['created'] ),
                // `last_call` is carried over from an expired access token by prune_expired(); a
                // just-approved connection still reads "Never" (the row's own `last_used` is the grant).
                'last_used'   => max( (int) $info['last_used'], (int) ( $clients[ $cid ]['last_call'] ?? 0 ) ),
                'tool_scope'  => ( isset( $clients[ $cid ]['tool_scope'] ) && is_array( $clients[ $cid ]['tool_scope'] ) ) ? $clients[ $cid ]['tool_scope'] : null,
                'client_info' => Cowboy_MCP_Auth::client_info_for( 'oauth', (string) $cid ),
                'slug'        => is_array( $clients[ $cid ] ) ? self::client_slug_for_row( $clients[ $cid ] ) : null,
                'hub'         => is_array( $clients[ $cid ] ) && Cowboy_MCP_Hub::is_hub_row( $clients[ $cid ], (string) $cid ),
                'manage_settings' => is_array( $clients[ $cid ] ) && ! empty( $clients[ $cid ]['manage_settings'] ),
            ];
        }
        return $out;
    }

    /**
     * Access token id => client_id for every access token this site still has a record of:
     * live access tokens, plus the `access_id` kept on refresh records (retained, used or not,
     * until they expire after REFRESH_TTL). Read-only; lets the admin group journal rows,
     * which carry one `oauth_<access token id>` key per hourly token, by connection.
     *
     * @return array<string,string>
     */
    public static function access_token_clients(): array {
        $map = [];
        foreach ( get_option( self::REFRESH_OPTION, [] ) as $r ) {
            if ( ! empty( $r['access_id'] ) && ! empty( $r['client_id'] ) ) {
                $map[ (string) $r['access_id'] ] = (string) $r['client_id'];
            }
        }
        foreach ( get_option( self::TOKENS_OPTION, [] ) as $id => $t ) {
            if ( ! empty( $t['client_id'] ) ) {
                $map[ (string) $id ] = (string) $t['client_id'];
            }
        }
        return $map;
    }

    /**
     * When a token shows the client was active: an access token's last use, or a refresh
     * token issued by a rotation. The initial grant's refresh token is not use (a just-approved
     * connection reads "Never"); records from before the `rotated` flag count as before.
     */
    private static function token_last_activity( array $t ): int {
        if ( array_key_exists( 'last_used', $t ) ) {
            return (int) $t['last_used'];
        }
        return ( $t['rotated'] ?? true ) ? (int) ( $t['created'] ?? 0 ) : 0;
    }

    /**
     * This Approve reached a token, so it is now the workspace's connection and every row
     * approved before it goes. Never at Approve: an abandoned Approve must not cut off a
     * working connection. A later Approve stays, so its code still works; row order is
     * approval order. Hub only: other metadata-document apps share one id across users.
     */
    private static function mark_hub_exchange( string $row_key, string $cimd_url ): void {
        $older = self::change_store( self::CLIENTS_OPTION, static function ( array &$clients ) use ( $row_key, $cimd_url ): array {
            if ( ! isset( $clients[ $row_key ] ) || ! is_array( $clients[ $row_key ] ) ) {
                return [];
            }
            $clients[ $row_key ]['exchanged'] = time();
            $older = [];
            foreach ( $clients as $key => $row ) {
                if ( (string) $key === $row_key ) {
                    break;
                }
                if ( is_array( $row ) && Cowboy_MCP_Hub::row_url( $row, (string) $key ) === $cimd_url ) {
                    $older[] = (string) $key;
                }
            }
            return $older;
        } );
        // After the store is written: revoke_connection() takes the lock and rewrites the store itself.
        foreach ( $older as $key ) {
            self::revoke_connection( $key );
        }
    }

    /** The row key behind a stored access or refresh token, once its secret is proven. */
    private static function row_for_token( string $token ): ?string {
        if ( str_starts_with( $token, 'cmcp_at_' ) ) {
            $store = get_option( self::TOKENS_OPTION, [] );
        } elseif ( str_starts_with( $token, 'cmcp_rt_' ) ) {
            $store = get_option( self::REFRESH_OPTION, [] );
        } else {
            return null;
        }
        $parts = explode( '.', substr( $token, strlen( 'cmcp_at_' ) ), 2 );
        $rec   = is_array( $store ) ? ( $store[ $parts[0] ] ?? null ) : null;
        if ( count( $parts ) !== 2 || ! is_array( $rec ) || ! hash_equals( (string) ( $rec['secret_hash'] ?? '' ), hash( 'sha256', $parts[1] ) ) ) {
            return null;
        }
        return (string) ( $rec['client_id'] ?? '' );
    }

    public static function revoke_connection( string $client_id ): bool {
        $found = self::with_store_lock( static function () use ( $client_id ) {
            $drop = static function ( array &$rows ) use ( $client_id ): bool {
                $hit = false;
                foreach ( $rows as $key => $row ) {
                    if ( ( $row['client_id'] ?? '' ) === $client_id ) {
                        unset( $rows[ $key ] );
                        $hit = true;
                    }
                }
                return $hit;
            };
            $found = self::change_store( self::CLIENTS_OPTION, static function ( array &$clients ) use ( $client_id ): bool {
                if ( ! isset( $clients[ $client_id ] ) ) {
                    return false;
                }
                unset( $clients[ $client_id ] );
                return true;
            } );
            $found = self::change_store( self::TOKENS_OPTION, $drop ) || $found;
            return self::change_store( self::REFRESH_OPTION, $drop ) || $found;
        } );
        Cowboy_MCP_Auth::forget_client_info( 'oauth', $client_id );
        return $found;
    }

    /**
     * Update (or clear, with null) a connection's tool scope from wp-admin.
     * Takes effect on the connection's next request — tokens are untouched.
     * $manage_settings changes the settings grant, and only on a Hub row.
     */
    public static function update_connection_scope( string $client_id, ?array $scope, ?bool $manage_settings = null ): bool {
        $sanitized = Cowboy_MCP_Auth::sanitize_scope( $scope );
        return self::with_store_lock( static function () use ( $client_id, $sanitized, $manage_settings ): bool {
            $want  = null;
            $found = self::change_store( self::CLIENTS_OPTION, static function ( array &$clients ) use ( $client_id, $sanitized, $manage_settings, &$want ): bool {
                if ( ! isset( $clients[ $client_id ] ) || ! is_array( $clients[ $client_id ] ) ) {
                    return false;
                }
                if ( null === $sanitized ) {
                    unset( $clients[ $client_id ]['tool_scope'] );
                } else {
                    $clients[ $client_id ]['tool_scope'] = $sanitized;
                }
                if ( null !== $manage_settings && Cowboy_MCP_Hub::is_hub_row( $clients[ $client_id ], $client_id ) ) {
                    if ( $manage_settings ) {
                        $clients[ $client_id ]['manage_settings'] = true;
                    } else {
                        unset( $clients[ $client_id ]['manage_settings'] );
                    }
                }
                $want = $clients[ $client_id ];
                return true;
            } );
            // change_store() does not report update_option()'s answer: a write that did not
            // land is no success (the settings tool reports it). Unchanged is no failure.
            return $found && ( self::fresh_store( self::CLIENTS_OPTION )[ $client_id ] ?? null ) === $want;
        } );
    }

    /**
     * An option as stored now, for a read-modify-write: past this request's caches and any
     * object cache, which update_option() then compares against too. Without this, a value
     * read when the request began overwrites whatever an admin saved since.
     */
    public static function stored_option( string $name ) {
        global $wpdb;
        wp_cache_delete( $name, 'options' );
        wp_cache_delete( 'alloptions', 'options' );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- must bypass the request's option cache
        $raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
        return null === $raw ? false : maybe_unserialize( (string) $raw );
    }

    /* ── Response helpers ──────────────────────────────────── */

    /** Emit a standalone JSON document and exit (for root .well-known routes). */
    private static function emit_json( array $data, int $status = 200 ): void {
        status_header( $status );
        nocache_headers();
        header( 'Content-Type: application/json; charset=utf-8' );
        header( 'Access-Control-Allow-Origin: *' );
        echo wp_json_encode( $data ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }

    private static function rest_json( array $data, int $status = 200 ): WP_REST_Response {
        $resp = new WP_REST_Response( $data, $status );
        $resp->header( 'Access-Control-Allow-Origin', '*' );
        $resp->header( 'Cache-Control', 'no-store' );
        return $resp;
    }

    /** OAuth-style error object (RFC 6749 §5.2). */
    private static function rest_error( string $code, string $message, int $status ): WP_REST_Response {
        return self::rest_json( [ 'error' => $code, 'error_description' => $message ], $status );
    }

    /* ── Root dispatch + discovery ─────────────────────────── */

    /**
     * Which sign-in server the current authorize request arrived at: 'root' (today's
     * /cowboy-mcp-oauth/authorize, issuer = origin) or 'site' (the /wp-json server's
     * authorize address). Set by handle_root_requests() from the matched path, so a
     * sign-in that started on one server finishes there whatever is advertised now.
     */
    private static string $server = 'root';

    /** Issuer of the server handling the current authorize request (RFC 9207 `iss`). */
    public static function server_issuer(): string {
        if ( 'site' === self::$server ) {
            $site = Cowboy_MCP_OAuth_Address::site_issuer();
            if ( null !== $site ) {
                return $site;
            }
        }
        return self::issuer();
    }

    /** Authorize address of the server handling the current request (consent form action). */
    private static function server_authorize_url(): string {
        if ( 'site' === self::$server && null !== Cowboy_MCP_OAuth_Address::site_issuer() ) {
            return Cowboy_MCP_OAuth_Address::site_authorize_url();
        }
        return self::issuer() . Cowboy_MCP_OAuth_Address::home_path() . '/cowboy-mcp-oauth/authorize';
    }

    /**
     * Serve the root-level OAuth paths that cannot live under /wp-json/:
     * the discovery docs and the interactive authorize pages of both sign-in servers.
     * Matched against the request path below the home path (subfolder sites and
     * subdirectory subsites get their own), independent of the permalink rules.
     */
    public static function handle_root_requests(): void {
        $uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
        $path = wp_parse_url( $uri, PHP_URL_PATH );
        if ( ! is_string( $path ) || $path === '' ) {
            return;
        }
        $path = untrailingslashit( $path );
        $home = Cowboy_MCP_OAuth_Address::home_path();
        if ( '' !== $home ) {
            // Only requests below this site's own path: a subdirectory main site never
            // answers for its subsites, and the reverse.
            if ( ! str_starts_with( $path, $home . '/' ) ) {
                return;
            }
            $path = substr( $path, strlen( $home ) );
        }

        if ( self::is_signin_path( $path ) ) {
            // Also while browser sign-in is off: another plugin may answer these addresses then
            // (WP Rocket, Rank Math and Imagify bundle a sign-in server), and a page cache that
            // stored its document would go on serving it after sign-in is turned on here.
            Cowboy_MCP_Compat::no_page_cache();
        }
        // The Hub's door decides for itself (hub_open()), so the Hub gets in while browser
        // sign-in is off.
        if ( $path === '/cowboy-mcp-oauth/hub' ) {
            self::render_hub_door();
        }
        if ( ! self::is_enabled() ) {
            // Only the root authorize address the door names, and only where the door is open
            // (the domain root): handle_authorize() lets a Hub client through and refuses every
            // other client. A subfolder site or subsite leaves the path to WordPress, as before.
            if ( $path === '/cowboy-mcp-oauth/authorize' && Cowboy_MCP_Hub::hub_open() ) {
                self::$server = 'root';
                self::handle_authorize();
            }
            return;
        }

        if ( $path === '/.well-known/oauth-protected-resource' ) {
            self::note_root_fetch( $home );
            self::render_protected_resource_metadata();
        } elseif ( $path === '/.well-known/oauth-authorization-server' ) {
            self::note_root_fetch( $home );
            self::render_as_metadata();
        } elseif ( $path === '/cowboy-mcp-oauth/authorize' ) {
            self::$server = 'root';
            self::handle_authorize();
        } elseif ( $path === Cowboy_MCP_OAuth_Address::SITE_AUTHORIZE_PATH ) {
            if ( null === Cowboy_MCP_OAuth_Address::site_issuer() ) {
                return; // plain permalinks: the site server does not exist
            }
            self::$server = 'site';
            self::handle_authorize();
        } elseif ( '' !== $home ) {
            return;
        } elseif ( str_starts_with( $path, '/.well-known/' ) ) {
            // RFC 8414 / RFC 9728 path-insertion forms, answerable only where WordPress
            // owns the domain root.
            $site = Cowboy_MCP_OAuth_Address::site_issuer();
            if ( null !== $site ) {
                $site_path = untrailingslashit( (string) wp_parse_url( $site, PHP_URL_PATH ) );
                if ( $path === '/.well-known/oauth-authorization-server' . $site_path || $path === '/.well-known/openid-configuration' . $site_path ) {
                    self::note_root_fetch( $home );
                    self::emit_json( self::as_metadata( 'site' ) );
                }
            }
            $endpoint_path = untrailingslashit( (string) wp_parse_url( self::resource_url(), PHP_URL_PATH ) );
            if ( '' !== $endpoint_path && $path === '/.well-known/oauth-protected-resource' . $endpoint_path ) {
                self::note_root_fetch( $home );
                self::render_protected_resource_metadata();
            }
        } elseif ( $path === '/authorize' || $path === '/token' || $path === '/register' ) {
            self::handle_plain_fallback( $path );
        }
    }

    /**
     * Discovery for Cowboy Hub only, at the domain root (hub_open()). No version, and nothing
     * here advertises sign-in to other apps. A site in a subfolder answers 404, and the Hub
     * finds it through the .well-known documents instead, with browser sign-in on.
     */
    private static function render_hub_door(): void {
        if ( ! Cowboy_MCP_Hub::hub_open() ) {
            self::emit_json( [ 'error' => 'not_found' ], 404 );
        }
        $issuer = self::issuer();
        self::emit_json( [
            'issuer'                 => $issuer,
            'resource'               => self::resource_url(),
            'authorization_endpoint' => $issuer . '/cowboy-mcp-oauth/authorize',
            'token_endpoint'         => rest_url( 'cowboy-mcp/v1/oauth/token' ),
            'revocation_endpoint'    => rest_url( 'cowboy-mcp/v1/oauth/revoke' ),
            'scopes_supported'       => self::SCOPES_SUPPORTED,
            'cowboy_hub'             => true,
        ] );
    }

    /** A root-level sign-in address (path below the home path, no trailing slash): discovery, authorize, plain fallbacks. */
    public static function is_signin_path( string $path ): bool {
        return str_starts_with( $path, '/.well-known/oauth-' )
            || str_starts_with( $path, '/.well-known/openid-configuration' )
            || str_starts_with( $path, '/cowboy-mcp-oauth/' )
            || in_array( $path, [ '/authorize', '/token', '/register' ], true );
    }

    /**
     * Real-traffic signal: a document under the domain root's /.well-known/ is being served
     * (proof that path reaches WordPress). Not recorded for subfolder sites and subsites,
     * whose /.well-known/ is not the origin's.
     */
    private static function note_root_fetch( string $home ): void {
        if ( '' === $home ) {
            Cowboy_MCP_OAuth_Address::note_root_fetch();
        }
    }

    /* ── Plain fallback addresses ──────────────────────────── */

    /**
     * When an app finds no authorization-server document it builds the endpoints from
     * the domain root (/authorize, /token, /register; MCP TypeScript SDK). Those paths
     * may belong to the site (a page) or to another OAuth server on it, so only a
     * request that is unmistakably OAuth AND carries something Cowboy issued is
     * answered; everything else returns here and WordPress carries on.
     */
    private static function handle_plain_fallback( string $path ): void {
        $method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
        if ( '/authorize' === $path ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- OAuth authorization request; each value is type-checked and sanitized by the marker and the handler.
            if ( 'GET' === $method && self::fallback_marker_authorize( wp_unslash( $_GET ) ) ) {
                self::$server = 'root';
                self::handle_authorize();
            }
            return;
        }
        if ( 'POST' !== $method ) {
            return;
        }
        $type = isset( $_SERVER['CONTENT_TYPE'] ) ? strtolower( sanitize_text_field( wp_unslash( $_SERVER['CONTENT_TYPE'] ) ) ) : '';
        $raw  = (string) WP_REST_Server::get_raw_data();
        if ( '/token' === $path ) {
            if ( ! str_starts_with( $type, 'application/x-www-form-urlencoded' ) ) {
                return;
            }
            $params = [];
            wp_parse_str( $raw, $params );
            if ( ! self::fallback_marker_token( $params ) ) {
                return;
            }
            $request = new WP_REST_Request( 'POST', '/cowboy-mcp/v1/oauth/token' );
            $request->set_header( 'content-type', $type );
            $request->set_body( $raw );
            $request->set_body_params( $params );
            self::emit_rest_response( self::handle_token( $request ) );
        }
        if ( '/register' === $path ) {
            if ( ! str_starts_with( $type, 'application/json' ) ) {
                return;
            }
            $body = json_decode( $raw, true );
            if ( ! is_array( $body ) || ! array_key_exists( 'redirect_uris', $body ) || ! self::fallback_marker_register() ) {
                return;
            }
            $request = new WP_REST_Request( 'POST', '/cowboy-mcp/v1/oauth/register' );
            $request->set_header( 'content-type', $type );
            $request->set_body( $raw );
            self::emit_rest_response( self::handle_register( $request ) );
        }
    }

    /** A GET authorization request (response_type=code + PKCE) naming a client Cowboy knows, for Cowboy's resource. */
    private static function fallback_marker_authorize( array $q ): bool {
        foreach ( [ 'client_id', 'redirect_uri', 'code_challenge' ] as $k ) {
            if ( ! is_string( $q[ $k ] ?? null ) || '' === $q[ $k ] ) {
                return false;
            }
        }
        if ( 'code' !== ( $q['response_type'] ?? null ) ) {
            return false;
        }
        // A client id can be shared by every MCP server (claude.ai's CIMD document is), so a
        // request naming another server's resource is not Cowboy's even when the id resolves.
        $resource = $q['resource'] ?? null;
        if ( null !== $resource && ( ! is_string( $resource ) || ! self::resource_matches( esc_url_raw( $resource, [ 'https', 'http' ] ) ) ) ) {
            return false;
        }
        $client_id = sanitize_text_field( $q['client_id'] ); // as handle_authorize() reads it
        if ( null !== self::resolve_client( $client_id ) ) { // a stored row or a valid signed id
            return true;
        }
        return self::is_cimd_client_id( $client_id ) && self::cimd_host_allowed( (string) wp_parse_url( $client_id, PHP_URL_HOST ), $client_id );
    }

    /** A token request whose code or refresh token Cowboy issued (no writes; the handler does the rest). */
    private static function fallback_marker_token( array $p ): bool {
        $grant = $p['grant_type'] ?? null;
        if ( 'authorization_code' === $grant ) {
            $code = $p['code'] ?? null;
            return is_string( $code ) && preg_match( '/^[A-Za-z0-9]{1,128}$/', $code )
                && false !== get_transient( self::CODE_PREFIX . $code );
        }
        if ( 'refresh_token' === $grant ) {
            // The lookup rotate_refresh_token() uses: id + secret hash.
            $token = $p['refresh_token'] ?? null;
            return is_string( $token ) && ! is_wp_error( self::refresh_record( $token ) );
        }
        return false;
    }

    /** Registration is Cowboy's only while its window is open (an administrator just clicked Add/Connect). */
    private static function fallback_marker_register(): bool {
        return self::registration_open();
    }

    /** Send a handler's REST response as a standalone JSON document and exit. */
    private static function emit_rest_response( $response ): void {
        $response = rest_ensure_response( $response );
        if ( is_wp_error( $response ) ) {
            $response = self::rest_error( 'server_error', $response->get_error_message(), 500 );
        }
        status_header( $response->get_status() );
        header( 'Content-Type: application/json; charset=utf-8' );
        foreach ( $response->get_headers() as $name => $value ) {
            header( $name . ': ' . $value );
        }
        header( 'Cache-Control: no-store' );
        echo wp_json_encode( $response->get_data() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }

    /** RFC 9728 document. It names one authorization server: the advertised one. */
    public static function prm_document(): array {
        return [
            'resource'                 => self::resource_url(),
            'authorization_servers'    => [ Cowboy_MCP_OAuth_Address::advertised_issuer() ],
            'bearer_methods_supported' => [ 'header' ],
            'scopes_supported'         => [ 'mcp' ],
            'resource_documentation'   => 'https://cowboymcp.com',
        ];
    }

    /** Where WWW-Authenticate sends clients: the root PRM, or its dot-free REST copy in site mode. */
    public static function prm_url(): string {
        if ( 'site' === Cowboy_MCP_OAuth_Address::advertised() && null !== Cowboy_MCP_OAuth_Address::site_issuer() ) {
            return rest_url( 'cowboy-mcp/v1/oauth/protected-resource' );
        }
        return self::issuer() . '/.well-known/oauth-protected-resource';
    }

    /**
     * Authorization-server metadata. 'root' = today's document, unchanged. 'site' = the
     * server under /wp-json: its own issuer and authorize address, the shared token and
     * registration endpoints, plus the fields OpenID discovery parsers require (there are
     * no ID tokens; the key set is empty).
     */
    public static function as_metadata( string $server ): array {
        $site = 'site' === $server ? Cowboy_MCP_OAuth_Address::site_issuer() : null;
        $issuer = $site ?? self::issuer();
        $doc = [
            'issuer'                                => $issuer,
            'authorization_endpoint'                => null !== $site ? Cowboy_MCP_OAuth_Address::site_authorize_url() : $issuer . '/cowboy-mcp-oauth/authorize',
            'token_endpoint'                        => rest_url( 'cowboy-mcp/v1/oauth/token' ),
            'registration_endpoint'                 => rest_url( 'cowboy-mcp/v1/oauth/register' ),
            'response_types_supported'              => [ 'code' ],
            'grant_types_supported'                 => [ 'authorization_code', 'refresh_token' ],
            'code_challenge_methods_supported'      => [ 'S256' ],
            'token_endpoint_auth_methods_supported' => [ 'none' ],
            'scopes_supported'                      => [ 'mcp' ],
            // Client ID Metadata Documents (MCP spec; replaces DCR for Claude Code, Codex, mcp-remote …).
            'client_id_metadata_document_supported' => true,
            // RFC 9207: `iss` is sent on every authorization response (clients that see this flag reject responses without it).
            'authorization_response_iss_parameter_supported' => true,
        ];
        if ( null !== $site ) {
            $doc['jwks_uri']                              = rest_url( 'cowboy-mcp/v1/oauth/jwks' );
            $doc['subject_types_supported']               = [ 'public' ];
            $doc['id_token_signing_alg_values_supported'] = [ 'RS256' ];
        }
        return $doc;
    }

    public static function render_protected_resource_metadata(): void {
        self::emit_json( self::prm_document() );
    }

    public static function render_as_metadata(): void {
        self::emit_json( self::as_metadata( 'root' ) );
    }

    public static function register_routes(): void {
        register_rest_route( 'cowboy-mcp/v1', '/oauth/register', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'handle_register' ],
            'permission_callback' => '__return_true',
        ] );
        register_rest_route( 'cowboy-mcp/v1', '/oauth/token', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'handle_token' ],
            'permission_callback' => '__return_true',
        ] );
        register_rest_route( 'cowboy-mcp/v1', '/oauth/revoke', [
            'methods'             => 'POST',
            'callback'            => [ __CLASS__, 'handle_revoke' ],
            'permission_callback' => '__return_true',
        ] );
        // The site sign-in server's discovery documents (issuer = rest_url( 'cowboy-mcp/v1' )).
        foreach ( [ '/.well-known/openid-configuration', '/.well-known/oauth-authorization-server' ] as $route ) {
            register_rest_route( 'cowboy-mcp/v1', $route, [
                'methods'             => 'GET',
                'callback'            => [ __CLASS__, 'rest_site_metadata' ],
                'permission_callback' => '__return_true',
            ] );
        }
        register_rest_route( 'cowboy-mcp/v1', '/oauth/protected-resource', [
            'methods'             => 'GET',
            'callback'            => [ __CLASS__, 'rest_protected_resource' ],
            'permission_callback' => '__return_true',
        ] );
        // The resource's own path + /.well-known/oauth-protected-resource: where clients look when the PRM the
        // 401 names cannot be loaded (ChatGPT, seen live 2026-11-06 behind a /.well-known/ block). It names the
        // site server, the only one such a client can still reach; SDK apps that reach the root PRM never come here.
        register_rest_route( 'cowboy-mcp/v1', '/endpoint/.well-known/oauth-protected-resource', [
            'methods'             => 'GET',
            'callback'            => [ __CLASS__, 'rest_endpoint_protected_resource' ],
            'permission_callback' => '__return_true',
        ] );
        register_rest_route( 'cowboy-mcp/v1', '/oauth/jwks', [
            'methods'             => 'GET',
            'callback'            => [ __CLASS__, 'rest_jwks' ],
            'permission_callback' => '__return_true',
        ] );
    }

    public static function rest_site_metadata(): WP_REST_Response {
        if ( ! self::is_enabled() || null === Cowboy_MCP_OAuth_Address::site_issuer() ) {
            return self::rest_error( 'oauth_disabled', 'OAuth connector is not enabled.', 404 );
        }
        return self::rest_json( self::as_metadata( 'site' ) );
    }

    public static function rest_protected_resource(): WP_REST_Response {
        if ( ! self::is_enabled() ) {
            return self::rest_error( 'oauth_disabled', 'OAuth connector is not enabled.', 404 );
        }
        return self::rest_json( self::prm_document() );
    }

    /** The endpoint-relative PRM: like prm_document(), naming the site server (404 without one: plain permalinks). */
    public static function rest_endpoint_protected_resource(): WP_REST_Response {
        $site = Cowboy_MCP_OAuth_Address::site_issuer();
        if ( ! self::is_enabled() || null === $site ) {
            return self::rest_error( 'oauth_disabled', 'OAuth connector is not enabled.', 404 );
        }
        return self::rest_json( [ 'authorization_servers' => [ $site ] ] + self::prm_document() );
    }

    /** Empty key set: no ID tokens are issued; OpenID discovery parsers require the URL. */
    public static function rest_jwks(): WP_REST_Response {
        if ( ! self::is_enabled() ) {
            return self::rest_error( 'oauth_disabled', 'OAuth connector is not enabled.', 404 );
        }
        return self::rest_json( [ 'keys' => [] ] );
    }

    /* ── Dynamic Client Registration (RFC 7591) ────────────── */

    public static function handle_register( WP_REST_Request $request ) {
        if ( ! self::is_enabled() ) {
            return self::rest_error( 'oauth_disabled', 'OAuth connector is not enabled.', 404 );
        }
        $body = $request->get_json_params();
        if ( ! is_array( $body ) ) {
            $body = $request->get_params();
        }

        if ( ! self::registration_open() ) {
            self::record_blocked_registration( $body );
            return self::rest_error( 'registration_closed', 'New connections are switched off on this site right now. An administrator switches them on for 30 minutes under Settings > Cowboy MCP > Connections in WordPress: copy the setup for this app from its panel, or click "Enable for 30 minutes" on the notice about this attempt; then add the app again. Existing connections are not affected.', 403 );
        }

        $client_ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );
        if ( $client_ip !== '' && ! Cowboy_MCP_Auth::check_rate_limit( 'reg_' . md5( $client_ip ), self::REGISTER_RATE_LIMIT ) ) {
            $resp = self::rest_error( 'too_many_requests', 'Too many registrations. Try again in a minute.', 429 );
            $resp->header( 'Retry-After', '60' );
            return $resp;
        }

        $redirect_uris = $body['redirect_uris'] ?? [];
        if ( ! is_array( $redirect_uris ) || empty( $redirect_uris ) ) {
            return self::rest_error( 'invalid_redirect_uri', 'redirect_uris is required.', 400 );
        }
        if ( count( $redirect_uris ) > self::MAX_REDIRECT_URIS ) {
            return self::rest_error( 'invalid_redirect_uri', 'At most ' . self::MAX_REDIRECT_URIS . ' redirect_uris are accepted.', 400 );
        }
        // Filter, never reject on one bad entry: Cursor and VS Code register a list that
        // mixes a loopback URL with custom-scheme and vendor-web entries. Only the
        // entries that pass are registered; the request fails only if none survive.
        $clean   = [];
        $dropped = [];
        foreach ( $redirect_uris as $uri ) {
            if ( ! is_string( $uri ) || strlen( $uri ) > self::MAX_REDIRECT_URI_LEN ) {
                return self::rest_error( 'invalid_redirect_uri', 'Each redirect_uri must be a string of at most ' . self::MAX_REDIRECT_URI_LEN . ' characters.', 400 );
            }
            $uri = self::sanitize_redirect_uri( $uri );
            if ( $uri === '' ) {
                continue;
            }
            if ( ! self::redirect_uri_allowed( $uri ) ) {
                $dropped[] = (string) wp_parse_url( $uri, PHP_URL_HOST );
                continue;
            }
            $clean[] = $uri;
        }
        if ( empty( $clean ) ) {
            if ( ! empty( $dropped ) ) {
                return self::rest_error(
                    'invalid_redirect_uri',
                    sprintf(
                        '%s is not an allowed redirect host on this site. Known AI apps (%s) and localhost are accepted over https, plus Cursor\'s own callback; an administrator can add other hosts under Settings > Cowboy MCP > Settings > Connections.',
                        implode( ', ', array_unique( $dropped ) ),
                        implode( ', ', self::DEFAULT_REDIRECT_HOSTS )
                    ),
                    400
                );
            }
            return self::rest_error( 'invalid_redirect_uri', 'No valid redirect_uris supplied.', 400 );
        }

        $now  = time();
        // Truncate, never reject: a long display name must not stop a real client connecting.
        $raw_name = $body['client_name'] ?? '';
        $name     = sanitize_text_field( substr( is_string( $raw_name ) ? $raw_name : '', 0, 4 * self::MAX_CLIENT_NAME_LEN ) );
        $name     = function_exists( 'mb_substr' ) ? mb_substr( $name, 0, self::MAX_CLIENT_NAME_LEN ) : substr( $name, 0, self::MAX_CLIENT_NAME_LEN );
        if ( $name === '' ) {
            $name = 'MCP Client';
        }
        // Self-describing id so the registration survives a database overwrite;
        // registrations too long for one keep the row-only random id.
        $client_id = self::mint_signed_client_id( $name, $clean, $now )
            ?? 'cmcp_client_' . bin2hex( random_bytes( 8 ) );

        $row = [
            'client_id'                  => $client_id,
            'client_name'                => $name,
            'redirect_uris'              => $clean,
            'created'                    => $now,
            'last_used'                  => null,
            'token_endpoint_auth_method' => 'none',
        ];
        // Bound DCR abuse: the oldest clients that hold no active tokens are dropped to make
        // room. Pruning spares rows from the last few minutes (an approval not yet exchanged),
        // so a flood inside that window must not grow the option.
        if ( ! self::add_client_row( $client_id, $row, true ) ) {
            return self::rest_error( 'temporarily_unavailable', 'Too many apps registered in the last few minutes. Try again shortly.', 429 );
        }
        self::clear_blocked_attempts();

        return self::rest_json( [
            'client_id'                  => $client_id,
            'client_id_issued_at'        => $now,
            'client_name'                => $name,
            'redirect_uris'              => $clean,
            'grant_types'                => [ 'authorization_code', 'refresh_token' ],
            'response_types'             => [ 'code' ],
            'token_endpoint_auth_method' => 'none',
        ], 201 );
    }

    /** Drop registered clients (oldest first) that currently hold no tokens. */
    private static function prune_unused_clients( array $clients ): array {
        $tokens     = get_option( self::TOKENS_OPTION, [] );
        $active_ids = [];
        foreach ( $tokens as $t ) {
            if ( ! empty( $t['client_id'] ) ) {
                $active_ids[ $t['client_id'] ] = true;
            }
        }
        // A connection idle for over an hour has no access token but still holds a
        // 30-day refresh token — it is not "unused", and DCR spam must not evict it.
        $now = time();
        foreach ( get_option( self::REFRESH_OPTION, [] ) as $r ) {
            if ( ! empty( $r['client_id'] ) && empty( $r['used'] ) && (int) ( $r['expires'] ?? 0 ) > $now ) {
                $active_ids[ $r['client_id'] ] = true;
            }
        }
        // A row written seconds ago (a CIMD client approved but not yet exchanged) is not unused.
        $unused = array_filter( $clients, fn( $c ) => empty( $active_ids[ $c['client_id'] ] ) && (int) ( $c['created'] ?? 0 ) < $now - 5 * MINUTE_IN_SECONDS );
        uasort( $unused, fn( $a, $b ) => ( (int) $a['created'] ) <=> ( (int) $b['created'] ) );
        // Remove up to half of MAX_CLIENTS worth of the oldest unused clients.
        $remove = array_slice( array_keys( $unused ), 0, (int) ceil( self::MAX_CLIENTS / 2 ) );
        foreach ( $remove as $cid ) {
            unset( $clients[ $cid ] );
            Cowboy_MCP_Auth::forget_client_info( 'oauth', (string) $cid );
        }
        return $clients;
    }

    /* ── Token endpoint ────────────────────────────────────── */

    public static function handle_token( WP_REST_Request $request ) {
        $client_id = sanitize_text_field( $request->get_param( 'client_id' ) ); // an array reads as ''

        // A Hub id answers only to the Hub's rules, so Browser sign-in has no effect on it either way.
        if ( Cowboy_MCP_Hub::is_hub_client( $client_id ) ) {
            $limited = self::hub_rate_limited();
            if ( null !== $limited ) {
                return $limited;
            }
            if ( ! Cowboy_MCP_Hub::switch_on() || ! self::hub_row_exists( $client_id ) ) {
                // The answer the Hub reads as a revoke, and the truth: there is no connection here.
                return self::rest_error( 'invalid_client', 'Unknown client. Register again.', 401 );
            }
            if ( ! Cowboy_MCP_Hub::master_on() ) {
                // A pause, not a revoke: the Hub keeps its tokens. Nothing is read, so no code or token is used up.
                return self::rest_error( 'hub_paused', 'Cowboy MCP is turned off on this site for now.', 503 );
            }
        } elseif ( ! self::is_enabled() ) {
            return self::rest_error( 'oauth_disabled', 'OAuth connector is not enabled.', 404 );
        }
        $grant = sanitize_text_field( (string) $request->get_param( 'grant_type' ) );

        return match ( $grant ) {
            'authorization_code' => self::token_authorization_code( $request ),
            'refresh_token'      => self::token_refresh( $request ),
            default              => self::rest_error( 'unsupported_grant_type', 'Unsupported grant_type.', 400 ),
        };
    }

    /** The Hub's per-IP budget, shared by the token and revoke routes. A 429 once it is spent. */
    private static function hub_rate_limited(): ?WP_REST_Response {
        $client_ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ?? '' ) );
        if ( $client_ip === '' || Cowboy_MCP_Auth::check_rate_limit( 'hub_' . md5( $client_ip ), self::HUB_RATE_LIMIT ) ) {
            return null;
        }
        $resp = self::rest_error( 'too_many_requests', 'Too many requests. Try again in a minute.', 429 );
        $resp->header( 'Retry-After', '60' );
        return $resp;
    }

    /** One body for the exchange and the refresh. cowboy_grant comes from a Hub row only. */
    private static function token_response( array $t ): WP_REST_Response {
        $body = [
            'access_token'  => $t['access_token'],
            'token_type'    => 'Bearer',
            'expires_in'    => $t['expires_in'],
            'refresh_token' => $t['refresh_token'],
            'scope'         => $t['scope'],
        ];
        if ( isset( $t['cowboy_grant'] ) ) {
            $body['cowboy_grant'] = $t['cowboy_grant'];
        }
        return self::rest_json( $body );
    }

    private static function token_authorization_code( WP_REST_Request $request ) {
        $code         = sanitize_text_field( (string) $request->get_param( 'code' ) );
        $verifier     = (string) $request->get_param( 'code_verifier' );
        $redirect_uri = self::sanitize_redirect_uri( (string) $request->get_param( 'redirect_uri' ) );
        $client_id    = sanitize_text_field( (string) $request->get_param( 'client_id' ) );

        if ( $code === '' ) {
            return self::rest_error( 'invalid_request', 'Missing code.', 400 );
        }
        if ( ! self::client_known_for_tokens( $client_id ) ) {
            // RFC 6749 §5.2. MCP clients treat invalid_client as "registration is
            // gone — register again"; invalid_grant only makes them drop tokens.
            // Checked before the code is read so an unknown client cannot burn it.
            return self::rest_error( 'invalid_client', 'Unknown client. Register again.', 401 );
        }

        $ctx = get_transient( self::CODE_PREFIX . $code );
        delete_transient( self::CODE_PREFIX . $code ); // single use
        if ( ! is_array( $ctx ) ) {
            return self::rest_error( 'invalid_grant', 'Authorization code invalid or expired.', 400 );
        }
        if ( $client_id !== $ctx['client_id'] || $redirect_uri !== $ctx['redirect_uri'] ) {
            return self::rest_error( 'invalid_grant', 'Client or redirect_uri mismatch.', 400 );
        }
        if ( ! self::verify_pkce( $verifier, (string) $ctx['code_challenge'], (string) $ctx['code_challenge_method'] ) ) {
            return self::rest_error( 'invalid_grant', 'PKCE verification failed.', 400 );
        }

        $user = get_user_by( 'id', (int) $ctx['user_id'] );
        if ( ! $user || ! Cowboy_MCP_Security::user_is_plugin_admin( $user ) ) {
            return self::rest_error( 'invalid_grant', 'Authorizing user is no longer permitted.', 400 );
        }

        // A metadata-document client's tokens belong to the connection row its Approve wrote.
        $row_key = (string) ( $ctx['grant_id'] ?? $client_id );
        if ( ! self::row_belongs_to( $row_key, $client_id ) ) {
            return self::rest_error( 'invalid_grant', 'This connection was revoked before the code was exchanged.', 400 );
        }

        $t = self::issue_tokens( (int) $ctx['user_id'], $row_key, (string) $ctx['aud'], (string) $ctx['scope'] );
        // After the tokens exist: a failed issue must not cost the working connection too.
        if ( Cowboy_MCP_Hub::is_hub_client( $client_id ) ) {
            self::mark_hub_exchange( $row_key, $client_id );
        }
        return self::token_response( $t );
    }

    private static function token_refresh( WP_REST_Request $request ) {
        $refresh   = (string) $request->get_param( 'refresh_token' );
        $client_id = sanitize_text_field( (string) $request->get_param( 'client_id' ) );

        if ( $client_id !== '' && ! self::client_known_for_tokens( $client_id ) ) {
            return self::rest_error( 'invalid_client', 'Unknown client. Register again.', 401 );
        }

        $t = self::rotate_refresh_token( $refresh, $client_id );
        if ( is_wp_error( $t ) ) {
            return self::rest_error( 'invalid_grant', $t->get_error_message(), 400 );
        }
        return self::token_response( $t );
    }

    /* ── Token revocation (RFC 7009), Hub tokens only ──────── */

    /**
     * The token holder lets go of its own connection: the row and all its tokens, so a
     * repeat consent cannot start from it. No switch gates this, a paused site included,
     * since it only ever removes access. One refusal for every miss, so nothing can be
     * probed through it. RFC 7009 would answer 200 to those; here they are refused.
     */
    public static function handle_revoke( WP_REST_Request $request ) {
        $client_id = sanitize_text_field( $request->get_param( 'client_id' ) ); // an array reads as ''
        if ( ! Cowboy_MCP_Hub::is_hub_client( $client_id ) ) {
            return self::rest_error( 'invalid_request', 'Not a Cowboy Hub token.', 400 );
        }
        $limited = self::hub_rate_limited();
        if ( null !== $limited ) {
            return $limited;
        }
        $row_key = (string) self::row_for_token( sanitize_text_field( $request->get_param( 'token' ) ) );
        $row     = get_option( self::CLIENTS_OPTION, [] )[ $row_key ] ?? null;
        if ( ! is_array( $row ) || Cowboy_MCP_Hub::row_url( $row, $row_key ) !== $client_id ) {
            return self::rest_error( 'invalid_request', 'Not a Cowboy Hub token.', 400 );
        }
        self::revoke_connection( $row_key );
        return self::rest_json( [ 'revoked' => true ] );
    }

    /* ── Authorize + consent ───────────────────────────────── */

    public static function handle_authorize(): void {
        // The consent screen hands out administrator access on one click: never frameable.
        header( 'X-Frame-Options: DENY' );
        header( "Content-Security-Policy: frame-ancestors 'none'" );

        $method  = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
        $is_post = ( strtoupper( $method ) === 'POST' );
        // phpcs:ignore WordPress.Security.NonceVerification
        $src = $is_post ? $_POST : $_GET;
        // Every parameter is a string: an array (`resource[]=…`) would make the
        // sanitizers below throw a TypeError before the login check.
        $src = array_map( static fn( $v ) => is_string( $v ) ? $v : '', (array) $src );

        $client_id    = sanitize_text_field( wp_unslash( $src['client_id'] ?? '' ) );
        $redirect_uri = self::sanitize_redirect_uri( (string) wp_unslash( $src['redirect_uri'] ?? '' ) );
        $state        = sanitize_text_field( wp_unslash( $src['state'] ?? '' ) );
        $challenge    = sanitize_text_field( wp_unslash( $src['code_challenge'] ?? '' ) );
        $challenge_m  = sanitize_text_field( wp_unslash( $src['code_challenge_method'] ?? '' ) );
        $scope        = sanitize_text_field( wp_unslash( $src['scope'] ?? 'mcp' ) );
        $resource     = esc_url_raw( wp_unslash( $src['resource'] ?? self::resource_url() ), [ 'https', 'http' ] );

        // The gate, on the same values everything below uses. A Hub id answers to the Hub's
        // switches and its one callback: through the Hub's door at the domain root (Browser
        // sign-in may be off), or through Browser sign-in like any app when that is on, which
        // is how a site in a subfolder reaches it. Every other client needs Browser sign-in.
        $hub     = Cowboy_MCP_Hub::is_hub_client( $client_id );
        $allowed = $hub
            ? Cowboy_MCP_Hub::is_hub_redirect( $redirect_uri ) && ( Cowboy_MCP_Hub::hub_open()
                || ( self::is_enabled() && Cowboy_MCP_Hub::connections_on() && Cowboy_MCP_Hub::trust_active() ) )
            : self::is_enabled();
        if ( ! $allowed ) {
            self::authorize_fatal( __( 'The OAuth connector is not enabled on this site.', 'cowboy-mcp' ) );
        }
        // The Hub cannot see a dropped resource at its callback, so the default above is not for it.
        if ( $hub && '' === ( $src['resource'] ?? '' ) ) {
            self::authorize_fatal( __( 'This connection request is for a different address than this site\'s MCP endpoint. Check the server URL in your AI app.', 'cowboy-mcp' ) );
        }

        // Validate client + redirect_uri BEFORE trusting them for any redirect.
        // Verify only: this runs for unauthenticated visitors and must not write.
        $client   = self::resolve_client( $client_id );
        $adopting = false;
        // Client ID Metadata Document: the id is the https URL of a document the vendor
        // hosts. Its identity is fetched below, only once an administrator is logged in.
        // A Hub id is always one: no stored row stands in for its document, and the
        // rescue branch below is out of reach.
        $cimd = $hub || ( ( null === $client || ! empty( $client['cimd'] ) ) && self::is_cimd_client_id( $client_id ) );
        if ( null === $client && ! $cimd ) {
            // Rescue: an id this site cannot verify (registered before 1.6.8, then lost to
            // a database overwrite). It may be adopted on an administrator's Approve,
            // under exactly the rules a new registration gets: only while "New
            // connections" is enabled, only to an allowed destination, and only after
            // the admin is logged in (checked below). Nothing is recorded before the
            // Approve click. Registration is open to anyone, so this grants nothing new.
            $adoptable = self::registration_open()
                && (bool) apply_filters( 'cowboy_mcp_oauth_adopt_unknown_clients', true )
                && $client_id !== '' && strlen( $client_id ) <= self::SIGNED_MAX_ID && preg_match( '/^[A-Za-z0-9._~-]+$/', $client_id )
                && $redirect_uri !== '';
            if ( ! $adoptable ) {
                // Same throttled note a closed-window registration leaves, so the Connections tab
                // shows "<App> tried to connect" with the Enable button this page tells the admin
                // to click (verified live 2026-10-12: Gemini reconnects with its old client_id
                // after a revoke, so no DCR call ever records the attempt).
                if ( '' !== $redirect_uri && ! self::registration_open() ) {
                    self::record_blocked_registration( [ 'client_name' => '', 'redirect_uris' => [ $redirect_uri ] ] );
                }
                self::authorize_fatal( __( 'This site has no record of this app — it was revoked here, or the site\'s database was restored or copied from another site. To let it connect again: open Settings > Cowboy MCP > Connections in WordPress and click "Enable for 30 minutes" in the notice about this app, then reconnect in the app and approve it here.', 'cowboy-mcp' ) );
            }
            $adopting = true;
            $client   = [
                'client_id'                  => $client_id,
                // The redirect host is allowlisted and verified, so a known host names the app
                // ("Gemini"); anything else keeps the neutral "App at <host>".
                'client_name'                => ( static function () use ( $redirect_uri ): string {
                    $host = (string) wp_parse_url( $redirect_uri, PHP_URL_HOST );
                    $slug = self::client_slug_for_row( [ 'client_name' => '', 'redirect_uris' => [ $redirect_uri ] ] );
                    return null !== $slug ? self::CLIENT_LABELS[ $slug ] : sprintf( 'App at %s', $host );
                } )(),
                'redirect_uris'              => [ $redirect_uri ],
                'created'                    => time(),
                'last_used'                  => null,
                'token_endpoint_auth_method' => 'none',
                'adopted'                    => time(),
            ];
        }
        if ( ! $cimd && ( $redirect_uri === '' || ! self::redirect_matches( $redirect_uri, (array) $client['redirect_uris'] ) ) ) {
            self::authorize_fatal( __( 'Invalid redirect_uri for this client.', 'cowboy-mcp' ) );
        }

        // Must be a logged-in administrator.
        if ( ! is_user_logged_in() ) {
            wp_safe_redirect( wp_login_url( self::current_authorize_url() ) );
            exit;
        }
        if ( ! current_user_can( Cowboy_MCP_Security::admin_capability() ) ) {
            self::authorize_fatal( __( 'You must be an administrator to authorize this connection.', 'cowboy-mcp' ) );
        }

        if ( $cimd ) {
            // Identity comes from a document the vendor hosts at the client_id URL (MCP spec;
            // draft-ietf-oauth-client-id-metadata-document-00). Fetched only now, with an
            // administrator logged in, so unauthenticated visitors can never make this site
            // fetch URLs. No registration window: nothing is written before Approve, and the
            // document host must pass the same allowlist as a redirect host (trust policy).
            $doc = self::fetch_client_metadata( $client_id );
            if ( is_wp_error( $doc ) ) {
                Cowboy_MCP_Auth::log( 'oauth_cimd_rejected', [ 'args' => [ 'code' => $doc->get_error_code(), 'host' => (string) wp_parse_url( $client_id, PHP_URL_HOST ) ] ] );
                self::authorize_fatal( self::cimd_error_message( $doc, $client_id ) );
            }
            if ( $redirect_uri === '' || ! self::redirect_matches( $redirect_uri, $doc['redirect_uris'] ) ) {
                Cowboy_MCP_Auth::log( 'oauth_cimd_rejected', [ 'args' => [ 'code' => 'redirect_uri', 'host' => (string) wp_parse_url( $client_id, PHP_URL_HOST ) ] ] );
                self::authorize_fatal( __( 'Invalid redirect_uri for this client.', 'cowboy-mcp' ) );
            }
            // Name and redirect_uris always come from the document. Every Approve starts a
            // new connection (see CIMD_GRANT_PREFIX), so no earlier connection's scope is
            // offered or carried over. The Hub is the exception: see $live below.
            $client = $doc;
            if ( $hub ) {
                $client['client_name'] = Cowboy_MCP_Hub::row_name( (string) $client['client_name'] );
            }
        }

        // Malformed requests get an error page, never a redirect: anyone can register a
        // client with any redirect_uri, so redirecting here (least of all before login)
        // would make this URL an open redirector on the site's own domain. A working
        // client never reaches these branches; an admin's Deny below still redirects.
        if ( $challenge === '' || $challenge_m !== 'S256' ) {
            self::authorize_fatal( __( 'This connection request is missing a required security parameter (PKCE S256). Start the connection again from your AI app.', 'cowboy-mcp' ) );
        }
        // RFC 8707 audience: only this server's resource is supported.
        if ( ! self::resource_matches( $resource ) ) {
            self::authorize_fatal( __( 'This connection request is for a different address than this site\'s MCP endpoint. Check the server URL in your AI app.', 'cowboy-mcp' ) );
        }

        // Checked here, not only at registration: a client registered before this list
        // existed (or before an administrator removed a host) must not be usable either.
        // Error page, never a redirect - the destination is the very thing in question.
        if ( ! self::redirect_uri_allowed( $redirect_uri, $client_id ) ) {
            self::authorize_fatal( sprintf(
                /* translators: %s: host name the app asked to be sent back to */
                __( 'This connection would send you to %s, which is not an allowed destination on this site. If you trust that app, an administrator can add its host under Settings > Cowboy MCP > Settings > Connections.', 'cowboy-mcp' ),
                (string) wp_parse_url( $redirect_uri, PHP_URL_HOST )
            ) );
        }

        // An administrator is present: a signature-only client may now be persisted
        // (this also clears any token that outlived its row — see resolve_client()).
        $client = $cimd ? $client : ( self::resolve_client( $client_id, true ) ?? $client );
        // A repeat Hub consent starts from the connection it would replace, and only there does
        // hub_request count. It is an open URL parameter: a crafted link must not change what a
        // first connection preselects, offers or records.
        $live        = $hub ? self::live_hub_row( $client_id ) : null;
        $hub_request = null === $live ? [] : Cowboy_MCP_Hub::parse_request( sanitize_text_field( wp_unslash( $src['hub_request'] ?? '' ) ) );

        if ( $is_post ) {
            if ( ! isset( $_POST['_wpnonce'] )
                || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ), self::consent_nonce_action( $hub_request ) ) ) {
                self::authorize_fatal( __( 'Security check failed. Please try again.', 'cowboy-mcp' ) );
            }
            if ( empty( $_POST['cowboy_mcp_oauth_approve'] ) ) {
                self::authorize_redirect_error( $redirect_uri, $state, 'access_denied', 'The request was denied.' );
            }
            if ( $adopting ) {
                // First and only write for an adopted id: clear any token that outlived its
                // old row (it would come back unscoped), then record the client so the
                // code exchange and later refreshes find it.
                self::revoke_connection( $client_id );
                self::add_client_row( $client_id, $client );
                self::clear_blocked_attempts(); // the "<App> tried to connect" notice is answered, same as after a registration
                Cowboy_MCP_Auth::log( 'oauth_client_adopted', [ 'redirect_host' => (string) wp_parse_url( $redirect_uri, PHP_URL_HOST ) ] );
            }
            // $src, so an array is no tick. Only a Hub form shows these boxes, and the Power
            // mode box only on the request its nonce was signed for.
            $manage_settings = $hub && '1' === ( $src['cowboy_mcp_oauth_manage_settings'] ?? '' );
            $power_mode      = in_array( 'power_mode', $hub_request, true ) && '1' === ( $src['cowboy_mcp_oauth_power_mode'] ?? '' );
            $row_key         = $client_id;
            if ( $cimd ) {
                // A metadata-document client gets a connection row of its own on every
                // Approve: the client_id is shared by every user of that app.
                $row_key = self::CIMD_GRANT_PREFIX . self::random_id();
                $new_row = array_merge( $client, [ 'client_id' => $row_key, 'cimd_url' => $client_id, 'created' => time() ] );
                if ( $manage_settings ) {
                    $new_row['manage_settings'] = true;
                }
                self::add_client_row( $row_key, $new_row );
                Cowboy_MCP_Auth::log( 'oauth_client_cimd', [ 'args' => [ 'client_name' => $client['client_name'], 'host' => (string) wp_parse_url( $client_id, PHP_URL_HOST ) ] ] );
            }

            $code_ctx = [
                'client_id'             => $client_id,
                'redirect_uri'          => $redirect_uri,
                'code_challenge'        => $challenge,
                'code_challenge_method' => 'S256',
                'user_id'               => get_current_user_id(),
                'scope'                 => self::clamp_scope( $scope, $manage_settings ),
                'aud'                   => self::resource_url(),
            ];
            if ( $cimd ) {
                $code_ctx['grant_id'] = $row_key;
            }

            $scope_mode = sanitize_text_field( wp_unslash( $_POST['cowboy_mcp_oauth_scope_mode'] ?? ( $hub ? 'read_only' : 'full' ) ) );
            $row        = self::change_store( self::CLIENTS_OPTION, static function ( array &$clients ) use ( $row_key, $scope_mode, $hub, $live ): ?array {
                if ( ! isset( $clients[ $row_key ] ) || ! is_array( $clients[ $row_key ] ) ) {
                    return null; // revoked in another tab meanwhile: never write a stub row holding only a scope
                }
                $current_mode = $clients[ $row_key ]['tool_scope']['mode'] ?? 'full';
                if ( $hub ) {
                    // Anything but a plain Full or a real custom scope to keep is Read only: on the
                    // only human check before a Hub connection, a stale or missing choice is not a yes.
                    if ( 'keep_custom' === $scope_mode && 'custom' === ( $live['tool_scope']['mode'] ?? '' ) ) {
                        $clients[ $row_key ]['tool_scope'] = Cowboy_MCP_Auth::sanitize_scope( $live['tool_scope'] );
                    } elseif ( 'full' !== $scope_mode ) {
                        $clients[ $row_key ]['tool_scope'] = [ 'mode' => 'read_only', 'allowed_tools' => [] ];
                    }
                } elseif ( 'read_only' === $scope_mode ) {
                    $clients[ $row_key ]['tool_scope'] = [ 'mode' => 'read_only', 'allowed_tools' => [] ];
                } elseif ( 'drafts' === $scope_mode ) {
                    $clients[ $row_key ]['tool_scope'] = [ 'mode' => 'drafts', 'allowed_tools' => [] ];
                } elseif ( 'keep_custom' === $scope_mode && 'custom' === $current_mode ) {
                    // Re-consent without touching the existing custom scope.
                } else {
                    // Latest consent wins: an earlier read-only/custom grant is
                    // replaced by this full-access approval (read-only and drafts have their own branches). A stale "keep_custom"
                    // posted against a scope that is no longer custom falls back to
                    // full, fail-safe, rather than silently discarding nothing.
                    unset( $clients[ $row_key ]['tool_scope'] );
                }
                unset( $clients[ $row_key ]['rehydrated'] );
                $clients[ $row_key ]['last_used'] = time();
                return $clients[ $row_key ];
            } );

            if ( $hub && is_array( $row ) ) {
                // This Approve's own tick, on this row alone: the next Approve starts without it.
                if ( $power_mode && Cowboy_MCP_Hub::approve_power_mode( $row ) ) {
                    $row = self::change_store( self::CLIENTS_OPTION, static function ( array &$clients ) use ( $row_key, $row ): array {
                        if ( isset( $clients[ $row_key ] ) && is_array( $clients[ $row_key ] ) ) {
                            $clients[ $row_key ]['power_mode_approved'] = true;
                            return $clients[ $row_key ];
                        }
                        return $row;
                    } );
                }
                Cowboy_MCP_Hub::notify_admin( $row, (string) ( $row['tool_scope']['mode'] ?? 'full' ) );
            }

            // Last, so a slow mail server cannot use up the code's short life.
            $code = self::issue_authorization_code( $code_ctx );

            $sep = ( strpos( $redirect_uri, '?' ) === false ) ? '?' : '&';
            $loc = $redirect_uri . $sep . http_build_query( [ 'code' => $code, 'state' => $state, 'iss' => self::server_issuer() ] );
            wp_redirect( $loc ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- redirect_uri validated against the registered client
            exit;
        }

        self::render_consent_screen( $client, $redirect_uri, $state, $challenge, $challenge_m, $scope, $resource, $hub_request, $live );
    }

    /**
     * The newest Hub connection for this workspace that reached a token. An abandoned Approve
     * is no starting point. A row keyed by the URL predates `exchanged`, so it is live as the oldest.
     */
    private static function live_hub_row( string $cimd_url ): ?array {
        $live = null;
        foreach ( get_option( self::CLIENTS_OPTION, [] ) as $key => $row ) {
            if ( is_array( $row ) && ( ! empty( $row['exchanged'] ) || (string) $key === $cimd_url )
                && Cowboy_MCP_Hub::row_url( $row, (string) $key ) === $cimd_url
                && ( null === $live || (int) ( $row['exchanged'] ?? 0 ) >= (int) ( $live['exchanged'] ?? 0 ) ) ) {
                $live = $row;
            }
        }
        return $live;
    }

    /** Signs what the Hub asked for along with the form: the Power mode box counts only if that form showed it. */
    private static function consent_nonce_action( array $hub_request ): string {
        return 'cowboy_mcp_oauth_consent' . ( $hub_request ? '|' . implode( ' ', $hub_request ) : '' );
    }

    private static function current_authorize_url(): string {
        // REQUEST_URI already contains percent-encoded OAuth values. Running it through
        // sanitize_text_field() strips those octets and corrupts redirect_uri/resource
        // when the authorization flow round-trips through wp-login.php.
        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Preserve encoded OAuth query values; the complete URL is sanitized below.
        $uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( (string) $_SERVER['REQUEST_URI'] ) : (string) wp_parse_url( self::server_authorize_url(), PHP_URL_PATH );
        return esc_url_raw( self::issuer() . $uri, [ 'https', 'http' ] );
    }

    private static function authorize_redirect_error( string $redirect_uri, string $state, string $error, string $desc ): void {
        $sep = ( strpos( $redirect_uri, '?' ) === false ) ? '?' : '&';
        $loc = $redirect_uri . $sep . http_build_query( [ 'error' => $error, 'error_description' => $desc, 'state' => $state, 'iss' => self::server_issuer() ] );
        wp_redirect( $loc ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- redirect_uri validated against the registered client
        exit;
    }

    /** Administrator-facing explanation for a rejected Client ID Metadata Document. */
    private static function cimd_error_message( WP_Error $e, string $client_id ): string {
        $host = (string) wp_parse_url( $client_id, PHP_URL_HOST );
        switch ( $e->get_error_code() ) {
            case 'cimd_host':
                /* translators: %s: host name */
                return sprintf( __( 'This app identifies itself with a document hosted on %s, which is not a known AI-app host on this site. If you trust that app, an administrator can add its host under Settings > Cowboy MCP > Settings > Connections.', 'cowboy-mcp' ), $host );
            case 'cimd_ssrf':
                /* translators: %s: host name */
                return sprintf( __( 'This app\'s identity document on %s points to a private or unreachable address, so it was not fetched.', 'cowboy-mcp' ), $host );
            case 'cimd_fetch':
            case 'cimd_status':
                /* translators: %s: host name */
                return sprintf( __( 'This site could not download the app\'s identity document from %s. Check that the site can make outbound HTTPS requests, then start the connection again from your AI app.', 'cowboy-mcp' ), $host );
            default:
                /* translators: %s: host name */
                return sprintf( __( 'The app\'s identity document on %s is invalid, so this connection was refused. Start the connection again from your AI app; if it keeps failing, the app vendor has to fix the document.', 'cowboy-mcp' ), $host );
        }
    }

    /** Render a minimal standalone error page (not the admin settings page). */
    private static function authorize_fatal( string $message ): void {
        status_header( 400 );
        nocache_headers();
        $heading = __( 'Connection error', 'cowboy-mcp' );
        $body    = '<h1>' . esc_html( $heading ) . '</h1><p>' . esc_html( $message ) . '</p>';
        wp_die( wp_kses_post( $body ), esc_html( $heading ), [ 'response' => 400 ] );
    }

    private static function render_consent_screen( array $client, string $redirect_uri, string $state, string $challenge, string $challenge_m, string $scope, string $resource, array $hub_request = [], ?array $live = null ): void {
        $site_name   = get_bloginfo( 'name' );
        $client_name = $client['client_name'] ?? __( 'An application', 'cowboy-mcp' );
        $user        = wp_get_current_user();
        $action      = esc_url( self::server_authorize_url() );
        $dest_host   = (string) wp_parse_url( $redirect_uri, PHP_URL_HOST );

        // Preselect the radio matching the client's currently stored scope so
        // re-consent doesn't silently overwrite a custom grant (see handle_authorize()).
        // The Hub starts from its live row and, on a first connection, from Read only.
        $hub            = Cowboy_MCP_Hub::is_hub_client( (string) $client['client_id'] );
        $tool_scope     = $hub ? ( $live['tool_scope'] ?? null ) : ( $client['tool_scope'] ?? null );
        $stored_mode    = $tool_scope['mode'] ?? ( $hub && null === $live ? 'read_only' : 'full' );
        $is_custom      = ( 'custom' === $stored_mode );
        $custom_count   = $is_custom ? count( $tool_scope['allowed_tools'] ?? [] ) : 0;
        // What the Hub asks for is added on top. Power mode is only ever offered, never preticked.
        $selected       = in_array( 'full', $hub_request, true ) ? 'full' : ( $is_custom ? 'keep_custom' : $stored_mode );
        $settings_tick  = ! empty( $live['manage_settings'] ) || in_array( 'manage_settings', $hub_request, true );
        $power_box      = in_array( 'power_mode', $hub_request, true );
        $power_live     = Cowboy_MCP_Security::power_mode_enabled();

        // This is a standalone document rendered outside the normal wp-admin/theme
        // page lifecycle (no wp_head()/wp_footer() runs here), so the enqueued style
        // is printed explicitly via wp_print_styles() rather than relying on a hook.
        $css_path = COWBOY_MCP_PATH . 'admin/css/oauth-consent.css';
        wp_register_style(
            'cowboy-mcp-oauth-consent',
            COWBOY_MCP_URL . 'admin/css/oauth-consent.css',
            [],
            file_exists( $css_path ) ? (string) filemtime( $css_path ) : COWBOY_MCP_VERSION
        );
        wp_enqueue_style( 'cowboy-mcp-oauth-consent' );

        nocache_headers();
        header( 'Content-Type: text/html; charset=utf-8' );
        ?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title><?php echo esc_html__( 'Authorize connection', 'cowboy-mcp' ); ?></title>
<?php
// By handle: a bare call fires the wp_print_styles action, which runs core's deprecated
// print_emoji_styles() here (core only unhooks it on wp_enqueue_scripts, which never fires).
wp_print_styles( 'cowboy-mcp-oauth-consent' );
?>
</head>
<body>
<div class="cowboy-mcp-oauth-card">
 <h1><?php
    if ( $hub ) {
        /* translators: %s: workspace name, chosen by the workspace */
        printf( esc_html__( 'Connect to the Cowboy Hub workspace %s', 'cowboy-mcp' ), '<strong>' . esc_html( Cowboy_MCP_Hub::workspace_name( (string) $client_name ) ) . '</strong>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    } else {
        /* translators: %s: application/client name */
        printf( esc_html__( '%s wants to connect', 'cowboy-mcp' ), '<strong>' . esc_html( $client_name ) . '</strong>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }
 ?></h1>
 <p><?php
    if ( $hub ) {
        /* translators: %s: site name */
        printf( esc_html__( 'It will act on %s as you, within the access you choose below.', 'cowboy-mcp' ), '<strong>' . esc_html( $site_name ) . '</strong>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    } else {
        /* translators: %s: site name */
        printf( esc_html__( 'It will be able to read and manage %s through the MCP server, acting with your administrator permissions.', 'cowboy-mcp' ), '<strong>' . esc_html( $site_name ) . '</strong>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }
 ?></p>
 <div class="who">
    <?php
    /* translators: %s: WordPress username */
    printf( esc_html__( 'Authorizing as %s', 'cowboy-mcp' ), '<strong>' . esc_html( $user->user_login ) . '</strong>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    ?>
 </div>
 <div class="dest"><?php
    /* translators: %s: host name of the address the browser is sent to after approval, e.g. chatgpt.com */
    printf( esc_html__( 'After you approve, you will be sent to %s', 'cowboy-mcp' ), '<strong>' . esc_html( $dest_host ) . '</strong>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
 ?></div>
 <?php if ( $hub ) : ?>
 <p class="muted note"><?php esc_html_e( 'This workspace chose its own name. Cowboy Hub has not checked it. Approve only if you started this from your own Hub account.', 'cowboy-mcp' ); ?></p>
 <?php elseif ( ! empty( $client['cimd'] ) ) : ?>
 <p class="muted note"><?php
    /* translators: %s: host name the identity document was fetched from, e.g. claude.ai */
    printf( esc_html__( 'Identity published by %s. Approve only if you just started this connection yourself.', 'cowboy-mcp' ), '<strong>' . esc_html( (string) wp_parse_url( (string) $client['client_id'], PHP_URL_HOST ) ) . '</strong>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
 ?></p>
 <?php elseif ( ! empty( $client['adopted'] ) && null !== self::client_slug_for_row( $client ) ) : ?>
 <p class="muted note"><?php
    /* translators: %s: the app's sign-in host, e.g. oauth-redirect.googleusercontent.com */
    printf( esc_html__( 'The app is named after its sign-in address (%s). Approve only if you just started this connection yourself.', 'cowboy-mcp' ), '<strong>' . esc_html( (string) wp_parse_url( (string) ( $client['redirect_uris'][0] ?? '' ), PHP_URL_HOST ) ) . '</strong>' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
 ?></p>
 <?php else : ?>
 <p class="muted note"><?php esc_html_e( 'The app name above is supplied by the app and is not verified. Approve only if you just started this connection yourself.', 'cowboy-mcp' ); ?></p>
 <?php endif; ?>
 <?php if ( ! empty( $client['rehydrated'] ) ) : ?>
 <p class="muted note"><?php esc_html_e( 'This site has no stored record of this connection. That is normal after a database restore or a staging sync. If you did not just start this from your AI app, choose Deny.', 'cowboy-mcp' ); ?></p>
 <?php elseif ( ! empty( $client['adopted'] ) && empty( get_option( self::CLIENTS_OPTION, [] )[ $client['client_id'] ] ) ) : ?>
 <p class="muted note"><?php esc_html_e( 'This site has no record of this app. Approving registers it here and sends you to the address above. That is expected after you revoked the app on this site, or after a database restore or staging sync. If you did not just start this from your AI app, choose Deny.', 'cowboy-mcp' ); ?></p>
 <?php endif; ?>
 <form method="post" action="<?php echo $action; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- esc_url above ?>">
    <?php wp_nonce_field( self::consent_nonce_action( $hub_request ) ); ?>
    <input type="hidden" name="client_id" value="<?php echo esc_attr( $client['client_id'] ); ?>">
    <input type="hidden" name="redirect_uri" value="<?php echo esc_attr( $redirect_uri ); ?>">
    <input type="hidden" name="state" value="<?php echo esc_attr( $state ); ?>">
    <input type="hidden" name="code_challenge" value="<?php echo esc_attr( $challenge ); ?>">
    <input type="hidden" name="code_challenge_method" value="<?php echo esc_attr( $challenge_m ); ?>">
    <input type="hidden" name="scope" value="<?php echo esc_attr( $scope ); ?>">
    <input type="hidden" name="resource" value="<?php echo esc_attr( $resource ); ?>">
    <?php if ( $hub_request ) : ?>
    <input type="hidden" name="hub_request" value="<?php echo esc_attr( implode( ' ', $hub_request ) ); ?>">
    <?php endif; ?>
    <fieldset class="scope">
        <legend><?php esc_html_e( 'Access level', 'cowboy-mcp' ); ?></legend>
        <?php if ( $is_custom ) : ?>
        <label>
            <input type="radio" name="cowboy_mcp_oauth_scope_mode" value="keep_custom" <?php checked( 'keep_custom' === $selected ); ?>>
            <?php
            /* translators: %d: number of tools allowed in the connection's current custom scope */
            printf( esc_html__( 'Keep current custom scope (%d tools)', 'cowboy-mcp' ), (int) $custom_count );
            ?>
        </label>
        <?php endif; ?>
        <label>
            <input type="radio" name="cowboy_mcp_oauth_scope_mode" value="full" <?php checked( 'full' === $selected ); ?>>
            <?php esc_html_e( 'Full access — read and manage the site', 'cowboy-mcp' ); ?>
        </label>
        <?php if ( $hub ) : ?>
        <p class="hint warn"><?php esc_html_e( 'Full access works like an admin login. It can install and run code.', 'cowboy-mcp' ); ?></p>
        <?php endif; ?>
        <label>
            <input type="radio" name="cowboy_mcp_oauth_scope_mode" value="read_only" <?php checked( 'read_only' === $selected ); ?>>
            <?php esc_html_e( 'Read-only — inspect the site, make no changes', 'cowboy-mcp' ); ?>
        </label>
        <?php if ( ! $hub ) : // The Hub's access levels are Full, Read only and Custom. ?>
        <label>
            <input type="radio" name="cowboy_mcp_oauth_scope_mode" value="drafts" <?php checked( 'drafts' === $selected ); ?>>
            <?php esc_html_e( 'Drafts only — write drafts and propose changes; you publish', 'cowboy-mcp' ); ?>
        </label>
        <?php endif; ?>
    </fieldset>
    <?php if ( $hub ) : ?>
    <fieldset class="scope">
        <legend><?php esc_html_e( 'Also allow', 'cowboy-mcp' ); ?></legend>
        <label>
            <input type="checkbox" name="cowboy_mcp_oauth_manage_settings" value="1" <?php checked( $settings_tick ); ?>>
            <?php esc_html_e( 'Manage this site\'s Cowboy MCP settings', 'cowboy-mcp' ); ?>
        </label>
        <p class="hint"><?php esc_html_e( 'It may switch Safe mode, undo and the dry-run default, and lower its own access. This option cannot raise access or turn on Power mode. Read-only and custom connections can only tighten these settings.', 'cowboy-mcp' ); ?></p>
        <?php if ( $power_box ) : ?>
        <label>
            <input type="checkbox" name="cowboy_mcp_oauth_power_mode" value="1">
            <?php echo esc_html( $power_live ? __( 'Approve Power mode, which is already on', 'cowboy-mcp' ) : __( 'Turn on Power mode', 'cowboy-mcp' ) ); ?>
        </label>
        <p class="hint warn"><?php echo esc_html( $power_live ? __( 'Safety limits are already lifted for every connection on this site. This records your OK and changes nothing else.', 'cowboy-mcp' ) : __( 'This lifts safety limits for every connection on this site.', 'cowboy-mcp' ) ); ?></p>
        <?php endif; ?>
    </fieldset>
    <?php endif; ?>
    <div class="actions">
        <button class="deny" type="submit" name="cowboy_mcp_oauth_deny" value="1"><?php esc_html_e( 'Deny', 'cowboy-mcp' ); ?></button>
        <button class="approve" type="submit" name="cowboy_mcp_oauth_approve" value="1"><?php esc_html_e( 'Approve', 'cowboy-mcp' ); ?></button>
    </div>
 </form>
 <p class="muted"><?php
    /* translators: %s: redirect URI */
    printf( esc_html__( 'Redirects to: %s', 'cowboy-mcp' ), esc_html( $redirect_uri ) );
 ?></p>
</div>
</body>
</html>
        <?php
        exit;
    }
}
