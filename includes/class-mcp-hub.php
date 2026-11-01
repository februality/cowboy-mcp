<?php
/**
 * Cowboy MCP – Cowboy Hub identity, switches and trust window.
 *
 * The only place that decides what counts as the Hub. The patterns are fixed;
 * no filter, option or constant widens them.
 */

defined( 'ABSPATH' ) || exit;

class Cowboy_MCP_Hub {

    private const CLIENT_PATTERN = '#\Ahttps://hub\.cowboymcp\.com/cimd/[a-z2-7]{12}\.json\z#';
    private const REDIRECT_URI   = 'https://hub.cowboymcp.com/connect/callback';
    private const REQUEST_WORDS  = [ 'full', 'power_mode', 'manage_settings' ];
    private const NAME_MAX       = 60;

    /** Unix time the Hub door closes: 2028-10-31 00:00:00 UTC. Reset at each release. */
    const HUB_TRUST_UNTIL = 1856563200;

    public static function is_hub_client( string $client_id ): bool {
        return 1 === preg_match( self::CLIENT_PATTERN, $client_id );
    }

    public static function is_hub_redirect( string $uri ): bool {
        return self::REDIRECT_URI === $uri;
    }

    /** A stored OAuth client row is the Hub's only by its CIMD address, never by its name. */
    public static function is_hub_row( array $row ): bool {
        return isset( $row['cimd_url'] ) && is_string( $row['cimd_url'] ) && self::is_hub_client( $row['cimd_url'] );
    }

    /** The master Enabled switch, read the way the MCP gate reads it: absent or unreadable means off. */
    public static function master_on(): bool {
        $s = get_option( 'cowboy_mcp_settings', [] );
        return is_array( $s ) && ! empty( $s['enabled'] );
    }

    /** The Hub switch alone, whatever the master switch says: absent means on. */
    public static function switch_on(): bool {
        $s = get_option( 'cowboy_mcp_settings', [] );
        return ! is_array( $s ) || ! array_key_exists( 'hub_connections', $s ) || (bool) $s['hub_connections'];
    }

    /** Master switch on and the Hub switch not turned off. */
    public static function connections_on(): bool {
        return self::master_on() && self::switch_on();
    }

    public static function trust_active(): bool {
        return self::trust_active_at( time() );
    }

    /** The trust window against a given time, so tests can check both sides of it. */
    public static function trust_active_at( int $now ): bool {
        return $now < self::HUB_TRUST_UNTIL;
    }

    /**
     * A site in a subdirectory shares its origin with its neighbours, and OAuth here works
     * from the origin alone. Read raw: language plugins filter home_url() per request.
     */
    public static function at_domain_root(): bool {
        return '' === untrailingslashit( (string) wp_parse_url( (string) get_option( 'home' ), PHP_URL_PATH ) );
    }

    public static function hub_open(): bool {
        return self::connections_on() && self::trust_active() && self::at_domain_root();
    }

    /** Ends every Hub connection, rows and tokens. Nothing dormant is left to come back. */
    public static function revoke_all(): int {
        $revoked = 0;
        foreach ( get_option( Cowboy_MCP_OAuth::CLIENTS_OPTION, [] ) as $row_key => $row ) {
            if ( is_array( $row ) && self::is_hub_row( $row ) && Cowboy_MCP_OAuth::revoke_connection( (string) $row_key ) ) {
                $revoked++;
            }
        }
        return $revoked;
    }

    /** The authorize parameter hub_request: the words this build knows, deduped, in a fixed order. */
    public static function parse_request( string $raw ): array {
        return array_values( array_intersect( self::REQUEST_WORDS, preg_split( '/\s+/', $raw, -1, PREG_SPLIT_NO_EMPTY ) ?: [] ) );
    }

    /**
     * A workspace name is hostile text from a document its workspace controls. Reduced to one
     * short plain line: no tags, no entities or invisible characters for a browser to bring
     * back, nothing that can pass for a line of the site's own text.
     */
    public static function workspace_name( string $name ): string {
        $name = sanitize_text_field( html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        $name = (string) preg_replace( '/(?:&#?\w+;|[\p{C}\p{Zl}\p{Zp}\s])+/u', ' ', $name );
        $name = trim( mb_substr( $name, 0, self::NAME_MAX ) );
        return '' === $name ? __( '(no name)', 'cowboy-mcp' ) : $name;
    }

    /**
     * An admin's tick on the consent screen. Site-wide, so it goes in the audit log with who
     * approved it, and the row goes in first: a change that cannot be logged is not made.
     */
    public static function turn_on_power_mode( array $row ): bool {
        $settings = get_option( 'cowboy_mcp_settings', [] );
        if ( ! is_array( $settings ) || ! empty( $settings['power_mode'] ) ) {
            return false;
        }
        $log_id = Cowboy_MCP_Auth::log( 'settings_changed', [
            'key_id'    => 'admin',
            'key_label' => (string) ( $row['client_name'] ?? '' ),
            'tool'      => 'hub_consent',
            'args'      => [
                'changed'      => [ 'power_mode' => [ 'from' => false, 'to' => true ] ],
                'hub_approval' => [ 'approved_by' => wp_get_current_user()->user_login, 'approved_at' => gmdate( 'c' ) ],
                'cimd_url'     => (string) ( $row['cimd_url'] ?? '' ),
            ],
        ] );
        if ( null === $log_id ) {
            return false;
        }
        $settings['power_mode'] = true;
        $done = update_option( 'cowboy_mcp_settings', $settings );
        Cowboy_MCP_Audit_Log::set_result( $log_id, $done ? 'success' : 'error' );
        return $done;
    }

    /**
     * Tell the site's admin_email about a Hub Approve. $access is the row's mode: full,
     * read_only or custom. Plain text, and nothing from the workspace in the subject or
     * headers. A mail failure must never stop the Approve.
     */
    public static function notify_admin( array $row, string $access ): void {
        try {
            $site = sanitize_text_field( wp_specialchars_decode( (string) get_option( 'blogname' ), ENT_QUOTES ) );
            switch ( $access ) {
                case 'full':
                    $level = __( 'Full access', 'cowboy-mcp' );
                    break;
                case 'custom':
                    /* translators: %d: number of tools the connection may use */
                    $level = sprintf( __( 'Custom (%d tools)', 'cowboy-mcp' ), count( (array) ( $row['tool_scope']['allowed_tools'] ?? [] ) ) );
                    break;
                default:
                    $level = __( 'Read only', 'cowboy-mcp' );
            }
            $settings = get_option( 'cowboy_mcp_settings', [] );
            $message  = implode( "\n", [
                /* translators: %s: site name */
                sprintf( __( 'A Cowboy Hub workspace now has access to %s.', 'cowboy-mcp' ), $site ),
                '',
                /* translators: %s: workspace name, chosen by the workspace */
                sprintf( __( 'Workspace: "%s"', 'cowboy-mcp' ), self::workspace_name( (string) ( $row['client_name'] ?? '' ) ) ),
                /* translators: %s: access level */
                sprintf( __( 'Access: %s', 'cowboy-mcp' ), $level ),
                /* translators: %s: Yes or No */
                sprintf( __( 'Can manage Cowboy MCP settings: %s', 'cowboy-mcp' ), empty( $row['manage_settings'] ) ? __( 'No', 'cowboy-mcp' ) : __( 'Yes', 'cowboy-mcp' ) ),
                /* translators: %s: On or Off */
                sprintf( __( 'Power mode on this site: %s', 'cowboy-mcp' ), empty( $settings['power_mode'] ) ? __( 'Off', 'cowboy-mcp' ) : __( 'On', 'cowboy-mcp' ) ),
                /* translators: %s: WordPress username */
                sprintf( __( 'Approved by: %s', 'cowboy-mcp' ), wp_get_current_user()->user_login ),
                /* translators: %s: date and time */
                sprintf( __( 'Time: %s', 'cowboy-mcp' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) . ' T' ) ),
                '',
                __( 'The workspace chose its own name. Cowboy Hub has not checked it.', 'cowboy-mcp' ),
                __( 'To remove this access, open this page and click Revoke:', 'cowboy-mcp' ),
                admin_url( 'options-general.php?page=cowboy-mcp' ),
            ] );
            /* translators: %s: site name */
            $sent = wp_mail( (string) get_option( 'admin_email' ), sprintf( __( 'Cowboy Hub connected to %s', 'cowboy-mcp' ), $site ), $message );
        } catch ( \Throwable $e ) {
            $sent = false;
        }
        if ( ! $sent ) {
            Cowboy_MCP_Auth::log( 'hub_email_failed', [ 'tool' => 'hub_consent', 'result_status' => 'error' ] );
        }
    }
}
