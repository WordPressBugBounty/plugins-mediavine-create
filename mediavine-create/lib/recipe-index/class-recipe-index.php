<?php
namespace Mediavine\Create;

/**
 * The recipe index: the mv/recipe-index block, the [cre_recipe_index]
 * shortcode and the public search route behind them.
 *
 * The first page of results is in the HTML and every control works without
 * JavaScript. The script then swaps in results from the REST route, which
 * renders them with the same code.
 */
class Recipe_Index {

	const BLOCK     = 'mv/recipe-index';
	const SHORTCODE = 'cre_recipe_index';
	const ASSETS    = 'cre-recipe-index';
	const API       = 'mv-create/v1';
	const ROUTE     = '/recipe-index';

	/** Prefix of every URL parameter, so none clash with WordPress's own. */
	const PARAM = 'cre_';

	/** The reader's choices, as URL parameters and REST arguments. */
	const CHOICES = [ 'q', 'with', 'without', 'course', 'cuisine', 'diet', 'time', 'rating', 'sort' ];

	/** Route for the block editor: what a page can hold on this site. */
	const EDITOR_ROUTE = '/recipe-index/design';

	/** Option holding the IDs of posts and pages that show an index. */
	const PAGES     = 'cre_recipe_index_pages';
	const MAX_PAGES = 10;

	/** Route for the block editor: recipes to pick by hand. */
	const PICK_ROUTE = '/recipe-index/recipes';

	/** Route for the ingredients readers can pick. */
	const INGREDIENTS_ROUTE = '/recipe-index/ingredients';

	/**
	 * Whether the block editor is rendering its preview.
	 *
	 * @var bool
	 */
	private static $is_editor_preview = false;

	/**
	 * Settings of the first search shown on this page, once it has been shown.
	 *
	 * @var array|null
	 */
	private static $shown = null;

	/**
	 * Hook everything up.
	 */
	public static function init() {
		Recipe_Index_Table::init();

		add_action( 'init', [ __CLASS__, 'register' ] );
		add_action( 'rest_api_init', [ __CLASS__, 'register_route' ] );

		add_action( 'wp', [ __CLASS__, 'forget_shown' ] );
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue_early' ] );
		add_action( 'template_redirect', [ __CLASS__, 'send_robots_header' ] );
		add_filter( 'wp_robots', [ __CLASS__, 'robots' ] );
		add_filter( 'wpseo_robots_array', [ __CLASS__, 'seo_plugin_robots' ] );
		add_filter( 'rank_math/frontend/robots', [ __CLASS__, 'seo_plugin_robots' ] );
		add_filter( 'get_canonical_url', [ __CLASS__, 'canonical' ] );
		add_filter( 'wpseo_canonical', [ __CLASS__, 'canonical' ] );
		add_filter( 'rank_math/frontend/canonical', [ __CLASS__, 'canonical' ] );

		// Anything that can change which recipes or filter choices exist.
		add_filter( 'mv_dbi_after_create_mv_creations', [ __CLASS__, 'flush_and_return' ] );
		add_filter( 'mv_dbi_after_update_mv_creations', [ __CLASS__, 'flush_and_return' ] );
		add_filter( 'mv_dbi_after_delete_mv_creations', [ __CLASS__, 'flush_and_return' ] );
		add_action( 'transition_post_status', [ __CLASS__, 'on_post_status' ], 10, 3 );
		add_action( 'post_updated', [ __CLASS__, 'on_post_updated' ], 10, 3 );
		add_action( 'deleted_post', [ Recipe_Index_Query::class, 'flush' ] );
		add_action( 'edited_term', [ __CLASS__, 'on_term_change' ], 10, 3 );
		add_action( 'delete_term', [ __CLASS__, 'on_term_change' ], 10, 3 );
	}

	/**
	 * Whether this site's plan includes the recipe index. The plan itself
	 * is set in GateKeeper::feature_matrix().
	 *
	 * @return bool
	 */
	public static function is_available() {
		return GateKeeper::can_access( GateKeeper::FEATURE_RECIPE_INDEX ) || Site_Search_Preview::is_on();
	}

	/**
	 * Register the block, shortcode and assets.
	 */
	public static function register() {
		$url = Plugin_Context::assets_url() . 'assets/recipe-index/recipe-index.';
		wp_register_style( self::ASSETS, $url . 'css', [], self::asset_version( 'css' ) );
		wp_register_script( self::ASSETS, $url . 'js', [], self::asset_version( 'js' ), true );
		if ( function_exists( 'wp_script_add_data' ) ) {
			wp_script_add_data( self::ASSETS, 'strategy', 'defer' );
		}

		add_shortcode( self::SHORTCODE, [ __CLASS__, 'shortcode' ] );

		if ( ! function_exists( 'register_block_type' ) || \WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK ) ) {
			return;
		}

		register_block_type(
			self::BLOCK,
			[
				'api_version'     => 3,
				'editor_script'   => Admin_Init::blocks_script_handle(),
				// Not `style`: classic themes would load that on every page.
				'editor_style'    => self::ASSETS,
				'render_callback' => [ __CLASS__, 'render_block' ],
				'attributes'      => [
					// Photos and a side list need the room.
					'align'  => [
						'type'    => 'string',
						'default' => 'wide',
					],
					// See Recipe_Index_Config. '' is the default preset.
					'design' => [
						'type'    => 'string',
						'default' => '',
					],
				],
				'supports'        => [
					'align' => [ 'wide', 'full' ],
					'html'  => false,
				],
			]
		);
	}

	/**
	 * @param string $extension 'css' or 'js'.
	 * @return string
	 */
	private static function asset_version( $extension ) {
		$file = MV_CREATE_DIR . 'assets/recipe-index/recipe-index.' . $extension;

		return Plugin::VERSION . ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG && file_exists( $file ) ? '.' . filemtime( $file ) : '' );
	}

	/**
	 * Load the stylesheet in the head when the page's own content holds the
	 * search, so nothing moves once it arrives. render() covers other places,
	 * such as widgets and patterns.
	 */
	public static function enqueue_early() {
		if ( self::is_on_current_page() && self::is_available() ) {
			self::enqueue();
		}
	}

	/**
	 * Load the stylesheet and script on this page.
	 */
	private static function enqueue() {
		wp_enqueue_style( self::ASSETS );
		wp_enqueue_script( self::ASSETS );
	}

	/**
	 * Whether the page being viewed holds the search.
	 *
	 * @return bool
	 */
	private static function is_on_current_page() {
		return null !== self::attributes_on_current_page();
	}

	/**
	 * Shortcode: [cre_recipe_index preset="menu"].
	 *
	 * @param array|string $atts Attributes.
	 * @return string
	 */
	public static function shortcode( $atts ) {
		return self::render( self::shortcode_attributes( $atts ), 'class="cre-ri"' );
	}

	/**
	 * @param array|string $atts Shortcode attributes.
	 * @return array Block attributes.
	 */
	private static function shortcode_attributes( $atts ) {
		$atts = shortcode_atts( [ 'preset' => '' ], is_array( $atts ) ? $atts : [], self::SHORTCODE );

		return [ 'design' => [ 'preset' => $atts['preset'] ] ];
	}

	/**
	 * Block render callback.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render_block( $attributes ) {
		return self::render( is_array( $attributes ) ? $attributes : [], get_block_wrapper_attributes( [ 'class' => 'cre-ri' ] ) );
	}

	/**
	 * Render the search page.
	 *
	 * @param array  $attributes Block attributes.
	 * @param string $wrapper    Escaped attributes for the outer element.
	 * @return string '' for readers when the plan doesn't include it.
	 */
	private static function render( array $attributes, $wrapper ) {
		if ( is_feed() || ! self::is_available() ) {
			return '';
		}

		self::enqueue();
		self::remember_page();
		self::$shown = null === self::$shown ? $attributes : self::$shown;

		list( $args, $config, $result ) = self::search( self::choices_from_url(), self::config( $attributes ) );

		$view = new Recipe_Index_View( $args, $config, $result, self::base_url() );

		return self::without_shortcodes( $view->page( $wrapper, rest_url( self::API . self::ROUTE ) ) );
	}

	/**
	 * Note that the page being viewed shows an index, for clear_pages().
	 */
	private static function remember_page() {
		$id = ! is_admin() && is_singular() ? (int) get_queried_object_id() : 0;
		if ( ! $id || is_preview() ) {
			return;
		}

		$ids = (array) get_option( self::PAGES, [] );
		if ( ! in_array( $id, $ids, true ) ) {
			$ids[] = $id;
			update_option( self::PAGES, array_slice( $ids, -self::MAX_PAGES ), false );
		}
	}

	/**
	 * Clear cached copies of the pages that show an index, so a new recipe
	 * is on them and an unpublished one isn't.
	 */
	public static function clear_pages() {
		foreach ( (array) get_option( self::PAGES, [] ) as $id ) {
			\Mediavine\Cache_Manager::clear_single_by_id( $id );
		}
	}

	/**
	 * Encode square brackets. Shortcodes in the page run after blocks render,
	 * so a shortcode typed into the search box or a card title would execute.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function without_shortcodes( $html ) {
		return str_replace( [ '[', ']' ], [ '&#91;', '&#93;' ], $html );
	}

	/**
	 * Settle the publisher's choices.
	 *
	 * @param array $attributes Block attributes.
	 * @return array { design: array, per_page: int, sort: string, plain: bool, missed: bool }
	 */
	private static function config( array $attributes ) {
		$design = Recipe_Index_Config::resolve( isset( $attributes['design'] ) ? $attributes['design'] : '' );

		return [
			'design'   => $design,
			'per_page' => (int) $design['pieces']['results']['count'],
			'sort'     => $design['pieces']['results']['sort'],
			'plain'    => false,
			'missed'   => false,
		];
	}

	/**
	 * Whether the block editor is rendering its preview.
	 *
	 * @return bool
	 */
	public static function is_editor_preview() {
		return self::$is_editor_preview;
	}

	/**
	 * Run a search. While the search table isn't ready, or can't be made,
	 * readers get every recipe, newest first, without the search box.
	 *
	 * @param array $raw    Reader's choices, unsanitized.
	 * @param array $config Result of config().
	 * @return array { array $args, array $config, array $result }
	 */
	private static function search( array $raw, array $config ) {
		for ( $try = 1; $try <= 3; $try++ ) {
			$settled = $config;
			$choices = $raw;
			$ready   = Recipe_Index_Table::prepare();
			if ( ! $ready && ! self::$is_editor_preview ) {
				$choices           = [ 'page' => isset( $raw['page'] ) ? $raw['page'] : 1 ];
				$settled['sort']   = 'newest';
				$settled['plain']  = true;
				$settled['missed'] = (bool) array_filter( array_intersect_key( $raw, array_flip( array_diff( self::CHOICES, [ 'sort' ] ) ) ), 'strlen' );
			}

			$args   = self::search_args( $choices, $settled );
			$result = Recipe_Index_Table::quietly(
				static function () use ( $args, $settled ) {
					return self::find( $args, $settled );
				}
			);
			if ( $result || ! $ready || Recipe_Index_Table::works() ) {
				break;
			}
			// The table is gone or damaged: make it again, and wait if that doesn't help.
			Recipe_Index_Table::reset( $try > 1 );
		}

		return [
			$args,
			$settled,
			$result ? $result : [
				'ids'   => [],
				'total' => 0,
				'page'  => 1,
				'pages' => 1,
				'mix'   => [],
			] + Recipe_Index_Query::EXACT,
		];
	}

	/**
	 * Recipes that match a search of the site, for Site_Search. While the search
	 * table isn't ready there are none, and it is filled in the background: a
	 * reader's search is no moment to wait for it.
	 *
	 * @param string $search Search text.
	 * @param int    $limit  Most recipes to return.
	 * @return array { total: int, ids: array<int,int> card ID => post ID }
	 */
	public static function matches( $search, $limit ) {
		$none = [
			'total' => 0,
			'ids'   => [],
		];
		if ( ! Recipe_Index_Table::is_ready() ) {
			Recipe_Index_Table::prepare_later();
			return $none;
		}
		$found = Recipe_Index_Table::quietly(
			static function () use ( $search, $limit ) {
				return Recipe_Index_Query::matches( Recipe_Index_Query::sanitize( [ 'q' => $search ] ), $limit );
			}
		);
		if ( ! $found && ! Recipe_Index_Table::works() ) {
			Recipe_Index_Table::reset();
			Recipe_Index_Table::prepare_later();
		}

		return $found ? $found : $none;
	}

	/**
	 * Matching recipes to show above the theme's search results.
	 *
	 * @param string $search     Search text.
	 * @param array  $found      Result of matches().
	 * @param string $url        Where "See all" goes; '' for nowhere.
	 * @param array  $attributes Block attributes of the index page, so its recipes look the same.
	 * @param array  $sample     Made-up recipes to show instead, for a preview.
	 * @return string
	 */
	public static function strip( $search, array $found, $url, array $attributes, array $sample = [] ) {
		$result = [
			'ids'   => $found['ids'],
			'total' => $found['total'],
			'page'  => 1,
			'pages' => 1,
			'mix'   => [],
		] + Recipe_Index_Query::EXACT;
		$view   = new Recipe_Index_View( Recipe_Index_Query::sanitize( [ 'q' => $search ] ), self::config( $attributes ), $result, '' );

		// In classic themes that class is for blocks in a post, and can pull it out of line.
		return self::without_shortcodes( $view->strip( $url, function_exists( 'wp_is_block_theme' ) && wp_is_block_theme(), $sample ) );
	}

	/**
	 * @param array $args   Clean arguments.
	 * @param array $config Result of config().
	 * @return array|null Result of Recipe_Index_Query::search().
	 */
	private static function find( array $args, array $config ) {
		if ( $config['plain'] || ! Recipe_Index_View::is_grouped( $args, $config['design'] ) ) {
			return Recipe_Index_Query::search( $args );
		}
		if ( array_filter( [ $args['q'], $args['with'], $args['without'], $args['cuisine'], $args['diet'], $args['time'], $args['rating'] ], static function ( $value ) {
			return '' !== $value && $value;
		} ) || '0' === $args['q'] ) {
			return Recipe_Index_Query::search( $args, true );
		}

		// Before anyone searches, the menu is the same for all.
		$filters = Recipe_Index_Query::filters();
		$menu    = Recipe_Index_Query::lists(
			[
				'menu' => [
					'args'     => [ 'sort' => $args['sort'] ],
					'sections' => Recipe_Index_Query::PER_SECTION,
				],
			]
		)['menu'];
		if ( ! $menu && $filters['total'] ) {
			return null;
		}

		return [
			'ids'      => [],
			'total'    => $filters['total'],
			'page'     => 1,
			'pages'    => 1,
			'mix'      => $filters['mix'],
			'sections' => $menu,
		] + Recipe_Index_Query::EXACT;
	}

	/**
	 * Tell the publisher, in the block editor, when readers can't search.
	 *
	 * @return string Plain text.
	 */
	private static function editor_notice() {
		if ( ! self::is_available() || Recipe_Index_Table::is_ready() ) {
			return '';
		}
		return Recipe_Index_Table::has_failed()
			? __( 'Search isn’t working on your site yet, so readers see a plain list of recipes. Create couldn’t make its search table in your database and will keep trying. If this message stays, ask your host whether WordPress is allowed to create database tables.', 'mediavine-create' )
			: __( 'Create is getting your recipes ready to search. Until that’s done, readers see a plain list of recipes. This usually takes a few minutes.', 'mediavine-create' );
	}

	/**
	 * @param array $raw    Reader's choices, unsanitized.
	 * @param array $config Result of config().
	 * @return array Clean arguments for Recipe_Index_Query::search().
	 */
	private static function search_args( array $raw, array $config ) {
		if ( ! isset( $raw['sort'] ) || ! in_array( $raw['sort'], Recipe_Index_Query::SORTS, true ) ) {
			$raw['sort'] = $config['sort'];
		}
		$raw['per_page'] = $config['per_page'];
		// Where readers can't see what they picked, it mustn't change the results.
		$ingredients = Recipe_Index_Config::has( $config['design'], 'ingredients' );
		if ( ! $ingredients || $config['plain'] ) {
			unset( $raw['with'] );
		}
		if ( ! $ingredients || $config['plain'] || 'hide' === $config['design']['pieces']['ingredients']['without'] ) {
			unset( $raw['without'] );
		}

		return Recipe_Index_Query::sanitize( $raw );
	}

	/**
	 * The reader's choices in the URL, unsanitized; search_args() cleans them.
	 *
	 * @return array
	 */
	private static function choices_from_url() {
		$raw = [];
		foreach ( array_merge( self::CHOICES, [ 'page', 'set' ] ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput -- public read-only search; cleaned by Recipe_Index_Query::sanitize()
			$value = isset( $_GET[ self::PARAM . $key ] ) ? wp_unslash( $_GET[ self::PARAM . $key ] ) : '';
			// Checkboxes, without JavaScript, arrive as a list.
			if ( is_array( $value ) && 'page' !== $key && 'set' !== $key ) {
				$value = implode( ',', array_filter( array_slice( $value, 0, Recipe_Index_Query::MAX_VALUES ), 'is_string' ) );
			}
			if ( is_string( $value ) && '' !== $value ) {
				$raw[ $key ] = $value;
			}
		}

		return isset( $raw['set'] ) ? self::toggled( $raw ) : $raw;
	}

	/**
	 * Apply a filter button pressed without JavaScript: "diet:VeganDiet" adds
	 * that diet, or removes it when it is on. "q:" forgets the search words.
	 *
	 * @param array $raw Choices, unsanitized, with `set`.
	 * @return array Choices.
	 */
	private static function toggled( array $raw ) {
		list( $key, $value ) = array_pad( explode( ':', $raw['set'], 2 ), 2, '' );
		unset( $raw['set'], $raw['page'] );
		if ( ! in_array( $key, self::CHOICES, true ) ) {
			return $raw;
		}

		$now  = isset( $raw[ $key ] ) ? $raw[ $key ] : '';
		$list = array_filter( explode( ',', $now ), 'strlen' );
		if ( '' === $value ) {
			$raw[ $key ] = '';
		} elseif ( in_array( $value, $list, true ) ) {
			$raw[ $key ] = implode( ',', array_diff( $list, [ $value ] ) );
		} elseif ( in_array( $key, [ 'with', 'without', 'course', 'cuisine', 'diet' ], true ) ) {
			$raw[ $key ] = implode( ',', array_merge( $list, [ $value ] ) );
		} else {
			$raw[ $key ] = $value;
		}

		return array_filter( $raw, 'strlen' );
	}

	/**
	 * The page's address without any search.
	 *
	 * @return string
	 */
	private static function base_url() {
		$url = is_singular() ? get_permalink( get_queried_object_id() ) : '';
		if ( ! $url ) {
			$path = isset( $_SERVER['REQUEST_URI'] ) ? strtok( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ), '?' ) : '/';
			$home = wp_parse_url( home_url() );
			$url  = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' ) . '/' . ltrim( (string) $path, '/' );
		}
		return $url;
	}

	/**
	 * Register the public search route.
	 */
	public static function register_route() {
		$text = [
			'type'              => 'string',
			'default'           => '',
			'validate_callback' => 'rest_validate_request_arg',
		];
		$args = [];
		foreach ( self::CHOICES as $key ) {
			$args[ $key ] = $text;
		}
		$args['q']['maxLength'] = 500;
		$args['page']           = [
			'type'              => 'integer',
			'default'           => 0,
			'minimum'           => 0,
			'maximum'           => 100000,
			'validate_callback' => 'rest_validate_request_arg',
		];
		$args['design']         = [
			'type'              => 'string',
			'default'           => '',
			'maxLength'         => Recipe_Index_Config::MAX_LENGTH,
			'validate_callback' => 'rest_validate_request_arg',
		];

		register_rest_route(
			self::API,
			self::ROUTE,
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'rest_search' ],
				'permission_callback' => [ \Mediavine\Permissions::class, 'allow_public' ],
				'args'                => $args,
			]
		);
		register_rest_route(
			self::API,
			self::INGREDIENTS_ROUTE,
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'rest_ingredients' ],
				'permission_callback' => [ \Mediavine\Permissions::class, 'allow_public' ],
			]
		);
		register_rest_route(
			self::API,
			self::PICK_ROUTE,
			[
				'methods'             => \WP_REST_Server::READABLE,
				'callback'            => [ __CLASS__, 'rest_to_pick' ],
				'permission_callback' => [ \Mediavine\Permissions::class, 'viewer' ],
				'args'                => [
					'search'  => $text,
					'include' => $text,
				],
			]
		);
		register_rest_route(
			self::API,
			self::EDITOR_ROUTE,
			[
				// A long design doesn't fit in an address.
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ __CLASS__, 'rest_design' ],
				'permission_callback' => [ \Mediavine\Permissions::class, 'viewer' ],
				'args'                => [
					'design' => $args['design'],
				],
			]
		);
	}

	/**
	 * REST, for the block editor: recipes to pick from, or the ones picked.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_to_pick( \WP_REST_Request $request ) {
		$include = array_slice( array_filter( wp_parse_id_list( $request['include'] ) ), 0, Recipe_Index_Config::MAX_PICKS );

		return rest_ensure_response( Recipe_Index_Query::to_pick( sanitize_text_field( $request['search'] ), $include ) );
	}

	/**
	 * REST, for the block editor: every preset and kind of section, the page's
	 * sections drawn with the site's recipes, and which have nothing to show and
	 * why. Works on every plan, so it can be tried.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public static function rest_design( \WP_REST_Request $request ) {
		self::$is_editor_preview = true;
		try {
			list( $args, $config, $result ) = self::search( [], self::config( [ 'design' => $request['design'] ] ) );

			$view  = new Recipe_Index_View( $args, $config, $result, '' );
			$drawn = $view->drawn();
		} finally {
			self::$is_editor_preview = false;
		}
		$missing = $drawn['missing'];
		unset( $drawn['missing'] );
		$choices = Recipe_Index_Query::filters();
		$diets   = [];
		foreach ( $choices['diets'] as $diet ) {
			$diets[ $diet ] = Recipe_Index_Query::diet_labels()[ $diet ];
		}

		return rest_ensure_response(
			[
				'presets' => Recipe_Index_Config::presets(),
				'pieces'  => Recipe_Index_Config::pieces(),
				'limit'   => Recipe_Index_Config::MAX_RECIPE_ROWS,
				'drawn'   => $drawn,
				'missing' => (object) $missing,
				'notice'  => self::editor_notice(),
				'choices' => [
					'courses' => (object) wp_list_pluck( $choices['courses'], 'name', 'slug' ),
					'diets'   => (object) $diets,
				],
			]
		);
	}

	/**
	 * @return \WP_Error
	 */
	private static function unavailable() {
		return new \WP_Error( 'cre_recipe_index_unavailable', __( 'Recipe index is not available on this site.', 'mediavine-create' ), [ 'status' => 403 ] );
	}

	/**
	 * REST: every ingredient readers can pick, most used first, as
	 * [ key, name, recipes, other names ]. Fetched once, when a reader starts typing.
	 *
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_ingredients() {
		if ( ! self::is_available() ) {
			return self::unavailable();
		}
		$list = [];
		foreach ( Recipe_Index_Query::ingredients() as $key => $info ) {
			$list[] = [ (string) $key, $info[0], $info[1], Recipe_Index_Ingredients::other_names( $key ) ];
		}
		$response = rest_ensure_response( $list );
		$response->header( 'Cache-Control', 'public, max-age=300' );
		$response->header( 'X-Robots-Tag', 'noindex' );

		return $response;
	}

	/**
	 * REST: one page of results as HTML.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_search( \WP_REST_Request $request ) {
		if ( ! self::is_available() ) {
			return self::unavailable();
		}

		$config = self::config( [ 'design' => $request['design'] ] );
		$raw    = [ 'page' => $request['page'] ];
		foreach ( self::CHOICES as $key ) {
			$raw[ $key ] = $request[ $key ];
		}

		list( $args, $config, $result ) = self::search( $raw, $config );

		$view           = new Recipe_Index_View( $args, $config, $result, '' );
		$update         = $view->update();
		$update['html'] = self::without_shortcodes( $update['html'] );
		if ( is_array( $update['parts'] ) ) {
			$update['parts'] = array_map( [ __CLASS__, 'without_shortcodes' ], $update['parts'] );
		}
		$response = rest_ensure_response( $update );
		// The same for every reader, so a CDN may answer repeats for a minute.
		$response->header( 'Cache-Control', 'public, max-age=60' );
		$response->header( 'X-Robots-Tag', 'noindex' );

		return $response;
	}

	/**
	 * Whether the URL holds a search, filter or order. Such pages are endless
	 * mixes of the same recipes, so search engines are asked to skip them.
	 *
	 * @return bool
	 */
	private static function is_filtered_url() {
		return (bool) array_intersect_key( self::choices_from_url(), array_flip( self::CHOICES ) );
	}

	/**
	 * The results page number in the URL.
	 *
	 * @return int
	 */
	private static function url_page() {
		$raw = self::choices_from_url();

		return isset( $raw['page'] ) ? (int) $raw['page'] : 0;
	}

	/**
	 * Whether search engines should leave this URL out: a search, or a page
	 * number past the last recipe.
	 *
	 * @return bool
	 */
	private static function should_skip_url() {
		if ( self::is_filtered_url() ) {
			return true;
		}
		$page = self::url_page();
		if ( $page < 2 || ! self::is_on_current_page() || ! self::is_available() ) {
			return false;
		}
		$total = Recipe_Index_Query::filters()['total'];

		return $page > (int) ceil( $total / self::config( self::attributes_on_current_page() )['per_page'] );
	}

	/**
	 * A new page is being viewed.
	 */
	public static function forget_shown() {
		self::$shown = null;
	}

	/**
	 * Settings of the first search on the page being viewed.
	 *
	 * Block themes render the whole page before its head, so a search in a
	 * template or widget is known by then. Elsewhere the post's content tells.
	 *
	 * @return array|null Block attributes; null when there is no search.
	 */
	private static function attributes_on_current_page() {
		if ( null !== self::$shown ) {
			return self::$shown;
		}

		$post = is_singular() ? get_post( get_queried_object_id() ) : null;

		return $post ? self::attributes_in( $post->post_content ) : null;
	}

	/**
	 * Settings of the first search in some content, synced patterns included.
	 *
	 * @param string $content Post content.
	 * @param int    $depth   How many patterns deep this content is.
	 * @return array|null
	 */
	public static function attributes_in( $content, $depth = 0 ) {
		if ( false !== strpos( $content, '<!-- wp:' . self::BLOCK ) || false !== strpos( $content, '<!-- wp:block ' ) ) {
			$blocks = parse_blocks( $content );
			while ( $blocks ) {
				$block = array_shift( $blocks );
				if ( self::BLOCK === $block['blockName'] ) {
					return $block['attrs'];
				}
				if ( 'core/block' === $block['blockName'] && ! empty( $block['attrs']['ref'] ) && $depth < 3 ) {
					$pattern = get_post( (int) $block['attrs']['ref'] );
					$found   = $pattern && 'wp_block' === $pattern->post_type ? self::attributes_in( $pattern->post_content, $depth + 1 ) : null;
					if ( null !== $found ) {
						return $found;
					}
				}
				$blocks = array_merge( $block['innerBlocks'], $blocks );
			}
		}

		if ( has_shortcode( $content, self::SHORTCODE ) && preg_match( '/' . get_shortcode_regex( [ self::SHORTCODE ] ) . '/', $content, $match ) ) {
			return self::shortcode_attributes( shortcode_parse_atts( $match[3] ) );
		}

		return null;
	}

	/**
	 * Sent as a header as well: it reaches search engines whichever SEO plugin
	 * writes the page's robots tag.
	 */
	public static function send_robots_header() {
		if ( ! headers_sent() && self::should_skip_url() ) {
			header( 'X-Robots-Tag: noindex, follow', false );
		}
	}

	/**
	 * @param array $robots Core robots directives.
	 * @return array
	 */
	public static function robots( $robots ) {
		if ( self::should_skip_url() ) {
			$robots['noindex'] = true;
			$robots['follow']  = true;
			unset( $robots['index'], $robots['nofollow'] );
		}
		return $robots;
	}

	/**
	 * Yoast SEO and Rank Math: directives keyed by kind.
	 *
	 * @param array $robots Directives, e.g. [ 'index' => 'index' ].
	 * @return array
	 */
	public static function seo_plugin_robots( $robots ) {
		if ( is_array( $robots ) && self::should_skip_url() ) {
			$robots['index']  = 'noindex';
			$robots['follow'] = 'follow';
		}
		return $robots;
	}

	/**
	 * Pages 2 and up of the plain list hold different recipes than page 1, so
	 * each is its own page to search engines.
	 *
	 * @param mixed $url Canonical URL.
	 * @return mixed
	 */
	public static function canonical( $url ) {
		$page = self::url_page();
		if ( $page < 2 || ! is_string( $url ) || '' === $url || ! self::is_on_current_page() || ! self::is_available() || self::should_skip_url() ) {
			return $url;
		}
		return add_query_arg( self::PARAM . 'page', $page, $url );
	}

	/**
	 * Card created, changed or deleted.
	 *
	 * @param mixed $data Card data.
	 * @return mixed $data, unchanged.
	 */
	public static function flush_and_return( $data ) {
		Recipe_Index_Query::flush();

		return $data;
	}

	/**
	 * @param string   $new_status New status.
	 * @param string   $old_status Old status.
	 * @param \WP_Post $post       Post.
	 */
	public static function on_post_status( $new_status, $old_status, $post ) {
		if ( $new_status !== $old_status && ( 'publish' === $new_status || 'publish' === $old_status ) && 'mv_create' !== $post->post_type ) {
			Recipe_Index_Query::flush();
		}
	}

	/**
	 * A password added to or removed from a post.
	 *
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $after   Post now.
	 * @param \WP_Post $before  Post before.
	 */
	public static function on_post_updated( $post_id, $after, $before ) {
		if ( $after->post_password !== $before->post_password ) {
			Recipe_Index_Query::flush();
		}
	}

	/**
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function on_term_change( $term_id, $tt_id, $taxonomy ) {
		if ( in_array( $taxonomy, [ 'category', 'mv_cuisine' ], true ) ) {
			Recipe_Index_Query::flush();
		}
	}
}
