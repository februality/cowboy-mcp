<?php
/**
 * The global colors and fonts of Elementor's active kit (read in 4.4.4). The kit's settings hold two lists of each:
 * system_* with Primary, Secondary, Text and Accent, which Elementor's own defaults stand in for until it is first saved,
 * and custom_* with those of the site. Both are printed as one set of CSS variables, custom_* last, so an entry there
 * overrides one of the same _id in system_*. The check before a call, the preview and the call itself share
 * cowboy_mcp_elementor_styles_plan().
 */

defined( 'ABSPATH' ) || exit;

/** The settings of an entry, by the kind of value each takes. A size also has one value per screen size: typography_font_size_tablet. */
const COWBOY_MCP_ELEMENTOR_STYLE_KEYS = [
    'colors'     => [ 'title' => 'text', 'color' => 'color' ],
    'typography' => [
        'title'                      => 'text',
        'typography_typography'      => 'text',
        'typography_font_family'     => 'text',
        'typography_font_weight'     => 'text',
        'typography_font_style'      => 'text',
        'typography_text_transform'  => 'text',
        'typography_text_decoration' => 'text',
        'typography_font_size'       => 'size',
        'typography_line_height'     => 'size',
        'typography_letter_spacing'  => 'size',
        'typography_word_spacing'    => 'size',
    ],
];

/** Before a call and its preview (PRE_DISPATCH): the arguments, or why the call is refused. */
function cowboy_mcp_elementor_check_styles( array $args ): array|WP_Error {
    $plan = cowboy_mcp_elementor_styles_plan( $args );
    return is_wp_error( $plan ) ? $plan : $args;
}

/** The active kit: [ id, settings, lists ]. lists: group => [ system => rows, custom => rows ], the defaults included. */
function cowboy_mcp_elementor_kit(): array|WP_Error {
    if ( ! class_exists( '\Elementor\Plugin' ) || ! isset( \Elementor\Plugin::$instance->kits_manager ) ) {
        return new WP_Error( 'elementor_error', 'Elementor kits manager not available.' );
    }
    $id  = (int) \Elementor\Plugin::$instance->kits_manager->get_active_id();
    $kit = $id > 0 && ! in_array( get_post_status( $id ), [ false, 'trash' ], true ) ? \Elementor\Plugin::$instance->documents->get( $id ) : null;
    if ( ! $kit instanceof \Elementor\Core\Kits\Documents\Kit ) {
        return new WP_Error( 'elementor_error', 'No active Elementor kit found.' );
    }
    $settings = get_post_meta( $id, '_elementor_page_settings', true );
    $settings = is_array( $settings ) ? $settings : [];
    $rows     = static fn( $list ): array => array_values( array_filter( is_array( $list ) ? $list : [], 'is_array' ) );
    $lists    = [];
    foreach ( array_keys( COWBOY_MCP_ELEMENTOR_STYLE_KEYS ) as $group ) {
        $system = $rows( $settings[ "system_{$group}" ] ?? [] );
        $ids    = array_column( $system, '_id' );
        foreach ( $rows( $kit->get_controls( "system_{$group}" )['default'] ?? [] ) as $default ) {
            if ( ! in_array( $default['_id'], $ids, true ) ) {
                $system[] = $default;
            }
        }
        $lists[ $group ] = [ 'system' => $system, 'custom' => $rows( $settings[ "custom_{$group}" ] ?? [] ) ];
    }
    return compact( 'id', 'settings', 'lists' );
}

/** One list by _id, as visitors get it. */
function cowboy_mcp_elementor_styles_by_id( array $lists ): array {
    $by_id = [];
    foreach ( [ ...$lists['system'], ...$lists['custom'] ] as $row ) {
        if ( ! is_scalar( $row['_id'] ?? null ) ) {
            continue; // Nothing can use it, and no call can name it.
        }
        $by_id[ 'id ' . $row['_id'] ] = array_merge( $by_id[ 'id ' . $row['_id'] ] ?? [], $row ); // The prefix keeps an _id of digits a text.
    }
    return $by_id;
}

/** What wp_elementor_get_global_styles answers. */
function cowboy_mcp_elementor_styles_read(): array|WP_Error {
    $kit = cowboy_mcp_elementor_kit();
    if ( is_wp_error( $kit ) ) {
        return $kit;
    }
    return [
        'kit_id'     => $kit['id'],
        'colors'     => array_values( cowboy_mcp_elementor_styles_by_id( $kit['lists']['colors'] ) ),
        'typography' => array_values( cowboy_mcp_elementor_styles_by_id( $kit['lists']['typography'] ) ),
        'built_in'   => array_values( array_unique( [ ...array_column( $kit['lists']['colors']['system'], '_id' ), ...array_column( $kit['lists']['typography']['system'], '_id' ) ] ) ),
    ];
}

/**
 * Works a call out without writing anything.
 *
 * @return array|WP_Error [ id, settings (as they will be stored), report ]
 */
function cowboy_mcp_elementor_styles_plan( array $args ): array|WP_Error {
    $kit = cowboy_mcp_elementor_kit();
    if ( is_wp_error( $kit ) ) {
        return $kit;
    }
    $settings = $kit['settings'];
    $report   = [ 'kit_id' => $kit['id'], 'changed' => [], 'changes' => [] ];
    $asked    = false;
    foreach ( array_keys( COWBOY_MCP_ELEMENTOR_STYLE_KEYS ) as $group ) {
        if ( ! isset( $args[ $group ] ) || [] === $args[ $group ] ) {
            continue;
        }
        $asked = true;
        $error = cowboy_mcp_elementor_styles_error( $group, $args[ $group ], cowboy_mcp_elementor_styles_by_id( $kit['lists'][ $group ] ) );
        if ( $error ) {
            return $error;
        }
        [ 'system' => $system, 'custom' => $custom ] = $kit['lists'][ $group ];
        foreach ( $args[ $group ] as $row ) {
            $id     = (string) $row['_id'];
            $before = cowboy_mcp_elementor_styles_by_id( compact( 'system', 'custom' ) )[ "id {$id}" ] ?? [];
            $after  = cowboy_mcp_elementor_styles_merge( $before, $row );
            $is     = static fn( array $other ): bool => is_scalar( $other['_id'] ?? null ) && (string) $other['_id'] === $id;
            $in     = array_filter( $system, $is );
            if ( $in ) {
                $system[ array_key_first( $in ) ] = $after;
                // Up to 1.7.11 this tool put built-in ones here, where they hide what a person picks in Elementor.
                $custom = array_values( array_filter( $custom, static fn( $other ) => ! $is( $other ) ) );
            } else {
                $custom[ array_key_first( array_filter( $custom, $is ) ) ?? count( $custom ) ] = $after;
            }
            $differs = static fn( array $one, array $other ): array => array_filter( $one, static fn( $value, $key ) => ! array_key_exists( $key, $other ) || $other[ $key ] !== $value, ARRAY_FILTER_USE_BOTH );
            if ( $after !== $before && ( $differs( $after, $before ) || $differs( $before, $after ) ) ) {
                $report['changes'][ $group ][] = [ '_id' => $id, 'title' => $after['title'] ?? '' ] + ( $before ? [ 'before' => (object) $differs( $before, $after ), 'after' => (object) $differs( $after, $before ) ] : [ 'added' => true, 'after' => (object) $differs( $after, [ '_id' => $id ] ) ] );
            }
        }
        foreach ( compact( 'system', 'custom' ) as $list => $rows ) {
            if ( $rows !== $kit['lists'][ $group ][ $list ] ) {
                $settings[ "{$list}_{$group}" ] = $rows;
            }
        }
        if ( isset( $report['changes'][ $group ] ) ) {
            $report['changed'][] = $group;
        }
    }
    if ( ! $asked ) {
        return new WP_Error( 'no_changes', 'Supply at least one of: colors, typography.' );
    }
    if ( ! $report['changes'] ) {
        unset( $report['changes'] );
        $report['note'] = 'The site already has these values.';
    }
    return [ 'id' => $kit['id'], 'settings' => $settings, 'report' => $report ];
}

/** An entry with the settings of $row: null removes one. */
function cowboy_mcp_elementor_styles_merge( array $before, array $row ): array {
    $after = array_filter( array_merge( $before, $row ), static fn( $value ) => null !== $value );
    // Elementor prints the settings of a font only while this one says so.
    if ( ! array_key_exists( 'typography_typography', $row ) && preg_grep( '/^typography_/', array_keys( array_filter( $row, static fn( $value ) => null !== $value ) ) ) ) {
        $after['typography_typography'] = 'custom';
    }
    return $after;
}

/** Why the entries of one group cannot be stored. $known: those the site has, by "id " and _id. */
function cowboy_mcp_elementor_styles_error( string $group, $rows, array $known ): ?WP_Error {
    $no   = static fn( string $why ): WP_Error => new WP_Error( 'invalid_params', "{$why} Nothing was changed." );
    $form = 'colors' === $group ? '{ "_id": "primary", "color": "#0A7D3B" }' : '{ "_id": "primary", "typography_font_family": "Inter", "typography_font_size": { "unit": "px", "size": 18 } }';
    if ( ! is_array( $rows ) || array_values( $rows ) !== $rows ) {
        return $no( "{$group} must be a list of objects such as {$form}." );
    }
    $kinds = COWBOY_MCP_ELEMENTOR_STYLE_KEYS[ $group ];
    $has   = cowboy_mcp_elementor_list( array_map( static fn( $row ) => $row['_id'] . ( is_string( $row['title'] ?? null ) && '' !== $row['title'] ? " ({$row['title']})" : '' ), array_values( $known ) ) );
    $seen  = [];
    foreach ( $rows as $i => $row ) {
        $id = is_array( $row ) ? ( $row['_id'] ?? null ) : null;
        if ( ! is_string( $id ) && ! is_int( $id ) || '' === $id ) {
            return $no( "{$group}[{$i}] needs the _id of the entry to change, as in {$form}. The site has: {$has}. For a new one, pass an _id of your own, for example \"brand01\"." );
        }
        $stored = $known[ "id {$id}" ] ?? null;
        $name   = "{$group} \"{$id}\"";
        if ( isset( $seen[ "id {$id}" ] ) ) {
            return $no( "{$name} is in the list twice." );
        }
        $seen[ "id {$id}" ] = true;
        if ( ! $stored ) {
            // It becomes part of the name of a CSS variable.
            if ( ! preg_match( '/^[A-Za-z0-9_-]{1,40}\z/', (string) $id ) ) {
                return $no( "{$group}[{$i}]: an _id may have only letters, digits, - and _ (up to 40)." );
            }
            $like = array_filter( $known, static fn( $other ) => 0 === strcasecmp( (string) $other['_id'], (string) $id ) );
            if ( $like ) {
                return $no( "There is no {$name}, but \"" . reset( $like )['_id'] . '". Use that _id.' );
            }
            if ( ! is_string( $row['title'] ?? null ) || '' === trim( $row['title'] ) || ( 'colors' === $group ? ! isset( $row['color'] ) : count( array_filter( $row, static fn( $value ) => null !== $value ) ) < 3 ) ) {
                return $no( "There is no {$name}. The site has: {$has}. To add it, pass a title and " . ( 'colors' === $group ? 'a color' : 'at least one typography_ setting' ) . ' as well.' );
            }
        }
        foreach ( $row as $key => $value ) {
            if ( '_id' === $key || ( $stored && array_key_exists( $key, $stored ) && $stored[ $key ] === $value ) ) {
                continue; // What the site has already is never a reason to refuse.
            }
            $kind = $kinds[ $key ] ?? ( 'size' === ( $kinds[ preg_replace( '/_(widescreen|laptop|tablet_extra|tablet|mobile_extra|mobile)$/', '', (string) $key ) ] ?? '' ) ? 'size' : null );
            if ( null === $kind && ( ! $stored || ! array_key_exists( $key, $stored ) ) ) {
                return $no( "{$name}: there is no setting \"{$key}\". Use: " . implode( ', ', array_keys( $kinds ) ) . '.' );
            }
            if ( null === $value ) {
                if ( in_array( $key, [ 'title', 'color' ], true ) ) {
                    return $no( "{$name} cannot be without its {$key}." );
                }
                continue;
            }
            $breaks = false;
            $leaves = [ $value ];
            array_walk_recursive( $leaves, static function ( $leaf ) use ( &$breaks, $key ): void {
                // Printed into the site-wide stylesheet, except the title, where one of these would change or swallow the rules after it. No flag lifts this.
                $breaks = $breaks || ( is_string( $leaf ) && ( preg_match( '#</?[a-z!/]#i', $leaf )
                    || ( 'title' !== $key && ( preg_match( '#[{};"\\\\\r\n]|/\*#', $leaf ) || substr_count( $leaf, '(' ) !== substr_count( $leaf, ')' ) ) ) ) );
            } );
            if ( $breaks ) {
                return new WP_Error( 'unfiltered_html_blocked', "{$name}: markup and CSS punctuation ({ } ; < \" \\ or an open bracket) are not allowed in \"{$key}\". Nothing was changed." );
            }
            if ( 'title' === $key && ( ! is_string( $value ) || '' === trim( $value ) ) ) {
                return $no( "{$name}: title must be a text." );
            }
            if ( 'text' === $kind && ! is_string( $value ) && ! is_int( $value ) ) {
                return $no( "{$name}: \"{$key}\" must be a text." );
            }
            if ( 'color' === $kind && ( ! is_string( $value ) || ! preg_match( '/^(#([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})|[a-z]+|(rgba?|hsla?|hwb|lab|lch|oklab|oklch|color|color-mix|var)\(.+\))\z/i', $value ) ) ) {
                return $no( "{$name}: \"color\" must be a CSS color such as #0A7D3B or rgba(10, 125, 59, 0.5)." );
            }
            if ( 'size' === $kind && ! cowboy_mcp_elementor_is_size( $value ) ) {
                return $no( "{$name}: \"{$key}\" must be an object such as { \"unit\": \"px\", \"size\": 18 }, or null to remove it." );
            }
            if ( null === $kind && is_array( $value ) !== is_array( $stored[ $key ] ) ) {
                return $no( "{$name}: \"{$key}\" needs the kind of value it has now." );
            }
        }
    }
    return null;
}

/** A size as Elementor stores it. The unit "custom" takes a CSS expression. */
function cowboy_mcp_elementor_is_size( $value ): bool {
    if ( ! is_array( $value ) || ! array_key_exists( 'size', $value ) || array_diff_key( $value, [ 'unit' => 1, 'size' => 1, 'sizes' => 1 ] ) || ! is_array( $value['sizes'] ?? [] ) ) {
        return false;
    }
    $unit = $value['unit'] ?? null;
    return is_string( $unit ) && preg_match( '/^([a-z]+|%)?\z/i', $unit )
        && ( is_numeric( $value['size'] ) || '' === $value['size'] || ( 'custom' === $unit && is_string( $value['size'] ) ) );
}

/** Stores what the plan says and answers its report. */
function cowboy_mcp_elementor_styles_save( array $plan ): array|WP_Error {
    [ 'id' => $id, 'settings' => $settings, 'report' => $report ] = $plan;
    if ( empty( $report['changes'] ) ) {
        return [ 'updated' => false ] + $report;
    }
    return Cowboy_MCP_Rollback::or_put_back( 'post', (string) $id, static function () use ( $id, $settings, $report ): array|WP_Error {
        // The same record holds the site's custom CSS and other settings. Where administrators' HTML is filtered, Elementor
        // would clean all of it on every save. What this call changes has been checked; the rest is written back as it is.
        $hook = 'sanitize_post_meta__elementor_page_settings_for_' . get_post_type( $id );
        $keep = static fn(): array => $settings;
        add_filter( $hook, $keep, PHP_INT_MAX );
        try {
            update_post_meta( $id, '_elementor_page_settings', wp_slash( $settings ) );
        } finally {
            remove_filter( $hook, $keep, PHP_INT_MAX );
        }
        if ( get_post_meta( $id, '_elementor_page_settings', true ) !== $settings ) {
            return new WP_Error( 'elementor_error', 'The global styles were not stored as sent: another plugin probably changed them.' );
        }
        \Elementor\Plugin::$instance->files_manager->clear_cache();
        return [ 'updated' => true ] + $report;
    } );
}
