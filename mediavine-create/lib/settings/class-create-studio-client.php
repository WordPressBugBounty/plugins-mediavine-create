<?php
/**
 * Create Studio API Client
 *
 * This class handles HTTP communication with the Create Studio API
 * for user verification endpoints.
 *
 * @package Create
 */

namespace Mediavine\Create;

use Mediavine\Create\Helpers\Jwt;
use Mediavine\Settings;

/**
 * Create Studio API Client
 *
 * Provides methods for communicating with Create Studio API endpoints
 * related to user verification.
 */
class Create_Studio_Client {

	/**
	 * Default request timeout in seconds
	 */
	const DEFAULT_TIMEOUT = 15;

	/**
	 * Timeout in seconds for auto_connect(). Longer than the default because
	 * Create Studio waits up to 15s on the site's callback before it answers.
	 */
	const AUTO_CONNECT_TIMEOUT = 30;

	/**
	 * Get the site API token from settings.
	 *
	 * @return string|null The site API token or null if not set.
	 */
	public static function get_site_token() {
		$token_setting = Settings::get_settings( 'mv_create_api_token' );

		if ( $token_setting && ! empty( $token_setting->value ) ) {
			return $token_setting->value;
		}

		return null;
	}

	/**
	 * Extract the site ID from the JWT token.
	 *
	 * @param string|null $token The JWT token. Defaults to site token.
	 * @return string|null The site ID or null if not found.
	 */
	public static function get_site_id( $token = null ) {
		$token = $token ?? self::get_site_token();

		if ( empty( $token ) ) {
			return null;
		}

		$payload = Jwt::decode_payload( $token );

		return $payload['site_id'] ?? null;
	}

	/**
	 * Get the base API URL for Create Studio.
	 *
	 * @return string The API base URL.
	 */
	public static function get_api_url() {
		return Plugin::$services_api_url;
	}

	/**
	 * Consecutive failures that open the circuit breaker.
	 */
	const BREAKER_THRESHOLD = 3;

	/**
	 * Seconds the breaker stays open before one half-open probe is allowed.
	 */
	const BREAKER_COOLDOWN = 120;

	/**
	 * Seconds a half-open probe reserves the single probe slot.
	 */
	const BREAKER_PROBE_WINDOW = 30;

	/**
	 * Transient holding the breaker state.
	 */
	const BREAKER_TRANSIENT = 'mv_create_studio_breaker';

	/**
	 * Hard cap on retries for an idempotent GET, whatever the caller asks for.
	 */
	const MAX_RETRIES = 2;

	/**
	 * Make an HTTP request to Create Studio API.
	 *
	 * Every plugin-to-Studio call goes through here so it shares one timeout /
	 * retry / negative-cache / circuit-breaker policy and one health record.
	 *
	 * Supported $options (all optional; defaults keep the historic behaviour):
	 * - timeout     (int)    Seconds. Default DEFAULT_TIMEOUT.
	 * - retries     (int)    Extra attempts after a transport failure. GET only
	 *                        (ignored for any other method), capped at
	 *                        MAX_RETRIES, with a short linear backoff. Worst
	 *                        case is timeout * (1 + retries) plus the backoff.
	 * - failure_ttl (int)    Seconds to remember a failed call (transport error
	 *                        or 5xx) per method+URL; repeat calls inside the
	 *                        window return a `studio_unavailable` WP_Error
	 *                        without touching the network.
	 * - critical    (bool)   Default true. Non-critical calls are short-circuited
	 *                        while the circuit breaker is open. Connect,
	 *                        disconnect, password reset and webhook calls stay
	 *                        critical and are never short-circuited.
	 * - auth        (bool)   Default true. False sends no Authorization header
	 *                        and does not require a site token.
	 * - headers     (array)  Extra request headers.
	 * - base_url    (string) Override the API base (tests / scraper override).
	 * - record_health (bool) Default true. False keeps the call out of the
	 *                        Studio_Health history (high-volume or reader-
	 *                        triggered calls: feeds, scraper, unit conversion).
	 * - trip_breaker (bool)  Default true. False keeps this call's failures from
	 *                        counting toward the circuit breaker, for endpoints
	 *                        whose 5xx/timeouts reflect a third party rather than
	 *                        Studio (the scraper relays the target site's errors).
	 *
	 * @param string $method   HTTP method (GET, POST, DELETE).
	 * @param string $endpoint API endpoint path.
	 * @param array  $body     Request body data.
	 * @param string $token    Authorization token. Defaults to site token.
	 * @param array  $options  Optional request options, see above.
	 * @return array|\WP_Error Response array with 'success', 'data', 'status_code', 'headers' keys, or \WP_Error.
	 */
	public static function request( $method, $endpoint, $body = [], $token = null, $options = [] ) {
		$options = is_array( $options ) ? $options : [];
		$method  = strtoupper( $method );
		$auth    = ! isset( $options['auth'] ) || $options['auth'];

		$headers = [];
		if ( $auth ) {
			$token = $token ?? self::get_site_token();

			if ( empty( $token ) ) {
				return new \WP_Error(
					'no_token',
					__( 'Site is not connected to Create Studio', 'mediavine-create' ),
					[ 'status' => 401 ]
				);
			}

			$headers['Authorization'] = 'Bearer ' . $token;
		}

		$headers['Content-Type'] = 'application/json';
		if ( ! empty( $options['headers'] ) && is_array( $options['headers'] ) ) {
			$headers = array_merge( $headers, $options['headers'] );
		}

		$base_url = ! empty( $options['base_url'] ) ? $options['base_url'] : self::get_api_url();
		$url      = $base_url . $endpoint;

		$args = [
			'method'  => $method,
			'headers' => $headers,
			'timeout' => ! empty( $options['timeout'] ) ? $options['timeout'] : self::DEFAULT_TIMEOUT,
		];

		// Disable SSL verification for local .test domains (Caddy local CA).
		if ( str_contains( $url, '.test/' ) ) {
			$args['sslverify'] = false;
		}

		if ( ! empty( $body ) && in_array( $method, [ 'POST', 'PUT', 'PATCH' ], true ) ) {
			$args['body'] = wp_json_encode( $body );
		}

		$critical    = ! isset( $options['critical'] ) || $options['critical'];
		$record      = ! isset( $options['record_health'] ) || $options['record_health'];
		$trip        = ! isset( $options['trip_breaker'] ) || $options['trip_breaker'];
		$failure_ttl = ! empty( $options['failure_ttl'] ) ? (int) $options['failure_ttl'] : 0;
		$fail_key    = 'mv_create_studio_fail_' . md5( $method . $url );

		// Negative cache: a recent failure for this exact call is not re-paid.
		if ( $failure_ttl > 0 && get_transient( $fail_key ) ) {
			return self::unavailable_error( 'recent_failure' );
		}

		// Circuit breaker: only non-critical calls are ever short-circuited.
		if ( ! $critical && ! self::breaker_allows_request() ) {
			return self::unavailable_error( 'circuit_open' );
		}

		$retries = 'GET' === $method && ! empty( $options['retries'] ) ? min( (int) $options['retries'], self::MAX_RETRIES ) : 0;
		$attempt = 0;

		do {
			$started  = microtime( true );
			$response = wp_remote_request( $url, $args );
			$latency  = (int) round( ( microtime( true ) - $started ) * 1000 );

			if ( ! is_wp_error( $response ) || $attempt >= $retries ) {
				break;
			}

			// Each failed attempt is part of the health record, then back off briefly.
			if ( $record ) {
				Studio_Health::record( $endpoint, 'failed', 0, $latency );
			}
			++$attempt;

			/**
			 * Filters the pause (milliseconds) before retrying an idempotent GET.
			 *
			 * @param int $milliseconds Default 200 * attempt number.
			 * @param int $attempt      Retry number, starting at 1.
			 */
			$pause = (int) apply_filters( 'cre_create_studio_retry_backoff_ms', 200 * $attempt, $attempt );
			if ( $pause > 0 ) {
				usleep( $pause * 1000 );
			}
		} while ( true );

		if ( is_wp_error( $response ) ) {
			self::note_outcome( $endpoint, false, 'failed', 0, $latency, $failure_ttl, $fail_key, $record, $trip );
			return $response;
		}

		$status_code = (int) wp_remote_retrieve_response_code( $response );
		$body_raw    = wp_remote_retrieve_body( $response );
		$data        = json_decode( $body_raw, true );

		// 5xx means Studio itself is struggling; 4xx is a healthy answer.
		$server_error = $status_code >= 500;
		self::note_outcome(
			$endpoint,
			! $server_error,
			$server_error ? 'server_error' : ( $status_code >= 400 ? 'http_error' : 'ok' ),
			$status_code,
			$latency,
			$failure_ttl,
			$fail_key,
			$record,
			$trip
		);

		return [
			'success'     => $status_code >= 200 && $status_code < 300,
			'data'        => $data,
			'status_code' => $status_code,
			'headers'     => wp_remote_retrieve_headers( $response ),
		];
	}

	/**
	 * Build the WP_Error returned when a call is short-circuited locally.
	 *
	 * @param string $reason 'circuit_open' or 'recent_failure'.
	 * @return \WP_Error
	 */
	private static function unavailable_error( $reason ) {
		return new \WP_Error(
			'studio_unavailable',
			__( 'Create Studio is temporarily unreachable.', 'mediavine-create' ),
			[
				'status' => 503,
				'reason' => $reason,
			]
		);
	}

	/**
	 * Record a finished call: health history, breaker counters, negative cache.
	 *
	 * @param string $endpoint    Endpoint path.
	 * @param bool   $healthy     False for transport failures and 5xx.
	 * @param string $outcome     Health outcome label.
	 * @param int    $status_code HTTP status (0 for transport failures).
	 * @param int    $latency     Milliseconds.
	 * @param int    $failure_ttl Negative-cache seconds, 0 for none.
	 * @param string $fail_key    Negative-cache transient name.
	 * @param bool   $record      Whether to add the call to the health history.
	 * @param bool   $trip        Whether a failure counts toward the breaker.
	 * @return void
	 */
	private static function note_outcome( $endpoint, $healthy, $outcome, $status_code, $latency, $failure_ttl, $fail_key, $record = true, $trip = true ) {
		if ( $record ) {
			Studio_Health::record( $endpoint, $outcome, $status_code, $latency );
		}

		if ( $healthy ) {
			delete_transient( self::BREAKER_TRANSIENT );
			if ( $failure_ttl > 0 ) {
				delete_transient( $fail_key );
			}
			return;
		}

		if ( $trip ) {
			$state = self::get_breaker_state();
			++$state['failures'];
			$state['probe_until'] = 0;
			if ( $state['failures'] >= self::BREAKER_THRESHOLD ) {
				$state['opened_at'] = time();
			}
			set_transient( self::BREAKER_TRANSIENT, $state, DAY_IN_SECONDS );
		}

		if ( $failure_ttl > 0 ) {
			set_transient( $fail_key, 1, $failure_ttl );
		}
	}

	/**
	 * Current breaker state.
	 *
	 * @return array{failures:int,opened_at:int,probe_until:int}
	 */
	public static function get_breaker_state() {
		$state = get_transient( self::BREAKER_TRANSIENT );
		$state = is_array( $state ) ? $state : [];

		return [
			'failures'    => isset( $state['failures'] ) ? (int) $state['failures'] : 0,
			'opened_at'   => isset( $state['opened_at'] ) ? (int) $state['opened_at'] : 0,
			'probe_until' => isset( $state['probe_until'] ) ? (int) $state['probe_until'] : 0,
		];
	}

	/**
	 * Whether the breaker is currently open (cool-down or probe in flight).
	 *
	 * @return bool
	 */
	public static function is_breaker_open() {
		$state = self::get_breaker_state();

		return $state['failures'] >= self::BREAKER_THRESHOLD;
	}

	/**
	 * Decide whether a non-critical call may go out.
	 *
	 * Closed: always. Open: no until the cool-down passes, then exactly one
	 * half-open probe at a time (the slot is reserved for BREAKER_PROBE_WINDOW).
	 * A probe success resets the breaker; a failure re-opens it.
	 *
	 * @return bool
	 */
	private static function breaker_allows_request() {
		$state = self::get_breaker_state();

		if ( $state['failures'] < self::BREAKER_THRESHOLD ) {
			return true;
		}

		$now = time();

		if ( $now < $state['opened_at'] + self::BREAKER_COOLDOWN ) {
			return false;
		}

		if ( $now < $state['probe_until'] ) {
			return false;
		}

		$state['probe_until'] = $now + self::BREAKER_PROBE_WINDOW;
		set_transient( self::BREAKER_TRANSIENT, $state, DAY_IN_SECONDS );

		return true;
	}

	/**
	 * Disconnect user from Create Studio.
	 *
	 * DELETE /api/sites/{site_id}/users/verify
	 * Uses user token for authentication.
	 *
	 * @param string $user_token The user-specific API token.
	 * @return array|\WP_Error Response data or \WP_Error.
	 */
	public static function disconnect_user( $user_token ) {
		$site_id = self::get_site_id();

		if ( empty( $site_id ) ) {
			return new \WP_Error(
				'no_site_id',
				__( 'Could not determine site ID from token', 'mediavine-create' ),
				[ 'status' => 400 ]
			);
		}

		$endpoint = '/sites/' . $site_id . '/users/verify';

		return self::request( 'DELETE', $endpoint, [], $user_token );
	}

	/**
	 * Create a link session for redirect-based user verification.
	 *
	 * POST /sites/{site_id}/auth/link
	 *
	 * @param string $return_url The WP admin URL to redirect back to.
	 * @return array|\WP_Error Response data or \WP_Error.
	 */
	public static function create_link_session( $return_url ) {
		$site_id = self::get_site_id();

		if ( empty( $site_id ) ) {
			return new \WP_Error(
				'no_site_id',
				__( 'Could not determine site ID from token', 'mediavine-create' ),
				[ 'status' => 400 ]
			);
		}

		$endpoint = '/sites/' . $site_id . '/auth/link';

		return self::request(
			'POST',
			$endpoint,
			[
				'return_url' => $return_url,
			]
		);
	}

	/**
	 * Exchange a completed link session for the user token.
	 *
	 * POST /sites/{site_id}/auth/link/exchange
	 *
	 * @param string $session_id The link session ID.
	 * @return array|\WP_Error Response data or \WP_Error.
	 */
	public static function exchange_link_session( $session_id ) {
		$site_id = self::get_site_id();

		if ( empty( $site_id ) ) {
			return new \WP_Error(
				'no_site_id',
				__( 'Could not determine site ID from token', 'mediavine-create' ),
				[ 'status' => 400 ]
			);
		}

		$endpoint = '/sites/' . $site_id . '/auth/link/exchange';

		return self::request(
			'POST',
			$endpoint,
			[
				'session_id' => $session_id,
			]
		);
	}

	/**
	 * Self-serve switch between the two free ad tiers (free <-> free-plus).
	 *
	 * POST /sites/subscription-tier — authenticated with the site token. Create
	 * Studio only accepts free and free-plus here; a paid plan or live trial is
	 * managed through Create Studio billing (Stripe), not this endpoint.
	 *
	 * @param string $tier    Target tier: 'free' or 'free-plus'.
	 * @param array  $options Optional request() options; the inline admin sync
	 *                        passes its short timeout and critical => false.
	 * @return array|\WP_Error Response array or \WP_Error.
	 */
	public static function set_subscription_tier( $tier, $options = [] ) {
		return self::request( 'POST', '/sites/subscription-tier', [ 'tier' => $tier ], null, $options );
	}

	/**
	 * Generate SSO URL for user to access Create Studio.
	 *
	 * POST /api/auth/sso
	 * Uses user token for authentication.
	 *
	 * @param string      $user_token The user-specific API token.
	 * @param string|null $return_url Optional return URL path within Create Studio.
	 * @return array|\WP_Error Response data or \WP_Error.
	 */
	public static function generate_sso_url( $user_token, $return_url = null ) {
		// Build default return URL if not provided
		if ( empty( $return_url ) ) {
			$return_url = '/admin';
		}

		$body = [];
		if ( ! empty( $return_url ) ) {
			$body['return_url'] = $return_url;
		}

		return self::request( 'POST', '/auth/sso', $body, $user_token );
	}

	/**
	 * Resend Studio email verification for a linked user.
	 *
	 * POST /auth/resend-site-user-verification
	 * Uses user token for authentication.
	 *
	 * @param string $user_token The user-specific API token.
	 * @return array|\WP_Error Response data or \WP_Error.
	 */
	public static function resend_email_verification( $user_token ) {
		return self::request( 'POST', '/auth/resend-site-user-verification', [], $user_token );
	}

	/**
	 * Check the current email verification status from Studio.
	 *
	 * GET /auth/resend-site-user-verification
	 * Uses user token for authentication.
	 *
	 * @param string $user_token The user-specific API token.
	 * @return array|\WP_Error Response data or \WP_Error.
	 */
	public static function check_email_verification_status( $user_token ) {
		return self::request( 'GET', '/auth/resend-site-user-verification', [], $user_token );
	}

	/**
	 * Check site connection status with Create Studio.
	 *
	 * GET /sites/status
	 * Uses the site JWT token for authentication.
	 *
	 * @param int|null $timeout  Optional request timeout in seconds. Defaults to DEFAULT_TIMEOUT.
	 * @param bool     $critical Default true. Only the automatic admin_init pull
	 *                           passes false, so an open breaker skips it; manual
	 *                           sync, connect and trial-end checks always go out.
	 * @return array|false Array with 'connected', 'subscription_tier', 'site_id',
	 *                     'payment_failed', 'grace_until', 'cancel_at_period_end',
	 *                     'current_period_end', 'promos' keys, or false on failure.
	 */
	public static function check_site_status( $timeout = null, $critical = true ) {
		$options = [ 'critical' => (bool) $critical ];
		if ( is_int( $timeout ) && $timeout > 0 ) {
			$options['timeout'] = $timeout;
		}
		// CS-84: Studio moves Sites.url to this address when it differs (same apex
		// only). Rows registered with site_url() (WP core in a subfolder) otherwise
		// point every Studio→site REST call at a folder that 404s.
		$endpoint = '/sites/status?home_url=' . rawurlencode( home_url() );
		$response = self::request( 'GET', $endpoint, [], null, $options );

		if ( is_wp_error( $response ) ) {
			return false;
		}

		if ( empty( $response['success'] ) || empty( $response['data'] ) ) {
			return false;
		}

		$data = $response['data'];

		return [
			'connected'                    => ! empty( $data['connected'] ),
			'subscription_tier'            => isset( $data['subscription_tier'] ) ? $data['subscription_tier'] : 'free',
			'site_id'                      => isset( $data['site_id'] ) ? (int) $data['site_id'] : 0,
			'site_url'                     => isset( $data['site_url'] ) ? $data['site_url'] : '',
			'site_name'                    => isset( $data['site_name'] ) ? $data['site_name'] : '',
			'active_paid_count'            => isset( $data['active_paid_count'] ) ? (int) $data['active_paid_count'] : 0,
			'total_site_count'             => isset( $data['total_site_count'] ) ? (int) $data['total_site_count'] : 1,
			// True when another of the owner's sites has an active Pro Pass and
			// the owner has more than one site (50% off Pro Pass for this site).
			// An older Studio omits the key: not eligible.
			'multi_site_discount_eligible' => ! empty( $data['multi_site_discount_eligible'] ),
			'is_trialing'                  => ! empty( $data['is_trialing'] ),
			'trial_days_remaining'         => isset( $data['trial_days_remaining'] ) ? (int) $data['trial_days_remaining'] : 0,
			'trial_end'                    => isset( $data['trial_end'] ) ? $data['trial_end'] : '',
			// What the subscription is billed on (what a trial converts to).
			'plan_tier'                    => isset( $data['plan_tier'] ) ? $data['plan_tier'] : '',
			'plan_interval'                => isset( $data['plan_interval'] ) ? $data['plan_interval'] : '',
			'trial_extensions'             => isset( $data['trial_extensions'] ) ? $data['trial_extensions'] : [],
			'trial_eligible'               => ! empty( $data['trial_eligible'] ),
			// Dunning grace (CRE-295 / create-studio CS-27). A failed renewal
			// KEEPS its paid tier for the grace window, so `payment_failed` is a
			// nag signal, never a downgrade — the tier above is already correct.
			'payment_failed'               => ! empty( $data['payment_failed'] ),
			'grace_until'                  => isset( $data['grace_until'] ) && is_string( $data['grace_until'] ) ? $data['grace_until'] : '',
			'grace_days_remaining'         => isset( $data['grace_days_remaining'] ) ? (int) $data['grace_days_remaining'] : 0,
			// Pending cancellation (create-studio CS-26). The subscriber keeps the
			// paid tier above until `current_period_end`, so like the dunning
			// fields this is a heads-up signal, never a downgrade. Studio always
			// sends both keys; the period end is null when there is no subscription.
			'cancel_at_period_end'         => ! empty( $data['cancel_at_period_end'] ),
			'current_period_end'           => isset( $data['current_period_end'] ) && is_string( $data['current_period_end'] ) ? $data['current_period_end'] : '',
			// Why a plan or trial ended; null (or an older Studio) is none.
			'ended_reason'                 => isset( $data['ended_reason'] ) && is_string( $data['ended_reason'] ) ? $data['ended_reason'] : '',
			// Feature promos lending Pro features to everyone until ends_at
			// (GateKeeper::sanitize_promos()). An older Studio omits the key: none.
			'promos'                       => isset( $data['promos'] ) && is_array( $data['promos'] ) ? $data['promos'] : [],
		];
	}

	/**
	 * Whether Create Studio has Interactive Mode on for a site on a plan where
	 * the publisher controls it.
	 *
	 * Reads the public config the reader's card uses. On is also Studio's
	 * default, so true means "no opt-out recorded", not "turned on".
	 *
	 * @param string   $site_url The site's address in Create Studio.
	 * @param int|null $timeout  Optional request timeout in seconds.
	 * @return bool|null Null when Studio gives no clear answer: a failed request,
	 *                   or a (cached) config for a plan without that control.
	 */
	public static function is_interactive_mode_on( $site_url, $timeout = null ) {
		if ( empty( $site_url ) ) {
			return null;
		}

		$options = [
			'auth'     => false,
			'critical' => false,
		];
		if ( is_int( $timeout ) && $timeout > 0 ) {
			$options['timeout'] = $timeout;
		}

		$response = self::request( 'POST', '/site-config', [ 'siteUrl' => $site_url ], null, $options );
		$data     = ! is_wp_error( $response ) && ! empty( $response['success'] ) && isset( $response['data'] ) ? $response['data'] : [];
		$config   = isset( $data['config'] ) && is_array( $data['config'] ) ? $data['config'] : [];

		if ( ! isset( $config['showInteractiveMode'], $config['subscriptionTier'] ) ) {
			return null;
		}

		$tier = 'trial' === $config['subscriptionTier'] ? GateKeeper::resolve_trial_tier() : GateKeeper::normalize_tier( $config['subscriptionTier'] );
		if ( GateKeeper::TIER_FREE_PLUS === $tier || ! GateKeeper::tier_allows( $tier, GateKeeper::FEATURE_INTERACTIVE_MODE ) ) {
			return null;
		}

		return true === $config['showInteractiveMode'];
	}

	/**
	 * Extend the trial by completing an onboarding step.
	 *
	 * POST /subscriptions/trial-extend
	 *
	 * @param string $step The onboarding step identifier.
	 * @return array|\WP_Error Response data or \WP_Error.
	 */
	public static function extend_trial( $step ) {
		$site_id = self::get_site_id();
		if ( empty( $site_id ) ) {
			return new \WP_Error( 'no_site_id', 'Site is not connected' );
		}

		return self::request( 'POST', '/subscriptions/trial-extend', [
			'siteId' => $site_id,
			'step'   => $step,
		] );
	}

	/**
	 * Ask Create Studio to connect this site in the background.
	 *
	 * POST /sites/auto-connect
	 * Unauthenticated: the site has no token yet. Create Studio proves the site
	 * by posting the connect token back to /site-connect/callback before it
	 * answers, so this call blocks until that round trip is done.
	 *
	 * @param array $body site_url, connect_token, email, firstname, lastname, tos_accepted.
	 * @return array|\WP_Error Response array with 'success', 'data', 'status_code' keys, or \WP_Error.
	 */
	public static function auto_connect( $body ) {
		return self::request(
			'POST',
			'/sites/auto-connect',
			$body,
			null,
			[
				'auth'    => false,
				'timeout' => self::AUTO_CONNECT_TIMEOUT,
			]
		);
	}

	/**
	 * Check if the site is connected to Create Studio.
	 *
	 * @return bool True if site has a valid API token.
	 */
	public static function is_site_connected() {
		return ! empty( self::get_site_token() );
	}

	/**
	 * Get Create Studio base URL for user-facing links.
	 *
	 * @return string The Create Studio base URL.
	 */
	public static function get_studio_base_url() {
		return Plugin::$create_studio_base_url;
	}

}
