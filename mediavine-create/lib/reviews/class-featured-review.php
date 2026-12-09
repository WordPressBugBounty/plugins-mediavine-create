<?php
namespace Mediavine\Create;

/**
 * Featured Review functionality
 *
 * Handles marking reviews as featured, retrieving featured reviews,
 * and formatting reviewer names for display.
 */
class Featured_Review extends Plugin {

	/**
	 * Post meta holding a per-post automatic placement. Absent = inherit the site setting.
	 *
	 * @var string
	 */
	const PLACEMENT_META = '_mv_create_featured_review_placement';

	/**
	 * Automatic locations a featured review can take.
	 *
	 * @var string[]
	 */
	const PLACEMENTS = [ 'top', 'middle', 'above-card' ];

	/**
	 * Sanitize a placement value: one of the known locations, otherwise '' (inherit).
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	public static function sanitize_placement( $value ) {
		$value = is_string( $value ) ? trim( $value ) : '';
		return in_array( $value, self::PLACEMENTS, true ) ? $value : '';
	}

	/**
	 * The site-wide automatic placement setting.
	 *
	 * @return string One of top|middle|above-card|manual.
	 */
	public static function site_placement() {
		return (string) \Mediavine\Settings::get_setting( 'mv_create_featured_review_placement', 'manual' );
	}

	/**
	 * The automatic placement that applies to a post: its own post meta first,
	 * then the site setting. A manually placed Featured Review block still wins
	 * over either (handled where the block is detected).
	 *
	 * @param int $post_id Post ID (0 = the current post).
	 * @return string One of top|middle|above-card|manual.
	 */
	public static function placement_for_post( $post_id = 0 ) {
		$post_id = absint( $post_id );
		if ( ! $post_id ) {
			$post_id = absint( get_the_ID() );
		}

		if ( $post_id ) {
			$own = self::sanitize_placement( get_post_meta( $post_id, self::PLACEMENT_META, true ) );
			if ( '' !== $own ) {
				return $own;
			}
		}

		return self::site_placement();
	}

	/**
	 * Whether the current user may choose this post's featured review placement.
	 *
	 * Edit rights on the post plus the featured-review feature gate. Always
	 * false for visitors, so cached logged-out pages never carry the action.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function user_can_set_placement( $post_id ) {
		$post_id = absint( $post_id );

		return $post_id > 0
			&& is_user_logged_in()
			&& current_user_can( 'edit_post', $post_id )
			&& GateKeeper::can_access( GateKeeper::FEATURE_REVIEW_FEATURED );
	}

	/**
	 * Register the per-post placement meta for every post type that can carry it
	 * (REST-visible so the block editor sidebar can bind to it). Core only exposes
	 * meta over REST for post types that support custom fields.
	 *
	 * @return void
	 */
	public static function register_placement_meta() {
		$post_types = array_unique( array_merge( [ 'post', 'page' ], get_post_types_by_support( 'custom-fields' ) ) );

		foreach ( $post_types as $post_type ) {
			register_post_meta( $post_type, self::PLACEMENT_META, self::placement_meta_args() );
		}
	}

	/**
	 * Registration args for the placement meta.
	 *
	 * @return array
	 */
	private static function placement_meta_args() {
		return [
			'type'              => 'string',
			'single'            => true,
			'default'           => '',
			'show_in_rest'      => true,
			'sanitize_callback' => [ self::class, 'sanitize_placement' ],
			'auth_callback'     => function( $allowed, $meta_key, $post_id ) {
				return current_user_can( 'edit_post', $post_id );
			},
		];
	}

	/**
	 * Mark a review as featured.
	 *
	 * Only one review per card can be featured at a time.
	 * Marking a new review as featured will automatically unfeature
	 * any previously featured review for the same card.
	 *
	 * @param int $review_id The ID of the review to feature.
	 * @return bool True on success, false on failure.
	 */
	public static function mark_as_featured( $review_id ) {
		if ( ! $review_id || ! is_numeric( $review_id ) ) {
			return false;
		}

		$review = self::$models_v2->mv_reviews->select_one( (int) $review_id );
		if ( ! $review ) {
			return false;
		}

		// Unfeature any currently featured review for this card
		self::unfeature_all_for_card( $review->creation );

		// Mark this review as featured
		$updated = self::$models_v2->mv_reviews->update( [
			'id'          => $review_id,
			'is_featured' => 1,
		] );

		return ! empty( $updated );
	}

	/**
	 * Unfeature a specific review.
	 *
	 * @param int $review_id The ID of the review to unfeature.
	 * @return bool True on success, false on failure.
	 */
	public static function unfeature_review( $review_id ) {
		if ( ! $review_id || ! is_numeric( $review_id ) ) {
			return false;
		}

		$updated = self::$models_v2->mv_reviews->update( [
			'id'          => $review_id,
			'is_featured' => 0,
		] );

		return ! empty( $updated );
	}

	/**
	 * Unfeature all reviews for a specific card.
	 *
	 * @param int $creation_id The ID of the Create card.
	 * @return bool True on success, false on failure.
	 */
	public static function unfeature_all_for_card( $creation_id ) {
		global $wpdb;

		if ( ! $creation_id || ! is_numeric( $creation_id ) ) {
			return false;
		}

		$table = $wpdb->prefix . 'mv_reviews';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
		$result = $wpdb->query(
			$wpdb->prepare(
				"UPDATE `$table` SET is_featured = 0 WHERE creation = %d AND is_featured = 1",
				$creation_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter

		return $result !== false;
	}

	/**
	 * Get the featured review for a specific card.
	 *
	 * @param int $creation_id The ID of the Create card.
	 * @return object|null The featured review object, or null if none exists.
	 */
	public static function get_featured_for_card( $creation_id ) {
		if ( ! $creation_id || ! is_numeric( $creation_id ) ) {
			return null;
		}

		$reviews = self::$models_v2->mv_reviews->find( [
			'where' => [
				'creation'    => (int) $creation_id,
				'is_featured' => 1,
			],
			'limit' => 1,
		] );

		if ( empty( $reviews ) ) {
			return null;
		}

		return $reviews[0];
	}

	/**
	 * Whether the current user may feature reviews from the front end.
	 *
	 * Same rule as PUT /reviews/{id}/featured: Create access (editor level)
	 * plus the featured-review feature gate. Always false for visitors, so
	 * cached logged-out pages never carry the action.
	 *
	 * @return bool
	 */
	public static function user_can_feature() {
		return is_user_logged_in()
			&& \Mediavine\Permissions::is_user_authorized()
			&& GateKeeper::can_access( GateKeeper::FEATURE_REVIEW_FEATURED );
	}

	/**
	 * Whether a post will actually render a card's featured review.
	 *
	 * Mirrors the renderer: true when the post has a Featured Review block for
	 * this card, or when automatic placement (or a target selector) applies, the
	 * post has no Featured Review block at all, and this card is the one
	 * auto-insert picks (the post card, see post_card_id()).
	 *
	 * @param int $card_id Card ID.
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function shows_on_post( $card_id, $post_id ) {
		$card_id = absint( $card_id );
		$post_id = absint( $post_id );
		$post    = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || ! $card_id ) {
			return false;
		}

		$blocks = parse_blocks( $post->post_content );
		if ( self::blocks_include_card( $blocks, $card_id ) ) {
			return true;
		}

		// Auto-insert bails when a Featured Review block with a featured review is already present.
		if ( self::blocks_have_featured_review( $blocks ) ) {
			return false;
		}

		$placement = self::placement_for_post( $post_id );
		$selector  = \Mediavine\Settings::get_setting( 'mv_create_featured_review_selector' );
		$selector  = is_string( $selector ) ? trim( $selector ) : '';
		if ( ! in_array( $placement, self::PLACEMENTS, true ) && '' === $selector ) {
			return false;
		}

		// Auto-placement honors this filter; a site that turned it off has no spot.
		if ( ! apply_filters( 'mv_create_auto_output_featured_review', true, $placement ) ) {
			return false;
		}
		if ( ! GateKeeper::can_access( GateKeeper::FEATURE_FEATURED_REVIEW_BLOCK ) ) {
			return false;
		}

		return self::auto_featured_card( $post_id ) === $card_id;
	}

	/**
	 * The card whose featured review a post shows automatically: the post's own
	 * (canonical) recipe/how-to card, else the first such card in the content.
	 * A side dish embedded from another post never takes the spot, even when the
	 * post's own card has no featured review (CRE-371). A manually placed
	 * Featured Review block for any card still renders.
	 *
	 * @param int        $post_id  Post ID.
	 * @param array|null $card_ids Card IDs in content order; null reads them
	 *                             from the post's [mv_create] shortcodes.
	 * @return int Card ID, or 0 when the post has no rateable card.
	 */
	public static function post_card_id( $post_id, $card_ids = null ) {
		$post_id = absint( $post_id );
		if ( null === $card_ids ) {
			$content  = $post_id ? (string) get_post_field( 'post_content', $post_id ) : '';
			$card_ids = preg_match_all( '/\[mv_create[^\]]+key="(\d+)"/', $content, $matches ) ? $matches[1] : [];
		}

		$first = 0;
		foreach ( array_unique( array_map( 'absint', (array) $card_ids ) ) as $card_id ) {
			$card = $card_id ? self::$models_v2->mv_creations->select_one( $card_id ) : null;
			if ( ! $card || is_wp_error( $card ) || ! in_array( $card->type, [ 'recipe', 'diy' ], true ) ) {
				continue;
			}
			if ( $post_id && (int) $card->canonical_post_id === $post_id ) {
				return (int) $card->id;
			}
			if ( ! $first ) {
				$first = (int) $card->id;
			}
		}

		return $first;
	}

	/**
	 * The card auto-insert renders on a post: its post card, when that card has
	 * a featured review.
	 *
	 * @param int        $post_id  Post ID.
	 * @param array|null $card_ids Card IDs in content order (see post_card_id()).
	 * @return int The card ID, or 0 if the post card has no featured review.
	 */
	public static function auto_featured_card( $post_id, $card_ids = null ) {
		$card_id = self::post_card_id( $post_id, $card_ids );
		return $card_id && self::get_featured_for_card( $card_id ) ? $card_id : 0;
	}

	/**
	 * Whether staff may feature a card's reviews from this post's front end:
	 * only the post card's, so a side dish's review can't be featured from a
	 * post that will never show it.
	 *
	 * @param int $card_id Card ID.
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function can_feature_on_post( $card_id, $post_id ) {
		$post_card = self::post_card_id( $post_id );
		return ! $post_card || (int) $card_id === $post_card;
	}

	/**
	 * Whether post content has a Featured Review block whose card HAS a
	 * featured review (a block that renders nothing doesn't block auto-insert).
	 * Shared by auto-insert and shows_on_post() so they agree.
	 *
	 * @param string $post_content Raw post content.
	 * @return bool
	 */
	public static function content_has_featured_review_block( $post_content ) {
		if ( ! is_string( $post_content ) || false === strpos( $post_content, 'mv/featured-review' ) ) {
			return false;
		}
		return self::blocks_have_featured_review( parse_blocks( $post_content ) );
	}

	/**
	 * Whether a parsed block tree has a Featured Review block for a card with a featured review.
	 *
	 * @param array $blocks Parsed blocks.
	 * @return bool
	 */
	private static function blocks_have_featured_review( $blocks ) {
		foreach ( $blocks as $block ) {
			if ( 'mv/featured-review' === $block['blockName'] ) {
				$card_id = isset( $block['attrs']['cardId'] ) ? absint( $block['attrs']['cardId'] ) : 0;
				if ( $card_id && self::get_featured_for_card( $card_id ) ) {
					return true;
				}
			}
			if ( ! empty( $block['innerBlocks'] ) && self::blocks_have_featured_review( $block['innerBlocks'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a parsed block tree has a Featured Review block.
	 *
	 * @param array $blocks  Parsed blocks.
	 * @param int   $card_id Card ID, or 0 for a block of any card.
	 * @return bool
	 */
	private static function blocks_include_card( $blocks, $card_id ) {
		foreach ( $blocks as $block ) {
			if (
				'mv/featured-review' === $block['blockName']
				&& ( ! $card_id || ( isset( $block['attrs']['cardId'] ) && (int) $block['attrs']['cardId'] === $card_id ) )
			) {
				return true;
			}
			if ( ! empty( $block['innerBlocks'] ) && self::blocks_include_card( $block['innerBlocks'], $card_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Get the previously featured review ID for a card (if any).
	 *
	 * Used to return previous_featured_id in API responses.
	 *
	 * @param int $creation_id The ID of the Create card.
	 * @return int|null The ID of the previously featured review, or null.
	 */
	public static function get_current_featured_id( $creation_id ) {
		$featured = self::get_featured_for_card( $creation_id );
		return $featured ? $featured->id : null;
	}

	/**
	 * Format reviewer name as "First L." format.
	 *
	 * Examples:
	 * - "Sarah Miller" -> "Sarah M."
	 * - "John" -> "John"
	 * - "Mary Jane Watson" -> "Mary Jane W."
	 *
	 * @param string $name The full reviewer name.
	 * @return string The formatted name.
	 */
	public static function format_reviewer_name( $name ) {
		if ( empty( $name ) ) {
			return '';
		}

		$name  = trim( wp_kses( $name, [] ) );
		$parts = preg_split( '/\s+/', $name );

		if ( count( $parts ) < 2 ) {
			return $name;
		}

		// Get the last name initial
		$last_part    = array_pop( $parts );
		$last_initial = mb_substr( $last_part, 0, 1 );
		$last_initial = function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $last_initial ) : strtoupper( $last_initial );

		// Join remaining parts (first name, middle names) with the last initial
		$first_parts = implode( ' ', $parts );

		return $first_parts . ' ' . $last_initial . '.';
	}

	/**
	 * Check if a review exists.
	 *
	 * @param int $review_id The ID of the review.
	 * @return bool True if exists, false otherwise.
	 */
	public static function review_exists( $review_id ) {
		if ( ! $review_id || ! is_numeric( $review_id ) ) {
			return false;
		}

		$review = self::$models_v2->mv_reviews->select_one( (int) $review_id );
		return ! empty( $review );
	}

	/**
	 * Check if a card (creation) exists.
	 *
	 * @param int $creation_id The ID of the Create card.
	 * @return bool True if exists, false otherwise.
	 */
	public static function card_exists( $creation_id ) {
		if ( ! $creation_id || ! is_numeric( $creation_id ) ) {
			return false;
		}

		$card = self::$models_v2->mv_creations->select_one( (int) $creation_id );
		return ! empty( $card );
	}

	/**
	 * Initialize the Featured Review functionality.
	 */
	public function init() {
		// Register settings for featured review display options
		add_filter( 'mv_create_settings', [ $this, 'register_settings' ] );

		if ( did_action( 'init' ) ) {
			self::register_placement_meta();
		} else {
			add_action( 'init', [ self::class, 'register_placement_meta' ], 99 );
		}
	}

	/**
	 * Register featured review display settings.
	 *
	 * @param array $settings Current settings array.
	 * @return array Modified settings array.
	 */
	public function register_settings( $settings ) {
		$settings[] = [
			'slug'  => 'mv_create_featured_review_placement',
			'value' => 'manual',
			'group' => Plugin::$settings_group . '_reader_experience',
			'order' => 58,
			'data'  => [
				'type'          => 'select',
				'subgroup'      => 'featured_reviews',
				'gated'         => GateKeeper::FEATURE_REVIEW_FEATURED,
				'label'         => __( 'Automatic Placement', 'mediavine-create' ),
				'instructions'  => __( 'Where to automatically place a featured review when a card in the post has one chosen (nothing is added otherwise). Order of precedence: a Featured Review block you place yourself always wins; then the Target Element below, if it is on the page; then this automatic location. Choose "None" to rely only on a manual block or the Target Element.', 'mediavine-create' ),
				'default_label' => __( 'None', 'mediavine-create' ),
				'options'       => [
					[
						'label' => __( 'None (manual block or target element only)', 'mediavine-create' ),
						'value' => 'manual',
					],
					[
						'label' => __( 'Top of post', 'mediavine-create' ),
						'value' => 'top',
					],
					[
						'label' => __( 'Middle of post', 'mediavine-create' ),
						'value' => 'middle',
					],
					[
						'label' => __( 'Right above the card', 'mediavine-create' ),
						'value' => 'above-card',
					],
				],
			],
		];

		$settings[] = [
			'slug'  => 'mv_create_featured_review_selector',
			'value' => '',
			'group' => Plugin::$settings_group . '_reader_experience',
			'order' => 59,
			'data'  => [
				'type'         => 'text',
				'subgroup'     => 'featured_reviews',
				'gated'        => GateKeeper::FEATURE_REVIEW_FEATURED,
				'label'        => __( 'Target Element', 'mediavine-create' ),
				'instructions' => __( 'Optional. A CSS selector for a preferred location — an element you have added to your post or template (for example, #featured-review or .featured-review-slot). When that element is on the page, the featured review is placed inside it, overriding the automatic placement above. A Featured Review block you place yourself still takes precedence.', 'mediavine-create' ),
				'placeholder'  => __( 'e.g. #featured-review', 'mediavine-create' ),
			],
		];

		$settings[] = [
			'slug'  => 'mv_create_featured_review_show_rating',
			'value' => 'true',
			'group' => Plugin::$settings_group . '_reader_experience',
			'order' => 60,
			'data'  => [
				'type'          => 'checkbox',
				'subgroup'      => 'featured_reviews',
				'gated'         => GateKeeper::FEATURE_REVIEW_FEATURED,
				'label'         => __( 'Featured Reviews: Show Rating', 'mediavine-create' ),
				'instructions'  => __( 'Display the star rating in featured review blocks.', 'mediavine-create' ),
				'default_label' => __( 'Enabled', 'mediavine-create' ),
			],
		];

		$settings[] = [
			'slug'  => 'mv_create_featured_review_show_text',
			'value' => 'true',
			'group' => Plugin::$settings_group . '_reader_experience',
			'order' => 62,
			'data'  => [
				'type'          => 'checkbox',
				'subgroup'      => 'featured_reviews',
				'gated'         => GateKeeper::FEATURE_REVIEW_FEATURED,
				'label'         => __( 'Featured Reviews: Show Review Text', 'mediavine-create' ),
				'instructions'  => __( 'Display the review content in featured review blocks.', 'mediavine-create' ),
				'default_label' => __( 'Enabled', 'mediavine-create' ),
			],
		];

		$settings[] = [
			'slug'  => 'mv_create_featured_review_show_name',
			'value' => 'true',
			'group' => Plugin::$settings_group . '_reader_experience',
			'order' => 64,
			'data'  => [
				'type'          => 'checkbox',
				'subgroup'      => 'featured_reviews',
				'gated'         => GateKeeper::FEATURE_REVIEW_FEATURED,
				'label'         => __( 'Featured Reviews: Show Reviewer Name', 'mediavine-create' ),
				'instructions'  => __( 'Display the reviewer\'s name in featured review blocks.', 'mediavine-create' ),
				'default_label' => __( 'Enabled', 'mediavine-create' ),
			],
		];

		$settings[] = [
			'slug'  => 'mv_create_featured_review_show_jump',
			'value' => false,
			'group' => Plugin::$settings_group . '_reader_experience',
			'order' => 66,
			'data'  => [
				'type'          => 'checkbox',
				'subgroup'      => 'featured_reviews',
				'gated'         => GateKeeper::FEATURE_REVIEW_FEATURED,
				'label'         => __( 'Show "Jump to Card" Link', 'mediavine-create' ),
				'instructions'  => __( 'Add a link or button to the featured review that jumps the reader down to the recipe card.', 'mediavine-create' ),
				'default_label' => __( 'Disabled', 'mediavine-create' ),
			],
		];

		$settings[] = [
			'slug'  => 'mv_create_featured_review_jump_style',
			'value' => 'link',
			'group' => Plugin::$settings_group . '_reader_experience',
			'order' => 68,
			'data'  => [
				'type'          => 'select',
				'subgroup'      => 'featured_reviews',
				'gated'         => GateKeeper::FEATURE_REVIEW_FEATURED,
				'label'         => __( 'Jump Style', 'mediavine-create' ),
				'instructions'  => __( 'Display the "jump to card" control as a text link or a button.', 'mediavine-create' ),
				'default_label' => __( 'Link', 'mediavine-create' ),
				'dependent_on'  => 'mv_create_featured_review_show_jump',
				'options'       => [
					[
						'label' => __( 'Link', 'mediavine-create' ),
						'value' => 'link',
					],
					[
						'label' => __( 'Button', 'mediavine-create' ),
						'value' => 'button',
					],
				],
			],
		];

		$settings[] = [
			'slug'  => 'mv_create_featured_review_jump_color',
			'value' => 'secondary',
			'group' => Plugin::$settings_group . '_reader_experience',
			'order' => 69,
			'data'  => [
				'type'          => 'select',
				'subgroup'      => 'featured_reviews',
				'gated'         => GateKeeper::FEATURE_REVIEW_FEATURED,
				'label'         => __( 'Jump Color', 'mediavine-create' ),
				'instructions'  => __( 'Color for the "jump to card" link or button.', 'mediavine-create' ),
				'default_label' => __( 'Secondary (matches ratings)', 'mediavine-create' ),
				'dependent_on'  => 'mv_create_featured_review_show_jump',
				'options'       => [
					[
						'label' => __( 'Theme primary color', 'mediavine-create' ),
						'value' => 'primary',
					],
					[
						'label' => __( 'Theme secondary color (matches ratings)', 'mediavine-create' ),
						'value' => 'secondary',
					],
					[
						'label' => __( 'Custom colors', 'mediavine-create' ),
						'value' => 'custom',
					],
				],
			],
		];

		$settings[] = [
			'slug'  => 'mv_create_featured_review_jump_custom_bg',
			'value' => '#c8a951',
			'group' => Plugin::$settings_group . '_reader_experience',
			'order' => 70,
			'data'  => [
				'type'          => 'text',
				'subgroup'      => 'featured_reviews',
				'gated'         => GateKeeper::FEATURE_REVIEW_FEATURED,
				'label'         => __( 'Custom Jump Background', 'mediavine-create' ),
				'instructions'  => __( 'Background color for the jump button when "Custom colors" is selected. (Buttons only — links have no fill.)', 'mediavine-create' ),
				'default_label' => '#c8a951',
				'dependent_on'  => 'mv_create_featured_review_show_jump',
			],
		];

		$settings[] = [
			'slug'  => 'mv_create_featured_review_jump_custom_fg',
			'value' => '#ffffff',
			'group' => Plugin::$settings_group . '_reader_experience',
			'order' => 71,
			'data'  => [
				'type'          => 'text',
				'subgroup'      => 'featured_reviews',
				'gated'         => GateKeeper::FEATURE_REVIEW_FEATURED,
				'label'         => __( 'Custom Jump Text', 'mediavine-create' ),
				'instructions'  => __( 'Text color for the jump link or button when "Custom colors" is selected.', 'mediavine-create' ),
				'default_label' => '#ffffff',
				'dependent_on'  => 'mv_create_featured_review_show_jump',
			],
		];

		$settings[] = [
			'slug'  => 'mv_create_featured_review_jump_label',
			'value' => __( 'Jump to Recipe', 'mediavine-create' ),
			'group' => Plugin::$settings_group . '_reader_experience',
			'order' => 72,
			'data'  => [
				'type'          => 'text',
				'subgroup'      => 'featured_reviews',
				'gated'         => GateKeeper::FEATURE_REVIEW_FEATURED,
				'label'         => __( 'Jump to Recipe Label', 'mediavine-create' ),
				'instructions'  => __( 'The text shown on the "jump to card" control for recipe cards.', 'mediavine-create' ),
				'default_label' => __( 'Jump to Recipe', 'mediavine-create' ),
				'dependent_on'  => 'mv_create_featured_review_show_jump',
			],
		];

		$settings[] = [
			'slug'  => 'mv_create_featured_review_jump_howto_label',
			'value' => __( 'Jump to How-To', 'mediavine-create' ),
			'group' => Plugin::$settings_group . '_reader_experience',
			'order' => 73,
			'data'  => [
				'type'          => 'text',
				'subgroup'      => 'featured_reviews',
				'gated'         => GateKeeper::FEATURE_REVIEW_FEATURED,
				'label'         => __( 'Jump to How-To Label', 'mediavine-create' ),
				'instructions'  => __( 'The text shown on the "jump to card" control for how-to cards.', 'mediavine-create' ),
				'default_label' => __( 'Jump to How-To', 'mediavine-create' ),
				'dependent_on'  => 'mv_create_featured_review_show_jump',
			],
		];

		$settings[] = [
			'slug'  => 'mv_create_featured_review_replace_jtr',
			'value' => false,
			'group' => Plugin::$settings_group . '_reader_experience',
			'order' => 74,
			'data'  => [
				'type'          => 'checkbox',
				'subgroup'      => 'featured_reviews',
				'gated'         => GateKeeper::FEATURE_REVIEW_FEATURED,
				'label'         => __( 'Replace Jump to Recipe Button', 'mediavine-create' ),
				'instructions'  => __( 'When enabled, hide the standalone Jump to Recipe button on posts where the featured review is shown with its jump link — the featured review already links to the card, so the separate button is redundant.', 'mediavine-create' ),
				'default_label' => __( 'Disabled', 'mediavine-create' ),
				'dependent_on'  => 'mv_create_featured_review_show_jump',
			],
		];

		return $settings;
	}
}
