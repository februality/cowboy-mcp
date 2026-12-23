<?php
/**
 * Cowboy MCP – Streamable HTTP Transport
 *
 * Implements the MCP Streamable HTTP transport (protocol versions 2025-11-25
 * and 2025-06-18, negotiated on initialize) as a WordPress REST API endpoint
 * at /wp-json/cowboy-mcp/v1/endpoint.
 *
 * Protocol flow:
 *   1. Client POSTs  { method: "initialize", ... }
 *   2. Server returns capabilities + Mcp-Session-Id header.
 *   3. Client POSTs  { method: "notifications/initialized" }
 *   4. Client POSTs tool/resource calls; server returns JSON or SSE.
 */

defined( 'ABSPATH' ) || exit;

class Cowboy_MCP_Transport {

    /** @var string REST namespace */
    const NS = 'cowboy-mcp/v1';

    /** @var string Session storage option prefix */
    const SESSION_PREFIX = 'cowboy_mcp_sess_';

    /**
     * Protocol versions this server speaks, newest first. Neither allows JSON-RPC batches.
     * 2025-03-26 is left out on purpose: it required batch support.
     */
    const PROTOCOL_VERSIONS = [ '2025-11-25', '2025-06-18' ];

    /** @var string The version answered to clients that ask for an older, unsupported one. */
    const PROTOCOL_FALLBACK = '2025-06-18';

    /**
     * tools/call refusals that are about the call's arguments or the site's rules, not about the
     * request's shape. From 2025-11-25 on these are tool execution errors (SEP-1303), so the model
     * can read them and retry.
     */
    const TOOL_RESULT_ERROR_CODES = [ 'invalid_params', 'unknown_tool', 'tool_blocked', 'tool_disabled', 'tool_scope_denied', 'ability_policy_denied' ];

    /** @var array Queued MCP log notifications to deliver with the response. */
    private static array $notification_queue = [];

    public static function init(): void {
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
        add_filter( 'rest_pre_serve_request', [ __CLASS__, 'maybe_serve_sse' ], 10, 4 );
        add_filter( 'rest_request_before_callbacks', [ __CLASS__, 'let_handler_parse' ], 10, 3 );
        add_filter( 'rest_post_dispatch', [ __CLASS__, 'no_store' ], 10, 3 );
    }

    /**
     * Every answer from this plugin's routes (results, 401s, token responses) is private to
     * the caller. Page caches and CDNs that cache /wp-json/ must never keep or replay one.
     */
    public static function no_store( $response, $server, $request ) {
        if ( $response instanceof WP_HTTP_Response && $request instanceof WP_REST_Request
            && str_starts_with( (string) $request->get_route(), '/' . self::NS . '/' ) ) {
            $response->header( 'Cache-Control', 'no-store, private' );
            Cowboy_MCP_Compat::no_page_cache(); // Batcache ignores the header above
        }
        return $response;
    }

    /* ── REST Routes ──────────────────────────────────────── */

    public static function register_routes(): void {
        // Single MCP endpoint supporting POST (messages) and GET (SSE stream) and DELETE (terminate)
        register_rest_route( self::NS, '/endpoint', [
            [
                'methods'             => 'POST',
                'callback'            => [ __CLASS__, 'handle_post' ],
                'permission_callback' => [ Cowboy_MCP_Auth::class, 'validate_request' ],
            ],
            [
                'methods'             => 'GET',
                'callback'            => [ __CLASS__, 'handle_get' ],
                'permission_callback' => [ Cowboy_MCP_Auth::class, 'validate_request' ],
            ],
            [
                'methods'             => 'DELETE',
                'callback'            => [ __CLASS__, 'handle_delete' ],
                'permission_callback' => [ Cowboy_MCP_Auth::class, 'validate_request' ],
            ],
        ]);
    }

    /* ── POST handler (all JSON-RPC messages) ─────────────── */

    public static function handle_post( WP_REST_Request $request ): WP_REST_Response|WP_Error {
        // Decode the raw body ourselves: plugins that hook rest_pre_dispatch for
        // every route (The Events Calendar's custom-tables redirector) rewrite
        // the request's "id" param, which is our JSON-RPC id.
        $body = json_decode( (string) $request->get_body(), true );
        if ( ! is_array( $body ) ) {
            $body = $request->get_json_params();
        }

        // Streamable HTTP: input the server cannot accept gets HTTP 400 with a
        // JSON-RPC error object that has no id (MCP transports, 2025-06-18 and later).
        if ( ! is_array( $body ) ) {
            return self::jsonrpc_error( null, -32700, 'Parse error: the request body is not valid JSON.', 400 );
        }
        if ( isset( $body[0] ) ) {
            return self::jsonrpc_error( null, -32600, 'Invalid Request: JSON-RPC batches are not supported (MCP 2025-06-18 and later).', 400 );
        }
        if ( ! isset( $body['jsonrpc'] ) ) {
            $bad_id = isset( $body['id'] ) && ( is_int( $body['id'] ) || is_string( $body['id'] ) ) ? $body['id'] : null;
            return self::jsonrpc_error( $bad_id, -32600, 'Invalid Request: missing "jsonrpc": "2.0".', 400 );
        }

        // Validate JSON-RPC version.
        if ( ( $body['jsonrpc'] ?? '' ) !== '2.0' ) {
            return self::jsonrpc_error( $body['id'] ?? null, -32600, 'Invalid JSON-RPC version.' );
        }

        $method = $body['method'] ?? '';
        $params = $body['params'] ?? [];
        $id     = $body['id'] ?? null;

        if ( ! is_string( $method ) ) {
            return self::jsonrpc_error( is_int( $id ) || is_string( $id ) ? $id : null, -32600, 'Invalid Request: "method" must be a string.' );
        }

        // Params must be an array (object/array in JSON-RPC).
        if ( ! is_array( $params ) ) {
            return self::jsonrpc_error( $id, -32602, 'Invalid params: must be an object or array.' );
        }

        // ── Notifications (no id) → 202 Accepted ──
        if ( $id === null ) {
            return self::handle_notification( $method, $params );
        }

        // ── Requests (with id) → JSON response ──
        $result = self::dispatch( $method, $params, $request );

        if ( 'tools/call' === $method && is_wp_error( $result ) && self::tool_errors_as_results( $request ) ) {
            $result = self::refusal_as_tool_result( $params, $result );
        }

        if ( is_wp_error( $result ) ) {
            $response = new WP_REST_Response( [
                'jsonrpc' => '2.0',
                'id'      => $id,
                'error'   => [
                    'code'    => (int) ( $result->get_error_data()['code'] ?? -32603 ),
                    'message' => $result->get_error_message(),
                ],
            ], 200 );
        } else {
            $response = new WP_REST_Response( [
                'jsonrpc' => '2.0',
                'id'      => $id,
                'result'  => $result,
            ], 200 );
        }

        // Attach session header on initialize response.
        if ( $method === 'initialize' && ! is_wp_error( $result ) ) {
            $session_id = self::create_session();
            $response->header( 'Mcp-Session-Id', $session_id );
        }

        $response->header( 'Content-Type', 'application/json' );
        return $response;
    }

    /* ── GET handler (SSE stream – optional, return 405) ──── */

    public static function handle_get( WP_REST_Request $request ): WP_REST_Response {
        // This simple implementation does not support server-initiated SSE.
        return new WP_REST_Response( null, 405 );
    }

    /* ── DELETE handler (terminate session) ────────────────── */

    public static function handle_delete( WP_REST_Request $request ): WP_REST_Response {
        $session = $request->get_header( 'Mcp-Session-Id' );
        if ( $session ) {
            $data = get_transient( self::SESSION_PREFIX . $session );
            // Only allow deletion if session belongs to the current authenticated key.
            $current_key = Cowboy_MCP_Auth::$current_key_context['key_id'] ?? null;
            if ( $data && isset( $data['key_id'] ) && $data['key_id'] !== $current_key ) {
                return new WP_REST_Response( [ 'error' => 'Session does not belong to this API key.' ], 403 );
            }
            delete_transient( self::SESSION_PREFIX . $session );
        }
        return new WP_REST_Response( null, 204 );
    }

    /* ── Dispatch method calls ────────────────────────────── */

    /**
     * Route an MCP method to its handler.
     *
     * Returns WP_Error for protocol-level failures (unknown method, invalid params).
     * Handler-level errors (e.g. tool not found) are returned as successful JSON-RPC
     * responses with an `isError` flag — they use WP_Error internally but the dispatch
     * caller wraps them into a JSON-RPC error envelope via the `code` key in error data,
     * while the `status` key (HTTP status) is only set by auth/transport errors.
     */
    private static function dispatch( string $method, array $params, WP_REST_Request $request ): array|\stdClass|WP_Error {
        return match ( $method ) {
            'initialize'              => self::handle_initialize( $params ),
            'ping'                    => (object) [],
            'tools/list'              => Cowboy_MCP_Tools::list_tools( $params ),
            'tools/call'              => Cowboy_MCP_Tools::call_tool( $params ),
            'resources/list'          => Cowboy_MCP_Resources::list_resources( $params ),
            'resources/read'          => Cowboy_MCP_Resources::read_resource( $params ),
            'resources/templates/list'=> Cowboy_MCP_Resources::list_resource_templates( $params ),
            'prompts/list'            => Cowboy_MCP_Prompts::list_prompts( $params ),
            'prompts/get'             => Cowboy_MCP_Prompts::get_prompt( $params ),
            'completion/complete'     => Cowboy_MCP_Completion::complete( $params ),
            'logging/setLevel'        => self::handle_set_log_level( $params, $request ),
            default                   => new WP_Error( 'method_not_found', "Unknown method: {$method}", [ 'code' => -32601 ] ),
        };
    }

    /* ── MCP Lifecycle ────────────────────────────────────── */

    private static function handle_initialize( array $params ): array {
        // Remember which client this is (display only). Sanitized + capped; stamped on the credential.
        $ci   = is_array( $params['clientInfo'] ?? null ) ? $params['clientInfo'] : [];
        $info = [];
        foreach ( [ 'name', 'title', 'version' ] as $k ) {
            if ( isset( $ci[ $k ] ) && is_scalar( $ci[ $k ] ) ) {
                $v = mb_substr( sanitize_text_field( (string) $ci[ $k ] ), 0, 100 );
                if ( '' !== $v ) {
                    $info[ $k ] = $v;
                }
            }
        }
        if ( isset( $info['name'] ) ) {
            Cowboy_MCP_Auth::record_client_info( $info );
        }

        return [
            'protocolVersion' => self::negotiate_protocol_version( $params['protocolVersion'] ?? null ),
            'capabilities'    => [
                'tools'       => [ 'listChanged' => false ],
                'resources'   => [ 'subscribe' => false, 'listChanged' => false ],
                'prompts'     => [ 'listChanged' => false ],
                'completions' => (object) [],
                'logging'     => (object) [],
            ],
            'serverInfo' => [
                'name'    => wp_parse_url( home_url(), PHP_URL_HOST ),
                'version' => COWBOY_MCP_VERSION,
            ],
            'instructions' => self::build_instructions(),
        ];
    }

    /**
     * The version to answer on initialize. A supported version is echoed back. A newer one gets our
     * newest. Anything older, or not a version at all, gets 2025-06-18: it is what every client got
     * before negotiation existed, and older SDKs reject a version they do not know.
     */
    public static function negotiate_protocol_version( $requested ): string {
        if ( ! is_string( $requested ) ) {
            return self::PROTOCOL_FALLBACK;
        }
        if ( in_array( $requested, self::PROTOCOL_VERSIONS, true ) ) {
            return $requested;
        }
        if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $requested ) && strcmp( $requested, self::PROTOCOL_VERSIONS[0] ) > 0 ) {
            return self::PROTOCOL_VERSIONS[0];
        }
        return self::PROTOCOL_FALLBACK;
    }

    /**
     * Whether this request's client negotiated 2025-11-25 or later. Clients repeat the negotiated
     * version in the MCP-Protocol-Version header on every request after initialize.
     */
    private static function tool_errors_as_results( WP_REST_Request $request ): bool {
        $version = (string) $request->get_header( 'MCP-Protocol-Version' );
        return 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $version ) && strcmp( $version, '2025-11-25' ) >= 0;
    }

    /**
     * Turn a tools/call refusal into a tool execution error. Malformed requests stay protocol errors:
     * a name that is not a string, arguments that are not an object, and an unknown tool name
     * called directly. An unknown tool reached through cowboy_run is a bad argument of cowboy_run.
     */
    private static function refusal_as_tool_result( array $params, WP_Error $error ): array|WP_Error {
        $name = $params['name'] ?? '';
        $args = $params['arguments'] ?? [];
        if ( ! is_string( $name ) || ! is_array( $args ) ) {
            return $error;
        }
        $code = $error->get_error_code();
        if ( ! in_array( $code, self::TOOL_RESULT_ERROR_CODES, true ) ) {
            return $error;
        }
        if ( 'unknown_tool' === $code && ! in_array( $name, [ 'cowboy_run', 'cowboy_discover' ], true ) ) {
            return $error;
        }
        return [
            'content' => [ [ 'type' => 'text', 'text' => 'Error: ' . $error->get_error_message() ] ],
            'isError' => true,
        ];
    }

    private static function handle_notification( string $method, array $params ): WP_REST_Response {
        // Accept known notifications silently.
        return new WP_REST_Response( null, 202 );
    }

    /* ── Logging ──────────────────────────────────────────── */

    /**
     * Handle logging/setLevel — stores the requested log level in the session.
     */
    private static function handle_set_log_level( array $params, WP_REST_Request $request ): \stdClass|WP_Error {
        $valid_levels = [ 'debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency' ];
        $level = is_string( $params['level'] ?? null ) ? $params['level'] : '';
        if ( ! in_array( $level, $valid_levels, true ) ) {
            return new WP_Error( 'invalid_params', "Invalid log level: {$level}", [ 'code' => -32602 ] );
        }

        $session_id = $request->get_header( 'Mcp-Session-Id' );
        if ( $session_id ) {
            $session = get_transient( self::SESSION_PREFIX . $session_id );
            if ( $session ) {
                $session['log_level'] = $level;
                set_transient( self::SESSION_PREFIX . $session_id, $session, HOUR_IN_SECONDS );
            }
        }

        return (object) [];
    }

    /* ── Notification queue ───────────────────────────────── */

    /**
     * Queue a log notification to be delivered with the next response.
     */
    public static function queue_notification( string $level, string $data, string $logger = 'cowboy-mcp' ): void {
        self::$notification_queue[] = [
            'jsonrpc' => '2.0',
            'method'  => 'notifications/message',
            'params'  => compact( 'level', 'logger', 'data' ),
        ];
    }

    /**
     * Flush and return all queued notifications.
     */
    private static function flush_notifications(): array {
        $q = self::$notification_queue;
        self::$notification_queue = [];
        return $q;
    }

    /* ── SSE delivery ─────────────────────────────────────── */

    /**
     * Intercept MCP responses with pending notifications and deliver as SSE.
     */
    public static function maybe_serve_sse( $served, $result, $request, $server ): bool {
        if ( $served || empty( self::$notification_queue ) ) {
            return $served;
        }
        if ( $request->get_route() !== '/cowboy-mcp/v1/endpoint' || $request->get_method() !== 'POST' ) {
            return $served;
        }

        // Only use SSE when the client explicitly accepts it.
        // Per MCP Streamable HTTP spec, clients send Accept: application/json, text/event-stream.
        // Plain HTTP/JSON clients (curl, non-MCP) omit text/event-stream.
        $accept = $request->get_header( 'accept' ) ?? '';
        if ( stripos( $accept, 'text/event-stream' ) === false ) {
            self::flush_notifications(); // Discard — can't deliver inline with JSON.
            return $served;
        }

        $notifications = self::flush_notifications();
        $response_data = $result->get_data();

        header( 'Content-Type: text/event-stream' );
        header( 'Cache-Control: no-store, no-cache' );

        foreach ( $notifications as $n ) {
            $encoded = wp_json_encode( $n );
            if ( $encoded !== false ) {
                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
                echo "event: message\ndata: {$encoded}\n\n";
            }
        }

        $encoded = wp_json_encode( $response_data );
        if ( $encoded === false ) {
            // Encoding failed (non-UTF-8 data, etc.) — send a JSON-RPC error instead.
            $fallback = wp_json_encode( [
                'jsonrpc' => '2.0',
                'id'      => $response_data['id'] ?? null,
                'error'   => [ 'code' => -32603, 'message' => 'Response encoding failed.' ],
            ] );
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo "event: message\ndata: {$fallback}\n\n";
        } else {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
            echo "event: message\ndata: {$encoded}\n\n";
        }

        flush();
        return true;
    }

    /* ── Session helpers ──────────────────────────────────── */

    private static function create_session(): string {
        $id = bin2hex( random_bytes( 16 ) );
        set_transient( self::SESSION_PREFIX . $id, [
            'created' => time(),
            'key_id'  => Cowboy_MCP_Auth::$current_key_context['key_id'] ?? null,
            'client'  => Cowboy_MCP_Auth::$last_client_info,
        ], HOUR_IN_SECONDS );
        return $id;
    }

    /* ── Instruction builder ──────────────────────────────── */

    private static function build_instructions(): string {
        global $wpdb;

        $name   = get_bloginfo( 'name' );
        $url    = home_url();
        $host   = wp_parse_url( $url, PHP_URL_HOST );
        $theme  = wp_get_theme()->get( 'Name' );
        $ver    = get_bloginfo( 'version' );
        $prefix = $wpdb->prefix;

        $settings  = Cowboy_MCP_Tools::get_settings();
        $safe_mode = ! empty( $settings['safe_mode'] ) ? 'ON' : 'OFF';

        $text = "You are connected to the WordPress site \"{$name}\" at {$url} (domain: {$host}).\n"
            . "WordPress {$ver}, theme \"{$theme}\", table prefix \"{$prefix}\".\n"
            . "\n"
            . "IMPORTANT: Read the wordpress://tools/catalog resource first — it lists every available tool with a one-line description, grouped by category. Find the tool you need there, then call cowboy_run directly; use cowboy_discover only to search by keyword or to fetch a tool's full inputSchema.\n"
            . "\n"
            . "Safety: Safe mode is {$safe_mode}. When ON, destructive tools require confirm: true. All non-read-only tools support dry_run: true to preview changes without executing. Never write into wp-content/mu-plugins/ (refused unless Power mode is on): must-use plugins cannot be paused by recovery mode, so a fatal there locks out wp-admin and this endpoint. Ship code as a regular plugin under plugins/ and activate it with wp_activate_plugin.\n"
            . "\n"
            . "Beyond tools, use resources/list for read-only site data (site info, theme, database schema, post types, taxonomies, etc.), resources/templates/list for parameterized lookups like wordpress://posts/{id}, and prompts/list for guided workflows (site audit, SEO optimization, content migration, troubleshooting, security hardening, performance optimization).\n"
            . "\n"
            . "Conventions: Database table names start with the table prefix \"{$prefix}\" (e.g. {$prefix}posts). Plugin file paths use folder/file.php format (e.g. woocommerce/woocommerce.php). File operations are relative to wp-content/. Post statuses: publish, draft, pending, private, trash, future.\n"
            . "\n"
            . "Always confirm destructive actions with the user before executing them.";

        $languages_line = self::languages_line();
        if ( $languages_line ) {
            $text .= "\n\n" . $languages_line;
        }

        $scope_line = Cowboy_MCP_Security::scope_description();
        if ( $scope_line ) {
            $text .= "\n\n" . $scope_line;
        }

        // Append tool catalog so the model knows what's available.
        $catalog = Cowboy_MCP_Tools::get_gateway_catalog();
        if ( ! empty( $catalog ) ) {
            $total = array_sum( array_column( $catalog, 'count' ) );
            $lines = [];
            foreach ( $catalog as $cat => $info ) {
                $label   = str_replace( '_', '/', $cat );
                $lines[] = "- {$label} ({$info['count']} tools): {$info['description']}";
            }
            $text .= "\n\nThis site exposes {$total} tools via 2 gateway meta-tools. Categories:\n"
                . implode( "\n", $lines ) . "\n\n"
                . "Workflow: read wordpress://tools/catalog to find a tool by name, then cowboy_run to execute it; use cowboy_discover to search by keyword or to get a tool's full inputSchema.";
        }

        return $text;
    }

    /** On a multilingual site: its languages, and which of the tools this connection has to use for them. */
    private static function languages_line(): string {
        $site = Cowboy_MCP_Polylang::site();
        if ( ! $site ) {
            return '';
        }
        $uses = array_filter( [
            'wp_i18n_untranslated'       => 'find missing translations with wp_i18n_untranslated',
            'wp_i18n_create_translation' => 'create translations with wp_i18n_create_translation (not wp_create_post)',
            'wp_i18n_set_language'       => 'correct a language with wp_i18n_set_language',
        ], [ 'Cowboy_MCP_Tools', 'tool_permitted' ], ARRAY_FILTER_USE_KEY );
        return "Multilingual site ({$site['plugin']}: " . implode( ', ', $site['languages'] ) . "; default {$site['default']})" . ( $uses ? ': ' . implode( ', ', $uses ) : '' ) . '.';
    }

    /* ── JSON-RPC error helper ────────────────────────────── */

    private static function jsonrpc_error( $id, int $code, string $message, int $status = 200 ): WP_REST_Response {
        return new WP_REST_Response( [
            'jsonrpc' => '2.0',
            'id'      => $id,
            'error'   => compact( 'code', 'message' ),
        ], $status );
    }

    /**
     * Core rejects an unparsable JSON body (rest_invalid_json) before the permission
     * check and our handler run. For the MCP endpoint, clear that error so auth still
     * applies and handle_post() answers with a JSON-RPC -32700 instead.
     */
    public static function let_handler_parse( $response, $handler, $request ) {
        if ( is_wp_error( $response ) && 'rest_invalid_json' === $response->get_error_code()
            && $request instanceof WP_REST_Request
            && 0 === strpos( $request->get_route(), '/' . self::NS . '/endpoint' ) ) {
            return null;
        }
        return $response;
    }
}
