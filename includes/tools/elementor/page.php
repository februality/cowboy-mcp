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
    $plan            = cowboy_mcp_elementor_page_plan( $args );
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
    $blocked = is_wp_error( $document ) ? $document : cowboy_mcp_elementor_editor_error( $id );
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
    $allow   = Cowboy_MCP_Tools::is_clear_yes( $args['allow_unfiltered_html'] ?? false );
    if ( isset( $args['updates'] ) ) {
        $updates = $args['updates'];
        $error   = cowboy_mcp_elementor_updates_error( $updates );
        $tree    = $error ?? cowboy_mcp_elementor_apply_updates( $current, $updates, $allow );
        $tree    = is_wp_error( $tree ) ? $tree : ( cowboy_mcp_elementor_tree_error( $tree ) ?? $tree ); // What the page had may be broken.
        $updated = $error ? 0 : count( array_unique( array_map( 'strval', array_column( $updates, 'id' ) ) ) );
    } else {
        $tree    = $args['elements'];
        $tree    = cowboy_mcp_elementor_tree_error( $tree ) ?? cowboy_mcp_elementor_script_error( $current, $tree, $allow ) ?? $tree;
        $updated = is_wp_error( $tree ) ? 0 : cowboy_mcp_elementor_count( $tree );
    }
    if ( is_wp_error( $tree ) ) {
        return $tree;
    }
    $stored = cowboy_mcp_elementor_predict( $document, $tree );
    if ( is_wp_error( $stored ) ) {
        return $stored;
    }
    $lost = $adjusted = [];
    cowboy_mcp_elementor_compare_elements( $tree, $stored, $lost, $adjusted );
    if ( $lost ) {
        return new WP_Error( 'elementor_would_drop', 'Elementor would not store these parts of the layout, so nothing was saved: ' . cowboy_mcp_elementor_list( $lost ) . '. Correct them, or leave them out on purpose (null removes a setting). Parts you did not send are already on the page, and any save would lose them.' );
    }
    $report = [ 'post_id' => $id, 'updated' => $updated, 'not_found' => [] ];
    if ( $adjusted ) {
        $report['adjusted'] = $adjusted;
    }
    return compact( 'tree', 'stored', 'report' );
}

/** The Elementor document of a page whose layout this user may change. */
function cowboy_mcp_elementor_page_document( int $post_id ): \Elementor\Core\Base\Document|WP_Error {
    $post = get_post( $post_id );
    if ( ! $post || 'revision' === $post->post_type ) {
        return new WP_Error( 'not_found', "Post #{$post_id} not found." );
    }
    if ( \Elementor\Plugin::$instance->kits_manager->is_kit( $post_id ) ) {
        return new WP_Error( 'invalid_params', "Post #{$post_id} is an Elementor kit (the site's global styles), not a page. Use wp_elementor_update_global_styles." );
    }
    if ( 'builder' !== get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
        return new WP_Error( 'not_elementor', "Post #{$post_id} is not using the Elementor builder." );
    }
    $document = \Elementor\Plugin::$instance->documents->get( $post_id, false );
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
 * @param bool  $allow   Whether the caller permits new raw HTML and scripts. Only what changes is judged.
 */
function cowboy_mcp_elementor_apply_updates( array $tree, array $updates, bool $allow ): array|WP_Error {
    $changes = $found = $wrong = [];
    foreach ( $updates as $update ) {
        $changes[ $update['id'] ] = array_replace( $changes[ $update['id'] ] ?? [], $update['settings'] );
    }
    $apply = static function ( array $elements ) use ( &$apply, &$found, &$wrong, $changes ): array {
        foreach ( $elements as &$el ) {
            $id = is_array( $el ) ? ( $el['id'] ?? '' ) : '';
            if ( isset( $changes[ $id ] ) ) {
                $found[ $id ] = ( $found[ $id ] ?? 0 ) + 1;
                $settings     = (array) ( $el['settings'] ?? [] );
                foreach ( $changes[ $id ] as $key => $value ) {
                    // Elementor's widgets rely on the kind of value, for example a link is always an object.
                    if ( null !== $value && ! empty( $settings[ $key ] ) && is_array( $settings[ $key ] ) !== is_array( $value ) ) {
                        $wrong[] = cowboy_mcp_elementor_name( $el ) . ": {$key} (" . ( is_array( $value ) ? 'plain value' : 'list or object' ) . ')';
                    }
                    $settings[ $key ] = $value;
                }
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
    if ( $wrong ) {
        return new WP_Error( 'invalid_params', 'These settings hold another kind of value: ' . cowboy_mcp_elementor_list( $wrong ) . '. Send each one whole, in the form wp_elementor_get_page_content shows it, or null to remove it.' );
    }
    return cowboy_mcp_elementor_script_error( $tree, $new, $allow ) ?? $new;
}

/* ================================================================
 *  Raw HTML and scripts
 * ================================================================ */

/** Refuses raw HTML, custom code and script-capable values the page doesn't have yet, unless the caller permits them. */
function cowboy_mcp_elementor_script_error( array $current, array $new, bool $allow ): ?WP_Error {
    $added = $allow ? [] : array_diff_key( cowboy_mcp_elementor_scripts( $new ), cowboy_mcp_elementor_scripts( $current ) );
    return $added ? new WP_Error( 'unfiltered_html_blocked', 'This adds raw HTML, custom code or script-capable content to the page: ' . cowboy_mcp_elementor_list( array_values( $added ) ) . '. Pass allow_unfiltered_html: true to permit it (this writes unfiltered HTML/JS that runs on the front end).' ) : null;
}

/**
 * Every value of a layout that Elementor may print as script. The key stands for the kind of element, the setting and the
 * value, not for the place in the page or in a list: moving such a value or sending it again adds nothing.
 *
 * @return array<string,string> key => "element: setting"
 */
function cowboy_mcp_elementor_scripts( array $elements ): array {
    $found = [];
    foreach ( $elements as $el ) {
        if ( ! is_array( $el ) ) {
            continue;
        }
        $walk = static function ( $value, array $path ) use ( &$walk, &$found, $el ): void {
            $key = (string) end( $path );
            $raw = ( 'settings' === $path[0] && 2 === count( $path ) && in_array( $key, COWBOY_MCP_ELEMENTOR_RAW_SETTINGS, true ) ) || ( 'styles' === $path[0] && 'custom_css' === $key );
            // Elementor 4 keeps a custom attribute as a name and a value; together they can be an event handler.
            $pair = 'key-value' === ( is_array( $value ) ? $value['$$type'] ?? '' : '' ) ? [ $value['value']['key']['value'] ?? '', $value['value']['value']['value'] ?? '' ] : null;
            $text = $pair ? ' ' . implode( '="', array_map( static fn( $part ) => is_scalar( $part ) ? (string) $part : '', $pair ) ) . '"' : $value;
            if ( ( $raw && ! empty( $value ) ) || ( is_string( $text ) && Cowboy_MCP_Security::value_risk( $text, $key ) > 0 ) ) {
                $names = array_filter( $path, 'is_string' );
                $found[ md5( (string) wp_json_encode( [ $el['widgetType'] ?? $el['elType'] ?? '', array_values( $names ), $value ] ) ) ] = cowboy_mcp_elementor_name( $el ) . ': ' . implode( '.', $names );
            } elseif ( is_array( $value ) ) {
                foreach ( $value as $name => $child ) {
                    $walk( $child, [ ...$path, $name ] );
                }
            }
        };
        foreach ( array_diff_key( $el, [ 'elements' => 1 ] ) as $name => $value ) {
            $walk( $value, [ $name ] );
        }
        $found += cowboy_mcp_elementor_scripts( is_array( $el['elements'] ?? null ) ? $el['elements'] : [] );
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
            return new WP_Error( 'elementor_error', 'Elementor could not save the layout: ' . $e->getMessage() . '. The page is as it was.' );
        }
        wp_cache_delete( $id, 'post_meta' );
        $stored = cowboy_mcp_elementor_get_content( $id );
        if ( is_wp_error( $stored ) || cowboy_mcp_elementor_comparable( $stored ) !== cowboy_mcp_elementor_comparable( $plan['stored'] ) ) {
            return new WP_Error( 'elementor_error', 'Elementor did not store the layout as sent: another plugin probably changed it during the save. The page was put back as it was.' );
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
 * A stored layout without the ids Elementor makes up for new interactions, which are others every time. Numbers become
 * text: older versions store them so for a user without unfiltered_html.
 */
function cowboy_mcp_elementor_comparable( array $elements ): array {
    $text = static fn( $value ) => is_int( $value ) || is_float( $value ) ? (string) $value : $value;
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
