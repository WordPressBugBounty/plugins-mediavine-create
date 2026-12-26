<?php
namespace Mediavine\Create;

use Mediavine\Settings;

/**
 * What readers see when they search the site itself: the theme's results,
 * matching recipes above them, or the recipe index.
 *
 * Nothing changes until the publisher picks one. Only the search page's main
 * query counts, and when no recipe matches, readers always get the theme's
 * results. See the "Site Search" settings.
 */
class Site_Search {

	/** One of MODES. Registered in Settings\Reader_Experience. */
	const SETTING = 'mv_create_site_search';

	/** How many recipes to show above the results. */
	const SETTING_COUNT = 'mv_create_site_search_count';

	/** Page with the recipe index; '' is the first one found. */
	const SETTING_PAGE = 'mv_create_site_search_page';

	const THEME = 'theme';
	const STRIP = 'strip';
	const INDEX = 'index';
	const MODES = [ self::THEME, self::STRIP, self::INDEX ];

	const COUNTS = [ '4', '8' ];

	const BLOCK     = 'mv/matching-recipes';
	const SHORTCODE = 'cre_matching_recipes';

	/** URL parameter of "Search everything": a search that stays with the theme. */
	const EVERYTHING = 'cre_all';

	/** Pages with a recipe index, and its settings. */
	const PAGES_TRANSIENT = 'cre_site_search_pages';

	/** Route for the settings screen. */
	const ROUTE = '/site-search';

	/** Most pages offered to add the index to. */
	const MAX_CHOICES = 200;

	/**
	 * Places classic themes offer above their results, with a priority. Some
	 * print their title after that, see hold(). Themes not listed get it where
	 * the list of results starts.
	 */
	const PLACES = [
		'astra_content_loop'           => 5,
		'kadence_before_main_content'  => 10,
		'generate_before_main_content' => 10,
		'blocksy:archive:top'          => 10,
		'ocean_before_content_inner'   => 10,
		'neve_page_header'             => 99,
		'genesis_before_loop'          => 20,
	];

	/**
	 * Recipes for the search being viewed; null until looked up.
	 *
	 * @var array|null { total: int, ids: array<int,int> }
	 */
	private static $found = null;

	/**
	 * Whether the recipes are on the page already.
	 *
	 * @var bool
	 */
	private static $printed = false;

	/**
	 * Recipes waiting for the page's title; '' when none are.
	 *
	 * @var string
	 */
	private static $held = '';

	/**
	 * Depth of the output buffer they wait in.
	 *
	 * @var int
	 */
	private static $held_level = 0;

	/**
	 * Hook everything up.
	 */
	public static function init() {
		add_action( 'init', [ __CLASS__, 'register' ] );
		add_action( 'rest_api_init', [ __CLASS__, 'register_route' ] );
		add_action( 'wp', [ __CLASS__, 'start' ] );
		// Before core and SEO plugins tidy up the search's address.
		add_action( 'template_redirect', [ __CLASS__, 'redirect' ], 5 );
		// Ready for the first reader who searches.
		add_filter( 'mv_dbi_after_create_mv_settings', [ __CLASS__, 'on_setting_saved' ] );
		add_filter( 'mv_dbi_after_update_mv_settings', [ __CLASS__, 'on_setting_saved' ] );
		add_action( 'clean_post_cache', [ __CLASS__, 'on_post_change' ], 10, 2 );
	}

	/**
	 * Register the block and shortcode for placing the recipes by hand.
	 */
	public static function register() {
		add_shortcode( self::SHORTCODE, [ __CLASS__, 'render' ] );

		if ( ! function_exists( 'register_block_type' ) || \WP_Block_Type_Registry::get_instance()->is_registered( self::BLOCK ) ) {
			return;
		}
		register_block_type(
			self::BLOCK,
			[
				'api_version'     => 3,
				'editor_script'   => Admin_Init::blocks_script_handle(),
				'render_callback' => [ __CLASS__, 'render' ],
				'supports'        => [
					'html'     => false,
					'multiple' => false,
				],
			]
		);
	}

	/**
	 * What the publisher picked, whether or not it can run.
	 *
	 * @return string One of MODES.
	 */
	public static function saved_mode() {
		return self::sanitize( self::SETTING, Settings::get_setting( self::SETTING ) );
	}

	/**
	 * What readers get. The saved choice waits while the plan doesn't include
	 * it or another plugin runs the search.
	 *
	 * @return string One of MODES.
	 */
	public static function mode() {
		$mode = self::saved_mode();

		return self::THEME === $mode || ! Recipe_Index::is_available() || '' !== self::other_plugin() ? self::THEME : $mode;
	}

	/**
	 * @param string $slug  Setting slug.
	 * @param mixed  $value Submitted value.
	 * @return string
	 */
	public static function sanitize( $slug, $value ) {
		$value = is_scalar( $value ) ? (string) $value : '';
		if ( self::SETTING === $slug ) {
			return in_array( $value, self::MODES, true ) ? $value : self::THEME;
		}
		if ( self::SETTING_COUNT === $slug ) {
			return in_array( $value, self::COUNTS, true ) ? $value : self::COUNTS[0];
		}
		return absint( $value ) ? (string) absint( $value ) : '';
	}

	/**
	 * @param string $slug Setting slug.
	 * @return bool Whether sanitize() knows it.
	 */
	public static function handles( $slug ) {
		return in_array( $slug, [ self::SETTING, self::SETTING_COUNT, self::SETTING_PAGE ], true );
	}

	/**
	 * Another plugin that runs this site's search, which Create then leaves alone.
	 *
	 * @return string Its name; '' when there is none.
	 */
	public static function other_plugin() {
		$name    = '';
		$plugins = [
			'SearchWP'       => defined( 'SEARCHWP_VERSION' ),
			'Relevanssi'     => function_exists( 'relevanssi_query' ),
			'Jetpack Search' => self::is_jetpack_search_on(),
			'Ivory Search'   => class_exists( 'Ivory_Search', false ),
			'ElasticPress'   => defined( 'EP_VERSION' ),
			'Algolia'        => defined( 'ALGOLIA_VERSION' ),
			'FacetWP'        => defined( 'FACETWP_VERSION' ),
		];
		foreach ( $plugins as $plugin => $is_active ) {
			if ( $is_active ) {
				$name = $plugin;
				break;
			}
		}

		/**
		 * Filters the plugin that runs this site's search.
		 *
		 * @param string $name Plugin name. '' lets Create show recipes in search; anything else makes it step aside.
		 */
		return (string) apply_filters( 'cre_create_site_search_other_plugin', $name );
	}

	/**
	 * Jetpack is on many sites that don't use its search.
	 *
	 * @return bool
	 */
	private static function is_jetpack_search_on() {
		if ( ! class_exists( 'Automattic\Jetpack\Search\Module_Control' ) ) {
			return false;
		}
		try {
			$control = new \Automattic\Jetpack\Search\Module_Control();

			return (bool) $control->is_active();
		} catch ( \Throwable $problem ) {
			return true;
		}
	}

	/**
	 * A new page is being viewed.
	 */
	public static function start() {
		self::$found   = null;
		self::$printed = false;
		self::$held    = '';

		if ( self::is_search_page() && self::STRIP === self::mode() ) {
			self::place();
		}
	}

	/**
	 * Whether this is the first page of an ordinary search of the whole site.
	 *
	 * @return bool
	 */
	private static function is_search_page() {
		global $wp_query;

		if ( ! $wp_query || ! $wp_query->is_main_query() || ! $wp_query->is_search() || is_admin() || is_feed() || is_embed() || is_paged()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || '' === self::text() ) {
			return false;
		}

		// A search inside a shop, a category or an author's posts isn't for recipes.
		$types = array_filter( (array) $wp_query->get( 'post_type' ) );
		// WordPress drops types it won't list, such as pages. The search form still asked for them.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput -- only compared
		$types = empty( $_GET['post_type'] ) ? $types : (array) $_GET['post_type'];
		if ( $types && ! array_intersect( [ 'post', 'any' ], $types ) ) {
			return false;
		}
		return ! $wp_query->is_category() && ! $wp_query->is_tag() && ! $wp_query->is_tax() && ! $wp_query->is_author() && ! $wp_query->is_date();
	}

	/**
	 * What the reader searched for, cleaned. Not escaped.
	 *
	 * @return string
	 */
	private static function text() {
		global $wp_query;

		return Recipe_Index_Query::sanitize( [ 'q' => $wp_query->get( 's' ) ] )['q'];
	}

	/**
	 * Recipes that match the search being viewed. Only exact matches: a near
	 * miss above results that do match would be in the way.
	 *
	 * @return array { total: int, ids: array<int,int> card ID => post ID }
	 */
	private static function found() {
		if ( null === self::$found ) {
			self::$found = Recipe_Index::matches( self::text(), (int) self::sanitize( self::SETTING_COUNT, Settings::get_setting( self::SETTING_COUNT ) ) );
		}
		return self::$found;
	}

	/**
	 * Send the search to the recipe index, when some recipe matches.
	 */
	public static function redirect() {
		$url = self::redirect_url();
		if ( '' === $url || headers_sent() ) {
			return;
		}
		// The publisher can change their mind, so nobody may keep this.
		nocache_headers();
		if ( wp_safe_redirect( $url, 302, 'Create' ) ) {
			exit;
		}
	}

	/**
	 * @return string Unescaped URL; '' to stay with the theme's results.
	 */
	public static function redirect_url() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : 'GET';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public read-only search
		if ( isset( $_GET[ self::EVERYTHING ] ) || ! in_array( $method, [ 'GET', 'HEAD' ], true ) || is_preview() || is_customize_preview()
			|| ! self::is_search_page() || self::INDEX !== self::mode() ) {
			return '';
		}
		$url = self::index_url( self::text() );

		// Somewhere wp_safe_redirect() won't go would end up in wp-admin.
		return '' !== $url && '' !== wp_validate_redirect( $url, '' ) && self::found()['total'] ? Site_Search_Preview::keep( $url ) : '';
	}

	/**
	 * The recipe index with a search filled in.
	 *
	 * @param string $search Search text.
	 * @return string Unescaped URL; '' without a published index.
	 */
	private static function index_url( $search ) {
		$page = self::index_page();

		return $page ? add_query_arg( Recipe_Index::PARAM . 'q', rawurlencode( $search ), get_permalink( $page ) ) : '';
	}

	/**
	 * For the recipe index, when it stands in for the theme's results: the same
	 * search of everything.
	 *
	 * @param string $search Search text.
	 * @return string Unescaped URL; '' when searches don't go to the index.
	 */
	public static function everything_url( $search ) {
		return '' !== $search && self::INDEX === self::mode()
			? add_query_arg(
				[
					's'              => rawurlencode( $search ),
					self::EVERYTHING => 1,
				],
				home_url( '/' )
			) : '';
	}

	/**
	 * Get ready to print the recipes above the theme's results.
	 */
	private static function place() {
		// In the head, so nothing moves once the recipes arrive.
		add_action( 'wp_enqueue_scripts', [ __CLASS__, 'enqueue' ] );

		if ( function_exists( 'wp_is_block_theme' ) && wp_is_block_theme() ) {
			add_filter( 'render_block_core/query', [ __CLASS__, 'before_query_block' ], 10, 2 );
			return;
		}

		foreach ( self::PLACES as $hook => $priority ) {
			add_action( $hook, [ __CLASS__, 'hold' ], $priority, 0 );
		}
		add_action( 'loop_start', [ __CLASS__, 'output_in_loop' ] );
		add_action( 'loop_no_results', [ __CLASS__, 'output_in_loop' ] );
		add_action( 'get_footer', [ __CLASS__, 'release' ], 10, 0 );
	}

	/**
	 * @return bool Whether the recipes are on this page.
	 */
	public static function has_printed() {
		return self::$printed;
	}

	/**
	 * Where a block theme's search page is edited.
	 *
	 * @return string Unescaped URL; '' for other themes, or without permission.
	 */
	private static function template_url() {
		if ( ! function_exists( 'wp_is_block_theme' ) || ! wp_is_block_theme() || ! current_user_can( 'edit_theme_options' ) ) {
			return '';
		}
		foreach ( [ 'search', 'index' ] as $name ) {
			$template = get_block_template( get_stylesheet() . '//' . $name );
			if ( $template ) {
				return admin_url( 'site-editor.php?postType=wp_template&postId=' . rawurlencode( $template->id ) . '&canvas=edit' );
			}
		}
		return '';
	}

	/**
	 * Load the stylesheet when there are recipes to show.
	 */
	public static function enqueue() {
		if ( self::found()['total'] || Site_Search_Preview::is_on() ) {
			wp_enqueue_style( Recipe_Index::ASSETS );
		}
	}

	/**
	 * Block themes: above the block that lists the search's results.
	 *
	 * @param string $html  Rendered block.
	 * @param array  $block Block.
	 * @return string
	 */
	public static function before_query_block( $html, $block ) {
		global $_wp_current_template_content;

		// Placed by hand somewhere in the template: leave it there.
		if ( empty( $block['attrs']['query']['inherit'] ) || has_block( self::BLOCK, (string) $_wp_current_template_content ) || has_shortcode( (string) $_wp_current_template_content, self::SHORTCODE ) ) {
			return $html;
		}
		return self::render() . $html;
	}

	/**
	 * Classic themes: keep the recipes until the results start, so they can go
	 * under a title the theme prints in between. Kadence and GeneratePress do.
	 */
	public static function hold() {
		$html = self::render();
		if ( '' === $html ) {
			return;
		}
		self::$held = $html;
		ob_start( [ __CLASS__, 'add_held' ] );
		self::$held_level = ob_get_level();
	}

	/**
	 * Print what hold() kept. If something else is still buffering, that
	 * happens when it is done.
	 */
	public static function release() {
		if ( '' !== self::$held && ob_get_level() === self::$held_level ) {
			ob_end_flush();
		}
	}

	/**
	 * Output buffer callback, however the buffer ends.
	 *
	 * @param string $html What the theme printed since hold().
	 * @return string With the recipes under its title, or first when there is none.
	 */
	public static function add_held( $html ) {
		$recipes    = self::$held;
		self::$held = '';
		if ( '' === $recipes ) {
			return $html;
		}

		$at    = 0;
		$title = stripos( $html, '</h1>' );
		if ( false !== $title ) {
			$at = $title + strlen( '</h1>' );
			// All of the header the title is in.
			$before = strtolower( substr( $html, 0, $at ) );
			$end    = stripos( $html, '</header>', $at );
			if ( false !== $end && substr_count( $before, '<header' ) > substr_count( $before, '</header>' ) ) {
				$at = $end + strlen( '</header>' );
			}
		}
		return substr( $html, 0, $at ) . $recipes . substr( $html, $at );
	}

	/**
	 * Classic themes without a place of their own: where the results start.
	 *
	 * @param \WP_Query $query Query being looped over.
	 */
	public static function output_in_loop( $query ) {
		// Before the head is done, someone is only reading the posts.
		if ( $query->is_main_query() && did_action( 'wp_head' ) && ! doing_action( 'wp_head' ) ) {
			self::release();
			echo self::render(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Recipe_Index_View
		}
	}

	/**
	 * The matching recipes, once per page. Also the block and the shortcode.
	 *
	 * @return string '' anywhere but in a search with matching recipes.
	 */
	public static function render() {
		if ( self::$printed || ! self::is_search_page() || self::STRIP !== self::mode() ) {
			return '';
		}
		$sample = Site_Search_Preview::sample( self::text() );
		if ( ! $sample && ! self::found()['total'] ) {
			return '';
		}
		self::$printed = true;
		wp_enqueue_style( Recipe_Index::ASSETS );

		$pages = self::pages();
		$page  = self::index_page();

		return Recipe_Index::strip( self::text(), self::found(), self::index_url( self::text() ), $page ? $pages[ $page ] : [], $sample );
	}

	/**
	 * The page that holds the recipe index.
	 *
	 * @return int Page ID; 0 when no published page has one.
	 */
	public static function index_page() {
		$pages  = self::pages();
		$chosen = (int) Settings::get_setting( self::SETTING_PAGE );

		return isset( $pages[ $chosen ] ) ? $chosen : (int) key( $pages );
	}

	/**
	 * Pages anyone can open that hold a recipe index, oldest first.
	 *
	 * @return array<int,array> Index settings by page ID.
	 */
	public static function pages() {
		global $wpdb;

		$pages = get_transient( self::PAGES_TRANSIENT );
		if ( is_array( $pages ) ) {
			return $pages;
		}

		$pages = [];
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- cached below
		$posts = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_content FROM {$wpdb->posts} WHERE post_type = 'page' AND post_status = 'publish' AND post_password = ''
				AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s) ORDER BY ID LIMIT 500",
				'%' . $wpdb->esc_like( '<!-- wp:' . Recipe_Index::BLOCK ) . '%',
				'%' . $wpdb->esc_like( '[' . Recipe_Index::SHORTCODE ) . '%',
				// It can be inside a synced pattern.
				'%' . $wpdb->esc_like( '<!-- wp:block ' ) . '%'
			)
		);
		foreach ( (array) $posts as $post ) {
			$attributes = Recipe_Index::attributes_in( $post->post_content );
			if ( null !== $attributes && (int) get_option( 'page_for_posts' ) !== (int) $post->ID ) {
				$pages[ (int) $post->ID ] = $attributes;
			}
		}
		set_transient( self::PAGES_TRANSIENT, $pages, DAY_IN_SECONDS );

		return $pages;
	}

	/**
	 * @param int      $post_id Post ID.
	 * @param \WP_Post $post    Post.
	 */
	public static function on_post_change( $post_id, $post ) {
		if ( $post && in_array( $post->post_type, [ 'page', 'wp_block' ], true ) ) {
			delete_transient( self::PAGES_TRANSIENT );
		}
	}

	/**
	 * @param mixed $setting Saved setting.
	 * @return mixed $setting, unchanged.
	 */
	public static function on_setting_saved( $setting ) {
		$saved = (array) $setting;
		if ( isset( $saved['slug'], $saved['value'] ) && self::SETTING === $saved['slug'] && self::THEME !== $saved['value'] && ! Recipe_Index_Table::is_ready() ) {
			Recipe_Index_Table::prepare_later();
		}
		return $setting;
	}

	/**
	 * Register the settings screen's route.
	 */
	public static function register_route() {
		register_rest_route(
			Recipe_Index::API,
			self::ROUTE,
			[
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ __CLASS__, 'rest_status' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'admin' ],
				],
				[
					'methods'             => \WP_REST_Server::CREATABLE,
					'callback'            => [ __CLASS__, 'rest_add_index' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'admin' ],
					'args'                => [
						'page' => [
							'type'              => 'integer',
							'default'           => 0,
							'minimum'           => 0,
							'validate_callback' => 'rest_validate_request_arg',
						],
					],
				],
			]
		);
	}

	/**
	 * REST: what the settings screen needs to know about this site.
	 *
	 * @return \WP_REST_Response
	 */
	public static function rest_status() {
		$pages = [];
		foreach ( array_keys( self::pages() ) as $id ) {
			$pages[] = self::page_info( $id );
		}

		return rest_ensure_response(
			[
				'plugin'   => self::other_plugin(),
				'pages'    => $pages,
				'page'     => self::index_page(),
				'choices'  => $pages ? [] : self::page_choices(),
				'preview'  => Site_Search_Preview::info(),
				'template' => self::template_url(),
			]
		);
	}

	/**
	 * @param int $id Page ID.
	 * @return array { id: int, title: string, url: string, edit: string }
	 */
	private static function page_info( $id ) {
		$title = html_entity_decode( wp_strip_all_tags( get_the_title( $id ) ), ENT_QUOTES, 'UTF-8' );

		return [
			'id'    => $id,
			'title' => '' === $title ? __( '(no title)', 'mediavine-create' ) : $title,
			'url'   => (string) get_permalink( $id ),
			'edit'  => (string) get_edit_post_link( $id, 'raw' ),
		];
	}

	/**
	 * Published pages the index can be added to. Page builders keep their pages
	 * elsewhere, so what Create adds to those wouldn't show.
	 *
	 * @return array[]
	 */
	private static function page_choices() {
		$pages = [];
		foreach ( get_posts(
			[
				'post_type'      => 'page',
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => self::MAX_CHOICES,
				'orderby'        => 'title',
				'order'          => 'ASC',
			]
		) as $page ) {
			if ( self::can_add_to( $page ) ) {
				$pages[] = self::page_info( $page->ID );
			}
		}
		return $pages;
	}

	/**
	 * @param \WP_Post|null $page Page.
	 * @return bool
	 */
	private static function can_add_to( $page ) {
		return $page && 'page' === $page->post_type && 'publish' === $page->post_status && '' === $page->post_password
			&& (int) get_option( 'page_for_posts' ) !== $page->ID && current_user_can( 'edit_post', $page->ID )
			&& ! get_post_meta( $page->ID, '_elementor_edit_mode', true ) && 'on' !== get_post_meta( $page->ID, '_et_pb_use_builder', true )
			&& ! get_post_meta( $page->ID, '_fl_builder_enabled', true );
	}

	/**
	 * REST: publish a page with the recipe index, or add it to the end of a
	 * page. Then remember that page.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public static function rest_add_index( \WP_REST_Request $request ) {
		if ( ! Recipe_Index::is_available() ) {
			return new \WP_Error( 'cre_site_search_unavailable', __( 'Your plan doesn’t include the Recipe Index.', 'mediavine-create' ), [ 'status' => 403 ] );
		}

		$block = '<!-- wp:' . Recipe_Index::BLOCK . ' /-->';
		if ( $request['page'] ) {
			$page = get_post( $request['page'] );
			if ( ! self::can_add_to( $page ) ) {
				return new \WP_Error( 'cre_site_search_page', __( 'Create can’t add the Recipe Index to that page. Pick another one.', 'mediavine-create' ), [ 'status' => 400 ] );
			}
			if ( null === Recipe_Index::attributes_in( $page->post_content ) ) {
				// One block would stop WordPress from making paragraphs of a page written without them.
				$is_classic = '' !== trim( $page->post_content ) && ! has_blocks( $page->post_content );
				$id         = wp_update_post(
					wp_slash(
						[
							'ID'           => $page->ID,
							'post_content' => rtrim( $page->post_content ) . "\n\n" . ( $is_classic ? '[' . Recipe_Index::SHORTCODE . ']' : $block ),
						]
					),
					true
				);
			} else {
				$id = $page->ID;
			}
		} else {
			if ( ! current_user_can( 'publish_pages' ) ) {
				return new \WP_Error( 'cre_site_search_page', __( 'You can’t publish pages on this site. Ask an administrator to do this.', 'mediavine-create' ), [ 'status' => 403 ] );
			}
			$id = wp_insert_post(
				[
					'post_type'    => 'page',
					'post_status'  => 'publish',
					'post_title'   => __( 'Recipes', 'mediavine-create' ),
					'post_content' => $block,
				],
				true
			);
		}
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		Settings::update_setting( self::SETTING_PAGE, (string) $id );

		return self::rest_status();
	}
}
