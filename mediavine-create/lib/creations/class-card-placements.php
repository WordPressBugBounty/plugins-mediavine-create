<?php
namespace Mediavine\Create;

defined( 'ABSPATH' ) || exit; // Exit if accessed directly.

/**
 * Only someone with Create access can make a card public by placing it.
 *
 * A card is public while it is recorded against a post any visitor can open.
 * When someone without access places a card that isn't public yet, the post
 * holds it: the card isn't recorded against that post, so nothing that follows
 * the record (the post, print, Interactive Mode, search engines, the Recipe
 * Index) shows it. An update by someone with access lets it through.
 *
 * Decided when a post is saved, and kept with the post, so it doesn't change
 * when a person's role does or their account is deleted. A post saved before
 * this existed has nothing stored and holds nothing.
 */
class Card_Placements {

	/**
	 * Post meta. `held`: cards waiting for someone with access. `kept`: cards
	 * recorded in this post that its content doesn't show, such as from a page
	 * builder. `lent`: cards let through only because they were public elsewhere,
	 * looked at again if this post isn't public yet. `unseen`: the last save was by someone without access, so a card
	 * found on the page but in neither the content nor `kept` is held too.
	 */
	const META = '_cre_card_placements';

	/** Transient prefix: a card someone without access took off its public post. */
	const RELEASED = 'cre_card_released_';

	/** @var array|null Set while an import or undo runs: the cards to place, and in which posts. See without_approving(). */
	private static $importing = null;

	/** @var Card_Placements|null */
	private static $instance = null;

	/**
	 * @return Card_Placements
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->init();
		}
		return self::$instance;
	}

	private function init() {
		// Before Creations::handle_save_post(), which needs the answer.
		add_action( 'post_updated', [ $this, 'post_saved' ], 5, 3 );
		add_action( 'attachment_updated', [ $this, 'post_saved' ], 5, 3 );
		add_action( 'wp_insert_post', [ $this, 'post_inserted' ], 5, 3 );
		add_action( 'add_attachment', [ $this, 'post_inserted' ], 5 );
		add_action( 'wp_trash_post', [ $this, 'post_trashed' ], 5 );
		add_action( 'transition_post_status', [ $this, 'scheduled_post_published' ], 5, 3 );
		add_action( 'rest_api_init', [ $this, 'register_rest_field' ] );
		add_action( 'admin_notices', [ $this, 'classic_editor_notice' ] );
	}

	/**
	 * @param int           $post_id Post ID.
	 * @param \WP_Post|null $post    Post.
	 * @param bool          $update  Whether the post already existed.
	 */
	public function post_inserted( $post_id, $post = null, $update = false ) {
		if ( ! $update ) {
			$this->post_saved( $post_id, $post ?: get_post( $post_id ) );
		}
	}

	/**
	 * Work out which cards a saved post holds.
	 *
	 * @param int           $post_id Post ID.
	 * @param \WP_Post      $post    Post as saved.
	 * @param \WP_Post|null $before  Post before the save; null for a new one.
	 */
	public function post_saved( $post_id, $post, $before = null ) {
		if ( ! $post || 'auto-draft' === $post->post_status || in_array( $post->post_type, [ 'revision', 'mv_create' ], true ) ) {
			return;
		}

		// Elementor keeps the page as it was drawn, with or without its cards.
		// Last thing, because answering this request can draw the page again.
		if ( class_exists( '\\Elementor\\Plugin', false ) ) {
			add_action(
				'shutdown',
				static function () use ( $post_id ) {
					delete_post_meta( $post_id, '_elementor_element_cache' );
				}
			);
		}

		$importing = null !== self::$importing;
		$placed    = $importing && in_array( (int) $post_id, self::$importing['posts'], true ) ? self::$importing['place'] : [];
		$user_id   = get_current_user_id();
		if ( ! $importing && ! $user_id && self::is_trusted_task( $post ) ) {
			return;
		}

		$state    = self::state( $post_id );
		$shown    = self::cards_in( $post->post_content );
		// The editor saves into an auto-draft before the first real save.
		$before   = $before && 'auto-draft' !== $before->post_status ? $before : null;
		$previous = $before ? self::cards_in( $before->post_content ) : [];
		$recorded = $before ? Creations::cards_recorded_in_post( $post_id ) : [];
		// Recorded, but the content never showed it: a page builder or pattern.
		$elsewhere = array_diff( $recorded, $shown, $previous );

		if ( ! $importing && $user_id && \Mediavine\Permissions::user_has_access( $user_id ) ) {
			foreach ( array_merge( $shown, $recorded ) as $card_id ) {
				delete_transient( self::RELEASED . $card_id );
			}
			// Throwing a post away doesn't approve its cards.
			if ( 'trash' === $post->post_status ) {
				return;
			}
			// They saw the post with its patterns, so that covers those too.
			foreach ( self::patterns_in( $post->post_content ) as $pattern_id ) {
				$pattern = self::state( $pattern_id );
				self::save_state( $pattern_id, [], $pattern['kept'], false );
			}
			self::save_state( $post_id, [], array_merge( $state['kept'], $elsewhere ), false );
			return;
		}

		// Opening a post that was private or locked shows its cards for the
		// first time. A scheduled task (nobody signed in) is left to do it.
		$unlocked = ( $user_id || $importing ) && $before && (
			( 'private' === $before->post_status && 'private' !== $post->post_status ) ||
			( '' !== (string) $before->post_password && $before->post_password !== $post->post_password )
		);
		$was_open = $before && self::is_open( $before );

		$held = [];
		$lent = [];
		foreach ( $shown as $card_id ) {
			if ( in_array( $card_id, $placed, true ) ) {
				continue;
			}
			$waits = in_array( $card_id, $state['held'], true );
			if ( $importing && $waits ) {
				$held[] = $card_id; // Still shown for as long as another post shows it.
				continue;
			}
			$was_lent = in_array( $card_id, $state['lent'], true );
			if ( ! $unlocked && ! $waits ) {
				if ( $was_open && ( in_array( $card_id, $previous, true ) || in_array( $card_id, $recorded, true ) ) ) {
					continue;
				}
				if ( ! $was_lent && in_array( $card_id, $previous, true ) ) {
					continue;
				}
			}
			if ( self::was_released( $card_id, $post_id ) || Creations::is_public_outside_post( $card_id, $post_id ) ) {
				$lent[] = $card_id;
			} else {
				$held[] = $card_id;
			}
		}

		if ( $was_open && ! $importing ) {
			$gone = self::is_open( $post ) ? array_diff( $recorded, $shown ) : $recorded;
			self::release( $gone );
		}

		// Cards from patterns already in a post last saved with access.
		foreach ( $before && ! $state['unseen'] ? self::patterns_in( $before->post_content ) : [] as $pattern_id ) {
			$elsewhere = array_merge( $elsewhere, array_diff( self::cards_in( get_post( $pattern_id )->post_content ), self::state( $pattern_id )['held'] ) );
		}

		$kept = $unlocked ? [] : array_merge( $state['kept'], $elsewhere );
		// An import tells nothing new about cards its content doesn't show.
		$unseen = ! $before || ( $user_id && ! $importing ) || $state['unseen'];
		if ( ! $unseen ) {
			// Nothing else would find these again, such as cards from a page builder.
			$held = array_merge( $held, array_diff( $state['held'], $shown, $previous, $placed ) );
		}
		self::save_state( $post_id, $held, $kept, $unseen, $lent );
	}

	/**
	 * Run part of an import or undo. Until it ends, no save approves a card, in
	 * any post: the admin running it hasn't looked at the posts it saves. Cards
	 * that readers already see stay visible.
	 *
	 * @param callable $run   What to run.
	 * @param int[]    $place Cards that take the place of ones readers could see.
	 * @param int[]    $posts Posts they could see those in.
	 * @return mixed What $run returns.
	 */
	public static function without_approving( $run, $place = [], $posts = [] ) {
		$outer           = self::$importing;
		self::$importing = [
			'place' => array_map( 'intval', $place ),
			'posts' => array_map( 'intval', $posts ),
		];
		try {
			return $run();
		} finally {
			self::$importing = $outer;
		}
	}

	/** @return bool Whether an import or undo is saving posts. */
	public static function is_importing() {
		return null !== self::$importing;
	}

	/**
	 * Make cards wait in a post. Done before saving the text that brings them
	 * back, so a request that stops halfway can't leave them public.
	 *
	 * @param int   $post_id  Post ID.
	 * @param int[] $card_ids Cards.
	 */
	public static function hold( $post_id, $card_ids ) {
		if ( ! $card_ids ) {
			return;
		}
		$state = self::state( $post_id );
		self::save_state( $post_id, array_merge( $state['held'], $card_ids ), array_diff( $state['kept'], $card_ids ), $state['unseen'], array_diff( $state['lent'], $card_ids ) );
		foreach ( $card_ids as $card_id ) {
			Creations::unassociate_post_with_creation( $card_id, $post_id );
		}
	}

	/**
	 * Forget where a card was before it's published for the first time. Older
	 * versions left records that would show it in posts nobody approved it for:
	 * a tie to a post it was never in, and posts by people without access that
	 * name it, from before cards could wait. It waits in those.
	 *
	 * @param object $card  Card row.
	 * @param int[]  $posts Posts it's about to be placed in.
	 */
	public static function start_fresh( $card, $posts ) {
		global $wpdb;

		$card_id = (int) $card->id;
		$posts   = array_map( 'intval', $posts );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- every post type and status
		$named    = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type <> 'revision' AND post_content LIKE %s AND post_content REGEXP %s",
				'%' . $wpdb->esc_like( '[mv_create' ) . '%' . $card_id . '%',
				self::pattern_for( $card_id )
			)
		);
		$recorded = array_map( 'intval', (array) json_decode( $card->associated_posts ?: '[]', true ) );
		// Page builder cards lose their record on an edit, until the next visit.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- every post type and status
		$kept     = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s", self::META, '%i:' . $card_id . ';%' ) );
		$kept     = array_filter(
			array_map( 'intval', $kept ),
			function ( $post_id ) use ( $card_id ) {
				return in_array( $card_id, self::state( $post_id )['kept'], true );
			}
		);
		$found    = array_unique( array_merge( array_map( 'intval', $named ), array_filter( $recorded ), $kept ) );
		$home     = (int) $card->canonical_post_id;
		if ( $home && ! in_array( $home, array_merge( $found, $posts ), true ) ) {
			Creations::unassociate_post_with_creation( $card_id, $home );
		}
		delete_transient( self::RELEASED . $card_id ); // It was never public.

		foreach ( array_diff( $found, $posts ) as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post || \Mediavine\Permissions::user_has_access( (int) $post->post_author ) || array_intersect( self::patterns_in( $post->post_content ), $posts ) ) {
				continue;
			}
			self::hold( $post_id, [ $card_id ] );
		}
	}

	/**
	 * Whether a text has a card's shortcode, with any quotes or spaces WordPress takes.
	 *
	 * @param string $text    Text.
	 * @param int    $card_id Card ID.
	 * @return bool
	 */
	public static function names( $text, $card_id ) {
		return (bool) preg_match( '/' . self::pattern_for( $card_id ) . '/i', $text );
	}

	/**
	 * Finds a card's shortcode in the database, with any quotes or spaces WordPress takes.
	 *
	 * @param int $card_id Card ID.
	 * @return string For REGEXP.
	 */
	public static function pattern_for( $card_id ) {
		return '\\[mv_create[^]]*key[[:space:]]*=[[:space:]]*["\']?' . (int) $card_id . '([^0-9]|$)';
	}

	/**
	 * What a post holds and keeps now, to go back to if saving it fails. Saving
	 * drops the record of cards its content doesn't show, so those are kept.
	 *
	 * @param int $post_id Post ID.
	 * @return array For restore().
	 */
	public static function snapshot( $post_id ) {
		$state         = self::state( $post_id );
		$state['kept'] = array_merge( $state['kept'], array_diff( Creations::cards_recorded_in_post( $post_id ), self::cards_in( get_post( $post_id )->post_content ) ) );
		return $state;
	}

	/**
	 * @param int   $post_id Post ID.
	 * @param array $state   From snapshot().
	 */
	public static function restore( $post_id, $state ) {
		self::save_state( $post_id, $state['held'], $state['kept'], $state['unseen'], $state['lent'] );
	}

	/**
	 * The cards nobody approved in a post: it holds them, or only shows them
	 * because they're public elsewhere.
	 *
	 * @param int $post_id Post ID.
	 * @return int[]
	 */
	public static function unapproved_in( $post_id ) {
		$state = self::state( $post_id );
		return array_values( array_unique( array_merge( $state['held'], $state['lent'] ) ) );
	}

	/**
	 * What keeps readers out of a post, whatever its cards. Approving a card in
	 * such a post doesn't approve it for a post anyone can open.
	 *
	 * @param int $post_id Post ID.
	 * @return string Empty for a post that isn't private or locked.
	 */
	public static function lock_of( $post_id ) {
		$post = get_post( $post_id );
		if ( 'private' === $post->post_status ) {
			return 'private';
		}
		return '' === (string) $post->post_password ? '' : md5( $post->post_password );
	}

	/**
	 * Let a card an import swapped into a synced pattern show in the posts that
	 * use the pattern, as the old one did.
	 *
	 * @param int $pattern_id Pattern.
	 * @param int $card_id    Card.
	 */
	public static function placed_in_pattern( $pattern_id, $card_id ) {
		global $wpdb;

		$seen = [];
		$next = [ (int) $pattern_id ];
		while ( $next ) {
			$ref    = array_shift( $next );
			$seen[] = $ref;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- every post type and status
			$posts = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_type, post_content FROM {$wpdb->posts} WHERE post_type <> 'revision' AND post_status NOT IN ( 'trash', 'auto-draft' ) AND post_content LIKE %s",
					'%' . $wpdb->esc_like( 'wp:block ' ) . '%' . $wpdb->esc_like( '"ref":' ) . '%' . $ref . '%'
				)
			);
			foreach ( $posts as $post ) {
				if ( in_array( (int) $post->ID, $seen, true ) || ! in_array( $ref, self::patterns_in( $post->post_content ), true ) ) {
					continue;
				}
				if ( 'wp_block' === $post->post_type ) {
					$next[] = (int) $post->ID;
				}
				$state = self::state( $post->ID );
				if ( $state['unseen'] ) { // Only these look for cards nobody approved.
					// A view may have held it if the import stopped before this. One in the post's own text is another matter.
					$held = in_array( (int) $card_id, self::cards_in( $post->post_content ), true ) ? $state['held'] : array_diff( $state['held'], [ (int) $card_id ] );
					self::save_state( $post->ID, $held, array_merge( $state['kept'], [ (int) $card_id ] ), true, $state['lent'] );
				}
			}
		}
	}

	/**
	 * Whether a save with nobody signed in may place cards: the site's own
	 * command line, a scheduled task that names no author, or a post by
	 * someone with access.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	private static function is_trusted_task( $post ) {
		return ( defined( 'WP_CLI' ) && WP_CLI )
			|| ( wp_doing_cron() && ! (int) $post->post_author )
			|| \Mediavine\Permissions::user_has_access( (int) $post->post_author );
	}

	/**
	 * @param int $post_id Post about to be trashed.
	 */
	public function post_trashed( $post_id ) {
		$post = get_post( $post_id );
		if ( $post && get_current_user_id() && ! \Mediavine\Permissions::is_user_authorized() && self::is_open( $post ) ) {
			self::release( Creations::cards_recorded_in_post( $post_id ) );
		}
	}

	/**
	 * Look again at cards a scheduled post was only allowed because they were
	 * public elsewhere: they may have been hidden since.
	 *
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 */
	public function scheduled_post_published( $new_status, $old_status, $post ) {
		if ( 'publish' !== $new_status || 'future' !== $old_status ) {
			return;
		}
		$state = self::state( $post->ID );
		$held  = [];
		foreach ( $state['lent'] as $card_id ) {
			if ( ! self::was_released( $card_id, $post->ID ) && ! Creations::is_public_outside_post( $card_id, $post->ID ) ) {
				$held[] = $card_id;
			}
		}
		if ( $held ) {
			self::save_state( $post->ID, array_merge( $state['held'], $held ), $state['kept'], $state['unseen'], array_diff( $state['lent'], $held ) );
		}
	}

	/**
	 * Whether a post must not make a card public.
	 *
	 * @param int $post_id Post ID.
	 * @param int $card_id Card ID.
	 * @return bool
	 */
	public static function is_held( $post_id, $card_id ) {
		$card_id = (int) $card_id;
		$post    = $post_id ? get_post( $post_id ) : null;
		if ( ! $post ) {
			return false;
		}

		// Nothing is decided until the first real save.
		if ( 'auto-draft' === $post->post_status && ! \Mediavine\Permissions::is_user_authorized() ) {
			return true;
		}

		$state = self::state( $post->ID );
		if ( in_array( $card_id, $state['held'], true ) ) {
			return true;
		}
		if ( in_array( $card_id, self::cards_in( $post->post_content ), true ) ) {
			return false;
		}

		// A synced pattern is a post of its own, with its own answer.
		foreach ( self::patterns_in( $post->post_content ) as $pattern_id ) {
			if ( in_array( $card_id, self::state( $pattern_id )['held'], true ) ) {
				return true;
			}
		}

		// A preview or a page builder's editor shows changes that aren't saved, so
		// nothing has decided on them yet. Not remembered: the post itself doesn't
		// have the card.
		if ( self::is_showing_unsaved() && ! \Mediavine\Permissions::is_user_authorized() ) {
			return ! in_array( $card_id, $state['kept'], true )
				&& ! in_array( $card_id, Creations::cards_recorded_in_post( $post->ID ), true )
				&& ! Creations::is_public_outside_post( $card_id, $post->ID );
		}

		if ( ! $state['unseen'] || in_array( $card_id, $state['kept'], true ) || Creations::is_public_outside_post( $card_id, $post->ID ) ) {
			return false;
		}

		// Remembered so the editor can say so, and the next view needn't look.
		self::save_state( $post->ID, array_merge( $state['held'], [ $card_id ] ), $state['kept'], true, $state['lent'] );
		return true;
	}

	/**
	 * Whether this request shows changes to a post that may not be saved: a
	 * preview, or a page builder drawing its editor. An ordinary view of the
	 * page, whoever is looking, is neither.
	 *
	 * @return bool
	 */
	public static function is_showing_unsaved() {
		$unsaved = is_preview() || ( wp_doing_ajax() && current_user_can( 'edit_posts' ) );

		// Beaver Builder opens the page itself, to edit it or to preview a draft.
		if ( ! $unsaved && is_callable( [ '\\FLBuilderModel', 'is_builder_active' ] ) ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only says what is being shown
			$unsaved = call_user_func( [ '\\FLBuilderModel', 'is_builder_active' ] ) || ( isset( $_GET['fl_builder_preview'] ) && current_user_can( 'edit_post', get_queried_object_id() ) );
		}

		// So does Elementor, in a frame. It checks that the user may edit the page.
		$elementor = ! $unsaved && class_exists( '\\Elementor\\Plugin', false ) ? \Elementor\Plugin::$instance : null;
		if ( ! empty( $elementor->preview ) && is_callable( [ $elementor->preview, 'is_preview_mode' ] ) ) {
			$unsaved = $elementor->preview->is_preview_mode();
		}

		/**
		 * Filters whether this request shows changes to a post that may not be
		 * saved, for page builders Create doesn't know.
		 *
		 * @param bool $unsaved Whether it does.
		 */
		return (bool) apply_filters( 'cre_create_is_showing_unsaved', $unsaved );
	}

	/**
	 * Whether a post holds a card that readers can't see anywhere.
	 *
	 * Says nothing about which card, or whether it exists.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function has_waiting_card( $post_id ) {
		$post = get_post( $post_id );
		$held = self::state( $post_id )['held'];
		foreach ( $post ? self::patterns_in( $post->post_content ) : [] as $pattern_id ) {
			$held = array_merge( $held, self::state( $pattern_id )['held'] );
		}
		foreach ( array_unique( $held ) as $card_id ) {
			if ( ! Creations::is_public_outside_post( $card_id, $post_id ) ) {
				return true;
			}
		}
		return false;
	}

	public function register_rest_field() {
		register_rest_field(
			array_values( get_post_types( [ 'show_in_rest' => true ] ) ),
			'cre_card_waiting',
			[
				'get_callback' => function ( $post ) {
					return ! empty( $post['id'] ) && current_user_can( 'edit_post', $post['id'] ) && self::has_waiting_card( (int) $post['id'] );
				},
				'schema'       => [
					'description' => __( 'Whether a Create card in this post is hidden until someone with Create access updates the post.', 'mediavine-create' ),
					'type'        => 'boolean',
					'context'     => [ 'edit' ],
					'readonly'    => true,
				],
			]
		);
	}

	/**
	 * The block editor shows the same line from register-create-blocks.tsx.
	 */
	public function classic_editor_notice() {
		$screen = get_current_screen();
		$post   = get_post();
		if ( ! $screen || 'post' !== $screen->base || ! $post || ( method_exists( $screen, 'is_block_editor' ) && $screen->is_block_editor() ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) || ! self::has_waiting_card( $post->ID ) ) {
			return;
		}
		$text = \Mediavine\Permissions::is_user_authorized()
			? __( 'A Create card in this post is hidden from readers. Update the post to show it.', 'mediavine-create' )
			: __( 'A Create card in this post is hidden from readers until someone with Create access updates the post.', 'mediavine-create' );
		printf( '<div class="notice notice-warning"><p>%s</p></div>', esc_html( $text ) );
	}

	/**
	 * Remember cards that were public until someone without access took them
	 * off their post, so moving a card to another post doesn't hide it.
	 *
	 * @param int[] $card_ids Card IDs.
	 */
	private static function release( $card_ids ) {
		foreach ( $card_ids as $card_id ) {
			set_transient( self::RELEASED . $card_id, Creations::posts_of_card( $card_id ), MONTH_IN_SECONDS );
		}
	}

	/**
	 * Whether a card was released and hasn't been put in another post since,
	 * apart from the one it is being moved to.
	 *
	 * @param int $card_id Card ID.
	 * @param int $post_id Post it is being moved to.
	 * @return bool
	 */
	private static function was_released( $card_id, $post_id ) {
		$posts = get_transient( self::RELEASED . $card_id );
		return is_array( $posts ) && ! array_diff( Creations::posts_of_card( $card_id ), $posts, [ (int) $post_id ] );
	}

	/**
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	private static function is_open( $post ) {
		return '' === (string) $post->post_password && Creations::is_post_open_to_visitors( $post );
	}

	/**
	 * Cards named by a shortcode in a post's content.
	 *
	 * @param string $content Post content.
	 * @return int[]
	 */
	public static function cards_in( $content ) {
		preg_match_all( '/\[(mv_create|mv_recipe)\b([^\]]*)/', (string) $content, $matches, PREG_SET_ORDER );
		$ids = [];
		foreach ( $matches as $match ) {
			// WordPress's own reading, so every way of writing it counts. It also
			// takes off the slash that closes a shortcode.
			$atts = shortcode_parse_atts( preg_replace( '~/$~', '', $match[2] ) );
			$atts = is_array( $atts ) ? $atts : [];
			if ( 'mv_create' === $match[1] ) {
				$ids[] = isset( $atts['key'] ) ? (int) $atts['key'] : 0;
			} elseif ( ! empty( $atts['post_id'] ) ) {
				// The shortcode of the plugin Create replaced names the old recipe.
				$ids[] = Creations::card_imported_from( $atts['post_id'] );
			}
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * The synced patterns a post uses, including those inside other patterns.
	 *
	 * @param string $content Post content.
	 * @param int[]  $found   Patterns already found.
	 * @return int[] IDs of existing patterns.
	 */
	private static function patterns_in( $content, $found = [] ) {
		preg_match_all( '/<!--\s+wp:block\s+\{[^}]*"ref":\s*(\d+)/', (string) $content, $refs );
		foreach ( array_map( 'intval', $refs[1] ) as $ref ) {
			$pattern = in_array( $ref, $found, true ) ? null : get_post( $ref );
			if ( $pattern && 'wp_block' === $pattern->post_type ) {
				$found[] = $ref;
				$found   = self::patterns_in( $pattern->post_content, $found );
			}
		}
		return $found;
	}

	/**
	 * @param int $post_id Post ID.
	 * @return array{held: int[], kept: int[], lent: int[], unseen: bool}
	 */
	private static function state( $post_id ) {
		$state = get_post_meta( $post_id, self::META, true );
		$state = is_array( $state ) ? $state : [];
		return [
			'held'   => array_map( 'intval', $state['held'] ?? [] ),
			'kept'   => array_map( 'intval', $state['kept'] ?? [] ),
			'lent'   => array_map( 'intval', $state['lent'] ?? [] ),
			'unseen' => ! empty( $state['unseen'] ),
		];
	}

	/**
	 * @param int   $post_id Post ID.
	 * @param int[] $held    Held cards.
	 * @param int[] $kept    Cards recorded here that the content doesn't show.
	 * @param bool  $unseen  Whether to hold other cards the content doesn't show.
	 * @param int[] $lent    Cards let through because they were public elsewhere.
	 */
	private static function save_state( $post_id, $held, $kept, $unseen, $lent = [] ) {
		if ( ! $held && ! $kept && ! $lent && ! $unseen ) {
			delete_post_meta( $post_id, self::META );
			return;
		}
		update_post_meta(
			$post_id,
			self::META,
			[
				'held'   => array_values( array_unique( $held ) ),
				'kept'   => array_values( array_unique( $kept ) ),
				'lent'   => array_values( array_unique( $lent ) ),
				'unseen' => (bool) $unseen,
			]
		);
	}
}
