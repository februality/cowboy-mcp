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
		Cowboy_MCP_Tools::tool(
			'wp_sitekit_search_performance',
			"[Site Kit] Search Console clicks, impressions, CTR (0 to 1) and average position for this site or one page, through the Site Kit plugin. To find titles and descriptions worth rewriting: dimensions [\"page\",\"query\"], sort_by \"impressions\", min_impressions 100, then take the rows with a low ctr and improve those pages with wp_seo_update_meta. Sorting, min_impressions and limit are applied to up to 1,000 rows that Google returns: its top ones by clicks, or, with date in dimensions, the earliest days (rows come from Google oldest first; note then says which day they reach). truncated is true when more rows matched than were returned, or Google cut its own list at 1,000. The last two or three days may be incomplete. With date as the only dimension, days without impressions are listed too, with position null. Google leaves out rare search queries, so rows by query can add up to less than the totals. Read-only. If it fails for lack of access, wp_sitekit_status says what to do.",
			[
				'period'          => [ 'type' => 'string', 'description' => 'Days ending yesterday (default last-28-days). Or give start_date and end_date', 'enum' => array_keys( COWBOY_MCP_SITEKIT_PERIODS ) ],
				'start_date'      => [ 'type' => 'string', 'description' => 'First day, YYYY-MM-DD (with end_date; at most 16 months)' ],
				'end_date'        => [ 'type' => 'string', 'description' => 'Last day, YYYY-MM-DD, no later than yesterday' ],
				'dimensions'      => [ 'type' => 'array', 'description' => 'What each row is grouped by (default ["query"])', 'items' => [ 'type' => 'string', 'enum' => COWBOY_MCP_SITEKIT_SEARCH_DIMENSIONS ] ],
				'url'             => [ 'type' => 'string', 'description' => 'Only this page: a full address on this site' ],
				'post_id'         => [ 'type' => 'integer', 'description' => 'Only this published post or page (instead of url)' ],
				'limit'           => [ 'type' => 'integer', 'description' => 'Rows to return (default 50)', 'minimum' => 1, 'maximum' => COWBOY_MCP_SITEKIT_SEARCH_ROWS ],
				'sort_by'         => [ 'type' => 'string', 'description' => 'Default clicks. position sorts best (lowest) first, date oldest first (needs date in dimensions), the others highest first', 'enum' => COWBOY_MCP_SITEKIT_SEARCH_SORT ],
				'min_impressions' => [ 'type' => 'integer', 'description' => 'Leave out rows seen fewer times than this (default 0)', 'minimum' => 0 ],
			],
			[ 'title' => 'Search Console Performance' ] + $cowboy_mcp_sitekit_ro
		),
		Cowboy_MCP_Tools::tool(
			'wp_sitekit_analytics_report',
			"[Site Kit] A Google Analytics 4 report for this site or one page, through the Site Kit plugin: the metrics you ask for, optionally grouped by dimensions (none gives one row of totals; pagePath the top pages; sessionDefaultChannelGroup the traffic sources; date a row per day; with date alone, days Google has nothing for come back as 0). Counts only visits on this site's domain. Rows are sorted by order_by (default the first metric, highest first; date alone defaults to oldest first). total_rows is how many rows the report has and truncated is true when not all are returned. bounceRate, engagementRate and sessionKeyEventRate are 0 to 1, averageSessionDuration is in seconds. Days follow the Analytics property's time zone and the last two may be incomplete. Read-only. If it fails for lack of access, wp_sitekit_status says what to do.",
			[
				'metrics'    => [ 'type' => 'array', 'description' => '1 to 10 (default ["screenPageViews","sessions","totalUsers"])', 'items' => [ 'type' => 'string', 'enum' => COWBOY_MCP_SITEKIT_METRICS ] ],
				'dimensions' => [ 'type' => 'array', 'description' => 'Up to 4, what each row is grouped by (default none)', 'items' => [ 'type' => 'string', 'enum' => COWBOY_MCP_SITEKIT_DIMENSIONS ] ],
				'period'     => [ 'type' => 'string', 'description' => 'Days ending yesterday (default last-28-days). Or give start_date and end_date', 'enum' => array_keys( COWBOY_MCP_SITEKIT_PERIODS ) ],
				'start_date' => [ 'type' => 'string', 'description' => 'First day, YYYY-MM-DD (with end_date; at most 16 months)' ],
				'end_date'   => [ 'type' => 'string', 'description' => 'Last day, YYYY-MM-DD, no later than yesterday' ],
				'url'        => [ 'type' => 'string', 'description' => 'Only this page: a full address on this site' ],
				'post_id'    => [ 'type' => 'integer', 'description' => 'Only this published post or page (instead of url)' ],
				'order_by'   => [ 'type' => 'string', 'description' => 'One of the requested metrics (highest first) or dimensions (ascending; date is oldest first)' ],
				'limit'      => [ 'type' => 'integer', 'description' => 'Rows to return (default 50)', 'minimum' => 1, 'maximum' => COWBOY_MCP_SITEKIT_REPORT_ROWS ],
			],
			[ 'title' => 'Analytics Report' ] + $cowboy_mcp_sitekit_ro
		),
		Cowboy_MCP_Tools::tool(
			'wp_sitekit_pagespeed',
			"[Site Kit] Run one PageSpeed Insights test of a page of this site (default: the home page), through the Site Kit plugin. It takes 10 to 30 seconds. score is 0 to 100 (90 and up is good). lab is one simulated visit: fcp, lcp, tbt and speed_index in milliseconds, cls a score without a unit. field is what real Chrome visitors got over the last 28 days, at the 75th percentile: lcp and inp in milliseconds, cls a score without a unit, each with category FAST, AVERAGE or SLOW; field.of says whether these are the page's numbers or the whole site's, and field is null when Google has none. opportunities are up to 10 failed checks with a saving, largest first: savings_ms is Google's estimate for the load measure it helps most, savings_bytes what could be cut; estimates, which do not add up. Google has to reach the page from outside, so a local or password-protected site cannot be tested. Read-only. If it fails for lack of access, wp_sitekit_status says what to do.",
			[
				'url'      => [ 'type' => 'string', 'description' => 'The page: a full address on this site (default: the home page)' ],
				'post_id'  => [ 'type' => 'integer', 'description' => 'A published post or page (instead of url)' ],
				'strategy' => [ 'type' => 'string', 'description' => 'Device to test as (default mobile)', 'enum' => COWBOY_MCP_SITEKIT_STRATEGIES ],
			],
			[ 'title' => 'PageSpeed Test' ] + $cowboy_mcp_sitekit_ro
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
		'wp_sitekit_search_performance' => static function ( array $args ): array|WP_Error {
			$args = cowboy_mcp_sitekit_check_search( $args ); // Also run by PRE_DISPATCH; repeated for direct callers.
			return is_wp_error( $args ) ? $args : cowboy_mcp_sitekit_search( $args );
		},
		'wp_sitekit_analytics_report' => static function ( array $args ): array|WP_Error {
			$args = cowboy_mcp_sitekit_check_report( $args ); // Also run by PRE_DISPATCH; repeated for direct callers.
			return is_wp_error( $args ) ? $args : cowboy_mcp_sitekit_report( $args );
		},
		'wp_sitekit_pagespeed' => static function ( array $args ): array|WP_Error {
			$args = cowboy_mcp_sitekit_check_pagespeed( $args ); // Also run by PRE_DISPATCH; repeated for direct callers.
			return is_wp_error( $args ) ? $args : cowboy_mcp_sitekit_pagespeed( $args );
		},
	],
];
