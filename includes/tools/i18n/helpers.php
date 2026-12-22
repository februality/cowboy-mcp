<?php
/**
 * Shared lookups of the multilingual (Polylang) tools. Nothing here writes.
 *
 * $kind is 'post' or 'term' throughout.
 */

defined( 'ABSPATH' ) || exit;

const COWBOY_MCP_I18N_NO_LANGUAGES = 'Polylang is active but no languages are set up yet. The owner adds them in wp-admin under Languages.';

/** Polylang's sync options in plain words. */
const COWBOY_MCP_I18N_SYNC_WORDS = [
    'taxonomies'        => 'categories, tags and other taxonomies',
    'post_meta'         => 'custom fields',
    'comment_status'    => 'comment status',
    'ping_status'       => 'ping status',
    'sticky_posts'      => 'sticky flag',
    'post_date'         => 'publish date',
    'post_format'       => 'post format',
    'post_parent'       => 'page parent',
    '_wp_page_template' => 'page template',
    'menu_order'        => 'page order',
    '_thumbnail_id'     => 'featured image',
];

/** What Polylang keeps the same between translations, in plain words. */
function cowboy_mcp_i18n_synced(): array {
    return array_map( static fn( $key ) => COWBOY_MCP_I18N_SYNC_WORDS[ $key ] ?? $key, array_values( (array) PLL()->options['sync'] ) );
}

/** The language slugs, in Polylang's order. Empty when none are set up. */
function cowboy_mcp_i18n_languages(): array {
    return Cowboy_MCP_Polylang::active() ? pll_languages_list() : [];
}

function cowboy_mcp_i18n_kind_error( mixed $kind ): ?WP_Error {
    return 'post' === $kind || 'term' === $kind ? null : new WP_Error( 'invalid_params', 'object_type must be "post" or "term".' );
}

function cowboy_mcp_i18n_language_error( mixed $slug ): ?WP_Error {
    $languages = cowboy_mcp_i18n_languages();
    if ( ! $languages ) {
        return new WP_Error( 'no_languages', COWBOY_MCP_I18N_NO_LANGUAGES );
    }
    if ( ! is_string( $slug ) || ! in_array( $slug, $languages, true ) ) {
        return new WP_Error( 'invalid_language', 'Unknown language. Use one of these slugs: ' . implode( ', ', $languages ) . '.' );
    }
    return null;
}

/** Whether these tools handle a post type or taxonomy. Media translation is left alone. */
function cowboy_mcp_i18n_translates( string $kind, string $type ): bool {
    // Registered ones only: Polylang also answers yes to "any" and to types whose plugin is switched off.
    $exists = 'term' === $kind ? taxonomy_exists( $type ) : post_type_exists( $type );
    return $exists && 'attachment' !== $type && Cowboy_MCP_Polylang::translates( $kind, $type );
}

function cowboy_mcp_i18n_type_error( string $kind, string $type ): ?WP_Error {
    // Without languages (or without Polylang's object) nothing is translated; the reads say that instead.
    if ( ! cowboy_mcp_i18n_languages() || cowboy_mcp_i18n_translates( $kind, $type ) ) {
        return null;
    }
    $what = 'term' === $kind ? 'taxonomy' : 'post type';
    return new WP_Error( 'untranslatable', "The {$what} \"{$type}\" is not translated on this site. wp_i18n_list_languages lists the translated ones." );
}

/** Every post type or taxonomy Polylang translates, public or not (synced patterns are not). */
function cowboy_mcp_i18n_types( string $kind ): array {
    $all = 'term' === $kind ? get_taxonomies() : get_post_types();
    return array_values( array_filter( $all, static fn( $type ) => cowboy_mcp_i18n_translates( $kind, $type ) ) );
}

/**
 * The object an i18n tool was asked about: it exists, may be read, is of a translated type
 * and is not the draft copy of a drafts-only connection.
 *
 * @return array{id: int, kind: string, type: string, lang: ?string}|WP_Error
 */
function cowboy_mcp_i18n_resolve( string $kind, mixed $id, string $argument = 'id' ): array|WP_Error {
    // Strict: a loose cast would act on post 812 for "812abc", and get_post( 0 ) is the global post.
    if ( ! ( is_int( $id ) && $id > 0 ) && ! ( is_string( $id ) && preg_match( '/\A[1-9][0-9]*\z/', $id ) ) ) {
        return new WP_Error( 'invalid_params', "{$argument} must be a positive integer." );
    }
    $id     = (int) $id;
    $object = 'term' === $kind ? get_term( $id ) : get_post( $id );
    if ( ! $object instanceof WP_Term && ! $object instanceof WP_Post ) {
        return new WP_Error( 'not_found', ucfirst( $kind ) . " {$id} not found." );
    }
    if ( 'post' === $kind ) {
        $refused = Cowboy_MCP_Privacy::refuse_post( $object );
        if ( $refused ) {
            return $refused;
        }
    }
    $type  = 'term' === $kind ? $object->taxonomy : $object->post_type;
    $error = cowboy_mcp_i18n_type_error( $kind, $type );
    if ( $error ) {
        return $error;
    }
    $original = 'post' === $kind ? Cowboy_MCP_Drafts::original_of( $id ) : 0;
    if ( $original > 0 ) {
        return new WP_Error( 'draft_copy', "Post {$id} is a draft copy of post {$original}, waiting for the owner's review. Use post {$original}." );
    }
    return [ 'id' => $id, 'kind' => $kind, 'type' => $type, 'lang' => Cowboy_MCP_Polylang::language( $kind, $id ) ];
}

/** One member of a translation group as agents see it; null when it no longer exists. */
function cowboy_mcp_i18n_member( string $kind, int $id ): ?array {
    if ( 'term' === $kind ) {
        $term = get_term( $id );
        if ( ! $term instanceof WP_Term ) {
            return null;
        }
        $link = get_term_link( $term );
        return [
            'id'        => $id,
            'name'      => $term->name,
            'slug'      => $term->slug,
            'link'      => is_wp_error( $link ) ? null : $link,
            'edit_link' => get_edit_term_link( $term, $term->taxonomy ),
        ];
    }
    $post = get_post( $id );
    if ( ! $post ) {
        return null;
    }
    if ( Cowboy_MCP_Privacy::refuse_post( $post ) ) {
        return [ 'id' => $id, 'hidden' => Cowboy_MCP_Privacy::hidden_text( $post->post_type ) ];
    }
    return [
        'id'        => $id,
        'title'     => $post->post_title,
        'status'    => $post->post_status,
        'link'      => get_permalink( $post ),
        'edit_link' => get_edit_post_link( $post, 'raw' ),
    ];
}

/** An object's translation group: every language => the member, or null when there is none. */
function cowboy_mcp_i18n_describe_group( string $kind, int $id ): array {
    $group = Cowboy_MCP_Polylang::members( $kind, $id );
    $out   = [];
    foreach ( cowboy_mcp_i18n_languages() as $slug ) {
        $out[ $slug ] = isset( $group[ $slug ] ) ? cowboy_mcp_i18n_member( $kind, (int) $group[ $slug ] ) : null;
    }
    return $out;
}

/**
 * The id of a post's or term's translation, 0 when there is none. A group can still name one that was deleted while
 * Polylang was off, or from the database: that counts as none.
 */
function cowboy_mcp_i18n_translation( string $kind, int $id, string $lang ): int {
    $other  = (int) ( Cowboy_MCP_Polylang::members( $kind, $id )[ $lang ] ?? 0 );
    $object = $other ? ( 'term' === $kind ? get_term( $other ) : get_post( $other ) ) : null;
    return $object instanceof WP_Term || $object instanceof WP_Post ? $other : 0;
}

/** These objects and everyone linked to them, in that order. @return int[] */
function cowboy_mcp_i18n_with_members( string $kind, array $ids ): array {
    do {
        $count = count( $ids );
        $ids   = array_values( array_unique( array_merge( $ids, ...array_map( 'array_values', array_values( Cowboy_MCP_Polylang::links( $kind, $ids )['groups'] ) ) ) ) );
    } while ( count( $ids ) > $count );
    return $ids;
}

/**
 * What saving an object as it is now would move to another parent. Polylang gives the translations of a term the same
 * parents on every save, and those of a post while the owner syncs the page parent; it also puts a saved post under the
 * translation of its parent. These are its own conditions.
 *
 * @param array $links Languages and groups to go by instead of the present ones, as Cowboy_MCP_Polylang::links() returns them.
 * @return string[] One phrase per object that would move, the saved one included.
 */
function cowboy_mcp_i18n_moves( string $kind, int $id, array $links = [] ): array {
    $get       = static fn( int $id ) => 'term' === $kind ? get_term( $id ) : get_post( $id );
    $parent_of = static fn( $object ) => 'term' === $kind ? $object->parent : $object->post_parent;
    $lang_of   = static fn( int $id ) => array_key_exists( $id, $links['languages'] ?? [] ) ? $links['languages'][ $id ] : Cowboy_MCP_Polylang::language( $kind, $id );
    $group_of  = static function ( int $id ) use ( $kind, $links, $lang_of ): array {
        if ( ! isset( $links['groups'][ $id ] ) ) {
            return Cowboy_MCP_Polylang::group( $kind, $id );
        }
        return $links['groups'][ $id ] + ( null === $lang_of( $id ) ? [] : [ $lang_of( $id ) => $id ] );
    };
    $in_lang   = static fn( int $parent, string $lang ) => (int) ( $group_of( $parent )[ $lang ] ?? 0 );
    $saved     = $get( $id );
    if ( 'term' === $kind && ! is_taxonomy_hierarchical( $saved->taxonomy ) ) {
        return [];
    }
    $to   = [];
    $own  = $lang_of( $id );
    $here = $parent_of( $saved );
    if ( 'post' === $kind && $here && $own && Cowboy_MCP_Polylang::translates( 'post', (string) get_post_type( $here ) ) ) {
        $to[ $id ] = $here = $in_lang( $here, $own );
    }
    $synced = 'term' === $kind || in_array( 'post_parent', (array) PLL()->options['sync'], true );
    foreach ( $synced ? array_diff( $group_of( $id ), [ $id ] ) : [] as $lang => $other ) {
        $parent = $here ? $in_lang( $here, $lang ) : 0;
        if ( $parent || ! $here ) { // Polylang leaves a translation alone where the parent has none.
            $to[ $other ] = $parent;
        }
    }
    $moves = [];
    foreach ( $to as $moved => $parent ) {
        $object = $get( $moved );
        if ( ! $object || is_wp_error( $object ) || $parent_of( $object ) === $parent ) {
            continue;
        }
        $gone    = $parent && ! ( $get( $parent ) instanceof WP_Term || $get( $parent ) instanceof WP_Post );
        $moves[] = "{$kind} {$moved} " . ( $parent ? "under {$kind} {$parent}" . ( $gone ? ' (which no longer exists)' : '' ) : 'to the top level' );
    }
    return $moves;
}

/**
 * What visitors lose when a post that is not published becomes the translation of the static front page or posts page.
 * Polylang gives the home page of a language to that translation at once, published or not, and until there is one shows
 * something else there (cowboy_mcp_i18n_left_home()). A language without a posts page of its own loses nothing.
 *
 * @param array<int,array<string,int>> $groups The groups to be, by member. 0 is the post about to be made.
 * @param string                       $status Status of that post.
 * @param string                       $slug   Its slug, if it gets one.
 * @return string[] One sentence per address.
 */
function cowboy_mcp_i18n_offline( array $groups, string $status = '', string $slug = '' ): array {
    $sentences = [];
    foreach ( 'page' === get_option( 'show_on_front' ) ? [ 'page_on_front', 'page_for_posts' ] : [] as $option ) {
        $page = (int) get_option( $option );
        $now  = isset( $groups[ $page ] ) ? Cowboy_MCP_Polylang::members( 'post', $page ) : [];
        foreach ( $now ? $groups[ $page ] : [] as $lang => $id ) {
            $old  = $now[ $lang ] ?? 0;
            $open = $old && is_post_publicly_viewable( $old );
            if ( ( $old && $old === $id ) || ( $id && is_post_publicly_viewable( $id ) ) || ( 'page_on_front' === $option ? $old && ! $open : ! $open ) ) {
                continue;
            }
            if ( 'page_on_front' === $option && cowboy_mcp_i18n_home_lists_posts( $id ? get_post( $id )->post_name : $slug ) ) {
                continue;
            }
            $who         = $id ? "Post {$id}" : 'The translation';
            $unpublished = 'is not published (status ' . ( $id ? get_post_status( $id ) : $status ) . ')';
            $sentences[] = 'page_on_front' === $option
                ? "{$who} takes over the home page in \"{$lang}\" and {$unpublished}: " . ( cowboy_mcp_i18n_short_home() ? 'visitors get "not found" at ' . PLL()->links_model->home_url( $lang ) : 'links to that home page, as in the language switcher, lead to "not found"' ) . ' until it is.' . cowboy_mcp_i18n_led_there( $lang, $page, $now + $groups[ $page ] )
                : "{$who} takes over the list of posts in \"{$lang}\" and {$unpublished}: until it is, visitors see the own text of post {$old} at " . get_permalink( $old ) . ' instead of the posts.';
        }
    }
    return $sentences;
}

/** 2 when every language has a subdomain, 3 when it has a domain, otherwise 0. Polylang does that with pretty permalinks only. */
function cowboy_mcp_i18n_hosts(): int {
    $by = (int) PLL()->options['force_lang'];
    return $by > 1 && PLL()->links_model->using_permalinks ? $by : 0;
}

/**
 * Whether the short address of a language (/de/, or its subdomain or domain) is its home page. With a directory and both
 * of these settings off it always shows the latest posts, and links to the home page lead to the address of the page itself.
 */
function cowboy_mcp_i18n_short_home(): bool {
    return cowboy_mcp_i18n_hosts() || PLL()->options['hide_default'] || PLL()->options['redirect_lang'];
}

/** Then a draft without a slug has no address of its own yet, and those links lead to the short one, the posts. */
function cowboy_mcp_i18n_home_lists_posts( string $slug ): bool {
    return '' === $slug && PLL()->links_model->using_permalinks && ! cowboy_mcp_i18n_short_home();
}

/**
 * What visitors see from now on where a published translation of the static front page or posts page is taken away.
 *
 * @param array<int,array<string,int>> $groups The groups to be, by member.
 * @return array{works: string[], fails: string[]} One sentence per page; `fails` where they get an error.
 */
function cowboy_mcp_i18n_left_home( array $groups ): array {
    $sentences = [ 'works' => [], 'fails' => [] ];
    foreach ( 'page' === get_option( 'show_on_front' ) ? [ 'page_on_front', 'page_for_posts' ] : [] as $option ) {
        $page = (int) get_option( $option );
        $was  = isset( $groups[ $page ] ) ? Cowboy_MCP_Polylang::members( 'post', $page ) : [];
        foreach ( $was as $lang => $old ) {
            $next = $groups[ $page ][ $lang ] ?? 0;
            $draft = $next && ! is_post_publicly_viewable( $next );
            if ( $draft && 'page_on_front' === $option && cowboy_mcp_i18n_home_lists_posts( get_post( $next )->post_name ) ) {
                $draft = false;
                $next  = 0;
            }
            if ( $next === $old || $draft || ! is_post_publicly_viewable( $old ) ) {
                continue; // cowboy_mcp_i18n_offline() speaks about the drafts.
            }
            if ( 'page_for_posts' === $option ) {
                if ( ! in_array( $old, $groups[ $page ], true ) ) {
                    $sentences['works'][] = "Post {$old} stops listing the posts in \"{$lang}\": visitors see its own text there instead.";
                }
                continue;
            }
            // A language with its own domain, and the default one without its slug in the address, fall back to the page of the
            // setting itself. The other subdomains redirect to the default language, which cannot do that when it has a slug.
            $main       = (string) pll_default_language();
            $hidden     = (bool) PLL()->options['hide_default'];
            $falls_back = 3 === cowboy_mcp_i18n_hosts() || ( $hidden && $main === $lang );
            if ( $next || ( $falls_back && $page === $old ) ) {
                continue;
            }
            $url   = PLL()->links_model->home_url( $lang );
            $leave = "Post {$old} leaves the home page in \"{$lang}\": ";
            if ( ! $falls_back && 2 !== cowboy_mcp_i18n_hosts() ) {
                $sentences['works'][] = "{$leave}visitors see the latest posts there instead, at {$url}.";
                continue;
            }
            $next = $groups[ $page ][ $main ] ?? 0;
            $dead = static fn( int $id ) => ' is not published (status ' . get_post_status( $id ) . ').';
            if ( ! is_post_publicly_viewable( $page ) ) { // Then the subdomain does not redirect either.
                $sentences['fails'][] = "{$leave}visitors get \"not found\" at {$url}, because post {$page}, which Polylang takes instead," . $dead( $page );
            } elseif ( $falls_back ) {
                $sentences['works'][] = "{$leave}visitors see post {$page} there instead, at {$url}.";
            } elseif ( ! $next && ! $hidden ) {
                $sentences['fails'][] = "{$leave}visitors of {$url} get an error, because the address redirects without end: \"{$main}\", the default language, has no home page then." . cowboy_mcp_i18n_led_there( $lang, $page, $was + $groups[ $page ] );
            } else {
                $fails = $next && ! is_post_publicly_viewable( $next );
                $sentences[ $fails ? 'fails' : 'works' ][] = "{$leave}visitors of {$url} are sent to the home page in \"{$main}\" instead, at " . PLL()->links_model->home_url( $main ) . ( $fails ? ", and get \"not found\", because post {$next}" . $dead( $next ) : '.' );
            }
        }
    }
    return $sentences;
}

/**
 * With a subdomain per language, one without a home page redirects to the home page of the default language, and fails
 * with it. (Not while the page of the setting is unpublished: then it has no redirect, and failed before.)
 *
 * @param string            $lang  The language whose home page fails.
 * @param int               $page  The static front page of the setting.
 * @param array<string,int> $pages Who has a home page, or had one until now: those are spoken about on their own.
 * @return string A sentence that names the others, or nothing.
 */
function cowboy_mcp_i18n_led_there( string $lang, int $page, array $pages ): string {
    $others = 2 === cowboy_mcp_i18n_hosts() && pll_default_language() === $lang && is_post_publicly_viewable( $page ) ? array_diff( pll_languages_list(), [ $lang ], array_keys( $pages ) ) : [];
    return $others ? ' The same happens where a language has no home page of its own and leads there: ' . implode( ', ', array_map( static fn( $other ) => PLL()->links_model->home_url( $other ), $others ) ) . '.' : '';
}

/** Like publishing directly, that needs confirm: true under safe mode. A drafts-only connection cannot do it at all. */
function cowboy_mcp_i18n_offline_error( array $offline, array $args, string $how ): ?WP_Error {
    if ( $offline && Cowboy_MCP_Drafts::active() ) {
        return cowboy_mcp_i18n_drafts_home_error( 0, $offline );
    }
    if ( ! $offline || ! empty( $args['confirm'] ) || empty( Cowboy_MCP_Tools::get_settings()['safe_mode'] ) ) {
        return null;
    }
    return new WP_Error( 'confirmation_required', 'Safe mode is on. ' . implode( ' ', $offline ) . " {$how} with confirm: true if that is intended." );
}

/* ================================================================
 *  Drafts-only connections
 * ================================================================ */

/**
 * What a drafts-only connection may do with Cowboy_MCP_Drafts::I18N_TOOLS: only what leaves every post that is not a
 * draft in its language, and linked with the same others that are not. Judged before a preview and a call, and again
 * under the lock, because a draft can go live meanwhile. The arguments passed the tool's own check.
 *
 * @return array|WP_Error The arguments.
 */
function cowboy_mcp_i18n_drafts_gate( string $name, array $args ): array|WP_Error {
    if ( ! Cowboy_MCP_Drafts::active() ) {
        return $args;
    }
    if ( 'post' !== $args['object_type'] ) {
        return new WP_Error( 'drafts_terms', 'This credential is drafts-only: a category, tag or other term has no draft state, so its translations and its language are live at once. Use object_type post, and ask the owner for the terms.' );
    }
    if ( 'wp_i18n_create_translation' === $name ) {
        $error = Cowboy_MCP_Drafts::post_type_error( get_post( $args['source_id'] ) )
            ?? Cowboy_MCP_Drafts::slug_error( $args )
            ?? cowboy_mcp_i18n_drafts_join_error( $args['source_id'] );
    } else {
        $error = cowboy_mcp_i18n_drafts_links_error( $name, $args );
    }
    return $error ?? $args;
}

/** Whether a post counts as live here: whatever is not a draft or pending, in the trash too. */
function cowboy_mcp_i18n_is_live( int $id ): bool {
    $post = $id > 0 ? get_post( $id ) : null;
    return $post && ! in_array( $post->post_status, Cowboy_MCP_Drafts::SETTABLE, true );
}

/** The live ones among a post's translations. @param array<string,int> $group */
function cowboy_mcp_i18n_live_links( int $id, array $group ): array {
    return array_filter( $group, static fn( $other ) => $other !== $id && cowboy_mcp_i18n_is_live( $other ) );
}

/** The static front page and the posts page, as far as the site has them. @return int[] */
function cowboy_mcp_i18n_home_pages(): array {
    return 'page' === get_option( 'show_on_front' ) ? array_filter( [ (int) get_option( 'page_on_front' ), (int) get_option( 'page_for_posts' ) ] ) : [];
}

/** @param string[] $offline What visitors would lose, when that is known. */
function cowboy_mcp_i18n_drafts_home_error( int $page, array $offline = [] ): WP_Error {
    $why = implode( ' ', $offline ) ?: "Post {$page} is the front page or the posts page of this site, and its translations are that page in their languages at once, also while they are drafts.";
    return new WP_Error( 'drafts_home', "{$why} This credential is drafts-only, so the owner has to do this step, and confirm: true does not change that. You can prepare the text as a draft that is not linked (wp_create_post, then wp_i18n_set_language), and ask the owner to link it once it is published." );
}

/** @param int[] $ids The live posts something would change for. */
function cowboy_mcp_i18n_drafts_live_error( array $ids ): WP_Error {
    $posts = implode( ', ', array_map( static fn( $id ) => "post {$id} (status " . get_post( $id )->post_status . ')', array_unique( $ids ) ) );
    return new WP_Error( 'drafts_live_links', "This credential is drafts-only, and this would change the language or the translations of {$posts}. It can set the language of drafts, link them and take them out of a group, as long as posts that are not drafts keep their language and stay linked with each other as they are. Ask the owner to make this change." );
}

/** Why a draft cannot join the translations of this post, null when nothing changes for a live one. */
function cowboy_mcp_i18n_drafts_join_error( int $id ): ?WP_Error {
    $group = Cowboy_MCP_Polylang::members( 'post', $id );
    $home  = array_intersect( cowboy_mcp_i18n_home_pages(), [ $id, ...array_values( $group ) ] );
    if ( $home ) {
        return cowboy_mcp_i18n_drafts_home_error( reset( $home ) );
    }
    // The first link takes leftovers out of a group, and detaches duplicates from a post that is on its own.
    $changed = count( $group ) > 1 ? [] : array_filter( Cowboy_MCP_Polylang::duplicates( 'post', $id ), 'cowboy_mcp_i18n_is_live' );
    foreach ( array_filter( [ $id, ...array_values( $group ) ], 'cowboy_mcp_i18n_is_live' ) as $live ) {
        if ( cowboy_mcp_i18n_live_links( $live, Cowboy_MCP_Polylang::group( 'post', $live ) ) !== cowboy_mcp_i18n_live_links( $live, $group ) ) {
            $changed[] = $live;
        }
    }
    return $changed ? cowboy_mcp_i18n_drafts_live_error( $changed ) : null;
}

/** The same for wp_i18n_set_language and wp_i18n_link_translations, going by their plan. */
function cowboy_mcp_i18n_drafts_links_error( string $name, array $args ): ?WP_Error {
    $plan = cowboy_mcp_i18n_links_plan( $name, $args );
    if ( is_wp_error( $plan ) ) {
        return $plan;
    }
    $unlink = array_map( 'intval', $args['unlink'] ?? [] );
    foreach ( array_map( 'intval', [ ...( $args['ids'] ?? [] ), ...array_values( $args['translations'] ?? [] ), ...$unlink ] ) as $id ) {
        $error = Cowboy_MCP_Drafts::post_type_error( get_post( $id ) );
        if ( $error ) {
            return $error;
        }
    }
    [ 'ids' => $ids, 'before' => $before, 'after' => $after ] = $plan;
    $touched = array_filter( $ids, static fn( $id ) => $before['languages'][ $id ] !== $after['languages'][ $id ] || $before['groups'][ $id ] !== $after['groups'][ $id ]
        || isset( $plan['strays'][ $id ] ) || isset( $plan['detached'][ $id ] ) );
    if ( ! $touched ) {
        return null;
    }
    $home = array_intersect( cowboy_mcp_i18n_home_pages(), $touched );
    if ( $home ) {
        return cowboy_mcp_i18n_drafts_home_error( reset( $home ) );
    }
    $changed = [];
    foreach ( array_filter( $ids, 'cowboy_mcp_i18n_is_live' ) as $id ) {
        if ( $before['languages'][ $id ] !== $after['languages'][ $id ] || in_array( $id, $unlink, true )
            || cowboy_mcp_i18n_live_links( $id, Cowboy_MCP_Polylang::group( 'post', $id ) ) !== cowboy_mcp_i18n_live_links( $id, $after['groups'][ $id ] ) ) {
            $changed[] = $id;
        }
    }
    foreach ( $touched as $id ) { // Duplicates follow the group they are attached to.
        $changed = array_merge( $changed, array_filter( array_diff( Cowboy_MCP_Polylang::duplicates( 'post', $id ), $ids ), 'cowboy_mcp_i18n_is_live' ) );
    }
    return $changed ? cowboy_mcp_i18n_drafts_live_error( $changed ) : null;
}

/**
 * Every object of these types with its language and translation group, read in bulk: asking
 * Polylang object by object is too slow on a large site. Left out: draft copies, and unsynced
 * patterns (their text is copied into a page, never shown from the pattern).
 *
 * @return array{0: array<int,string>, 1: array<int,string>, 2: array<int,int>, 3: array<int,array>}
 *         id => status ('' for a term), by ascending id; id => language; id => group row; group row => language => id.
 */
function cowboy_mcp_i18n_scan( string $kind, array $types ): array {
    global $wpdb;
    $in = implode( ',', array_fill( 0, count( $types ), '%s' ) );
    if ( 'term' === $kind ) {
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT tt.term_id, '' FROM {$wpdb->term_taxonomy} tt INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id WHERE tt.taxonomy IN ($in) ORDER BY tt.term_id", $types ), ARRAY_N );
    } else {
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
        $rows = $wpdb->get_results( $wpdb->prepare( "SELECT ID, post_status FROM {$wpdb->posts} WHERE post_type IN ($in) ORDER BY ID", $types ), ARRAY_N );
    }
    $objects = [];
    foreach ( $rows as [ $id, $status ] ) {
        $objects[ (int) $id ] = $status;
    }
    if ( 'post' === $kind ) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $copies = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value + 0 > 0 AND meta_value + 0 <> post_id", Cowboy_MCP_Drafts::META_COPY_OF ) );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
        $unsynced = $wpdb->get_col( "SELECT m.post_id FROM {$wpdb->postmeta} m INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id WHERE p.post_type = 'wp_block' AND m.meta_key = 'wp_pattern_sync_status' AND m.meta_value = 'unsynced'" );
        foreach ( array_merge( $copies, $unsynced ) as $id ) {
            unset( $objects[ (int) $id ] );
        }
    }

    $slugs = [];
    foreach ( PLL()->model->languages->get_list() as $language ) {
        $slugs[ (int) $language->get_tax_prop( 'term' === $kind ? 'term_language' : 'language', 'term_taxonomy_id' ) ] = $language->slug;
    }
    $in = implode( ',', array_fill( 0, count( $slugs ), '%d' ) );
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
    $rows      = $wpdb->get_results( $wpdb->prepare( "SELECT object_id, term_taxonomy_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ($in)", array_keys( $slugs ) ), ARRAY_N );
    $languages = [];
    foreach ( $rows as [ $id, $row ] ) {
        $languages[ (int) $id ] = $slugs[ (int) $row ];
    }

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    $rows   = $wpdb->get_results( $wpdb->prepare( "SELECT r.object_id, tt.term_taxonomy_id, tt.description FROM {$wpdb->term_relationships} r INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = r.term_taxonomy_id WHERE tt.taxonomy = %s", "{$kind}_translations" ), ARRAY_N );
    $member = $groups = [];
    foreach ( $rows as [ $id, $row, $description ] ) {
        $member[ (int) $id ] = (int) $row;
        if ( ! isset( $groups[ (int) $row ] ) ) {
            $stored                = is_serialized( $description ) ? unserialize( $description, [ 'allowed_classes' => false ] ) : [];
            $groups[ (int) $row ] = array_map( 'intval', array_filter( (array) $stored, 'is_numeric' ) );
        }
    }
    // Without those that are not attached to it, and only with two or more, as Cowboy_MCP_Polylang::links() has it.
    foreach ( $groups as $row => $group ) {
        $group          = array_filter( $group, static fn( $id ) => ( $member[ $id ] ?? 0 ) === $row );
        $groups[ $row ] = count( $group ) > 1 ? $group : [];
    }
    return [ $objects, $languages, $member, $groups ];
}

/**
 * What is missing per language. Each translation group counts once, listed by its member in
 * the default language when that one has a wanted status, else by its oldest (lowest id).
 *
 * @param string[] $targets  Language slugs to report.
 * @param string[] $statuses Post statuses a source may have; empty for terms.
 */
function cowboy_mcp_i18n_find_untranslated( string $kind, array $types, array $targets, array $statuses, int $limit, int $offset ): array {
    [ $objects, $languages, $member, $groups ] = cowboy_mcp_i18n_scan( $kind, $types );
    $default = (string) pll_default_language();

    $sources = $no_language = [];
    foreach ( $objects as $id => $status ) {
        if ( $statuses && ! in_array( $status, $statuses, true ) ) {
            continue;
        }
        $own = $languages[ $id ] ?? null;
        if ( null === $own ) {
            $no_language[] = $id;
            continue;
        }
        $row     = $member[ $id ] ?? 0;
        $listed  = $groups[ $row ] ?? [];
        $grouped = ( $listed[ $own ] ?? 0 ) === $id;
        $key     = $grouped ? "g$row" : $id;
        if ( ! isset( $sources[ $key ] ) || $own === $default ) {
            $sources[ $key ] = [ $id, $grouped ? $row : 0 ];
        }
    }
    usort( $sources, static fn( $a, $b ) => $a[0] <=> $b[0] );

    $absent          = static fn( int $id ) => ! isset( $objects[ $id ] ) || in_array( $objects[ $id ], [ 'trash', 'auto-draft' ], true );
    $missing = $unpublished = array_fill_keys( $targets, [] );
    $without_default = 0;
    foreach ( $sources as [ $id, $row ] ) {
        $own = $languages[ $id ];
        // A post whose group does not name it still has what Polylang reports: the group's members and itself.
        $translations = [ $own => $id ] + ( $groups[ $row ?: ( $member[ $id ] ?? 0 ) ] ?? [] );
        if ( $absent( $translations[ $default ] ?? 0 ) ) {
            ++$without_default;
        }
        foreach ( $targets as $slug ) {
            $other = $translations[ $slug ] ?? 0;
            if ( $absent( $other ) ) {
                $missing[ $slug ][] = [ $id, isset( $objects[ $other ] ) ? $other : 0 ];
            } elseif ( in_array( $objects[ $other ], [ 'draft', 'pending', 'future' ], true ) && in_array( $objects[ $id ], [ 'publish', 'private' ], true ) ) {
                $unpublished[ $slug ][] = $id;
            }
        }
    }

    $pages = array_map( static fn( $list ) => array_slice( $list, $offset, $limit ), $missing );
    $plain = array_slice( $no_language, $offset, $limit );
    $shown = $plain;
    foreach ( $pages as $page ) {
        $shown = array_merge( $shown, array_column( $page, 0 ) );
    }
    $shown = array_values( array_unique( $shown ) );
    'term' === $kind ? _prime_term_caches( $shown, false ) : _prime_post_caches( $shown, true, false );

    $item = static function ( int $id ) use ( $kind, $languages, $objects ): array {
        $object = 'term' === $kind ? get_term( $id ) : get_post( $id );
        $link   = 'term' === $kind ? get_term_link( $object ) : get_permalink( $object );
        return [ 'id' => $id ]
            + ( 'term' === $kind ? [ 'name' => $object->name, 'type' => $object->taxonomy ] : [ 'title' => $object->post_title, 'type' => $object->post_type, 'status' => $objects[ $id ] ] )
            + ( isset( $languages[ $id ] ) ? [ 'language' => $languages[ $id ] ] : [] )
            + [ 'link' => is_wp_error( $link ) ? null : $link ];
    };

    $report = [];
    foreach ( $targets as $slug ) {
        $items = [];
        foreach ( $pages[ $slug ] as [ $id, $existing ] ) {
            $items[] = $item( $id ) + ( $existing ? [ 'existing' => [ 'id' => $existing, 'status' => $objects[ $existing ] ] ] : [] );
        }
        $report[ $slug ] = [ 'missing' => count( $missing[ $slug ] ) ]
            + ( 'post' === $kind ? [ 'translation_not_published' => count( $unpublished[ $slug ] ) ] : [] )
            + [ 'has_more' => $offset + $limit < count( $missing[ $slug ] ), 'items' => $items ];
    }
    return [
        'languages'                => $report,
        'without_default_language' => $without_default,
        'no_language'              => [
            'count'    => count( $no_language ),
            'has_more' => $offset + $limit < count( $no_language ),
            'items'    => array_map( $item, $plain ),
        ] + ( $no_language ? [ 'note' => 'Not counted as missing. Set their language with wp_i18n_set_language first.' ] : [] ),
    ];
}
