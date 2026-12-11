<?php
/**
 * Forms domain: the Gravity Forms adapter. Reads go through GFAPI only (never Gravity's own
 * abilities, which write telemetry on every run); none of the calls used here sets is_read.
 */

defined( 'ABSPATH' ) || exit;

function cowboy_mcp_forms_gravity_adapter(): ?array {
    if ( ! class_exists( 'GFAPI' ) ) {
        return null;
    }
    $version = class_exists( 'GFForms' ) && is_string( GFForms::$version ?? null ) ? GFForms::$version : 'unknown';
    return [
        'label'          => 'Gravity Forms',
        'version'        => $version,
        'stores_entries' => true,
        'why_not'        => null,
        'forms'          => 'cowboy_mcp_forms_gravity_forms',
        'entries'        => 'cowboy_mcp_forms_gravity_entries',
        'entry'          => 'cowboy_mcp_forms_gravity_entry',
    ];
}

const COWBOY_MCP_FORMS_GRAVITY_SKIP = [ 'html', 'section', 'page', 'captcha', 'honeypot', 'submit' ];

/** Entry statuses Gravity Forms stores (gf_entry.status). */
const COWBOY_MCP_FORMS_GRAVITY_STATUSES = [ 'active', 'spam', 'trash' ];

/**
 * A form's value-holding fields, in form order: [[GF_Field, label, field_def]]. Display-only
 * fields (html, section, page, captcha, honeypot, submit) are skipped. Shared by the forms
 * listing and the entries so their kinds always match. A field flagged as personal data, or one
 * visitors never see (visibility hidden or administrative), is hidden unless its type says more.
 * Also takes a repeater's sub-fields as ['fields' => $repeater->fields].
 */
function cowboy_mcp_forms_gravity_fields( array $form ): array {
    $out = [];
    foreach ( (array) ( $form['fields'] ?? [] ) as $field ) {
        if ( ! is_object( $field ) ) {
            continue;
        }
        $type = (string) ( $field->type ?? '' );
        if ( '' === $type || ! empty( $field->displayOnly ) || in_array( $type, COWBOY_MCP_FORMS_GRAVITY_SKIP, true ) ) {
            continue;
        }
        $label = (string) ( $field->adminLabel ?? '' );
        if ( '' === $label ) {
            $label = (string) ( $field->label ?? '' );
        }
        $out[] = [ $field, $label, [
            'type'       => $type,
            'input_type' => (string) ( $field->inputType ?? '' ),
            'personal'   => ! empty( $field->personalDataErase ) || in_array( (string) ( $field->visibility ?? '' ), [ 'hidden', 'administrative' ], true ),
            'names'      => [ $label, (string) ( $field->label ?? '' ) ],
        ] ];
    }
    return $out;
}

function cowboy_mcp_forms_gravity_forms(): array {
    $out = [];
    foreach ( GFAPI::get_forms( null, false ) as $form ) {
        if ( ! is_array( $form ) || empty( $form['id'] ) ) {
            continue;
        }
        $fields = [];
        foreach ( cowboy_mcp_forms_gravity_fields( $form ) as [ $field, $label, $def ] ) {
            $item = cowboy_mcp_forms_field_item( 'gravityforms', (string) $field->id, $label, $def );
            if ( null !== $item ) {
                $fields[] = $item;
            }
        }
        $out[] = [
            'id'      => (string) $form['id'],
            'title'   => (string) ( $form['title'] ?? '' ),
            'entries' => cowboy_mcp_forms_gravity_count( (int) $form['id'] ),
            'fields'  => $fields,
        ];
    }
    return $out;
}

function cowboy_mcp_forms_gravity_count( int $form_id ): int {
    $total = 0;
    GFAPI::get_entry_ids( $form_id, [ 'status' => 'active' ], null, [ 'offset' => 0, 'page_size' => 1 ], $total );
    return (int) $total;
}

/**
 * A form wp_forms_list lists (exists, not in the trash), or null. $id must be all digits:
 * GFAPI::get_form() absint()s, so "12abc" would otherwise read form 12.
 */
function cowboy_mcp_forms_gravity_listed_form( string $id ): ?array {
    if ( 1 !== preg_match( '/^[1-9][0-9]{0,9}\z/', $id ) ) {
        return null;
    }
    $form = GFAPI::get_form( (int) $id );
    return is_array( $form ) && empty( $form['is_trash'] ) ? $form : null;
}

/** wp_forms_list_entries for Gravity Forms: {entries, total}, newest (highest id) first. */
function cowboy_mcp_forms_gravity_entries( array $q ): array|WP_Error {
    $form_id = (string) $q['form_id'];
    $form    = cowboy_mcp_forms_gravity_listed_form( $form_id );
    if ( null === $form ) {
        return new WP_Error( 'unknown_form', sprintf( 'No form %s in Gravity Forms. Forms are listed by wp_forms_list.', $form_id ) );
    }

    $criteria = [ 'status' => 'all' === $q['status'] ? COWBOY_MCP_FORMS_GRAVITY_STATUSES : (string) $q['status'] ];
    // GF_Query reads start_date / end_date as site-local and converts them with
    // get_gmt_from_date(); it silently drops a date it can't parse. Our bounds are validated UTC,
    // so hand GF their site-local form and its conversion lands back on them exactly.
    foreach ( [ 'since' => 'start_date', 'until' => 'end_date' ] as $ours => $theirs ) {
        if ( null === $q[ $ours ] ) {
            continue;
        }
        $criteria[ $theirs ] = get_date_from_gmt( (string) $q[ $ours ], 'Y-m-d H:i:s' );
    }
    if ( null !== $q['search'] && '' !== $q['search'] ) {
        // An empty key is Gravity's search across every field value. GF wraps the value in %…%
        // for LIKE without escaping it: % and _ must match themselves, not act as wildcards.
        global $wpdb;
        $criteria['field_filters'] = [ 'mode' => 'all', [ 'key' => 0, 'operator' => 'contains', 'value' => $wpdb->esc_like( (string) $q['search'] ) ] ];
    }
    $per_page = max( 1, (int) $q['per_page'] );   // page_size 0 would drop the LIMIT
    $total    = 0;
    $rows     = GFAPI::get_entries(
        (int) $form['id'],
        $criteria,
        [ 'key' => 'id', 'direction' => 'DESC', 'is_numeric' => true ],
        [ 'offset' => ( max( 1, (int) $q['page'] ) - 1 ) * $per_page, 'page_size' => $per_page ],
        $total
    );
    if ( is_wp_error( $rows ) ) {
        return new WP_Error( 'vendor_error', 'Could not read the Gravity Forms entries: ' . Cowboy_MCP_Security::scrub_secrets( $rows->get_error_message() ) );
    }

    $entries = [];
    foreach ( (array) $rows as $row ) {
        if ( is_array( $row ) ) {
            $entries[] = cowboy_mcp_forms_gravity_shape( $form, $row, false );
        }
    }
    return [ 'entries' => $entries, 'total' => (int) $total ];
}

/** wp_forms_get_entry for Gravity Forms: one entry with files. */
function cowboy_mcp_forms_gravity_entry( string $entry_id ): array|WP_Error {
    $missing = new WP_Error( 'unknown_entry', sprintf( 'No entry %s in Gravity Forms. Entries are listed by wp_forms_list_entries.', $entry_id ) );
    if ( 1 !== preg_match( '/^[1-9][0-9]{0,18}\z/', $entry_id ) ) {
        return $missing;
    }
    $entry = GFAPI::get_entry( (int) $entry_id );
    if ( ! is_array( $entry ) ) {
        return $missing;
    }
    $form = cowboy_mcp_forms_gravity_listed_form( (string) ( $entry['form_id'] ?? '' ) );
    if ( null === $form ) {
        return $missing;
    }
    return cowboy_mcp_forms_gravity_shape( $form, $entry, true );
}

/** One GF entry array in the shared entry shape (files only for wp_forms_get_entry). */
function cowboy_mcp_forms_gravity_shape( array $form, array $entry, bool $with_files ): array {
    $fields = [];
    $files  = [];
    foreach ( cowboy_mcp_forms_gravity_fields( $form ) as [ $field, $label, $def ] ) {
        $kind = cowboy_mcp_forms_kind( 'gravityforms', $def );
        if ( 'password' === $kind ) {
            continue;   // never read: Gravity decrypts stored passwords on read
        }
        $fields[] = [
            'id'    => (string) $field->id,
            'label' => '' === $label ? (string) $field->id : $label,
            'kind'  => $kind,
            'value' => cowboy_mcp_forms_gravity_value( $field, $entry, $kind, $files ),
        ];
    }
    $status = (string) ( $entry['status'] ?? '' );
    return cowboy_mcp_forms_entry_shape(
        'gravityforms',
        (string) $form['id'],
        (string) ( $entry['id'] ?? '' ),
        (string) ( $entry['date_created'] ?? '' ),
        $status,
        $fields,
        [
            'ip'         => $entry['ip'] ?? null,
            'user_agent' => $entry['user_agent'] ?? null,
            'user_id'    => $entry['created_by'] ?? null,
            'page_url'   => $entry['source_url'] ?? null,
            'location'   => null,
        ],
        $with_files ? $files : null
    );
}

/**
 * One field's raw value from a GF entry, as text or a list of labels: composites (name, address,
 * product) as their sub-input values; checkbox / multiselect as choice labels; consent as the
 * checked flag (.1); credit card as "<type> ending <last 4>" (Gravity keeps only .1 = last four
 * padded with X and .4 = card type); a list field's rows one per line; uploads as file names, the
 * files themselves appended to $files as {field, name, type, url}.
 */
function cowboy_mcp_forms_gravity_value( object $field, array $entry, string $kind, array &$files ): mixed {
    $id         = (string) $field->id;
    $type       = (string) ( $field->type ?? '' );
    $input_type = method_exists( $field, 'get_input_type' ) ? (string) $field->get_input_type() : $type;
    $raw        = $entry[ $id ] ?? '';

    if ( 'creditcard' === $type ) {
        $last4 = preg_match( '/([0-9]{4})\z/', (string) ( $entry[ $id . '.1' ] ?? '' ), $m ) ? $m[1] : '';
        $card  = trim( (string) ( $entry[ $id . '.4' ] ?? '' ) );
        return trim( $card . ( '' !== $last4 ? ' ending ' . $last4 : '' ) );
    }

    if ( 'file' === $kind ) {
        $names = [];
        foreach ( cowboy_mcp_forms_gravity_file_urls( $raw, $input_type ) as $url ) {
            $path = (string) wp_parse_url( $url, PHP_URL_PATH );
            $name = rawurldecode( wp_basename( '' !== $path ? $path : $url ) );
            $names[] = $name;
            $files[] = [ 'field' => $id, 'name' => $name, 'type' => (string) ( wp_check_filetype( $name )['type'] ?: '' ), 'url' => $url ];
        }
        return 1 === count( $names ) ? $names[0] : $names;
    }

    if ( 'list' === $input_type ) {
        return cowboy_mcp_forms_gravity_list_text( $raw );
    }

    if ( is_array( $field->fields ?? null ) ) {
        return cowboy_mcp_forms_gravity_repeater_text( $field, $raw, $files );
    }

    $inputs = method_exists( $field, 'get_entry_inputs' ) ? $field->get_entry_inputs() : ( $field->inputs ?? null );
    if ( is_array( $inputs ) && $inputs ) {
        if ( 'consent' === $type ) {
            return (string) ( $entry[ $id . '.1' ] ?? '' );
        }
        $parts = [];
        foreach ( $inputs as $input ) {
            $input_id = (string) ( is_array( $input ) ? ( $input['id'] ?? '' ) : '' );
            $value    = '' === $input_id ? '' : ( $entry[ $input_id ] ?? '' );
            if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
                $parts[ $input_id ] = (string) $value;
            }
        }
        if ( 'checkbox' === $input_type ) {
            return array_values( array_map( static fn( string $v ): string => cowboy_mcp_forms_gravity_choice_text( $field, $v ), $parts ) );
        }
        return $parts;
    }

    if ( is_string( $raw ) && in_array( $input_type, [ 'multiselect', 'multi_choice', 'image_choice' ], true ) ) {
        $list = str_starts_with( ltrim( $raw ), '[' ) ? json_decode( $raw, true ) : ( '' === $raw ? [] : explode( ',', $raw ) );
        $list = is_array( $list ) ? array_filter( $list, 'is_scalar' ) : [ $raw ];
        return array_values( array_map( static fn( $v ): string => cowboy_mcp_forms_gravity_choice_text( $field, (string) $v ), $list ) );
    }
    if ( is_string( $raw ) && in_array( $input_type, [ 'radio', 'select' ], true ) ) {
        return cowboy_mcp_forms_gravity_choice_text( $field, $raw );
    }
    return $raw;
}

/**
 * A repeater's items (hydrated by GF as [index => [sub-field or input id => value]]) as text:
 * one item per line, "Label: value, …". Each sub-field is converted and masked by its own kind,
 * so the whole stays free text; password sub-fields are skipped (GF decrypts only top-level
 * passwords, so a stored one would come back as ciphertext or plain text). Nested repeaters
 * recurse; sub-field uploads join $files.
 */
function cowboy_mcp_forms_gravity_repeater_text( object $repeater, mixed $items, array &$files ): string {
    if ( ! is_array( $items ) ) {
        return '';
    }
    $subs  = cowboy_mcp_forms_gravity_fields( [ 'fields' => $repeater->fields ] );
    $lines = [];
    foreach ( $items as $item ) {
        if ( ! is_array( $item ) ) {
            continue;
        }
        $cells = [];
        foreach ( $subs as [ $sub, $label, $def ] ) {
            $kind = cowboy_mcp_forms_kind( 'gravityforms', $def );
            if ( 'password' === $kind ) {
                continue;
            }
            $value = cowboy_mcp_forms_gravity_value( $sub, $item, $kind, $files );
            if ( is_array( $sub->fields ?? null ) ) {
                $text = str_replace( "\n", '; ', (string) $value );   // a nested repeater's lines
            } else {
                $value = cowboy_mcp_forms_value( $value, $kind )['value'];   // masked by the sub-field's kind
                $text  = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
            }
            if ( '' !== trim( $text ) ) {
                $cells[] = ( '' === $label ? (string) $sub->id : $label ) . ': ' . $text;
            }
        }
        if ( $cells ) {
            $lines[] = implode( ', ', $cells );
        }
    }
    return implode( "\n", $lines );
}

/** A choice's label for its stored value (the value itself when no choice matches). */
function cowboy_mcp_forms_gravity_choice_text( object $field, string $value ): string {
    foreach ( (array) ( $field->choices ?? [] ) as $choice ) {
        if ( is_array( $choice ) && isset( $choice['value'] ) && (string) $choice['value'] === $value ) {
            return wp_specialchars_decode( (string) ( $choice['text'] ?? $value ), ENT_QUOTES );
        }
    }
    return $value;
}

/**
 * Upload URLs in a stored value: a fileupload holds one URL, or a JSON list of URLs when it takes
 * several files; a post_image holds "url|:|title|:|caption|:|description|:|alt".
 */
function cowboy_mcp_forms_gravity_file_urls( mixed $raw, string $input_type ): array {
    if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
        return [];
    }
    $raw = trim( $raw );
    if ( 'post_image' === $input_type ) {
        $raw = explode( '|:|', $raw )[0];
    }
    $list = str_starts_with( $raw, '[' ) ? json_decode( $raw, true ) : [ $raw ];
    if ( ! is_array( $list ) ) {
        return [];
    }
    return array_values( array_filter( array_map( static fn( $u ): string => is_string( $u ) ? trim( $u ) : '', $list ), 'strlen' ) );
}

/**
 * A list field's value (serialized rows) as text: one row per line; a row with columns as
 * "Column: value, …" (empty cells left out).
 */
function cowboy_mcp_forms_gravity_list_text( mixed $raw ): string {
    if ( ! is_string( $raw ) || '' === $raw ) {
        return '';
    }
    $rows = cowboy_mcp_forms_gravity_unserialize( $raw );
    if ( ! is_array( $rows ) ) {
        return is_scalar( $rows ) ? (string) $rows : '';
    }
    $lines = [];
    foreach ( $rows as $row ) {
        if ( is_array( $row ) ) {
            $cells = [];
            foreach ( $row as $column => $cell ) {
                if ( is_scalar( $cell ) && '' !== trim( (string) $cell ) ) {
                    $cells[] = ( is_string( $column ) ? $column . ': ' : '' ) . trim( (string) $cell );
                }
            }
            $line = implode( ', ', $cells );
        } else {
            $line = is_scalar( $row ) ? trim( (string) $row ) : '';
        }
        if ( '' !== $line ) {
            $lines[] = $line;
        }
    }
    return implode( "\n", $lines );
}

/**
 * A serialized stored value unserialized without objects (allowed_classes false); anything else
 * as given. GFCommon::maybe_unserialize() does exactly this but exists only since GF 3.1.1.
 * $vendor_helper false forces the fallback (harness).
 */
function cowboy_mcp_forms_gravity_unserialize( string $raw, bool $vendor_helper = true ): mixed {
    if ( $vendor_helper && method_exists( 'GFCommon', 'maybe_unserialize' ) ) {
        return GFCommon::maybe_unserialize( $raw );
    }
    if ( ! is_serialized( $raw ) ) {
        return $raw;
    }
    return @unserialize( trim( $raw ), [ 'allowed_classes' => false ] );   // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
}
