<?php

namespace Mediavine\Create;

use Mediavine\Create\Importers\MV_Recipe_Importer;
use Mediavine\Settings;

if ( ! class_exists( 'Mediavine\Create\Plugin' ) ) {
	return;
}

class JSON_LD_Runtime extends Plugin {

	public $json_ld_types;
	public static $instance = null;

	/** Schema.org type each card type prints. */
	const SCHEMA_TYPES = [
		'recipe' => 'Recipe',
		'diy'    => 'HowTo',
		'list'   => 'ItemList',
	];

	/**
	 * Whether the wp_head output ran for this page.
	 *
	 * @var bool
	 */
	private static $head_ran = false;

	/**
	 * Schema of cards a block theme rendered before the head, by card type.
	 *
	 * @var array
	 */
	private static $pending = [];

	/**
	 * First card of each type in renders that never reach the page.
	 *
	 * @var array
	 */
	private static $hidden = [];

	/**
	 * Card types whose schema this page already has. Keyed by the card's own
	 * type, since a shortcode can name a different one.
	 *
	 * @var array
	 */
	private static $printed = [];

	/**
	 * Cards this request drew, which asked for their own schema.
	 *
	 * @var array
	 */
	private static $drawn = [];

	/**
	 * Schema types an SEO plugin already put in its own output.
	 *
	 * @var array
	 */
	private static $seo_types = [];

	/**
	 * Singleton factory.
	 *
	 * @return JSON_LD|null
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->init();
		}
		return self::$instance;
	}

	/**
	 * Singleton __construct equivalent.
	 *
	 * @return void
	 */
	public function init() {
		$this->json_ld_types = JSON_LD_Types::get_instance();

		add_action( 'wp_head', [ $this, 'output_json_ld' ] );
		add_action( 'wp_head', [ __CLASS__, 'print_pending' ], PHP_INT_MAX );
		add_filter( 'the_content', [ __CLASS__, 'add_for_stored_cards' ], PHP_INT_MAX );

		foreach ( [ 'wpseo_schema_graph', 'rank_math/json_ld', 'aioseo_schema_output' ] as $seo_filter ) {
			add_filter( $seo_filter, [ __CLASS__, 'note_seo_schema' ], PHP_INT_MAX );
		}
	}

	/**
	 * Forget what this request printed.
	 */
	public static function reset_request_state() {
		self::$head_ran  = false;
		self::$pending   = [];
		self::$hidden    = [];
		self::$printed   = [];
		self::$drawn     = [];
		self::$seo_types = [];
	}

	/**
	 * Remember which schema types an SEO plugin outputs. Never changes its data.
	 *
	 * @param mixed $graph Schema pieces.
	 * @return mixed
	 */
	public static function note_seo_schema( $graph ) {
		if ( is_array( $graph ) ) {
			foreach ( $graph as $piece ) {
				if ( is_array( $piece ) && ! empty( $piece['@type'] ) ) {
					self::$seo_types = array_merge( self::$seo_types, array_values( (array) $piece['@type'] ) );
				}
			}
		}
		return $graph;
	}

	/**
	 * Whether the post is the one this page is about.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function is_page_post( $post_id ) {
		return is_singular() && (int) get_queried_object_id() === (int) $post_id;
	}

	/**
	 * Whether a card belongs to another post, shown on the page of a post that
	 * has a card of its own.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_beside_page_card( $post_id ) {
		if ( ! is_singular() || self::is_page_post( $post_id ) ) {
			return false;
		}

		$post = get_queried_object();

		return $post instanceof \WP_Post && preg_match( '/\[mv_(create|recipe)\s/', $post->post_content );
	}

	/**
	 * Whether a card is rendering for something other than the page itself: an
	 * SEO plugin building a description in the head, or an excerpt.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_hidden_render( $post_id ) {
		return self::is_page_post( $post_id ) && ( \doing_action( 'wp_head' ) || \doing_filter( 'get_the_excerpt' ) );
	}

	/**
	 * Whether a hidden render's card keeps its schema, in case a plugin saves
	 * the result and shows it as the page's content. One card per type does.
	 *
	 * @param array  $creation Published creation card data
	 * @param string $type     Card type
	 * @return bool
	 */
	public static function is_main_hidden_card( $creation, $type ) {
		if ( \doing_filter( 'get_the_excerpt' ) ) {
			return false;
		}
		if ( ! isset( self::$hidden[ $type ] ) ) {
			self::$hidden[ $type ] = $creation['id'];
		}

		return self::$hidden[ $type ] === $creation['id'];
	}

	/**
	 * Print a rendered card's schema beside it.
	 *
	 * With schema in the head, this only covers cards the head could not find,
	 * such as one placed by a page builder or inside another shortcode.
	 *
	 * @param array $creation Published creation card data
	 * @param int   $post_id  ID of the current post
	 */
	public static function print_for_card( $creation, $post_id ) {
		$type = $creation['type'];

		if ( ! Settings::get_setting( 'mv_create_schema_in_head', true ) ) {
			// Schema a hidden render used to swallow steps aside for an SEO plugin's.
			if ( ! isset( self::$hidden[ $type ] ) || self::is_hidden_render( $post_id ) || ! self::seo_plugin_has( $type ) ) {
				self::print_tag( $creation, $post_id, false );
			}
			return;
		}

		if ( ! isset( self::SCHEMA_TYPES[ $type ] ) || ! self::is_page_post( $post_id ) || isset( self::$printed[ $type ] ) || self::is_hidden_render( $post_id ) ) {
			return;
		}

		// Block themes render the content first. Wait to see what the head finds.
		if ( ! did_action( 'wp_head' ) ) {
			// The first card of a type is the page's main one.
			if ( ! isset( self::$pending[ $type ] ) ) {
				self::$pending[ $type ] = [
					'creation' => $creation,
					'post_id'  => $post_id,
				];
			}
			return;
		}

		if ( self::$head_ran && ! self::seo_plugin_has( $type ) ) {
			self::print_tag( $creation, $post_id, true );
		}
	}

	/**
	 * @param int $card_id Card being drawn.
	 */
	public static function note_drawn( $card_id ) {
		self::$drawn[ (int) $card_id ] = true;
	}

	/**
	 * Add schema for cards shown from a copy of the page that a page builder
	 * saved after drawing it once, since nothing draws those cards again.
	 *
	 * @param string $content Post content, as shown.
	 * @return string
	 */
	public static function add_for_stored_cards( $content ) {
		// Schema that isn't in the head was stored beside its card.
		if ( ! is_string( $content ) || false === strpos( $content, 'id="mv-creation-' ) || ! Settings::get_setting( 'mv_create_schema_in_head', true ) ) {
			return $content;
		}

		$post_id = get_current_post_id();
		if ( ! self::is_page_post( $post_id ) || self::is_hidden_render( $post_id ) || post_password_required( $post_id ) ) {
			return $content;
		}

		preg_match_all( '/<section\s[^>]*?id="mv-creation-(\d+)"/', $content, $matches );
		$stored = array_values(
			array_filter(
				array_unique( array_map( 'intval', $matches[1] ) ),
				static function ( $card_id ) use ( $post_id ) {
					return ! isset( self::$drawn[ $card_id ] ) && Creations_Views::can_show_card_in_post( $card_id, $post_id );
				}
			)
		);

		$published = self::get_instance()->get_multiple_cards_published_data( $stored );
		foreach ( $stored as $card_id ) {
			$creation = json_decode( isset( $published[ $card_id ] ) ? (string) $published[ $card_id ] : '', true );
			// A classic theme's schema is stored beside its card.
			if ( empty( $creation['type'] ) || false !== strpos( $content, 'mv-create-json-ld-' . $creation['type'] . '"' ) ) {
				continue;
			}
			ob_start();
			Creations_Views_Hooks::mv_create_schema( [ 'creation' => $creation ] );
			$content .= ob_get_clean();
		}

		return $content;
	}

	/**
	 * At the end of the head, print schema for rendered cards it didn't find.
	 */
	public static function print_pending() {
		$pending       = self::$pending;
		self::$pending = [];
		foreach ( $pending as $type => $card ) {
			if ( self::$head_ran && ! isset( self::$printed[ $type ] ) && ! self::seo_plugin_has( $type ) && ! post_password_required( $card['post_id'] ) ) {
				self::print_tag( $card['creation'], $card['post_id'], true );
			}
		}
	}

	/**
	 * Whether an SEO plugin already printed this card type's schema.
	 *
	 * @param string $type Card type.
	 * @return bool
	 */
	private static function seo_plugin_has( $type ) {
		return isset( self::SCHEMA_TYPES[ $type ] ) && in_array( self::SCHEMA_TYPES[ $type ], self::$seo_types, true );
	}

	/**
	 * @param array $creation Published creation card data
	 * @param int   $post_id  ID of the current post
	 * @param bool  $in_head  Whether the site prints schema in the head
	 */
	private static function print_tag( $creation, $post_id, $in_head ) {
		$json_ld = self::strip_invalid_aggregate_rating( $creation['json_ld'] );

		self::$printed[ $creation['type'] ] = true;

		if ( $in_head ) {
			$creations = [ $creation['id'] => wp_json_encode( $creation ) ];
			$tag       = self::get_instance()->build_json_ld_schema_script_tag( $json_ld, $creation['type'], $creations, $post_id );
		} else {
			$json_ld = self::safe_json_for_script( $json_ld );
			$tag     = null === $json_ld ? '' : '<script type="application/ld+json">' . $json_ld . '</script>';
		}

		echo wp_kses(
			$tag,
			[
				'script' => [
					'class' => true,
					'type'  => true,
				],
			]
		);
	}

	/**
	 * Finds all Create cards within content string.
	 *
	 * @param string $content Content to check for Create shortcodes
	 * @return array List of creation IDs on page
	 */
	public function find_create_cards( $content ) {
		$card_ids = [];
		$added    = [];

		// Does the Create shortcode exist on the page?
		if ( ! has_shortcode( $content, 'mv_create' ) && ! has_shortcode( $content, 'mv_recipe' ) ) {
			return $card_ids;
		}

		// Find full shortcode so we can pull ids
		$pattern = get_shortcode_regex();
		if (
			preg_match_all( '/' . $pattern . '/s', $content, $matches ) &&
			array_key_exists( 2, $matches ) &&
			(
				in_array( 'mv_create', $matches[2], true ) ||
				in_array( 'mv_recipe', $matches[2], true )
			)
		) {
			list( $full_shortcodes, $empty, $handles ) = $matches;

			foreach ( $handles as $i => $handle ) {
				// Check for Create shortcode
				if ( 'mv_create' === $handle || 'mv_recipe' === $handle ) {
					// Reset each iteration so a key-less shortcode cannot inherit
					// the previous card's ID.
					$create_id      = null;
					$shortcode_atts = shortcode_parse_atts( $full_shortcodes[ $i ] );

					// Pull key from shortcode with key
					if ( ! empty( $shortcode_atts['key'] ) ) {
						$create_id = $shortcode_atts['key'];
					}

					// Parsing the whole shortcode loses its last attribute, because of
					// the closing bracket. Read the attributes alone, as the card does.
					if ( empty( $create_id ) ) {
						// [[mv_create]] shows the shortcode as text
						if ( '[' === $matches[1][ $i ] ) {
							continue;
						}
						$atts      = (array) shortcode_parse_atts( $matches[3][ $i ] );
						$create_id = empty( $atts['key'] ) ? null : $atts['key'];
						if ( 'mv_recipe' === $handle ) {
							$create_id = empty( $atts['post_id'] ) ? null : $this->find_legacy_card_id( $atts['post_id'] );
						}
						if ( ! empty( $create_id ) ) {
							$added[] = $create_id;
						}
						continue;
					}

					$card_ids[] = $create_id;
				}
			}
		}

		// Last, so a post with several cards keeps the main card it had.
		return array_merge( $card_ids, $added );
	}

	/**
	 * The card imported from an old recipe, which [mv_recipe post_id=""] names.
	 *
	 * @param int|string $original_id ID of the old recipe
	 * @return int|null
	 */
	private function find_legacy_card_id( $original_id ) {
		$creation = self::$models_v2->mv_creations->find_one( [ 'where' => [ 'original_object_id' => $original_id ] ] );

		return empty( $creation->id ) ? null : (int) $creation->id;
	}

	/**
	 * Gets the published data for multiple cards based on creation ids.
	 *
	 * @param array $card_ids IDs of creations to pull published data
	 * @return array List of published data in an `id` => `published_data` format
	 */
	public function get_multiple_cards_published_data( $card_ids ) {
		// Return early if for some reason we don't have a good array
		if ( empty( $card_ids ) || ! is_array( $card_ids ) ) {
			return [];
		}

		global $wpdb;

		$creations_table = self::$models_v2->mv_creations->table_name;
		$where_statement = '';
		$prepared_values = [];

		// Build the where statement
		foreach ( $card_ids as $card_id ) {
			$where_statement  .= 'id = %d OR ';
			$prepared_values[] = $card_id;
		}
		$where_statement = rtrim( $where_statement, ' OR ' );

		// We have to pass this query as a prepared statement because because our DBI currently
		// cannot support WHERE statements that use OR and have the same key, in this case `id`.

		// We are limiting this to 300, which is crazy high, but this is in case someone adds
		// 100 lists on a page because they put each item into its own list, plus some change.
		// Placeholders are located within $where_statement.
		$creations = self::$models_v2->mv_creations->find([
			'sql'    => "SELECT id, published, canonical_post_id, original_post_id, associated_posts FROM $creations_table WHERE $where_statement LIMIT 300",
			'params' => $prepared_values,
		]);

		// Key the creations with their ID number so we pull published data by an id
		$keyed_creations = [];
		foreach ( (array) $creations as $creation ) {
			$published = json_decode( $creation->published ?: '', true );
			$current   = is_array( $published ) ? Creations::use_current_home_post( $published, $creation, get_current_post_id() ) : $published;

			$keyed_creations[ $creation->id ] = $current === $published ? $creation->published : wp_json_encode( $current );
		}

		return $keyed_creations;
	}

	/**
	 * Checks if schema is disabled for a creation.
	 *
	 * @param array $creation Published creation card data
	 * @return boolean
	 */
	public function is_json_ld_schema_disabled( $creation ) {
		// Check isset so old cards still display schema,
		// and check empty because of some PHP interpreting `! $var` as strict with 0 strings
		return (
			isset( $creation['schema_display'] ) &&
			empty( $creation['schema_display'] )
		);
	}

	/**
	 * Whether a recipe has its own schema even when it isn't the first on the page.
	 *
	 * Create prints one recipe per page. WP Recipe Maker and Tasty Recipes print
	 * every one, so posts moved from them keep what search engines already know.
	 *
	 * @param array $creation Published creation card data
	 * @return boolean
	 */
	public static function always_has_schema( $creation ) {
		if ( empty( $creation['type'] ) || 'recipe' !== $creation['type'] || empty( $creation['json_ld'] ) || empty( $creation['metadata'] ) ) {
			return false;
		}
		$import = MV_Recipe_Importer::get_import_meta( (object) $creation );
		return isset( $import['importer'] ) && MV_Recipe_Importer::matches_by_id( $import['importer'] );
	}

	/**
	 * Checks if a post matches the canonical post of a card.
	 *
	 * @param array $creation Published creation card data
	 * @param int   $post_id Id of the post to check against
	 * @return boolean
	 */
	public function is_post_not_canonical( $creation, $post_id ) {
		return ( $post_id !== (int) $creation['canonical_post_id'] );
	}

	/**
	 * Combine schemas of multiple lists, if necessary.
	 *
	 * The name property of the schema will be pulled from the first list.
	 *
	 * @param array $list_data List of creation data for lists
	 * @param int   $post_id   ID of the current post (used for text item fragment URLs)
	 * @return string Encoded JSON-LD string
	 */
	public function build_list_json_ld_schema( $list_data, $post_id = null ) {
		$combined_list_items = [];
		$first_list_id       = null;
		foreach ( $list_data as $list ) {
			// If there's no JSON-LD, for any reason, we want to skip this list
			if ( empty( $list['json_ld'] ) ) {
				continue;
			}

			// Get first list's JSON-LD for base info
			if ( empty( $json_ld ) ) {
				$json_ld = $list['json_ld'];
				if ( ! empty( $list['id'] ) ) {
					$first_list_id = $list['id'];
				}
			}

			// Combine list data
			if ( ! empty( $list['list_items'] ) ) {
				$combined_list_items = array_merge( $combined_list_items, $list['list_items'] );
			}
		}

		// If we have no list items, then we have no schema
		if ( empty( $combined_list_items ) ) {
			return '';
		}

		$json_ld_array = json_decode( $json_ld, true );

		// Drop the publish-time @id so it can't go stale against the freshly
		// resolved url; the builder re-adds it from the current permalink
		unset( $json_ld_array['@id'] );

		// Lists reviewed before ratings were kept off ItemList still store one
		unset( $json_ld_array['aggregateRating'] );

		// Build creation context for text item fragment URLs
		$creation_context = [];
		if ( ! empty( $post_id ) ) {
			$creation_context['canonical_post_id'] = $post_id;
		}
		if ( ! empty( $first_list_id ) ) {
			$creation_context['id'] = $first_list_id;
		}

		// Replace original list items with updated combined list
		$combined_json_ld = $this->json_ld_types->add_json_ld_item_list( $json_ld_array, $combined_list_items, 'itemListElement', $creation_context );

		return wp_json_encode( $combined_json_ld );
	}

	/**
	 * Check that a string is a valid JSON string.
	 *
	 * @param string $string_to_validate
	 * @return boolean
	 */
	public function is_valid_json_string( $string_to_validate ) {
		if ( empty( $string_to_validate ) ) {
			return false;
		}
		if ( ! is_string( $string_to_validate ) ) {
			return false;
		}
		json_decode( $string_to_validate );
		if ( json_last_error() !== JSON_ERROR_NONE ) {
			return false;
		}

		return true;
	}

	/**
	 * Removes an aggregateRating Google would flag from stored JSON-LD.
	 *
	 * Deleting a card's last review used to store ratingValue "0" and
	 * reviewCount 0, and reviewing a list used to store a rating on its
	 * ItemList, which doesn't support one, so heal both at render.
	 *
	 * @param string $json_ld Encoded JSON-LD
	 * @return string JSON-LD without an invalid aggregateRating
	 */
	public static function strip_invalid_aggregate_rating( $json_ld ) {
		if ( ! is_string( $json_ld ) || false === strpos( $json_ld, '"aggregateRating"' ) ) {
			return $json_ld;
		}

		$decoded = json_decode( $json_ld, true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['aggregateRating'] ) ) {
			return $json_ld;
		}

		$rating  = $decoded['aggregateRating'];
		$is_list = 'ItemList' === ( $decoded['@type'] ?? '' );
		if ( ! $is_list && floatval( $rating['ratingValue'] ?? 0 ) > 0 && intval( $rating['reviewCount'] ?? 0 ) > 0 ) {
			return $json_ld;
		}

		unset( $decoded['aggregateRating'] );

		return wp_json_encode( $decoded );
	}

	/**
	 * Makes a stored JSON string safe to print inside a script element.
	 *
	 * Stored schema is data, not markup. In valid JSON a `<` or `>` can only sit
	 * inside a string, so escaping them as unicode escapes keeps the value
	 * identical while making it impossible to close the script element or open a
	 * comment, whatever was stored.
	 *
	 * @param mixed $json_ld Stored JSON string.
	 * @return string|null Safe JSON, or null when the input is not valid JSON.
	 */
	public static function safe_json_for_script( $json_ld ) {
		if ( ! is_string( $json_ld ) || '' === $json_ld ) {
			return null;
		}
		json_decode( $json_ld );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return null;
		}

		return str_replace( [ '<', '>', '&' ], [ '\\u003C', '\\u003E', '\\u0026' ], $json_ld );
	}

	public function build_json_ld_schema_script_tag( $json_ld, $type, $creations, $post_id ) {
		/**
		 * Filters the JSON-LD schema to go in a script tag in wp_head
		 *
		 * @param string $json_ld Encoded json object of JSON-LD schema
		 * @param array $creations List of creations in an `id` => `published_data` format
		 * @param int $post_id Id of the current post
		 */
		$json_ld = apply_filters( 'mv_create_json_ld', $json_ld, $creations, $post_id );

		// Make sure final result is json string
		if ( ! $this->is_valid_json_string( $json_ld ) ) {
			return '';
		}

		$json_ld = self::safe_json_for_script( $json_ld );
		if ( null === $json_ld ) {
			return '';
		}

		return '<script type="application/ld+json" class="mv-create-json-ld mv-create-json-ld-' . esc_attr( $type ) . '">' . $json_ld . '</script>';
	}

	/**
	 * Builds the JSON-LD schema output.
	 *
	 * @param array $creations List of creations in an `id` => `published_data` format
	 * @param int   $post_id ID of the current post
	 * @param array $card_order List of the order of the cards within a post
	 * @return string JSON-LD output within a <script> tag
	 */
	public function build_json_ld_schema( $creations, $post_id, $card_order ) {
		// Return early if for some reason we don't have good arrays
		if (
			empty( $creations ) ||
			! is_array( $creations ) ||
			empty( $card_order ) ||
			! is_array( $card_order )
		) {
			return '';
		}

		$json_ld_string  = '';
		$json_ld_strings = [];
		$more            = [];
		$list_data       = [];

		foreach ( array_unique( $card_order ) as $card_id ) {
			$published_creation = json_decode( $creations[ $card_id ], true );

			// Should schema display?
			if (
				$this->is_json_ld_schema_disabled( $published_creation ) ||
				$this->is_post_not_canonical( $published_creation, $post_id )
			) {
				continue;
			}

			// If type is list, set aside for joining purposes.
			if ( 'list' === $published_creation['type'] ) {
				// Only add to list data if we have JSON-LD
				if ( ! empty( $published_creation['json_ld'] ) ) {
					$list_data[ $card_id ] = $published_creation;
				}
			}

			// Only move forward if we have a recipe or how-to.
			if ( ! in_array( $published_creation['type'], [ 'recipe', 'diy' ], true ) ) {
				continue;
			}

			// If no schema exists yet, we can build it.
			if ( empty( $json_ld_strings[ $published_creation['type'] ] ) ) {
				$json_ld_strings[ $published_creation['type'] ] = self::strip_invalid_aggregate_rating( $published_creation['json_ld'] );
			} elseif ( self::always_has_schema( $published_creation ) ) {
				$more[] = self::strip_invalid_aggregate_rating( $published_creation['json_ld'] );
			}
		}

		// Build list schema if we need to
		if ( ! empty( $list_data ) ) {
			$json_ld_strings['list'] = $this->build_list_json_ld_schema( $list_data, $post_id );
		}

		// Build schema into string
		if ( ! empty( $json_ld_strings ) ) {
			foreach ( $json_ld_strings as $type => $json_ld ) {
				if ( ! empty( $json_ld ) ) {
					self::$printed[ $type ] = true;
				}
				$json_ld_string .= $this->build_json_ld_schema_script_tag( $json_ld, $type, $creations, $post_id );
				foreach ( 'recipe' === $type ? $more : [] as $another ) {
					$json_ld_string .= $this->build_json_ld_schema_script_tag( $another, $type, $creations, $post_id );
				}
			}
		}

		return $json_ld_string;
	}

	/**
	 * Outputs the JSON-LD to a post.
	 *
	 * Hooked into wp_head.
	 *
	 * @return void
	 */
	public function output_json_ld( $post_data = null ) {
		// Check if schema should be output in wp_head
		if ( ! Settings::get_setting( 'mv_create_schema_in_head', true ) ) {
			return;
		}

		// Only add this to singular posts
		if ( ! is_singular() && empty( $post_data ) ) {
			return;
		}

		// For normal function runs. We pass the post data into the function for testing.
		if ( empty( $post_data ) ) {
			global $post;

			$post_data = $post;
		}

		// Core hides a locked protected post's content; its cards' schema too.
		if ( empty( $post_data ) || post_password_required( $post_data ) ) {
			return;
		}

		self::$head_ran = true;

		// Find all Create cards attached to post.
		// Only those the post may show, as for the cards themselves.
		$card_ids = array_values(
			array_filter(
				$this->find_create_cards( $post_data->post_content ),
				static function ( $card_id ) use ( $post_data ) {
					return Creations_Views::can_show_card_in_post( (int) $card_id, (int) $post_data->ID );
				}
			)
		);

		// Get the published data of all the cards on the page.
		$creations = $this->get_multiple_cards_published_data( $card_ids );

		// Build JSON-LD output.
		$json_ld_output = $this->build_json_ld_schema( $creations, $post_data->ID, $card_ids );

		// Echo JSON-LD schema into <head> tag
		$allowed_tags = [
			'script' => [
				'class' => true,
				'type'  => true,
			],
		];
		echo wp_kses( $json_ld_output, $allowed_tags );
	}
}
