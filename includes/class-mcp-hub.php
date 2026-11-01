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

    /** Master switch on and the Hub switch not turned off (absent means on). */
    public static function connections_on(): bool {
        if ( ! self::master_on() ) {
            return false;
        }
        $s = get_option( 'cowboy_mcp_settings', [] );
        return ! is_array( $s ) || ! array_key_exists( 'hub_connections', $s ) || (bool) $s['hub_connections'];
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
}
