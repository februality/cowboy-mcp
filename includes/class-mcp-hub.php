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
    private const NAME_PREFIX    = 'Cowboy Hub: ';

    /** Refusals of the settings tools. Plain English, not translated: the Hub reads them, as MCP clients do. */
    const SETTINGS_REFUSED = 'This connection may not manage Cowboy MCP settings. An administrator can allow it on the consent screen or under Connected apps › Edit access.';
    const RAISE_REFUSED    = "Raising access or turning on Power mode needs an administrator's approval on the site.";
    const TIGHTEN_ONLY     = 'A read-only or custom connection may only tighten these settings.';

    /** Unix time the Hub door closes: 2028-10-31 00:00:00 UTC. Reset at each release. */
    const HUB_TRUST_UNTIL = 1856563200;

    public static function init(): void {
        add_action( 'update_option_cowboy_mcp_settings', static function ( $old, $value ) {
            self::settings_written( $old, $value );
        }, 10, 2 );
        // update_option() lands here when the settings row is missing.
        add_action( 'add_option_cowboy_mcp_settings', static function ( $option, $value ) {
            self::settings_written( null, $value );
        }, 10, 2 );
    }

    /**
     * Off is a kill, unlike the master switch's pause, however the setting got written.
     * Only a change from on to off counts; with no previous value there is no change.
     */
    private static function settings_written( $old, $new ): void {
        if ( null !== $old && self::switch_reads_on( $old ) && ! self::switch_reads_on( $new ) ) {
            self::revoke_all();
        }
    }

    public static function is_hub_client( string $client_id ): bool {
        return 1 === preg_match( self::CLIENT_PATTERN, $client_id );
    }

    public static function is_hub_redirect( string $uri ): bool {
        return self::REDIRECT_URI === $uri;
    }

    /**
     * A stored row's CIMD address. Rows written before 1.7.6 have no `cimd_url`: they sit under
     * the URL itself, so one counts only with the `cimd` mark, its client_id as its key, and
     * that id exactly the Hub's.
     */
    public static function row_url( array $row, string $row_key ): ?string {
        if ( array_key_exists( 'cimd_url', $row ) ) {
            return is_string( $row['cimd_url'] ) ? $row['cimd_url'] : null;
        }
        return ! empty( $row['cimd'] ) && ( $row['client_id'] ?? null ) === $row_key && self::is_hub_client( $row_key ) ? $row_key : null;
    }

    /** A stored OAuth client row is the Hub's only by its CIMD address, never by its name. */
    public static function is_hub_row( array $row, string $row_key ): bool {
        $url = self::row_url( $row, $row_key );
        return null !== $url && self::is_hub_client( $url );
    }

    /** The master Enabled switch, read the way the MCP gate reads it: absent or unreadable means off. */
    public static function master_on(): bool {
        $s = get_option( 'cowboy_mcp_settings', [] );
        return is_array( $s ) && ! empty( $s['enabled'] );
    }

    /** The Hub switch alone, whatever the master switch says: absent means on. */
    public static function switch_on(): bool {
        return self::switch_reads_on( get_option( 'cowboy_mcp_settings', [] ) );
    }

    private static function switch_reads_on( $settings ): bool {
        return ! is_array( $settings ) || ! array_key_exists( 'hub_connections', $settings ) || (bool) $settings['hub_connections'];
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
            if ( is_array( $row ) && self::is_hub_row( $row, (string) $row_key ) && Cowboy_MCP_OAuth::revoke_connection( (string) $row_key ) ) {
                $revoked++;
            }
        }
        return $revoked;
    }

    /** Whether setting a settings tool key to this value tightens the site. Anything unknown or of the wrong type does not. */
    public static function is_tightening( string $key, $to ): bool {
        return match ( $key ) {
            'safe_mode', 'undo_journal', 'dry_run_default' => true === $to,
            'power_mode'   => false === $to,
            'access_level' => 'read_only' === $to,
            default        => false,
        };
    }

    /** The authorize parameter hub_request: the words this build knows, deduped, in a fixed order. */
    public static function parse_request( string $raw ): array {
        return array_values( array_intersect( self::REQUEST_WORDS, preg_split( '/\s+/', $raw, -1, PREG_SPLIT_NO_EMPTY ) ?: [] ) );
    }

    /**
     * A workspace name is hostile text from a document its workspace controls. Reduced to one
     * short plain line: no tags, no entities or invisible characters for a browser to bring
     * back, nothing that can pass for a line of the site's own text. The prefix the Hub's
     * document adds is not part of the name, so it is neither shown nor counted.
     */
    public static function workspace_name( string $name ): string {
        $name = self::plain_name( $name );
        $name = str_starts_with( $name, self::NAME_PREFIX ) ? substr( $name, strlen( self::NAME_PREFIX ) ) : $name;
        $name = trim( mb_substr( $name, 0, self::NAME_MAX ) );
        return '' === $name ? __( '(no name)', 'cowboy-mcp' ) : $name;
    }

    /** The name a connection row keeps: the capped workspace name, under the prefix if the document sent one. */
    public static function row_name( string $name ): string {
        return ( str_starts_with( self::plain_name( $name ), self::NAME_PREFIX ) ? self::NAME_PREFIX : '' ) . self::workspace_name( $name );
    }

    private static function plain_name( string $name ): string {
        $name = sanitize_text_field( html_entity_decode( $name, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
        return trim( (string) preg_replace( '/(?:&#?\w+;|[\p{C}\p{Zl}\p{Zp}\s])+/u', ' ', $name ) );
    }

    /**
     * An admin's tick on the consent screen, so true means an admin approved Power mode here.
     * Already on, nothing changes and no row claims it did, but the approval is still logged:
     * this is how Review on site settles a failed revert. An approval that cannot be logged
     * does not count.
     */
    public static function approve_power_mode( array $row ): bool {
        $settings = get_option( 'cowboy_mcp_settings', [] );
        if ( ! is_array( $settings ) ) {
            return false;
        }
        if ( empty( $settings['power_mode'] ) ) {
            return self::turn_on_power_mode( $row );
        }
        return null !== Cowboy_MCP_Auth::log( 'hub_power_approved', [
            'key_id'        => 'admin',
            'key_label'     => (string) ( $row['client_name'] ?? '' ),
            'tool'          => 'hub_consent',
            'args'          => [
                'hub_approval' => [ 'approved_by' => wp_get_current_user()->user_login, 'approved_at' => gmdate( 'c' ) ],
                'cimd_url'     => (string) ( $row['cimd_url'] ?? '' ),
            ],
            'result_status' => 'success',
        ] );
    }

    /** Site-wide, so it goes in the audit log, and the row goes in first: a change that cannot be logged is not made. */
    private static function turn_on_power_mode( array $row ): bool {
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
