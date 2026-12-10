<?php
/**
 * Forms adapter: Ninja Forms. Forms, fields and actions through its model factory
 * (includes/Abstracts/ModelFactory.php), submissions as `nf_sub` posts read with WP_Query: never
 * get_subs(), which loads every submission. A form keeps entries only with an active
 * "Record Submission" (`save`) action, the only writer (includes/Actions/Save.php).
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
        'entries'        => null,
        'entry'          => null,
    ];
}

/**
 * Field types Ninja Forms never saves (the files that add to nf_sub_hidden_field_types, plus
 * buttons and layout); password types are dropped by kind anyway.
 */
const COWBOY_MCP_FORMS_NINJA_SKIP = [ 'submit', 'button', 'html', 'hr', 'note', 'confirm', 'spam', 'unknown', 'recaptcha', 'recaptcha_v3', 'hcaptcha', 'turnstile', 'creditcardcvc', 'creditcardexpiration', 'creditcardnumber', 'creditcardzip' ];

/** Every form with its fields, active submission count and, without a save action, why_not. */
function cowboy_mcp_forms_ninja_forms(): array {
    $out = [];
    foreach ( (array) Ninja_Forms()->form()->get_forms() as $form ) {
        $form_id = (int) $form->get_id();
        if ( $form_id < 1 ) {
            continue;
        }
        $fields = [];
        foreach ( (array) Ninja_Forms()->form( $form_id )->get_fields() as $field ) {
            $type = (string) $field->get_setting( 'type' );
            if ( '' === $type || in_array( $type, COWBOY_MCP_FORMS_NINJA_SKIP, true ) ) {
                continue;
            }
            $label = (string) $field->get_setting( 'admin_label' );
            if ( '' === trim( $label ) ) {
                $label = (string) $field->get_setting( 'label' );
            }
            $item = cowboy_mcp_forms_field_item( 'ninja-forms', (string) $field->get_id(), trim( wp_strip_all_tags( $label ) ), [
                'type'     => $type,
                'personal' => in_array( $field->get_setting( 'personally_identifiable' ), [ 1, '1', true ], true ),
            ] );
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
        if ( ! cowboy_mcp_forms_ninja_saves( $form_id ) ) {
            $item['stores_entries'] = false;
            $item['why_not']        = "This form has no 'Record Submission' action, so Ninja Forms doesn't keep its entries";
        }
        $out[] = $item;
    }
    return $out;
}

/**
 * Whether the form has an active `save` action. Published forms take their actions from the
 * database, and a submission skips inactive ones (includes/AJAX/Controllers/Submission.php:658-665, :725).
 */
function cowboy_mcp_forms_ninja_saves( int $form_id ): bool {
    foreach ( (array) Ninja_Forms()->form( $form_id )->get_actions() as $action ) {
        if ( 'save' === $action->get_setting( 'type' ) && ! empty( $action->get_setting( 'active' ) ) ) {
            return true;
        }
    }
    return false;
}

/** Active (published, not trashed) submissions of the form. */
function cowboy_mcp_forms_ninja_count( int $form_id ): int {
    $query = new WP_Query( [
        'post_type'              => 'nf_sub',
        'post_status'            => 'publish',
        'meta_key'               => '_form_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Ninja Forms' own form link, ids only.
        'meta_value'             => (string) $form_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
        'fields'                 => 'ids',
        'posts_per_page'         => 1,
        'no_found_rows'          => false,
        'update_post_meta_cache' => false,
        'update_post_term_cache' => false,
    ] );
    return (int) $query->found_posts;
}
