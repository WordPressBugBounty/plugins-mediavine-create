<?php
namespace Mediavine\Create;

/**
 * Comments-mode setup wizard (CRE-370).
 *
 * In comments mode the card's Comments/Reviews tabs aren't mounted, so a
 * site's existing text reviews stop showing publicly. Before a publisher
 * switches modes, the wizard checks the site's comment setup (open on recipe
 * posts? which comment system?), explains moderation, and can copy existing
 * text reviews into WordPress comments.
 *
 * Copying is reversible. Each copied comment is approved on insert (it was
 * already a published review), linked to its mv_reviews row (source =
 * 'comment', comment_id set) and carries a snapshot of the original row, so
 * undo can unlink the row, or recreate it if moderation removed it since, and
 * delete the comment. Star-only votes have no text and stay in mv_reviews.
 */
class Comments_Setup {

	/** Comment meta: snapshot (JSON) of the review a comment was copied from. */
	const META_COPIED = 'mv_create_copied_review';

	/** Comment meta on owner replies copied as child comments: the response ID. */
	const META_COPIED_RESPONSE = 'mv_create_copied_response';

	/** Formatting owner replies may carry (matches Review_Responses_API::sanitize()). */
	const RESPONSE_TAGS = [
		'p'      => [],
		'br'     => [],
		'strong' => [],
		'em'     => [],
		'b'      => [],
		'i'      => [],
	];

	/** Rows handled per copy/undo request; the admin loops until done. */
	const BATCH = 50;

	const SYSTEM_NATIVE   = 'native';
	const SYSTEM_TRELLIS  = 'trellis';
	const SYSTEM_WPDISCUZ = 'wpdiscuz';
	const SYSTEM_JETPACK  = 'jetpack';
	const SYSTEM_DISQUS   = 'disqus';
	const SYSTEM_CLOSED   = 'closed';

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'rest_api_init', [ $this, 'routes' ] );
	}

	/**
	 * REST routes (site admins only).
	 */
	public function routes() {
		$namespace = 'mv-create/v1';

		register_rest_route(
			$namespace,
			'/reviews/comments-setup',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'rest_status' ],
				'permission_callback' => [ \Mediavine\Permissions::class, 'admin' ],
			]
		);

		register_rest_route(
			$namespace,
			'/reviews/comments-setup/compatibility',
			[
				'methods'             => 'GET',
				'callback'            => [ $this, 'rest_compatibility' ],
				'permission_callback' => [ \Mediavine\Permissions::class, 'admin' ],
			]
		);

		register_rest_route(
			$namespace,
			'/reviews/comments-setup/copy',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'rest_copy' ],
				'permission_callback' => [ \Mediavine\Permissions::class, 'admin' ],
			]
		);

		register_rest_route(
			$namespace,
			'/reviews/comments-setup/undo',
			[
				'methods'             => 'POST',
				'callback'            => [ $this, 'rest_undo' ],
				'permission_callback' => [ \Mediavine\Permissions::class, 'admin' ],
			]
		);
	}

	/**
	 * @return \WP_REST_Response
	 */
	public function rest_status() {
		return new \WP_REST_Response( $this->status(), 200 );
	}

	/**
	 * @return \WP_REST_Response
	 */
	public function rest_compatibility() {
		return new \WP_REST_Response( $this->compatibility(), 200 );
	}

	/**
	 * @param \WP_REST_Request $request Request (after_id: resume cursor).
	 * @return \WP_REST_Response
	 */
	public function rest_copy( \WP_REST_Request $request ) {
		if ( ! GateKeeper::can_access( GateKeeper::FEATURE_REVIEW_COMMENTS ) ) {
			return new \WP_REST_Response(
				[
					'code'    => 'feature_locked',
					'message' => __( 'WordPress comments mode needs Pro Guides or Pro.', 'mediavine-create' ),
				],
				403
			);
		}

		return new \WP_REST_Response( $this->copy_batch( absint( $request->get_param( 'after_id' ) ) ), 200 );
	}

	/**
	 * @return \WP_REST_Response
	 */
	public function rest_undo() {
		return new \WP_REST_Response( $this->undo_batch(), 200 );
	}

	/**
	 * Just enough for the settings panel: whether the comment system can carry
	 * ratings (plugin checks plus two counts), and how many copied comments
	 * exist so removal stays reachable after a plan downgrade.
	 *
	 * @return array
	 */
	public function compatibility() {
		return [
			'system' => $this->detect_system( $this->recipe_post_counts() ),
			'copied' => $this->count_copied(),
		];
	}

	/**
	 * Everything the wizard shows.
	 *
	 * @return array
	 */
	public function status() {
		$posts   = $this->recipe_post_stats();
		$system  = $this->detect_system( $posts );
		$reviews = $this->copyable_by_placement();

		return [
			'comments'   => $posts,
			'system'     => $system,
			'moderation' => [
				'manual'              => (bool) get_option( 'comment_moderation' ),
				'previously_approved' => (bool) get_option( 'comment_previously_approved' ),
				'registration'        => (bool) get_option( 'comment_registration' ),
				'settings_url'        => admin_url( 'options-discussion.php' ),
				'comments_url'        => admin_url( 'edit-comments.php' ),
			],
			'reviews'    => [
				'copyable'  => $reviews['copyable'],
				'no_post'   => $reviews['no_post'],
				'star_only' => $this->count_star_only(),
				'copied'    => $this->count_copied(),
				'replies'   => $this->count_reader_replies(),
			],
			'mode'       => Rating_Policy::mode(),
		];
	}

	/**
	 * Counts only: published card posts, and how many have comments closed.
	 *
	 * @return array{total:int,closed:int}
	 */
	public function recipe_post_counts() {
		global $wpdb;

		$creations = $wpdb->prefix . 'mv_creations';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table name; no user input.
		$row = $wpdb->get_row(
			"SELECT COUNT(*) AS total, COALESCE(SUM(p.comment_status <> 'open'), 0) AS closed FROM {$wpdb->posts} p
			INNER JOIN (SELECT DISTINCT canonical_post_id FROM `$creations` WHERE type IN ('recipe','diy') AND canonical_post_id > 0) c
				ON c.canonical_post_id = p.ID
			WHERE p.post_status = 'publish'"
		);
		// phpcs:enable

		return [
			'total'  => $row ? (int) $row->total : 0,
			'closed' => $row ? (int) $row->closed : 0,
		];
	}

	/**
	 * Published posts that hold a recipe/how-to card (canonical posts), and how
	 * many of them have comments closed.
	 *
	 * @return array
	 */
	public function recipe_post_stats() {
		global $wpdb;

		$creations = $wpdb->prefix . 'mv_creations';
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table name; no user input.
		$rows = $wpdb->get_results(
			"SELECT p.ID, p.post_title, p.comment_status FROM {$wpdb->posts} p
			INNER JOIN (SELECT DISTINCT canonical_post_id FROM `$creations` WHERE type IN ('recipe','diy') AND canonical_post_id > 0) c
				ON c.canonical_post_id = p.ID
			WHERE p.post_status = 'publish'"
		);
		// phpcs:enable

		$closed = [];
		foreach ( (array) $rows as $row ) {
			if ( 'open' !== $row->comment_status ) {
				$closed[] = $row;
			}
		}

		$sample = [];
		foreach ( array_slice( $closed, 0, 5 ) as $row ) {
			$sample[] = [
				'id'    => (int) $row->ID,
				'title' => html_entity_decode( get_the_title( (int) $row->ID ), ENT_QUOTES ),
				'edit'  => (string) get_edit_post_link( (int) $row->ID, 'raw' ),
			];
		}

		return [
			'default_open' => 'open' === get_option( 'default_comment_status' ),
			'total'        => count( (array) $rows ),
			'closed'       => count( $closed ),
			'closed_posts' => $sample,
		];
	}

	/**
	 * Which comment system renders the comment form on recipe posts.
	 *
	 * Native and Trellis (native WordPress comments inside #mv-trellis-comments)
	 * show the star field in the comment form. wpDiscuz, Jetpack Comments and
	 * Disqus replace the form, so they aren't supported.
	 *
	 * @param array $posts recipe_post_stats() result.
	 * @return array
	 */
	public function detect_system( array $posts ) {
		$system = self::SYSTEM_NATIVE;

		if ( class_exists( 'WpdiscuzCore' ) || defined( 'WPDISCUZ_DIR_PATH' ) ) {
			$system = self::SYSTEM_WPDISCUZ;
		} elseif ( defined( 'DISQUS_VERSION' ) || function_exists( 'dsq_is_installed' ) || class_exists( 'Disqus' ) ) {
			$system = self::SYSTEM_DISQUS;
		} elseif ( class_exists( 'Jetpack' ) && method_exists( 'Jetpack', 'is_module_active' ) && \Jetpack::is_module_active( 'comments' ) ) {
			$system = self::SYSTEM_JETPACK;
		} elseif ( $posts['total'] > 0 && $posts['closed'] === $posts['total'] ) {
			$system = self::SYSTEM_CLOSED;
		} elseif ( Theme_Checker::is_trellis() ) {
			$system = self::SYSTEM_TRELLIS;
		}

		/**
		 * Filters the detected comment system for the comments-mode setup wizard.
		 *
		 * @param string $system native|trellis|wpdiscuz|jetpack|disqus|closed.
		 */
		$system = (string) apply_filters( 'cre_create_comment_system', $system );

		return [
			'id'        => $system,
			'supported' => in_array( $system, [ self::SYSTEM_NATIVE, self::SYSTEM_TRELLIS ], true ),
		];
	}

	/**
	 * SQL for card reviews that have text and no comment yet.
	 *
	 * Rows imported from comments (WPRM, Tasty, MV Recipe and comment-rating
	 * importers) keep comment_id NULL while the original comment stays on the
	 * post; copying those would duplicate it, so they're excluded.
	 *
	 * @return string
	 */
	private function copyable_where() {
		global $wpdb;
		$t = $wpdb->prefix . 'mv_reviews';
		return "(source = 'card' OR source = '' OR source IS NULL) AND comment_id IS NULL AND (TRIM(COALESCE(review_content, '')) <> '' OR " . $this->own_title_sql() . ')'
			. " AND NOT EXISTS (SELECT 1 FROM {$wpdb->comments} oc WHERE oc.comment_approved IN ('0','1')"
			. " AND TRIM(oc.comment_content) = TRIM(`$t`.review_content) AND TRIM(`$t`.review_content) <> ''"
			. " AND (oc.comment_author_email = `$t`.author_email OR oc.comment_author = `$t`.author_name))";
	}

	/**
	 * SQL true when a review has a title the reader wrote (not empty and not
	 * the "Review from {name}" title Create and the importers generate).
	 *
	 * @return string
	 */
	private function own_title_sql() {
		global $wpdb;
		// Split the translation at the placeholder: locales may put text after the name.
		/* translators: %s: reviewer name */
		$parts  = explode( '%s', __( 'Review from %s', 'mediavine-create' ), 2 );
		$prefix = $parts[0];
		$suffix = isset( $parts[1] ) ? $parts[1] : '';
		return $wpdb->prepare(
			"(TRIM(COALESCE(review_title, '')) <> '' AND review_title <> CONCAT(%s, COALESCE(author_name, '')) AND review_title <> CONCAT(%s, COALESCE(author_name, ''), %s))",
			'Review from ',
			$prefix,
			$suffix
		);
	}

	/**
	 * The title a reader wrote, or '' for empty and generated titles.
	 *
	 * @param object $row Review row.
	 * @return string
	 */
	public static function own_title( $row ) {
		$title = trim( (string) $row->review_title );
		$name  = (string) $row->author_name;
		/* translators: %s: reviewer name */
		$generated = sprintf( __( 'Review from %s', 'mediavine-create' ), $name );
		if ( '' === $title || 'Review from ' . $name === $title || $generated === $title ) {
			return '';
		}
		return $title;
	}

	/**
	 * @return int
	 */
	public function count_copyable() {
		global $wpdb;
		$table = $wpdb->prefix . 'mv_reviews';
		$where = $this->copyable_where();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table; static clause.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$table` WHERE $where" );
	}

	/**
	 * Copyable reviews split by whether their card has a post to copy them onto.
	 *
	 * @return array{copyable:int,no_post:int}
	 */
	public function copyable_by_placement() {
		global $wpdb;
		$table = $wpdb->prefix . 'mv_reviews';
		$where = $this->copyable_where();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table; static clause.
		$rows = $wpdb->get_results( "SELECT creation, COUNT(*) AS n FROM `$table` WHERE $where GROUP BY creation" );

		$ratings = new Comment_Ratings();
		$result  = [
			'copyable' => 0,
			'no_post'  => 0,
		];
		foreach ( (array) $rows as $row ) {
			$key             = $this->target_post_id( (int) $row->creation, $ratings ) ? 'copyable' : 'no_post';
			$result[ $key ] += (int) $row->n;
		}

		return $result;
	}

	/**
	 * Card ratings without text: they stay in mv_reviews (no empty comments).
	 *
	 * @return int
	 */
	public function count_star_only() {
		global $wpdb;
		$table = $wpdb->prefix . 'mv_reviews';
		$own   = $this->own_title_sql();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table; clause built with prepare().
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `$table` WHERE comment_id IS NULL AND TRIM(COALESCE(review_content, '')) = '' AND NOT $own" );
	}

	/**
	 * Comments the wizard created (any status), i.e. what undo would remove.
	 *
	 * @return int
	 */
	public function count_copied() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off admin count.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT comment_id) FROM {$wpdb->commentmeta} WHERE meta_key = %s", self::META_COPIED ) );
	}

	/**
	 * Replies people left in WordPress anywhere in a copied comment's thread
	 * (including answers to copied owner replies). Undo holds them for
	 * moderation rather than leaving them as orphaned top-level comments.
	 *
	 * @return int
	 */
	public function count_reader_replies() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off admin read.
		$roots = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT comment_id FROM {$wpdb->commentmeta} WHERE meta_key = %s", self::META_COPIED ) );

		$count = 0;
		foreach ( $this->get_descendants( array_map( 'intval', (array) $roots ) ) as $comment ) {
			if ( in_array( (string) $comment->comment_approved, [ '0', '1' ], true ) && ! get_comment_meta( (int) $comment->comment_ID, self::META_COPIED_RESPONSE, true ) ) {
				++$count;
			}
		}

		return $count;
	}

	/**
	 * Every comment below the given ones, at any depth, any status.
	 *
	 * @param int[] $parent_ids Comment IDs.
	 * @return \WP_Comment[]
	 */
	private function get_descendants( array $parent_ids ) {
		$found = [];
		$level = array_values( array_filter( $parent_ids ) );
		while ( $level ) {
			$children = get_comments(
				[
					'parent__in' => $level,
					// 'all' is only approved + pending; spam/trash branches need walking too.
					'status'     => 'any',
				]
			);
			$level    = [];
			foreach ( (array) $children as $child ) {
				$id = (int) $child->comment_ID;
				if ( ! isset( $found[ $id ] ) ) {
					$found[ $id ] = $child;
					$level[]      = $id;
				}
			}
		}

		return array_values( $found );
	}

	/**
	 * Copy the next batch of text reviews into comments.
	 *
	 * Walks reviews by id from a cursor so rows that can't be copied (no post,
	 * held by a pending comment) are skipped once rather than retried forever.
	 *
	 * @param int $after_id Resume after this review id.
	 * @return array copied, skipped, last_id, done, remaining.
	 */
	public function copy_batch( $after_id = 0 ) {
		global $wpdb;
		$table = $wpdb->prefix . 'mv_reviews';
		$where = $this->copyable_where();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table; values bound via prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `$table` WHERE id > %d AND $where ORDER BY id ASC LIMIT %d", (int) $after_id, self::BATCH ) );

		$ratings    = new Comment_Ratings();
		$pending    = $ratings->get_referencing_comment_ids( wp_list_pluck( (array) $rows, 'id' ) );
		$copied     = 0;
		$skipped    = 0;
		$last_id    = (int) $after_id;
		$creations  = [];
		$post_cache = [];

		foreach ( (array) $rows as $row ) {
			$last_id = (int) $row->id;

			// A comment already holds this row as a pending adoption.
			if ( isset( $pending[ (int) $row->id ] ) ) {
				++$skipped;
				continue;
			}

			$creation_id = (int) $row->creation;
			if ( ! array_key_exists( $creation_id, $post_cache ) ) {
				$post_cache[ $creation_id ] = $this->target_post_id( $creation_id, $ratings );
			}
			$post_id = $post_cache[ $creation_id ];

			if ( ! $post_id || ! $this->copy_review( $row, $post_id ) ) {
				++$skipped;
				continue;
			}

			++$copied;
			$creations[ $creation_id ] = true;
		}

		$this->recalculate( array_keys( $creations ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table; values bound via prepare().
		$remaining = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$table` WHERE id > %d AND $where", $last_id ) );

		return [
			'copied'    => $copied,
			'skipped'   => $skipped,
			'last_id'   => $last_id,
			'remaining' => $remaining,
			'done'      => 0 === $remaining,
		];
	}

	/**
	 * The post a card's reviews are copied onto: the first post that takes
	 * comments now, else the first published post of the card.
	 *
	 * @param int             $creation_id Creation ID.
	 * @param Comment_Ratings $ratings     Helper.
	 * @return int Post ID, 0 when the card has no published post.
	 */
	private function target_post_id( $creation_id, Comment_Ratings $ratings ) {
		$creation = Plugin::$models_v2->mv_creations->select_one( (int) $creation_id );
		if ( ! $creation || is_wp_error( $creation ) || ! in_array( $creation->type, [ 'recipe', 'diy' ], true ) ) {
			return 0;
		}

		$post_id = $ratings->get_eligible_post_id( $creation );
		if ( $post_id ) {
			return $post_id;
		}

		foreach ( $ratings->get_creation_post_ids( $creation ) as $candidate ) {
			if ( 'publish' === get_post_status( $candidate ) ) {
				return (int) $candidate;
			}
		}

		return 0;
	}

	/**
	 * Insert an approved comment for a review and link the row to it.
	 *
	 * @param object $row     Review row.
	 * @param int    $post_id Post ID.
	 * @return int Comment ID, 0 on failure.
	 */
	public function copy_review( $row, $post_id ) {
		global $wpdb;

		$created = ( ! empty( $row->created ) && '0000-00-00 00:00:00' !== $row->created ) ? $row->created : gmdate( 'Y-m-d H:i:s' );

		// Reviews are plain text; comments are stored the way WordPress stores
		// visitor comments (entities encoded). Comment_Ratings::sync_comment()
		// decodes them back for the ledger. wp_insert_comment() unslashes its
		// input, so slash it first or backslashes are lost.
		$comment_id = wp_insert_comment(
			wp_slash(
				[
					'comment_post_ID'      => (int) $post_id,
					'comment_author'       => esc_html( (string) $row->author_name ),
					'comment_author_email' => sanitize_email( (string) $row->author_email ),
					'comment_author_url'   => '',
					'comment_author_IP'    => '',
					'comment_content'      => esc_html( (string) $row->review_content ),
					'comment_type'         => 'comment',
					'comment_parent'       => 0,
					'user_id'              => 0,
					'comment_date_gmt'     => $created,
					'comment_date'         => get_date_from_gmt( $created ),
					// Already-published reviews skip moderation.
					'comment_approved'     => 1,
					'comment_agent'        => 'Create',
				]
			)
		);

		if ( ! $comment_id ) {
			return 0;
		}

		update_comment_meta( $comment_id, Comment_Ratings::META_RATING, max( 1, min( 5, (int) round( (float) $row->rating ) ) ) );
		update_comment_meta( $comment_id, Comment_Ratings::META_CREATION, (int) $row->creation );
		update_comment_meta( $comment_id, Comment_Ratings::META_REVIEW, (int) $row->id );
		update_comment_meta( $comment_id, self::META_COPIED, wp_slash( wp_json_encode( (array) $row ) ) );

		// The title stays out of the comment text (sync_comment() copies that
		// back into review_content); Comment_Ratings shows it above the text.
		$title = self::own_title( $row );
		if ( '' !== $title ) {
			update_comment_meta( $comment_id, Comment_Ratings::META_TITLE, wp_slash( $title ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table.
		$wpdb->update(
			$wpdb->prefix . 'mv_reviews',
			[
				'source'     => Comment_Ratings::SOURCE_COMMENT,
				'comment_id' => (int) $comment_id,
			],
			[ 'id' => (int) $row->id ]
		);

		$this->copy_responses( (int) $row->id, (int) $comment_id, (int) $post_id );

		return (int) $comment_id;
	}

	/**
	 * Copy a review's approved owner replies as child comments, so they keep
	 * showing once the Reviews tab is gone. Undo deletes them.
	 *
	 * @param int $review_id  Review ID.
	 * @param int $comment_id Copied comment ID (the parent).
	 * @param int $post_id    Post ID.
	 */
	private function copy_responses( $review_id, $comment_id, $post_id ) {
		global $wpdb;
		$table = $wpdb->prefix . 'mv_reviews_responses';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table; values bound via prepare().
		$responses = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `$table` WHERE review_id = %d AND (status = 'approved' OR status IS NULL) ORDER BY created ASC, id ASC", $review_id ) );

		foreach ( (array) $responses as $response ) {
			$created = ( ! empty( $response->created ) && '0000-00-00 00:00:00' !== $response->created ) ? $response->created : gmdate( 'Y-m-d H:i:s' );
			$user    = ! empty( $response->author_id ) ? get_userdata( (int) $response->author_id ) : false;

			$reply_id = wp_insert_comment(
				wp_slash(
					[
						'comment_post_ID'      => $post_id,
						'comment_author'       => esc_html( $user ? $user->display_name : (string) $response->author_name ),
						'comment_author_email' => sanitize_email( $user ? $user->user_email : (string) $response->author_email ),
						'comment_author_url'   => '',
						'comment_author_IP'    => '',
						// Same allowlist the Reviews tab renders replies with (Review_Responses_API::sanitize()).
						'comment_content'      => wp_kses( (string) $response->content, self::RESPONSE_TAGS ),
						'comment_type'         => 'comment',
						'comment_parent'       => $comment_id,
						'user_id'              => $user ? (int) $user->ID : 0,
						'comment_date_gmt'     => $created,
						'comment_date'         => get_date_from_gmt( $created ),
						'comment_approved'     => 1,
						'comment_agent'        => 'Create',
					]
				)
			);

			if ( $reply_id ) {
				update_comment_meta( $reply_id, self::META_COPIED_RESPONSE, (int) $response->id );
			}
		}
	}

	/**
	 * Undo the next batch of copied comments: give each review back to the card
	 * (recreating it from the snapshot if moderation removed it), then delete
	 * the comment.
	 *
	 * @return array undone, remaining, done.
	 */
	public function undo_batch() {
		global $wpdb;
		$table = $wpdb->prefix . 'mv_reviews';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- admin batch.
		$metas = $wpdb->get_results( $wpdb->prepare( "SELECT comment_id, meta_value FROM {$wpdb->commentmeta} WHERE meta_key = %s ORDER BY comment_id ASC LIMIT %d", self::META_COPIED, self::BATCH ) );

		$undone    = 0;
		$held      = 0;
		$creations = [];

		foreach ( (array) $metas as $meta ) {
			$comment_id = (int) $meta->comment_id;
			$snapshot   = json_decode( (string) $meta->meta_value, true );

			if ( is_array( $snapshot ) && ! empty( $snapshot['id'] ) ) {
				$this->restore_review( $comment_id, $snapshot );
				$creations[ (int) $snapshot['creation'] ] = true;
			}

			$held += $this->release_replies( $comment_id );

			// Drop the rating meta first so deleting the comment doesn't touch the ledger.
			delete_comment_meta( $comment_id, Comment_Ratings::META_RATING );
			delete_comment_meta( $comment_id, Comment_Ratings::META_CREATION );
			delete_comment_meta( $comment_id, Comment_Ratings::META_REVIEW );
			delete_comment_meta( $comment_id, Comment_Ratings::META_FEATURED );
			delete_comment_meta( $comment_id, Comment_Ratings::META_PASSAGE );
			delete_comment_meta( $comment_id, self::META_COPIED );
			wp_delete_comment( $comment_id, true );
			++$undone;
		}

		$this->recalculate( array_keys( $creations ) );

		$remaining = $this->count_copied();

		return [
			'undone'    => $undone,
			'held'      => $held,
			'remaining' => $remaining,
			'done'      => 0 === $remaining,
		];
	}

	/**
	 * Before a copied comment is deleted: delete the owner replies the wizard
	 * copied under it, and hold any other replies for moderation, so they
	 * don't resurface as unrelated top-level comments.
	 *
	 * @param int $comment_id Copied comment ID.
	 * @return int Replies held.
	 */
	private function release_replies( $comment_id ) {
		$held   = 0;
		$copies = [];

		// Hold first: deleting a comment reparents its children, so walk the
		// whole thread before anything moves.
		foreach ( $this->get_descendants( [ (int) $comment_id ] ) as $reply ) {
			$reply_id = (int) $reply->comment_ID;
			if ( get_comment_meta( $reply_id, self::META_COPIED_RESPONSE, true ) ) {
				$copies[] = $reply_id;
			} elseif ( '1' === (string) $reply->comment_approved ) {
				wp_set_comment_status( $reply_id, 'hold' );
				++$held;
			}
		}

		foreach ( $copies as $copy_id ) {
			wp_delete_comment( $copy_id, true );
		}

		return $held;
	}

	/**
	 * Hand a copied comment's review back to the card.
	 *
	 * The comment's live row wins (it carries any edits made since). That row
	 * normally has the snapshot's ID; if it doesn't (a re-approval before this
	 * fix inserted a new one), it moves back to that ID so owner replies
	 * reattach. With no live row (the comment is unapproved, spam or trash),
	 * the review is recreated from the snapshot.
	 *
	 * @param int   $comment_id Copied comment ID.
	 * @param array $snapshot   Review row as it was when copied.
	 */
	private function restore_review( $comment_id, array $snapshot ) {
		global $wpdb;
		$table     = $wpdb->prefix . 'mv_reviews';
		$review_id = (int) $snapshot['id'];

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table; values bound via prepare().
		$live  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$table` WHERE comment_id = %d LIMIT 1", $comment_id ) );
		$taken = (bool) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM `$table` WHERE id = %d", $review_id ) );

		if ( $live ) {
			$fields = [
				'source'     => 'card',
				'comment_id' => null,
			];
			if ( (int) $live->id !== $review_id && ! $taken ) {
				$fields = array_merge( $fields, [ 'id' => $review_id ], self::response_stats( $review_id ) );
			}
			$wpdb->update( $table, $fields, [ 'id' => (int) $live->id ] );
			// phpcs:enable
			return;
		}

		if ( $taken ) {
			// phpcs:enable
			return;
		}

		// Only whether it was featured when moderation removed it counts; the
		// snapshot's flag may be stale (unfeatured since the copy).
		$featured = (bool) get_comment_meta( $comment_id, Comment_Ratings::META_FEATURED, true );
		$restore  = array_merge(
			self::restorable_columns( $snapshot ),
			[
				'source'      => 'card',
				'comment_id'  => null,
				'is_featured' => ( $featured && ! Featured_Review::get_featured_for_card( (int) $snapshot['creation'] ) ) ? 1 : 0,
			]
		);
		$passage  = (string) get_comment_meta( $comment_id, Comment_Ratings::META_PASSAGE, true );
		if ( '' !== $passage ) {
			$restore[ Review_Passage::COLUMN ] = $passage;
		}
		$wpdb->insert( $table, $restore );
		// phpcs:enable
	}

	/**
	 * A copied comment's snapshot of the review it came from.
	 *
	 * @param int $comment_id Comment ID.
	 * @return array|null Review row, or null for comments the wizard didn't copy.
	 */
	public static function get_snapshot( $comment_id ) {
		$raw = get_comment_meta( (int) $comment_id, self::META_COPIED, true );
		if ( ! $raw ) {
			return null;
		}

		$snapshot = json_decode( (string) $raw, true );
		return ( is_array( $snapshot ) && ! empty( $snapshot['id'] ) ) ? $snapshot : null;
	}

	/**
	 * Snapshot columns that bring a review back as it was (ID included, so owner
	 * replies stay attached), with reply stats recounted from the replies table.
	 *
	 * @param array $snapshot Review row as it was when copied.
	 * @return array
	 */
	public static function restorable_columns( array $snapshot ) {
		$columns = array_intersect_key(
			$snapshot,
			array_flip(
				[
					'id',
					'type',
					'review_title',
					'creation',
					'review_content',
					'author_email',
					'author_name',
					'rating',
					'edited_by_admin',
					'edited_by_user',
					'created',
					'modified',
					'handshake',
					'notify_responses',
				]
			)
		);

		return array_merge( $columns, self::response_stats( (int) $snapshot['id'] ) );
	}

	/**
	 * Reply stats for a review ID, from the replies table.
	 *
	 * @param int $review_id Review ID.
	 * @return array has_responses, response_count, last_response_date.
	 */
	public static function response_stats( $review_id ) {
		global $wpdb;
		$responses = $wpdb->prefix . 'mv_reviews_responses';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin table; values bound via prepare().
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, MAX(created) AS last FROM `$responses` WHERE review_id = %d", (int) $review_id ) );
		$count = $row ? (int) $row->n : 0;

		return [
			'has_responses'      => $count > 0 ? 1 : 0,
			'response_count'     => $count,
			'last_response_date' => $count ? $row->last : null,
		];
	}

	/**
	 * Recompute aggregates for the given cards.
	 *
	 * @param int[] $creation_ids Creation IDs.
	 */
	private function recalculate( array $creation_ids ) {
		$models = new Reviews_Models();
		foreach ( array_filter( array_map( 'intval', $creation_ids ) ) as $creation_id ) {
			$models->update_creation_rating( (object) [ 'creation' => $creation_id ] );
		}
	}
}
