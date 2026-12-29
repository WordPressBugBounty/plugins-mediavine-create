<?php
namespace Mediavine\Create;

/**
 * WordPress-comments feedback mode (CRE-332).
 *
 * Readers rate through a star field on the native comment form. The rating is
 * stored as comment meta, and the mv_reviews table stays the rating ledger: an
 * approved rated comment owns exactly one mv_reviews row (source = 'comment',
 * comment_id set). Unapproved, spam, trashed or deleted comments lose their
 * row; re-approving recreates it. Every change recomputes the card aggregate.
 *
 * Only intake (the form field and saving new rating meta) depends on the
 * active mode. Syncing runs whenever a comment carries rating meta, so a site
 * that later leaves comments mode keeps its ratings consistent.
 *
 * The ledger and the comment stay in step both ways. Comment edits flow to the
 * row (sync_comment); star changes, text/author edits by Create admins and
 * deletions made through the Reviews API flow back to the comment
 * (sync_from_review, release_review).
 *
 * Interactive Mode (Create Studio) doesn't know the 'comments' mode and posts
 * text reviews to /reviews. In comments mode the Reviews API therefore turns
 * such a review into a WordPress comment too (mirror_review_to_comment in the
 * API), adopting the row as the vote and blanking its text, as long as the
 * reader may rate, no comment owns the row yet and the card has an open post.
 * If the comment can't be posted the review stays as saved.
 */
class Comment_Ratings {

	const META_RATING   = 'mv_create_rating';
	const META_CREATION = 'mv_create_creation';
	const META_REVIEW   = 'mv_create_review_id';

	/** A reader-written review title carried over by the comments setup wizard (CRE-370). */
	const META_TITLE = 'mv_create_review_title';

	/** Set while an unapproved comment's review was featured, so re-approval restores it. */
	const META_FEATURED = 'mv_create_was_featured';

	/** The words picked from an unapproved comment's review for the card summary, kept the same way. */
	const META_PASSAGE = 'mv_create_summary_passage';

	const SOURCE_COMMENT = 'comment';

	const FIELD_RATING    = 'mv_create_comment_rating';
	const FIELD_CREATION  = 'mv_create_comment_creation';
	const FIELD_REVIEW    = 'mv_create_review_id';
	const FIELD_HANDSHAKE = 'mv_create_review_handshake';

	/**
	 * Register hooks.
	 */
	public function init() {
		add_filter( 'comment_form_field_comment', [ $this, 'prepend_rating_field' ] );
		add_action( 'comment_post', [ $this, 'save_rating_from_request' ], 10, 3 );
		add_action( 'transition_comment_status', [ $this, 'on_transition_comment_status' ], 10, 3 );
		add_action( 'edit_comment', [ $this, 'on_edit_comment' ] );
		add_action( 'delete_comment', [ $this, 'on_delete_comment' ] );
		add_filter( 'comment_text', [ $this, 'prepend_rating_display' ], 5, 2 );
	}

	/**
	 * The recipe/how-to card a comment form on this post rates (first one).
	 *
	 * @param int $post_id Post ID.
	 * @return object|null Creation row (id, type) or null.
	 */
	private function get_post_creation( $post_id ) {
		$cards = $this->get_post_creations( $post_id );
		if ( ! $cards ) {
			return null;
		}

		// The card whose canonical post this is (the post's "own" recipe) wins
		// over cards embedded from elsewhere, e.g. a linked side dish.
		foreach ( $cards as $card ) {
			if ( (int) $card->canonical_post_id === (int) $post_id ) {
				return $card;
			}
		}

		return reset( $cards );
	}

	/**
	 * Every rateable (recipe/how-to) card on a post, in post order.
	 *
	 * @param int  $post_id   Post ID.
	 * @param bool $use_cache Reuse the lookup within this request (comment lists
	 *                        render one rating per comment).
	 * @return object[] Creation rows keyed by creation ID.
	 */
	private function get_post_creations( $post_id, $use_cache = false ) {
		static $cache = [];
		$post_id = (int) $post_id;
		if ( $use_cache && isset( $cache[ $post_id ] ) ) {
			return $cache[ $post_id ];
		}

		$cards = [];
		$ids   = Creations::get_creation_ids_by_post( $post_id, [ 'recipe', 'diy' ] );
		if ( ! empty( $ids ) && ! is_wp_error( $ids ) ) {
			foreach ( $ids as $id ) {
				$card = Plugin::$models_v2->mv_creations->select_one( (int) $id );
				if ( $card && ! is_wp_error( $card ) ) {
					$cards[ (int) $card->id ] = $card;
				}
			}
		}

		$cards = $this->sort_by_post_order( $cards, $post_id );

		$cache[ $post_id ] = $cards;
		return $cards;
	}

	/**
	 * Order cards as they appear in the post's content (shortcodes, including
	 * the one inside each card block). Cards not found keep their order last.
	 *
	 * @param object[] $cards   Creation rows keyed by creation ID.
	 * @param int      $post_id Post ID.
	 * @return object[]
	 */
	private function sort_by_post_order( $cards, $post_id ) {
		$post = get_post( $post_id );
		if ( count( $cards ) < 2 || ! $post || ! preg_match_all( '/\[mv_create[^\]]+key="(\d+)"/', (string) $post->post_content, $matches ) ) {
			return $cards;
		}

		$sorted = [];
		foreach ( $matches[1] as $id ) {
			$id = (int) $id;
			if ( isset( $cards[ $id ] ) && ! isset( $sorted[ $id ] ) ) {
				$sorted[ $id ] = $cards[ $id ];
			}
		}

		return $sorted + $cards;
	}

	/**
	 * Whether a user may rate cards.
	 *
	 * In comments mode, site staff (anyone who can moderate comments) can still
	 * comment and reply, but don't rate: their stars would land on their own
	 * comments and skew their own recipe's rating. In reviews and ratings modes
	 * staff rate like anyone else, as they could before comments mode existed
	 * (publishers often leave a card's first rating themselves).
	 *
	 * @param int|null $user_id User ID; defaults to the current user.
	 * @return bool
	 */
	public static function user_can_rate( $user_id = null ) {
		$user_id = null === $user_id ? get_current_user_id() : (int) $user_id;
		$can     = ! $user_id || ! Rating_Policy::comments_enabled() || ! user_can( $user_id, 'moderate_comments' );

		/**
		 * Filters whether a user may leave star ratings on cards.
		 *
		 * @param bool $can     Default: false in comments mode for users who can moderate comments.
		 * @param int  $user_id User ID (0 for visitors).
		 */
		return (bool) apply_filters( 'cre_create_user_can_rate', $can, $user_id );
	}

	/**
	 * Whether the creation belongs to the post and is a rateable card.
	 *
	 * @param int $creation_id Creation ID.
	 * @param int $post_id     Post ID.
	 * @return bool
	 */
	private function creation_belongs_to_post( $creation_id, $post_id ) {
		$ids = Creations::get_creation_ids_by_post( (int) $post_id, [ 'recipe', 'diy' ] );
		if ( empty( $ids ) || is_wp_error( $ids ) ) {
			return false;
		}

		return in_array( (int) $creation_id, array_map( 'intval', $ids ), true );
	}

	/**
	 * Prepend the star fieldset to the comment textarea field.
	 *
	 * @param string $field Comment field HTML.
	 * @return string
	 */
	public function prepend_rating_field( $field ) {
		if ( is_admin() || ! is_singular() || ! Rating_Policy::comment_intake_enabled() ) {
			return $field;
		}

		$post_id = get_queried_object_id();
		if ( ! $post_id || ! comments_open( $post_id ) ) {
			return $field;
		}

		if ( ! self::user_can_rate() ) {
			return $field;
		}

		$creation = $this->get_post_creation( $post_id );
		if ( ! $creation ) {
			return $field;
		}

		return $this->render_field( $creation, $this->get_post_creations( $post_id, true ) ) . $field;
	}

	/**
	 * Markup for the star radio fieldset.
	 *
	 * Posts with 2+ rateable cards get a "Which recipe are you rating?" select
	 * (CRE-371), defaulting to the canonical card; the client preselects the
	 * card a reader just rated from its own stars.
	 *
	 * @param object   $creation Default creation row.
	 * @param object[] $cards    Every rateable card on the post, keyed by ID.
	 * @return string
	 */
	private function render_field( $creation, $cards = [] ) {
		$label = __( 'Rating', 'mediavine-create' );

		$svg = '<svg class="mv-create-comment-rating-icon" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M12 17.27 18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>';

		$stars = '';
		for ( $n = 1; $n <= 5; $n++ ) {
			$id = 'mv-create-comment-rating-' . $n;
			/* translators: %d: number of stars */
			$text   = sprintf( _n( '%d star', '%d stars', $n, 'mediavine-create' ), $n );
			$stars .= sprintf(
				'<input type="radio" class="mv-create-comment-rating-input" name="%1$s" id="%2$s" value="%3$d">'
				. '<label for="%2$s" class="mv-create-comment-rating-star">%4$s<span class="screen-reader-text">%5$s</span></label>',
				esc_attr( self::FIELD_RATING ),
				esc_attr( $id ),
				$n,
				$svg, // Static, trusted markup.
				esc_html( $text )
			);
		}

		$creation_id = (int) $creation->id;

		$picker = count( $cards ) > 1
			? $this->render_card_select( $creation_id, $cards )
			: sprintf( '<input type="hidden" name="%1$s" value="%2$d">', esc_attr( self::FIELD_CREATION ), $creation_id );

		return sprintf(
			'<fieldset class="mv-create-comment-rating" data-mv-create-comment-rating data-creation="%1$d">'
			. '<legend class="mv-create-comment-rating-label">%2$s</legend>'
			. '%4$s'
			. '<span class="mv-create-comment-rating-stars">%3$s</span>'
			. '<input type="hidden" name="%5$s" value="">'
			. '<input type="hidden" name="%6$s" value="">'
			. '</fieldset>',
			$creation_id,
			esc_html( $label ),
			$stars,
			$picker, // Escaped in render_card_select() / above.
			esc_attr( self::FIELD_REVIEW ),
			esc_attr( self::FIELD_HANDSHAKE )
		);
	}

	/**
	 * "Which recipe are you rating?" select for posts with several cards.
	 *
	 * @param int      $selected Default creation ID.
	 * @param object[] $cards    Rateable cards on the post, in post order.
	 * @return string
	 */
	private function render_card_select( $selected, $cards ) {
		$types = array_unique( wp_list_pluck( $cards, 'type' ) );
		if ( [ 'recipe' ] === array_values( $types ) ) {
			$question = __( 'Which recipe are you rating?', 'mediavine-create' );
		} elseif ( [ 'diy' ] === array_values( $types ) ) {
			$question = __( 'Which project are you rating?', 'mediavine-create' );
		} else {
			$question = __( 'Which card are you rating?', 'mediavine-create' );
		}

		$options = '';
		foreach ( $cards as $card ) {
			$title = trim( wp_strip_all_tags( (string) $card->title ) );
			if ( '' === $title ) {
				/* translators: %d: card ID */
				$title = sprintf( __( 'Card #%d', 'mediavine-create' ), (int) $card->id );
			}
			$options .= sprintf(
				'<option value="%1$d"%2$s>%3$s</option>',
				(int) $card->id,
				selected( (int) $card->id, (int) $selected, false ),
				esc_html( $title )
			);
		}

		return sprintf(
			'<span class="mv-create-comment-rating-card">'
			. '<label for="mv-create-comment-rating-card" class="mv-create-comment-rating-card-label">%1$s</label>'
			. '<select id="mv-create-comment-rating-card" name="%2$s" class="mv-create-comment-rating-card-select">%3$s</select>'
			. '</span>',
			esc_html( $question ),
			esc_attr( self::FIELD_CREATION ),
			$options
		);
	}

	/**
	 * Save the posted rating as comment meta, then sync the ledger.
	 *
	 * @param int        $comment_id Comment ID.
	 * @param int|string $approved   Approval status.
	 * @param array      $data       Comment data.
	 */
	public function save_rating_from_request( $comment_id, $approved = null, $data = [] ) {
		if ( ! Rating_Policy::comment_intake_enabled() ) {
			return;
		}

		$comment = get_comment( $comment_id );
		if ( ! $comment || (int) $comment->comment_parent > 0 ) {
			return;
		}

		// Staff comments never carry a rating, even if one is posted.
		if ( ! self::user_can_rate( (int) $comment->user_id ) ) {
			return;
		}

		// Public comment form posts carry no nonce; every value is validated below.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$creation_id = isset( $_POST[ self::FIELD_CREATION ] ) ? absint( wp_unslash( $_POST[ self::FIELD_CREATION ] ) ) : 0;
		if ( ! $creation_id || ! $this->creation_belongs_to_post( $creation_id, $comment->comment_post_ID ) ) {
			return;
		}

		$rating = 0;
		if ( isset( $_POST[ self::FIELD_RATING ] ) && is_scalar( $_POST[ self::FIELD_RATING ] ) ) {
			$posted = sanitize_text_field( wp_unslash( (string) $_POST[ self::FIELD_RATING ] ) );
			if ( ctype_digit( $posted ) && (int) $posted >= 1 && (int) $posted <= 5 ) {
				$rating = (int) $posted;
			}
		}

		$review_id = isset( $_POST[ self::FIELD_REVIEW ] ) ? absint( wp_unslash( $_POST[ self::FIELD_REVIEW ] ) ) : 0;
		$handshake = ( isset( $_POST[ self::FIELD_HANDSHAKE ] ) && is_scalar( $_POST[ self::FIELD_HANDSHAKE ] ) )
			? sanitize_text_field( wp_unslash( (string) $_POST[ self::FIELD_HANDSHAKE ] ) )
			: '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$adopt = $this->find_adoptable_review( $review_id, $creation_id, $handshake );

		if ( ! $rating && $adopt ) {
			$rating = max( 1, min( 5, (int) round( (float) $adopt->rating ) ) );
		}

		if ( ! $rating ) {
			return;
		}

		$this->store_comment_rating( $comment_id, $creation_id, $rating, $adopt, '1' === (string) $approved ? '1' : '0' );
	}

	/**
	 * An unlinked, text-free card vote of this creation that the handshake authorizes.
	 *
	 * @param int    $review_id   Card vote ID.
	 * @param int    $creation_id Creation ID.
	 * @param string $handshake   The vote's edit token.
	 * @return object|null Review row, or null when nothing matches.
	 */
	public function find_adoptable_review( $review_id, $creation_id, $handshake ) {
		if ( ! $review_id || '' === (string) $handshake ) {
			return null;
		}

		// A vote some comment already references can't back a second one.
		if ( $this->get_referencing_comment_id( (int) $review_id ) ) {
			return null;
		}

		$row = $this->get_review( (int) $review_id );
		if (
			$row
			&& (int) $row->creation === (int) $creation_id
			&& null === $row->comment_id
			// A review that already has text isn't a bare vote: approval would
			// overwrite its text and hand it to the comment. (Titles are generated.)
			&& '' === trim( (string) $row->review_content )
			&& ! empty( $row->handshake )
			&& hash_equals( (string) $row->handshake, (string) $handshake )
		) {
			return $row;
		}

		return null;
	}

	/**
	 * Save a comment's rating meta (and the vote it adopts), then sync the ledger.
	 *
	 * @param int         $comment_id  Comment ID.
	 * @param int         $creation_id Creation ID.
	 * @param int         $rating      Whole stars, 1–5.
	 * @param object|null $adopt       Card vote the comment adopts.
	 * @param string      $approved    '1' when the comment is approved, else '0'.
	 */
	public function store_comment_rating( $comment_id, $creation_id, $rating, $adopt, $approved ) {
		update_comment_meta( $comment_id, self::META_RATING, $rating );
		update_comment_meta( $comment_id, self::META_CREATION, $creation_id );
		if ( $adopt ) {
			// The vote's stars move only when the comment is approved: sync_comment()
			// writes them as it links the row. A held comment must not change what counts.
			update_comment_meta( $comment_id, self::META_REVIEW, (int) $adopt->id );
		}

		$this->sync_comment( $comment_id, $approved );

		// Inserting a comment fires no status transition, so a comment that is
		// spam (or trash) on arrival must drop its adopted vote here.
		if ( $adopt && in_array( wp_get_comment_status( $comment_id ), [ 'spam', 'trash' ], true ) ) {
			$this->remove_pending_vote( (int) $comment_id );
		}
	}

	/**
	 * Move an adopted card vote to the stars the reader finally chose.
	 *
	 * @param object $vote   Review row.
	 * @param int    $rating Whole stars, 1–5.
	 */
	public function set_vote_rating( $vote, $rating ) {
		if ( (float) $vote->rating === (float) $rating ) {
			return;
		}

		$this->update_review( (int) $vote->id, [ 'rating' => (float) $rating ] );
		$this->recalculate( $vote );
	}

	/**
	 * Post IDs a creation can take comments on: canonical post first, then its
	 * associated posts.
	 *
	 * @param object $creation Creation row.
	 * @return int[]
	 */
	public function get_creation_post_ids( $creation ) {
		$ids = [];
		if ( ! empty( $creation->canonical_post_id ) ) {
			$ids[] = (int) $creation->canonical_post_id;
		}

		$associated = ! empty( $creation->associated_posts ) ? json_decode( $creation->associated_posts, true ) : [];
		if ( is_array( $associated ) ) {
			foreach ( $associated as $post_id ) {
				$ids[] = (int) $post_id;
			}
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * First post of a creation that can take a comment now (publicly viewable,
	 * not password-protected, comments open). The preferred post wins when it
	 * is one of the creation's posts and eligible.
	 *
	 * @param object $creation  Creation row.
	 * @param int    $preferred Post the reader is on, 0 for none.
	 * @param bool   $strict    Only the preferred post may qualify (no fallback).
	 * @return int Post ID, 0 when none is eligible.
	 */
	public function get_eligible_post_id( $creation, $preferred = 0, $strict = false ) {
		$post_ids  = $this->get_creation_post_ids( $creation );
		$preferred = (int) $preferred;
		if ( $strict && $preferred ) {
			$post_ids = in_array( $preferred, $post_ids, true ) ? [ $preferred ] : [];
			$preferred = 0;
		}
		if ( $preferred && in_array( $preferred, $post_ids, true ) ) {
			array_unshift( $post_ids, $preferred );
		}

		foreach ( $post_ids as $candidate ) {
			$post = get_post( $candidate );
			if ( $post && is_post_publicly_viewable( $post ) && ! post_password_required( $post ) && comments_open( $candidate ) ) {
				return (int) $candidate;
			}
		}

		return 0;
	}

	/**
	 * Post a rated comment on a card's post through WordPress' own pipeline
	 * (moderation, Akismet, flood checks, notifications), then store the rating.
	 *
	 * @param object      $creation Creation row.
	 * @param int         $post_id  Post to comment on.
	 * @param int         $rating   Whole stars, 1–5.
	 * @param string      $text     Comment text.
	 * @param string      $name     Author name.
	 * @param string      $email    Author email.
	 * @param object|null $vote     Card vote the comment adopts.
	 * @return \WP_Comment|\WP_Error
	 */
	public function post_comment_for_creation( $creation, $post_id, $rating, $text, $name, $email, $vote = null ) {
		$comment = wp_handle_comment_submission(
			[
				'comment_post_ID' => (int) $post_id,
				'author'          => $name,
				'email'           => $email,
				'url'             => '',
				'comment'         => $text,
				'comment_parent'  => 0,
			]
		);

		if ( is_wp_error( $comment ) ) {
			return $comment;
		}

		$approved = '1' === (string) $comment->comment_approved ? '1' : '0';
		$this->store_comment_rating( (int) $comment->comment_ID, (int) $creation->id, $rating, $vote, $approved );

		return $comment;
	}

	/**
	 * Blank the text of a vote whose text now lives in a comment.
	 *
	 * @param int $review_id Review ID.
	 * @return object|null Fresh row.
	 */
	public function blank_review_text( $review_id ) {
		$this->update_review( (int) $review_id, [ 'review_content' => '' ] );
		return $this->get_review( (int) $review_id );
	}

	/**
	 * Any comment (any status) that points at a vote through the adoption meta.
	 *
	 * @param int $review_id Review ID.
	 * @return int Comment ID, 0 when none.
	 */
	public function get_referencing_comment_id( $review_id ) {
		if ( ! $review_id ) {
			return 0;
		}

		$ids = get_comments(
			[
				'meta_key'   => self::META_REVIEW, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => (int) $review_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'status'     => [ 'hold', 'approve', 'spam', 'trash' ],
				'number'     => 1,
				'fields'     => 'ids',
			]
		);

		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Referencing comments for many votes in one query.
	 *
	 * @param int[] $review_ids Review IDs.
	 * @return array<int,int> Review ID => comment ID (newest comment wins).
	 */
	public function get_referencing_comment_ids( $review_ids ) {
		global $wpdb;

		$review_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $review_ids ) ) ) );
		if ( ! $review_ids ) {
			return [];
		}

		$placeholders = implode( ',', array_fill( 0, count( $review_ids ), '%s' ) );
		$args         = array_merge( [ self::META_REVIEW ], array_map( 'strval', $review_ids ) );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT cm.comment_id, cm.meta_value FROM {$wpdb->commentmeta} cm
				INNER JOIN {$wpdb->comments} c ON c.comment_ID = cm.comment_id
				WHERE cm.meta_key = %s AND cm.meta_value IN ({$placeholders})
				AND c.comment_approved IN ('0','1','spam','trash')
				ORDER BY cm.comment_id ASC",
				$args
			)
		);
		// phpcs:enable

		$map = [];
		foreach ( (array) $rows as $row ) {
			// Ascending order: later (newer) comments overwrite earlier ones.
			$map[ (int) $row->meta_value ] = (int) $row->comment_id;
		}

		return $map;
	}

	/**
	 * The comment that owns a ledger row: linked, or holding it as a pending adoption.
	 *
	 * @param object $review Review row.
	 * @return int Comment ID, 0 when none.
	 */
	public function get_comment_id_for_review( $review ) {
		if ( ! empty( $review->comment_id ) ) {
			return (int) $review->comment_id;
		}

		return $this->get_referencing_comment_id( (int) $review->id );
	}

	/**
	 * Carry a reader's changed star number over to its comment. Text, author and
	 * email are never written back: comments are moderated in WordPress.
	 *
	 * @param object $review Review row (fresh, after the update).
	 */
	public function sync_from_review( $review ) {
		$comment_id = $this->get_comment_id_for_review( $review );
		if ( ! $comment_id || ! get_comment( $comment_id ) ) {
			return;
		}

		$rating = max( 1, min( 5, (int) round( (float) $review->rating ) ) );
		update_comment_meta( $comment_id, self::META_RATING, $rating );
	}

	/**
	 * @param string      $new_status New status.
	 * @param string      $old_status Old status.
	 * @param \WP_Comment $comment    Comment.
	 */
	public function on_transition_comment_status( $new_status, $old_status, $comment ) {
		if ( ! $comment || empty( $comment->comment_ID ) ) {
			return;
		}

		if ( in_array( $new_status, [ 'spam', 'trash' ], true ) ) {
			$this->remove_pending_vote( (int) $comment->comment_ID );
		}

		$this->sync_comment( (int) $comment->comment_ID, 'approved' === $new_status ? '1' : '0' );
	}

	/**
	 * A rejected comment takes the vote it adopted with it: delete the referenced
	 * row when it was still a pending adoption (no comment link) and recount.
	 * Linked rows follow the comment through sync_comment().
	 *
	 * @param int $comment_id Comment ID.
	 */
	public function remove_pending_vote( $comment_id ) {
		$review_id = (int) get_comment_meta( $comment_id, self::META_REVIEW, true );
		$row       = $review_id ? $this->get_review( $review_id ) : null;
		if ( ! $row || null !== $row->comment_id ) {
			return;
		}

		$this->delete_review( $row );
		$this->recalculate( $row );
	}

	/**
	 * @param int $comment_id Comment ID.
	 */
	public function on_edit_comment( $comment_id ) {
		$this->sync_comment( (int) $comment_id );
	}

	/**
	 * Runs before the comment is deleted.
	 *
	 * @param int $comment_id Comment ID.
	 */
	public function on_delete_comment( $comment_id ) {
		$this->remove_pending_vote( (int) $comment_id );
		$this->sync_comment( (int) $comment_id, '0' );
	}

	/**
	 * Bring the ledger row for a rated comment in line with the comment.
	 *
	 * @param int         $comment_id Comment ID.
	 * @param string|null $approved   '1' approved, '0' anything else; null reads the comment.
	 */
	public function sync_comment( $comment_id, $approved = null ) {
		$rating   = (int) get_comment_meta( $comment_id, self::META_RATING, true );
		$creation = (int) get_comment_meta( $comment_id, self::META_CREATION, true );
		if ( $rating < 1 || $rating > 5 || ! $creation ) {
			return;
		}

		$comment = get_comment( $comment_id );
		if ( ! $comment ) {
			return;
		}

		if ( null === $approved ) {
			$approved = (string) $comment->comment_approved;
		}

		$linked = $this->get_review_by_comment( $comment_id );

		if ( '1' !== (string) $approved ) {
			if ( $linked ) {
				// The row goes while the comment is out of moderation; remember
				// that it was featured so re-approval can put it back.
				if ( ! empty( $linked->is_featured ) ) {
					update_comment_meta( $comment_id, self::META_FEATURED, 1 );
				}
				if ( ! empty( $linked->{Review_Passage::COLUMN} ) ) {
					update_comment_meta( $comment_id, self::META_PASSAGE, wp_slash( $linked->{Review_Passage::COLUMN} ) );
				}
				$this->delete_review( $linked );
				$this->recalculate( $linked );
			}
			return;
		}

		$fields = [
			'rating'         => (float) $rating,
			// WordPress stores visitor comments entity-encoded (&amp;, &gt;); the
			// reviews tab prints plain text, so decode once after stripping tags.
			'review_content' => wp_specialchars_decode( wp_strip_all_tags( (string) $comment->comment_content ), ENT_QUOTES ),
			'author_name'    => wp_specialchars_decode( (string) $comment->comment_author, ENT_QUOTES ),
			'author_email'   => $comment->comment_author_email,
		];

		// A review the setup wizard copied keeps its half-star rating while the
		// comment's whole stars still round to it (CRE-370).
		$snapshot = Comments_Setup::get_snapshot( $comment_id );
		if ( $snapshot ) {
			$current = $linked ? (float) $linked->rating : (float) $snapshot['rating'];
			if ( (int) round( $current ) === $rating ) {
				$fields['rating'] = $current;
			}
		}

		if ( $linked ) {
			$this->update_review( (int) $linked->id, $fields );
			$linked->creation = $creation;
			$this->recalculate( $linked );
			return;
		}

		$candidate_id = (int) get_comment_meta( $comment_id, self::META_REVIEW, true );
		$candidate    = $candidate_id ? $this->get_review( $candidate_id ) : null;
		if ( $candidate && (int) $candidate->creation === $creation && null === $candidate->comment_id ) {
			$this->update_review(
				(int) $candidate->id,
				array_merge(
					$fields,
					[
						'source'     => self::SOURCE_COMMENT,
						'comment_id' => (int) $comment_id,
					]
				)
			);
			$this->recalculate( $candidate );
			return;
		}

		// A re-approved copied comment brings its review back under the original
		// ID (owner replies stay attached) unless that ID has been reused.
		$restore = [];
		if ( $snapshot && ! $this->get_review( (int) $snapshot['id'] ) ) {
			$restore = array_diff_key( Comments_Setup::restorable_columns( $snapshot ), $fields );
		}

		$passage = (string) get_comment_meta( $comment_id, self::META_PASSAGE, true );
		if ( '' !== $passage ) {
			$restore[ Review_Passage::COLUMN ] = $passage;
		}

		$review_id = $this->insert_review( $creation, $comment_id, $fields, $restore );
		if ( $review_id ) {
			delete_comment_meta( $comment_id, self::META_PASSAGE );
			$this->restore_featured( $comment_id, $review_id, $creation );
			$this->recalculate( (object) [ 'creation' => $creation ] );
		}
	}

	/**
	 * Re-feature a re-approved comment's review if it was featured before it
	 * left moderation — unless the card has featured another review since.
	 *
	 * @param int $comment_id Comment ID.
	 * @param int $review_id  The comment's new review row.
	 * @param int $creation   Card ID.
	 */
	private function restore_featured( $comment_id, $review_id, $creation ) {
		if ( ! get_comment_meta( $comment_id, self::META_FEATURED, true ) ) {
			return;
		}

		delete_comment_meta( $comment_id, self::META_FEATURED );

		if ( Featured_Review::get_featured_for_card( (int) $creation ) ) {
			return;
		}

		Featured_Review::mark_as_featured( (int) $review_id );
	}

	/**
	 * Star display ahead of the comment text.
	 *
	 * @param string          $text    Comment text.
	 * @param \WP_Comment|int $comment Comment object.
	 * @return string
	 */
	public function prepend_rating_display( $text, $comment = null ) {
		if ( ! $comment instanceof \WP_Comment || is_feed() ) {
			return $text;
		}

		$rating = (int) get_comment_meta( $comment->comment_ID, self::META_RATING, true );
		if ( $rating < 1 || $rating > 5 ) {
			return $text;
		}

		if ( is_admin() ) {
			/* translators: %d: star rating from 1 to 5 */
			$label = sprintf( __( 'Rating: %d/5', 'mediavine-create' ), $rating );
			return '<p><strong>' . esc_html( $label ) . '</strong></p>' . $text;
		}

		/* translators: %d: star rating from 1 to 5 */
		$aria  = sprintf( __( 'Rated %d out of 5 stars', 'mediavine-create' ), $rating );
		$stars = '';
		for ( $n = 1; $n <= 5; $n++ ) {
			$stars .= '<span class="mv-create-comment-rating-display-star' . ( $n <= $rating ? ' is-filled' : '' ) . '" aria-hidden="true">&#9733;</span>';
		}

		// Posts with more than one card say which card the rating is for.
		$for   = '';
		$cards = $this->get_post_creations( $comment->comment_post_ID, true );
		$card  = (int) get_comment_meta( $comment->comment_ID, self::META_CREATION, true );
		if ( count( $cards ) > 1 && isset( $cards[ $card ] ) && '' !== (string) $cards[ $card ]->title ) {
			/* translators: %s: recipe or project name */
			$for  = sprintf( __( 'for %s', 'mediavine-create' ), $cards[ $card ]->title );
			$aria = sprintf(
				/* translators: 1: star rating from 1 to 5, 2: recipe or project name */
				__( 'Rated %1$d out of 5 stars for %2$s', 'mediavine-create' ),
				$rating,
				$cards[ $card ]->title
			);
			$for = '<span class="mv-create-comment-rating-display-for" aria-hidden="true">' . esc_html( $for ) . '</span>';
		}

		$display = sprintf(
			'<span class="mv-create-comment-rating-display" role="img" aria-label="%1$s" data-rating="%2$d">%3$s%4$s</span>',
			esc_attr( $aria ),
			$rating,
			$stars,
			$for
		);

		// Stars on the left, the staff-only Feature button right-aligned on the
		// same line. A <span> row survives wpautop (this runs before it).
		$title = (string) get_comment_meta( $comment->comment_ID, self::META_TITLE, true );
		$title = '' !== $title ? '<strong class="mv-create-comment-title">' . esc_html( $title ) . '</strong>' : '';

		return '<span class="mv-create-comment-rating-row">' . $display . $this->feature_action( $comment ) . '</span>' . $title . $text;
	}

	/**
	 * Staff-only "Feature" button for a rated comment, shown beside its stars.
	 *
	 * Rendered inside the rating row (comment_text), which every theme prints —
	 * unlike comment_reply_link / edit_comment_link, which themes can skip. The
	 * client script wires it up; visitors never get the markup.
	 *
	 * @param \WP_Comment $comment Comment.
	 * @return string
	 */
	private function feature_action( $comment ) {
		if (
			is_admin()
			|| '1' !== (string) $comment->comment_approved
			|| ! Featured_Review::user_can_feature()
		) {
			return '';
		}

		$review = $this->get_review_by_comment( (int) $comment->comment_ID );
		if ( ! $review || self::SOURCE_COMMENT !== $review->source ) {
			return '';
		}

		// Multi-card posts: only the post's own card can be featured from here.
		if ( ! Featured_Review::can_feature_on_post( (int) $review->creation, (int) $comment->comment_post_ID ) ) {
			return '';
		}

		$featured = ! empty( $review->is_featured );
		$inner    = $featured
			? '<button type="button" class="mv-create-feature-button is-featured" aria-pressed="true"><span class="mv-create-feature-star" aria-hidden="true">&#9733;</span> ' . esc_html__( 'Featured', 'mediavine-create' ) . '</button>'
			: '<button type="button" class="mv-create-feature-button"><span class="mv-create-feature-star" aria-hidden="true">&#9734;</span> ' . esc_html__( 'Feature', 'mediavine-create' ) . '</button>';

		return sprintf(
			'<span class="mv-create-feature" data-mv-create-feature-review="%1$d" data-mv-create-creation="%2$d" data-mv-create-featured="%3$d">%4$s</span>',
			(int) $review->id,
			(int) $review->creation,
			$featured ? 1 : 0,
			$inner
		);
	}

	// Ledger (mv_reviews) access.

	/**
	 * @return string
	 */
	private function table() {
		global $wpdb;
		return $wpdb->prefix . 'mv_reviews';
	}

	/**
	 * @param int $id Review ID.
	 * @return object|null
	 */
	private function get_review( $id ) {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table; values bound via prepare().
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE id = %d", $id ) );
	}

	/**
	 * @param int $comment_id Comment ID.
	 * @return object|null
	 */
	private function get_review_by_comment( $comment_id ) {
		global $wpdb;
		$table = $this->table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table; values bound via prepare().
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE comment_id = %d LIMIT 1", $comment_id ) );
	}

	/**
	 * @param int   $id     Review ID.
	 * @param array $fields Columns to update.
	 */
	private function update_review( $id, array $fields ) {
		global $wpdb;
		$fields['modified'] = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table.
		$wpdb->update( $this->table(), $fields, [ 'id' => $id ] );
	}

	/**
	 * @param object $review Review row.
	 */
	private function delete_review( $review ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table.
		$wpdb->delete( $this->table(), [ 'id' => (int) $review->id ] );
	}

	/**
	 * @param int   $creation   Creation ID.
	 * @param int   $comment_id Comment ID.
	 * @param array $fields    Rating, content and author columns.
	 * @param array $restore   Original columns (id, created, title, ...) of a review being brought back.
	 * @return int Inserted review ID, 0 on failure.
	 */
	private function insert_review( $creation, $comment_id, array $fields, array $restore = [] ) {
		global $wpdb;

		$now  = gmdate( 'Y-m-d H:i:s' );
		$name = (string) $fields['author_name'];
		$row  = array_merge(
			$fields,
			[
				'type'         => 'review',
				'creation'     => (int) $creation,
				/* translators: %s: reviewer's name */
				'review_title' => sprintf( __( 'Review from %s', 'mediavine-create' ), $name ),
				'created'      => $now,
				'modified'     => $now,
				'handshake'    => wp_generate_password( 32, false ),
				'source'       => self::SOURCE_COMMENT,
				'comment_id'   => (int) $comment_id,
			]
		);
		if ( $restore ) {
			$row = array_merge( $row, $restore, [ 'creation' => (int) $creation ] );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table.
		return $wpdb->insert( $this->table(), $row ) ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Recompute the card aggregate.
	 *
	 * @param object $review Any object with a `creation` property.
	 */
	private function recalculate( $review ) {
		$models = new Reviews_Models();
		$models->update_creation_rating( $review );
	}
}
