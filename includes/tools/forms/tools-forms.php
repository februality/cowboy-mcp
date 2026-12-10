<?php
defined( 'ABSPATH' ) || exit;

/* ================================================================
 *  Guard — return empty when no supported form plugin is active.
 * ================================================================ */

if ( ! Cowboy_MCP_Tools::domain_available( __FILE__ ) ) {
    return [ 'tools' => [], 'handlers' => [] ];
}

require_once __DIR__ . '/registry.php';
require_once __DIR__ . '/fields.php';
require_once __DIR__ . '/adapter-cf7.php';
require_once __DIR__ . '/adapter-gravity.php';
require_once __DIR__ . '/adapter-fluent.php';
require_once __DIR__ . '/adapter-ninja.php';
require_once __DIR__ . '/adapter-wpforms.php';

/* ================================================================
 *  Tool definitions & handlers (read-only: no tool here writes).
 * ================================================================ */

$cowboy_mcp_forms_ro = [
    'readOnlyHint'    => true,
    'destructiveHint' => false,
    'idempotentHint'  => true,
    'openWorldHint'   => false,
];

return [
    'tools'    => [
        Cowboy_MCP_Tools::tool(
            'wp_forms_list',
            "[Forms] List the forms on this site from every active form plugin (Contact Form 7, Gravity Forms, Fluent Forms, Ninja Forms, WPForms), with each form's fields and entry count. stores_entries says whether submissions are kept on this site; when they aren't (Contact Form 7 without Flamingo, WPForms Lite, a Ninja form without a 'Record Submission' action), why_not says why and what would fix it. Start here: the other form tools need provider and form_id from this list.",
            [
                'provider' => [
                    'type'        => 'string',
                    'enum'        => [ 'cf7', 'gravityforms', 'fluentform', 'ninja-forms', 'wpforms' ],
                    'description' => 'Only this form plugin: `cf7`, `gravityforms`, `fluentform`, `ninja-forms`, `wpforms`',
                ],
            ],
            [ 'title' => 'List Forms' ] + $cowboy_mcp_forms_ro
        ),
    ],

    'handlers' => [
        'wp_forms_list' => function ( array $a ) {
            return cowboy_mcp_forms_list( $a );
        },
    ],
];
