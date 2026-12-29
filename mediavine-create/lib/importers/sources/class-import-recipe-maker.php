<?php

namespace Mediavine\Create\Importers\Sources;

use Mediavine\Create\Helpers\Arr;
use Mediavine\Create\Helpers\Str;
use Mediavine\Create\Importers\Helpers\Recipe_Video;
use Mediavine\Create\Importers\Helpers\Safe_Unserialize;
use Mediavine\Create\Importers\MV_Recipe_Importer;

class Import_Recipe_Maker extends Abstract_Source_Importer {

	/**
	 * Registry slug for this importer.
	 *
	 * @return string
	 */
	public static function get_slug() {
		return 'recipe_maker';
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
		$full_recipe       = $serialized;
		$full_recipe['id'] = $stored_recipe['id'];
		return static::get_ratings( $full_recipe );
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
	 * Prepare api_data before reimport. Return false to abort.
	 *
	 * @param array $api_data creation_id / original_id payload.
	 * @return array|false
	 */
	public static function prepare_reimport_data( $api_data ) {
		if ( ! empty( $api_data['original_recipe_id'] ) ) {
			$api_data['original_id'] = self::$post_type === get_post_type( $api_data['original_recipe_id'] ) ? $api_data['original_recipe_id'] : false;
		} else {
			$api_data['original_id'] = static::find_recipe_id_from_parent_post( $api_data['original_id'] );
		}
		if ( ! $api_data['original_id'] ) {
			return false;
		}
		return $api_data;
	}

	private static $post_type = 'wprm_recipe';
	public static $pairs      = [
		'canonical_post_id'     => 'parent_post_id',
		'original_post_id'      => 'parent_post_id',
		'yield'                 => 'servings',
		'number_of_servings'    => 'servings',
		'prep_time'             => 'prep_time',
		'cook_time'             => 'cook_time',
		'additional_time'       => 'custom_time',
		'additional_time_label' => 'custom_time_label',
		'ingredient_sections'   => 'ingredients',
		'instructions'          => 'instructions',
		'nutrition'             => 'nutrition',
		'notes'                 => 'notes',
		'category'              => 'type',
	];
	private static $recipe    = [];

	/**
	 * Post type this plugin keeps recipes in.
	 *
	 * @return string
	 */
	public static function get_recipe_post_type() {
		return self::$post_type;
	}

	public static function canonical_post_id( $recipe_id ) {
		return get_post_meta( $recipe_id, 'wprm_parent_post_id', true );
	}

	public static function find_recipes( $post_id = null ) {

		global $wpdb;
		$post_type = self::$post_type;

		if ( $post_id ) {
			return static::find_recipes_in_post( $post_id );
		}

		$statement = "SELECT id as original_id, post_title as title, IFNULL((SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key='wprm_parent_post_id' AND post_id=original_id LIMIT 1), FALSE) as canonical_post_id FROM {$wpdb->posts} WHERE post_type='{$post_type}' AND post_status NOT IN ( 'trash', 'auto-draft' );";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- importer false positive: SQL identifiers trusted/core tables; values bound via prepare()
		return $wpdb->get_results( $statement, ARRAY_A );
	}

	public static function find_recipe_id_from_parent_post( $parent_post_id ) {
		global $wpdb;

		// parent_post_id comes from the request payload; coerce to int to prevent SQLi.
		$parent_post_id = absint( $parent_post_id );
		$statement = "SELECT post_id AS recipe_id FROM {$wpdb->postmeta} WHERE meta_key='wprm_parent_post_id' AND meta_value={$parent_post_id}";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- importer false positive: SQL identifiers trusted/core tables; values bound via prepare()
		$results   = $wpdb->get_row( $statement );

		return ! empty( $results->recipe_id ) ? $results->recipe_id : false;
	}

	public static function serializer( $api_data ) {
		$prefix = 'wprm_';

		$recipe_id = $api_data['original_id'];
		$formatted = [];

		if ( empty( $recipe_id ) ) {
			return $recipe_id;
		}

		$results = get_post_meta( $recipe_id );
		$post    = get_post( $recipe_id );

		self::$recipe = $results;

		$formatted = [
			'original_id'       => $recipe_id,
			'title'             => html_entity_decode( $post->post_title ),
			'description'       => self::parse_description( $post->post_content ),
			'active_time_label' => __( 'Cook Time', 'mediavine-create' ),
			'total_time'        => 0,
			'nutrition'         => [],
		];

		foreach ( static::$pairs as $mv_key => $rm_key ) {

			if ( ! isset( $results[ $prefix . $rm_key ] ) ) {
				continue;
			}
			$value = $results[ $prefix . $rm_key ][0];

			if ( Str::is( [ 'prep_time', 'cook_time', 'additional_time' ], $mv_key ) ) {
				if ( empty( $value ) ) {
					unset( $formatted[ $mv_key ] );
					unset( $formatted[ $mv_key . '_label' ] );
					continue;
				}
				$formatted[ $mv_key ]     = $value * MINUTE_IN_SECONDS;
				$formatted['total_time'] += $formatted[ $mv_key ];
				continue;
			}

			if ( 'yield' === $mv_key && ! empty( $results[ $prefix . 'servings' ][0] ) ) {
				$formatted[ $mv_key ] = $results[ $prefix . 'servings' ][0] . ' ' . $results[ $prefix . 'servings_unit' ][0];
				continue;
			}

			if ( 'ingredient_sections' === $mv_key ) {
				$formatted[ $mv_key ] = self::parse_ingredients( $value );
				continue;
			}

			if ( 'instructions' === $mv_key ) {
				$formatted[ $mv_key ] = self::parse_instructions( $value );
				continue;
			}

			if ( 'nutrition' === $mv_key ) {
				$formatted[ $mv_key ] = self::parse_nutrition( $value );
				continue;
			}

			$formatted[ $mv_key ] = html_entity_decode( $value );
		}

		$formatted              = array_merge( $formatted, self::extract_video( $results, $formatted['title'] ) );
		$formatted['nutrition'] = self::parse_nutrition( $results );
		$formatted['created']   = $post->post_date_gmt;

		$formatted['author'] = '';

		if ( isset( $results['wprm_author_name'][0] ) ) {
			$formatted['author'] = $results['wprm_author_name'][0];
		}

		if ( empty( $formatted['author'] ) ) {
			$user_data           = get_userdata( $post->post_author );
			$formatted['author'] = $user_data->data->display_name;
			if ( isset( $user_data->data->first_name ) && isset( $user_data->data->last_name ) ) {
				$formatted['author'] = $user_data->data->first_name . ' ' . $user_data->data->last_name;
			}
		}

		$formatted['category'] = self::first_term( $recipe_id, 'wprm_course' );
		$formatted['cuisine']  = self::first_term( $recipe_id, 'wprm_cuisine' );
		$formatted['keywords'] = implode( ',', self::get_terms( $recipe_id, 'wprm_keyword' ) );

		if ( ! empty( $results[ $prefix . 'rating' ] ) ) {
			$rating = unserialize( $results[ $prefix . 'rating' ][0], [ 'allowed_classes' => false ] );

			$formatted['rating']       = $rating['average'];
			$formatted['rating_count'] = $rating['count'];
		}

		if ( ! empty( $results['_thumbnail_id'] ) ) {
			$formatted['thumbnail_id'] = $results['_thumbnail_id'][0];
		}

		if ( empty( $formatted['number_of_servings'] ) ) {
			$formatted['number_of_servings'] = 1;
			if ( isset( $results[ $prefix . static::$pairs['number_of_servings'] ] ) ) {
				$formatted['number_of_servings'] = Arr::first( $results[ $prefix . static::$pairs['number_of_servings'] ], null ); // otherwise, get it from the WPRM recipe directly or default to null
			}
		}
		$formatted['nutrition']['number_of_servings'] = $formatted['number_of_servings'];

		return $formatted;
	}

	/**
	 * The recipe's main video.
	 *
	 * @param array  $results Recipe meta.
	 * @param string $title   Recipe title.
	 * @return array Create's video fields.
	 */
	private static function extract_video( $results, $title ) {
		$embed   = isset( $results['wprm_video_embed'][0] ) ? $results['wprm_video_embed'][0] : '';
		$details = Safe_Unserialize::maybe( isset( $results['wprm_video_metadata'][0] ) ? $results['wprm_video_metadata'][0] : '' );
		$details = is_array( $details ) ? $details : [];
		if ( isset( $details['@id'] ) ) {
			$details['contentUrl'] = $details['@id'];
		}
		$details = isset( $details['main'] ) ? $details['main'] : $details;
		$upload  = isset( $results['wprm_video_id'][0] ) ? (int) $results['wprm_video_id'][0] : 0;

		return $upload > 0
			? Recipe_Video::from_upload( $upload, $details, $title, 'recipe_maker' )
			: Recipe_Video::from_embed( $embed, $details, $title, 'recipe_maker' );
	}

	private static function parse_nutrition( $recipe ) {
		$nutrition        = [];
		$nutrition_prefix = 'wprm_nutrition_';
		$nutrition_pairs  = [
			'calories'        => 'calories',
			'carbohydrates'   => 'carbohydrates',
			'total_fat'       => 'fat',
			'saturated_fat'   => 'saturated_fat',
			'unsaturated_fat' => [ 'polyunsaturated_fat', 'monounsaturated_fat' ],
			'trans_fat'       => 'trans_fat',
			'cholesterol'     => 'cholesterol',
			'sodium'          => 'sodium',
			'fiber'           => 'fiber',
			'sugar'           => 'sugar',
			'protein'         => 'protein',
		];

		foreach ( $nutrition_pairs as $mv_nutrition_key => $rm_nutrition_key ) {
			if ( is_array( $rm_nutrition_key ) ) {
				$nutrition[ $mv_nutrition_key ] = 0;
				foreach ( $rm_nutrition_key as $key ) {
					if ( ! empty( $recipe[ $nutrition_prefix . $key ][0] ) ) {
						$nutrition[ $mv_nutrition_key ] = $nutrition[ $mv_nutrition_key ] + $recipe[ $nutrition_prefix . $key ][0];
					}
				}
				continue;
			}

			if ( ! empty( $recipe[ $nutrition_prefix . $rm_nutrition_key ][0] ) ) {
				$nutrition[ $mv_nutrition_key ] = $recipe[ $nutrition_prefix . $rm_nutrition_key ][0];
			}
		}

		$calculate_serving_size = function( $recipe ) {
			$number = ! empty( $recipe['wprm_nutrition_serving_size'][0] ) ? $recipe['wprm_nutrition_serving_size'][0] : '';
			$unit   = ! empty( $recipe['wprm_nutrition_serving_unit'][0] ) ? $recipe['wprm_nutrition_serving_unit'][0] : '';
			return $number . ' ' . $unit;
		};

		$nutrition['serving_size'] = $calculate_serving_size( $recipe );

		return $nutrition;
	}

	private static function parse_ingredients( $content ) {
		$global_ingredients = isset( self::$recipe['wprm_ingredient_links_type'][0] ) && 'global' === self::$recipe['wprm_ingredient_links_type'][0];

		$ingredients     = self::read_groups( $content );
		$ingredient_keys = [
			'quantity' => 'amount',
			'unit'     => 'unit',
			'name'     => 'name',
			'info'     => 'notes',
			'link'     => 'link',
		];

		$heading = '';
		$section = [];

		foreach ( $ingredients as $group ) {
			foreach ( $group['ingredients'] as $ingredient ) {
				$parsed = [
					'group'         => $group['name'],
					'original_text' => '',
				];
				foreach ( $ingredient_keys as $mv_ingredient_key => $rm_ingredient_key ) {
					if ( ! empty( $ingredient[ $rm_ingredient_key ] ) && 'link' !== $mv_ingredient_key ) {
						$parsed[ $mv_ingredient_key ] = $ingredient[ $rm_ingredient_key ];
						if ( 'info' === $mv_ingredient_key ) {
							$parsed['original_text'] .= ", {$parsed[ $mv_ingredient_key ]}";
							continue;
						}

						$parsed['original_text'] .= " {$parsed[ $mv_ingredient_key ]}";
					}
					if ( 'link' === $mv_ingredient_key ) {
						if ( ! $global_ingredients ) {
							if ( ! empty( $ingredient[ $rm_ingredient_key ] ) ) {
								$parsed[ $mv_ingredient_key ] = self::parse_ingredient_link( $ingredient[ $rm_ingredient_key ] );
							}
							continue;
						}
						$link     = get_term_meta( $ingredient['id'], 'wprmp_ingredient_link', true );
						$nofollow = get_term_meta( $ingredient['id'], 'wprmp_ingredient_link_nofollow', true );
						if ( empty( $link ) ) {
							if ( ! empty( $ingredient[ $rm_ingredient_key ] ) ) {
								$parsed[ $mv_ingredient_key ] = self::parse_ingredient_link( $ingredient[ $rm_ingredient_key ] );
							}
							continue;
						}
						$parsed[ $mv_ingredient_key ] = $link;
						$parsed['nofollow']           = 'follow' !== $nofollow;
						continue;
					}
				}

				$parsed['original_text']  = trim( html_entity_decode( $parsed['original_text'] ) );
				$section['ingredients'][] = $parsed;
			}
		}
		return [ $section ];
	}

	/**
	 * Read a stored list of groups. Unreadable data is an error, not an empty recipe.
	 *
	 * @param string $content Serialized list.
	 * @return array
	 * @throws \UnexpectedValueException When the list can't be read.
	 */
	private static function read_groups( $content ) {
		if ( '' === (string) $content ) {
			return [];
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a failure is reported below
		$groups = @unserialize( $content, [ 'allowed_classes' => false ] );
		if ( ! is_array( $groups ) ) {
			throw new \UnexpectedValueException( 'Unreadable recipe data.' );
		}
		return $groups;
	}

	private static function parse_ingredient_link( $link ) {
		$link = Safe_Unserialize::maybe( $link );
		if ( ! empty( $link['url'] ) ) {
			return $link['url'];
		}
		return '';
	}

	private static function parse_description( $content ) {
		if ( empty( $content ) ) {
			return $content;
		}
		$content = Str::to_html_entities( $content );

		return wpautop( $content );
	}

	private static function parse_instructions( $content ) {
		$Create                 = new \Mediavine\Create\Plugin();
		$instructions_groups    = self::read_groups( $content );
		$formatted_instructions = '';
		$parsed_instructions    = [];
		foreach ( $instructions_groups as $instructions_group ) {
			$section['heading'] = '';
			if ( ! empty( $instructions_group['name'] ) ) {
				$section['heading'] = "<h3>{$instructions_group['name']}</h3>";
			}
			$section['instructions'] = '<ol>';
			foreach ( $instructions_group['instructions'] as $instruction ) {
				$text  = isset( $instruction['text'] ) ? trim( wpautop( $instruction['text'] ) ) : '';
				$media = array_filter(
					[
						empty( $instruction['image'] ) ? '' : '[mv_img id="' . (int) $instruction['image'] . '"]',
						Recipe_Video::for_step( isset( $instruction['video'] ) ? $instruction['video'] : null ),
					]
				);
				$steps = [];
				if ( '' !== $text ) {
					$text = Str::to_html_entities( $text );
					$doc  = new \DOMDocument();
					@$doc->loadHTML( $text, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
					$xpath = new \DOMXPath( $doc );
					foreach ( $xpath->query( '//p' ) as $p ) {
						$steps[] = $doc->saveHTML( $p );
					}
					$steps = $steps ?: [ $text ]; // A list or heading on its own has no paragraph.
				}
				$name = isset( $instruction['name'] ) ? str_replace( '"', "'", Recipe_Video::plain( trim( html_entity_decode( wp_strip_all_tags( $instruction['name'] ), ENT_QUOTES, 'UTF-8' ) ) ) ) : ''; // The step editor swaps double quotes too.
				if ( '' !== $name && $steps ) {
					$steps[0] = preg_replace_callback(
						'/^(?:<p\b[^>]*>)?/',
						function ( $start ) use ( $name ) {
							// What [mv_schema_meta] prints. The shortcode itself can show the name to readers, and WP Recipe Maker only told search engines.
							return $start[0] . '<span data-schema-name="' . esc_attr( $name ) . '" style="display: none;"></span>';
						},
						$steps[0],
						1
					);
				}
				if ( $media ) {
					$steps   = $steps ?: [ '' ];
					$steps[] = trim( array_pop( $steps ) . ' ' . implode( ' ', $media ) );
				}
				foreach ( $steps as $step ) {
					$section['instructions'] .= '<li>' . $step . '</li>';
				}
			}
			$section['instructions'] .= '</ol>';
			$parsed_instructions[]    = $section;
		}
		foreach ( $parsed_instructions as $section ) {
			$formatted_instructions .= $section['heading'] . $section['instructions'];
		}
		return $formatted_instructions;
	}

	public static function get_ratings_from_comments( $recipe ) {
		global $wpdb;
		$importer = MV_Recipe_Importer::get_instance();

		$models = \Mediavine\MV_DBI::get_models( [ 'wprm_ratings' ] );

		$statement = "SELECT
			%s as creation,
			rating,
			comment_author AS author_name,
			comment_author_email AS author_email,
			comment_content AS review_content,
			comment_date AS created,
			comment_date AS modified,
			CONCAT('Review from ', comment_author) AS review_title
			FROM {$wpdb->comments} AS c
			JOIN {$models->wprm_ratings->table_name} AS r ON (c.comment_id = r.comment_id)
			WHERE comment_post_ID = %d AND c.comment_approved = '1'";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- importer false positive: SQL identifiers trusted/core tables; values bound via prepare()
		$prepared = $wpdb->prepare( $statement, [ $recipe['id'], $recipe['original_post_id'] ] );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- importer false positive: SQL identifiers trusted/core tables; values bound via prepare()
		$ratings = $wpdb->get_results( $prepared, ARRAY_A );
		if ( $ratings ) {
			$importer::$comment_ratings_retrieved[] = $recipe['original_post_id'];
		}
		return $ratings;
	}

	/**
	 * Votes left without a comment. Only paid versions show them, so they're only
	 * taken when the recipe's own total counts them.
	 *
	 * @param array $recipe id (Create card) and original_id.
	 * @return array[]
	 */
	public static function get_ratings_from_recipe( $recipe ) {
		global $wpdb;

		$counted = get_post_meta( $recipe['original_id'], 'wprm_rating', true );
		if ( empty( $counted['type']['user'] ) ) {
			return [];
		}

		$models = \Mediavine\MV_DBI::get_models( [ 'wprm_ratings' ] );

		$statement = "SELECT
			%s as creation,
			rating
			FROM {$models->wprm_ratings->table_name}
			WHERE recipe_id = %d AND approved = 1";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- importer false positive: SQL identifiers trusted/core tables; values bound via prepare()
		$prepared = $wpdb->prepare( $statement, [ $recipe['id'], $recipe['original_id'] ] );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- importer false positive: SQL identifiers trusted/core tables; values bound via prepare()
		return $wpdb->get_results( $prepared, ARRAY_A );
	}

	public static function get_ratings( $recipe ) {

		if ( ! mv_create_table_exists( 'wprm_ratings' ) ) {
			return [];
		}

		// WPRM has two different types of ratings
		$comment_ratings = empty( $recipe['original_post_id'] ) ? [] : self::get_ratings_from_comments( $recipe );
		$recipe_ratings  = self::get_ratings_from_recipe( $recipe );

		$ratings = array_merge( $comment_ratings, $recipe_ratings );

		return $ratings;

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
