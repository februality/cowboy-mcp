<?php
defined( 'ABSPATH' ) || exit;

/* ================================================================
 *  Guard — return empty when Oxygen Classic (4.x) is not active.
 *  Oxygen 6 brings its own tools, which arrive through the Abilities bridge.
 * ================================================================ */

if ( ! Cowboy_MCP_Tools::domain_available( __FILE__ ) ) {
    return [ 'tools' => [], 'handlers' => [] ];
}

require_once __DIR__ . '/layout.php';

$cowboy_mcp_oxygen_ro = [ 'readOnlyHint' => true, 'destructiveHint' => false, 'idempotentHint' => true, 'openWorldHint' => false ];
$cowboy_mcp_oxygen_rw = [ 'readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false ];

return [
    'tools' => [
        Cowboy_MCP_Tools::tool( 'wp_oxygen_list_layouts', '[Oxygen Classic] List the pages, posts and templates that have an Oxygen Classic layout, with their number of elements. A template (post type ct_template) shows on every page that uses it.', [
            'post_type' => [ 'type' => 'string', 'description' => 'Limit to one post type, e.g. page or ct_template (default: all)' ],
            'search'    => [ 'type' => 'string', 'description' => 'Search in titles' ],
            'limit'     => [ 'type' => 'integer', 'description' => 'Max items (1-100)', 'default' => 50 ],
            'offset'    => [ 'type' => 'integer', 'description' => 'Items to skip', 'default' => 0 ],
        ], [ 'title' => 'List Oxygen Layouts' ] + $cowboy_mcp_oxygen_ro ),

        Cowboy_MCP_Tools::tool( 'wp_oxygen_get_layout', '[Oxygen Classic] Read the layout of a page, post or template: a list of elements, parents before their children, each with id, type, parent, position, text, settings (styles, links, images), and the settings of other states and breakpoints. Use these ids and names in wp_oxygen_update_layout. PHP code is left out and marked has_php.', [
            'post_id'    => [ 'type' => 'integer', 'description' => 'Page, post or template ID', 'required' => true ],
            'element_id' => [ 'type' => 'integer', 'description' => 'Only this element and what is inside it' ],
            'summarize'  => [ 'type' => 'boolean', 'description' => 'Only ids, types, names, places and shortened texts', 'default' => false ],
        ], [ 'title' => 'Get Oxygen Layout' ] + $cowboy_mcp_oxygen_ro ),

        Cowboy_MCP_Tools::tool( 'wp_oxygen_update_layout', '[Oxygen Classic] Change the layout of a page, post or template: change, add, move or remove elements. Read it with wp_oxygen_get_layout first. Changes run in order; if one is refused, nothing is changed. Oxygen keeps a revision and its CSS is rebuilt. PHP code cannot be added or changed. Undoable.', [
            'post_id' => [ 'type' => 'integer', 'description' => 'Page, post or template ID', 'required' => true ],
            'changes' => [ 'type' => 'array', 'required' => true, 'description' => 'Up to 200 changes. update: id with text, settings or classes. add: type and parent, with position, text, settings, classes, children. move: id and parent, with position. remove: id (also removes what is inside; needs confirm in Safe mode).', 'items' => [
                'type'       => 'object',
                'properties' => [
                    'action'     => [ 'type' => 'string', 'enum' => [ 'update', 'add', 'move', 'remove' ] ],
                    'id'         => [ 'type' => [ 'integer', 'string' ], 'description' => 'Element id, or the ref of an element added earlier in this call' ],
                    'type'       => [ 'type' => 'string', 'description' => 'add: ' . implode( ', ', COWBOY_MCP_OXYGEN_ADDABLE ) ],
                    'parent'     => [ 'type' => [ 'integer', 'string' ], 'description' => 'add, move: id or ref of the element to put it in; 0 is the page itself' ],
                    'position'   => [ 'type' => 'integer', 'description' => 'add, move: place among its siblings, from 0 (default: last)' ],
                    'text'       => [ 'type' => 'string', 'description' => 'New text (HTML). Keep each <span id="ct-placeholder-N"></span>: a nested element shows there. For a shortcode of another plugin add a ct_shortcode with the setting full_shortcode.' ],
                    'settings'   => [ 'type' => 'object', 'description' => 'Setting => value, named as wp_oxygen_get_layout shows them; to see which ones a type takes, read an element of that type. A size can bring its unit (50%, 2em, auto, calc(…)), which Oxygen keeps as <name>-unit; a number alone keeps the unit that is set, px if none. Others stay; null removes one.' ],
                    'state'      => [ 'type' => 'string', 'description' => 'Settings are for this state: original (default), hover, active, focus, before, after' ],
                    'breakpoint' => [ 'type' => 'string', 'description' => 'Settings are for this breakpoint only, e.g. tablet, phone-landscape, phone-portrait' ],
                    'classes'    => [ 'type' => 'array', 'items' => [ 'type' => 'string' ], 'description' => 'All CSS classes of the element' ],
                    'children'   => [ 'type' => 'array', 'items' => [ 'type' => 'object' ], 'description' => 'add: elements inside it, each with type, text, settings, classes, children, ref' ],
                    'ref'        => [ 'type' => 'string', 'description' => 'add: a name later changes in this call can use for the new element' ],
                ],
                'required'   => [ 'action' ],
            ] ],
            'allow_unfiltered_html' => [ 'type' => 'boolean', 'description' => 'Permit new scripts, custom CSS or JavaScript, shortcodes, iframes and other values that are more than plain text, styles and addresses. Default false; they run on the front end and can introduce stored XSS.', 'default' => false ],
            'confirm' => [ 'type' => 'boolean', 'description' => 'Needed in Safe mode when the call removes elements', 'default' => false ],
        ], [ 'title' => 'Update Oxygen Layout' ] + $cowboy_mcp_oxygen_rw ),

        Cowboy_MCP_Tools::tool( 'wp_oxygen_get_global_styles', '[Oxygen Classic] Read the global colors and fonts. An element uses a global color as color(ID).', [], [ 'title' => 'Get Oxygen Global Styles' ] + $cowboy_mcp_oxygen_ro ),

        Cowboy_MCP_Tools::tool( 'wp_oxygen_update_global_styles', '[Oxygen Classic] Change global colors or global fonts, one of the two per call. The whole site changes. The CSS is rebuilt. Undoable.', [
            'colors' => [ 'type' => 'array', 'description' => 'Colors: {id, value} changes one, {name, value} adds one', 'items' => [ 'type' => 'object', 'properties' => [ 'id' => [ 'type' => 'integer' ], 'name' => [ 'type' => 'string' ], 'value' => [ 'type' => 'string', 'description' => 'e.g. #1a2b3c or rgba(0,0,0,0.5)' ] ], 'required' => [ 'value' ] ] ],
            'fonts'  => [ 'type' => 'object', 'description' => 'Name of the global font => font family, e.g. {"Text": "Inter"}' ],
        ], [ 'title' => 'Update Oxygen Global Styles' ] + $cowboy_mcp_oxygen_rw ),
    ],

    'handlers' => [
        'wp_oxygen_list_layouts' => function ( array $a ): array|WP_Error {
            global $wpdb;
            $limit  = max( 1, min( 100, (int) ( $a['limit'] ?? 50 ) ) );
            $offset = max( 0, (int) ( $a['offset'] ?? 0 ) );
            $like   = '%' . $wpdb->esc_like( sanitize_text_field( (string) ( $a['search'] ?? '' ) ) ) . '%';
            $type   = sanitize_key( (string) ( $a['post_type'] ?? '' ) );
            // Not WP_Query: plugins that filter it can hide Oxygen's templates.
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
            $ids   = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT p.ID FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_ct_builder_json' AND m.meta_value LIKE %s WHERE p.post_type <> 'revision' AND p.post_status IN ('publish','draft','pending','private','future') AND ( %s = '' OR p.post_type = %s ) AND p.post_title LIKE %s ORDER BY p.post_type, p.ID", '%"children"%', $type, $type, $like ) ) );
            _prime_post_caches( $ids, false, false );
            $ids   = array_values( array_filter( $ids, static fn( $id ) => current_user_can( 'edit_post', $id ) ) );
            $rows = [];
            foreach ( array_map( 'get_post', array_slice( $ids, $offset, $limit ) ) as $p ) {
                $count = 0;
                cowboy_mcp_oxygen_walk( cowboy_mcp_oxygen_tree( $p->ID )['children'] ?? [], static function () use ( &$count ) {
                    $count++;
                } );
                $rows[] = [ 'id' => $p->ID, 'title' => $p->post_title, 'post_type' => $p->post_type, 'status' => $p->post_status, 'elements' => $count ];
            }
            return [ 'total' => count( $ids ), 'count' => count( $rows ), 'layouts' => $rows ];
        },

        'wp_oxygen_get_layout' => function ( array $a ): array|WP_Error {
            $id   = (int) ( $a['post_id'] ?? 0 );
            $post = get_post( $id );
            if ( ! $post || 'revision' === $post->post_type || ! current_user_can( 'edit_post', $id ) ) {
                return new WP_Error( 'not_found', "Post #{$id} not found." );
            }
            $tree = cowboy_mcp_oxygen_tree( $id );
            if ( null === $tree ) {
                return new WP_Error( 'not_oxygen_page', "Post #{$id} has no Oxygen Classic layout. See wp_oxygen_list_layouts." );
            }
            $list = cowboy_mcp_oxygen_flatten( $tree );
            if ( ! empty( $a['element_id'] ) ) {
                $in   = [ (int) $a['element_id'] => true ];
                $list = array_values( array_filter( $list, static function ( $e ) use ( &$in ) {
                    if ( ! isset( $in[ $e['id'] ] ) && ! isset( $in[ $e['parent'] ] ) ) {
                        return false;
                    }
                    $in[ $e['id'] ] = true; // Parents come first, so its children are found too.
                    return true;
                } ) );
                if ( ! $list ) {
                    return new WP_Error( 'not_found', 'Element ' . (int) $a['element_id'] . " is not in the layout of post #{$id}." );
                }
            }
            if ( ! empty( $a['summarize'] ) ) {
                $list = array_map( static function ( $e ) {
                    $e = array_intersect_key( $e, array_flip( [ 'id', 'type', 'name', 'parent', 'position', 'text', 'has_php' ] ) );
                    if ( isset( $e['text'] ) ) {
                        $e['text'] = mb_strimwidth( trim( wp_strip_all_tags( $e['text'] ) ), 0, 120, '…', 'UTF-8' );
                    }
                    return $e;
                }, $list );
            }
            return [ 'post_id' => $id, 'title' => $post->post_title, 'post_type' => $post->post_type, 'status' => $post->post_status, 'count' => count( $list ), 'elements' => $list ];
        },

        'wp_oxygen_update_layout' => function ( array $a ): array|WP_Error {
            $plan = cowboy_mcp_oxygen_layout_plan( $a );
            if ( is_wp_error( $plan ) ) {
                return $plan;
            }
            if ( $plan['removes'] && empty( $a['confirm'] ) && ! empty( Cowboy_MCP_Tools::get_settings()['safe_mode'] ) ) {
                return new WP_Error( 'confirmation_required', 'Safe mode is on, and this removes ' . count( $plan['report']['removed'] ) . ' element(s). Nothing was changed. Resend with confirm: true.' );
            }
            return cowboy_mcp_oxygen_save( $plan );
        },

        'wp_oxygen_get_global_styles' => function (): array {
            $colors = oxy_get_global_colors();
            return [
                'colors' => array_map( static fn( $c ) => [ 'id' => (int) $c['id'], 'name' => (string) ( $c['name'] ?? '' ), 'value' => (string) ( $c['value'] ?? '' ) ], array_values( (array) $colors['colors'] ) ),
                'fonts'  => (object) ( ct_get_global_settings()['fonts'] ?? [] ),
            ];
        },

        'wp_oxygen_update_global_styles' => function ( array $a ): array|WP_Error {
            $plan = cowboy_mcp_oxygen_styles_plan( $a );
            if ( is_wp_error( $plan ) ) {
                return $plan;
            }
            update_option( $plan['option'], $plan['value'] );
            $left = cowboy_mcp_oxygen_rebuild_global_css( $plan['option'] );
            return [ 'changed' => $plan['changed'] ] + ( $left ? [ 'note' => "{$left} page(s) still show the old " . ( 'ct_global_settings' === $plan['option'] ? 'fonts' : 'colors' ) . ". Regenerate the CSS cache in Oxygen > Settings > CSS Cache." ] : [] );
        },
    ],
];
