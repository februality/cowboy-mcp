<?php
/**
 * Forms adapter: WPForms, forms only. Lite stores no entries (includes/class-process.php
 * entry_save() returns 0); Pro does, but its entry API is not read yet (spec: WPForms Pro entries
 * left out for now), so neither offers entries.
 */

defined( 'ABSPATH' ) || exit;

function cowboy_mcp_forms_wpforms_adapter(): ?array {
    if ( ! function_exists( 'wpforms' ) ) {
        return null;
    }
    $main   = wpforms();
    $is_pro = is_object( $main ) && method_exists( $main, 'is_pro' ) && $main->is_pro();
    return [
        'label'          => $is_pro ? 'WPForms Pro' : 'WPForms Lite',
        'version'        => defined( 'WPFORMS_VERSION' ) ? (string) WPFORMS_VERSION : 'unknown',
        'stores_entries' => false,
        'why_not'        => $is_pro ? "Cowboy MCP can't read WPForms Pro entries yet" : 'WPForms Lite does not keep entries on this site',
        'forms'          => 'cowboy_mcp_forms_wpforms_forms',
        'entries'        => null,
        'entry'          => null,
    ];
}

/** Field types that hold no submitted value (layout and display blocks). */
const COWBOY_MCP_FORMS_WPFORMS_SKIP = [ 'divider', 'html', 'content', 'pagebreak', 'entry-preview', 'layout', 'captcha' ];

/** Published forms with their fields; entries is null (none can be read). */
function cowboy_mcp_forms_wpforms_forms(): array {
    $main = wpforms();
    // obj() since 1.9.1; get() (deprecated since then) on older versions, which returns a
    // stdClass for names it doesn't know (src/WPForms.php).
    $handler = method_exists( $main, 'obj' ) ? $main->obj( 'form' ) : $main->get( 'form' );
    if ( ! is_object( $handler ) || ! method_exists( $handler, 'get' ) ) {
        return [];
    }
    $out = [];
    foreach ( (array) $handler->get( '', [ 'post_status' => 'publish' ] ) as $post ) {
        if ( ! $post instanceof WP_Post ) {
            continue;
        }
        $data   = function_exists( 'wpforms_decode' ) ? wpforms_decode( $post->post_content ) : json_decode( $post->post_content, true );
        $fields = [];
        foreach ( is_array( $data ) && is_array( $data['fields'] ?? null ) ? $data['fields'] : [] as $key => $field ) {
            $type = is_array( $field ) && is_scalar( $field['type'] ?? null ) ? (string) $field['type'] : '';
            if ( '' === $type || in_array( $type, COWBOY_MCP_FORMS_WPFORMS_SKIP, true ) ) {
                continue;
            }
            $id   = is_scalar( $field['id'] ?? null ) ? (string) $field['id'] : (string) $key;
            $item = cowboy_mcp_forms_field_item( 'wpforms', $id, trim( wp_strip_all_tags( (string) ( $field['label'] ?? '' ) ) ), [ 'type' => $type ] );
            if ( null !== $item ) {
                $fields[] = $item;
            }
        }
        $title = is_array( $data ) && is_scalar( $data['settings']['form_title'] ?? null ) && '' !== (string) $data['settings']['form_title'] ? (string) $data['settings']['form_title'] : $post->post_title;
        $out[] = [
            'id'      => (string) $post->ID,
            'title'   => $title,
            'entries' => null,
            'fields'  => $fields,
        ];
    }
    return $out;
}
