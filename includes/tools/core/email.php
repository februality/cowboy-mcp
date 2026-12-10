<?php
/**
 * Email tools (core, always available): how the site sends mail and the mail plugin's log.
 * Read-only: no tool here writes, sends mail, refreshes a token or returns a secret or a body.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/email-adapters.php';

$cowboy_mcp_email_ro = [
    'readOnlyHint'    => true,
    'destructiveHint' => false,
    'idempotentHint'  => true,
    'openWorldHint'   => false,
];

return [
    'tools'    => [
        Cowboy_MCP_Tools::tool(
            'wp_email_health',
            "[Email] Check how this site sends email: the mail plugin and service (SMTP, SendGrid, Gmail, …), the From address, whether its settings look complete, the most recent sending error and how many emails failed in the last 7 days, with warnings about common causes of lost mail. Start here when emails aren't arriving. Never returns passwords or API keys and never sends mail; to send a real test message, use wp_test_email. Only failures a mail plugin recorded are known: without one, WordPress keeps no record.",
            [],
            [ 'title' => 'Email Health' ] + $cowboy_mcp_email_ro
        ),
        Cowboy_MCP_Tools::tool(
            'wp_email_list_log',
            "[Email] List recent emails from the mail plugin's log: when, to whom, subject, whether it was sent, and the error for failures. Coverage depends on the plugin: FluentSMTP, Post SMTP and WP Mail SMTP Pro log every email; WP Mail SMTP (free) and Easy WP SMTP record only errors; log.records in wp_email_health says which. Message bodies are never returned. Recipients and subjects come back partly hidden if the owner turned on 'Mask personal details'.",
            [
                'status'   => [
                    'type'        => 'string',
                    'enum'        => COWBOY_MCP_EMAIL_LOG_STATUSES,
                    'default'     => 'all',
                    'description' => '`failed`, `sent` or `all` (default)',
                ],
                'since'    => [ 'type' => 'string', 'description' => 'Dates (YYYY-MM-DD), inclusive, site timezone' ],
                'until'    => [ 'type' => 'string', 'description' => 'Dates (YYYY-MM-DD), inclusive, site timezone' ],
                'search'   => [ 'type' => 'string', 'description' => 'Text to find in the recipient or subject' ],
                'page'     => [ 'type' => 'integer', 'description' => 'Page number from 1', 'default' => 1, 'minimum' => 1 ],
                'per_page' => [ 'type' => 'integer', 'description' => 'Up to 100 per page (default 20)', 'default' => 20, 'minimum' => 1, 'maximum' => 100 ],
            ],
            [ 'title' => 'List Email Log' ] + $cowboy_mcp_email_ro
        ),
    ],

    'handlers' => [
        'wp_email_health'   => function ( array $a ) {
            return cowboy_mcp_email_health( $a );
        },
        'wp_email_list_log' => function ( array $a ) {
            return cowboy_mcp_email_list_log( $a );
        },
    ],
];
