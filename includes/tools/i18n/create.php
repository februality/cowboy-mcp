<?php
/**
 * wp_i18n_create_translation: a post or term in another language, linked to its source, that starts as a copy of it.
 * The checks, the lock and the clean-up here serve both; a term's own part is in create-term.php. The lock also serves
 * links.php.
 *
 * Who copies what of a post: Polylang copies the custom fields, page template, featured image, post format and terms, and
 * whatever other plugins ask it to; this file adds ACF's field references, page builder layouts and the SEO fields
 * Polylang leaves out, and sets the terms itself. The source is usually live: everything runs with Polylang's sync
 * detached, and a step that fails removes the new post again.
 */

defined( 'ABSPATH' ) || exit;

/** The optional arguments that exist for one kind only. */
const COWBOY_MCP_I18N_KIND_ARGS = [
    'post' => [ 'title', 'content', 'excerpt', 'seo', 'status', 'allow_unfiltered_html', 'confirm' ],
    'term' => [ 'name', 'description', 'parent' ],
];

/** Post meta that holds a page builder's layout. */
const COWBOY_MCP_I18N_BUILDER_META = [
    'elementor'      => [ '_elementor_data', '_elementor_edit_mode', '_elementor_template_type', '_elementor_version', '_elementor_pro_version', '_elementor_page_settings' ],
    'beaver-builder' => [ '_fl_builder_enabled', '_fl_builder_data', '_fl_builder_data_settings', '_fl_builder_draft', '_fl_builder_draft_settings' ],
    'siteorigin'     => [ 'panels_data' ],
    'oxygen'         => [ '_ct_builder_json', '_ct_builder_shortcodes', '_ct_page_settings', '_ct_other_template' ],
];

/** Taxonomy => the tool that sets its terms on a post, and its argument. They all replace the whole list. */
const COWBOY_MCP_I18N_TERM_TOOLS = [
    'category'         => [ 'wp_update_post', 'categories, by id' ],
    'post_tag'         => [ 'wp_update_post', 'tags, by slug' ],
    'tribe_events_cat' => [ 'wp_events_update', 'categories, by id' ],
    'product_cat'      => [ 'wp_woo_update_product', 'categories, by id' ],
    'product_tag'      => [ 'wp_woo_update_product', 'tags, by id' ],
];

/** Builder => its name, and the tool that changes a page's layout. */
const COWBOY_MCP_I18N_BUILDERS = [
    'elementor'      => [ 'Elementor', 'wp_elementor_update_page' ],
    'beaver-builder' => [ 'Beaver Builder', 'wp_beaver_update_layout' ],
    'siteorigin'     => [ 'SiteOrigin', 'wp_siteorigin_edit_layout' ],
    'oxygen'         => [ 'Oxygen Classic', 'wp_oxygen_update_layout' ],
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

/** Hidden fields the answer accounts for elsewhere, or that WordPress makes itself: SEO, page builders, image, template, embeds. */
const COWBOY_MCP_I18N_KNOWN_HIDDEN = '/^_(yoast_wpseo_|seopress_|aioseo_|elementor|fl_builder|oembed_|thumbnail_id$|wp_page_template$|ct_(builder_(json|shortcodes(_revisions(_dates)?)?)|current_revision|page_settings|other_template|preview_url)$)/';

function cowboy_mcp_i18n_is_own_meta( string $key ): bool {
    return Cowboy_MCP_Drafts::skip_meta( $key )
        || in_array( $key, COWBOY_MCP_I18N_OWN_META, true )
        || preg_match( COWBOY_MCP_I18N_OWN_ELEMENTOR_META, $key );
}

/**
 * The source's publish date in GMT, or zeros when it has no fixed one, which only a draft or pending post may lack.
 * Imports leave the column empty on published posts: the local date says it then.
 */
function cowboy_mcp_i18n_date_gmt( WP_Post $source ): string {
    if ( '0000-00-00 00:00:00' !== $source->post_date_gmt || in_array( $source->post_status, [ 'draft', 'pending' ], true ) ) {
        return $source->post_date_gmt;
    }
    return get_gmt_from_date( $source->post_date );
}

/**
 * Whether the source has a fixed publish date. It is copied, a future one too: with Polylang's date sync on, the next
 * edit of a translation without it would take the source's date or schedule away.
 */
function cowboy_mcp_i18n_has_date( WP_Post $source ): bool {
    return '0000-00-00 00:00:00' !== cowboy_mcp_i18n_date_gmt( $source );
}

/* ================================================================
 *  Refusals, shared by the preview and the call
 * ================================================================ */

/** PRE_DISPATCH check of wp_i18n_create_translation. Returns the arguments, source_id as an integer. */
function cowboy_mcp_i18n_check_create( array $args ): array|WP_Error {
    $kind  = $args['object_type'];
    $error = cowboy_mcp_i18n_kind_error( $kind )
        ?? cowboy_mcp_i18n_kind_args_error( $kind, $args )
        ?? cowboy_mcp_i18n_language_error( $args['language'] );
    if ( $error ) {
        return $error;
    }
    return Cowboy_MCP_Polylang::with_slugs_of( $args['language'], static fn() => 'term' === $kind ? cowboy_mcp_i18n_check_term( $args ) : cowboy_mcp_i18n_check_post( $args ) );
}

/** An argument of the other kind would be ignored: refuse it. */
function cowboy_mcp_i18n_kind_args_error( string $kind, array $args ): ?WP_Error {
    $other = 'term' === $kind ? 'post' : 'term';
    $named = array_filter( COWBOY_MCP_I18N_KIND_ARGS[ $other ], static fn( $key ) => isset( $args[ $key ] ) );
    if ( ! $named ) {
        return null;
    }
    $verb = count( $named ) > 1 ? 'apply' : 'applies';
    return new WP_Error( 'invalid_params', implode( ', ', $named ) . " {$verb} only to {$other}s. Leave that out for a {$kind}." );
}

/** A post in the trash, or one nobody saved yet, is not worked on. */
function cowboy_mcp_i18n_unusable_error( string $kind, int $id ): ?WP_Error {
    return match ( 'post' === $kind ? get_post_status( $id ) : '' ) {
        'trash'      => new WP_Error( 'invalid_status', "Post {$id} is in the trash. Restore it first." ),
        'auto-draft' => new WP_Error( 'invalid_status', "Post {$id} is an unsaved new post." ),
        default      => null,
    };
}

/**
 * Whether the source can get a translation in this language.
 *
 * @return array{id: int, lang: string}|WP_Error The source's id and language.
 */
function cowboy_mcp_i18n_check_source( string $kind, array $args ): array|WP_Error {
    $object = cowboy_mcp_i18n_resolve( $kind, $args['source_id'], 'source_id' );
    if ( is_wp_error( $object ) ) {
        return $object;
    }
    [ 'id' => $id, 'lang' => $own ] = $object;
    $lang                           = $args['language'];
    $what                           = ucfirst( $kind );

    $unusable = cowboy_mcp_i18n_unusable_error( $kind, $id );
    if ( $unusable ) {
        return $unusable;
    }
    if ( null === $own ) {
        return Cowboy_MCP_Polylang::unavailable_error( $kind, [ $id ] ) ?? new WP_Error( 'source_no_language', "{$what} {$id} has no language, so nothing can be linked to it as a translation. Set its language with wp_i18n_set_language first." );
    }
    $group = Cowboy_MCP_Polylang::members( $kind, $id );
    $other = $group[ $own ] ?? $id;
    if ( $other === $id ) {
        // Next to a single one in the same language, Polylang shows neither as a translation of the other.
        $of    = Cowboy_MCP_Polylang::attached_to( $kind, $id );
        $other = $of && ( count( $group ) > 1 || Cowboy_MCP_Polylang::language( $kind, $of ) !== $own ) ? $of : $id;
    }
    if ( $other !== $id ) {
        return new WP_Error( 'source_group_mismatch', "{$what} {$id} is attached to the translations of {$kind} {$other} but is not one of them (a duplicate, probably). Detach it with wp_i18n_link_translations (unlink: [{$id}]) first." );
    }
    if ( $own === $lang ) {
        return new WP_Error( 'same_language', "{$what} {$id} is already in \"{$lang}\"." );
    }
    $existing = (int) ( $group[ $lang ] ?? 0 );
    $post     = $existing && 'post' === $kind ? get_post( $existing ) : null;
    if ( $post ) {
        return new WP_Error( 'translation_exists', "Post {$id} already has a \"{$lang}\" translation: post {$post->ID} (status {$post->post_status})." . ( 'trash' === $post->post_status ? ' Restore it from the trash, or delete it for good first.' : ' Edit that one.' ) );
    }
    if ( 'term' === $kind && $existing && get_term( $existing ) instanceof WP_Term ) {
        return new WP_Error( 'translation_exists', "Term {$id} already has a \"{$lang}\" translation: term {$existing}. Edit that one." );
    }
    return [ 'id' => $id, 'lang' => $own ];
}

function cowboy_mcp_i18n_check_post( array $args ): array|WP_Error {
    $object = cowboy_mcp_i18n_check_source( 'post', $args );
    if ( is_wp_error( $object ) ) {
        return $object;
    }
    $args['source_id'] = $object['id'];
    $source            = get_post( $object['id'] );
    if ( ! $source ) { // Deleted a moment ago.
        return new WP_Error( 'not_found', "Post {$object['id']} not found." );
    }

    foreach ( [ 'title', 'content', 'excerpt', 'slug' ] as $field ) {
        if ( isset( $args[ $field ] ) && ! is_string( $args[ $field ] ) ) {
            return new WP_Error( 'invalid_params', "{$field} must be a string." );
        }
    }
    return cowboy_mcp_i18n_empty_error( $args, $source )
        ?? cowboy_mcp_i18n_status_error( $args, $source )
        ?? cowboy_mcp_i18n_parent_error( $source, $args['language'] )
        ?? cowboy_mcp_i18n_content_error( $args, $source )
        ?? cowboy_mcp_i18n_seo_error( $args )
        ?? cowboy_mcp_i18n_offline_error( cowboy_mcp_i18n_create_offline( $source, $args ), $args, 'Resend' )
        ?? $args;
}

/** What visitors would lose if this translation is made: see cowboy_mcp_i18n_offline(). */
function cowboy_mcp_i18n_create_offline( WP_Post $source, array $args ): array {
    $status = $args['status'] ?? 'draft';
    $group  = Cowboy_MCP_Polylang::members( 'post', $source->ID );
    return 'publish' === $status ? [] : cowboy_mcp_i18n_offline( array_fill_keys( $group, $group + [ $args['language'] => 0 ] ), $status, 'private' === $status ? 'from the title' : (string) ( $args['slug'] ?? '' ) );
}

/** The step about places that embed a published post of the group, which look for the new translation at once. */
function cowboy_mcp_i18n_create_waiting( WP_Post $source, array $args ): array {
    $live = array_filter( Cowboy_MCP_Polylang::members( 'post', $source->ID ), static fn( $id ) => 'publish' === get_post_status( $id ) );
    return $live && 'publish' !== ( $args['status'] ?? 'draft' ) ? [ cowboy_mcp_i18n_waiting_step( 'this translation is', [ $args['language'] ] ) ] : [];
}

/** WordPress saves no post without title, content and excerpt when its type supports all three. */
function cowboy_mcp_i18n_empty_error( array $args, WP_Post $source ): ?WP_Error {
    $type = $source->post_type;
    $data = cowboy_mcp_i18n_text( $source, $args );
    if ( $data['post_title'] || $data['post_content'] || $data['post_excerpt']
        || ! post_type_supports( $type, 'title' ) || ! post_type_supports( $type, 'editor' ) || ! post_type_supports( $type, 'excerpt' ) ) {
        return null;
    }
    $none = $source->post_title . $source->post_content . $source->post_excerpt ? '' : " Post {$source->ID} has none to copy.";
    return new WP_Error( 'empty_content', "The translation would have no title, content or excerpt, and WordPress does not save such a post.{$none} Pass at least a title." );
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

/**
 * While Polylang syncs the page parent, saving a translation that has none takes the parent away from the source too.
 * So a translation is not made before its parent has one.
 */
function cowboy_mcp_i18n_parent_error( WP_Post $source, string $lang ): ?WP_Error {
    if ( ! in_array( 'post_parent', (array) PLL()->options['sync'], true ) || ! $source->post_parent || cowboy_mcp_i18n_parent_for( $source, $lang ) ) {
        return null;
    }
    $parent = get_post( $source->post_parent );
    if ( ! $parent ) {
        return null;
    }
    $trashed = 'trash' === $parent->post_status;
    $way     = $trashed
        ? 'The parent is in the trash: the owner restores it, or gives the page another parent, first.'
        : "Translate the parent first with this tool (source_id {$parent->ID}).";
    return new WP_Error( 'parent_not_translated', "Post {$source->ID} is under {$parent->post_type} {$parent->ID} \"{$parent->post_title}\", which has no \"{$lang}\" translation, and Polylang keeps the page parent the same in all translations: saving a translation at the top level would move the source there too. {$way}" );
}

/** Without that sync, a translation whose parent has none is made at the top level: say so. */
function cowboy_mcp_i18n_parent_step( WP_Post $source, string $lang ): array {
    $parent = $source->post_parent && ! cowboy_mcp_i18n_parent_for( $source, $lang ) ? get_post( $source->post_parent ) : null;
    return $parent ? [ "The source is under {$parent->post_type} {$parent->ID} \"{$parent->post_title}\", which has no \"{$lang}\" translation, so this translation comes out at the top level. Translate the parent too (source_id {$parent->ID}), then put this translation under that one" . cowboy_mcp_i18n_with( 'wp_update_post', ' (parent)' ) . '.' ] : [];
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
    if ( get_post_meta( $id, 'panels_data', true ) ) {
        return 'siteorigin';
    }
    return get_post_meta( $id, '_ct_builder_json', true ) && Cowboy_MCP_Tools::domain_available( 'oxygen/tools-oxygen.php' ) ? 'oxygen' : null;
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
        'date'           => cowboy_mcp_i18n_has_date( $source ),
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

/** ACF finds a value's field through a hidden "_name" => "field_…" beside it. */
function cowboy_mcp_i18n_is_field_reference( int $id, string $key ): bool {
    return str_starts_with( $key, '_' ) && metadata_exists( 'post', $id, substr( $key, 1 ) )
        && str_starts_with( (string) maybe_serialize( get_post_meta( $id, $key, true ) ), 'field_' );
}

/** Names of the source's hidden custom fields that $new does not have. Without $new: that nobody is known to copy. */
function cowboy_mcp_i18n_hidden_fields( WP_Post $source, int $new = 0 ): array {
    return array_values( array_filter(
        array_map( 'strval', array_keys( get_post_meta( $source->ID ) ) ),
        static fn( $key ) => is_protected_meta( $key, 'post' ) && ! cowboy_mcp_i18n_is_own_meta( $key )
            && ! preg_match( COWBOY_MCP_I18N_KNOWN_HIDDEN, $key ) && ! cowboy_mcp_i18n_is_field_reference( $source->ID, $key )
            && ! ( $new && metadata_exists( 'post', $new, $key ) )
    ) );
}

/** The parent page in the target language, 0 when it has none. */
function cowboy_mcp_i18n_parent_for( WP_Post $source, string $lang ): int {
    $parent = $source->post_parent ? get_post( $source->post_parent ) : null;
    if ( ! $parent ) {
        return 0;
    }
    return Cowboy_MCP_Polylang::translates( 'post', $parent->post_type )
        ? cowboy_mcp_i18n_translation( 'post', $parent->ID, $lang )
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
function cowboy_mcp_i18n_create_plan( array $args ): array|WP_Error {
    if ( 'term' === $args['object_type'] ) {
        return cowboy_mcp_i18n_term_plan( $args );
    }
    $source = get_post( $args['source_id'] );
    if ( ! $source ) {
        return new WP_Error( 'not_found', "Post {$args['source_id']} not found." );
    }
    $hidden  = cowboy_mcp_i18n_hidden_fields( $source );
    $steps   = array_merge( cowboy_mcp_i18n_create_offline( $source, $args ), cowboy_mcp_i18n_parent_step( $source, $args['language'] ), cowboy_mcp_i18n_create_waiting( $source, $args ) );
    return [
        'source'     => [ 'id' => $source->ID, 'title' => $source->post_title, 'language' => Cowboy_MCP_Polylang::language( 'post', $source->ID ) ],
        'language'   => $args['language'],
        'status'     => $args['status'] ?? 'draft',
        'would_copy' => cowboy_mcp_i18n_copied( $source, $args ),
    ] + cowboy_mcp_i18n_open_items( $source, $args )
        + ( $hidden ? [ 'hidden_fields_to_check' => $hidden ] : [] )
        + ( $steps ? [ 'next_steps' => $steps ] : [] );
}

/* ================================================================
 *  Creating it
 * ================================================================ */

/** Handler of wp_i18n_create_translation. */
function cowboy_mcp_i18n_create( array $args ): array|WP_Error {
    $kind = 'term' === $args['object_type'] ? 'term' : 'post';
    return cowboy_mcp_i18n_locked( $kind, [ (int) $args['source_id'] ], static function () use ( $args, $kind ): array|WP_Error {
        $args = cowboy_mcp_i18n_recheck_create( $args );
        return is_wp_error( $args ) ? $args : Cowboy_MCP_Polylang::without_sync( static fn() => Cowboy_MCP_Polylang::with_slugs_of( $args['language'], static fn() => 'term' === $kind ? cowboy_mcp_i18n_create_term( $args ) : cowboy_mcp_i18n_create_post( $args ) ) );
    } );
}

/** The checks before the call, once more under the lock. */
function cowboy_mcp_i18n_recheck_create( array $args ): array|WP_Error {
    $args = cowboy_mcp_i18n_check_create( $args );
    return is_wp_error( $args ) ? $args : cowboy_mcp_i18n_drafts_gate( 'wp_i18n_create_translation', $args );
}

/**
 * Run $fn while no other request of ours writes languages or translation groups, reading those of $ids and of everyone
 * linked to them as they are by then. Agents send calls side by side, and each rewrites whole groups. Posts share one
 * lock, since linking touches several groups. Terms take turns per taxonomy: two sources can also ask for one name, and
 * WordPress would give both the same term. One lock per call (MySQL before 5.7.5 drops the first when a session takes
 * another), so a call inside $fn only runs its own. Where the database has no such locks, $fn runs without one.
 *
 * @param int[]  $ids      Terms: all of one taxonomy.
 * @param string $taxonomy The taxonomy of a term that is not there at the moment.
 */
function cowboy_mcp_i18n_locked( string $kind, array $ids, callable $fn, string $taxonomy = '' ): mixed {
    global $wpdb;
    static $held = false;
    if ( $held ) {
        return $fn();
    }
    $key = $taxonomy;
    foreach ( 'term' === $kind ? $ids : [] as $id ) {
        $term = get_term( $id );
        $key  = $key ?: ( $term instanceof WP_Term ? $term->taxonomy : '' );
    }
    $name  = '|' . ( 'term' === $kind ? $wpdb->term_taxonomy : $wpdb->posts ) . '|cowboy_mcp_i18n|' . $key;
    $quiet = $wpdb->suppress_errors( true );
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- an advisory lock, not data
    $got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( SHA1( CONCAT( DATABASE(), %s ) ), %d )', $name, 20 ) );
    $wpdb->suppress_errors( $quiet );
    if ( '0' === (string) $got ) {
        return new WP_Error( 'busy', 'Another request is changing translations right now. Try again in a moment.' );
    }
    $held = true;
    try {
        $seen = [];
        while ( $ids ) { // Everyone their groups name, also who is not really in them.
            $id          = array_pop( $ids );
            $seen[ $id ] = true;
            cowboy_mcp_i18n_forget_group( $kind, $id );
            $ids = array_merge( $ids, array_filter( Cowboy_MCP_Polylang::group( $kind, $id ), static fn( $other ) => ! isset( $seen[ $other ] ) ) );
        }
        return $fn();
    } finally {
        $held = false;
        if ( '1' === (string) $got ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- an advisory lock, not data
            $wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK( SHA1( CONCAT( DATABASE(), %s ) ) )', $name ) );
        }
    }
}

/** Drop what is cached about a post's or term's group, and whether a post is live, so that the next look reads what other requests saved. */
function cowboy_mcp_i18n_forget_group( string $kind, int $id ): void {
    wp_cache_set( 'last_changed', microtime(), 'terms' );
    'post' === $kind && wp_cache_delete( $id, 'posts' );
    // Polylang keeps a term's language and group as relationships of an object of type "term".
    clean_object_term_cache( $id, 'term' === $kind ? 'term' : (string) get_post_type( $id ) );
    // Which terms have children is an option, read once per request. Another request may have added the first child.
    $term = 'term' === $kind ? get_term( $id ) : null;
    if ( $term instanceof WP_Term ) {
        wp_cache_delete( 'alloptions', 'options' );
        wp_cache_delete( "{$term->taxonomy}_children", 'options' );
        wp_cache_delete( 'notoptions', 'options' );
    }
    $groups = wp_get_object_terms( $id, "{$kind}_translations", [ 'fields' => 'ids' ] );
    if ( $groups && ! is_wp_error( $groups ) ) {
        clean_term_cache( $groups, "{$kind}_translations", false );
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
    $steps  = cowboy_mcp_i18n_create_offline( $source, $args );
    $open   = cowboy_mcp_i18n_open_items( $source, $args );

    // When a save fails halfway, WordPress does not say which row it wrote. The last filter before ours is written gives
    // it a guid nothing else has, which tells it from posts other plugins save meanwhile; an ordinary one replaces it
    // right after. $saves counts: a plugin that saves a post from a copy of our data makes a second one.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    $last  = (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" );
    $mark  = 'urn:uuid:' . wp_generate_uuid4();
    $ours  = static fn( $postarr ) => ( $postarr['cowboy_mcp_i18n'] ?? '' ) === $mark;
    $saves = 0;
    $count = static function ( $data, $postarr ) use ( $ours, &$saves ) {
        $saves += (int) $ours( $postarr );
        return $data;
    };
    $sign  = static fn( $data, $postarr ) => $ours( $postarr ) ? [ 'guid' => $mark ] + $data : $data;
    $new   = 0;
    add_filter( 'wp_insert_post_data', $count, PHP_INT_MIN, 2 );
    add_filter( 'wp_insert_post_data', $sign, PHP_INT_MAX, 2 );
    try {
        $new = cowboy_mcp_i18n_must( pll_insert_post( wp_slash( [ 'cowboy_mcp_i18n' => $mark ] + cowboy_mcp_i18n_post_data( $source, $args ) ), $lang ) );
        cowboy_mcp_i18n_unmark( $mark, $last );
        cowboy_mcp_i18n_copy_text( $source, $new, $args );

        // Someone may have linked another translation in wp-admin since the check.
        cowboy_mcp_i18n_forget_group( 'post', $source->ID );
        $changed = cowboy_mcp_i18n_recheck_create( $args );
        if ( is_wp_error( $changed ) ) {
            return new WP_Error( $changed->get_error_code(), $changed->get_error_message() . cowboy_mcp_i18n_take_back( 'post', $source->ID, $new, $lang ) );
        }
        Cowboy_MCP_Polylang::own_group( 'post', $source->ID );
        Cowboy_MCP_Polylang::free_duplicates( 'post', [ $source->ID ] );
        pll_save_post_translations( [ $lang => $new ] + Cowboy_MCP_Polylang::members( 'post', $source->ID ) );
        if ( Cowboy_MCP_Polylang::language( 'post', $new ) !== $lang || ( Cowboy_MCP_Polylang::group( 'post', $source->ID )[ $lang ] ?? 0 ) !== $new ) {
            throw new RuntimeException( 'Polylang did not link it to the source.' );
        }
        PLL()->model->clean_languages_cache(); // It holds each language's front page, which may be this one now.
        cowboy_mcp_i18n_fill_post( $source, $new, $args );
        if ( 'draft' !== $status ) {
            // Without page_template: WordPress refuses one the theme no longer has.
            cowboy_mcp_i18n_must( wp_update_post( [ 'ID' => $new, 'post_status' => $status, 'page_template' => '', 'tax_input' => cowboy_mcp_i18n_default_terms( $source->post_type, cowboy_mcp_i18n_terms_for( $source, $lang )[0] ) ], true ) );
            cowboy_mcp_i18n_copy_text( $source, $new, $args );
        }
        $adapter = cowboy_mcp_i18n_seo_adapter();
        if ( $adapter ) {
            ( $adapter['refresh'] )( $new );
        }
        $member = cowboy_mcp_i18n_member( 'post', $new );
        $copied = cowboy_mcp_i18n_copied( $source, $args, $new );
        $hidden = cowboy_mcp_i18n_hidden_fields( $source, $new );
        $open  += $hidden ? [ 'hidden_fields_left_out' => $hidden ] : [];
        return $member + [
            'language'     => $lang,
            'translations' => cowboy_mcp_i18n_describe_group( 'post', $new ),
            'copied'       => $copied,
        ] + $open + [ 'next_steps' => array_merge( $steps, cowboy_mcp_i18n_next_steps( $source, $new, $args, $copied, $open ) ) ];
    } catch ( \Throwable $e ) {
        $left = cowboy_mcp_i18n_take_back( 'post', $source->ID, $new, $lang, static fn() => [ cowboy_mcp_i18n_unmark( $mark, $last ), $saves ] );
        return new WP_Error( 'create_failed', 'The translation was not created: ' . wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) . ( $left ?: ' Nothing was left behind.' ) );
    } finally {
        remove_filter( 'wp_insert_post_data', $count, PHP_INT_MIN );
        remove_filter( 'wp_insert_post_data', $sign, PHP_INT_MAX );
    }
}

/** The rows written with our marker as guid. They get the guid WordPress would have given them. */
function cowboy_mcp_i18n_unmark( string $mark, int $last ): array {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
    $ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE ID > %d AND guid = %s', $wpdb->posts, $last, $mark ) ) );
    foreach ( $ids as $id ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $wpdb->update( $wpdb->posts, [ 'guid' => get_permalink( $id ) ], [ 'ID' => $id ] );
        clean_post_cache( $id );
    }
    return $ids;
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
        'post_password'  => $source->post_password,
        'comment_status' => $source->comment_status,
        'ping_status'    => $source->ping_status,
        'menu_order'     => $source->menu_order,
        'post_parent'    => cowboy_mcp_i18n_parent_for( $source, $lang ),
        'tax_input'      => cowboy_mcp_i18n_default_terms( $source->post_type ),
    ];
    if ( get_userdata( (int) $source->post_author ) ) {
        $data['post_author'] = (int) $source->post_author;
    }
    if ( cowboy_mcp_i18n_has_date( $source ) ) {
        $data['post_date']     = $source->post_date;
        $data['post_date_gmt'] = cowboy_mcp_i18n_date_gmt( $source );
    }
    return $data + cowboy_mcp_i18n_text( $source, $args );
}

/** The text columns of the translation: the agent's text, cleaned, and the source's where there is none. */
function cowboy_mcp_i18n_text( WP_Post $source, array $args ): array {
    $data = cowboy_mcp_i18n_source_text( $source, $args );
    cowboy_mcp_set_post_fields( $data, array_intersect_key( $args, [ 'title' => 1, 'content' => 1, 'excerpt' => 1, 'slug' => 1 ] ) );
    if ( isset( $args['content'] ) && ! empty( $args['allow_unfiltered_html'] ) ) {
        $data['post_content'] = $args['content'];
    }
    return $data;
}

/** The text columns that come from the source: those the agent supplied nothing for. */
function cowboy_mcp_i18n_source_text( WP_Post $source, array $args ): array {
    $data = [];
    if ( ! isset( $args['title'] ) ) {
        $data['post_title'] = $source->post_title;
    }
    if ( ! isset( $args['excerpt'] ) ) {
        $data['post_excerpt'] = $source->post_excerpt;
    }
    if ( ! isset( $args['content'] ) ) {
        $data['post_content']          = cowboy_mcp_i18n_swap_patterns( $source->post_content, cowboy_mcp_i18n_patterns( $source->post_content, $args['language'] )[0] );
        $data['post_content_filtered'] = $source->post_content_filtered;
    }
    return $data;
}

/** A save filters every text, also what was copied. Put the source's text back as it is stored there. */
function cowboy_mcp_i18n_copy_text( WP_Post $source, int $new, array $args ): void {
    global $wpdb;
    $written = Cowboy_MCP_Rollback::write_columns( $wpdb->posts, 'ID', $new, cowboy_mcp_i18n_source_text( $source, $args ) );
    clean_post_cache( $new );
    if ( ! $written ) {
        throw new RuntimeException( 'The text of the source could not be written.' );
    }
}

/**
 * Terms for the taxonomies that have a default one. For an empty list WordPress would add the default term, in the
 * source's language, and Polylang would create a translation of it. It skips an id that does not exist.
 */
function cowboy_mcp_i18n_default_terms( string $post_type, array $terms = [] ): array {
    $input = [];
    foreach ( get_object_taxonomies( $post_type, 'objects' ) as $taxonomy => $object ) {
        if ( ! empty( $object->default_term ) ) {
            $input[ $taxonomy ] = ( $terms[ $taxonomy ] ?? [] ) ?: [ -1 ];
        }
    }
    return $input;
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

    $references = array_filter(
        array_map( 'strval', array_keys( get_post_meta( $source->ID ) ) ),
        static fn( $key ) => cowboy_mcp_i18n_is_field_reference( $source->ID, $key ) && metadata_exists( 'post', $new, substr( $key, 1 ) )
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

/**
 * Take back a translation that could not be finished, and its place in the group. $new is 0 when the save itself
 * failed; then only a row that is ours beyond doubt is deleted.
 *
 * @param ?callable $marked Returns the ids of the rows that are ours and how many saves carried our data.
 * @return string What may be left, as a sentence for the error. Empty when nothing is.
 */
function cowboy_mcp_i18n_take_back( string $kind, int $source_id, int $new, string $lang, ?callable $marked = null ): string {
    $problem = '';
    try {
        [ $ids, $saves ] = $marked ? $marked() : [ [], 0 ];
        if ( ! $new && $ids && ( $saves > 1 || count( $ids ) > 1 ) ) {
            return " Another plugin saved a copy of the new {$kind}, and it is not certain which one is the unfinished translation, so nothing was deleted. Check {$kind} " . implode( ', ', $ids ) . '.';
        }
        $new = $new ?: ( $ids[0] ?? 0 );
        if ( ! $new ) {
            return '';
        }
        // Polylang's own clean-up misses one that is named in the group but not attached to it yet.
        $groups = "{$kind}_translations";
        foreach ( cowboy_mcp_i18n_must( wp_get_object_terms( $source_id, $groups ) ) as $term ) {
            $members = is_serialized( $term->description ) ? unserialize( $term->description, [ 'allowed_classes' => false ] ) : []; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Polylang's own format
            if ( is_array( $members ) && (int) ( $members[ $lang ] ?? 0 ) === $new ) {
                unset( $members[ $lang ] );
                wp_update_term( $term->term_id, $groups, [ 'description' => maybe_serialize( $members ) ] );
            }
        }
        if ( 'term' === $kind ) {
            wp_delete_term( $new, get_term( $source_id )->taxonomy );
            cowboy_mcp_i18n_delete_bare_term( $new );
        } else {
            wp_delete_post( $new, true );
        }
    } catch ( \Throwable $e ) {
        $problem = ' ' . wp_specialchars_decode( $e->getMessage(), ENT_QUOTES );
    }
    if ( ! $new ) {
        return $problem . ( 'term' === $kind ? ' An unfinished term may be left: check the newest terms.' : ' An unfinished draft may be left: check the newest drafts.' );
    }
    $left = 'term' === $kind ? cowboy_mcp_i18n_term_row_left( $new ) : get_post( $new );
    return $left ? "{$problem} The unfinished {$kind} {$new} could not be removed: delete it." : '';
}

/**
 * A term whose second row (wp_term_taxonomy) was never written is invisible to WordPress, which therefore does not
 * delete it. Only for a row that is ours.
 */
function cowboy_mcp_i18n_delete_bare_term( int $id ): void {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
    if ( null === $wpdb->get_var( $wpdb->prepare( "SELECT term_taxonomy_id FROM {$wpdb->term_taxonomy} WHERE term_id = %d LIMIT 1", $id ) ) && cowboy_mcp_i18n_term_row_left( $id ) ) {
        $wpdb->delete( $wpdb->terms, [ 'term_id' => $id ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        wp_cache_delete( $id, 'terms' );
    }
}

function cowboy_mcp_i18n_term_row_left( int $id ): bool {
    global $wpdb;
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
    return null !== $wpdb->get_var( $wpdb->prepare( "SELECT term_id FROM {$wpdb->terms} WHERE term_id = %d", $id ) );
}

/** " with <tool>", or nothing when this connection may not use it. */
function cowboy_mcp_i18n_with( string $tool, string $how = '' ): string {
    return Cowboy_MCP_Tools::tool_permitted( $tool ) ? " with {$tool}{$how}" : '';
}

/**
 * How to add the terms that have no translation yet. The tools replace the whole list, so the agent has to know which of
 * the terms on the translation to keep: all, except a default term WordPress or WooCommerce put there because none of the
 * source's terms was translated.
 *
 * @param array[] $untranslated [ taxonomy, id, name ] each.
 */
function cowboy_mcp_i18n_terms_step( WP_Post $source, int $new, array $untranslated ): string {
    $drafts = Cowboy_MCP_Drafts::active();
    $ways   = $owner = $stand_in = [];
    foreach ( array_count_values( array_column( $untranslated, 'taxonomy' ) ) as $taxonomy => $missing ) {
        [ $tool, $argument ] = COWBOY_MCP_I18N_TERM_TOOLS[ $taxonomy ] ?? [ '', '' ];
        $by_tool             = ! $drafts && $tool && Cowboy_MCP_Tools::tool_permitted( $tool );
        if ( $by_tool ) {
            $ways[] = "{$taxonomy} with {$tool} ({$argument})";
        } else {
            $owner[] = $taxonomy;
        }
        if ( count( wp_get_object_terms( $source->ID, $taxonomy, [ 'lang' => '' ] ) ) === $missing ) {
            foreach ( wp_get_object_terms( $new, $taxonomy, [ 'lang' => '' ] ) as $term ) {
                $stand_in[ (int) $by_tool ][] = "\"{$term->name}\" (id {$term->term_id})";
            }
        }
    }
    $names = array_map( static fn( $list ) => implode( ' and ', $list ) . ', which only stands in for them', $stand_in );
    $step  = 'The terms in untranslated_terms have no translation in this language and were left off. '
        . ( $drafts ? 'The owner has to translate them' : 'Translate each with wp_i18n_create_translation (object_type term)' );
    if ( $ways ) {
        $step .= ', then set them on this translation: ' . implode( ', ', $ways ) . '. Each list replaces the old one, so name the terms the translation already has too'
            . ( isset( $names[1] ) ? ", but not {$names[1]}" : '' );
    }
    if ( $owner ) {
        $step .= ( $drafts ? ' and add them to this translation' : '. The owner has to add the terms of ' . implode( ', ', $owner ) . ' to this translation in wp-admin' )
            . ( isset( $names[0] ) ? " and take out {$names[0]}" : '' );
    }
    if ( $stand_in && in_array( COWBOY_MCP_I18N_SYNC_WORDS['taxonomies'], cowboy_mcp_i18n_synced(), true ) ) {
        $step .= $drafts
            ? '. Until then, Polylang can add the stand-in to the source as well when the owner saves the translation'
            : '. Until then, an edit of the translation can add the stand-in to the source as well, so do this first';
    }
    return $step . '.';
}

/** What is left to do, in plain sentences. */
function cowboy_mcp_i18n_next_steps( WP_Post $source, int $new, array $args, array $copied, array $open ): array {
    $steps  = [];
    $drafts = Cowboy_MCP_Drafts::active(); // Its own edits stay in the translation, the owner's are synced.
    $moves  = cowboy_mcp_i18n_moves( 'post', $new );
    if ( $moves ) {
        $steps[] = 'Polylang gives translations the same parent on this site: saving this translation as it is (' . ( $drafts ? '' : 'with a tool, or ' ) . 'in wp-admin) would move ' . implode( ', ', $moves ) . '.';
    }
    $steps = array_merge( $steps, cowboy_mcp_i18n_parent_step( $source, $args['language'] ) );
    if ( $open['untranslated_terms'] ) { // Before the steps that edit the translation: see the stand-in.
        $steps[] = cowboy_mcp_i18n_terms_step( $source, $new, $open['untranslated_terms'] );
    }
    $steps   = array_merge( $steps, cowboy_mcp_i18n_data_steps( $source, $new, $args['language'] ) );
    $builder = COWBOY_MCP_I18N_BUILDERS[ $copied['builder'] ?? '' ] ?? null;
    $text    = array_values( array_diff( array_intersect( $copied['fields'], [ 'title', 'content', 'excerpt' ] ), $builder ? [ 'content' ] : [] ) );
    if ( $text ) {
        $steps[] = 'Still in the language of the source: ' . implode( ', ', $text ) . '. Translate them' . cowboy_mcp_i18n_with( 'wp_update_post' )
            . ( in_array( 'content', $text, true ) && Cowboy_MCP_Tools::tool_permitted( 'wp_edit_blocks' ) ? ' (wp_edit_blocks changes single blocks)' : '' ) . '.';
    }
    if ( $builder ) {
        [ $name, $tool ] = $builder;
        $steps[]         = "The {$name} layout is a copy, still in the language of the source. Translate it" . cowboy_mcp_i18n_with( $tool ) . '.';
    }
    if ( array_intersect( $copied['seo'], [ 'title', 'description', 'focus_keyword', 'og_title', 'og_description', 'twitter_title', 'twitter_description' ] ) ) {
        $steps[] = 'SEO texts were copied as they are. Translate them' . cowboy_mcp_i18n_with( 'wp_seo_update_meta' ) . '.';
    }
    if ( isset( $open['untranslated_patterns'] ) ) {
        $steps[] = 'The synced patterns in untranslated_patterns have no published translation, so the page shows them in their own language. ' . ( $drafts ? 'The owner has to translate the patterns.' : 'Translate each with this tool (source_id is the pattern), and once that is published point the page at it' . cowboy_mcp_i18n_with( 'wp_edit_blocks' ) . '.' );
    }
    if ( isset( $open['patterns_to_replace'] ) ) {
        $steps[] = 'Your content uses synced patterns that have a translation: change each pattern in patterns_to_replace to its use_id' . cowboy_mcp_i18n_with( 'wp_edit_blocks' ) . '.';
    }
    if ( isset( $open['hidden_fields_left_out'] ) ) {
        $steps[] = cowboy_mcp_i18n_hidden_step( $source, $open['hidden_fields_left_out'], 'publish' === ( $args['status'] ?? 'draft' ) );
    }
    $synced = cowboy_mcp_i18n_synced();
    if ( $synced ) {
        $steps[] = 'Polylang keeps these the same in all translations: ' . implode( ', ', $synced ) . '. ' . ( $drafts
            ? 'Your edits of this translation stay in it. When the owner saves it in wp-admin, Polylang copies its values to the source and its other translations, published ones too, so change these only when they should change everywhere.'
            : 'Editing this translation changes them on the source and its other translations too, even on published ones.' );
    }
    if ( cowboy_mcp_i18n_has_date( $source ) && strtotime( cowboy_mcp_i18n_date_gmt( $source ) . ' UTC' ) > time() ) {
        $steps[] = "The source's publish date, {$source->post_date} (site time), is in the future, and the translation has the same one: when the owner publishes it, WordPress schedules it for that moment.";
    }
    if ( 'private' === $source->post_status ) {
        $steps[] = 'The source is private: publishing this translation would make its text public.';
    }
    $steps = array_merge( $steps, cowboy_mcp_i18n_create_waiting( $source, $args ) );
    if ( 'publish' !== ( $args['status'] ?? 'draft' ) ) {
        $steps[] = 'Let the owner review it before it is published' . ( $drafts ? '' : cowboy_mcp_i18n_with( 'wp_update_post', ' (status publish)' ) ) . '.';
    }
    return $steps;
}
