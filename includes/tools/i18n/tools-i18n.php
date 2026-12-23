<?php
/**
 * Multilingual tools (Polylang 3.7+).
 */

defined( 'ABSPATH' ) || exit;

if ( ! Cowboy_MCP_Tools::domain_available( __FILE__ ) ) {
    return [ 'tools' => [], 'handlers' => [] ];
}

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/create.php';
require_once __DIR__ . '/create-term.php';
require_once __DIR__ . '/create-data.php';
require_once __DIR__ . '/links.php';
require_once __DIR__ . '/strings.php';

$cowboy_mcp_i18n_ro = [
    'readOnlyHint'    => true,
    'destructiveHint' => false,
    'idempotentHint'  => true,
    'openWorldHint'   => false,
];
$cowboy_mcp_i18n_confirm = [ 'type' => 'boolean', 'description' => 'Posts only, while safe mode is on: true to go on although the home page or posts page of a language would stop working for visitors, for example because a post that is not published takes it over. The refusal says what visitors would see.' ];
$cowboy_mcp_i18n_links = [ 'readOnlyHint' => false ] + $cowboy_mcp_i18n_ro;

return [
    'tools'    => [
        Cowboy_MCP_Tools::tool(
            'wp_i18n_list_languages',
            '[Multilingual] The languages of this Polylang site (slug, locale, name, default, published content of the translated types), which post types and taxonomies are translated, and what Polylang keeps the same between translations. Call it before changing translated content: synced fields change on every translation when one is edited. Read-only.',
            [],
            [ 'title' => 'List Languages' ] + $cowboy_mcp_i18n_ro
        ),
        Cowboy_MCP_Tools::tool(
            'wp_i18n_get_translations',
            '[Multilingual] The language of a post, page or term and its translation group: for every language of the site the translation (id, title or name, status, view and edit links), or null when there is none. A translation in the trash has status "trash". Read-only.',
            [
                'object_type' => [ 'type' => 'string', 'description' => 'post (any post type, pages too) or term', 'enum' => [ 'post', 'term' ], 'required' => true ],
                'id'          => [ 'type' => 'integer', 'description' => 'Post ID or term ID', 'required' => true ],
            ],
            [ 'title' => 'Get Translations' ] + $cowboy_mcp_i18n_ro
        ),
        Cowboy_MCP_Tools::tool(
            'wp_i18n_untranslated',
            '[Multilingual] What still needs translating, per language: for posts and pages or for terms, the number missing and a page of them (id, title or name, language, link). Each translation group is listed once, by its default-language version when that one has the wanted status, else by its oldest version that does. translation_not_published counts published or private content whose translation is still a draft, pending or scheduled; such a translation is not missing. A missing item with `existing` has a translation that is in the trash or an unfinished auto-draft (its status says which): restore a trashed one instead of creating another. Synced patterns (wp_block) are listed because a translated page keeps showing the text of the original pattern until the pattern is translated and the page uses that version. Unsynced patterns are left out: their text is copied into a page. Content that has no language is counted apart in no_language and is not in the missing counts. without_default_language counts listed groups that lack a default-language version (ask for that language to see them). Items are ordered by id. Once you translate items they leave the list, so start again at offset 0 instead of moving on. Read-only.',
            [
                'object_type' => [ 'type' => 'string', 'description' => 'post (posts, pages and custom post types) or term', 'enum' => [ 'post', 'term' ], 'required' => true ],
                'post_type'   => [ 'type' => 'string', 'description' => 'Only this post type (default, also with "any": every translated one)' ],
                'taxonomy'    => [ 'type' => 'string', 'description' => 'Only this taxonomy, with object_type term (default, also with "any": every translated one)' ],
                'language'    => [ 'type' => 'string', 'description' => 'Language slug to report (default: every language except the default one)' ],
                'status'      => [ 'type' => 'string', 'description' => 'Posts only: the status of the content to translate (default publish)', 'enum' => [ 'publish', 'draft', 'pending', 'private', 'future', 'any' ] ],
                'limit'       => [ 'type' => 'integer', 'description' => 'Items per language (default 50)', 'minimum' => 1, 'maximum' => 500 ],
                'offset'      => [ 'type' => 'integer', 'description' => 'Items to skip per language (default 0)', 'minimum' => 0 ],
            ],
            [ 'title' => 'Untranslated Content' ] + $cowboy_mcp_i18n_ro
        ),
        Cowboy_MCP_Tools::tool(
            'wp_i18n_create_translation',
            '[Multilingual] Create the translation of a post, page or other translated content (object_type post), or of a category, tag or other translated term (object_type term), in the given language and linked to the source. The source and its other translations do not change. Undoable with wp_undo_change. '
            . 'Posts: the translation starts as a copy of the source. Carried over: publish date (a scheduled one too), page template, featured image, post format, password, custom fields (hidden ones only where Polylang or a plugin asks for it, the others are listed in hidden_fields_left_out), the layout of Elementor, Beaver Builder and SiteOrigin pages, SEO fields except the canonical URL and the cornerstone flag, and the categories and tags that have a translation in that language (the others are listed in untranslated_terms). Pass title, content, excerpt and seo to write the translated text at once; what you leave out is copied from the source, to be translated afterwards (see next_steps in the result). Create drafts and let the owner review them. While Polylang syncs the page parent, translate a parent page before its child pages. A dry run names in hidden_fields_to_check the hidden fields that may be left out. '
            . 'Terms: pass the translated name. The description is copied from the source when you leave it out, the slug is made from the name, and the parent is the translation of the source\'s parent. When that parent has no translation, translate it first, or pass parent. Term custom fields are copied only where Polylang or a plugin asks for it. No post gets the new term. A term has no draft state: it is on the site at once.',
            [
                'object_type'           => [ 'type' => 'string', 'description' => 'post (any post type, pages too) or term', 'enum' => [ 'post', 'term' ], 'required' => true ],
                'source_id'             => [ 'type' => 'integer', 'description' => 'ID of the post or term to translate', 'required' => true ],
                'language'              => [ 'type' => 'string', 'description' => 'Slug of the language to translate into, from wp_i18n_list_languages', 'required' => true ],
                'slug'                  => [ 'type' => 'string', 'description' => 'URL slug (default: made from the title when a post is published, from the name for a term)' ],
                'title'                 => [ 'type' => 'string', 'description' => 'Posts only: translated title' ],
                'content'               => [ 'type' => 'string', 'description' => 'Posts only: translated content (block markup or HTML)' ],
                'excerpt'               => [ 'type' => 'string', 'description' => 'Posts only: translated excerpt' ],
                'seo'                   => [ 'type' => 'object', 'description' => 'Posts only: translated SEO title and description, when a supported SEO plugin is active', 'properties' => [ 'title' => [ 'type' => 'string' ], 'description' => [ 'type' => 'string' ] ] ],
                'status'                => [ 'type' => 'string', 'description' => 'Posts only. Default draft. publish needs a published source and a connection with full access, and confirm: true while safe mode is on.', 'enum' => [ 'draft', 'pending', 'publish' ] ],
                'allow_unfiltered_html' => [ 'type' => 'boolean', 'description' => 'Posts only: allow script-capable markup in content (default false)' ],
                'confirm'               => [ 'type' => 'boolean', 'description' => 'Posts only, while safe mode is on: true to put the translation live with status publish, or to let an unpublished one take over the home page or posts page of its language' ],
                'name'                  => [ 'type' => 'string', 'description' => 'Terms only, and required for them: translated name' ],
                'description'           => [ 'type' => 'string', 'description' => 'Terms only: translated description, stored as plain text' ],
                'parent'                => [ 'type' => 'integer', 'description' => 'Terms only: a parent term in the target language, 0 for none (default: the translation of the source\'s parent)' ],
            ],
            [
                'title'           => 'Create Translation',
                'readOnlyHint'    => false,
                'destructiveHint' => false,
                'idempotentHint'  => false,
                'openWorldHint'   => false,
            ]
        ),
        Cowboy_MCP_Tools::tool(
            'wp_i18n_set_language',
            '[Multilingual] Set the language of existing posts, pages or terms: for content that has none or the wrong one. Only the language changes: content, categories, parent and links to translations stay as they are. The categories and tags of a post that are still in another language are listed in terms_in_other_language. Refused when one of its translations is in that language already: unlink one of them first with wp_i18n_link_translations. The default category and its translations cannot move to another language, only the default category itself to the default language of the site. One bad ID refuses the whole call. The result shows languages and translation groups before and after, and what follows from the change in next_steps (a new address, for example). Undoable with wp_undo_change.',
            [
                'object_type' => [ 'type' => 'string', 'description' => 'post (any post type, pages too) or term', 'enum' => [ 'post', 'term' ], 'required' => true ],
                'ids'         => [ 'type' => 'array', 'description' => 'Post IDs or term IDs, at most 50. Terms: all of one taxonomy.', 'items' => [ 'type' => 'integer' ], 'minItems' => 1, 'maxItems' => 50, 'required' => true ],
                'language'    => [ 'type' => 'string', 'description' => 'Language slug, from wp_i18n_list_languages', 'required' => true ],
                'confirm'     => $cowboy_mcp_i18n_confirm,
            ],
            [ 'title' => 'Set Language' ] + $cowboy_mcp_i18n_links
        ),
        Cowboy_MCP_Tools::tool(
            'wp_i18n_link_translations',
            '[Multilingual] Link existing posts, pages or terms as translations of each other, or take some out of their translation group. Nothing is copied and no content changes. translations is the complete new group: name every version that belongs together, also those that are linked already. Members of their old groups that you leave out stay linked with each other, but no longer with these. Each ID must already be in the language it is named under (see wp_i18n_set_language), and all must be of one post type or taxonomy. unlink takes IDs out of their group; the rest of the group stays linked. The result shows every group before and after, and in next_steps what the next save of a linked post or term would copy or move. Undoable with wp_undo_change.',
            [
                'object_type'  => [ 'type' => 'string', 'description' => 'post (any post type, pages too) or term', 'enum' => [ 'post', 'term' ], 'required' => true ],
                'translations' => [ 'type' => 'object', 'description' => 'Language slug => ID, at least two, for example {"en": 12, "de": 34}', 'additionalProperties' => [ 'type' => 'integer' ] ],
                'unlink'       => [ 'type' => 'array', 'description' => 'IDs to take out of their translation group, at most 50. Terms: all of one taxonomy.', 'items' => [ 'type' => 'integer' ], 'minItems' => 1, 'maxItems' => 50 ],
                'confirm'      => $cowboy_mcp_i18n_confirm,
            ],
            [ 'title' => 'Link Translations' ] + $cowboy_mcp_i18n_links
        ),
        Cowboy_MCP_Tools::tool(
            'wp_i18n_list_strings',
            '[Multilingual] The short site texts Polylang can translate that are not posts or terms: site title, tagline, date and time format, titles and texts of classic widgets, and texts in the settings of some plugins. Per text its name, its group, the text itself and the translation in every language, null where there is none. A translation that equals the text counts as translated. Texts registered by themes and plugins in their code are not listed here: the owner translates them in wp-admin under Languages > Translations. Read-only.',
            [
                'search'          => [ 'type' => 'string', 'description' => 'Only texts whose name, text or translation contains this' ],
                'group'           => [ 'type' => 'string', 'description' => 'Only this group, for example WordPress or Widget' ],
                'untranslated_in' => [ 'type' => 'string', 'description' => 'Only texts without a translation in this language (slug, from wp_i18n_list_languages)' ],
                'limit'           => [ 'type' => 'integer', 'description' => 'Texts to return (default 100)', 'minimum' => 1, 'maximum' => 500 ],
                'offset'          => [ 'type' => 'integer', 'description' => 'Texts to skip (default 0)', 'minimum' => 0 ],
            ],
            [ 'title' => 'List Site Texts' ] + $cowboy_mcp_i18n_ro
        ),
        Cowboy_MCP_Tools::tool(
            'wp_i18n_update_strings',
            '[Multilingual] Translate short site texts (site title, tagline, widget titles and texts, see wp_i18n_list_strings) into one language. Visitors see the translations at once. The texts themselves and other languages do not change. Name each text by name, or by string when several share a name. An empty translation clears it, and visitors see the original text again. One text that cannot be saved refuses the whole call. Texts registered by themes and plugins in their code cannot be changed here: the owner translates them in wp-admin under Languages > Translations. The result shows every translation before and after. Undoable with wp_undo_change.',
            [
                'language'              => [ 'type' => 'string', 'description' => 'Language slug, from wp_i18n_list_languages', 'required' => true ],
                'strings'               => [
                    'type'        => 'array',
                    'description' => 'The translations, at most 100, for example [{"name": "blogname", "translation": "Schuhladen"}]',
                    'items'       => [
                        'type'       => 'object',
                        'properties' => [
                            'name'        => [ 'type' => 'string', 'description' => 'Name of the text, when only one text has it' ],
                            'string'      => [ 'type' => 'string', 'description' => 'The text itself, exactly as listed' ],
                            'translation' => [ 'type' => 'string', 'description' => 'The translation, "" to clear it' ],
                        ],
                        'required'   => [ 'translation' ],
                    ],
                    'minItems'    => 1,
                    'maxItems'    => COWBOY_MCP_I18N_MAX_STRINGS,
                    'required'    => true,
                ],
                'allow_unfiltered_html' => [ 'type' => 'boolean', 'description' => 'Allow script-capable markup in translations (default false)' ],
            ],
            [ 'title' => 'Translate Site Texts' ] + $cowboy_mcp_i18n_links
        ),
    ],

    'handlers' => [
        'wp_i18n_list_languages' => static function (): array {
            if ( ! cowboy_mcp_i18n_languages() ) {
                return [ 'languages' => [], 'default_language' => null, 'note' => COWBOY_MCP_I18N_NO_LANGUAGES ];
            }
            $types     = Cowboy_MCP_Privacy::listable_post_types( cowboy_mcp_i18n_types( 'post' ) );
            $languages = [];
            foreach ( PLL()->model->languages->get_list() as $language ) {
                $languages[] = [
                    'slug'            => $language->slug,
                    'locale'          => $language->locale,
                    'name'            => $language->name,
                    'default'         => (bool) $language->is_default,
                    'rtl'             => (bool) $language->is_rtl,
                    'flag_url'        => $language->get_display_flag_url(),
                    'published_count' => (int) pll_count_posts( $language->slug, [ 'post_type' => $types ] ),
                ];
            }
            $synced = cowboy_mcp_i18n_synced();
            return [
                'languages'                   => $languages,
                'default_language'            => (string) pll_default_language(),
                'translated_post_types'       => $types,
                'translated_taxonomies'       => cowboy_mcp_i18n_types( 'term' ),
                'synced_between_translations' => $synced,
                'sync_note'                   => ( $synced ? 'Editing one translation copies these to the others.' : 'No sync option is on in Polylang.' )
                    . ' Fields that other plugins mark to be copied (some SEO fields, for example) are still copied to the translations.',
            ];
        },

        'wp_i18n_get_translations' => static function ( array $args ): array|WP_Error {
            $error = cowboy_mcp_i18n_kind_error( $args['object_type'] );
            if ( $error ) {
                return $error;
            }
            $object = cowboy_mcp_i18n_resolve( $args['object_type'], $args['id'] );
            if ( is_wp_error( $object ) ) {
                return $object;
            }
            [ 'id' => $id, 'kind' => $kind, 'type' => $type, 'lang' => $lang ] = $object;
            $group  = cowboy_mcp_i18n_describe_group( $kind, $id );
            $result = [ 'object_type' => $kind, 'id' => $id, 'type' => $type ]
                + ( 'term' === $kind ? [ 'name' => get_term( $id )->name ] : [ 'title' => get_post( $id )->post_title ] )
                + [ 'language' => $lang, 'translations' => $group ?: (object) [] ];
            if ( ! $group ) {
                $result['note'] = COWBOY_MCP_I18N_NO_LANGUAGES;
            } elseif ( null === $lang ) {
                $result['note'] = 'It has no language, so it cannot have translations. Set one with wp_i18n_set_language.';
            }
            return $result;
        },

        'wp_i18n_untranslated' => static function ( array $args ): array|WP_Error {
            $kind  = $args['object_type'];
            $error = cowboy_mcp_i18n_kind_error( $kind );
            if ( $error ) {
                return $error;
            }
            $all = cowboy_mcp_i18n_languages();
            if ( ! $all ) {
                return [ 'object_type' => $kind, 'languages' => (object) [], 'note' => COWBOY_MCP_I18N_NO_LANGUAGES ];
            }

            [ $type_arg, $other_arg ] = 'term' === $kind ? [ 'taxonomy', 'post_type' ] : [ 'post_type', 'taxonomy' ];
            if ( isset( $args[ $other_arg ] ) ) {
                return new WP_Error( 'invalid_params', "{$other_arg} does not apply to object_type {$kind}; use {$type_arg}." );
            }
            if ( isset( $args[ $type_arg ] ) && 'any' !== $args[ $type_arg ] ) {
                $type  = is_string( $args[ $type_arg ] ) ? sanitize_key( $args[ $type_arg ] ) : '';
                $error = cowboy_mcp_i18n_type_error( $kind, $type );
                if ( $error ) {
                    return $error;
                }
                $types = [ $type ];
            } else {
                $types = cowboy_mcp_i18n_types( $kind );
                if ( 'post' === $kind ) {
                    $types = Cowboy_MCP_Privacy::listable_post_types( $types );
                }
            }

            $default = (string) pll_default_language();
            if ( isset( $args['language'] ) ) {
                $error = cowboy_mcp_i18n_language_error( $args['language'] );
                if ( $error ) {
                    return $error;
                }
                $targets = [ $args['language'] ];
            } else {
                $targets = array_values( array_diff( $all, [ $default ] ) );
            }

            $status   = 'post' === $kind ? ( $args['status'] ?? 'publish' ) : null;
            $allowed  = [ 'publish', 'draft', 'pending', 'private', 'future' ];
            $statuses = 'any' === $status ? $allowed : ( in_array( $status, $allowed, true ) ? [ $status ] : [] );
            if ( 'post' === $kind && ! $statuses ) {
                return new WP_Error( 'invalid_params', 'status must be publish, draft, pending, private, future or any.' );
            }

            $limit  = min( max( (int) ( $args['limit'] ?? 50 ), 1 ), 500 );
            $offset = max( (int) ( $args['offset'] ?? 0 ), 0 );
            $found  = $types
                ? cowboy_mcp_i18n_find_untranslated( $kind, $types, $targets, $statuses, $limit, $offset )
                : [ 'languages' => (object) [], 'note' => 'Nothing of this kind is translated on this site.' ];
            if ( ! $targets ) {
                $found['languages'] = (object) [];
                $found['note']      = 'This site has only its default language, so nothing is missing a translation.';
            }
            return [ 'object_type' => $kind, 'types' => $types ]
                + ( null === $status ? [] : [ 'status' => $status ] )
                + [ 'default_language' => $default, 'limit' => $limit, 'offset' => $offset ]
                + $found;
        },

        'wp_i18n_create_translation' => 'cowboy_mcp_i18n_create',

        'wp_i18n_set_language' => static fn( array $args ) => cowboy_mcp_i18n_change_links( 'wp_i18n_set_language', $args ),

        'wp_i18n_link_translations' => static fn( array $args ) => cowboy_mcp_i18n_change_links( 'wp_i18n_link_translations', $args ),

        'wp_i18n_list_strings' => 'cowboy_mcp_i18n_list_strings',

        'wp_i18n_update_strings' => 'cowboy_mcp_i18n_update_strings',
    ],
];
