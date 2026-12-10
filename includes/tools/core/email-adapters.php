<?php
/**
 * Email domain: the mail-plugin adapters and the helpers both email tools share.
 *
 * An adapter is one active mail plugin, keyed by provider slug: {label, version, health:
 * callable(): array, log: callable(array $q): array|WP_Error}. Adapters read raw options through
 * an allowlist and the plugins' own tables with prepared queries; they never construct a vendor
 * Options, mailer or provider object (those decrypt secrets, and Gmail/Outlook ones refresh and
 * save OAuth tokens), so a read leaves every option and table as it was.
 *
 * Vendor facts (option keys, tables, columns, statuses, constants) are cited in
 * docs/superpowers/research/2026-12-08-smtp-source-research.md and 2026-12-08-paid-verification.md.
 */

defined( 'ABSPATH' ) || exit;

const COWBOY_MCP_EMAIL_PHP_MAIL_WARNING = 'Sending through PHP mail(): WordPress keeps no record of failures and mail from many hosts lands in spam; an SMTP plugin fixes both';

/** The same advice while a mail plugin is active but set to PHP mail() (Ruling FV); %s = the plugin's label. */
const COWBOY_MCP_EMAIL_PLUGIN_PHP_MAIL_WARNING = 'Sending through PHP mail(): mail from many hosts lands in spam; choose a mailer in %s.';

const COWBOY_MCP_EMAIL_TWO_PLUGINS_WARNING = 'Two mail plugins are active; only one sends';

/** Only where failures really go unrecorded (Ruling FU): WP Mail SMTP / Easy WP SMTP only when the debug-events table is missing. */
const COWBOY_MCP_EMAIL_LOGGING_OFF_WARNING = "Logging is off, so failures aren't recorded";

/** Provider slug => adapter builder (returns null while the plugin is inactive). Order = output order. */
function cowboy_mcp_email_builders(): array {
    return [
        'wp-mail-smtp' => 'cowboy_mcp_email_wpms_adapter',
        'easy-wp-smtp' => 'cowboy_mcp_email_ews_adapter',
    ];
}

/**
 * Active mail adapters keyed `wp-mail-smtp|easy-wp-smtp|fluent-smtp|post-smtp`, each {label,
 * version, health: callable(): array, log: callable(array $q): array|WP_Error}; empty when none.
 *
 * `log` gets $q = {status: failed|sent|all, since: ?string, until: ?string (UTC 'Y-m-d H:i:s'
 * bounds), search: ?string, page: int >= 1, per_page: int} and returns {emails: row[] newest
 * first, total: int}, or a refusal when the plugin keeps no readable log.
 */
function cowboy_mcp_email_adapters(): array {
    $out = [];
    foreach ( cowboy_mcp_email_builders() as $slug => $builder ) {
        $adapter = function_exists( $builder ) ? $builder() : null;
        if ( is_array( $adapter ) ) {
            $out[ $slug ] = $adapter;
        }
    }
    return $out;
}

/* ================================================================
 *  Shared helpers
 * ================================================================ */

/**
 * How the lines of a PHPMailer debug transcript start, whatever the site's language: SMTP.php
 * edebug() (Connection:, SERVER -> CLIENT:, CLIENT -> SERVER: (DATA = headers and body), SMTP
 * ERROR/NOTICE/INBOUND:, SMTP -> get_lines(), Auth method…) and PHPMailer.php edebug() for mail()
 * and sendmail (Sending with …, Sendmail path/command:, Envelope sender:, then To/Subject/Headers),
 * plus the vendors' English "SMTP Debug:" marker. Upper-case "SMTP ERROR:" is the debug line;
 * PHPMailer's own ErrorInfo reads "SMTP Error:" and is kept. The plugins write the marker with
 * esc_html__() (WP Mail SMTP src/MailCatcherTrait.php:341, Easy WP SMTP :347), so it is in the
 * sending user's language: the transcript is cut at its first PHPMailer line instead.
 */
const COWBOY_MCP_EMAIL_TRANSCRIPT_STARTS = [
    'SMTP Debug:',
    'Connection: ',
    'Connection failed. ',
    'SERVER -> CLIENT:',
    'CLIENT -> SERVER:',
    'SMTP ERROR:',
    'SMTP NOTICE:',
    'SMTP INBOUND:',
    'SMTP -> ',
    'Auth method',
    'Requested auth method',
    'Sending with ',
    'Sendmail path:',
    'Sendmail command:',
    'Envelope sender:',
];

/** Whether a line opens or continues a debug transcript (PHPMailer's "echo" output may prefix a timestamp). */
function cowboy_mcp_email_is_transcript_line( string $line ): bool {
    $line = (string) preg_replace( '/\A\s*(?:\d{4}-\d\d-\d\d \d\d:\d\d:\d\d\s+)?/', '', $line );
    foreach ( COWBOY_MCP_EMAIL_TRANSCRIPT_STARTS as $start ) {
        if ( str_starts_with( $line, $start ) ) {
            return true;
        }
    }
    return false;
}

/**
 * Error text safe to show: secrets scrubbed; the debug transcript cut at its first line (see
 * COWBOY_MCP_EMAIL_TRANSCRIPT_STARTS), together with the marker line just before it when that
 * line is marker-shaped (a short label ending in one colon, e.g. "Débogage SMTP :"); an AUTH
 * command (AUTH LOGIN, AUTH PLAIN <credentials>, …) and everything after it go; lines of pure
 * base64 (12+ chars) dropped; capped at 2,000 chars.
 */
function cowboy_mcp_email_clean_error( string $text ): string {
    $text = Cowboy_MCP_Security::scrub_secrets( $text );
    $keep = [];
    foreach ( preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
        $trim = trim( $line );
        if ( cowboy_mcp_email_is_transcript_line( $line ) ) {
            if ( [] !== $keep && preg_match( '/\A[^:]{1,40}:\s*\z/u', (string) end( $keep ) ) ) {
                array_pop( $keep );
            }
            break;
        }
        if ( preg_match( '/\bAUTH(?:\s+[A-Z][A-Z0-9-]*|\s*\z)/', $line ) ) {
            break;
        }
        if ( '' === $trim || preg_match( '#^[A-Za-z0-9+/]{12,}={0,2}\z#', $trim ) ) {
            continue;
        }
        $keep[] = rtrim( $line );
    }
    return mb_substr( trim( implode( "\n", $keep ) ), 0, 2000 );
}

/** A stored UTC 'Y-m-d H:i:s' (or a unix time) as ISO 8601 in the site timezone; null when unreadable. */
function cowboy_mcp_email_iso_date( string|int|null $utc ): ?string {
    if ( null === $utc || '' === $utc ) {
        return null;
    }
    try {
        $date = is_int( $utc ) ? ( new DateTimeImmutable( '@' . $utc ) ) : new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) );
    } catch ( \Exception $e ) {
        return null;
    }
    return $date->setTimezone( wp_timezone() )->format( 'c' );
}

/**
 * The one shape every log row takes (wp_email_list_log rows and last_failure come from here):
 * {source, id, at, status: sent|failed|waiting|delivered|blocked, to: string[]|null,
 * subject: ?string, mailer: ?string, error: ?string}. Error text is cleaned here.
 */
function cowboy_mcp_email_row( string $source, string $id, string|int|null $at_utc, string $status, ?array $to, ?string $subject, ?string $mailer, ?string $error ): array {
    $error = null === $error ? '' : cowboy_mcp_email_clean_error( $error );
    return [
        'source'  => $source,
        'id'      => $id,
        'at'      => cowboy_mcp_email_iso_date( $at_utc ),
        'status'  => $status,
        'to'      => null === $to ? null : array_values( array_filter( array_map( static fn( $a ) => is_scalar( $a ) ? trim( (string) $a ) : '', $to ), 'strlen' ) ),
        'subject' => null === $subject || '' === $subject ? null : $subject,
        'mailer'  => null === $mailer || '' === $mailer ? null : $mailer,
        'error'   => '' === $error ? null : $error,
    ];
}

/** last_failure from a shaped row: {at, error, to, subject}. */
function cowboy_mcp_email_failure( ?array $row ): ?array {
    return null === $row ? null : [ 'at' => $row['at'], 'error' => $row['error'], 'to' => $row['to'], 'subject' => $row['subject'] ];
}

/** PHP mail() availability: {available, sendmail_path}. No network, no send. */
function cowboy_mcp_email_php_mail(): array {
    $path = (string) ini_get( 'sendmail_path' );
    return [ 'available' => function_exists( 'mail' ), 'sendmail_path' => '' === $path ? null : $path ];
}

/** The site's host as the From-domain check reads it: home_url() host, lowercased, without www. */
function cowboy_mcp_email_site_domain(): string {
    return (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
}

/**
 * True when a From address's domain is not the site's domain. One being a subdomain of the
 * other counts as the same domain (relaxed alignment); an unparsable address is not judged.
 */
function cowboy_mcp_email_from_domain_differs( ?string $from_email ): bool {
    $at = null === $from_email ? false : strrpos( $from_email, '@' );
    if ( false === $at ) {
        return false;
    }
    $from = (string) preg_replace( '/^www\./', '', strtolower( trim( substr( (string) $from_email, $at + 1 ), " \t>" ) ) );
    $site = cowboy_mcp_email_site_domain();
    if ( '' === $from || '' === $site ) {
        return false;
    }
    return ! ( $from === $site || str_ends_with( $from, '.' . $site ) || str_ends_with( $site, '.' . $from ) );
}

/** Whether a table of this site exists ($short is the name without the table prefix). */
function cowboy_mcp_email_table_exists( string $short ): bool {
    global $wpdb;
    $name = $wpdb->prefix . $short;
    $have = cowboy_mcp_email_db( 'get_col', $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) );
    return in_array( $name, (array) $have, true );
}

/**
 * One read ($method: get_results (rows as arrays), get_row, get_var or get_col), with wpdb's own
 * error output held back so no HTML reaches the response. A failed query throws; the tool turns
 * that into an error without the statement (it can quote the search text).
 */
function cowboy_mcp_email_db( string $method, string $sql ): mixed {
    global $wpdb;
    $quiet  = $wpdb->suppress_errors( true );
    $result = in_array( $method, [ 'get_results', 'get_row' ], true ) ? $wpdb->$method( $sql, ARRAY_A ) : $wpdb->$method( $sql ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- every caller passes a $wpdb->prepare()d statement.
    $error  = (string) $wpdb->last_error;
    $wpdb->suppress_errors( $quiet );
    if ( '' !== $error ) {
        // Plain text: the message reaches the agent inside a JSON tool result, never HTML (esc_html()
        // would turn "doesn't" into "doesn&#039;t"); callers scrub secrets before using it.
        $failure = new RuntimeException( 'database error: ' . preg_replace( "/ near '.*\\z/s", '', $error ) );
        throw $failure;
    }
    return $result;
}

/**
 * "<column, cut before any debug transcript> LIKE %search%": one SUBSTRING_INDEX per transcript
 * line start, each anchored to a line break (SUBSTRING_INDEX matches case-sensitively, so the
 * debug "SMTP ERROR:" never cuts at ErrorInfo's "SMTP Error:").
 */
function cowboy_mcp_email_error_like( string $column, string $search ): string {
    global $wpdb;
    $expr = '%i';
    $args = [ $column ];
    foreach ( COWBOY_MCP_EMAIL_TRANSCRIPT_STARTS as $start ) {
        $expr   = 'SUBSTRING_INDEX(' . $expr . ', %s, 1)';
        $args[] = "\n" . $start;
    }
    $args[] = '%' . $wpdb->esc_like( $search ) . '%';
    return $wpdb->prepare( $expr . ' LIKE %s', ...$args ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $expr is built from fixed placeholders only.
}

/** Retention in seconds ('' / 0 = kept until deleted) as whole days, or null for "forever". */
function cowboy_mcp_email_keeps_days( mixed $seconds ): ?int {
    $seconds = is_numeric( $seconds ) ? (int) $seconds : 0;
    return $seconds > 0 ? max( 1, (int) round( $seconds / DAY_IN_SECONDS ) ) : null;
}

/* ================================================================
 *  WP Mail SMTP and Easy WP SMTP (one code base, two option sets)
 * ================================================================ */

/** Mailer slug => title (the plugins' Providers/<X>/Options.php titles; `mail` spelled out). */
function cowboy_mcp_email_wpms_mailer_labels(): array {
    return [
        'mail'         => 'Default (none): PHP mail()',
        'smtp'         => 'Other SMTP',
        'sendlayer'    => 'SendLayer',
        'smtpcom'      => 'SMTP.com',
        'sendinblue'   => 'Brevo',
        'amazonses'    => 'Amazon SES',
        'gmail'        => 'Google / Gmail',
        'mailgun'      => 'Mailgun',
        'mailjet'      => 'Mailjet',
        'mailersend'   => 'MailerSend',
        'mandrill'     => 'Mandrill',
        'outlook'      => '365 / Outlook',
        'postmark'     => 'Postmark',
        'resend'       => 'Resend',
        'sendgrid'     => 'SendGrid',
        'sparkpost'    => 'SparkPost',
        'zoho'         => 'Zoho Mail',
        'elasticemail' => 'Elastic Email',
        'smtp2go'      => 'SMTP2GO',
        'pepipost'     => 'Pepipost SMTP',
        'pepipostapi'  => 'Pepipost',
    ];
}

/** WP Mail SMTP (Lite or Pro), or null while inactive. */
function cowboy_mcp_email_wpms_adapter(): ?array {
    if ( ! defined( 'WPMS_PLUGIN_VER' ) || ! function_exists( 'wp_mail_smtp' ) ) {
        return null;
    }
    $core = wp_mail_smtp();
    $pro  = is_object( $core ) && method_exists( $core, 'is_pro' ) && (bool) $core->is_pro();
    $cfg  = [
        'slug'          => 'wp-mail-smtp',
        'label'         => 'WP Mail SMTP',
        'version'       => (string) WPMS_PLUGIN_VER,
        'option'        => 'wp_mail_smtp',
        'const_prefix'  => 'WPMS',
        'const_filter'  => 'wp_mail_smtp_options_is_const_enabled',
        'debug_table'   => 'wpmailsmtp_debug_events',
        'sending_debug' => 'wp_mail_smtp_email_sending_debug',
        'pro'           => $pro,
        'pro_only'      => $pro ? [] : [ 'outlook', 'zoho', 'amazonses' ],
        'email_log'     => $pro ? 'wpmailsmtp_emails_log' : null,
        'connections'   => $pro ? 'wp_mail_smtp_additional_connections' : null,
        'const_paths'   => array_merge( cowboy_mcp_email_wpms_const_paths(), [ 'gmail.client_id', 'gmail.client_secret', 'pepipostapi.api_key' ], $pro ? [ 'logs.enabled', 'logs.log_retention_period' ] : [] ),
    ];
    return cowboy_mcp_email_wpms_family_adapter( $cfg );
}

/** Easy WP SMTP, or null while inactive. Same code base as WP Mail SMTP; no email log in the free build. */
function cowboy_mcp_email_ews_adapter(): ?array {
    if ( ! defined( 'EasyWPSMTP_PLUGIN_VERSION' ) || ! function_exists( 'easy_wp_smtp' ) ) {
        return null;
    }
    $core = easy_wp_smtp();
    $pro  = is_object( $core ) && method_exists( $core, 'is_pro' ) && (bool) $core->is_pro();
    $cfg  = [
        'slug'          => 'easy-wp-smtp',
        'label'         => 'Easy WP SMTP',
        'version'       => (string) EasyWPSMTP_PLUGIN_VERSION,
        'option'        => 'easy_wp_smtp',
        'const_prefix'  => 'EASY_WP_SMTP',
        'const_filter'  => 'easy_wp_smtp_options_is_const_enabled',
        'debug_table'   => 'easywpsmtp_debug_events',
        'sending_debug' => 'easy_wp_smtp_email_sending_debug',
        'pro'           => $pro,
        'pro_only'      => $pro ? [] : [ 'gmail', 'outlook', 'zoho', 'amazonses' ],
        'email_log'     => null,
        'connections'   => null,
        'const_paths'   => cowboy_mcp_email_wpms_const_paths(),
    ];
    return cowboy_mcp_email_wpms_family_adapter( $cfg );
}

/** The adapter array for one plugin of the WP Mail SMTP family. */
function cowboy_mcp_email_wpms_family_adapter( array $cfg ): array {
    return [
        'label'   => $cfg['label'],
        'version' => $cfg['version'],
        'health'  => static fn(): array => cowboy_mcp_email_wpms_health( $cfg ),
        'log'     => static fn( array $q ): array|WP_Error => cowboy_mcp_email_wpms_log( $cfg, $q ),
    ];
}

/**
 * Key paths both plugins let a wp-config constant override (WP Mail SMTP src/Options.php
 * get_const_value() :543-990, Easy WP SMTP src/Options.php :507-909). Only these are honoured.
 */
function cowboy_mcp_email_wpms_const_paths(): array {
    return [
        'mail.from_name', 'mail.from_email', 'mail.mailer', 'mail.from_name_force', 'mail.from_email_force',
        'smtp.host', 'smtp.port', 'smtp.encryption', 'smtp.auth', 'smtp.user', 'smtp.pass',
        'sendlayer.api_key', 'outlook.client_id', 'outlook.client_secret', 'zoho.domain', 'zoho.client_id', 'zoho.client_secret',
        'amazonses.client_id', 'amazonses.client_secret', 'amazonses.region', 'mailgun.api_key', 'mailgun.domain', 'mailgun.region',
        'mailjet.api_key', 'mailjet.secret_key', 'sendgrid.api_key', 'sendgrid.domain', 'sparkpost.api_key', 'sparkpost.region',
        'postmark.server_api_token', 'smtpcom.api_key', 'smtpcom.channel', 'sendinblue.api_key', 'sendinblue.domain',
        'elasticemail.api_key', 'smtp2go.api_key', 'resend.api_key', 'mailersend.api_key', 'mandrill.api_key',
        'debug_events.retention_period',
    ];
}

/** Constant name for a key path: <PREFIX>_<GROUP>_<KEY>, with the plugins' own exceptions. */
function cowboy_mcp_email_wpms_const_name( string $prefix, string $path ): string {
    return $prefix . '_' . match ( $path ) {
        'mail.from_name'        => 'MAIL_FROM_NAME',
        'mail.from_email'       => 'MAIL_FROM',
        'mail.mailer'           => 'MAILER',
        'mail.from_name_force'  => 'MAIL_FROM_NAME_FORCE',
        'mail.from_email_force' => 'MAIL_FROM_FORCE',
        'smtp.encryption'       => 'SSL',
        'pepipostapi.api_key'   => 'PEPIPOST_API_KEY',
        default                 => strtoupper( str_replace( '.', '_', $path ) ),
    };
}

/**
 * Whether a wp-config constant sets this key path, by the plugin's own is_const_defined() rule:
 * constants count only while <PREFIX>_ON === true (filterable); some count when merely defined,
 * the *_force ones only as true / 'true', the rest only when truthy.
 */
function cowboy_mcp_email_wpms_const_set( array $cfg, string $path ): bool {
    $on = $cfg['const_prefix'] . '_ON';
    // The plugin's own filter (WPMailSMTP\Options::is_const_enabled(), EasyWPSMTP\Options::is_const_enabled()).
    if ( ! in_array( $path, $cfg['const_paths'], true ) || ! (bool) apply_filters( $cfg['const_filter'], defined( $on ) && true === constant( $on ) ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- the mail plugin's own filter, read the way it reads it.
        return false;
    }
    $name = cowboy_mcp_email_wpms_const_name( $cfg['const_prefix'], $path );
    if ( ! defined( $name ) ) {
        return false;
    }
    if ( in_array( $path, [ 'smtp.encryption', 'smtp.auth', 'debug_events.retention_period', 'logs.enabled', 'logs.log_retention_period' ], true ) ) {
        return true;
    }
    $value = constant( $name );
    if ( str_ends_with( $path, '_force' ) ) {
        return true === $value || 'true' === $value;
    }
    return (bool) $value;
}

/** A stored value at a dotted path (two or three levels) of the raw option, or null. */
function cowboy_mcp_email_wpms_stored( array $opt, string $path ): mixed {
    $node = $opt;
    foreach ( explode( '.', $path ) as $part ) {
        if ( ! is_array( $node ) || ! array_key_exists( $part, $node ) ) {
            return null;
        }
        $node = $node[ $part ];
    }
    return $node;
}

/** Key paths whose effective value may be read out. Everything else is checked for presence only. */
function cowboy_mcp_email_wpms_readable( string $path ): bool {
    return in_array( $path, [
        'mail.mailer', 'mail.from_email', 'mail.from_name', 'mail.from_email_force', 'mail.from_name_force',
        'smtp.host', 'smtp.port', 'smtp.encryption', 'smtp.auth', 'pepipost.host', 'pepipost.port', 'pepipost.encryption', 'pepipost.auth',
        'debug_events.retention_period', 'logs.enabled', 'logs.log_retention_period',
        'gmail.one_click_setup_enabled', 'outlook.one_click_setup_enabled',
    ], true ) || (bool) preg_match( '/^[a-z0-9]+\.(?:region|domain)\z/', $path );
}

/**
 * The effective value of an allowlisted key path, as the plugin resolves it (Options::get()):
 * the constant when set, else the stored value (slashes stripped), else the plugin's default for
 * a missing key (postprocess_key_defaults()). Never called for a secret.
 */
function cowboy_mcp_email_wpms_get( array $cfg, array $opt, string $path ): mixed {
    if ( ! cowboy_mcp_email_wpms_readable( $path ) ) {
        return null;
    }
    [ $group, $key ] = array_pad( explode( '.', $path, 2 ), 2, '' );
    if ( cowboy_mcp_email_wpms_const_set( $cfg, $path ) ) {
        $value = constant( cowboy_mcp_email_wpms_const_name( $cfg['const_prefix'], $path ) );
        return match ( true ) {
            'smtp.encryption' === $path                    => '' === $value ? 'none' : (string) $value,
            'smtp.auth' === $path, str_ends_with( $key, '_force' ) => true === $value || 'true' === $value || ( 'smtp.auth' === $path && (bool) $value ),
            'logs.enabled' === $path                       => is_bool( $value ) ? $value : 'true' === trim( (string) $value ),
            str_contains( $key, 'retention' )              => (int) $value,
            default                                        => $value,
        };
    }
    $value = cowboy_mcp_email_wpms_stored( $opt, $path );
    if ( null !== $value ) {
        return is_string( $value ) ? stripslashes( $value ) : $value;
    }
    return match ( true ) {
        str_ends_with( $key, '_force' )                                          => false,
        'mailer' === $key                                                        => 'mail',
        'encryption' === $key && in_array( $group, [ 'smtp', 'pepipost' ], true ) => 'none',
        'auth' === $key && in_array( $group, [ 'smtp', 'pepipost' ], true )       => false,
        'region' === $key && in_array( $group, [ 'mailgun', 'sparkpost' ], true ) => 'US',
        default                                                                  => '',
    };
}

/** Whether a key path holds something (constant or stored, non-empty). Values are never read out. */
function cowboy_mcp_email_wpms_present( array $cfg, array $opt, string $path ): bool {
    if ( cowboy_mcp_email_wpms_const_set( $cfg, $path ) ) {
        return true;
    }
    $value = cowboy_mcp_email_wpms_stored( $opt, $path );
    return is_string( $value ) ? '' !== trim( $value ) : ! empty( $value );   // as the providers' ! empty() checks
}

/**
 * What a mailer needs before it can send, as key paths, mirroring each provider's
 * is_mailer_complete() (WP Mail SMTP src/Providers/<X>/Mailer.php; Pro src/Pro/Providers/<X>/
 * Mailer.php and Auth.php) plus the SMTP login when authentication is on. Presence only: no
 * token is refreshed and no secret is read.
 */
function cowboy_mcp_email_wpms_required( array $cfg, array $opt, string $mailer ): array {
    $oauth = static function ( string $group ) use ( $cfg, $opt ): array {
        if ( $cfg['pro'] && in_array( $group, [ 'gmail', 'outlook' ], true ) && true === (bool) cowboy_mcp_email_wpms_get( $cfg, $opt, $group . '.one_click_setup_enabled' ) ) {
            return 'gmail' === $group
                ? [ 'gmail.one_click_setup_credentials.key', 'gmail.one_click_setup_credentials.token' ]
                : [ 'outlook.one_click_setup_credentials.access_token', 'outlook.one_click_setup_credentials.refresh_token' ];
        }
        return [ "$group.client_id", "$group.client_secret", "$group.access_token", "$group.refresh_token" ];
    };
    return match ( $mailer ) {
        'smtp', 'pepipost' => array_merge(
            [ "$mailer.host", "$mailer.port" ],
            (bool) cowboy_mcp_email_wpms_get( $cfg, $opt, "$mailer.auth" ) ? [ "$mailer.user", "$mailer.pass" ] : []
        ),
        'mailgun'   => [ 'mailgun.api_key', 'mailgun.domain' ],
        'mailjet'   => [ 'mailjet.api_key', 'mailjet.secret_key' ],
        'smtpcom'   => [ 'smtpcom.api_key', 'smtpcom.channel' ],
        'postmark'  => [ 'postmark.server_api_token' ],
        'gmail'     => $oauth( 'gmail' ),
        'outlook'   => $oauth( 'outlook' ),
        'zoho'      => array_merge( $oauth( 'zoho' ), [ 'zoho.domain' ] ),
        'amazonses' => [ 'amazonses.client_id', 'amazonses.client_secret' ],
        default     => [ "$mailer.api_key" ],
    };
}

/** Non-secret settings of the active mailer: SMTP host/port/encryption/auth, or an API mailer's domain/region. */
function cowboy_mcp_email_wpms_mailer_settings( array $cfg, array $opt, string $mailer ): ?array {
    if ( in_array( $mailer, [ 'smtp', 'pepipost' ], true ) ) {
        $port = cowboy_mcp_email_wpms_get( $cfg, $opt, "$mailer.port" );
        return [
            'host'       => (string) cowboy_mcp_email_wpms_get( $cfg, $opt, "$mailer.host" ),
            'port'       => is_numeric( $port ) ? (int) $port : null,
            'encryption' => (string) cowboy_mcp_email_wpms_get( $cfg, $opt, "$mailer.encryption" ),
            'auth'       => (bool) cowboy_mcp_email_wpms_get( $cfg, $opt, "$mailer.auth" ),
        ];
    }
    $keys = [ 'domain' => [ 'mailgun', 'sendgrid', 'sendinblue', 'zoho' ], 'region' => [ 'mailgun', 'sparkpost', 'amazonses' ] ];
    $out  = [];
    foreach ( $keys as $key => $mailers ) {
        $value = in_array( $mailer, $mailers, true ) ? cowboy_mcp_email_wpms_get( $cfg, $opt, "$mailer.$key" ) : '';
        if ( is_scalar( $value ) && '' !== (string) $value ) {
            $out[ $key ] = (string) $value;
        }
    }
    return $out ? $out : null;
}

/**
 * The OAuth expiry warning: a stored access token whose expiry has passed (Google tokens:
 * created + expires_in; Outlook/Zoho league tokens: expires) with no refresh token stored, so the
 * plugin can't renew it. Read only: the token is never refreshed.
 */
function cowboy_mcp_email_wpms_oauth_warning( array $cfg, array $opt, string $mailer ): ?string {
    if ( ! in_array( $mailer, [ 'gmail', 'outlook', 'zoho' ], true ) ) {
        return null;
    }
    $token = cowboy_mcp_email_wpms_stored( $opt, "$mailer.access_token" );
    if ( ! is_array( $token ) || empty( $token ) ) {
        return null;
    }
    $expiry = isset( $token['expires'] ) && is_numeric( $token['expires'] )
        ? (int) $token['expires']
        : ( isset( $token['created'], $token['expires_in'] ) && is_numeric( $token['created'] ) && is_numeric( $token['expires_in'] ) ? (int) $token['created'] + (int) $token['expires_in'] : null );
    $refresh = cowboy_mcp_email_wpms_present( $cfg, $opt, "$mailer.refresh_token" ) || ! empty( $token['refresh_token'] );
    if ( null === $expiry || $expiry >= time() || $refresh ) {
        return null;
    }
    return sprintf( 'OAuth connection expired on %s; reconnect in %s', wp_date( 'Y-m-d', $expiry ), $cfg['label'] );
}

/** Pro's extra connections, by name and mailer type only (the option holds full secret copies). */
function cowboy_mcp_email_wpms_connections( array $cfg ): array {
    if ( null === $cfg['connections'] ) {
        return [];
    }
    $all = get_option( $cfg['connections'], [] );
    $out = [];
    foreach ( is_array( $all ) ? $all : [] as $conn ) {
        if ( ! is_array( $conn ) ) {
            continue;
        }
        $name   = cowboy_mcp_email_wpms_stored( $conn, 'connection.name' );
        $mailer = cowboy_mcp_email_wpms_stored( $conn, 'mail.mailer' );
        $out[]  = [
            'name'   => is_scalar( $name ) ? mb_substr( wp_strip_all_tags( (string) $name ), 0, 200 ) : '',
            'mailer' => is_scalar( $mailer ) ? sanitize_key( (string) $mailer ) : null,
        ];
    }
    return $out;
}

/**
 * Where this plugin's failures are kept right now: Pro's email log while it is on and its table
 * exists ({kind: email_log, records: all}), else the debug-events table (errors only), else none.
 * `email_log_missing` is true when Pro's email log is on but its table is gone (the fallback shows).
 */
function cowboy_mcp_email_wpms_log_source( array $cfg, array $opt ): array {
    $log_on  = null !== $cfg['email_log'] && true === (bool) cowboy_mcp_email_wpms_get( $cfg, $opt, 'logs.enabled' );
    $missing = $log_on && ! cowboy_mcp_email_table_exists( $cfg['email_log'] );
    if ( $log_on && ! $missing ) {
        return [ 'kind' => 'email_log', 'table' => $cfg['email_log'], 'records' => 'all', 'keeps_days' => cowboy_mcp_email_keeps_days( cowboy_mcp_email_wpms_get( $cfg, $opt, 'logs.log_retention_period' ) ), 'email_log_missing' => false ];
    }
    if ( cowboy_mcp_email_table_exists( $cfg['debug_table'] ) ) {
        return [ 'kind' => 'debug_events', 'table' => $cfg['debug_table'], 'records' => 'errors_only', 'keeps_days' => cowboy_mcp_email_keeps_days( cowboy_mcp_email_wpms_get( $cfg, $opt, 'debug_events.retention_period' ) ), 'email_log_missing' => $missing ];
    }
    return [ 'kind' => null, 'table' => null, 'records' => 'none', 'keeps_days' => null, 'email_log_missing' => $missing ];
}

/**
 * The log tool's refusal for a plugin whose log table is missing (health warns with the spec's
 * logging-off line). Opening wp-admin does not bring the table back: each migration acts only
 * while its stored version is below the current one (MigrationAbstract::validate_db()), and a
 * dropped table leaves the version in place. The fix is the vendor's nonce-protected "create the
 * missing DB tables" link, which DBRepair::fix_missing_db_tables() handles by resetting the
 * version (WP Mail SMTP src/DBRepair.php:35-89, Easy WP SMTP src/DBRepair.php:36-90). Both
 * plugins show it on Tools › Debug Events ("Debug Events are Not Installed Correctly": WP Mail
 * SMTP src/Admin/Pages/DebugEventsTab.php:485-492, Easy WP SMTP :520; tab in Area.php:1108 / :949)
 * and in Site Health, which lists the debug-events table (SiteHealth.php:269-296; Core.php
 * get_custom_db_tables()).
 */
function cowboy_mcp_email_wpms_missing_table( array $cfg ): string {
    return sprintf( "%1\$s's log table is missing, so failures aren't recorded; the \"create the missing DB tables\" link on %1\$s's Tools › Debug Events page (or Tools › Site Health) recreates it.", $cfg['label'] );
}

/** wp_email_health for one plugin of the WP Mail SMTP family. */
function cowboy_mcp_email_wpms_health( array $cfg ): array {
    $opt    = get_option( $cfg['option'], [] );
    $opt    = is_array( $opt ) ? $opt : [];
    $labels = cowboy_mcp_email_wpms_mailer_labels();
    $mailer = sanitize_key( (string) cowboy_mcp_email_wpms_get( $cfg, $opt, 'mail.mailer' ) );
    $mailer = '' === $mailer ? 'mail' : $mailer;

    if ( 'mail' === $mailer ) {
        $missing = [ 'mail.mailer' ];   // the plugin's own dashboard and Site Health treat `mail` as not set up
    } elseif ( ! isset( $labels[ $mailer ] ) ) {
        $missing = [ 'mail.mailer' ];
    } elseif ( in_array( $mailer, $cfg['pro_only'], true ) ) {
        $missing = [ sprintf( '%s (needs %s Pro)', $labels[ $mailer ], $cfg['label'] ) ];
    } else {
        $missing = array_values( array_filter( cowboy_mcp_email_wpms_required( $cfg, $opt, $mailer ), static fn( string $p ): bool => ! cowboy_mcp_email_wpms_present( $cfg, $opt, $p ) ) );
    }

    $from_email = trim( (string) cowboy_mcp_email_wpms_get( $cfg, $opt, 'mail.from_email' ) );
    $from_name  = trim( (string) cowboy_mcp_email_wpms_get( $cfg, $opt, 'mail.from_name' ) );
    $source     = cowboy_mcp_email_wpms_log_source( $cfg, $opt );
    [ $last, $failures ] = cowboy_mcp_email_wpms_failures( $cfg, $source );

    $warnings = [];
    if ( 'mail' === $mailer ) {
        $warnings[] = sprintf( COWBOY_MCP_EMAIL_PLUGIN_PHP_MAIL_WARNING, $cfg['label'] );
    }
    if ( cowboy_mcp_email_from_domain_differs( '' === $from_email ? null : $from_email ) ) {
        $warnings[] = "From address domain differs from the site's domain";
    }
    $oauth = cowboy_mcp_email_wpms_oauth_warning( $cfg, $opt, $mailer );
    if ( null !== $oauth ) {
        $warnings[] = $oauth;
    }
    if ( null === $source['kind'] ) {
        // Errors always go to debug events (DebugEvents::add(), WP Mail SMTP src/Admin/DebugEvents/DebugEvents.php:180-204),
        // so only a missing table means failures go unrecorded.
        $warnings[] = COWBOY_MCP_EMAIL_LOGGING_OFF_WARNING;
    }
    if ( $source['email_log_missing'] && null !== $source['kind'] ) {
        // Same repair link, on Pro's Email Log page ("Email Logging is Not Installed Correctly",
        // src/Pro/Emails/Logs/Admin/PageAbstract.php:82-127) and in Site Health, which lists the log
        // table while the log is on (src/Pro/Pro.php:660-666). With both tables gone only the
        // logging-off line above is shown.
        $warnings[] = sprintf( "%1\$s's email log is on but its email log table is missing, so only failures are listed; the \"create the missing DB tables\" link on %1\$s's Email Log page (or Tools › Site Health) recreates it.", $cfg['label'] );
    }

    return [
        'provider'        => $cfg['slug'],
        'version'         => $cfg['version'],
        'mailer'          => $mailer,
        'mailer_label'    => $labels[ $mailer ] ?? $mailer,
        'configured'      => [] === $missing,
        'missing'         => $missing,
        'from_email'      => '' === $from_email ? null : $from_email,
        'from_name'       => '' === $from_name ? null : $from_name,
        'force_from'      => [
            'email' => (bool) cowboy_mcp_email_wpms_get( $cfg, $opt, 'mail.from_email_force' ),
            'name'  => (bool) cowboy_mcp_email_wpms_get( $cfg, $opt, 'mail.from_name_force' ),
        ],
        'mailer_settings' => isset( $labels[ $mailer ] ) ? cowboy_mcp_email_wpms_mailer_settings( $cfg, $opt, $mailer ) : null,
        'connections'     => cowboy_mcp_email_wpms_connections( $cfg ),
        'php_mail'        => cowboy_mcp_email_php_mail(),
        'log'             => [ 'source' => $source['table'], 'records' => $source['records'], 'keeps_days' => $source['keeps_days'] ],
        'last_failure'    => cowboy_mcp_email_failure( $last ),
        'failures_7d'     => $failures,
        'warnings'        => $warnings,
    ];
}

/**
 * [ newest failure row|null, failures in the last 7 days|null ]. Pro's email log: its newest
 * status-0 row and their count. Otherwise the newer of the last send's failure record (minus its
 * transcript and debug fields) and the newest error event, and the error events' count.
 */
function cowboy_mcp_email_wpms_failures( array $cfg, array $source ): array {
    global $wpdb;
    $since = gmdate( 'Y-m-d H:i:s', time() - 7 * DAY_IN_SECONDS );

    if ( 'email_log' === $source['kind'] ) {
        $table = $wpdb->prefix . $source['table'];
        $row   = cowboy_mcp_email_db( 'get_row', $wpdb->prepare( 'SELECT id, subject, people, status, date_sent, mailer, error_text FROM %i WHERE status = 0 ORDER BY date_sent DESC, id DESC LIMIT 1', $table ) );
        $count = cowboy_mcp_email_db( 'get_var', $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE status = 0 AND date_sent >= %s', $table, $since ) );
        return [ is_array( $row ) ? cowboy_mcp_email_wpms_log_row( $cfg, $row ) : null, (int) $count ];
    }

    $last    = null;
    $last_ts = 0;
    $record  = get_option( $cfg['sending_debug'], [] );
    $record  = is_array( $record ) && is_array( $record['primary'] ?? null ) ? $record['primary'] : null;
    if ( null !== $record && isset( $record['occurred_at'] ) && is_numeric( $record['occurred_at'] ) ) {
        $mailer  = sanitize_key( (string) ( $record['mailer'] ?? '' ) );
        $last_ts = (int) $record['occurred_at'];
        $last    = cowboy_mcp_email_row( $cfg['slug'], 'last-send', $last_ts, 'failed', null, null, cowboy_mcp_email_wpms_mailer_labels()[ $mailer ] ?? ( '' === $mailer ? null : $mailer ), is_scalar( $record['error_message'] ?? null ) ? (string) $record['error_message'] : null );
    }
    if ( 'debug_events' !== $source['kind'] ) {
        return [ $last, null ];
    }

    $table = $wpdb->prefix . $source['table'];
    $event = cowboy_mcp_email_db( 'get_row', $wpdb->prepare( 'SELECT id, content, created_at FROM %i WHERE event_type = 0 ORDER BY created_at DESC, id DESC LIMIT 1', $table ) );
    $count = cowboy_mcp_email_db( 'get_var', $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE event_type = 0 AND created_at >= %s', $table, $since ) );
    if ( is_array( $event ) && ( null === $last || (int) strtotime( $event['created_at'] . ' UTC' ) > $last_ts ) ) {
        $last = cowboy_mcp_email_wpms_event_row( $cfg, $event );
    }
    return [ $last, (int) $count ];
}

/**
 * A debug-event row as a log row. Its content is "Mailer: <title>" on the first line, then the
 * error (MailCatcherTrait), then the debug transcript, which clean_error() cuts.
 */
function cowboy_mcp_email_wpms_event_row( array $cfg, array $event ): array {
    $content = (string) ( $event['content'] ?? '' );
    $mailer  = null;
    if ( preg_match( '/\AMailer: ([^\r\n]+)(?:\r\n|\r|\n)?/', $content, $m ) ) {
        $mailer  = trim( $m[1] );
        $content = (string) substr( $content, strlen( $m[0] ) );
    }
    return cowboy_mcp_email_row( $cfg['slug'], (string) $event['id'], (string) $event['created_at'], 'failed', null, null, $mailer, $content );
}

/** Pro email-log status (src/Pro/Emails/Logs/Email.php:22-50) => row status. */
function cowboy_mcp_email_wpms_statuses(): array {
    return [ 0 => 'failed', 1 => 'sent', 2 => 'waiting', 3 => 'delivered', 4 => 'blocked' ];
}

/** A Pro email-log row as a log row: recipients from `people.to`; headers and content are never selected. */
function cowboy_mcp_email_wpms_log_row( array $cfg, array $row ): array {
    $people = json_decode( (string) ( $row['people'] ?? '' ), true );
    $to     = is_array( $people ) && is_array( $people['to'] ?? null ) ? $people['to'] : [];
    $mailer = sanitize_key( (string) ( $row['mailer'] ?? '' ) );
    $status = cowboy_mcp_email_wpms_statuses()[ (int) ( $row['status'] ?? 0 ) ] ?? 'failed';
    return cowboy_mcp_email_row(
        $cfg['slug'],
        (string) $row['id'],
        (string) ( $row['date_sent'] ?? '' ),
        $status,
        $to,
        is_scalar( $row['subject'] ?? null ) ? (string) $row['subject'] : null,
        cowboy_mcp_email_wpms_mailer_labels()[ $mailer ] ?? ( '' === $mailer ? null : $mailer ),
        cowboy_mcp_email_wpms_log_error( $status, $row['error_text'] ?? null )
    );
}

/**
 * A Pro log row's error: failed rows and blocked rows (the reason). Pro stores the blocked reason
 * through esc_html__() (src/Pro/Emails/Logs/Logs.php:1226), so it is decoded to plain text first.
 */
function cowboy_mcp_email_wpms_log_error( string $status, mixed $text ): ?string {
    if ( ! is_scalar( $text ) || ! in_array( $status, [ 'failed', 'blocked' ], true ) ) {
        return null;
    }
    return 'blocked' === $status ? html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : (string) $text;
}

/** wp_email_list_log for one plugin of the WP Mail SMTP family: Pro's email log, else the error events. */
function cowboy_mcp_email_wpms_log( array $cfg, array $q ): array|WP_Error {
    global $wpdb;
    $opt    = get_option( $cfg['option'], [] );
    $source = cowboy_mcp_email_wpms_log_source( $cfg, is_array( $opt ) ? $opt : [] );
    if ( null === $source['kind'] ) {
        return new WP_Error( 'no_log', cowboy_mcp_email_wpms_missing_table( $cfg ) );
    }
    $table  = $wpdb->prefix . $source['table'];
    $limit  = max( 1, (int) $q['per_page'] );
    $offset = ( max( 1, (int) $q['page'] ) - 1 ) * $limit;
    $where  = [];

    if ( 'email_log' === $source['kind'] ) {
        $where[] = match ( $q['status'] ) {
            'failed' => 'status = 0',
            'sent'   => 'status IN (1, 3)',   // sent, delivered; 2 (waiting) can still fail
            default  => '1 = 1',
        };
        $date = 'date_sent';
        if ( null !== $q['search'] ) {
            $like    = '%' . $wpdb->esc_like( (string) $q['search'] ) . '%';
            $where[] = $wpdb->prepare( '(people LIKE %s OR subject LIKE %s)', $like, $like );
        }
        $columns = 'id, subject, people, status, date_sent, mailer, error_text';
    } else {
        if ( 'sent' === $q['status'] ) {
            return [ 'emails' => [], 'total' => 0 ];   // only errors are recorded
        }
        $where[] = 'event_type = 0';
        $date    = 'created_at';
        if ( null !== $q['search'] ) {
            // Match the error only: cut the content at the first line that starts a debug transcript
            // (headers, body, AUTH), whatever language the marker before it is in.
            $where[] = cowboy_mcp_email_error_like( 'content', (string) $q['search'] );
        }
        $columns = 'id, content, created_at';
    }
    if ( null !== $q['since'] ) {
        $where[] = $wpdb->prepare( '%i >= %s', $date, $q['since'] );
    }
    if ( null !== $q['until'] ) {
        $where[] = $wpdb->prepare( '%i <= %s', $date, $q['until'] );
    }
    $cond  = implode( ' AND ', $where );
    $total = (int) cowboy_mcp_email_db( 'get_var', $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ', $table ) . $cond );
    $rows  = $total > $offset
        ? (array) cowboy_mcp_email_db( 'get_results', $wpdb->prepare( "SELECT {$columns} FROM %i WHERE ", $table ) . $cond . $wpdb->prepare( ' ORDER BY %i DESC, id DESC LIMIT %d OFFSET %d', $date, $limit, $offset ) ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $columns is one of two fixed lists above.
        : [];

    $emails = [];
    foreach ( $rows as $row ) {
        $emails[] = 'email_log' === $source['kind'] ? cowboy_mcp_email_wpms_log_row( $cfg, $row ) : cowboy_mcp_email_wpms_event_row( $cfg, $row );
    }
    return [ 'emails' => $emails, 'total' => $total ];
}

/* ================================================================
 *  The tools
 * ================================================================ */

/** wp_email_health with no mail plugin: PHP mail(), WordPress's default From, nothing recorded. */
function cowboy_mcp_email_health_none(): array {
    $php  = cowboy_mcp_email_php_mail();
    $host = (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( network_home_url(), PHP_URL_HOST ) ) ); // core's default From (wp_mail())
    return [
        'provider'        => null,
        'version'         => null,
        'mailer'          => 'php_mail',
        'mailer_label'    => 'PHP mail()',
        'configured'      => $php['available'],
        'missing'         => $php['available'] ? [] : [ 'PHP mail() (disabled on this server)' ],
        'from_email'      => '' === $host ? null : 'wordpress@' . $host,
        'from_name'       => 'WordPress',
        'force_from'      => [ 'email' => false, 'name' => false ],
        'mailer_settings' => null,
        'connections'     => [],
        'php_mail'        => $php,
        'log'             => [ 'source' => null, 'records' => 'none', 'keeps_days' => null ],
        'last_failure'    => null,
        'failures_7d'     => null,
        'warnings'        => [ COWBOY_MCP_EMAIL_PHP_MAIL_WARNING ],
    ];
}

/** One adapter's health; a vendor exception becomes an `error` field rather than a failed call. */
function cowboy_mcp_email_adapter_health( string $slug, array $adapter ): array {
    try {
        return ( $adapter['health'] )();
    } catch ( \Throwable $e ) {
        return [
            'provider' => $slug,
            'version'  => (string) $adapter['version'],
            'error'    => sprintf( 'Could not read the %s settings: %s', $adapter['label'], Cowboy_MCP_Security::scrub_secrets( $e->getMessage() ) ),
        ];
    }
}

/** wp_email_health: one plugin's health shape; several plugins → {providers, warnings}; none → PHP mail(). */
function cowboy_mcp_email_health( array $args ): array {
    $adapters = cowboy_mcp_email_adapters();
    if ( [] === $adapters ) {
        return cowboy_mcp_email_health_none();
    }
    $providers = [];
    foreach ( $adapters as $slug => $adapter ) {
        $providers[] = cowboy_mcp_email_adapter_health( $slug, $adapter );
    }
    if ( 1 === count( $providers ) ) {
        return $providers[0];
    }
    return [ 'providers' => $providers, 'warnings' => [ COWBOY_MCP_EMAIL_TWO_PLUGINS_WARNING ] ];
}

/** Email log statuses agents may filter by. */
const COWBOY_MCP_EMAIL_LOG_STATUSES = [ 'failed', 'sent', 'all' ];

/** How far back the merged log of several mail plugins reaches (offset + per_page). */
const COWBOY_MCP_EMAIL_MERGE_WINDOW = 1000;

/** A trimmed string argument, or '' when absent or not a scalar. */
function cowboy_mcp_email_arg( array $args, string $key ): string {
    return isset( $args[ $key ] ) && is_scalar( $args[ $key ] ) && ! is_bool( $args[ $key ] ) ? trim( (string) $args[ $key ] ) : '';
}

/** One adapter's log call; a vendor or database exception becomes a tool error. */
function cowboy_mcp_email_call_log( array $adapter, array $q ): array|WP_Error {
    try {
        return ( $adapter['log'] )( $q );
    } catch ( \Throwable $e ) {
        return new WP_Error( 'vendor_error', sprintf( 'Could not read the %s log: %s', $adapter['label'], Cowboy_MCP_Security::scrub_secrets( $e->getMessage() ) ) );
    }
}

/**
 * wp_email_list_log: {emails, total, page} newest first. With several mail plugins the logs are
 * merged by date (reaching back COWBOY_MCP_EMAIL_MERGE_WINDOW rows); a plugin whose log can't be
 * read is named in `notes`.
 */
function cowboy_mcp_email_list_log( array $args ): array|WP_Error {
    $adapters = cowboy_mcp_email_adapters();
    if ( [] === $adapters ) {
        return new WP_Error( 'no_mail_plugin', 'No mail plugin is active, so there is no mail log: WordPress keeps no record of sent or failed emails. wp_email_health shows how this site sends mail; wp_test_email sends a real test message.' );
    }
    $status = strtolower( cowboy_mcp_email_arg( $args, 'status' ) );
    $status = '' === $status ? 'all' : $status;
    if ( ! in_array( $status, COWBOY_MCP_EMAIL_LOG_STATUSES, true ) ) {
        return new WP_Error( 'invalid_params', 'status must be failed, sent or all.' );
    }
    $bounds = Cowboy_MCP_Tools::date_bounds( cowboy_mcp_email_arg( $args, 'since' ), cowboy_mcp_email_arg( $args, 'until' ), true );
    if ( is_wp_error( $bounds ) ) {
        return $bounds;
    }
    $search   = cowboy_mcp_email_arg( $args, 'search' );
    $page     = max( 1, min( 1000000, (int) ( is_numeric( $args['page'] ?? null ) ? $args['page'] : 1 ) ) );
    $per_page = max( 1, min( 100, (int) ( is_numeric( $args['per_page'] ?? null ) ? $args['per_page'] : 20 ) ) );
    $q        = [
        'status'   => $status,
        'since'    => $bounds[0],
        'until'    => $bounds[1],
        'search'   => '' === $search ? null : $search,
        'page'     => $page,
        'per_page' => $per_page,
    ];

    if ( 1 === count( $adapters ) ) {
        $result = cowboy_mcp_email_call_log( reset( $adapters ), $q );
        if ( is_wp_error( $result ) ) {
            return $result;
        }
        return [ 'emails' => array_values( (array) $result['emails'] ), 'total' => (int) $result['total'], 'page' => $page ];
    }

    $offset = ( $page - 1 ) * $per_page;
    if ( $offset + $per_page > COWBOY_MCP_EMAIL_MERGE_WINDOW ) {
        return new WP_Error( 'invalid_params', sprintf( 'With several mail plugins active, the combined log reaches back %d emails. Narrow it with since and until.', COWBOY_MCP_EMAIL_MERGE_WINDOW ) );
    }
    $emails = [];
    $total  = 0;
    $notes  = [];
    foreach ( $adapters as $adapter ) {
        $result = cowboy_mcp_email_call_log( $adapter, [ 'page' => 1, 'per_page' => $offset + $per_page ] + $q );
        if ( is_wp_error( $result ) ) {
            $notes[] = $result->get_error_message();
            continue;
        }
        $emails = array_merge( $emails, (array) $result['emails'] );
        $total += (int) $result['total'];
    }
    usort( $emails, static fn( array $a, array $b ): int => ( (int) strtotime( (string) $b['at'] ) <=> (int) strtotime( (string) $a['at'] ) ) ?: strcmp( $a['source'], $b['source'] ) );
    $out = [ 'emails' => array_slice( $emails, $offset, $per_page ), 'total' => $total, 'page' => $page ];
    if ( $notes ) {
        $out['notes'] = $notes;
    }
    return $out;
}
