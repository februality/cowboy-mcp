<?php
/**
 * Cowboy MCP – "Mask personal details".
 *
 * One owner switch in wp-admin (cowboy_mcp_settings['mask_personal_data'], off by default, a
 * missing key reads as off) and the one helper the form-entry and email-log tools pass their
 * output through. Only output is masked: searches still run on stored values.
 */

defined( 'ABSPATH' ) || exit;

class Cowboy_MCP_Privacy {

    const HIDDEN = '[hidden]';

    /** Kinds shown as [hidden] whatever their shape. */
    private const HIDDEN_KINDS = [ 'address', 'ip', 'user_agent', 'location', 'hidden' ];

    /** A file keeps these keys; any other (url, path, ...) is hidden. */
    private const FILE_KEEP = [ 'field', 'name', 'type' ];

    /**
     * A phone: one whole sequence of at most 8 digit groups (an optional +, groups of up to 15
     * digits or a bracketed code), with one or two spaces, tabs, dots, dashes or slashes between
     * them. A sequence that goes on longer (a price list, a long id) is not a phone and is left
     * whole, which also keeps the regex bounded on 10,000-character values. It may sit right
     * after a letter or a period (Tel.5551234567, WhatsApp+7…); it may not continue a number, an
     * address, or end in a time (12:30).
     */
    private const PHONE_RE = '/(?<![\p{N}+@])(?<!\p{N}[ \t.\-\/])(?<!\p{N}[ \t.\-\/]{2})\+?(?:\(\d{1,5}\)|\d{1,15})(?:[ \t.\-\/]{1,2}(?:\(\d{1,5}\)|\d{1,15})|\(\d{1,5}\)|(?<=\))\d{1,15}){0,7}(?!\p{N}|[ \t.\-\/]{1,2}\(?\d|\(\d|:\d)/u';

    /**
     * Email addresses, Unicode letters allowed. Starts at the first character of the local part
     * (an apostrophe may sit inside it, as in o'brien), lengths bounded (64 / 63 per label), and
     * the domain may have no dot (jane@localhost).
     */
    private const EMAIL_RE = '/(?<![\p{L}\p{N}._%+\-])[\p{L}\p{N}._%+\-][\p{L}\p{N}._%+\-\']{0,63}@[\p{L}\p{N}](?:[\p{L}\p{N}\-]{0,61}[\p{L}\p{N}])?(?:\.[\p{L}\p{N}](?:[\p{L}\p{N}\-]{0,61}[\p{L}\p{N}])?){0,9}/u';

    /** Dates a phone run must not eat: 2026-12-09, 2026/12/09, 09.12.1990, 12/09/2026, 9-12-26. */
    private const DATE_RE = '/\A(?:\d{4}[.\-\/]\d{1,2}[.\-\/]\d{1,2}|\d{1,2}[.\-\/]\d{1,2}[.\-\/](?:\d{2}|\d{4}))\z/';

    /** Whether the owner turned masking on. Read fresh each call: only wp-admin writes it. */
    public static function enabled(): bool {
        $settings = get_option( 'cowboy_mcp_settings', [] );
        return is_array( $settings ) && ! empty( $settings['mask_personal_data'] );
    }

    /**
     * Mask one value by kind: email|phone|name|address|ip|user_agent|location|file|hidden|
     * free_text|consent|other. Arrays are masked element-wise (keys kept); a file is one
     * {name, type, url} array. null and '' come back as they are. No-op while masking is off.
     */
    public static function mask( mixed $value, string $kind ): mixed {
        if ( ! self::enabled() ) {
            return $value;
        }
        return self::mask_value( $value, $kind );
    }

    /**
     * Mask the email addresses and phone numbers (7+ digits) inside free text; the rest stays
     * readable. Always masks: callers that honour the switch go through mask( …, 'free_text' ).
     */
    public static function mask_text( string $text ): string {
        if ( '' === $text ) {
            return '';
        }
        if ( 1 !== preg_match( '//u', $text ) ) {
            $text = function_exists( 'mb_scrub' ) ? mb_scrub( $text, 'UTF-8' ) : wp_check_invalid_utf8( $text, true );
        }
        $text = preg_replace_callback( self::EMAIL_RE, static fn( array $m ): string => self::mask_email( $m[0] ), $text );
        if ( null === $text ) {
            return self::HIDDEN;
        }
        $text = preg_replace_callback( self::PHONE_RE, static function ( array $m ): string {
            if ( strlen( (string) preg_replace( '/\D/', '', $m[0] ) ) < 7 || 1 === preg_match( self::DATE_RE, $m[0] ) ) {
                return $m[0];
            }
            return self::mask_phone( $m[0] );
        }, $text );
        return null === $text ? self::HIDDEN : $text;
    }

    private static function mask_value( mixed $value, string $kind ): mixed {
        if ( null === $value || '' === $value ) {
            return $value;
        }
        if ( 'file' === $kind ) {
            return self::mask_file( $value );
        }
        if ( is_array( $value ) ) {
            foreach ( $value as $key => $item ) {
                $value[ $key ] = self::mask_value( $item, $kind );
            }
            return $value;
        }
        if ( 'consent' === $kind ) {
            return $value;
        }
        if ( in_array( $kind, self::HIDDEN_KINDS, true ) ) {
            return self::HIDDEN;
        }
        if ( is_bool( $value ) ) {
            return $value;
        }
        if ( ! is_scalar( $value ) ) {
            return self::HIDDEN;
        }
        $text = (string) $value;
        return match ( $kind ) {
            'email'              => self::mask_email( trim( $text ) ),
            'phone'              => self::mask_phone( $text ),
            'name'               => self::mask_name( $text ),
            'free_text', 'other' => self::mask_text( $text ),
            default              => self::HIDDEN,
        };
    }

    /** A file array keeps its name and type; a bare string (a URL) is hidden; a list goes item by item. */
    private static function mask_file( mixed $value ): mixed {
        if ( ! is_array( $value ) ) {
            return self::HIDDEN;
        }
        if ( array_keys( $value ) === range( 0, count( $value ) - 1 ) ) {   // a list (array_is_list() is PHP 8.1)
            return array_map( [ __CLASS__, 'mask_file' ], $value );
        }
        foreach ( $value as $key => $item ) {
            if ( ! in_array( $key, self::FILE_KEEP, true ) && null !== $item && '' !== $item ) {
                $value[ $key ] = self::HIDDEN;
            }
        }
        return $value;
    }

    /** First character of the local part + ***, domain kept as written. */
    private static function mask_email( string $email ): string {
        $at = strrpos( $email, '@' );
        if ( false === $at || 0 === $at ) {
            return self::HIDDEN;
        }
        return self::first_char( substr( $email, 0, $at ) ) . '***' . substr( $email, $at );
    }

    /** Seven asterisks and the last two digits, whatever the length. */
    private static function mask_phone( string $phone ): string {
        return '*******' . substr( (string) preg_replace( '/\D/', '', $phone ), -2 );
    }

    /** Initials: "Jane Mary Smith" -> "J. M. S.". */
    private static function mask_name( string $name ): string {
        $parts = preg_split( '/\s+/u', trim( $name ), -1, PREG_SPLIT_NO_EMPTY );
        if ( ! is_array( $parts ) ) {
            return self::HIDDEN;
        }
        return implode( ' ', array_map( static fn( string $p ): string => self::first_char( $p ) . '.', $parts ) );
    }

    /** The first UTF-8 character (one byte when the string is not valid UTF-8). */
    private static function first_char( string $text ): string {
        return 1 === preg_match( '/\A./us', $text, $m ) ? $m[0] : substr( $text, 0, 1 );
    }
}
