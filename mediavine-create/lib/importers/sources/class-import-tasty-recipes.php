<?php

namespace Mediavine\Create\Importers\Sources;

use Mediavine\Create\Helpers\Arr;
use Mediavine\Create\Helpers\Str;
use Mediavine\Create\Importers\Helpers\Recipe_Video;
use Mediavine\Create\Importers\Helpers\Safe_Unserialize;
use Mediavine\Create\Importers\MV_Recipe_Importer;
use Mediavine\Create\Importers\Post_Converter;

class Import_Tasty_Recipes extends Abstract_Source_Importer {

	/**
	 * Registry slug for this importer.
	 *
	 * @return string
	 */
	public static function get_slug() {
		return 'tasty';
	}

	/**
	 * Serialize a found-recipe row into Create card data.
	 *
	 * @param array $found_recipe Recipe stub from find.
	 * @return array|array[]|false
	 */
	public static function serialize_found( $found_recipe ) {
		return static::serializer( $found_recipe );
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
		return static::get_ratings( $stored_recipe['original_id'], $stored_recipe['id'] );
	}

	/**
	 * Whether this importer supports the reimport endpoint.
	 *
	 * @return bool
	 */
	public static function supports_reimport() {
		return true;
	}

	/**
	 * When true, reimport never publishes even if publish=true was requested.
	 *
	 * @return bool
	 */
	public static function reimport_forces_unpublished() {
		return true;
	}

	/**
	 * Run reimport serialization for this source.
	 *
	 * @param array $api_data creation_id / original_id payload.
	 * @return array|false
	 */
	public static function reimport( $api_data ) {
		return static::import_missed_reviews( $api_data );
	}

	private static $table_name = 'posts';
	private static $pairs      = [
		'canonical_post_id'   => 'post_id',
		'original_post_id'    => 'post_id',
		'title'               => 'title',
		'description'         => 'description',
		'category'            => 'category',
		'cuisine'             => 'cuisine',
		'keywords'            => 'keywords',
		'serving_size'        => 'serving_size',
		'active_time'         => 'cook_time',
		'prep_time'           => 'prep_time',
		'yield'               => 'yield',
		'instructions'        => 'instructions',
		'ingredient_sections' => 'ingredients',
		'notes'               => 'notes',
		'created'             => 'created_at',
		'rating'              => 'average_rating',
		'rating_count'        => 'total_reviews',
	];

	/**
	 * Post type this plugin keeps recipes in.
	 *
	 * @return string
	 */
	public static function get_recipe_post_type() {
		return 'tasty_recipe';
	}

	public static function find_recipes( $post_id = null ) {
		global $wpdb;

		if ( ! empty( $post_id ) ) {
			return static::find_recipes_in_post( $post_id );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- must be current
		$recipes = $wpdb->get_results( "SELECT ID AS original_id, post_title AS title FROM {$wpdb->posts} WHERE post_type = 'tasty_recipe' AND post_status NOT IN ( 'trash', 'auto-draft' )", ARRAY_A );
		$posts   = Post_Converter::map_recipes_to_posts( 'tasty' );
		foreach ( $recipes as &$recipe ) {
			$recipe['canonical_post_id'] = isset( $posts[ (int) $recipe['original_id'] ] ) ? $posts[ (int) $recipe['original_id'] ] : 0;
		}
		return $recipes;
	}

	public static function serializer( $api_data ) {
		$recipe_id = $api_data['original_id'];
		$formatted = [];

		if ( empty( $recipe_id ) ) {
			return $recipe_id;
		}

		$results = get_post_meta( $recipe_id );
		$post    = get_post( $recipe_id );
		$author  = empty( $results['author_name'][0] ) ? get_the_author_meta( 'display_name', $post->post_author ) : html_entity_decode( $results['author_name'][0], ENT_QUOTES, 'UTF-8' );

		// Recipes don't know which post they're in, and Google was given that post's date.
		$posts     = Post_Converter::find_posts( 'tasty', $recipe_id );
		$published = array_values( wp_list_filter( $posts, [ 'post_status' => 'publish' ] ) );
		$parent    = $posts ? get_post( $published ? $published[0]->ID : $posts[0]->ID ) : null;

		$formatted = [
			'original_id'       => $api_data['original_id'],
			'title'             => $post->post_title,
			'active_time_label' => __( 'Cook Time', 'mediavine-create' ),
			'total_time'        => 0,
			'author'            => $author,
			'category'          => self::first_term( $recipe_id, 'tasty_recipe_category' ),
			'cuisine'           => self::first_term( $recipe_id, 'tasty_recipe_cuisine' ),
			'created'           => $parent ? $parent->post_date_gmt : $post->post_date_gmt,
		];
		if ( $parent ) {
			$formatted['canonical_post_id'] = $parent->ID;
			$formatted['original_post_id']  = $parent->ID;
		}

		foreach ( self::$pairs as $mv_key => $rm_key ) {

			if ( ! isset( $results[ $rm_key ] ) || ! empty( $formatted[ $mv_key ] ) ) {
				continue;
			}

			$value = $results[ $rm_key ][0];

			if ( in_array( $mv_key, [ 'prep_time', 'active_time' ], true ) ) {
				$formatted[ $mv_key ]     = MV_Recipe_Importer::time_to_seconds( $value );
				$formatted['total_time'] += $formatted[ $mv_key ];
				continue;
			}

			if ( 'ingredient_sections' === $mv_key ) {
				$formatted[ $mv_key ] = MV_Recipe_Importer::parse_ingredients( $value );
				continue;
			}

			if ( 'nutrition' === $mv_key ) {
				$formatted[ $mv_key ] = self::parse_nutrition( $value );
				continue;
			}

			if ( in_array( $mv_key, [ 'notes', 'instructions' ], true ) ) {
				$formatted[ $mv_key ] = wpautop( $value );
				continue;
			}

			$formatted[ $mv_key ] = html_entity_decode( $value );
		}

		$formatted              = array_merge( $formatted, self::extract_video( $results, $post->post_title ) );
		$formatted['nutrition'] = self::parse_nutrition( $results );

		if ( ! empty( $results['_thumbnail_id'] ) ) {
			$formatted['thumbnail_id'] = $results['_thumbnail_id'][0];
		}

		return $formatted;
	}

	/**
	 * Import missing reviews when a reimport function is performed
	 *
	 * @param array $api_data
	 *
	 * @return false|array[?] False if no data or missing param. True or array if comments are found
	 */
	public static function import_missed_reviews( $api_data ) {
		global $wpdb;
		if ( empty( $api_data['creation_id'] ) ) {
			return false;
		}

		$creation_id = $api_data['creation_id'];

		$sql = "SELECT
					comments.*,
					comment_meta.meta_key,
					comment_meta.meta_value as rating
					FROM `{$wpdb->prefix}mv_creations` creations
						INNER JOIN `{$wpdb->comments}` comments ON COALESCE( NULLIF( creations.canonical_post_id, 0 ), creations.original_post_id )=comments.comment_post_ID
						INNER JOIN `{$wpdb->commentmeta}` comment_meta ON comment_meta.comment_id=comments.comment_ID
						LEFT JOIN `{$wpdb->prefix}mv_reviews` reviews ON reviews.author_email=comments.comment_author_email
					WHERE creations.id=%d AND reviews.review_title IS NULL AND comment_meta.meta_key='ERRating'
					GROUP BY comments.comment_ID, comment_meta.meta_value ORDER BY creations.id";

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- importer false positive: SQL identifiers trusted/core tables; values bound via prepare()
		$prepared_sql = $wpdb->prepare(
			$sql, [
				$creation_id,
			]
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- importer false positive: SQL identifiers trusted/core tables; values bound via prepare()
		$reviews_to_import = $wpdb->get_results( $prepared_sql );

		if ( empty( $reviews_to_import ) ) {
			return [
				'creation' => $creation_id,
				'message'  => __( 'No reviews to import', 'mediavine-create' ),
			];
		}

		$reviews_inserted = [];
		/**
		 * @var \Comment[] $reviews_to_import stdObject for PhpDoc to pick up the correct properties returned by $wpdb
		 */
		foreach ( $reviews_to_import as $review ) {
			$review_data = [
				'review_title'   => 'Review from ' . esc_sql( $review->comment_author ),
				'creation'       => (int) $creation_id,
				'review_content' => esc_sql( $review->comment_content ),
				'author_email'   => esc_sql( $review->comment_author_email ),
				'author_name'    => esc_sql( $review->comment_author ),
				'rating'         => esc_sql( $review->rating ),
				'created'        => esc_sql( $review->comment_date ),
				'modified'       => esc_sql( $review->comment_date ),
			];

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- importer false positive: SQL identifiers trusted/core tables; values bound via prepare()
			$is_inserted        = $wpdb->insert( $wpdb->prefix . 'mv_reviews', $review_data );
			$reviews_inserted[] = [
				'success'     => (bool) $is_inserted,
				'review_id'   => $is_inserted,
				'mysql_error' => $wpdb->last_error,
				'data'        => $review_data,
			];
		}

		return $reviews_inserted;
	}

	/**
	 * The recipe's video.
	 *
	 * @param array  $results Recipe meta.
	 * @param string $title   Recipe title.
	 * @return array Create's video fields.
	 */
	private static function extract_video( $results, $title ) {
		$embed = isset( $results['video_url'][0] ) ? $results['video_url'][0] : '';
		// Stored as an object, which reads as a placeholder here. As an array, its values are still there.
		$saved   = (array) Safe_Unserialize::maybe( isset( $results['video_url_response'][0] ) ? $results['video_url_response'][0] : '' );
		$details = [];
		foreach ( [
			'name'         => [ 'title' ],
			'description'  => [ 'description' ],
			'thumbnailUrl' => [ 'thumbnail_url', 'thumbnailUrl' ],
			'contentUrl'   => [ 'content_url', 'contentUrl' ],
			'embedUrl'     => [ 'embed_url', 'embedUrl' ],
			'uploadDate'   => [ 'upload_date', 'uploadDate' ],
		] as $name => $keys ) {
			foreach ( $keys as $key ) {
				if ( ! empty( $saved[ $key ] ) && empty( $details[ $name ] ) ) {
					$details[ $name ] = $saved[ $key ];
				}
			}
		}
		if ( ! empty( $saved['duration'] ) ) {
			$details['duration'] = is_numeric( $saved['duration'] ) ? 'PT' . (int) $saved['duration'] . 'S' : $saved['duration'];
		}
		if ( '' === trim( $embed ) && ! empty( $saved['html'] ) ) {
			$embed = $saved['html'];
		}
		return Recipe_Video::from_embed( $embed, $details, $title, 'tasty' );
	}

	public static function get_ratings( $tasty_recipe_id, $mv_recipe_id ) {
		$recipe_posts = Post_Converter::find_posts( 'tasty', $tasty_recipe_id );
		$ratings      = [];
		if ( $recipe_posts ) {
			$importer = new MV_Recipe_Importer;
			foreach ( $recipe_posts as $post ) {
				$post_ratings = $importer->get_ratings_from_comments( $post->ID, 'ERRating', $mv_recipe_id );
				if ( $post_ratings ) {
					foreach ( $post_ratings as $rating ) {
						$ratings[] = $rating;
					}
				}
			}
		}
		return $ratings;
	}

	private static function parse_nutrition( $recipe ) {
		$nutrition = [];

		if ( ! empty( $recipe['serving_size'] ) ) {
			$nutrition['serving_size'] = $recipe['serving_size'][0];
		}

		if ( ! empty( $recipe['servings'] ) ) {
			$nutrition['number_of_servings'] = $recipe['servings'][0];
		}

		if ( ! empty( $recipe['calories'] ) ) {
			$nutrition['calories'] = MV_Recipe_Importer::extract_floats( $recipe['calories'][0] );
		}

		if ( ! empty( $recipe['fat'] ) ) {
			$nutrition['total_fat'] = MV_Recipe_Importer::extract_floats( $recipe['fat'][0] );
		}

		if ( ! empty( $recipe['saturated_fat'] ) ) {
			$nutrition['saturated_fat'] = MV_Recipe_Importer::extract_floats( $recipe['saturated_fat'][0] );
		}

		if ( ! empty( $recipe['trans_fat'] ) ) {
			$nutrition['trans_fat'] = MV_Recipe_Importer::extract_floats( $recipe['trans_fat'][0] );
		}

		if ( ! empty( $recipe['unsaturated_fat'] ) ) {
			$nutrition['unsaturated_fat'] = MV_Recipe_Importer::extract_floats( $recipe['unsaturated_fat'][0] );
		}

		if ( ! empty( $recipe['cholesterol'] ) ) {
			$nutrition['cholesterol'] = MV_Recipe_Importer::extract_floats( $recipe['cholesterol'][0] );
		}

		if ( ! empty( $recipe['sodium'] ) ) {
			$nutrition['sodium'] = MV_Recipe_Importer::extract_floats( $recipe['sodium'][0] );
		}

		if ( ! empty( $recipe['carbohydrates'] ) ) {
			$nutrition['carbohydrates'] = MV_Recipe_Importer::extract_floats( $recipe['carbohydrates'][0] );
		}

		if ( ! empty( $recipe['fiber'] ) ) {
			$nutrition['fiber'] = MV_Recipe_Importer::extract_floats( $recipe['fiber'][0] );
		}

		if ( ! empty( $recipe['sugar'] ) ) {
			$nutrition['sugar'] = MV_Recipe_Importer::extract_floats( $recipe['sugar'][0] );
		}

		if ( ! empty( $recipe['protein'] ) ) {
			$nutrition['protein'] = MV_Recipe_Importer::extract_floats( $recipe['protein'][0] );
		}

		return $nutrition;
	}

	/**
	 * Swap this recipe's old cards for its Create card.
	 *
	 * @param array $api_data id (Create card), original_id and title.
	 * @return array
	 */
	public static function replace( $api_data ) {
		return static::replace_in_posts( $api_data );
	}
}
