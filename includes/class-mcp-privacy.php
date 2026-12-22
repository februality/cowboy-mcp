<?php
/**
 * Cowboy MCP – "Mask personal details".
 *
 * One owner switch in wp-admin (cowboy_mcp_settings['mask_personal_data'], off by default, a
 * missing key reads as off) and the one helper the form-entry and email-log tools pass their
 * output through. Only output is masked: searches still run on stored values.
 */

defined( 'ABSPATH' ) || exit;

class Cowboy_MCP_Privacy {

    const HIDDEN = '[hidden]';

    /** Kinds shown as [hidden] whatever their shape. */
    private const HIDDEN_KINDS = [ 'address', 'ip', 'user_agent', 'location', 'hidden' ];

    /** A file keeps these keys; any other (url, path, ...) is hidden. */
    private const FILE_KEEP = [ 'field', 'name', 'type' ];

    /**
     * A run of digits and the characters phones are written with (tabs, any Unicode space,
     * dots, ASCII and Unicode dashes U+2010-2015, slashes, brackets, +, and :), from the first digit (or a
     * leading + / bracket) to the last digit. One flat character-class repeat, so a
     * 10,000-character run never grows the PCRE JIT stack; mask_run() splits it in PHP.
     * \p{Nd}: with /u PHP's \d also matches Arabic-Indic, Persian and fullwidth digits, so every
     * digit test here is Unicode-aware. A run may sit right after a letter or a period
     * (Tel.5551234567, WhatsApp+7…), not after an @ (a kept email domain).
     */
    private const RUN_RE = '/(?<![\p{Nd}@])\+?\(?\p{Nd}(?:[\p{Nd}()\t\p{Zs}\x{2010}-\x{2015}.\-\/+:]*\p{Nd})?/u';

    /**
     * Parts of a run that may stay readable, checked by keep_match(): dates (2026-12-09,
     * 2026/12/09, 09.12.2026, 12/09/2026: a four-digit year, one separator used twice), times
     * (9:00, 10:30, 14:30:05), and a year range (2025-2026) only when it is the whole run.
     * ASCII digits only. mask_run() still masks one that sits next to a short number.
     */
    private const KEEP_RE = '/(?<!\p{Nd})(?:([0-9]{4})([.\-\/])([0-9]{1,2})\2([0-9]{1,2})|([0-9]{1,2})([.\-\/])([0-9]{1,2})\6([0-9]{4})|((?:19|20)[0-9]{2})[\-\/]((?:19|20)[0-9]{2})|([0-9]{1,2}):([0-5][0-9])(?::[0-5][0-9])?)(?!\p{Nd})/u';

    /** A run is masked in windows of up to this many digit groups (a phone has fewer). */
    private const WINDOW_GROUPS = 8;

    /**
     * Email addresses, Unicode letters allowed. The leftmost start is the first character of the
     * local part (an apostrophe may sit inside it, as in o'brien, not first); lengths are
     * bounded (64 / 63 per label) and the domain may have no dot (jane@localhost).
     */
    private const EMAIL_RE = '/[\p{L}\p{N}._%+\-][\p{L}\p{N}._%+\-\']{0,63}@[\p{L}\p{N}](?:[\p{L}\p{N}\-]{0,61}[\p{L}\p{N}])?(?:\.[\p{L}\p{N}](?:[\p{L}\p{N}\-]{0,61}[\p{L}\p{N}])?){0,9}/u';

    /** Post types that hold form submissions or contacts: generic post tools leave them alone while masking is on. */
    const SUBMISSION_POST_TYPES = [ 'flamingo_inbound', 'flamingo_contact', 'nf_sub' ];

    /**
     * Post types that hold sent email (legacy Post SMTP log: recipients, bodies, transcripts): same gate, own
     * wording (Ruling FW), and gated masking on or off: a body can hold a password-reset link, which anyone
     * can have sent from the public lost-password form.
     */
    const SENT_MAIL_POST_TYPES = [ 'postman_sent_mail' ];

    /** Every post type the generic post tools leave alone while masking is on (gated_post_types() says which apply now). */
    const GATED_POST_TYPES = [ ...self::SUBMISSION_POST_TYPES, ...self::SENT_MAIL_POST_TYPES ];

    /** What a masked read shows in place of a form submission's details (change journal, menu items). */
    const HIDDEN_SUBMISSION = 'Form submission; not shown while personal details are masked.';

    /** The same for a sent email (masking on or off). */
    const HIDDEN_SENT_MAIL = 'Sent email; email contents are never shown.';

    /** Arguments that name one post by id, on any built-in tool (all of them mean a WordPress post id). */
    private const POST_ID_ARGS = [ 'post_id', 'post_parent', 'source_post_id', 'revision_id', 'compare_to' ];

    /** Menu item types whose object_id is not a post. */
    private const NON_POST_MENU_ITEM_TYPES = [ 'custom', 'taxonomy' ];

    /** Whether the owner turned masking on. Read fresh each call: only wp-admin writes it. */
    public static function enabled(): bool {
        $settings = get_option( 'cowboy_mcp_settings', [] );
        return is_array( $settings ) && ! empty( $settings['mask_personal_data'] );
    }

    /** The post types built-in tools leave alone right now: sent email always, form submissions while masking is on. */
    public static function gated_post_types(): array {
        return self::enabled() ? self::GATED_POST_TYPES : self::SENT_MAIL_POST_TYPES;
    }

    /**
     * The refusal for a gated post (by id or WP_Post; a revision counts as its parent) or a gated post
     * type (by name), per gated_post_types(); null when it may be read or written.
     */
    public static function refuse_post( int|WP_Post|string $post_or_type ): ?WP_Error {
        $gated = self::gated_post_types();
        if ( is_string( $post_or_type ) && ! in_array( $post_or_type, $gated, true ) ) {
            return null;
        }
        // Point at the forms tools only while they exist (Flamingo or Ninja off: the posts stay, the tools go).
        $forms = class_exists( 'Cowboy_MCP_Tools' ) && Cowboy_MCP_Tools::domain_available( 'forms/tools-forms.php' );
        if ( is_string( $post_or_type ) ) {
            return match ( $post_or_type ) {
                'flamingo_inbound' => new WP_Error( 'submission_post', 'Posts of type flamingo_inbound are Flamingo messages (form submissions)'
                    . ( $forms ? '. List them with wp_forms_list_entries (provider: cf7).' : "; they aren't available while personal details are masked." ) ),
                'nf_sub'           => new WP_Error( 'submission_post', 'Posts of type nf_sub are Ninja Forms entries (form submissions)'
                    . ( $forms ? '. List them with wp_forms_list_entries (provider: ninja-forms).' : "; they aren't available while personal details are masked." ) ),
                'flamingo_contact' => new WP_Error( 'submission_post', "Posts of type flamingo_contact are Flamingo address-book contacts; they aren't available while personal details are masked." ),
                'postman_sent_mail' => new WP_Error( 'submission_post', "Posts of type postman_sent_mail are sent emails logged by Post SMTP. Read the mail log with wp_email_list_log; email bodies are never returned." ),
                default            => null,
            };
        }
        $post = self::resolve_post( $post_or_type );
        if ( null === $post || ! in_array( $post->post_type, $gated, true ) ) {
            return null;
        }
        $id = (int) $post->ID;
        return match ( $post->post_type ) {
            'flamingo_inbound' => new WP_Error( 'submission_post', "Post {$id} is a Flamingo message (form submission)"
                . ( $forms ? ". Read it with wp_forms_get_entry (provider: cf7, entry_id: {$id})." : "; it isn't available while personal details are masked." ) ),
            'nf_sub'           => new WP_Error( 'submission_post', "Post {$id} is a Ninja Forms entry (form submission)"
                . ( $forms ? ". Read it with wp_forms_get_entry (provider: ninja-forms, entry_id: {$id})." : "; it isn't available while personal details are masked." ) ),
            'flamingo_contact' => new WP_Error( 'submission_post', "Post {$id} is a Flamingo address-book contact; it isn't available while personal details are masked." ),
            'postman_sent_mail' => new WP_Error( 'submission_post', "Post {$id} is a sent email logged by Post SMTP. Read the mail log with wp_email_list_log; email bodies are never returned." ),
            default            => null,
        };
    }

    /** The post an id or WP_Post names (a revision resolves to its parent); null when there is none. */
    private static function resolve_post( int|WP_Post $post ): ?WP_Post {
        $post = $post instanceof WP_Post ? $post : ( $post > 0 ? get_post( $post ) : null ); // get_post( 0 ) is the global post
        if ( $post instanceof WP_Post && 'revision' === $post->post_type && $post->post_parent > 0 ) {
            $post = get_post( (int) $post->post_parent );
        }
        return $post instanceof WP_Post ? $post : null;
    }

    /** Whether an id names a gated post (form submission or sent email; or a revision of one), whatever the switch says. */
    public static function is_submission_post( int $id ): bool {
        $post = self::resolve_post( $id );
        return null !== $post && in_array( $post->post_type, self::GATED_POST_TYPES, true );
    }

    /** What a masked read shows in place of a gated post's details, by its post type. */
    public static function hidden_text( ?string $post_type ): string {
        return in_array( $post_type, self::SENT_MAIL_POST_TYPES, true ) ? self::HIDDEN_SENT_MAIL : self::HIDDEN_SUBMISSION;
    }

    /** The hidden text for a gated post by id (a revision counts as its parent; a post deleted since reads as a form submission). */
    public static function hidden_text_for_post( int $id ): string {
        $post = self::resolve_post( $id );
        return self::hidden_text( null === $post ? null : $post->post_type );
    }

    /**
     * Post meta of a gated post that agents never see, masking on or off: Flamingo's Akismet record
     * (Contact Form 7 builds it from the request's server variables, Authorization header included) and
     * Post SMTP's older sent-mail transcript, message and headers.
     */
    private const SECRET_META = [ '_akismet', 'session_transcript', 'original_message', 'original_headers' ];

    /**
     * Post meta (get_post_meta( $id ) shape) as the post tools, revisions and the change journal show it,
     * masking on or off. A gated post loses SECRET_META; a Ninja Forms entry also loses each
     * `_field_<id>` whose field is a password, holds a password (a Repeatable Fieldset's password child),
     * is a fieldset with an untyped child, or is no longer on its form. Without Ninja Forms the fields
     * can't be judged, so every `_field_*` goes (fail closed). Other posts come back unchanged.
     */
    public static function post_meta_for_agents( array $meta, string $post_type ): array {
        if ( ! in_array( $post_type, self::GATED_POST_TYPES, true ) ) {
            return $meta;
        }
        $meta = array_diff_key( $meta, array_flip( self::SECRET_META ) );
        if ( 'nf_sub' !== $post_type ) {
            return $meta;
        }
        $keys = preg_grep( '/^_field_/', array_map( 'strval', array_keys( $meta ) ) );
        if ( ! $keys ) {
            return $meta;
        }
        $form = $meta['_form_id'] ?? null;
        $form = is_array( $form ) ? reset( $form ) : $form;
        $defs = self::ninja_field_settings( is_scalar( $form ) ? (int) $form : 0 );
        foreach ( $keys as $key ) {
            $settings = null === $defs ? null : ( $defs[ substr( $key, 7 ) ] ?? null );
            if ( null === $settings || self::ninja_field_unsafe( $settings ) ) {
                unset( $meta[ $key ] );
            }
        }
        return $meta;
    }

    /**
     * A Ninja form's value-holding fields' settings by field id (the forms adapter's own list), or null
     * when they can't be read: Ninja Forms inactive, no form id, or Ninja failing.
     */
    private static function ninja_field_settings( int $form_id ): ?array {
        if ( $form_id < 1 || ! function_exists( 'Ninja_Forms' ) ) {
            return null;
        }
        require_once COWBOY_MCP_PATH . 'includes/tools/forms/adapter-ninja.php';
        try {
            return array_column( cowboy_mcp_forms_ninja_fields( $form_id ), 'settings', 'id' );
        } catch ( \Throwable $e ) {
            return null;
        }
    }

    /** Whether a Ninja field's stored value may hold a password, by the forms adapter's own rules. */
    private static function ninja_field_unsafe( array $settings ): bool {
        if ( in_array( cowboy_mcp_forms_ninja_def( $settings, false )['type'], COWBOY_MCP_FORMS_NINJA_PASSWORDS, true ) ) {
            return true;   // a password type, or a password anywhere inside (a fieldset's password child)
        }
        if ( 'repeater' === strtolower( trim( (string) ( is_scalar( $settings['type'] ?? null ) ? $settings['type'] : '' ) ) ) ) {
            foreach ( (array) ( $settings['fields'] ?? [] ) as $child ) {
                if ( ! is_array( $child ) || ! is_scalar( $child['type'] ?? null ) || '' === trim( (string) $child['type'] ) ) {
                    return true;   // a child of unknown type: fail closed
                }
            }
        }
        return false;
    }

    /** The hidden text for a menu item that menu_item_is_submission() flagged: by its target's type, else by `object`. */
    public static function menu_item_hidden_text( array $item ): string {
        $id   = $item['object_id'] ?? 0;
        $post = ( is_scalar( $id ) || is_array( $id ) ) ? self::resolve_post( (int) $id ) : null;
        if ( null !== $post && in_array( $post->post_type, self::GATED_POST_TYPES, true ) ) {
            return self::hidden_text( $post->post_type );   // WordPress titles a post item from its target
        }
        return self::hidden_text( is_scalar( $item['object'] ?? null ) ? self::type_key( (string) $item['object'] ) : null );
    }

    /**
     * Whether a menu item (tool tree, journal snapshot or nav-menu shape: type, object, object_id) points
     * at a submission. WordPress titles a post item from the post object_id names, whatever object says.
     */
    public static function menu_item_is_submission( array $item ): bool {
        $type = is_scalar( $item['type'] ?? null ) ? sanitize_key( (string) $item['type'] ) : 'custom';
        if ( in_array( $type, self::NON_POST_MENU_ITEM_TYPES, true ) ) {
            return false;
        }
        $object = is_scalar( $item['object'] ?? null ) ? self::type_key( (string) $item['object'] ) : '';
        $id     = $item['object_id'] ?? 0;
        return in_array( $object, self::GATED_POST_TYPES, true )
            || ( ( is_scalar( $id ) || is_array( $id ) ) && self::is_submission_post( (int) $id ) );
    }

    /**
     * wp_list_changes rows, with masking on: a gated post's journaled state (a form submission or a
     * sent email: posts, menu items pointing at one, search-and-replace rows of one or of a post since
     * deleted) is replaced with its hidden text (hidden_text(): HIDDEN_SUBMISSION or HIDDEN_SENT_MAIL),
     * and its label (the post title) too. With masking off, only a sent email's own post rows are.
     * The journal itself keeps the true values, so undo still restores them.
     */
    public static function journal_rows( array $rows ): array {
        $masked = self::enabled();
        global $wpdb;
        // One query for every post the loop below reads, not one per row.
        $ids = [];
        foreach ( $rows as $row ) {
            $type = (string) ( $row['object_type'] ?? '' );
            if ( in_array( $type, [ 'post', 'media' ], true ) ) {
                $ids[] = (int) ( $row['object_id'] ?? 0 );
            } elseif ( 'db_rows' === $type && is_array( $row['before_state']['rows'] ?? null ) ) {
                foreach ( $row['before_state']['rows'] as $r ) {
                    if ( is_array( $r ) && ( $r['table'] ?? '' ) === $wpdb->posts ) {
                        $ids[] = (int) ( $r['pk_val'] ?? 0 );
                    }
                }
            }
        }
        $ids = array_values( array_unique( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) ) );
        if ( $ids ) {
            _prime_post_caches( $ids, false, false );
        }
        foreach ( $rows as &$row ) {
            $type  = (string) ( $row['object_type'] ?? '' );
            $id    = (int) ( $row['object_id'] ?? 0 );
            $state = is_array( $row['before_state'] ?? null ) ? $row['before_state'] : null;
            if ( in_array( $type, [ 'post', 'media' ], true ) ) {
                $post_type = is_scalar( $state['post']['post_type'] ?? null ) ? (string) $state['post']['post_type'] : null;
                $hide      = $masked
                    ? in_array( $post_type, self::GATED_POST_TYPES, true ) || self::is_submission_post( $id )
                    : in_array( $post_type ?? get_post_type( $id ), self::SENT_MAIL_POST_TYPES, true );
                if ( $hide ) {
                    $post_type         ??= get_post_type( $id ) ?: null;
                    $mail                = in_array( $post_type, self::SENT_MAIL_POST_TYPES, true );
                    $row['object_label'] = ( $mail ? 'Sent email #' : 'Form submission #' ) . $id;
                    if ( null !== $state ) {
                        $row['before_state'] = [ 'post_type' => $post_type, 'hidden' => self::hidden_text( $post_type ) ];
                    }
                    continue;
                }
                foreach ( (array) ( $state['siblings'] ?? [] ) as $sibling => $translation ) {
                    $post_type = $translation['post']['post_type'] ?? null;
                    if ( in_array( $post_type, self::gated_post_types(), true ) ) {
                        $row['before_state']['siblings'][ $sibling ] = [ 'post_type' => $post_type, 'hidden' => self::hidden_text( $post_type ) ];
                    }
                }
            } elseif ( ! $masked ) {
                continue;
            } elseif ( 'menu' === $type && is_array( $state['items'] ?? null ) ) {
                foreach ( $state['items'] as $i => $item ) {
                    if ( is_array( $item ) && self::menu_item_is_submission( $item ) ) {
                        $row['before_state']['items'][ $i ]['title'] = self::menu_item_hidden_text( $item );
                        unset( $row['before_state']['items'][ $i ]['meta'] );
                    }
                }
            } elseif ( 'db_rows' === $type && is_array( $state['rows'] ?? null ) ) {
                foreach ( $state['rows'] as $i => $r ) {
                    // A row of a post deleted since is hidden too: nothing left says it wasn't a submission.
                    $pk = (int) ( $r['pk_val'] ?? 0 );
                    if ( is_array( $r ) && ( $r['table'] ?? '' ) === $wpdb->posts && ( $pk < 1 || ! get_post( $pk ) || self::is_submission_post( $pk ) ) ) {
                        $hidden = self::hidden_text_for_post( $pk );
                        foreach ( [ 'old', 'new' ] as $col ) {
                            if ( array_key_exists( $col, $r ) ) {
                                $row['before_state']['rows'][ $i ][ $col ] = $hidden;
                            }
                        }
                    }
                }
            }
        }
        unset( $row );
        return $rows;
    }

    /**
     * call_tool()'s check, before any preview: a built-in tool may not name a gated post (by id, as a
     * parent, a revision or a layout source) or a gated post type (gated_post_types(): sent email always,
     * form submissions while masking is on). A list of post types (wp_seo_audit) loses the gated types
     * instead, unless nothing else is left. Inbound abilities (names with a slash) are another plugin's; their arguments mean what that
     * plugin says, so they are left to it.
     *
     * @return array|WP_Error The arguments, possibly with submission types taken out of a post type list.
     */
    public static function gate( string $tool, array $args ): array|WP_Error {
        if ( str_contains( $tool, '/' ) ) {
            return $args;
        }
        $gated = self::gated_post_types();
        $ids = [];
        foreach ( self::POST_ID_ARGS as $key ) {
            $ids[] = $args[ $key ] ?? null;
        }
        // ACF names its target as "123", 123 or "post_123" (users, terms and options are other strings).
        if ( str_starts_with( $tool, 'wp_acf_' ) && isset( $args['object_id'] ) && is_scalar( $args['object_id'] ) ) {
            $ids[] = preg_replace( '/\Apost_(?=\d)/', '', (string) $args['object_id'] );
        }
        foreach ( $ids as $id ) {
            // Judged as the handlers read it: an (int) cast ("812abc" and 812.0 are post 812).
            if ( null === $id || is_object( $id ) || is_bool( $id ) ) {
                continue;
            }
            $refused = self::refuse_post( (int) $id );
            if ( $refused ) {
                return $refused;
            }
        }
        // Menu items: WordPress titles a post item from its target, so wp_list_menu_items would read it back.
        if ( 'wp_set_menu_items' === $tool && is_array( $args['items'] ?? null ) ) {
            $refused = self::refuse_menu_items( $args['items'] );
            if ( $refused ) {
                return $refused;
            }
        }
        $type = $args['post_type'] ?? null;
        if ( is_string( $type ) ) {
            $refused = self::refuse_post( self::type_key( $type ) );
            return $refused ?? $args;
        }
        if ( is_array( $type ) ) {
            $keys = array_map( static fn( $t ): string => is_scalar( $t ) ? self::type_key( (string) $t ) : '', $type );
            $kept = array_values( array_filter( $type, static fn( $t, $i ): bool => ! in_array( $keys[ $i ], $gated, true ), ARRAY_FILTER_USE_BOTH ) );
            if ( count( $kept ) !== count( $type ) ) {
                if ( [] === $kept ) {
                    return self::refuse_post( (string) current( array_intersect( $keys, $gated ) ) );
                }
                $args['post_type'] = $kept;
            }
        }
        return $args;
    }

    /** The refusal for the first item (children included) whose target is a submission post. */
    private static function refuse_menu_items( array $items ): ?WP_Error {
        foreach ( $items as $item ) {
            if ( ! is_array( $item ) ) {
                continue;
            }
            $type = is_scalar( $item['type'] ?? null ) ? sanitize_key( (string) $item['type'] ) : 'custom';   // the handler's default
            if ( ! in_array( $type, self::NON_POST_MENU_ITEM_TYPES, true ) ) {
                $id = $item['object_id'] ?? 0;
                if ( ! is_object( $id ) ) {   // judged as the handler casts it: (int)
                    $refused = self::refuse_post( (int) $id );
                    if ( $refused ) {
                        return $refused;
                    }
                }
            }
            if ( is_array( $item['children'] ?? null ) ) {
                $refused = self::refuse_menu_items( $item['children'] );
                if ( $refused ) {
                    return $refused;
                }
            }
        }
        return null;
    }

    /** A post type name as the handlers' sanitize_key() and the accent- and case-blind post_type column see it. */
    private static function type_key( string $type ): string {
        return sanitize_key( remove_accents( $type ) );
    }

    /** $types without the post types gated_post_types() names now (for list queries). */
    public static function listable_post_types( array $types ): array {
        return array_values( array_diff( $types, self::gated_post_types() ) );
    }

    /**
     * Mask one value by kind: email|phone|name|address|ip|user_agent|location|file|hidden|
     * free_text|url|consent|other. Arrays are masked element-wise (keys kept); a file is one
     * {name, type, url} array. null and '' come back as they are. No-op while masking is off.
     */
    public static function mask( mixed $value, string $kind ): mixed {
        if ( ! self::enabled() ) {
            return $value;
        }
        return self::mask_value( $value, $kind );
    }

    /**
     * While masking is on, every string inside $value (arrays walked, keys kept) with its email addresses
     * and phone numbers masked as in mask_text(); other types stay as they are. For values whose shape
     * isn't known, such as option values (a mail plugin's last error names its recipient). No-op while off.
     */
    public static function mask_strings( mixed $value ): mixed {
        if ( ! self::enabled() ) {
            return $value;
        }
        $walk = static function ( mixed $v ) use ( &$walk ): mixed {
            if ( is_string( $v ) ) {
                return self::mask_text( $v );
            }
            if ( is_array( $v ) ) {
                return array_map( $walk, $v );
            }
            return $v;
        };
        return $walk( $value );
    }

    /**
     * $text cut to at most $max characters for display. A cut that lands inside a word drops that
     * partial word when it could be part of an email address or phone number (≤ 320 characters),
     * so masking never sees a half address it can't recognise (`jane.doe.secre` from `jane.doe.secret@…`).
     */
    public static function cut_text( string $text, int $max ): string {
        if ( mb_strlen( $text, 'UTF-8' ) <= $max ) {
            return $text;
        }
        $cut  = mb_substr( $text, 0, max( 0, $max ), 'UTF-8' );
        $next = mb_substr( $text, max( 0, $max ), 1, 'UTF-8' );
        if ( 1 !== preg_match( '/\s/u', $next ) && 1 === preg_match( '/\S+\z/u', $cut, $tail ) ) {
            $start = mb_strlen( $cut, 'UTF-8' ) - mb_strlen( $tail[0], 'UTF-8' );
            preg_match( '/\A\S*/u', mb_substr( $text, $start, 400, 'UTF-8' ), $word );
            if ( mb_strlen( $word[0], 'UTF-8' ) <= 320 ) {   // the whole word, not just its cut part
                $cut = mb_substr( $cut, 0, $start, 'UTF-8' );
            }
        }
        return $cut;
    }

    /**
     * mask_text() for a URL, path or referrer, which can carry an address percent-encoded
     * (?email=jane%40example.com). A URL with nothing to mask comes back byte-identical; one with
     * something masked comes back decoded, with the masked parts. Always masks.
     */
    public static function mask_url_text( string $url ): string {
        $decoded = $url;
        for ( $i = 0; $i < 3 && str_contains( $decoded, '%' ); $i++ ) {   // up to 3 layers (%2540)
            $next = rawurldecode( $decoded );
            if ( $next === $decoded ) {
                break;
            }
            $decoded = $next;
        }
        if ( 1 !== preg_match( '//u', $decoded ) ) {
            // A stray byte (Latin-1 Jos%E9) next to an encoded address: drop the byte, keep the decoded address.
            $decoded = function_exists( 'mb_scrub' ) ? mb_scrub( $decoded, 'UTF-8' ) : wp_check_invalid_utf8( $decoded, true );
        }
        $masked = self::mask_text( $decoded );
        return $masked === $decoded ? self::mask_text( $url ) : $masked;
    }

    /**
     * Mask the email addresses and phone numbers (7+ digits) inside free text; the rest stays
     * readable. Always masks: callers that honour the switch go through mask( …, 'free_text' ).
     */
    public static function mask_text( string $text ): string {
        if ( '' === $text ) {
            return '';
        }
        if ( 1 !== preg_match( '//u', $text ) ) {
            $text = function_exists( 'mb_scrub' ) ? mb_scrub( $text, 'UTF-8' ) : wp_check_invalid_utf8( $text, true );
        }
        $text = preg_replace_callback( self::EMAIL_RE, static fn( array $m ): string => self::mask_email( $m[0] ), $text );
        if ( null === $text ) {
            return self::HIDDEN;
        }
        $text = preg_replace_callback( self::RUN_RE, static fn( array $m ): string => self::mask_run( $m[0] ), $text );
        return null === $text ? self::HIDDEN : $text;
    }

    /**
     * One digit run. Dates and times stay readable only when every stretch of the run next to
     * them has no digits or 7+ digits of its own; one next to 1-6 digits may be part of a phone
     * (555 123 2026-12-09, Ext 1234 10:30), so it is masked with them. Privacy wins over
     * readability here (Rulings FI, FJ): a price list is masked rather than a phone inside it
     * left readable.
     */
    private static function mask_run( string $run ): string {
        $total = self::digit_count( $run );
        if ( $total < 7 ) {
            return $run;
        }
        $keeps = [];   // [ byte offset, byte length ] of readable parts, in order
        if ( preg_match_all( self::KEEP_RE, $run, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL ) ) {
            foreach ( $found as $m ) {
                if ( self::keep_match( $m, $total ) ) {
                    $keeps[] = [ $m[0][1], strlen( $m[0][0] ) ];
                }
            }
        }
        // Dropping a part merges its stretches, which can make the next one fail: repeat until
        // stable. Merged stretches only gain digits, so this settles in a few passes; past the
        // cap everything is masked.
        for ( $pass = 0; $keeps; $pass++ ) {
            if ( $pass >= 8 ) {
                $keeps = [];
                break;
            }
            $n       = count( $keeps );
            $ok      = [];   // per stretch (n + 1 of them): no digits, or 7+
            $from    = 0;
            foreach ( $keeps as $i => [ $offset, $length ] ) {
                $c        = self::digit_count( substr( $run, $from, $offset - $from ) );
                $ok[ $i ] = 0 === $c || $c >= 7;
                $from     = $offset + $length;
            }
            $c        = self::digit_count( substr( $run, $from ) );
            $ok[ $n ] = 0 === $c || $c >= 7;
            $next     = [];
            foreach ( $keeps as $i => $keep ) {
                if ( $ok[ $i ] && $ok[ $i + 1 ] ) {
                    $next[] = $keep;
                }
            }
            if ( count( $next ) === $n ) {
                break;
            }
            $keeps = $next;
        }
        $out = '';
        $pos = 0;
        foreach ( $keeps as [ $offset, $length ] ) {
            $out .= self::mask_stretch( substr( $run, $pos, $offset - $pos ) ) . substr( $run, $offset, $length );
            $pos  = $offset + $length;
        }
        return $out . self::mask_stretch( substr( $run, $pos ) );
    }

    /** Whether a KEEP_RE match is a real date or time, or a year range that is the whole run. */
    private static function keep_match( array $m, int $run_digits ): bool {
        if ( null !== $m[1][0] ) {                      // 2026-12-09
            [ $y, $mo, $d ] = [ (int) $m[1][0], (int) $m[3][0], (int) $m[4][0] ];
            return $y >= 1900 && $y <= 2100 && $mo >= 1 && $mo <= 12 && $d >= 1 && $d <= 31;
        }
        if ( null !== $m[5][0] ) {                      // 09.12.2026 or 12/09/2026
            [ $a, $b, $y ] = [ (int) $m[5][0], (int) $m[7][0], (int) $m[8][0] ];
            return $y >= 1900 && $y <= 2100 && min( $a, $b ) >= 1 && max( $a, $b ) <= 31 && min( $a, $b ) <= 12;
        }
        if ( null !== $m[9][0] ) {                      // 2025-2026, alone in its run
            return 8 === $run_digits && (int) $m[10][0] >= (int) $m[9][0];
        }
        return (int) $m[11][0] <= 24;                   // 10:30
    }

    /** A stretch between readable parts: 7+ digits are masked as one, a colon being one more separator. */
    private static function mask_stretch( string $stretch ): string {
        return self::digit_count( $stretch ) < 7 ? $stretch : self::mask_groups( $stretch );
    }

    /**
     * Mask back-to-back windows of up to WINDOW_GROUPS digit groups; a last window under 7
     * digits joins the one before it, so no 3-6 digit phone fragment is left at an edge. Each
     * window shows seven asterisks and its last two digits; the separators between windows and
     * around the stretch stay, a leading + or ( goes with the first window.
     */
    private static function mask_groups( string $piece ): string {
        $parts = preg_split( '/(\p{Nd}+)/u', $piece, -1, PREG_SPLIT_DELIM_CAPTURE );
        if ( ! is_array( $parts ) ) {
            return self::HIDDEN;
        }
        $groups = intdiv( count( $parts ) - 1, 2 );    // parts: sep, group, sep, group, …, sep
        $counts = [];
        for ( $i = 0; $i < $groups; $i++ ) {
            $group        = $parts[ 2 * $i + 1 ];
            $counts[ $i ] = strspn( $group, '0123456789' ) === strlen( $group ) ? strlen( $group ) : self::digit_count( $group );
        }
        if ( array_sum( $counts ) < 7 ) {
            return $piece;
        }
        $windows = array_chunk( array_keys( $counts ), self::WINDOW_GROUPS );
        $last    = count( $windows ) - 1;
        if ( $last > 0 && array_sum( array_intersect_key( $counts, array_flip( $windows[ $last ] ) ) ) < 7 ) {
            $windows[ $last - 1 ] = array_merge( $windows[ $last - 1 ], array_pop( $windows ) );
        }
        $out = '';
        foreach ( $windows as $k => $window ) {
            $sep     = $parts[ 2 * $window[0] ];
            $out    .= 0 === $k ? rtrim( $sep, '+(' ) : $sep;
            $digits  = '';
            foreach ( $window as $i ) {
                $digits .= $parts[ 2 * $i + 1 ];
            }
            $out .= self::mask_phone( $digits );
        }
        return $out . $parts[ 2 * $groups ];
    }

    /** Digits in any script (\p{Nd}). */
    private static function digit_count( string $text ): int {
        return (int) preg_match_all( '/\p{Nd}/u', $text );
    }

    private static function mask_value( mixed $value, string $kind ): mixed {
        if ( null === $value || '' === $value ) {
            return $value;
        }
        if ( 'file' === $kind ) {
            return self::mask_file( $value );
        }
        if ( is_array( $value ) ) {
            foreach ( $value as $key => $item ) {
                $value[ $key ] = self::mask_value( $item, $kind );
            }
            return $value;
        }
        if ( 'consent' === $kind ) {
            return $value;
        }
        if ( in_array( $kind, self::HIDDEN_KINDS, true ) ) {
            return self::HIDDEN;
        }
        if ( is_bool( $value ) ) {
            return $value;
        }
        if ( ! is_scalar( $value ) ) {
            return self::HIDDEN;
        }
        $text = (string) $value;
        return match ( $kind ) {
            'email'              => self::mask_email( trim( $text ) ),
            'phone'              => self::mask_phone( $text ),
            'name'               => self::mask_name( $text ),
            'free_text', 'other' => self::mask_text( $text ),
            'url'                => self::mask_url_text( $text ),
            default              => self::HIDDEN,
        };
    }

    /** A file array keeps its name and type; a bare string (a URL) is hidden; a list goes item by item. */
    private static function mask_file( mixed $value ): mixed {
        if ( ! is_array( $value ) ) {
            return self::HIDDEN;
        }
        if ( array_keys( $value ) === range( 0, count( $value ) - 1 ) ) {   // a list (array_is_list() is PHP 8.1)
            return array_map( [ __CLASS__, 'mask_file' ], $value );
        }
        foreach ( $value as $key => $item ) {
            if ( ! in_array( $key, self::FILE_KEEP, true ) && null !== $item && '' !== $item ) {
                $value[ $key ] = self::HIDDEN;
            }
        }
        return $value;
    }

    /** First character of the local part + ***, domain kept as written. */
    private static function mask_email( string $email ): string {
        $at = strrpos( $email, '@' );
        if ( false === $at || 0 === $at ) {
            return self::HIDDEN;
        }
        return self::first_char( substr( $email, 0, $at ) ) . '***' . substr( $email, $at );
    }

    /** Seven asterisks and the last two digits (as written, Unicode digits too), whatever the length. */
    private static function mask_phone( string $phone ): string {
        preg_match_all( '/\p{Nd}/u', $phone, $m );
        return '*******' . implode( '', array_slice( $m[0], -2 ) );
    }

    /** Initials: "Jane Mary Smith" -> "J. M. S.". */
    private static function mask_name( string $name ): string {
        $parts = preg_split( '/\s+/u', trim( $name ), -1, PREG_SPLIT_NO_EMPTY );
        if ( ! is_array( $parts ) ) {
            return self::HIDDEN;
        }
        return implode( ' ', array_map( static fn( string $p ): string => self::first_char( $p ) . '.', $parts ) );
    }

    /** The first UTF-8 character (one byte when the string is not valid UTF-8). */
    private static function first_char( string $text ): string {
        return 1 === preg_match( '/\A./us', $text, $m ) ? $m[0] : substr( $text, 0, 1 );
    }
}
