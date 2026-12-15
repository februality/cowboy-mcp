<?php
/**
 * Forms adapter: Contact Form 7, entries through Flamingo.
 *
 * CF7 stores no submissions; Flamingo keeps each as a `flamingo_inbound` post linked to the form
 * only through a channel term (slug = the form's slug), recorded on the form as `_flamingo` meta
 * (contact-form-7/modules/flamingo.php:101-121). CF7 tags carry no human label, so the field
 * name is the label.
 *
 * Form ids, the same whether or not CF7 is active (its form posts stay in the database while it
 * is inactive): the CF7 form's post id; a Flamingo channel under "Contact Form 7" whose form is
 * gone is `channel-<term id>`. The adapter is present while either plugin is active: Flamingo
 * alone still holds the messages, and field kinds then come from field names.
 *
 * Reads never touch `post_content` (a raw copy of every value) or `_akismet` (most of $_SERVER).
 */

defined( 'ABSPATH' ) || exit;

/** CF7 form post type and the parent channel CF7 files every form's channel under. */
const COWBOY_MCP_FORMS_CF7_POST_TYPE      = 'wpcf7_contact_form';
const COWBOY_MCP_FORMS_CF7_PARENT_CHANNEL = 'contact-form-7';

/** Flamingo post status => entry status. */
const COWBOY_MCP_FORMS_CF7_STATUSES = [ 'publish' => 'active', 'flamingo-spam' => 'spam', 'trash' => 'trash' ];

function cowboy_mcp_forms_cf7_adapter(): ?array {
    $cf7    = class_exists( 'WPCF7_ContactForm' );
    $stores = class_exists( 'Flamingo_Inbound_Message' );
    if ( ! $cf7 && ! $stores ) {
        return null;
    }
    if ( $cf7 ) {
        $version = defined( 'WPCF7_VERSION' ) ? WPCF7_VERSION : 'unknown';
    } else {
        $version = defined( 'FLAMINGO_VERSION' ) ? FLAMINGO_VERSION : 'unknown';
    }
    return [
        'label'          => 'Contact Form 7',
        'version'        => (string) $version,
        'stores_entries' => $stores,
        'why_not'        => $stores ? null : cowboy_mcp_forms_cf7_why_not(),
        'forms'          => 'cowboy_mcp_forms_cf7_forms',
        'entries'        => $stores ? 'cowboy_mcp_forms_cf7_entries' : null,
        'entry'          => $stores ? 'cowboy_mcp_forms_cf7_entry' : null,
    ];
}

/**
 * Why CF7 entries can't be read while Flamingo isn't loaded. A switched-off or deleted Flamingo
 * leaves its messages in the database, so those are pointed at rather than called lost.
 */
function cowboy_mcp_forms_cf7_why_not(): string {
    global $wpdb;
    $installed = file_exists( Cowboy_MCP_Compat::plugins_dir() . '/flamingo/flamingo.php' );
    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one indexed count while Flamingo is off.
    $kept = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s", 'flamingo_inbound' ) );
    $activate = $installed
        ? 'Activate it (wp_activate_plugin, plugin_file flamingo/flamingo.php)'
        : 'Install it (wp_install_plugin, slug flamingo), then activate it';
    if ( $kept > 0 ) {
        return sprintf( "Contact Form 7's submissions are kept by the Flamingo plugin, which is %s: %d stored message(s) are still in the database but can't be read until it runs. %s to read them and to keep new ones.", $installed ? 'not active' : 'not installed', $kept, $activate );
    }
    if ( $installed ) {
        return "Contact Form 7 keeps no copy of submissions, and the Flamingo plugin that keeps them is installed but not active. {$activate} to keep future ones; none are stored yet.";
    }
    return "Contact Form 7 keeps no copy of submissions. Install the Flamingo plugin (wp_install_plugin, slug flamingo) to keep future ones; past submissions can't be recovered.";
}

/* ----------------------------------------------------------------
 *  Field kinds
 * ---------------------------------------------------------------- */

/**
 * A CF7 field's kind: the tag's basetype when it says more than free text, else what the field name
 * suggests (cowboy_mcp_forms_kind_by_name()). Without CF7 (or for a posted key no tag declares) only the name is known.
 */
function cowboy_mcp_forms_cf7_kind( string $name, ?string $basetype = null ): string {
    if ( null !== $basetype ) {
        $kind = cowboy_mcp_forms_kind( 'cf7', [ 'type' => $basetype ] );
        if ( 'free_text' !== $kind ) {
            return $kind;
        }
    }
    return cowboy_mcp_forms_kind_by_name( $name );
}

/**
 * Field name => basetype for the tags CF7 builds posted data from (includes/submission.php:
 * 365-370): named inputs that are mailed, so quiz and captcha answers (never stored) are left out.
 */
function cowboy_mcp_forms_cf7_tag_types( WPCF7_ContactForm $form ): array {
    $types = [];
    foreach ( $form->scan_form_tags( [ 'feature' => [ 'name-attr', '! not-for-mail' ] ] ) as $tag ) {
        $name = (string) $tag->name;
        if ( '' !== $name && ! isset( $types[ $name ] ) ) {
            $types[ $name ] = (string) $tag->basetype;
        }
    }
    return $types;
}

/** wp_forms_list field items from tag types (name => basetype) or bare names (name => null). */
function cowboy_mcp_forms_cf7_field_items( array $types ): array {
    $fields = [];
    foreach ( $types as $name => $basetype ) {
        $name     = (string) $name;
        $fields[] = [
            'id'    => $name,
            'label' => $name,
            'type'  => (string) $basetype,
            'kind'  => cowboy_mcp_forms_cf7_kind( $name, $basetype ),
        ];
    }
    return $fields;
}

/* ----------------------------------------------------------------
 *  Forms and channels
 * ---------------------------------------------------------------- */

/**
 * The CF7 forms as {id: int, slug, title, form: ?WPCF7_ContactForm}: through CF7 while it is
 * active, else straight from its form posts (still in the database while CF7 is inactive).
 */
function cowboy_mcp_forms_cf7_form_records(): array {
    $records = [];
    if ( class_exists( 'WPCF7_ContactForm' ) ) {
        // find() is a WP_Query; unlike get_instance() it sets no static "current form".
        foreach ( WPCF7_ContactForm::find() as $form ) {
            $records[] = [ 'id' => (int) $form->id(), 'slug' => (string) $form->name(), 'title' => (string) $form->title(), 'form' => $form ];
        }
        return $records;
    }
    $query = new WP_Query( [
        'post_type'              => COWBOY_MCP_FORMS_CF7_POST_TYPE,
        'post_status'            => 'any',
        'posts_per_page'         => -1,
        'orderby'                => 'ID',
        'order'                  => 'ASC',
        'no_found_rows'          => true,
        'update_post_term_cache' => false,
    ] );
    foreach ( $query->posts as $post ) {
        $records[] = [ 'id' => (int) $post->ID, 'slug' => (string) $post->post_name, 'title' => (string) $post->post_title, 'form' => null ];
    }
    return $records;
}

/**
 * A form's Flamingo channel term id: `_flamingo['channel']` when it still exists, else the
 * channel term whose slug is the form's slug; 0 when the form has no channel yet.
 */
function cowboy_mcp_forms_cf7_channel( int $form_id, string $slug ): int {
    $taxonomy = Flamingo_Inbound_Message::channel_taxonomy;
    $meta     = get_post_meta( $form_id, '_flamingo', true );
    if ( is_array( $meta ) && ! empty( $meta['channel'] ) ) {
        $term = get_term( (int) $meta['channel'], $taxonomy );
        if ( $term instanceof WP_Term ) {
            return (int) $term->term_id;
        }
    }
    $term = '' === $slug ? false : get_term_by( 'slug', $slug, $taxonomy );
    return $term instanceof WP_Term ? (int) $term->term_id : 0;
}

/** Channel term id => form id (string) for every CF7 form that has a channel. */
function cowboy_mcp_forms_cf7_channel_forms(): array {
    $map = [];
    foreach ( cowboy_mcp_forms_cf7_form_records() as $record ) {
        $channel = cowboy_mcp_forms_cf7_channel( $record['id'], $record['slug'] );
        if ( $channel && ! isset( $map[ $channel ] ) ) {
            $map[ $channel ] = (string) $record['id'];
        }
    }
    return $map;
}

/** Channels under "Contact Form 7" that no form claims (the form was deleted): term id => WP_Term. */
function cowboy_mcp_forms_cf7_orphan_channels( array $claimed ): array {
    $taxonomy = Flamingo_Inbound_Message::channel_taxonomy;
    $parent   = get_term_by( 'slug', COWBOY_MCP_FORMS_CF7_PARENT_CHANNEL, $taxonomy );
    if ( ! $parent instanceof WP_Term ) {
        return [];
    }
    $terms = get_terms( [ 'taxonomy' => $taxonomy, 'parent' => (int) $parent->term_id, 'hide_empty' => false ] );
    $out   = [];
    foreach ( is_array( $terms ) ? $terms : [] as $term ) {
        if ( $term instanceof WP_Term && ! isset( $claimed[ (int) $term->term_id ] ) ) {
            $out[ (int) $term->term_id ] = $term;
        }
    }
    return $out;
}

/**
 * The orphan channels wp_forms_list lists (term id => WP_Term): under "Contact Form 7", claimed by
 * no form, holding at least one message. The only channels a `channel-<id>` form id may name.
 * $claimed: channel term id => anything, from cowboy_mcp_forms_cf7_channel_forms() when omitted.
 */
function cowboy_mcp_forms_cf7_listed_orphans( ?array $claimed = null ): array {
    $out = [];
    foreach ( cowboy_mcp_forms_cf7_orphan_channels( $claimed ?? cowboy_mcp_forms_cf7_channel_forms() ) as $term_id => $term ) {
        if ( cowboy_mcp_forms_cf7_count( $term_id, array_keys( COWBOY_MCP_FORMS_CF7_STATUSES ) ) ) {
            $out[ $term_id ] = $term;   // no form and no messages: nothing to read, not listed
        }
    }
    return $out;
}

/** Messages on a channel (this channel only, not its children) in the given post statuses. */
function cowboy_mcp_forms_cf7_count( int $channel, array $statuses = [ 'publish' ] ): int {
    if ( ! $channel ) {
        return 0;
    }
    $query = new WP_Query( [
        'post_type'              => Flamingo_Inbound_Message::post_type,
        'post_status'            => $statuses,
        'tax_query'              => [ [ 'taxonomy' => Flamingo_Inbound_Message::channel_taxonomy, 'field' => 'term_id', 'terms' => $channel, 'include_children' => false ] ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- one indexed term, ids only.
        'fields'                 => 'ids',
        'posts_per_page'         => 1,
        'no_found_rows'          => false,
        'update_post_meta_cache' => false,
        'update_post_term_cache' => false,
    ] );
    return (int) $query->found_posts;
}

/**
 * Field names (name => null) from the newest message on a channel: the only field list there is
 * when CF7 is inactive or the form is gone. `_fields` holds the names with null values.
 */
function cowboy_mcp_forms_cf7_channel_field_names( int $channel ): array {
    if ( ! $channel ) {
        return [];
    }
    $query = new WP_Query( [
        'post_type'              => Flamingo_Inbound_Message::post_type,
        'post_status'            => array_keys( COWBOY_MCP_FORMS_CF7_STATUSES ),
        'tax_query'              => [ [ 'taxonomy' => Flamingo_Inbound_Message::channel_taxonomy, 'field' => 'term_id', 'terms' => $channel, 'include_children' => false ] ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- one indexed term, ids only.
        'fields'                 => 'ids',
        'posts_per_page'         => 1,
        'orderby'                => [ 'date' => 'DESC', 'ID' => 'DESC' ],
        'no_found_rows'          => true,
        'update_post_meta_cache' => false,
        'update_post_term_cache' => false,
    ] );
    if ( ! $query->posts ) {
        return [];
    }
    $names = get_post_meta( (int) $query->posts[0], '_fields', true );
    return is_array( $names ) ? array_fill_keys( array_map( 'strval', array_keys( $names ) ), null ) : [];
}

/**
 * Every CF7 form with its stored fields and, with Flamingo, its active (inbox) message count; then
 * any Flamingo channel whose form is gone but which still holds messages.
 */
function cowboy_mcp_forms_cf7_forms(): array {
    $stores  = class_exists( 'Flamingo_Inbound_Message' );
    $out     = [];
    $claimed = [];
    foreach ( cowboy_mcp_forms_cf7_form_records() as $record ) {
        $channel = $stores ? cowboy_mcp_forms_cf7_channel( $record['id'], $record['slug'] ) : 0;
        if ( $channel ) {
            $claimed[ $channel ] = true;
        }
        $types = $record['form'] ? cowboy_mcp_forms_cf7_tag_types( $record['form'] ) : cowboy_mcp_forms_cf7_channel_field_names( $channel );
        $out[] = [
            'id'      => (string) $record['id'],
            'title'   => $record['title'],
            'entries' => $stores ? cowboy_mcp_forms_cf7_count( $channel ) : null,
            'fields'  => cowboy_mcp_forms_cf7_field_items( $types ),
        ];
    }
    if ( ! $stores ) {
        return $out;
    }
    foreach ( cowboy_mcp_forms_cf7_listed_orphans( $claimed ) as $term_id => $term ) {
        $out[] = [
            'id'      => 'channel-' . $term_id,
            'title'   => (string) $term->name,
            'entries' => cowboy_mcp_forms_cf7_count( $term_id ),
            'fields'  => cowboy_mcp_forms_cf7_field_items( cowboy_mcp_forms_cf7_channel_field_names( $term_id ) ),
        ];
    }
    return $out;
}

/**
 * A form id from wp_forms_list as {channel: int, types: ?array (name => basetype, null without
 * CF7 tags)}, or the "no form" refusal. A form that has no channel yet has channel 0 (no entries).
 */
function cowboy_mcp_forms_cf7_resolve_form( string $form_id ): array|WP_Error {
    $missing = new WP_Error( 'unknown_form', sprintf( 'No form %s in Contact Form 7. Forms are listed by wp_forms_list.', $form_id ) );

    if ( preg_match( '/^channel-([1-9]\d*)$/', $form_id, $m ) ) {
        // Only an orphan CF7 channel wp_forms_list lists: never the "Contact Form 7" parent (it
        // holds every form's channel), a live form's channel (it has its own id) or another
        // plugin's Flamingo channel.
        return isset( cowboy_mcp_forms_cf7_listed_orphans()[ (int) $m[1] ] ) ? [ 'channel' => (int) $m[1], 'types' => null ] : $missing;
    }
    if ( ! preg_match( '/^[1-9]\d*$/', $form_id ) ) {
        return $missing;
    }
    $post = get_post( (int) $form_id );
    if ( ! $post instanceof WP_Post || COWBOY_MCP_FORMS_CF7_POST_TYPE !== $post->post_type ) {
        return $missing;
    }
    $types = null;
    if ( class_exists( 'WPCF7_ContactForm' ) ) {
        $found = WPCF7_ContactForm::find( [ 'p' => (int) $post->ID, 'posts_per_page' => 1 ] );
        $types = $found ? cowboy_mcp_forms_cf7_tag_types( $found[0] ) : null;
    }
    return [ 'channel' => cowboy_mcp_forms_cf7_channel( (int) $post->ID, (string) $post->post_name ), 'types' => $types ];
}

/* ----------------------------------------------------------------
 *  Entries
 * ---------------------------------------------------------------- */

/**
 * One Flamingo message in the entry shape. Values come from the message's `fields` (the
 * `_field_*` meta, in submission order); the submitter from `_meta` (remote_ip, user_agent, url).
 * The constructor loads other meta into properties this code never reads.
 */
function cowboy_mcp_forms_cf7_shape( Flamingo_Inbound_Message $msg, WP_Post $post, string $form_id, ?array $types, bool $with_files ): array {
    $fields = [];
    foreach ( is_array( $msg->fields ) ? $msg->fields : [] as $name => $value ) {
        $name     = (string) $name;
        $basetype = is_array( $types ) && isset( $types[ $name ] ) ? $types[ $name ] : null;
        $fields[] = [ 'id' => $name, 'label' => $name, 'kind' => cowboy_mcp_forms_cf7_kind( $name, $basetype ), 'value' => $value ];
    }
    $meta = is_array( $msg->meta ) ? $msg->meta : [];
    $gmt  = (string) $post->post_date_gmt;
    if ( '' === $gmt || str_starts_with( $gmt, '0000-00-00' ) ) {
        $gmt = get_gmt_from_date( (string) $post->post_date );
    }
    return cowboy_mcp_forms_entry_shape(
        'cf7',
        $form_id,
        (string) $post->ID,
        $gmt,
        COWBOY_MCP_FORMS_CF7_STATUSES[ $post->post_status ] ?? 'active',
        $fields,
        [
            'ip'         => $meta['remote_ip'] ?? null,
            'user_agent' => $meta['user_agent'] ?? null,
            'user_id'    => null,
            'page_url'   => $meta['url'] ?? null,
            'location'   => null,
        ],
        // Flamingo stores no files: a CF7 upload field holds the file's SHA-256 hash.
        $with_files ? [] : null
    );
}

/**
 * Entries of one form: {entries, total}. $q: {form_id, status, since, until (UTC bounds),
 * search, page, per_page}. Through Flamingo_Inbound_Message::find() with every default it would
 * otherwise apply (10 a page, oldest first, spam and trash left out) set explicitly.
 */
function cowboy_mcp_forms_cf7_entries( array $q ): array|WP_Error {
    $form = cowboy_mcp_forms_cf7_resolve_form( (string) $q['form_id'] );
    if ( is_wp_error( $form ) ) {
        return $form;
    }
    if ( ! $form['channel'] ) {
        return [ 'entries' => [], 'total' => 0 ];   // the form has never stored a message
    }

    $statuses = 'all' === $q['status'] ? array_keys( COWBOY_MCP_FORMS_CF7_STATUSES ) : [ array_search( $q['status'], COWBOY_MCP_FORMS_CF7_STATUSES, true ) ];
    $args     = [
        // This channel only: find()'s channel_id clause would include child terms.
        'tax_query'      => [ [ 'taxonomy' => Flamingo_Inbound_Message::channel_taxonomy, 'field' => 'term_id', 'terms' => $form['channel'], 'include_children' => false ] ], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- one indexed term.
        'post_status'    => $statuses,
        'posts_per_page' => (int) $q['per_page'],
        'offset'         => ( (int) $q['page'] - 1 ) * (int) $q['per_page'],
        'orderby'        => [ 'date' => 'DESC', 'ID' => 'DESC' ],
        'order'          => 'DESC',
    ];
    $date = [];
    if ( null !== $q['since'] ) {
        $date['after'] = $q['since'];
    }
    if ( null !== $q['until'] ) {
        $date['before'] = $q['until'];
    }
    if ( $date ) {
        $args['date_query'] = [ $date + [ 'column' => 'post_date_gmt', 'inclusive' => true ] ];
    }
    if ( null !== $q['search'] ) {
        $args['s'] = $q['search'];   // WP_Query search: title and the stored copy of the values
    }

    $found   = Flamingo_Inbound_Message::find( $args );
    $total   = Flamingo_Inbound_Message::count();   // no args: the found_posts of that find()
    if ( ! $found && $args['offset'] > 0 ) {
        // WP_Query leaves found_posts at 0 for an empty page: count from the first row instead.
        Flamingo_Inbound_Message::find( [ 'posts_per_page' => 1, 'offset' => 0 ] + $args );
        $total = Flamingo_Inbound_Message::count();
    }
    $entries = [];
    foreach ( $found as $msg ) {
        $post = get_post( (int) $msg->id() );
        if ( $post instanceof WP_Post ) {
            $entries[] = cowboy_mcp_forms_cf7_shape( $msg, $post, (string) $q['form_id'], $form['types'], false );
        }
    }
    return [ 'entries' => $entries, 'total' => $total ];
}

/**
 * One message by id, with files. Anything that is not a Flamingo message (another post type, a
 * missing id, a non-numeric id) gets the same refusal, so post ids can't be probed.
 */
function cowboy_mcp_forms_cf7_entry( string $entry_id ): array|WP_Error {
    $missing = new WP_Error( 'unknown_entry', sprintf( 'No entry %s in Contact Form 7 (Flamingo). Entries are listed by wp_forms_list_entries.', $entry_id ) );
    if ( ! preg_match( '/^[1-9]\d*$/', $entry_id ) ) {
        return $missing;
    }
    $post = get_post( (int) $entry_id );
    // The Flamingo constructor reads any post's meta (class-inbound-message.php:208-209): check first.
    if ( ! $post instanceof WP_Post || Flamingo_Inbound_Message::post_type !== $post->post_type || ! isset( COWBOY_MCP_FORMS_CF7_STATUSES[ $post->post_status ] ) ) {
        return $missing;
    }

    // Only messages on a CF7 form's channel or on an orphan channel wp_forms_list lists: not
    // other plugins' Flamingo messages, the "Contact Form 7" parent, or messages with no channel.
    $terms   = wp_get_object_terms( $post->ID, Flamingo_Inbound_Message::channel_taxonomy, [ 'orderby' => 'term_id' ] );
    $forms   = cowboy_mcp_forms_cf7_channel_forms();
    $orphans = null;
    $form_id = '';
    foreach ( is_array( $terms ) ? $terms : [] as $term ) {
        $channel = (int) $term->term_id;
        if ( isset( $forms[ $channel ] ) ) {
            $form_id = $forms[ $channel ];
            break;
        }
        $orphans ??= cowboy_mcp_forms_cf7_listed_orphans( $forms );
        if ( isset( $orphans[ $channel ] ) ) {
            $form_id = 'channel-' . $channel;
            break;
        }
    }
    if ( '' === $form_id ) {
        return $missing;
    }
    $form  = cowboy_mcp_forms_cf7_resolve_form( $form_id );
    $types = is_wp_error( $form ) ? null : $form['types'];
    return cowboy_mcp_forms_cf7_shape( new Flamingo_Inbound_Message( $post ), $post, $form_id, $types, true );
}
