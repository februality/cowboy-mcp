<?php
/**
 * wp_i18n_create_translation: a post in another language, linked to its source, that starts as a copy of it.
 *
 * Who copies what: Polylang copies the custom fields, page template, featured image, post format and terms, and
 * whatever other plugins ask it to; this file adds ACF's field references, page builder layouts and the SEO fields
 * Polylang leaves out, and sets the terms itself. The source is usually live: everything runs with Polylang's sync
 * detached, and a step that fails removes the new post again.
 */

defined( 'ABSPATH' ) || exit;

/** Post meta that holds a page builder's layout. */
const COWBOY_MCP_I18N_BUILDER_META = [
    'elementor'      => [ '_elementor_data', '_elementor_edit_mode', '_elementor_template_type', '_elementor_version', '_elementor_pro_version', '_elementor_page_settings' ],
    'beaver-builder' => [ '_fl_builder_enabled', '_fl_builder_data', '_fl_builder_data_settings', '_fl_builder_draft', '_fl_builder_draft_settings' ],
    'siteorigin'     => [ 'panels_data' ],
];

/** Builder => its name, and the tool that changes a page's layout. */
const COWBOY_MCP_I18N_BUILDERS = [
    'elementor'      => [ 'Elementor', '' ],
    'beaver-builder' => [ 'Beaver Builder', 'wp_beaver_update_layout' ],
    'siteorigin'     => [ 'SiteOrigin', 'wp_siteorigin_edit_layout' ],
];

/** Post meta of the source alone, besides what a draft copy leaves out: see cowboy_mcp_i18n_is_own_meta(). */
const COWBOY_MCP_I18N_OWN_META = [
    // SEO plugins: a copied canonical URL tells search engines the translation is the source; the rest rates or indexes the source.
    '_yoast_wpseo_canonical', '_yoast_wpseo_is_cornerstone',
    'rank_math_canonical_url', 'rank_math_pillar_content', 'rank_math_seo_score', 'rank_math_analytic_object_id', 'rank_math_internal_links_processed',
    '_seopress_robots_canonical',
    // View counters of WP-PostViews and common themes. They are ordinary custom fields, which Polylang copies.
    'views', 'post_views_count', 'wpb_post_views_count', 'tie_views',
];

/** What Elementor makes from a page's content or notes about it. */
const COWBOY_MCP_I18N_OWN_ELEMENTOR_META = '/^_elementor_(controls_usage|screenshot.*|migrations_state_.+|used_global_class(_preview)?|global_class_usage_indexed(_preview)?|markdown_cache)$/';

/** SEO fields that stay with the source. */
const COWBOY_MCP_I18N_OWN_SEO = [ 'canonical_url', 'cornerstone' ];

function cowboy_mcp_i18n_is_own_meta( string $key ): bool {
    return Cowboy_MCP_Drafts::skip_meta( $key )
        || in_array( $key, COWBOY_MCP_I18N_OWN_META, true )
        || preg_match( COWBOY_MCP_I18N_OWN_ELEMENTOR_META, $key );
}

/** Whether the source's publish date can be copied: a draft may have none, and a future one would schedule the translation. */
function cowboy_mcp_i18n_has_past_date( WP_Post $source ): bool {
    return '0000-00-00 00:00:00' !== $source->post_date_gmt && strtotime( $source->post_date_gmt . ' UTC' ) <= time();
}

/* ================================================================
 *  Refusals, shared by the preview and the call
 * ================================================================ */

/** PRE_DISPATCH check of wp_i18n_create_translation. Returns the arguments, source_id as an integer. */
function cowboy_mcp_i18n_check_create( array $args ): array|WP_Error {
    if ( 'post' !== $args['object_type'] ) {
        return new WP_Error( 'invalid_params', 'object_type must be "post" (any post type, pages too).' );
    }
    $error = cowboy_mcp_i18n_language_error( $args['language'] );
    if ( $error ) {
        return $error;
    }
    $object = cowboy_mcp_i18n_resolve( 'post', $args['source_id'], 'source_id' );
    if ( is_wp_error( $object ) ) {
        return $object;
    }
    [ 'id' => $id, 'lang' => $own ] = $object;
    $args['source_id'] = $id;
    $lang              = $args['language'];
    $source            = get_post( $id );

    if ( in_array( $source->post_status, [ 'trash', 'auto-draft' ], true ) ) {
        return new WP_Error( 'invalid_source', 'trash' === $source->post_status ? "Post {$id} is in the trash. Restore it first." : "Post {$id} is an unsaved new post." );
    }
    if ( null === $own ) {
        return new WP_Error( 'source_no_language', "Post {$id} has no language, so nothing can be linked to it as a translation. Set its language with wp_i18n_set_language first." );
    }
    $group = Cowboy_MCP_Polylang::group( 'post', $id );
    if ( ( $group[ $own ] ?? $id ) !== $id ) {
        return new WP_Error( 'source_group_mismatch', "Post {$id} is attached to the translations of post {$group[ $own ]} but is not one of them (a duplicate, probably). Detach it with wp_i18n_link_translations (action unlink) first." );
    }
    if ( $own === $lang ) {
        return new WP_Error( 'same_language', "Post {$id} is already in \"{$lang}\"." );
    }
    $existing = isset( $group[ $lang ] ) ? get_post( $group[ $lang ] ) : null;
    if ( $existing ) {
        return new WP_Error( 'translation_exists', "Post {$id} already has a \"{$lang}\" translation: post {$existing->ID} (status {$existing->post_status})." . ( 'trash' === $existing->post_status ? ' Restore it from the trash, or delete it for good first.' : ' Edit that one.' ) );
    }

    foreach ( [ 'title', 'content', 'excerpt', 'slug' ] as $field ) {
        if ( isset( $args[ $field ] ) && ! is_string( $args[ $field ] ) ) {
            return new WP_Error( 'invalid_params', "{$field} must be a string." );
        }
    }
    return cowboy_mcp_i18n_status_error( $args, $source )
        ?? cowboy_mcp_i18n_content_error( $args, $source )
        ?? cowboy_mcp_i18n_seo_error( $args )
        ?? $args;
}

function cowboy_mcp_i18n_status_error( array $args, WP_Post $source ): ?WP_Error {
    $status = $args['status'] ?? 'draft';
    if ( ! in_array( $status, [ 'draft', 'pending', 'publish' ], true ) ) {
        return new WP_Error( 'invalid_params', 'status must be draft, pending or publish.' );
    }
    if ( 'publish' !== $status ) {
        return null;
    }
    if ( null !== Cowboy_MCP_Security::current_scope() ) {
        return new WP_Error( 'publish_not_allowed', 'Only a connection with full access can publish a translation directly. Create it as a draft.' );
    }
    if ( 'publish' !== $source->post_status ) {
        return new WP_Error( 'source_not_published', "Post {$source->ID} is not published (status {$source->post_status}), and a published translation would make its text public. Create a draft." );
    }
    if ( ! empty( Cowboy_MCP_Tools::get_settings()['safe_mode'] ) && empty( $args['confirm'] ) ) {
        return new WP_Error( 'confirmation_required', 'Safe mode is on, and this would put the translation live at once. Resend with confirm: true, or create a draft for the owner to review.' );
    }
    return null;
}

/** The agent's content may not carry script unless it says so; block attributes may keep what the source has in its own. */
function cowboy_mcp_i18n_content_error( array $args, WP_Post $source ): ?WP_Error {
    if ( ! isset( $args['content'] ) || ! empty( $args['allow_unfiltered_html'] ) ) {
        return null;
    }
    if ( ! Cowboy_MCP_Security::script_capable_count( $args['content'] ) && ! cowboy_mcp_post_content_gate( $args, $source->post_content ) ) {
        return null;
    }
    return new WP_Error( 'unfiltered_html_blocked', 'The content holds markup that can run script (a script, iframe, embed, svg, form or style element, an event handler or a script URL), in its text or in block attributes. Pass allow_unfiltered_html: true if that is intended.' );
}

function cowboy_mcp_i18n_seo_error( array $args ): ?WP_Error {
    if ( ! isset( $args['seo'] ) ) {
        return null;
    }
    $seo = $args['seo'];
    if ( ! is_array( $seo ) || array_diff_key( $seo, [ 'title' => 1, 'description' => 1 ] ) || $seo !== array_filter( $seo, 'is_string' ) ) {
        return new WP_Error( 'invalid_params', 'seo takes title and description, both strings. Set other SEO fields with wp_seo_update_meta afterwards.' );
    }
    if ( $seo && ! cowboy_mcp_i18n_seo_adapter() ) {
        return new WP_Error( 'provider_api_unavailable', 'No supported SEO plugin is active, so leave seo out.' );
    }
    return null;
}

/* ================================================================
 *  What a translation takes along
 * ================================================================ */

function cowboy_mcp_i18n_seo_adapter(): ?array {
    return function_exists( 'cowboy_mcp_seo_adapter' ) ? cowboy_mcp_seo_adapter() : null;
}

/** The SEO fields set on a post, without those that stay with the source. */
function cowboy_mcp_i18n_seo_fields( int $id ): array {
    $adapter = cowboy_mcp_i18n_seo_adapter();
    return $adapter ? array_diff_key( array_filter( ( $adapter['read'] )( $id ) ), array_flip( COWBOY_MCP_I18N_OWN_SEO ) ) : [];
}

/** The builder a page was made with, or null. */
function cowboy_mcp_i18n_builder( int $id ): ?string {
    if ( 'builder' === get_post_meta( $id, '_elementor_edit_mode', true ) ) {
        return 'elementor';
    }
    if ( get_post_meta( $id, '_fl_builder_enabled', true ) ) {
        return 'beaver-builder';
    }
    return get_post_meta( $id, 'panels_data', true ) ? 'siteorigin' : null;
}

/**
 * The terms a translation gets, and those that have no translation. A translated taxonomy left empty gets its default
 * term in that language: WordPress would add the one in the source's language.
 *
 * @return array{0: array<string,int[]>, 1: array[]} Taxonomy => term ids; [ taxonomy, id, name ] each.
 */
function cowboy_mcp_i18n_terms_for( WP_Post $source, string $lang ): array {
    $set = $untranslated = [];
    foreach ( array_diff( get_object_taxonomies( $source->post_type ), Cowboy_MCP_Polylang::TAXONOMIES ) as $taxonomy ) {
        $terms = wp_get_object_terms( $source->ID, $taxonomy, [ 'lang' => '' ] );
        $terms = is_wp_error( $terms ) ? [] : $terms;
        if ( ! Cowboy_MCP_Polylang::translates( 'term', $taxonomy ) ) {
            $set[ $taxonomy ] = array_map( 'intval', wp_list_pluck( $terms, 'term_id' ) );
            continue;
        }
        $set[ $taxonomy ] = [];
        foreach ( $terms as $term ) {
            $translated = (int) pll_get_term( $term->term_id, $lang );
            if ( $translated ) {
                $set[ $taxonomy ][] = $translated;
            } else {
                $untranslated[] = [ 'taxonomy' => $taxonomy, 'id' => (int) $term->term_id, 'name' => $term->name ];
            }
        }
        if ( ! $set[ $taxonomy ] && is_taxonomy_hierarchical( $taxonomy ) && ( $terms || 'category' !== $taxonomy || 'post' === $source->post_type ) ) {
            $default          = (int) get_option( 'category' === $taxonomy ? 'default_category' : "default_term_{$taxonomy}" );
            $set[ $taxonomy ] = array_filter( [ $default ? (int) pll_get_term( $default, $lang ) : 0 ] );
        }
    }
    return [ $set, $untranslated ];
}

/**
 * The synced patterns a text uses that are in another language. WordPress shows nothing for a pattern that is not
 * published, so only a published translation can take the place of one.
 *
 * @return array{0: array<int,int>, 1: array[]} Pattern id => id of its translation; [ id, title, translation? ] of the others.
 */
function cowboy_mcp_i18n_patterns( string $content, string $lang ): array {
    if ( ! str_contains( $content, 'wp:' ) || ! Cowboy_MCP_Polylang::translates( 'post', 'wp_block' ) ) {
        return [ [], [] ];
    }
    $refs = [];
    $walk = static function ( array $blocks ) use ( &$walk, &$refs ): void {
        foreach ( $blocks as $block ) {
            if ( 'core/block' === $block['blockName'] && is_numeric( $block['attrs']['ref'] ?? null ) ) {
                $refs[] = (int) $block['attrs']['ref'];
            }
            $walk( $block['innerBlocks'] );
        }
    };
    $walk( parse_blocks( $content ) );

    $translated = $others = [];
    foreach ( array_unique( $refs ) as $id ) {
        $pattern = $id > 0 ? get_post( $id ) : null;
        if ( ! $pattern || 'wp_block' !== $pattern->post_type || Cowboy_MCP_Polylang::language( 'post', $id ) === $lang ) {
            continue;
        }
        $other = get_post( Cowboy_MCP_Polylang::group( 'post', $id )[ $lang ] ?? -1 );
        if ( $other && 'publish' === $other->post_status ) {
            $translated[ $id ] = $other->ID;
        } else {
            $others[] = [ 'id' => $id, 'title' => $pattern->post_title ] + ( $other ? [ 'translation' => [ 'id' => $other->ID, 'status' => $other->post_status ] ] : [] );
        }
    }
    return [ $translated, $others ];
}

/** Point a text's pattern blocks at other patterns (id => id). Everything else stays byte for byte. */
function cowboy_mcp_i18n_swap_patterns( string $content, array $swap ): string {
    if ( ! $swap ) {
        return $content;
    }
    return (string) preg_replace_callback( '/(<!--\s+wp:(?:core\/)?block\s+)(\{.*?\})(?=\s+\/?-->)/s', static function ( array $m ) use ( $swap ): string {
        $attrs = json_decode( $m[2], true );
        $ref   = is_array( $attrs ) && is_numeric( $attrs['ref'] ?? null ) ? (int) $attrs['ref'] : 0;
        if ( ! isset( $swap[ $ref ] ) ) {
            return $m[0];
        }
        $want = [ 'ref' => $swap[ $ref ] ] + $attrs;
        $json = (string) preg_replace( "/\"ref\"\s*:\s*{$ref}(?!\d)/", '"ref":' . $swap[ $ref ], $m[2], 1 );
        // The number may have been found inside another attribute.
        return $m[1] . ( json_decode( $json, true ) == $want ? $json : serialize_block_attributes( $want ) ); // phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- key order does not matter
    }, $content );
}

/**
 * What came along from the source ($new given), or would.
 *
 * @return array{fields: string[], custom_fields: string[], builder: ?string, seo: string[]}
 */
function cowboy_mcp_i18n_copied( WP_Post $source, array $args, int $new = 0 ): array {
    $template = get_post_meta( $source->ID, '_wp_page_template', true );
    $fields   = [
        'title'          => ! isset( $args['title'] ) && '' !== $source->post_title,
        'content'        => ! isset( $args['content'] ) && '' !== $source->post_content,
        'excerpt'        => ! isset( $args['excerpt'] ) && '' !== $source->post_excerpt,
        'date'           => cowboy_mcp_i18n_has_past_date( $source ),
        'password'       => '' !== $source->post_password,
        'parent'         => cowboy_mcp_i18n_parent_for( $source, $args['language'] ) > 0,
        'page_template'  => $template && 'default' !== $template,
        'featured_image' => (bool) get_post_thumbnail_id( $source->ID ),
        'post_format'    => (bool) get_post_format( $source->ID ),
        'sticky'         => is_sticky( $source->ID ),
    ];
    $layout = array_merge( ...array_values( COWBOY_MCP_I18N_BUILDER_META ) );
    $keys   = array_filter(
        array_map( 'strval', array_keys( get_post_meta( $source->ID ) ) ),
        static fn( $key ) => ! is_protected_meta( $key, 'post' ) && ! cowboy_mcp_i18n_is_own_meta( $key ) && ! in_array( $key, $layout, true ) && ( ! $new || metadata_exists( 'post', $new, $key ) )
    );
    return [
        'fields'        => array_keys( array_filter( $fields ) ),
        'custom_fields' => array_values( $keys ),
        'builder'       => cowboy_mcp_i18n_builder( $source->ID ),
        'seo'           => array_keys( array_diff_key( cowboy_mcp_i18n_seo_fields( $new ?: $source->ID ), $args['seo'] ?? [] ) ),
    ];
}

/** The parent page in the target language, 0 when it has none. */
function cowboy_mcp_i18n_parent_for( WP_Post $source, string $lang ): int {
    $parent = $source->post_parent ? get_post( $source->post_parent ) : null;
    if ( ! $parent ) {
        return 0;
    }
    return Cowboy_MCP_Polylang::translates( 'post', $parent->post_type )
        ? (int) ( Cowboy_MCP_Polylang::group( 'post', $parent->ID )[ $lang ] ?? 0 )
        : $parent->ID;
}

/** The lists of what still needs a translation, for the preview and the result. */
function cowboy_mcp_i18n_open_items( WP_Post $source, array $args ): array {
    [ $translated, $others ] = cowboy_mcp_i18n_patterns( $args['content'] ?? $source->post_content, $args['language'] );
    $replace                 = [];
    foreach ( isset( $args['content'] ) ? $translated : [] as $id => $use ) {
        $replace[] = [ 'id' => $id, 'title' => get_post( $id )->post_title, 'use_id' => $use ];
    }
    return [ 'untranslated_terms' => cowboy_mcp_i18n_terms_for( $source, $args['language'] )[1] ]
        + ( $others ? [ 'untranslated_patterns' => $others ] : [] )
        + ( $replace ? [ 'patterns_to_replace' => $replace ] : [] );
}

/** The dry-run plan. The arguments passed cowboy_mcp_i18n_check_create(). */
function cowboy_mcp_i18n_create_plan( array $args ): array {
    $source = get_post( $args['source_id'] );
    return [
        'source'     => [ 'id' => $source->ID, 'title' => $source->post_title, 'language' => Cowboy_MCP_Polylang::language( 'post', $source->ID ) ],
        'language'   => $args['language'],
        'status'     => $args['status'] ?? 'draft',
        'would_copy' => cowboy_mcp_i18n_copied( $source, $args ),
    ] + cowboy_mcp_i18n_open_items( $source, $args );
}

/* ================================================================
 *  Creating it
 * ================================================================ */

/** Handler of wp_i18n_create_translation. */
function cowboy_mcp_i18n_create( array $args ): array|WP_Error {
    return cowboy_mcp_i18n_locked( (int) $args['source_id'], static function () use ( $args ): array|WP_Error {
        $args = cowboy_mcp_i18n_check_create( $args );
        return is_wp_error( $args ) ? $args : Cowboy_MCP_Polylang::without_sync( static fn() => cowboy_mcp_i18n_create_post( $args ) );
    } );
}

/**
 * Run $fn while no other request changes the group of this post, reading the group as the database has it by then.
 * Agents ask for several languages at once, and each call rewrites the whole group: the last one would drop the
 * translations the others had just added. Where the database has no such locks, $fn runs without one.
 */
function cowboy_mcp_i18n_locked( int $id, callable $fn ): mixed {
    global $wpdb;
    $members = Cowboy_MCP_Polylang::group( 'post', $id );
    $name    = '|' . $wpdb->posts . '|cowboy_mcp_i18n|' . ( $members ? min( $members ) : $id );
    $quiet   = $wpdb->suppress_errors( true );
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- an advisory lock, not data
    $got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( SHA1( CONCAT( DATABASE(), %s ) ), %d )', $name, 20 ) );
    $wpdb->suppress_errors( $quiet );
    if ( '0' === (string) $got ) {
        return new WP_Error( 'busy', "Another request is creating a translation of post {$id}. Try again in a moment." );
    }
    try {
        wp_cache_set( 'last_changed', microtime(), 'terms' );
        clean_object_term_cache( $id, (string) get_post_type( $id ) );
        $groups = wp_get_object_terms( $id, 'post_translations', [ 'fields' => 'ids' ] );
        if ( $groups && ! is_wp_error( $groups ) ) {
            clean_term_cache( $groups, 'post_translations', false );
        }
        return $fn();
    } finally {
        if ( '1' === (string) $got ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- an advisory lock, not data
            $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( SHA1( CONCAT( DATABASE(), %s ) ) )', $name ) );
        }
    }
}

/**
 * Make the translation. It is a draft until the last step, so that whatever reacts to a post going live finds it
 * complete. Runs inside without_sync().
 */
function cowboy_mcp_i18n_create_post( array $args ): array|WP_Error {
    global $wpdb;
    $source = get_post( $args['source_id'] );
    $lang   = $args['language'];
    $status = $args['status'] ?? 'draft';
    $open   = cowboy_mcp_i18n_open_items( $source, $args );

    // Text copied from the source is not filtered again on a site where nobody may post unfiltered HTML.
    $exact = ! isset( $args['content'] ) && false !== has_filter( 'content_save_pre', 'wp_filter_post_kses' );
    if ( $exact ) {
        kses_remove_filters();
    }
    // An exception inside wp_insert_post() would not tell us the id of the row it leaves behind.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    $last = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );
    $new  = 0;
    $note = static function ( $id ) use ( $last, $source, &$new ): void {
        if ( ! $new && (int) $id > $last && get_post_type( (int) $id ) === $source->post_type ) {
            $new = (int) $id;
        }
    };
    add_action( 'add_term_relationship', $note, PHP_INT_MIN );
    add_action( 'clean_post_cache', $note, PHP_INT_MIN );
    try {
        $new = cowboy_mcp_i18n_must( pll_insert_post( wp_slash( cowboy_mcp_i18n_post_data( $source, $args ) ), $lang ) );
        if ( Cowboy_MCP_Polylang::language( 'post', $new ) !== $lang || ( Cowboy_MCP_Polylang::group( 'post', $source->ID )[ $lang ] ?? 0 ) !== $new ) {
            throw new RuntimeException( 'Polylang did not link it to the source.' );
        }
        cowboy_mcp_i18n_fill_post( $source, $new, $args );
        if ( 'draft' !== $status ) {
            // Without page_template: WordPress refuses one the theme no longer has.
            cowboy_mcp_i18n_must( wp_update_post( [ 'ID' => $new, 'post_status' => $status, 'page_template' => '' ], true ) );
        }
        $adapter = cowboy_mcp_i18n_seo_adapter();
        if ( $adapter ) {
            ( $adapter['refresh'] )( $new );
        }
        $member = cowboy_mcp_i18n_member( 'post', $new );
        $copied = cowboy_mcp_i18n_copied( $source, $args, $new );
        return $member + [
            'language'     => $lang,
            'translations' => cowboy_mcp_i18n_describe_group( 'post', $new ),
            'copied'       => $copied,
        ] + $open + [ 'next_steps' => cowboy_mcp_i18n_next_steps( $source, $args, $copied, $open ) ];
    } catch ( \Throwable $e ) {
        return cowboy_mcp_i18n_remove_failed( $source->ID, $new, $lang, wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) );
    } finally {
        remove_action( 'add_term_relationship', $note, PHP_INT_MIN );
        remove_action( 'clean_post_cache', $note, PHP_INT_MIN );
        if ( $exact ) {
            kses_init_filters();
        }
    }
}

/** A WordPress result that must not be an error. */
function cowboy_mcp_i18n_must( mixed $result ): mixed {
    if ( is_wp_error( $result ) ) {
        throw new RuntimeException( esc_html( $result->get_error_message() ) );
    }
    return $result;
}

/** The new row, unslashed: a draft with the source's fields, the agent's text over them, and the group to join. */
function cowboy_mcp_i18n_post_data( WP_Post $source, array $args ): array {
    $lang = $args['language'];
    $data = [
        'post_type'      => $source->post_type,
        'post_status'    => 'draft',
        'post_title'     => $source->post_title,
        'post_excerpt'   => $source->post_excerpt,
        'post_password'  => $source->post_password,
        'comment_status' => $source->comment_status,
        'ping_status'    => $source->ping_status,
        'menu_order'     => $source->menu_order,
        'post_parent'    => cowboy_mcp_i18n_parent_for( $source, $lang ),
        'translations'   => array_diff_key( Cowboy_MCP_Polylang::group( 'post', $source->ID ), [ $lang => 0 ] ),
    ];
    if ( get_userdata( (int) $source->post_author ) ) {
        $data['post_author'] = (int) $source->post_author;
    }
    if ( cowboy_mcp_i18n_has_past_date( $source ) ) {
        $data['post_date']     = $source->post_date;
        $data['post_date_gmt'] = $source->post_date_gmt;
    }
    if ( ! isset( $args['content'] ) ) {
        $data['post_content']          = cowboy_mcp_i18n_swap_patterns( $source->post_content, cowboy_mcp_i18n_patterns( $source->post_content, $lang )[0] );
        $data['post_content_filtered'] = $source->post_content_filtered;
    }
    cowboy_mcp_set_post_fields( $data, array_intersect_key( $args, [ 'title' => 1, 'content' => 1, 'excerpt' => 1, 'slug' => 1 ] ) );
    if ( isset( $args['content'] ) && ! empty( $args['allow_unfiltered_html'] ) ) {
        $data['post_content'] = $args['content'];
    }
    return $data;
}

/** Custom fields, layout, terms, SEO and sticky flag of a new translation. */
function cowboy_mcp_i18n_fill_post( WP_Post $source, int $new, array $args ): void {
    $lang   = $args['language'];
    $layout = array_merge( ...array_values( COWBOY_MCP_I18N_BUILDER_META ) );

    // Last, after every plugin has named the fields it wants copied.
    $leave_out = static fn( $keys ) => array_filter( (array) $keys, static fn( $key ) => ! cowboy_mcp_i18n_is_own_meta( (string) $key ) && ! in_array( $key, $layout, true ) );
    add_filter( 'pll_copy_post_metas', $leave_out, PHP_INT_MAX );
    try {
        PLL()->sync->post_metas->copy( $source->ID, $new, $lang );
    } finally {
        remove_filter( 'pll_copy_post_metas', $leave_out, PHP_INT_MAX );
        Cowboy_MCP_Polylang::redetach();
    }
    try {
        PLL()->sync->taxonomies->copy( $source->ID, $new, $lang );
    } finally {
        Cowboy_MCP_Polylang::redetach();
    }

    // ACF finds a value's field through a hidden "_name" => "field_…" beside it.
    $references = array_filter(
        array_keys( get_post_meta( $source->ID ) ),
        static fn( $key ) => str_starts_with( (string) $key, '_' ) && metadata_exists( 'post', $new, substr( $key, 1 ) ) && str_starts_with( (string) maybe_serialize( get_post_meta( $source->ID, $key, true ) ), 'field_' )
    );
    // Elementor trusts a layout by who saved it last, and has just noted the current user.
    cowboy_mcp_i18n_copy_meta( $source->ID, $new, array_merge( $references, $layout, [ '_elementor_data_last_editor' ] ) );
    // Elementor copies all its fields itself while Polylang asks for names.
    foreach ( array_filter( array_map( 'strval', array_keys( get_post_meta( $new ) ) ), 'cowboy_mcp_i18n_is_own_meta' ) as $key ) {
        delete_post_meta( $new, $key );
    }

    foreach ( cowboy_mcp_i18n_terms_for( $source, $lang )[0] as $taxonomy => $terms ) {
        cowboy_mcp_i18n_must( wp_set_object_terms( $new, $terms, $taxonomy ) );
    }

    $adapter = cowboy_mcp_i18n_seo_adapter();
    if ( $adapter ) {
        $seo = array_map( 'cowboy_mcp_seo_clean_text', $args['seo'] ?? [] )
            + array_diff_key( cowboy_mcp_i18n_seo_fields( $source->ID ), cowboy_mcp_i18n_seo_fields( $new ) );
        $failed = $seo ? ( $adapter['write_many'] )( $new, array_intersect_key( $seo, array_flip( $adapter['supports'] ) ) ) : [];
        if ( $failed ) {
            throw new RuntimeException( esc_html( (string) reset( $failed ) ) );
        }
    }
    if ( is_sticky( $source->ID ) ) {
        stick_post( $new );
    }
}

/** Make these fields of $to the same as on $from, also where $from has none. */
function cowboy_mcp_i18n_copy_meta( int $from, int $to, array $keys ): void {
    $all = get_post_meta( $from );
    foreach ( $keys as $key ) {
        delete_post_meta( $to, wp_slash( $key ) );
        foreach ( $all[ $key ] ?? [] as $value ) {
            add_post_meta( $to, wp_slash( $key ), Cowboy_MCP_Rollback::slash_deep( maybe_unserialize( $value ) ) );
        }
    }
}

/** Take back a translation that could not be finished, and its place in the group. */
function cowboy_mcp_i18n_remove_failed( int $source_id, int $new, string $lang, string $reason ): WP_Error {
    $left = '';
    if ( $new ) {
        try {
            // Polylang's own clean-up misses a post that is named in the group but not attached to it yet.
            foreach ( cowboy_mcp_i18n_must( wp_get_object_terms( $source_id, 'post_translations' ) ) as $term ) {
                $members = is_serialized( $term->description ) ? unserialize( $term->description, [ 'allowed_classes' => false ] ) : []; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Polylang's own format
                if ( is_array( $members ) && (int) ( $members[ $lang ] ?? 0 ) === $new ) {
                    unset( $members[ $lang ] );
                    wp_update_term( $term->term_id, 'post_translations', [ 'description' => maybe_serialize( $members ) ] );
                }
            }
            wp_delete_post( $new, true );
        } catch ( \Throwable $e ) {
            $reason .= ' ' . $e->getMessage();
        }
        $left = get_post( $new ) ? " The unfinished post {$new} could not be removed: delete it." : ' Nothing was left behind.';
    }
    return new WP_Error( 'create_failed', "The translation was not created: {$reason}{$left}" );
}

/** What is left to do, in plain sentences. */
function cowboy_mcp_i18n_next_steps( WP_Post $source, array $args, array $copied, array $open ): array {
    $steps   = [];
    $builder = COWBOY_MCP_I18N_BUILDERS[ $copied['builder'] ?? '' ] ?? null;
    $text    = array_values( array_diff( array_intersect( $copied['fields'], [ 'title', 'content', 'excerpt' ] ), $builder ? [ 'content' ] : [] ) );
    if ( $text ) {
        $steps[] = 'Still in the language of the source: ' . implode( ', ', $text ) . '. Translate with wp_update_post' . ( in_array( 'content', $text, true ) ? ' (or wp_edit_blocks for single blocks).' : '.' );
    }
    if ( $builder ) {
        [ $name, $tool ] = $builder;
        $steps[]         = "The {$name} layout is a copy, still in the language of the source." . ( $tool && Cowboy_MCP_Tools::tool_permitted( $tool ) ? " Translate it with {$tool}." : '' );
    }
    if ( array_intersect( $copied['seo'], [ 'title', 'description', 'focus_keyword', 'og_title', 'og_description', 'twitter_title', 'twitter_description' ] ) ) {
        $steps[] = 'SEO texts were copied as they are. Translate them with wp_seo_update_meta.';
    }
    if ( $open['untranslated_terms'] ) {
        $steps[] = 'The terms in untranslated_terms have no translation in this language and were left off.';
    }
    if ( isset( $open['untranslated_patterns'] ) ) {
        $steps[] = 'The synced patterns in untranslated_patterns have no published translation, so the page shows them in their own language. Translate each with this tool (source_id is the pattern), and once that is published point the page at it with wp_edit_blocks.';
    }
    if ( isset( $open['patterns_to_replace'] ) ) {
        $steps[] = 'Your content uses synced patterns that have a translation: change each pattern in patterns_to_replace to its use_id with wp_edit_blocks.';
    }
    if ( 'future' === $source->post_status ) {
        $steps[] = "The source is scheduled for {$source->post_date}. The translation has no publish date yet.";
    }
    if ( 'private' === $source->post_status ) {
        $steps[] = 'The source is private: publishing this translation would make its text public.';
    }
    if ( 'publish' !== ( $args['status'] ?? 'draft' ) ) {
        $steps[] = 'Let the owner review it before it is published.';
    }
    return $steps;
}
