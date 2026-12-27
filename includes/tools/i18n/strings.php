<?php
/**
 * wp_i18n_list_strings and wp_i18n_update_strings: the short texts of the site that are no posts or terms (site title,
 * widget titles, texts in the settings of some plugins), as Polylang's own Translations screen has them.
 */

defined( 'ABSPATH' ) || exit;

const COWBOY_MCP_I18N_MAX_STRINGS = 100;

/* ================================================================
 *  Which texts there are
 * ================================================================ */

/**
 * The texts Polylang lists outside wp-admin, without those Cowboy keeps from agents.
 *
 * @return array{strings: array<string,array{name: string, group: string, string: string}>, left_out: int}|WP_Error By md5 of the text.
 */
function cowboy_mcp_i18n_strings(): array|WP_Error {
    if ( ! class_exists( 'PLL_Admin_Strings' ) || ! class_exists( 'PLL_MO' ) ) {
        return new WP_Error( 'strings_unavailable', 'This version of Polylang does not offer its list of site texts here. Translate them in wp-admin under Languages > Translations.' );
    }
    $hidden = cowboy_mcp_i18n_hidden_strings();
    if ( is_wp_error( $hidden ) ) {
        return $hidden;
    }
    $strings  = [];
    $left_out = 0;
    foreach ( PLL_Admin_Strings::get_strings() as $key => $entry ) {
        $text = (string) $entry['string'];
        if ( isset( $hidden[ md5( $text ) ] ) || cowboy_mcp_i18n_holds_secret( $text ) ) {
            ++$left_out;
            continue;
        }
        $strings[ $key ] = [ 'name' => (string) $entry['name'], 'group' => (string) $entry['context'], 'string' => $text ];
    }
    return [ 'strings' => $strings, 'left_out' => $left_out ];
}

/**
 * A plugin's wpml-config.xml can make Polylang list the value of any option, and a translation then replaces that value
 * for visitors. So neither listed nor translated is what the option tools do not show: the values of sensitive options,
 * protected ones included, and secrets inside other options. By text, as Polylang stores translations, and only what
 * Polylang translates in the option: the same text elsewhere, like the site title, stays.
 *
 * @return array<string,true>|WP_Error By md5 of the text.
 */
function cowboy_mcp_i18n_hidden_strings(): array|WP_Error {
    $hidden  = [];
    $entries = PLL_Admin_Strings::get_strings();
    $loaded  = $GLOBALS['l10n']['pll_string'] ?? null;
    unset( $GLOBALS['l10n']['pll_string'] ); // With it Polylang answers with translated values.
    try {
        foreach ( array_keys( $GLOBALS['wp_filter'] ) as $hook ) {
            $option      = str_starts_with( (string) $hook, 'option_' ) ? substr( $hook, strlen( 'option_' ) ) : '';
            $translators = '' === $option ? [] : Cowboy_MCP_Polylang::option_translators( $option );
            if ( ! $translators ) {
                continue;
            }
            // Polylang listed the value as it was when the request began. A filter added since may have changed it.
            $values    = [ get_option( $option ) ];
            $values[]  = maybe_unserialize( wp_load_alloptions()[ $option ] ?? wp_cache_get( $option, 'options' ) );
            $sensitive = Cowboy_MCP_Security::is_sensitive_option( $option );
            $changed   = null !== Cowboy_MCP_Rollback::$batch_id && did_action( "update_option_{$option}" );
            foreach ( $translators as $translator ) {
                // Which keys it translates and which texts it listed are private. Unknown keys count as the whole option.
                [ $keys, $listed ] = ( fn() => [ $this->keys ?? true, $this->hashes ?? [] ] )->call( $translator );
                $now               = [];
                $outdated          = false;
                foreach ( $values as $i => $value ) {
                    $shown = $sensitive ? null : Cowboy_MCP_Security::redact_option_value( $value );
                    foreach ( cowboy_mcp_i18n_option_texts( $value, $shown, $keys, $option ) as [ $name, $text, $secret ] ) {
                        $now[ "{$text}|{$name}" ] = true;
                        if ( $secret ) {
                            $hidden[ md5( $text ) ] = true;
                        } elseif ( 0 === $i && $text && ! isset( $entries[ md5( $text ) ] ) ) { // New: Polylang has not listed it.
                            $outdated = $changed;
                        }
                    }
                }
                foreach ( $changed || $sensitive ? $entries : [] as $entry ) {
                    $text = "{$entry['string']}|{$entry['name']}";
                    if ( ! in_array( md5( "{$text}|{$entry['context']}" ), $listed, true ) ) {
                        continue;
                    }
                    if ( $sensitive ) { // Whatever became of the option since.
                        $hidden[ md5( (string) $entry['string'] ) ] = true;
                    }
                    $outdated = $outdated || ! isset( $now[ $text ] );
                }
                if ( $outdated && ! $sensitive ) {
                    return new WP_Error( 'strings_outdated', "The option \"{$option}\" has changed while this batch was running, and Polylang lists its new text only from the next request on. Call this tool after the batch, not in the same batch." );
                }
            }
        }
    } finally {
        if ( null !== $loaded ) {
            $GLOBALS['l10n']['pll_string'] = $loaded;
        }
    }
    return $hidden;
}

/**
 * The texts of an option that Polylang translates, by the rules of PLL_Translate_Option: only the keys it was given, `*`
 * in a key stands for anything, and without keys everything below.
 *
 * @param mixed $shown The value as the option tools show it, null when they show nothing.
 * @param mixed $keys  Nested keys, or anything else for all.
 * @return array[] [ name, text, whether it is hidden ] each.
 */
function cowboy_mcp_i18n_option_texts( mixed $value, mixed $shown, mixed $keys, string $name ): array {
    if ( ! is_array( $value ) && ! is_object( $value ) ) {
        return is_scalar( $value ) ? [ [ $name, (string) $value, null === $shown || str_contains( (string) $shown, '[REDACTED]' ) ] ] : [];
    }
    $value   = (array) $value;
    $matcher = new PLL_Format_Util();
    $texts   = [];
    foreach ( is_array( $keys ) && $keys ? $keys : array_fill_keys( array_keys( $value ), $keys ) as $key => $below ) {
        $found = isset( $value[ $key ] ) ? [ $key ] : array_filter( array_keys( $value ), static fn( $any ) => $matcher->matches( (string) $any, (string) $key ) );
        foreach ( $found as $any ) {
            array_push( $texts, ...cowboy_mcp_i18n_option_texts( $value[ $any ], is_array( $shown ) ? $shown[ $any ] ?? null : null, $below, (string) $any ) );
        }
    }
    return $texts;
}

/** Whether a text holds a token, a key or an address with a password in it. */
function cowboy_mcp_i18n_holds_secret( string $text ): bool {
    return str_contains( (string) Cowboy_MCP_Security::redact_option_value( $text ), '[REDACTED]' );
}

/** A text or translation as agents see it. */
function cowboy_mcp_i18n_shown( string $text ): string {
    return cowboy_mcp_i18n_holds_secret( $text ) ? '[REDACTED]' : Cowboy_MCP_Privacy::mask_strings( $text );
}

/* ================================================================
 *  wp_i18n_list_strings
 * ================================================================ */

/** Handler of wp_i18n_list_strings. */
function cowboy_mcp_i18n_list_strings( array $args ): array|WP_Error {
    if ( ! cowboy_mcp_i18n_languages() ) {
        return [ 'strings' => [], 'note' => COWBOY_MCP_I18N_NO_LANGUAGES ];
    }
    $error = Cowboy_MCP_Tools::string_args_error( $args, [ 'search', 'group' ] );
    $open  = $args['untranslated_in'] ?? null;
    $error = $error ?: ( null === $open ? null : cowboy_mcp_i18n_language_error( $open ) );
    $all   = $error ?: cowboy_mcp_i18n_strings();
    if ( is_wp_error( $all ) ) {
        return $all;
    }
    $groups = array_values( array_unique( array_column( $all['strings'], 'group' ) ) );
    sort( $groups );
    $group = (string) ( $args['group'] ?? '' );
    if ( '' !== $group && ! in_array( $group, $groups, true ) ) {
        return new WP_Error( 'invalid_params', 'No texts are listed in that group. The groups are: ' . implode( ', ', $groups ) . '.' );
    }
    $translations = [];
    foreach ( cowboy_mcp_i18n_languages() as $slug ) {
        $translations[ $slug ] = Cowboy_MCP_Polylang::strings_mo( Cowboy_MCP_Polylang::stored_strings( $slug )['stored'] ?? null );
    }
    $search = (string) ( $args['search'] ?? '' );
    $found  = [];
    foreach ( $all['strings'] as $entry ) {
        $item = [ 'name' => $entry['name'], 'group' => $entry['group'], 'string' => cowboy_mcp_i18n_shown( $entry['string'] ), 'translations' => [] ];
        foreach ( $translations as $slug => $mo ) {
            $text                          = $mo->translate_if_any( $entry['string'] );
            $item['translations'][ $slug ] = '' === $text ? null : cowboy_mcp_i18n_shown( $text );
        }
        $texts = array_filter( [ $item['name'], $item['string'], ...array_values( $item['translations'] ) ], static fn( $text ) => '' === $search || ( null !== $text && false !== mb_stripos( $text, $search ) ) );
        if ( $texts && ( '' === $group || $group === $item['group'] ) && ( null === $open || null === $item['translations'][ $open ] ) ) {
            $found[] = $item;
        }
    }
    $limit  = min( max( (int) ( $args['limit'] ?? 100 ), 1 ), 500 );
    $offset = max( (int) ( $args['offset'] ?? 0 ), 0 );
    return [
        'strings'  => array_slice( $found, $offset, $limit ),
        'total'    => count( $found ),
        'limit'    => $limit,
        'offset'   => $offset,
        'has_more' => $offset + $limit < count( $found ),
        'groups'   => $groups,
    ] + ( $all['left_out'] ? [ 'left_out' => [ 'count' => $all['left_out'], 'note' => 'Values of settings that Cowboy MCP protects or keeps hidden (passwords, keys, core settings). They can only be translated in wp-admin under Languages > Translations.' ] ] : [] );
}

/* ================================================================
 *  wp_i18n_update_strings
 * ================================================================ */

/** PRE_DISPATCH check of wp_i18n_update_strings. */
function cowboy_mcp_i18n_check_strings( array $args ): array|WP_Error {
    $plan = cowboy_mcp_i18n_strings_plan( $args );
    return is_wp_error( $plan ) ? $plan : $args;
}

/**
 * What a call would store, or why it is refused.
 *
 * @return array{state: array, mo: PLL_MO, items: array[]}|WP_Error The language as it is stored now, everything it would
 *         hold, and per text its entry, the translation `before`, `after` and as `given` ('' for none).
 */
function cowboy_mcp_i18n_strings_plan( array $args ): array|WP_Error {
    $error = cowboy_mcp_i18n_language_error( $args['language'] );
    if ( $error ) {
        return $error;
    }
    $strings = $args['strings'];
    if ( ! is_array( $strings ) || ! $strings || count( $strings ) > COWBOY_MCP_I18N_MAX_STRINGS ) {
        return new WP_Error( 'invalid_params', 'strings must be a list of at least one and at most ' . COWBOY_MCP_I18N_MAX_STRINGS . ' objects like {"name": "blogname", "translation": "..."}.' );
    }
    $all = cowboy_mcp_i18n_strings();
    if ( is_wp_error( $all ) ) {
        return $all;
    }
    $state = Cowboy_MCP_Polylang::stored_strings( $args['language'] );
    $mo    = Cowboy_MCP_Polylang::strings_mo( $state['stored'] );
    $items = [];
    foreach ( array_values( $strings ) as $i => $wanted ) {
        $key = cowboy_mcp_i18n_find_string( $wanted, $all['strings'] );
        if ( is_wp_error( $key ) ) {
            return new WP_Error( $key->get_error_code(), "strings[{$i}]: " . $key->get_error_message() . ' Nothing was changed.' );
        }
        if ( isset( $items[ $key ] ) ) {
            return new WP_Error( 'duplicate_string', "strings[{$i}] names the same text as an earlier one. Nothing was changed." );
        }
        $entry  = $all['strings'][ $key ];
        $given  = trim( (string) $wanted['translation'] );
        $before = $mo->translate_if_any( $entry['string'] );
        if ( empty( $args['allow_unfiltered_html'] ) && $given !== $before && Cowboy_MCP_Security::value_risk( $given, $entry['name'] ) ) {
            return new WP_Error( 'unfiltered_html_blocked', "strings[{$i}]: the translation holds markup that can run script (a script, iframe, embed, svg, form or style element, an event handler or a script URL). Nothing was changed. Pass allow_unfiltered_html: true to permit it." );
        }
        $items[ $key ] = $entry + [ 'before' => $before, 'given' => $given ];
    }
    foreach ( cowboy_mcp_i18n_sanitize_strings( $items ) as $key => $text ) {
        $mo->add_entry( $mo->make_entry( $items[ $key ]['string'], $text ) );
        $items[ $key ]['after'] = $mo->translate_if_any( $items[ $key ]['string'] );
    }
    return [ 'state' => $state, 'mo' => $mo, 'items' => array_values( $items ) ];
}

/** The key of the one listed text that an item of `strings` names. */
function cowboy_mcp_i18n_find_string( mixed $wanted, array $strings ): string|WP_Error {
    if ( ! is_array( $wanted ) ) {
        return new WP_Error( 'invalid_params', 'must be an object with name or string, and translation.' );
    }
    $unknown = array_diff( array_keys( $wanted ), [ 'name', 'string', 'translation' ] );
    if ( $unknown ) {
        return new WP_Error( 'invalid_params', 'unknown key ' . implode( ', ', $unknown ) . '. Use name or string, and translation.' );
    }
    $is_text = static fn( mixed $value ) => is_string( $value ) || is_int( $value ) || is_float( $value );
    foreach ( $wanted as $key => $value ) {
        if ( ! $is_text( $value ) ) {
            return new WP_Error( 'invalid_params', "{$key} must be text." . ( 'translation' === $key ? ' Use "" to clear a translation.' : '' ) );
        }
    }
    if ( ! isset( $wanted['translation'] ) ) {
        return new WP_Error( 'invalid_params', 'translation is missing. Use "" to clear a translation.' );
    }
    if ( ! isset( $wanted['name'] ) && ! isset( $wanted['string'] ) ) {
        return new WP_Error( 'invalid_params', 'name or string is missing: which text is it?' );
    }
    $lines = static fn( string $text ) => str_replace( [ "\r\n", "\r" ], "\n", $text ); // Polylang does not tell them apart either.
    $found = array_filter( $strings, static function ( array $entry ) use ( $wanted, $lines ): bool {
        return ( ! isset( $wanted['name'] ) || $entry['name'] === (string) $wanted['name'] )
            && ( ! isset( $wanted['string'] ) || in_array( $lines( (string) $wanted['string'] ), [ $lines( $entry['string'] ), $lines( cowboy_mcp_i18n_shown( $entry['string'] ) ) ], true ) );
    } );
    if ( ! $found && isset( $wanted['string'] ) ) { // WordPress stores the & of a site title as &amp;, and an agent writes either.
        $plain = static fn( string $text ) => html_entity_decode( $lines( $text ), ENT_QUOTES );
        $found = array_filter( $strings, static fn( array $entry ) => ( ! isset( $wanted['name'] ) || $entry['name'] === (string) $wanted['name'] ) && $plain( $entry['string'] ) === $plain( (string) $wanted['string'] ) );
    }
    if ( ! $found ) {
        return new WP_Error( 'unknown_string', 'no such text is listed. Take name or string exactly as wp_i18n_list_strings gives them. Texts of themes and plugins, and values of settings that Cowboy MCP protects or keeps hidden, are translated in wp-admin under Languages > Translations.' );
    }
    if ( count( $found ) > 1 ) {
        $texts = array_map( static fn( array $entry ) => '"' . Cowboy_MCP_Polylang::short_text( cowboy_mcp_i18n_shown( $entry['string'] ), 80 ) . '"', array_values( $found ) );
        $more  = count( $texts ) - 20;
        return new WP_Error( 'ambiguous_string', 'several texts match: ' . implode( ', ', array_slice( $texts, 0, 20 ) ) . ( $more > 0 ? " and {$more} more" : '' ) . '. Say which one with string, the text itself.' );
    }
    return (string) array_key_first( $found );
}

/**
 * The translations as Polylang's screen would store them. Polylang hooks its own cleaning only on that screen. It goes
 * first there, before what the options and other plugins hook.
 *
 * @return string[] By the keys of $items.
 */
function cowboy_mcp_i18n_sanitize_strings( array $items ): array {
    $own = [ 'PLL_Admin_Strings', 'sanitize_string_translation' ];
    $add = false === has_filter( 'pll_sanitize_string_translation', $own );
    if ( $add ) {
        add_filter( 'pll_sanitize_string_translation', $own, 9, 5 );
    }
    try {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Polylang's filter.
        return array_map( static fn( array $item ) => (string) apply_filters( 'pll_sanitize_string_translation', $item['given'], $item['name'], $item['group'], $item['string'], $item['before'] ), $items );
    } finally {
        if ( $add ) {
            remove_filter( 'pll_sanitize_string_translation', $own, 9 );
        }
    }
}

/** What a call changes, or has changed, as the agent sees it. */
function cowboy_mcp_i18n_strings_report( array $args, array $items ): array {
    $text = static fn( string $text ) => '' === $text ? null : cowboy_mcp_i18n_shown( $text );
    return [
        'language' => $args['language'],
        'strings'  => array_map( static fn( array $item ) => [
            'name'   => $item['name'],
            'group'  => $item['group'],
            'string' => cowboy_mcp_i18n_shown( $item['string'] ),
            'before' => $text( $item['before'] ),
            'after'  => $text( $item['after'] ),
        ] + ( $item['after'] === $item['given'] ? [] : [ 'note' => 'Cleaned on saving, as WordPress does with this kind of text: after is what is stored.' ] ), $items ),
    ];
}

/** Handler of wp_i18n_update_strings. */
function cowboy_mcp_i18n_update_strings( array $args ): array|WP_Error {
    return cowboy_mcp_i18n_strings_locked( static function () use ( $args ): array|WP_Error {
        $plan = cowboy_mcp_i18n_strings_plan( $args );
        if ( is_wp_error( $plan ) ) {
            return $plan;
        }
        $report  = cowboy_mcp_i18n_strings_report( $args, $plan['items'] );
        $changed = array_filter( $plan['items'], static fn( array $item ) => $item['after'] !== $item['before'] );
        if ( ! $changed ) {
            return $report;
        }
        $now = Cowboy_MCP_Polylang::save_strings( $args['language'], $plan['mo'] );
        if ( $now === $plan['state'] ) {
            return new WP_Error( 'save_failed', 'WordPress could not store the translations. Nothing was changed.' );
        }
        Cowboy_MCP_Rollback::strings_changed( $args['language'], array_column( $changed, 'string' ), $plan['state'], $now );
        return $report + array_filter( [ 'warning' => Cowboy_MCP_Polylang::$strings_warning ] );
    } );
}

/** Run $fn while no other request of ours changes site texts: each one rewrites all of a language. */
function cowboy_mcp_i18n_strings_locked( callable $fn ): mixed {
    return cowboy_mcp_i18n_locked( 'term', [], $fn, 'language' );
}

/** An agent may not force an undo over translations it cannot see. */
function cowboy_mcp_i18n_strings_force_error( string $language, array $before ): ?WP_Error {
    $hidden = cowboy_mcp_i18n_hidden_strings();
    if ( is_wp_error( $hidden ) ) {
        return $hidden;
    }
    $texts = static function ( ?array $state ) use ( $hidden ): array {
        $entries = Cowboy_MCP_Polylang::strings_mo( $state['stored'] ?? null )->entries;
        $kept    = array_filter( $entries, static fn( $entry ) => isset( $hidden[ md5( $entry->singular ) ] ) || cowboy_mcp_i18n_holds_secret( $entry->singular ) );
        $kept    = array_map( static fn( $entry ) => $entry->translations, $kept );
        ksort( $kept );
        return $kept;
    };
    return $texts( $before ) === $texts( Cowboy_MCP_Polylang::stored_strings( $language ) ) ? null
        : new WP_Error( 'protected_option', 'Since this change someone translated values of settings that Cowboy MCP protects or keeps hidden, and a forced undo would take that back. It can be undone from Settings > Cowboy MCP > Activity.' );
}
