<?php
/**
 * Forms adapter: Fluent Forms, by direct queries on its own tables (database/Migrations/*.php).
 * Never its services: SubmissionService::find() marks entries read, Acl::verify() can end the
 * request, paginateEntries() takes paging from the HTTP request.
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
        'entries'        => null,
        'entry'          => null,
    ];
}

/** Elements with a name that hold no submitted value: captchas, buttons, layout and hooks. */
const COWBOY_MCP_FORMS_FLUENT_SKIP = [ 'recaptcha', 'hcaptcha', 'turnstile', 'custom_submit_button', 'save_progress_button', 'button', 'custom_html', 'section_break', 'form_step', 'shortcode', 'action_hook' ];

/** Every form with its input fields (from the form_fields JSON) and active submission count. */
function cowboy_mcp_forms_fluent_forms(): array {
    global $wpdb;
    $forms  = $wpdb->get_results( $wpdb->prepare( 'SELECT id, title, form_fields FROM %i ORDER BY id ASC', $wpdb->prefix . 'fluentform_forms' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fluent Forms' own table, read-only.
    $counts = cowboy_mcp_forms_fluent_counts();
    $out    = [];
    foreach ( (array) $forms as $row ) {
        $json   = json_decode( (string) $row['form_fields'], true );
        $fields = [];
        cowboy_mcp_forms_fluent_walk( is_array( $json ) && is_array( $json['fields'] ?? null ) ? $json['fields'] : [], $fields );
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
        $settings = is_array( $field['settings'] ?? null ) ? $field['settings'] : [];
        $label    = '';
        foreach ( [ 'admin_field_label', 'label' ] as $key ) {
            if ( '' === $label && is_scalar( $settings[ $key ] ?? null ) ) {
                $label = trim( wp_strip_all_tags( (string) $settings[ $key ] ) );
            }
        }
        $item = cowboy_mcp_forms_field_item( 'fluentform', $name, $label, [
            'type'       => $element,
            'input_type' => is_scalar( $attributes['type'] ?? null ) ? (string) $attributes['type'] : '',
        ] );
        if ( null !== $item ) {
            $fields[] = $item;
        }
    }
}

/** form_id => active submissions (read and unread; not spam, not trashed), one grouped query. */
function cowboy_mcp_forms_fluent_counts(): array {
    global $wpdb;
    $rows = $wpdb->get_results( $wpdb->prepare( 'SELECT form_id, COUNT(*) AS n FROM %i WHERE status NOT IN (%s, %s) GROUP BY form_id', $wpdb->prefix . 'fluentform_submissions', 'spam', 'trashed' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fluent Forms' own table, read-only.
    $out  = [];
    foreach ( (array) $rows as $row ) {
        $out[ (int) $row['form_id'] ] = (int) $row['n'];
    }
    return $out;
}
