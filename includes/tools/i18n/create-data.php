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

/** The same for a product: wp_woo_update_product and wp_woo_get_product. */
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
    '_sale_price_dates_from' => 'sale price and its dates',
    '_sale_price_dates_to'   => 'sale price and its dates',
    '_product_attributes'    => 'attributes',
    '_children'              => 'grouped products',
    '_product_url'           => 'product URL',
    '_button_text'           => 'button text',
    '_downloadable_files'    => 'files to download',
    '_download_limit'        => 'download limit',
    '_download_expiry'       => 'download expiry',
    '_stock_status'          => 'stock status',
    '_backorders'            => 'backorders',
    '_low_stock_amount'      => 'low stock threshold',
    '_sold_individually'     => 'sold individually',
    '_upsell_ids'            => 'upsells',
    '_crosssell_ids'         => 'cross-sells',
    '_purchase_note'         => 'purchase note',
];

/** Values that say no more than an empty field does. */
const COWBOY_MCP_I18N_DATA_DEFAULTS = [ '_tax_status' => 'taxable', '_stock_status' => 'instock', '_download_limit' => '-1', '_download_expiry' => '-1' ];

/** Where 0 is a value of its own: free, or sold out. */
const COWBOY_MCP_I18N_DATA_ZERO = [ '_regular_price', '_sale_price', '_price', '_stock', '_low_stock_amount', '_EventCost' ];

function cowboy_mcp_i18n_has_data( int $id, string $key ): bool {
    $value = $id ? get_post_meta( $id, $key, true ) : '';
    if ( ! is_scalar( $value ) ) {
        return ! empty( $value );
    }
    $value = (string) $value;
    return ! in_array( $value, [ '', 'no', 'false', COWBOY_MCP_I18N_DATA_DEFAULTS[ $key ] ?? '' ], true )
        && ( '0' !== $value || in_array( $key, COWBOY_MCP_I18N_DATA_ZERO, true ) );
}

/** Whether this hidden field is one of The Events Calendar's or WooCommerce's own. */
function cowboy_mcp_i18n_is_data_field( WP_Post $source, string $key ): bool {
    if ( 'tribe_events' === $source->post_type ) {
        return str_starts_with( $key, '_Event' ) || isset( COWBOY_MCP_I18N_EVENT_FIELDS[ $key ] );
    }
    $product = 'product' === $source->post_type && function_exists( 'wc_get_product' ) ? wc_get_product( $source->ID ) : null;
    return $product && ( isset( COWBOY_MCP_I18N_PRODUCT_OWNER_FIELDS[ $key ] )
        || in_array( $key, (array) $product->get_data_store()->get_internal_meta_keys(), true ) );
}

/**
 * What the source has and the translation lacks. Without $new: what may be missing, for the preview.
 *
 * @return array{main: bool, send: array<string,string>, owner: string[]} Whether the dates or the price are missing; field
 *         => argument for the tools; the rest in plain words.
 */
function cowboy_mcp_i18n_missing_data( WP_Post $source, int $new = 0 ): array {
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
        return [ 'main' => isset( $send['_EventStartDate'] ), 'send' => $send, 'owner' => [] ];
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
    $copy    = $new ? wc_get_product( $new ) : null;
    if ( $product && $product->is_type( 'variable' ) && $product->get_children() && ! ( $copy && $copy->get_children() ) ) {
        $owner = [ '_product_attributes' => $owner['_product_attributes'] ?? '', 'variations' => 'variations with their prices' ] + $owner;
    }
    return [ 'main' => $lacks( '_price' ), 'send' => $send, 'owner' => array_values( array_unique( array_filter( $owner ) ) ) ];
}

/** The ids of a venue or organizer in the language of the translation, when one of them has a translation. Else ''. */
function cowboy_mcp_i18n_linked_ids( WP_Post $source, string $key, string $lang ): string {
    $ids = array_values( array_filter( array_map( 'intval', (array) get_post_meta( $source->ID, $key ) ) ) );
    $to  = array_map( static fn( $id ) => cowboy_mcp_i18n_translation( 'post', $id, $lang ) ?: $id, $ids );
    if ( $to === $ids ) {
        return '';
    }
    return '_EventVenueID' === $key ? (string) $to[0] : '[' . implode( ', ', $to ) . ']';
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
    if ( $send && ( Cowboy_MCP_Drafts::active() || ! Cowboy_MCP_Tools::tool_permitted( $edit ) ) ) {
        $words = array_map( static fn( $argument ) => str_replace( '_', ' ', (string) preg_replace( [ '/ \(.*/', '/_ids?$/', '/^(start|end)_date$|^timezone$/' ], [ '', '', 'dates' ], $argument ) ), $send );
        $owner = array_values( array_unique( [ ...array_values( $words ), ...$owner ] ) );
        $send  = [];
    }
    if ( $send ) {
        $see = Cowboy_MCP_Tools::tool_permitted( $read );
        foreach ( $send as $key => $argument ) {
            $ids = in_array( $key, [ '_EventVenueID', '_EventOrganizerID' ], true ) ? cowboy_mcp_i18n_linked_ids( $source, $key, $lang ) : '';
            if ( $ids || ! $see ) {
                $send[ $key ] = strtok( $argument, ' ' ) . ( $ids ? " {$ids}" : '' );
            }
        }
        $step .= ( $main && $event ? ', and The Events Calendar refuses an update without them' : '' )
            . ". Send in one call with {$edit}, as " . ( $see ? "{$read} shows them for the source" : 'on the source' ) . ': ' . implode( ', ', $send ) . '.'
            . ( ! $event && cowboy_mcp_i18n_has_data( $source->ID, '_sku' ) ? ' Leave out the SKU: WooCommerce accepts each only once.' : '' )
            . ( isset( $send['_stock'] ) ? ' Each translation counts its own stock.' : '' );
    } else {
        $step .= '.';
    }
    return [ $step . ( $owner ? ' The owner has to add in wp-admin: ' . implode( ', ', $owner ) . '.' : '' ) ];
}

/** The same for the preview, which cannot know what other plugins will copy. */
function cowboy_mcp_i18n_data_preview( WP_Post $source ): array {
    if ( ! array_filter( cowboy_mcp_i18n_missing_data( $source ) ) ) {
        return [];
    }
    return [ ( 'tribe_events' === $source->post_type ? 'The Events Calendar keeps the dates of an event' : 'WooCommerce keeps the price and other data of a product' )
        . ' in hidden custom fields, which may not be copied. The result says what the translation then lacks and how to add it.' ];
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
