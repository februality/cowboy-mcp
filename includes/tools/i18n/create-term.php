<?php
/**
 * wp_i18n_create_translation for a category, tag or other term: name, slug, description and parent, plus the term
 * fields Polylang is asked to copy. The source is in use: everything runs with Polylang's sync detached, and a step
 * that fails removes the new term again.
 */

defined( 'ABSPATH' ) || exit;

/* ================================================================
 *  Refusals, shared by the preview and the call
 * ================================================================ */

function cowboy_mcp_i18n_check_term( array $args ): array|WP_Error {
    $object = cowboy_mcp_i18n_check_source( 'term', $args );
    if ( is_wp_error( $object ) ) {
        return $object;
    }
    $args['source_id'] = $object['id'];
    $source            = get_term( $object['id'] );
    $lang              = $args['language'];

    foreach ( [ 'name', 'slug', 'description' ] as $field ) {
        if ( isset( $args[ $field ] ) && ! is_string( $args[ $field ] ) ) {
            return new WP_Error( 'invalid_params', "{$field} must be a string." );
        }
    }
    $name = trim( cowboy_mcp_term_fields( $args )['name'] ?? '' );
    if ( '' === $name ) {
        return new WP_Error( 'invalid_params', 'name is required for a term: pass the translated name.' );
    }
    if ( mb_strlen( $name ) > 200 ) {
        return new WP_Error( 'invalid_params', 'name must be at most 200 characters.' );
    }

    $parent = $args['parent'] ?? 0;
    if ( ! ( is_int( $parent ) && $parent >= 0 ) && ! ( is_string( $parent ) && preg_match( '/\A[0-9]+\z/', $parent ) ) ) {
        return new WP_Error( 'invalid_params', 'parent must be a term ID, or 0 for none.' );
    }
    $parent = (int) $parent;
    if ( $parent ) {
        if ( ! is_taxonomy_hierarchical( $source->taxonomy ) ) {
            return new WP_Error( 'invalid_parent', "The taxonomy \"{$source->taxonomy}\" has no parents, so leave parent out." );
        }
        if ( ! get_term( $parent, $source->taxonomy ) instanceof WP_Term ) {
            return new WP_Error( 'invalid_parent', "Parent term {$parent} not found in the taxonomy \"{$source->taxonomy}\"." );
        }
        if ( Cowboy_MCP_Polylang::language( 'term', $parent ) !== $lang ) {
            return new WP_Error( 'invalid_parent', "Parent term {$parent} is not in \"{$lang}\". Pass the id of a \"{$lang}\" term, or leave parent out." );
        }
    }

    $clash = cowboy_mcp_i18n_term_clash( $source, $args );
    if ( $clash ) {
        $own = (string) Cowboy_MCP_Polylang::language( 'term', $clash->term_id );
        return new WP_Error( 'term_exists', "WordPress takes this for the same as term {$clash->term_id} \"{$clash->name}\" (language {$own}, slug {$clash->slug}) and would not create it. Pass another name, or a slug that no term has yet."
            . ( $own === $lang ? " If term {$clash->term_id} is the translation of term {$source->term_id}, link the two with wp_i18n_link_translations instead." : '' ) );
    }
    return $args;
}

/**
 * The term because of which wp_insert_term() would refuse this one, or null. It refuses a name that is there under the
 * same parent, unless the new term gets a slug of its own; Polylang picks the slug, so it is asked for it the way it is
 * during the insert. Nothing is written.
 */
function cowboy_mcp_i18n_term_clash( WP_Term $source, array $args ): ?WP_Term {
    $lang     = $args['language'];
    $taxonomy = $source->taxonomy;
    [ $name, $data ] = cowboy_mcp_i18n_term_data( $source, $args );

    $language = PLL()->model->get_language( $lang );
    $in_lang  = static fn() => $language;
    $under    = static fn() => $data['parent'];
    add_filter( 'pll_inserted_term_language', $in_lang );
    add_filter( 'pll_inserted_term_parent', $under );
    try {
        $clean = sanitize_term( wp_slash( [ 'name' => $name, 'taxonomy' => $taxonomy ] + $data + [ 'slug' => '' ] ), $taxonomy, 'db' ); // An empty slug too: Polylang fills it in.
    } finally {
        remove_filter( 'pll_inserted_term_language', $in_lang );
        remove_filter( 'pll_inserted_term_parent', $under );
    }
    $name  = wp_unslash( $clean['name'] );
    $given = (bool) $clean['slug'];
    $slug  = $given ? $clean['slug'] : sanitize_title( $name );

    // From here on as wp_insert_term() decides.
    $matches = array_values( array_filter(
        (array) get_terms( [ 'taxonomy' => $taxonomy, 'name' => $name, 'hide_empty' => false, 'parent' => $data['parent'], 'update_term_meta_cache' => false ] ),
        static fn( $term ) => strtolower( $name ) === strtolower( $term->name )
    ) );
    if ( ! $matches ) {
        return null;
    }
    $match      = $matches[0];
    $slug_match = get_term_by( 'slug', $slug, $taxonomy ) ?: null;
    if ( $given && $match->slug !== $slug && ! $slug_match ) {
        return null;
    }
    $pool  = array_filter( array_merge( $matches, [ $slug_match ] ) );
    $clash = $match;
    if ( is_taxonomy_hierarchical( $taxonomy ) ) {
        $pool = (array) get_terms( [ 'taxonomy' => $taxonomy, 'get' => 'all', 'parent' => $data['parent'], 'update_term_meta_cache' => false ] );
        if ( ( ! $given || $match->slug === $slug ) && in_array( $name, wp_list_pluck( $pool, 'name' ), true ) ) {
            $clash = $match;
        } elseif ( $slug_match && in_array( $slug, wp_list_pluck( $pool, 'slug' ), true ) ) {
            $clash = $slug_match;
        } else {
            return null;
        }
    }
    // WordPress names the first of that name, in any language. The one in this language is what the agent needs.
    foreach ( $pool as $term ) {
        if ( ( $term->slug === $slug || strtolower( $term->name ) === strtolower( $name ) ) && Cowboy_MCP_Polylang::language( 'term', $term->term_id ) === $lang ) {
            return $term;
        }
    }
    return $clash;
}

/* ================================================================
 *  What a translation takes along
 * ================================================================ */

/** The source's parent in the target language, 0 when it has none. */
function cowboy_mcp_i18n_term_parent_for( WP_Term $source, string $lang ): int {
    return $source->parent ? (int) ( Cowboy_MCP_Polylang::group( 'term', $source->parent )[ $lang ] ?? 0 ) : 0;
}

/**
 * The new term, unslashed: the agent's fields as wp_create_term takes them, and the source's description and the
 * translated parent where there are none.
 *
 * @return array{0: string, 1: array{description: string, parent: int, slug?: string}} Name, and wp_insert_term()'s arguments.
 */
function cowboy_mcp_i18n_term_data( WP_Term $source, array $args ): array {
    $fields = cowboy_mcp_term_fields( array_intersect_key( $args, [ 'name' => 1, 'slug' => 1, 'description' => 1, 'parent' => 1 ] ) )
        + [ 'description' => $source->description, 'parent' => cowboy_mcp_i18n_term_parent_for( $source, $args['language'] ) ];
    $name = $fields['name'];
    unset( $fields['name'] );
    return [ $name, $fields ];
}

/** The source's parent when it has no translation and the agent named no other. */
function cowboy_mcp_i18n_untranslated_parent( WP_Term $source, array $args ): array {
    if ( isset( $args['parent'] ) || ! $source->parent || cowboy_mcp_i18n_term_parent_for( $source, $args['language'] ) ) {
        return [];
    }
    $parent = get_term( $source->parent, $source->taxonomy );
    return $parent instanceof WP_Term ? [ 'untranslated_parent' => [ 'id' => $parent->term_id, 'name' => $parent->name ] ] : [];
}

/**
 * What came along from the source ($new given), or would.
 *
 * @return array{fields: string[], custom_fields: string[]}
 */
function cowboy_mcp_i18n_term_copied( WP_Term $source, array $args, int $new = 0 ): array {
    $fields = [
        'description' => ! isset( $args['description'] ) && '' !== $source->description,
        'parent'      => ! isset( $args['parent'] ) && cowboy_mcp_i18n_term_parent_for( $source, $args['language'] ) > 0,
    ];
    // Polylang copies the term fields it is given names for, and no others.
    $asked = (array) apply_filters( 'pll_copy_term_metas', [], false, $source->term_id, $new, $args['language'] );
    $keys  = array_intersect( array_map( 'strval', array_keys( get_term_meta( $source->term_id ) ) ), $asked );
    return [
        'fields'        => array_keys( array_filter( $fields ) ),
        'custom_fields' => array_values( $new ? array_filter( $keys, static fn( $key ) => metadata_exists( 'term', $new, $key ) ) : $keys ),
    ];
}

/** The dry-run plan. The arguments passed cowboy_mcp_i18n_check_create(). */
function cowboy_mcp_i18n_term_plan( array $args ): array {
    $source          = get_term( $args['source_id'] );
    [ $name, $data ] = cowboy_mcp_i18n_term_data( $source, $args );
    return [
        'object_type' => 'term',
        'source'      => [ 'id' => $source->term_id, 'name' => $source->name, 'language' => Cowboy_MCP_Polylang::language( 'term', $source->term_id ) ],
        'taxonomy'    => $source->taxonomy,
        'language'    => $args['language'],
        'name'        => $name,
        'parent'      => $data['parent'],
        'would_copy'  => cowboy_mcp_i18n_term_copied( $source, $args ),
    ] + cowboy_mcp_i18n_untranslated_parent( $source, $args );
}

/* ================================================================
 *  Creating it
 * ================================================================ */

/** Make the translation. Runs inside without_sync(). */
function cowboy_mcp_i18n_create_term( array $args ): array|WP_Error {
    global $wpdb;
    $source          = get_term( $args['source_id'] );
    $lang            = $args['language'];
    [ $name, $data ] = cowboy_mcp_i18n_term_data( $source, $args );

    // When a hook fails during the insert, WordPress does not say which row it wrote. It is newer than any there was,
    // with the name and slug the insert of our data was about to write; no other term gets both.
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
    $last    = (int) $wpdb->get_var( "SELECT MAX(term_id) FROM {$wpdb->terms}" );
    $mark    = wp_generate_uuid4();
    $written = [];
    $watch   = static function ( $row, $taxonomy, $insert ) use ( $mark, &$written ) {
        if ( ( $insert['cowboy_mcp_i18n'] ?? '' ) === $mark ) {
            $written[] = [ $row['name'], $row['slug'] ];
        }
        return $row;
    };
    $filtered = has_filter( 'pll_inserted_term_language' );
    $new      = 0;
    add_filter( 'wp_insert_term_data', $watch, PHP_INT_MAX, 3 );
    try {
        $made = cowboy_mcp_i18n_must( pll_insert_term( wp_slash( $name ), $source->taxonomy, $lang, wp_slash( $data ) + [ 'cowboy_mcp_i18n' => $mark ] ) );
        if ( (int) $made['term_id'] <= $last ) {
            throw new RuntimeException( 'WordPress gave back a term that was there already.' );
        }
        $new = (int) $made['term_id'];
        // A save filters the description, also what was copied. Put the source's back as it is stored there.
        if ( ! isset( $args['description'] ) && ! Cowboy_MCP_Rollback::write_columns( $wpdb->term_taxonomy, 'term_taxonomy_id', (int) $made['term_taxonomy_id'], [ 'description' => $source->description ] ) ) {
            throw new RuntimeException( 'The description of the source could not be written.' );
        }
        clean_term_cache( $new, $source->taxonomy );

        // Someone may have linked another translation in wp-admin since the check.
        cowboy_mcp_i18n_forget_group( 'term', $source->term_id );
        $changed = cowboy_mcp_i18n_check_source( 'term', $args );
        if ( is_wp_error( $changed ) ) {
            return new WP_Error( $changed->get_error_code(), $changed->get_error_message() . cowboy_mcp_i18n_take_back( 'term', $source->term_id, $new, $lang ) );
        }
        // The source's group first: Polylang keeps the group of the first member and drops the others, and a new term
        // has one of its own already.
        pll_save_term_translations( Cowboy_MCP_Polylang::group( 'term', $source->term_id ) + [ $lang => $new ] );
        if ( Cowboy_MCP_Polylang::language( 'term', $new ) !== $lang || ( Cowboy_MCP_Polylang::group( 'term', $source->term_id )[ $lang ] ?? 0 ) !== $new ) {
            throw new RuntimeException( 'Polylang did not link it to the source.' );
        }
        try {
            PLL()->sync->term_metas->copy( $source->term_id, $new, $lang );
        } finally {
            Cowboy_MCP_Polylang::redetach();
        }

        $term   = get_term( $new, $source->taxonomy );
        $copied = cowboy_mcp_i18n_term_copied( $source, $args, $new );
        $open   = cowboy_mcp_i18n_untranslated_parent( $source, $args );
        return cowboy_mcp_i18n_member( 'term', $new ) + [
            'taxonomy'     => $term->taxonomy,
            'parent'       => $term->parent,
            'language'     => $lang,
            'translations' => cowboy_mcp_i18n_describe_group( 'term', $new ),
            'copied'       => $copied,
        ] + $open + [ 'next_steps' => cowboy_mcp_i18n_term_next_steps( $source, $term, $copied, $open ) ];
    } catch ( \Throwable $e ) {
        if ( ! $new && ! $filtered ) {
            cowboy_mcp_i18n_reset_term_filters( $source->taxonomy, $lang, $data['parent'] );
        }
        $marked = static function () use ( $wpdb, $last, $source, &$written ): array {
            $ids = [];
            foreach ( $written as [ $name, $slug ] ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
                $ids = array_merge( $ids, $wpdb->get_col( $wpdb->prepare( 'SELECT t.term_id FROM %i t LEFT JOIN %i tt USING (term_id) WHERE t.term_id > %d AND t.name = %s AND t.slug = %s AND (tt.taxonomy = %s OR tt.taxonomy IS NULL)', $wpdb->terms, $wpdb->term_taxonomy, $last, $name, $slug, $source->taxonomy ) ) );
            }
            return [ array_values( array_unique( array_map( 'intval', $ids ) ) ), count( $written ) ];
        };
        $left = cowboy_mcp_i18n_take_back( 'term', $source->term_id, $new, $lang, $marked );
        return new WP_Error( 'create_failed', 'The translation was not created: ' . wp_specialchars_decode( $e->getMessage(), ENT_QUOTES ) . ( $left ?: ' Nothing was left behind.' ) );
    } finally {
        remove_filter( 'wp_insert_term_data', $watch, PHP_INT_MAX );
    }
}

/**
 * pll_insert_term() puts filters on around wp_insert_term() and takes them off with a second toggle, which a hook that
 * throws skips. Left like that, the next insert of this request would run without them. One more call that throws before
 * anything is written toggles them off.
 */
function cowboy_mcp_i18n_reset_term_filters( string $taxonomy, string $lang, int $parent ): void {
    if ( ! has_filter( 'pll_inserted_term_language' ) ) {
        return;
    }
    $stop = static function (): void {
        throw new RuntimeException( 'stop' );
    };
    add_filter( 'pre_insert_term', $stop, PHP_INT_MIN );
    try {
        pll_insert_term( 'reset', $taxonomy, $lang, [ 'parent' => $parent ] );
    } catch ( \Throwable $e ) { // Expected.
    } finally {
        remove_filter( 'pre_insert_term', $stop, PHP_INT_MIN );
    }
}

/**
 * The parent the source would move to when the translation is saved, or null when it would stay. Polylang gives the
 * translations of a term the same parents on every save, also the source; this is its own condition.
 */
function cowboy_mcp_i18n_term_moves( WP_Term $source, WP_Term $new ): ?int {
    if ( ! is_taxonomy_hierarchical( $source->taxonomy ) ) {
        return null;
    }
    $lang   = Cowboy_MCP_Polylang::language( 'term', $source->term_id );
    $parent = $new->parent ? (int) ( Cowboy_MCP_Polylang::group( 'term', $new->parent )[ $lang ] ?? 0 ) : 0;
    return ( $new->parent && ! $parent ) || $parent === $source->parent ? null : $parent;
}

/** What is left to do, in plain sentences. */
function cowboy_mcp_i18n_term_next_steps( WP_Term $source, WP_Term $new, array $copied, array $open ): array {
    $steps = [];
    if ( isset( $open['untranslated_parent'] ) ) {
        $steps[] = "The parent of the source, term {$source->parent}, has no translation in this language, so this term is at the top level. Translate the parent with this tool, then set it here with wp_update_term (parent).";
    }
    $moves = cowboy_mcp_i18n_term_moves( $source, $new );
    if ( null !== $moves ) {
        $steps[] = 'Polylang gives translations the same parent: saving this term as it is (wp_update_term, or in wp-admin) would move term ' . $source->term_id . ( $moves ? " under term {$moves}" : ' to the top level' ) . '.'
            . ( isset( $open['untranslated_parent'] ) ? ' Set the parent before changing anything else here.' : '' );
    }
    if ( in_array( 'description', $copied['fields'], true ) ) {
        $steps[] = 'Still in the language of the source: description. Translate it with wp_update_term.'
            . ( wp_strip_all_tags( $source->description ) !== $source->description ? ' wp_update_term stores plain text, so the markup in it is lost that way.' : '' );
    }
    return $steps;
}
