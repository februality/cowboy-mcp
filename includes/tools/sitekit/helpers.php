<?php
defined( 'ABSPATH' ) || exit;

/** The only module data Cowboy reads: module slug => datapoint. Always GET; Site Kit's POST side is never called. */
const COWBOY_MCP_SITEKIT_DATA = [ 'search-console' => 'searchanalytics', 'analytics-4' => 'report', 'pagespeed-insights' => 'pagespeed' ];

/** The status routes Cowboy reads. */
const COWBOY_MCP_SITEKIT_STATUS_ROUTES = [ 'core/site/data/connection', 'core/user/data/authentication', 'core/modules/data/list' ];

/** Module names as Google writes them. */
const COWBOY_MCP_SITEKIT_NAMES = [ 'search-console' => 'Search Console', 'analytics-4' => 'Google Analytics', 'pagespeed-insights' => 'PageSpeed Insights' ];

/**
 * Site Kit's answer when there is no usable Google credential (Core/Authentication/Exception/
 * Insufficient_Scopes_Exception.php): an admin who never connected has no granted scopes, so the same
 * code also covers a connected user who left out a permission. Confirmed on 1.194.0.
 */
const COWBOY_MCP_SITEKIT_NO_CREDENTIAL = 'missing_required_scopes';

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
	return $response->is_error() ? cowboy_mcp_sitekit_error( $response, $module ) : cowboy_mcp_sitekit_data( $response );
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
function cowboy_mcp_sitekit_error( WP_Error|WP_REST_Response $e, string $module ): WP_Error {
	$error   = $e instanceof WP_REST_Response ? ( $e->as_error() ?? new WP_Error() ) : $e;
	$code    = (string) $error->get_error_code();
	$message = $error->get_error_message();
	$data    = (array) $error->get_error_data();
	$status  = (int) ( $data['status'] ?? 0 );
	$name    = COWBOY_MCP_SITEKIT_NAMES[ $module ] ?? 'This module';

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
