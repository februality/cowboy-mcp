<?php
defined( 'ABSPATH' ) || exit;

/** The only module data Cowboy reads: module slug => datapoint. Always GET; Site Kit's POST side is never called. */
const COWBOY_MCP_SITEKIT_DATA = [ 'search-console' => 'searchanalytics', 'analytics-4' => 'report', 'pagespeed-insights' => 'pagespeed' ];

/** The status routes Cowboy reads. */
const COWBOY_MCP_SITEKIT_STATUS_ROUTES = [ 'core/site/data/connection', 'core/user/data/authentication', 'core/modules/data/list' ];

/** Search Console dimensions an agent may group by, and the columns it may sort by. */
const COWBOY_MCP_SITEKIT_SEARCH_DIMENSIONS = [ 'query', 'page', 'country', 'device', 'date' ];
const COWBOY_MCP_SITEKIT_SEARCH_SORT       = [ 'clicks', 'impressions', 'ctr', 'position', 'date' ];

/**
 * GA4 metrics and dimensions an agent may ask for: the lists Site Kit allows an admin it shares Analytics
 * with (Modules/Analytics_4/Report/RequestHelpers.php), so a report works the same for every admin. Left
 * out: audienceResourceName and the customEvent:* set.
 */
const COWBOY_MCP_SITEKIT_METRICS    = [ 'activeUsers', 'addToCarts', 'averageSessionDuration', 'bounceRate', 'keyEvents', 'ecommercePurchases', 'engagedSessions', 'engagementRate', 'eventCount', 'screenPageViews', 'screenPageViewsPerSession', 'sessions', 'sessionKeyEventRate', 'sessionsPerUser', 'totalAdRevenue', 'totalUsers' ];
const COWBOY_MCP_SITEKIT_DIMENSIONS = [ 'adSourceName', 'city', 'country', 'date', 'deviceCategory', 'eventName', 'landingPage', 'newVsReturning', 'pagePath', 'pageTitle', 'sessionCampaignName', 'sessionDefaultChannelGroup', 'sessionDefaultChannelGrouping', 'sessionSource' ];

/** Most rows of one GA4 report. Also more than the days in 16 months. */
const COWBOY_MCP_SITEKIT_REPORT_ROWS = 1000;

/**
 * With "Mask personal details" on: the dimensions that can hold an email address or phone number, and the
 * Cowboy_MCP_Privacy method each goes through. The others are dates or from a fixed list of values.
 */
const COWBOY_MCP_SITEKIT_MASKED = [
	'page'                => 'mask_url_text',
	'pagePath'            => 'mask_url_text',
	'landingPage'         => 'mask_url_text',
	'query'               => 'mask_text',
	'pageTitle'           => 'mask_text',
	'eventName'           => 'mask_text',
	'sessionCampaignName' => 'mask_text',
	'sessionSource'       => 'mask_text',
	'adSourceName'        => 'mask_text',
];

/** Named date ranges, in days, ending yesterday. */
const COWBOY_MCP_SITEKIT_PERIODS = [ 'last-7-days' => 7, 'last-28-days' => 28, 'last-90-days' => 90 ];

/**
 * Rows asked of Search Console (Site Kit's own default). It returns the top ones by clicks, or, when date
 * is a dimension, the earliest days: its rows then come by date, oldest first.
 */
const COWBOY_MCP_SITEKIT_SEARCH_ROWS = 1000;

/** The devices PageSpeed Insights can test as. */
const COWBOY_MCP_SITEKIT_STRATEGIES = [ 'mobile', 'desktop' ];

/** Module names as Google writes them. */
const COWBOY_MCP_SITEKIT_NAMES = [ 'search-console' => 'Search Console', 'analytics-4' => 'Google Analytics', 'pagespeed-insights' => 'PageSpeed Insights' ];

/**
 * Site Kit's answer when there is no usable Google credential (Core/Authentication/Exception/
 * Insufficient_Scopes_Exception.php): an admin who never connected has no granted scopes, so the same
 * code also covers a connected user who left out a permission. Confirmed on 1.194.0.
 */
const COWBOY_MCP_SITEKIT_NO_CREDENTIAL = 'missing_required_scopes';

/** Dimensions Site Kit shares with other admins only since 1.191.0; the person who connected can always use them. */
const COWBOY_MCP_SITEKIT_SHARED_SINCE_1191 = [ 'landingPage', 'sessionCampaignName', 'sessionSource' ];

/**
 * Google turned down a credential Site Kit did send: a reason from Google's API, or the OAuth error of
 * a failed token refresh (Core/Authentication/Clients/OAuth_Client_Base.php, get_error_message()).
 */
const COWBOY_MCP_SITEKIT_REJECTED = [ 'authError', 'insufficientPermissions', 'invalid_grant', 'invalid_client', 'unauthorized_client', 'missing_delegation_consent' ];

/**
 * Tell Site Kit which admin this request runs as.
 *
 * Site Kit reads the current user once, on `init`, and keeps that id for its tokens and permissions.
 * A Cowboy credential is only checked later, in the REST permission callback, so without this Site Kit
 * works for user 0 and even the admin who connected it has no Google access. Site Kit updates its user
 * itself on `wp_login` (includes/Plugin.php); that one callback is called here with the user WordPress
 * has already authenticated. The action is never fired and no other user is ever passed.
 *
 * @return bool False when there is no user, or Site Kit's callback isn't there exactly once.
 */
function cowboy_mcp_sitekit_bind_user(): bool {
	global $wp_filter;
	$user = wp_get_current_user();
	if ( ! $user->exists() || ! defined( 'GOOGLESITEKIT_PLUGIN_DIR_PATH' ) ) {
		return false;
	}
	$folder = trailingslashit( wp_normalize_path( GOOGLESITEKIT_PLUGIN_DIR_PATH ) );
	$found  = [];
	foreach ( $wp_filter['wp_login']->callbacks[-999] ?? [] as $callback ) {
		$function = $callback['function'];
		if ( $function instanceof Closure
			&& str_starts_with( wp_normalize_path( (string) ( new ReflectionFunction( $function ) )->getFileName() ), $folder ) ) {
			$found[] = $function;
		}
	}
	if ( 1 !== count( $found ) ) {
		return false;
	}
	$found[0]( $user->user_login, $user );
	return true;
}

/** One GET to a Site Kit route, as the current admin. Callers check the route against the lists above. */
function cowboy_mcp_sitekit_request( string $route, array $params = [] ): WP_REST_Response {
	cowboy_mcp_sitekit_bind_user(); // If it can't, Site Kit's own answer says what is missing.
	$request = new WP_REST_Request( 'GET', '/google-site-kit/v1/' . $route );
	$request->set_query_params( $params );
	return rest_do_request( $request );
}

/** A response's data as plain arrays (Site Kit returns Google model objects). */
function cowboy_mcp_sitekit_data( WP_REST_Response $response ): array|WP_Error {
	$data = json_decode( (string) wp_json_encode( rest_get_server()->response_to_data( $response, false ) ), true );
	return is_array( $data ) ? $data : new WP_Error( 'sitekit_error', 'Site Kit returned an answer that could not be read.' );
}

/** Read one module's Google data. */
function cowboy_mcp_sitekit_get( string $module, string $datapoint, array $params ): array|WP_Error {
	if ( ( COWBOY_MCP_SITEKIT_DATA[ $module ] ?? null ) !== $datapoint ) {
		return new WP_Error( 'invalid_params', 'This Site Kit data is not available through Cowboy MCP.' );
	}
	$response = cowboy_mcp_sitekit_request( "modules/{$module}/data/{$datapoint}", $params );
	return $response->is_error() ? cowboy_mcp_sitekit_error( $response, $module, (array) ( $params['dimensions'] ?? [] ) ) : cowboy_mcp_sitekit_data( $response );
}

/** Read one of Site Kit's status routes. */
function cowboy_mcp_sitekit_status_get( string $route ): array|WP_Error {
	if ( ! in_array( $route, COWBOY_MCP_SITEKIT_STATUS_ROUTES, true ) ) {
		return new WP_Error( 'invalid_params', 'This Site Kit status is not available through Cowboy MCP.' );
	}
	$response = cowboy_mcp_sitekit_request( $route );
	return $response->is_error()
		? new WP_Error( 'sitekit_error', cowboy_mcp_sitekit_clean_message( $response->as_error()->get_error_message() ) )
		: cowboy_mcp_sitekit_data( $response );
}

/**
 * The Google property a module reads; null when none is set, WP_Error when Site Kit's settings can't be read.
 * The route also returns the owner's id and other settings: only the property leaves here.
 */
function cowboy_mcp_sitekit_property( string $module ): string|WP_Error|null {
	if ( ! isset( COWBOY_MCP_SITEKIT_DATA[ $module ] ) ) {
		return null;
	}
	$response = cowboy_mcp_sitekit_request( "modules/{$module}/data/settings" );
	$settings = $response->is_error() ? $response->as_error() : cowboy_mcp_sitekit_data( $response );
	if ( is_wp_error( $settings ) ) {
		return $settings;
	}
	$property = $settings['propertyID'] ?? null;
	return is_scalar( $property ) && '' !== (string) $property ? (string) $property : null;
}

/** Site Kit's module list, keyed by slug. */
function cowboy_mcp_sitekit_modules(): array|WP_Error {
	$list = cowboy_mcp_sitekit_status_get( 'core/modules/data/list' );
	return is_wp_error( $list ) ? $list : array_column( $list, null, 'slug' );
}

/** Whether the current user connected Google in Site Kit; null when Site Kit can't be told who they are. */
function cowboy_mcp_sitekit_connected(): bool|WP_Error|null {
	if ( ! cowboy_mcp_sitekit_bind_user() ) {
		return null;
	}
	$auth = cowboy_mcp_sitekit_status_get( 'core/user/data/authentication' );
	return is_wp_error( $auth ) ? $auth : ! empty( $auth['authenticated'] );
}

/** A person's display name; null when there is none or it holds an email address. */
function cowboy_mcp_sitekit_person( int $user_id ): ?string {
	$user = $user_id > 0 ? get_userdata( $user_id ) : false;
	$name = $user ? trim( (string) $user->display_name ) : '';
	return '' === $name || str_contains( $name, '@' ) ? null : $name;
}

/**
 * Whose Google access Site Kit uses for a module, by the rule in its Module::get_oauth_client_for_datapoint():
 * a share wins, even for a user who also connected Google personally.
 *
 * @param array     $row       The module's row from Site Kit's module list.
 * @param bool|null $connected cowboy_mcp_sitekit_connected() without its error case.
 * @return array{access: string, owner: ?string, fix: ?string, reconnect: string} access: shared|own|none, or
 *               unknown when $connected is null. reconnect: who has to reconnect if Google turns the credential down.
 */
function cowboy_mcp_sitekit_module_state( string $module, array $row, ?bool $connected ): array {
	$owner_id    = (int) ( $row['owner']['id'] ?? 0 );
	$owner       = cowboy_mcp_sitekit_person( $owner_id );
	$owner_text  = $owner ?? 'the Site Kit owner';
	$other_owner = $owner_id > 0 && get_current_user_id() !== $owner_id;
	$role_shared = $other_owner && current_user_can( 'googlesitekit_read_shared_module_data', $module );
	$owner_lost  = ! empty( $row['recoverable'] ); // Shared, but the owner's Google connection is gone.
	// An empty row means the module list could not be read: say nothing about the module's setup then.
	$off        = $row && empty( $row['active'] );
	$unfinished = $row && ! $off && empty( $row['connected'] ); // Site Kit shares only a module that is set up.

	$access = match ( true ) {
		$role_shared && ! $owner_lost && ! $off && ! $unfinished => 'shared',
		null === $connected           => 'unknown',
		$connected                    => 'own',
		default                       => 'none',
	};
	$name = COWBOY_MCP_SITEKIT_NAMES[ $module ] ?? 'this module';
	$fix  = match ( true ) {
		$off              => "Turn on {$name} in Site Kit → Settings.",
		$unfinished       => "Finish setting up {$name} in Site Kit.",
		'none' !== $access => null,
		$role_shared      => "Connect Site Kit as this user, or ask {$owner_text} to reconnect it.",
		$other_owner      => "Connect Site Kit as this user, or ask {$owner_text} to share it with Administrators.",
		default           => 'Connect Site Kit as this user.',
	};
	// An owner whose refresh was just refused is already "lost" here: Site Kit drops the connection at once.
	$by_owner = 'shared' === $access || ( 'none' === $access && $role_shared );
	return [
		'access'    => $access,
		'owner'     => $owner,
		'fix'       => $fix,
		'reconnect' => 'Reconnect Site Kit as ' . ( $by_owner ? $owner_text : ( cowboy_mcp_sitekit_person( get_current_user_id() ) ?? 'this user' ) ) . '.',
	];
}

/** cowboy_mcp_sitekit_module_state() read fresh from Site Kit. */
function cowboy_mcp_sitekit_current_state( string $module ): array {
	$modules   = cowboy_mcp_sitekit_modules();
	$connected = cowboy_mcp_sitekit_connected();
	$row       = is_wp_error( $modules ) ? [] : (array) ( $modules[ $module ] ?? [] );
	return cowboy_mcp_sitekit_module_state( $module, $row, is_wp_error( $connected ) ? null : $connected );
}

/** @return array{access: string, owner: ?string, fix: ?string} */
function cowboy_mcp_sitekit_access( string $module ): array {
	$state = cowboy_mcp_sitekit_current_state( $module );
	unset( $state['reconnect'] );
	return $state;
}

/** Site Kit's or Google's message without markup, addresses or secrets, cut to a readable length. */
function cowboy_mcp_sitekit_clean_message( string $message ): string {
	$message = trim( wp_strip_all_tags( $message ) );
	$message = Cowboy_MCP_Security::redact_url_query( $message );
	$message = (string) preg_replace( '#\bya29\.[\w.\-]+|\b1//[\w\-]+|\bGOCSPX-[\w\-]+#', '[REDACTED]', $message );
	$message = (string) preg_replace( '/[^\s@<>"\'()]+(?:@|%40)[^\s@<>"\'()]+/', '[email]', $message );
	$message = trim( Cowboy_MCP_Privacy::cut_text( $message, 400 ) );
	if ( '' === $message ) {
		return 'Site Kit could not read this data.';
	}
	return preg_match( '/[.!?…。！？]["\')\]”’]*$/u', $message ) ? $message : $message . '.';
}

/** Turn a failed Site Kit read into Site Kit's message plus what the human should do about it. */
function cowboy_mcp_sitekit_error( WP_Error|WP_REST_Response $e, string $module, array $dimensions = [] ): WP_Error {
	$error   = $e instanceof WP_REST_Response ? ( $e->as_error() ?? new WP_Error() ) : $e;
	$code    = (string) $error->get_error_code();
	$message = $error->get_error_message();
	$data    = (array) $error->get_error_data();
	$status  = (int) ( $data['status'] ?? 0 );
	$name    = COWBOY_MCP_SITEKIT_NAMES[ $module ] ?? 'This module';

	// Site Kit gives this code only for a shared request (Analytics_4/Report/Request.php). Its message often
	// leaves the name out, so it is replaced.
	$unshared = array_intersect( $dimensions, COWBOY_MCP_SITEKIT_SHARED_SINCE_1191 );
	if ( 'invalid_analytics_4_report_dimensions' === $code && $unshared ) {
		return new WP_Error( 'sitekit_error', 'With shared access, this Site Kit version does not allow ' . implode( ', ', $unshared ) . '. Update Site Kit to 1.191.0 or later, or ask the person who connected Google Analytics.' );
	}

	// These two carry a 403 or 500 of their own, so they go before any rule on the status.
	if ( 'module_not_active' === $code ) {
		$hint = "Turn on {$name} in Site Kit → Settings.";
	} elseif ( 'missing_required_setting' === $code ) {
		$hint = "{$name} has no property set up in Site Kit.";
	} else {
		$state     = cowboy_mcp_sitekit_current_state( $module );
		$forbidden = 'rest_forbidden' === $code; // WordPress refused the route; no credential was used.
		// Without Site Kit's own service in between, a refused refresh has the code "unknown" and the OAuth error as its message.
		$rejected = ! $forbidden && ( 401 === $status || array_intersect( [ $code, $message, (string) ( $data['reason'] ?? '' ) ], COWBOY_MCP_SITEKIT_REJECTED ) );
		$hint     = match ( true ) {
			$rejected                                    => $state['reconnect'],
			'none' === $state['access'] && ( $forbidden || in_array( $status, [ 401, 403 ], true ) ) => $state['fix'],
			COWBOY_MCP_SITEKIT_NO_CREDENTIAL === $code && 'unknown' !== $state['access'] => $state['reconnect'],
			default                                      => null,
		};
	}
	return new WP_Error( 'sitekit_error', trim( cowboy_mcp_sitekit_clean_message( $message ) . ' ' . $hint ) );
}

/** A result row's dimensions with personal details masked, when the site asks for that. */
function cowboy_mcp_sitekit_mask( array $row ): array {
	if ( Cowboy_MCP_Privacy::enabled() ) {
		foreach ( array_intersect_key( COWBOY_MCP_SITEKIT_MASKED, $row ) as $key => $method ) {
			$row[ $key ] = Cowboy_MCP_Privacy::$method( (string) $row[ $key ] );
		}
	}
	return $row;
}

/** A YYYY-MM-DD string that is a real day, or null. */
function cowboy_mcp_sitekit_date( mixed $value ): ?string {
	// The shape first: createFromFormat() throws on a NUL byte.
	$date = is_string( $value ) && preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $value ) ? DateTimeImmutable::createFromFormat( '!Y-m-d', $value ) : false;
	return $date && $date->format( 'Y-m-d' ) === $value ? $value : null;
}

/**
 * The date range a report covers: `period`, or `start_date` with `end_date`. A period counts days as
 * Site Kit does (Core/Util/Date.php): N days ending yesterday. "Yesterday" is the site's; Google reads the
 * dates in Pacific time, where that day may not be over yet.
 *
 * @return array|WP_Error $args with `_start` and `_end`.
 */
function cowboy_mcp_sitekit_check_range( array $args ): array|WP_Error {
	$yesterday = current_datetime()->modify( '-1 day' );
	$latest    = $yesterday->format( 'Y-m-d' );

	if ( ! isset( $args['start_date'] ) && ! isset( $args['end_date'] ) ) {
		$period = $args['period'] ?? 'last-28-days';
		if ( ! is_string( $period ) || ! isset( COWBOY_MCP_SITEKIT_PERIODS[ $period ] ) ) {
			return new WP_Error( 'invalid_params', 'Unknown period. Allowed: ' . implode( ', ', array_keys( COWBOY_MCP_SITEKIT_PERIODS ) ) . '.' );
		}
		$args['_start'] = $yesterday->modify( '-' . ( COWBOY_MCP_SITEKIT_PERIODS[ $period ] - 1 ) . ' days' )->format( 'Y-m-d' );
		$args['_end']   = $latest;
		return $args;
	}

	if ( isset( $args['period'] ) ) {
		return new WP_Error( 'invalid_params', 'Give period, or start_date and end_date, not both.' );
	}
	if ( ! isset( $args['start_date'], $args['end_date'] ) ) {
		return new WP_Error( 'invalid_params', 'Give both start_date and end_date.' );
	}
	$start = cowboy_mcp_sitekit_date( $args['start_date'] );
	$end   = cowboy_mcp_sitekit_date( $args['end_date'] );
	if ( null === $start || null === $end ) {
		return new WP_Error( 'invalid_params', 'start_date and end_date must be dates written YYYY-MM-DD.' );
	}
	if ( $start > $end ) {
		return new WP_Error( 'invalid_params', 'start_date must not be after end_date.' );
	}
	if ( $end > $latest ) {
		return new WP_Error( 'invalid_params', "end_date can be no later than yesterday ({$latest})." );
	}
	// 16 months back from the end; a day the target month lacks becomes its last (PHP alone would run into the next).
	$last     = new DateTimeImmutable( $end );
	$month    = $last->modify( 'first day of this month' )->modify( '-16 months' );
	$earliest = $month->format( 'Y-m-' ) . sprintf( '%02d', min( (int) $last->format( 'j' ), (int) $month->format( 't' ) ) );
	if ( $start < $earliest ) {
		return new WP_Error( 'invalid_params', 'The range can be 16 months at most.' );
	}
	$args['_start'] = $start;
	$args['_end']   = $end;
	return $args;
}

/**
 * The one page a report is about, if any: `url` (an address of this site) or `post_id` (published).
 *
 * @return array|WP_Error $args with `_url` when a page was named.
 */
function cowboy_mcp_sitekit_check_page( array $args ): array|WP_Error {
	unset( $args['_url'] );
	if ( isset( $args['url'], $args['post_id'] ) ) {
		return new WP_Error( 'invalid_params', 'Give url or post_id, not both.' );
	}
	if ( isset( $args['url'] ) ) {
		$url = cowboy_mcp_own_site_url( is_string( $args['url'] ) ? trim( $args['url'] ) : '' );
		if ( is_wp_error( $url ) ) {
			return $url;
		}
		$args['_url'] = $url;
	} elseif ( isset( $args['post_id'] ) ) {
		$id = is_bool( $args['post_id'] ) ? false : filter_var( $args['post_id'], FILTER_VALIDATE_INT );
		if ( false === $id || $id <= 0 ) {
			return new WP_Error( 'invalid_params', 'post_id must be a positive whole number.' );
		}
		$post = get_post( $id );
		if ( ! $post ) {
			return new WP_Error( 'not_found', "Post #{$id} not found." );
		}
		if ( 'publish' !== get_post_status( $post ) || ! is_post_publicly_viewable( $post ) ) {
			return new WP_Error( 'invalid_params', "Post #{$id} is not published on a public address, so Google cannot see it." );
		}
		$args['_url'] = (string) get_permalink( $post );
		// A link-out plugin can point a post elsewhere, and only the path reaches Google Analytics.
		if ( is_wp_error( cowboy_mcp_own_site_url( $args['_url'] ) ) ) {
			return new WP_Error( 'invalid_params', "Post #{$id}'s address is not under this site's address (" . home_url( '/' ) . '), so no data can be read for it here.' );
		}
	}
	return $args;
}

/** The `limit` argument, held between 1 and $max (default 50). */
function cowboy_mcp_sitekit_check_limit( array $args, int $max ): int|WP_Error {
	$limit = filter_var( $args['limit'] ?? 50, FILTER_VALIDATE_INT );
	if ( false === $limit ) {
		return new WP_Error( 'invalid_params', 'limit must be a whole number.' );
	}
	return min( $max, max( 1, $limit ) );
}

/**
 * Whether the caller's `url` differs from this site's way of writing addresses by its trailing slash. Both
 * sources match exactly, so the other spelling can return a small part of a page's numbers, or none. A file
 * address such as /guide.pdf is taken as written.
 *
 * @param bool $adds_home_slash Whether the source adds a home page's slash itself.
 */
function cowboy_mcp_sitekit_other_slash( array $a, bool $adds_home_slash = false ): bool {
	if ( ! isset( $a['url'], $a['_url'] ) || null !== wp_parse_url( $a['_url'], PHP_URL_QUERY ) ) {
		return false;
	}
	$path = (string) wp_parse_url( $a['_url'], PHP_URL_PATH );
	$home = untrailingslashit( (string) wp_parse_url( home_url(), PHP_URL_PATH ) );
	if ( untrailingslashit( $path ) === $home ) {
		return ! $adds_home_slash && trailingslashit( $path ) !== $path;
	}
	return ! preg_match( '/\.[a-z0-9]{1,5}\z/i', $path ) && user_trailingslashit( $path ) !== $path;
}

/** How a page address is matched, for a result that may be missing some or all of that page's numbers. */
function cowboy_mcp_sitekit_exact_note( string $matched, array $a ): string {
	return "{$matched} exactly, trailing slash included" . ( isset( $a['post_id'] ) ? '.' : '; post_id gives the published address of a post or page.' );
}

/** Rows of an answer that couldn't be read: all of them, or $skipped out of $found. */
function cowboy_mcp_sitekit_unread_note( string $source, int $skipped, int $found ): string {
	if ( $skipped === $found ) {
		return "{$source} returned {$found} rows that could not be read.";
	}
	return $skipped . ( 1 === $skipped ? ' row' : ' rows' ) . ' could not be read and ' . ( 1 === $skipped ? 'is' : 'are' ) . ' left out.';
}

/** PRE_DISPATCH for wp_sitekit_search_performance; the handler runs it again. */
function cowboy_mcp_sitekit_check_search( array $args ): array|WP_Error {
	$args = cowboy_mcp_sitekit_check_range( $args );
	$args = is_wp_error( $args ) ? $args : cowboy_mcp_sitekit_check_page( $args );
	if ( is_wp_error( $args ) ) {
		return $args;
	}

	$allowed    = 'Allowed: ' . implode( ', ', COWBOY_MCP_SITEKIT_SEARCH_DIMENSIONS ) . '.';
	$dimensions = (array) ( $args['dimensions'] ?? [] );
	foreach ( $dimensions as $dimension ) {
		if ( ! in_array( $dimension, COWBOY_MCP_SITEKIT_SEARCH_DIMENSIONS, true ) ) {
			return new WP_Error( 'invalid_params', "Unknown dimension. {$allowed}" );
		}
	}
	$args['dimensions'] = $dimensions ? array_values( array_unique( $dimensions ) ) : [ 'query' ];

	$args['sort_by'] ??= 'clicks';
	if ( ! in_array( $args['sort_by'], COWBOY_MCP_SITEKIT_SEARCH_SORT, true ) ) {
		return new WP_Error( 'invalid_params', 'Unknown sort_by. Allowed: ' . implode( ', ', COWBOY_MCP_SITEKIT_SEARCH_SORT ) . '.' );
	}
	if ( 'date' === $args['sort_by'] && ! in_array( 'date', $args['dimensions'], true ) ) {
		return new WP_Error( 'invalid_params', 'sort_by "date" needs rows by date. Add "date" to dimensions.' );
	}

	$args['limit'] = cowboy_mcp_sitekit_check_limit( $args, COWBOY_MCP_SITEKIT_SEARCH_ROWS );
	if ( is_wp_error( $args['limit'] ) ) {
		return $args['limit'];
	}

	$floor = filter_var( $args['min_impressions'] ?? 0, FILTER_VALIDATE_INT, [ 'options' => [ 'min_range' => 0 ] ] );
	if ( false === $floor ) {
		return new WP_Error( 'invalid_params', 'min_impressions must be a whole number, 0 or more.' );
	}
	$args['min_impressions'] = $floor;
	return $args;
}

/**
 * Search Console clicks, impressions, CTR and position. Site Kit is asked for every row it gives, then
 * the floor, the sort and the limit are applied here: a small limit passed on would keep the rows with
 * the most clicks, and lose the ones seen often and clicked rarely.
 *
 * @param array $a Arguments as cowboy_mcp_sitekit_check_search() returns them.
 */
function cowboy_mcp_sitekit_search( array $a ): array|WP_Error {
	$params = [
		'startDate'  => $a['_start'],
		'endDate'    => $a['_end'],
		'dimensions' => $a['dimensions'],
		'limit'      => COWBOY_MCP_SITEKIT_SEARCH_ROWS,
	];
	if ( isset( $a['_url'] ) ) {
		$params['url'] = $a['_url'];
	}
	$data = cowboy_mcp_sitekit_get( 'search-console', 'searchanalytics', $params );
	if ( is_wp_error( $data ) ) {
		return $data;
	}

	$rows = [];
	foreach ( $data as $found ) {
		$keys = (array) ( $found['keys'] ?? [] );
		if ( count( $keys ) !== count( $a['dimensions'] ) ) {
			continue; // Not a row of this report.
		}
		$rows[] = cowboy_mcp_sitekit_mask( array_combine( $a['dimensions'], $keys ) ) + [
			'clicks'      => (int) ( $found['clicks'] ?? 0 ),
			'impressions' => (int) ( $found['impressions'] ?? 0 ),
			'ctr'         => round( (float) ( $found['ctr'] ?? 0 ), 4 ),
			// By date, Google also lists the days without impressions, with position 0: not a place in the results.
			'position'    => empty( $found['impressions'] ) ? null : round( (float) ( $found['position'] ?? 0 ), 1 ),
		];
	}
	$scanned = count( $data );
	$usable  = count( $rows );
	// Rows that are all days without impressions are no data either.
	$no_data = $scanned === $usable && ! array_filter( array_column( $rows, 'impressions' ) );
	// Taken before the floor and the limit: how far Google's list got, when it is by date.
	$reached = in_array( 'date', $a['dimensions'], true ) && $rows ? max( array_column( $rows, 'date' ) ) : null;
	$rows    = array_values( array_filter( $rows, static fn( array $row ): bool => $row['impressions'] >= $a['min_impressions'] ) );
	// Highest first, except position (1 is the top of the results, none comes last) and date (oldest first).
	// Ties keep Google's order.
	$column    = $a['sort_by'];
	$direction = in_array( $column, [ 'position', 'date' ], true ) ? 1 : -1;
	usort( $rows, static fn( array $x, array $y ): int => [ null === $x[ $column ], $direction * ( $x[ $column ] <=> $y[ $column ] ) ] <=> [ null === $y[ $column ], 0 ] );
	$limited   = count( $rows ) > $a['limit'];
	$truncated = $limited || $scanned >= COWBOY_MCP_SITEKIT_SEARCH_ROWS;
	$rows      = array_slice( $rows, 0, $a['limit'] );

	$result = [
		'start_date' => $a['_start'],
		'end_date'   => $a['_end'],
		'dimensions' => $a['dimensions'],
	];
	if ( isset( $a['_url'] ) ) {
		$result['url'] = $a['_url'];
	}
	$result += [
		'rows'         => $rows,
		'row_count'    => count( $rows ),
		'scanned_rows' => $scanned,
		'truncated'    => $truncated,
	];
	$notes = [];
	$full  = $scanned >= COWBOY_MCP_SITEKIT_SEARCH_ROWS;
	if ( null !== $reached && $full ) {
		$notes[] = 'Google returned its maximum of ' . number_format( COWBOY_MCP_SITEKIT_SEARCH_ROWS ) . " rows, listed by date from the oldest, so what it sent reaches only up to {$reached}, and that day may be cut short. Use a shorter range or fewer dimensions to cover the rest.";
	} elseif ( $full && ( 'clicks' !== $column || $a['min_impressions'] > 0 ) ) {
		$narrow  = isset( $a['_url'] ) ? 'Use' : 'Name one page or use';
		$notes[] = 'Google returned only its top ' . number_format( COWBOY_MCP_SITEKIT_SEARCH_ROWS ) . " rows by clicks, and sorting and min_impressions were applied to those: rows with fewer clicks are missing, however often they were seen. {$narrow} a shorter range to see more of them.";
	}
	if ( $limited && 'date' === $column && $rows ) {
		$partial = [ 'date' ] === $a['dimensions'] ? '' : ', and that day may be cut short';
		$notes[] = 'Rows are listed by date from the oldest and reach only up to ' . $rows[ count( $rows ) - 1 ]['date'] . "{$partial}. Use a shorter range, a higher limit or fewer dimensions to cover the rest.";
	}
	if ( $scanned > $usable ) {
		$notes[] = cowboy_mcp_sitekit_unread_note( 'Search Console', $scanned - $usable, $scanned );
	}
	if ( $no_data ) {
		$notes[] = 'No Search Console data for these dates and filters. Google keeps 16 months, and the last two or three days may be incomplete, so try a longer or more recent range.';
	} elseif ( ! $rows && $usable ) {
		$notes[] = "No row reached min_impressions ({$a['min_impressions']}). Lower it to see the {$usable} rows Search Console returned.";
	}
	if ( isset( $a['_url'] ) ) {
		if ( $no_data || cowboy_mcp_sitekit_other_slash( $a ) ) {
			$notes[] = cowboy_mcp_sitekit_exact_note( 'Search Console matches the page address', $a );
		}
		// Site Kit lowercases the filter (Core/Util/Google_URL_Normalizer). Percent-escapes are decoded
		// after that, so their capitals don't matter.
		$address = wp_parse_url( $a['_url'], PHP_URL_PATH ) . '?' . wp_parse_url( $a['_url'], PHP_URL_QUERY );
		if ( preg_match( '/[A-Z]/', (string) preg_replace( '/%[0-9A-Fa-f]{2}/', '', $address ) ) ) {
			if ( $no_data ) {
				$notes[] = 'Site Kit looks pages up in lowercase, so an address with capital letters can come back empty even when it has data. To find it, leave out url/post_id and add "page" to dimensions.';
			} elseif ( $rows ) {
				$notes[] = 'Site Kit looks pages up in lowercase, so these numbers are for the lowercase spelling of this address. If that is another page, leave out url/post_id and add "page" to dimensions.';
			}
		}
	}
	if ( $notes ) {
		$result['note'] = implode( ' ', $notes );
	}
	return $result;
}

/** PRE_DISPATCH for wp_sitekit_analytics_report; the handler runs it again. */
function cowboy_mcp_sitekit_check_report( array $args ): array|WP_Error {
	$args = cowboy_mcp_sitekit_check_range( $args );
	$args = is_wp_error( $args ) ? $args : cowboy_mcp_sitekit_check_page( $args );
	if ( is_wp_error( $args ) ) {
		return $args;
	}
	$given             = $args['_url'] ?? '';
	$plain             = cowboy_mcp_sitekit_without_campaign( $given );
	$args['_campaign'] = $plain !== $given;
	if ( $args['_campaign'] ) {
		$args['_url'] = $plain;
	}

	$lists = [
		'metrics'    => [ 'metric', COWBOY_MCP_SITEKIT_METRICS, 10 ],
		'dimensions' => [ 'dimension', COWBOY_MCP_SITEKIT_DIMENSIONS, 4 ],
	];
	foreach ( $lists as $key => [ $one, $allowed, $most ] ) {
		$names = (array) ( $args[ $key ] ?? [] );
		foreach ( $names as $name ) {
			if ( ! in_array( $name, $allowed, true ) ) {
				return new WP_Error( 'invalid_params', "Unknown {$one}. Allowed: " . implode( ', ', $allowed ) . '.' );
			}
		}
		$args[ $key ] = array_values( array_unique( $names ) );
		if ( count( $args[ $key ] ) > $most ) {
			return new WP_Error( 'invalid_params', "A report takes {$most} {$key} at most." );
		}
	}
	$args['metrics'] = $args['metrics'] ?: [ 'screenPageViews', 'sessions', 'totalUsers' ];

	// Without an order the top rows come first; a report of days only reads as a timeline.
	$args['order_by'] ??= [ 'date' ] === $args['dimensions'] ? 'date' : $args['metrics'][0];
	$requested          = array_merge( $args['metrics'], $args['dimensions'] );
	if ( ! in_array( $args['order_by'], $requested, true ) ) {
		return new WP_Error( 'invalid_params', 'order_by must be one of the requested metrics or dimensions: ' . implode( ', ', $requested ) . '.' );
	}

	$args['limit'] = cowboy_mcp_sitekit_check_limit( $args, COWBOY_MCP_SITEKIT_REPORT_ROWS );
	if ( is_wp_error( $args['limit'] ) ) {
		return $args['limit'];
	}
	return $args;
}

/**
 * An address without the campaign parameters Google Analytics leaves out of page addresses, the query
 * string included (support.google.com/analytics/answer/10917952): with them, nothing would match.
 */
function cowboy_mcp_sitekit_without_campaign( string $url ): string {
	[ $page, $query ] = explode( '?', $url, 2 ) + [ 1 => '' ];
	$campaign         = '/\Autm_(?:id|source|medium|campaign|term|content|source_platform|creative_format|marketing_tactic)(?:=|\z)/';
	$kept             = preg_grep( $campaign, explode( '&', $query ), PREG_GREP_INVERT );
	return implode( '&', $kept ) === $query ? $url : $page . ( $kept ? '?' . implode( '&', $kept ) : '' );
}

/**
 * The GA4 filter for one page. Cowboy builds it itself instead of passing Site Kit's `url`: that one takes
 * the site address off and matches the rest against pagePath, so in a subfolder install the folder is
 * missing, and an address with a query never matches.
 *
 * Analytics keeps an address in its readable form ("/тест/", not "/%D1%82…/"; seen live 2026-12-27). Where
 * the two differ, both are asked for, because Google doesn't document what it decodes.
 *
 * @param string $url A page of this site, as cowboy_mcp_sitekit_check_page() returns it.
 */
function cowboy_mcp_sitekit_page_filter( string $url ): array {
	$parts = wp_parse_url( $url );
	$path  = $parts['path'] ?? '/';
	$field = 'pagePath';
	// The home page of a subfolder install is visited as "/folder/".
	$home = (string) wp_parse_url( home_url(), PHP_URL_PATH );
	if ( untrailingslashit( $home ) === $path ) {
		$path = trailingslashit( $path );
	}
	if ( isset( $parts['query'] ) ) {
		$path .= '?' . $parts['query'];
		$field = 'pagePathPlusQueryString';
	}
	// As a browser sends it: anything but printable ASCII percent-encoded.
	$encoded  = (string) preg_replace_callback( '/[^\x21-\x7E]+/', static fn( array $m ): string => rawurlencode( $m[0] ), $path );
	$readable = rawurldecode( $path );
	$is_utf8  = 1 === preg_match( '//u', $readable );
	return [ $field => $is_utf8 && $readable !== $encoded ? [ $readable, $encoded ] : $encoded ];
}

/** One report row keyed by dimension and metric names; null when it isn't a row of this report. */
function cowboy_mcp_sitekit_report_row( array $found, array $dimensions, array $metrics ): ?array {
	$keys   = array_column( (array) ( $found['dimensionValues'] ?? [] ), 'value' );
	$values = array_column( (array) ( $found['metricValues'] ?? [] ), 'value' );
	if ( count( $keys ) !== count( $dimensions ) || count( $values ) !== count( $metrics ) || array_filter( $values, 'is_numeric' ) !== $values ) {
		return null;
	}
	$row = cowboy_mcp_sitekit_mask( array_combine( $dimensions, array_map( 'strval', $keys ) ) );
	if ( isset( $row['date'] ) ) {
		$row['date'] = (string) preg_replace( '/\A(\d{4})(\d{2})(\d{2})\z/', '$1-$2-$3', $row['date'] );
	}
	foreach ( $values as $i => $value ) {
		$number                = $value + 0; // Google sends numbers as strings.
		$row[ $metrics[ $i ] ] = is_float( $number ) ? round( $number, 4 ) : $number;
	}
	return $row;
}

/**
 * A GA4 report through Site Kit.
 *
 * A report by date alone is special: Site Kit (Modules/Analytics_4/Report/Response.php) adds a zero row for
 * every day Google left out and then returns the days in date order, whatever order and limit were asked.
 * A day cut off by the limit would come back as zero, so all days are asked for, and order and limit are
 * applied here.
 *
 * @param array $a Arguments as cowboy_mcp_sitekit_check_report() returns them.
 */
function cowboy_mcp_sitekit_report( array $a ): array|WP_Error {
	$by_day = [ 'date' ] === $a['dimensions'];
	$order  = $a['order_by'];
	// A metric sorts highest first, a dimension ascending.
	$is_metric = in_array( $order, $a['metrics'], true );

	$params = [
		'startDate' => $a['_start'],
		'endDate'   => $a['_end'],
		'metrics'   => $a['metrics'],
		'limit'     => $by_day ? COWBOY_MCP_SITEKIT_REPORT_ROWS : $a['limit'],
	];
	if ( $a['dimensions'] ) {
		$params['dimensions'] = $a['dimensions'];
	}
	if ( ! $by_day ) {
		$params['orderby'] = [
			( $is_metric ? [ 'metric' => [ 'metricName' => $order ] ] : [ 'dimension' => [ 'dimensionName' => $order ] ] )
				+ [ 'desc' => $is_metric ],
		];
	}
	if ( isset( $a['_url'] ) ) {
		$params['dimensionFilters'] = cowboy_mcp_sitekit_page_filter( $a['_url'] );
	}
	$data = cowboy_mcp_sitekit_get( 'analytics-4', 'report', $params );
	if ( is_wp_error( $data ) ) {
		return $data;
	}

	// A report has rows only under metric headers. Without them, these are the days Site Kit filled in for an
	// empty answer, with no numbers in them.
	if ( empty( $data['metricHeaders'] ) ) {
		unset( $data['rows'], $data['rowCount'] );
	}
	$found = (array) ( $data['rows'] ?? [] );
	$rows  = [];
	foreach ( $found as $one ) {
		$row = cowboy_mcp_sitekit_report_row( (array) $one, $a['dimensions'], $a['metrics'] );
		if ( null !== $row ) {
			$rows[] = $row;
		}
	}
	// Google's count of all rows, which may be more than it was asked to send.
	$total = max( count( $found ), (int) ( $data['rowCount'] ?? 0 ) );
	$parsed = count( $rows );
	// Asked before anything is cut. Days Site Kit filled in are all zeros, like days without visitors. Rows
	// by another dimension show that Google has data, so zeros in them are real.
	$zeros = ( $by_day || ! $a['dimensions'] ) && $rows && $total <= count( $found )
		&& ! array_filter( $rows, static fn( array $row ): bool => (bool) array_filter( array_intersect_key( $row, array_flip( $a['metrics'] ) ) ) );
	if ( $by_day ) {
		$direction = $is_metric ? -1 : 1;
		usort( $rows, static fn( array $x, array $y ): int => $direction * ( $x[ $order ] <=> $y[ $order ] ) );
		$rows = array_slice( $rows, 0, $a['limit'] );
	}
	// Without a row count from Google, a full answer may have been cut.
	$truncated = isset( $data['rowCount'] ) ? $total > count( $rows ) : count( $found ) >= $a['limit'];

	$result = [
		'start_date' => $a['_start'],
		'end_date'   => $a['_end'],
		'metrics'    => $a['metrics'],
		'dimensions' => $a['dimensions'],
		'order_by'   => $order,
	];
	if ( isset( $a['_url'] ) ) {
		$result['url'] = $a['_url'];
	}
	$currency = $data['metadata']['currencyCode'] ?? null;
	if ( $currency && in_array( 'totalAdRevenue', $a['metrics'], true ) ) {
		$result['currency'] = (string) $currency;
	}
	$result += [
		'rows'       => $rows,
		'row_count'  => count( $rows ),
		'total_rows' => $total,
		'truncated'  => $truncated,
	];
	$notes = cowboy_mcp_sitekit_report_notes( $a, $result, count( $found ), count( $found ) - $parsed, $zeros, (array) ( $data['metadata'] ?? [] ) );
	if ( $notes ) {
		$result['note'] = implode( ' ', $notes );
	}
	return $result;
}

/**
 * What a reader of a GA4 report has to know so as not to take it for something it isn't.
 *
 * @param int  $found   Rows in Google's answer.
 * @param int  $skipped How many of them could not be read.
 * @param bool $zeros   Whether every number in the whole report is zero.
 */
function cowboy_mcp_sitekit_report_notes( array $a, array $result, int $found, int $skipped, bool $zeros, array $metadata ): array {
	$notes = [];
	$rows  = $result['rows'];
	if ( $result['truncated'] && $rows && 'date' === $a['order_by'] ) {
		$reached = $rows[ count( $rows ) - 1 ]['date'];
		$partial = [ 'date' ] === $a['dimensions'] ? '' : ', and that day may be cut short';
		$higher  = $a['limit'] < COWBOY_MCP_SITEKIT_REPORT_ROWS ? ', a higher limit' : '';
		$notes[] = "Rows are listed by date from the oldest and reach only up to {$reached}{$partial}. Use a shorter range{$higher} or fewer dimensions to cover the rest.";
	}

	if ( $skipped ) {
		$notes[] = cowboy_mcp_sitekit_unread_note( 'Site Kit', $skipped, $found );
	}
	if ( ! $found ) {
		$notes[] = 'No Google Analytics data for these dates and filters. The last two days may be incomplete, and Analytics has nothing from before the property was set up.';
	} elseif ( $zeros ) {
		$notes[] = ( [ 'date' ] === $a['dimensions'] ? 'Every day is zero. Site Kit fills in days Google sent nothing for, so this' : 'Every number is zero, which' ) . ' may also mean there is no data for these dates and filters.';
	}
	if ( isset( $a['_url'] ) ) {
		if ( ! $found || $zeros || cowboy_mcp_sitekit_other_slash( $a, true ) ) {
			$notes[] = cowboy_mcp_sitekit_exact_note( 'Google Analytics matches the page path', $a );
		}
		if ( ! empty( $a['_campaign'] ) ) {
			$notes[] = 'Google Analytics leaves campaign parameters (utm_…) out of page addresses, so visits to the page from every source are counted. To see one campaign, add the dimensions sessionSource and sessionCampaignName.';
		}
		if ( null !== wp_parse_url( $a['_url'], PHP_URL_QUERY ) ) {
			$notes[] = 'Only visits to exactly this address are counted: visits with extra parameters, such as fbclid, are not.';
		}
	}

	if ( ! empty( $metadata['subjectToThresholding'] ) ) {
		$notes[] = 'Google may have left out rows with few users to protect their privacy, so rows can add up to less than the real total.';
	}
	if ( ! empty( $metadata['dataLossFromOtherRow'] ) ) {
		$notes[] = 'Google had too many distinct values and gathered the smaller ones into a row named "(other)".';
	}
	if ( ! empty( $metadata['samplingMetadatas'] ) ) {
		$notes[] = 'Google based these numbers on a sample of the data, so they are estimates.';
	}
	return $notes;
}

/** PRE_DISPATCH for wp_sitekit_pagespeed; the handler runs it again. */
function cowboy_mcp_sitekit_check_pagespeed( array $args ): array|WP_Error {
	$args = cowboy_mcp_sitekit_check_page( $args );
	if ( is_wp_error( $args ) ) {
		return $args;
	}
	$args['_url']     ??= home_url( '/' );
	$args['strategy'] ??= 'mobile';
	if ( ! in_array( $args['strategy'], COWBOY_MCP_SITEKIT_STRATEGIES, true ) ) {
		return new WP_Error( 'invalid_params', 'Unknown strategy. Allowed: ' . implode( ', ', COWBOY_MCP_SITEKIT_STRATEGIES ) . '.' );
	}
	return $args;
}

/**
 * Real-visitor (Chrome UX Report) numbers from a PageSpeed `loadingExperience`, or null without any. Google
 * answers for the whole site when it has too little for the page: `of` says which. Its CLS percentile is
 * the score times 100.
 */
function cowboy_mcp_sitekit_field_data( array $experience ): ?array {
	$field = [];
	foreach ( [ 'lcp' => 'LARGEST_CONTENTFUL_PAINT_MS', 'inp' => 'INTERACTION_TO_NEXT_PAINT', 'cls' => 'CUMULATIVE_LAYOUT_SHIFT_SCORE' ] as $key => $name ) {
		$metric = (array) ( $experience['metrics'][ $name ] ?? [] );
		if ( ! $metric ) {
			continue;
		}
		$value = $metric['percentile'] ?? null;
		if ( is_numeric( $value ) ) {
			$value = 'cls' === $key ? round( $value / 100, 2 ) : (int) $value;
		} else {
			$value = null;
		}
		$field[ $key ] = [ 'value' => $value, 'category' => (string) ( $metric['category'] ?? '' ) ];
	}
	// `origin_fallback` in Google's answer; Site Kit's Google client hands it on as `originFallback`.
	$site = ! empty( $experience['originFallback'] ) || ! empty( $experience['origin_fallback'] );
	return $field ? [ 'of' => $site ? 'site' : 'page' ] + $field : null;
}

/**
 * The failed audits that come with a saving, largest first. Lighthouse 13's "insight" audits give the time
 * per metric (`metricSavings`) and the bytes in `details.debugData`; older "opportunity" audits give
 * `details.overallSavingsMs` and `overallSavingsBytes`.
 */
function cowboy_mcp_sitekit_opportunities( array $lighthouse ): array {
	$found = [];
	foreach ( (array) ( $lighthouse['categories']['performance']['auditRefs'] ?? [] ) as $ref ) {
		$id    = (string) ( $ref['id'] ?? '' );
		$audit = (array) ( $lighthouse['audits'][ $id ] ?? [] );
		$score = $audit['score'] ?? null;
		if ( ! is_numeric( $score ) || $score >= 0.9 ) { // 0.9 and up passes; no score is informative only.
			continue;
		}
		$details = (array) ( $audit['details'] ?? [] );
		$ms      = (float) ( $details['overallSavingsMs'] ?? 0 );
		if ( $ms <= 0 ) {
			// CLS is not a time. Site Kit's Google client renames the keys (`cLS`, `lCP`), so case is ignored.
			$times = array_diff_key( array_change_key_case( (array) ( $audit['metricSavings'] ?? [] ), CASE_UPPER ), [ 'CLS' => 0 ] );
			$ms    = $times ? (float) max( $times ) : 0;
		}
		$savings = array_filter( [
			'savings_ms'    => (int) round( $ms ),
			'savings_bytes' => (int) round( (float) ( $details['overallSavingsBytes'] ?? $details['debugData']['wastedBytes'] ?? 0 ) ),
		], static fn( int $saving ): bool => $saving > 0 );
		if ( $savings ) {
			$found[] = [ 'id' => $id, 'title' => (string) ( $audit['title'] ?? $id ) ] + $savings;
		}
	}
	usort( $found, static fn( array $x, array $y ): int => [ $y['savings_ms'] ?? 0, $y['savings_bytes'] ?? 0 ] <=> [ $x['savings_ms'] ?? 0, $x['savings_bytes'] ?? 0 ] );
	return array_slice( $found, 0, 10 );
}

/**
 * A PageSpeed Insights answer cut down to what can be acted on. Lab times are milliseconds and CLS a score;
 * a metric Lighthouse could not measure is null. Callers check cowboy_mcp_sitekit_pagespeed_failure() first.
 *
 * @return array{score: int, field: ?array, lab: array, opportunities: array}
 */
function cowboy_mcp_sitekit_trim_pagespeed( array $raw ): array {
	$lighthouse = (array) ( $raw['lighthouseResult'] ?? [] );
	$lab        = [];
	foreach ( [ 'fcp' => 'first-contentful-paint', 'lcp' => 'largest-contentful-paint', 'tbt' => 'total-blocking-time', 'cls' => 'cumulative-layout-shift', 'speed_index' => 'speed-index' ] as $key => $id ) {
		$value = $lighthouse['audits'][ $id ]['numericValue'] ?? null;
		if ( is_numeric( $value ) ) {
			$lab[ $key ] = 'cls' === $key ? round( (float) $value, 3 ) : (int) round( (float) $value );
		} else {
			$lab[ $key ] = null;
		}
	}
	return [
		'score'         => (int) round( 100 * (float) ( $lighthouse['categories']['performance']['score'] ?? 0 ) ),
		'field'         => cowboy_mcp_sitekit_field_data( (array) ( $raw['loadingExperience'] ?? [] ) ),
		'lab'           => $lab,
		'opportunities' => cowboy_mcp_sitekit_opportunities( $lighthouse ),
	];
}

/** Why a Lighthouse run gave no usable result; null when it did. A failed run has no score, which is not 0. */
function cowboy_mcp_sitekit_pagespeed_failure( array $lighthouse ): ?string {
	$code = (string) ( $lighthouse['runtimeError']['code'] ?? '' );
	if ( '' !== $code && 'NO_ERROR' !== $code ) {
		return (string) ( $lighthouse['runtimeError']['message'] ?? $code );
	}
	if ( is_numeric( $lighthouse['categories']['performance']['score'] ?? null ) ) {
		return null;
	}
	// The failed audit's own error says why, a performance one before any other; a run warning is the last resort.
	// Site Kit's model objects give every audit an `errorMessage`, null when it had none.
	$audits      = (array) ( $lighthouse['audits'] ?? [] );
	$ids         = array_filter( array_column( (array) ( $lighthouse['categories']['performance']['auditRefs'] ?? [] ), 'id' ), 'is_string' );
	$performance = array_intersect_key( $audits, array_flip( $ids ) );
	$reasons     = array_merge( array_column( array_merge( $performance, $audits ), 'errorMessage' ), (array) ( $lighthouse['runWarnings'] ?? [] ) );
	$reasons     = array_filter( $reasons, static fn( mixed $reason ): bool => is_string( $reason ) && '' !== trim( $reason ) );
	return (string) ( reset( $reasons ) ?: 'Google sent no performance score' );
}

/**
 * What to add to a failed run's message when Google may simply not have been able to open the page.
 *
 * @param string $code Lighthouse's error code, when the answer carries one; the message may not name it.
 */
function cowboy_mcp_sitekit_reach_hint( string $message, string $code = '' ): string {
	$said = "{$code} {$message}";
	if ( preg_match( '/NO_FCP|NO_LCP|NOT_HTML/', $said ) ) {
		return ''; // Google opened the page; the trouble is what it found there.
	}
	$local = Cowboy_MCP_Security::host_looks_local( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
	if ( ! $local && ! preg_match( '/DNS_FAILURE|(?:FAILED|ERRORED)_DOCUMENT_REQUEST/', $said ) ) {
		return '';
	}
	return ( $local ? "This site's address looks local. " : '' ) . 'Google has to reach the page from outside, so a local, private or password-protected page cannot be tested.';
}

/** Whether two addresses are one page: encoding, a trailing slash and a fragment aside. */
function cowboy_mcp_sitekit_same_page( string $one, string $other ): bool {
	$plain = static fn( string $url ): string => untrailingslashit( rawurldecode( (string) preg_replace( '/#.*/s', '', $url ) ) );
	return $plain( $one ) === $plain( $other );
}

/**
 * One PageSpeed Insights run through Site Kit. A run usually takes 10 to 30 seconds. Site Kit sets no time
 * limit on its request to Google and retries a server error up to three times, so only the web server's or
 * the MCP client's own limit ends a slow one.
 *
 * @param array $a Arguments as cowboy_mcp_sitekit_check_pagespeed() returns them.
 */
function cowboy_mcp_sitekit_pagespeed( array $a ): array|WP_Error {
	$data = cowboy_mcp_sitekit_get( 'pagespeed-insights', 'pagespeed', [ 'url' => $a['_url'], 'strategy' => $a['strategy'] ] );
	if ( is_wp_error( $data ) ) {
		$message = $data->get_error_message();
		// A message naming Site Kit is about access or setup: Google never tried to open the page.
		$hint = str_contains( $message, 'Site Kit' ) ? '' : cowboy_mcp_sitekit_reach_hint( $message );
		return new WP_Error( 'sitekit_error', trim( "{$message} {$hint}" ) );
	}
	$lighthouse = (array) ( $data['lighthouseResult'] ?? [] );
	$failure    = cowboy_mcp_sitekit_pagespeed_failure( $lighthouse );
	if ( null !== $failure ) {
		return new WP_Error( 'sitekit_error', trim( 'PageSpeed Insights could not test this page: ' . cowboy_mcp_sitekit_clean_message( $failure ) . ' ' . cowboy_mcp_sitekit_reach_hint( $failure, (string) ( $lighthouse['runtimeError']['code'] ?? '' ) ) ) );
	}

	$result = [ 'url' => $a['_url'], 'strategy' => $a['strategy'] ] + cowboy_mcp_sitekit_trim_pagespeed( $data );
	$notes  = [];
	$tested = (string) ( $lighthouse['finalDisplayedUrl'] ?? $lighthouse['finalUrl'] ?? '' );
	if ( '' !== $tested && ! cowboy_mcp_sitekit_same_page( $tested, $a['_url'] ) ) {
		$result['tested_url'] = Cowboy_MCP_Privacy::enabled() ? Cowboy_MCP_Privacy::mask_url_text( $tested ) : $tested;
		$notes[]              = 'Google ended up on another address, for example after a redirect: these numbers are for tested_url, not for url.';
	}
	$warnings = array_filter( (array) ( $lighthouse['runWarnings'] ?? [] ), 'is_string' );
	if ( $warnings ) {
		$result['warnings'] = array_map( 'cowboy_mcp_sitekit_clean_message', array_slice( array_values( $warnings ), 0, 3 ) );
	}
	if ( null === $result['field'] ) {
		$notes[] = 'Google has no real-visitor data for this page or site, so there are only lab numbers, from one simulated visit.';
	} elseif ( 'site' === $result['field']['of'] ) {
		$notes[] = 'Google has too little real-visitor data for this page, so the field numbers are for the whole site.';
	}
	if ( $notes ) {
		$result['note'] = implode( ' ', $notes );
	}
	return $result;
}
