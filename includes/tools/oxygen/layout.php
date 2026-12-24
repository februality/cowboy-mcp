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
    $item['styles'] = (object) cowboy_mcp_oxygen_without_php( (array) ( $o['original'] ?? [] ), $php );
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
