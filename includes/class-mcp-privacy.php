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
     * A run of digits and the characters phones are written with (spaces, tabs, no-break
     * spaces, dots, dashes, slashes, brackets, +, and : for times), from the first digit (or a
     * leading + / bracket) to the last digit. One flat character-class repeat, so a
     * 10,000-character run never grows the PCRE JIT stack; mask_run() splits it in PHP.
     * \p{Nd}: with /u PHP's \d also matches Arabic-Indic, Persian and fullwidth digits, so every
     * digit test here is Unicode-aware. A run may sit right after a letter or a period
     * (Tel.5551234567, WhatsApp+7…), not after an @ (a kept email domain).
     */
    private const RUN_RE = '/(?<![\p{Nd}@])\+?\(?\p{Nd}(?:[\p{Nd}() \t\x{00A0}.\-\/+:]*\p{Nd})?/u';

    /**
     * Parts of a run that stay readable, checked by keep_match(): dates (2026-12-09, 2026/12/09,
     * 09.12.2026, 12/09/2026: a four-digit year, one separator used twice), year ranges
     * (2025-2026) and times (9:00, 10:30, 14:30:05). ASCII digits only.
     */
    private const KEEP_RE = '/(?<!\p{Nd})(?:([0-9]{4})([.\-\/])([0-9]{1,2})\2([0-9]{1,2})|([0-9]{1,2})([.\-\/])([0-9]{1,2})\6([0-9]{4})|((?:19|20)[0-9]{2})[\-\/]((?:19|20)[0-9]{2})|([0-9]{1,2}):([0-5][0-9])(?::[0-5][0-9])?)(?!\p{Nd})/u';

    /** A run is masked in windows of up to this many digit groups (a phone has fewer). */
    private const WINDOW_GROUPS = 8;

    /**
     * Email addresses, Unicode letters allowed. The leftmost start is the first character of the
     * local part (an apostrophe may sit inside it, as in o'brien, not first); lengths are
     * bounded (64 / 63 per label) and the domain may have no dot (jane@localhost).
     */
    private const EMAIL_RE = '/[\p{L}\p{N}._%+\-][\p{L}\p{N}._%+\-\']{0,63}@[\p{L}\p{N}](?:[\p{L}\p{N}\-]{0,61}[\p{L}\p{N}])?(?:\.[\p{L}\p{N}](?:[\p{L}\p{N}\-]{0,61}[\p{L}\p{N}])?){0,9}/u';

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
        $text = preg_replace_callback( self::RUN_RE, static fn( array $m ): string => self::mask_run( $m[0] ), $text );
        return null === $text ? self::HIDDEN : $text;
    }

    /**
     * One digit run: dates, year ranges and times stay readable; every other stretch (split
     * again at a stray colon) is masked by mask_groups(). Privacy wins over readability here
     * (Ruling FI): a price list is masked rather than a phone inside it left readable.
     */
    private static function mask_run( string $run ): string {
        if ( self::digit_count( $run ) < 7 ) {
            return $run;
        }
        $out = '';
        $pos = 0;
        if ( preg_match_all( self::KEEP_RE, $run, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL ) ) {
            foreach ( $found as $m ) {
                if ( ! self::keep_match( $m ) ) {
                    continue;
                }
                $out .= self::mask_stretch( substr( $run, $pos, $m[0][1] - $pos ) ) . $m[0][0];
                $pos  = $m[0][1] + strlen( $m[0][0] );
            }
        }
        return $out . self::mask_stretch( substr( $run, $pos ) );
    }

    /** Whether a KEEP_RE match is a real date, year range or time. */
    private static function keep_match( array $m ): bool {
        $n    = static fn( int $i ): int => (int) ( $m[ $i ][0] ?? 0 );
        $year = static fn( int $y ): bool => $y >= 1900 && $y <= 2100;
        if ( null !== ( $m[1][0] ?? null ) ) {          // 2026-12-09
            return $year( $n( 1 ) ) && $n( 3 ) >= 1 && $n( 3 ) <= 12 && $n( 4 ) >= 1 && $n( 4 ) <= 31;
        }
        if ( null !== ( $m[5][0] ?? null ) ) {          // 09.12.2026 or 12/09/2026
            return $year( $n( 8 ) ) && min( $n( 5 ), $n( 7 ) ) >= 1 && max( $n( 5 ), $n( 7 ) ) <= 31 && min( $n( 5 ), $n( 7 ) ) <= 12;
        }
        if ( null !== ( $m[9][0] ?? null ) ) {          // 2025-2026
            return $n( 10 ) >= $n( 9 );
        }
        return $n( 11 ) <= 24;                          // 10:30
    }

    /** A stretch between kept parts; a colon left in it is not a time, so it splits. */
    private static function mask_stretch( string $stretch ): string {
        if ( self::digit_count( $stretch ) < 7 ) {
            return $stretch;
        }
        return implode( ':', array_map( [ __CLASS__, 'mask_groups' ], explode( ':', $stretch ) ) );
    }

    /**
     * Mask back-to-back windows of up to WINDOW_GROUPS digit groups; a last window under 7
     * digits joins the one before it, so no 3-6 digit phone fragment is left at an edge. Each
     * window shows seven asterisks and its last two digits; the separators between windows and
     * around the stretch stay, a leading + or ( goes with the first window.
     */
    private static function mask_groups( string $piece ): string {
        $parts = preg_split( '/(\p{Nd}+)/u', $piece, -1, PREG_SPLIT_DELIM_CAPTURE );
        if ( ! is_array( $parts ) ) {
            return self::HIDDEN;
        }
        $groups = intdiv( count( $parts ) - 1, 2 );    // parts: sep, group, sep, group, …, sep
        $counts = [];
        for ( $i = 0; $i < $groups; $i++ ) {
            $counts[ $i ] = self::digit_count( $parts[ 2 * $i + 1 ] );
        }
        if ( array_sum( $counts ) < 7 ) {
            return $piece;
        }
        $windows = array_chunk( array_keys( $counts ), self::WINDOW_GROUPS );
        $last    = count( $windows ) - 1;
        if ( $last > 0 && array_sum( array_intersect_key( $counts, array_flip( $windows[ $last ] ) ) ) < 7 ) {
            $windows[ $last - 1 ] = array_merge( $windows[ $last - 1 ], array_pop( $windows ) );
        }
        $out = '';
        foreach ( $windows as $k => $window ) {
            $sep     = $parts[ 2 * $window[0] ];
            $out    .= 0 === $k ? rtrim( $sep, '+(' ) : $sep;
            $digits  = '';
            foreach ( $window as $i ) {
                $digits .= $parts[ 2 * $i + 1 ];
            }
            $out .= self::mask_phone( $digits );
        }
        return $out . $parts[ 2 * $groups ];
    }

    private static function digit_count( string $text ): int {
        return (int) preg_match_all( '/\p{Nd}/u', $text );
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

    /** Seven asterisks and the last two digits (as written, Unicode digits too), whatever the length. */
    private static function mask_phone( string $phone ): string {
        preg_match_all( '/\p{Nd}/u', $phone, $m );
        return '*******' . implode( '', array_slice( $m[0], -2 ) );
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
