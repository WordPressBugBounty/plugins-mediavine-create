<?php

namespace Mediavine\Create\Importers;

use Mediavine\Create\Card_Placements;
use Mediavine\Create\Creations;
use Mediavine\Create\Importers\Helpers\Embed_Locator;
use Mediavine\Create\Importers\Helpers\Lock;

/**
 * Swaps another plugin's recipe cards for Create cards in posts, and swaps them back.
 *
 * A post is either changed exactly as intended or not at all: the original is
 * kept first, and the saved post is read back and compared. When anything
 * else would change, the post goes back to how it was and the reason is
 * returned.
 */
class Post_Converter {

	const BACKUP_META = '_mv_create_import_backup';

	/** Post meta, one per card being swapped in. Only left behind when the request stops before the card is published. */
	const UNFINISHED_META = '_cre_create_import_unfinished';

	/**
	 * Post types that never hold a publisher's own copy of a card.
	 *
	 * @var string[]
	 */
	private static $skipped_types = [ 'revision', 'attachment', 'nav_menu_item', 'mv_create', 'wprm_recipe', 'wprm_list', 'tasty_recipe', 'customize_changeset', 'oembed_cache' ];

	/**
	 * WP Recipe Maker save hooks that rewrite its remaining cards or forget which post they're in.
	 *
	 * @var array[]
	 */
	private static $paused_hooks = [
		[ 'content_save_pre', [ 'WPRM_Fallback_Recipe', 'replace_shortcode_with_fallback' ] ],
		[ 'save_post', [ 'WPRM_Recipe_Saver', 'update_post' ] ],
		[ 'save_post', [ 'WPRM_List_Saver', 'update_post' ] ],
	];

	/**
	 * What decides whether and when a post is public. Swapping a card must never touch it.
	 *
	 * @var string[]
	 */
	private static $kept_fields = [ 'post_status', 'post_date', 'post_date_gmt' ];

	/**
	 * Where page builders keep their layouts. Create can't change those.
	 *
	 * @var string[]
	 */
	private static $layouts = [ '_elementor_data', '_fl_builder_data', '_bricks_page_content_2', '_breakdance_data', 'ct_builder_shortcodes', '_ct_builder_shortcodes', 'ct_builder_json', '_ct_builder_json', 'panels_data' ];

	/**
	 * Posts that hold a recipe's card.
	 *
	 * @param string $source      Importer slug.
	 * @param int    $original_id Recipe id in the other plugin.
	 * @return object[] ID, post_type, post_status, post_title.
	 */
	public static function find_posts( $source, $original_id ) {
		$original_id = (int) $original_id;
		$holding     = [];
		foreach ( self::search( $source, (string) $original_id ) as $post ) {
			try {
				$ids = array_column( Embed_Locator::find( $post->post_content, $source ), 'id' );
			} catch ( \RuntimeException $e ) {
				$ids = [ $original_id ]; // Can't tell, so let convert() report it.
			}
			if ( in_array( $original_id, $ids, true ) ) {
				unset( $post->post_content );
				$holding[ $post->ID ] = $post;
			}
		}
		foreach ( self::search_layouts( $source ) as $post ) {
			if ( in_array( $original_id, $post->ids, true ) ) {
				unset( $post->ids );
				$holding[ $post->ID ] = $post;
			}
		}
		return array_values( $holding );
	}

	/**
	 * Why the old plugin shows readers nothing for a recipe in a post, so a Create card mustn't either.
	 *
	 * WP Recipe Maker hides private and trashed recipes, whatever post they're in.
	 * It shows a draft in a public post. A recipe in a private post is private
	 * because of that post, and is published along with it, so there its card can
	 * take its place. Tasty Recipes doesn't look at a recipe's status.
	 *
	 * @param string $source      Importer slug.
	 * @param int    $original_id Recipe id in the other plugin.
	 * @param int    $post_id     Post id.
	 * @return string Code for reason(), or empty when readers see the recipe there.
	 */
	public static function hidden_because( $source, $original_id, $post_id ) {
		$importers = MV_Recipe_Importer::get_instance()->get_importers();
		$recipe    = $original_id ? get_post( $original_id ) : null; // Not get_post_status(): plugins can filter it.
		if ( ! $recipe || $importers[ $source ]['importer']::get_recipe_post_type() !== $recipe->post_type ) {
			return 'deleted';
		}
		$status = get_post_status_object( $recipe->post_status );
		if ( 'recipe_maker' !== $source || ( $status && $status->public ) || in_array( $recipe->post_status, [ 'draft', 'pending', 'future' ], true ) ) {
			return '';
		}
		$post = get_post( $post_id );
		$own  = $post && (int) $post->ID === (int) get_post_meta( $recipe->ID, 'wprm_parent_post_id', true );
		return $own && 'private' === $recipe->post_status && 'private' === $post->post_status ? '' : 'private';
	}

	/**
	 * Get a card ready to go in posts. It's published before any of them has it, so
	 * readers never get a card that isn't there yet, unless they aren't meant to see it.
	 *
	 * @param object $card        Create card.
	 * @param string $source      Importer slug.
	 * @param int    $original_id Recipe id in the other plugin.
	 * @param int[]  $post_ids    Posts with the old card.
	 * @return int[] The posts where the old plugin shows the recipe.
	 */
	public static function prepare( $card, $source, $original_id, $post_ids ) {
		self::untie_hidden_card( $card, $source, $original_id );
		$shown = array_filter(
			$post_ids,
			function ( $post_id ) use ( $source, $original_id ) {
				return ! self::hidden_because( $source, $original_id, $post_id );
			}
		);
		if ( $shown && ! $card->published ) {
			Card_Placements::start_fresh( $card, $shown );
			self::wait_after_undo( (int) $card->id, $shown );
			Creations::publish_creation( $card->id );
		}
		return $shown;
	}

	/**
	 * Posts whose swap to a card stopped partway. They may no longer have the old card.
	 *
	 * @param int $card_id Create card id.
	 * @return object[] ID, post_type, post_status, post_title.
	 */
	public static function find_unfinished( $card_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current
		$posts = $wpdb->get_results( $wpdb->prepare( "SELECT p.ID, p.post_type, p.post_status, p.post_title, p.post_content FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND pm.meta_value = %s AND p.post_status != 'trash'", self::UNFINISHED_META, (string) $card_id ) );
		return array_filter(
			$posts,
			function ( $post ) use ( $card_id ) {
				$has_card = in_array( (int) $card_id, Card_Placements::cards_in( $post->post_content ), true );
				$post->ID = (int) $post->ID;
				unset( $post->post_content );
				return $has_card && self::backup( $post->ID ); // Not when the card was taken out since, nor a copy of such a post.
			}
		);
	}

	/**
	 * In earlier versions, a card was tied to its recipe's post before it was in it, which
	 * shows readers the card. Undo that when the old plugin hides the recipe.
	 *
	 * @param object $card        Create card.
	 * @param string $source      Importer slug.
	 * @param int    $original_id Recipe id in the other plugin.
	 * @return void
	 */
	public static function untie_hidden_card( $card, $source, $original_id ) {
		$home = (int) $card->canonical_post_id;
		$post = $home ? get_post( $home ) : null;
		if ( ! $post || in_array( $home, array_map( 'intval', (array) json_decode( $card->associated_posts ?: '[]', true ) ), true ) || in_array( (int) $card->id, Card_Placements::cards_in( $post->post_content ), true ) ) {
			return; // It really is in that post.
		}
		if ( self::hidden_because( $source, $original_id, $home ) ) {
			Creations::unassociate_post_with_creation( $card->id, $home );
		}
	}

	/**
	 * Posts whose page builder layout holds a plugin's cards.
	 *
	 * @param string $source  Importer slug.
	 * @param int    $post_id Look in this post only.
	 * @return \Generator Posts with ID, post_type, post_status, post_title and ids (recipes).
	 */
	private static function search_layouts( $source, $post_id = 0 ) {
		global $wpdb;

		$skipped = implode( ',', array_fill( 0, count( self::$skipped_types ), '%s' ) );
		$layouts = implode( ',', array_fill( 0, count( self::$layouts ), '%s' ) );
		$one     = $post_id ? $wpdb->prepare( 'AND p.ID = %d', $post_id ) : '';
		$last    = 0;
		do {
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- lists of placeholders, and $one is prepared
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT m.meta_id, m.meta_value, p.ID, p.post_type, p.post_status, p.post_title
					FROM {$wpdb->postmeta} m JOIN {$wpdb->posts} p ON p.ID = m.post_id
					WHERE m.meta_key IN ( $layouts ) AND m.meta_id > %d AND m.meta_value LIKE %s $one
					AND p.post_type NOT IN ( $skipped ) AND p.post_status NOT IN ( 'trash', 'auto-draft', 'inherit' )
					ORDER BY m.meta_id LIMIT 20",
					array_merge( self::$layouts, [ $last, '%' . $wpdb->esc_like( Embed_Locator::needles( $source )[0] ) . '%' ], self::$skipped_types )
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			foreach ( $rows as $row ) {
				$last     = $row->meta_id;
				$row->ID  = (int) $row->ID;
				$row->ids = Embed_Locator::ids_in_layout( $row->meta_value, $source );
				unset( $row->meta_id, $row->meta_value );
				yield $row;
			}
		} while ( 20 === count( $rows ) );
	}

	/**
	 * The post each recipe is in, published posts first.
	 *
	 * @param string $source Importer slug.
	 * @return array Recipe id => post id.
	 */
	public static function map_recipes_to_posts( $source ) {
		$map = [];
		foreach ( self::search( $source ) as $post ) {
			try {
				$ids = array_column( Embed_Locator::find( $post->post_content, $source ), 'id' );
			} catch ( \RuntimeException $e ) {
				continue;
			}
			$rank = ( 'publish' === $post->post_status ? 0 : 2 ) + ( 'post' === $post->post_type ? 0 : 1 );
			foreach ( $ids as $id ) {
				if ( ! isset( $map[ $id ] ) || $rank < $map[ $id ][0] ) {
					$map[ $id ] = [ $rank, $post->ID ];
				}
			}
		}
		foreach ( self::search_layouts( $source ) as $post ) {
			foreach ( $post->ids as $id ) {
				$map[ $id ] = isset( $map[ $id ] ) ? $map[ $id ] : [ 3, $post->ID ];
			}
		}
		return array_map(
			function ( $entry ) {
				return $entry[1];
			},
			$map
		);
	}

	/**
	 * Posts that might hold a plugin's cards. A few at a time, since each comes with its whole text.
	 *
	 * @param string $source Importer slug.
	 * @param string $text   Other text they must contain.
	 * @return \Generator Posts with ID, post_type, post_status, post_title and post_content.
	 */
	private static function search( $source, $text = '' ) {
		global $wpdb;

		$skipped = implode( ',', array_fill( 0, count( self::$skipped_types ), '%s' ) );
		$needles = Embed_Locator::needles( $source );
		$last    = 0;
		do {
			$params = array_merge(
				[
					$last,
					'%' . $wpdb->esc_like( $needles[0] ) . '%',
					'%' . $wpdb->esc_like( end( $needles ) ) . '%',
					'%' . $wpdb->esc_like( $text ) . '%',
				],
				self::$skipped_types
			);
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- $skipped is a list of placeholders
			$posts = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT ID, post_type, post_status, post_title, post_content FROM {$wpdb->posts}
					WHERE ID > %d AND ( post_content LIKE %s OR post_content LIKE %s ) AND post_content LIKE %s
					AND post_type NOT IN ( $skipped ) AND post_status NOT IN ( 'trash', 'auto-draft', 'inherit' )
					ORDER BY ID LIMIT 50",
					$params
				)
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			foreach ( $posts as $post ) {
				$post->ID = (int) $post->ID;
				$last     = $post->ID;
				yield $post;
			}
		} while ( 50 === count( $posts ) );
	}

	/**
	 * Posts with WP Recipe Maker roundups or lists, which aren't imported.
	 *
	 * Create would need to turn each one into a list card: match its recipes to
	 * their new cards, and bring over links to other sites with their photos,
	 * credits and link settings. Until then these posts are only pointed out.
	 *
	 * @return array[] id, title, edit_url.
	 */
	public static function roundups() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE ( post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s )
				AND post_type NOT IN ( 'revision', 'wprm_list', 'wprm_recipe' ) AND post_status NOT IN ( 'trash', 'auto-draft', 'inherit' ) ORDER BY ID",
				'%[wprm-recipe-roundup-item%',
				'%[wprm-list %',
				'%<!-- wp:wp-recipe-maker/list %'
			)
		);
		return array_map( [ __CLASS__, 'describe' ], $ids );
	}

	/**
	 * Swap one recipe's cards in one post.
	 *
	 * @param int    $post_id     Post id.
	 * @param string $source      Importer slug.
	 * @param int    $original_id Recipe id in the other plugin.
	 * @param object $card        Create card.
	 * @param int[]  $others      Other posts where readers see the old card, in case another plugin copies this one there.
	 * @return string Empty when done, or why the post wasn't changed.
	 */
	public static function convert( $post_id, $source, $original_id, $card, $others = [] ) {
		if ( ! Lock::take( 'post' . $post_id ) ) {
			return self::reason( 'busy' );
		}
		try {
			return self::convert_locked( $post_id, $source, (int) $original_id, $card, $others );
		} finally {
			Lock::release( 'post' . $post_id );
		}
	}

	/**
	 * Swap one recipe's cards in one post, once no other request is changing it.
	 *
	 * @param int    $post_id     Post id.
	 * @param string $source      Importer slug.
	 * @param int    $original_id Recipe id in the other plugin.
	 * @param object $card        Create card.
	 * @param int[]  $others      See convert().
	 * @return string Empty when done, or why the post wasn't changed.
	 */
	private static function convert_locked( $post_id, $source, $original_id, $card, $others ) {
		$content = self::read( $post_id );
		if ( null === $content ) {
			return self::reason( 'missing' );
		}
		// Cards in templates show on other people's posts, which hold cards nobody approved there.
		$type = get_post_type_object( get_post_type( $post_id ) );
		if ( $type && ! $type->public && ! $type->publicly_queryable && 'wp_block' !== $type->name ) {
			return self::reason( 'container' );
		}
		$hidden = self::hidden_because( $source, $original_id, $post_id );
		if ( $hidden ) {
			return self::reason( $hidden );
		}
		foreach ( self::search_layouts( $source, (int) $post_id ) as $layout ) {
			if ( in_array( $original_id, $layout->ids, true ) ) {
				return self::reason( 'layout' );
			}
		}

		try {
			$embeds = Embed_Locator::find( $content, $source );
		} catch ( \RuntimeException $e ) {
			return self::reason( 'unreadable' );
		}

		$problems = array_filter( array_column( $embeds, 'problem' ) );
		if ( $problems ) {
			return self::reason( reset( $problems ) );
		}

		$thumbnail = $card->thumbnail_id ? (string) wp_get_attachment_url( $card->thumbnail_id ) : '';
		$shortcode = MV_Recipe_Importer::format_mv_create_shortcode( $card->id, $card->title, $thumbnail, $card->type ?: 'recipe' );
		$block     = self::as_saved( $post_id, MV_Recipe_Importer::get_gutenberg_block_from_shortcode( $shortcode ), (int) $card->id );
		$shortcode = self::as_saved( $post_id, $shortcode, (int) $card->id );
		$new       = $content;
		$swaps     = [];

		foreach ( array_reverse( $embeds ) as $embed ) { // Last first, so earlier positions stay right.
			if ( $embed['id'] !== $original_id ) {
				continue;
			}
			array_unshift(
				$swaps,
				[
					'source'      => $source,
					'original_id' => $original_id,
					'card'        => (int) $card->id,
					'old'         => substr( $content, $embed['start'], $embed['length'] ),
				]
			);
			$new = substr_replace( $new, $embed['block'] ? $block : $shortcode, $embed['start'], $embed['length'] );
		}

		$previous = self::backup( $post_id, $content );
		if ( ! $swaps ) {
			if ( ! in_array( (int) $card->id, Card_Placements::cards_in( $content ), true ) ) {
				return self::reason( 'missing' );
			}
			if ( $previous && in_array( (string) $card->id, get_post_meta( $post_id, self::UNFINISHED_META ), true ) ) {
				// An earlier request stopped after saving the text. Save it again for the rest.
				$problem = self::write( $post_id, $content, $content, [ (int) $card->id ], [], $others );
				if ( $problem ) {
					return self::reason( $problem );
				}
				self::swapped( $post_id, $previous, (int) $card->id );
			}
			return ''; // Or another plugin copied it here.
		}

		$backup   = self::next_backup( $previous, $post_id, $content, $new, $swaps );
		// Until the post is saved, keep the earlier backup too, in case the request dies in between.
		if ( ! self::store_backup( $post_id, array_merge( $backup, [ 'before' => $previous ?: [] ] ) ) ) {
			self::put_backup( $post_id, $previous );
			return self::reason( 'backup' );
		}

		delete_post_meta( $post_id, self::UNFINISHED_META, (string) $card->id );
		add_post_meta( $post_id, self::UNFINISHED_META, (string) $card->id );
		$problem = self::write( $post_id, $content, $new, [ (int) $card->id ], [], $others );
		if ( $problem ) {
			self::put_backup( $post_id, $previous );
			delete_post_meta( $post_id, self::UNFINISHED_META, (string) $card->id );
			return self::reason( $problem );
		}
		self::swapped( $post_id, $backup, (int) $card->id );
		return '';
	}

	/**
	 * The steps left in a post once a swap is saved.
	 *
	 * @param int   $post_id Post id.
	 * @param array $backup  Backup to keep.
	 * @param int   $card_id Create card id.
	 */
	private static function swapped( $post_id, $backup, $card_id ) {
		self::put_backup( $post_id, $backup );
		if ( 'wp_block' === get_post_type( $post_id ) ) {
			Card_Placements::placed_in_pattern( $post_id, $card_id );
		}
	}

	/**
	 * Publish a swapped card with its home post. Only then is its swap finished.
	 *
	 * @param int   $card_id  Create card id.
	 * @param int[] $post_ids Posts it was swapped in.
	 */
	public static function finish( $card_id, $post_ids ) {
		Creations::publish_creation( $card_id );
		foreach ( $post_ids as $post_id ) {
			delete_post_meta( $post_id, self::UNFINISHED_META, (string) $card_id );
		}
	}

	/**
	 * A new card the way this site will save it. Some roles' save filters write `&` or `<` in a title differently.
	 *
	 * @param int    $post_id Post id.
	 * @param string $markup  New card.
	 * @param int    $card_id Create card id.
	 * @return string
	 */
	private static function as_saved( $post_id, $markup, $card_id ) {
		$paused = self::pause_hooks();
		try {
			$saved = wp_unslash( sanitize_post_field( 'post_content', wp_slash( $markup ), $post_id, 'db' ) );
		} finally {
			self::resume_hooks( $paused );
		}

		try {
			$found = Embed_Locator::find( $saved, 'create' );
		} catch ( \RuntimeException $e ) {
			return $markup;
		}
		$whole = 1 === count( $found ) && $card_id === $found[0]['id'] && ! $found[0]['problem'] && strlen( $saved ) === $found[0]['length'];
		return $whole ? $saved : $markup;
	}

	/**
	 * Posts that can be put back.
	 *
	 * @return array[] id, title, edit_url, sources (importer slugs).
	 */
	public static function undoable() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current
		$ids  = $wpdb->get_col( $wpdb->prepare( "SELECT pm.post_id FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_status != 'trash' ORDER BY pm.post_id", self::BACKUP_META ) );
		$rows = [];
		foreach ( $ids as $id ) {
			$backup = self::backup( $id );
			if ( $backup ) {
				$rows[] = array_merge( self::describe( $id ), [ 'sources' => array_values( array_unique( array_column( $backup['swaps'], 'source' ) ) ) ] );
			}
			wp_cache_delete( $id, 'post_meta' ); // Each holds a whole post.
		}
		return $rows;
	}

	/**
	 * Put a post back to how it was before importing.
	 *
	 * Text written since the import is kept. When the old cards can't be put back
	 * around it, nothing changes unless $force is set, which restores the whole
	 * original after saving the current version as a revision.
	 *
	 * @param int  $post_id Post id.
	 * @param bool $force   Restore the original even if later edits are lost.
	 * @return array status, reason, can_force and swaps (the cards put back).
	 */
	public static function undo( $post_id, $force = false ) {
		if ( ! Lock::take( 'post' . $post_id ) ) {
			return self::undo_result( self::reason( 'busy' ) );
		}
		try {
			return Card_Placements::without_approving(
				function () use ( $post_id, $force ) {
					return self::undo_locked( $post_id, $force );
				}
			);
		} finally {
			Lock::release( 'post' . $post_id );
		}
	}

	/**
	 * Put a post back, once no other request is changing it.
	 *
	 * @param int  $post_id Post id.
	 * @param bool $force   Restore the original even if later edits are lost.
	 * @return array See undo().
	 */
	private static function undo_locked( $post_id, $force ) {
		$content = self::read( $post_id );
		$backup  = self::backup( $post_id, $content );
		if ( ! $backup || null === $content ) {
			return self::undo_result( self::reason( 'no_backup' ) );
		}

		if ( $force || md5( $content ) === $backup['hash'] || $content === $backup['original'] ) {
			$restored = $backup['original'];
		} else {
			$restored = self::put_cards_back( $content, $backup['swaps'] );
			if ( null === $restored ) {
				return self::undo_result( self::reason( 'edited' ), [], true );
			}
		}

		if ( $force && function_exists( 'wp_save_post_revision' ) ) {
			wp_save_post_revision( $post_id );
		}

		// Saved even when the text is already back: an earlier undo may have stopped before the rest.
		// Cards this brings back, and swapped ones that were also in the original. They go back to how they were:
		// approved or waiting. Approved in a private post doesn't count once anyone can open it.
		$cards   = Card_Placements::cards_in( $restored );
		$back    = array_merge( array_diff( $cards, Card_Placements::cards_in( $content ) ), array_intersect( $cards, array_column( $backup['swaps'], 'card' ) ) );
		$opened  = '' !== $backup['lock'] && Card_Placements::lock_of( $post_id ) !== $backup['lock'];
		$wait    = $opened ? $back : array_intersect( $back, $backup['held'] );
		foreach ( array_diff( $backup['held'], $cards ) as $card_id ) {
			// To be safe, also one that only looks like the card's shortcode.
			if ( Card_Placements::names( $restored, $card_id ) && ! Card_Placements::names( $content, $card_id ) ) {
				$wait[] = $card_id;
			}
		}
		$problem = self::write( $post_id, $content, $restored, array_diff( $back, $wait ), $wait );
		if ( $problem ) {
			return self::undo_result( self::reason( $problem ) );
		}
		foreach ( array_diff( array_unique( array_column( $backup['swaps'], 'card' ) ), Card_Placements::cards_in( $restored ) ) as $card_id ) {
			Creations::unassociate_post_with_creation( $card_id, $post_id );
		}

		return self::undo_result( '', $backup['swaps'] );
	}

	/**
	 * Forget a post's original, once everything about its undo is done.
	 *
	 * @param int $post_id Post id.
	 */
	public static function forget( $post_id ) {
		delete_post_meta( $post_id, self::UNFINISHED_META );
		delete_post_meta( $post_id, self::BACKUP_META );
	}

	/**
	 * Build an undo result.
	 *
	 * @param string $reason    Why it failed, or empty.
	 * @param array  $swaps     Cards put back.
	 * @param bool   $can_force Whether restoring the whole original would work.
	 * @return array
	 */
	private static function undo_result( $reason, $swaps = [], $can_force = false ) {
		return [
			'status'    => $reason ? 'failed' : 'restored',
			'reason'    => $reason,
			'can_force' => $can_force,
			'swaps'     => $swaps,
		];
	}

	/**
	 * Swap Create cards back to what they replaced, leaving other text alone.
	 *
	 * @param string $content Current content.
	 * @param array  $swaps   Recorded swaps. Swaps of one card are in document order.
	 * @return string|null Null when the cards no longer line up.
	 */
	private static function put_cards_back( $content, $swaps ) {
		$old = [];
		foreach ( $swaps as $swap ) {
			$old[ $swap['card'] ][] = $swap['old'];
		}

		try {
			$embeds = Embed_Locator::find( $content, 'create' );
		} catch ( \RuntimeException $e ) {
			return null;
		}
		if ( array_filter( array_column( $embeds, 'problem' ) ) ) {
			return null;
		}

		$ours = array_filter(
			$embeds,
			function ( $embed ) use ( $old ) {
				return isset( $old[ $embed['id'] ] );
			}
		);
		foreach ( $old as $card => $texts ) {
			if ( count( array_keys( array_column( $ours, 'id' ), $card, true ) ) !== count( $texts ) ) {
				return null;
			}
		}

		foreach ( array_reverse( $ours ) as $embed ) {
			$content = substr_replace( $content, array_pop( $old[ $embed['id'] ] ), $embed['start'], $embed['length'] );
		}
		return $content;
	}

	/**
	 * Work out the backup to keep for a swap that's about to happen.
	 *
	 * @param array|null $previous Backup from an earlier swap in this post.
	 * @param int        $post_id  Post id.
	 * @param string     $content  Content now.
	 * @param string     $new      Content after the swap.
	 * @param array      $swaps    The new swaps.
	 * @return array
	 */
	private static function next_backup( $previous, $post_id, $content, $new, $swaps ) {
		$backup = [
			'version'  => 1,
			'post'     => (int) $post_id,
			'original' => $content,
			'swaps'    => $swaps,
			'hash'     => md5( $new ),
			'date'     => gmdate( 'Y-m-d H:i:s' ),
			'held'     => Card_Placements::unapproved_in( $post_id ),
			'lock'     => Card_Placements::lock_of( $post_id ),
		];
		if ( $previous ) {
			$backup['held'] = array_values( array_unique( array_merge( $previous['held'], $backup['held'] ) ) );
			$backup['lock'] = $previous['lock'] ?: $backup['lock'];
		}

		if ( ! $previous || $previous['original'] === $content ) {
			return $backup;
		}

		$backup['swaps'] = array_merge( $previous['swaps'], $swaps );

		if ( md5( $content ) === $previous['hash'] ) {
			$backup['original'] = $previous['original'];
			return $backup;
		}

		// Edited between two swaps: keep those edits in the original too, if that can be worked out.
		$original = self::put_cards_back( $content, $previous['swaps'] );
		if ( null === $original ) {
			$backup['original'] = $previous['original'];
			$backup['hash']     = '';
		} else {
			$backup['original'] = $original;
		}
		return $backup;
	}

	/**
	 * Save new content, then check that's exactly what was saved.
	 *
	 * @param int    $post_id Post id.
	 * @param string $old     Content now.
	 * @param string $new     Content to save.
	 * @param int[]  $place   Cards that show in the new content without anyone approving them.
	 * @param int[]  $wait    Cards that wait in the new content.
	 * @param int[]  $others  Other posts the cards to place may show in.
	 * @return string Empty when done, or the problem.
	 */
	private static function write( $post_id, $old, $new, $place, $wait, $others = [] ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the exact row, to restore it if saving goes wrong
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $post_id ), ARRAY_A );
		if ( ! $row || $row['post_content'] !== $old ) {
			return 'busy';
		}

		$cards  = Card_Placements::snapshot( $post_id );
		$paused = self::pause_hooks();
		try {
			// Ask the site's save filters first, so most refusals never touch the post.
			$slashed = wp_slash( $new );
			if ( sanitize_post_field( 'post_content', $slashed, $post_id, 'db' ) !== $slashed ) {
				return 'filtered';
			}

			$saved   = false;
			$problem = 'save';
			// WordPress works out the status and dates again on every save, which could publish or unpublish a post.
			$keep  = array_intersect_key( $row, array_flip( self::$kept_fields ) );
			$guard = function ( $data, $postarr ) use ( $post_id, $keep ) {
				return isset( $postarr['ID'] ) && (int) $postarr['ID'] === (int) $post_id ? array_merge( $data, $keep ) : $data;
			};
			$timer = wp_next_scheduled( 'publish_future_post', [ (int) $post_id ] );
			add_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX, 2 );
			try {
				Card_Placements::hold( $post_id, $wait );
				$saved = Card_Placements::without_approving(
					function () use ( $post_id, $slashed ) {
						return wp_update_post(
							[
								'ID'            => $post_id,
								'post_content'  => $slashed,
								'page_template' => '', // Leaves the template alone. One that's gone would cut the save short.
							],
							true
						);
					},
					$place,
					array_merge( [ $post_id ], $others )
				);
			} catch ( \Throwable $e ) {
				$problem = 'save';
			} finally {
				remove_filter( 'wp_insert_post_data', $guard, PHP_INT_MAX );
				if ( ! $timer ) {
					wp_clear_scheduled_hook( 'publish_future_post', [ (int) $post_id ] );
				}
			}

			if ( self::read( $post_id ) === $new && self::read_kept( $post_id ) === $keep ) {
				return '';
			}
			if ( $saved && ! is_wp_error( $saved ) ) {
				$problem = 'filtered';
			}

			unset( $row['ID'] );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- must bypass the filters that just changed the post
			$wpdb->update( $wpdb->posts, $row, [ 'ID' => $post_id ] );
			clean_post_cache( $post_id );
			Card_Placements::restore( $post_id, $cards );
			MV_Recipe_Importer::get_instance()->mv_creations->handle_save_post( $post_id );
			return $problem;
		} finally {
			self::resume_hooks( $paused );
		}
	}

	/**
	 * Post content straight from the database.
	 *
	 * @param int $post_id Post id.
	 * @return string|null
	 */
	private static function read( $post_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- a cached copy could be stale
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT post_content FROM {$wpdb->posts} WHERE ID = %d", $post_id ) );
		return $row ? $row->post_content : null; // get_var() would return null for an empty post too.
	}

	/**
	 * Status and dates straight from the database.
	 *
	 * @param int $post_id Post id.
	 * @return array|null
	 */
	private static function read_kept( $post_id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- a cached copy could be stale
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $post_id ), ARRAY_A );
		return $row ? array_intersect_key( $row, array_flip( self::$kept_fields ) ) : null;
	}

	/**
	 * Take the other plugins' save hooks off, remembering their priorities.
	 *
	 * @return array[]
	 */
	private static function pause_hooks() {
		$paused = [];
		foreach ( self::$paused_hooks as list( $hook, $callback ) ) {
			$priority = has_filter( $hook, $callback );
			if ( false !== $priority ) {
				remove_filter( $hook, $callback, $priority );
				$paused[] = [ $hook, $callback, $priority ];
			}
		}
		return $paused;
	}

	/**
	 * Put paused hooks back.
	 *
	 * @param array[] $paused From pause_hooks().
	 */
	private static function resume_hooks( $paused ) {
		foreach ( $paused as list( $hook, $callback, $priority ) ) {
			add_filter( $hook, $callback, $priority, 'save_post' === $hook ? 2 : 1 );
		}
	}

	/**
	 * A post's backup.
	 *
	 * @param int         $post_id Post id.
	 * @param string|null $content Content now, to tell whether the last swap was saved.
	 * @return array|null
	 */
	private static function backup( $post_id, $content = null ) {
		wp_cache_delete( $post_id, 'post_meta' ); // Another request may have changed it.
		$backup = get_post_meta( $post_id, self::BACKUP_META, true );
		// Plugins that copy posts copy their settings too. The backup only fits its own post.
		if ( ! is_array( $backup ) || ! isset( $backup['original'], $backup['swaps'], $backup['hash'], $backup['post'], $backup['held'], $backup['lock'] ) || (int) $post_id !== (int) $backup['post'] ) {
			return null;
		}
		if ( null !== $content && ! empty( $backup['before'] ) && md5( $content ) !== $backup['hash'] && null === self::put_cards_back( $content, $backup['swaps'] ) ) {
			$backup = $backup['before']; // The last swap never happened.
		}
		if ( null !== $content ) {
			unset( $backup['before'] );
		}
		return $backup;
	}

	/**
	 * Store a backup and check it reads back the same.
	 *
	 * @param int   $post_id Post id.
	 * @param array $backup  Backup.
	 * @return bool
	 */
	private static function store_backup( $post_id, $backup ) {
		update_post_meta( $post_id, self::BACKUP_META, wp_slash( $backup ) );
		wp_cache_delete( $post_id, 'post_meta' );
		return self::backup( $post_id ) === $backup;
	}

	/**
	 * Make a card wait when the original of a post by someone without access is put
	 * back with it, for the same reason as in Card_Placements::start_fresh().
	 *
	 * @param int   $card_id Create card id.
	 * @param int[] $except  Posts it's about to be placed in.
	 */
	private static function wait_after_undo( $card_id, $except ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND meta_value LIKE %s AND meta_value REGEXP %s",
				self::BACKUP_META,
				'%' . $wpdb->esc_like( '[mv_create' ) . '%' . $card_id . '%',
				Card_Placements::pattern_for( $card_id )
			)
		);
		foreach ( array_diff( array_map( 'intval', $ids ), $except ) as $post_id ) {
			if ( \Mediavine\Permissions::user_has_access( (int) get_post_field( 'post_author', $post_id ) ) ) {
				continue;
			}
			$locked = Lock::take( 'post' . $post_id );
			$backup = self::backup( $post_id );
			if ( $backup ) {
				$backup['held'][] = $card_id;
				if ( ! empty( $backup['before'] ) ) {
					$backup['before']['held'][] = $card_id;
				}
				self::put_backup( $post_id, $backup );
			}
			if ( $locked ) {
				Lock::release( 'post' . $post_id );
			}
		}
	}

	/**
	 * Put an earlier backup back, or remove it if there was none.
	 *
	 * @param int        $post_id Post id.
	 * @param array|null $backup  Backup.
	 */
	private static function put_backup( $post_id, $backup ) {
		if ( $backup ) {
			update_post_meta( $post_id, self::BACKUP_META, wp_slash( $backup ) );
		} else {
			delete_post_meta( $post_id, self::BACKUP_META );
		}
	}

	/**
	 * A post's id, title and edit link, for the import screen.
	 *
	 * @param int $post_id Post id.
	 * @return array
	 */
	public static function describe( $post_id ) {
		$title = get_post_field( 'post_title', $post_id, 'raw' );
		return [
			'id'       => (int) $post_id,
			'title'    => html_entity_decode( (string) $title, ENT_QUOTES, 'UTF-8' ),
			'edit_url' => (string) get_edit_post_link( $post_id, 'raw' ),
		];
	}

	/**
	 * Why a post wasn't changed, in words a publisher can act on.
	 *
	 * @param string $code Problem.
	 * @return string
	 */
	public static function reason( $code ) {
		switch ( $code ) {
			case 'unclosed':
				return __( 'The old recipe card has no clear end, so other text could be lost. Remove the old card and add the Create card yourself', 'mediavine-create' );
			case 'mixed':
				return __( 'Other text sits inside the old recipe card. Move that text out of the card, then try again', 'mediavine-create' );
			case 'two_ids':
				return __( 'One old recipe card points to two different recipes. Remove it and add the Create card yourself', 'mediavine-create' );
			case 'settings':
				return __( 'The old recipe card is inside another block\'s settings. Swap this card yourself', 'mediavine-create' );
			case 'filtered':
				return __( 'Saving this post would also change other text in it. Another plugin or your user role is cleaning up posts on save. Swap this card yourself', 'mediavine-create' );
			case 'busy':
				return __( 'The post changed while it was being updated. Try again', 'mediavine-create' );
			case 'backup':
				return __( 'A copy of the original post couldn\'t be saved, so nothing was changed. Try again', 'mediavine-create' );
			case 'no_backup':
				return __( 'There is no saved original for this post', 'mediavine-create' );
			case 'edited':
				return __( 'The recipe cards in this post were changed after the import, so the old ones can\'t be put back on their own', 'mediavine-create' );
			case 'layout':
				return __( 'The old recipe card is in a page builder layout, which Create can\'t change. Swap it in the page builder', 'mediavine-create' );
			case 'private':
				return __( 'The old plugin hides this recipe from readers, because it\'s private or in the trash. Publish the recipe there first, then try again', 'mediavine-create' );
			case 'deleted':
				return __( 'This recipe was deleted from the old plugin, so readers see nothing here. Remove the old card, or add the Create card yourself to show it', 'mediavine-create' );
			case 'container':
				return __( 'The old recipe card is in a template or another shared part of your site. Swap this card yourself', 'mediavine-create' );
			case 'missing':
				return __( 'The old recipe card is no longer in this post', 'mediavine-create' );
			case 'unreadable':
				return __( 'This post couldn\'t be read safely. Swap this card yourself', 'mediavine-create' );
			default:
				return __( 'WordPress couldn\'t save this post. Try again', 'mediavine-create' );
		}
	}
}
