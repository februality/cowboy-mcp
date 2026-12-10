<?php
/**
 * Forms adapter: Gravity Forms, through GFAPI only (includes/api.php). Never its abilities:
 * each run writes the gf_abilities_telemetry option. Every entry query is bounded: GF_Query
 * treats page_size 0 as "no LIMIT" (includes/query/class-gf-query.php:880-888).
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
        'entries'        => null,
        'entry'          => null,
    ];
}

/** Field types that hold no submitted value (layout, captcha, buttons). */
const COWBOY_MCP_FORMS_GRAVITY_SKIP = [ 'html', 'section', 'page', 'captcha', 'honeypot', 'submit' ];

/** Every form not in the trash (active or not), with its input fields and active entry count. */
function cowboy_mcp_forms_gravity_forms(): array {
    $out = [];
    foreach ( GFAPI::get_forms( null, false ) as $form ) {
        if ( ! is_array( $form ) || empty( $form['id'] ) ) {
            continue;
        }
        $fields = [];
        foreach ( (array) ( $form['fields'] ?? [] ) as $field ) {
            $type = (string) ( $field->type ?? '' );
            if ( '' === $type || ! empty( $field->displayOnly ) || in_array( $type, COWBOY_MCP_FORMS_GRAVITY_SKIP, true ) ) {
                continue;
            }
            $label = (string) ( $field->adminLabel ?? '' );
            if ( '' === $label ) {
                $label = (string) ( $field->label ?? '' );
            }
            $item = cowboy_mcp_forms_field_item( 'gravityforms', (string) $field->id, $label, [
                'type'       => $type,
                'input_type' => (string) ( $field->inputType ?? '' ),
                'personal'   => ! empty( $field->personalDataErase ),
            ] );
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

/**
 * Active entries. GFAPI::count_entries() fetches every matching id before counting
 * (api.php:695-703, GF_Query::get_ids() unbounded); get_entry_ids() with one row per page runs
 * the same COUNT query (class-gf-query.php:911-924) without loading the ids.
 */
function cowboy_mcp_forms_gravity_count( int $form_id ): int {
    $total = 0;
    GFAPI::get_entry_ids( $form_id, [ 'status' => 'active' ], null, [ 'offset' => 0, 'page_size' => 1 ], $total );
    return (int) $total;
}
