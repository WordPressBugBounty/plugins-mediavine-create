<?php
namespace Mediavine\Create;

use Mediavine\Create\API\V1\CreationsSchema;
use Mediavine\Create\API\V1\CreationsArgs;
use Mediavine\Create\Helpers\Str;

/**
 * DBI functions for Creations
 */
class Creations extends Plugin {


	public static $instance = null;

	public $api_root = 'mv-create';

	public $api = null;

	public $api_version = 'v1';

	public $creations_views = null;

	public $card_style_version = 'v1';

	public $cached_data = []; // For use in passing arbitrary data to various middlewares

	public $creations_plugins = null;

	public $creations_meta_blocks = null;

	/**
	 * Seconds one request may spend publishing cards with their posts.
	 */
	const PUBLISH_WITH_POST_LIMIT = 5;

	/**
	 * Seconds this request has spent on it.
	 *
	 * @var float
	 */
	public static $publish_with_post_seconds = 0;

	/**
	 * Cards to publish once their post's update is recorded, by post ID.
	 *
	 * @var array<int, int[]>
	 */
	private $publish_with_post = [];

	private $table_name = 'mv_creations';

	public $schema = [
		'object_id'             => [
			'type'   => 'bigint(20)',
			'unique' => true,
		],
		'type'                  => 'varchar(20)',
		'title'                 => 'longtext',
		'author'                => 'longtext',
		'description'           => 'longtext',
		'instructions'          => 'longtext',
		'instructions_with_ads' => 'longtext',
		'notes'                 => 'longtext',
		'schema_display'        => [
			'type'    => 'tinyint(1)',
			'default' => 1,
		],
		'published'             => 'longtext',
		'suitable_for_diet'     => 'varchar(100)',
		'difficulty'            => 'longtext',
		'estimated_cost'        => 'longtext',
		'original_post_id'      => [
			'type' => 'bigint(20)',
			'key'  => true,
		],
		'canonical_post_id'     => [
			'type' => 'bigint(20)',
			'key'  => true,
		],
		'category'              => 'bigint(20)',
		'secondary_term'        => 'bigint(20)',
		'tags'                  => 'longtext',
		'thumbnail_id'          => 'bigint(20)',
		'prep_time'             => 'bigint(20)',
		'active_time'           => 'bigint(20)',
		'additional_time'       => 'bigint(20)',
		'total_time'            => 'bigint(20)',
		'prep_time_label'       => [
			'type'    => 'varchar(255)',
			'default' => "'Prep Time'",
		],
		'active_time_label'     => [
			'type'    => 'varchar(255)',
			'default' => "'Active Time'",
		],
		'additional_time_label' => [
			'type'    => 'varchar(255)',
			'default' => "'Additional Time'",
		],
		'time_display'          => 'longtext',
		'yield'                 => 'tinytext',
		'pinterest_url'         => 'longtext',
		'pinterest_description' => 'longtext',
		'pinterest_img_id'      => 'bigint(20)',
		'video'                 => 'longtext',
		'external_video'        => 'longtext',
		'keywords'              => 'longtext',
		'associated_posts'      => 'longtext',
		'rating'                => 'float(2,1)',
		'rating_count'          => 'int',
		'json_ld'               => 'longtext',
		'metadata'              => 'longtext',
		'custom_fields'         => 'longtext',
		'original_object_id'    => [
			'type'   => 'bigint(20)',
			'unique' => true,
		],
		'layout'                => 'varchar(20)',
		'list_rank_display'     => 'varchar(10)',
		'title_hide'            => [
			'type'    => 'tinyint(1)',
			'default' => 0,
		],
		'description_hide'      => [
			'type'    => 'tinyint(1)',
			'default' => 0,
		],
		// '' / null follow the site setting; 'on' or 'off' decide for this card.
		'unit_conversion_mode'         => 'varchar(8)',
		'servings_adjustment_mode'     => 'varchar(8)',
		// '' / null follow the site's print settings; else a Print_Layouts slug for this card.
		'print_layout'                 => 'varchar(50)',
		'products_display_mode'   => 'varchar(50)',
		'products_section_title'  => 'varchar(255)',
		'products_position'       => 'varchar(50)',
		'video_shortcode'         => 'longtext',
		'video_position'          => 'varchar(50)',
	];

	// Key only used for secondary terms
	// Value used for taxonomy creation
	public static $term_map = [
		'all'            => 'authors',
		'recipe'         => 'cuisine',
		'diy'            => 'project_types',
		'diy_difficulty' => 'difficulty',
		'diy_cost'       => 'estimated_cost',
		'button_text'    => 'link_text',
	];

	public static $img_sizes = [];

	public $singular = 'creation';

	public $plural = 'creations';

	/**
	 * Makes sure class is only instantiated once
	 *
	 * @return object Instantiated class
	 */
	public static function get_instance() {
		 if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->init();
		}
		return self::$instance;
	}

	/**
	 * Hooks to be run on class instantiation
	 *
	 * @return void
	 */
	function init() {
	   // Size display names are set in add_image_size_names()
		// Order must always go in progressing form smaller to larger
		self::get_image_sizes();

		$this->api                   = new Creations_API();
		$this->creations_views       = Creations_Views::get_instance();
		$this->creations_plugins     = Creations_Plugins::get_instance();
		$this->creations_meta_blocks = Creations_Meta_Blocks::get_instance();

		add_filter('mv_custom_schema', [ $this, 'custom_schema' ]);
		add_filter('mv_dbi_before_create_' . $this->table_name, [ $this, 'before_create' ]);
		add_filter('mv_dbi_before_update_' . $this->table_name, [ $this, 'before_update' ]);
		add_filter('mv_dbi_after_update_' . $this->table_name, [ $this, 'after_update' ]);
		add_filter('mv_dbi_after_delete_' . $this->table_name, [ $this, 'after_delete' ]);
		Creations_Privacy::get_instance();
		Card_Placements::get_instance();
		add_action('init', '\Mediavine\Create\Creations_WP_Content::register_content_types', 0);
		add_action('init', '\Mediavine\Create\Creations_WP_Content::register_taxonomies', 0);
		add_action('rest_api_init', [ $this, 'routes' ]);

		// Update creation when rating added/updated
		add_action('mv_rating_updated', [ $this, 'update_creation_rating' ], 10, 3);

		// Handle associated posts with creations
		add_action('wp_trash_post', [ $this, 'unassociate_post_with_creations' ]);
		add_action('wp_trash_post', [ $this, 'adjust_canonical_posts' ], 20);
		add_action('untrash_post', [ $this, 'handle_save_post' ]);
		// Before handle_save_post(), which forgets where the cards were.
		add_action('post_updated', [ $this, 'publish_cards_with_post' ], 9, 3);
		add_action('post_updated', [ $this, 'handle_save_post' ], 10, 2);
		// Once the post, its categories and its meta are stored, so nothing here can interrupt that.
		add_action('wp_after_insert_post', [ $this, 'publish_queued_with_post' ]);
		add_action('publish_future_post', [ $this, 'handle_save_post' ]);

		// Filter creations prior to publishing
		add_filter('mv_publish_prepare_creation', [ $this, 'remove_empty_list_wysiwyg' ]);

		// Filter JSON LD of creation types
		add_action('mv_create_before_json_ld_build_diy', [ $this, 'diy_json_ld_filters' ]);
		add_action('mv_create_json_ld_output_list', [ $this, 'list_json_ld_output' ]);
		add_action('mv_create_before_json_ld_build_recipe', [ $this, 'recipe_json_ld_filters' ]);
		add_action('mv_create_json_ld_build_creation_recipe', [ $this, 'recipe_json_ld_prep_creation' ]);

		add_filter('posts_search', [ $this, 'add_creations_to_search' ], 10, 2);
	}

	/**
	 * Set and return image sizes
	 *
	 * @return array
	 */
	public static function get_image_sizes() {
	  self::$img_sizes = [
		  'mv_create_1x1'                 => [
			  'name'   => 'Create Card Square (Small)',
			  'width'  => 200,
			  'height' => 200,
			  'crop'   => true,
			  'class'  => 'mv-create-image no_pin ggnoads',
		  ],
		  'mv_create_1x1_medium_res'      => [
			  'name'   => 'Create Card Square',
			  'width'  => 320,
			  'height' => 320,
			  'crop'   => true,
			  'class'  => 'mv-create-image no_pin ggnoads',
		  ],
		  'mv_create_1x1_medium_high_res' => [
			  'name'   => 'Create Card Square (Medium High)',
			  'width'  => 480,
			  'height' => 480,
			  'crop'   => true,
			  'class'  => 'mv-create-image no_pin ggnoads',
		  ],
		  'mv_create_1x1_high_res'        => [
			  'name'   => 'Create Card Square (High Res)',
			  'width'  => 720,
			  'height' => 720,
			  'crop'   => true,
			  'class'  => 'mv-create-image no_pin ggnoads',
		  ],
		  'mv_create_4x3'                 => [
			  'name'   => 'Create Card 4:3 (Small)',
			  'width'  => 320,
			  'height' => 240,
			  'crop'   => true,
			  'class'  => 'mv-create-image no_pin ggnoads',
		  ],
		  'mv_create_4x3_medium_res'      => [
			  'name'   => 'Create Card 4:3',
			  'width'  => 480,
			  'height' => 360,
			  'crop'   => true,
			  'class'  => 'mv-create-image no_pin ggnoads',
		  ],
		  'mv_create_4x3_high_res'        => [
			  'name'   => 'Create Card 4:3 (High Res)',
			  'width'  => 720,
			  'height' => 540,
			  'crop'   => true,
			  'class'  => 'mv-create-image no_pin ggnoads',
		  ],
		  'mv_create_3x4'                 => [
			  'name'   => 'Create Card 3:4 (Small)',
			  'height' => 320,
			  'width'  => 240,
			  'crop'   => true,
			  'class'  => 'mv-create-image no_pin ggnoads',
		  ],
		  'mv_create_3x4_medium_res'      => [
			  'name'   => 'Create Card 3:4',
			  'height' => 480,
			  'width'  => 360,
			  'crop'   => true,
			  'class'  => 'mv-create-image no_pin ggnoads',
		  ],
		  'mv_create_3x4_high_res'        => [
			  'name'   => 'Create Card 3:4 (High Res)',
			  'height' => 720,
			  'width'  => 540,
			  'crop'   => true,
			  'class'  => 'mv-create-image no_pin ggnoads',
		  ],
		  'mv_create_16x9'                => [
			  'name'   => 'Create Card 16:9 (Small)',
			  'width'  => 320,
			  'height' => 180,
			  'crop'   => true,
			  'class'  => 'mv-create-image no_pin ggnoads',
		  ],
		  'mv_create_16x9_medium_res'     => [
			  'name'   => 'Create Card 16:9',
			  'width'  => 480,
			  'height' => 270,
			  'crop'   => true,
			  'class'  => 'mv-create-image no_pin ggnoads',
		  ],
		  'mv_create_16x9_high_res'       => [
			  'name'   => 'Create Card 16:9 (High Res)',
			  'width'  => 720,
			  'height' => 405,
			  'crop'   => true,
			  'class'  => 'mv-create-image no_pin ggnoads',
		  ],
		  // Same as mv_create_vert. No additional images will be created
		  'mv_create_no_ratio'            => [
			  'name'   => 'Create Card No Ratio',
			  'width'  => 735,
			  'height' => 9999,
			  'crop'   => false,
			  'class'  => 'mv-create-image no_pin ggnoads',
		  ],
		  'mv_create_vert'                => [
			  'name'   => 'Create Card Vertical Pin',
			  'width'  => 735,
			  'height' => 9999,
			  'crop'   => false,
			  'class'  => 'mv-create-pinterest no_pin ggnoads',
		  ],
	  ];

		return self::$img_sizes;
	}

	/**
	 * Get the `type` of a given creation.
	 *
	 * @param int $creation_id  the ID of the Create card
	 * @return string the type of Create card
	 */
	public static function get_creation_type( $creation_id ) {
		global $wpdb;

		$creation_type = '';

		$statement = "SELECT type FROM {$wpdb->prefix}mv_creations WHERE id = %d";
		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
		$prepared  = $wpdb->prepare($statement, [ $creation_id ]);
		$result    = $wpdb->get_row($prepared);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! empty($result->type) ) {
			$creation_type = $result->type;
		}

		return $creation_type;
	}

	/**
	 * Add our Creations posts to WP search
	 *
	 * @param string   $search  term being searched
	 * @param WP_Query $query   standard WP search query
	 * @return string new custom search query
	 */
	function add_creations_to_search( $search, $query ) {
		global $wpdb;

		if ( ! \Mediavine\Settings::get_setting(self::$settings_group . '_enhanced_search') ) {
			return $search;
		}

		// Main Query will always come up false in tests. Add a filter specifically for testing
		// ignore 'Hook names invoked by a theme/plugin should start with the theme/plugin prefix' for now
		// phpcs:ignore
		$is_main_query = apply_filters('mv_test_is_main_query', $query->is_main_query());

		if ( empty($search) || is_admin() || ! $is_main_query ) {
			return $search;
		}

		// Use the terms WP_Query::parse_search() already split out, so multi-word
		// searches match each word anywhere (like core) instead of requiring the
		// whole phrase verbatim. Quoted phrases and sentence mode arrive as one term.
		$terms = (array) $query->get('search_terms');
		if ( empty($terms) ) {
			$terms = [ $query->get('s') ];
		}

		// Card rows hold edits that aren't published, so only the table of published
		// words may be matched. Until it is ready, readers get the site's own results.
		if ( ! Recipe_Index_Table::prepare() ) {
			return $search;
		}

		$wildcard         = $query->get('exact') ? '' : '%';
		$exclusion_prefix = apply_filters('wp_query_search_exclusion_prefix', '-'); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core hook
		$clauses          = [];

		foreach ( $terms as $term ) {
			$term = (string) $term;

			// Mirror core: a leading exclusion prefix ("-nuts") excludes the word.
			$exclude = $exclusion_prefix && 0 === strpos($term, $exclusion_prefix);
			if ( $exclude ) {
				$term = substr($term, strlen($exclusion_prefix));
			}
			if ( '' === $term ) {
				continue;
			}

			// The term is user-supplied (?s=), so it is escaped for LIKE and bound
			// through $wpdb->prepare(); never interpolate it into the SQL string.
			$like = $wildcard . $wpdb->esc_like($term) . $wildcard;

			$post_ids = Recipe_Index_Table::posts_with( $like );
			if ( null === $post_ids ) {
				// Text the database can't read is no reason to make the table again. If
				// the table is gone or damaged, the next search does.
				if ( ! Recipe_Index_Table::works() ) {
					Recipe_Index_Table::reset();
				}
				return $search;
			}
			$in_card = $post_ids ? " OR ({$wpdb->posts}.ID IN (" . implode( ',', $post_ids ) . '))' : '';

			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $in_card is a list of integers; values bound via prepare()
			$clause = $wpdb->prepare(
				"(
					({$wpdb->posts}.post_title LIKE %s) OR
					({$wpdb->posts}.post_excerpt LIKE %s) OR
					({$wpdb->posts}.post_content LIKE %s)
					{$in_card}
				)",
				$like,
				$like,
				$like
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared

			$clauses[] = $exclude ? "(NOT {$clause})" : $clause;
		}

		if ( empty($clauses) ) {
			return $search;
		}

		$search = ' AND (' . implode(' AND ', $clauses) . ')';

		// Core hides password-protected posts from logged-out searchers; keep that.
		if ( ! is_user_logged_in() ) {
			$search .= " AND ({$wpdb->posts}.post_password = '')";
		}

		return $search;
	}

	/**
	 * Preps the creation object to be published
	 *
	 * @param int $creation_id  ID of the creation
	 * @return object|null Creation to be published
	 */
	public static function prep_publish_creation( $creation_id ) {
		$creation = self::$models_v2->mv_creations->find_one($creation_id);
		if ( ! is_object($creation) ) {
			return null;
		}

		$creation_for_publish = Creations_API::bind_creation_relationships($creation);
		$creation_for_publish = Publish::prepare_creation($creation_for_publish);
		$creation_for_publish = Publish::prepare_supplies($creation_for_publish);
		$creation_for_publish = Publish::prepare_posts($creation_for_publish);
		$creation_for_publish = Publish::prepare_images($creation_for_publish);
		$creation_for_publish = Publish::prepare_times($creation_for_publish);
		$creation_for_publish = Publish::prepare_instructions($creation_for_publish);
		$creation_for_publish = Publish::prepare_ratings($creation_for_publish);
		$creation_for_publish = Publish::prepare_create_settings($creation_for_publish);
		$creation_for_publish = Publish::prepare_relations($creation_for_publish);

		// Filter creation before JSON-LD and publishing
		$creation_for_publish = apply_filters('mv_publish_prepare_creation', $creation_for_publish);

		$creation_for_publish = Publish::prepare_jsonld($creation_for_publish);

		return $creation_for_publish;
	}

	/**
	 * Publish a creation with all data for faster card renders
	 *
	 * @param int  $creation_id  ID of creation
	 * @param bool $clear_cache  Clears the cache on associated posts. e.g. A post that in the republish
	 *                           queue won't be republished unless the cache is no longer valid, so
	 *                           there's no reason to flush it again
	 * @return object|\WP_Error|null All creation card data, an error when it couldn't be stored, null when there is no card
	 */
	public static function publish_creation( $creation_id, $clear_cache = true ) {
		Publish::start_publishing( $creation_id );
		$creation = self::prep_publish_creation($creation_id);
		if ( is_null($creation) ) {
			return null;
		}

		/**
		 * Filters the Create card data prior to publish
		 *
		 * @param object $creation  Create card data
		 */
		$creation = apply_filters('mv_create_card_pre_publish_data', $creation);

		$published = wp_json_encode($creation);

		$print_layout_changed = $clear_cache && Print_Layouts::card_layout_changed( $creation_id, $creation );

		/**
		 * Fires immediately before Create card is published
		 *
		 * @param int    $creation_id  ID of the Create card
		 * @param object $creation     Create card data
		 */
		do_action('mv_create_card_pre_publish', $creation, $published);

		$result = self::$models_v2->mv_creations->update_without_modified_date(
			[
				'id'        => $creation_id,
				'published' => $published,
				'json_ld'   => $creation->json_ld,
			]
		);

		// Not stored, so readers still see the old card: nothing below applies.
		if ( is_wp_error($result) ) {
			return $result;
		}
		Publish::finish_publishing( $creation_id );

		/**
		 * Fires immediately after Create card is published
		 *
		 * @param int    $creation_id  ID of the Create card
		 * @param object $creation     Create card data
		 * @param string $published    Published data
		 */
		do_action('mv_create_card_post_publish', $creation, $published);

		if ( $clear_cache && class_exists('\Mediavine\Cache_Manager') ) {
			\Mediavine\Cache_Manager::clear_by_id(json_decode($result->associated_posts ?: '[]'));
			if ( $print_layout_changed ) {
				\Mediavine\Cache_Manager::clear_print_page( (int) $creation_id );
			}
		}

		return $result;
	}

	/**
	 * @param object   $creation          Creation data
	 * @param int      $thumbnail_id      ID of the image we want to add
	 * @param int|null $pinterest_img_id  ID of pinterest image we want to add
	 * @return array images added to the creation
	 */
	public static function add_images_to_creation( $creation, $thumbnail_id, $pinterest_img_id = null ) {
		$images      = [];
		$written_ids = [];

		// Get image sizes to generate
		$img_sizes = apply_filters('mv_create_image_sizes', self::$img_sizes, __FUNCTION__);

		// Generate images if they don't exist
		Images::generate_intermediate_sizes_deferred($thumbnail_id, $img_sizes);
		Images::generate_intermediate_sizes_deferred($pinterest_img_id, $img_sizes);

		// TODO: This is done in the old way and needs to be refactored
		$Images_API = new Images_API();

		foreach ( $img_sizes as $img_size => $img_meta ) {
			$params = [
				'image_size'      => $img_size,
				'associated_id'   => $creation->id,
				'associated_type' => $creation->type,
			];
			if ( ! empty($thumbnail_id) ) {
				$params['object_id'] = $thumbnail_id;
			}

			// Check for pinterest image
			if ( 'mv_create_vert' === $img_size && ! empty($pinterest_img_id) ) {
				$params['object_id'] = $pinterest_img_id;
			}

			// Only upload if added object_id is set
			if ( isset($params['object_id']) ) {
				$thumbnail   = $Images_API->validate_image($params);
				$where_array = [
					'image_size'    => $img_size,
					'associated_id' => $creation->id,
				];
				$image       = (array) self::$models_v2->mv_images->upsert($thumbnail['image'], $where_array);

				$images[] = $image;
				if ( ! empty($image['id']) ) {
					$written_ids[] = (int) $image['id'];
				}
			}
		}

		// Drop any rows left over from a previous publish so the images table
		// stops serving obsolete sizes. The upsert loop above only touches the
		// sizes in `$img_sizes` right now, so a row for a size that has since
		// left that list (dropped in an upgrade, or filtered out via
		// `mv_create_image_sizes`) would otherwise linger and Republish could
		// never clear it.
		self::prune_stale_creation_images($creation->id, $written_ids);

		return $images;
	}

	/**
	 * Remove mv_images rows for a creation that the current publish pass did not write.
	 *
	 * @param int   $creation_id Creation (associated_id) whose image rows to prune.
	 * @param int[] $keep_ids    IDs of rows (re)written during this publish pass.
	 * @param bool  $allow_empty Prune every row when `$keep_ids` is empty. Only
	 *                           for callers that know the card has no image.
	 * @return void
	 */
	public static function prune_stale_creation_images( $creation_id, array $keep_ids, $allow_empty = false ) {
		// By default never prune when nothing was written: an empty pass can mean
		// an upsert failed, and wiping the table then would throw away rows we
		// cannot rebuild here.
		if ( empty($creation_id) || ( empty($keep_ids) && ! $allow_empty ) ) {
			return;
		}

		$existing = self::$models_v2->mv_images->find(
			[
				'where' => [ 'associated_id' => (int) $creation_id ],
				'limit' => 999,
			]
		);

		if ( ! is_array($existing) ) {
			return;
		}

		$keep_ids = array_map('intval', $keep_ids);

		foreach ( $existing as $row ) {
			if ( empty($row->id) || in_array((int) $row->id, $keep_ids, true) ) {
				continue;
			}
			self::$models_v2->mv_images->delete_by_id((int) $row->id);
		}
	}

	/**
	 * Gets a list of Creation IDs associated with a Post ID.
	 *
	 * Can be filtered by card type.
	 *
	 * @param integer $post_id       ID of WP Post from which you want a list of Associated Creations.
	 * @param array   $filter_types  Array of card types to filter by. And empty array will display all card types.
	 * @return array Returns an array of objects
	 */
	public static function get_creation_ids_by_post( $post_id, $filter_types = [] ) {
		if ( ! isset($post_id) ) {
			return new \WP_Error('no_value', __('Post ID was not set in function call', 'mediavine-create'), [ 'message' => __('A Post ID was not included in the request', 'mediavine-create') ]);
		}

		if ( ! is_numeric($post_id) ) {
			return new \WP_Error('non_numeric', __('Post ID value was not a number', 'mediavine-create'), [ 'message' => __('A Post ID varable was included but was non-numeric', 'mediavine-create') ]);
		}

		$creations = self::$models_v2->mv_creations->where(
			[
				[ 'associated_posts', 'LIKE', '%"' . $post_id . '"%', 'or' ],
				[ 'associated_posts', 'LIKE', '%[' . $post_id . ',%', 'or' ],
				[ 'associated_posts', 'LIKE', '%,' . $post_id . ']%', 'or' ],
				[ 'associated_posts', 'LIKE', '%[' . $post_id . ']%' ],
			]
		);
		$ids       = [];
		foreach ( $creations as $item ) {
			if ( ! empty($filter_types) && ! in_array($item->type, $filter_types, true) ) {
				continue;
			}
			$ids[] = $item->id;
		}
		return $ids;
	}

	/**
	 * Gets imported images
	 *
	 * @param  array  $value        Current image URL array
	 * @param  string $schema_type  'image'
	 * @param  string $schema_prop  'image'
	 * @param  array  $json_ld      Current JSON-LD
	 * @param  array  $creation     Published creation
	 * @return array                 Array of image urls
	 */
	public function get_imported_images( $value, $schema_type, $schema_prop, $json_ld, $creation ) {
		if ( ! empty($creation['metadata']) ) {
			$metadata = json_decode($creation['metadata'] ?: '{}', true);
			// Only while the card still has the photo they were cut from.
			if ( ! empty($metadata['imported_images']) && ! empty($metadata['imported_photo']) && ! empty($creation['thumbnail_id']) && (int) $metadata['imported_photo'] === (int) $creation['thumbnail_id'] ) {
				$value = array_merge($value, $metadata['imported_images']);
			}
		}

		return $value;
	}

	/**
	 * Checks instructions for list and changes schema type to step if there's only 1 list
	 *
	 * @param array  $schema_types  Schema types to be added to JSON LD
	 * @param string $type          Type of card to generate schema
	 * @param array  $creation      All creation data of current card
	 * @return array  Updated schema types
	 */
	public function check_for_list_steps( $schema_types, $type, $creation ) {
		if ( 'diy' === $type ) {
			if ( ! empty($creation['instructions']) ) {
				// Checking for closing tags in case a class is ever added to the list
				$ordered_lists   = substr_count($creation['instructions'], '</ol>');
				$unordered_lists = substr_count($creation['instructions'], '</ul>');
				if ( 1 === $ordered_lists + $unordered_lists ) {
					$schema_types['diy']['properties']['step']['type']                = 'step';
					$schema_types['diy']['properties']['step']['flags']['parse_list'] = true;
				}
			}
		}

		return $schema_types;
	}

	/**
	 * Adds additional time to perform time
	 *
	 * @param number $value        value of current duration time
	 * @param string $schema_type  'recipe'
	 * @param string $schema_prop  'recipe'
	 * @param string $json_ld      Current JSON LD
	 * @param object $creation     Creation data
	 */
	public function additional_perform_time( $value, $schema_type, $schema_prop, $json_ld, $creation ) {
		// Only run on duration array, not final value
		if ( 'duration_arrays' === $schema_type && ! empty($creation['additional_time']) ) {
			$value = [ $creation['additional_time'] ];
		}

		// performTime is optional for recipes, so return null if duration is 0
		if ( 'PT0S' === $value && 'recipe' === $creation['type'] ) {
			return null;
		}

		return $value;
	}

	/**
	 * Add JSON LD filters for DIY Creation
	 *
	 * @param object $creation  Creation data
	 */
	public function diy_json_ld_filters( $creation ) {
		add_filter('mv_schema_types', [ $this, 'check_for_list_steps' ], 10, 3);
		add_filter('mv_json_ld_value_prop_performTime', [ $this, 'additional_perform_time' ], 10, 5);
	}

	/**
	 * Removes JSON LD if no list items are available on list card type
	 *
	 * @param array $json_ld  Array of JSON LD output
	 * @return array|null Array of JSON LD output, null if no list items
	 */
	public function list_json_ld_output( $json_ld ) {
		if ( empty($json_ld['itemListElement']) ) {
			return null;
		}
		return $json_ld;
	}

	/**
	 * Add JSON LD filters for recipe Creation
	 *
	 * @param object $creation  Creation data
	 */
	public function recipe_json_ld_filters( $creation ) {
		add_filter('mv_json_ld_value_prop_image', [ $this, 'get_imported_images' ], 10, 5);
		add_filter('mv_json_ld_value_prop_performTime', [ $this, 'additional_perform_time' ], 10, 5);
	}

	/**
	 * Build the JSON LD for recipe Creation
	 *
	 * @param object $creation  Creation data
	 * @return object Creation data with updated json ld
	 */
	public function recipe_json_ld_prep_creation( $creation ) {
		// Add ingredients to $creation
		if ( empty($creation['supplies']) ) {
			$supplies = Supplies::get_creation_supplies($creation['id']);
			if ( ! empty($supplies) ) {
				$ingredients = array_filter(
					$supplies,
					function ( $supply ) {
						return 'ingredients' === $supply->type;
					}
				);

				$creation['ingredients'] = Supplies::put_supplies_in_groups_array($ingredients);
			}
		}

		$creation['nutrition'] = (array) self::$models_v2->mv_nutrition->find_one(
			[
				'col' => 'creation',
				'key' => $creation['id'],
			]
		);

		return $creation;
	}

	/**
	 * Remove any leftover junk tags in a list's blank WYSIWYG
	 *
	 * @param object $creation  Creation data
	 * @return object Creation data with truly updated WYSIWYG
	 */
	public function remove_empty_list_wysiwyg( $creation ) {
		if ( ! empty($creation->instructions) && '<ol><li><br></li></ol>' === $creation->instructions ) {
			$creation->instructions = null;
		}

		return $creation;
	}

	/**
	 * Set a card's total time to the sum of its prep, active and additional
	 * times.
	 *
	 * The total can't be edited directly; it's stored in its own column and
	 * the editor only recalculates it when a time field is edited. Editors
	 * before 2.0.12 could save a total that didn't match the times (a stale
	 * closure in the times drag-and-drop list), and nothing ever corrected
	 * it afterward.
	 *
	 * Only runs when all four time fields are present, so partial updates
	 * (e.g. a category-only write) never overwrite the stored total, and
	 * only when at least one time is set, so a total-only card keeps its
	 * total.
	 *
	 * @param array $data Creation data with time values in seconds.
	 * @return array Creation data with a reconciled total_time.
	 */
	public static function reconcile_total_time( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		foreach ( [ 'prep_time', 'active_time', 'additional_time', 'total_time' ] as $key ) {
			if ( ! array_key_exists( $key, $data ) ) {
				return $data;
			}
		}

		$sum = (int) $data['prep_time'] + (int) $data['active_time'] + (int) $data['additional_time'];
		if ( $sum > 0 && (int) $data['total_time'] !== $sum ) {
			$data['total_time'] = $sum;
		}

		return $data;
	}

	/**
	 * Fix stored totals that don't match the sum of a card's times.
	 *
	 * Patches the draft row and, separately, the published blob and its frozen
	 * JSON-LD in place. Cards are deliberately not republished: that would
	 * push any unpublished draft edits live.
	 *
	 * @return int[] IDs of the cards that were repaired.
	 */
	public static function repair_stale_totals() {
		global $wpdb;

		$published_times = '';
		foreach ( [ 'prep_time', 'active_time', 'additional_time', 'total_time' ] as $key ) {
			$published_times .= ", CASE WHEN JSON_VALID(published) THEN JSON_EXTRACT(published, '$.{$key}.original') END AS published_{$key}";
		}

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-time migration; table is $wpdb->prefix . literal and the interpolated columns are literals
		$rows = $wpdb->get_results( "SELECT id, prep_time, active_time, additional_time, total_time {$published_times} FROM {$wpdb->prefix}mv_creations WHERE type IN ('recipe', 'diy')", ARRAY_A );
		$wpdb->suppress_errors( $suppress );

		// Databases without JSON functions can still have their drafts repaired.
		if ( ! is_array( $rows ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration; table is $wpdb->prefix . literal
			$rows = $wpdb->get_results( "SELECT id, prep_time, active_time, additional_time, total_time FROM {$wpdb->prefix}mv_creations WHERE type IN ('recipe', 'diy')", ARRAY_A );
		}

		if ( empty( $rows ) ) {
			return [];
		}

		$repaired = [];
		foreach ( $rows as $row ) {
			$id = (int) $row['id'];

			$draft = self::reconcile_total_time(
				[
					'prep_time'       => $row['prep_time'],
					'active_time'     => $row['active_time'],
					'additional_time' => $row['additional_time'],
					'total_time'      => $row['total_time'],
				]
			);
			if ( (int) $draft['total_time'] !== (int) $row['total_time'] ) {
				self::$models_v2->mv_creations->update_without_modified_date(
					[
						'id'         => $id,
						'total_time' => $draft['total_time'],
					]
				);
				$repaired[ $id ] = $id;
			}

			if ( ! array_key_exists( 'published_total_time', $row ) || null === $row['published_total_time'] ) {
				continue;
			}

			$published = self::reconcile_total_time(
				[
					'prep_time'       => $row['published_prep_time'],
					'active_time'     => $row['published_active_time'],
					'additional_time' => $row['published_additional_time'],
					'total_time'      => $row['published_total_time'],
				]
			);
			if ( (int) $published['total_time'] !== (int) $row['published_total_time'] && self::patch_published_total_time( $id, (int) $published['total_time'] ) ) {
				$repaired[ $id ] = $id;
			}
		}

		return array_values( $repaired );
	}

	/**
	 * Rewrite the total time in a card's published blob and frozen JSON-LD.
	 *
	 * @param int $creation_id Creation ID.
	 * @param int $total_time  Corrected total time in seconds.
	 * @return bool Whether the card was updated.
	 */
	private static function patch_published_total_time( $creation_id, $total_time ) {
		$creation = self::$models_v2->mv_creations->find_one( $creation_id );
		if ( ! is_object( $creation ) || empty( $creation->published ) ) {
			return false;
		}

		$published = json_decode( $creation->published, true );
		if ( ! is_array( $published ) ) {
			return false;
		}

		$times                   = Publish::prepare_times( (object) [ 'total_time' => $total_time ] );
		$published['total_time'] = $times->total_time;

		$duration = ( new JSON_LD_Helpers() )->build_duration( $total_time );
		$patch    = function ( $json_ld ) use ( $duration ) {
			$decoded = is_string( $json_ld ) ? json_decode( $json_ld, true ) : null;
			if ( ! is_array( $decoded ) || ! array_key_exists( 'totalTime', $decoded ) ) {
				return $json_ld;
			}
			$decoded['totalTime'] = $duration;
			return wp_json_encode( $decoded );
		};

		if ( isset( $published['json_ld'] ) ) {
			$published['json_ld'] = $patch( $published['json_ld'] );
		}

		$result = self::$models_v2->mv_creations->update_without_modified_date(
			[
				'id'        => $creation_id,
				'published' => wp_json_encode( $published ),
				'json_ld'   => $patch( $creation->json_ld ),
			]
		);

		if ( class_exists( '\Mediavine\Cache_Manager' ) && ! empty( $creation->associated_posts ) ) {
			\Mediavine\Cache_Manager::clear_by_id( json_decode( $creation->associated_posts ) );
		}

		return ! empty( $result );
	}

	/**
	 * Per-card unit conversion and servings adjustment modes are '' (use the site setting), 'on' or 'off'.
	 * The card's print layout is '' or a slug, kept even when the layout is gone
	 * (Print_Layouts::card_layout() ignores it then).
	 *
	 * @param array $data Row being written.
	 * @return array
	 */
	public static function normalize_feature_modes( $data ) {
		foreach ( [ 'unit_conversion_mode', 'servings_adjustment_mode' ] as $key ) {
			if ( is_array( $data ) && array_key_exists( $key, $data ) ) {
				$data[ $key ] = in_array( $data[ $key ], [ 'on', 'off' ], true ) ? $data[ $key ] : '';
			}
		}
		if ( is_array( $data ) && array_key_exists( 'print_layout', $data ) ) {
			$slug                 = is_string( $data['print_layout'] ) ? $data['print_layout'] : '';
			$data['print_layout'] = sanitize_key( $slug ) === $slug && strlen( $slug ) <= 50 ? $slug : '';
		}
		return $data;
	}

	/**
	 * Lifecycle hook to manage pre DB write Operations
	 *
	 * @param object $data  Associative Array with data to be stored
	 * @return object Associative Array that includes the changes made in the hook
	 */
	function before_create( $data ) {
		$data = self::reconcile_total_time( $data );
		$data = self::normalize_feature_modes( $data );

		$original_data = $data;
		$user          = \wp_get_current_user();
		$object_id     = \wp_insert_post(
			[
				'post_title'  => $data['title'] . ' Creation',
				'post_type'   => 'mv_create',
				'post_author' => $user->ID,
				'post_status' => 'publish',
			],
			true
		);

		$data['prep_time_label']       = ! empty($original_data['prep_time_label']) ? $original_data['prep_time_label'] : __('Prep Time', 'mediavine-create');
		$data['active_time_label']     = ! empty($original_data['active_time_label']) ? $original_data['active_time_label'] : __('Active Time', 'mediavine-create');
		$data['additional_time_label'] = ! empty($original_data['additional_time_label']) ? $original_data['additional_time_label'] : __('Additional Time', 'mediavine-create');

		$data['object_id'] = $object_id;

		if ( isset($data['type']) && ( 'recipe' === $data['type'] ) ) {
			$data['active_time_label'] = ! empty($original_data['active_time_label']) ? $original_data['active_time_label'] : __('Cook Time', 'mediavine-create');
		}

		if ( empty($data['instructions']) ) {
			$data['instructions'] = '<ol><li></li></ol>';
		}

		if ( empty($data['author']) ) {
			$data['author'] = \Mediavine\Settings::get_setting(self::$settings_group . '_copyright_attribution');
		}

		if ( isset($data['type']) && ( 'list' === $data['type'] ) && empty($data['layout']) ) {
			// An empty layout means "follow the site default" — resolved at
			// render time by Creations_Views::resolve_list_layout(), and shown
			// as the "Site default" option in the list editor.
			$data['layout'] = '';
		}

		return $data;
	}

	/**
	 * Actions to run before a creation is updated in the database.
	 *
	 * @param object $data  Retrieved Creation data
	 * @return object Update Creation data
	 */
	function before_update( $data ) {
		$data = self::reconcile_total_time( $data );
		$data = self::normalize_feature_modes( $data );

		// If there is no object id, there's nothing we can do!
		if ( ! empty($data['object_id']) ) {
			// We'll check to see if any category was previously associated
			// with this card's object id. If we find a category, we'll assign that to the card
			// and update the card.
			// This should prevent loss of categories.
			if ( empty($data['category']) ) {
				$terms = wp_get_object_terms([ $data['object_id'] ], 'category');
				if ( ! empty($terms) && ! is_wp_error($terms) ) {
					$data['category'] = $terms[0]->term_id;
					self::$models_v2->mv_creations->update_without_modified_date(
						[
							'id'       => $data['id'],
							'category' => $data['category'],
						]
					);
				}
			}
			// Same goes for secondary terms.
			if ( empty($data['secondary_term']) && ! empty(self::$term_map[ $data['type'] ]) ) {
				$terms = wp_get_object_terms([ $data['object_id'] ], 'mv_' . self::$term_map[ $data['type'] ]);
				if ( ! empty($terms) && ! is_wp_error($terms) ) {
					$data['secondary_term'] = $terms[0]->term_id;
					self::$models_v2->mv_creations->update_without_modified_date(
						[
							'id'             => $data['id'],
							'secondary_term' => $data['secondary_term'],
						]
					);
				}
			}
		}

		return $data;
	}

	/**
	 * Actions to run after a creation is updated in the database.
	 *
	 * @param object $data  Retrieved Creation data
	 * @return object Update Creation data
	 */
	function after_update( $data ) {
		// If there is no object id, there's nothing we can do!
		// Only ever touch the card's own shadow post. The stored object_id is not
		// proof of ownership on its own, so check the post type too.
		if ( ! empty($data->object_id) && 'mv_create' === get_post_type( (int) $data->object_id ) ) {
			// Otherwise, delete previous category associations and update with the new category.
			if ( ! empty($data->category) ) {
				wp_delete_object_term_relationships($data->object_id, 'category');
				wp_set_object_terms($data->object_id, (int) $data->category, 'category');
			}
			// do the same checks for the secondary term
			if ( ! empty($data->secondary_term) && isset(self::$term_map[ $data->type ]) ) {
				wp_delete_object_term_relationships($data->object_id, 'mv_' . self::$term_map[ $data->type ]);
				wp_set_object_terms($data->object_id, (int) $data->secondary_term, 'mv_' . self::$term_map[ $data->type ]);
			}
		}

		return $data;
	}

	/**
	 * Actions to run after a creation is deleted from the database.
	 *
	 * @param object $data  Retrieved Creation data
	 * @return object Deleted Creation data
	 */
	function after_delete( $data ) {
		if ( isset($data->object_id) ) {
			// WPRM does a no-no and destructively changes the post type on import to `wprm_recipe`,
			// making it harder to switch back to Create. They asked us to add in this check so
			// deleting a Create card doesn't also delete the WP recipe at the same time ¯\_(ツ)_/¯
			if ( 'mv_create' === get_post_type($data->object_id) ) {
				wp_delete_post($data->object_id, true);
			}
		}
		return $data;
	}

	/**
	 * Get the CSS URL for the admin card/list preview iframe.
	 *
	 * The Vite client build emits bundle.{VERSION}.css by contract; scan for
	 * any hashed bundle.*.css as a fallback before defaulting.
	 *
	 * @return string The CSS file URL
	 */
	private static function get_bundle_css_url() {
		$build_dir = MV_CREATE_DIR . 'client/build/';

		// First try to find version-specific file
		$versioned_file = 'bundle.' . Plugin::VERSION . '.css';
		if ( file_exists( $build_dir . $versioned_file ) ) {
			return self::with_mtime( Plugin_Context::assets_url() . 'client/build/' . $versioned_file, $build_dir . $versioned_file );
		}

		// Fall back to scanning for hashed bundle.*.css file
		$files = glob( $build_dir . 'bundle.*.css' );
		if ( ! empty( $files ) ) {
			$file = basename( $files[0] );
			return self::with_mtime( Plugin_Context::assets_url() . 'client/build/' . $file, $files[0] );
		}

		// Default fallback
		return Plugin_Context::assets_url() . 'client/build/bundle.' . Plugin::VERSION . '.css';
	}

	/**
	 * Add the file's modified time to a stylesheet url. The preview iframe links the stylesheet
	 * directly, with no version query, so browsers kept serving a stale copy after a rebuild.
	 *
	 * @param string $url  File URL.
	 * @param string $path File path.
	 * @return string
	 */
	private static function with_mtime( $url, $path ) {
		$mtime = @filemtime( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing file just means no query.
		return $mtime ? add_query_arg( 'ver', (string) $mtime, $url ) : $url;
	}

	/**
	 * Renders the preview of the card along with theme styles
	 *
	 * @param \WP_REST_Request $request  API Request
	 */
	function render_view( \WP_REST_Request $request ) {
		Creations_Views::$has_card = true;
		header('Content-Type: text/html; charset=' . get_option('blog_charset'));

		/*
		 * WordPress 7.1 sends `Document-Isolation-Policy: isolate-and-credentialless`
		 * on block-editor screens (see wp_set_up_cross_origin_isolation()), putting
		 * the editor in its own agent cluster. A framed document that does not send
		 * the same header lands in a different cluster, so the editor's attempt to
		 * reach this preview's contentDocument throws a SecurityError despite the
		 * origins matching, and the preview pane stays blank. The embedding page
		 * appends `isolated=1` when it is itself isolated, so we only match when
		 * asked — sending it unconditionally would break the reverse case, where a
		 * non-isolated screen (the standalone card editor) embeds this preview.
		 */
		if ( $request->get_param( 'isolated' ) ) {
			header( 'Document-Isolation-Policy: isolate-and-credentialless' );
		}
?>
		<html>

		<head>
			<?php
			// Dequeue importers scripts — they crash inside the preview iframe
			// because there's no ThemeProvider context.
			wp_dequeue_script( 'mv_create/importers.js' );
			wp_dequeue_script( 'mv_create/importers-block.js' );

			/**
			 * Fires before the card preview's wp_head() is rendered
			 */
			do_action('mv_create_card_preview_render_head');
			wp_head();
			// @todo: per phpcs, this stylesheet needs to be registered/enqueued via wp_enqueue_style'
			// phpcs:disable
			?>
			<link rel="stylesheet"
				href="<?php echo esc_attr(self::get_bundle_css_url()); ?>">
			<style>
				div#preview { padding-top: 60px; }
				div#preview .mv-create-wrapper { margin-top: 0; }
				div#preview .mv-create-card-style-centered img.mv-create-image { top: -87px; }
				/* The top padding is headroom for the Circle themes' round image, which hangs above
				   the card. Every other card starts near the top; the default 40px card margin
				   would otherwise sit on top of it. flow-root keeps the card's margins inside #preview
				   so the iframe's measured height includes them. Browsers without :has() keep the headroom. */
				div#preview:not(:has(.mv-create-card-style-centered.mv-create-has-image, .mv-create-card-style-centered-dark.mv-create-has-image)) { padding-top: 0; display: flow-root; }
				div#preview:not(:has(.mv-create-card-style-centered.mv-create-has-image, .mv-create-card-style-centered-dark.mv-create-has-image)) > .mv-create-card { margin-top: 20px; }
				.adthrive-comscore.adthrive-footer-message { display: none; }
			</style>
			<?php
			// phpcs:enable
			?>
		</head>

		<body>
			<div id="mediavine-settings" data-blacklist-adhesion-mobile="1" data-blacklist-adhesion-tablet="1"
				data-blacklist-adhesion-desktop="1"></div>
			<?php
			/**
			 * Fires before the card preview's wp_footer() is rendered
			 */
			do_action('mv_create_card_preview_render_footer');
			wp_footer();
			?>
		</body>

		</html>
<?php
		exit();
	}

	/**
	 * Allows users to filter the schema array used for building tables.
	 *
	 * @param array $tables  Array of table schemas to modify
	 * @return array Array of modified table schemas
	 */
	public function custom_schema( $tables ) {
		$tables[] = [
			'version'    => self::DB_VERSION,
			'table_name' => $this->table_name,
			'schema'     => $this->schema,
		];
		return $tables;
	}

	/**
	 * Lifetime of a card access token, in seconds. Long enough to cover a reader
	 * cooking from an open tab; short enough that a copied token goes stale.
	 */
	const CARD_ACCESS_TTL = 43200;

	/**
	 * Every post ID recorded as showing a card, whether or not the post still exists.
	 *
	 * @param object|array $creation Card row (needs canonical_post_id/associated_posts).
	 * @return int[]
	 */
	private static function card_post_ids( $creation ) {
		$creation = (object) $creation;

		$post_ids = empty( $creation->associated_posts ) ? [] : json_decode( $creation->associated_posts, true );
		$post_ids = is_array( $post_ids ) ? $post_ids : [];
		if ( ! empty( $creation->canonical_post_id ) ) {
			$post_ids[] = $creation->canonical_post_id;
		}

		return array_values( array_unique( array_filter( array_map( 'intval', $post_ids ) ) ) );
	}

	/**
	 * The existing posts that show a card (canonical + associated).
	 *
	 * @param object|array $creation Card row (needs canonical_post_id/associated_posts).
	 * @return \WP_Post[]
	 */
	private static function card_posts( $creation ) {
		$posts = [];
		foreach ( self::card_post_ids( $creation ) as $post_id ) {
			$post = get_post( $post_id );
			if ( $post ) {
				$posts[] = $post;
			}
		}
		return $posts;
	}

	/**
	 * Whether a post is one an anonymous visitor could open: an existing post
	 * of a public type in a public status. Drafts, pending, private and trashed
	 * posts are not, whatever their author is allowed to see.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	public static function is_post_open_to_visitors( $post ) {
		if ( function_exists( 'is_post_publicly_viewable' ) ) {
			return (bool) is_post_publicly_viewable( $post );
		}

		$status = get_post_status_object( $post->post_status );
		$type   = get_post_type_object( $post->post_type );
		return $status && $status->public && $type && $type->public;
	}

	/**
	 * Whether every public post that shows a card has a password, whoever is asking.
	 *
	 * Posts a visitor can't open at all (draft, private, pending, trashed) are
	 * ignored: they neither make the card password-only nor lift it out of it.
	 *
	 * @param object|array $creation Card row (needs canonical_post_id/associated_posts).
	 * @return bool
	 */
	public static function is_password_only( $creation ) {
		$found = false;
		foreach ( self::card_posts( $creation ) as $post ) {
			if ( ! self::is_post_open_to_visitors( $post ) ) {
				continue;
			}
			if ( '' === (string) $post->post_password ) {
				return false;
			}
			$found = true;
		}
		return $found;
	}

	/**
	 * Whether the card is shown in at least one existing post that the current
	 * visitor can open right now: publicly viewable and not locked behind a
	 * post password they haven't entered.
	 *
	 * One shared answer for cards, reviews and review responses.
	 *
	 * @param object|array $creation Card row (needs id/canonical_post_id/associated_posts).
	 * @return bool
	 */
	public static function has_post_viewable_by_visitor( $creation ) {
		foreach ( self::card_posts( $creation ) as $post ) {
			if ( self::is_post_open_to_visitors( $post ) && ! post_password_required( $post ) ) {
				return true;
			}
		}

		return self::link_public_posts_showing_card( $creation );
	}

	/**
	 * Find public posts whose content shows a card and record them against it.
	 *
	 * A card's posts are recorded when a post is saved, so a card can be on a
	 * public page with no record of it (the post predates the tracking, or the
	 * record was lost in a migration). Without this such a card would read as
	 * unplaced, and its print view and Interactive Mode would stop working
	 * until the post was next saved or rendered uncached. Looked up at most once
	 * an hour per card, since it scans post content.
	 *
	 * @param object|array $creation    Card row (needs id and published).
	 * @param int          $except_post Post to leave out. Always looks, however recent the last lookup.
	 * @return bool Whether a public post showing the card was found.
	 */
	private static function link_public_posts_showing_card( $creation, $except_post = 0 ) {
		global $wpdb;

		$creation = (object) $creation;
		$id       = empty( $creation->id ) ? 0 : (int) $creation->id;
		if ( ! $id || empty( $creation->published ) ) {
			return false;
		}

		$checked = 'mv_create_card_posts_checked_' . $id;
		if ( ! $except_post ) {
			if ( get_transient( $checked ) ) {
				return false;
			}
			set_transient( $checked, 1, HOUR_IN_SECONDS );
		}

		$key   = 'key="' . $id . '"';
		$posts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_password = '' AND post_content LIKE %s AND ID <> %d LIMIT 20",
				'%' . $wpdb->esc_like( '[mv_create' ) . '%' . $wpdb->esc_like( $key ) . '%',
				(int) $except_post
			)
		);

		$found = false;
		foreach ( (array) $posts as $row ) {
			$post = get_post( (int) $row->ID );
			if ( ! $post || ! self::is_post_open_to_visitors( $post ) ) {
				continue;
			}
			if ( ! in_array( $id, Card_Placements::cards_in( $row->post_content ), true ) || Card_Placements::is_held( $post->ID, $id ) ) {
				continue;
			}
			self::associate_post_with_creation( $id, $post->ID );
			$found = true;
		}

		return $found;
	}

	/**
	 * Whether any visitor can already see a card in some post other than this one.
	 *
	 * @param int $creation_id Card ID.
	 * @param int $post_id     Post to leave out.
	 * @return bool
	 */
	public static function is_public_outside_post( $creation_id, $post_id ) {
		$creation = self::$models_v2->mv_creations->find_one( (int) $creation_id );
		if ( empty( $creation->id ) || empty( $creation->published ) ) {
			return false;
		}
		foreach ( self::card_posts( $creation ) as $post ) {
			if ( (int) $post->ID !== (int) $post_id && '' === (string) $post->post_password && self::is_post_open_to_visitors( $post ) ) {
				return true;
			}
		}

		return self::link_public_posts_showing_card( $creation, (int) $post_id );
	}

	/**
	 * The existing posts a card is recorded in.
	 *
	 * @param int $creation_id Card ID.
	 * @return int[]
	 */
	public static function posts_of_card( $creation_id ) {
		$creation = self::$models_v2->mv_creations->find_one( (int) $creation_id );

		return empty( $creation->id ) ? [] : array_map( 'intval', wp_list_pluck( self::card_posts( $creation ), 'ID' ) );
	}

	/**
	 * The card imported from an old recipe, which [mv_recipe post_id=""] names.
	 *
	 * @param int|string $original_id ID of the old recipe.
	 * @return int 0 if there is none.
	 */
	public static function card_imported_from( $original_id ) {
		$creation = self::$models_v2->mv_creations->find_one( [ 'where' => [ 'original_object_id' => $original_id ] ] );

		return empty( $creation->id ) ? 0 : (int) $creation->id;
	}

	/**
	 * The cards recorded in a post.
	 *
	 * @param int $post_id Post ID.
	 * @return int[]
	 */
	public static function cards_recorded_in_post( $post_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}mv_creations WHERE canonical_post_id = %d OR associated_posts LIKE %s OR associated_posts LIKE %s OR associated_posts LIKE %s OR associated_posts LIKE %s OR associated_posts LIKE %s",
				(int) $post_id,
				'%"' . (int) $post_id . '"%',
				// Older records hold plain numbers.
				'[' . (int) $post_id . ']',
				'[' . (int) $post_id . ',%',
				'%,' . (int) $post_id . ',%',
				'%,' . (int) $post_id . ']'
			)
		);

		return array_map( 'intval', $ids );
	}

	/**
	 * Whether a card is hidden from the current visitor by the posts it lives in.
	 *
	 * A card is public only while a visitor can open a post that shows it. It
	 * is hidden when every post it is in is a draft, private, pending, trashed
	 * or password-locked post they haven't unlocked, and also when it is in no
	 * post at all: a card nobody has placed anywhere has no public page, so
	 * there is nothing for a visitor to have reached it from. Authorized Create
	 * editors always see the card.
	 *
	 * @param object|array $creation Card row (needs id/canonical_post_id/associated_posts).
	 * @return bool
	 */
	public static function is_hidden_by_post_password( $creation ) {
		if ( self::has_post_viewable_by_visitor( $creation ) ) {
			return false;
		}

		return ! \Mediavine\Permissions::is_user_authorized();
	}

	/**
	 * A short-lived token proving the bearer was shown a card.
	 *
	 * Interactive Mode loads cards through Create Studio, which calls the public
	 * card route server-to-server without the reader's cookies. For a card hidden
	 * by post passwords, the page that showed it to an unlocked reader embeds this
	 * token; Studio passes it back and find_public() accepts it. Only this site
	 * issues and checks it, so Studio treats it as opaque.
	 *
	 * @param int      $creation_id Card ID.
	 * @param int|null $now         Current time, for tests.
	 * @return string
	 */
	public static function card_access_token( $creation_id, $now = null ) {
		$expires = ( null === $now ? time() : (int) $now ) + self::CARD_ACCESS_TTL;
		$payload = (int) $creation_id . '.' . $expires;

		return self::base64url_encode( $payload ) . '.' . self::base64url_encode( hash_hmac( 'sha256', $payload, self::card_access_key(), true ) );
	}

	/**
	 * The card access token for the current viewer, or null when they don't need
	 * one (the card is public) or mustn't get one (they haven't unlocked it).
	 *
	 * Reads the card row rather than the render's published snapshot, which
	 * doesn't track the posts a card is shown in.
	 *
	 * @param int $creation_id Card ID.
	 * @return string|null
	 */
	public static function card_access_token_for_viewer( $creation_id ) {
		$creation = self::$models_v2->mv_creations->find_one( (int) $creation_id );
		if ( empty( $creation ) || ! self::is_password_only( $creation ) || self::is_hidden_by_post_password( $creation ) ) {
			return null;
		}
		return self::card_access_token( $creation_id );
	}

	/**
	 * Whether a token from card_access_token() is genuine, unexpired, and for this card.
	 *
	 * @param mixed $token       Token from the request.
	 * @param int   $creation_id Card ID being read.
	 * @return bool
	 */
	public static function is_valid_card_access_token( $token, $creation_id ) {
		if ( ! is_string( $token ) || strlen( $token ) > 256 || ! preg_match( '/^([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)$/', $token, $parts ) ) {
			return false;
		}

		$payload   = self::base64url_decode( $parts[1] );
		$signature = self::base64url_decode( $parts[2] );
		if ( false === $payload || false === $signature ) {
			return false;
		}

		if ( ! hash_equals( hash_hmac( 'sha256', $payload, self::card_access_key(), true ), $signature ) ) {
			return false;
		}

		if ( ! preg_match( '/^(\d+)\.(\d+)$/', $payload, $claims ) ) {
			return false;
		}

		return (int) $claims[1] === (int) $creation_id && (int) $claims[2] >= time();
	}

	/**
	 * Signing key for card access tokens, derived from the site's auth salt so
	 * it never needs storing and rotates with the salts.
	 *
	 * @return string
	 */
	private static function card_access_key() {
		return hash_hmac( 'sha256', 'mv-create-card-access', wp_salt( 'auth' ) );
	}

	/**
	 * @param string $data Raw bytes.
	 * @return string URL-safe base64 without padding.
	 */
	private static function base64url_encode( $data ) {
		return rtrim( strtr( base64_encode( $data ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- token encoding.
	}

	/**
	 * @param string $data URL-safe base64.
	 * @return string|false
	 */
	private static function base64url_decode( $data ) {
		return base64_decode( strtr( $data, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- token decoding.
	}

	/**
	 * Load a card for a public (anonymous-capable) read, or null if the reader
	 * may not see it.
	 *
	 * Every public card route goes through here so they can't drift apart: the
	 * card must exist, be published (Create editors also see drafts), and not be
	 * hidden by post passwords. Card IDs are sequential, so any route that skips
	 * one of these checks can be enumerated.
	 *
	 * A valid card_access_token() for the card lifts the post-password check only.
	 *
	 * @param int    $id           Card ID.
	 * @param string $access_token Optional token from card_access_token().
	 * @return object|null Card row.
	 */
	public static function find_public( $id, $access_token = '' ) {
		$creation = self::$models_v2->mv_creations->find_one( (int) $id );
		if ( empty( $creation ) || is_wp_error( $creation ) ) {
			return null;
		}

		return self::is_publicly_visible( $creation, $access_token ) ? $creation : null;
	}

	/**
	 * The find_public() visibility rule for a card row already loaded.
	 *
	 * @param object $creation     Card row.
	 * @param string $access_token Optional token from card_access_token().
	 * @return bool
	 */
	public static function is_publicly_visible( $creation, $access_token = '' ) {
		if ( empty( $creation->published ) && ! \Mediavine\Permissions::is_user_authorized() ) {
			return false;
		}

		if ( ! self::is_hidden_by_post_password( $creation ) ) {
			return true;
		}

		// The token only ever lifts password locks, never draft/private hiding.
		return self::is_password_only( $creation ) && self::is_valid_card_access_token( $access_token, $creation->id );
	}

	/**
	 * The REST nonce a print link needs for the current viewer, or '' for none.
	 *
	 * The print view opens as a plain browser navigation, and WordPress treats a
	 * REST request with no nonce as logged out. An editor previewing a card that
	 * isn't public yet would get a 404, so their link carries a nonce. Links to
	 * cards a visitor can already open never do, which keeps nonces out of
	 * page-cached markup.
	 *
	 * @param int $creation_id Card ID.
	 * @return string
	 */
	public static function print_nonce( $creation_id ) {
		if ( ! \Mediavine\Permissions::is_user_authorized() ) {
			return '';
		}

		$creation = self::$models_v2->mv_creations->find_one( (int) $creation_id );
		if ( empty( $creation ) || is_wp_error( $creation ) ) {
			return '';
		}

		if ( ! empty( $creation->published ) && self::has_post_viewable_by_visitor( $creation ) ) {
			return '';
		}

		return wp_create_nonce( 'wp_rest' );
	}

	/**
	 * Whether a card's home post still exists. A draft or private post counts;
	 * a deleted or trashed one doesn't, nor does a reusable block, which has no
	 * page of its own.
	 *
	 * @param int|string $post_id Post ID.
	 * @return bool
	 */
	public static function is_live_home_post( $post_id ) {
		$post = (int) $post_id ? get_post( (int) $post_id ) : null;

		return $post && 'trash' !== $post->post_status && 'wp_block' !== $post->post_type;
	}

	/**
	 * Pick a home post for a card whose own was deleted: the post it was made
	 * in, else the oldest public post whose content names the card, else the
	 * oldest that shows it another way, such as through a page builder.
	 *
	 * The answer must not depend on which post is being viewed, or two posts
	 * would each claim the card.
	 *
	 * @param object $creation Card row (needs id/original_post_id/associated_posts).
	 * @param int    $post_id  Post showing the card now.
	 * @return int 0 when no post fits.
	 */
	public static function find_new_home_post( $creation, $post_id ) {
		$candidates   = self::associated_post_ids( $creation );
		$candidates[] = (int) $post_id;
		$original     = (int) $creation->original_post_id;
		sort( $candidates );
		if ( in_array( $original, $candidates, true ) ) {
			array_unshift( $candidates, $original );
		}

		$fallback = 0;
		foreach ( array_unique( $candidates ) as $candidate_id ) {
			$post = $candidate_id ? get_post( $candidate_id ) : null;
			if ( ! $post || ! self::is_post_open_to_visitors( $post ) || ! \Mediavine\Permissions::user_has_access( (int) $post->post_author ) ) {
				continue;
			}
			if (
				preg_match( '/\[mv_create[^\]]+key="' . (int) $creation->id . '"/', $post->post_content ) ||
				false !== strpos( $post->post_content, '<!-- wp:block ' )
			) {
				return $candidate_id;
			}
			$fallback = $fallback ?: $candidate_id;
		}

		return $fallback;
	}

	/**
	 * @param object $creation Card row (needs associated_posts).
	 * @return int[]
	 */
	private static function associated_post_ids( $creation ) {
		$associated = json_decode( $creation->associated_posts ?: '[]', true );

		return array_map( 'intval', is_array( $associated ) ? $associated : [] );
	}

	/**
	 * The home post to show a published card with. Nothing is saved: publishing
	 * the card again could publish edits the publisher hasn't.
	 *
	 * @param int    $published_home Home post in the published copy.
	 * @param object $creation       Card row.
	 * @param int    $post_id        Post showing the card now.
	 * @return int
	 */
	protected static function current_home_post( $published_home, $creation, $post_id ) {
		$row_home = (int) $creation->canonical_post_id;
		if ( $published_home === $row_home && $published_home === $post_id ) {
			return $published_home;
		}

		$row_post   = $row_home ? get_post( $row_home ) : null;
		$row_usable = $row_post && self::is_post_open_to_visitors( $row_post );

		if ( self::is_live_home_post( $published_home ) ) {
			// A different home in the row may be an unpublished choice, so it
			// only counts once the published home stopped showing the card.
			$associated = self::associated_post_ids( $creation );
			$moved      = $row_usable && in_array( $row_home, $associated, true ) && ! in_array( $published_home, $associated, true );

			return $moved ? $row_home : $published_home;
		}

		if ( $row_usable ) {
			return $row_home;
		}

		// A card that never had a home gets one when its post is saved.
		$new_home = $published_home || $row_home ? self::find_new_home_post( $creation, $post_id ) : 0;

		return $new_home ?: $published_home;
	}

	/**
	 * Point a card's published data at its current home post.
	 *
	 * @param array  $published Published card data.
	 * @param object $creation  Card row (needs id/canonical_post_id/original_post_id/associated_posts).
	 * @param int    $post_id   Post showing the card now.
	 * @return array
	 */
	public static function use_current_home_post( $published, $creation, $post_id ) {
		$old_home = (int) ( $published['canonical_post_id'] ?? 0 );
		$home     = self::current_home_post( $old_home, $creation, (int) $post_id );

		return $home === $old_home ? $published : self::set_home_post( $published, $home );
	}

	/**
	 * Set the home post in a card's published data, and its address in the
	 * schema. Everything else stays as published.
	 *
	 * @param array $published Published card data.
	 * @param int   $home      Home post ID.
	 * @return array
	 */
	private static function set_home_post( $published, $home ) {
		$published['canonical_post_id'] = (string) $home;

		$json_ld = is_string( $published['json_ld'] ?? null ) ? json_decode( $published['json_ld'], true ) : null;
		if ( ! is_array( $json_ld ) ) {
			return $published;
		}

		$old_url = isset( $json_ld['url'] ) && is_string( $json_ld['url'] ) ? $json_ld['url'] : '';
		$new_url = get_permalink( $home );

		// Each step's address ends in its own anchor, whatever post it named.
		$step_anchor = '/#mv_create_' . (int) ( $published['id'] ?? 0 ) . '_\d+$/';
		array_walk_recursive(
			$json_ld,
			function ( &$value ) use ( $old_url, $new_url, $step_anchor ) {
				if ( ! is_string( $value ) ) {
					return;
				}
				if ( preg_match( $step_anchor, $value, $anchor ) ) {
					$value = $new_url . $anchor[0];
				} elseif ( '' !== $old_url && ( $value === $old_url || 0 === strpos( $value, $old_url . '#' ) ) ) {
					$value = $new_url . substr( $value, strlen( $old_url ) );
				}
			}
		);
		$json_ld['url']       = $new_url;
		$published['json_ld'] = wp_json_encode( $json_ld );

		// A list's text items need the post's address to be in the schema at all.
		if ( 'list' === ( $published['type'] ?? '' ) ) {
			$published['json_ld'] = JSON_LD_Runtime::get_instance()->build_list_json_ld_schema( [ $published ], $home ) ?: $published['json_ld'];
		}

		return $published;
	}

	/**
	 * Function to add a post to a creation's associated_posts
	 *
	 * @param int $creation_id  the id of the creation we want updated with a new associated_post
	 * @param int $post_id      the id of the post we want added
	 * @param bool $repair_home  whether to replace a deleted home post; only when a post is saved, never on a view
	 */
	public static function associate_post_with_creation( $creation_id, $post_id, $repair_home = false ) {
		if ( Card_Placements::is_held( $post_id, $creation_id ) ) {
			return;
		}

		// It's now safe to set terms again
		$creation = self::$models_v2->mv_creations->find_one($creation_id);

		if ( ! $creation ) {
			return;
		}

		$update = [ 'id' => $creation->id ];

		// Naming a card in a post doesn't make that post the card's home. A
		// signed-in user without Create access (a Contributor or Author) can
		// name any card id in their own post, so they may add the post to the
		// card's list but never claim the canonical/original post. Cron, CLI
		// and imports (nobody signed in) keep their behaviour.
		$can_claim = ! is_user_logged_in() || \Mediavine\Permissions::is_user_authorized();

		// Update post ids IF they don't exist
		$republish                   = false;
		$preserve_original_object_id = false;
		if ( $can_claim && ( ! $creation->original_post_id || 0 === $creation->original_post_id ) ) {
			$update['original_post_id']  = $post_id;
			$update['canonical_post_id'] = $post_id;

			$republish                   = true;
			$preserve_original_object_id = true;
		}

		// There may be cases where the canonical was removed, but not the original
		if ( $can_claim && ( ! $creation->canonical_post_id || 0 === $creation->canonical_post_id ) ) {
			$update['canonical_post_id'] = $post_id;

			$republish = true;
		} elseif ( $repair_home && $can_claim && empty( $update['canonical_post_id'] ) && ! self::is_live_home_post( $creation->canonical_post_id ) ) {
			// The home post was deleted. No republish: that could publish edits
			// the publisher hasn't, and the page works out the new home itself.
			$update['canonical_post_id'] = self::find_new_home_post( $creation, $post_id ) ?: $post_id;
		}

		// The published card has to learn its new home post. Publishing it again
		// would also publish edits the publisher hasn't, so change only that.
		if ( $republish ) {
			$published = json_decode( $creation->published ?: '', true );
			if ( empty( $published ) || ! is_array( $published ) ) {
				Publish::update_publish_queue([ $creation->id ]);
			} else {
				$published           = self::set_home_post( $published, (int) $update['canonical_post_id'] );
				$update['published'] = wp_json_encode( $published );
				if ( ! empty( $published['json_ld'] ) ) {
					$update['json_ld'] = $published['json_ld'];
				}
			}
		}

		$associated = [];
		if ( $creation->associated_posts ) {
			$associated = json_decode($creation->associated_posts ?: '[]');
		}
		$associated[]               = (string) $post_id;
		$update['associated_posts'] = wp_json_encode(array_values(array_unique($associated)));

		// If changes to associated posts or we had to republish because we changed the canonical
		if ( $creation->associated_posts !== $update['associated_posts'] || ! empty( $update['canonical_post_id'] ) ) {
			$do_update = function() use ( $update ) {
				self::$models_v2->mv_creations->update_without_modified_date(
					$update
				);
			};
			if ( $preserve_original_object_id ) {
				with_filter( 'mv_create_dbi_update_remove_original_object_id', '__return_false', $do_update );
			} else {
				$do_update();
			}
		}
	}

	/**
	 * Take one card off the record of a post.
	 *
	 * @param int $creation_id Card ID.
	 * @param int $post_id     Post ID.
	 */
	public static function unassociate_post_with_creation( $creation_id, $post_id ) {
		$creation = self::$models_v2->mv_creations->find_one( (int) $creation_id );
		if ( empty( $creation->id ) ) {
			return;
		}
		$left   = array_values( array_diff( self::associated_post_ids( $creation ), [ (int) $post_id ] ) );
		$update = [
			'id'               => $creation->id,
			'associated_posts' => $left ? wp_json_encode( array_map( 'strval', $left ) ) : 'NULL',
		];
		if ( (int) $creation->canonical_post_id === (int) $post_id ) {
			$homes                       = array_filter( $left, [ __CLASS__, 'is_live_home_post' ] );
			$update['canonical_post_id'] = $homes ? reset( $homes ) : 'NULL';
		}
		self::$models_v2->mv_creations->update_without_modified_date( $update );
	}

	/**
	 * Function to remove a post from any creations associated_posts
	 *
	 * @param int $post_id  the id of the post we want removed
	 */
	public static function unassociate_post_with_creations( $post_id ) {
		// get creations with associated_posts LIKE '%"{$post_id}"%'
		$creations = self::$models_v2->mv_creations->find(
			[
				'where' => [
					'associated_posts' => "\"{$post_id}\"",
				],
			]
		);

		if ( ! $creations ) {
			return;
		}
		foreach ( $creations as $creation ) {
			$associated = $creation->associated_posts ? json_decode($creation->associated_posts ?: '[]') : [];

			if ( count($associated) === 1 ) {
				self::$models_v2->mv_creations->update_without_modified_date(
					[
						'id'                => $creation->id,
						'associated_posts'  => 'NULL',
						'canonical_post_id' => 'NULL',
					]
				);
				continue;
			}

			$new_associated = array_filter(
				$associated,
				function ( $associated_post_id ) use ( $post_id ) {
					return (int) $associated_post_id !== (int) $post_id;
				}
			);
			$new_associated = array_values($new_associated);

			$new_associated = wp_json_encode($new_associated);
			self::$models_v2->mv_creations->upsert_without_modified_date(
				[
					'associated_posts' => $new_associated,
				],
				[
					'id' => $creation->id,
				]
			);
		}
	}

	/**
	 * Updating a published post also publishes its cards' autosaved edits, for
	 * cards used in no other post. Queued here, published by publish_queued_with_post().
	 *
	 * Only for someone with Create access saving the post itself: not an import,
	 * WordPress's autosaves and previews (revisions), or a scheduled post going out.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post as saved.
	 * @param \WP_Post $before  Post before the save.
	 */
	public function publish_cards_with_post( $post_id, $post, $before ) {
		if (
			'publish' !== $post->post_status || 'trash' === $before->post_status ||
			( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_doing_cron() ||
			Card_Placements::is_importing() || ! \Mediavine\Permissions::is_user_authorized()
		) {
			return;
		}

		// Recorded, but the content never showed it: a page builder or pattern.
		$elsewhere = array_diff( self::cards_recorded_in_post( $post_id ), Card_Placements::cards_in( $before->post_content ) );
		$cards     = array_filter(
			array_unique( array_merge( Card_Placements::cards_in( $post->post_content ), $elsewhere ) ),
			function ( $card_id ) use ( $post_id ) {
				$card = self::$models_v2->mv_creations->find_one( $card_id );
				return is_object( $card ) && ! array_diff( self::associated_post_ids( $card ), [ (int) $post_id ] );
			}
		);
		if ( $cards ) {
			Publish::update_publish_queue( $cards );
			$this->publish_with_post[ (int) $post_id ] = $cards;
		}
	}

	/**
	 * Publish the cards publish_cards_with_post() queued, before anyone can edit them again.
	 *
	 * Left in the queue, a card would go live at its next view with whatever an
	 * open editor had autosaved by then. Only when a request runs out of time
	 * (long roundups, bulk edits) do the rest stay queued for that view.
	 *
	 * @param int $post_id Post ID.
	 */
	public function publish_queued_with_post( $post_id ) {
		$cards = $this->publish_with_post[ (int) $post_id ] ?? [];
		unset( $this->publish_with_post[ (int) $post_id ] );
		if ( ! $cards ) {
			return;
		}

		foreach ( $cards as $card_id ) {
			if ( self::$publish_with_post_seconds >= self::PUBLISH_WITH_POST_LIMIT ) {
				break;
			}
			$started = microtime( true );
			$card    = self::$models_v2->mv_creations->find_one( $card_id );
			if ( is_object( $card ) ) {
				Publish::update_publish_queue( [ $card_id ] ); // A visit may have claimed it since the post was stored.
				Publish::maybe_republish( $card );
			}
			self::$publish_with_post_seconds += microtime( true ) - $started;
		}

		// Caches were cleared when the post was stored. A visit since then cached the old card.
		\Mediavine\Cache_Manager::clear_by_id( (int) $post_id );
		clean_post_cache( (int) $post_id ); // Some hosts clear their page cache on this.
	}

	/**
	 * Function to handle a Creation's associated post being saved, untrashed, or scheduled
	 *
	 * @param int                $post_id  id of the post we are saving
	 * @param WP_Post|array|null $post     data we want to save to the post
	 */
	public function handle_save_post( $post_id, $post = null ) {
		if ( ! $post ) {
			$post = get_post($post_id);
		}

		// Sanity check
		$allowed_statuses = [
			'publish',
			'future',
			'draft',
			'pending',
			'private',
		];
		if ( $post && ! in_array($post->post_status, $allowed_statuses, true) ) {
			return;
		}
		// Get content but DON'T apply filter with get_content(), since we want raw shortcodes
		$content = $post->post_content;

		self::unassociate_post_with_creations($post_id);

		// Get all shortcodes
		$matches = [ 1 => array_map( 'strval', Card_Placements::cards_in( $content ) ) ];

		// Make sure we have matches, including digit
		if ( ! empty($matches[1]) ) {
			foreach ( $matches[1] as $creation_id ) {
				self::associate_post_with_creation($creation_id, $post_id, true);
			}
		}

		// A post can't be home to a card it holds
		$matches[1] = array_filter(
			$matches[1],
			function ( $creation_id ) use ( $post_id ) {
				return ! Card_Placements::is_held( $post_id, $creation_id );
			}
		);

		// Adjust any associated canonical posts that shouldn't have associations
		$this->maybe_adjust_canonical_posts($post_id, $matches[1]);
	}

	/**
	 * Function to update the canonical post of a creation if it needs to be updated
	 *
	 * @param int        $post_id        the id of the post with creations
	 * @param array|null $cards_on_page  the creations on the post
	 */
	public function maybe_adjust_canonical_posts( $post_id, $cards_on_page = null ) {
		if ( is_null($cards_on_page) ) {
			$post = get_post($post_id);

			// Get content but DON'T apply filter with get_content(), since we want raw shortcodes
			$content = $post->post_content;

			// Get all shortcodes
			preg_match_all('/\[mv_create[^]]+key=\"(\d+)\"/', $content, $matches);

			$cards_on_page = $matches[1];
		}

		// Get all matching canonical id cards
		$creations = self::$models_v2->mv_creations->find(
			[
				'select' => [
					'id',
					'original_post_id',
					'canonical_post_id',
					'associated_posts',
				],
				'where'  => [
					'canonical_post_id' => $post_id,
				],
			]
		);

		if ( ! empty($creations) ) {
			foreach ( $creations as $creation ) {
				if ( ! in_array( (string) $creation->id, $cards_on_page, true) ) {
					// Prep associated_posts
					$associated_posts = json_decode($creation->associated_posts ?: '[]');

					// Default to null
					$creation->canonical_post_id = 'NULL';

					// Use first associated post if found
					if ( ! empty($associated_posts[0]) ) {
						$creation->canonical_post_id = $associated_posts[0];
					}

					// Use original post ID if available and in associated posts
					if (
						! empty($creation->original_post_id) &&
						is_array($associated_posts) &&
						in_array($creation->original_post_id, $associated_posts, true)
					) {
						$creation->canonical_post_id = $creation->original_post_id;
					}

					// A reusable block can't be a home; the page using it still is
					if ( 'wp_block' === get_post_type( (int) $creation->canonical_post_id ) ) {
						continue;
					}

					// Update canonical post id
					self::$models_v2->mv_creations->update_without_modified_date(
						[
							'id'                => $creation->id,
							'canonical_post_id' => $creation->canonical_post_id,
						]
					);
				}
			}
		}
	}

	/**
	 * Function that calls maybe_adjust_canonical_posts function
	 *
	 * @param int $post_id  the id of the post with creations
	 */
	public function adjust_canonical_posts( $post_id ) {
		$this->maybe_adjust_canonical_posts($post_id, []);
	}

	/**
	 * Action to update the rating of a creation
	 *
	 * @param float  $avg_rating    the average rating of the creation after a new review
	 * @param object $review        the new review data
	 * @param int    $rating_count  the number of ratings the creation has after a new review
	 *
	 * @return object|false The updated creation
	 */
	public function update_creation_rating( $avg_rating, $review, $rating_count ) {
		// Return if no creation ID
		if ( empty($review->creation) ) {
			return false;
		}

		$creation = self::$models_v2->mv_creations->find_one($review->creation);

		if ( empty($creation->published) ) {
			return false;
		}

		$creation = json_decode($creation->published ?: '{}');

		// Round to nearest decimal before storing in database
		$rating_value = round($avg_rating, 1);
		$rating_count = intval($rating_count);

		$creation->rating       = $rating_value;
		$creation->rating_count = $rating_count;
		$creation->modified     = time();

		if ( ! empty($creation->json_ld) ) {
			$json_ld = json_decode($creation->json_ld ?: '{}');

			// Google rejects a zero rating/reviewCount, so drop the block once
			// the last review is deleted, matching what a fresh publish builds.
			// It also rejects ratings on an ItemList, so lists never get one
			if ( $rating_count < 1 || $rating_value <= 0 || 'list' === ( $creation->type ?? '' ) ) {
				unset($json_ld->aggregateRating);
			} else {
				$json_ld->aggregateRating = [
					'@type'       => 'AggregateRating',
					// Add $rating_value as string because json_encode
					// uses the floated number, which isn't rounded
					'ratingValue' => strval($rating_value),
					'reviewCount' => $rating_count,
				];
			}

			$creation->json_ld = wp_json_encode($json_ld);
		}

		$updated_creation = [
			'id'           => $creation->id,
			'rating'       => $rating_value,
			'rating_count' => $rating_count,
			'published'    => wp_json_encode($creation),
		];

		if ( ! empty($creation->json_ld) ) {
			$updated_creation['json_ld'] = $creation->json_ld;
		}

		$updated = self::$models_v2->mv_creations->update_without_modified_date(
			$updated_creation
		);

		return $updated;
	}

	/**
	 * Register routes with WordPress.
	 */
	function routes() {
		 $namespace = $this->api_root . '/' . $this->api_version;

		// `/print/(?P<id>\d+)` used to be registered here against a callback this
		// class does not define, so it could only ever fatal. Nothing links to
		// it (the print button points at `/creations/{id}/print`), so it is gone
		// rather than repaired: one public print route is enough surface.

		register_rest_route(
			$namespace,
			'/render',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'render_view' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'allow_public' ],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/creations',
			[
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => function ( \WP_REST_Request $request ) {
						return API_Services::middleware(
							[
								[ $this->api, 'valid_creation' ],
								[ $this->api, 'create' ],
							],
							$request
						);
					},
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => function ( \WP_REST_Request $request ) {
						return API_Services::middleware(
							[
								[ self::$api_services, 'process_pagination' ],
								[ $this->api, 'find' ],
							],
							$request
						);
					},
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/creations/authors',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => function ( \WP_REST_Request $request ) {
						return API_Services::middleware(
							[
								[ $this->api, 'get_authors' ],
							],
							$request
						);
					},
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/creations/(?P<id>\d+)',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => function ( \WP_REST_Request $request ) {
						return API_Services::middleware(
							[
								[ $this->api, 'find_one' ],
								[ $this->api, 'get_pagination_links' ],
							],
							$request
						);
					},
					'permission_callback' => [ \Mediavine\Permissions::class, 'allow_public' ],
					'args'                => CreationsArgs\validate_id(),
				],
				[
					'methods'             => \WP_REST_Server::DELETABLE,
					'callback'            => function ( \WP_REST_Request $request ) {
						return API_Services::middleware(
							[
								[ $this->api, 'destroy' ],
							],
							$request
						);
					},
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
					'args'                => CreationsArgs\validate_id(),
				],
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => function ( \WP_REST_Request $request ) {
						return API_Services::middleware(
							[
								[ $this->api, 'find_one' ],
								[ $this->api, 'update' ],
								[ $this->api, 'get_pagination_links' ],
							],
							$request
						);
					},
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
					'args'                => CreationsArgs\validate_id(),
				],
				'schema' => function () {
					return API_Services::build_schema('creations/<id>', CreationsSchema\get_single());
				},
			]
		);

		register_rest_route(
			$namespace,
			'/creations/object/(?P<id>\d+)',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => function ( \WP_REST_Request $request ) {
						return API_Services::middleware(
							[
								[ $this->api, 'find_one_by_original_object_id' ],
							],
							$request
						);
					},
					'args'                => CreationsArgs\validate_id(),
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/creations/(?P<id>\d+)/published',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => function ( \WP_REST_Request $request ) {
						return API_Services::middleware(
							[
								[ $this->api, 'find_published' ],
							],
							$request
						);
					},
					'args'                => CreationsArgs\validate_id(),
					'permission_callback' => [ \Mediavine\Permissions::class, 'allow_public' ],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/creations/(?P<id>\d+)/json_ld',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => function ( \WP_REST_Request $request ) {
						return API_Services::middleware(
							[
								[ $this->api, 'find_json_ld' ],
							],
							$request
						);
					},
					'args'                => CreationsArgs\validate_id(),
					'permission_callback' => [ \Mediavine\Permissions::class, 'allow_public' ],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/creations/(?P<id>\d+)/publish',
			[
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => function ( \WP_REST_Request $request ) {
						return API_Services::middleware(
							[
								'Mediavine\Create\Publish::publish',
							],
							$request
						);
					},
					'args'                => CreationsArgs\validate_id(),
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/creations/(?P<id>\d+)/print',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => function ( \WP_REST_Request $request ) {
						return API_Services::middleware(
							[ [ $this->creations_views, 'print_view' ] ],
							$request
						);
					},
					'args'                => CreationsArgs\validate_id(),
					'permission_callback' => [ \Mediavine\Permissions::class, 'allow_public' ],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/creations/(?P<id>\d+)/duplicate',
			[
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => function ( \WP_REST_Request $request ) {
						return API_Services::middleware(
							[ [ $this->api, 'duplicate_create_card' ] ],
							$request
						);
					},
					'args'                => CreationsArgs\validate_id(),
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

		/**
		 * Public HTML JSON-LD endpoint for crawlers and tooling.
		 *
		 * Uses `Permissions::allow_public` because it only exposes schema already
		 * published on the front-end card: it serves the stored `json_ld` column
		 * and nothing else. Unpublished or never-published cards return 404 — we
		 * never regenerate schema on an anonymous request (CRE-206), both to
		 * avoid leaking draft recipe data and to keep anonymous hits from
		 * amplifying image/schema work.
		 */
		register_rest_route(
			$namespace,
			'/creations/(?P<id>\d+)/jsonld',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => function ( \WP_REST_Request $request ) {
						$creation = self::find_public( (int) $request['id'] );

						// CRE-206: Only published cards expose JSON-LD, and only
						// the schema stored at publish time. Never regenerate for
						// unpublished/never-published drafts.
						$safe_json_ld = is_object( $creation ) ? JSON_LD_Runtime::safe_json_for_script( $creation->json_ld ?? '' ) : null;
						if ( ! is_object( $creation ) || empty( $creation->published ) || null === $safe_json_ld ) {
							status_header( 404 );
							exit;
						}

						header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );

						$allowed_html = [ 'script' => [ 'type' => [] ] ];
						print wp_kses( '<script type="application/ld+json">' . $safe_json_ld . '</script>', $allowed_html );

						exit;
					},
					'args'                => CreationsArgs\validate_id(),
					'permission_callback' => [ \Mediavine\Permissions::class, 'allow_public' ],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/creations/republish',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => function ( \WP_REST_Request $request ) {
						return API_Services::middleware(
							[
								'Mediavine\Create\Publish::republish_creations',
							],
							$request
						);
					},
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/creations/(?P<id>\d+)/restore',
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => function ( \WP_REST_Request $request ) {
						return API_Services::middleware(
							[
								'Mediavine\Create\Restore::from_published',
								[ $this->api, 'find_one' ],
							],
							$request
						);
					},
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);
	}
}
