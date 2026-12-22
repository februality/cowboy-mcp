<?php
/**
 * wp_i18n_set_language and wp_i18n_link_translations: the language and the translation group of content that exists.
 * It is usually live, so nothing else about it may change. Both work from one plan (cowboy_mcp_i18n_links_plan()),
 * which the checks, the preview and the call share.
 */

defined( 'ABSPATH' ) || exit;

const COWBOY_MCP_I18N_MAX_IDS = 50;

/* ================================================================
 *  The plan
 * ================================================================ */

/** PRE_DISPATCH check of wp_i18n_set_language. Returns the arguments with integer ids. */
function cowboy_mcp_i18n_check_set_language( array $args ): array|WP_Error {
    $plan = cowboy_mcp_i18n_links_plan( 'wp_i18n_set_language', $args );
    return is_wp_error( $plan ) ? $plan : [ 'ids' => array_map( 'intval', $args['ids'] ) ] + $args;
}

/** PRE_DISPATCH check of wp_i18n_link_translations. Returns the arguments with integer ids. */
function cowboy_mcp_i18n_check_link( array $args ): array|WP_Error {
    $plan = cowboy_mcp_i18n_links_plan( 'wp_i18n_link_translations', $args );
    if ( is_wp_error( $plan ) ) {
        return $plan;
    }
    foreach ( [ 'translations', 'unlink' ] as $argument ) {
        if ( isset( $args[ $argument ] ) ) {
            $args[ $argument ] = array_map( 'intval', $args[ $argument ] );
        }
    }
    return $args;
}

/**
 * What a call would do, or why it is refused. `languages` and `groups` are in the form Cowboy_MCP_Polylang::links()
 * returns. `ids` are the ones the call names, then everyone linked to them. `strays` are leftover entries it clears
 * away (Cowboy_MCP_Polylang::strays()), `offline` where visitors get an error from now on (cowboy_mcp_i18n_offline() and
 * cowboy_mcp_i18n_left_home()), `left_home` what they see instead of a page that is taken away (the latter). `detached`
 * are duplicates to unlink from an object that is on its own: duplicate => that object.
 *
 * @return array{kind: string, ids: int[], before: array{languages: array, groups: array}, after: array{languages: array, groups: array}, strays: array, detached: array<int,int>, offline: string[], left_home: string[]}|WP_Error
 */
function cowboy_mcp_i18n_links_plan( string $tool, array $args ): array|WP_Error {
    $kind  = $args['object_type'];
    $error = cowboy_mcp_i18n_kind_error( $kind );
    if ( $error ) {
        return $error;
    }
    $plan = 'wp_i18n_set_language' === $tool ? cowboy_mcp_i18n_plan_language( $kind, $args ) : cowboy_mcp_i18n_plan_link( $kind, $args );
    if ( is_wp_error( $plan ) ) {
        return $plan;
    }
    [ 'before' => $before, 'after' => $after ] = $plan;
    $plan['strays']  = 'wp_i18n_set_language' === $tool && $after === $before ? [] : Cowboy_MCP_Polylang::strays( $kind, $plan['ids'] );
    $plan['offline'] = $plan['left_home'] = $plan['detached'] = [];
    foreach ( 'wp_i18n_link_translations' === $tool ? $args['unlink'] ?? [] : [] as $id ) {
        $plan['detached'][ (int) $id ] = $before['groups'][ (int) $id ] ? 0 : Cowboy_MCP_Polylang::attached_to( $kind, (int) $id );
    }
    $plan['detached'] = array_filter( $plan['detached'] );

    // The journal row holds all of $plan['ids'], and undo refuses when one of them is near such a language. So a call that
    // changes anything does too. One to be unlinked counts always: links() shows it on its own when the other one is left out.
    $changes     = $after !== $before || $plan['strays'] || $plan['detached'];
    $near        = $changes ? $plan['ids'] : array_map( 'intval', $args['unlink'] ?? [] );
    $unavailable = Cowboy_MCP_Polylang::unavailable_error( $kind, $near, $near );
    if ( $unavailable ) {
        return $unavailable;
    }
    if ( 'post' === $kind ) {
        foreach ( $after['groups'] as $id => $group ) {
            $after['groups'][ $id ] = $group ?: array_filter( [ (string) $after['languages'][ $id ] => $id ], 'strlen', ARRAY_FILTER_USE_KEY );
        }
        $drafts            = cowboy_mcp_i18n_offline( $after['groups'] );
        $left              = cowboy_mcp_i18n_left_home( $after['groups'] );
        $plan['offline']   = array_merge( $drafts, $left['fails'] );
        $plan['left_home'] = $left['works'];
    }
    return cowboy_mcp_i18n_offline_error( $plan['offline'], $args, empty( $drafts ) ? 'Resend' : 'Publish it first, or resend' ) ?? $plan;
}

function cowboy_mcp_i18n_plan_language( string $kind, array $args ): array|WP_Error {
    $lang    = $args['language'];
    $error   = cowboy_mcp_i18n_language_error( $lang );
    $objects = [];
    $error ??= cowboy_mcp_i18n_add_list( $kind, $args['ids'], 'ids', $objects ) ?? cowboy_mcp_i18n_taxonomy_error( $kind, $objects );
    foreach ( $error ? [] : array_keys( $objects ) as $id ) {
        $error ??= cowboy_mcp_i18n_unusable_error( $kind, $id );
    }
    if ( $error ) {
        return $error;
    }

    $ids       = cowboy_mcp_i18n_with_members( $kind, array_keys( $objects ) );
    $before    = Cowboy_MCP_Polylang::links( $kind, $ids );
    $languages = array_replace( $before['languages'], array_fill_keys( array_keys( $objects ), $lang ) );
    $changed   = array_keys( array_filter( $objects, static fn( $object ) => $object['lang'] !== $lang ) );
    foreach ( $changed as $id ) {
        $group = $before['groups'][ $id ];
        foreach ( in_array( $id, $group, true ) ? $group : [] as $key => $other ) {
            if ( $other !== $id && ( isset( $objects[ $other ] ) || $key === $lang ) ) {
                return new WP_Error( 'language_taken', ucfirst( $kind ) . " {$id} and {$kind} {$other} are translations of each other, and only one of them can be in \"{$lang}\". Unlink one of them first with wp_i18n_link_translations (for example unlink: [{$id}])." );
            }
        }
    }
    $error = 'term' === $kind ? cowboy_mcp_i18n_default_category_error( $changed, $lang ) : null;
    return $error ?? [ 'kind' => $kind, 'ids' => $ids, 'before' => $before, 'after' => cowboy_mcp_i18n_regroup( $before, $languages, $changed ) ];
}

/**
 * Posts without a category get the default one, or its translation. In another language it would file new posts under the
 * wrong one. Two changes repair something: a first language, and the default category going to the site's language.
 */
function cowboy_mcp_i18n_default_category_error( array $ids, string $lang ): ?WP_Error {
    $default = (int) get_option( 'default_category' );
    foreach ( array_intersect( $ids, Cowboy_MCP_Polylang::members( 'term', $default ) ) as $id ) {
        if ( null !== Cowboy_MCP_Polylang::language( 'term', $id ) && ! ( $id === $default && pll_default_language() === $lang ) ) {
            return new WP_Error( 'default_category', "Term {$id} is the category that posts without one get" . ( $id === $default ? '' : ' in its language' ) . '. In another language it would file new posts under the wrong one, and wp-admin does not allow it either.' );
        }
    }
    return null;
}

function cowboy_mcp_i18n_plan_link( string $kind, array $args ): array|WP_Error {
    if ( ! cowboy_mcp_i18n_languages() ) {
        return new WP_Error( 'no_languages', COWBOY_MCP_I18N_NO_LANGUAGES );
    }
    if ( ! isset( $args['translations'] ) && ! isset( $args['unlink'] ) ) {
        return new WP_Error( 'invalid_params', 'Pass translations, unlink or both.' );
    }
    $join    = $args['translations'] ?? [];
    $objects = [];
    if ( ! is_array( $join ) || ( isset( $args['translations'] ) && count( $join ) < 2 ) ) {
        return new WP_Error( 'invalid_params', 'translations must name at least two, language => ID, for example {"en": 12, "de": 34}. To take one out of its group, use unlink.' );
    }
    foreach ( $join as $lang => $id ) {
        $error = cowboy_mcp_i18n_language_error( $lang ) ?? cowboy_mcp_i18n_add( $kind, $id, "translations.{$lang}", $objects ) ?? cowboy_mcp_i18n_unusable_error( $kind, (int) $id );
        if ( $error ) {
            return $error;
        }
    }
    $named = $objects;
    $error = ( isset( $args['unlink'] ) ? cowboy_mcp_i18n_add_list( $kind, $args['unlink'], 'unlink', $objects ) : null )
        ?? cowboy_mcp_i18n_taxonomy_error( $kind, $objects )
        ?? cowboy_mcp_i18n_match_error( $join, $named );
    if ( $error ) {
        return $error;
    }

    $join = array_map( 'intval', $join );
    ksort( $join );
    $ids    = cowboy_mcp_i18n_with_members( $kind, array_keys( $objects ) );
    $before = Cowboy_MCP_Polylang::links( $kind, $ids );
    return [ 'kind' => $kind, 'ids' => $ids, 'before' => $before, 'after' => cowboy_mcp_i18n_regroup( $before, $before['languages'], array_keys( $objects ), true, $join ) ];
}

/** Look an id up and add it to the objects the call names. */
function cowboy_mcp_i18n_add( string $kind, mixed $id, string $argument, array &$objects ): ?WP_Error {
    $object = cowboy_mcp_i18n_resolve( $kind, $id, $argument );
    if ( is_wp_error( $object ) ) {
        return $object;
    }
    $unavailable = Cowboy_MCP_Polylang::unavailable_error( $kind, [ $object['id'] ] );
    if ( $unavailable ) {
        return $unavailable;
    }
    if ( isset( $objects[ $object['id'] ] ) ) {
        return new WP_Error( 'invalid_params', ucfirst( $kind ) . " {$object['id']} is named twice." );
    }
    $objects[ $object['id'] ] = $object;
    return null;
}

function cowboy_mcp_i18n_add_list( string $kind, mixed $ids, string $argument, array &$objects ): ?WP_Error {
    if ( ! is_array( $ids ) || ! $ids || count( $ids ) > COWBOY_MCP_I18N_MAX_IDS || array_values( $ids ) !== $ids ) {
        return new WP_Error( 'invalid_params', "{$argument} must be a list of 1 to " . COWBOY_MCP_I18N_MAX_IDS . ' IDs.' );
    }
    foreach ( $ids as $id ) {
        $error = cowboy_mcp_i18n_add( $kind, $id, "Each ID in {$argument}", $objects );
        if ( $error ) {
            return $error;
        }
    }
    return null;
}

/** Terms are locked per taxonomy, and a call can hold only one lock. */
function cowboy_mcp_i18n_taxonomy_error( string $kind, array $objects ): ?WP_Error {
    $types = array_unique( array_column( $objects, 'type' ) );
    if ( 'term' !== $kind || count( $types ) < 2 ) {
        return null;
    }
    return new WP_Error( 'type_mismatch', 'The terms are in different taxonomies (' . implode( ', ', $types ) . '). Make one call per taxonomy.' );
}

/** Translations are of one type, and each is in the language it is named under. $objects are in the order of $join. */
function cowboy_mcp_i18n_match_error( array $join, array $objects ): ?WP_Error {
    $first = reset( $objects );
    foreach ( array_combine( array_keys( $join ), $objects ) as $lang => [ 'id' => $id, 'kind' => $kind, 'type' => $type, 'lang' => $own ] ) {
        if ( $type !== $first['type'] ) {
            return new WP_Error( 'type_mismatch', "Translations must be of one post type: post {$first['id']} is a \"{$first['type']}\", post {$id} a \"{$type}\"." );
        }
        if ( null === $own ) {
            return new WP_Error( 'language_mismatch', ucfirst( $kind ) . " {$id} has no language. Set it with wp_i18n_set_language first." );
        }
        if ( $own !== $lang ) {
            return new WP_Error( 'language_mismatch', ucfirst( $kind ) . " {$id} is in \"{$own}\", not \"{$lang}\". Name it under its own language, or change that with wp_i18n_set_language first." );
        }
    }
    return null;
}

/**
 * The state after some objects change language or leave their groups. Who is left of a group stays linked, or is on its
 * own when only one is left.
 *
 * @param int[]             $moved     The objects whose place changes.
 * @param bool              $leave     Whether they leave their groups, or stay under their new language.
 * @param array<string,int> $join      The new group of some of them.
 * @return array{languages: array, groups: array}
 */
function cowboy_mcp_i18n_regroup( array $before, array $languages, array $moved, bool $leave = false, array $join = [] ): array {
    // Also frees one that carries a group without being in it.
    $groups = array_replace( $before['groups'], array_fill_keys( $moved, [] ) );
    foreach ( $before['groups'] as $owner => $group ) {
        if ( ! array_intersect( $group, $moved ) ) {
            continue;
        }
        $rest = [];
        foreach ( $leave ? array_diff( $group, $moved ) : $group as $lang => $id ) {
            $lang = in_array( $id, $moved, true ) ? $languages[ $id ] : $lang;
            if ( $languages[ $id ] === $lang ) { // Polylang drops one that is named under another language than its own.
                $rest[ $lang ] = $id;
            }
        }
        ksort( $rest );
        foreach ( $leave ? array_diff( $group, $moved ) : $group as $id ) {
            $groups[ $id ] = count( $rest ) > 1 && in_array( $id, $rest, true ) ? $rest : [];
        }
        if ( ! in_array( $owner, $group, true ) && ! in_array( $owner, $moved, true ) ) { // A duplicate stays attached.
            $groups[ $owner ] = count( $rest ) > 1 ? $rest : [];
        }
    }
    return [ 'languages' => $languages, 'groups' => array_replace( $groups, array_fill_keys( $join, $join ) ) ];
}

/* ================================================================
 *  What the agent is told
 * ================================================================ */

/** The answer of both tools, and the plan of their previews. Call it before anything is written. */
function cowboy_mcp_i18n_links_report( string $tool, array $args, array $plan ): array {
    [ 'kind' => $kind, 'before' => $before, 'after' => $after ] = $plan;
    $report = [ 'object_type' => $kind ];
    if ( 'wp_i18n_set_language' === $tool ) {
        $unchanged = array_filter( $args['ids'], static fn( $id ) => $before['languages'][ $id ] === $args['language'] );
        $report   += [
            'language'  => $args['language'],
            'changed'   => array_values( array_diff( $args['ids'], $unchanged ) ),
            'unchanged' => array_values( $unchanged ),
        ];
    }
    $report += [ 'before' => cowboy_mcp_i18n_show_links( $before ), 'after' => cowboy_mcp_i18n_show_links( $after ) ];
    $terms   = 'wp_i18n_set_language' === $tool && 'post' === $kind ? cowboy_mcp_i18n_terms_in_other_language( $args['ids'], $args['language'] ) : null;
    return $report + ( null === $terms ? [] : [ 'terms_in_other_language' => $terms ] )
        + [ 'next_steps' => cowboy_mcp_i18n_links_steps( $args, $plan, (bool) $terms ) ];
}

/** Languages by id, and each group once. An object on its own is a group of one. */
function cowboy_mcp_i18n_show_links( array $links ): array {
    $groups = [];
    foreach ( $links['groups'] as $id => $group ) {
        $lang  = $links['languages'][ $id ];
        $group = in_array( $id, $group, true ) ? $group : ( null === $lang ? [] : [ $lang => $id ] );
        if ( $group && ! in_array( $group, $groups, true ) ) {
            $groups[] = $group;
        }
    }
    return [ 'languages' => $links['languages'], 'groups' => $groups ];
}

/** The terms of these posts that are in another language than $lang. */
function cowboy_mcp_i18n_terms_in_other_language( array $ids, string $lang ): array {
    $found = [];
    foreach ( $ids as $id ) {
        foreach ( get_object_taxonomies( get_post_type( $id ) ) as $taxonomy ) {
            $terms = Cowboy_MCP_Polylang::translates( 'term', $taxonomy ) ? wp_get_object_terms( $id, $taxonomy, [ 'lang' => '' ] ) : [];
            foreach ( is_wp_error( $terms ) ? [] : $terms as $term ) {
                $own = Cowboy_MCP_Polylang::language( 'term', $term->term_id );
                if ( null !== $own && $own !== $lang ) {
                    $found[] = [ 'post' => $id, 'taxonomy' => $taxonomy, 'id' => $term->term_id, 'name' => $term->name, 'language' => $own ];
                }
            }
        }
    }
    return $found;
}

/** What follows from the change, in plain sentences. */
function cowboy_mcp_i18n_links_steps( array $args, array $plan, bool $other_terms ): array {
    [ 'kind' => $kind, 'ids' => $ids, 'before' => $before, 'after' => $after ] = $plan;
    $steps = array_merge( $plan['offline'], $plan['left_home'] );
    foreach ( $plan['strays'] as $id => $others ) {
        foreach ( $others as $other ) {
            $steps[] = "The translation group of {$kind} {$id} also named {$kind} {$other}, which is not attached to that group. " . ( in_array( $other, $after['groups'][ $id ], true ) ? 'This call links the two.' : 'That link worked one way at most, and is removed.' );
        }
    }
    foreach ( $plan['detached'] as $id => $other ) {
        $steps[] = "Until now, {$kind} {$id} was attached to the group of {$kind} {$other} without being named in it (a duplicate, probably). It is detached, and undo does not attach it again.";
    }
    $addresses = $saves = [];
    $new   = false;
    foreach ( $ids as $id ) {
        [ $was, $group, $lang ] = [ $before['groups'][ $id ], $after['groups'][ $id ], $after['languages'][ $id ] ];
        if ( $was === $group && $before['languages'][ $id ] === $lang ) {
            continue;
        }
        if ( $was && ! in_array( $id, $was, true ) && ( ! $group || in_array( $id, $group, true ) ) ) {
            $steps[] = "Until now, {$kind} {$id} was attached to the translations of {$kind} " . reset( $was ) . ' without being one of them (a duplicate, probably).';
        }
        $address = $before['languages'][ $id ] === $lang ? null : cowboy_mcp_i18n_old_address( $kind, $id, $lang );
        if ( $address ) {
            $addresses[] = "{$kind} {$id} (until now {$address})";
        }
        $new   = $new || array_diff( $group, $was, [ $id ] );
        $moves = array_diff( cowboy_mcp_i18n_moves( $kind, $id, $after ), cowboy_mcp_i18n_moves( $kind, $id ) );
        if ( $moves ) {
            $saves[] = "saving {$kind} {$id} moves " . implode( ', ', $moves );
        }
    }

    $join = $args['translations'] ?? [];
    $left = array_filter( $ids, static fn( $id ) => ! in_array( $id, $join, true ) && ! in_array( $id, $args['unlink'] ?? [], true ) && array_intersect( $before['groups'][ $id ], $join ) );
    if ( $left ) {
        $steps[] = "Not named in translations, so no longer linked with them: {$kind} " . implode( ", {$kind} ", $left ) . '.';
    }
    $waiting = 'post' === $kind ? cowboy_mcp_i18n_waiting( $after['groups'], $before['groups'] ) : [];
    if ( $waiting ) {
        $steps[] = cowboy_mcp_i18n_waiting_step( implode( ', ', array_map( static fn( $id ) => "post {$id}", $waiting ) ) . ( 1 === count( $waiting ) ? ' is' : ' are' ), array_keys( $waiting ) );
    }
    if ( $addresses ) {
        $steps[] = 'Polylang puts the language into the address, so these have a new one: ' . implode( ', ', $addresses ) . '. Links to the old address may stop working.';
    }
    if ( $other_terms ) {
        $steps[] = 'The terms in terms_in_other_language are still on the posts. The next save of such a post can make Polylang replace them with their translations, which it creates where there is none.';
    }
    $synced = 'post' === $kind && $new ? cowboy_mcp_i18n_synced() : [];
    if ( $synced ) {
        $steps[] = 'Polylang keeps these the same in all translations: ' . implode( ', ', $synced ) . '. The next save of one of the newly linked posts copies its own to its translations, published ones too, so check first that it has the right ones.';
    }
    if ( $saves ) {
        $steps[] = 'Polylang adjusts parents when something is saved. Saving these as they are (' . ( Cowboy_MCP_Drafts::active() ? '' : 'with a tool, or ' ) . 'in wp-admin) changes where content is: ' . implode( '; ', $saves ) . '.';
    }
    return $steps;
}

/**
 * Translations that are not published but take the place of a published post from now on, by language: Polylang looks up
 * a post that a page embeds by its ID in the language of that page, and does not ask for its status.
 *
 * @param array<int,array<string,int>> $after  Groups by post, as links() returns them.
 * @param array<int,array<string,int>> $before
 * @return array<string,int>
 */
function cowboy_mcp_i18n_waiting( array $after, array $before ): array {
    $waiting = [];
    foreach ( $after as $id => $group ) {
        foreach ( 'publish' === get_post_status( $id ) ? array_diff_assoc( $group, $before[ $id ] ?? [] ) : [] as $lang => $other ) {
            if ( $other !== $id && 'publish' !== get_post_status( $other ) ) {
                $waiting[ $lang ] = $other;
            }
        }
    }
    return $waiting;
}

function cowboy_mcp_i18n_waiting_step( string $until, array $languages ): string {
    return "Until {$until} published, places in " . implode( ', ', array_map( static fn( $lang ) => "\"{$lang}\"", $languages ) ) . ' that embed the original by its ID (a page that a theme or plugin shows inside another one, for example) can stay empty: Polylang already looks for the translation there.';
}

/** The address of something visitors can open, when it changes with the language; otherwise null. */
function cowboy_mcp_i18n_old_address( string $kind, int $id, string $lang ): ?string {
    if ( ! PLL()->options['force_lang'] || ! ( 'term' === $kind ? is_taxonomy_viewable( get_term( $id )->taxonomy ) : is_post_publicly_viewable( $id ) ) ) {
        return null;
    }
    $link = 'term' === $kind ? get_term_link( $id ) : get_permalink( $id );
    return is_string( $link ) && PLL()->links_model->switch_language_in_link( $link, PLL()->model->languages->get( $lang ) ) !== $link ? $link : null;
}

/* ================================================================
 *  The change
 * ================================================================ */

/** Handler of both tools. */
function cowboy_mcp_i18n_change_links( string $tool, array $args ): array|WP_Error {
    $ids = array_map( 'intval', array_merge( $args['ids'] ?? [], array_values( $args['translations'] ?? [] ), $args['unlink'] ?? [] ) );
    return cowboy_mcp_i18n_locked( $args['object_type'], $ids, static function () use ( $tool, $args ): array|WP_Error {
        $args = cowboy_mcp_i18n_drafts_gate( $tool, $args );
        $plan = is_wp_error( $args ) ? $args : cowboy_mcp_i18n_links_plan( $tool, $args );
        if ( is_wp_error( $plan ) ) {
            return $plan;
        }
        $report   = cowboy_mcp_i18n_links_report( $tool, $args, $plan );
        $detached = array_keys( $plan['detached'] );
        foreach ( $detached as $id ) {
            Cowboy_MCP_Polylang::leave( $plan['kind'], $id );
        }
        if ( $plan['after'] === $plan['before'] && ! $plan['strays'] ) {
            return $report;
        }
        // The detached ones are done, and not for the journal: undo would take away a group that shows only now.
        $rest          = static fn( array $of ) => array_diff_key( $of, $plan['detached'] );
        $ids           = array_values( array_diff( $plan['ids'], $detached ) );
        [ $was, $now ] = [ array_map( $rest, $plan['before'] ), array_map( $rest, $plan['after'] ) ];
        $detached      = array_merge( $detached, Cowboy_MCP_Polylang::free_duplicates( $plan['kind'], $ids ) );
        $saved         = cowboy_mcp_i18n_save_links( $plan['kind'], $now, $detached );
        if ( is_wp_error( $saved ) ) {
            return $saved;
        }
        Cowboy_MCP_Rollback::links_changed( $plan['kind'], $ids, $was, $now );
        return $report;
    } );
}

/**
 * Save languages and groups, for the tools and for undo. SEO plugins keep a post's address and are told of a new one.
 *
 * @param int[] $detached Duplicates detached for this save, for the error.
 */
function cowboy_mcp_i18n_save_links( string $kind, array $links, array $detached = [] ): bool|WP_Error {
    $ids     = array_keys( $links['languages'] );
    $before  = Cowboy_MCP_Polylang::links( $kind, $ids )['languages'];
    $saved   = Cowboy_MCP_Polylang::apply_links( $kind, $links['languages'], $links['groups'], $detached );
    $adapter = 'post' === $kind && true === $saved ? cowboy_mcp_i18n_seo_adapter() : null;
    foreach ( $adapter ? array_keys( array_diff_assoc( Cowboy_MCP_Polylang::links( $kind, $ids )['languages'], $before ) ) : [] as $id ) {
        ( $adapter['refresh'] )( $id );
    }
    return $saved;
}
