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

const COWBOY_MCP_OXYGEN_TEXT_AND_CHILDREN = 'an element that has a text cannot hold other elements, they would not show; put the text into a ct_text_block next to them';

/** Elements that hold other elements directly. Not ct_nestable_shortcode: WordPress runs what it holds as shortcodes. */
const COWBOY_MCP_OXYGEN_CONTAINERS = [
    'ct_section', 'ct_div_block', 'ct_new_columns', 'ct_link', 'ct_modal', 'ct_slider', 'ct_slide', 'ct_inner_content',
    'oxy_header', 'oxy_header_row', 'oxy_header_left', 'oxy_header_center', 'oxy_header_right', 'oxy_dynamic_list', 'oxy_superbox', 'oxy_toggle',
    'oxy_tabs', 'oxy_tab', 'oxy_tabs_contents', 'oxy_tab_content', 'oxy-product-builder',
];

/**
 * Elements an agent can add: Oxygen's own, read in 4.9.8. Left out are those that run PHP (ct_code_block, oxy_posts_grid,
 * oxy_comments), show a layout inside a layout and so could loop (ct_reusable, ct_inner_content), or only work with a
 * setup made in the editor. Add-ons' elements are left out too, nobody has read what theirs do.
 */
const COWBOY_MCP_OXYGEN_ADDABLE = [
    'ct_section', 'ct_div_block', 'ct_new_columns', 'ct_headline', 'ct_text_block', 'oxy_rich_text', 'ct_link', 'ct_link_text', 'ct_link_button',
    'ct_image', 'ct_video', 'ct_fancy_icon', 'ct_svg_icon', 'ct_shortcode', 'ct_modal', 'ct_slider', 'ct_slide',
    'oxy_header', 'oxy_header_row', 'oxy_header_left', 'oxy_header_center', 'oxy_header_right', 'oxy_nav_menu', 'oxy_social_icons', 'oxy_search_form',
    'oxy_icon_box', 'oxy_testimonial', 'oxy_pricing_box', 'oxy_progress_bar', 'oxy_superbox', 'oxy_toggle', 'oxy_gallery', 'oxy_map',
    'oxy_tabs', 'oxy_tab', 'oxy_tabs_contents', 'oxy_tab_content',
];

/** Oxygen's other elements. For any other type, allow_unfiltered_html does not open the settings: one of them could be PHP. */
const COWBOY_MCP_OXYGEN_OWN = [
    'ct_code_block', 'ct_data_comment_form', 'ct_inner_content', 'ct_li', 'ct_nestable_shortcode', 'ct_reusable', 'ct_sidebar', 'ct_span', 'ct_widget',
    'oxy_comment_form', 'oxy_comments', 'oxy_dynamic_list', 'oxy_login_form', 'oxy_posts_grid', 'oxy_soundcloud',
];

/** Settings Oxygen runs as PHP. */
const COWBOY_MCP_OXYGEN_PHP_KEYS = [ 'code-php', 'code_php' ];

/** The kinds of settings, matched on the lower-case name with - for _ (Oxygen reads both forms). */
const COWBOY_MCP_OXYGEN_KEY_NEVER = '/^(?:global)?conditions?|^(?:wp-)?query|^wrapping-|^(?:ct-.*|selector|activeselector|nicename|view-id|class-name|id-base|pretty-name)$/';
const COWBOY_MCP_OXYGEN_KEY_CODE  = '/^(?:code|custom)-(?:js|css|code)$|(?:^|-)(?:js|javascript|script|html|custom-shape)$|^(?:full-shortcode|instance)$/';
const COWBOY_MCP_OXYGEN_KEY_TEXT  = '/^(?:icon-box-(?:heading|text)|testimonial-(?:text|author|author-info)|pricing-box-(?:content|package-(?:title|subtitle|regular))|progress-bar-(?:left|right)-text)$/';

/** HTML and attributes that cannot run anything, for texts, the 'tag' setting and custom attributes. */
const COWBOY_MCP_OXYGEN_HTML_TAGS  = '/^(?:a|abbr|address|article|aside|b|bdi|bdo|blockquote|br|button|caption|cite|code|dd|del|details|div|dl|dt|em|figcaption|figure|footer|h[1-6]|header|hr|i|img|ins|kbd|label|li|main|mark|nav|ol|p|picture|pre|q|s|samp|section|small|span|strong|sub|summary|sup|table|tbody|td|tfoot|th|thead|time|tr|u|ul|var|wbr)$/';
const COWBOY_MCP_OXYGEN_HTML_ATTRS = '/^(?:aria-[a-z-]+|data-(?!wp-)[a-z0-9_-]+|alt|cite|class|colspan|align|datetime|decoding|dir|download|fetchpriority|height|href|hreflang|id|itemprop|itemscope|itemtype|lang|loading|rel|reversed|role|rowspan|scope|sizes|src|srcset|start|style|tabindex|target|title|type|width)$/';

/** Functions a style may use; any other name before a bracket could be script. */
const COWBOY_MCP_OXYGEN_CSS_FUNCTIONS = '/(?<![\w-])(?:calc|min|max|clamp|var|env|rgba?|hsla?|color|url|(?:repeating-)?(?:linear|radial|conic)-gradient|(?:translate|rotate|scale)(?:x|y|z|3d)?|skew[xy]?|matrix(?:3d)?|perspective|blur|brightness|contrast|drop-shadow|grayscale|hue-rotate|invert|opacity|saturate|sepia|cubic-bezier|steps|minmax|repeat|fit-content)\(/i';

/** Dynamic data that only prints what a visitor can see anyway. Others can print private fields or run a function. */
const COWBOY_MCP_OXYGEN_PUBLIC_DATA = [
    'title', 'id', 'content', 'excerpt', 'date', 'permalink', 'post_type', 'post_terms', 'terms', 'archive_title', 'archive_description',
    'featured_image', 'featured_image_id', 'featured_image_title', 'featured_image_caption', 'featured_image_alt',
    'comments_link', 'comments_number', 'author', 'author_website_url', 'author_posts_url', 'author_bio', 'author_pic',
];

/** The dynamic data an agent may add to a text: what a page is, not what somebody wrote in it. */
const COWBOY_MCP_OXYGEN_DATA_IN_TEXT = [
    'id', 'permalink', 'date', 'post_type', 'featured_image', 'featured_image_id', 'comments_link', 'comments_number',
    'author_website_url', 'author_posts_url', 'author_pic', 'title', 'author', 'terms', 'archive_title',
];

/** The dynamic data that may sit in a setting an agent changes: it resolves to an id or an address, never to free text a visitor or an agent could fill with markup. */
const COWBOY_MCP_OXYGEN_DATA_IN_SETTING = [ 'id', 'permalink', 'featured_image', 'featured_image_id', 'comments_link', 'author_posts_url', 'author_website_url', 'author_pic' ];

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

/** What an element already holds and may keep: Oxygen's tags, and other shortcodes as they are written. */
function cowboy_mcp_oxygen_known( mixed $old ): array {
    $known = [];
    foreach ( cowboy_mcp_oxygen_strings( $old ) as $text ) {
        foreach ( cowboy_mcp_oxygen_forms( $text ) as $form ) {
            if ( preg_match_all( '/\[[^\[\]]+\]/', $form, $m ) ) {
                $known = array_merge( $known, cowboy_mcp_oxygen_tags( $form ), $m[0] );
            }
        }
    }
    return $known;
}

/**
 * What esc_url() takes out of an address, and [embed] sends all it holds through esc_url() before the other shortcodes run. A blank
 * is not in the list, it becomes %20. The single quote is: esc_url() writes it as an entity, so it holds nothing together after that.
 */
const COWBOY_MCP_OXYGEN_DROPPED = '"\'<>\\\\^`{}\x00-\x1f\x7f';

/**
 * Whether $name is one of Oxygen's elements. Its own and its add-ons' go through add_oxygen_element(), on every request that shows a
 * page; "_2" and so on are the same element inside itself. Without that list every name with the right start counts, and so does
 * "oxy-", the start all add-ons' elements get, unless only what runs now is asked for.
 */
function cowboy_mcp_oxygen_is_element( string $name, bool $only_now = false ): bool {
    $list = $GLOBALS['oxygen_registered_elements'] ?? null;
    $run  = $GLOBALS['shortcode_tags'][ $name ] ?? null;
    $name = (string) preg_replace( '/_\d+$/', '', $name );
    return ! is_array( $list ) || ! isset( $list['ct_code_block'] ) || isset( $list[ $name ] )
        || in_array( $name, COWBOY_MCP_OXYGEN_ADDABLE, true ) || in_array( $name, COWBOY_MCP_OXYGEN_OWN, true )
        || ( ! $only_now && str_starts_with( $name, 'oxy-' ) )
        || ( is_array( $run ) && is_object( $run[0] ?? null ) && ( is_a( $run[0], 'CT_Component' ) || is_a( $run[0], 'OxygenElement' ) ) );
}

/** Where the last ">", "]" and "=" are, and the last "[" with a "/" before the next bracket; -1 for none. Once per text, so that a long one stays quick. */
function cowboy_mcp_oxygen_last( string $text ): array {
    $closer = -1;
    for ( $p = strrpos( $text, '/' ), $size = strlen( $text ); false !== $p; $p = strrpos( $text, '/', $end - $size ) ) {
        $open = strrpos( $text, '[', $p - $size );
        $end  = strrpos( $text, ']', $p - $size );
        if ( false !== $open && ( false === $end || $open > $end ) ) {
            $closer = $open;
            break;
        }
        if ( false === $end ) {
            break;
        }
    }
    $last = static fn( string $c ) => false === ( $at = strrpos( $text, $c ) ) ? -1 : $at;
    return [ '>' => $last( '>' ), ']' => $last( ']' ), '=' => $last( '=' ), 'closer' => $closer ];
}

/** Elements that WordPress can take out together with what is in them, or with all that follows: kses does since 7.2 where they are not allowed, and wp_strip_all_tags() always did with the first two. */
const COWBOY_MCP_OXYGEN_TAKES_CONTENT = 'script|style|iframe|no(?:embed|frames|script)|plaintext|xmp|svg|math|template|textarea|title';

/**
 * How much of the text at a "<" or "[" WordPress takes out as one tag, comment or shortcode: 0 when it stays, null when its functions
 * do not agree. Only plain ones, which all of them read alike, have a length.
 */
function cowboy_mcp_oxygen_taken_out( string $text, int $at, array $last ): ?int {
    if ( '<' === $text[ $at ] ) {
        if ( $last['>'] < $at ) {
            return 0; // Never closed: it stays, or takes all that follows with it.
        }
        return preg_match( '/\G<(?:(?:\/(?!script|style)|(?!' . COWBOY_MCP_OXYGEN_TAKES_CONTENT . '))[a-z][a-z0-9]*(?:\s+(?!data-fn)[a-z][a-z-]*(?:="[^"<>\\\\]*"|=\'[^\'"<>\\\\]*\'|=[\w#.:-]+)?)*\s*\/?|!--(?!\s*\/?wp:)[^<>"\'\\\\]*--)>/i', $text, $m, 0, $at ) ? strlen( $m[0] ) : null;
    }
    if ( $last[']'] < $at || preg_match( '/\G\[(?:$|\d+(?![\w<\[%&' . COWBOY_MCP_OXYGEN_DROPPED . '-])|[^\w\/<\[%\\\\\x00-\x08\x0b\x0c\x0e-\x1f\x7f])/i', $text, $m, 0, $at ) ) {
        return 0; // Not a shortcode.
    }
    return preg_match( '/\G\[\/?([\w-]+)[^\[\]<]*\]/', $text, $m, 0, $at ) && $last['closer'] < $at + strlen( $m[0] ) ? strlen( $m[0] ) : null;
}

/**
 * Where a text can go on at the start tag of an element that WordPress may take out with its content, such as an icon in brackets:
 * right behind the tag, or behind the whole element. Null when the element is not plain enough to tell where it ends.
 */
function cowboy_mcp_oxygen_goes_on( string $text, int $at ): ?array {
    $rest = '(?:\s+[a-z][\w:-]*(?:="[^"<>]*"|=\'[^\'<>]*\'|=[\w#.:-]+)?)*\s*\/?>';
    if ( ! preg_match( '/\G<(?!script|style)(' . COWBOY_MCP_OXYGEN_TAKES_CONTENT . ")$rest/i", $text, $m, 0, $at ) || ! preg_match( "/<\/{$m[1]}>/i", $text, $end, PREG_OFFSET_CAPTURE, $at + strlen( $m[0] ) ) ) {
        return null;
    }
    $from = $at + strlen( $m[0] );
    $in   = preg_replace( "/<\/?(?!{$m[1]}|(?:b|big|blockquote|body|br|center|code|dd|div|dl|dt|em|embed|font|h[1-6]|head|hr|i|img|li|listing|menu|meta|nobr|ol|p|pre|ruby|s|small|span|strike|strong|sub|sup|table|tt|u|ul|var)[\s\/>])[a-z][\w:-]*$rest/i", '', substr( $text, $from, $end[0][1] - $from ) ); // Those tags end a picture or a formula.
    return null === $in || str_contains( $in, '<' ) ? null : [ $from, $end[0][1] + strlen( $end[0][0] ) ];
}

/** Whether what follows "[oxygen" up to its "]" asks for dynamic data. Without data='…' Oxygen gives nothing, so "[oxygen = 21%]" is a text. */
function cowboy_mcp_oxygen_asks_for_data( string $body ): bool {
    return str_contains( $body, '=' )
        && ( preg_match( '/%[0-9a-f%\[' . COWBOY_MCP_OXYGEN_DROPPED . ']|\\\\|&#|[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/i', $body ) || preg_match( '/data=/i', (string) preg_replace( '/[^a-z0-9=_-]+/i', '', $body ) ) );
}

/**
 * Whether a "[" that is followed by $at in the text is, or could become, one of Oxygen's elements.
 *
 * WordPress takes things out of a text when it saves it and again when it shows it: tags, comments, other shortcodes, %xx, backslashes,
 * "\0", control characters, some entities, and in an address all of COWBOY_MCP_OXYGEN_DROPPED. So between the letters of a name every
 * character that is not part of one counts as a gap, and a name with a gap is refused. A name in one piece is refused when it is an
 * element of Oxygen's. Before a name, quotes and other punctuation of a sentence are passed over without counting as a gap.
 *
 * @param array $last    See cowboy_mcp_oxygen_last().
 * @param bool  $address Such punctuation was already taken out, see cowboy_mcp_oxygen_address_forms().
 * @param int   $depth   How many elements with a content were passed over before $at.
 */
function cowboy_mcp_oxygen_opens_element( string $text, int $at, array $last, bool $address = false, int $depth = 0 ): bool {
    $names = [ 'ct_', 'oxy_', 'oxy-', 'oxygen' ];
    $read  = 0;
    $gap   = $depth > 0;
    $soft  = false;
    $slash = false;
    for ( $steps = 0; $steps < 2000; $steps++ ) {
        $c = $text[ $at ] ?? ']';
        if ( ']' === $c ) {
            return false;
        }
        $left = strspn( $c, 'ct_oxy-gen' ) ? array_filter( $names, static fn( $n ) => $c === $n[ $read ] ) : [];
        if ( $left ) {
            $names = $left;
            $slash = false;
            $read++;
            $at++;
            foreach ( $names as $n ) {
                if ( strlen( $n ) === $read ) {
                    return 'oxygen' === $n ? cowboy_mcp_oxygen_opens_data( $text, $at, $last, $gap || $soft ) : $gap || cowboy_mcp_oxygen_reads_element( $text, $at, $n, $soft || $address );
                }
            }
            continue;
        }
        if ( '\\' === $c || ( $slash && '0' === $c ) || "\x7f" === $c || ( ord( $c ) < 0x20 && ! ctype_space( $c ) ) ) {
            $slash = $slash || '\\' === $c;
            $gap   = true;
            $at++;
        } elseif ( preg_match( '/\G(?:%[0-9a-f]{2}|&#\w{1,12};)/i', $text, $m, 0, $at ) ) {
            $gap = true;
            $at += strlen( $m[0] );
        } elseif ( '&' === $c && cowboy_mcp_oxygen_entity_cut( $text, $at + 1, $read > 0 ) ) {
            return true; // It could become an entity for a letter.
        } elseif ( '%' === $c && preg_match( '/\G%[0-9a-f]?[%\[' . COWBOY_MCP_OXYGEN_DROPPED . ']/i', $text, $m, 0, $at ) ) {
            return true; // It could become a %xx.
        } elseif ( ( '<' === $c || '[' === $c ) && 0 !== ( $length = cowboy_mcp_oxygen_taken_out( $text, $at, $last ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition.Found
            if ( null === $length ) {
                $ways = 0 === $read && $depth < 5 ? cowboy_mcp_oxygen_goes_on( $text, $at ) : null;
                return null === $ways || cowboy_mcp_oxygen_opens_element( $text, $ways[0], $last, $address, $depth + 1 ) || cowboy_mcp_oxygen_opens_element( $text, $ways[1], $last, $address, $depth + 1 );
            }
            $gap = true;
            $at += $length;
        } elseif ( '[' === $c || ( 0 === $read && '/' === $c ) || preg_match( '/[\w-]/', $c ) ) {
            return false; // Another word, or the end of a shortcode.
        } else {
            $gap  = $gap || $read > 0;
            $soft = true;
            $at++;
        }
    }
    return true;
}

/** Whether the entity whose "&" stands before $at is cut short by something that may be taken out. A named one counts only with $named. No pattern: PHP would look through the whole text for a "#", each time. */
function cowboy_mcp_oxygen_entity_cut( string $text, int $at, bool $named ): bool {
    $at += 0 === substr_compare( $text, 'amp;', $at, 4, true ) ? 4 : 0;
    if ( '#' === ( $text[ $at ] ?? '' ) ) {
        $at += 1 + strspn( $text, 'xX', $at + 1, 1 );
        $at += strspn( $text, '0123456789abcdefABCDEF', $at );
    } elseif ( $named ) {
        $at += strspn( $text, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ', $at );
    } else {
        return false;
    }
    return isset( $text[ $at ] ) && preg_match( '/[<\[%&' . COWBOY_MCP_OXYGEN_DROPPED . ']/', $text[ $at ] );
}

/** Whether the name that starts with $name and goes on at $at is an element of Oxygen's, as it is or once a character is taken out. A page shows "--" as a dash, which ends a name. */
function cowboy_mcp_oxygen_reads_element( string $text, int $at, string $name, bool $only_now ): bool {
    for ( ; strlen( $name ) < 200; $at += strlen( $m[0] ) ) {
        preg_match( '/\G[\w-]*/', $text, $m, 0, $at );
        $name .= $m[0];
        $at   += strlen( $m[0] );
        if ( cowboy_mcp_oxygen_is_element( explode( '--', $name )[0], $only_now ) || cowboy_mcp_oxygen_is_element( $name, $only_now ) || preg_match( '/\G(?:[<\[\\\\]|%[0-9a-f%\[' . COWBOY_MCP_OXYGEN_DROPPED . ']|&#|[\x00-\x08\x0e-\x1f\x7f])/i', $text, $m, 0, $at ) ) {
            return true;
        }
        if ( ! preg_match( '/\G[' . COWBOY_MCP_OXYGEN_DROPPED . ']+/', $text, $m, 0, $at ) ) {
            return false;
        }
    }
    return true;
}

/** Whether "[oxygen", up to $at, could ask for dynamic data in a way that cowboy_mcp_oxygen_content_guard() does not see: with something in it or before it that may be taken out. */
function cowboy_mcp_oxygen_opens_data( string $text, int $at, array $last, bool $gap ): bool {
    if ( preg_match( '/\G-[<\[%&' . COWBOY_MCP_OXYGEN_DROPPED . ']/', $text, $m, 0, $at ) ) {
        $gap = true; // A second "-" may follow, and "--" ends a name.
    } elseif ( preg_match( '/\G(?!--)[\w-]/', $text, $m, 0, $at ) ) {
        return false; // "[oxygenated" is a word.
    }
    if ( $last[']'] < $at ) {
        return $gap && $last['='] >= $at; // Not closed in this text.
    }
    $body = '';
    for ( $steps = 0; $steps < 2000; $steps++ ) {
        $plain = strcspn( $text, '<[]', $at );
        $body .= substr( $text, $at, $plain );
        $at   += $plain;
        $c     = $text[ $at ] ?? ']';
        if ( ']' === $c ) {
            return $gap && cowboy_mcp_oxygen_asks_for_data( $body );
        }
        $length = cowboy_mcp_oxygen_taken_out( $text, $at, $last );
        if ( null === $length ) {
            break;
        }
        if ( $gap && $length && '[' === $c && cowboy_mcp_oxygen_asks_for_data( $body . substr( $text, $at, $length - 1 ) ) ) {
            return true; // Nobody may know that shortcode: then it stays, and its "]" ends this one.
        }
        $body .= 0 === $length ? $c : '';
        $gap   = $gap || $length > 0;
        $at   += max( 1, $length );
    }
    return $last['='] >= $at || str_contains( $body, '=' );
}

/** The first part of a text that is one of Oxygen's elements as a shortcode, or could be once the text is saved or shown; null when there is none. */
function cowboy_mcp_oxygen_holds_element( string $text, bool $address = false ): ?string {
    $at   = strpos( $text, '[' );
    $last = false === $at ? [] : cowboy_mcp_oxygen_last( $text );
    for ( ; false !== $at; $at = strpos( $text, '[', $at ) ) {
        if ( cowboy_mcp_oxygen_opens_element( $text, ++$at, $last, $address ) ) {
            return cowboy_mcp_oxygen_quote( substr( $text, $at - 1, 200 ) );
        }
    }
    return null;
}

/** The start of a refused part, short and escaped, for an error. */
function cowboy_mcp_oxygen_quote( string $part ): string {
    $part = (string) preg_replace( '/[\x00-\x20\x7f]+/', ' ', wp_check_invalid_utf8( mb_strcut( $part, 0, 60, 'UTF-8' ), true ) );
    $end  = strpos( $part, ']' );
    return esc_html( false === $end ? "{$part}…" : substr( $part, 0, $end + 1 ) );
}

/**
 * Why a text may not be saved anywhere on an Oxygen Classic site, or null. Oxygen's elements are shortcodes, some of them
 * run code, and Oxygen does not check who wrote them when a page shows them from its content, excerpt or a field.
 *
 * This reads a text one character at a time and counts whatever WordPress may take out as a gap, so a name or a dynamic-data tag that
 * is split by such things is caught. What may be taken out comes from WordPress's source (7.2): strip_tags(), kses, sanitize_text_field(),
 * do_blocks(), do_shortcode(), convert_invalid_entities() and, for what stands in [embed], esc_url(). Those parts can hold attributes
 * too, so a missed one would run PHP on a plain page, without allow_unfiltered_html and without an Oxygen layout. Not covered: another
 * plugin that takes out something else, or whose shortcode prints an attribute (of WordPress's own only the caption does). The
 * complete fix would be a guard at run time that keeps Oxygen's shortcodes quiet outside Oxygen's own output.
 * wp_cli writes in a process of its own, where the texts it saves are not judged. So without Power mode its command is: each of its
 * words, and a command whose words do not show what it stores is refused (cowboy_mcp_oxygen_cli_problem()). In Power mode it is not
 * judged. Code is not either: a plugin or theme that is installed, or a file that is written, can store anything.
 *
 * @param string[] $known Dynamic data a person already put there, which may stay: cowboy_mcp_oxygen_known_data().
 */
function cowboy_mcp_oxygen_content_guard( string $text, array $known = [] ): ?string {
    if ( ! preg_match( '/[\[&\\\\+]|oxy|%[0-9a-f]?%/i', $text ) ) {
        return null;
    }
    $all = [ cowboy_mcp_oxygen_forms( $text ), cowboy_mcp_oxygen_address_forms( $text ) ];
    foreach ( $all as $address => $forms ) { // With what may stay, which can give nothing and so leave a gap.
        foreach ( $forms as $form ) {
            $part = cowboy_mcp_oxygen_holds_element( $form, (bool) $address );
            if ( null !== $part ) {
                return "it holds an Oxygen element written as a shortcode, or what could become one: {$part}";
            }
            if ( 0 !== preg_match( '/\[(?:wp_)?caption\s[^\[\]]*=\s*(?:"[^"\[\]]*|\'[^\'\[\]]*)\[/', $form, $m ) ) { // Printed as text, it can open a shortcode there.
                return 'it holds a caption with an opening square bracket in an attribute: ' . cowboy_mcp_oxygen_quote( $m[0] ?? '[caption' );
            }
        }
    }
    $rest = str_replace( $known, '(', $text );
    $all  = $rest === $text ? $all : [ cowboy_mcp_oxygen_forms( $rest ), cowboy_mcp_oxygen_address_forms( $rest ) ];
    foreach ( array_merge( ...$all ) as $form ) {
        if ( preg_match( '/\+oxygen[a-z0-9+\/=]{6}|oxy_base64_encoded|_OXY_(?:OPENING|CLOSING)_BRACKET|_OXYGEN_DATA_/i', $form, $m ) ) {
            return 'it holds an encoded Oxygen tag: ' . cowboy_mcp_oxygen_quote( $m[0] );
        }
        if ( preg_match_all( '/\[\s*oxygen(?!(?!--)[\w-])([^\]]*)/i', $form, $m ) ) {
            foreach ( $m[1] as $i => $tag ) {
                if ( ! cowboy_mcp_oxygen_asks_for_data( $tag ) ) {
                    continue; // Words in brackets.
                }
                $a = (array) shortcode_parse_atts( str_replace( '\"', '"', $tag ) );
                // A name inside the value of another attribute counts once the quotes around that are gone.
                $names = preg_match_all( '/(?:data|link|function|arguments)[^a-z0-9=]*=/i', (string) preg_replace( '/[' . COWBOY_MCP_OXYGEN_DROPPED . ']+/', '', $tag ) );
                if ( count( array_intersect_key( $a, [ 'data' => 1, 'link' => 1 ] ) ) !== $names || preg_match( '/[\[<%\x00-\x08\x0b\x0c\x0e-\x1f\x7f]|\\\\(?!")/', $tag ) || isset( $a['function'] ) || isset( $a['arguments'] ) || ! in_array( $a['data'] ?? '', COWBOY_MCP_OXYGEN_PUBLIC_DATA, true ) || ( isset( $a['link'] ) && ! in_array( $a['link'], COWBOY_MCP_OXYGEN_PUBLIC_DATA, true ) ) ) {
                    return "it holds Oxygen's dynamic data, which can run a function or show private data: " . cowboy_mcp_oxygen_quote( $m[0][ $i ] . ']' );
                }
            }
        }
    }
    return null;
}

const COWBOY_MCP_OXYGEN_ADDS_SETTINGS = 'it would change the settings of an Oxygen element that shows it';

/**
 * Oxygen puts a title, an excerpt or a field into the JSON of an element's settings as it is, and prints some of them raw:
 * whether that would end the string and go on with settings, or bring in an escaped quote or character.
 */
function cowboy_mcp_oxygen_adds_settings( string $text ): bool {
    // A WordPress block delimiter or a JSON-LD script carries "key": pairs that are its own data, not an element's settings — but
    // only when it is well formed: its attributes, or the script's whole body, parse as JSON. A broken one is judged as written,
    // so a value hidden in a comment or a script that a field keeps when stored is still caught.
    $strip = static function ( array $m ): string {
        $json = $m[1] ?? '';
        return '' === $json || null !== json_decode( $json ) ? '' : $m[0];
    };
    $text = (string) preg_replace_callback( '/<!--\s*\/?wp:[a-z][a-z0-9\/_-]*\s*(\{.*?\})?\s*\/?-->/is', $strip, $text );
    $text = (string) preg_replace_callback( '/<script\b[^>]*\btype\s*=\s*["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', $strip, $text );
    // A value Oxygen shows can break out of the JSON string it sits in only if it ends the string, then gives a real key and a JSON value.
    return (bool) preg_match( '/(?:^|")\s*[,}\]][\s,{}\[\]]*"(?:[^"\\\\]|\\\\.)*"\s*:\s*(?:["\[{]|-?\d|true|false|null)|\\\\(?:"|u[0-9a-f]{4}|\s*$)/is', $text );
}

/** Arguments whose value Oxygen may show inside an element's settings, where it could add settings of its own. Not whole contents, code or a password. */
const COWBOY_MCP_OXYGEN_SHOWN_ARGS = [
    'title', 'excerpt', 'name', 'short_description', 'description', 'meta', 'value', 'fields', 'alt', 'alt_text', 'caption',
    'display_name', 'first_name', 'last_name', 'nickname', 'bio', 'url', 'address', 'city', 'cost',
];

/**
 * A text in which each "<script" and "<style" that is never closed has another name. WordPress looks for the end of every one in all that
 * follows, which takes minutes in a long text; then it takes the tag out like any other.
 */
function cowboy_mcp_oxygen_quick_tags( string $text ): string {
    foreach ( [ 'script' => '<xcript', 'style' => '<xtyle' ] as $name => $other ) {
        $end  = strripos( $text, "</{$name}>" );
        $from = false === $end ? 0 : (int) strrpos( substr( $text, 0, $end ), '>' ); // A tag that ends before the last closing one is closed.
        $text = substr( $text, 0, $from ) . str_ireplace( "<{$name}", $other, substr( $text, $from ) );
    }
    return $text;
}

/** A text after many saves: convert_invalid_entities() takes these five codes out each time, and "&#1&#157;29;" is one after the first. */
function cowboy_mcp_oxygen_saved( string $text ): string {
    for ( $round = 0; $round < 100; $round++ ) {
        $text = (string) preg_replace( '/&#(?:129|14[134]|157);/', '', $text, -1, $count );
        if ( ! $count ) {
            return $text;
        }
    }
    return '[ct_code_block]'; // Too deep to tell what remains, so it is refused.
}

/** A text as an agent sent it, and as WordPress's own cleaning functions leave it, at once and after many saves. */
function cowboy_mcp_oxygen_cleaned( string $text ): array {
    $quick = cowboy_mcp_oxygen_quick_tags( $text );
    $lines = preg_match( '/[\r\n\t]|  /', $text ); // Without them both text cleaners give the same.
    $all   = array_unique( [ $text, wp_unslash( $text ), wp_unslash( sanitize_text_field( $quick ) ), wp_unslash( $lines ? sanitize_textarea_field( $quick ) : $text ), wp_unslash( wp_kses_post( $text ) ), wp_unslash( wp_kses( $text, 'data' ) ), wp_strip_all_tags( $quick ) ] ); // 'data': the few tags that descriptions and comments may have.
    $bare  = (string) preg_replace( '/[' . COWBOY_MCP_OXYGEN_DROPPED . ']+/', '', $text ); // An address.
    $saved = cowboy_mcp_oxygen_saved( $bare );
    return array_unique( array_merge( $all, array_map( 'cowboy_mcp_oxygen_saved', $all ), $saved === $bare ? [] : [ $saved ] ) );
}

/** The dynamic data tags in texts, as written. */
function cowboy_mcp_oxygen_known_data( string ...$texts ): array {
    preg_match_all( '/\[oxygen\s[^\[\]]*\]/', implode( "\n", $texts ), $m );
    return array_values( array_unique( $m[0] ) );
}

/** The dynamic data in the post a call edits or translates: that may stay. $args: those the tool knows. */
function cowboy_mcp_oxygen_known_in_posts( array $args ): array {
    $known = [];
    $names = [ 'post_id', 'product_id', 'event_id', 'source_post_id' ];
    if ( 'post' === ( $args['object_type'] ?? '' ) ) {
        $names[] = 'source_id'; // A translation.
    }
    foreach ( $args as $key => $value ) {
        if ( in_array( $key, $names, true ) && is_numeric( $value ) && (int) $value > 0 ) {
            $post  = get_post( (int) $value );
            $known = $post ? array_merge( $known, cowboy_mcp_oxygen_known_data( $post->post_content, $post->post_excerpt, $post->post_title ) ) : $known;
        }
    }
    return $known;
}

/** Tools whose arguments the guard leaves alone: they have their own check, their steps are checked one by one, or they write code by design. */
const COWBOY_MCP_OXYGEN_GUARD_SKIPS = [ 'wp_oxygen_update_layout', 'wp_oxygen_update_global_styles', 'wp_batch_execute', 'wp_write_file' ];

/** The words of a WP-CLI command as it gets them, and what is in those that are JSON, for the guard to judge one by one. */
function cowboy_mcp_oxygen_cli_texts( string $command ): array {
    $texts = Cowboy_MCP_Security::cli_tokens( $command )['tokens'];
    foreach ( $texts as $word ) {
        $data = json_decode( (string) preg_replace( '/^--[^=]+=/', '', $word ), true );
        if ( is_string( $data ) || is_array( $data ) ) {
            $texts[] = print_r( $data, true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r -- Names and values as they are.
        }
    }
    return $texts;
}

/**
 * Whether a text names the post meta that holds an Oxygen layout, also in a spelling that ends up as the same row: WordPress takes
 * backslashes out of a key, and MySQL ignores case, accents and some characters, and takes others ("ü", a wide "c") for the plain letter.
 */
function cowboy_mcp_oxygen_names_layout( string $text ): bool {
    $text = strtolower( (string) preg_replace( '/[\\\\\x00-\x1f\x7f]+/', '', cowboy_mcp_oxygen_decoded( $text ) ) );
    if ( preg_match( '/ct_builder_(?:json|shortcodes)/', $text ) ) {
        return true;
    }
    foreach ( preg_split( '/[^a-z0-9_\x80-\xff]+/', $text ) as $word ) { // Its plain letters in the right order, other characters between them, and all three underscores, wide ones too.
        if ( preg_match( '/[\x80-\xff]/', $word ) && preg_match( '/^_?c?t?_?b?u?i?l?d?e?r?_?(?:j?s?o?n?|s?h?o?r?t?c?o?d?e?s?)$/', (string) preg_replace( '/[\x80-\xff]+/', '', $word ) )
            && preg_match_all( '/_|\xef(?:\xbc\xbf|\xb8[\xb3\xb4]|\xb9[\x8d-\x8f])/', $word ) > 2 ) {
            return true;
        }
    }
    return false;
}

/** Why a WP-CLI command that writes cannot be judged by its words: it puts texts together from what is stored, or reads them from a file or an address. Null when it can. */
function cowboy_mcp_oxygen_cli_problem( string $command ): ?string {
    $t     = Cowboy_MCP_Security::cli_tokens( $command );
    $words = $t['positionals'];
    $path  = strtolower( implode( ' ', array_slice( $words, 0, 2 ) ) );
    $third = strtolower( $words[2] ?? '' );
    if ( 'search-replace' === strtolower( $words[0] ?? '' ) ) {
        return Cowboy_MCP_Checkpoint::command_is_dry_run( $t['flags'] ) ? null : 'what search-replace leaves in a text cannot be checked before it runs. Use wp_search_replace, which changes post content only, or add --dry-run to only look.';
    }
    if ( 'post block' === $path && ! in_array( $third, [ 'render', 'parse', 'extract' ], true ) ) {
        return 'what this command leaves in the post cannot be checked before it runs. Use wp_edit_blocks.';
    }
    // A layout names its elements without brackets, so its key alone decides. Where WP-CLI has the key at a known place, only that counts; a command of a plugin may have it anywhere.
    $keys = null;
    if ( 'post meta' === $path ) {
        $keys = 'pluck' === $third ? [] : [ $words[ 'patch' === $third ? 5 : 4 ] ?? '' ];
    } elseif ( 'post create' === $path || 'post update' === $path ) {
        $keys = [];
        foreach ( preg_grep( '/^--meta_input=/', $t['flags'] ) as $flag ) {
            $keys = array_merge( $keys, array_map( 'strval', array_keys( (array) json_decode( substr( $flag, 13 ), true ) ) ) );
        }
    }
    foreach ( $keys ?? cowboy_mcp_oxygen_cli_texts( $command ) as $key ) {
        if ( cowboy_mcp_oxygen_names_layout( $key ) ) {
            return 'it may write an Oxygen layout, which can hold elements that run code. Use wp_oxygen_update_layout.';
        }
        if ( null !== $keys && preg_match( '/[^\x20-\x7e]/', $key ) ) {
            return 'the database may take a meta key with special characters for another one, such as that of an Oxygen layout. Write the key in plain letters.';
        }
    }
    $file = 'it takes text from a file or an address, which cannot be checked here.';
    if ( 'post edit' === $path || ( 'post create' === $path && isset( $words[2] ) ) || ( 'post update' === $path && array_filter( array_slice( $words, 2 ), static fn( $w ) => ! is_numeric( $w ) ) )
        || ( 'block synced-pattern' === $path && count( $words ) > ( 'update' === $third ? 4 : 3 ) && 'delete' !== $third ) ) {
        $tool = ( in_array( 'create', [ $words[1], $third ], true ) ? 'wp_create_' : 'wp_update_' ) . ( 'block synced-pattern' === $path ? 'pattern' : 'post' );
        return "{$file} Send the text itself, or use {$tool}.";
    }
    if ( 'media import' === $path ) {
        return "{$file} Use wp_upload_media.";
    }
    if ( 'media replace' === $path ) {
        return "{$file} wp_upload_media can only add it as a new file.";
    }
    // The third word names a command in a plugin only ("elementor library import-dir"). WP-CLI's own have a value there, such as the name of a menu.
    if ( str_contains( $path, 'import' ) || ( str_starts_with( $third, 'import' ) && ! in_array( $words[0], Cowboy_MCP_Checkpoint::CLI_NAMESPACES, true ) ) || 'embed fetch' === $path ) {
        return $file;
    }
    foreach ( in_array( strtolower( $words[0] ?? '' ), [ 'plugin', 'theme', 'core', 'language' ], true ) ? [] : $t['tokens'] as $word ) { // Those four install code.
        $word = (string) preg_replace( '/^--[^=]+=/', '', $word );
        if ( preg_match( '#^(?:(?!https?:)[a-z][a-z0-9.+-]*://|data:\S*,|/(?:dev|proc)/)#i', $word ) || ( strlen( $word ) < 2048 && ( @is_file( $word ) || @is_file( ABSPATH . $word ) ) ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Outside open_basedir it warns.
            return 'it names a file, whose text cannot be checked here.';
        }
    }
    return null;
}

/** Judge every text in the arguments of a tool that writes, whatever it writes to, before it does anything. */
function cowboy_mcp_oxygen_guard_args( string $tool, array $args, array $known = [] ): ?WP_Error {
    if ( in_array( $tool, COWBOY_MCP_OXYGEN_GUARD_SKIPS, true ) || ( 'wp_cli' === $tool && Cowboy_MCP_Security::power_mode_enabled() ) ) {
        return null;
    }
    if ( 'wp_cli' === $tool && is_string( $args['command'] ?? null ) ) {
        $words = Cowboy_MCP_Security::cli_tokens( $args['command'] )['positionals'];
        if ( Cowboy_MCP_Checkpoint::command_is_read_only( $args['command'] ) || [ 'db', 'query' ] === array_slice( $words, 0, 2 ) ) {
            return null; // Without Power mode a "db query" only reads.
        }
        $why = cowboy_mcp_oxygen_cli_problem( $args['command'] );
        if ( null !== $why ) {
            return new WP_Error( 'unsafe_oxygen_content', "The command was refused, because Oxygen Classic runs its elements from any text: {$why} Nothing was changed. An administrator can enable Power mode to allow it." );
        }
        $args['command'] = cowboy_mcp_oxygen_cli_texts( $args['command'] );
    }
    if ( 'wp_search_replace' === $tool ) {
        unset( $args['search'] ); // Looking for such a text, to take it out, is fine.
    } elseif ( 'wp_upload_media' === $tool ) {
        unset( $args['data'] ); // A file as base64, up to many megabytes.
    }
    $why = null;
    array_walk_recursive( $args, static function ( $v ) use ( &$why, $known ) {
        $why = $why ?? ( is_string( $v ) ? cowboy_mcp_oxygen_content_guard( $v, $known ) : null ); // First as sent: a text too deep to judge must not reach WordPress's own loops.
        foreach ( is_string( $v ) && null === $why ? cowboy_mcp_oxygen_cleaned( $v ) : [] as $text ) {
            $why = $why ?? ( $text === $v ? null : cowboy_mcp_oxygen_content_guard( $text, $known ) );
        }
    } );
    foreach ( array_intersect_key( $args, array_flip( COWBOY_MCP_OXYGEN_SHOWN_ARGS ) ) as $field ) {
        $field = [ $field ];
        array_walk_recursive( $field, static function ( $v ) use ( &$why ) {
            $why = $why ?? ( is_string( $v ) && null === json_decode( $v ) && cowboy_mcp_oxygen_adds_settings( $v ) ? COWBOY_MCP_OXYGEN_ADDS_SETTINGS : null );
        } );
    }
    if ( null === $why ) {
        return null;
    }
    $advice = COWBOY_MCP_OXYGEN_ADDS_SETTINGS === $why ? 'Leave out the backslash, or the double quote that stands before a comma, a colon or a bracket.' : 'Leave that part out, or write it without square brackets.';
    $advice = str_contains( $why, 'an encoded Oxygen tag: +' ) ? "Put a space behind the '+'." : $advice;
    $advice = 'wp_search_replace' === $tool ? "Use another 'replace'." : $advice;
    $post    = (int) ( is_scalar( $args['post_id'] ?? null ) ? $args['post_id'] : 0 );
    $advice .= $post > 0 && metadata_exists( 'post', $post, '_ct_builder_json' ) ? ' This post has an Oxygen layout: what that shows is changed with wp_oxygen_update_layout.' : '';
    return new WP_Error( 'unsafe_oxygen_content', "The text was refused: {$why}. Nothing was changed. {$advice}" );
}

/**
 * Run a tool and judge every post it saves as it will be stored: the second line behind cowboy_mcp_oxygen_guard_args(),
 * for texts a tool puts together itself. A refused post is not written.
 */
function cowboy_mcp_oxygen_guarded( string $tool, array $known, callable $run ): mixed {
    if ( preg_match( '/undo|restore/', $tool ) || in_array( $tool, [ 'wp_batch_execute', 'wp_cli' ], true ) ) {
        return $run();
    }
    $refused = null;
    $judge   = static function ( $empty, $post ) use ( &$refused, $known ) {
        if ( 'revision' === ( $post['post_type'] ?? '' ) ) {
            return $empty;
        }
        $old = empty( $post['ID'] ) ? null : get_post( (int) $post['ID'] );
        foreach ( [ 'post_content', 'post_excerpt', 'post_title' ] as $field ) {
            $new = wp_unslash( (string) ( $post[ $field ] ?? '' ) );
            if ( $old && $old->$field === $new ) {
                continue;
            }
            $why = cowboy_mcp_oxygen_content_guard( $new, $old ? array_merge( $known, cowboy_mcp_oxygen_known_data( $old->$field ) ) : $known );
            if ( null === $why && in_array( $field === 'post_title' ? 'title' : ( $field === 'post_excerpt' ? 'excerpt' : '' ), COWBOY_MCP_OXYGEN_SHOWN_ARGS, true ) && cowboy_mcp_oxygen_adds_settings( $new ) ) {
                $why = COWBOY_MCP_OXYGEN_ADDS_SETTINGS;
            }
            if ( null !== $why ) {
                $refused = $why;
                return true; // wp_insert_post() then stops with an error.
            }
        }
        return $empty;
    };
    add_filter( 'wp_insert_post_empty_content', $judge, PHP_INT_MAX, 2 );
    try {
        $result = $run();
    } finally {
        remove_filter( 'wp_insert_post_empty_content', $judge, PHP_INT_MAX );
    }
    return null === $refused ? $result : new WP_Error( 'unsafe_oxygen_content', "A text was refused: {$refused}. The post was not saved. Read it again before you go on, in case the tool changed something else first." );
}

/** A text without tags, or without what $pattern matches; up to the last $end only, as looking for one after it takes long in a text with many "<". */
function cowboy_mcp_oxygen_without_tags( string $text, string $pattern = '/<[^>]*>/', string $end = '>' ): string {
    $at = strrpos( $text, $end );
    $at = false === $at ? 0 : $at + strlen( $end );
    return $at ? ( preg_replace( $pattern, '', substr( $text, 0, $at ) ) ?? '[ct_code_block]' ) . substr( $text, $at ) : $text; // Too long for PHP to tell, so it is refused.
}

/** A text without %xx, control characters and entities of characters that do not exist: sanitize_text_field(), kses and esc_url() take them out, again and again. */
function cowboy_mcp_oxygen_without_codes( string $text ): string {
    for ( $round = 0; $round < 100; $round++ ) {
        $before = $text;
        $text   = (string) preg_replace( '/%[a-f0-9]{2}|&#\w{1,12};|[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/i', '', $text );
        if ( $text === $before ) {
            return $text;
        }
    }
    return '[ct_code_block]'; // Too deep to tell what remains, so it is refused.
}

/** A text with its entities and \u005b read, also entities that miss their ";". */
function cowboy_mcp_oxygen_decoded( string $text ): string {
    $plain = (string) preg_replace_callback( '/\\\\+u([0-9a-f]{4})/i', static fn( $m ) => html_entity_decode( '&#x' . $m[1] . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8' ), $text );
    for ( $round = 0; $round < 2; $round++ ) { // kses gives "&#91<b>" the ";" it lacks. Once the tag is gone nobody can tell where a number ended, so a bracket counts as one first.
        $plain = (string) preg_replace( [ '/&#(?:0*91|x0*5b)(?!;)/i', '/&#(?:\d++|x[0-9a-f]++)(?!;)/i' ], '$0;', $plain );
        $plain = html_entity_decode( $plain, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    }
    return $plain;
}

/** A text in the forms Oxygen or WordPress may read it later: decoded, without markup, without slashes. */
function cowboy_mcp_oxygen_forms( string $text ): array {
    $plain = cowboy_mcp_oxygen_decoded( $text );
    $bare  = cowboy_mcp_oxygen_without_tags( $plain );
    return array_values( array_unique( [ $text, $plain, $bare, cowboy_mcp_oxygen_without_codes( $bare ), stripslashes( $plain ) ] ) );
}

/**
 * "&#9" and "1;" are a bracket too once what stands between them is taken out. This follows every entity that is cut short by something
 * that may go, over only such things, to see whether it ends up as one for a bracket. Returns the text with a "[" where that is so, ''
 * when it is nowhere, and an element's tag, which is refused, when there is too much to follow.
 */
function cowboy_mcp_oxygen_joined( string $text ): string {
    $cut = '/&(?:amp;|#0*+38;|#x0*+26;)*+(?:#x?[0-9a-f]*+|[a-z]{0,7}+)(?=[<\[%&' . COWBOY_MCP_OXYGEN_DROPPED . '])/i';
    if ( ! preg_match( $cut, $text, $m, PREG_OFFSET_CAPTURE ) ) {
        return '';
    }
    $last  = cowboy_mcp_oxygen_last( $text );
    $steps = 0;
    $dropped = "\"'<^`{}\x7f" . implode( '', array_map( 'chr', range( 0, 31 ) ) );
    $ends  = []; // Where a bracket is complete.
    $open  = []; // Entities cut by something whose end is not plain, by what is read of them: they may go on behind any later ">", "]" or ";".
    $walk  = static function ( int $at, string $read ) use ( $text, $last, &$steps, &$ends, &$open ): bool {
        for ( $todo = [ [ $at, $read ] ]; $todo; ) {
            [ $at, $read ] = array_pop( $todo );
            while ( isset( $text[ $at ] ) ) {
                if ( ++$steps > 500000 ) {
                    return false;
                }
                $c    = strtolower( $text[ $at ] );
                $amp  = '&#38' === $read || '&#x26' === $read; // An "&" itself, with or without its ";".
                $next = ( $amp ? '&' : $read ) . $c;
                if ( $amp && ';' === $c ) {
                    $read = '&';
                    $at++;
                } elseif ( '0' === $c && ( '&#' === $read || '&#x' === $read ) ) {
                    $at += strspn( $text, '0', $at );
                } elseif ( in_array( $next, [ '&#91', '&#x5b', '&#38', '&#x26' ], true ) ) { // Needs no ";".
                    if ( strspn( $text, '&#x' === substr( $next, 0, 3 ) ? '0123456789abcdefABCDEF' : '0123456789', $at + 1, 1 ) ) {
                        break; // Another number.
                    }
                    $read = $next;
                    $at++;
                    if ( '&#91' === $next || '&#x5b' === $next ) {
                        $ends[ $at + ( ';' === ( $text[ $at ] ?? '' ) ? 1 : 0 ) ] = true;
                        break;
                    }
                } elseif ( '&lsqb;' === $next || '&lbrack;' === $next ) {
                    $ends[ $at + 1 ] = true;
                    break;
                } elseif ( '&amp;' === $next ) {
                    $read = '&';
                    $at++;
                } elseif ( preg_match( '/^&(?:#(?:9|3|x[52]?)?|l(?:s(?:qb?)?|b(?:r(?:a(?:ck?)?)?)?)?|a(?:mp?)?)$/D', $next ) ) {
                    $read = $next;
                    $at++;
                } elseif ( '<' === $c || '[' === $c ) {
                    $length = cowboy_mcp_oxygen_taken_out( $text, $at, $last );
                    if ( null === $length ) {
                        $open[ $read ] = true;
                    } elseif ( $length ) {
                        $todo[] = [ $at + $length, $read ];
                    }
                    if ( '[' === $c ) {
                        break;
                    }
                    $at++; // An address loses the "<" alone.
                } elseif ( '\\' === $c ) {
                    $at++;
                    $at += strspn( $text, '0', $at );
                } elseif ( '%' === $c || '&' === $c ) {
                    if ( preg_match( '/^(?:%[0-9a-f]{2}|&#\w{1,12};)/i', substr( $text, $at, 15 ), $m ) ) {
                        $at += strlen( $m[0] );
                    } elseif ( '%' === $c && preg_match( '/^%[0-9a-f]?[<\[%&' . COWBOY_MCP_OXYGEN_DROPPED . ']/i', substr( $text, $at, 3 ) ) ) {
                        return false; // It could become a %xx.
                    } elseif ( '&' === $c && preg_match( '/^&#\w{0,12}[<\[%&' . COWBOY_MCP_OXYGEN_DROPPED . ']/i', substr( $text, $at, 15 ) ) ) {
                        return false; // Itself cut short.
                    } else {
                        break;
                    }
                } elseif ( preg_match( '/[' . COWBOY_MCP_OXYGEN_DROPPED . ']/', $c ) ) {
                    $at++;
                } else {
                    break;
                }
            }
        }
        return true;
    };
    for ( $from = $m[0][1]; ; ) {
        $start = preg_match( $cut, $text, $m, PREG_OFFSET_CAPTURE, $from ) ? $m[0][1] : strlen( $text );
        while ( $open && $from < $start ) { // The places behind which an earlier one may go on.
            $from += strcspn( $text, '>];', $from ) + 1;
            $on    = $from + strspn( $text, $dropped, $from ); // Without the ">": what stands behind that has its own turn. So has what stands behind a whole tag.
            if ( strspn( $text, '#0123456789xabcklmpqrsXABCKLMPQRS;%&\\', $on, 1 ) ) {
                foreach ( $open as $read => $x ) {
                    if ( ! $walk( $on, $read ) ) {
                        return '[ct_code_block]';
                    }
                }
            }
        }
        if ( $start >= strlen( $text ) ) {
            break;
        }
        if ( ! $walk( $start + 1, '&' ) ) {
            return '[ct_code_block]';
        }
        $from = $start + 1;
    }
    ksort( $ends );
    $joined = '';
    $from   = 0;
    foreach ( $ends as $at => $x ) {
        if ( cowboy_mcp_oxygen_opens_element( $text, $at, $last, true ) ) {
            return '[' . substr( $text, $at );
        }
        $joined .= substr( $text, $from, $at - $from ) . '[';
        $from    = $at;
    }
    return $ends ? $joined . substr( $text, $from ) : '';
}

/**
 * A text as esc_url() leaves it (see COWBOY_MCP_OXYGEN_DROPPED), with and without the comments and tags it held, and as
 * WordPress reads it in an attribute of a shortcode, where \x5b and \133 are brackets.
 */
function cowboy_mcp_oxygen_address_forms( string $text ): array {
    $plain   = cowboy_mcp_oxygen_decoded( $text );
    $comment = static fn( string $t ) => cowboy_mcp_oxygen_without_tags( $t, '/<!--.*?-->/s', '-->' );
    $address = static fn( string $t ) => cowboy_mcp_oxygen_without_codes( (string) preg_replace( '/[' . COWBOY_MCP_OXYGEN_DROPPED . ']+/', '', $t ) );
    return array_values( array_unique( [
        cowboy_mcp_oxygen_joined( $text ),
        cowboy_mcp_oxygen_joined( $plain ),
        $address( str_replace( '&', '&amp;', $text ) ), // As written: an entity ends a name, and one for a "]" ends nothing.
        $address( $plain ),
        $address( $comment( $plain ) ),
        $address( cowboy_mcp_oxygen_without_tags( $plain ) ),
        (string) preg_replace_callback( '/\\\\+(?:x([0-9a-f]{1,2})|([0-7]{1,3}))/i', static fn( $m ) => chr( '' !== $m[1] ? hexdec( $m[1] ) : octdec( $m[2] ) & 255 ), $plain ),
    ] ) );
}

/**
 * Why a text cannot be saved because of a shortcode or one of Oxygen's own tags, or null. Holds with allow_unfiltered_html too.
 *
 * @param string[] $known     See cowboy_mcp_oxygen_known().
 * @param bool     $nested    The element sits inside a text, whose result Oxygen runs through the shortcodes once more.
 * @param bool     $shortcode One shortcode of another plugin is what this setting is for.
 */
function cowboy_mcp_oxygen_tag_problem( string $text, array $known, bool $nested = false, bool $shortcode = false, bool $in_setting = false ): ?string {
    foreach ( cowboy_mcp_oxygen_forms( $text ) as $form ) {
        if ( preg_match( '/\+oxygen|oxy_base64_encoded|_OXY_(?:OPENING|CLOSING)_BRACKET|_OXYGEN_DATA_|__SINGLE_QUOTE__/i', $form ) ) {
            return 'it holds an encoded Oxygen tag';
        }
        if ( preg_match( '/\[\s*\/?\s*(?:ct|oxy)[_-]/i', $form ) || null !== cowboy_mcp_oxygen_holds_element( $form ) ) {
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
            foreach ( $a as $k => $v ) {
                if ( ( 'format' !== $k && str_contains( (string) $v, ':' ) ) || ! preg_match( '/^[\w-]+$/', (string) $k ) || ! preg_match( '/^[\p{L}\p{N}\s.,:|\/&%#+_-]*$/u', (string) $v ) ) {
                    return "'" . sanitize_text_field( (string) $k ) . "' of the dynamic data holds more than plain text";
                }
            }
            // In a setting, or in an attribute of a tag: only an id or an address.
            $strict = $in_setting || preg_match( '/<[^>]*\[oxygen |=\s*"[^"]*\[oxygen |=\s*\'[^\']*\[oxygen /i', $form );
            $may    = $strict ? COWBOY_MCP_OXYGEN_DATA_IN_SETTING : COWBOY_MCP_OXYGEN_DATA_IN_TEXT;
            if ( ( $strict && isset( $a['default'] ) ) || ! in_array( $a['data'] ?? '', $may, true ) || ( isset( $a['link'] ) && ! in_array( $a['link'], COWBOY_MCP_OXYGEN_DATA_IN_SETTING, true ) ) ) {
                return "the dynamic data '" . sanitize_text_field( (string) ( $a['data'] ?? '' ) ) . "' cannot be added here; set it in Oxygen's editor";
            }
            if ( $nested ) {
                return "dynamic data cannot be added to an element inside a text; set it in Oxygen's editor";
            }
        }
        // Other shortcodes. Taking one out can leave a new one behind ("[" + "[x]" + "ct_code_block …"), so not even harmless ones.
        $rest = (string) preg_replace( '/\[oxygen [^\[\]]*\]/i', '', $form );
        if ( $shortcode ) {
            if ( ! preg_match( '/^\s*\[[a-z][\w-]*(?:\s[^\[\]<>]*)?\]\s*$/i', $rest ) ) {
                return "it must be one shortcode, such as [contact-form-7 id='5']";
            }
            continue;
        }
        if ( preg_match_all( '/\[\s*\/?\s*([^\s\[\]\/<>&=]+)([^\[\]]*)\]?/u', $rest, $m, PREG_SET_ORDER ) ) {
            foreach ( $m as $found ) {
                if ( in_array( $found[0], $known, true ) ) {
                    continue;
                }
                // Some plugins register theirs for the public site only, so also what looks like one. Plain words such as [pre-order] are fine.
                if ( shortcode_exists( $found[1] ) || str_contains( $found[1], '_' ) || preg_match( '/^\s+[\w-]+\s*=/', $found[2] ) ) {
                    return 'it holds the shortcode [' . sanitize_text_field( $found[1] ) . "]; add a ct_shortcode element with the setting 'full_shortcode' instead";
                }
            }
        }
        if ( preg_match( '/\[\s*\[/', $form ) ) {
            return 'it holds two opening square brackets in a row';
        }
    }
    return null;
}

/** An address or attribute value that would run something: javascript:, or data: other than an image. */
function cowboy_mcp_oxygen_script_address( string $value ): bool {
    $value = (string) preg_replace( '/\[oxygen [^\[\]]*\]/i', '', $value );
    foreach ( cowboy_mcp_oxygen_forms( $value ) as $form ) {
        $flat = (string) preg_replace( '/[\x00-\x20\x7f\x{ad}\x{200b}-\x{200f}\x{2028}\x{2029}\x{feff}]+/u', '', $form );
        $flat = '' === $flat ? $form : $flat;
        // A scheme only runs when it is what the address starts with.
        if ( preg_match( '/^(?:javascript|vbscript|livescript):/i', $flat ) || preg_match( '/^data:(?!image\/(?:png|jpe?g|gif|webp|avif)[;,])/i', $flat ) ) {
            return true;
        }
    }
    return false;
}

/** The first thing in an HTML text that is not on the lists of harmless tags and attributes, or null. */
function cowboy_mcp_oxygen_html_problem( string $html ): ?string {
    $hit = Cowboy_MCP_Security::unsafe_markup( $html );
    if ( null !== $hit ) {
        return $hit;
    }
    $rest = preg_replace_callback(
        '/<(\/?)([a-z][a-z0-9]*)((?:\s+[^\s"\'<>\/=]+(?:\s*=\s*(?:"[^"<>]*"|\'[^\'<>]*\'|[^\s"\'=<>`]+))?)*)\s*\/?>/i',
        static function ( $m ) use ( &$hit ) {
            if ( ! preg_match( COWBOY_MCP_OXYGEN_HTML_TAGS, strtolower( $m[2] ) ) ) {
                $hit = $hit ?? "<{$m[2]}>";
            }
            preg_match_all( '/([^\s"\'<>\/=]+)(?:\s*=\s*("[^"]*"|\'[^\']*\'|[^\s"\'=<>`]+))?/', $m[3], $attrs, PREG_SET_ORDER );
            foreach ( $attrs as $attr ) {
                if ( ! preg_match( COWBOY_MCP_OXYGEN_HTML_ATTRS, strtolower( $attr[1] ) ) || cowboy_mcp_oxygen_script_address( trim( $attr[2] ?? '', '"\'' ) ) ) {
                    $hit = $hit ?? $attr[0];
                }
            }
            return '';
        },
        $html
    );
    if ( null === $hit && ( null === $rest || preg_match( '/<[a-z!?\/]/i', $rest, $m ) ) ) {
        $hit = $m[0] ?? 'markup';
    }
    return $hit;
}

/** The first thing in a setting's value that is more than a plain style, number, name or address, or null. */
function cowboy_mcp_oxygen_value_problem( string $value, string $key ): ?string {
    $plain = (string) preg_replace( '/\[oxygen [^\[\]]*\]/i', '', $value ); // Already judged by cowboy_mcp_oxygen_tag_problem().
    if ( cowboy_mcp_oxygen_script_address( $plain ) ) {
        return 'an address that runs a script';
    }
    $k = strtolower( strtr( $key, '_', '-' ) );
    $address = (bool) preg_match( '/^(?:url|src|href|link|map-address)$/', $k ); // Brackets are ordinary in an address.
    if ( preg_match( '/^(?:[a-z0-9-]+-)?font-family$/', $k ) && preg_match( "/^[\\p{L}\\p{N}\\s,'_-]*$/u", $plain ) ) {
        return null;
    }
    if ( 'alt' === $key || 'alt' === $k ) {
        return preg_match( '/["<>`]/', $plain, $m ) ? $m[0] : null;
    }
    $plain = (string) preg_replace( '/\\\\[0-9a-f]{1,6}/i', '', $plain ); // CSS characters such as \00bb.
    if ( preg_match( '/[<>"\'`{};\\\\\x00-\x08\x0b\x0c\x0e-\x1f]|&(?:#|lt|gt|quot|apos|lbrack|rbrack|lcub|rcub|grave)/i', $plain, $m ) ) {
        return $m[0];
    }
    return ! $address && str_contains( (string) preg_replace( COWBOY_MCP_OXYGEN_CSS_FUNCTIONS, '', $plain ), '(' ) ? '(' : null;
}


/** A setting an agent may never change or remove, and why; null for the others. */
function cowboy_mcp_oxygen_key_problem( string $key ): ?string {
    $k = strtolower( strtr( $key, '_', '-' ) );
    if ( str_contains( $k, 'php' ) ) {
        return "'{$key}' is PHP that runs on the server. Change it in Oxygen's editor.";
    }
    return preg_match( COWBOY_MCP_OXYGEN_KEY_NEVER, $k ) ? "'{$key}' decides what the server runs or who sees the element. Change it in Oxygen's editor." : null;
}

/**
 * Why a new value cannot be saved, or null. What did not change is never judged, so a person's own code
 * does not block an edit elsewhere.
 *
 * Oxygen prints many settings as they are, into HTML, styles and scripts. So without $allow only plain values pass.
 *
 * @param string[] $known  See cowboy_mcp_oxygen_known().
 * @param string   $key    The setting; '' for the element's text.
 * @param bool     $nested See cowboy_mcp_oxygen_tag_problem().
 */
function cowboy_mcp_oxygen_unsafe( mixed $new, mixed $old, bool $allow, array $known = [], string $key = '', bool $nested = false ): ?string {
    if ( $new === $old && null !== $old ) {
        return null;
    }
    $flag = ' Pass allow_unfiltered_html: true to permit it.';
    $k    = strtolower( strtr( $key, '_', '-' ) );
    $why  = '' === $key ? null : cowboy_mcp_oxygen_key_problem( $key );
    if ( null !== $why ) {
        return $why;
    }
    if ( ! $allow && preg_match( COWBOY_MCP_OXYGEN_KEY_CODE, $k ) && ! in_array( $new, [ '', null, [] ], true ) ) {
        return "'{$key}' is code that goes out unfiltered.{$flag}";
    }
    if ( 'custom-attributes' === $k ) {
        foreach ( (array) $new as $attribute ) {
            $name = is_array( $attribute ) && is_string( $attribute['name'] ?? null ) ? $attribute['name'] : '';
            if ( ! preg_match( '/^[a-z][a-z0-9_-]*$/i', $name ) ) {
                return "'{$key}' must be a list of { name, value }, with plain attribute names.";
            }
            if ( ! $allow && ! preg_match( COWBOY_MCP_OXYGEN_HTML_ATTRS, strtolower( $name ) ) ) {
                return "the attribute '" . sanitize_text_field( $name ) . "' can run a script.{$flag}";
            }
        }
    }
    if ( is_array( $new ) ) {
        foreach ( $new as $name => $v ) {
            $why = cowboy_mcp_oxygen_tag_problem( (string) $name, [] ) ?? cowboy_mcp_oxygen_unsafe( $v, is_array( $old ) ? ( $old[ $name ] ?? null ) : null, $allow, $known, is_string( $name ) ? $name : ( 'custom-attributes' === $k ? 'attribute' : $key ), $nested );
            if ( null !== $why ) {
                return $why;
            }
        }
        return null;
    }
    if ( ! is_string( $new ) ) {
        return null;
    }
    $what = '' === $key ? 'The text' : "'{$key}'";
    $why  = cowboy_mcp_oxygen_tag_problem( $new, $known, $nested, 'full-shortcode' === $k && '' !== $new, '' !== $key );
    // Some settings are stored encoded, and Oxygen decodes them when it shows the element.
    $inner = null === $why && preg_match( '/^[A-Za-z0-9+\/\s]{8,}={0,2}$/', $new ) ? (string) base64_decode( $new, true ) : ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- To check what Oxygen would decode.
    $inner = preg_match( '/[<\[]/', $inner ) && mb_check_encoding( $inner, 'UTF-8' ) ? $inner : '';
    $why   = $why ?? ( '' === $inner ? null : cowboy_mcp_oxygen_tag_problem( $inner, [], true ) );
    if ( null !== $why ) {
        return "{$what} was refused: {$why}.";
    }
    if ( preg_match( '/(?:^|-)tag$/', $k ) ) {
        $tag = strtolower( trim( $new ) );
        return '' === $tag || preg_match( $allow ? '/^[a-z][a-z0-9-]*$/' : COWBOY_MCP_OXYGEN_HTML_TAGS, $tag ) ? null : "{$what} must be a plain HTML tag such as h2 or div." . ( $allow ? '' : $flag );
    }
    if ( $allow ) {
        return null;
    }
    $hit = '' === $key || preg_match( COWBOY_MCP_OXYGEN_KEY_TEXT, $k ) ? cowboy_mcp_oxygen_html_problem( $new ) : ( '' !== $inner ? 'encoded markup' : cowboy_mcp_oxygen_value_problem( $new, $k ) );
    return null === $hit ? null : "{$what} contains '{$hit}'.{$flag}";
}

/** Visit the elements that sit inside the text of another one, or in a shortcode wrapper. Oxygen runs shortcodes over what they give. */
function cowboy_mcp_oxygen_walk_nested( array $nodes, callable $each, bool $nested = false ): void {
    foreach ( $nodes as $n ) {
        if ( $nested ) {
            $each( $n );
        }
        cowboy_mcp_oxygen_walk_nested( (array) ( $n['children'] ?? [] ), $each, $nested || cowboy_mcp_oxygen_has_text( $n ) || 'ct_nestable_shortcode' === ( $n['name'] ?? '' ) );
    }
}

/**
 * Why the finished layout is unsafe because of an element inside a text, or null: it may hold no dynamic data or
 * shortcode that it did not hold there before, whatever order the changes came in.
 */
function cowboy_mcp_oxygen_nested_problem( array $new, array $old ): ?string {
    $had = [];
    $why = null;
    cowboy_mcp_oxygen_walk_nested( $old['children'], static function ( $n ) use ( &$had ) {
        $had[ (int) ( $n['id'] ?? 0 ) ] = $n['options'] ?? [];
    } );
    cowboy_mcp_oxygen_walk_nested( $new['children'], static function ( $n ) use ( $had, &$why ) {
        $old = $had[ (int) ( $n['id'] ?? 0 ) ] ?? [];
        foreach ( array_diff( cowboy_mcp_oxygen_strings( $n['options'] ?? [] ), cowboy_mcp_oxygen_strings( $old ) ) as $text ) {
            $why = $why ?? cowboy_mcp_oxygen_tag_problem( $text, cowboy_mcp_oxygen_known( $old ), true );
        }
    } );
    return $why;
}

/** Why a layout cannot be edited safely as it is stored, or null. */
function cowboy_mcp_oxygen_tree_problem( array $tree ): ?string {
    $seen = [];
    $why  = null;
    cowboy_mcp_oxygen_walk( $tree['children'], static function ( $n ) use ( &$seen, &$why ) {
        $id = is_numeric( $n['id'] ?? null ) ? (int) $n['id'] : 0;
        if ( $id < 1 || isset( $seen[ $id ] ) ) {
            $why = $why ?? ( $id < 1 ? 'an element has no number' : "two elements have the number {$id}" );
        }
        $seen[ $id ] = true;
        // The save signs every tag. One that Oxygen does not trust now must not become trusted by an edit elsewhere.
        foreach ( cowboy_mcp_oxygen_strings( $n['options'] ?? [] ) as $text ) {
            if ( ! str_contains( strtolower( $text ), '[oxygen' ) || ! preg_match_all( '/\[oxygen [^\]]*\]/i', $text, $m ) ) {
                continue;
            }
            foreach ( $m[0] as $tag ) {
                $atts   = (array) shortcode_parse_atts( trim( substr( str_replace( '\"', '"', $tag ), 8, -1 ) ) );
                $public = in_array( $atts['data'] ?? '', COWBOY_MCP_OXYGEN_PUBLIC_DATA, true ) && ( ! isset( $atts['link'] ) || in_array( $atts['link'], COWBOY_MCP_OXYGEN_PUBLIC_DATA, true ) );
                if ( ! $public && is_object( $GLOBALS['oxygen_signature'] ?? null ) && ! $GLOBALS['oxygen_signature']->verify_signature( 'oxygen', $atts, null ) ) {
                    $why = $why ?? "element {$id} holds dynamic data that Oxygen does not trust, because its signature is missing or wrong, and a save would make it trusted";
                }
            }
        }
    } );
    return $why;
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
    if ( ! current_user_can( 'edit_post', $post_id ) || ! oxygen_vsb_current_user_can_full_access() ) {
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

/** A layout as [ id => [ node without children, parent, kids ] ]; 0 is the page itself, and knows the highest id a removed element had. */
function cowboy_mcp_oxygen_index( array $tree ): array {
    $index = [ 0 => [ 'node' => [], 'parent' => null, 'kids' => [], 'gone' => 0 ] ];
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

/** The settings an element type has a unit for, as "<name>-unit" => the unit Oxygen takes when none is stored. */
function cowboy_mcp_oxygen_default_units( string $type ): array {
    static $all = null;
    $all = $all ?? (array) apply_filters( 'ct_component_default_params', [] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Oxygen's own.
    return array_map( static fn( $u ) => is_string( $u ) ? $u : '', array_filter( (array) ( $all[ $type ] ?? [] ), static fn( $k ) => str_ends_with( (string) $k, '-unit' ), ARRAY_FILTER_USE_KEY ) );
}

/** Settings to which Oxygen puts "px" itself, whatever unit is stored. */
const COWBOY_MCP_OXYGEN_PX_ONLY = '/^(?:icon-size|icon-space-between-icons|button-size|space_around_image|image_min_width|superbox_(?:primary|secondary)_slide_distance|menu_responsive_(?:icon_size|icon_margin|padding_(?:size|top|right|bottom|left))|(?:box|text)-shadow-(?:horizontal-offset|vertical-offset|blur|spread))$/';

/** The unit a setting of an element gets at a breakpoint that has none of its own: that of the next larger one with a unit, or null. $key: "<name>-unit". */
function cowboy_mcp_oxygen_unit_above( array $options, string $break, string $state, string $key ): ?string {
    if ( '' === $break ) {
        return null;
    }
    $unit = function_exists( 'oxy_get_closest_breakpoint_value' ) ? oxy_get_closest_breakpoint_value( $key, $break, $state, $options ) : ( $options[ $state ][ $key ] ?? null );
    return is_string( $unit ) ? $unit : null;
}

/** The unit a bare number needs where "auto" or none would come from above. */
function cowboy_mcp_oxygen_number_unit( string $default ): string {
    return in_array( $default, [ 'auto', '', ' ' ], true ) ? 'px' : $default;
}

/**
 * Sizes the way Oxygen keeps them: "50%" is 50 with the setting <name>-unit at %. In the CSS it puts the two together, so a unit in the
 * value would be there twice. "auto" is a unit too, and calc(…) or another whole value goes with a blank, the editor's unit "none".
 *
 * @param array $old   The settings that are there now.
 * @param array $above The units that come from a larger breakpoint: a number keeps them.
 * @param bool  $small A breakpoint is changed.
 * @return array|string The settings, or why not.
 */
function cowboy_mcp_oxygen_split_units( array $units, array $values, array $old, array $above, bool $small = false ): array|string {
    foreach ( $values as $name => $value ) {
        if ( is_array( $value ) ) {
            $values[ $name ] = cowboy_mcp_oxygen_split_units( $units, $value, (array) ( $old[ $name ] ?? [] ), [], $small );
            if ( is_string( $values[ $name ] ) ) {
                return $values[ $name ];
            }
            continue;
        }
        $key = "{$name}-unit";
        if ( ! is_string( $value ) || '' === trim( $value ) || str_contains( $value, '[' ) ) {
            continue;
        }
        $value  = trim( $value );
        $number = '[+-]?(?:\d+\.?\d*|\.\d+)';
        $fixed  = preg_match( COWBOY_MCP_OXYGEN_PX_ONLY, (string) $name ) || ( $small && 'icon-padding' === $name ) ? 'px' : ( 'sticky_header_fade_in_speed' === $name ? 's' : '' );
        if ( '' !== $fixed ) {
            if ( ! preg_match( "/^({$number})\s*(?:{$fixed})?$/i", $value, $m ) || ! in_array( $values[ $key ] ?? $fixed, [ $fixed, '' ], true ) ) {
                return "'{$name}' is always in {$fixed} in Oxygen; send the number of {$fixed}, without another unit";
            }
            $values[ $name ] = $m[1];
            continue;
        }
        if ( ! isset( $units[ $key ] ) ) {
            continue;
        }
        if ( preg_match( "/^{$number}$/", $value ) ) {
            $has = $old[ $key ] ?? $above[ $key ] ?? $units[ $key ];
            if ( ! isset( $values[ $key ] ) && in_array( $has, [ 'auto', ' ' ], true ) ) {
                $values[ $key ] = cowboy_mcp_oxygen_number_unit( $units[ $key ] );
            }
            continue;
        }
        $time = in_array( $units[ $key ], [ 'seconds', 'minutes', 'hours', 'days' ], true ); // Read by a script, not by CSS.
        if ( preg_match( "/^({$number})\s*(" . ( $time ? 'milliseconds|seconds|minutes|hours|days' : 'px|%|em|rem|vw|vh|fr|s|ms|deg' ) . ')$/i', $value, $m ) ) {
            [ , $value, $unit ] = $m;
            $unit = strtolower( $unit );
        } elseif ( $time ) {
            return "'{$name}' must be a number, with its unit in '{$key}'";
        } else {
            $unit = 'auto' === strtolower( $value ) ? 'auto' : ' ';
        }
        if ( isset( $values[ $key ] ) && $values[ $key ] !== $unit ) {
            return "'{$name}' brings its own unit and '{$key}' names another; send the number alone, or leave '{$key}' out";
        }
        $values[ $name ] = $value;
        $values[ $key ]  = $unit;
    }
    return $values;
}

/** Put $values into the settings an element has for a state and breakpoint. Returns why not, or null. */
function cowboy_mcp_oxygen_apply_settings( array &$node, mixed $values, array $change, bool $allow, bool $nested = false ): ?string {
    if ( ! is_array( $values ) || ( $values && cowboy_mcp_oxygen_is_list( $values ) ) ) {
        return "'settings' must be an object of names and values";
    }
    $type   = (string) ( $node['name'] ?? '' );
    $allow  = $allow && in_array( $type, array_merge( COWBOY_MCP_OXYGEN_ADDABLE, COWBOY_MCP_OXYGEN_OWN ), true );
    $state  = (string) ( $change['state'] ?? 'original' );
    $break  = (string) ( $change['breakpoint'] ?? '' );
    if ( ! is_array( $node['options'] ?? null ) ) {
        $node['options'] = [];
    }
    $o      = &$node['options'];
    $states = [ 'original', 'hover', 'active', 'focus', 'before', 'after' ];
    $mine   = array_keys( array_filter( $o, static fn( $v, $k ) => is_array( $v ) && ! in_array( $k, [ 'media', 'classes' ], true ), ARRAY_FILTER_USE_BOTH ) );
    if ( ! in_array( $state, array_merge( $states, $mine ), true ) || cowboy_mcp_oxygen_key_problem( $state ) || 'custom-attributes' === strtr( $state, '_', '-' ) ) {
        return "unknown state '" . sanitize_text_field( $state ) . "'; use one of " . implode( ', ', $states );
    }
    $breaks = array_keys( (array) ( $GLOBALS['media_queries_list'] ?? [] ) );
    if ( '' !== $break && $breaks && ! in_array( $break, $breaks, true ) ) {
        return "unknown breakpoint '" . sanitize_text_field( $break ) . "'; use one of " . implode( ', ', array_diff( $breaks, [ 'default' ] ) );
    }
    $old    = (array) ( '' === $break ? ( $o[ $state ] ?? [] ) : ( $o['media'][ $break ][ $state ] ?? [] ) );
    $known  = cowboy_mcp_oxygen_known( $o );
    $now    = $old;
    $text   = static fn( $v ) => is_int( $v ) || is_float( $v ) ? (string) $v : ( is_bool( $v ) ? ( $v ? 'true' : 'false' ) : $v ); // The editor stores text.
    $units  = cowboy_mcp_oxygen_default_units( $type );
    $above  = [];
    foreach ( array_keys( array_intersect_key( $units, array_flip( array_map( static fn( $k ) => "{$k}-unit", array_keys( $values ) ) ) ) ) as $key ) {
        $above[ $key ] = cowboy_mcp_oxygen_unit_above( $o, $break, $state, $key );
    }
    $values = cowboy_mcp_oxygen_split_units( $units, array_map( $text, $values ), $old, $above, '' !== $break );
    if ( is_string( $values ) ) {
        return $values;
    }
    foreach ( $values as $name => $value ) {
        if ( ! preg_match( '/^[A-Za-z0-9_-]{1,80}$/', (string) $name ) || in_array( $name, [ 'ct_id', 'ct_parent', 'selector' ], true ) ) {
            return "'" . sanitize_text_field( (string) $name ) . "' is not a setting";
        }
        if ( null === $value ) {
            $why = cowboy_mcp_oxygen_key_problem( (string) $name );
            if ( null !== $why ) {
                return $why;
            }
            unset( $now[ $name ] );
            if ( isset( $units[ "{$name}-unit" ] ) && ! isset( $values[ "{$name}-unit" ] ) ) {
                unset( $now[ "{$name}-unit" ] ); // "auto" is stored there.
            }
            continue;
        }
        $why = cowboy_mcp_oxygen_unsafe( $value, $old[ $name ] ?? null, $allow, $known, (string) $name, $nested );
        if ( null === $why && ! $allow && 'src' === $name && 'ct_video' === $type && $value !== ( $old['src'] ?? null ) && ! preg_match( '#^https://(?:www\.)?(?:youtube\.com|youtu\.be|vimeo\.com)/[\w?=&/.-]+$#', (string) $value ) ) {
            $why = "'src' of a video must be a YouTube or Vimeo address. Pass allow_unfiltered_html: true to embed another page.";
        }
        if ( null !== $why ) {
            return $why;
        }
        $now[ $name ] = $value;
    }
    $before = $o;
    if ( '' === $break ) {
        $o[ $state ] = $now;
    } else {
        $o['media'][ $break ][ $state ] = $now;
    }
    // A smaller breakpoint with a bare number takes its unit from here. It keeps what it had when that unit is taken away, or is "auto" or none now, which gives no size.
    foreach ( array_keys( (array) ( $o['media'] ?? [] ) ) as $small ) {
        $there = $o['media'][ $small ][ $state ] ?? null;
        foreach ( is_array( $there ) ? array_intersect_key( $units, $now + $old ) : [] as $key => $default ) {
            $was = cowboy_mcp_oxygen_unit_above( $before, (string) $small, $state, $key ) ?? $default;
            if ( isset( $there[ $key ] ) || ! is_numeric( $there[ substr( $key, 0, -5 ) ] ?? null ) || in_array( $was, [ 'auto', ' ' ], true ) ) {
                continue;
            }
            $is = cowboy_mcp_oxygen_unit_above( $o, (string) $small, $state, $key ) ?? $default;
            if ( ! in_array( $is, [ 'auto', ' ' ], true ) && ( $is === $was || ! isset( $old[ $key ] ) || isset( $now[ $key ] ) ) ) {
                continue;
            }
            $o['media'][ $small ][ $state ][ $key ] = cowboy_mcp_oxygen_number_unit( $was );
        }
    }
    return null;
}

/** Text and classes of an update or a new element. Returns why not, or null. */
function cowboy_mcp_oxygen_apply_content( array &$node, array $change, array $kids, bool $allow, bool $nested = false ): ?string {
    if ( array_key_exists( 'text', $change ) ) {
        if ( ! is_string( $change['text'] ) ) {
            return "'text' must be a string";
        }
        $old   = $node['options']['ct_content'] ?? null;
        $known = cowboy_mcp_oxygen_known( $old );
        $why   = cowboy_mcp_oxygen_text_problem( $change['text'], $kids ) ?? cowboy_mcp_oxygen_unsafe( $change['text'], $old, $allow, $known, '', $nested );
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

/** An element with a text of its own. Oxygen shows only that text, not what else is put into the element. */
function cowboy_mcp_oxygen_has_text( array $node ): bool {
    return '' !== (string) ( $node['options']['ct_content'] ?? '' );
}

/** An element whose output ends up inside a text or a shortcode, see cowboy_mcp_oxygen_tag_problem(). */
function cowboy_mcp_oxygen_is_nested( array $index, int $parent ): bool {
    for ( $up = $parent; $up; $up = (int) $index[ $up ]['parent'] ) {
        if ( cowboy_mcp_oxygen_has_text( $index[ $up ]['node'] ) || 'ct_nestable_shortcode' === ( $index[ $up ]['node']['name'] ?? '' ) ) {
            return true;
        }
    }
    return false;
}

/** A change or a child without the names that hold null: some clients send all they know. Inside 'settings' a null takes a setting away. */
function cowboy_mcp_oxygen_sent( array $change ): array {
    return array_filter( $change, static fn( $v ) => null !== $v );
}

/** Why a change or a child has a name that is not known, or null. Left alone, such a name would be dropped without a word. */
function cowboy_mcp_oxygen_names_problem( array $change, string $what ): ?string {
    $content = [ 'text', 'settings', 'classes', 'state', 'breakpoint' ];
    $may     = [
        'update' => [ 'action', 'id', ...$content ],
        'add'    => [ 'action', 'type', 'parent', 'position', ...$content, 'children', 'ref' ],
        'move'   => [ 'action', 'id', 'parent', 'position' ],
        'remove' => [ 'action', 'id' ],
        'child'  => [ 'type', ...$content, 'children', 'ref' ],
    ][ $what ];
    $extra   = array_diff( array_map( 'strval', array_keys( $change ) ), $may );
    return $extra ? "'" . sanitize_text_field( (string) reset( $extra ) ) . "' is not known here; " . ( 'child' === $what ? 'a child' : "'{$what}'" ) . ' takes ' . implode( ', ', array_diff( $may, [ 'action' ] ) ) : null;
}

/** Add an element and its children to the index. Returns its id, or why not. */
function cowboy_mcp_oxygen_add_element( array &$index, array $spec, int $parent, ?int $position, int $post_id, bool $allow, array &$refs, int &$left, bool $nested = false ): int|string {
    $type = (string) ( $spec['type'] ?? '' );
    if ( ! in_array( $type, COWBOY_MCP_OXYGEN_ADDABLE, true ) || ! isset( $GLOBALS['oxygen_registered_elements'][ $type ] ) ) {
        return isset( $GLOBALS['oxygen_registered_elements'][ $type ] ) || in_array( $type, COWBOY_MCP_OXYGEN_OWN, true )
            ? "a '" . sanitize_text_field( $type ) . "' can only be added in Oxygen's editor: it can hold PHP code or needs a setup there"
            : "unknown element type '" . sanitize_text_field( $type ) . "'";
    }
    if ( --$left < 0 ) {
        return 'one call may add ' . COWBOY_MCP_OXYGEN_MAX_ADDED . ' elements';
    }
    $ref = $spec['ref'] ?? null;
    if ( null !== $ref && ( ! is_string( $ref ) || '' === trim( $ref ) || is_numeric( $ref ) || isset( $refs[ $ref ] ) ) ) {
        return "'ref' must be a name of its own for each new element, not a number";
    }
    $id   = max( $index[0]['gone'], ...array_filter( array_keys( $index ), static fn( $i ) => $i < 100000 ) ) + 1; // Oxygen numbers from 100000 itself while it shows a template.
    $slug = str_replace( [ 'ct_', 'oxy_', 'oxy-' ], [ '', '_', '-' ], $type );
    $node = [
        'id'      => $id,
        'name'    => $type,
        'options' => [ 'ct_id' => $id, 'ct_parent' => $parent, 'selector' => "{$slug}-{$id}-{$post_id}", 'nicename' => cowboy_mcp_oxygen_type_label( $type ) . " (#{$id})", 'original' => [] ],
        'depth'   => 1,
    ];
    $why = cowboy_mcp_oxygen_apply_content( $node, $spec, [], $allow, $nested ) ?? cowboy_mcp_oxygen_apply_settings( $node, $spec['settings'] ?? [], $spec, $allow, $nested );
    if ( null !== $why ) {
        return $why;
    }
    $index[ $id ] = [ 'node' => $node, 'parent' => $parent, 'kids' => [] ];
    array_splice( $index[ $parent ]['kids'], $position ?? count( $index[ $parent ]['kids'] ), 0, [ $id ] );
    if ( null !== $ref ) {
        $refs[ $ref ] = $id;
    }
    $children = $spec['children'] ?? [];
    if ( $children && ! in_array( $type, COWBOY_MCP_OXYGEN_CONTAINERS, true ) ) {
        return "a {$type} cannot hold other elements";
    }
    if ( $children && cowboy_mcp_oxygen_has_text( $node ) ) {
        return COWBOY_MCP_OXYGEN_TEXT_AND_CHILDREN;
    }
    foreach ( (array) $children as $child ) {
        $child = is_array( $child ) ? cowboy_mcp_oxygen_sent( $child ) : $child;
        $got   = is_array( $child ) ? cowboy_mcp_oxygen_names_problem( $child, 'child' ) ?? cowboy_mcp_oxygen_add_element( $index, $child, $id, null, $post_id, $allow, $refs, $left, $nested ) : 'each child must be an object with a type';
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
    $broken = cowboy_mcp_oxygen_tree_problem( $tree );
    if ( null !== $broken ) {
        return new WP_Error( 'unsafe_layout', "This layout cannot be edited from here: {$broken}. Nothing was changed. Ask the person to open it in Oxygen's editor, check it and save it there." );
    }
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
        $c      = is_array( $c ) ? cowboy_mcp_oxygen_sent( $c ) : $c;
        $action = is_array( $c ) ? (string) ( $c['action'] ?? '' ) : '';
        if ( ! in_array( $action, [ 'update', 'add', 'move', 'remove' ], true ) ) {
            return $no( $i, "'action' must be update, add, move or remove" );
        }
        $why = cowboy_mcp_oxygen_names_problem( $c, $action );
        if ( null !== $why ) {
            return $no( $i, $why );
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
            if ( $parent && cowboy_mcp_oxygen_has_text( $index[ $parent ]['node'] ) ) {
                return $no( $i, COWBOY_MCP_OXYGEN_TEXT_AND_CHILDREN );
            }
        }
        switch ( $action ) {
            case 'update':
                if ( ! array_intersect( [ 'text', 'settings', 'classes' ], array_keys( $c ) ) ) {
                    return $no( $i, 'an update needs text, settings or classes' );
                }
                $nested = cowboy_mcp_oxygen_is_nested( $index, (int) $index[ $id ]['parent'] );
                $why    = cowboy_mcp_oxygen_apply_content( $index[ $id ]['node'], $c, $index[ $id ]['kids'], $allow, $nested );
                if ( null === $why && array_key_exists( 'settings', $c ) ) {
                    $why = cowboy_mcp_oxygen_apply_settings( $index[ $id ]['node'], $c['settings'], $c, $allow, $nested );
                }
                if ( null !== $why ) {
                    return $no( $i, $why );
                }
                $done['updated'][] = $id;
                break;

            case 'add':
                $got = cowboy_mcp_oxygen_add_element( $index, $c, $parent, $c['position'] ?? null, $post_id, $allow, $refs, $left, cowboy_mcp_oxygen_is_nested( $index, $parent ) );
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
                    $index[0]['gone']  = max( $index[0]['gone'], $next < 100000 ? $next : 0 );
                    unset( $index[ $next ] );
                }
                break;
        }
    }
    $new             = $tree;
    $new['children'] = cowboy_mcp_oxygen_build( $index, $moved );
    $nested_why      = cowboy_mcp_oxygen_nested_problem( $new, $tree );
    if ( null !== $nested_why ) {
        return new WP_Error( 'invalid_changes', 'An element placed inside a text was refused: ' . rtrim( $nested_why, '.' ) . '. Nothing was changed.' );
    }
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
        return new WP_Error( 'oxygen_error', 'Oxygen did not store the layout as sent: ' . ( preg_match( '/\[oxygen [^\]]*\\\\/i', implode( "\n", cowboy_mcp_oxygen_strings( $tree ) ) )
            ? "it holds dynamic data with a backslash, such as a date format, and the save takes backslashes in it away. Change this page in Oxygen's editor." // Also when the change is elsewhere.
            : 'another plugin probably changed it during the save.' ) );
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

/** Max pages whose CSS is rebuilt at once after a change of global colors or fonts. */
const COWBOY_MCP_OXYGEN_MAX_REBUILD = 100;

/**
 * CSS after a change of global colors or fonts, also after its undo. Pages write the colors and fonts they use into
 * their own CSS file, so those are rebuilt too. Returns how many pages are left for Oxygen's own button.
 */
function cowboy_mcp_oxygen_rebuild_global_css( string $option ): int {
    global $wpdb, $oxygen_vsb_global_colors;
    $colors = 'oxygen_vsb_global_colors' === $option;
    if ( $colors ) {
        $oxygen_vsb_global_colors = oxy_get_global_colors(); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Oxygen's own.
    }
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
    $ids  = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT m.post_id FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE m.meta_key = '_ct_builder_json' AND p.post_type <> 'revision' AND p.post_status <> 'trash' AND m.meta_value LIKE %s", '%' . $wpdb->esc_like( $colors ? 'color(' : '"global"' ) . '%' ) );
    $left = max( 0, count( $ids ) - COWBOY_MCP_OXYGEN_MAX_REBUILD );
    $stop = microtime( true ) + 20; // Well inside the time a web request gets, so the change is always recorded.
    foreach ( array_slice( $ids, 0, COWBOY_MCP_OXYGEN_MAX_REBUILD ) as $id ) {
        $left += microtime( true ) < $stop && cowboy_mcp_oxygen_rebuild_css( (int) $id ) ? 0 : 1;
    }
    if ( $colors || $left ) { // Fonts done do not mean that colors are.
        update_option( 'oxygen_global_colors_cache_update_required', $left > 0 ); // Oxygen's own notice asks to regenerate the rest.
    }
    oxygen_vsb_cache_universal_css();
    return $left;
}
