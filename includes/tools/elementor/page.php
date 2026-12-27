<?php
/**
 * wp_elementor_update_page: change the layout of a page, saved by Elementor's own Document::save() (read in 4.4.4).
 * That method drops what it cannot load or store without a word, so the call is worked out first and refused when
 * anything would be lost. The check before a call, the preview and the call itself share cowboy_mcp_elementor_page_plan().
 */

defined( 'ABSPATH' ) || exit;

const COWBOY_MCP_ELEMENTOR_MAX_UPDATES = 500;

/** Settings printed as they are, whatever they hold. */
const COWBOY_MCP_ELEMENTOR_RAW_SETTINGS = [ 'html', 'custom_css', 'custom_code', 'code' ];

/** Keys of an element Elementor sets itself, and those old versions left behind: never a loss. */
const COWBOY_MCP_ELEMENTOR_OWN_KEYS = [ 'elements', 'interactions', 'isInner', 'version', 'htmlCache', 'editSettings', 'defaultEditSettings' ];

/* ================================================================
 *  Working out a call
 * ================================================================ */

/** Before a call and its preview (PRE_DISPATCH): the arguments, or why the call is refused. */
function cowboy_mcp_elementor_check_page( array $args ): array|WP_Error {
    $id = $args['post_id'] ?? null;
    if ( ! ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) || (int) $id < 1 ) {
        return new WP_Error( 'invalid_params', 'post_id must be the ID of a post or page.' );
    }
    $args['post_id'] = (int) $id;
    // A drafts-only connection changes the draft copy of a live page, once there is one.
    $post = Cowboy_MCP_Drafts::active() ? get_post( (int) $id ) : null;
    $copy = $post ? Cowboy_MCP_Drafts::find_copy( $post->ID ) : null;
    $live = $copy && Cowboy_MCP_Drafts::is_live( $post );
    $plan = cowboy_mcp_elementor_page_plan( ( $live ? [ 'post_id' => $copy->ID ] : [] ) + $args );
    if ( $copy && ! $live && is_wp_error( $plan ) && 'element_not_found' === $plan->get_error_code() ) {
        return new WP_Error( 'element_not_found', $plan->get_error_message() . " The ids it shows for post {$post->ID} are those of draft copy {$copy->ID}: pass {$copy->ID} as post_id to edit that." );
    }
    return is_wp_error( $plan ) ? $plan : $args;
}

/**
 * A call worked out, nothing written.
 *
 * @return array{tree: array, stored: array, report: array}|WP_Error The layout to save, what Elementor will store for it,
 *                                                                   and the result of the call.
 */
function cowboy_mcp_elementor_page_plan( array $args ): array|WP_Error {
    $id       = (int) $args['post_id'];
    $document = cowboy_mcp_elementor_page_document( $id );
    $blocked  = is_wp_error( $document ) ? $document : cowboy_mcp_elementor_editor_error( $id );
    if ( $blocked ) {
        return $blocked;
    }
    if ( isset( $args['updates'] ) === isset( $args['elements'] ) ) {
        return new WP_Error( 'invalid_params', 'Pass exactly one of updates (settings of single elements) and elements (the whole new layout).' );
    }
    $current = cowboy_mcp_elementor_get_content( $id );
    if ( is_wp_error( $current ) && 'no_content' !== $current->get_error_code() ) {
        return $current;
    }
    $current = is_wp_error( $current ) ? [] : $current;
    if ( isset( $args['updates'] ) ) {
        $updates = $args['updates'];
        $error   = cowboy_mcp_elementor_updates_error( $updates );
        $tree    = $error ?? cowboy_mcp_elementor_apply_updates( $current, $updates );
        $updated = $error ? 0 : count( array_unique( array_map( 'strval', array_column( $updates, 'id' ) ) ) );
    } else {
        $tree    = $args['elements'];
        $updated = null;
    }
    // Also after updates: what the page had may be broken.
    $error = is_wp_error( $tree ) ? $tree : ( cowboy_mcp_elementor_tree_error( $tree ) ?? cowboy_mcp_elementor_ids_error( $current, $tree ) ?? cowboy_mcp_elementor_kinds_error( $document, $current, $tree ) );
    if ( $error ) {
        return $error;
    }
    $allow = Cowboy_MCP_Tools::is_clear_yes( $args['allow_unfiltered_html'] ?? false );
    $read  = [];
    $known = $allow ? [] : cowboy_mcp_elementor_scripts( $current, $read );
    $added = $allow ? [] : cowboy_mcp_elementor_added( $known, $tree );
    if ( $added ) {
        return cowboy_mcp_elementor_script_error( $added, $read );
    }
    $stored = cowboy_mcp_elementor_predict( $document, $tree );
    if ( is_wp_error( $stored ) ) {
        return $stored;
    }
    // Cleaning can make a script of what was none. What it makes of the page as it is counts as there already.
    if ( ! $allow && cowboy_mcp_elementor_added( $known, $stored ) ) {
        $own   = cowboy_mcp_elementor_predict( $document, $current );
        $added = cowboy_mcp_elementor_added( $known, $stored, is_wp_error( $own ) ? [] : cowboy_mcp_elementor_scripts( $own, $read ) );
        if ( $added ) {
            return cowboy_mcp_elementor_script_error( $added, $read );
        }
    }
    $lost = $adjusted = [];
    cowboy_mcp_elementor_compare_elements( $tree, $stored, $lost, $adjusted );
    if ( $lost ) {
        return new WP_Error( 'elementor_would_drop', 'Elementor would not store these parts of the layout, so nothing was saved: ' . cowboy_mcp_elementor_list( $lost ) . '. Correct them, or leave them out on purpose (null removes a setting). Parts you did not send are already on the page, and any save would lose them.' );
    }
    $kept = cowboy_mcp_elementor_kept( $current, $tree, $stored );
    if ( $kept ) {
        return new WP_Error( 'elementor_would_keep', 'This leaves out parts of the page that Elementor keeps, so nothing was saved: ' . cowboy_mcp_elementor_list( $kept ) . '. Send them as they are on the page, or remove the whole element they are in.' );
    }
    $updated ??= cowboy_mcp_elementor_count( $tree );
    $report = [ 'post_id' => $id, 'updated' => $updated, 'not_found' => [] ];
    if ( ! isset( $args['updates'] ) ) {
        [ $had, $has ] = [ cowboy_mcp_elementor_by_id( $current ), cowboy_mcp_elementor_by_id( $tree ) ];
        $report       += [ 'added' => count( array_diff_key( $has, $had ) ), 'removed' => count( array_diff_key( $had, $has ) ) ];
    }
    if ( $adjusted ) {
        $report['adjusted'] = $adjusted;
    }
    $unknown = cowboy_mcp_elementor_unknown_settings( $document, $current, $tree );
    if ( $unknown ) {
        $report += [ 'unknown_settings' => $unknown, 'note' => 'Elementor has no setting of the names in unknown_settings (element id, then name), so they change nothing on the page unless a plugin reads them. Check the spelling, and remove a wrong one with null.' ];
    }
    return compact( 'tree', 'stored', 'report' );
}

/** The Elementor document of a page whose layout this user may change. */
function cowboy_mcp_elementor_page_document( int $post_id ): \Elementor\Core\Base\Document|WP_Error {
    $post = get_post( $post_id );
    if ( ! $post || 'revision' === $post->post_type ) {
        return new WP_Error( 'not_found', "Post #{$post_id} not found." );
    }
    try {
        $kit      = \Elementor\Plugin::$instance->kits_manager->is_kit( $post_id );
        $document = \Elementor\Plugin::$instance->documents->get( $post_id, false );
    } catch ( \Exception $e ) { // Deleted a moment ago.
        return new WP_Error( 'not_found', "Post #{$post_id} not found." );
    }
    if ( $kit ) {
        return new WP_Error( 'invalid_params', "Post #{$post_id} is an Elementor kit (the site's global styles), not a page. Use wp_elementor_update_global_styles." );
    }
    if ( 'builder' !== get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
        return new WP_Error( 'not_elementor', "Post #{$post_id} is not using the Elementor builder." );
    }
    // Document::save() asks this too, but on a "no" it leaves the number format and a filter changed.
    if ( ! $document || ! $document->is_editable_by_current_user() ) {
        return new WP_Error( 'not_editable', "Post #{$post_id} cannot be edited with Elementor: it is in the trash, it is the posts page or the shop page, its post type is not enabled for Elementor, or this user may not edit it." );
    }
    return $document;
}

function cowboy_mcp_elementor_updates_error( $updates ): ?WP_Error {
    if ( ! is_array( $updates ) || ! $updates || array_values( $updates ) !== $updates ) {
        return new WP_Error( 'invalid_params', 'updates must be a list of { id, settings }.' );
    }
    if ( count( $updates ) > COWBOY_MCP_ELEMENTOR_MAX_UPDATES ) {
        return new WP_Error( 'invalid_params', 'At most ' . COWBOY_MCP_ELEMENTOR_MAX_UPDATES . ' updates per call.' );
    }
    foreach ( $updates as $i => $update ) {
        $settings = is_array( $update ) ? ( $update['settings'] ?? null ) : null;
        if ( ! is_array( $settings ) || ! $settings || array_filter( array_keys( $settings ), 'is_int' ) || ! cowboy_mcp_elementor_is_id( $update['id'] ?? null ) ) {
            return new WP_Error( 'invalid_params', "updates[{$i}] must be { id, settings }: the id of an element, and an object with the settings to change." );
        }
        $more = array_diff( array_keys( $update ), [ 'id', 'settings' ] );
        if ( $more ) {
            return new WP_Error( 'invalid_params', "updates[{$i}] has more than id and settings: " . implode( ', ', $more ) . '. Only settings can be changed this way; send the whole layout in elements to change anything else.' );
        }
    }
    return null;
}

function cowboy_mcp_elementor_is_id( $id ): bool {
    return is_int( $id ) || ( is_string( $id ) && '' !== $id );
}

/** Whether every element has the parts Elementor's code relies on. */
function cowboy_mcp_elementor_tree_error( $elements, string $path = 'elements' ): ?WP_Error {
    if ( ! is_array( $elements ) || array_values( $elements ) !== $elements || ( 'elements' === $path && ! $elements ) ) {
        return new WP_Error( 'invalid_params', "{$path} must be a list of Elementor element objects" . ( 'elements' === $path ? ', and not empty.' : '.' ) );
    }
    foreach ( $elements as $i => $el ) {
        $at = "{$path}[{$i}]";
        if ( ! is_array( $el ) ) {
            return new WP_Error( 'invalid_params', "{$at} must be an Elementor element object." );
        }
        foreach ( [ 'id', 'elType', 'widgetType' ] as $key ) {
            if ( 'widgetType' === $key && 'widget' !== $el['elType'] ) {
                continue;
            }
            if ( ! ( 'id' === $key ? cowboy_mcp_elementor_is_id( $el['id'] ?? null ) : ( is_string( $el[ $key ] ?? null ) && '' !== $el[ $key ] ) ) ) {
                return new WP_Error( 'invalid_params', "Element at {$at} is missing required '{$key}' key." );
            }
        }
        if ( ! is_array( $el['settings'] ?? [] ) ) {
            return new WP_Error( 'invalid_params', "The settings of the element at {$at} must be an object." );
        }
        $error = cowboy_mcp_elementor_tree_error( $el['elements'] ?? [], "{$at}.elements" );
        if ( $error ) {
            return $error;
        }
    }
    return null;
}

function cowboy_mcp_elementor_count( array $elements ): int {
    return array_sum( array_map( static fn( $el ) => 1 + cowboy_mcp_elementor_count( $el['elements'] ?? [] ), $elements ) );
}

/** How messages name an element. */
function cowboy_mcp_elementor_name( array $el ): string {
    return ( $el['widgetType'] ?? $el['elType'] ?? 'element' ) . ' ' . ( $el['id'] ?? '(no id)' );
}

function cowboy_mcp_elementor_list( array $items ): string {
    $more = count( $items ) - 20;
    return implode( ', ', array_slice( $items, 0, 20 ) ) . ( $more > 0 ? " and {$more} more" : '' );
}

/**
 * The layout with settings of single elements changed. Keys are merged into an element's settings, null removes one.
 *
 * @param array $updates List of { id, settings }.
 */
function cowboy_mcp_elementor_apply_updates( array $tree, array $updates ): array|WP_Error {
    $changes = $found = [];
    foreach ( $updates as $update ) {
        $changes[ $update['id'] ] = array_replace( $changes[ $update['id'] ] ?? [], $update['settings'] );
    }
    $apply = static function ( array $elements ) use ( &$apply, &$found, $changes ): array {
        foreach ( $elements as &$el ) {
            $id = is_array( $el ) ? ( $el['id'] ?? '' ) : '';
            if ( isset( $changes[ $id ] ) ) {
                $found[ $id ] = ( $found[ $id ] ?? 0 ) + 1;
                $settings     = array_replace( (array) ( $el['settings'] ?? [] ), $changes[ $id ] );
                $el['settings'] = array_filter( $settings, static fn( $value, $key ) => null !== $value || ! array_key_exists( $key, $changes[ $id ] ), ARRAY_FILTER_USE_BOTH );
            }
            if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) ) {
                $el['elements'] = $apply( $el['elements'] );
            }
        }
        return $elements;
    };
    $new     = $apply( $tree );
    $unknown = array_diff_key( $changes, $found );
    if ( $unknown ) {
        return new WP_Error( 'element_not_found', 'No element on the page has these ids, so nothing was changed: ' . implode( ', ', array_keys( $unknown ) ) . '. Read the current ids with wp_elementor_get_page_content.' );
    }
    $twice = array_keys( array_filter( $found, static fn( $n ) => $n > 1 ) );
    if ( $twice ) {
        return new WP_Error( 'invalid_params', 'These ids belong to more than one element of the page: ' . implode( ', ', $twice ) . '. Send the whole layout in elements instead.' );
    }
    return $new;
}

/** Every element by its id, without its children. An id may belong to more than one. */
function cowboy_mcp_elementor_by_id( array $elements ): array {
    $out = [];
    foreach ( $elements as $el ) {
        if ( is_array( $el ) ) {
            $out[ (string) ( $el['id'] ?? '' ) ][] = array_diff_key( $el, [ 'elements' => 1 ] );
            foreach ( cowboy_mcp_elementor_by_id( is_array( $el['elements'] ?? null ) ? $el['elements'] : [] ) as $id => $same ) {
                $out[ $id ] = array_merge( $out[ $id ] ?? [], $same );
            }
        }
    }
    return $out;
}

/** Refuses ids that more elements share than do on the page: they would share their styles, and no update could reach them. */
function cowboy_mcp_elementor_ids_error( array $current, array $tree ): ?WP_Error {
    $had   = cowboy_mcp_elementor_by_id( $current );
    $twice = array_filter( cowboy_mcp_elementor_by_id( $tree ), static fn( $same, $id ) => count( $same ) > max( 1, count( $had[ $id ] ?? [] ) ), ARRAY_FILTER_USE_BOTH );
    return $twice ? new WP_Error( 'invalid_params', 'These ids belong to more than one element of the new layout: ' . cowboy_mcp_elementor_list( array_keys( $twice ) ) . '. Give each element an id of its own. Nothing was changed.' ) : null;
}

/* ================================================================
 *  The kind of a value
 * ================================================================ */

/**
 * Refuses new and changed settings that hold another kind of value than the element's control stores: many widgets throw
 * on one when the page is shown. What the page already has passes, wherever it moves.
 */
function cowboy_mcp_elementor_kinds_error( \Elementor\Core\Base\Document $document, array $current, array $tree ): ?WP_Error {
    $had = cowboy_mcp_elementor_by_id( $current );
    $has = [];
    $key = static fn( array $path, $value ): string => md5( serialize( [ $path, $value ] ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Compared, never stored or read back.
    $add = static function ( array $values, array $path ) use ( &$add, &$has, $key ): void {
        foreach ( $values as $name => $value ) {
            $at                         = [ ...$path, is_int( $name ) ? '#' : $name ];
            $has[ $key( $at, $value ) ] = true;
            is_array( $value ) && $add( $value, $at );
        }
    };
    foreach ( $had as $same ) {
        foreach ( $same as $el ) {
            $add( (array) ( $el['settings'] ?? [] ), [ $el['widgetType'] ?? $el['elType'] ?? '' ] );
        }
    }
    $known = static fn( array $path, $value ): bool => isset( $has[ $key( $path, $value ) ] );
    $wrong = cowboy_mcp_elementor_isolated( $document, static function () use ( $had, $tree, $known ): array {
        $wrong = $controls = [];
        foreach ( cowboy_mcp_elementor_by_id( $tree ) as $id => $same ) {
            foreach ( $same as $el ) {
                $type               = $el['widgetType'] ?? $el['elType'];
                $controls[ $type ] ??= cowboy_mcp_elementor_controls( $el );
                foreach ( cowboy_mcp_elementor_wrong_kinds( $controls[ $type ], $el['settings'] ?? [], [ $type ], $known, (array) ( $had[ $id ][0]['settings'] ?? [] ) ) as $setting => $kind ) {
                    $wrong[] = cowboy_mcp_elementor_name( $el ) . ": {$setting} ({$kind})";
                }
            }
        }
        return $wrong;
    } );
    return $wrong ? new WP_Error( 'invalid_params', 'These settings need another kind of value, named in brackets: ' . cowboy_mcp_elementor_list( $wrong ) . '. Nothing was changed. Send each one whole, in the form wp_elementor_get_page_content shows it, or null to remove it.' ) : null;
}

/**
 * New settings no control of the element has the name of: a typing error, most likely. Elementor stores them all the same.
 *
 * @return string[] "element id.setting"
 */
function cowboy_mcp_elementor_unknown_settings( \Elementor\Core\Base\Document $document, array $current, array $tree ): array {
    $had     = cowboy_mcp_elementor_by_id( $current );
    $changed = [];
    foreach ( cowboy_mcp_elementor_by_id( $tree ) as $id => $same ) {
        foreach ( $same as $el ) {
            $new = array_diff_key( (array) ( $el['settings'] ?? [] ), (array) ( $had[ $id ][0]['settings'] ?? [] ) );
            if ( $new ) {
                $changed[] = [ $id, $el, array_map( 'strval', array_keys( $new ) ) ];
            }
        }
    }
    return ! $changed ? [] : cowboy_mcp_elementor_isolated( $document, static function () use ( $changed ): array {
        $unknown = $controls = [];
        foreach ( $changed as [ $id, $el, $names ] ) {
            $type               = $el['widgetType'] ?? $el['elType'];
            $controls[ $type ] ??= cowboy_mcp_elementor_controls( $el );
            foreach ( $controls[ $type ] ? $names : [] as $name ) {
                $base = preg_replace( '/_(widescreen|laptop|tablet_extra|tablet|mobile_extra|mobile)$/', '', $name ); // The same setting for a screen size.
                if ( ! str_starts_with( $name, '__' ) && ! isset( $controls[ $type ][ $name ] ) && ! isset( $controls[ $type ][ $base ] ) ) {
                    $unknown[] = "{$id}.{$name}";
                }
            }
        }
        return array_slice( $unknown, 0, 50 );
    } );
}

/** The controls of an element's settings by name. None for an Elementor 4 element, whose values Elementor checks itself. */
function cowboy_mcp_elementor_controls( array $el ): array {
    $performance = '\Elementor\Core\Frontend\Performance'; // Outside wp-admin and REST, Elementor lists style controls only on request.
    $style       = method_exists( $performance, 'set_use_style_controls' ) ? $performance::is_use_style_controls() : null;
    try {
        null === $style || $performance::set_use_style_controls( true );
        $instance = \Elementor\Plugin::$instance->elements_manager->create_element_instance( [ 'settings' => [], 'elements' => [] ] + $el );
        return $instance && ! method_exists( $instance, 'get_props_schema' ) ? $instance->get_controls() : [];
    } catch ( \Throwable $e ) {
        return []; // The save is refused for it, see cowboy_mcp_elementor_predict().
    } finally {
        null === $style || $performance::set_use_style_controls( $style );
    }
}

/** The kind of value a control stores, or null when that is not known. */
function cowboy_mcp_elementor_kind( array $control ): ?string {
    $type = \Elementor\Plugin::$instance->controls_manager->get_control( $control['type'] ?? '' );
    return match ( true ) {
        ! $type instanceof \Elementor\Base_Data_Control => null,
        $type instanceof \Elementor\Control_Repeater, $type instanceof \Elementor\Control_Gallery => 'list of objects',
        $type instanceof \Elementor\Control_Base_Multiple => 'object',
        ! empty( $control['multiple'] ) => 'list of plain values',
        is_array( $control['default'] ?? null ) => 'list or object',
        // A control of another plugin, and a hidden one, may hold a list although nothing says so.
        ! str_starts_with( get_class( $type ), 'Elementor\\' ), 'hidden' === $control['type'] && '' === (string) ( $control['default'] ?? '' ) => null,
        default => 'plain value',
    };
}

/**
 * @param array    $controls By name: those of an element, or the fields of a repeater's rows.
 * @param string[] $path     The type of the element, and the names that lead to these settings; # for a row of a list.
 * @param callable $known    ( path, value ): whether the page has that value there.
 * @param array    $before   The settings of the same element on the page, for those without a control.
 * @return array<string,string> setting => the kind it needs
 */
function cowboy_mcp_elementor_wrong_kinds( array $controls, array $settings, array $path, callable $known, array $before = [] ): array {
    $wrong = [];
    foreach ( $settings as $name => $value ) {
        $at = [ ...$path, $name ];
        if ( null === $value || $known( $at, $value ) ) {
            continue;
        }
        $label = implode( '.', array_diff( array_slice( $at, 1 ), [ '#' ] ) );
        if ( '__dynamic__' === $name || '__globals__' === $name ) {
            if ( ! is_array( $value ) || array_filter( $value, static fn( $v, $k ) => ! is_string( $v ) || is_int( $k ), ARRAY_FILTER_USE_BOTH ) ) {
                $wrong[ $label ] = 'object of texts';
            }
            continue;
        }
        $control = $controls[ $name ] ?? null;
        $kind    = $control ? cowboy_mcp_elementor_kind( $control ) : null;
        if ( null === $kind ) {
            if ( ! empty( $before[ $name ] ) && is_array( $before[ $name ] ) !== is_array( $value ) ) {
                $wrong[ $label ] = is_array( $value ) ? 'plain value' : 'list or object';
            }
            continue;
        }
        $list = is_array( $value ) && array_values( $value ) === $value;
        $fits = match ( $kind ) {
            'plain value'          => is_scalar( $value ),
            'object'               => '' === $value || ( is_array( $value ) && ( ! $list || ! $value ) ), // Elementor takes '' for an empty one.
            'list of plain values' => '' === $value || ( $list && ! array_filter( $value, 'is_array' ) ),
            'list of objects'      => $list && count( array_filter( $value, 'is_array' ) ) === count( $value ),
            default                => is_array( $value ),
        };
        if ( ! $fits || isset( $value['$$type'] ) ) { // An Elementor 4 value in an older kind of element.
            $wrong[ $label ] = $kind;
        } elseif ( 'object' === $kind && $value ) {
            $wrong += cowboy_mcp_elementor_wrong_members( $control, $value, $at, $known );
        } elseif ( 'list of objects' === $kind ) {
            foreach ( $value as $row ) {
                $wrong += cowboy_mcp_elementor_wrong_kinds( array_column( $control['fields'] ?? [], null, 'name' ), $row, [ ...$at, '#' ], $known );
            }
        }
    }
    return $wrong;
}

/** The same for the values inside an object, for example the url of a link, by the default value of its control. */
function cowboy_mcp_elementor_wrong_members( array $control, array $value, array $path, callable $known ): array {
    $wrong    = [];
    $defaults = \Elementor\Plugin::$instance->controls_manager->get_control( $control['type'] )->get_default_value();
    foreach ( array_intersect_key( $value, $defaults ) as $name => $member ) {
        $list = is_array( $defaults[ $name ] );
        $icon = 'icons' === $control['type'] && 'value' === $name && isset( $member['url'] ) && is_string( $member['url'] ); // An uploaded icon.
        if ( null !== $member && is_array( $member ) !== $list && ! $icon && ! $known( [ ...$path, $name ], $member ) ) {
            $wrong[ implode( '.', array_diff( array_slice( [ ...$path, $name ], 1 ), [ '#' ] ) ) ] = $list ? 'list or object' : 'plain value';
        }
    }
    return $wrong;
}

/* ================================================================
 *  Raw HTML and scripts
 * ================================================================ */

/**
 * @param string[] $added "element: setting"
 * @param string[] $read  The places on the page whose HTML is compared part by part, where WordPress can.
 */
function cowboy_mcp_elementor_script_error( array $added, array $read ): WP_Error {
    $unsure = Cowboy_MCP_Security::reads_script_parts() ? [] : array_intersect( $added, $read );
    $note   = $unsure ? ' This WordPress version (older than 6.7) cannot tell old from new HTML in a value that already had such content, so the flag is needed although nothing may have been added: ' . cowboy_mcp_elementor_list( $unsure ) . '.' : '';
    return new WP_Error( 'unfiltered_html_blocked', 'This adds raw HTML, custom code or script-capable content to the page: ' . cowboy_mcp_elementor_list( $added ) . '. Pass allow_unfiltered_html: true to permit it (this writes unfiltered HTML/JS that runs on the front end).' . $note );
}

/**
 * Where a layout holds scripts the page does not have, or has less often.
 *
 * @param array $known What the page has, as cowboy_mcp_elementor_scripts() lists it.
 * @param array $more  The same for what Elementor would store for the page as it is.
 * @return string[] "element: setting"
 */
function cowboy_mcp_elementor_added( array $known, array $elements, array $more = [] ): array {
    $added = [];
    foreach ( cowboy_mcp_elementor_scripts( $elements ) as $part => $places ) {
        $old  = $known[ $part ] ?? [];
        $many = count( $places ) - max( count( $old ), count( $more[ $part ] ?? [] ) );
        if ( $many > 0 ) { // The places that did not have it are the likely ones.
            $added = array_merge( $added, array_slice( [ ...array_diff( $places, $old ), ...array_intersect( $places, $old ) ], 0, $many ) );
        }
    }
    return array_values( array_unique( $added ) );
}

/**
 * Every part of a layout that Elementor may print as script (see Cowboy_MCP_Security::script_parts()), and where it is.
 * The key stands for the kind of element, the setting and the part, not for the place in the page, in a list or in a
 * text: moving a part, or changing the text beside it, adds nothing.
 *
 * @param string[] $read Gets the places whose value was read by script_parts().
 * @return array<string,string[]> key => "element: setting" of each time it is there
 */
function cowboy_mcp_elementor_scripts( array $elements, array &$read = [] ): array {
    $found = [];
    foreach ( cowboy_mcp_elementor_by_id( $elements ) as $same ) {
        foreach ( $same as $el ) {
            $walk = static function ( $value, array $path ) use ( &$walk, &$found, &$read, $el ): void {
                $names = array_values( array_filter( $path, 'is_string' ) );
                $key   = (string) end( $path );
                $place = cowboy_mcp_elementor_name( $el ) . ': ' . implode( '.', $names );
                $raw   = ! empty( $value ) && ( ( 'settings' === $path[0] && 2 === count( $path ) && in_array( $key, COWBOY_MCP_ELEMENTOR_RAW_SETTINGS, true ) ) || ( 'styles' === $path[0] && 'custom_css' === $key ) );
                // Elementor 4 keeps a custom attribute as a name and a value; together they can be an event handler.
                $pair = 'key-value' === ( is_array( $value ) ? $value['$$type'] ?? '' : '' ) ? [ $value['value']['key']['value'] ?? '', $value['value']['value']['value'] ?? '' ] : null;
                $text = $pair ? ' ' . implode( '="', array_map( static fn( $part ) => is_scalar( $part ) ? (string) $part : '', $pair ) ) . '"' : $value;
                $risk = is_string( $text ) ? Cowboy_MCP_Security::value_risk( $text, $key ) : 0;
                if ( $raw && 'html' === $key && is_string( $value ) ) { // Only its text may change; the 1 is the HTML itself.
                    $parts  = [ 1, ...Cowboy_MCP_Security::script_parts( $value, true ) ];
                    $read[] = $place;
                } elseif ( $raw || ( $risk && ( $pair || $risk > Cowboy_MCP_Security::script_capable_count( $value ) ) ) ) {
                    $parts = [ $value ];
                } elseif ( $risk ) {
                    $parts  = Cowboy_MCP_Security::script_parts( $value );
                    $read[] = $place;
                } else {
                    foreach ( is_array( $value ) ? $value : [] as $name => $child ) {
                        $walk( $child, [ ...$path, $name ] );
                    }
                    return;
                }
                foreach ( $parts as $part ) {
                    $found[ md5( serialize( [ $el['widgetType'] ?? $el['elType'] ?? '', $names, $part ] ) ) ][] = $place; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Compared, never stored or read back.
                }
            };
            foreach ( $el as $name => $value ) {
                $walk( $value, [ $name ] );
            }
        }
    }
    return $found;
}

/* ================================================================
 *  What Elementor makes of a layout
 * ================================================================ */

/**
 * Elements Elementor cannot load, for example widgets of a plugin that is switched off.
 *
 * @return array<int,array{id: string, widgetType: string}> For a container or another kind of element, elType is its type.
 */
function cowboy_mcp_elementor_unloadable( array $tree ): array {
    $out = [];
    foreach ( $tree as $el ) {
        $instance = \Elementor\Plugin::$instance->elements_manager->create_element_instance( $el );
        if ( ! $instance ) {
            $out[] = [ 'id' => (string) $el['id'] ] + array_intersect_key( $el, [ 'widget' === $el['elType'] ? 'widgetType' : 'elType' => 1 ] );
        } elseif ( method_exists( $instance, 'get_meta_item' ) && $instance->get_meta_item( 'is_pro_promotion' ) ) {
            continue; // A placeholder for a Pro element, which keeps its children as they are.
        }
        $out = array_merge( $out, cowboy_mcp_elementor_unloadable( $el['elements'] ?? [] ) );
    }
    return $out;
}

/** What Document::save() will store for a layout, found by the same steps without writing. */
function cowboy_mcp_elementor_predict( \Elementor\Core\Base\Document $document, array $tree ): array|WP_Error {
    return cowboy_mcp_elementor_isolated( $document, static function () use ( $document, $tree ) {
        $convert = static function ( array $elements ) use ( $document ): array {
            $document->set_is_saving( true );
            $data = apply_filters( 'elementor/document/save/data', [ 'elements' => $elements ], $document ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Elementor's own hook.
            $data = current_user_can( 'unfiltered_html' ) ? $data : map_deep( $data, static fn( $value ) => is_string( $value ) ? wp_kses_post( $value ) : $value );
            return json_decode( (string) wp_json_encode( $document->get_elements_raw_data( $data['elements'] ) ), true );
        };
        try {
            $unloadable = cowboy_mcp_elementor_unloadable( $tree );
            if ( $unloadable ) {
                return new WP_Error( 'unloadable_elements', 'Elementor cannot load these elements and would delete them on saving, so nothing was changed: ' . cowboy_mcp_elementor_list( array_map( 'cowboy_mcp_elementor_name', $unloadable ) ) . '. The plugin they come from is probably inactive (wp_elementor_list_widgets shows what is available).' );
            }
            if ( ! current_user_can( 'unfiltered_html' ) ) {
                $filtered = cowboy_mcp_elementor_filtered( $tree );
                if ( $filtered ) {
                    return new WP_Error( 'unfiltered_html_not_allowed', 'This user does not have the unfiltered_html capability, so on every save Elementor removes HTML that is not allowed in posts from the whole page. Nothing was changed, because it would remove some from: ' . cowboy_mcp_elementor_list( $filtered ) . '.' );
                }
            }
            return $convert( $tree );
        } catch ( \Throwable $e ) {
            $culprit = cowboy_mcp_elementor_culprit( $tree, $convert );
            return new WP_Error( 'elementor_error', 'Elementor refuses this layout' . ( $culprit ? " because of {$culprit}" : '' ) . ': ' . $e->getMessage() . '. Nothing was changed. Send the value in the form wp_elementor_get_page_content shows. If it came from there unchanged, an older Elementor wrote it: open the page once in the browser, so that Elementor converts it, then read it again.' );
        }
    } );
}

/** The first element that fails on its own, or ''. */
function cowboy_mcp_elementor_culprit( array $elements, callable $convert ): string {
    foreach ( $elements as $el ) {
        try {
            $convert( [ [ 'elements' => [] ] + $el ] );
        } catch ( \Throwable $e ) {
            return cowboy_mcp_elementor_name( $el );
        }
        $inside = cowboy_mcp_elementor_culprit( $el['elements'] ?? [], $convert );
        if ( $inside ) {
            return $inside;
        }
    }
    return '';
}

/** "element: setting" of every text that loses more than its quoting when WordPress filters it as post content. */
function cowboy_mcp_elementor_filtered( array $elements ): array {
    $plain = static fn( string $text ): string => (string) preg_replace( '#[\s"\'/;]+#', '', html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
    $out   = [];
    foreach ( $elements as $el ) {
        foreach ( array_diff_key( $el, [ 'elements' => 1 ] ) as $part => $values ) {
            foreach ( is_array( $values ) ? $values : [ $values ] as $key => $value ) {
                $value = [ $value ];
                array_walk_recursive( $value, static function ( $text ) use ( &$out, $plain, $el, $part, $key, $values ): void {
                    if ( is_string( $text ) && $plain( wp_kses_post( $text ) ) !== $plain( $text ) ) {
                        $out[] = cowboy_mcp_elementor_name( $el ) . ": {$part}" . ( is_array( $values ) ? ".{$key}" : '' );
                    }
                } );
            }
        }
        $out = array_merge( $out, cowboy_mcp_elementor_filtered( $el['elements'] ?? [] ) );
    }
    return array_values( array_unique( $out ) );
}

/**
 * Compare a layout with what is stored for it: what is missing goes to $lost, what has another value to $adjusted.
 * Values Elementor adds, and empty ones it leaves out, are neither.
 */
function cowboy_mcp_elementor_compare_elements( array $asked, array $stored, array &$lost, array &$adjusted ): void {
    $next = 0;
    foreach ( $asked as $el ) {
        $name = cowboy_mcp_elementor_name( $el );
        for ( $i = $next; isset( $stored[ $i ] ) && (string) $stored[ $i ]['id'] !== (string) $el['id']; $i++ );
        if ( ! isset( $stored[ $i ] ) ) {
            $lost[] = "{$name} (the whole element)";
            continue;
        }
        $next = $i + 1;
        $own  = array_flip( COWBOY_MCP_ELEMENTOR_OWN_KEYS );
        cowboy_mcp_elementor_compare( array_diff_key( $el, $own ), array_diff_key( $stored[ $i ], $own ), $name . ': ', $lost, $adjusted );
        cowboy_mcp_elementor_compare( cowboy_mcp_elementor_interactions( $el ), cowboy_mcp_elementor_interactions( $stored[ $i ] ), "{$name}: interactions.", $lost, $adjusted );
        cowboy_mcp_elementor_compare_elements( $el['elements'] ?? [], $stored[ $i ]['elements'] ?? [], $lost, $adjusted );
    }
}

function cowboy_mcp_elementor_compare( array $asked, array $stored, string $path, array &$lost, array &$adjusted ): void {
    foreach ( $asked as $key => $value ) {
        $kept  = $stored[ $key ] ?? null;
        $empty = static fn( $v ): bool => is_array( $v ) ? ! $v : '' === (string) $v;
        if ( $empty( $value ) ) {
            continue;
        }
        if ( $empty( $kept ) || ( is_array( $value ) && ! is_array( $kept ) ) ) {
            $lost[] = $path . $key;
        } elseif ( is_array( $value ) ) {
            cowboy_mcp_elementor_compare( $value, $kept, "{$path}{$key}.", $lost, $adjusted );
        } elseif ( is_array( $kept ) || (string) $value !== (string) $kept ) {
            $adjusted[] = $path . $key;
        }
    }
}

/**
 * What a call takes out and Elementor stores all the same: without Pro, for example, the children and settings of a form
 * that is sent without children.
 *
 * @return string[]
 */
function cowboy_mcp_elementor_kept( array $current, array $asked, array $stored ): array {
    [ $had, $want ] = array_map( 'cowboy_mcp_elementor_by_id', [ $current, $asked ] );
    $empty = static fn( $v ): bool => is_array( $v ) ? ! $v : '' === (string) $v;
    $kept  = [];
    $find  = static function ( array $had, array $want, array $have, string $path ) use ( &$find, &$kept, $empty ): void {
        foreach ( $have as $key => $value ) {
            $old = $had[ $key ] ?? null;
            if ( $empty( $value ) || $empty( $old ) ) {
                continue;
            }
            if ( $empty( $want[ $key ] ?? null ) ) {
                if ( $value == $old ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- Keys in any order.
                    $kept[] = $path . $key;
                }
            } elseif ( is_array( $value ) && is_array( $old ) && is_array( $want[ $key ] ) ) {
                $find( $old, $want[ $key ], $value, "{$path}{$key}." );
            }
        }
    };
    $own = array_flip( COWBOY_MCP_ELEMENTOR_OWN_KEYS );
    foreach ( cowboy_mcp_elementor_by_id( $stored ) as $id => $same ) {
        $name = cowboy_mcp_elementor_name( $same[0] );
        if ( ! isset( $had[ $id ] ) ) {
            continue;
        }
        if ( count( $same ) > count( $want[ $id ] ?? [] ) ) {
            $kept[] = "{$name} (the whole element)";
        } elseif ( 1 === count( $same ) ) {
            $find( array_diff_key( $had[ $id ][0], $own ), array_diff_key( $want[ $id ][0], $own ), array_diff_key( $same[0], $own ), "{$name}: " );
            $find( ...[ ...array_map( 'cowboy_mcp_elementor_interactions', [ $had[ $id ][0], $want[ $id ][0], $same[0] ] ), "{$name}: interactions." ] );
        }
    }
    return $kept;
}

/** An element's interactions, which Elementor stores as JSON text, without the ids it gives them. */
function cowboy_mcp_elementor_interactions( array $el ): array {
    $value = $el['interactions'] ?? [];
    $value = is_string( $value ) ? json_decode( $value, true ) : $value;
    $items = is_array( $value ) ? ( $value['items'] ?? array_diff_key( $value, [ 'version' => 1 ] ) ) : [];
    foreach ( (array) $items as $i => $item ) {
        unset( $items[ $i ]['value']['interaction_id'] );
    }
    return (array) $items;
}

/* ================================================================
 *  Saving
 * ================================================================ */

/** Save a plan of cowboy_mcp_elementor_page_plan(). A save that fails or stores something else is put back. */
function cowboy_mcp_elementor_save_page( array $plan ): array|WP_Error {
    $id = $plan['report']['post_id'];
    return Cowboy_MCP_Rollback::or_put_back( 'post', (string) $id, static function () use ( $plan, $id ): array|WP_Error {
        $document = cowboy_mcp_elementor_page_document( $id );
        if ( is_wp_error( $document ) ) {
            return $document;
        }
        try {
            cowboy_mcp_elementor_isolated( $document, static fn() => $document->save( [ 'elements' => $plan['tree'] ] ) );
        } catch ( \Throwable $e ) {
            return new WP_Error( 'elementor_error', 'Elementor could not save the layout: ' . $e->getMessage() . '.' );
        }
        wp_cache_delete( $id, 'post_meta' );
        $stored = cowboy_mcp_elementor_get_content( $id );
        if ( is_wp_error( $stored ) || cowboy_mcp_elementor_comparable( $stored ) !== cowboy_mcp_elementor_comparable( $plan['stored'] ) ) {
            return new WP_Error( 'elementor_error', 'Elementor did not store the layout as sent: another plugin probably changed it during the save.' );
        }
        cowboy_mcp_elementor_mark_change( $id );
        $open = cowboy_mcp_elementor_editor_open( $id ) ? [ 'open_editor' => 'This page seems to be open in an editor right now. Tell the person to reload that editor before they change anything there: it still shows the page without this change.' ] : [];
        return $plan['report'] + $open;
    } );
}

/* ================================================================
 *  A page that is open in Elementor's editor
 * ================================================================ */

/**
 * Refuses a change while somebody has unsaved changes to the page in Elementor's editor. Elementor (read in 4.4.4) knows
 * from the editor's heartbeat and tells through the filter its own MCP tools ask; the signal ends by itself after five
 * minutes. Without that part of Elementor nobody answers, and the change goes ahead.
 */
function cowboy_mcp_elementor_editor_error( int $post_id ): ?WP_Error {
    $error = apply_filters( 'elementor/mcp/pre_execute_guard', null, [ 'post_id' => $post_id ] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Elementor's own hook.
    if ( ! is_wp_error( $error ) ) {
        return null;
    }
    $who = [
        'elementor_editor_unsaved_changes'     => 'Another user has',
        'elementor_own_editor_unsaved_changes' => 'The user this connection works as has',
    ][ $error->get_error_code() ] ?? null;
    return new WP_Error( 'editor_unsaved_changes', $who
        ? "{$who} post #{$post_id} open in the Elementor editor, with unsaved changes. Nothing was changed. Ask them to save or discard those changes in the Elementor editor, then read the page again and repeat the call."
        : "Elementor does not allow a change to post #{$post_id} at the moment: " . $error->get_error_message() . ' Nothing was changed.' );
}

/**
 * Tells Elementor that a page changed outside its editor, as its own MCP tools do: an editor opened earlier asks to be
 * reloaded, and its next save is refused instead of bringing the old version back. Also after an undo.
 */
function cowboy_mcp_elementor_mark_change( int $post_id ): void {
    if ( method_exists( '\Elementor\Modules\Mcp\Utils\Editor_Sync_State', 'set_mcp_mutation' ) ) {
        \Elementor\Modules\Mcp\Utils\Editor_Sync_State::set_mcp_mutation( $post_id );
    }
}

/** Whether anybody has the page open in an editor, by the lock WordPress keeps (wp_check_post_lock() leaves out one's own). */
function cowboy_mcp_elementor_editor_open( int $post_id ): bool {
    $lock = explode( ':', (string) get_post_meta( $post_id, '_edit_lock', true ) );
    return (int) $lock[0] > time() - (int) apply_filters( 'wp_check_post_lock_window', 150 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress's own hook.
}

/**
 * A stored layout without the ids Elementor makes up for new interactions, which are others every time. Numbers, true,
 * false and null become text: for a user without unfiltered_html, Elementor up to 3.29 stores false as "" and true as "1".
 */
function cowboy_mcp_elementor_comparable( array $elements ): array {
    $text = static fn( $value ) => is_scalar( $value ) || null === $value ? (string) $value : $value;
    return array_map( static fn( $el ) => [ 'interactions' => map_deep( cowboy_mcp_elementor_interactions( $el ), $text ), 'elements' => cowboy_mcp_elementor_comparable( $el['elements'] ?? [] ) ] + map_deep( array_diff_key( $el, [ 'elements' => 1 ] ), $text ), $elements );
}

/**
 * Run Elementor code of a save and leave the request as it was, also when it throws: Document::save() changes the number
 * format, the current document, a filter and more, and puts them back only when all goes well.
 */
function cowboy_mcp_elementor_isolated( \Elementor\Core\Base\Document $document, callable $run ): mixed {
    $documents = \Elementor\Plugin::$instance->documents;
    $tags      = \Elementor\Plugin::$instance->dynamic_tags;

    $locale  = setlocale( LC_NUMERIC, 0 );
    $mode    = $tags->get_parsing_mode();
    $user    = get_current_user_id();
    $buffers = ob_get_level();
    // Private: the current document, and those it was switched from.
    $current = array_intersect_key( ( fn() => get_object_vars( $this ) )->call( $documents ), [ 'current_doc' => 1, 'switched_data' => 1 ] );
    try {
        setlocale( LC_NUMERIC, 'C' );
        return $run();
    } finally {
        while ( ob_get_level() > $buffers && ob_end_clean() );
        $document->set_is_saving( false );
        remove_filter( 'wp_save_post_revision_post_has_changed', [ $document, 'handle_revisions_changed' ] );
        ( function () use ( $current ) {
            foreach ( $current as $name => $value ) {
                $this->$name = $value;
            }
        } )->call( $documents );
        $tags->set_parsing_mode( $mode );
        if ( get_current_user_id() !== $user ) {
            wp_set_current_user( $user );
        }
        setlocale( LC_NUMERIC, $locale );
    }
}
