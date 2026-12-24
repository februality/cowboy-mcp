<?php
defined( 'ABSPATH' ) || exit;

/**
 * Oxygen Classic (4.x) layouts: reading, the safety check, working an edit out, saving it.
 *
 * Oxygen keeps a layout twice: _ct_builder_json (what it shows) and _ct_builder_shortcodes (a signed copy).
 * Its save step signs every [oxygen …] tag it finds, and such a tag can call any PHP function. So everything an
 * agent sends goes through cowboy_mcp_oxygen_unsafe() before it gets near a save.
 */

/** Max changes in one wp_oxygen_update_layout call, and max elements it may add. */
const COWBOY_MCP_OXYGEN_MAX_CHANGES = 200;
const COWBOY_MCP_OXYGEN_MAX_ADDED   = 500;

/** Elements that hold other elements directly. */
const COWBOY_MCP_OXYGEN_CONTAINERS = [
    'ct_section', 'ct_div_block', 'ct_new_columns', 'ct_link', 'ct_modal', 'ct_slider', 'ct_slide', 'ct_nestable_shortcode', 'ct_inner_content',
    'oxy_header', 'oxy_header_row', 'oxy_header_left', 'oxy_header_center', 'oxy_header_right', 'oxy_dynamic_list', 'oxy_superbox', 'oxy_toggle',
    'oxy_tabs', 'oxy_tab', 'oxy_tabs_contents', 'oxy_tab_content', 'oxy-product-builder',
];

/** Elements an agent cannot add: the first three run PHP from their settings, ct_selector is internal. */
const COWBOY_MCP_OXYGEN_NOT_ADDABLE = [ 'ct_code_block', 'oxy_posts_grid', 'oxy_comments', 'ct_selector' ];

/** Settings Oxygen runs as PHP. */
const COWBOY_MCP_OXYGEN_PHP_KEYS = [ 'code-php', 'code_php' ];

/** Settings that go out as they are: scripts, stylesheets, raw markup. */
const COWBOY_MCP_OXYGEN_CODE_KEYS = [ 'code-js', 'code_js', 'code-css', 'code_css', 'custom-js', 'custom-css', 'custom-code', 'wrapping_shortcode', 'wrapping_start', 'wrapping_end', 'full_shortcode', 'instance' ];

/** Dynamic data that only prints what a visitor can see anyway. Others can print private fields or run a function. */
const COWBOY_MCP_OXYGEN_PUBLIC_DATA = [
    'title', 'id', 'content', 'excerpt', 'date', 'permalink', 'post_type', 'post_terms', 'terms', 'archive_title', 'archive_description',
    'featured_image', 'featured_image_id', 'featured_image_title', 'featured_image_caption', 'featured_image_alt',
    'comments_link', 'comments_number', 'author', 'author_website_url', 'author_posts_url', 'author_bio', 'author_pic',
];

/* ================================================================
 *  Reading
 * ================================================================ */

/** The stored layout, or null when the post has none in the current format. */
function cowboy_mcp_oxygen_tree( int $post_id ): ?array {
    $tree = json_decode( (string) oxy_get_post_meta( $post_id, 'ct_builder_json', true ), true );
    return is_array( $tree ) && is_array( $tree['children'] ?? null ) ? $tree : null;
}

/** True for a 0..n-1 indexed array (array_is_list() is PHP 8.1). */
function cowboy_mcp_oxygen_is_list( array $v ): bool {
    return array_keys( $v ) === array_keys( array_values( $v ) );
}

/** Every element, parents before their children, as fn( array $node, int $parent, int $position ). */
function cowboy_mcp_oxygen_walk( array $nodes, callable $each, int $parent = 0 ): void {
    foreach ( array_values( $nodes ) as $i => $n ) {
        $each( $n, $parent, $i );
        cowboy_mcp_oxygen_walk( (array) ( $n['children'] ?? [] ), $each, (int) ( $n['id'] ?? 0 ) );
    }
}

/** Settings without the ones that hold PHP; $found tells whether there were any. */
function cowboy_mcp_oxygen_without_php( array $settings, bool &$found ): array {
    foreach ( $settings as $k => $v ) {
        if ( in_array( (string) $k, COWBOY_MCP_OXYGEN_PHP_KEYS, true ) ) {
            $found = $found || '' !== (string) ( is_scalar( $v ) ? $v : 'x' );
            unset( $settings[ $k ] );
        } elseif ( is_array( $v ) ) {
            $settings[ $k ] = cowboy_mcp_oxygen_without_php( $v, $found );
        }
    }
    return $settings;
}

/** Text or a setting that calls a PHP function through Oxygen's dynamic data. */
function cowboy_mcp_oxygen_calls_function( mixed $value ): bool {
    return (bool) preg_match( '/\[\s*oxygen\b[^\]]*(?:phpfunction|=\s*\W{0,3}custom_)/i', is_string( $value ) ? $value : (string) wp_json_encode( $value ) );
}

/** An element holds PHP, or a tag that calls a function. */
function cowboy_mcp_oxygen_has_php( array $node ): bool {
    $found = false;
    cowboy_mcp_oxygen_without_php( (array) ( $node['options'] ?? [] ), $found );
    return $found || cowboy_mcp_oxygen_calls_function( $node['options'] ?? [] );
}

/** One element as the tools show it. */
function cowboy_mcp_oxygen_element( array $n, int $parent, int $position ): array {
    $o    = (array) ( $n['options'] ?? [] );
    $php  = false;
    $item = [ 'id' => (int) ( $n['id'] ?? 0 ), 'type' => (string) ( $n['name'] ?? '' ), 'name' => (string) ( $o['nicename'] ?? '' ), 'parent' => $parent, 'position' => $position ];
    if ( isset( $o['ct_content'] ) && '' !== $o['ct_content'] ) {
        $item['text'] = (string) $o['ct_content'];
    }
    $item['settings'] = (object) cowboy_mcp_oxygen_without_php( (array) ( $o['original'] ?? [] ), $php );
    // Other states (hover …) and breakpoints, under the names update_layout takes.
    foreach ( $o as $k => $v ) {
        if ( is_array( $v ) && ! in_array( $k, [ 'original', 'media', 'classes' ], true ) ) {
            $item['states'][ $k ] = cowboy_mcp_oxygen_without_php( $v, $php );
        }
    }
    if ( ! empty( $o['media'] ) && is_array( $o['media'] ) ) {
        $item['breakpoints'] = cowboy_mcp_oxygen_without_php( $o['media'], $php );
    }
    if ( ! empty( $o['classes'] ) ) {
        $item['classes'] = array_values( (array) $o['classes'] );
    }
    if ( $php || cowboy_mcp_oxygen_has_php( $n ) ) {
        $item['has_php'] = true;
    }
    return $item;
}

/** The layout as a flat list, parents before their children. */
function cowboy_mcp_oxygen_flatten( array $tree ): array {
    $out = [];
    cowboy_mcp_oxygen_walk( $tree['children'], static function ( $n, $parent, $position ) use ( &$out ) {
        $out[] = cowboy_mcp_oxygen_element( $n, $parent, $position );
    } );
    return $out;
}

/* ================================================================
 *  Safety check
 * ================================================================ */

/** Oxygen's dynamic-data tags in a text, without their signature: what two versions of a text are compared by. */
function cowboy_mcp_oxygen_tags( string $text ): array {
    preg_match_all( '/\[oxygen [^\]]*\]/i', $text, $m );
    return array_map( static function ( $tag ) {
        $atts = shortcode_parse_atts( trim( substr( str_replace( '\"', '"', $tag ), 8, -1 ) ) );
        $atts = array_filter( (array) $atts, static fn( $k ) => ! str_starts_with( (string) $k, 'ct_sign' ), ARRAY_FILTER_USE_KEY );
        ksort( $atts );
        return (string) wp_json_encode( $atts );
    }, $m[0] );
}

/** Every string (keys too) in a value. */
function cowboy_mcp_oxygen_strings( mixed $value ): array {
    if ( ! is_array( $value ) ) {
        return is_scalar( $value ) ? [ (string) $value ] : [];
    }
    $out = [];
    foreach ( $value as $k => $v ) {
        $out = array_merge( $out, [ (string) $k ], cowboy_mcp_oxygen_strings( $v ) );
    }
    return $out;
}

/** Why a text cannot be saved because of Oxygen's own tags, or null. $known: tags the element already had. */
function cowboy_mcp_oxygen_tag_problem( string $text, array $known ): ?string {
    // The forms Oxygen or WordPress turns into a bracket later: \u005b, entities, markup in between, slashes.
    $plain = (string) preg_replace_callback( '/\\\\+u([0-9a-f]{4})/i', static fn( $m ) => html_entity_decode( '&#x' . $m[1] . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $text );
    $plain = html_entity_decode( html_entity_decode( $plain, ENT_QUOTES | ENT_HTML5, 'UTF-8' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    foreach ( array_unique( [ $text, $plain, (string) preg_replace( '/<[^>]*>/', '', $plain ), stripslashes( $plain ) ] ) as $form ) {
        if ( preg_match( '/\+\s*oxygen.*\+/is', $form ) ) {
            return 'it holds an encoded Oxygen tag (+oxygen…+)';
        }
        if ( preg_match( '/\[\s*(?:ct|oxy)[_-]/i', $form ) ) {
            return "it holds an Oxygen element written as a shortcode; use the 'add' action instead";
        }
        // A tag that is not closed in this text could be closed by the next setting.
        if ( preg_match_all( '/\[\s*oxygen/i', $form ) !== preg_match_all( '/\[oxygen [^\[\]]*\]/i', $form ) ) {
            return 'it holds an Oxygen tag that is not written as [oxygen data=\'…\']';
        }
        foreach ( cowboy_mcp_oxygen_tags( $form ) as $tag ) {
            if ( in_array( $tag, $known, true ) ) {
                continue;
            }
            $a = (array) json_decode( $tag, true );
            foreach ( [ 'data', 'link' ] as $k ) {
                $data = (string) ( $a[ $k ] ?? '' );
                if ( ( 'data' === $k || isset( $a[ $k ] ) ) && ! in_array( $data, COWBOY_MCP_OXYGEN_PUBLIC_DATA, true ) ) {
                    return "the dynamic data '" . sanitize_text_field( $data ) . "' can run a function or show private data; set it in Oxygen's editor";
                }
            }
            if ( isset( $a['function'] ) || isset( $a['arguments'] ) ) {
                return 'it calls a PHP function';
            }
        }
    }
    return null;
}

/**
 * Why a new value cannot be saved, or null. What did not change is never judged, so a person's own code
 * does not block an edit elsewhere.
 *
 * @param string[] $known Tags the element already had, see cowboy_mcp_oxygen_tags().
 */
function cowboy_mcp_oxygen_unsafe( mixed $new, mixed $old, bool $allow, array $known = [], string $key = '' ): ?string {
    if ( $new === $old && null !== $old ) {
        return null;
    }
    $flag = ' Pass allow_unfiltered_html: true to permit it.';
    if ( in_array( strtolower( $key ), COWBOY_MCP_OXYGEN_PHP_KEYS, true ) ) {
        return "'{$key}' is PHP that runs on the server. Change it in Oxygen's editor.";
    }
    if ( ! $allow && in_array( strtolower( $key ), COWBOY_MCP_OXYGEN_CODE_KEYS, true ) && ! in_array( $new, [ '', null, [] ], true ) ) {
        return "'{$key}' is code that goes out unfiltered.{$flag}";
    }
    if ( 'custom-attributes' === $key && ! $allow ) {
        foreach ( (array) $new as $attribute ) {
            if ( is_array( $attribute ) && preg_match( '/^\s*(?:on|srcdoc|formaction)/i', (string) ( $attribute['name'] ?? '' ) ) ) {
                return "the attribute '" . sanitize_text_field( (string) $attribute['name'] ) . "' can run a script.{$flag}";
            }
        }
    }
    if ( is_array( $new ) ) {
        foreach ( $new as $k => $v ) {
            $why = cowboy_mcp_oxygen_tag_problem( (string) $k, [] ) ?? cowboy_mcp_oxygen_unsafe( $v, is_array( $old ) ? ( $old[ $k ] ?? null ) : null, $allow, $known, is_string( $k ) ? $k : $key );
            if ( null !== $why ) {
                return $why;
            }
        }
        return null;
    }
    if ( ! is_string( $new ) ) {
        return null;
    }
    $why = cowboy_mcp_oxygen_tag_problem( $new, $known );
    if ( null !== $why ) {
        return ( '' === $key ? 'The text' : "'{$key}'" ) . " was refused: {$why}.";
    }
    $hit = $allow ? null : Cowboy_MCP_Security::unsafe_markup( $new, $key );
    return null === $hit ? null : ( '' === $key ? 'The text' : "'{$key}'" ) . " contains '{$hit}'.{$flag}";
}

/* ================================================================
 *  Working an edit out (writes nothing)
 * ================================================================ */

/** The post an edit is for, or why it cannot be edited. */
function cowboy_mcp_oxygen_target( int $post_id ): WP_Post|WP_Error {
    $post = get_post( $post_id );
    if ( ! $post || 'revision' === $post->post_type ) {
        return new WP_Error( 'not_found', "Post #{$post_id} not found." );
    }
    if ( ! current_user_can( 'edit_post', $post_id ) || ! oxygen_vsb_current_user_can_access() ) {
        return new WP_Error( 'forbidden', 'The user this connection works as may not edit this layout in Oxygen.' );
    }
    if ( function_exists( 'is_oxygen_edit_post_locked' ) && is_oxygen_edit_post_locked( $post_id ) ) {
        return new WP_Error( 'editor_open', "Post #{$post_id} is open in Oxygen's editor right now, and saving there would overwrite this change. Nothing was changed. Ask the person to save and close the editor, then read the layout again and repeat the call." );
    }
    if ( null === cowboy_mcp_oxygen_tree( $post_id ) ) {
        return oxy_get_post_meta( $post_id, 'ct_builder_shortcodes', true )
            ? new WP_Error( 'old_oxygen_format', "Post #{$post_id} still has a layout from before Oxygen 4. Open it in Oxygen's editor and save it once, then try again." )
            : new WP_Error( 'not_oxygen_page', "Post #{$post_id} has no Oxygen layout. See wp_oxygen_list_layouts." );
    }
    return $post;
}

/** Oxygen's name for an element type ('Heading'), for the label a new element gets in the editor. */
function cowboy_mcp_oxygen_type_label( string $type ): string {
    foreach ( (array) ( $GLOBALS['oxygen_vsb_components'] ?? [] ) as $component ) {
        if ( is_object( $component ) && ( $component->options['tag'] ?? '' ) === $type && ! empty( $component->options['name'] ) ) {
            return wp_strip_all_tags( (string) $component->options['name'] );
        }
    }
    return ucfirst( trim( str_replace( [ 'ct_', 'oxy_', 'oxy-', '_', '-' ], [ '', '', '', ' ', ' ' ], $type ) ) );
}

/** A layout as [ id => [ node without children, parent, kids ] ]; 0 is the page itself. */
function cowboy_mcp_oxygen_index( array $tree ): array {
    $index = [ 0 => [ 'node' => [], 'parent' => null, 'kids' => [] ] ];
    cowboy_mcp_oxygen_walk( $tree['children'], static function ( $n, $parent ) use ( &$index ) {
        $id = (int) ( $n['id'] ?? 0 );
        unset( $n['children'] );
        $index[ $id ]                = [ 'node' => $n, 'parent' => $parent, 'kids' => [] ];
        $index[ $parent ]['kids'][] = $id;
    } );
    return $index;
}

/** The index as a tree again. Oxygen tells nested elements of one type apart by their depth, so $moved ones get a new one. */
function cowboy_mcp_oxygen_build( array $index, array $moved, int $parent = 0, array $above = [], bool $fresh = false ): array {
    $out = [];
    foreach ( $index[ $parent ]['kids'] as $id ) {
        $n    = $index[ $id ]['node'];
        $type = (string) ( $n['name'] ?? '' );
        $new  = $fresh || isset( $moved[ $id ] );
        if ( $new ) {
            $n['depth'] = ( $above[ $type ] ?? 0 ) + 1;
        }
        $kids = cowboy_mcp_oxygen_build( $index, $moved, $id, [ $type => max( $above[ $type ] ?? 0, (int) ( $n['depth'] ?? 0 ) ) ] + $above, $new );
        if ( $kids ) {
            $n['children'] = $kids;
        }
        $out[] = $n;
    }
    return $out;
}

/** Where a nested element sits in the text around it. */
function cowboy_mcp_oxygen_placeholder( int $id ): string {
    return "<span id=\"ct-placeholder-{$id}\"></span>";
}

/** Why a text does not fit the elements nested in it, or null. */
function cowboy_mcp_oxygen_text_problem( string $text, array $kids ): ?string {
    preg_match_all( '/ct-placeholder-(\d+)/', $text, $m );
    $there = array_map( 'intval', $m[1] );
    foreach ( $kids as $kid ) {
        if ( 1 !== substr_count( $text, cowboy_mcp_oxygen_placeholder( $kid ) ) ) {
            return "keep " . cowboy_mcp_oxygen_placeholder( $kid ) . " in the text exactly once: element {$kid} shows there (or remove that element first)";
        }
    }
    $extra = array_diff( $there, $kids );
    return $extra || count( $there ) !== count( $kids ) ? 'it names an element that is not nested in it: ct-placeholder-' . ( $extra ? reset( $extra ) : $there[0] ) : null;
}

/** Put $values into the settings an element has for a state and breakpoint. Returns why not, or null. */
function cowboy_mcp_oxygen_apply_settings( array &$node, mixed $values, array $change, bool $allow ): ?string {
    if ( ! is_array( $values ) || ( $values && cowboy_mcp_oxygen_is_list( $values ) ) ) {
        return "'settings' must be an object of names and values";
    }
    $state  = (string) ( $change['state'] ?? 'original' );
    $break  = (string) ( $change['breakpoint'] ?? '' );
    $o      = &$node['options'];
    $states = [ 'original', 'hover', 'active', 'focus', 'before', 'after' ];
    $mine   = array_keys( array_filter( $o, static fn( $v, $k ) => is_array( $v ) && ! in_array( $k, [ 'media', 'classes' ], true ), ARRAY_FILTER_USE_BOTH ) );
    if ( ! in_array( $state, array_merge( $states, $mine ), true ) ) {
        return "unknown state '" . sanitize_text_field( $state ) . "'; use one of " . implode( ', ', $states );
    }
    $breaks = array_keys( (array) ( $GLOBALS['media_queries_list'] ?? [] ) );
    if ( '' !== $break && $breaks && ! in_array( $break, $breaks, true ) ) {
        return "unknown breakpoint '" . sanitize_text_field( $break ) . "'; use one of " . implode( ', ', array_diff( $breaks, [ 'default' ] ) );
    }
    $old   = (array) ( '' === $break ? ( $o[ $state ] ?? [] ) : ( $o['media'][ $break ][ $state ] ?? [] ) );
    $known = [];
    foreach ( cowboy_mcp_oxygen_strings( $o ) as $text ) {
        $known = array_merge( $known, cowboy_mcp_oxygen_tags( $text ) );
    }
    $now = $old;
    foreach ( $values as $name => $value ) {
        if ( ! preg_match( '/^[A-Za-z0-9_-]{1,80}$/', (string) $name ) || in_array( $name, [ 'ct_id', 'ct_parent', 'selector' ], true ) ) {
            return "'" . sanitize_text_field( (string) $name ) . "' is not a setting";
        }
        if ( null === $value ) {
            if ( in_array( strtolower( (string) $name ), COWBOY_MCP_OXYGEN_PHP_KEYS, true ) ) {
                return "'{$name}' is PHP that runs on the server. Change it in Oxygen's editor";
            }
            unset( $now[ $name ] );
            continue;
        }
        $value = is_int( $value ) || is_float( $value ) ? (string) $value : ( is_bool( $value ) ? ( $value ? 'true' : 'false' ) : $value ); // The editor stores text.
        $why   = cowboy_mcp_oxygen_unsafe( $value, $old[ $name ] ?? null, $allow, $known, (string) $name );
        if ( null !== $why ) {
            return $why;
        }
        $now[ $name ] = $value;
    }
    if ( '' === $break ) {
        $o[ $state ] = $now;
    } else {
        $o['media'][ $break ][ $state ] = $now;
    }
    return null;
}

/** Text and classes of an update or a new element. Returns why not, or null. */
function cowboy_mcp_oxygen_apply_content( array &$node, array $change, array $kids, bool $allow ): ?string {
    if ( array_key_exists( 'text', $change ) ) {
        if ( ! is_string( $change['text'] ) ) {
            return "'text' must be a string";
        }
        $old   = $node['options']['ct_content'] ?? null;
        $known = is_string( $old ) ? cowboy_mcp_oxygen_tags( $old ) : [];
        $why   = cowboy_mcp_oxygen_text_problem( $change['text'], $kids ) ?? cowboy_mcp_oxygen_unsafe( $change['text'], $old, $allow, $known );
        if ( null !== $why ) {
            return $why;
        }
        $node['options']['ct_content'] = $change['text'];
    }
    if ( array_key_exists( 'classes', $change ) ) {
        foreach ( (array) $change['classes'] as $class ) {
            if ( ! is_string( $class ) || ! preg_match( '/^-?[A-Za-z_][\w-]*$/', $class ) ) {
                return "'classes' must be a list of CSS class names";
            }
        }
        $node['options']['classes'] = array_values( array_unique( (array) $change['classes'] ) );
    }
    return null;
}

/** Add an element and its children to the index. Returns its id, or why not. */
function cowboy_mcp_oxygen_add_element( array &$index, array $spec, int $parent, ?int $position, int $post_id, bool $allow, array &$refs, int &$left ): int|string {
    $type = (string) ( $spec['type'] ?? '' );
    if ( in_array( $type, COWBOY_MCP_OXYGEN_NOT_ADDABLE, true ) ) {
        return "'{$type}' can hold PHP code; add it in Oxygen's editor";
    }
    if ( ! isset( $GLOBALS['oxygen_registered_elements'][ $type ] ) ) {
        return "unknown element type '" . sanitize_text_field( $type ) . "'";
    }
    if ( --$left < 0 ) {
        return 'one call may add ' . COWBOY_MCP_OXYGEN_MAX_ADDED . ' elements';
    }
    $id   = max( array_filter( array_keys( $index ), static fn( $i ) => $i < 100000 ) ) + 1; // Oxygen numbers from 100000 itself while it shows a template.
    $slug = str_replace( [ 'ct_', 'oxy_', 'oxy-' ], [ '', '_', '-' ], $type );
    $node = [
        'id'      => $id,
        'name'    => $type,
        'options' => [ 'ct_id' => $id, 'ct_parent' => $parent, 'selector' => "{$slug}-{$id}-{$post_id}", 'nicename' => cowboy_mcp_oxygen_type_label( $type ) . " (#{$id})", 'original' => [] ],
        'depth'   => 1,
    ];
    $why = cowboy_mcp_oxygen_apply_content( $node, $spec, [], $allow ) ?? cowboy_mcp_oxygen_apply_settings( $node, $spec['settings'] ?? [], $spec, $allow );
    if ( null !== $why ) {
        return $why;
    }
    if ( 'ct_reusable' === $type && (int) ( $node['options']['view_id'] ?? $node['options']['original']['view_id'] ?? 0 ) === $post_id ) {
        return 'a reusable part cannot show itself';
    }
    $index[ $id ] = [ 'node' => $node, 'parent' => $parent, 'kids' => [] ];
    array_splice( $index[ $parent ]['kids'], $position ?? count( $index[ $parent ]['kids'] ), 0, [ $id ] );
    if ( isset( $spec['ref'] ) ) {
        $refs[ (string) $spec['ref'] ] = $id;
    }
    $children = $spec['children'] ?? [];
    if ( $children && ! in_array( $type, COWBOY_MCP_OXYGEN_CONTAINERS, true ) ) {
        return "a {$type} cannot hold other elements";
    }
    foreach ( (array) $children as $child ) {
        $got = is_array( $child ) ? cowboy_mcp_oxygen_add_element( $index, $child, $id, null, $post_id, $allow, $refs, $left ) : 'each child must be an object with a type';
        if ( is_string( $got ) ) {
            return $got;
        }
    }
    return $id;
}

/**
 * What a wp_oxygen_update_layout call would do: [ 'tree' => …, 'report' => … ], or the reason it is refused.
 * The refusal check, the preview and the save all use this.
 */
function cowboy_mcp_oxygen_layout_plan( array $args ): array|WP_Error {
    $post_id = (int) ( $args['post_id'] ?? 0 );
    $post    = cowboy_mcp_oxygen_target( $post_id );
    if ( is_wp_error( $post ) ) {
        return $post;
    }
    $changes = $args['changes'] ?? null;
    if ( ! is_array( $changes ) || ! $changes || ! cowboy_mcp_oxygen_is_list( $changes ) || count( $changes ) > COWBOY_MCP_OXYGEN_MAX_CHANGES ) {
        return new WP_Error( 'invalid_changes', "'changes' must be a list of 1 to " . COWBOY_MCP_OXYGEN_MAX_CHANGES . ' changes.' );
    }
    $allow  = ! empty( $args['allow_unfiltered_html'] );
    $tree   = cowboy_mcp_oxygen_tree( $post_id );
    $index  = cowboy_mcp_oxygen_index( $tree );
    $refs   = [];
    $moved  = [];
    $done   = [ 'updated' => [], 'added' => [], 'moved' => [], 'removed' => [] ];
    $left   = COWBOY_MCP_OXYGEN_MAX_ADDED;
    $no     = static fn( int $i, string $why ) => new WP_Error( str_contains( $why, 'allow_unfiltered_html' ) ? 'unfiltered_html_blocked' : 'invalid_changes', "changes[{$i}]: " . rtrim( $why, '.' ) . '. Nothing was changed.' );
    $find   = static function ( mixed $id ) use ( &$index, &$refs ): ?int {
        $id = is_string( $id ) && isset( $refs[ $id ] ) ? $refs[ $id ] : $id;
        return is_numeric( $id ) && isset( $index[ (int) $id ] ) ? (int) $id : null;
    };
    $detach = static function ( int $id ) use ( &$index, &$moved ): void {
        $parent = $index[ $id ]['parent'];
        $index[ $parent ]['kids'] = array_values( array_diff( $index[ $parent ]['kids'], [ $id ] ) );
        if ( isset( $index[ $parent ]['node']['options']['ct_content'] ) ) {
            $index[ $parent ]['node']['options']['ct_content'] = str_replace( cowboy_mcp_oxygen_placeholder( $id ), '', $index[ $parent ]['node']['options']['ct_content'] );
        }
    };
    foreach ( $changes as $i => $c ) {
        $action = is_array( $c ) ? (string) ( $c['action'] ?? '' ) : '';
        if ( ! in_array( $action, [ 'update', 'add', 'move', 'remove' ], true ) ) {
            return $no( $i, "'action' must be update, add, move or remove" );
        }
        $id = 'add' === $action ? null : $find( $c['id'] ?? null );
        if ( 'add' !== $action && ! $id ) {
            return $no( $i, "there is no element '" . sanitize_text_field( is_scalar( $c['id'] ?? null ) ? (string) $c['id'] : '' ) . "'; read the layout with wp_oxygen_get_layout" );
        }
        if ( isset( $c['position'] ) && ( ! is_int( $c['position'] ) || $c['position'] < 0 ) ) {
            return $no( $i, "'position' must be 0 or more" );
        }
        if ( in_array( $action, [ 'add', 'move' ], true ) ) {
            $parent = $find( $c['parent'] ?? null );
            if ( null === $parent ) {
                return $no( $i, "'parent' must be an element of this layout, or 0 for the page itself" );
            }
            if ( $parent && ! in_array( $index[ $parent ]['node']['name'] ?? '', COWBOY_MCP_OXYGEN_CONTAINERS, true ) ) {
                return $no( $i, 'a ' . ( $index[ $parent ]['node']['name'] ?? '' ) . ' cannot hold other elements' );
            }
        }
        switch ( $action ) {
            case 'update':
                if ( ! array_intersect( [ 'text', 'settings', 'classes' ], array_keys( $c ) ) ) {
                    return $no( $i, 'an update needs text, settings or classes' );
                }
                $why = cowboy_mcp_oxygen_apply_content( $index[ $id ]['node'], $c, $index[ $id ]['kids'], $allow );
                if ( null === $why && array_key_exists( 'settings', $c ) ) {
                    $why = cowboy_mcp_oxygen_apply_settings( $index[ $id ]['node'], $c['settings'], $c, $allow );
                }
                if ( null !== $why ) {
                    return $no( $i, $why );
                }
                $done['updated'][] = $id;
                break;

            case 'add':
                $got = cowboy_mcp_oxygen_add_element( $index, $c, $parent, $c['position'] ?? null, $post_id, $allow, $refs, $left );
                if ( is_string( $got ) ) {
                    return $no( $i, $got );
                }
                $moved[ $got ]   = true;
                $done['added'][] = [ 'id' => $got ] + ( isset( $c['ref'] ) ? [ 'ref' => (string) $c['ref'] ] : [] );
                break;

            case 'move':
                for ( $up = $parent; $up; $up = $index[ $up ]['parent'] ) {
                    if ( $up === $id ) {
                        return $no( $i, 'an element cannot be moved into itself' );
                    }
                }
                $detach( $id );
                array_splice( $index[ $parent ]['kids'], $c['position'] ?? count( $index[ $parent ]['kids'] ), 0, [ $id ] );
                $index[ $id ]['parent']                       = $parent;
                $index[ $id ]['node']['options']['ct_parent'] = $parent;
                $moved[ $id ]                                 = true;
                $done['moved'][]                              = $id;
                break;

            case 'remove':
                $detach( $id );
                $gone = [ $id ];
                while ( $gone ) {
                    $next              = array_pop( $gone );
                    $gone              = array_merge( $gone, $index[ $next ]['kids'] );
                    $done['removed'][] = $next;
                    unset( $index[ $next ] );
                }
                break;
        }
    }
    $new             = $tree;
    $new['children'] = cowboy_mcp_oxygen_build( $index, $moved );
    $report          = [ 'post_id' => $post_id, 'title' => $post->post_title ];
    foreach ( $done as $what => $list ) {
        if ( $list ) {
            $report[ $what ] = array_values( array_unique( $list, SORT_REGULAR ) );
        }
    }
    $report['elements'] = count( $index ) - 1;
    if ( 'ct_template' === $post->post_type ) {
        $report['note'] = 'This is a template: every page that uses it changes.';
    }
    return [ 'tree' => $new, 'report' => $report, 'removes' => (bool) $done['removed'] ];
}

/** PRE_DISPATCH: refuse what the save would refuse. */
function cowboy_mcp_oxygen_check_layout( array $args ): array|WP_Error {
    $plan = cowboy_mcp_oxygen_layout_plan( $args );
    return is_wp_error( $plan ) ? $plan : $args;
}

/* ================================================================
 *  Saving
 * ================================================================ */

/** A layout without the signatures Oxygen renews on every save, to compare two versions. */
function cowboy_mcp_oxygen_comparable( mixed $value ): mixed {
    if ( is_array( $value ) ) {
        return array_map( 'cowboy_mcp_oxygen_comparable', $value );
    }
    return is_string( $value ) ? preg_replace_callback( '/\[oxygen [^\]]*\]/i', static fn( $m ) => (string) wp_json_encode( cowboy_mcp_oxygen_tags( $m[0] ) ), $value ) : $value;
}

/** Oxygen's CSS file of one post. False when Oxygen should have written it and could not. */
function cowboy_mcp_oxygen_rebuild_css( int $post_id ): bool {
    global $oxygen_doing_oxygen_elements;
    $doing = $oxygen_doing_oxygen_elements;
    $level = ob_get_level();
    try {
        return false !== oxygen_vsb_cache_page_css( $post_id );
    } catch ( \Throwable $e ) {
        return false;
    } finally {
        while ( ob_get_level() > $level ) {
            ob_end_clean();
        }
        $GLOBALS['oxygen_vsb_css_caching_active'] = false; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Oxygen's own.
        $oxygen_doing_oxygen_elements             = $doing; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Oxygen's own: left on, it makes the next save skip encoding the code settings.
    }
}

/** Save a layout the way Oxygen's editor does (ct_save_components_tree_as_post(), read in 4.9.8). */
function cowboy_mcp_oxygen_store( int $post_id, array $tree ): bool|WP_Error {
    $GLOBALS['oxygen_doing_oxygen_elements'] = false; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Oxygen's own.
    $encoded             = $tree;
    $encoded['children'] = ct_base64_encode_decode_tree( $encoded['children'] );
    $shortcodes          = $tree['children'] ? components_json_to_shortcodes( (string) wp_json_encode( $encoded ) ) : '';
    $json                = wp_json_encode( $tree, JSON_UNESCAPED_UNICODE );
    if ( ! is_string( $shortcodes ) || ! is_string( $json ) || ( $tree['children'] && '' === $shortcodes ) ) {
        return new WP_Error( 'oxygen_error', 'Oxygen could not build the layout.' );
    }
    Oxygen_Revisions::create_revision( $post_id );
    oxy_update_post_meta( $post_id, 'ct_builder_shortcodes', $shortcodes );
    $json = preg_replace_callback( '/\[oxygen ([^\]]*)\]/i', 'ct_sign_oxy_dynamic_shortcode', $json );
    oxy_update_post_meta( $post_id, 'ct_builder_json', addslashes( $json ) );
    do_action( 'save_post', $post_id, get_post( $post_id ), true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core's hook; Oxygen's editor fires it too, page caches listen.
    wp_cache_delete( $post_id, 'post_meta' );
    if ( cowboy_mcp_oxygen_comparable( cowboy_mcp_oxygen_tree( $post_id ) ) !== cowboy_mcp_oxygen_comparable( json_decode( (string) wp_json_encode( $tree ), true ) ) ) {
        return new WP_Error( 'oxygen_error', 'Oxygen did not store the layout as sent: another plugin probably changed it during the save.' );
    }
    if ( ! cowboy_mcp_oxygen_rebuild_css( $post_id ) ) {
        return new WP_Error( 'oxygen_error', "Oxygen could not write the page's CSS file. Check that wp-content/uploads/oxygen/css is writable." );
    }
    return true;
}

/** Save a plan of cowboy_mcp_oxygen_layout_plan(). A save that fails or stores something else is put back. */
function cowboy_mcp_oxygen_save( array $plan ): array|WP_Error {
    $id = $plan['report']['post_id'];
    return Cowboy_MCP_Rollback::or_put_back( 'post', (string) $id, static function () use ( $plan, $id ): array|WP_Error {
        try {
            $saved = cowboy_mcp_oxygen_store( $id, $plan['tree'] );
        } catch ( \Throwable $e ) {
            $saved = new WP_Error( 'oxygen_error', 'Oxygen could not save the layout: ' . $e->getMessage() . '.' );
        }
        return is_wp_error( $saved ) ? $saved : $plan['report'];
    } );
}

/* ================================================================
 *  Global colors and fonts
 * ================================================================ */

/** What a wp_oxygen_update_global_styles call would do: [ option, value, changed ], or the reason it is refused. */
function cowboy_mcp_oxygen_styles_plan( array $args ): array|WP_Error {
    if ( ! oxygen_vsb_current_user_can_full_access() || ! current_user_can( 'manage_options' ) ) {
        return new WP_Error( 'forbidden', "The user this connection works as may not change Oxygen's global styles." );
    }
    $no = static fn( string $why ) => new WP_Error( 'invalid_styles', "{$why} Nothing was changed." );
    if ( empty( $args['colors'] ) === empty( $args['fonts'] ) ) {
        return $no( 'Pass colors or fonts, one of the two per call.' );
    }
    if ( function_exists( 'is_oxygen_edit_post_locked' ) && is_oxygen_edit_post_locked() ) {
        return new WP_Error( 'editor_open', "Oxygen's editor is open right now, and saving there would overwrite this change. Nothing was changed. Ask the person to save and close the editor, then repeat the call." );
    }
    $changed = [];
    if ( ! empty( $args['fonts'] ) ) {
        $value = ct_get_global_settings();
        foreach ( (array) $args['fonts'] as $name => $family ) {
            if ( ! isset( $value['fonts'][ $name ] ) ) {
                return $no( "There is no global font '" . sanitize_text_field( (string) $name ) . "'. There are: " . implode( ', ', array_keys( (array) $value['fonts'] ) ) . '.' );
            }
            if ( ! is_string( $family ) || ! preg_match( '/^[\p{L}\p{N}][\p{L}\p{N} _-]{0,99}$/u', $family ) ) {
                return $no( "'{$name}' needs the name of one font family." );
            }
            $value['fonts'][ $name ] = $family;
            $changed[]               = (string) $name;
        }
        return [ 'option' => 'ct_global_settings', 'value' => $value, 'changed' => $changed ];
    }
    $value = oxy_get_global_colors();
    foreach ( (array) $args['colors'] as $color ) {
        $css = is_array( $color ) ? trim( (string) ( $color['value'] ?? '' ) ) : '';
        if ( ! preg_match( '/^(?:#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})|(?:rgb|hsl)a?\([0-9.,%\/ deg]+\)|[a-z]{3,30})$/i', $css ) ) {
            return $no( "Each color needs a 'value' such as #1a2b3c or rgba(0,0,0,0.5)." );
        }
        if ( isset( $color['id'] ) ) {
            $at = array_search( (int) $color['id'], array_map( static fn( $c ) => (int) $c['id'], $value['colors'] ), true );
            if ( false === $at ) {
                return $no( 'There is no global color ' . (int) $color['id'] . '. See wp_oxygen_get_global_styles.' );
            }
            $value['colors'][ $at ]['value'] = $css;
            $changed[]                       = (int) $color['id'];
            continue;
        }
        $name = sanitize_text_field( (string) ( $color['name'] ?? '' ) );
        if ( '' === $name ) {
            return $no( "A color needs the 'id' of an existing one, or a 'name' to add it." );
        }
        $id                       = max( [ (int) $value['colorsIncrement'], ...array_map( static fn( $c ) => (int) $c['id'], $value['colors'] ) ] ) + 1;
        $value['colorsIncrement'] = $id;
        $value['colors'][]        = [ 'id' => $id, 'name' => $name, 'value' => $css, 'set' => (int) ( $value['sets'][0]['id'] ?? 0 ) ];
        $changed[]                = $id;
    }
    return [ 'option' => 'oxygen_vsb_global_colors', 'value' => $value, 'changed' => $changed ];
}

/** PRE_DISPATCH: refuse what the save would refuse. */
function cowboy_mcp_oxygen_check_styles( array $args ): array|WP_Error {
    $plan = cowboy_mcp_oxygen_styles_plan( $args );
    return is_wp_error( $plan ) ? $plan : $args;
}

/** Max pages whose CSS is rebuilt at once after a color change. */
const COWBOY_MCP_OXYGEN_MAX_REBUILD = 100;

/**
 * CSS after a change of global colors or fonts, also after its undo. Pages write the colors they use into
 * their own CSS file, so those are rebuilt too. Returns how many pages are left for Oxygen's own button.
 */
function cowboy_mcp_oxygen_rebuild_global_css( string $option ): int {
    global $wpdb, $oxygen_vsb_global_colors;
    $left = 0;
    if ( 'oxygen_vsb_global_colors' === $option ) {
        $oxygen_vsb_global_colors = oxy_get_global_colors(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Oxygen's own.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $ids  = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_ct_builder_json' AND p.post_type <> 'revision' AND p.post_status <> 'trash' AND m.meta_value LIKE %s", '%' . $wpdb->esc_like( 'color(' ) . '%' ) );
        $left = max( 0, count( $ids ) - COWBOY_MCP_OXYGEN_MAX_REBUILD );
        foreach ( array_slice( $ids, 0, COWBOY_MCP_OXYGEN_MAX_REBUILD ) as $id ) {
            $left += cowboy_mcp_oxygen_rebuild_css( (int) $id ) ? 0 : 1;
        }
        update_option( 'oxygen_global_colors_cache_update_required', $left > 0 ); // Oxygen's own notice asks to regenerate the rest.
    }
    oxygen_vsb_cache_universal_css();
    return $left;
}
