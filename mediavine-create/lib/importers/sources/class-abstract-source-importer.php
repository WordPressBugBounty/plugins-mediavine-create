<?php

namespace Mediavine\Create\Importers\Sources;

use Mediavine\Create\Card_Placements;
use Mediavine\Create\Creations;
use Mediavine\Create\Importers\Helpers\Embed_Locator;
use Mediavine\Create\Importers\Helpers\Lock;
use Mediavine\Create\Importers\MV_Recipe_Importer;
use Mediavine\Create\Importers\Post_Converter;

/**
 * Shared bulk_import / reimport flow for source importers.
 *
 * Subclasses override serialize_found, ratings hooks, and reimport helpers for
 * per-plugin quirks. New importers should extend this and register in
 * MV_Recipe_Importer::get_importers().
 */
abstract class Abstract_Source_Importer implements Source_Importer {

	/**
	 * Whether serialize_found() returns a list of recipes for one found row.
	 *
	 * @return bool
	 */
	public static function returns_multiple() {
		return false;
	}

	/**
	 * Collect native ratings after a recipe has been stored.
	 *
	 * @param array              $stored_recipe Stored Create recipe (has id).
	 * @param array              $serialized    Serialized source recipe.
	 * @param array              $found_recipe  Original find stub.
	 * @param MV_Recipe_Importer $context       Importer host (ratings helpers).
	 * @return array|false
	 */
	public static function get_import_ratings( $stored_recipe, $serialized, $found_recipe, MV_Recipe_Importer $context ) {
		return false;
	}

	/**
	 * Whether to also run the Simple Recipes Pro ratings double-check.
	 *
	 * @return bool
	 */
	public static function should_check_srp_ratings() {
		return true;
	}

	/**
	 * Post ID used for the SRP ratings double-check.
	 *
	 * @param array $stored_recipe Stored Create recipe.
	 * @return int|string|null
	 */
	public static function get_srp_ratings_post_id( $stored_recipe ) {
		if ( ! empty( $stored_recipe['original_post_id'] ) ) {
			return $stored_recipe['original_post_id'];
		}
		if ( ! empty( $stored_recipe['original_id'] ) ) {
			return $stored_recipe['original_id'];
		}
		return null;
	}

	/**
	 * Whether this importer supports the reimport endpoint.
	 *
	 * @return bool
	 */
	public static function supports_reimport() {
		return false;
	}

	/**
	 * Whether an empty/false serialization should skip the found row.
	 *
	 * @return bool
	 */
	public static function skip_empty_serialization() {
		return false;
	}

	/**
	 * Mutate serialized data before store_found_recipe.
	 *
	 * @param array $serialized   Serialized recipe.
	 * @param array $found_recipe Original find stub.
	 * @return array
	 */
	public static function prepare_serialized( $serialized, $found_recipe ) {
		$serialized['importer'] = static::get_slug();
		return $serialized;
	}

	/**
	 * Attach native ratings onto the arrays that will be returned.
	 *
	 * @param array $stored_recipe Stored recipe (by ref).
	 * @param array $found_recipe  Found stub (by ref).
	 * @param array $ratings       Rating rows.
	 * @return void
	 */
	public static function assign_native_ratings( &$stored_recipe, &$found_recipe, $ratings ) {
		$stored_recipe['ratings'] = $ratings;
	}

	/**
	 * Build the per-recipe REST result after store + ratings.
	 *
	 * @param array $stored_recipe Stored Create recipe.
	 * @param array $serialized    Serialized source recipe.
	 * @param array $found_recipe  Original find stub.
	 * @return array
	 */
	public static function format_result( $stored_recipe, $serialized, $found_recipe ) {
		return MV_Recipe_Importer::verify_required_fields( $stored_recipe, $serialized );
	}

	/**
	 * Prepare api_data before reimport. Return false to abort.
	 *
	 * @param array $api_data creation_id / original_id payload.
	 * @return array|false
	 */
	public static function prepare_reimport_data( $api_data ) {
		return $api_data;
	}

	/**
	 * When true, reimport never publishes even if publish=true was requested.
	 *
	 * @return bool
	 */
	public static function reimport_forces_unpublished() {
		return false;
	}

	/**
	 * Run reimport serialization for this source.
	 *
	 * @param array $api_data creation_id / original_id payload.
	 * @return array|false
	 */
	public static function reimport( $api_data ) {
		return static::serialize_found( $api_data );
	}

	/**
	 * Import a list of found-recipe stubs for this source.
	 *
	 * @param array              $found_recipes List of find stubs.
	 * @param MV_Recipe_Importer $context       Importer host.
	 * @return array Result rows for the REST response.
	 */
	public static function bulk_import_recipes( $found_recipes, MV_Recipe_Importer $context ) {
		$results = [];

		foreach ( $found_recipes as $found_recipe ) {
			try {
				$imported = static::import_found_recipe( $found_recipe, $context );
				foreach ( $imported as $row ) {
					$results[] = $row;
				}
			} catch ( \Throwable $e ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					\Mediavine\Create\Help::log(
						'Create importer error (' . static::get_slug() . '): ' . $e->getMessage()
					);
				}
				$results[] = static::error_row( $found_recipe, $e );
			}
		}

		return $results;
	}

	/**
	 * Result row for a recipe that couldn't be imported.
	 *
	 * @param array      $found_recipe Find stub.
	 * @param \Throwable $e            What went wrong.
	 * @return array
	 */
	private static function error_row( $found_recipe, $e ) {
		$found_recipe['id']           = null;
		$found_recipe['error']        = $e instanceof \DomainException ? $e->getMessage() : __( 'This recipe couldn\'t be read. Open it in the old plugin, save it, then try again', 'mediavine-create' );
		$found_recipe['error_detail'] = $e->getMessage();
		return $found_recipe;
	}

	/**
	 * Names of a recipe's terms. Works with the plugin that made them turned off, unlike get_the_terms().
	 *
	 * @param int    $post_id  Recipe id.
	 * @param string $taxonomy Taxonomy.
	 * @return string[]
	 */
	protected static function get_terms( $post_id, $taxonomy ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- the taxonomy may not be registered
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT t.name FROM {$wpdb->terms} t
				JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id
				JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
				WHERE tr.object_id = %d AND tt.taxonomy = %s ORDER BY t.name",
				$post_id,
				$taxonomy
			)
		);
		return array_map( 'html_entity_decode', $names );
	}

	/**
	 * Name of a recipe's first term, or an empty string.
	 *
	 * @param int    $post_id  Recipe id.
	 * @param string $taxonomy Taxonomy.
	 * @return string
	 */
	protected static function first_term( $post_id, $taxonomy ) {
		$names = self::get_terms( $post_id, $taxonomy );
		return $names ? $names[0] : '';
	}

	/**
	 * Post type this plugin keeps recipes in. Only set by importers that match recipes by id.
	 *
	 * @return string
	 */
	public static function get_recipe_post_type() {
		return '';
	}

	/**
	 * Recipes this plugin placed in one post, in order.
	 *
	 * @param int $post_id Post id.
	 * @return array[] original_id and title.
	 */
	protected static function find_recipes_in_post( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return [];
		}
		try {
			$ids = array_unique( array_column( Embed_Locator::find( $post->post_content, static::get_slug() ), 'id' ) );
		} catch ( \RuntimeException $e ) {
			return [];
		}
		$found = [];
		foreach ( $ids as $id ) {
			$recipe = $id ? get_post( $id ) : null;
			if ( $recipe && static::get_recipe_post_type() === $recipe->post_type ) {
				$found[] = [
					'original_id' => $id,
					'title'       => $recipe->post_title,
				];
			}
		}
		return $found;
	}

	/**
	 * Swap a recipe's old cards for its Create card, in every post that holds one.
	 *
	 * @param array $api_data id (Create card), original_id and title.
	 * @return array The same, with `posts` (what happened in each) and `error` (null when nothing is left to do).
	 */
	protected static function replace_in_posts( $api_data ) {
		return Card_Placements::without_approving(
			function () use ( $api_data ) {
				return static::swap_in_posts( $api_data );
			}
		);
	}

	/**
	 * See replace_in_posts().
	 *
	 * @param array $api_data id (Create card), original_id and title.
	 * @return array
	 */
	private static function swap_in_posts( $api_data ) {
		$api_data['error'] = null;
		$api_data['posts'] = [];

		$original_id = isset( $api_data['original_id'] ) ? absint( $api_data['original_id'] ) : 0;
		$creations   = \Mediavine\MV_DBI::get_models( [ 'mv_creations' ] )->mv_creations;
		$card        = $creations->find_one_by_id( $api_data['id'] );
		$problem     = static::check_card( $card, $original_id );
		if ( $problem ) {
			// Nothing to retry until the recipe has its own card, so offer it for import again.
			MV_Recipe_Importer::forget_recipe( static::get_slug(), $original_id );
			$api_data['error']        = $problem;
			$api_data['card_missing'] = true;
			return $api_data;
		}

		$done  = [];
		$posts = array_column( array_merge( Post_Converter::find_posts( static::get_slug(), $original_id ), Post_Converter::find_unfinished( $card->id ) ), null, 'ID' );
		ksort( $posts ); // The same order after a stop, so the card ends up with the same home post.
		$seen  = Post_Converter::prepare( $card, static::get_slug(), $original_id, array_keys( $posts ) );
		foreach ( $posts as $post ) {
			$reason              = Post_Converter::convert( $post->ID, static::get_slug(), $original_id, $card, $seen );
			$api_data['posts'][] = array_merge(
				Post_Converter::describe( $post->ID ),
				[
					'status' => $reason ? 'failed' : 'replaced',
					'reason' => $reason,
				]
			);
			if ( $reason ) {
				$api_data['error'] = __( 'Some posts still have the old card', 'mediavine-create' );
			} else {
				$done[] = $post;
			}
		}

		if ( $done ) {
			static::after_replace( $card, $done );
			Post_Converter::finish( $card->id, array_column( $done, 'ID' ) );
		}

		$card                 = $creations->find_one_by_id( $card->id );
		$api_data['not_used'] = ! $api_data['posts'] && ! array_filter( (array) json_decode( $card->associated_posts ?: '[]', true ) );
		foreach ( [ 'canonical_post_id', 'original_post_id' ] as $key ) {
			if ( ! empty( $card->$key ) ) {
				$api_data[ $key ] = $card->$key;
			}
		}
		return $api_data;
	}

	/**
	 * Swap a recipe's old cards in one post, for the editor.
	 *
	 * @param int    $post_id     Post id.
	 * @param int    $original_id Recipe id in the other plugin.
	 * @param object $card        Create card.
	 * @return string Empty when done, or why nothing was changed.
	 */
	public static function replace_in_post( $post_id, $original_id, $card ) {
		$problem = static::check_card( $card, $original_id );
		if ( $problem ) {
			return $problem;
		}
		return Card_Placements::without_approving(
			function () use ( $post_id, $original_id, $card ) {
				Post_Converter::prepare( $card, static::get_slug(), $original_id, [ $post_id ] );
				$problem = Post_Converter::convert( $post_id, static::get_slug(), $original_id, $card );
				if ( ! $problem ) {
					Post_Converter::finish( $card->id, [ $post_id ] );
				}
				return $problem;
			}
		);
	}

	/**
	 * Make sure a card was made from this exact recipe.
	 *
	 * @param object|null $card        Create card.
	 * @param int         $original_id Recipe id in the other plugin.
	 * @return string Empty, or the problem.
	 */
	private static function check_card( $card, $original_id ) {
		if ( empty( $card->id ) || ! $original_id ) {
			return __( 'The Create card for this recipe is missing. Import the recipe again', 'mediavine-create' );
		}
		$import = MV_Recipe_Importer::get_import_meta( $card );
		$match  = isset( $import['original_recipe_id'] )
			? static::get_slug() === $import['importer'] && (int) $import['original_recipe_id'] === (int) $original_id
			: MV_Recipe_Importer::get_instance()->find_card_for_recipe( static::get_slug(), $original_id );
		if ( is_object( $match ) ) {
			$match = (int) $match->id === (int) $card->id;
		}
		return $match ? '' : __( 'This Create card was made from another recipe, so no posts were changed. Import this recipe again', 'mediavine-create' );
	}

	/**
	 * Pick the post a card belongs to, among those that hold it. Search engines get its recipe data there.
	 *
	 * Saving the first post already tied the card to it, which may be a draft.
	 *
	 * @param object   $card  Create card, as it was before the swap.
	 * @param object[] $posts Posts that were changed.
	 * @return void
	 */
	protected static function after_replace( $card, $posts ) {
		$creations = \Mediavine\MV_DBI::get_models( [ 'mv_creations' ] )->mv_creations;
		$now       = $creations->find_one_by_id( $card->id );
		$holding   = array_map( 'intval', (array) json_decode( $now->associated_posts ?: '[]', true ) );
		$home      = (int) $card->canonical_post_id;
		$pages     = array_filter(
			$posts,
			function ( $post ) {
				return 'wp_block' !== $post->post_type; // A synced pattern has no page of its own.
			}
		);
		$published = wp_list_filter( $pages, [ 'post_status' => 'publish' ] );
		// Keep the home it had, unless that's a draft or pattern an earlier, stopped swap left it with.
		$keep = in_array( $home, $holding, true ) && ( ! $published || ( 'publish' === get_post_status( $home ) && 'wp_block' !== get_post_type( $home ) ) );
		if ( ! $keep ) {
			$ids       = array_column( $published ?: $pages, 'ID' );
			$home      = in_array( (int) $now->original_post_id, $ids, true ) ? (int) $now->original_post_id : (int) reset( $ids );
		}
		if ( $home && $home !== (int) $now->canonical_post_id ) {
			$creations->update_without_modified_date(
				[
					'id'                => $card->id,
					'canonical_post_id' => $home,
				]
			);
		}
	}

	/**
	 * Import one found-recipe stub (may expand to multiple Create cards).
	 *
	 * Each serialized item is stored in its own try/catch so a failure on the
	 * Nth Easy Recipe (returns_multiple) card does not drop result rows for
	 * cards 1..N-1 that were already persisted.
	 *
	 * @param array              $found_recipe Find stub.
	 * @param MV_Recipe_Importer $context      Importer host.
	 * @return array Result rows.
	 */
	protected static function import_found_recipe( $found_recipe, MV_Recipe_Importer $context ) {
		if ( static::get_recipe_post_type() ) {
			$recipe = empty( $found_recipe['original_id'] ) ? null : get_post( absint( $found_recipe['original_id'] ) );
			if ( ! $recipe || static::get_recipe_post_type() !== $recipe->post_type ) {
				throw new \DomainException( __( 'This recipe no longer exists in the old plugin', 'mediavine-create' ) );
			}
			$lock = 'recipe' . static::get_slug() . $recipe->ID;
			if ( ! Lock::take( $lock ) ) {
				throw new \DomainException( __( 'This recipe is still being imported. Wait a minute, then try again', 'mediavine-create' ) );
			}
			try {
				return static::import_locked_recipe( $found_recipe, $context );
			} finally {
				Lock::release( $lock );
			}
		}
		return static::import_locked_recipe( $found_recipe, $context );
	}

	/**
	 * Import one found-recipe stub, once no other request is importing it.
	 *
	 * @param array              $found_recipe Find stub.
	 * @param MV_Recipe_Importer $context      Importer host.
	 * @return array Result rows.
	 */
	private static function import_locked_recipe( $found_recipe, MV_Recipe_Importer $context ) {
		$serialized = static::serialize_found( $found_recipe );

		if ( static::skip_empty_serialization() && ! $serialized ) {
			return [];
		}

		$items = static::returns_multiple() ? $serialized : [ $serialized ];
		if ( ! is_array( $items ) ) {
			$items = [ $items ];
		}

		$results = [];
		foreach ( $items as $item ) {
			try {
				$results[] = static::store_and_rate( $item, $found_recipe, $context );
			} catch ( \Throwable $e ) {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					\Mediavine\Create\Help::log(
						'Create importer error (' . static::get_slug() . '): ' . $e->getMessage()
					);
				}
				$results[] = static::error_row( $found_recipe, $e );
			}
		}
		return $results;
	}

	/**
	 * Store a serialized recipe, import ratings, and format the result row.
	 *
	 * @param array              $serialized   Serialized source recipe.
	 * @param array              $found_recipe Original find stub.
	 * @param MV_Recipe_Importer $context      Importer host.
	 * @return array
	 */
	protected static function store_and_rate( $serialized, $found_recipe, MV_Recipe_Importer $context ) {
		$serialized    = static::prepare_serialized( $serialized, $found_recipe );
		$stored_recipe = $context->store_found_recipe( $serialized );

		if ( empty( $stored_recipe['id'] ) ) {
			throw new \DomainException( __( 'WordPress couldn\'t save this recipe. Try again', 'mediavine-create' ) );
		}

		$original_id = null;
		if ( ! empty( $found_recipe['original_id'] ) ) {
			$original_id = $found_recipe['original_id'];
		} elseif ( ! empty( $serialized['original_id'] ) ) {
			$original_id = $serialized['original_id'];
		}
		if ( null !== $original_id ) {
			$stored_recipe['original_id'] = $original_id;
		}

		$by_id = MV_Recipe_Importer::matches_by_id( static::get_slug() );
		if ( $by_id && ! $context->is_unfinished( $stored_recipe['id'] ) ) {
			// Imported before, ratings included.
			return static::format_result( $stored_recipe, $serialized, $found_recipe );
		}

		$ratings = static::get_import_ratings( $stored_recipe, $serialized, $found_recipe, $context );
		if ( $ratings ) {
			$context->store_found_ratings( $ratings );
			static::assign_native_ratings( $stored_recipe, $found_recipe, $ratings );
		}

		if ( static::should_check_srp_ratings() ) {
			$srp_post_id = static::get_srp_ratings_post_id( $stored_recipe );
			if ( $srp_post_id ) {
				$maybe_srp_ratings = Import_Simple_Recipes_Pro::get_ratings( $srp_post_id, $stored_recipe['id'] );
				if ( $maybe_srp_ratings ) {
					$context->store_found_ratings( $maybe_srp_ratings );
					$stored_recipe['ratings'] = $maybe_srp_ratings;
				}
			}
		}

		if ( $by_id ) {
			$context->mark_finished( $stored_recipe['id'] );
		}

		return static::format_result( $stored_recipe, $serialized, $found_recipe );
	}
}
