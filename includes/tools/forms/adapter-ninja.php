<?php
/**
 * Forms adapter: Ninja Forms. Forms, fields and actions through its model factory
 * (includes/Abstracts/ModelFactory.php), submissions as `nf_sub` posts read with WP_Query: never
 * get_subs(), which loads every submission. A form keeps entries only with an active
 * "Record Submission" (`save`) action, the only writer (includes/Actions/Save.php).
 *
 * A submission is one post: post_status publish (active) or trash, post_author the submitting
 * user, post_date_gmt set by core's wp_insert_post() (includes/Database/Models/Submission.php:463-468),
 * and one `_field_<field id>` meta per saved field, written through
 * WPN_Helper::encode_submission_value() (htmlspecialchars, Submission.php:312, Helper.php:310-323).
 * A Repeatable Fieldset stores every repeat of every child in one array keyed
 * "<child id>_<repeat>" (child ids are "<fieldset id>.<n>"). Nothing here writes.
 */

defined( 'ABSPATH' ) || exit;

function cowboy_mcp_forms_ninja_adapter(): ?array {
    if ( ! function_exists( 'Ninja_Forms' ) ) {
        return null;
    }
    return [
        'label'          => 'Ninja Forms',
        'version'        => class_exists( 'Ninja_Forms' ) && defined( 'Ninja_Forms::VERSION' ) ? (string) Ninja_Forms::VERSION : 'unknown',
        'stores_entries' => true,
        'why_not'        => null,
        'forms'          => 'cowboy_mcp_forms_ninja_forms',
        'entries'        => 'cowboy_mcp_forms_ninja_entries',
        'entry'          => 'cowboy_mcp_forms_ninja_entry',
    ];
}

/**
 * Field types Ninja Forms never saves (the files that add to nf_sub_hidden_field_types, plus
 * buttons and layout); password types are dropped by kind anyway.
 */
const COWBOY_MCP_FORMS_NINJA_SKIP = [ 'submit', 'button', 'html', 'hr', 'note', 'confirm', 'spam', 'unknown', 'recaptcha', 'recaptcha_v3', 'hcaptcha', 'turnstile', 'creditcardcvc', 'creditcardexpiration', 'creditcardfullname', 'creditcardnumber', 'creditcardzip' ];

/** Field types holding a password (includes/Fields/Password.php:8, PasswordConfirm.php:8). */
const COWBOY_MCP_FORMS_NINJA_PASSWORDS = [ 'password', 'passwordconfirm' ];

/** Entry status filter => nf_sub post statuses (Ninja has no spam state). */
const COWBOY_MCP_FORMS_NINJA_STATUSES = [ 'active' => [ 'publish' ], 'trash' => [ 'trash' ], 'all' => [ 'publish', 'trash' ] ];

/** Most search candidates read before the search gives up and asks for a date range. */
const COWBOY_MCP_FORMS_NINJA_SEARCH_CAP = 20000;

/** Every form with its fields, active submission count and, without a save action, why_not. */
function cowboy_mcp_forms_ninja_forms(): array {
    $out = [];
    foreach ( (array) Ninja_Forms()->form()->get_forms() as $form ) {
        $form_id = (int) $form->get_id();
        if ( $form_id < 1 ) {
            continue;
        }
        $fields = [];
        foreach ( cowboy_mcp_forms_ninja_fields( $form_id ) as $field ) {
            $item = cowboy_mcp_forms_field_item( 'ninja-forms', $field['id'], $field['label'], $field['def'] );
            if ( null !== $item ) {
                $fields[] = $item;
            }
        }
        $item = [
            'id'      => (string) $form_id,
            'title'   => (string) $form->get_setting( 'title' ),
            'entries' => cowboy_mcp_forms_ninja_count( $form_id ),
            'fields'  => $fields,
        ];
        $save = cowboy_mcp_forms_ninja_save_state( $form_id );
        if ( 'on' !== $save ) {
            $item['stores_entries'] = false;
            $item['why_not']        = 'off' === $save
                ? "This form's 'Record Submission' action is turned off, so Ninja Forms doesn't keep new entries"
                    . ( $item['entries'] > 0 ? '; entries saved before it was turned off can still be read' : '' )
                : "This form has no 'Record Submission' action, so Ninja Forms doesn't keep its entries";
        }
        $out[] = $item;
    }
    return $out;
}

/**
 * A form's value-holding fields, each {id (field id: its value is meta `_field_<id>`), label,
 * def {type, personal}, settings}. Shared by the forms listing and the entries so their kinds
 * always match. Field settings come from the form cache (WPN_Helper::get_nf_cache(),
 * includes/Abstracts/ModelFactory.php:274-331).
 */
function cowboy_mcp_forms_ninja_fields( int $form_id ): array {
    $out = [];
    foreach ( (array) Ninja_Forms()->form( $form_id )->get_fields() as $field ) {
        if ( ! is_object( $field ) || ! method_exists( $field, 'get_settings' ) ) {
            continue;
        }
        $settings = (array) $field->get_settings();
        $type     = strtolower( trim( (string) ( is_scalar( $settings['type'] ?? null ) ? $settings['type'] : '' ) ) );
        $id       = (string) $field->get_id();
        if ( '' === $type || '' === $id || in_array( $type, COWBOY_MCP_FORMS_NINJA_SKIP, true ) ) {
            continue;
        }
        $out[] = [ 'id' => $id, 'label' => cowboy_mcp_forms_ninja_label( $settings ), 'def' => cowboy_mcp_forms_ninja_def( $settings, true ), 'settings' => $settings ];
    }
    return $out;
}

/** A field's label: admin_label, else label (includes/Admin/CPT/Submission.php:190). */
function cowboy_mcp_forms_ninja_label( array $settings ): string {
    foreach ( [ 'admin_label', 'label' ] as $key ) {
        if ( is_scalar( $settings[ $key ] ?? null ) ) {
            $label = trim( wp_strip_all_tags( (string) $settings[ $key ] ) );
            if ( '' !== $label ) {
                return $label;
            }
        }
    }
    return '';
}

/**
 * A field's kind input: its type and the personally_identifiable flag
 * (includes/Config/FieldSettings.php:817-825). Fail closed: a field that is not a Repeatable
 * Fieldset this adapter reads ($repeater_readable: top-level fieldsets only) but has a password
 * anywhere in its definition is treated as a password, so it is never listed, returned or searched.
 */
function cowboy_mcp_forms_ninja_def( array $settings, bool $repeater_readable ): array {
    $type = strtolower( trim( (string) ( is_scalar( $settings['type'] ?? null ) ? $settings['type'] : '' ) ) );
    if ( ! ( $repeater_readable && 'repeater' === $type ) && cowboy_mcp_forms_ninja_has_password_inside( $settings ) ) {
        $type = 'password';
    }
    return [
        'type'     => $type,
        'personal' => in_array( $settings['personally_identifiable'] ?? null, [ 1, '1', true ], true ),
        'names'    => array_filter( [ $settings['key'] ?? null, cowboy_mcp_forms_ninja_label( $settings ) ], 'is_scalar' ),
    ];
}

/** True when any definition nested inside $settings (not $settings itself) is a password field. */
function cowboy_mcp_forms_ninja_has_password_inside( array $settings ): bool {
    foreach ( $settings as $value ) {
        if ( ! is_array( $value ) ) {
            continue;
        }
        if ( is_scalar( $value['type'] ?? null ) && in_array( strtolower( trim( (string) $value['type'] ) ), COWBOY_MCP_FORMS_NINJA_PASSWORDS, true ) ) {
            return true;
        }
        if ( cowboy_mcp_forms_ninja_has_password_inside( $value ) ) {
            return true;
        }
    }
    return false;
}

/**
 * The form's `save` action: `on` (an active one), `off` (only switched-off ones) or `none`. Published
 * forms take their actions from the database, and a submission skips inactive ones
 * (includes/AJAX/Controllers/Submission.php:658-665, :725).
 */
function cowboy_mcp_forms_ninja_save_state( int $form_id ): string {
    $state = 'none';
    foreach ( (array) Ninja_Forms()->form( $form_id )->get_actions() as $action ) {
        if ( 'save' === $action->get_setting( 'type' ) ) {
            if ( ! empty( $action->get_setting( 'active' ) ) ) {
                return 'on';
            }
            $state = 'off';
        }
    }
    return $state;
}

/** Active (published, not trashed) submissions of the form. */
function cowboy_mcp_forms_ninja_count( int $form_id ): int {
    $args  = cowboy_mcp_forms_ninja_query_args( $form_id, [ 'status' => 'active', 'since' => null, 'until' => null ] );
    $query = new WP_Query( [ 'fields' => 'ids', 'posts_per_page' => 1, 'no_found_rows' => false, 'update_post_meta_cache' => false ] + $args );
    return (int) $query->found_posts;
}

/** The ids of the forms wp_forms_list lists. */
function cowboy_mcp_forms_ninja_form_ids(): array {
    $ids = [];
    foreach ( (array) Ninja_Forms()->form()->get_forms() as $form ) {
        $id = (int) $form->get_id();
        if ( $id > 0 ) {
            $ids[] = $id;
        }
    }
    return $ids;
}

/** A form id wp_forms_list lists, as an int, or null. $id must be all digits. */
function cowboy_mcp_forms_ninja_listed_form( string $id ): ?int {
    if ( 1 !== preg_match( '/^[1-9][0-9]{0,9}\z/', $id ) ) {
        return null;
    }
    return in_array( (int) $id, cowboy_mcp_forms_ninja_form_ids(), true ) ? (int) $id : null;
}

/**
 * WP_Query arguments for one form's submissions: post type, statuses, the form link, the date
 * bounds and the order (newest first). Our bounds are UTC and core writes post_date_gmt for every
 * published post, so the bounds compare with post_date_gmt directly; they are passed as parts so
 * WP_Date_Query never reads them as site-local time.
 */
function cowboy_mcp_forms_ninja_query_args( int $form_id, array $q ): array {
    $args = [
        'post_type'              => 'nf_sub',
        'post_status'            => COWBOY_MCP_FORMS_NINJA_STATUSES[ (string) $q['status'] ] ?? [ 'publish' ],
        'meta_query'             => [ [ 'key' => '_form_id', 'value' => (string) $form_id ] ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Ninja Forms' own form link.
        'orderby'                => [ 'date' => 'DESC', 'ID' => 'DESC' ],
        'ignore_sticky_posts'    => true,
        'update_post_term_cache' => false,
    ];
    $dates = [];
    foreach ( [ 'since' => 'after', 'until' => 'before' ] as $ours => $theirs ) {
        if ( null !== ( $q[ $ours ] ?? null ) && preg_match( '/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})\z/', (string) $q[ $ours ], $m ) ) {
            $dates[ $theirs ] = [ 'year' => (int) $m[1], 'month' => (int) $m[2], 'day' => (int) $m[3], 'hour' => (int) $m[4], 'minute' => (int) $m[5], 'second' => (int) $m[6] ];
        }
    }
    if ( $dates ) {
        $args['date_query'] = [ [ 'column' => 'post_date_gmt', 'inclusive' => true ] + $dates ];
    }
    return $args;
}

/** wp_forms_list_entries for Ninja Forms: {entries, total}, newest first. Ninja has no spam status. */
function cowboy_mcp_forms_ninja_entries( array $q ): array|WP_Error {
    $form_id = cowboy_mcp_forms_ninja_listed_form( (string) $q['form_id'] );
    if ( null === $form_id ) {
        return new WP_Error( 'unknown_form', sprintf( 'No form %s in Ninja Forms. Forms are listed by wp_forms_list.', (string) $q['form_id'] ) );
    }
    if ( 'spam' === $q['status'] ) {
        return [ 'entries' => [], 'total' => 0 ];
    }

    $args     = cowboy_mcp_forms_ninja_query_args( $form_id, $q );
    $fields   = cowboy_mcp_forms_ninja_fields( $form_id );
    $per_page = max( 1, (int) $q['per_page'] );
    $page     = max( 1, (int) $q['page'] );
    $search   = null === $q['search'] ? '' : (string) $q['search'];

    if ( '' === $search ) {
        $query = new WP_Query( [ 'posts_per_page' => $per_page, 'paged' => $page, 'no_found_rows' => false ] + $args );
        $posts = $query->posts;
        $total = (int) $query->found_posts;
        if ( ! $posts && $page > 1 ) {
            // WP_Query leaves found_posts at 0 when the page is empty: count on its own.
            $total = (int) ( new WP_Query( [ 'fields' => 'ids', 'posts_per_page' => 1, 'no_found_rows' => false, 'update_post_meta_cache' => false ] + $args ) )->found_posts;
        }
    } else {
        $ids = cowboy_mcp_forms_ninja_search_ids( $args, $fields, $search );
        if ( is_wp_error( $ids ) ) {
            return $ids;
        }
        $total = count( $ids );
        $posts = [];
        foreach ( array_slice( $ids, ( $page - 1 ) * $per_page, $per_page ) as $id ) {
            $post = get_post( $id );
            if ( $post instanceof WP_Post ) {
                $posts[] = $post;
            }
        }
    }

    $entries = [];
    foreach ( (array) $posts as $post ) {
        if ( $post instanceof WP_Post ) {
            $entries[] = cowboy_mcp_forms_ninja_shape( (string) $form_id, $fields, $post, false );
        }
    }
    return [ 'entries' => $entries, 'total' => $total ];
}

/**
 * The ids (newest first) of the submissions matching $args whose returned field values contain
 * $search, case-insensitively and literally. Stored meta holds values this tool never returns:
 * password fields (Ninja's Save action skips them, but update_field_value() stores anything and a
 * Repeatable Fieldset keeps its password children), fields since removed and add-on extras; it is
 * also HTML-encoded and, for lists and fieldsets, serialized. So SQL only narrows the candidates
 * (LIKE, which core escapes, on the returned fields' meta, with the term as typed and as Ninja
 * encodes it) and the match itself runs on the values wp_forms_get_entry would return. At most
 * $cap candidates are read, $batch at a time; past $cap the search stops with a refusal that asks
 * for a date range.
 */
function cowboy_mcp_forms_ninja_search_ids( array $args, array $fields, string $search, int $batch = 500, int $cap = COWBOY_MCP_FORMS_NINJA_SEARCH_CAP ): array|WP_Error {
    $keys  = [];
    $terms = [ $search ];
    foreach ( $fields as $field ) {
        if ( 'password' === cowboy_mcp_forms_kind( 'ninja-forms', $field['def'] ) ) {
            continue;
        }
        $keys[] = '_field_' . $field['id'];
        // A choice is stored as its value but matched by its label too: a label hit adds its value.
        $defs = 'repeater' === $field['def']['type'] ? (array) ( $field['settings']['fields'] ?? [] ) : [ $field['settings'] ];
        foreach ( $defs as $def ) {
            foreach ( is_array( $def ) ? cowboy_mcp_forms_ninja_choices( $def ) : [] as $value => $label ) {
                if ( false !== mb_stripos( $label, $search, 0, 'UTF-8' ) ) {
                    $terms[] = (string) $value;
                }
            }
        }
    }
    if ( ! $keys ) {
        return [];
    }
    $likes = [ 'relation' => 'OR' ];
    foreach ( array_unique( $terms ) as $term ) {
        foreach ( array_unique( [ $term, htmlspecialchars( $term, ENT_QUOTES, 'UTF-8', true ) ] ) as $variant ) {
            $likes[] = [ 'key' => $keys, 'compare_key' => 'IN', 'value' => $variant, 'compare' => 'LIKE' ];
        }
    }
    $args['meta_query'] = [ 'relation' => 'AND', $args['meta_query'][0], $likes ]; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- the returned fields' meta only.
    $query              = new WP_Query( [ 'fields' => 'ids', 'posts_per_page' => $cap + 1, 'no_found_rows' => true, 'update_post_meta_cache' => false ] + $args );
    $ids                = array_map( 'intval', (array) $query->posts );
    if ( count( $ids ) > $cap ) {
        return new WP_Error( 'search_too_broad', sprintf( 'Too many entries contain this text to check them all (more than %d). Narrow the search with since and until.', $cap ) );
    }

    $found = [];
    foreach ( array_chunk( $ids, max( 1, $batch ) ) as $chunk ) {
        update_meta_cache( 'post', $chunk );
        foreach ( $chunk as $id ) {
            foreach ( cowboy_mcp_forms_ninja_search_values( $fields, $id ) as $text ) {
                if ( false !== mb_stripos( $text, $search, 0, 'UTF-8' ) ) {
                    $found[] = $id;
                    break;
                }
            }
        }
        wp_cache_delete_multiple( $chunk, 'post_meta' );   // a broad search would otherwise leave every candidate's meta cached
    }
    return $found;
}

/** The texts a search may match in one submission: stored and displayed values of the returned fields. */
function cowboy_mcp_forms_ninja_search_values( array $fields, int $post_id ): array {
    $texts = [];
    $add   = static function ( mixed $value ) use ( &$texts ): void {
        if ( is_array( $value ) ) {
            array_walk_recursive( $value, static function ( $item ) use ( &$texts ) {
                if ( is_scalar( $item ) && '' !== (string) $item ) {
                    $texts[] = (string) $item;
                }
            } );
        } elseif ( is_scalar( $value ) && '' !== (string) $value ) {
            $texts[] = (string) $value;
        }
    };
    foreach ( $fields as $field ) {
        $kind = cowboy_mcp_forms_kind( 'ninja-forms', $field['def'] );
        if ( 'password' === $kind ) {
            continue;
        }
        $raw   = get_post_meta( $post_id, '_field_' . $field['id'], true );
        $files = [];
        if ( 'repeater' === $field['def']['type'] ) {
            foreach ( cowboy_mcp_forms_ninja_repeater_rows( $field['settings'], $raw ) as $row ) {
                foreach ( $row as [ , , $cell_kind, $cell, $child ] ) {
                    $add( cowboy_mcp_forms_ninja_decode( $cell ) );
                    $add( cowboy_mcp_forms_ninja_value( $child, $cell, $cell_kind, $field['id'], $files ) );
                }
            }
            continue;
        }
        $add( cowboy_mcp_forms_ninja_decode( $raw ) );
        $add( cowboy_mcp_forms_ninja_value( $field['settings'], $raw, $kind, $field['id'], $files ) );
    }
    return $texts;
}

/** wp_forms_get_entry for Ninja Forms: one entry with files. */
function cowboy_mcp_forms_ninja_entry( string $entry_id ): array|WP_Error {
    $missing = new WP_Error( 'unknown_entry', sprintf( 'No entry %s in Ninja Forms. Entries are listed by wp_forms_list_entries.', $entry_id ) );
    if ( 1 !== preg_match( '/^[1-9][0-9]{0,18}\z/', $entry_id ) ) {
        return $missing;
    }
    $post = get_post( (int) $entry_id );
    if ( ! $post instanceof WP_Post || 'nf_sub' !== $post->post_type || ! in_array( $post->post_status, COWBOY_MCP_FORMS_NINJA_STATUSES['all'], true ) ) {
        return $missing;
    }
    $form = get_post_meta( $post->ID, '_form_id', true );
    $form = cowboy_mcp_forms_ninja_listed_form( is_scalar( $form ) ? trim( (string) $form ) : '' );
    if ( null === $form ) {
        return $missing;
    }
    return cowboy_mcp_forms_ninja_shape( (string) $form, cowboy_mcp_forms_ninja_fields( $form ), $post, true );
}

/**
 * One nf_sub post in the shared entry shape: only the form's fields are read (never other meta
 * such as add-on extras or fields since removed) and password fields are skipped before their
 * meta is touched. Ninja keeps no IP, user agent, page or location (research § Ninja A).
 */
function cowboy_mcp_forms_ninja_shape( string $form_id, array $fields, WP_Post $post, bool $with_files ): array {
    $out   = [];
    $files = [];
    foreach ( $fields as $field ) {
        $kind = cowboy_mcp_forms_kind( 'ninja-forms', $field['def'] );
        if ( 'password' === $kind ) {
            continue;
        }
        $out[] = [
            'id'    => $field['id'],
            'label' => '' === $field['label'] ? $field['id'] : $field['label'],
            'kind'  => $kind,
            'value' => cowboy_mcp_forms_ninja_value( $field['settings'], get_post_meta( $post->ID, '_field_' . $field['id'], true ), $kind, $field['id'], $files ),
        ];
    }
    $created = (string) $post->post_date_gmt;
    if ( '' === trim( $created ) || str_starts_with( $created, '0000-00-00' ) ) {
        $local   = trim( (string) $post->post_date );
        $created = '' === $local || str_starts_with( $local, '0000-00-00' ) ? '' : (string) get_gmt_from_date( $local, 'Y-m-d H:i:s' );
    }
    return cowboy_mcp_forms_entry_shape(
        'ninja-forms',
        $form_id,
        (string) $post->ID,
        $created,
        'trash' === $post->post_status ? 'trash' : 'active',
        $out,
        [ 'ip' => null, 'user_agent' => null, 'user_id' => $post->post_author, 'page_url' => null, 'location' => null ],
        $with_files ? $files : null
    );
}

/**
 * One field's stored value as text or a list of labels, decoded once as Ninja does on read
 * (WPN_Helper::decode_submission_value(), includes/Helper.php:426-439): Repeatable Fieldsets as
 * one line per repeat; uploads as file names (the files appended to $files as {field, name, type,
 * url}); a date's parts joined as Ninja shows them; choices mapped to their labels.
 */
function cowboy_mcp_forms_ninja_value( array $settings, mixed $raw, string $kind, string $id, array &$files ): mixed {
    $type = strtolower( trim( (string) ( is_scalar( $settings['type'] ?? null ) ? $settings['type'] : '' ) ) );
    if ( 'repeater' === $type ) {
        return cowboy_mcp_forms_ninja_repeater_text( $settings, $raw, $id, $files );
    }
    $raw    = cowboy_mcp_forms_ninja_decode( $raw );
    $labels = cowboy_mcp_forms_ninja_choices( $settings );
    if ( $labels && is_string( $raw ) && is_serialized( $raw ) ) {
        // Older list values were saved as a serialized string (Admin/UserDataRequests.php:121-132).
        $raw = @unserialize( trim( $raw ), [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
    }
    if ( 'file' === $kind ) {
        $urls = [];
        if ( is_array( $raw ) ) {
            array_walk_recursive( $raw, static function ( $url ) use ( &$urls ) {
                if ( is_string( $url ) && '' !== trim( $url ) ) {
                    $urls[] = trim( $url );
                }
            } );
        } elseif ( is_string( $raw ) && '' !== trim( $raw ) ) {
            $urls = [ trim( $raw ) ];
        }
        $names = [];
        foreach ( $urls as $url ) {
            $path    = (string) wp_parse_url( $url, PHP_URL_PATH );
            $name    = rawurldecode( wp_basename( '' !== $path ? $path : $url ) );
            $names[] = $name;
            $files[] = [ 'field' => $id, 'name' => $name, 'type' => (string) ( wp_check_filetype( $name )['type'] ?: '' ), 'url' => $url ];
        }
        return 1 === count( $names ) ? $names[0] : $names;
    }
    if ( 'date' === $type && is_array( $raw ) && method_exists( 'NF_Fields_Date', 'combine_value_parts' ) ) {
        return NF_Fields_Date::combine_value_parts( $raw, ! empty( $settings['hours_24'] ), is_scalar( $settings['date_mode'] ?? null ) ? (string) $settings['date_mode'] : '' );
    }
    if ( $labels ) {
        if ( is_array( $raw ) && cowboy_mcp_forms_is_scalar_list( $raw ) ) {
            return array_map( static fn( $v ): string => $labels[ (string) $v ] ?? (string) $v, $raw );
        }
        if ( is_scalar( $raw ) ) {
            return $labels[ (string) $raw ] ?? (string) $raw;
        }
    }
    return $raw;
}

/** A stored value with HTML entities decoded once, per item for arrays (Helper.php:426-439). */
function cowboy_mcp_forms_ninja_decode( mixed $value ): mixed {
    if ( is_array( $value ) ) {
        return array_map( 'cowboy_mcp_forms_ninja_decode', $value );
    }
    return is_string( $value ) ? html_entity_decode( $value, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : $value;
}

/** A list field's value => label map from its `options` [{label, value}]. */
function cowboy_mcp_forms_ninja_choices( array $settings ): array {
    $map = [];
    foreach ( (array) ( $settings['options'] ?? [] ) as $option ) {
        if ( is_array( $option ) && isset( $option['value'] ) && is_scalar( $option['value'] ) ) {
            $label                               = is_scalar( $option['label'] ?? null ) ? (string) $option['label'] : (string) $option['value'];
            $map[ (string) $option['value'] ] = html_entity_decode( wp_strip_all_tags( $label ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
        }
    }
    return $map;
}

/**
 * A Repeatable Fieldset's stored value as repeats (in order) of cells [child id, label, kind,
 * raw cell, child settings], children in definition order. The value is keyed
 * "<child id>_<repeat>" with the child id everything before the last underscore
 * (resolve_repeater_child_id(), includes/AJAX/Controllers/Submission.php:1023-1036), each item
 * {id, value[, files]} (Handlers/FieldsetRepeater.php:504-519). Each child is kinded by its own
 * type; password children, and keys that name no child of the current definition, are never read.
 */
function cowboy_mcp_forms_ninja_repeater_rows( array $settings, mixed $raw ): array {
    if ( is_string( $raw ) && is_serialized( $raw ) ) {
        $raw = @unserialize( trim( $raw ), [ 'allowed_classes' => false ] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
    }
    if ( ! is_array( $raw ) ) {
        return [];
    }
    $children = [];
    foreach ( (array) ( $settings['fields'] ?? [] ) as $child ) {
        if ( ! is_array( $child ) || ! is_scalar( $child['id'] ?? null ) || '' === (string) $child['id'] ) {
            continue;
        }
        $type = strtolower( trim( (string) ( is_scalar( $child['type'] ?? null ) ? $child['type'] : '' ) ) );
        if ( in_array( $type, COWBOY_MCP_FORMS_NINJA_SKIP, true ) ) {
            continue;
        }
        $children[ (string) $child['id'] ] = [ $child, cowboy_mcp_forms_ninja_label( $child ), cowboy_mcp_forms_kind( 'ninja-forms', cowboy_mcp_forms_ninja_def( $child, false ) ) ];
    }
    $rows = [];
    foreach ( $raw as $key => $item ) {
        $key = (string) $key;
        $cut = strrpos( $key, '_' );
        if ( false === $cut || ! ctype_digit( substr( $key, $cut + 1 ) ) ) {
            continue;
        }
        $child_id = substr( $key, 0, $cut );
        if ( ! isset( $children[ $child_id ] ) || 'password' === $children[ $child_id ][2] ) {
            continue;
        }
        if ( is_array( $item ) && ! empty( $item['files'] ) && is_array( $item['files'] ) ) {
            $cell = [];
            foreach ( $item['files'] as $file ) {
                if ( is_array( $file ) && is_string( $file['data']['file_url'] ?? null ) ) {
                    $cell[] = $file['data']['file_url'];
                }
            }
        } else {
            $cell = is_array( $item ) ? ( $item['value'] ?? '' ) : $item;
        }
        $rows[ (int) substr( $key, $cut + 1 ) ][ $child_id ] = $cell;
    }
    ksort( $rows );
    $out = [];
    foreach ( $rows as $cells ) {
        $row = [];
        foreach ( $children as $child_id => [ $child, $label, $kind ] ) {
            if ( array_key_exists( $child_id, $cells ) ) {
                $row[] = [ $child_id, $label, $kind, $cells[ $child_id ], $child ];
            }
        }
        $out[] = $row;
    }
    return $out;
}

/**
 * A Repeatable Fieldset as text: one repeat per line, "Label: value, …". Each cell is converted
 * and masked by its own child's kind, so the whole stays free text; password children are never read.
 */
function cowboy_mcp_forms_ninja_repeater_text( array $settings, mixed $raw, string $id, array &$files ): string {
    $lines = [];
    foreach ( cowboy_mcp_forms_ninja_repeater_rows( $settings, $raw ) as $row ) {
        $cells = [];
        foreach ( $row as [ $child_id, $label, $kind, $cell, $child ] ) {
            $value = cowboy_mcp_forms_value( cowboy_mcp_forms_ninja_value( $child, $cell, $kind, $id, $files ), $kind )['value'];
            $text  = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
            if ( '' !== trim( $text ) ) {
                $cells[] = ( '' === $label ? $child_id : $label ) . ': ' . $text;
            }
        }
        if ( $cells ) {
            $lines[] = implode( ', ', $cells );
        }
    }
    return implode( "\n", $lines );
}
