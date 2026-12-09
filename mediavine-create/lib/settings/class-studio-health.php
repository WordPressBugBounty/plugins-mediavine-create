<?php
/**
 * Create Studio connection health record.
 *
 * Keeps a rolling window of the most recent plugin-to-Studio calls (written by
 * Create_Studio_Client) and surfaces it in WP Site Health.
 *
 * @package Create
 */

namespace Mediavine\Create;

/**
 * Rolling health record for Create Studio calls.
 */
class Studio_Health {

	/**
	 * Option holding `[ 'state' => string, 'history' => array ]` (never autoloaded).
	 */
	const OPTION = 'mv_create_studio_health';

	/**
	 * Number of calls kept in the rolling window.
	 */
	const WINDOW = 20;

	/**
	 * Consecutive failed calls that flip the state to unhealthy.
	 */
	const UNHEALTHY_AFTER = 3;

	const STATE_HEALTHY   = 'healthy';
	const STATE_UNHEALTHY = 'unhealthy';

	/**
	 * Outcomes that count as a failure (Studio unreachable or erroring).
	 *
	 * @var string[]
	 */
	private static $failure_outcomes = [ 'failed', 'server_error' ];

	/**
	 * Register Site Health hooks.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'site_status_tests', [ __CLASS__, 'register_test' ] );
		add_filter( 'debug_information', [ __CLASS__, 'debug_information' ] );
	}

	/**
	 * Read the stored record.
	 *
	 * @return array{state:string,history:array}
	 */
	private static function read() {
		$stored = get_option( self::OPTION, [] );
		$stored = is_array( $stored ) ? $stored : [];

		return [
			'state'   => isset( $stored['state'] ) && self::STATE_UNHEALTHY === $stored['state'] ? self::STATE_UNHEALTHY : self::STATE_HEALTHY,
			'history' => isset( $stored['history'] ) && is_array( $stored['history'] ) ? $stored['history'] : [],
		];
	}

	/**
	 * Record one call. Logs only when the healthy/unhealthy state flips.
	 *
	 * @param string $endpoint  Endpoint path (query string is dropped).
	 * @param string $outcome   ok | http_error | server_error | failed.
	 * @param int    $http_code HTTP status, 0 for transport failures.
	 * @param int    $latency   Milliseconds.
	 * @return void
	 */
	public static function record( $endpoint, $outcome, $http_code, $latency ) {
		$record   = self::read();
		$previous = $record['state'];

		$path                = strtok( (string) $endpoint, '?' );
		$record['history'][] = [
			'endpoint'   => false === $path ? '' : $path,
			'outcome'    => $outcome,
			'http_code'  => (int) $http_code,
			'latency_ms' => (int) $latency,
			'ts'         => time(),
		];
		$record['history']   = array_slice( $record['history'], -self::WINDOW );

		$record['state'] = self::derive_state( $record['history'] );

		// Autoload = false: this is written on request paths and never needed early.
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $record, '', false );
		} else {
			update_option( self::OPTION, $record, false );
		}

		if ( $record['state'] !== $previous ) {
			if ( self::STATE_UNHEALTHY === $record['state'] ) {
				Help::log( 'Create Studio connection became unhealthy (' . self::UNHEALTHY_AFTER . ' consecutive failures, last: ' . $path . ').' );
			} else {
				Help::log( 'Create Studio connection recovered.' );
			}
		}
	}

	/**
	 * Unhealthy when the latest UNHEALTHY_AFTER calls all failed.
	 *
	 * @param array $history History entries, oldest first.
	 * @return string
	 */
	private static function derive_state( array $history ) {
		$tail = array_slice( $history, -self::UNHEALTHY_AFTER );

		if ( count( $tail ) < self::UNHEALTHY_AFTER ) {
			return self::STATE_HEALTHY;
		}

		foreach ( $tail as $entry ) {
			if ( ! in_array( $entry['outcome'], self::$failure_outcomes, true ) ) {
				return self::STATE_HEALTHY;
			}
		}

		return self::STATE_UNHEALTHY;
	}

	/**
	 * Recorded calls, oldest first.
	 *
	 * @return array
	 */
	public static function get_history() {
		return self::read()['history'];
	}

	/**
	 * Current state.
	 *
	 * @return string self::STATE_HEALTHY|self::STATE_UNHEALTHY
	 */
	public static function get_state() {
		return self::read()['state'];
	}

	/**
	 * Register the Site Health test (direct, no async).
	 *
	 * @param array $tests Existing tests.
	 * @return array
	 */
	public static function register_test( $tests ) {
		$tests['direct']['mv_create_studio_connection'] = [
			'label' => __( 'Create Studio connection', 'mediavine-create' ),
			'test'  => [ __CLASS__, 'run_test' ],
		];

		return $tests;
	}

	/**
	 * Site Health test result.
	 *
	 * @return array
	 */
	public static function run_test() {
		$unhealthy = self::STATE_UNHEALTHY === self::get_state() || Create_Studio_Client::is_breaker_open();

		$result = [
			'label'       => __( 'Create can reach Create Studio', 'mediavine-create' ),
			'status'      => 'good',
			'badge'       => [
				'label' => __( 'Create', 'mediavine-create' ),
				'color' => 'blue',
			],
			'description' => '<p>' . esc_html__( 'Recent requests from this site to Create Studio succeeded.', 'mediavine-create' ) . '</p>',
			'actions'     => '',
			'test'        => 'mv_create_studio_connection',
		];

		if ( $unhealthy ) {
			$result['label']       = __( 'Create cannot reach Create Studio', 'mediavine-create' );
			$result['status']      = 'recommended';
			$result['description'] = '<p>' . esc_html__( 'Several recent requests to Create Studio failed. Background features (tips, announcements, plan sync) pause themselves and retry automatically. Cards keep working.', 'mediavine-create' ) . '</p>';
		}

		return $result;
	}

	/**
	 * Add a Create Studio panel to Tools > Site Health > Info.
	 *
	 * @param array $info Existing debug sections.
	 * @return array
	 */
	public static function debug_information( $info ) {
		$fields = [
			'state'   => [
				'label' => __( 'Connection state', 'mediavine-create' ),
				'value' => Create_Studio_Client::is_breaker_open()
					? __( 'unhealthy (paused non-critical calls)', 'mediavine-create' )
					: self::get_state(),
			],
			'breaker' => [
				'label' => __( 'Consecutive failures', 'mediavine-create' ),
				'value' => (string) Create_Studio_Client::get_breaker_state()['failures'],
			],
		];

		foreach ( array_reverse( self::get_history() ) as $i => $entry ) {
			$fields[ 'call_' . $i ] = [
				'label' => gmdate( 'Y-m-d H:i:s', (int) $entry['ts'] ) . ' UTC',
				'value' => sprintf( '%s %s %s (%d ms)', $entry['endpoint'], $entry['outcome'], $entry['http_code'] ? $entry['http_code'] : '-', $entry['latency_ms'] ),
			];
		}

		$info['mv_create_studio'] = [
			'label'  => __( 'Create Studio connection', 'mediavine-create' ),
			'fields' => $fields,
		];

		return $info;
	}
}
