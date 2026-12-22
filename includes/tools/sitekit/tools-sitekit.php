<?php
defined( 'ABSPATH' ) || exit;

if ( ! Cowboy_MCP_Tools::domain_available( __FILE__ ) ) {
	return [ 'tools' => [], 'handlers' => [] ];
}

require_once __DIR__ . '/helpers.php';

$cowboy_mcp_sitekit_ro = [
	'readOnlyHint'    => true,
	'destructiveHint' => false,
	'idempotentHint'  => true,
	'openWorldHint'   => true, // Site Kit asks Google.
];

return [
	'tools'    => [
		Cowboy_MCP_Tools::tool(
			'wp_sitekit_status',
			"[Site Kit] Show what Google data this connection can read through the Site Kit plugin: whether the site and the current user are connected to Google, the Search Console and Analytics properties, and for Search Console, Analytics and PageSpeed Insights whether the module is on, who owns it and which access applies. access is `own` (this user connected Google), `shared` (the owner shared the module, so the owner's Google access is used), `none` or `unknown` (could not be checked); fix, when present, says what a person has to do in Site Kit. Read-only. Call this first when a question needs Google data.",
			[],
			[ 'title' => 'Site Kit Status' ] + $cowboy_mcp_sitekit_ro
		),
	],

	'handlers' => [
		'wp_sitekit_status' => static function (): array|WP_Error {
			$site      = cowboy_mcp_sitekit_status_get( 'core/site/data/connection' );
			$connected = cowboy_mcp_sitekit_connected();
			$rows      = cowboy_mcp_sitekit_modules();
			foreach ( [ $site, $connected, $rows ] as $answer ) {
				if ( is_wp_error( $answer ) ) {
					return $answer;
				}
			}

			$modules = [];
			foreach ( array_keys( COWBOY_MCP_SITEKIT_DATA ) as $slug ) {
				$row              = (array) ( $rows[ $slug ] ?? [] );
				$state            = cowboy_mcp_sitekit_module_state( $slug, $row, $connected );
				$modules[ $slug ] = [
					'active'    => ! empty( $row['active'] ),
					'connected' => ! empty( $row['connected'] ),
					'owner'     => $state['owner'],
					'access'    => $state['access'],
				];
				if ( null !== $state['fix'] ) {
					$modules[ $slug ]['fix'] = $state['fix'];
				}
			}

			$status = [
				'site_kit_version' => GOOGLESITEKIT_VERSION,
				'site_connected'   => ! empty( $site['connected'] ),
				'user'             => [
					'name'             => cowboy_mcp_sitekit_person( get_current_user_id() ),
					'google_connected' => $connected,
				],
				'modules'          => $modules,
			];
			$notes = [];
			if ( null === $connected ) {
				$notes[] = 'Could not check whether this user is connected to Google: this version of Site Kit does not let Cowboy MCP tell it who the user is. Shared modules still work.';
			}
			foreach ( [ 'search-console' => 'search_console_property', 'analytics-4' => 'analytics_property_id' ] as $slug => $key ) {
				$property = cowboy_mcp_sitekit_property( $slug );
				if ( is_wp_error( $property ) ) { // Left out: null would read as "no property".
					$notes[] = 'Could not read the ' . COWBOY_MCP_SITEKIT_NAMES[ $slug ] . ' property from Site Kit.';
				} else {
					$status[ $key ] = $property;
				}
			}
			if ( $notes ) {
				$status['note'] = implode( ' ', $notes );
			}
			return $status;
		},
	],
];
