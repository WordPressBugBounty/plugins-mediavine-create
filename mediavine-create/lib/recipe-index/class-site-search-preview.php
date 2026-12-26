<?php
namespace Mediavine\Create;

use Mediavine\Settings;

/**
 * The settings screen's preview of Site Search: a real search of the site, with
 * the choices on the screen instead of the saved ones.
 *
 * Only for people who manage the site, on a signed link. It is the one place
 * where the plan isn't checked, so a choice can be looked at before upgrading.
 */
class Site_Search_Preview {

	/** URL parameter that marks a preview, and what its nonce is for. */
	const ARG = 'cre_search_preview';

	/** Search to start with, by site; looked up at most once a day. */
	const EXAMPLE_TRANSIENT = 'cre_site_search_example';

	/** Most ingredients to try for that. */
	const EXAMPLE_TRIES = 4;

	/**
	 * Whether this page is a preview.
	 *
	 * @var bool
	 */
	private static $is_on = false;

	/**
	 * Hook up.
	 */
	public static function init() {
		// Users are known by now, and nothing has searched yet.
		add_action( 'init', [ __CLASS__, 'start' ], 5 );
	}

	/**
	 * @return bool Whether this page is a preview.
	 */
	public static function is_on() {
		return self::$is_on;
	}

	/**
	 * Use the choices in the address for this page. Nothing is saved.
	 */
	public static function start() {
		if ( empty( $_GET[ self::ARG ] ) || is_admin() || ! current_user_can( 'manage_options' )
			|| ! wp_verify_nonce( sanitize_key( wp_unslash( $_GET[ self::ARG ] ) ), self::ARG ) ) {
			return;
		}
		self::$is_on = true;

		self::pretend( Creations::$settings_group . '_enhanced_search', ! empty( $_GET['ssp_inside'] ) );
		foreach ( [
			'ssp_mode'  => Site_Search::SETTING,
			'ssp_count' => Site_Search::SETTING_COUNT,
			'ssp_page'  => Site_Search::SETTING_PAGE,
		] as $name => $slug ) {
			self::pretend( $slug, Site_Search::sanitize( $slug, isset( $_GET[ $name ] ) ? sanitize_key( wp_unslash( $_GET[ $name ] ) ) : '' ) );
		}
		if ( Site_Search::THEME !== Site_Search::saved_mode() ) {
			// On a plan without it, nobody has needed the table yet.
			Recipe_Index_Table::prepare( 3.0 );
		}

		nocache_headers();
		add_filter( 'show_admin_bar', '__return_false' ); // phpcs:ignore WordPressVIPMinimum.UserExperience.AdminBarRemoval.RemovalDetected -- Only inside the settings screen's frame.
		add_action( 'template_redirect', [ __CLASS__, 'show_index_without_page' ], 4 );
		add_action( 'wp_footer', [ __CLASS__, 'report' ] );
	}

	/**
	 * @param string $slug  Setting slug.
	 * @param mixed  $value Its value for the rest of this page.
	 */
	private static function pretend( $slug, $value ) {
		$setting        = Settings::get_settings( $slug );
		$setting        = is_object( $setting ) ? clone $setting : (object) [ 'slug' => $slug ];
		$setting->value = $value;

		Settings::$slugged_settings[ $slug ] = $setting;
	}

	/**
	 * The same preview somewhere else, for a search that moves on.
	 *
	 * @param string $url Unescaped URL.
	 * @return string Unescaped URL.
	 */
	public static function keep( $url ) {
		if ( ! self::$is_on ) {
			return $url;
		}
		$args = [];
		foreach ( [ self::ARG, 'ssp_inside', 'ssp_mode', 'ssp_count', 'ssp_page' ] as $name ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- start() checked it
			$args[ $name ] = isset( $_GET[ $name ] ) ? sanitize_key( wp_unslash( $_GET[ $name ] ) ) : '';
		}
		return add_query_arg( $args, $url );
	}

	/**
	 * What readers would get from a Recipe Index page the site doesn't have yet.
	 */
	public static function show_index_without_page() {
		$search = self::search_text();
		if ( ! is_search() || Site_Search::INDEX !== Site_Search::mode() || Site_Search::index_page() || ! Recipe_Index::matches( $search, 1 )['total'] ) {
			return;
		}
		$_GET[ Recipe_Index::PARAM . 'q' ] = wp_slash( $search );

		// First, so its styles are in the head.
		$index = do_blocks( '<!-- wp:' . Recipe_Index::BLOCK . ' /-->' );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
	<meta charset="<?php bloginfo( 'charset' ); ?>">
	<meta name="viewport" content="width=device-width">
	<?php wp_head(); ?>
</head>
<body>
	<main style="max-width:1200px;margin:auto;padding:32px 24px">
		<h1><?php esc_html_e( 'Recipes', 'mediavine-create' ); ?></h1>
		<?php echo $index; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in Recipe_Index_View ?>
	</main>
	<?php wp_footer(); ?>
</body>
</html>
		<?php
		exit;
	}

	/**
	 * @return string What is searched for, on the results or on the index they led to. Not escaped.
	 */
	private static function search_text() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput -- start() checked it; cleaned by sanitize()
		$text = isset( $_GET['s'] ) ? wp_unslash( $_GET['s'] ) : ( isset( $_GET[ Recipe_Index::PARAM . 'q' ] ) ? wp_unslash( $_GET[ Recipe_Index::PARAM . 'q' ] ) : '' );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput

		return Recipe_Index_Query::sanitize( [ 'q' => is_string( $text ) ? $text : '' ] )['q'];
	}

	/**
	 * Tell the settings screen what this search finds.
	 */
	public static function report() {
		$text    = self::search_text();
		$recipes = Site_Search::THEME === Site_Search::mode() ? 0 : ( self::sample( $text ) ? 1 : Recipe_Index::matches( $text, 1 )['total'] );

		echo '<template id="cre-search-preview"'
			. ' data-plain="' . (int) self::count_posts( $text, false ) . '"'
			. ' data-inside="' . (int) self::count_posts( $text, true ) . '"'
			. ' data-recipes="' . (int) $recipes . '"'
			. ' data-shown="' . ( Site_Search::has_printed() ? '1' : '0' ) . '"'
			. ' data-sample="' . ( self::has_no_recipes() ? '1' : '0' ) . '"></template>';
	}

	/**
	 * How many posts a search of the site finds.
	 *
	 * @param string $text   Search text.
	 * @param bool   $inside Whether to look inside cards.
	 * @return int
	 */
	private static function count_posts( $text, $inside ) {
		$slug = Creations::$settings_group . '_enhanced_search';
		$was  = Settings::get_setting( $slug );
		self::pretend( $slug, $inside );
		add_filter( 'mv_test_is_main_query', '__return_true' );
		$query = new \WP_Query(
			[
				's'                      => $text,
				'post_status'            => 'publish',
				'posts_per_page'         => 1,
				'fields'                 => 'ids',
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			]
		);
		remove_filter( 'mv_test_is_main_query', '__return_true' );
		self::pretend( $slug, $was );

		return (int) $query->found_posts;
	}

	/**
	 * @return bool Whether readers can't open any recipe on this site yet.
	 */
	private static function has_no_recipes() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- on the settings screen only
		return ! $wpdb->get_var( "SELECT 1 FROM {$wpdb->prefix}mv_creations WHERE type = 'recipe' AND canonical_post_id > 0 LIMIT 1" );
	}

	/**
	 * Made-up recipes for a site that has none.
	 *
	 * @param string $text Search text.
	 * @return array[] As Recipe_Index_Query::recipes(); none outside a preview or when the site has recipes.
	 */
	public static function sample( $text ) {
		if ( ! self::$is_on || '' === $text || ! self::has_no_recipes() ) {
			return [];
		}
		$recipes = [];
		foreach ( [
			[ __( 'Lemon Roast Chicken', 'mediavine-create' ), 75, 4.9, 212 ],
			[ __( 'Chicken Noodle Soup', 'mediavine-create' ), 45, 4.8, 164 ],
			[ __( 'Creamy Chicken Pasta', 'mediavine-create' ), 30, 4.7, 98 ],
			[ __( 'Chicken Tacos', 'mediavine-create' ), 25, 4.8, 131 ],
			[ __( 'Chicken Pot Pie', 'mediavine-create' ), 90, 4.6, 77 ],
			[ __( 'Honey Garlic Chicken', 'mediavine-create' ), 35, 4.7, 143 ],
			[ __( 'Chicken Caesar Salad', 'mediavine-create' ), 20, 4.5, 58 ],
			[ __( 'Chicken Fried Rice', 'mediavine-create' ), 20, 4.8, 119 ],
		] as $id => $recipe ) {
			if ( false !== stripos( $recipe[0], $text ) ) {
				$recipes[] = [
					'id'           => $id,
					'url'          => home_url( '/' ),
					'title'        => $recipe[0],
					'description'  => '',
					'image'        => 0,
					'category'     => 0,
					'time'         => $recipe[1] * MINUTE_IN_SECONDS,
					'rating'       => $recipe[2],
					'rating_count' => $recipe[3],
				];
			}
		}
		return $recipes;
	}

	/**
	 * For the settings screen: where previews are, and a search to start with.
	 *
	 * @return array { url: string, example: string }
	 */
	public static function info() {
		return [
			'url'     => add_query_arg( self::ARG, wp_create_nonce( self::ARG ), home_url( '/' ) ),
			'example' => self::example(),
		];
	}

	/**
	 * An ingredient that only turns up when a search looks inside cards, so
	 * the difference shows.
	 *
	 * @return string
	 */
	private static function example() {
		$example = get_transient( self::EXAMPLE_TRANSIENT );
		if ( is_string( $example ) && '' !== $example ) {
			return $example;
		}

		/* translators: a word to search recipes for, found in the made-up recipes such as "Chicken Noodle Soup" */
		$example = __( 'chicken', 'mediavine-create' );
		if ( ! self::has_no_recipes() && Recipe_Index_Table::is_ready() ) {
			// Salt is in everything, and nobody searches for it.
			$most        = max( 2, Recipe_Index_Query::filters()['total'] / 4 );
			$ingredients = array_filter(
				Recipe_Index_Query::ingredients(),
				static function ( $ingredient ) use ( $most ) {
					return $ingredient[1] <= $most;
				}
			);
			foreach ( array_slice( $ingredients, 0, self::EXAMPLE_TRIES ) as $ingredient ) {
				$name = html_entity_decode( $ingredient[0], ENT_QUOTES, 'UTF-8' );
				if ( self::count_posts( $name, true ) > self::count_posts( $name, false ) ) {
					$example = $name;
					break;
				}
			}
			set_transient( self::EXAMPLE_TRANSIENT, $example, DAY_IN_SECONDS );
		}
		return $example;
	}
}
