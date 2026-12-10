<?php
/**
 * Forms adapter: Contact Form 7, entries through Flamingo.
 *
 * CF7 stores no submissions; Flamingo keeps each as a `flamingo_inbound` post linked to the form
 * only through a channel term (slug = the form's slug), recorded on the form as `_flamingo` meta
 * (contact-form-7/modules/flamingo.php:101-121). CF7 tags carry no human label, so the tag name
 * is the label.
 */

defined( 'ABSPATH' ) || exit;

function cowboy_mcp_forms_cf7_adapter(): ?array {
    if ( ! class_exists( 'WPCF7_ContactForm' ) ) {
        return null;
    }
    $stores = class_exists( 'Flamingo_Inbound_Message' );
    return [
        'label'          => 'Contact Form 7',
        'version'        => defined( 'WPCF7_VERSION' ) ? WPCF7_VERSION : 'unknown',
        'stores_entries' => $stores,
        'why_not'        => $stores ? null : "Contact Form 7 keeps no copy of submissions. Install the Flamingo plugin (wp_install_plugin, slug flamingo) to keep future ones; past submissions can't be recovered.",
        'forms'          => 'cowboy_mcp_forms_cf7_forms',
        'entries'        => null,
        'entry'          => null,
    ];
}

/** Every CF7 form with its stored fields and, with Flamingo, its active (inbox) message count. */
function cowboy_mcp_forms_cf7_forms(): array {
    $stores = class_exists( 'Flamingo_Inbound_Message' );
    $out    = [];
    foreach ( WPCF7_ContactForm::find() as $form ) {
        $fields = [];
        $seen   = [];
        // The tags CF7 builds posted data from (includes/submission.php:365-370): named inputs
        // that are mailed, so quiz and captcha answers (never stored) are left out.
        foreach ( $form->scan_form_tags( [ 'feature' => [ 'name-attr', '! not-for-mail' ] ] ) as $tag ) {
            $name = (string) $tag->name;
            if ( '' === $name || isset( $seen[ $name ] ) ) {
                continue;
            }
            $seen[ $name ] = true;
            $item          = cowboy_mcp_forms_field_item( 'cf7', $name, $name, [ 'type' => (string) $tag->basetype ] );
            if ( null !== $item ) {
                $fields[] = $item;
            }
        }
        $out[] = [
            'id'      => (string) $form->id(),
            'title'   => (string) $form->title(),
            'entries' => $stores ? cowboy_mcp_forms_cf7_count( $form ) : null,
            'fields'  => $fields,
        ];
    }
    return $out;
}

/**
 * The form's Flamingo channel term id: `_flamingo['channel']` when it still exists, else the
 * channel term whose slug is the form's slug; 0 when the form has no channel yet.
 */
function cowboy_mcp_forms_cf7_channel( WPCF7_ContactForm $form ): int {
    $taxonomy = Flamingo_Inbound_Message::channel_taxonomy;
    $meta     = get_post_meta( $form->id(), '_flamingo', true );
    if ( is_array( $meta ) && ! empty( $meta['channel'] ) ) {
        $term = get_term( (int) $meta['channel'], $taxonomy );
        if ( $term instanceof WP_Term ) {
            return (int) $term->term_id;
        }
    }
    $term = '' === (string) $form->name() ? false : get_term_by( 'slug', $form->name(), $taxonomy );
    return $term instanceof WP_Term ? (int) $term->term_id : 0;
}

/** Inbox messages (status publish: not spam, not trash) on the form's channel. */
function cowboy_mcp_forms_cf7_count( WPCF7_ContactForm $form ): int {
    $channel = cowboy_mcp_forms_cf7_channel( $form );
    if ( ! $channel ) {
        return 0;
    }
    $query = new WP_Query( [
        'post_type'              => Flamingo_Inbound_Message::post_type,
        'post_status'            => 'publish',
        'tax_query'              => [ [ 'taxonomy' => Flamingo_Inbound_Message::channel_taxonomy, 'field' => 'term_id', 'terms' => $channel, 'include_children' => false ] ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- one indexed term, ids only.
        'fields'                 => 'ids',
        'posts_per_page'         => 1,
        'no_found_rows'          => false,
        'update_post_meta_cache' => false,
        'update_post_term_cache' => false,
    ] );
    return (int) $query->found_posts;
}
