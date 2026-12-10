<?php
defined( 'ABSPATH' ) || exit;

/**
 * The guardrails by the tools' names, with undo_journal for the stored undo_enabled.
 * access_level is the calling connection's, and is left out when it has no row.
 */
function cowboy_mcp_guardrails(): array {
    $settings = Cowboy_MCP_Tools::get_settings();
    $out      = [
        'safe_mode'       => ! empty( $settings['safe_mode'] ),
        'power_mode'      => ! empty( $settings['power_mode'] ),
        'undo_journal'    => ! empty( $settings['undo_enabled'] ?? true ),
        'dry_run_default' => ! empty( $settings['dry_run_default'] ),
        // Reported only: cowboy_mcp_settings_check_args() refuses it, so only wp-admin sets it.
        'mask_personal_data' => Cowboy_MCP_Privacy::enabled(),
    ];
    $level = Cowboy_MCP_Security::access_level();
    if ( null !== $level ) {
        $out['access_level'] = $level;
    }
    return $out;
}

/**
 * Judge a wp_update_mcp_settings request as a whole, before the dry-run intercept and again
 * in the handler. One key that may not change refuses all of them. Each refusal names a
 * JSON-RPC code, so nothing is written, not even an audit row.
 */
function cowboy_mcp_settings_check_args( array $args ): array|WP_Error {
    $settings = [ 'safe_mode', 'power_mode', 'undo_journal', 'dry_run_default', 'access_level' ];
    $refuse   = static fn( string $message ) => new WP_Error( 'settings_refused', $message, [ 'code' => -32603 ] );

    $unknown = array_diff( array_keys( $args ), $settings, [ 'hub_approval', 'dry_run' ] );
    if ( $unknown ) {
        return $refuse( 'Unknown setting: ' . implode( ', ', $unknown ) . '.' );
    }
    if ( array_key_exists( 'dry_run', $args ) && ! is_bool( $args['dry_run'] ) ) {
        return $refuse( 'dry_run must be true or false.' );
    }
    if ( array_key_exists( 'hub_approval', $args ) ) {
        if ( ! is_array( $args['hub_approval'] ) ) {
            return $refuse( 'hub_approval must be an object.' );
        }
        $approval = [];
        foreach ( [ 'ticket_id', 'requested_by', 'approved_by', 'approved_at' ] as $field ) {
            $value              = $args['hub_approval'][ $field ] ?? null;
            $approval[ $field ] = is_string( $value ) ? sanitize_text_field( $value ) : null;
        }
        $args['hub_approval'] = $approval;
    }

    $given = array_intersect_key( $args, array_flip( $settings ) );
    if ( ! $given ) {
        return $refuse( 'Give at least one setting to change.' );
    }
    foreach ( $given as $key => $value ) {
        if ( 'access_level' === $key ) {
            if ( 'full' !== $value && 'read_only' !== $value ) {
                return $refuse( 'access_level must be read_only.' );
            }
        } elseif ( ! is_bool( $value ) ) {
            return $refuse( "{$key} must be true or false." );
        }
    }

    // Whatever hub_approval says: a ticket is only something the Hub claims happened.
    if ( true === ( $given['power_mode'] ?? null ) || 'full' === ( $given['access_level'] ?? null ) ) {
        return $refuse( Cowboy_MCP_Hub::RAISE_REFUSED );
    }
    if ( 'full' !== Cowboy_MCP_Security::access_level() ) {
        foreach ( $given as $key => $value ) {
            if ( ! Cowboy_MCP_Hub::is_tightening( $key, $value ) ) {
                return $refuse( Cowboy_MCP_Hub::TIGHTEN_ONLY );
            }
        }
    }
    return $args;
}

/** What a checked request would change. Named keys only, compared with the live values. */
function cowboy_mcp_settings_plan( array $args ): array {
    $now     = cowboy_mcp_guardrails();
    $changed = [];
    $same    = [];
    foreach ( [ 'safe_mode', 'power_mode', 'undo_journal', 'dry_run_default', 'access_level' ] as $key ) {
        if ( ! array_key_exists( $key, $args ) ) {
            continue;
        }
        if ( ( $now[ $key ] ?? null ) === $args[ $key ] ) {
            $same[] = $key;
        } else {
            $changed[ $key ] = [ 'from' => $now[ $key ] ?? null, 'to' => $args[ $key ] ];
        }
    }
    return [ 'changed' => $changed ?: (object) [], 'unchanged' => $same, 'settings' => $now ];
}

return [
    'tools' => [
        Cowboy_MCP_Tools::tool( 'wp_get_mcp_settings', "[Settings] Read this site's Cowboy MCP guardrails: Safe mode, Power mode, the undo journal, the dry-run default, Mask personal details (mask_personal_data, changed only in wp-admin) and this connection's own access level.", [], [
            'title'           => 'Get Cowboy MCP Settings',
            'readOnlyHint'    => true,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ]),

        Cowboy_MCP_Tools::tool( 'wp_update_mcp_settings', "[Settings] Change this site's Cowboy MCP guardrails or lower this connection's own access. Turning on Power mode or raising access needs an administrator's approval on the site. A read-only or custom connection may only tighten.", [
            'safe_mode'       => [ 'type' => 'boolean', 'description' => 'Turn Safe mode on or off' ],
            'power_mode'      => [ 'type' => 'boolean', 'description' => 'false turns Power mode off' ],
            'undo_journal'    => [ 'type' => 'boolean', 'description' => 'Turn the undo journal on or off' ],
            'dry_run_default' => [ 'type' => 'boolean', 'description' => 'Turn the dry-run default on or off' ],
            'access_level'    => [ 'type' => 'string', 'description' => "read_only lowers this connection's own access", 'enum' => [ 'read_only' ] ],
            'hub_approval'    => [ 'type' => 'object', 'description' => 'The approval behind this change, kept in the audit log: ticket_id, requested_by, approved_by, approved_at' ],
        ], [
            'title'           => 'Update Cowboy MCP Settings',
            'readOnlyHint'    => false,
            'destructiveHint' => false,
            'idempotentHint'  => true,
            'openWorldHint'   => false,
        ]),
    ],
    'handlers' => [
        'wp_get_mcp_settings' => function ( array $a = [] ): array {
            return cowboy_mcp_guardrails();
        },

        'wp_update_mcp_settings' => function ( array $a ) {
            $a = cowboy_mcp_settings_check_args( $a );
            if ( is_wp_error( $a ) ) {
                return $a;
            }
            $plan    = cowboy_mcp_settings_plan( $a );
            $changed = (array) $plan['changed'];
            if ( ! $changed ) {
                return $plan;
            }

            // A change that cannot be logged is not made, so the row goes in first.
            $context = Cowboy_MCP_Auth::$current_key_context;
            $log_id  = Cowboy_MCP_Auth::log( 'settings_changed', array_merge( $context, [
                'tool' => 'wp_update_mcp_settings',
                'args' => [ 'changed' => $changed, 'hub_approval' => $a['hub_approval'] ?? null ],
            ] ) );
            if ( null === $log_id ) {
                return new WP_Error( 'settings_refused', 'The change could not be written to the audit log, so nothing was changed.', [ 'code' => -32603 ] );
            }

            $done   = true;
            $writes = array_diff_key( $changed, [ 'access_level' => true ] );
            if ( $writes ) {
                // Only this call's keys, merged onto the row as it is now, not as this request found it.
                $stored = Cowboy_MCP_OAuth::stored_option( 'cowboy_mcp_settings' );
                $stored = is_array( $stored ) ? $stored : [];
                $next   = $stored;
                foreach ( $writes as $key => $change ) {
                    $next[ 'undo_journal' === $key ? 'undo_enabled' : $key ] = $change['to'];
                }
                // update_option() also answers false for an unchanged value, which is no failure.
                $done = $next === $stored || update_option( 'cowboy_mcp_settings', $next );
                Cowboy_MCP_Tools::forget_settings();
            }
            // This connection's row only. Tokens stay; its next request reads the new level.
            if ( isset( $changed['access_level'] ) ) {
                $done = Cowboy_MCP_OAuth::update_connection_scope( (string) $context['client_id'], [ 'mode' => 'read_only' ] ) && $done;
            }
            Cowboy_MCP_Audit_Log::set_result( $log_id, $done ? 'success' : 'error' );
            if ( ! $done ) {
                return new WP_Error( 'settings_refused', 'The change could not be saved. Read the settings to see what applied.', [ 'code' => -32603 ] );
            }

            return [ 'changed' => $changed, 'unchanged' => $plan['unchanged'], 'settings' => cowboy_mcp_guardrails() ];
        },
    ],
];
