<?php
/**
 * Cowboy MCP – Client bundles: per-site plugin packages that AI apps install by URL.
 *
 * Kimi Code (desktop 1.4.2 and CLI 2.7.2, agent core 2.7.2) installs a plugin from any http(s) zip URL
 * (Settings → Plugins → Install custom plugin, or `/plugins install <url>`), and its plugin page has the
 * only working desktop OAuth path (Connect → openExternal). The zip holds kimi.plugin.json naming this
 * site's MCP endpoint with `auth: "oauth"` — nothing secret: no key, token or user data, ever.
 * Live-verified 2026-11-20 (spec docs/superpowers/specs/2026-11-20-kimi-desktop-plugin-design.md).
 */

defined( 'ABSPATH' ) || exit;

class Cowboy_MCP_Client_Bundles {

    /** Kimi's plugin-name rule (agent core 2.7.2 manifest parser). */
    const KIMI_NAME_PATTERN = '/^[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*(?:@[A-Za-z0-9_-]+)?$/';

    /** The public download route (no .zip suffix: many nginx configs serve *.zip statically and never reach PHP). */
    const ROUTE = '/clients/kimi-code-plugin';

    /** The zip bytes of this request, kept off the REST response data (core filters such as _fields expect an array). */
    private static ?string $pending_zip = null;

    public static function init(): void {
        add_action( 'rest_api_init', [ __CLASS__, 'register_routes' ] );
        add_filter( 'rest_pre_serve_request', [ __CLASS__, 'maybe_serve_binary' ], 10, 4 );
    }

    public static function register_routes(): void {
        // Public on purpose: the zip holds only what /.well-known/oauth-protected-resource already publishes.
        register_rest_route( Cowboy_MCP_Transport::NS, self::ROUTE, [
            'methods'             => 'GET',
            'callback'            => [ __CLASS__, 'serve_kimi_zip' ],
            'permission_callback' => '__return_true',
        ] );
    }

    /** The link the panels show (rest_url() also covers plain-permalink sites: ?rest_route=). */
    public static function kimi_plugin_url(): string {
        return rest_url( Cowboy_MCP_Transport::NS . self::ROUTE );
    }

    public static function serve_kimi_zip( WP_REST_Request $request ): WP_REST_Response|WP_Error {
        $settings = Cowboy_MCP_Tools::get_settings();
        if ( empty( $settings['enabled'] ) ) {
            return new WP_Error( 'mcp_disabled', 'MCP server is disabled.', [ 'status' => 503 ] );
        }
        self::$pending_zip = self::kimi_zip();
        $response          = new WP_REST_Response( [], 200 );
        $response->header( 'Content-Type', 'application/zip' );
        $response->header( 'Content-Disposition', 'attachment; filename="' . self::kimi_plugin_name() . '.zip"' );
        return $response;
    }

    /**
     * Send the zip bytes as they are: WordPress would JSON-encode the response body. Anything other
     * plugins already printed is discarded first, so the download stays a valid zip.
     */
    public static function maybe_serve_binary( $served, $result, $request, $server ): bool {
        if ( $served || null === self::$pending_zip || ! $result instanceof WP_REST_Response || $result->is_error()
            || [ __CLASS__, 'serve_kimi_zip' ] !== ( $result->get_matched_handler()['callback'] ?? null ) ) {
            return (bool) $served;
        }
        $bytes             = self::$pending_zip;
        self::$pending_zip = null;
        // Bounded like core's wp_ob_end_flush_all(): a buffer opened without the removable flag would never close.
        for ( $level = ob_get_level(); $level > 0; $level-- ) {
            $status = ob_get_status();
            if ( empty( $status ) || ! ( (int) ( $status['flags'] ?? 0 ) & PHP_OUTPUT_HANDLER_REMOVABLE ) || ! ob_end_clean() ) {
                break;
            }
        }
        if ( ! headers_sent() ) {
            status_header( $result->get_status() );
            foreach ( $result->get_headers() as $name => $value ) {
                header( $name . ': ' . $value );
            }
            header( 'Content-Length: ' . strlen( $bytes ) );
        }
        echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary zip body, not HTML.
        return true;
    }

    /**
     * The Kimi plugin's name: cowboy-<server name>, plus -<port> for a non-default port, so several
     * localhost:<port> sites never share one plugin name in Kimi. Long names keep 55 chars + an md5 tail.
     */
    public static function kimi_plugin_name(): string {
        $name = 'cowboy-' . self::kimi_server_name();
        $port = wp_parse_url( home_url(), PHP_URL_PORT );
        if ( $port && ! in_array( (int) $port, [ 80, 443 ], true ) ) {
            $name .= '-' . (int) $port;
        }
        $clean = trim( (string) preg_replace( '/-+/', '-', (string) preg_replace( '/[^A-Za-z0-9_-]/', '-', $name ) ), '-' );
        if ( strlen( $clean ) > 64 ) {
            $clean = rtrim( substr( $clean, 0, 55 ), '-_' ) . '-' . substr( md5( $clean ), 0, 8 );
        }
        return ( '' !== $clean && 'cowboy' !== $clean && preg_match( self::KIMI_NAME_PATTERN, $clean ) ) ? $clean : 'cowboy-site';
    }

    /** The MCP server's name inside the plugin: the same name the other panels use. */
    public static function kimi_server_name(): string {
        return Cowboy_MCP_Admin_Connections::server_name();
    }

    /** The endpoint the Connections panels show. */
    public static function endpoint_url(): string {
        return class_exists( 'Cowboy_MCP_OAuth' ) ? Cowboy_MCP_OAuth::resource_url() : rest_url( 'cowboy-mcp/v1/endpoint' );
    }

    /** The name Kimi lists the plugin under (Settings → Plugins, `/plugins install` output): interface.displayName. */
    public static function kimi_display_name(): string {
        $blog = self::clean_text( (string) get_bloginfo( 'name' ) );
        return ( '' !== $blog ? $blog : Cowboy_MCP_Admin_Connections::site_label() ) . ' (Cowboy MCP)';
    }

    /** kimi.plugin.json. English on purpose (app-facing, like tool descriptions). Key order is part of the contract. */
    public static function kimi_manifest(): array {
        $label  = Cowboy_MCP_Admin_Connections::site_label();
        $blog   = self::clean_text( (string) get_bloginfo( 'name' ) );
        $server = self::kimi_server_name();
        return [
            'name'        => self::kimi_plugin_name(),
            'version'     => COWBOY_MCP_VERSION,
            'description' => '' !== $blog
                ? sprintf( 'Connects Kimi Code to %1$s (%2$s) through Cowboy MCP.', $blog, $label )
                : sprintf( 'Connects Kimi Code to %s through Cowboy MCP.', $label ),
            'homepage'    => home_url(),
            'mcpServers'  => [
                $server => [
                    'url'  => self::endpoint_url(),
                    'auth' => 'oauth',
                ],
            ],
            'interface'   => [
                'displayName'   => self::kimi_display_name(),
                'developerName' => 'Cowboy MCP',
                'websiteURL'    => home_url(),
                'mcpOverrides'  => [
                    $server => [
                        'displayName' => $label,
                        'iconUrl'     => COWBOY_MCP_URL . 'admin/images/icon-128.png',
                    ],
                ],
            ],
        ];
    }

    /** The plugin zip: one folder holding kimi.plugin.json. */
    public static function kimi_zip(): string {
        $name = self::kimi_plugin_name();
        $json = (string) wp_json_encode( self::kimi_manifest(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
        return self::stored_zip( [ $name . '/' => '', $name . '/kimi.plugin.json' => $json ] );
    }

    /**
     * A minimal stored (uncompressed) zip, no ZipArchive needed. $entries = ordered [ path => contents ];
     * a path ending in "/" is a folder. Fixed 1980-01-01 timestamps keep the bytes deterministic.
     */
    public static function stored_zip( array $entries ): string {
        $data    = '';
        $central = '';
        $count   = 0;
        foreach ( $entries as $path => $contents ) {
            $path     = (string) $path;
            $contents = (string) $contents;
            $is_dir   = str_ends_with( $path, '/' );
            $crc      = $is_dir ? 0 : crc32( $contents );
            $size     = strlen( $contents );
            $offset   = strlen( $data );
            // Local file header: sig, version needed, flags, method (0 = stored), time, date, crc, sizes, name length, extra length.
            $data    .= pack( 'VvvvvvVVVvv', 0x04034b50, 10, 0, 0, 0, 0x0021, $crc, $size, $size, strlen( $path ), 0 ) . $path . $contents;
            // Central directory record: + version made by, comment length, disk, internal attrs, external attrs, local header offset.
            $central .= pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 10, 0, 0, 0, 0x0021, $crc, $size, $size, strlen( $path ), 0, 0, 0, 0, $is_dir ? 0x10 : 0, $offset ) . $path;
            ++$count;
        }
        // End of central directory: sig, disk, cd disk, entries on disk, entries, cd size, cd offset, comment length.
        return $data . $central . pack( 'VvvvvVVv', 0x06054b50, 0, 0, $count, $count, strlen( $central ), strlen( $data ), 0 );
    }

    /** Site-provided text for the manifest: no tags, no control characters, trimmed, at most 80 characters. */
    private static function clean_text( string $text ): string {
        // blogname is stored escaped (sanitize_option() → esc_html(), wp_encode_emoji()): strip tags first, then decode, so
        // "Joe&#039;s" reads "Joe's" and a literal "&lt;3" stays "<3" instead of being stripped.
        $text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        $text = (string) preg_replace( '/\p{Cc}+/u', '', $text );
        return trim( mb_substr( trim( $text ), 0, 80 ) );
    }
}
