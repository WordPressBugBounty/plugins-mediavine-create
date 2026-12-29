<?php
namespace Mediavine\Create;

/**
 * Which words of a featured review the card summary shows.
 *
 * A publisher can pick a passage. It is kept beside the review, never in place
 * of it, and only shows while the review still has those exact words; otherwise
 * Create picks the opening ones. The Featured Review block always has it all.
 */
class Review_Passage extends Plugin {

	/** Column of the reviews table. */
	const COLUMN = 'summary_passage';

	/** Longest passage, in characters. */
	const MAX_LENGTH = 200;

	/** What can end a sentence. */
	const SENTENCE_END = '/[.!?…。！？؟۔।]["\'”’»)\]]*$/u';

	/**
	 * Hook the route.
	 */
	public function init() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
	}

	/**
	 * A review as one line of plain text. Passages are cut from exactly this.
	 *
	 * @param object $review Review.
	 * @return string
	 */
	public static function text( $review ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $review->review_content ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return trim( (string) preg_replace( '/\s+/u', ' ', wp_check_invalid_utf8( $text, true ) ) );
	}

	/**
	 * The words the summary shows.
	 *
	 * @param object $review Review.
	 * @return array { words: straight from the review; quote: the same, with "…" where it was cut mid-sentence; picked: whether the publisher chose them }
	 */
	public static function of( $review ) {
		$text   = self::text( $review );
		$picked = isset( $review->{self::COLUMN} ) ? (string) $review->{self::COLUMN} : '';
		$at     = '' === $picked ? false : self::find( $picked, $text );
		if ( false === $at ) {
			return self::opening( $text );
		}

		$before = rtrim( substr( $text, 0, $at ) );
		$after  = substr( $text, $at + strlen( $picked ) );

		return [
			'words'  => $picked,
			'quote'  => ( '' === $before || preg_match( self::SENTENCE_END, $before ) ? '' : '…' ) . $picked . ( '' === $after || preg_match( self::SENTENCE_END, $picked ) ? '' : '…' ),
			'picked' => true,
		];
	}

	/**
	 * The opening words: whole sentences while they fit, else the first few.
	 *
	 * @param string $text Result of text().
	 * @return array See of().
	 */
	private static function opening( $text ) {
		$words = '';
		foreach ( preg_split( '/(?<=[.!?])\s+/u', $text ) as $sentence ) {
			if ( strlen( $words . $sentence ) > 110 ) {
				break;
			}
			$words = trim( $words . ' ' . $sentence );
		}
		$is_cut = '' === $words;
		if ( $is_cut ) {
			// It strips tags, and would take "<3 this" for one.
			$words = str_replace( "\u{E000}", '<', wp_trim_words( str_replace( '<', "\u{E000}", $text ), 20, '' ) );
		}

		return [
			'words'  => $words,
			'quote'  => $words . ( $is_cut && $words !== $text ? '…' : '' ),
			'picked' => false,
		];
	}

	/**
	 * Where a passage is in a review: the same words, and not cut inside one,
	 * which could turn "unhealthy" into "healthy".
	 *
	 * @param string $passage Passage.
	 * @param string $text    Result of text().
	 * @return int|false Offset in bytes.
	 */
	private static function find( $passage, $text ) {
		// Some languages don't put spaces between words.
		$letter = '(?![\p{Han}\p{Hiragana}\p{Katakana}\p{Thai}\p{Lao}\p{Khmer}\p{Myanmar}])[\p{L}\p{M}\p{N}]';
		$start  = '(?<![\p{L}\p{M}\p{N}])|(?!' . $letter . ')';
		$end    = '(?!' . $letter . ')|(?<![\p{L}\p{M}\p{N}])';

		return 1 === preg_match( '/(?:' . $start . ')' . preg_quote( $passage, '/' ) . '(?:' . $end . ')/u', $text, $found, PREG_OFFSET_CAPTURE ) ? $found[0][1] : false;
	}

	/**
	 * Register the route behind the picker in the card editor.
	 */
	public function register_routes() {
		$permission = [ $this, 'can_pick' ];
		register_rest_route(
			$this->api_route . '/' . $this->api_version,
			'/reviews/(?P<id>\d+)/summary-passage',
			[
				[
					'methods'             => 'GET',
					'callback'            => [ $this, 'read' ],
					'permission_callback' => $permission,
				],
				[
					'methods'             => 'PUT',
					'callback'            => [ $this, 'save' ],
					'permission_callback' => $permission,
					'args'                => [
						// '' lets Create choose again. Checked against the review itself.
						'passage' => [
							'type'     => 'string',
							'required' => true,
						],
					],
				],
			]
		);
	}

	/**
	 * Same people who can feature a review, on plans with the card summary.
	 *
	 * @return bool|\WP_Error
	 */
	public function can_pick() {
		if ( ! \Mediavine\Permissions::is_user_authorized() ) {
			return new \WP_Error( 'rest_forbidden', __( 'You can\'t change this review.', 'mediavine-create' ), [ 'status' => rest_authorization_required_code() ] );
		}
		if ( ! GateKeeper::can_access( GateKeeper::FEATURE_CARD_SUMMARY ) ) {
			return new \WP_Error(
				'feature_gated',
				/* translators: %s: plans that have the feature, e.g. "Pro Pass". */
				sprintf( __( 'Card summaries require a %s plan', 'mediavine-create' ), GateKeeper::required_tiers_label( GateKeeper::FEATURE_CARD_SUMMARY ) ),
				[
					'status'      => 403,
					'upgrade_url' => GateKeeper::get_upgrade_url(),
				]
			);
		}
		return true;
	}

	/**
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function read( \WP_REST_Request $request ) {
		$review = self::$models_v2->mv_reviews->select_one( absint( $request['id'] ) );

		return $review ? self::respond( $review ) : self::not_found();
	}

	/**
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save( \WP_REST_Request $request ) {
		$review = self::$models_v2->mv_reviews->select_one( absint( $request['id'] ) );
		if ( ! $review ) {
			return self::not_found();
		}

		$passage = trim( $request['passage'] );
		if ( '' !== $passage ) {
			if ( mb_strlen( $passage ) > self::MAX_LENGTH ) {
				/* translators: %s: number of characters */
				return new \WP_Error( 'passage_too_long', sprintf( __( 'Choose a shorter part, up to %s characters.', 'mediavine-create' ), number_format_i18n( self::MAX_LENGTH ) ), [ 'status' => 400 ] );
			}
			if ( false === self::find( $passage, self::text( $review ) ) ) {
				return new \WP_Error( 'passage_not_in_review', __( 'The review has changed. Reload the page and choose again.', 'mediavine-create' ), [ 'status' => 400 ] );
			}
		}

		// The review itself wasn't modified.
		$saved = self::$models_v2->mv_reviews->update(
			[
				'id'         => (int) $review->id,
				self::COLUMN => $passage,
			],
			null,
			true,
			false
		);
		if ( ! $saved || is_wp_error( $saved ) || ! isset( $saved->{self::COLUMN} ) || $saved->{self::COLUMN} !== $passage ) {
			return new \WP_Error( 'rest_update_failed', __( 'That couldn\'t be saved. Please try again.', 'mediavine-create' ), [ 'status' => 500 ] );
		}

		return self::respond( $saved );
	}

	/**
	 * @param object $review Review.
	 * @return \WP_REST_Response
	 */
	private static function respond( $review ) {
		$shown = self::of( $review );

		return new \WP_REST_Response(
			[
				'text'    => self::text( $review ),
				'words'   => $shown['words'],
				'picked'  => $shown['picked'],
				// Picked before, but the review was edited since.
				'changed' => ! $shown['picked'] && ! empty( $review->{self::COLUMN} ),
				'max'     => self::MAX_LENGTH,
			],
			200
		);
	}

	/**
	 * @return \WP_Error
	 */
	private static function not_found() {
		return new \WP_Error( 'rest_review_not_found', __( 'Review not found.', 'mediavine-create' ), [ 'status' => 404 ] );
	}
}
