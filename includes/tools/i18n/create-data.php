<?php
/**
 * What a translated event or product still lacks. The Events Calendar and WooCommerce keep dates, prices and the like in
 * hidden custom fields, which Polylang copies only when a plugin asks for it. wp_i18n_create_translation does not copy
 * them either: it looks at the new post and says what is missing and how to add it.
 */

defined( 'ABSPATH' ) || exit;

/** Hidden field of an event => argument of wp_events_update, with its place in the answer of wp_events_get if that differs. */
const COWBOY_MCP_I18N_EVENT_FIELDS = [
    '_EventStartDate'        => 'start_date (start.local)',
    '_EventEndDate'          => 'end_date (end.local)',
    '_EventTimezone'         => 'timezone (start.timezone)',
    '_EventAllDay'           => 'all_day',
    '_EventRecurrence'       => 'recurrence (recurrence.rrule)',
    '_EventVenueID'          => 'venue_id (venue.id)',
    '_EventOrganizerID'      => 'organizer_ids',
    '_EventCost'             => 'cost',
    '_EventCurrencySymbol'   => 'currency_symbol',
    '_EventCurrencyPosition' => 'currency_position',
    '_EventURL'              => 'url',
    '_tribe_featured'        => 'featured',
    '_EventHideFromUpcoming' => 'hide_from_upcoming',
    '_EventShowMap'          => 'show_map',
];

/** Fields of an event that no tool of ours sets, in plain words. */
const COWBOY_MCP_I18N_EVENT_OWNER_FIELDS = [
    '_EventCurrencyCode' => 'currency code',
    '_EventShowMapLink'  => 'map link',
];

/** The same as the first table, for a product: wp_woo_update_product and wp_woo_get_product. */
const COWBOY_MCP_I18N_PRODUCT_FIELDS = [
    '_regular_price'         => 'regular_price',
    '_sale_price'            => 'sale_price',
    '_manage_stock'          => 'manage_stock',
    '_stock'                 => 'stock_quantity',
    '_weight'                => 'weight',
    '_length'                => 'length (dimensions.length)',
    '_width'                 => 'width (dimensions.width)',
    '_height'                => 'height (dimensions.height)',
    '_virtual'               => 'virtual',
    '_downloadable'          => 'downloadable',
    '_tax_status'            => 'tax_status',
    '_tax_class'             => 'tax_class',
    '_product_image_gallery' => 'gallery_image_ids',
];

/** Fields of a product that no tool of ours can set on an existing one, in plain words. */
const COWBOY_MCP_I18N_PRODUCT_OWNER_FIELDS = [
    '_sale_price_dates_from'     => 'sale price and its dates',
    '_sale_price_dates_to'       => 'sale price and its dates',
    '_product_attributes'        => 'attributes',
    '_default_attributes'        => 'default variation',
    '_children'                  => 'grouped products',
    '_product_url'               => 'product URL',
    '_button_text'               => 'button text',
    '_downloadable_files'        => 'files to download',
    '_download_limit'            => 'download limit',
    '_download_expiry'           => 'download expiry',
    '_stock_status'              => 'stock status',
    '_backorders'                => 'backorders',
    '_low_stock_amount'          => 'low stock threshold',
    '_sold_individually'         => 'sold individually',
    '_upsell_ids'                => 'upsells',
    '_crosssell_ids'             => 'cross-sells',
    '_purchase_note'             => 'purchase note',
    '_wc_video_gallery'          => 'video gallery',
    '_customs_commodity_code'    => 'customs data',
    '_customs_country_of_origin' => 'customs data',
    '_customs_description'       => 'customs data',
    '_cogs_total_value'          => 'cost of goods',
    '_mpn'                       => 'manufacturer part number',
];

/** Values that say no more than an empty field does. */
const COWBOY_MCP_I18N_DATA_DEFAULTS = [ '_tax_status' => 'taxable', '_stock_status' => 'instock', '_download_limit' => '-1', '_download_expiry' => '-1' ];

/** Where 0 is a value of its own: free, or sold out. */
const COWBOY_MCP_I18N_DATA_ZERO = [ '_regular_price', '_sale_price', '_price', '_stock', '_low_stock_amount', '_EventCost' ];

function cowboy_mcp_i18n_has_data( int $id, string $key ): bool {
    $value = get_post_meta( $id, $key, true );
    if ( ! is_scalar( $value ) ) {
        return ! empty( $value );
    }
    $value = (string) $value;
    return ! in_array( $value, [ '', 'no', 'false', COWBOY_MCP_I18N_DATA_DEFAULTS[ $key ] ?? '' ], true )
        && ( '0' !== $value || in_array( $key, COWBOY_MCP_I18N_DATA_ZERO, true ) );
}

/**
 * Whether this hidden field is one of The Events Calendar's or WooCommerce's own: by their lists, not by how the name
 * begins, because another plugin may keep who can see the event in a field such as _EventMembersOnly.
 */
function cowboy_mcp_i18n_is_data_field( WP_Post $source, string $key ): bool {
    if ( 'tribe_events' === $source->post_type ) {
        return isset( COWBOY_MCP_I18N_EVENT_FIELDS[ $key ] ) || '_EventOccurrencesCount' === $key // Pro's count for a repeating event.
            || ( class_exists( 'Tribe__Events__Main' ) && in_array( $key, Tribe__Events__Main::instance()->metaTags, true ) );
    }
    $product = 'product' === $source->post_type && function_exists( 'wc_get_product' ) ? wc_get_product( $source->ID ) : null;
    return $product && ( isset( COWBOY_MCP_I18N_PRODUCT_OWNER_FIELDS[ $key ] )
        || in_array( $key, (array) $product->get_data_store()->get_internal_meta_keys(), true ) );
}

/**
 * What the source has and the translation lacks.
 *
 * @return array{main: bool, send: array<string,string>, owner: string[]} Whether the dates or the price are missing; field
 *         => argument for the tools; the rest in plain words.
 */
function cowboy_mcp_i18n_missing_data( WP_Post $source, int $new ): array {
    $lacks = static fn( $key ) => cowboy_mcp_i18n_has_data( $source->ID, $key ) && ! cowboy_mcp_i18n_has_data( $new, $key );
    if ( 'tribe_events' === $source->post_type ) {
        $send = array_filter( COWBOY_MCP_I18N_EVENT_FIELDS, $lacks, ARRAY_FILTER_USE_KEY );
        if ( ! Cowboy_MCP_Tools::events_pro_ready() ) {
            unset( $send['_EventRecurrence'] );
        }
        if ( isset( $send['_EventStartDate'] ) ) { // With the dates The Events Calendar switches the map on by itself.
            unset( $send['_EventShowMap'] );
            $send += cowboy_mcp_i18n_has_data( $source->ID, '_EventShowMap' ) ? [] : [ '_EventShowMap' => COWBOY_MCP_I18N_EVENT_FIELDS['_EventShowMap'] ];
        }
        return [ 'main' => isset( $send['_EventStartDate'] ), 'send' => $send, 'owner' => cowboy_mcp_i18n_event_owner_data( $source->ID, $new, isset( $send['_EventStartDate'] ) ) ];
    }
    if ( 'product' !== $source->post_type || ! function_exists( 'wc_get_product' ) ) {
        return [ 'main' => false, 'send' => [], 'owner' => [] ];
    }
    $send  = array_filter( COWBOY_MCP_I18N_PRODUCT_FIELDS, $lacks, ARRAY_FILTER_USE_KEY );
    $owner = array_filter( COWBOY_MCP_I18N_PRODUCT_OWNER_FIELDS, $lacks, ARRAY_FILTER_USE_KEY );
    if ( cowboy_mcp_i18n_has_data( $source->ID, '_manage_stock' ) ) {
        unset( $owner['_stock_status'] ); // It follows from the quantity.
    } else {
        unset( $send['_stock'] );
    }
    if ( in_array( 'sale price and its dates', $owner, true ) ) {
        unset( $send['_sale_price'] ); // Without its dates the sale would never end.
    }
    $product = wc_get_product( $source->ID );
    $copy    = wc_get_product( $new );
    if ( $product && $product->is_type( 'variable' ) && $product->get_children() && ! ( $copy && $copy->get_children() ) ) {
        $owner = [ '_product_attributes' => $owner['_product_attributes'] ?? '', 'variations' => 'variations with their prices' ] + $owner;
    }
    return [ 'main' => $lacks( '_price' ), 'send' => $send, 'owner' => array_values( array_unique( array_filter( $owner ) ) ) ];
}

/** What only the owner can set on an event. $dates: whether its dates are still missing. @return string[] */
function cowboy_mcp_i18n_event_owner_data( int $source, int $new, bool $dates ): array {
    $owner = [];
    $code  = (string) get_post_meta( $source, '_EventCurrencyCode', true );
    if ( '' !== $code && function_exists( 'tribe_get_option' ) && tribe_get_option( 'defaultCurrencyCode', 'USD' ) !== $code && ! cowboy_mcp_i18n_has_data( $new, '_EventCurrencyCode' ) ) {
        $owner[] = COWBOY_MCP_I18N_EVENT_OWNER_FIELDS['_EventCurrencyCode'];
    }
    $link = cowboy_mcp_i18n_has_data( $source, '_EventShowMapLink' );
    $then = $dates || cowboy_mcp_i18n_has_data( $new, '_EventShowMapLink' ); // Switched on with the dates, like the map.
    if ( $link !== $then && cowboy_mcp_i18n_has_data( $source, '_EventVenueID' ) ) {
        $owner[] = COWBOY_MCP_I18N_EVENT_OWNER_FIELDS['_EventShowMapLink'] . ( $link ? '' : ' (off)' );
    }
    return $owner;
}

/**
 * The venue or the organizers for the translation: in its language where that one is published, else the source's. A draft
 * or a private one would show on the public event.
 *
 * @return array{0: string, 1: string[]} The ids, '' when they are the source's; translations that wait to be published.
 */
function cowboy_mcp_i18n_linked( WP_Post $source, string $key, string $lang ): array {
    $ids     = array_values( array_filter( array_map( 'intval', (array) get_post_meta( $source->ID, $key ) ) ) );
    $to      = $ids;
    $waiting = [];
    foreach ( $ids as $n => $id ) {
        $translation = cowboy_mcp_i18n_translation( 'post', $id, $lang );
        $status      = $translation ? get_post_status( $translation ) : '';
        if ( 'publish' === $status ) {
            $to[ $n ] = $translation;
        } elseif ( in_array( $status, [ 'draft', 'pending', 'future', 'private' ], true ) ) {
            $waiting[] = "translation {$translation} of " . ( '_EventVenueID' === $key ? 'venue' : 'organizer' ) . " {$id}";
        }
    }
    return [ $to === $ids ? '' : ( '_EventVenueID' === $key ? (string) $to[0] : '[' . implode( ', ', $to ) . ']' ), $waiting ];
}

/** The step about the dates of an event or the price of a product, and what else is missing. None when nothing is. */
function cowboy_mcp_i18n_data_steps( WP_Post $source, int $new, string $lang ): array {
    [ 'main' => $main, 'send' => $send, 'owner' => $owner ] = cowboy_mcp_i18n_missing_data( $source, $new );
    if ( ! $main && ! $send && ! $owner ) {
        return [];
    }
    $event           = 'tribe_events' === $source->post_type;
    [ $read, $edit ] = $event ? [ 'wp_events_get', 'wp_events_update' ] : [ 'wp_woo_get_product', 'wp_woo_update_product' ];
    $step            = $main ? 'The translation has no ' . ( $event ? 'dates' : 'price' ) . ' yet' : 'The translation lacks some data of the source';
    $waiting         = [];
    foreach ( array_intersect( [ '_EventVenueID', '_EventOrganizerID' ], array_keys( $send ) ) as $key ) {
        [ $ids, $wait ] = cowboy_mcp_i18n_linked( $source, $key, $lang );
        $waiting        = array_merge( $waiting, $wait );
        if ( $ids ) {
            $send[ $key ] = strtok( $send[ $key ], ' ' ) . " {$ids}";
        }
    }
    if ( $send && ! ( Cowboy_MCP_Tools::tool_permitted( $read ) && Cowboy_MCP_Tools::tool_permitted( $edit ) ) ) {
        $words = array_map( static fn( $argument ) => str_replace( '_', ' ', (string) preg_replace( [ '/ .*/', '/_ids?$/', '/^(start|end)_date$|^timezone$/' ], [ '', '', 'dates' ], $argument ) ), $send );
        $owner = array_values( array_unique( [ ...array_values( $words ), ...$owner ] ) );
        $send  = [];
    }
    if ( $send ) {
        $step .= ( $main && $event ? ', and The Events Calendar refuses an update without them' : '' )
            . ". Send in one call with {$edit}, as {$read} shows them for the source: " . implode( ', ', $send );
    }
    $step .= '.' . ( isset( $send['_stock'] ) ? ' Each translation counts its own stock.' : '' )
        . ( $owner ? ' The owner has to set in wp-admin: ' . implode( ', ', $owner ) . '.' : '' );
    $once  = $event ? [] : array_keys( array_filter( [ 'SKU' => '_sku', 'GTIN' => '_global_unique_id' ], static fn( $key ) => cowboy_mcp_i18n_has_data( $source->ID, $key ) ) );
    if ( $once ) {
        $step .= ' Leave out the ' . implode( ' and the ', $once ) . ': WooCommerce accepts each only once.';
    }
    if ( $waiting ) {
        $step .= ' Not published yet: ' . implode( ', ', $waiting ) . '. Switch the event to a translation once it is published.';
    }
    return [ $step ];
}

/** The step about hidden fields that were not copied. $hidden: their names. */
function cowboy_mcp_i18n_hidden_step( WP_Post $source, array $hidden, bool $live ): string {
    $others = array_filter( $hidden, static fn( $key ) => ! cowboy_mcp_i18n_is_data_field( $source, $key ) );
    $step   = 'The hidden custom fields in hidden_fields_left_out were not copied.';
    if ( count( $others ) < count( $hidden ) ) {
        $step .= 'tribe_events' === $source->post_type ? ' Those of The Events Calendar hold the data of the event.' : ' Those of WooCommerce hold the data of the product.';
    }
    if ( $others ) {
        $them  = count( $others ) < count( $hidden ) ? 'the others' : 'them';
        $step .= ( $live ? " The translation is already live: the owner should check {$them} now" : " The owner should check {$them} before the translation is published" )
            . ': a plugin may use one to restrict who can see the page.';
    }
    return $step;
}
