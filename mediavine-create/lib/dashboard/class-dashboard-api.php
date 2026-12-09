<?php
namespace Mediavine\Create;

/**
 * Dashboard API - REST endpoints for the Create Dashboard.
 *
 * @package Create
 */
class Dashboard_API {

	/**
	 * API route namespace.
	 *
	 * @var string
	 */
	private $api_route = 'mv-create';

	/**
	 * API version.
	 *
	 * @var string
	 */
	private $api_version = 'v1';

	/**
	 * Initialize the Dashboard API.
	 */
	public function init() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
		add_action( Plugin::PLUGIN_DOMAIN . '_plugin_updated', [ __CLASS__, 'record_updated_from' ], 20 );
	}

	/**
	 * Option holding the version the site last updated from. Unset on a fresh
	 * install, so the release notes never open on their own there.
	 */
	const OPTION_UPDATED_FROM = 'mv_create_release_notes_updated_from';

	/**
	 * User meta holding the plugin version whose release notes this user last saw.
	 */
	const USER_META_RELEASE_NOTES_SEEN = 'mv_create_release_notes_seen';

	/**
	 * User meta holding the newest minor ("3.2") whose Settings "What's New"
	 * page this user was landed on, so Settings opens there only once.
	 */
	const USER_META_SETTINGS_LANDED = 'cre_create_settings_landed';

	/**
	 * User meta holding the minor ("3.2") whose header "What's new" pill this
	 * user dismissed. Only hides the pill; the notes stay unseen.
	 */
	const USER_META_PILL_DISMISSED = 'cre_create_whats_new_pill_dismissed';

	/**
	 * Remember the version an update came from, so the dashboard can open the
	 * release notes once for each user after it. Only an update into a new
	 * minor replaces it: a later patch (3.2.0 → 3.2.1) must not overwrite
	 * 3.1.5 with 3.2.0, or users who haven't visited yet would never see the
	 * 3.2 notes open.
	 *
	 * @param string $last_version The previously installed version. Equals the
	 *                             current version on a fresh install.
	 * @return void
	 */
	public static function record_updated_from( $last_version ) {
		$last_version = (string) $last_version;
		if ( '' === $last_version || version_compare( $last_version, Plugin::VERSION, '>=' ) ) {
			return;
		}
		if ( self::minor_of( $last_version ) === self::minor_of( Plugin::VERSION ) ) {
			return;
		}
		update_option( self::OPTION_UPDATED_FROM, $last_version, false );
	}

	/**
	 * "3.2.1" → "3.2".
	 *
	 * @param string $version Dotted version.
	 * @return string
	 */
	private static function minor_of( $version ) {
		return implode( '.', array_slice( explode( '.', (string) $version ), 0, 2 ) );
	}

	/**
	 * Release-notes state for the current user, localized for the admin.
	 *
	 * @return array{seen: string, updated_from: string, manage: bool, settings_landed: string, pill_dismissed: string}
	 */
	public static function release_notes_state() {
		return [
			'seen'            => (string) get_user_meta( get_current_user_id(), self::USER_META_RELEASE_NOTES_SEEN, true ),
			'updated_from'    => (string) get_option( self::OPTION_UPDATED_FROM, '' ),
			// Feature links go to Settings, which needs manage_options.
			'manage'          => current_user_can( 'manage_options' ),
			'settings_landed' => (string) get_user_meta( get_current_user_id(), self::USER_META_SETTINGS_LANDED, true ),
			'pill_dismissed'  => (string) get_user_meta( get_current_user_id(), self::USER_META_PILL_DISMISSED, true ),
		];
	}

	/**
	 * Mark the current version's release notes as seen by the current user.
	 *
	 * @return \WP_REST_Response
	 */
	public function mark_release_notes_seen() {
		update_user_meta( get_current_user_id(), self::USER_META_RELEASE_NOTES_SEEN, Plugin::VERSION );
		return new \WP_REST_Response( [ 'seen' => Plugin::VERSION ], 200 );
	}

	/**
	 * Remember that the current user was landed on Settings' "What's New" page
	 * for a minor (e.g. "3.2"), so it happens once.
	 *
	 * @param \WP_REST_Request $request Request with `minor`.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function mark_settings_landed( $request ) {
		$minor = (string) $request->get_param( 'minor' );
		if ( ! preg_match( '/^\d+\.\d+$/', $minor ) ) {
			return new \WP_Error( 'cre_invalid_minor', __( 'Invalid version.', 'mediavine-create' ), [ 'status' => 400 ] );
		}
		update_user_meta( get_current_user_id(), self::USER_META_SETTINGS_LANDED, $minor );
		return new \WP_REST_Response( [ 'settings_landed' => $minor ], 200 );
	}

	/**
	 * Remember that the current user dismissed the header "What's new" pill for
	 * a minor (e.g. "3.2"). The release notes stay unseen.
	 *
	 * @param \WP_REST_Request $request Request with `minor`.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function dismiss_whats_new_pill( $request ) {
		$minor = (string) $request->get_param( 'minor' );
		if ( ! preg_match( '/^\d+\.\d+$/', $minor ) ) {
			return new \WP_Error( 'cre_invalid_minor', __( 'Invalid version.', 'mediavine-create' ), [ 'status' => 400 ] );
		}
		update_user_meta( get_current_user_id(), self::USER_META_PILL_DISMISSED, $minor );
		return new \WP_REST_Response( [ 'pill_dismissed' => $minor ], 200 );
	}

	/**
	 * Register REST API routes.
	 */
	public function register_routes() {
		$namespace = $this->api_route . '/' . $this->api_version;

		register_rest_route(
			$namespace, '/dashboard/stats', [
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'get_stats' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

		register_rest_route(
			$namespace, '/dashboard/checklist', [
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'get_checklist' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'update_checklist' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

		register_rest_route(
			$namespace, '/dashboard/achievements', [
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'get_achievements' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

		register_rest_route(
			$namespace, '/dashboard/tips', [
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'get_tips' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

		register_rest_route(
			$namespace, '/dashboard/tips/dismiss', [
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'dismiss_tip' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

		register_rest_route(
			$namespace, '/dashboard/release-notes/seen', [
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'mark_release_notes_seen' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

		register_rest_route(
			$namespace, '/dashboard/release-notes/settings-landed', [
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'mark_settings_landed' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'admin' ],
				],
			]
		);

		register_rest_route(
			$namespace, '/dashboard/release-notes/pill-dismissed', [
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'dismiss_whats_new_pill' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

		register_rest_route(
			$namespace, '/dashboard/broadcasts', [
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'get_broadcasts' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

		register_rest_route(
			$namespace, '/dashboard/broadcasts/dismiss', [
				[
					'methods'             => 'POST',
					'callback'            => [ $this, 'dismiss_broadcast' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);
	}

	/**
	 * Get dashboard stats (card counts, review stats).
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function get_stats( $request ) {
		global $wpdb;

		$creations_table = $wpdb->prefix . 'mv_creations';
		$reviews_table   = $wpdb->prefix . 'mv_reviews';

		// Card counts by type.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
		$card_counts = $wpdb->get_results(
			"SELECT type, COUNT(*) as count FROM {$creations_table} GROUP BY type",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter

		$cards = [
			'total'  => 0,
			'recipe' => 0,
			'diy'    => 0,
			'list'   => 0,
		];

		foreach ( $card_counts as $row ) {
			if ( isset( $cards[ $row['type'] ] ) ) {
				$cards[ $row['type'] ] = (int) $row['count'];
			}
			$cards['total'] += (int) $row['count'];
		}

		// Review stats.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
		$total_reviews = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$reviews_table}" );
		$avg_rating    = (float) $wpdb->get_var( "SELECT AVG(rating) FROM {$reviews_table}" );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter

		$week_ago  = gmdate( 'Y-m-d H:i:s', strtotime( '-7 days' ) );
		$month_ago = gmdate( 'Y-m-d H:i:s', strtotime( '-30 days' ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
		$this_week = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$reviews_table} WHERE created >= %s", $week_ago )
		);
		$this_month = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$reviews_table} WHERE created >= %s", $month_ago )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter

		// Previous period for trend.
		$two_weeks_ago = gmdate( 'Y-m-d H:i:s', strtotime( '-14 days' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
		$last_week     = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$reviews_table} WHERE created >= %s AND created < %s",
				$two_weeks_ago,
				$week_ago
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter

		// Determine trend.
		$trend = 'stable';
		if ( $this_week > $last_week ) {
			$trend = 'up';
		} elseif ( $this_week < $last_week ) {
			$trend = 'down';
		}

		// Recent 5 reviews.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
		$recent = $wpdb->get_results(
			"SELECT r.id, r.rating, r.author_name AS reviewer_name, r.review_title, r.created, r.creation,
					c.title as card_title
			 FROM {$reviews_table} r
			 LEFT JOIN {$creations_table} c ON r.creation = c.id
			 ORDER BY r.created DESC
			 LIMIT 5",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter

		return new \WP_REST_Response( [
			'cards'   => $cards,
			'reviews' => [
				'total'      => $total_reviews,
				'average'    => round( $avg_rating, 1 ),
				'this_week'  => $this_week,
				'this_month' => $this_month,
				'trend'      => $trend,
				'recent'     => $recent ? $recent : [],
			],
		], 200 );
	}

	/**
	 * Get setup checklist state.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function get_checklist( $request ) {
		global $wpdb;

		$stored = get_option( 'mv_create_setup_checklist', [] );
		if ( ! is_array( $stored ) ) {
			$stored = json_decode( $stored, true );
			if ( ! is_array( $stored ) ) {
				$stored = [];
			}
		}

		$creations_table = $wpdb->prefix . 'mv_creations';

		// 1. Create a card — auto-detect if any cards exist.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
		$card_exists  = (bool) $wpdb->get_var( "SELECT 1 FROM {$creations_table} LIMIT 1" );
		$create_card  = $card_exists || ! empty( $stored['create_card'] );

		// 2. Import cards — auto-detect if any card has importer metadata.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
		$imported_exists = (bool) $wpdb->get_var(
			"SELECT 1 FROM {$creations_table} WHERE metadata LIKE '%\"import\"%' LIMIT 1"
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$import_cards    = $imported_exists || ! empty( $stored['import_cards'] );

		// 3. Auto-detect: theme has been modified (created != modified in mv_settings).
		$select_theme = false;
		$settings_table = $wpdb->prefix . 'mv_settings';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
		$card_style_row = $wpdb->get_row(
			"SELECT created, modified FROM {$settings_table} WHERE slug = 'mv_create_card_style' LIMIT 1",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( $card_style_row && $card_style_row['created'] !== $card_style_row['modified'] ) {
			$select_theme = true;
		}

		// 4. Auto-detect: colors differ from defaults.
		$primary_color   = \Mediavine\Settings::get_setting( 'mv_create_primary_color' );
		$secondary_color = \Mediavine\Settings::get_setting( 'mv_create_secondary_color' );
		$choose_colors   = ( ! empty( $primary_color ) && '#f4f4f4' !== $primary_color ) ||
						   ( ! empty( $secondary_color ) && '#333333' !== $secondary_color && '#333' !== $secondary_color );

		// 5. Auto-detect: registered for Create Studio.
		$registered = ! empty( \Mediavine\Settings::get_setting( 'mv_create_api_token' ) );

		// 6. Auto-detect: paid plan (real non-trial PAID subscription only — a
		// trial's Pro Pass effective tier must not complete this step, and
		// neither must free-plus, which is granted just by connecting).
		$has_paid_plan = GateKeeper::is_paid_subscriber();

		$items = [
			'create_card'     => $create_card,
			'import_cards'    => $import_cards,
			'select_theme'    => $select_theme || ! empty( $stored['select_theme'] ),
			'choose_colors'   => $choose_colors || ! empty( $stored['choose_colors'] ),
			'register_studio' => $registered || ! empty( $stored['register_studio'] ),
			'sign_up_pro'     => $has_paid_plan || ! empty( $stored['sign_up_pro'] ),
		];

		$completed = ! in_array( false, $items, true );

		// If all complete, ensure we mark the type_a achievement.
		if ( $completed ) {
			$achievements = get_option( 'mv_create_achievements', [] );
			if ( ! is_array( $achievements ) ) {
				$achievements = json_decode( $achievements, true );
				if ( ! is_array( $achievements ) ) {
					$achievements = [];
				}
			}
			if ( empty( $achievements['type_a']['unlocked'] ) ) {
				$achievements['type_a'] = [
					'unlocked'    => true,
					'unlocked_at' => gmdate( 'c' ),
				];
				update_option( 'mv_create_achievements', wp_json_encode( $achievements ) );
			}
		}

		return new \WP_REST_Response( [
			'items'     => $items,
			'completed' => $completed,
		], 200 );
	}

	/**
	 * Update a checklist step.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function update_checklist( $request ) {
		$step  = sanitize_text_field( $request->get_param( 'step' ) );
		$value = (bool) $request->get_param( 'value' );

		$valid_steps = [ 'create_card', 'import_cards', 'select_theme', 'choose_colors', 'register_studio', 'sign_up_pro' ];
		if ( ! in_array( $step, $valid_steps, true ) ) {
			return new \WP_REST_Response( [ 'error' => 'Invalid step' ], 400 );
		}

		$stored = get_option( 'mv_create_setup_checklist', [] );
		if ( ! is_array( $stored ) ) {
			$stored = json_decode( $stored, true );
			if ( ! is_array( $stored ) ) {
				$stored = [];
			}
		}

		$stored[ $step ] = $value;
		update_option( 'mv_create_setup_checklist', wp_json_encode( $stored ) );

		return $this->get_checklist( $request );
	}

	/**
	 * Get achievement state.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function get_achievements( $request ) {
		// TEMP: mock data for dashboard development.
		if ( defined( 'MV_CREATE_MOCK_ACHIEVEMENTS' ) && MV_CREATE_MOCK_ACHIEVEMENTS ) {
			return new \WP_REST_Response( [
				'create_er'         => [ 'tier' => 'bronze', 'count' => 221, 'unlocked_at' => '2026-01-27T00:00:00+00:00' ],
				'review_magnet'        => [ 'tier' => 'bronze', 'count' => 51, 'unlocked_at' => '2026-01-27T00:00:00+00:00' ],
				'product_pusher'          => [ 'tier' => 'bronze', 'count' => 42, 'unlocked_at' => '2026-01-27T00:00:00+00:00' ],
				'studious_creator'     => [ 'unlocked' => true, 'unlocked_at' => '2026-01-27T00:00:00+00:00' ],
				'pro_create_er'        => [ 'unlocked' => true, 'unlocked_at' => '2026-01-27T00:00:00+00:00' ],
				'type_a'       => [ 'unlocked' => true, 'unlocked_at' => '2026-01-27T00:00:00+00:00', 'count' => 6, 'total' => 6 ],
				'bougie_branding'           => [ 'unlocked' => true, 'unlocked_at' => '2026-01-27T00:00:00+00:00' ],
				'moderator'            => [ 'unlocked' => true, 'unlocked_at' => '2026-01-27T00:00:00+00:00' ],
				'amazonian'     => [ 'unlocked' => true, 'unlocked_at' => '2026-01-27T00:00:00+00:00' ],
				'global_citizen' => [ 'unlocked' => true, 'unlocked_at' => '2026-01-27T00:00:00+00:00' ],
				'homecoming'           => [ 'unlocked' => true, 'unlocked_at' => '2026-01-27T00:00:00+00:00' ],
				'jack_of_all_cards'    => [ 'unlocked' => true, 'unlocked_at' => '2026-01-27T00:00:00+00:00' ],
			], 200 );
		}

		global $wpdb;

		$creations_table = $wpdb->prefix . 'mv_creations';
		$reviews_table   = $wpdb->prefix . 'mv_reviews';

		$stored = get_option( 'mv_create_achievements', [] );
		if ( ! is_array( $stored ) ) {
			$stored = json_decode( $stored, true );
			if ( ! is_array( $stored ) ) {
				$stored = [];
			}
		}

		// Card Creator - tiered.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
		$card_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$creations_table}" );
		$card_tier  = null;
		if ( $card_count >= 1000 ) {
			$card_tier = 'gold';
		} elseif ( $card_count >= 250 ) {
			$card_tier = 'silver';
		} elseif ( $card_count >= 50 ) {
			$card_tier = 'bronze';
		}

		$stored_card      = isset( $stored['create_er'] ) ? $stored['create_er'] : [];
		$stored_card_tier = isset( $stored_card['tier'] ) ? $stored_card['tier'] : null;

		if ( $card_tier !== $stored_card_tier && null !== $card_tier ) {
			$stored['create_er'] = [
				'tier'        => $card_tier,
				'count'       => $card_count,
				'unlocked_at' => gmdate( 'c' ),
			];
		} else {
			$stored['create_er'] = array_merge(
				[ 'tier' => null, 'count' => 0, 'unlocked_at' => null ],
				$stored_card,
				[ 'count' => $card_count ]
			);
		}

		// Review Magnet - tiered.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
		$review_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$reviews_table}" );
		$review_tier  = null;
		if ( $review_count >= 1000 ) {
			$review_tier = 'gold';
		} elseif ( $review_count >= 250 ) {
			$review_tier = 'silver';
		} elseif ( $review_count >= 50 ) {
			$review_tier = 'bronze';
		}

		$stored_review      = isset( $stored['review_magnet'] ) ? $stored['review_magnet'] : [];
		$stored_review_tier = isset( $stored_review['tier'] ) ? $stored_review['tier'] : null;

		if ( $review_tier !== $stored_review_tier && null !== $review_tier ) {
			$stored['review_magnet'] = [
				'tier'        => $review_tier,
				'count'       => $review_count,
				'unlocked_at' => gmdate( 'c' ),
			];
		} else {
			$stored['review_magnet'] = array_merge(
				[ 'tier' => null, 'count' => 0, 'unlocked_at' => null ],
				$stored_review,
				[ 'count' => $review_count ]
			);
		}

		// Studio Connected - single tier.
		$registered = ! empty( \Mediavine\Settings::get_setting( 'mv_create_api_token' ) );
		if ( $registered && empty( $stored['studious_creator']['unlocked'] ) ) {
			$stored['studious_creator'] = [
				'unlocked'    => true,
				'unlocked_at' => gmdate( 'c' ),
			];
		} elseif ( ! isset( $stored['studious_creator'] ) ) {
			$stored['studious_creator'] = [ 'unlocked' => false, 'unlocked_at' => null ];
		}

		// Pro Publisher - single tier (real non-trial subscription only:
		// achievements are never re-locked, so a 14-day trial must not
		// permanently unlock it).
		$is_pro = GateKeeper::is_paid_or_free_plus_subscriber();
		if ( $is_pro && empty( $stored['pro_create_er']['unlocked'] ) ) {
			$stored['pro_create_er'] = [
				'unlocked'    => true,
				'unlocked_at' => gmdate( 'c' ),
			];
		} elseif ( ! isset( $stored['pro_create_er'] ) ) {
			$stored['pro_create_er'] = [ 'unlocked' => false, 'unlocked_at' => null ];
		}

		// Setup Complete - progress based on checklist items.
		$checklist_stored = get_option( 'mv_create_setup_checklist', [] );
		if ( ! is_array( $checklist_stored ) ) {
			$checklist_stored = json_decode( $checklist_stored, true );
			if ( ! is_array( $checklist_stored ) ) {
				$checklist_stored = [];
			}
		}

		$settings_table  = $wpdb->prefix . 'mv_settings';
		$checklist_items = [
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
			'create_card'     => (bool) $wpdb->get_var( "SELECT 1 FROM {$creations_table} LIMIT 1" ) || ! empty( $checklist_stored['create_card'] ),
			'import_cards'    => (bool) $wpdb->get_var( "SELECT 1 FROM {$creations_table} WHERE metadata LIKE '%\"import\"%' LIMIT 1" ) || ! empty( $checklist_stored['import_cards'] ),
			'select_theme'    => (bool) $wpdb->get_var( "SELECT 1 FROM {$settings_table} WHERE slug = 'mv_create_card_style' AND created != modified LIMIT 1" ) || ! empty( $checklist_stored['select_theme'] ),
			'choose_colors'   => ( ! empty( \Mediavine\Settings::get_setting( 'mv_create_primary_color' ) ) && '#f4f4f4' !== \Mediavine\Settings::get_setting( 'mv_create_primary_color' ) ) ||
								 ( ! empty( \Mediavine\Settings::get_setting( 'mv_create_secondary_color' ) ) && '#333333' !== \Mediavine\Settings::get_setting( 'mv_create_secondary_color' ) && '#333' !== \Mediavine\Settings::get_setting( 'mv_create_secondary_color' ) ) ||
								 ! empty( $checklist_stored['choose_colors'] ),
			'register_studio' => ! empty( \Mediavine\Settings::get_setting( 'mv_create_api_token' ) ) || ! empty( $checklist_stored['register_studio'] ),
			'sign_up_pro'     => GateKeeper::is_paid_subscriber() || ! empty( $checklist_stored['sign_up_pro'] ),
		];
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter

		$checklist_count = count( array_filter( $checklist_items ) );
		$checklist_total = count( $checklist_items );

		if ( ! isset( $stored['type_a'] ) ) {
			$stored['type_a'] = [ 'unlocked' => false, 'unlocked_at' => null ];
		}
		$stored['type_a']['count'] = $checklist_count;
		$stored['type_a']['total'] = $checklist_total;

		// Product Pro - tiered (10/100/250).
		$products_table = $wpdb->prefix . 'mv_products';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
		$product_count  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$products_table}" );
		$product_tier   = null;
		if ( $product_count >= 250 ) {
			$product_tier = 'gold';
		} elseif ( $product_count >= 75 ) {
			$product_tier = 'silver';
		} elseif ( $product_count >= 15 ) {
			$product_tier = 'bronze';
		}

		$stored_product      = isset( $stored['product_pusher'] ) ? $stored['product_pusher'] : [];
		$stored_product_tier = isset( $stored_product['tier'] ) ? $stored_product['tier'] : null;

		if ( $product_tier !== $stored_product_tier && null !== $product_tier ) {
			$stored['product_pusher'] = [
				'tier'        => $product_tier,
				'count'       => $product_count,
				'unlocked_at' => gmdate( 'c' ),
			];
		} else {
			$stored['product_pusher'] = array_merge(
				[ 'tier' => null, 'count' => 0, 'unlocked_at' => null ],
				$stored_product,
				[ 'count' => $product_count ]
			);
		}

		// Aesthetics - single (both primary AND secondary colors differ from defaults).
		$primary_color   = \Mediavine\Settings::get_setting( 'mv_create_primary_color' );
		$secondary_color = \Mediavine\Settings::get_setting( 'mv_create_secondary_color' );
		$colors_changed  = ( ! empty( $primary_color ) && '#f4f4f4' !== $primary_color ) &&
						   ( ! empty( $secondary_color ) && '#333333' !== $secondary_color && '#333' !== $secondary_color );
		if ( $colors_changed && empty( $stored['bougie_branding']['unlocked'] ) ) {
			$stored['bougie_branding'] = [
				'unlocked'    => true,
				'unlocked_at' => gmdate( 'c' ),
			];
		} elseif ( ! isset( $stored['bougie_branding'] ) ) {
			$stored['bougie_branding'] = [ 'unlocked' => false, 'unlocked_at' => null ];
		}

		// Moderator - single (admin edited or deleted a review).
		// The unlock is also triggered directly by the reviews API on edit/delete.
		// Here we also check if any reviews have been edited by admin.
		if ( empty( $stored['moderator']['unlocked'] ) ) {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
			$admin_edited = (int) $wpdb->get_var(
				"SELECT COUNT(*) FROM {$reviews_table} WHERE edited_by_admin = 1"
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
			if ( $admin_edited > 0 ) {
				$stored['moderator'] = [
					'unlocked'    => true,
					'unlocked_at' => gmdate( 'c' ),
				];
			}
		}
		if ( ! isset( $stored['moderator'] ) ) {
			$stored['moderator'] = [ 'unlocked' => false, 'unlocked_at' => null ];
		}

		// Amazon Connected - single (Creators API credentials configured).
		$amazon_enabled = \Mediavine\Settings::get_setting( 'mv_create_enable_amazon' );
		$creators_id    = \Mediavine\Settings::get_setting( 'mv_create_creators_credential_id' );
		$creators_sec   = \Mediavine\Settings::get_setting( 'mv_create_creators_credential_secret' );
		$amazon_tag     = \Mediavine\Settings::get_setting( 'mv_create_paapi_tag' );
		$amazonian      = ! empty( $amazon_enabled ) && ! empty( $creators_id ) &&
							 ! empty( $creators_sec ) && ! empty( $amazon_tag );
		if ( $amazonian && empty( $stored['amazonian']['unlocked'] ) ) {
			$stored['amazonian'] = [
				'unlocked'    => true,
				'unlocked_at' => gmdate( 'c' ),
			];
		} elseif ( ! isset( $stored['amazonian'] ) ) {
			$stored['amazonian'] = [ 'unlocked' => false, 'unlocked_at' => null ];
		}

		// Internationalization - single (unit conversion enabled).
		$unit_conversion = \Mediavine\Settings::get_setting( 'mv_create_enable_unit_conversion', false );
		if ( ! empty( $unit_conversion ) && empty( $stored['global_citizen']['unlocked'] ) ) {
			$stored['global_citizen'] = [
				'unlocked'    => true,
				'unlocked_at' => gmdate( 'c' ),
			];
		} elseif ( ! isset( $stored['global_citizen'] ) ) {
			$stored['global_citizen'] = [ 'unlocked' => false, 'unlocked_at' => null ];
		}

		// Homecoming - single (imported cards from another plugin).
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
		$imported_exists = (bool) $wpdb->get_var(
			"SELECT 1 FROM {$creations_table} WHERE metadata LIKE '%\"import\"%' LIMIT 1"
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		if ( $imported_exists && empty( $stored['homecoming']['unlocked'] ) ) {
			$stored['homecoming'] = [
				'unlocked'    => true,
				'unlocked_at' => gmdate( 'c' ),
			];
		} elseif ( ! isset( $stored['homecoming'] ) ) {
			$stored['homecoming'] = [ 'unlocked' => false, 'unlocked_at' => null ];
		}

		// Jack of All Cards - single (at least one of each card type: recipe, diy, list).
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
		$type_counts = $wpdb->get_results(
			"SELECT type, COUNT(*) as count FROM {$creations_table} WHERE type IN ('recipe', 'diy', 'list') GROUP BY type",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter
		$has_all_types = count( $type_counts ) >= 3;
		if ( $has_all_types && empty( $stored['jack_of_all_cards']['unlocked'] ) ) {
			$stored['jack_of_all_cards'] = [
				'unlocked'    => true,
				'unlocked_at' => gmdate( 'c' ),
			];
		} elseif ( ! isset( $stored['jack_of_all_cards'] ) ) {
			$stored['jack_of_all_cards'] = [ 'unlocked' => false, 'unlocked_at' => null ];
		}

		// Checklists Enabled - single (interactive checklists feature enabled).
		$checklists_enabled = \Mediavine\Settings::get_setting( 'mv_create_enable_checklists', false );
		if ( ! empty( $checklists_enabled ) && empty( $stored['checklists_enabled']['unlocked'] ) ) {
			$stored['checklists_enabled'] = [
				'unlocked'    => true,
				'unlocked_at' => gmdate( 'c' ),
			];
		} elseif ( ! isset( $stored['checklists_enabled'] ) ) {
			$stored['checklists_enabled'] = [ 'unlocked' => false, 'unlocked_at' => null ];
		}

		// Servings Adjustment - single (servings adjustment feature enabled).
		$servings_enabled = \Mediavine\Settings::get_setting( 'mv_create_enable_servings_adjustment', false );
		if ( ! empty( $servings_enabled ) && empty( $stored['servings_adjustment']['unlocked'] ) ) {
			$stored['servings_adjustment'] = [
				'unlocked'    => true,
				'unlocked_at' => gmdate( 'c' ),
			];
		} elseif ( ! isset( $stored['servings_adjustment'] ) ) {
			$stored['servings_adjustment'] = [ 'unlocked' => false, 'unlocked_at' => null ];
		}

		// Party Pooper - single (confetti shortcut disabled).
		$confetti_setting = \Mediavine\Settings::get_setting( 'mv_create_enable_confetti_shortcut', true );
		$confetti_disabled = empty( $confetti_setting ) || '0' === $confetti_setting || false === $confetti_setting;
		if ( $confetti_disabled && empty( $stored['party_pooper']['unlocked'] ) ) {
			$stored['party_pooper'] = [
				'unlocked'    => true,
				'unlocked_at' => gmdate( 'c' ),
			];
		} elseif ( ! isset( $stored['party_pooper'] ) ) {
			$stored['party_pooper'] = [ 'unlocked' => false, 'unlocked_at' => null ];
		}

		update_option( 'mv_create_achievements', wp_json_encode( $stored ) );

		return new \WP_REST_Response( $stored, 200 );
	}

	/**
	 * Get tips/announcements feed.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function get_tips( $request ) {
		$cached = get_transient( 'mv_create_dashboard_tips' );
		if ( false !== $cached ) {
			$tips = json_decode( $cached, true );
			if ( is_array( $tips ) ) {
				return new \WP_REST_Response( $this->prepare_tips( $tips ), 200 );
			}
		}

		$tips = self::fetch_feed( '/plugin/tips', 'mv_create_dashboard_tips', HOUR_IN_SECONDS );

		if ( is_wp_error( $tips ) ) {
			return new \WP_REST_Response( [ 'error' => $tips->get_error_message() ], 200 );
		}

		return new \WP_REST_Response( $this->prepare_tips( $tips ), 200 );
	}

	/**
	 * Dismiss a tip for the current user.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function dismiss_tip( $request ) {
		$tip_id = sanitize_text_field( $request->get_param( 'id' ) );
		if ( empty( $tip_id ) ) {
			return new \WP_REST_Response( [ 'error' => 'Missing tip ID' ], 400 );
		}

		$user_id   = get_current_user_id();
		$dismissed = get_user_meta( $user_id, 'mv_create_dismissed_tips', true );
		if ( ! is_array( $dismissed ) ) {
			$dismissed = [];
		}

		if ( ! in_array( $tip_id, $dismissed, true ) ) {
			$dismissed[] = $tip_id;
			update_user_meta( $user_id, 'mv_create_dismissed_tips', $dismissed );
		}

		return new \WP_REST_Response( [ 'success' => true ], 200 );
	}

	/**
	 * Filter out tips dismissed by the current user.
	 *
	 * @param array $tips
	 * @return array
	 */
	private function filter_dismissed_tips( $tips ) {
		$user_id   = get_current_user_id();
		$dismissed = get_user_meta( $user_id, 'mv_create_dismissed_tips', true );
		if ( ! is_array( $dismissed ) ) {
			$dismissed = [];
		}

		return array_values(
			array_filter( $tips, function( $tip ) use ( $dismissed ) {
				return ! in_array( $tip['id'], $dismissed, true );
			} )
		);
	}

	/**
	 * Filter out expired tips.
	 *
	 * @param array $tips
	 * @return array
	 */
	private function filter_expired_tips( $tips ) {
		$now = time();
		return array_values(
			array_filter( $tips, function( $tip ) use ( $now ) {
				if ( empty( $tip['expires_at'] ) ) {
					return true;
				}
				return strtotime( $tip['expires_at'] ) > $now;
			} )
		);
	}

	/**
	 * Fallback tips shown when the remote endpoint is unreachable.
	 *
	 * @return array
	 */
	private function get_fallback_tips() {
		return [
			[
				'id'    => 'fallback-structured-data',
				'type'  => 'tip',
				'title' => __( 'Add structured data to every post', 'mediavine-create' ),
				'body'  => __( 'Embedding a Create card adds Recipe or HowTo schema automatically, helping your content appear in Google rich results.', 'mediavine-create' ),
			],
			[
				'id'    => 'fallback-list-cards',
				'type'  => 'tip',
				'title' => __( 'Use List cards for roundups', 'mediavine-create' ),
				'body'  => __( 'List cards generate ItemList schema and link to your other content — great for roundup posts.', 'mediavine-create' ),
			],
			[
				'id'    => 'fallback-customize-colors',
				'type'  => 'tip',
				'title' => __( 'Customize your card colors', 'mediavine-create' ),
				'body'  => __( 'Match your cards to your brand by setting primary and secondary colors in Settings.', 'mediavine-create' ),
				'path'  => 'settings#appearance',
			],
			[
				'id'    => 'fallback-reviews',
				'type'  => 'tip',
				'title' => __( 'Add reviews to boost engagement', 'mediavine-create' ),
				'body'  => __( 'Enable reviews on your cards to let readers rate your recipes. Higher engagement signals help with SEO.', 'mediavine-create' ),
			],
			[
				'id'    => 'fallback-connect-studio',
				'type'  => 'tip',
				'title' => __( 'Connect to Create Studio', 'mediavine-create' ),
				'body'  => __( 'Link your site to Create Studio for analytics, remote settings, and Pro features.', 'mediavine-create' ),
				'path'  => 'settings#create-studio',
			],
		];
	}

	/**
	 * Run all tip filters: resolve paths, remove expired, remove dismissed.
	 *
	 * @param array $tips
	 * @return array
	 */
	private function prepare_tips( $tips ) {
		$tips = $this->resolve_tip_paths( $tips );
		$tips = $this->filter_expired_tips( $tips );
		$tips = $this->filter_dismissed_tips( $tips );
		return $tips;
	}

	/**
	 * Resolve `path` fields into full `url` values.
	 *
	 * Studio sends a `path` shortcut (e.g. "settings#appearance") which the
	 * plugin resolves to the site's actual WP admin URL. If a tip already has
	 * a `url`, it is left untouched.
	 *
	 * @param array $tips
	 * @return array
	 */
	private function resolve_tip_paths( $tips ) {
		$admin_url = admin_url();

		$path_map = [
			'settings'  => 'edit.php?page=settings&post_type=mv_create',
			'dashboard' => 'edit.php?post_type=mv_create&page=create_dashboard',
			'cards'     => 'edit.php?post_type=mv_create',
			'new'       => 'post-new.php?post_type=mv_create',
			'new-list'  => 'post-new.php?post_type=mv_create&cardType=list',
			'new-diy'   => 'post-new.php?post_type=mv_create&cardType=diy',
			'new-recipe'=> 'post-new.php?post_type=mv_create&cardType=recipe',
			'plugins'   => 'plugins.php',
			'updates'   => 'update-core.php',
		];

		return array_map( function( $tip ) use ( $admin_url, $path_map ) {
			if ( ! empty( $tip['url'] ) || empty( $tip['path'] ) ) {
				return $tip;
			}

			$path = $tip['path'];
			$hash = '';

			// Separate hash fragment (e.g. "settings#appearance" → "settings" + "#appearance").
			if ( false !== strpos( $path, '#' ) ) {
				list( $path, $hash ) = explode( '#', $path, 2 );
				$hash = '#' . $hash;
			}

			if ( false !== strpos( $path, '?' ) ) {
				list( $path, $query ) = explode( '?', $path, 2 );
				$hash = '&' . $query;
			}

			if ( isset( $path_map[ $path ] ) ) {
				$tip['url'] = $admin_url . $path_map[ $path ] . $hash;
			}

			unset( $tip['path'] );
			return $tip;
		}, $tips );
	}

	/**
	 * Get broadcasts feed.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function get_broadcasts( $request ) {
		$cached = get_transient( 'mv_create_broadcasts' );
		if ( false !== $cached ) {
			$broadcasts = json_decode( $cached, true );
			if ( is_array( $broadcasts ) ) {
				return new \WP_REST_Response( $this->prepare_broadcasts( $broadcasts ), 200 );
			}
		}

		$broadcasts = self::fetch_broadcasts();

		if ( is_wp_error( $broadcasts ) ) {
			return new \WP_REST_Response( [ 'error' => $broadcasts->get_error_message() ], 200 );
		}

		return new \WP_REST_Response( $this->prepare_broadcasts( $broadcasts ), 200 );
	}

	/**
	 * Dismiss a broadcast for the current user.
	 *
	 * @param \WP_REST_Request $request
	 * @return \WP_REST_Response
	 */
	public function dismiss_broadcast( $request ) {
		$broadcast_id = sanitize_text_field( $request->get_param( 'id' ) );
		if ( empty( $broadcast_id ) ) {
			return new \WP_REST_Response( [ 'error' => 'Missing broadcast ID' ], 400 );
		}

		$user_id   = get_current_user_id();
		$dismissed = get_user_meta( $user_id, 'mv_create_dismissed_broadcasts', true );
		if ( ! is_array( $dismissed ) ) {
			$dismissed = [];
		}

		if ( ! in_array( $broadcast_id, $dismissed, true ) ) {
			$dismissed[] = $broadcast_id;
			update_user_meta( $user_id, 'mv_create_dismissed_broadcasts', $dismissed );
		}

		return new \WP_REST_Response( [ 'success' => true ], 200 );
	}

	/**
	 * Run all broadcast filters: resolve paths, remove expired, remove dismissed.
	 *
	 * @param array $broadcasts
	 * @return array
	 */
	private function prepare_broadcasts( $broadcasts ) {
		$broadcasts = $this->resolve_tip_paths( $broadcasts );
		$broadcasts = $this->filter_expired_tips( $broadcasts );
		$broadcasts = $this->filter_dismissed_broadcasts( $broadcasts );
		return $broadcasts;
	}

	/**
	 * Filter out broadcasts dismissed by the current user.
	 *
	 * @param array $broadcasts
	 * @return array
	 */
	private function filter_dismissed_broadcasts( $broadcasts ) {
		$user_id   = get_current_user_id();
		$dismissed = get_user_meta( $user_id, 'mv_create_dismissed_broadcasts', true );
		if ( ! is_array( $dismissed ) ) {
			$dismissed = [];
		}

		return array_values(
			array_filter( $broadcasts, function( $broadcast ) use ( $dismissed ) {
				return ! in_array( (string) $broadcast['id'], $dismissed, true );
			} )
		);
	}

	/**
	 * Seconds a failed feed fetch is remembered, so an unreachable Studio costs
	 * one short timeout per window instead of one per admin page load.
	 */
	const FEED_FAILURE_TTL = 10 * MINUTE_IN_SECONDS;

	/**
	 * Timeout in seconds for the unauthenticated tips/broadcast feeds. These run
	 * ahead of admin page renders, so they must fail fast.
	 */
	const FEED_TIMEOUT = 3;

	/**
	 * Fetch a Studio feed through the shared client and cache the good result.
	 *
	 * Unauthenticated and non-critical: an open circuit breaker or a recent
	 * failure (FEED_FAILURE_TTL) short-circuits with no network call. The URL is
	 * resolved by the client from Plugin::$services_api_url, so the Docker-
	 * internal base URL used locally is preserved.
	 *
	 * @param string $endpoint  Feed path plus query, relative to the API base.
	 * @param string $cache_key Transient to store the raw JSON under.
	 * @param int    $ttl       Seconds to cache a good response.
	 * @return array|\WP_Error Decoded feed, or a WP_Error whose message is the
	 *                         REST error string ('Remote fetch failed' or
	 *                         'Invalid response body').
	 */
	private static function fetch_feed( $endpoint, $cache_key, $ttl ) {
		$response = Create_Studio_Client::request(
			'GET',
			$endpoint,
			[],
			null,
			[
				'auth'          => false,
				'critical'      => false,
				'record_health' => false,
				'timeout'       => self::FEED_TIMEOUT,
				'failure_ttl'   => self::FEED_FAILURE_TTL,
				'headers'       => [ 'Accept' => 'application/json' ],
			]
		);

		if ( is_wp_error( $response ) || 200 !== $response['status_code'] ) {
			return new \WP_Error( 'feed_fetch_failed', 'Remote fetch failed' );
		}

		if ( ! is_array( $response['data'] ) ) {
			return new \WP_Error( 'feed_invalid_body', 'Invalid response body' );
		}

		set_transient( $cache_key, wp_json_encode( $response['data'] ), $ttl );

		return $response['data'];
	}

	/**
	 * Fetch the broadcasts feed for this site's tier and plugin version.
	 *
	 * @return array|\WP_Error See fetch_feed().
	 */
	private static function fetch_broadcasts() {
		$ttl = Plugin_Context::is_dev_mode() ? 3 * MINUTE_IN_SECONDS : DAY_IN_SECONDS;

		return self::fetch_feed(
			'/plugin/broadcasts?tier=' . GateKeeper::tier_for_broadcasts() . '&create_version=' . Plugin::VERSION,
			'mv_create_broadcasts',
			$ttl
		);
	}

	/**
	 * Get the single highest-priority active broadcast for the current user.
	 *
	 * Used by Broadcast_Notice for the admin banner (no REST context needed).
	 *
	 * @return array|null Broadcast data or null if none active.
	 */
	public static function get_active_broadcast() {
		// Connecting to Create Studio is the consent to contact create.studio.
		// Unconnected installs must never fetch the broadcast feed (WP.org Guideline 7).
		if ( ! Create_Studio_Client::is_site_connected() ) {
			return null;
		}

		// Request-scoped static cache to avoid multiple remote calls per page load.
		static $result_cache = null;
		static $cache_checked = false;
		if ( $cache_checked ) {
			return $result_cache;
		}
		$cache_checked = true;

		$cached = get_transient( 'mv_create_broadcasts' );
		if ( false !== $cached ) {
			$broadcasts = json_decode( $cached, true );
		}

		if ( empty( $broadcasts ) || ! is_array( $broadcasts ) ) {
			$broadcasts = self::fetch_broadcasts();

			if ( is_wp_error( $broadcasts ) ) {
				return null;
			}
		}

		// Filter expired.
		$now        = time();
		$broadcasts = array_filter( $broadcasts, function( $broadcast ) use ( $now ) {
			if ( empty( $broadcast['expires_at'] ) ) {
				return true;
			}
			return strtotime( $broadcast['expires_at'] ) > $now;
		} );

		// Filter dismissed.
		$user_id   = get_current_user_id();
		$dismissed = get_user_meta( $user_id, 'mv_create_dismissed_broadcasts', true );
		if ( ! is_array( $dismissed ) ) {
			$dismissed = [];
		}
		$broadcasts = array_filter( $broadcasts, function( $broadcast ) use ( $dismissed ) {
			return ! in_array( (string) $broadcast['id'], $dismissed, true );
		} );

		$broadcasts = array_values( $broadcasts );

		$result_cache = ! empty( $broadcasts ) ? $broadcasts[0] : null;
		return $result_cache;
	}
}
