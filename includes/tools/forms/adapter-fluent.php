<?php
/**
 * Forms adapter: Fluent Forms, by direct queries on its own tables (database/Migrations/*.php).
 * Never its services: SubmissionService::find() marks entries read, Acl::verify() can end the
 * request, paginateEntries() takes paging from the HTTP request. Nothing here writes.
 */

defined( 'ABSPATH' ) || exit;

function cowboy_mcp_forms_fluent_adapter(): ?array {
    if ( ! defined( 'FLUENTFORM' ) ) {
        return null;
    }
    return [
        'label'          => 'Fluent Forms',
        'version'        => defined( 'FLUENTFORM_VERSION' ) ? (string) FLUENTFORM_VERSION : 'unknown',
        'stores_entries' => true,
        'why_not'        => null,
        'forms'          => 'cowboy_mcp_forms_fluent_forms',
        'entries'        => 'cowboy_mcp_forms_fluent_entries',
        'entry'          => 'cowboy_mcp_forms_fluent_entry',
    ];
}

/** Elements with a name that hold no submitted value: captchas, buttons, layout and hooks. */
const COWBOY_MCP_FORMS_FLUENT_SKIP = [ 'recaptcha', 'hcaptcha', 'turnstile', 'custom_submit_button', 'save_progress_button', 'button', 'custom_html', 'section_break', 'form_step', 'shortcode', 'action_hook' ];

/**
 * Repeater elements: Pro's repeater_field and the repeater_container (rows of cells) and the legacy
 * input_repeat (columns of cells). Any other element with a password inside it is dropped whole.
 */
const COWBOY_MCP_FORMS_FLUENT_REPEATERS = [ 'repeater_field', 'repeater_container', 'input_repeat' ];

/**
 * Elements a repeater_container may hold that render no input control, so take no cell: layout,
 * captchas, shortcodes, hooks and buttons (the same list the walk skips).
 */
const COWBOY_MCP_FORMS_FLUENT_NO_CONTROL = COWBOY_MCP_FORMS_FLUENT_SKIP;

/** Most search candidates read before the search gives up and asks for a date range. */
const COWBOY_MCP_FORMS_FLUENT_SEARCH_CAP = 20000;

const COWBOY_MCP_FORMS_FLUENT_TABLES_MISSING = 'Fluent Forms is active but its database tables are missing. Deactivate and reactivate Fluent Forms to create them.';

/** Every form with its input fields (from the form_fields JSON) and active submission count. */
function cowboy_mcp_forms_fluent_forms(): array {
    if ( ! cowboy_mcp_forms_fluent_tables_exist() ) {
        throw new RuntimeException( esc_html( COWBOY_MCP_FORMS_FLUENT_TABLES_MISSING ) );
    }
    global $wpdb;
    $forms  = cowboy_mcp_forms_fluent_db( 'get_results', $wpdb->prepare( 'SELECT id, title, form_fields FROM %i ORDER BY id ASC', $wpdb->prefix . 'fluentform_forms' ) );
    $counts = cowboy_mcp_forms_fluent_counts();
    $out    = [];
    foreach ( (array) $forms as $row ) {
        $fields = [];
        foreach ( cowboy_mcp_forms_fluent_fields( $row ) as $field ) {
            $item = cowboy_mcp_forms_field_item( 'fluentform', $field['id'], $field['label'], $field['def'] );
            if ( null !== $item ) {
                $fields[] = $item;
            }
        }
        $out[] = [
            'id'      => (string) $row['id'],
            'title'   => (string) $row['title'],
            'entries' => (int) ( $counts[ (int) $row['id'] ] ?? 0 ),
            'fields'  => $fields,
        ];
    }
    return $out;
}

/**
 * True when Fluent's forms and submissions tables exist. Fluent creates them on activation
 * (database/DBMigrator.php); a site where that never ran would otherwise get a wpdb error.
 */
function cowboy_mcp_forms_fluent_tables_exist(): bool {
    global $wpdb;
    $have = (array) $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'fluentform_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- table lookup, read-only.
    return in_array( $wpdb->prefix . 'fluentform_forms', $have, true ) && in_array( $wpdb->prefix . 'fluentform_submissions', $have, true );
}

/**
 * One read on Fluent's tables ($method: get_results (rows as arrays), get_row, get_var or
 * get_col), with wpdb's own error output held back so no HTML reaches the response. A failed
 * query throws; the registry turns that into a tool error.
 */
function cowboy_mcp_forms_fluent_db( string $method, string $sql ): mixed {
    global $wpdb;
    $quiet  = $wpdb->suppress_errors( true );
    $result = in_array( $method, [ 'get_results', 'get_row' ], true ) ? $wpdb->$method( $sql, ARRAY_A ) : $wpdb->$method( $sql );
    $error  = (string) $wpdb->last_error;
    $wpdb->suppress_errors( $quiet );
    if ( '' !== $error ) {
        // Keep the reason, never the statement: " near '…'" quotes the query, search text included.
        throw new RuntimeException( esc_html( 'database error: ' . preg_replace( "/ near '.*\\z/s", '', $error ) ) );
    }
    return $result;
}

/**
 * A form's value-holding fields in form order, each {id (attributes.name, the key its value is
 * stored under in `response`), label, def {type: element, input_type: attributes.type}, raw (the
 * field definition)}. $form is a fluentform_forms row (form_fields JSON {fields: [...]}).
 */
function cowboy_mcp_forms_fluent_fields( array $form ): array {
    $json = json_decode( (string) ( $form['form_fields'] ?? '' ), true );
    $out  = [];
    cowboy_mcp_forms_fluent_walk( is_array( $json ) && is_array( $json['fields'] ?? null ) ? $json['fields'] : [], $out );
    return $out;
}

/**
 * Collects the input fields of a form_fields list: containers recurse into columns[].fields
 * (app/Services/Parser/Extractor.php:87-109); a composite (name, address, repeater) is one
 * field under its own name, the key its submission data is stored under.
 */
function cowboy_mcp_forms_fluent_walk( array $list, array &$fields ): void {
    foreach ( $list as $field ) {
        if ( ! is_array( $field ) ) {
            continue;
        }
        $element = (string) ( $field['element'] ?? '' );
        if ( 'container' === $element ) {
            foreach ( (array) ( $field['columns'] ?? [] ) as $column ) {
                if ( is_array( $column ) && is_array( $column['fields'] ?? null ) ) {
                    cowboy_mcp_forms_fluent_walk( $column['fields'], $fields );
                }
            }
            continue;
        }
        $attributes = is_array( $field['attributes'] ?? null ) ? $field['attributes'] : [];
        $name       = is_scalar( $attributes['name'] ?? null ) ? (string) $attributes['name'] : '';
        if ( '' === $element || '' === $name || in_array( $element, COWBOY_MCP_FORMS_FLUENT_SKIP, true ) ) {
            continue;
        }
        $fields[] = [ 'id' => $name, 'label' => cowboy_mcp_forms_fluent_label( $field ), 'def' => cowboy_mcp_forms_fluent_def( $field ), 'raw' => $field ];
    }
}

/** A field's label: settings.admin_field_label, else settings.label (Extractor.php:224-250). */
function cowboy_mcp_forms_fluent_label( array $field ): string {
    $settings = is_array( $field['settings'] ?? null ) ? $field['settings'] : [];
    foreach ( [ 'admin_field_label', 'label' ] as $key ) {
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
 * A field's kind input: element and attributes.type (a text input typed password is a password).
 * Fail closed: an element this adapter doesn't read as a repeater but that has a password anywhere
 * inside its definition is treated as a password, so it is never listed, returned or searched.
 */
function cowboy_mcp_forms_fluent_def( array $field ): array {
    $attributes = is_array( $field['attributes'] ?? null ) ? $field['attributes'] : [];
    $element    = (string) ( $field['element'] ?? '' );
    $type       = is_scalar( $attributes['type'] ?? null ) ? (string) $attributes['type'] : '';
    if ( ! in_array( $element, COWBOY_MCP_FORMS_FLUENT_REPEATERS, true ) && cowboy_mcp_forms_fluent_has_password_inside( $field ) ) {
        $type = 'password';
    }
    $names = [ $attributes['name'] ?? null, cowboy_mcp_forms_fluent_label( $field ) ];
    return [ 'type' => $element, 'input_type' => $type, 'names' => array_filter( $names, 'is_scalar' ) ];
}

/** True when any definition nested inside $field (not $field itself) is a password input. */
function cowboy_mcp_forms_fluent_has_password_inside( array $field ): bool {
    foreach ( $field as $value ) {
        if ( ! is_array( $value ) ) {
            continue;
        }
        if ( 'input_password' === ( $value['element'] ?? null ) || ( is_array( $value['attributes'] ?? null ) && 'password' === strtolower( trim( (string) ( is_scalar( $value['attributes']['type'] ?? null ) ? $value['attributes']['type'] : '' ) ) ) ) ) {
            return true;
        }
        if ( cowboy_mcp_forms_fluent_has_password_inside( $value ) ) {
            return true;
        }
    }
    return false;
}

/** form_id => active submissions (read and unread; not spam, not trashed), one grouped query. */
function cowboy_mcp_forms_fluent_counts(): array {
    global $wpdb;
    $rows = cowboy_mcp_forms_fluent_db( 'get_results', $wpdb->prepare( 'SELECT form_id, COUNT(*) AS n FROM %i WHERE status NOT IN (%s, %s) GROUP BY form_id', $wpdb->prefix . 'fluentform_submissions', 'spam', 'trashed' ) );
    $out  = [];
    foreach ( (array) $rows as $row ) {
        $out[ (int) $row['form_id'] ] = (int) $row['n'];
    }
    return $out;
}

/** A fluentform_forms row by an all-digits id, or null. Every form is listed by wp_forms_list. */
function cowboy_mcp_forms_fluent_form( string $id ): ?array {
    if ( 1 !== preg_match( '/^[1-9][0-9]{0,9}\z/', $id ) ) {
        return null;
    }
    global $wpdb;
    $row = cowboy_mcp_forms_fluent_db( 'get_row', $wpdb->prepare( 'SELECT id, title, form_fields FROM %i WHERE id = %d', $wpdb->prefix . 'fluentform_forms', (int) $id ) );
    return is_array( $row ) ? $row : null;
}

/**
 * The prepared WHERE clause for one form's submissions: status (active = anything not spam or
 * trashed; Fluent's unread/read), and the date bounds. Fluent writes created_at in site-local
 * time (current_time('mysql'), SubmissionHandlerService.php:262), so our UTC bounds are turned
 * back into local time before they are compared.
 */
function cowboy_mcp_forms_fluent_where( int $form_id, array $q ): string {
    global $wpdb;
    $where = $wpdb->prepare( 'form_id = %d', $form_id );
    $where .= match ( (string) $q['status'] ) {
        'spam'  => $wpdb->prepare( ' AND status = %s', 'spam' ),
        'trash' => $wpdb->prepare( ' AND status = %s', 'trashed' ),
        'all'   => '',
        default => $wpdb->prepare( ' AND status NOT IN (%s, %s)', 'spam', 'trashed' ),
    };
    if ( null !== $q['since'] ) {
        $where .= $wpdb->prepare( ' AND created_at >= %s', get_date_from_gmt( (string) $q['since'], 'Y-m-d H:i:s' ) );
    }
    if ( null !== $q['until'] ) {
        $where .= $wpdb->prepare( ' AND created_at <= %s', get_date_from_gmt( (string) $q['until'], 'Y-m-d H:i:s' ) );
    }
    return $where;
}

/** wp_forms_list_entries for Fluent Forms: {entries, total}, newest (created_at, then id) first. */
function cowboy_mcp_forms_fluent_entries( array $q ): array|WP_Error {
    if ( ! cowboy_mcp_forms_fluent_tables_exist() ) {
        return new WP_Error( 'vendor_error', COWBOY_MCP_FORMS_FLUENT_TABLES_MISSING );
    }
    $form_id = (string) $q['form_id'];
    $form    = cowboy_mcp_forms_fluent_form( $form_id );
    if ( null === $form ) {
        return new WP_Error( 'unknown_form', sprintf( 'No form %s in Fluent Forms. Forms are listed by wp_forms_list.', $form_id ) );
    }

    global $wpdb;
    $table    = $wpdb->prefix . 'fluentform_submissions';
    $where    = cowboy_mcp_forms_fluent_where( (int) $form['id'], $q );
    $fields   = cowboy_mcp_forms_fluent_fields( $form );
    $per_page = max( 1, (int) $q['per_page'] );
    $offset   = ( max( 1, (int) $q['page'] ) - 1 ) * $per_page;
    $search   = null === $q['search'] ? '' : (string) $q['search'];

    if ( '' === $search ) {
        $total = (int) cowboy_mcp_forms_fluent_db( 'get_var', $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ', $table ) . $where );
        $rows  = cowboy_mcp_forms_fluent_db( 'get_results', $wpdb->prepare( 'SELECT * FROM %i WHERE ', $table ) . $where . $wpdb->prepare( ' ORDER BY created_at DESC, id DESC LIMIT %d OFFSET %d', $per_page, $offset ) );
    } else {
        $ids = cowboy_mcp_forms_fluent_search_ids( $table, $where, $fields, $search );
        if ( is_wp_error( $ids ) ) {
            return $ids;
        }
        $total = count( $ids );
        $page  = array_slice( $ids, $offset, $per_page );
        $rows  = [];
        if ( $page ) {
            $by_id = [];
            $found = cowboy_mcp_forms_fluent_db( 'get_results', $wpdb->prepare( 'SELECT * FROM %i WHERE id IN (' . implode( ', ', array_fill( 0, count( $page ), '%d' ) ) . ')', $table, ...$page ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- one %d per id in $page, spread after the table.
            foreach ( (array) $found as $row ) {
                $by_id[ (int) $row['id'] ] = $row;
            }
            foreach ( $page as $id ) {
                if ( isset( $by_id[ $id ] ) ) {
                    $rows[] = $by_id[ $id ];
                }
            }
        }
    }

    $entries = [];
    foreach ( (array) $rows as $row ) {
        $entries[] = cowboy_mcp_forms_fluent_shape( $form, $fields, $row, false );
    }
    return [ 'entries' => $entries, 'total' => $total ];
}

/**
 * The ids (newest first) of the submissions matching $where whose returned field values contain
 * $search, case-insensitively and literally. `response` holds every posted value: passwords,
 * nonces, captcha tokens and fields since removed from the form, with JSON escaping (/ as \/).
 * A plain LIKE on it would confirm a password or match a field name, so SQL only narrows the
 * candidates (LIKE on the raw text and its JSON-escaped forms) and the match itself runs on the
 * values wp_forms_get_entry would return. Candidates are read in batches ($batch), each batch
 * starting after the last row of the one before (keyset, so no row is read twice); past $cap
 * candidates the search stops with a refusal that asks for a date range.
 */
function cowboy_mcp_forms_fluent_search_ids( string $table, string $where, array $fields, string $search, int $batch = 500, int $cap = COWBOY_MCP_FORMS_FLUENT_SEARCH_CAP ): array|WP_Error {
    global $wpdb;
    // A choice is stored as its value but matched by its label too: a label hit adds its value.
    $terms = [ $search ];
    foreach ( $fields as $field ) {
        foreach ( cowboy_mcp_forms_fluent_choices( $field['raw'] ) as $value => $label ) {
            if ( false !== mb_stripos( $label, $search, 0, 'UTF-8' ) ) {
                $terms[] = (string) $value;
            }
        }
    }
    $likes = [];
    foreach ( $terms as $term ) {
        $variants = [ $term, trim( (string) wp_json_encode( $term, JSON_UNESCAPED_UNICODE ), '"' ), trim( (string) wp_json_encode( $term ), '"' ) ];
        foreach ( array_unique( $variants ) as $variant ) {
            $likes[ $variant ] = $wpdb->prepare( 'response LIKE %s', '%' . $wpdb->esc_like( $variant ) . '%' );
        }
    }
    $sql   = $wpdb->prepare( 'SELECT id, created_at, response FROM %i WHERE ', $table ) . $where . ' AND (' . implode( ' OR ', $likes ) . ')';
    $batch = max( 1, $batch );
    $ids   = [];
    $read  = 0;
    $after = '';
    while ( true ) {
        $rows = (array) cowboy_mcp_forms_fluent_db( 'get_results', $sql . $after . $wpdb->prepare( ' ORDER BY created_at DESC, id DESC LIMIT %d', $batch ) );
        $read += count( $rows );
        if ( $read > $cap ) {
            return new WP_Error( 'search_too_broad', sprintf( 'Too many entries contain this text to check them all (more than %d). Narrow the search with since and until.', $cap ) );
        }
        foreach ( $rows as $row ) {
            $response = json_decode( (string) $row['response'], true );
            foreach ( cowboy_mcp_forms_fluent_search_values( $fields, is_array( $response ) ? $response : [] ) as $text ) {
                if ( false !== mb_stripos( $text, $search, 0, 'UTF-8' ) ) {
                    $ids[] = (int) $row['id'];
                    break;
                }
            }
        }
        if ( count( $rows ) < $batch ) {
            return $ids;
        }
        $last  = end( $rows );
        // MySQL sorts NULL dates last in DESC order: they follow every dated row.
        $after = null === $last['created_at']
            ? $wpdb->prepare( ' AND created_at IS NULL AND id < %d', (int) $last['id'] )
            : $wpdb->prepare( ' AND (created_at < %s OR created_at IS NULL OR (created_at = %s AND id < %d))', $last['created_at'], $last['created_at'], (int) $last['id'] );
    }
}

/** The texts a search may match in one submission: stored and displayed values of the returned fields. */
function cowboy_mcp_forms_fluent_search_values( array $fields, array $response ): array {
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
        $kind = cowboy_mcp_forms_kind( 'fluentform', $field['def'] );
        if ( 'password' === $kind || ! array_key_exists( $field['id'], $response ) ) {
            continue;
        }
        $raw   = $response[ $field['id'] ];
        $files = [];
        if ( in_array( $field['def']['type'], COWBOY_MCP_FORMS_FLUENT_REPEATERS, true ) ) {
            foreach ( cowboy_mcp_forms_fluent_repeater_rows( $field['raw'], $raw ) as $row ) {
                foreach ( $row as [ , , $sub_kind, $cell, ] ) {
                    if ( 'password' !== $sub_kind ) {
                        $add( $cell );
                    }
                }
            }
            continue;
        }
        $add( $raw );
        $add( cowboy_mcp_forms_fluent_value( $field['raw'], $raw, $kind, $field['id'], $files ) );
    }
    return $texts;
}

/** wp_forms_get_entry for Fluent Forms: one entry with files. Reads never change its status. */
function cowboy_mcp_forms_fluent_entry( string $entry_id ): array|WP_Error {
    if ( ! cowboy_mcp_forms_fluent_tables_exist() ) {
        return new WP_Error( 'vendor_error', COWBOY_MCP_FORMS_FLUENT_TABLES_MISSING );
    }
    $missing = new WP_Error( 'unknown_entry', sprintf( 'No entry %s in Fluent Forms. Entries are listed by wp_forms_list_entries.', $entry_id ) );
    if ( 1 !== preg_match( '/^[1-9][0-9]{0,17}\z/', $entry_id ) ) {
        return $missing;
    }
    global $wpdb;
    $row = cowboy_mcp_forms_fluent_db( 'get_row', $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $wpdb->prefix . 'fluentform_submissions', (int) $entry_id ) );
    if ( ! is_array( $row ) ) {
        return $missing;
    }
    $form = cowboy_mcp_forms_fluent_form( (string) ( $row['form_id'] ?? '' ) );
    if ( null === $form ) {
        return $missing;
    }
    return cowboy_mcp_forms_fluent_shape( $form, cowboy_mcp_forms_fluent_fields( $form ), $row, true );
}

/**
 * One submission row in the shared entry shape: only the form's listed fields are read from
 * `response` (never internal keys such as nonces, captcha tokens or the referrer, never fields
 * since removed from the form) and password fields are skipped before their value is touched.
 */
function cowboy_mcp_forms_fluent_shape( array $form, array $fields, array $row, bool $with_files ): array {
    $response = json_decode( (string) ( $row['response'] ?? '' ), true );
    $response = is_array( $response ) ? $response : [];
    $out      = [];
    $files    = [];
    foreach ( $fields as $field ) {
        $kind = cowboy_mcp_forms_kind( 'fluentform', $field['def'] );
        if ( 'password' === $kind ) {
            continue;
        }
        $out[] = [
            'id'    => $field['id'],
            'label' => '' === $field['label'] ? $field['id'] : $field['label'],
            'kind'  => $kind,
            'value' => cowboy_mcp_forms_fluent_value( $field['raw'], $response[ $field['id'] ] ?? '', $kind, $field['id'], $files ),
        ];
    }

    $status = (string) ( $row['status'] ?? '' );
    $status = 'spam' === $status ? 'spam' : ( 'trashed' === $status ? 'trash' : 'active' );

    // created_at is site-local (see cowboy_mcp_forms_fluent_where()); the shape expects UTC.
    $local   = trim( (string) ( $row['created_at'] ?? '' ) );
    $created = '' === $local || str_starts_with( $local, '0000-00-00' ) ? '' : (string) get_gmt_from_date( $local, 'Y-m-d H:i:s' );

    $agent = implode( ' on ', array_filter( [ trim( (string) ( $row['browser'] ?? '' ) ), trim( (string) ( $row['device'] ?? '' ) ) ], 'strlen' ) );
    $place = implode( ', ', array_filter( [ trim( (string) ( $row['city'] ?? '' ) ), trim( (string) ( $row['country'] ?? '' ) ) ], 'strlen' ) );

    return cowboy_mcp_forms_entry_shape(
        'fluentform',
        (string) $form['id'],
        (string) ( $row['id'] ?? '' ),
        $created,
        $status,
        $out,
        [
            'ip'         => $row['ip'] ?? null,
            'user_agent' => '' === $agent ? null : $agent,
            'user_id'    => $row['user_id'] ?? null,
            'page_url'   => $row['source_url'] ?? null,
            'location'   => '' === $place ? null : $place,
        ],
        $with_files ? $files : null
    );
}

/**
 * One field's stored value as text or a list of labels: uploads as file names (the files
 * themselves appended to $files as {field, name, type, url}); choices mapped to their labels;
 * repeaters as one line per row; composites (name, address) as stored, joined by the shape.
 */
function cowboy_mcp_forms_fluent_value( array $field, mixed $raw, string $kind, string $id, array &$files ): mixed {
    $element = (string) ( $field['element'] ?? '' );
    if ( in_array( $element, COWBOY_MCP_FORMS_FLUENT_REPEATERS, true ) ) {
        return cowboy_mcp_forms_fluent_repeater_text( $field, $raw, $id, $files );
    }
    if ( 'file' === $kind ) {
        $names = [];
        $urls  = [];
        if ( is_array( $raw ) ) {
            array_walk_recursive( $raw, static function ( $url ) use ( &$urls ) {
                if ( is_string( $url ) && '' !== trim( $url ) ) {
                    $urls[] = trim( $url );
                }
            } );
        } elseif ( is_string( $raw ) && '' !== trim( $raw ) ) {
            $urls = [ trim( $raw ) ];
        }
        foreach ( $urls as $url ) {
            $path    = (string) wp_parse_url( $url, PHP_URL_PATH );
            $name    = rawurldecode( wp_basename( '' !== $path ? $path : $url ) );
            $names[] = $name;
            $files[] = [ 'field' => $id, 'name' => $name, 'type' => (string) ( wp_check_filetype( $name )['type'] ?: '' ), 'url' => $url ];
        }
        return 1 === count( $names ) ? $names[0] : $names;
    }
    $labels = cowboy_mcp_forms_fluent_choices( $field );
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

/**
 * A choice field's value => label map: settings.advanced_options (option groups flattened, as
 * Helper::advancedOptionsValueLabelMap() does, app/Helpers/Helper.php:258-294), or the older
 * top-level `options` (value => label).
 */
function cowboy_mcp_forms_fluent_choices( array $field ): array {
    $map  = [];
    $walk = static function ( mixed $options ) use ( &$walk, &$map ): void {
        foreach ( (array) $options as $option ) {
            if ( is_array( $option ) && is_array( $option['options'] ?? null ) ) {
                $walk( $option['options'] );
            } elseif ( is_array( $option ) && isset( $option['value'] ) && is_scalar( $option['value'] ) ) {
                $map[ (string) $option['value'] ] = wp_strip_all_tags( (string) ( $option['label'] ?? $option['value'] ) );
            }
        }
    };
    $walk( $field['settings']['advanced_options'] ?? [] );
    if ( ! $map && is_array( $field['options'] ?? null ) ) {
        foreach ( $field['options'] as $value => $label ) {
            if ( is_scalar( $label ) ) {
                $map[ (string) $value ] = wp_strip_all_tags( (string) $label );
            }
        }
    }
    return $map;
}

/**
 * A repeater's stored value as rows of [child index, label, kind, raw cell, child definition].
 * repeater_field: children are its `fields` list, rows of cells by child index (validated with
 * array_column( $value, $index ), app/Helpers/Helper.php:1550-1558). repeater_container: children
 * are columns[*].fields in order, minus custom_html / section_break, which render no control; each
 * row is posted as name[row][] by control position (repeater-container-names-update,
 * assets/js/fluentform-advanced.js; columns, app/Services/FormBuilder/FormBuilder.php:430-441).
 * The legacy input_repeat stores one list per child (rendered as $value[$child][$row],
 * app/Modules/Form/FormDataParser.php:188-213).
 */
function cowboy_mcp_forms_fluent_repeater_rows( array $field, mixed $raw ): array {
    if ( ! is_array( $raw ) ) {
        return [];
    }
    $defs = (array) ( $field['fields'] ?? [] );
    if ( 'repeater_container' === ( $field['element'] ?? '' ) ) {
        $defs = [];
        foreach ( (array) ( $field['columns'] ?? [] ) as $column ) {
            foreach ( (array) ( is_array( $column ) ? ( $column['fields'] ?? [] ) : [] ) as $child ) {
                if ( is_array( $child ) && ! in_array( (string) ( $child['element'] ?? '' ), COWBOY_MCP_FORMS_FLUENT_NO_CONTROL, true ) ) {
                    $defs[] = $child;
                }
            }
        }
    }
    $children = [];
    foreach ( $defs as $index => $child ) {
        if ( is_array( $child ) ) {
            $children[ $index ] = [ $child, cowboy_mcp_forms_fluent_label( $child ), cowboy_mcp_forms_kind( 'fluentform', cowboy_mcp_forms_fluent_def( $child ) ) ];
        }
    }
    if ( 'input_repeat' === ( $field['element'] ?? '' ) ) {
        $by_row = [];
        foreach ( $raw as $index => $column ) {
            foreach ( (array) $column as $r => $cell ) {
                $by_row[ $r ][ $index ] = $cell;
            }
        }
        $raw = array_values( $by_row );
    }
    // Cells are matched by position. With a password column, a row whose cell count is not the
    // column count could put the password under another column: such a row gives no cells.
    $has_password = in_array( 'password', array_column( $children, 2 ), true );
    $rows         = [];
    foreach ( $raw as $item ) {
        if ( ! is_array( $item ) ) {
            continue;
        }
        if ( $has_password && count( $item ) !== count( $children ) ) {
            $rows[] = [];
            continue;
        }
        $row = [];
        foreach ( $children as $index => [ $child, $label, $kind ] ) {
            $name = (string) ( $child['attributes']['name'] ?? '' );
            $cell = $item[ $index ] ?? ( '' !== $name ? ( $item[ $name ] ?? null ) : null );
            $row[] = [ $index, $label, $kind, $cell, $child ];
        }
        $rows[] = $row;
    }
    return $rows;
}

/**
 * A repeater as text: one row per line, "Label: value, …". Each cell is converted and masked by
 * its own column's kind, so the whole stays free text; password columns are never read.
 */
function cowboy_mcp_forms_fluent_repeater_text( array $field, mixed $raw, string $id, array &$files ): string {
    $lines = [];
    foreach ( cowboy_mcp_forms_fluent_repeater_rows( $field, $raw ) as $row ) {
        $cells = [];
        foreach ( $row as [ $index, $label, $kind, $cell, $child ] ) {
            if ( 'password' === $kind ) {
                continue;
            }
            $value = cowboy_mcp_forms_value( cowboy_mcp_forms_fluent_value( $child, $cell ?? '', $kind, $id, $files ), $kind )['value'];
            $text  = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
            if ( '' !== trim( $text ) ) {
                $cells[] = ( '' === $label ? (string) $index : $label ) . ': ' . $text;
            }
        }
        if ( $cells ) {
            $lines[] = implode( ', ', $cells );
        }
    }
    return implode( "\n", $lines );
}
