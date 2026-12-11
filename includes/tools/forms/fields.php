<?php
/**
 * Forms domain: field kinds, value conversion and the one entry shape every adapter returns.
 *
 * Kinds (spec "Field kinds"): email, phone, name, address, file, password (always dropped),
 * consent, hidden (hidden fields and vendor-flagged personal data the type says nothing more
 * about) and free_text for everything else. Values pass Cowboy_MCP_Privacy::mask() by kind,
 * which is a no-op while "Mask personal details" is off.
 */

defined( 'ABSPATH' ) || exit;

/** Longest value returned, in characters; longer ones are cut and flagged `truncated`. */
const COWBOY_MCP_FORMS_VALUE_CAP = 10000;

/**
 * Field type => kind, per plugin, as each stores its types: CF7 tag basetype, Gravity Forms
 * `type` / `inputType`, Fluent Forms `element` / `attributes.type`, Ninja Forms `type` (the
 * field class `_name`), WPForms `type`. Types not listed are free_text.
 */
function cowboy_mcp_forms_kind_map( string $provider ): array {
    return match ( $provider ) {
        'cf7'          => [
            'email'      => 'email',
            'tel'        => 'phone',
            'file'       => 'file',
            'hidden'     => 'hidden',
            'acceptance' => 'consent',
        ],
        'gravityforms' => [
            'email'      => 'email',
            'phone'      => 'phone',
            'name'       => 'name',
            'address'    => 'address',
            'fileupload' => 'file',
            'post_image' => 'file',
            'password'   => 'password',
            'consent'    => 'consent',
            'hidden'     => 'hidden',
            'signature'  => 'hidden',
        ],
        'fluentform'   => [
            'input_email'         => 'email',
            'email'               => 'email',
            'phone'               => 'phone',
            'tel'                 => 'phone',
            'input_name'          => 'name',
            'address'             => 'address',
            'input_file'          => 'file',
            'input_image'         => 'file',
            'file'                => 'file',
            'input_password'      => 'password',
            'password'            => 'password',
            'input_hidden'        => 'hidden',
            'hidden'              => 'hidden',
            'gdpr_agreement'      => 'consent',
            'terms_and_condition' => 'consent',
            'signature'           => 'hidden',   // Pro; stored as an image URL (FluentConversational Converter.php:102)
        ],
        'ninja-forms'  => [
            'email'              => 'email',
            'phone'              => 'phone',
            'firstname'          => 'name',
            'lastname'           => 'name',
            'address'            => 'address',
            'address2'           => 'address',
            'city'               => 'address',
            'zip'                => 'address',
            'liststate'          => 'address',
            'listcountry'        => 'address',
            'file_upload'        => 'file',
            'password'           => 'password',
            'passwordconfirm'    => 'password',
            'hidden'             => 'hidden',
            'signature'          => 'hidden',
        ],
        'wpforms'      => [
            'email'         => 'email',
            'phone'         => 'phone',
            'name'          => 'name',
            'address'       => 'address',
            'file-upload'   => 'file',
            'camera'        => 'file',
            'password'      => 'password',
            'hidden'        => 'hidden',
            'gdpr-checkbox' => 'consent',
            'signature'     => 'hidden',
        ],
        default        => [],
    };
}

/**
 * The kind a field's name, key or label suggests, for fields whose type says only free text
 * (a text box named `name` or labelled "Full Name"): `email`, `e-mail`, `*-email`, "Email Address"
 * → email; `tel`, `phone`, `mobile`, "Phone Number" → phone; `name`, `*-name`, "Your Name" → name;
 * `address`, `street`, `city`, `zip`, `postcode`, `postal` and their `*-` / spaced forms → address;
 * else free_text. A trailing `*`, `:` or `?` ("Name *") is ignored.
 */
function cowboy_mcp_forms_kind_by_name( string $name ): string {
    $name = (string) preg_replace( '/[\s*:?]+$/u', '', strtolower( trim( $name ) ) );
    $sep  = '(?:^|[-_.:\s])';
    if ( preg_match( "/{$sep}e-?mail(?:[-_\s]?address)?$/", $name ) ) {
        return 'email';
    }
    if ( preg_match( "/{$sep}(?:tel|phone|telephone|mobile)(?:[-_\s]?(?:number|no))?$/", $name ) ) {
        return 'phone';
    }
    if ( preg_match( "/{$sep}name$/", $name ) ) {
        return 'name';
    }
    if ( preg_match( "/{$sep}(?:address(?:[-_\s]?(?:line[-_\s]?)?[0-9])?|street|city|zip(?:[-_\s]?code)?|post[-_\s]?code|postal(?:[-_\s]?code)?)$/", $name ) ) {
        return 'address';
    }
    return 'free_text';
}

/**
 * A field's kind. $field_def: `type` (the plugin's field type), optional `input_type` (Gravity
 * inputType, Fluent attributes.type: a field can be shown as another type, so both count),
 * optional `personal` (Ninja personally_identifiable, Gravity personalDataErase) and optional
 * `names` (the field's key, name attribute and labels). The most telling kind of the two types
 * wins; password beats everything, so it is always dropped. A field the types call free text
 * takes the kind its names suggest (cowboy_mcp_forms_kind_by_name()).
 */
function cowboy_mcp_forms_kind( string $provider, array $field_def ): string {
    static $rank = [ 'password' => 6, 'file' => 5, 'email' => 4, 'phone' => 4, 'name' => 4, 'address' => 4, 'consent' => 3, 'hidden' => 2 ];

    $map  = cowboy_mcp_forms_kind_map( $provider );
    $best = null;
    foreach ( [ $field_def['type'] ?? null, $field_def['input_type'] ?? null ] as $type ) {
        if ( ! is_string( $type ) || '' === $type ) {
            continue;
        }
        $kind = $map[ strtolower( trim( $type ) ) ] ?? null;
        if ( null !== $kind && ( null === $best || $rank[ $kind ] > $rank[ $best ] ) ) {
            $best = $kind;
        }
    }
    if ( null !== $best ) {
        return $best;
    }
    if ( ! empty( $field_def['personal'] ) ) {
        return 'hidden';
    }
    foreach ( (array) ( $field_def['names'] ?? [] ) as $name ) {
        $kind = is_scalar( $name ) ? cowboy_mcp_forms_kind_by_name( (string) $name ) : 'free_text';
        if ( 'free_text' !== $kind ) {
            return $kind;
        }
    }
    return 'free_text';
}

/**
 * A wp_forms_list field item {id, label, type, kind}, or null for a password field (never
 * listed, never returned).
 */
function cowboy_mcp_forms_field_item( string $provider, string $id, string $label, array $field_def ): ?array {
    $kind = cowboy_mcp_forms_kind( $provider, $field_def );
    if ( 'password' === $kind ) {
        return null;
    }
    return [
        'id'    => $id,
        'label' => '' === $label ? $id : $label,
        'type'  => (string) ( $field_def['type'] ?? '' ),
        'kind'  => $kind,
    ];
}

/**
 * One stored value as returned to agents: {value[, truncated: true]}. Text conversion (a
 * multi-choice list stays a list of labels; a composite such as a name or an address is joined),
 * invalid UTF-8 repaired, at most COWBOY_MCP_FORMS_VALUE_CAP characters in all, then masked by
 * kind when "Mask personal details" is on.
 */
function cowboy_mcp_forms_value( mixed $raw, string $kind ): array {
    $budget    = COWBOY_MCP_FORMS_VALUE_CAP;
    $truncated = false;

    if ( is_object( $raw ) ) {
        $raw = get_object_vars( $raw );
    }
    if ( is_array( $raw ) && $raw && cowboy_mcp_forms_is_scalar_list( $raw ) ) {
        $value = [];
        foreach ( $raw as $item ) {
            if ( $budget <= 0 ) {
                $truncated = true;
                break;
            }
            $value[] = cowboy_mcp_forms_text( $item, $budget, $truncated );
        }
    } elseif ( is_array( $raw ) ) {
        $parts = [];
        array_walk_recursive( $raw, static function ( $item ) use ( &$parts ) {
            if ( is_scalar( $item ) && '' !== trim( (string) $item ) ) {
                $parts[] = is_bool( $item ) ? ( $item ? '1' : '0' ) : trim( (string) $item );
            }
        } );
        $value = cowboy_mcp_forms_text( implode( 'name' === $kind ? ' ' : ', ', $parts ), $budget, $truncated );
    } else {
        $value = cowboy_mcp_forms_text( $raw, $budget, $truncated );
    }

    $out = [ 'value' => Cowboy_MCP_Privacy::mask( $value, $kind ) ];
    if ( $truncated ) {
        $out['truncated'] = true;
    }
    return $out;
}

/** True for a non-empty list (keys 0..n-1) of scalars or nulls. */
function cowboy_mcp_forms_is_scalar_list( array $value ): bool {
    if ( array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {   // array_is_list() is PHP 8.1
        return false;
    }
    foreach ( $value as $item ) {
        if ( null !== $item && ! is_scalar( $item ) ) {
            return false;
        }
    }
    return true;
}

/** A scalar as valid UTF-8 text, cut to the remaining character budget (shared by a list's items). */
function cowboy_mcp_forms_text( mixed $raw, int &$budget, bool &$truncated ): string {
    if ( null === $raw || ! is_scalar( $raw ) ) {
        $text = '';
    } elseif ( is_bool( $raw ) ) {
        $text = $raw ? '1' : '0';
    } else {
        $text = (string) $raw;
    }
    if ( 1 !== preg_match( '//u', $text ) ) {
        // mb_scrub first: before WP 6.9, wp_check_invalid_utf8( …, true ) is iconv(), which
        // returns false (an empty value) on the bytes it should repair.
        $text = function_exists( 'mb_scrub' ) ? mb_scrub( $text, 'UTF-8' ) : (string) wp_check_invalid_utf8( $text, true );
    }
    // A byte length within the budget is a character length within it too: skip counting.
    if ( strlen( $text ) > $budget && mb_strlen( $text, 'UTF-8' ) > $budget ) {
        $text      = Cowboy_MCP_Privacy::cut_text( $text, max( 0, $budget ) );
        $truncated = true;
    }
    $budget -= mb_strlen( $text, 'UTF-8' );
    return $text;
}

/** A stored UTC 'Y-m-d H:i:s' as ISO 8601 in the site timezone, or null when unset or unreadable. */
function cowboy_mcp_forms_iso_date( string $utc ): ?string {
    $utc = trim( $utc );
    if ( '' === $utc || str_starts_with( $utc, '0000-00-00' ) ) {
        return null;
    }
    try {
        $date = new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) );
    } catch ( \Exception $e ) {
        return null;
    }
    return $date->setTimezone( wp_timezone() )->format( 'c' );
}

/**
 * The entry shape (spec): {provider, form_id, entry_id, created, status, fields, submitter[,
 * files]}. $fields: [{id, label, kind, value (raw)}]; password fields are dropped. $submitter:
 * {ip, user_agent, user_id, page_url, location}, each null where the plugin keeps none; masked
 * by kind (page_url as free text), user_id kept. $files (wp_forms_get_entry only): [{field,
 * name, type, url}], masked as files.
 */
function cowboy_mcp_forms_entry_shape( string $provider, string $form_id, string $entry_id, string $created_utc, string $status, array $fields, array $submitter, ?array $files = null ): array {
    $out_fields = [];
    foreach ( $fields as $field ) {
        $kind = (string) ( $field['kind'] ?? 'free_text' );
        if ( 'password' === $kind ) {
            continue;
        }
        $value = cowboy_mcp_forms_value( $field['value'] ?? null, $kind );
        $item  = [
            'id'    => (string) ( $field['id'] ?? '' ),
            'label' => (string) ( $field['label'] ?? '' ),
            'kind'  => $kind,
            'value' => $value['value'],
        ];
        if ( ! empty( $value['truncated'] ) ) {
            $item['truncated'] = true;
        }
        $out_fields[] = $item;
    }

    $who = [];
    foreach ( [ 'ip' => 'ip', 'user_agent' => 'user_agent', 'user_id' => null, 'page_url' => 'free_text', 'location' => 'location' ] as $key => $kind ) {
        $raw = $submitter[ $key ] ?? null;
        if ( null === $kind ) {
            $who[ $key ] = is_numeric( $raw ) && (int) $raw > 0 ? (int) $raw : null;
        } elseif ( null === $raw || ( is_scalar( $raw ) && '' === trim( (string) $raw ) ) ) {
            $who[ $key ] = null;
        } else {
            $who[ $key ] = cowboy_mcp_forms_value( $raw, $kind )['value'];
        }
    }

    $out = [
        'provider'  => $provider,
        'form_id'   => $form_id,
        'entry_id'  => $entry_id,
        'created'   => cowboy_mcp_forms_iso_date( $created_utc ),
        'status'    => $status,
        'fields'    => $out_fields,
        'submitter' => $who,
    ];
    if ( null !== $files ) {
        $out['files'] = [];
        foreach ( $files as $file ) {
            $file = [
                'field' => (string) ( $file['field'] ?? '' ),
                'name'  => (string) ( $file['name'] ?? '' ),
                'type'  => (string) ( $file['type'] ?? '' ),
                'url'   => (string) ( $file['url'] ?? '' ),
            ];
            $out['files'][] = Cowboy_MCP_Privacy::mask( $file, 'file' );
        }
    }
    return $out;
}
