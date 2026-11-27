<?php
/**
 * Connection Doctor - self-test engine diagnosing MCP connection failures.
 *
 * Shared by three surfaces: admin AJAX (Connections tab), WP-CLI, and the
 * wp_connection_doctor MCP tool. See docs spec 2026-07-18-connection-doctor.
 */

defined( 'ABSPATH' ) || exit;

class Cowboy_MCP_Doctor {

	public static function init(): void {
		add_action( 'wp_ajax_cowboy_mcp_doctor', [ __CLASS__, 'ajax_run' ] );
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'cowboy-mcp doctor', [ __CLASS__, 'cli_run' ] );
		}
	}

	/** Self-check marker on every loopback of the current run (see run_checks()). */
	private static ?string $marker = null;

	/**
	 * Run the full check suite.
	 *
	 * @param array $opts { skip_auth_roundtrip?: bool, store?: bool }  The MCP tool sets
	 *              skip_auth_roundtrip (reaching the tool proves the authed path). `store`
	 *              (admin AJAX and WP-CLI only) lets the sign-in self-check save its result
	 *              and switch the sign-in address; without it the run never writes that decision.
	 */
	public static function run_checks( array $opts = [] ): array {
		$checks      = [];
		$env_headers = [];

		// The loopbacks below POST the endpoint without credentials and fetch the root discovery
		// documents: marked, they count neither as real app traffic nor as an abandoned sign-in.
		$marker       = class_exists( 'Cowboy_MCP_OAuth_Address' ) ? Cowboy_MCP_OAuth_Address::mint_marker( 10 * MINUTE_IN_SECONDS ) : null;
		self::$marker = $marker;
		try {
			// Group 1: config checks
			try {
				foreach ( self::config_checks() as $c ) {
					$checks[] = $c;
				}
			} catch ( Throwable $e ) {
				$checks[] = self::result( 'engine_error', 'Doctor internal error', 'error', $e->getMessage() );
			}

			// Group 2: loopback checks
			try {
				$lb          = self::loopback_checks( $opts );
				$env_headers = $lb['env_headers'];
				foreach ( $lb['checks'] as $c ) {
					$checks[] = $c;
				}
			} catch ( Throwable $e ) {
				$checks[] = self::result( 'engine_error', 'Doctor internal error', 'error', $e->getMessage() );
			}
		} finally {
			self::$marker = null;
			if ( null !== $marker ) {
				Cowboy_MCP_OAuth_Address::drop_marker( $marker );
			}
		}

		$counts = [ 'pass' => 0, 'warn' => 0, 'fail' => 0, 'skip' => 0, 'error' => 0, 'info' => 0 ];
		foreach ( $checks as $c ) {
			++$counts[ $c['status'] ];
		}
		$summary = $counts['fail'] > 0 || $counts['error'] > 0 ? 'fail' : ( $counts['warn'] > 0 ? 'warn' : 'pass' );

		Cowboy_MCP_Audit_Log::log( 'doctor_run', [ 'summary' => $summary, 'counts' => $counts ] );

		return [
			'summary'     => $summary,
			'counts'      => $counts,
			'checks'      => $checks,
			'environment' => self::environment( $env_headers ),
		];
	}

	/** Build one normalized check row. */
	private static function result( string $id, string $label, string $status, string $detail, array $evidence = [], ?string $fingerprint = null, ?string $fix = null ): array {
		return compact( 'id', 'label', 'status', 'detail', 'evidence', 'fingerprint', 'fix' );
	}

	/** Group 1: configuration checks - no HTTP requests. */
	private static function config_checks(): array {
		$out      = [];
		$settings = Cowboy_MCP_Tools::get_settings();
		$oauth_on = ! empty( $settings['oauth_enabled'] );
		$host     = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$is_https = 'https' === wp_parse_url( home_url(), PHP_URL_SCHEME );

		// server_enabled
		$on    = ! empty( $settings['enabled'] );
		$out[] = self::result(
			'server_enabled',
			'MCP server enabled',
			$on ? 'pass' : 'fail',
			$on ? 'The MCP server is turned on.' : 'The MCP server is disabled - all requests are rejected.',
			[],
			null,
			$on ? null : 'Enable the server under Settings > Cowboy MCP > Settings.'
		);

		// Local-dev awareness reframes the https/public_hostname checks below.
		// ADVISORY ONLY (display copy + statuses) — never gates any behavior.
		$local = self::hostname_is_local( $host );

		// https
		if ( $is_https ) {
			$out[] = self::result( 'https', 'Site uses HTTPS', 'pass', 'Site address uses https.', [ 'home_url: ' . home_url() ] );
		} elseif ( $local ) {
			// Plain http on a local dev site is normal: loopback OAuth and API keys
			// work without TLS for terminal and IDE tools on the same machine.
			$out[] = self::result( 'https', 'Site uses HTTPS', 'pass', 'Site address uses plain http - normal for a local development site. Terminal and IDE tools on this computer sign in fine; claude.ai and ChatGPT need public HTTPS.', [ 'home_url: ' . home_url() ] );
		} else {
			$out[] = self::result(
				'https',
				'Site uses HTTPS',
				$oauth_on ? 'fail' : 'warn',
				'Site address uses plain http.',
				[ 'home_url: ' . home_url() ],
				null,
				'MCP connectors (claude.ai, ChatGPT) require a public HTTPS address. Install an SSL certificate and update the Site Address.'
			);
		}

		// public_hostname
		$out[] = self::result(
			'public_hostname',
			'Hostname publicly reachable',
			$local ? 'warn' : 'pass',
			$local ? "Hostname '{$host}' is local or resolves to a private address - terminal AI tools on this machine can connect, but cloud clients (claude.ai, ChatGPT) cannot reach it." : "Hostname '{$host}' looks publicly resolvable.",
			[ 'host: ' . $host ],
			$local ? 'local_host' : null,
			$local ? 'Terminal clients (Claude Code, Cursor, Codex...) work locally as-is, and Claude Desktop can connect through the local bridge on the Connections tab. claude.ai and ChatGPT need a public URL (tunnel or staging).' : null
		);

		// permalinks
		$pretty = (string) get_option( 'permalink_structure' );
		$out[]  = self::result(
			'permalinks',
			'Pretty permalinks enabled',
			'' !== $pretty ? 'pass' : 'warn',
			'' !== $pretty ? 'Permalink structure set.' : 'Plain permalinks - /wp-json/ may 404 on some servers.',
			[],
			'' === $pretty ? 'plain_permalinks' : null,
			'' !== $pretty ? null : 'Set any pretty structure under Settings > Permalinks. API-key clients can fall back to ?rest_route=, but OAuth discovery needs /wp-json/ to resolve.'
		);

		// credentials - API keys or OAuth connections (OAuth-first terminal clients may never mint a key)
		$has_keys  = count( Cowboy_MCP_Auth::list_keys() ) > 0;
		$has_oauth = $oauth_on && class_exists( 'Cowboy_MCP_OAuth' ) && count( Cowboy_MCP_OAuth::list_connections() ) > 0;
		$out[]     = self::result(
			'credentials',
			'At least one credential exists',
			( $has_keys || $has_oauth ) ? 'pass' : 'warn',
			$has_keys && $has_oauth ? 'API key(s) and OAuth connection(s) present.' : ( $has_keys ? 'API key(s) present.' : ( $has_oauth ? 'OAuth connection(s) present.' : 'No API keys or OAuth connections yet.' ) ),
			[],
			null,
			( $has_keys || $has_oauth ) ? null : 'Pick an app on the Connections tab: terminal and IDE tools sign in with OAuth from the command shown; API keys are the fallback for headless use.'
		);

		// oauth_prereqs
		if ( $oauth_on ) {
			$public = $is_https && ! $local;
			$out[]  = self::result(
				'oauth_prereqs',
				'OAuth connector prerequisites',
				$public ? 'pass' : 'warn',
				$public ? 'Connector prerequisites met (public HTTPS).' : 'Connector is on but the site is not on a public HTTPS address. Terminal and IDE tools on this computer can sign in; claude.ai and ChatGPT cannot reach this site.',
				[],
				null,
				$public ? null : 'For claude.ai or ChatGPT, host the site on a public HTTPS address or use a tunnel/staging URL. Nothing to do for terminal tools.'
			);
		} else {
			$out[] = self::result( 'oauth_prereqs', 'OAuth connector prerequisites', 'skip', 'Browser sign-in is off - connector checks skipped.' );
		}

		// registration_window (safety lock) - the "New connections" switch on the Connections tab
		if ( $oauth_on ) {
			$left  = Cowboy_MCP_OAuth::registration_seconds_left();
			$open  = Cowboy_MCP_OAuth::registration_open();
			$blocked = Cowboy_MCP_OAuth::blocked_attempts();
			$extra   = '';
			if ( $blocked ) {
				$n     = array_sum( array_column( $blocked, 'count' ) );
				$mins  = max( 1, (int) round( ( time() - (int) $blocked[0]['at'] ) / 60 ) );
				$extra = ' ' . $n . ( 1 === $n ? ' attempt' : ' attempts' ) . ' blocked in the last 24 h (latest: ' . $blocked[0]['app'] . ', ' . $mins . ' min ago).' . ( $open ? ' Earlier attempts were blocked; retry the app now.' : '' );
			}
			// Closed is the normal resting state: the Connections tab opens it when an app is
			// connected, and Claude Code / Codex / Hermes Agent use Client ID Metadata Documents
			// and never need it. Only an app that was actually refused makes this a warning.
			$out[] = self::result(
				'registration_window',
				'New connections switch',
				( $open || ! $blocked ) ? 'pass' : 'warn',
				$open
					? ( $left > 0 ? 'Open for another ' . (int) ceil( $left / 60 ) . ' min - new AI apps can register.' : 'Held open by a filter.' ) . $extra
					: ( $blocked
						? 'Off, and an app was refused.' . $extra
						: 'Off - normal. It switches on by itself when you connect an app from the Connections tab; Claude Code, Codex and Hermes Agent identify themselves with a metadata document and never need it. Existing connections keep working.' ),
				[],
				null,
				( $open || ! $blocked ) ? null : 'Under Settings > Cowboy MCP > Connections, pick the app ("Connect another app" if the list is not shown) and click "Enable for 30 minutes" (New connections), then add the app again.'
			);
		}

		// restore_damage - values a pre-1.7.1 checkpoint restore broke (see Cowboy_MCP_Placeholder_Repair)
		if ( class_exists( 'Cowboy_MCP_Placeholder_Repair' ) ) {
			$rs = Cowboy_MCP_Placeholder_Repair::state();
			if ( in_array( $rs['status'] ?? '', [ 'found', 'repairing' ], true ) ) {
				$out[] = self::result(
					'restore_damage',
					'Checkpoint restore damage',
					'warn',
					(int) ( $rs['count'] ?? 0 ) . ' values damaged by an earlier checkpoint restore (% signs saved incorrectly).',
					[],
					null,
					'Open Settings > Cowboy MCP and click "Repair now" on the notice; the repair takes a checkpoint first and can be undone from the Activity tab.'
				);
			}
		}

		// rest_blockers
		$known   = [
			'better-wp-security/better-wp-security.php' => [ 'Solid Security', 'allow the cowboy-mcp/v1 REST namespace in its REST API settings' ],
			'disable-json-api/disable-json-api.php'     => [ 'Disable REST API', 'allow the cowboy-mcp/v1 namespace in the plugin settings' ],
			'wp-rest-api-controller/wp-rest-api-controller.php' => [ 'REST API Controller', 'ensure the cowboy-mcp/v1 namespace is not disabled' ],
		];
		$active  = (array) get_option( 'active_plugins', [] );
		$matched = array_intersect_key( $known, array_flip( $active ) );
		if ( $matched ) {
			$names = implode( ', ', array_column( $matched, 0 ) );
			$fixes = implode( ' ', array_map( fn( $m ) => ucfirst( $m[0] ) . ': ' . $m[1] . '.', $matched ) );
			$out[] = self::result( 'rest_blockers', 'REST-blocking plugins', 'warn', "Plugin(s) that can disable REST routes are active: {$names}.", [], 'rest_blocker_plugin', $fixes );
		} else {
			$out[] = self::result( 'rest_blockers', 'REST-blocking plugins', 'pass', 'No known REST-disabling security plugin active.' );
		}

		// abilities_bridge — informational; never warn/fail.
		if ( ! function_exists( 'wp_register_ability' ) ) {
			$out[] = self::result( 'abilities_bridge', 'WordPress Abilities API bridge', 'skip', 'Abilities API needs WordPress 6.9 or newer (this site runs ' . get_bloginfo( 'version' ) . ').' );
		} elseif ( empty( $settings['abilities_expose'] ?? true ) && empty( $settings['abilities_consume'] ?? true ) ) {
			$out[] = self::result( 'abilities_bridge', 'WordPress Abilities API bridge', 'skip', 'Bridge disabled in Settings.' );
		} else {
			$stats = Cowboy_MCP_Abilities::doctor_stats();
			// enabled() covers both the outbound switch and the server master switch:
			// with either off, "0 registered (0 withheld)" would read like a fault.
			$detail = Cowboy_MCP_Abilities::enabled()
				? sprintf(
					'Outbound: %d tools registered as cowboy-mcp/* abilities (%d withheld by allowed_tools/Power mode). Inbound: %d abilities from other plugins available as tools.',
					$stats['registered'],
					$stats['withheld'],
					$stats['inbound']
				)
				: sprintf(
					'Outbound: switched off. Inbound: %d abilities from other plugins available as tools.',
					$stats['inbound']
				);
			$out[] = self::result( 'abilities_bridge', 'WordPress Abilities API bridge', 'pass', $detail, $stats['evidence'] );
		}

		return $out;
	}

	/**
	 * Loopback request against the site's OWN configured URL.
	 * Deliberately bypasses Cowboy_MCP_Security::validate_url_ssrf(): a host's
	 * public name may resolve to a private IP from inside its own network. The
	 * URL is always built here from rest_url()/home_url() - never caller input.
	 */
	/** Label of the throwaway key the authenticated loopback check uses. */
	private const SELFTEST_LABEL = 'Connection Doctor self-test (auto-revoked)';

	private static function loopback( string $method, string $url, array $args = [] ): array|WP_Error {
		$args = array_merge( [
			'method'      => $method,
			'timeout'     => 10,
			'redirection' => 2,
			'headers'     => [ 'Accept' => 'application/json, text/event-stream' ],
		], $args );
		if ( null !== self::$marker ) {
			$args['headers'] = (array) $args['headers'];
			$args['headers'][ Cowboy_MCP_OAuth_Address::SELF_CHECK_HEADER ] = self::$marker;
		}
		return wp_remote_request( $url, $args );
	}

	private static function initialize_body(): string {
		return (string) wp_json_encode( [
			'jsonrpc' => '2.0',
			'id'      => 1,
			'method'  => 'initialize',
			'params'  => [
				'protocolVersion' => Cowboy_MCP_Transport::PROTOCOL_VERSIONS[0],
				'capabilities'    => (object) [],
				'clientInfo'      => [ 'name' => 'cowboy-doctor', 'version' => COWBOY_MCP_VERSION ],
			],
		] );
	}

	/** Group 2: loopback HTTP checks. Returns checks plus response headers for the environment block. */
	private static function loopback_checks( array $opts ): array {
		$checks     = [];
		$env_headers = [];
		$settings   = Cowboy_MCP_Tools::get_settings();
		$oauth_on   = ! empty( $settings['oauth_enabled'] );
		$endpoint   = rest_url( 'cowboy-mcp/v1/endpoint' );

		// loopback_rest_index
		$r = self::loopback( 'GET', rest_url() );
		if ( is_wp_error( $r ) ) {
			$checks[] = self::result( 'loopback_rest_index', 'REST API reachable (loopback)', 'fail', 'Could not reach the REST API from the server: ' . $r->get_error_message(), [], null, 'The server cannot request its own public URL. Check DNS/firewall from the host, or ask your host about loopback requests.' );
		} else {
			$code = (int) wp_remote_retrieve_response_code( $r );
			$body = (string) wp_remote_retrieve_body( $r );
			$json = json_decode( $body, true );
			$ok   = 200 === $code && is_array( $json ) && in_array( 'cowboy-mcp/v1', (array) ( $json['namespaces'] ?? [] ), true );
			[ $fp, $fix ] = $ok ? [ null, null ] : self::classify( $code, wp_remote_retrieve_headers( $r )->getAll(), $body );
			$checks[] = self::result( 'loopback_rest_index', 'REST API reachable (loopback)', $ok ? 'pass' : 'fail', $ok ? 'REST index responds and lists the cowboy-mcp/v1 namespace.' : "REST index did not return the expected JSON (HTTP {$code}).", [ 'HTTP ' . $code ], $fp, $ok ? null : ( $fix ?? 'The REST API may be disabled or blocked. See the evidence line.' ) );
			$env_headers = wp_remote_retrieve_headers( $r )->getAll();
		}

		// loopback_endpoint_unauth - expect clean 401 JSON
		$r = self::loopback( 'POST', $endpoint, [ 'headers' => [ 'Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream' ], 'body' => self::initialize_body() ] );
		if ( is_wp_error( $r ) ) {
			$checks[] = self::result( 'loopback_endpoint_unauth', 'MCP endpoint answers POST (loopback)', 'fail', 'POST failed: ' . $r->get_error_message() );
		} else {
			$code    = (int) wp_remote_retrieve_response_code( $r );
			$headers = wp_remote_retrieve_headers( $r )->getAll();
			$body    = (string) wp_remote_retrieve_body( $r );
			$clean   = 401 === $code && null !== json_decode( $body, true ) && "\xEF\xBB\xBF" !== substr( $body, 0, 3 ) && '' !== ltrim( $body ) && '{' === ltrim( $body )[0];
			$breadcrumb_missing = $oauth_on && empty( $headers['www-authenticate'] );
			[ $fp, $fix ] = $clean ? [ null, null ] : self::classify( $code, $headers, $body );
			$status = $clean ? ( $breadcrumb_missing ? 'warn' : 'pass' ) : 'fail';
			$detail = $clean
				? ( $breadcrumb_missing ? 'Endpoint returns clean 401 JSON but the WWW-Authenticate OAuth breadcrumb header is missing (a proxy may be stripping it).' : 'Endpoint returns a clean 401 JSON challenge - auth layer reachable.' )
				: "Expected a JSON 401 challenge, got HTTP {$code}.";
			$evidence = [ 'HTTP ' . $code, 'content-type: ' . ( $headers['content-type'] ?? '?' ), 'body: ' . Cowboy_MCP_Security::scrub_secrets( substr( $body, 0, 200 ) ) ];
			$checks[] = self::result( 'loopback_endpoint_unauth', 'MCP endpoint answers POST (loopback)', $status, $detail, $evidence, $fp, $fix );
		}

		// loopback_endpoint_auth - ephemeral key round-trip
		if ( ! empty( $opts['skip_auth_roundtrip'] ) ) {
			$checks[] = self::result( 'loopback_endpoint_auth', 'Authenticated MCP handshake', 'pass', 'You reached this tool through the authenticated endpoint - the path is proven working.' );
		} else {
			// A run killed before `finally` leaves its key behind: sweep any old ones first.
			foreach ( Cowboy_MCP_Auth::list_keys() as $k ) {
				if ( self::SELFTEST_LABEL === ( $k['label'] ?? '' ) && (int) ( $k['created'] ?? 0 ) < time() - 5 * MINUTE_IN_SECONDS ) {
					Cowboy_MCP_Auth::revoke_key( (string) $k['id'] );
					Cowboy_MCP_Audit_Log::log( 'doctor_key_revoked', [ 'key_id' => (string) $k['id'] ] );
				}
			}
			// Read-only (initialize needs nothing more), and never sent to a redirect target.
			$minted = Cowboy_MCP_Auth::generate_key( self::SELFTEST_LABEL, [ 'mode' => 'read_only' ] );
			Cowboy_MCP_Audit_Log::log( 'doctor_key_minted', [ 'key_id' => $minted['id'] ] );
			try {
				$auth_args = [ 'redirection' => 0, 'headers' => [ 'Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer ' . $minted['key'] ], 'body' => self::initialize_body() ];
				$target    = $endpoint;
				$r         = self::loopback( 'POST', $target, $auth_args );
				// One same-host redirect (http -> https, trailing slash) is followed by hand.
				$location = is_wp_error( $r ) ? '' : (string) wp_remote_retrieve_header( $r, 'location' );
				if ( '' !== $location && in_array( (int) wp_remote_retrieve_response_code( $r ), [ 301, 302, 307, 308 ], true ) ) {
					$next = WP_Http::make_absolute_url( $location, $endpoint );
					if ( strtolower( (string) wp_parse_url( $next, PHP_URL_HOST ) ) === strtolower( (string) wp_parse_url( $endpoint, PHP_URL_HOST ) ) ) {
						$target = $next;
						$r      = self::loopback( 'POST', $target, $auth_args );
					}
				}
				if ( is_wp_error( $r ) ) {
					$checks[] = self::result( 'loopback_endpoint_auth', 'Authenticated MCP handshake', 'fail', 'POST failed: ' . $r->get_error_message() );
				} else {
					$code = (int) wp_remote_retrieve_response_code( $r );
					$body = (string) wp_remote_retrieve_body( $r );
					$json = json_decode( $body, true );
					$ok   = 200 === $code && isset( $json['result']['serverInfo'] );
					if ( ! empty( $opts['store'] ) && class_exists( 'Cowboy_MCP_Auth_Header' ) ) {
						// The Connections tab's header warning follows what this real-key handshake found.
						if ( $ok ) {
							Cowboy_MCP_Auth_Header::record( 'passes' );
						} elseif ( self::auth_header_was_stripped( $code, $json ) ) {
							Cowboy_MCP_Auth_Header::record( 'stripped' );
						}
					}
					if ( $ok ) {
						$checks[] = self::result( 'loopback_endpoint_auth', 'Authenticated MCP handshake', 'pass', 'Full initialize handshake succeeded with a self-test key.', [ 'HTTP ' . $code ] );
					} elseif ( self::auth_header_was_stripped( $code, $json ) ) {
						// Same key in the fallback header: tells the admin whether API-key connections can work today.
						$alt_args = $auth_args;
						unset( $alt_args['headers']['Authorization'] );
						$alt_args['headers'][ Cowboy_MCP_Auth::KEY_HEADER ] = $minted['key'];
						$alt      = self::loopback( 'POST', $target, $alt_args );
						$alt_json = is_wp_error( $alt ) ? null : json_decode( (string) wp_remote_retrieve_body( $alt ), true );
						$alt_ok   = ! is_wp_error( $alt ) && 200 === (int) wp_remote_retrieve_response_code( $alt ) && isset( $alt_json['result']['serverInfo'] );
						$message  = 'The self-test sent an Authorization header, but WordPress received none: the web server removed it. '
							. ( $alt_ok
								? 'The same key did get through in the ' . Cowboy_MCP_Auth::KEY_HEADER . ' header, so API-key connections work if they send it there instead. Browser sign-in connections need the Authorization header passed through.'
								: 'Every API key and sign-in token will be refused until it is passed through.' );
						$checks[] = self::result( 'loopback_endpoint_auth', 'Authenticated MCP handshake', 'fail', $message, [ 'HTTP ' . $code, Cowboy_MCP_Auth::KEY_HEADER . ': ' . ( $alt_ok ? 'works' : 'refused too' ) ], 'auth_header_stripped', self::AUTH_HEADER_FIX );
					} else {
						[ $fp, $fp_fix ] = self::classify( $code, (array) wp_remote_retrieve_headers( $r )->getAll(), $body );
						$checks[] = self::result( 'loopback_endpoint_auth', 'Authenticated MCP handshake', 'fail', "Handshake failed (HTTP {$code}).", [ 'HTTP ' . $code ], $fp, $fp_fix ?? 'Auth or dispatch layer problem - check the Logs tab for the matching error.' );
					}
				}
			} finally {
				Cowboy_MCP_Auth::revoke_key( $minted['id'] );
				Cowboy_MCP_Audit_Log::log( 'doctor_key_revoked', [ 'key_id' => $minted['id'] ] );
			}
		}

		// signin_address - the fresh sign-in self-check, before the root documents are judged
		$site_mode = false;
		if ( ! $oauth_on || ! class_exists( 'Cowboy_MCP_OAuth_Address' ) ) {
			$checks[] = self::result( 'signin_address', 'Sign-in address', 'skip', 'Browser sign-in off - skipped.' );
		} else {
			$checks[]  = self::signin_address_check( ! empty( $opts['store'] ) );
			$site_mode = 'site' === Cowboy_MCP_OAuth_Address::advertised();
		}

		$checks[] = self::other_signin_server_check( $oauth_on );

		// well_known_* (OAuth discovery at site root)
		foreach ( [ 'well_known_pr' => '/.well-known/oauth-protected-resource', 'well_known_as' => '/.well-known/oauth-authorization-server' ] as $id => $path ) {
			if ( ! $oauth_on ) {
				$checks[] = self::result( $id, 'OAuth discovery: ' . $path, 'skip', 'Browser sign-in off - skipped.' );
				continue;
			}
			if ( $site_mode ) {
				$checks[] = self::result( $id, 'OAuth discovery: ' . $path, 'info', 'Not used: this site signs in under /wp-json' );
				continue;
			}
			$r = self::loopback( 'GET', home_url( $path ) );
			if ( is_wp_error( $r ) ) {
				$checks[] = self::result( $id, 'OAuth discovery: ' . $path, 'fail', 'Request failed: ' . $r->get_error_message() );
				continue;
			}
			$code = (int) wp_remote_retrieve_response_code( $r );
			$json = json_decode( (string) wp_remote_retrieve_body( $r ), true );
			$want = 'well_known_pr' === $id ? 'resource' : 'issuer';
			$ok   = 200 === $code && isset( $json[ $want ] );
			if ( $ok && ! self::is_own_discovery_document( $id, $json ) ) {
				// Another server's document: apps reading it sign in there, not here.
				$theirs   = (string) ( 'well_known_pr' === $id ? $json['resource'] : ( $json['token_endpoint'] ?? $json['issuer'] ) );
				$checks[] = self::result(
					$id,
					'OAuth discovery: ' . $path,
					'fail',
					'This address serves another sign-in server\'s document, so AI apps would sign in there instead of with Cowboy MCP.',
					[ 'HTTP ' . $code, ( 'well_known_pr' === $id ? 'resource: ' : 'token_endpoint: ' ) . $theirs ],
					'foreign_discovery_document',
					'A page cache may still hold a copy stored before browser sign-in was turned on: purge it (Batcache on Pressable, WordPress.com and WordPress VIP keeps one for up to 5 minutes). If it persists, another plugin answers this address before Cowboy MCP; see "Other sign-in servers" above.'
				);
				continue;
			}
			[ $fp, $fix ] = $ok ? [ null, null ] : self::classify( $code, wp_remote_retrieve_headers( $r )->getAll(), (string) wp_remote_retrieve_body( $r ) );
			if ( in_array( $fp, [ 'html_error_page', 'cloudflare_block' ], true ) ) {
				$fix = null; // their fixes name /wp-json/ (caching, the endpoint's skip rule); a refused /.well-known/ path needs the rule below
			}
			$checks[] = self::result( $id, 'OAuth discovery: ' . $path, $ok ? 'pass' : 'fail', $ok ? 'Discovery document served correctly.' : "Expected JSON with '{$want}', got HTTP {$code}.", [ 'HTTP ' . $code ], $fp, $ok ? null : ( $fix ?? self::well_known_fix() ) );
		}

		$checks[] = self::cloudflare_check( $env_headers, $endpoint );

		return [ 'checks' => $checks, 'env_headers' => $env_headers ];
	}

	/**
	 * Whether a root discovery document is this plugin's: the protected-resource document names
	 * the Cowboy MCP endpoint, the authorization-server document its token endpoint (the issuer
	 * alone cannot tell: another server on the same origin uses the same one).
	 */
	private static function is_own_discovery_document( string $id, array $json ): bool {
		if ( 'well_known_pr' === $id ) {
			return untrailingslashit( (string) $json['resource'] ) === untrailingslashit( Cowboy_MCP_OAuth::resource_url() );
		}
		return untrailingslashit( (string) ( $json['token_endpoint'] ?? '' ) ) === untrailingslashit( rest_url( 'cowboy-mcp/v1/oauth/token' ) );
	}

	/**
	 * Another plugin's sign-in server on the root discovery addresses (WP Rocket, Rank Math and
	 * Imagify bundle one, the wp-media/mcp-oauth library). Named from its rewrite rule
	 * (Cowboy_MCP_OAuth_Address::other_signin_server()); while browser sign-in is off, the root
	 * protected-resource document is fetched as well, which also catches a server that answers
	 * without a rewrite rule. Off = warn (apps sign in there and fail); on = info (Cowboy MCP
	 * answers first, so only the other plugin's own connection is affected).
	 */
	private static function other_signin_server_check( bool $oauth_on ): array {
		$id       = 'other_signin_server';
		$label    = 'Other sign-in servers';
		$other    = class_exists( 'Cowboy_MCP_OAuth_Address' ) ? Cowboy_MCP_OAuth_Address::other_signin_server() : null;
		$evidence = null !== $other ? [ 'rewrite rule: ' . $other['rule'] . ' => ' . $other['query'] ] : [];
		$served   = false;
		if ( ! $oauth_on ) {
			$r    = self::loopback( 'GET', home_url( '/.well-known/oauth-protected-resource' ) );
			$json = is_wp_error( $r ) ? null : json_decode( (string) wp_remote_retrieve_body( $r ), true );
			if ( is_array( $json ) && 200 === (int) wp_remote_retrieve_response_code( $r ) && is_string( $json['resource'] ?? null )
				&& untrailingslashit( $json['resource'] ) !== untrailingslashit( Cowboy_MCP_OAuth::resource_url() ) ) {
				$served     = true;
				$evidence[] = 'GET /.well-known/oauth-protected-resource: resource ' . $json['resource'];
			}
		}
		if ( null === $other && ! $served ) {
			return self::result( $id, $label, 'pass', 'No other plugin answers this site\'s sign-in addresses.' );
		}
		$named = null !== $other && '' !== $other['name'];
		$name  = $named ? $other['name'] : 'Another plugin';
		$its   = $named ? $other['name'] . '\'s' : 'that plugin\'s';
		if ( $oauth_on ) {
			return self::result( $id, $label, 'info', "{$name} also has a sign-in server for AI apps on this site's sign-in addresses. Cowboy MCP answers them while browser sign-in is on, so {$its} own AI connection cannot sign in here at the same time. Nothing to do for Cowboy MCP.", $evidence );
		}
		$says = null !== $other && str_contains( $other['query'], 'mcp_oauth_discovery' ) ? ' (its page says "Unknown OAuth client.")' : '';
		return self::result(
			$id,
			$label,
			'warn',
			"{$name} answers this site's sign-in addresses while browser sign-in is off here, so AI apps that try to sign in go to {$its} sign-in page and fail there{$says}.",
			$evidence,
			'other_signin_server',
			'Turn on browser sign-in (Settings > Cowboy MCP > Settings) before connecting an app: Cowboy MCP then answers these addresses itself. Or connect with an API key.'
		);
	}

	/** User agent of the Cloudflare probe: what Muse's connector sent when Cloudflare answered 1010. */
	const SCRIPT_USER_AGENT = 'Python-urllib/3.12';

	/** Step-by-step Cloudflare setup (skip rule, Bot Fight Mode, AI bot policies) on the project site. */
	const CLOUDFLARE_GUIDE = 'https://cowboymcp.com/guides/cloudflare-blocking-ai-apps-wordpress';

	/**
	 * Cloudflare skip-rule expression: the MCP endpoint and the OAuth routes under it. The
	 * /.well-known/oauth-* discovery documents stay out on purpose - Muse's sign-in fetches them
	 * from Meta's own servers, which passed Browser Integrity Check (verified live 2026-10-14);
	 * only its sandboxed MCP client was refused, and only on /wp-json/cowboy-mcp/.
	 */
	const CLOUDFLARE_RULE = 'starts_with(http.request.uri.path, "/wp-json/cowboy-mcp/")';

	/**
	 * Cloudflare in front of the site. Cloud AI apps reach the site from data centres,
	 * some with a bare HTTP library's user agent (Muse: Python-urllib), and Browser
	 * Integrity Check (error 1010) or a bot challenge stops them before WordPress logs
	 * anything - while the browser and the loopback checks above look healthy. The probe
	 * repeats the endpoint request with a script user agent; the loopback
	 * leaves through the public DNS name, so it crosses Cloudflare as an app would.
	 * Advisory: Bot Fight Mode scores the app's own servers, which this cannot imitate.
	 */
	private static function cloudflare_check( array $env_headers, string $endpoint ): array {
		$id      = 'cloudflare';
		$label   = 'Cloudflare lets AI apps through';
		$via_cf  = self::is_cloudflare( $env_headers );
		$cf_seen = self::cloudflare_seen( $env_headers );
		if ( ! $cf_seen ) {
			return self::result( $id, $label, 'skip', 'Cloudflare not detected in front of this site.' );
		}
		if ( ! $via_cf ) {
			return self::result( $id, $label, 'pass', 'Cloudflare is in front of this site, but this server reaches itself without going through Cloudflare, so its settings cannot be tested from here. If a cloud AI app cannot connect and the site logs nothing, skip Browser Integrity Check for ' . self::CLOUDFLARE_RULE . ' in Cloudflare. Guide: ' . self::CLOUDFLARE_GUIDE );
		}

		$probes = [ [ 'POST', $endpoint, 401 ] ];
		$blocked  = [];
		$other    = [];
		$evidence = [ 'probe User-Agent: ' . self::SCRIPT_USER_AGENT ];
		$codes    = [];
		foreach ( $probes as [ $method, $url, $want ] ) {
			$path = (string) wp_parse_url( $url, PHP_URL_PATH );
			$r    = self::loopback( $method, $url, [
				'user-agent' => self::SCRIPT_USER_AGENT,
				'headers'    => array_filter( [ 'Accept' => '*/*', 'Content-Type' => 'POST' === $method ? 'application/json' : null ] ),
				'body'       => 'POST' === $method ? self::initialize_body() : null,
			] );
			if ( is_wp_error( $r ) ) {
				$other[]    = $path;
				$evidence[] = "{$method} {$path} -> " . $r->get_error_message();
				continue;
			}
			$code    = (int) wp_remote_retrieve_response_code( $r );
			$headers = array_change_key_case( wp_remote_retrieve_headers( $r )->getAll(), CASE_LOWER );
			$body    = (string) wp_remote_retrieve_body( $r );
			if ( $want === $code && is_array( json_decode( $body, true ) ) ) {
				continue;
			}
			$block = self::cloudflare_block( $code, $headers, $body );
			$ray   = is_array( $headers['cf-ray'] ?? '' ) ? implode( ',', $headers['cf-ray'] ) : (string) ( $headers['cf-ray'] ?? '' );
			if ( null !== $block ) {
				$blocked[]  = $path;
				$codes[]    = $block;
				$evidence[] = "{$method} {$path} -> HTTP {$code}, " . self::cloudflare_reason( $block ) . ( '' !== $ray ? ", cf-ray {$ray}" : '' );
			} else {
				$other[]    = $path;
				$evidence[] = "{$method} {$path} -> HTTP {$code} (expected {$want})";
			}
		}

		if ( $blocked ) {
			$fix = 'In Cloudflare go to Security > Security rules > Create rule > Custom rules, use the expression ' . self::CLOUDFLARE_RULE . ', choose the Skip action and select Browser Integrity Check (and All Super Bot Fight Mode rules on Pro plans and above). Bot Fight Mode on the Free plan cannot be skipped by a rule: if it challenges AI apps, turn it off under Security > Settings.';
			if ( in_array( '1020', $codes, true ) ) {
				$fix .= ' Error 1020 means one of your own rules blocked the request: find it under Security > Analytics > Events and exempt the same paths.';
			}
			$fix .= ' Step-by-step guide: ' . self::CLOUDFLARE_GUIDE;
			return self::result(
				$id,
				$label,
				'warn',
				'Cloudflare blocked a script-style request (the kind some cloud AI apps send, such as Muse) to ' . implode( ', ', $blocked ) . '. Apps that hit this cannot connect, and WordPress never sees the request.',
				$evidence,
				'cloudflare_block',
				$fix
			);
		}
		if ( $other ) {
			return self::result( $id, $label, 'warn', 'A script-style request to ' . implode( ', ', $other ) . ' got an unexpected answer, while the same request from WordPress passed. Something filters by user agent (Cloudflare or a server firewall).', $evidence, null, 'Check Security > Analytics > Events in Cloudflare and your host\'s firewall (ModSecurity) for the blocked request, then exempt ' . self::CLOUDFLARE_RULE . '. Guide: ' . self::CLOUDFLARE_GUIDE );
		}
		return self::result( $id, $label, 'pass', 'Cloudflare is in front of this site and let a script-style request reach the MCP endpoint. Bot Fight Mode judges each app\'s own servers, so if one app still cannot connect, check Security > Analytics > Events in Cloudflare (guide: ' . self::CLOUDFLARE_GUIDE . ').', $evidence );
	}

	/**
	 * The CDN expected in front of the public host: 'cloudflare' when cloudflare_check()'s
	 * test finds it (in $headers of a response from this site, or on the current request), else
	 * null. The sign-in self-check uses it to tell a loopback that bypassed the CDN from one
	 * that crossed it. Advisory (headers are spoofable): it can only make a result "can't tell".
	 */
	public static function cdn_expected( array $headers = [] ): ?string {
		return self::cloudflare_seen( $headers ) ? 'cloudflare' : null;
	}

	/** Cloudflare seen in front of the site: in response headers or on the current request. */
	private static function cloudflare_seen( array $env_headers ): bool {
		return self::is_cloudflare( $env_headers ) || self::request_via_cloudflare();
	}

	/**
	 * True when the current request arrived through Cloudflare (it adds CF-Ray to every request it
	 * proxies to the origin). Advisory display only - the header is trivially spoofable.
	 */
	public static function request_via_cloudflare(): bool {
		return ! empty( $_SERVER['HTTP_CF_RAY'] );
	}

	/** True when response headers came through Cloudflare. */
	private static function is_cloudflare( array $headers ): bool {
		$headers = array_change_key_case( $headers, CASE_LOWER );
		$server  = is_array( $headers['server'] ?? '' ) ? implode( ',', $headers['server'] ) : (string) ( $headers['server'] ?? '' );
		return isset( $headers['cf-ray'] ) || false !== stripos( $server, 'cloudflare' );
	}

	/**
	 * A response Cloudflare itself generated: an "error code: 10xx" block page or a
	 * challenge. Returns the error code, 'challenge', or null for origin responses.
	 */
	private static function cloudflare_block( int $code, array $headers, string $body ): ?string {
		if ( ! self::is_cloudflare( $headers ) || $code < 400 ) {
			return null;
		}
		if ( ! empty( $headers['cf-mitigated'] ) || preg_match( '/just a moment|cf-chl|challenge-platform/i', $body ) ) {
			return 'challenge';
		}
		// Plain-text page ("error code: 1010"), or the HTML page's feedback script / help link.
		if ( preg_match( '/error ?code:?\s*(1\d{3})\b|cloudflare-1xxx-errors\/error-(1\d{3})\b/i', $body, $m ) ) {
			$m[1] = '' !== $m[1] ? $m[1] : $m[2];
			return $m[1];
		}
		if ( preg_match( '/used Cloudflare to restrict access/i', $body ) ) {
			return 'blocked';
		}
		return null;
	}

	/** Plain-English name of a Cloudflare block. */
	private static function cloudflare_reason( string $block ): string {
		return match ( $block ) {
			'1010'      => 'Cloudflare error 1010 (Browser Integrity Check)',
			'1020'      => 'Cloudflare error 1020 (a firewall rule)',
			'1015'      => 'Cloudflare error 1015 (rate limiting)',
			'challenge' => 'Cloudflare challenge (Bot Fight Mode, Security Level or a challenge rule)',
			'blocked'   => 'Cloudflare access denied',
			default     => 'Cloudflare error ' . $block,
		};
	}

	/**
	 * Declarative fingerprint table - shared verbatim with admin JS, so keep
	 * matchers to: status list, one header regex, one body regex (all optional,
	 * all present ones must match). First match wins. English on purpose.
	 */
	public static function fingerprints_for_js(): array {
		return [
			[ 'id' => 'cloudflare_challenge', 'status' => [ 403, 503 ], 'header' => [ 'server', '/cloudflare/i' ], 'body_regex' => '/just a moment|cf-chl|challenge-platform/i', 'fix' => 'Cloudflare is challenging the request. Add a WAF skip rule (or disable Bot Fight Mode) for /wp-json/cowboy-mcp/* and /.well-known/oauth-*.' ],
			[ 'id' => 'cloudflare_block', 'status' => [ 403 ], 'header' => [ 'server', '/cloudflare/i' ], 'body_regex' => '/error code:?\s*1\d{3}|used Cloudflare to restrict access|you have been blocked/i', 'fix' => 'Cloudflare blocked the request (error 1010 = Browser Integrity Check, 1020 = a firewall rule). Add a custom rule with the Skip action for /wp-json/cowboy-mcp/* that skips Browser Integrity Check.' ],
			[ 'id' => 'modsecurity', 'status' => [ 403, 406 ], 'header' => null, 'body_regex' => '/mod_security|modsecurity|not acceptable/i', 'fix' => 'A web application firewall (likely ModSecurity) is blocking JSON POSTs. Ask your host to allowlist POST /wp-json/cowboy-mcp/v1/endpoint.' ],
			[ 'id' => 'basic_auth', 'status' => [ 401 ], 'header' => [ 'www-authenticate', '/basic/i' ], 'body_regex' => null, 'fix' => 'Server-level Basic Auth answers before WordPress. Exclude /wp-json/cowboy-mcp/ and /.well-known/ from Basic Auth - MCP clients cannot send two Authorization headers.' ],
			[ 'id' => 'dirty_json', 'status' => null, 'header' => null, 'body_regex' => '/^(\xEF\xBB\xBF|\s+)[\{\[]/', 'fix' => 'The JSON response has junk before it (BOM, whitespace, or a PHP notice). Set WP_DEBUG_DISPLAY to false and deactivate plugins one by one to find the one printing output.' ],
			[ 'id' => 'html_error_page', 'status' => null, 'header' => null, 'body_regex' => '/^\s*<(!doctype|html)/i', 'fix' => 'An HTML page came back where JSON was expected - commonly a maintenance page, a login redirect, or a cache plugin. Exclude /wp-json/cowboy-mcp/ from page caching.' ],
		];
	}

	/** How to pass a stripped Authorization header through to PHP. English on purpose, like the fingerprint fixes. */
	const AUTH_HEADER_FIX = 'Apache: put WordPress\'s own rule back at the top of .htaccess - RewriteEngine On, then RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}] - or add CGIPassAuth On (Apache 2.4.13 or later). Regenerating the WordPress block (Settings > Permalinks > Save) restores the rule if another plugin replaced it. Nginx with PHP-FPM: add fastcgi_param HTTP_AUTHORIZATION $http_authorization; to the PHP location. On managed hosting, ask the host to pass the Authorization header to PHP. Until then, an API-key connection can send its key in an X-Cowboy-MCP-Key header instead of Authorization (for example --header "X-Cowboy-MCP-Key: mcp_...").';

	/**
	 * How to let the sign-in discovery documents through a server or CDN rule. English on purpose,
	 * like AUTH_HEADER_FIX. Paths come from this site's own REST address (custom prefixes, subfolders).
	 */
	public static function well_known_fix(): string {
		$site  = class_exists( 'Cowboy_MCP_OAuth_Address' ) ? Cowboy_MCP_OAuth_Address::site_issuer() : null;
		$paths = '/.well-known/oauth-protected-resource, /.well-known/oauth-authorization-server';
		$nginx = 'location ^~ /.well-known/ { try_files $uri /index.php?$args; }';
		if ( null !== $site ) {
			$paths .= ' and ' . wp_parse_url( $site, PHP_URL_PATH ) . '/.well-known/openid-configuration';
			$nginx .= ' and location ^~ ' . wp_parse_url( rest_url(), PHP_URL_PATH ) . ' { try_files $uri /index.php?$args; }';
		}
		$server = ' Nginx: a rule such as location ~ /\\. { deny all; } refuses them; add ' . $nginx . ' (a ^~ location is used before any regex location).'
			. ' Apache: a rule such as RewriteRule (^|/)\\. - [F] refuses them - put RewriteCond %{REQUEST_URI} !/\\.well-known/ on the line before it; a RedirectMatch 403 /\\. rule becomes RedirectMatch 403 /\\.(?!well-known/).';
		$cdn    = ' Cloudflare: find the rule that blocked the request under Security > Analytics > Events and exempt these paths.';
		// Cloudflare in front of the site (seen now, or remembered by the sign-in check): it is the likeliest blocker, so it comes first.
		$via_cf = self::request_via_cloudflare()
			|| ( class_exists( 'Cowboy_MCP_OAuth_Address' ) && (int) Cowboy_MCP_OAuth_Address::state()['cdn_seen_at'] > time() - Cowboy_MCP_OAuth_Address::CDN_MEMORY );
		return 'Let requests for ' . $paths . ' reach WordPress.'
			. ( $via_cf ? $cdn . $server : $server . $cdn )
			. ' On managed hosting, ask the host to allow them.'
			. ( null === $site ? ' Also turn on pretty permalinks (Settings > Permalinks), which the /wp-json sign-in server needs.' : '' );
	}

	/**
	 * The sign-in address line: runs the sign-in self-check fresh (storing and switching only
	 * when $store), then names the advertised address and why. English (report + agents).
	 */
	private static function signin_address_check( bool $store ): array {
		$checkable = Cowboy_MCP_OAuth_Address::check_allowed();
		$sc        = Cowboy_MCP_OAuth_Address::run_self_check( $store );
		$state     = Cowboy_MCP_OAuth_Address::state();
		$where     = 'site' === Cowboy_MCP_OAuth_Address::advertised() ? 'under /wp-json' : 'root';
		$read      = static fn( string $r ): string => 'unknown' === $r ? "can't tell" : $r;
		$evidence  = $checkable
			? [
				'root /.well-known/oauth-protected-resource: ' . $read( (string) $sc['root_pr'] ),
				'root /.well-known/oauth-authorization-server: ' . $read( (string) $sc['root_as'] ),
				'/wp-json sign-in server: ' . $read( (string) $sc['site'] ),
			]
			: [ 'Not checked: a local site, a subfolder site, or browser sign-in off.' ];
		if ( 'broken' === ( $sc['loopback'] ?? '' ) ) {
			$evidence[] = 'WordPress could not load its own sign-in route (/wp-json/cowboy-mcp/v1/oauth/jwks) over loopback, so the sign-in documents were not judged.';
		}
		if ( ! empty( $sc['switched'] ) ) {
			$evidence[] = 'Switched during this run.';
		}
		if ( ! $store ) {
			$evidence[] = 'Read-only run: the stored choice is not changed here.';
		}
		$root_blocked = in_array( 'blocked', [ $sc['root_pr'], $sc['root_as'] ], true );
		// R17: this run's own blocked/blocked counts only without a browser success in the last hour.
		$unreachable  = ! empty( $state['unreachable'] ) || ( $checkable && $root_blocked && 'blocked' === $sc['site'] && ! Cowboy_MCP_OAuth_Address::browser_ok_recently() );
		// A switch held while apps are connected (R12): new apps cannot sign in at the root
		// address until the host lets /.well-known/ through (the fix) or the owner switches.
		$held         = ! $unreachable && Cowboy_MCP_OAuth_Address::held();
		$detail       = ! $held
			? 'Sign-in address: ' . $where . ', because ' . self::signin_reason( Cowboy_MCP_OAuth_Address::reason() ) . '.'
			: ( 'traffic' === Cowboy_MCP_OAuth_Address::held_reason()
				? 'Sign-in address: root. This host appears to block /.well-known/, but an app read the root sign-in documents in the last ' . Cowboy_MCP_OAuth_Address::REAL_TRAFFIC_DAYS . ' days, so it was not switched automatically. New apps cannot sign in at the root address until the host lets /.well-known/ through, or you use the other sign-in address.'
				: 'Sign-in address: root. This host appears to block /.well-known/, but connected apps are using the root address; switching would make some of them sign in again.' );
		if ( $unreachable ) {
			$detail .= ' Neither sign-in address can be reached from outside, so browser sign-in fails here; API-key connections still work.';
		}
		return self::result( 'signin_address', 'Sign-in address', $unreachable || $held ? 'warn' : 'info', $detail, $evidence, $unreachable ? 'signin_unreachable' : null, $unreachable || $held ? self::well_known_fix() : null );
	}

	/** Why the sign-in address is what it is, for the Doctor line. */
	private static function signin_reason( string $reason ): string {
		return match ( $reason ) {
			'plain_permalinks' => 'plain permalinks are on (the /wp-json sign-in server needs pretty permalinks)',
			'subfolder'        => 'WordPress runs in a subfolder, where /.well-known/ at the domain root is not this site\'s',
			'filter'           => 'the cowboy_mcp_oauth_address filter sets it',
			'override'         => 'it was chosen by hand in the Connection Doctor',
			'blocked'          => 'this host blocks /.well-known/',
			'unblocked'        => '/.well-known/ can be reached again',
			default            => 'it is the default',
		};
	}

	/**
	 * Whether a 401 to a request that carried a Bearer header is the endpoint's "no header"
	 * answer. Only a server that dropped the header on the way in can produce it.
	 */
	private static function auth_header_was_stripped( int $code, $json ): bool {
		return 401 === $code
			&& is_array( $json )
			&& 'mcp_unauthorized' === ( $json['code'] ?? '' )
			&& str_starts_with( (string) ( $json['message'] ?? '' ), 'Missing or invalid Authorization header' );
	}

	/** Fingerprints that mean a firewall or challenge answered instead of WordPress. */
	const WAF_FINGERPRINTS = [ 'cloudflare_challenge', 'cloudflare_block', 'modsecurity' ];

	/**
	 * The firewall/challenge fingerprint classify() finds for a response, or null (also for
	 * non-WAF matches such as an HTML error page). Used by the sign-in self-check to tell a
	 * blocking edge from a site that is merely overloaded or down.
	 */
	public static function waf_fingerprint( int $code, array $headers, string $body ): ?string {
		$id = self::classify( $code, $headers, $body )[0];
		return in_array( $id, self::WAF_FINGERPRINTS, true ) ? $id : null;
	}

	/** Match a response against the table. Returns [fingerprint_id|null, fix|null]. */
	private static function classify( int $code, array $headers, string $body ): array {
		$headers = array_change_key_case( $headers, CASE_LOWER );
		foreach ( self::fingerprints_for_js() as $fp ) {
			if ( $fp['status'] && ! in_array( $code, $fp['status'], true ) ) {
				continue;
			}
			if ( $fp['header'] ) {
				[ $name, $rx ] = $fp['header'];
				$val = $headers[ $name ] ?? '';
				$val = is_array( $val ) ? implode( ',', $val ) : $val;
				if ( ! preg_match( $rx, $val ) ) {
					continue;
				}
			}
			if ( $fp['body_regex'] && ! preg_match( $fp['body_regex'], $body ) ) {
				continue;
			}
			return [ $fp['id'], $fp['fix'] ];
		}
		return [ null, null ];
	}

	/** Plain-text copy-paste report. English on purpose (support threads + AI agents). */
	public static function render_report( array $results ): string {
		$e     = $results['environment'];
		$chain = $e['proxy_headers']['server'] ?? '';
		$lines = [
			'=== Cowboy MCP Connection Doctor - ' . gmdate( 'Y-m-d H:i' ) . ' UTC ===',
			sprintf( 'Site: %s | WP %s | PHP %s | Cowboy MCP %s | Server: %s', home_url(), $e['wp'] ?? '?', $e['php'] ?? '?', $e['plugin'] ?? '?', $chain ?: ( $e['server_software'] ?? '?' ) ),
			sprintf( 'Summary: %d failed, %d warnings, %d passed, %d skipped', $results['counts']['fail'] + $results['counts']['error'], $results['counts']['warn'], $results['counts']['pass'], $results['counts']['skip'] ),
			'',
		];
		foreach ( $results['checks'] as $c ) {
			$tag = '[' . strtoupper( 'error' === $c['status'] ? 'FAIL' : $c['status'] ) . ']';
			if ( 'skip' === $c['status'] ) {
				$lines[] = "{$tag} {$c['label']}";
				continue;
			}
			$lines[] = "{$tag} {$c['label']} - {$c['detail']}";
			if ( 'pass' === $c['status'] ) {
				continue;   // passing checks carry counts worth reading; evidence and fixes belong to problems
			}
			foreach ( $c['evidence'] as $ev ) {
				$lines[] = '       ' . $ev;
			}
			if ( $c['fingerprint'] ) {
				$lines[] = '       Fingerprint: ' . $c['fingerprint'];
			}
			if ( $c['fix'] ) {
				$lines[] = '       Fix: ' . $c['fix'];
			}
			$lines[] = '';
		}
		if ( isset( $e['shell_exec'] ) && ! $e['shell_exec'] ) {
			$lines[] = 'Note: shell_exec is disabled on this host - the wp_cli tool will not work (all native tools are unaffected).';
		}
		if ( false !== stripos( $chain, 'litespeed' ) ) {
			$lines[] = 'Note: LiteSpeed server detected - if LiteSpeed Cache is active, exclude /wp-json/cowboy-mcp/ from caching.';
		}
		$lines[] = '';
		$lines[] = 'Need help? Start a topic at https://wordpress.org/support/plugin/cowboy-mcp/ and paste this report.';
		return implode( "\n", $lines );
	}

	/** Group 3: environment context (not pass/fail). */
	private static function environment( array $env_headers ): array {
		$proxy = [];
		foreach ( [ 'server', 'cf-ray', 'x-litespeed-cache', 'x-cache', 'via' ] as $h ) {
			if ( isset( $env_headers[ $h ] ) ) {
				$proxy[ $h ] = is_array( $env_headers[ $h ] ) ? implode( ',', $env_headers[ $h ] ) : $env_headers[ $h ];
			}
		}
		return [
			'wp'              => get_bloginfo( 'version' ),
			'php'             => PHP_VERSION,
			'plugin'          => COWBOY_MCP_VERSION,
			'server_software' => sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ?? 'unknown' ) ),
			'proxy_headers'   => $proxy,
			'shell_exec'      => function_exists( 'shell_exec' ) && ! in_array( 'shell_exec', array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) ), true ),
		];
	}

	/** True when a hostname is local-only or resolves to a private/reserved IP. */
	private static function hostname_is_local( string $host ): bool {
		if ( '' === $host ) {
			return true;
		}
		if ( in_array( $host, [ 'localhost', '127.0.0.1', '::1' ], true ) || preg_match( '/\.(localhost|local|test|internal|invalid|example)$/', $host ) ) {
			return true;
		}
		$ip = filter_var( $host, FILTER_VALIDATE_IP ) ? $host : gethostbyname( $host . '.' );
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return false; // Unresolvable from here - do not condemn; loopback checks will tell.
		}
		return false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE );
	}

	// AJAX + CLI adapters implemented in Tasks 4 and 7.
	public static function ajax_run(): void {
		check_ajax_referer( 'cowboy_mcp_doctor' );
		if ( ! current_user_can( Cowboy_MCP_Security::admin_capability() ) ) {
			wp_send_json_error( [ 'message' => 'Forbidden' ], 403 );
		}
		$results  = self::run_checks( [ 'store' => true ] );
		$settings = Cowboy_MCP_Tools::get_settings();
		$oauth_on = ! empty( $settings['oauth_enabled'] ) && class_exists( 'Cowboy_MCP_OAuth_Address' );
		$mode     = $oauth_on ? Cowboy_MCP_OAuth_Address::advertised() : 'root';
		$site     = 'site' === $mode ? Cowboy_MCP_OAuth_Address::site_issuer() : null;
		wp_send_json_success( [
			'results'      => $results,
			'report'       => self::render_report( $results ),
			'fingerprints' => self::fingerprints_for_js(),
			'probes'       => [
				'endpoint'   => rest_url( 'cowboy-mcp/v1/endpoint' ),
				// In site mode apps never fetch the root documents: probe the site server's instead.
				'mode'       => $oauth_on ? $mode : '',
				'well_known' => ! $oauth_on ? [] : ( null !== $site
					? [ $site . '/.well-known/openid-configuration' ]
					: [ home_url( '/.well-known/oauth-protected-resource' ), home_url( '/.well-known/oauth-authorization-server' ) ] ),
				'expect'     => null !== $site ? [ $site . '/.well-known/openid-configuration' => [ 'issuer', $site ] ] : (object) [],
				// The probes' credential-less POST and root fetches must not look like an app's: marked
				// with sign-in off too, or each run logged two auth_missing_header rows (key-only sites).
				'header'     => Cowboy_MCP_OAuth_Address::SELF_CHECK_HEADER,
				'marker'     => Cowboy_MCP_OAuth_Address::browser_marker(),
			],
			'signin'       => $oauth_on ? self::signin_controls() : null,
		] );
	}

	/**
	 * The override buttons next to the sign-in line: the advertised address, the other one, the
	 * stored override, a nonce, and `warn` - a browser sign-in connection was active in the last
	 * 30 days, so a change may make some apps sign in again (R14). Null when the address is fixed
	 * before the override applies (plain permalinks, a subfolder site, the filter).
	 */
	private static function signin_controls(): ?array {
		if ( in_array( Cowboy_MCP_OAuth_Address::reason(), [ 'plain_permalinks', 'subfolder', 'filter' ], true ) ) {
			return null;
		}
		$mode = Cowboy_MCP_OAuth_Address::advertised();
		return [
			'mode'     => $mode,
			'other'    => 'site' === $mode ? 'root' : 'site',
			'override' => (string) Cowboy_MCP_OAuth_Address::state()['override'],
			'nonce'    => wp_create_nonce( 'cowboy_mcp_signin_override' ),
			'warn'     => Cowboy_MCP_OAuth_Address::connections_active(),
		];
	}

	public static function cli_run( array $args, array $assoc_args ): void {
		$results = self::run_checks( [ 'store' => true ] );
		if ( 'json' === ( $assoc_args['format'] ?? 'table' ) ) {
			\WP_CLI::print_value( $results, [ 'format' => 'json' ] );
		} else {
			\WP_CLI\Utils\format_items( 'table', array_map( static fn( $c ) => [
				'status' => $c['status'],
				'check'  => $c['label'],
				'detail' => $c['detail'],
			], $results['checks'] ), [ 'status', 'check', 'detail' ] );
			\WP_CLI::log( "\n" . self::render_report( $results ) );
		}
		if ( 'fail' === $results['summary'] ) {
			\WP_CLI::halt( 1 );
		}
	}
}
