<?php
namespace Mediavine\Create;

/**
 * HTML for the recipe index. The page, the REST route and the editor
 * preview all use it, so they can't drift apart.
 *
 * Without JavaScript, links and one GET form do everything. Filter buttons are
 * submit buttons rather than links, so search engines don't follow every mix.
 */
class Recipe_Index_View {

	/** Fewest recipes worth a row of their own. */
	const MIN_ROW = 4;

	/** Recipes looked up for a row, to choose from. */
	const ROW_POOL = 60;

	/** Fewest results worth narrowing. */
	const MIN_NARROW = 6;

	/** Most courses in the row of photos. */
	const MAX_TILES = 12;

	/** Common ingredients to tap. */
	const POPULAR = 8;

	/** Cuisines shown before "Show all". */
	const FIRST_CHOICES = 8;

	/** @var array Values from Recipe_Index_Query::sanitize(). */
	private $args;

	/** @var array { design, per_page, sort, plain, missed } */
	private $config;

	/** @var array Result of Recipe_Index_Config::resolve(). */
	private $design;

	/** @var string ID of the form, for the controls outside it. */
	private $form_id;

	/** @var string Page address without a search; '' makes links relative, for the script to complete. */
	private $base_url;

	/** @var array Result of Recipe_Index_Query::search(). */
	private $result;

	/** @var array|null Counts by filter and value, given the other filters. */
	private $facets;

	/** @var array[] Rows of recipes and course photos, by piece. */
	private $lists = [];

	/** @var array[]|null See automatic(). */
	private $auto;

	/** @var int Photos written so far. The first few are in view, so they don't wait. */
	private $photos = 0;

	/**
	 * @param array  $args     Values from Recipe_Index_Query::sanitize().
	 * @param array  $config   Publisher's choices.
	 * @param array  $result   Result of Recipe_Index_Query::search().
	 * @param string $base_url Page address without a search.
	 */
	public function __construct( array $args, array $config, array $result, $base_url ) {
		$this->args     = $args;
		$this->config   = $config;
		$this->design   = $config['design'];
		$this->result   = $result;
		$this->base_url = $base_url;
		$this->form_id  = wp_unique_id( 'cre-ri-' );
	}

	/**
	 * The whole search page.
	 *
	 * @param string $wrapper  Escaped attributes for the outer element.
	 * @param string $endpoint REST route URL.
	 * @return string
	 */
	public function page( $wrapper, $endpoint ) {
		$style = self::star_color();
		if ( $this->config['plain'] ) {
			return '<div ' . $wrapper . '><div class="cre-ri-inner"' . $style . '>' . $this->bar() . $this->results_region() . '</div></div>';
		}

		$panel = $this->panel();
		$side  = '' !== $panel && 'side' === $this->design['pieces']['search']['filters'];
		$this->load_lists();

		$html  = '<div ' . $wrapper . '>';
		$html .= '<div class="cre-ri-inner' . ( $side ? ' cre-ri-has-side' : '' ) . '"' . $style
			. ' data-cre-ri data-endpoint="' . esc_url( $endpoint ) . '"'
			. ' data-design="' . self::exact( Recipe_Index_Config::sanitize( $this->design_for_results() ) ) . '"'
			. ( $this->has_browse() ? ' data-browses="1"' : '' )
			. ' data-close="' . esc_attr__( 'Close', 'mediavine-create' ) . '"'
			. ' data-state="' . self::exact( (string) wp_json_encode( $this->state() ) ) . '">';
		$html .= $this->form() . '<div class="cre-ri-layout">' . $panel . '<div class="cre-ri-main">';
		foreach ( $this->design['rows'] as $id ) {
			$html .= $this->piece( $id, '' !== $panel );
		}
		return $html . '</div></div></div></div>';
	}

	/**
	 * The first matching recipes, to go above the theme's own search results.
	 *
	 * @param string $url    Where "See all" goes; '' for nowhere.
	 * @param bool   $wide   Whether to ask the theme for its wide width.
	 * @param array  $sample Made-up recipes to show instead.
	 * @return string
	 */
	public function strip( $url, $wide, array $sample = [] ) {
		/* translators: 1: "24 recipes" 2: what the reader searched for */
		$title   = sprintf( __( '%1$s for “%2$s”', 'mediavine-create' ), $this->count_label( $sample ? count( $sample ) : $this->result['total'] ), $this->args['q'] );
		$recipes = $sample ? array_slice( $sample, 0, (int) Site_Search::sanitize( Site_Search::SETTING_COUNT, \Mediavine\Settings::get_setting( Site_Search::SETTING_COUNT ) ) ) : Recipe_Index_Query::recipes( $this->result['ids'] );

		return $recipes ? '<div class="cre-ri cre-ri-strip' . ( $wide ? ' alignwide' : '' ) . '"><div class="cre-ri-inner"' . self::star_color() . '><section class="cre-ri-results" aria-label="' . esc_attr__( 'Recipes', 'mediavine-create' ) . '">'
			. '<div class="cre-ri-row-head"><h2 class="cre-ri-heading">' . esc_html( $title ) . '</h2>'
			. ( '' === $url || $this->result['total'] <= count( $recipes ) ? '' : '<a href="' . esc_url( $url ) . '" rel="nofollow">' . esc_html__( 'See all', 'mediavine-create' ) . '</a>' )
			. '</div><ul class="cre-ri-items" role="list" tabindex="0">' . $this->items( $recipes, 'grid' ) . '</ul></section></div></div>' : '';
	}

	/**
	 * @return string Style attribute with the color of the cards' stars.
	 */
	private static function star_color() {
		$star = sanitize_hex_color( '#' . ltrim( (string) \Mediavine\Settings::get_setting( 'mv_create_secondary_color' ), '#' ) );

		return $star ? ' style="--cre-ri-star:' . esc_attr( $star ) . '"' : '';
	}

	/**
	 * Every section of the page on its own, for the block editor to arrange.
	 *
	 * @return array { pieces: HTML by section ID, '' when there is nothing to show; panel: the side list; heading: what the results are called; missing: why sections are hidden, by ID, and kinds not in use would be }
	 */
	public function drawn() {
		$this->load_lists();

		$panel   = $this->panel();
		$missing = self::missing( $this->design );
		$pieces  = [];
		foreach ( $this->design['rows'] as $id ) {
			$kind = Recipe_Index_Config::kind( $id );
			switch ( $kind ) {
				case 'search':
					$html = $this->search_box( '' !== $panel );
					break;
				case 'results':
					$html = $this->bar() . $this->results_region();
					break;
				case 'quick':
					$html = '' === $this->quick() ? '' : $this->piece( $id, false );
					break;
				case 'courses':
					$html = 'names' === $this->design['pieces']['courses']['look'] && '' === $this->course_names() ? '' : $this->piece( $id, false );
					break;
				default:
					$html = $this->piece( $id, false );
			}
			$pieces[ $id ] = $html;
			if ( '' === $html ) {
				$missing[ $id ] = self::reason( $kind, $this->design['pieces'][ $id ] );
			} elseif ( 'search' !== $kind && 'results' !== $kind ) {
				unset( $missing[ $id ] );
			}
		}

		return [
			'pieces'  => $pieces,
			'panel'   => $panel,
			'heading' => $this->lists ? __( 'All recipes', 'mediavine-create' ) : '',
			'missing' => $missing,
		];
	}

	/**
	 * What the script swaps in after a search.
	 *
	 * @return array
	 */
	public function update() {
		$counts = [];
		if ( ! $this->config['plain'] ) {
			foreach ( Recipe_Index_Config::panel_filters( $this->design ) as $filter ) {
				foreach ( $this->facets()[ $filter ] as $value => $count ) {
					$counts[ $filter . ':' . $value ] = $count;
				}
			}
		}

		return [
			'html'   => $this->results(),
			'status' => $this->status(),
			'show'   => $this->show_label(),
			'parts'  => $this->config['plain'] ? (object) [] : array_filter(
				[
					'quick'   => Recipe_Index_Config::has( $this->design, 'quick' ) ? $this->quick() : null,
					'courses' => Recipe_Index_Config::has( $this->design, 'courses' ) && 'names' === $this->design['pieces']['courses']['look'] ? $this->course_names() : null,
					'chosen'  => $this->chosen(),
					'with'    => $this->has_ingredients() ? $this->picked( 'with' ) : null,
					'without' => $this->has_ingredients() && 'show' === $this->design['pieces']['ingredients']['without'] ? $this->picked( 'without' ) : null,
				],
				'is_string'
			),
			'counts' => (object) $counts,
			'total'  => $this->result['total'],
			'page'   => $this->result['page'],
			'pages'  => $this->result['pages'],
		];
	}

	/**
	 * "24 recipes for “chicken”", read out when it changes.
	 *
	 * @return string Plain text.
	 */
	public function status() {
		$result = $this->result;
		$text   = $this->count_label( $result['total'] );
		$picks  = count( $this->args['with'] );
		if ( $result['close'] ) {
			if ( '' === $this->args['q'] ) {
				/* translators: %s: number of ingredients */
				$none = sprintf( __( 'No recipe uses all %s ingredients.', 'mediavine-create' ), number_format_i18n( $picks ) );
			} elseif ( $picks ) {
				$none = __( 'No recipe has everything you asked for.', 'mediavine-create' );
			} else {
				/* translators: %s: what the reader searched for */
				$none = sprintf( __( 'No recipe matches all of “%s”.', 'mediavine-create' ), $this->args['q'] );
			}
			/* translators: 1: a sentence, such as "No recipe uses all 3 ingredients." 2: "24 recipes" */
			$text = sprintf( __( '%1$s Closest first: %2$s', 'mediavine-create' ), $none, $text );
		} elseif ( '' !== $result['instead'] ) {
			/* translators: 1: what the reader searched for 2: "24 recipes" 3: the same words, spelled right */
			$text = sprintf( __( 'Nothing for “%1$s”. Showing %2$s for “%3$s”', 'mediavine-create' ), $this->args['q'], $text, $result['instead'] );
		} elseif ( '' !== $this->args['q'] ) {
			/* translators: 1: "24 recipes" 2: what the reader searched for */
			$text = sprintf( __( '%1$s for “%2$s”', 'mediavine-create' ), $text, $this->args['q'] );
		} elseif ( $picks > 1 && $result['total'] ) {
			/* translators: 1: "24 recipes" 2: number of ingredients */
			$text = sprintf( __( '%1$s with all %2$s ingredients', 'mediavine-create' ), $text, number_format_i18n( $picks ) );
		}
		if ( $this->config['missed'] ) {
			/* translators: %s: "24 recipes" */
			$text = sprintf( __( 'Search isn’t available right now. Here is the full list: %s', 'mediavine-create' ), $text );
		}
		if ( $result['page'] > 1 && ! $this->is_menu() ) {
			/* translators: 1: "24 recipes" 2: page number 3: number of pages */
			$text = sprintf( __( '%1$s, page %2$s of %3$s', 'mediavine-create' ), $text, number_format_i18n( $result['page'] ), number_format_i18n( $result['pages'] ) );
		}
		return $text;
	}

	/**
	 * Whether results are grouped by course: the menu, until the reader opens
	 * one course or asks for a page of the plain list.
	 *
	 * @param array $args   Values from Recipe_Index_Query::sanitize().
	 * @param array $design Result of Recipe_Index_Config::resolve().
	 * @return bool
	 */
	public static function is_grouped( array $args, array $design ) {
		return 'menu' === $design['pieces']['results']['look'] && ! $args['page'] && ! $args['course'] && count( Recipe_Index_Query::filters()['courses'] ) > 1;
	}

	/**
	 * Kinds of section this site has too little for, and why.
	 *
	 * @param array $design Result of Recipe_Index_Config::resolve().
	 * @return string[] Reason by kind.
	 */
	private static function missing( array $design ) {
		$choices = Recipe_Index_Query::filters();
		$pieces  = $design['pieces'];
		$reasons = [];
		$offers  = [
			'course'  => count( $choices['courses'] ) > 1,
			'cuisine' => count( $choices['cuisines'] ) > 1,
			'diet'    => (bool) $choices['diets'],
			'time'    => (bool) $choices['times'],
			'rating'  => (bool) $choices['ratings'],
		];
		$filters = [
			'search' => array_fill_keys( Recipe_Index_Config::panel_filters( $design ), 'show' ),
			'quick'  => array_intersect( $pieces['quick'], [ 'show' ] ),
		];
		foreach ( $filters as $piece => $shown ) {
			if ( 'search' === $piece && 'none' === $pieces['search']['filters'] ) {
				continue;
			}
			if ( ! $shown ) {
				$reasons[ $piece ] = 'quick' === $piece ? __( 'Hidden: turn on at least one filter.', 'mediavine-create' ) : __( 'Filters are hidden: turn on at least one.', 'mediavine-create' );
			} elseif ( ! array_filter( array_intersect_key( $offers, $shown ) ) ) {
				$reasons[ $piece ] = __( 'Filters are hidden: your recipes don’t have details to filter by yet. Add a category, cuisine, diet or time to your cards.', 'mediavine-create' );
			}
		}
		if ( ! $offers['course'] && 'menu' === $pieces['results']['look'] ) {
			$reasons['results'] = __( 'Shown as one list: grouping needs at least two different categories on your cards.', 'mediavine-create' );
		}

		$has = [
			'ingredients' => count( Recipe_Index_Query::ingredients() ) >= self::MIN_ROW,
			'courses'     => $offers['course'],
			'row_time'    => $choices['timed'],
			'row_loved'   => $choices['rated'] >= self::MIN_ROW,
			'row_new'     => $choices['total'] >= self::MIN_ROW,
			'row_diet'    => $offers['diet'],
			'row_course'  => (bool) $choices['courses'],
		];
		foreach ( array_keys( $has, false, true ) as $kind ) {
			$reasons[ $kind ] = self::reason( $kind, $pieces[ $kind ] );
		}

		return $reasons;
	}

	/**
	 * Why a section shows nothing.
	 *
	 * @param string $kind    Kind of section.
	 * @param array  $options Its options.
	 * @return string
	 */
	private static function reason( $kind, array $options ) {
		$needs = [
			/* translators: %s: number of recipes */
			'row_time'   => __( 'Hidden: needs at least %s recipes this quick, with a total time.', 'mediavine-create' ),
			/* translators: %s: number of recipes */
			'row_loved'  => __( 'Hidden: needs at least %s recipes with enough ratings.', 'mediavine-create' ),
			/* translators: %s: number of recipes */
			'row_new'    => __( 'Hidden: needs at least %s published recipes.', 'mediavine-create' ),
			/* translators: %s: number of recipes */
			'row_diet'   => __( 'Hidden: needs at least %s recipes with a diet no other section shows.', 'mediavine-create' ),
			/* translators: %s: number of recipes */
			'row_course' => __( 'Hidden: needs at least %s recipes in a course no other section shows.', 'mediavine-create' ),
		];
		if ( isset( $needs[ $kind ] ) ) {
			if ( ! empty( $options['diet'] ) ) {
				/* translators: %s: number of recipes */
				$needs[ $kind ] = __( 'Hidden: needs at least %s recipes with this diet.', 'mediavine-create' );
			} elseif ( ! empty( $options['course'] ) ) {
				/* translators: %s: number of recipes */
				$needs[ $kind ] = __( 'Hidden: needs at least %s recipes in this course.', 'mediavine-create' );
			}
			return sprintf( $needs[ $kind ], number_format_i18n( self::MIN_ROW ) );
		}
		$reasons = [
			'ingredients' => __( 'Hidden: your published recipes don’t have enough ingredients yet.', 'mediavine-create' ),
			'courses'     => __( 'Hidden: your recipes need at least two different categories.', 'mediavine-create' ),
			'row_picks'   => empty( $options['recipes'] ) ? __( 'Empty: choose some recipes for it.', 'mediavine-create' ) : __( 'Hidden: none of these recipes can be opened by readers.', 'mediavine-create' ),
		];

		return isset( $reasons[ $kind ] ) ? $reasons[ $kind ] : __( 'Hidden: your recipes don’t have enough details for this yet.', 'mediavine-create' );
	}

	/**
	 * One section of the page.
	 *
	 * @param string $piece     Section ID.
	 * @param bool   $has_panel Whether there is a filter panel to open.
	 * @return string
	 */
	private function piece( $piece, $has_panel ) {
		switch ( $piece ) {
			case 'search':
				return $this->search_box( $has_panel );
			case 'ingredients':
				return $this->ingredients();
			case 'quick':
				return '<div class="cre-ri-quick" role="group" aria-label="' . esc_attr__( 'Quick filters', 'mediavine-create' ) . '" data-cre-part="quick">' . $this->quick() . '</div>';
			case 'courses':
				return 'names' === $this->design['pieces']['courses']['look']
					? '<div class="cre-ri-follow"><nav class="cre-ri-names" aria-label="' . esc_attr__( 'Courses', 'mediavine-create' ) . '" data-cre-part="courses">' . $this->course_names() . '</nav>' . $this->follow_search() . '</div>'
					: $this->course_photos();
			case 'results':
				$html = $this->lists ? '<h2 class="cre-ri-heading cre-ri-all" data-cre-browse>' . esc_html__( 'All recipes', 'mediavine-create' ) . '</h2>' : '';
				return $html . '<div class="cre-ri-chosen" data-cre-part="chosen">' . $this->chosen() . '</div>' . $this->bar() . $this->results_region();
			default:
				return $this->recipe_row( $piece );
		}
	}

	/**
	 * Whether the reader narrowed the list.
	 *
	 * @return bool
	 */
	private function is_filtered() {
		return '' !== $this->args['q'] || $this->args['with'] || $this->args['without'] || $this->args['course'] || $this->args['cuisine'] || $this->args['diet'] || $this->args['time'] || $this->args['rating'];
	}

	/**
	 * Whether results are grouped by course right now.
	 *
	 * @return bool
	 */
	private function is_menu() {
		return ! $this->config['plain'] && ! $this->result['close'] && self::is_grouped( $this->args, $this->design );
	}

	/**
	 * The reader's choices as they are written in the address.
	 *
	 * @return array<string,string>
	 */
	private function state() {
		$state = [];
		foreach ( Recipe_Index::CHOICES as $key ) {
			$value         = $this->args[ $key ];
			$state[ $key ] = is_array( $value ) ? implode( ',', $value ) : ( $value ? (string) $value : ( '0' === $value ? '0' : '' ) );
		}
		if ( $this->args['sort'] === $this->config['sort'] ) {
			$state['sort'] = '';
		}
		$state['page'] = $this->args['page'] ? (string) $this->args['page'] : '';

		return $state;
	}

	/**
	 * What the search route needs to draw results the same way. The recipes to
	 * browse aren't part of them, and could make the address too long.
	 *
	 * @return array A design in the shape it is saved in.
	 */
	private function design_for_results() {
		$rows = Recipe_Index_Config::recipe_rows( $this->design );

		return [
			'preset'  => $this->design['preset'],
			'changes' => [
				'rows'   => array_values( array_diff( $this->design['rows'], array_keys( $rows ) ) ),
				'pieces' => array_diff_key( $this->design['pieces'], $rows, array_flip( Recipe_Index_Config::RECIPE_ROWS ) ),
			],
		];
	}

	/**
	 * Fetch the rows of recipes and course photos in one go. Only for a reader
	 * who hasn't searched yet: they make way for results.
	 */
	private function load_lists() {
		if ( $this->is_filtered() || $this->args['page'] ) {
			return;
		}

		$pieces = $this->design['pieces'];
		$auto   = $this->automatic();
		$wanted = [];
		foreach ( Recipe_Index_Config::recipe_rows( $this->design ) as $id => $kind ) {
			$options = array_merge( $pieces[ $id ], isset( $auto[ $id ] ) ? $auto[ $id ] : [] );
			if ( 'row_picks' === $kind ) {
				$wanted[ $id ] = [ 'picks' => wp_parse_id_list( $options['recipes'] ) ];
				continue;
			}
			$args = [ 'sort' => 'row_new' === $kind || ( isset( $options['first'] ) && 'new' === $options['first'] ) ? 'newest' : 'rating' ];
			if ( 'row_loved' === $kind ) {
				$args += [
					'rank' => $options['rank'],
					'min'  => (int) $options['min'],
				];
			}
			foreach ( [ 'time', 'diet', 'course' ] as $filter ) {
				if ( isset( $options[ $filter ] ) && ( '' !== $options[ $filter ] || 'row_new' !== $kind ) ) {
					$args[ $filter ] = $options[ $filter ];
				}
			}
			if ( ! in_array( '', $args, true ) ) {
				// More than it shows, so recipes in other rows can be skipped.
				$wanted[ $id ] = [
					'args'  => $args,
					'limit' => self::ROW_POOL,
				];
			}
		}
		if ( Recipe_Index_Config::has( $this->design, 'courses' ) && 'photos' === $pieces['courses']['look'] ) {
			$wanted['courses'] = [
				'args'     => [ 'sort' => 'rating' ],
				'sections' => 3,
			];
		}
		if ( ! $wanted ) {
			return;
		}
		$lists = Recipe_Index_Table::quietly(
			function () use ( $wanted ) {
				return Recipe_Index_Query::lists( $wanted, [ $this, 'without_repeats' ] );
			}
		);

		$this->lists = array_filter( $lists ? $lists : [] );
		if ( count( Recipe_Index_Query::filters()['courses'] ) < 2 ) {
			unset( $this->lists['courses'] );
		}
	}

	/**
	 * What rows left for Create to choose show: the biggest course or diet
	 * that no other row shows.
	 *
	 * @return array[] Options by section ID.
	 */
	private function automatic() {
		if ( null !== $this->auto ) {
			return $this->auto;
		}
		$filters = Recipe_Index_Query::filters();
		$sources = [
			'row_diet'   => [ 'diet', $filters['diets'] ],
			'row_course' => [ 'course', wp_list_pluck( $filters['courses'], 'slug' ) ],
		];

		$this->auto = [];
		$rows       = Recipe_Index_Config::recipe_rows( $this->design );
		foreach ( $sources as $kind => $source ) {
			list( $option, $values ) = $source;
			$ids  = array_keys( $rows, $kind, true );
			$free = array_diff( $values, wp_list_pluck( array_intersect_key( $this->design['pieces'], array_flip( $ids ) ), $option ) );
			foreach ( $ids as $id ) {
				$chosen = $this->design['pieces'][ $id ][ $option ];
				// A course or diet the site no longer has leaves the row out.
				$this->auto[ $id ] = [ $option => '' === $chosen ? (string) array_shift( $free ) : ( in_array( $chosen, $values, true ) ? $chosen : '' ) ];
			}
		}

		return $this->auto;
	}

	/**
	 * Choose what each row shows, skipping recipes in rows above it and those
	 * picked by hand. On a small site, repeats beat an empty row.
	 *
	 * @param array[] $lists Card IDs by section ID, best first.
	 * @return array[]
	 */
	public function without_repeats( array $lists ) {
		$rows = Recipe_Index_Config::recipe_rows( $this->design );
		$seen = [];
		foreach ( array_keys( $rows, 'row_picks', true ) as $id ) {
			$seen += array_flip( isset( $lists[ $id ] ) ? $lists[ $id ] : [] );
		}
		foreach ( $rows as $id => $kind ) {
			if ( 'row_picks' === $kind || ! isset( $lists[ $id ] ) ) {
				continue;
			}
			$count = (int) $this->design['pieces'][ $id ]['count'];
			$fresh = array_filter( $lists[ $id ], static function ( $card ) use ( $seen ) {
				return ! isset( $seen[ $card ] );
			} );
			$shown = array_slice( count( $fresh ) >= self::MIN_ROW ? $fresh : $lists[ $id ], 0, $count );
			$lists[ $id ] = count( $shown ) >= self::MIN_ROW ? $shown : [];
			$seen        += array_flip( $lists[ $id ] );
		}

		return $lists;
	}

	/**
	 * Whether the design has recipes to browse, shown now or not.
	 *
	 * @return bool
	 */
	private function has_browse() {
		return Recipe_Index_Config::recipe_rows( $this->design ) || Recipe_Index_Config::has( $this->design, 'courses' ) && 'photos' === $this->design['pieces']['courses']['look'];
	}

	/**
	 * Escape an attribute that must come back letter for letter. esc_attr()
	 * leaves text such as "&quot;" alone, which would break JSON.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function exact( $text ) {
		return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * The form itself holds only what isn't on screen; every control names it.
	 *
	 * @return string
	 */
	private function form() {
		$hidden = [];
		// Submitting a GET form drops the address's own query, which plain permalinks (?page_id=2) need.
		wp_parse_str( (string) wp_parse_url( $this->base_url, PHP_URL_QUERY ), $hidden );
		$panel = Recipe_Index_Config::panel_filters( $this->design );
		foreach ( $this->state() as $key => $value ) {
			if ( '' !== $value && in_array( $key, Recipe_Index_Config::FILTERS, true ) && ! in_array( $key, $panel, true ) ) {
				$hidden[ Recipe_Index::PARAM . $key ] = $value;
			}
		}

		if ( $this->has_ingredients() ) {
			// Lists, because what the reader types is added to them.
			foreach ( [ 'with', 'without' ] as $key ) {
				if ( $this->args[ $key ] ) {
					$hidden[ Recipe_Index::PARAM . $key . '[]' ] = implode( ',', $this->args[ $key ] );
				}
			}
		}

		$html = '<form id="' . esc_attr( $this->form_id ) . '" class="cre-ri-form" method="get" action="' . esc_url( $this->base_url ) . '">';
		foreach ( $hidden as $name => $value ) {
			if ( is_string( $value ) ) {
				$html .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
			}
		}
		// Enter presses a form's first button; without this one that could be a filter.
		return $html . '<button type="submit" class="cre-ri-sr" tabindex="-1" aria-hidden="true">' . esc_html__( 'Search', 'mediavine-create' ) . '</button></form>';
	}

	/**
	 * @param bool $has_panel Whether there is a filter panel to open.
	 * @return string
	 */
	private function search_box( $has_panel ) {
		return '<div class="cre-ri-search" role="search"><div class="cre-ri-field">' . $this->search_field() . '</div>' . ( $has_panel ? $this->open_button() : '' ) . '</div>';
	}

	/**
	 * @return string
	 */
	private function open_button() {
		return '<a class="cre-ri-open" href="#' . esc_attr( $this->form_id ) . '-panel">' . self::icon( 'filters' ) . '<span>' . esc_html__( 'Filters', 'mediavine-create' ) . '</span></a>';
	}

	/**
	 * @return string
	 */
	private function search_field() {
		$id    = $this->form_id . '-q';
		$form  = ' form="' . esc_attr( $this->form_id ) . '"';
		$html  = '<label class="cre-ri-sr" for="' . esc_attr( $id ) . '">' . esc_html__( 'Search by recipe or ingredient', 'mediavine-create' ) . '</label>';
		$html .= '<input class="cre-ri-input" type="search" id="' . esc_attr( $id ) . '"' . $form . ' name="cre_q" value="' . self::exact( $this->args['q'] ) . '" maxlength="' . esc_attr( Recipe_Index_Query::MAX_SEARCH_LENGTH ) . '" autocomplete="off" enterkeyhint="search" placeholder="' . esc_attr__( 'Recipe or ingredient', 'mediavine-create' ) . '">';
		$html .= '<button class="cre-ri-submit" type="submit"' . $form . ' aria-label="' . esc_attr__( 'Search', 'mediavine-create' ) . '">' . self::icon( 'search' ) . '</button>';

		return $html;
	}

	/**
	 * The search again, at the end of the line of courses. The script shows it
	 * while that line follows the reader down the page.
	 *
	 * @return string
	 */
	private function follow_search() {
		$id = $this->form_id . '-find';

		return '<div class="cre-ri-find" hidden><button type="button" class="cre-ri-find-open" aria-expanded="false" aria-controls="' . esc_attr( $id ) . '" aria-label="' . esc_attr__( 'Search', 'mediavine-create' ) . '">' . self::icon( 'search' ) . '</button>'
			. '<div class="cre-ri-find-box">' . self::icon( 'search' ) . '<label class="cre-ri-sr" for="' . esc_attr( $id ) . '">' . esc_html__( 'Search by recipe or ingredient', 'mediavine-create' ) . '</label>'
			. '<input class="cre-ri-input" type="search" id="' . esc_attr( $id ) . '" value="' . self::exact( $this->args['q'] ) . '" maxlength="' . esc_attr( Recipe_Index_Query::MAX_SEARCH_LENGTH ) . '" autocomplete="off" enterkeyhint="search" placeholder="' . esc_attr__( 'Recipe or ingredient', 'mediavine-create' ) . '">'
			. '<button type="button" class="cre-ri-find-close" aria-label="' . esc_attr__( 'Close search', 'mediavine-create' ) . '">' . esc_html__( 'Close', 'mediavine-create' ) . '</button></div></div>';
	}

	/**
	 * Whether readers can pick ingredients here.
	 *
	 * @return bool
	 */
	private function has_ingredients() {
		return Recipe_Index_Config::has( $this->design, 'ingredients' ) && count( Recipe_Index_Query::ingredients() ) >= self::MIN_ROW;
	}

	/**
	 * Ingredients to cook with, and to leave out.
	 *
	 * @return string
	 */
	private function ingredients() {
		if ( ! $this->has_ingredients() ) {
			return '';
		}
		$options = $this->design['pieces']['ingredients'];
		$title   = '' === $options['title'] ? __( 'What do you have?', 'mediavine-create' ) : $options['title'];

		list( $such_as, $such_as_without ) = self::examples();

		$html = '<section class="cre-ri-pantry" aria-label="' . esc_attr( $title ) . '"><h2 class="cre-ri-heading">' . esc_html( $title ) . '</h2>'
			. $this->picker( 'with', __( 'Add an ingredient you have', 'mediavine-create' ), $such_as )
			. '<div class="cre-ri-picked" data-cre-part="with">' . $this->picked( 'with' ) . '</div>';
		if ( 'show' === $options['without'] ) {
			$html .= '<details class="cre-ri-leave"' . ( $this->args['without'] ? ' open' : '' ) . '><summary>' . esc_html__( 'Leave something out', 'mediavine-create' ) . '</summary>'
				. $this->picker( 'without', __( 'Add an ingredient to leave out', 'mediavine-create' ), $such_as_without )
				. '<div class="cre-ri-picked" data-cre-part="without">' . $this->picked( 'without' ) . '</div>'
				. '<p class="cre-ri-caution">' . esc_html__( 'This only checks the names in the ingredient list and can miss some. If you have an allergy, read the whole recipe and every label.', 'mediavine-create' ) . '</p></details>';
		}
		return $html . '</section>';
	}

	/**
	 * What the empty boxes suggest typing: ingredients this site's recipes use
	 * most. Short, plain names only, so they fit and read well in a sentence.
	 *
	 * @return string[] For the box of ingredients to have, and the one to leave out.
	 */
	private static function examples() {
		$names = [];
		foreach ( array_diff_key( Recipe_Index_Query::ingredients(), array_flip( Recipe_Index_Ingredients::STAPLES ) ) as $info ) {
			list( $name, $recipes ) = $info;
			if ( $recipes < 2 || count( $names ) > 2 ) {
				break;
			}
			// Not "butter or peanut butter".
			$is_new = ! array_filter(
				$names,
				static function ( $other ) use ( $name ) {
					return false !== strpos( $name, $other ) || false !== strpos( $other, $name );
				}
			);
			if ( $is_new && preg_match( '/^\p{L}[\p{L}\p{M} \'’-]{1,11}$/u', $name ) ) {
				$names[] = $name;
			}
		}

		return [
			/* translators: 1 and 2: ingredients, such as "eggs" and "rice" */
			isset( $names[1] ) ? sprintf( __( 'Such as %1$s or %2$s', 'mediavine-create' ), $names[0], $names[1] ) : __( 'Such as eggs or rice', 'mediavine-create' ),
			/* translators: %s: an ingredient, such as "mushrooms" */
			isset( $names[2] ) ? sprintf( __( 'Such as %s', 'mediavine-create' ), $names[2] ) : __( 'Such as mushrooms', 'mediavine-create' ),
		];
	}

	/**
	 * A box to type an ingredient in. The script adds suggestions.
	 *
	 * @param string $key         'with' or 'without'.
	 * @param string $label       Text for screen readers.
	 * @param string $placeholder Text inside.
	 * @return string
	 */
	private function picker( $key, $label, $placeholder ) {
		$id   = $this->form_id . '-' . $key;
		$form = ' form="' . esc_attr( $this->form_id ) . '"';

		return '<div class="cre-ri-picker" data-cre-picker="' . esc_attr( $key ) . '" data-none="' . esc_attr__( 'No recipes here use that', 'mediavine-create' )
			/* translators: %s: number of ingredients */
			. '" data-full="' . esc_attr( sprintf( __( 'You can pick up to %s', 'mediavine-create' ), number_format_i18n( Recipe_Index_Query::MAX_PICKS ) ) ) . '" data-max="' . esc_attr( Recipe_Index_Query::MAX_PICKS ) . '">'
			. '<label class="cre-ri-sr" for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label>'
			. '<input class="cre-ri-input" type="text" id="' . esc_attr( $id ) . '"' . $form . ' name="cre_' . esc_attr( $key ) . '[]" maxlength="60" autocomplete="off" autocapitalize="none" enterkeyhint="done" placeholder="' . esc_attr( $placeholder ) . '">'
			. '<button class="cre-ri-chip cre-ri-pick" type="submit"' . $form . '>' . esc_html__( 'Add', 'mediavine-create' ) . '</button>'
			// For the script to show a pick with before its recipes are here.
			. '<template>' . $this->tag( $key, '%s', '%s' ) . '</template></div>';
	}

	/**
	 * An ingredient picked, to remove.
	 *
	 * @param string $key   'with' or 'without'.
	 * @param string $value Ingredient key.
	 * @param string $name  Ingredient name.
	 * @return string
	 */
	private function tag( $key, $value, $name ) {
		/* translators: %s: an ingredient the reader leaves out, such as "peanuts" */
		$text = 'with' === $key ? $name : sprintf( __( 'No %s', 'mediavine-create' ), $name );
		/* translators: %s: a filter, such as "Vegan" */
		return $this->button( $key, $value, $text, 'cre-ri-tag', null, sprintf( __( 'Remove %s', 'mediavine-create' ), $text ) );
	}

	/**
	 * Ingredients picked, each removable, then common ones to tap.
	 *
	 * @param string $key 'with' or 'without'.
	 * @return string
	 */
	private function picked( $key ) {
		$html = '';
		foreach ( $this->args[ $key ] as $value ) {
			$html .= $this->tag( $key, $value, self::ingredient_name( $value ) );
		}
		if ( 'with' === $key && count( $this->args['with'] ) < Recipe_Index_Query::MAX_PICKS && 'show' === $this->design['pieces']['ingredients']['popular'] ) {
			$common = array_diff_key( Recipe_Index_Query::ingredients(), array_flip( array_merge( Recipe_Index_Ingredients::STAPLES, $this->args['with'], $this->args['without'] ) ) );
			$html  .= '<div class="cre-ri-scroll" role="group" aria-label="' . esc_attr__( 'Common ingredients', 'mediavine-create' ) . '">';
			foreach ( array_slice( $common, 0, self::POPULAR, true ) as $value => $info ) {
				/* translators: %s: an ingredient, such as "eggs" */
				$html .= $this->button( $key, $value, '+ ' . $info[0], 'cre-ri-add', null, sprintf( __( 'Add %s', 'mediavine-create' ), $info[0] ) );
			}
			$html .= '</div>';
		}
		return $html;
	}

	/**
	 * @param string $key Ingredient key.
	 * @return string
	 */
	private static function ingredient_name( $key ) {
		$known = Recipe_Index_Query::ingredients();

		return isset( $known[ $key ] ) ? $known[ $key ][0] : str_replace( '-', ' ', rawurldecode( $key ) );
	}

	/**
	 * Every filter as a checklist. Beside the results when there is room and
	 * the publisher wants that; otherwise opened by the Filters button.
	 *
	 * @return string '' when there is nothing to filter by.
	 */
	private function panel() {
		$labels = $this->labels();
		$groups = '';
		foreach ( Recipe_Index_Config::panel_filters( $this->design ) as $filter ) {
			$groups .= $labels[ $filter ]['choices'] ? $this->filter_group( $filter, $labels[ $filter ] ) : '';
		}
		if ( '' === $groups ) {
			return '';
		}

		return '<div class="cre-ri-panel" id="' . esc_attr( $this->form_id ) . '-panel" role="group" aria-label="' . esc_attr__( 'Filters', 'mediavine-create' ) . '">'
			. '<div class="cre-ri-groups">' . $groups . '</div>'
			. '<div class="cre-ri-foot"><a class="cre-ri-clear" href="' . esc_url( $this->url( array_fill_keys( Recipe_Index_Config::panel_filters( $this->design ), '' ) ) ) . '" data-cre-clear="filters" rel="nofollow">' . esc_html__( 'Clear filters', 'mediavine-create' ) . '</a>'
			. '<button type="submit" class="cre-ri-show wp-element-button" form="' . esc_attr( $this->form_id ) . '">' . esc_html( $this->show_label() ) . '</button></div></div>';
	}

	/**
	 * @param string $filter Filter key.
	 * @param array  $info   Its entry in labels().
	 * @return string
	 */
	private function filter_group( $filter, array $info ) {
		$single = 'time' === $filter;
		$counts = $this->facets()[ $filter ];
		$chosen = array_map( 'strval', array_filter( (array) $this->args[ $filter ] ) );
		$name   = Recipe_Index::PARAM . $filter . ( $single || 'rating' === $filter ? '' : '[]' );
		$items  = [];

		if ( $single ) {
			$items[] = '<label class="cre-ri-check"><input type="radio" form="' . esc_attr( $this->form_id ) . '" name="' . esc_attr( $name ) . '" value=""' . checked( ! $chosen, true, false ) . '><span>' . esc_html__( 'Any', 'mediavine-create' ) . '</span></label>';
		}
		foreach ( $info['choices'] as $value => $label ) {
			$value = (string) $value;
			$count = isset( $counts[ $value ] ) ? $counts[ $value ] : 0;
			$is_on = in_array( $value, $chosen, true );
			if ( 'rating' === $filter ) {
				/* translators: %s: number of stars, such as 4.5 */
				$label = sprintf( __( '%s stars and up', 'mediavine-create' ), number_format_i18n( (float) $value, 1 ) );
			} elseif ( $single ) {
				// The heading says "Ready in".
				$label = self::time( (int) $value * 60 );
			}
			$items[] = '<label class="cre-ri-check"><input type="' . ( $single ? 'radio' : 'checkbox' ) . '" form="' . esc_attr( $this->form_id ) . '" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"' . checked( $is_on, true, false ) . disabled( ! $count && ! $is_on, true, false ) . '>'
				. '<span>' . esc_html( $label ) . '</span>'
				. ( $single ? '' : ' <span class="cre-ri-n" data-cre-n="' . esc_attr( $filter . ':' . $value ) . '">' . esc_html( number_format_i18n( $count ) ) . '</span>' ) . '</label>';
		}

		$html = implode( '', array_slice( $items, 0, self::FIRST_CHOICES ) );
		$rest = array_slice( $items, self::FIRST_CHOICES );
		if ( $rest ) {
			$html .= '<details class="cre-ri-rest"' . ( strpos( implode( '', $rest ), " checked='checked'" ) ? ' open' : '' ) . '><summary>'
				/* translators: %s: number of extra choices */
				. esc_html( sprintf( __( '%s more', 'mediavine-create' ), number_format_i18n( count( $rest ) ) ) ) . '</summary>' . implode( '', $rest ) . '</details>';
		}

		return '<fieldset class="cre-ri-group cre-ri-group-' . esc_attr( $filter ) . '"><legend>' . esc_html( $info['label'] ) . '</legend>' . $html . '</fieldset>';
	}

	/**
	 * Every filter with its name and the values this site has recipes for.
	 *
	 * @return array<string,array{label:string,choices:array}>
	 */
	private function labels() {
		$choices = Recipe_Index_Query::filters();
		$times   = [];
		foreach ( $choices['times'] as $minutes ) {
			/* translators: %s: a length of time, such as "30 min" */
			$times[ $minutes ] = sprintf( __( 'Up to %s', 'mediavine-create' ), self::time( $minutes * 60 ) );
		}
		$diets = [];
		foreach ( $choices['diets'] as $diet ) {
			$diets[ $diet ] = Recipe_Index_Query::diet_labels()[ $diet ];
		}

		return [
			'time'    => [
				'label'   => __( 'Ready in', 'mediavine-create' ),
				'choices' => $times,
			],
			// One course or cuisine gives the reader nothing to pick between.
			'course'  => [
				'label'   => __( 'Course', 'mediavine-create' ),
				'choices' => count( $choices['courses'] ) > 1 ? wp_list_pluck( $choices['courses'], 'name', 'slug' ) : [],
			],
			'diet'    => [
				'label'   => __( 'Diet', 'mediavine-create' ),
				'choices' => $diets,
			],
			'rating'  => [
				'label'   => __( 'Rating', 'mediavine-create' ),
				'choices' => $choices['ratings'] ? [ Recipe_Index_Query::TOP_RATING => __( 'Top rated', 'mediavine-create' ) ] : [],
			],
			'cuisine' => [
				'label'   => __( 'Cuisine', 'mediavine-create' ),
				'choices' => count( $choices['cuisines'] ) > 1 ? wp_list_pluck( $choices['cuisines'], 'name', 'slug' ) : [],
			],
		];
	}

	/**
	 * @return array See Recipe_Index_Query::facets().
	 */
	private function facets() {
		if ( null === $this->facets ) {
			$this->facets = Recipe_Index_Query::facets( $this->result['mix'], $this->args );
		}
		return $this->facets;
	}

	/**
	 * A button that adds or removes one filter value.
	 *
	 * @param string   $filter Filter key, or 'q'.
	 * @param string   $value  Value.
	 * @param string   $text   Visible text.
	 * @param string   $class  CSS class.
	 * @param int|null $count  Recipes it leads to.
	 * @param string   $label  Text for screen readers, when it differs.
	 * @return string
	 */
	private function button( $filter, $value, $text, $class, $count = null, $label = '' ) {
		$is_on = in_array( (string) $value, array_map( 'strval', (array) $this->args[ $filter ] ), true );

		return '<button type="submit" form="' . esc_attr( $this->form_id ) . '" name="cre_set" value="' . esc_attr( $filter . ':' . $value ) . '" class="cre-ri-chip ' . esc_attr( $class ) . '"'
			. ( 'cre-ri-toggle' === $class ? ' aria-pressed="' . ( $is_on ? 'true' : 'false' ) . '"' . disabled( 0 === $count && ! $is_on, true, false ) : '' )
			. ( '' === $label ? '' : ' aria-label="' . esc_attr( $label ) . '"' ) . '>' . esc_html( $text )
			. ( null === $count || 'cre-ri-toggle' === $class ? '' : ' <span class="cre-ri-n">' . esc_html( number_format_i18n( $count ) ) . '</span>' )
			. ( 'cre-ri-tag' === $class ? self::icon( 'close' ) : '' ) . '</button>';
	}

	/**
	 * @return string
	 */
	private function quick() {
		$labels = $this->labels();
		$facets = $this->facets();
		$shown  = $this->design['pieces']['quick'];
		$picks  = [
			'time'    => array_intersect_key( $labels['time']['choices'], [ 30 => 1 ] ),
			'rating'  => $labels['rating']['choices'],
			'diet'    => array_slice( $labels['diet']['choices'], 0, 3, true ),
			'cuisine' => array_slice( $labels['cuisine']['choices'], 0, 5, true ),
		];

		$html = '';
		foreach ( $picks as $filter => $values ) {
			foreach ( 'show' === $shown[ $filter ] ? $values : [] as $value => $label ) {
				$html .= $this->button( $filter, $value, $label, 'cre-ri-toggle', isset( $facets[ $filter ][ $value ] ) ? $facets[ $filter ][ $value ] : 0 );
			}
		}
		return $html;
	}

	/**
	 * What the reader chose, each removable, and the best ways to narrow it.
	 *
	 * @return string
	 */
	private function chosen() {
		if ( ! $this->is_filtered() ) {
			return '';
		}
		$html = '';
		foreach ( $this->chosen_values() as $choice ) {
			/* translators: %s: a filter, such as "Vegan" */
			$html .= $this->button( $choice[0], $choice[1], $choice[2], 'cre-ri-tag', null, sprintf( __( 'Remove %s', 'mediavine-create' ), $choice[2] ) );
		}
		if ( $html ) {
			$html = '<div class="cre-ri-tags">' . $html . '</div>';
		}

		return $html . ( 'show' === $this->design['pieces']['results']['narrow'] ? $this->narrow() : '' );
	}

	/**
	 * @return array[] [ filter, value, label ]
	 */
	private function chosen_values() {
		$labels = $this->labels();
		$chosen = [];
		foreach ( Recipe_Index_Config::FILTERS as $filter ) {
			foreach ( array_filter( (array) $this->args[ $filter ] ) as $value ) {
				$label = isset( $labels[ $filter ]['choices'][ $value ] ) ? $labels[ $filter ]['choices'][ $value ] : '';
				if ( '' === $label ) {
					$label = 'diet' === $filter ? Recipe_Index_Query::diet_labels()[ $value ] : ( 'time' === $filter ? self::time( $value * 60 ) : str_replace( '-', ' ', rawurldecode( $value ) ) );
				}
				$chosen[] = [ $filter, (string) $value, $label ];
			}
		}
		return $chosen;
	}

	/**
	 * The filter values that split these results most evenly.
	 *
	 * @return string
	 */
	private function narrow() {
		$total = $this->result['total'];
		if ( $total < self::MIN_NARROW ) {
			return '';
		}
		$labels = $this->labels();
		$found  = [];
		foreach ( Recipe_Index_Query::facets( $this->result['mix'], $this->args, true ) as $filter => $counts ) {
			if ( $this->args[ $filter ] ) {
				continue;
			}
			foreach ( $counts as $value => $count ) {
				if ( $count > 1 && $count < $total && isset( $labels[ $filter ]['choices'][ $value ] ) ) {
					$found[] = [ abs( $count - $total * 0.4 ), $filter, (string) $value, $labels[ $filter ]['choices'][ $value ], $count ];
				}
			}
		}
		if ( ! $found ) {
			return '';
		}
		sort( $found );

		$html = '<div class="cre-ri-narrow" role="group" aria-label="' . esc_attr__( 'Narrow it down', 'mediavine-create' ) . '"><span class="cre-ri-narrow-label" aria-hidden="true">' . esc_html__( 'Narrow it down', 'mediavine-create' ) . '</span><div class="cre-ri-scroll">';
		foreach ( array_slice( $found, 0, 7 ) as $item ) {
			$html .= $this->button( $item[1], $item[2], $item[3], 'cre-ri-add', $item[4] );
		}
		return $html . '</div></div>';
	}

	/**
	 * Courses as photos, each from one of its best-rated recipes.
	 *
	 * @return string
	 */
	private function course_photos() {
		if ( empty( $this->lists['courses'] ) ) {
			return '';
		}
		$facets = $this->facets()['course'];
		$used   = [];
		$html   = '';
		foreach ( array_slice( Recipe_Index_Query::filters()['courses'], 0, self::MAX_TILES ) as $course ) {
			$image = 0;
			foreach ( isset( $this->lists['courses'][ $course['id'] ] ) ? $this->lists['courses'][ $course['id'] ] : [] as $recipe ) {
				if ( $recipe['image'] && ( ! $image || isset( $used[ $image ] ) ) ) {
					$image = $recipe['image'];
				}
			}
			$used[ $image ] = true;
			$html          .= '<li><a href="' . esc_url( $this->url( [ 'course' => $course['slug'] ] ) ) . '" rel="nofollow" data-cre-go="' . esc_attr( 'course=' . rawurlencode( $course['slug'] ) ) . '"><span class="cre-ri-photo">' . $this->photo( $image, 'tile' ) . '</span>'
				. '<span class="cre-ri-tile-name">' . esc_html( $course['name'] ) . '</span> <span class="cre-ri-n">' . esc_html( number_format_i18n( isset( $facets[ $course['slug'] ] ) ? $facets[ $course['slug'] ] : 0 ) ) . '</span></a></li>';
		}

		return '<nav class="cre-ri-tiles" aria-label="' . esc_attr__( 'Courses', 'mediavine-create' ) . '" data-cre-browse><ul role="list">' . $html . '</ul></nav>';
	}

	/**
	 * Courses as a line of links: to their section of the menu, or to their recipes.
	 *
	 * @return string
	 */
	private function course_names() {
		$courses = Recipe_Index_Query::filters()['courses'];
		if ( count( $courses ) < 2 ) {
			return '';
		}
		$counts = $this->facets()['course'];
		$menu   = $this->is_menu();
		$html   = '<ul role="list">';
		if ( ! $menu ) {
			$html .= '<li><a href="' . esc_url( $this->url( [ 'course' => '' ] ) ) . '" rel="nofollow" data-cre-go="course="' . ( $this->args['course'] ? '' : ' aria-current="true"' ) . '>' . esc_html__( 'All', 'mediavine-create' ) . '</a></li>';
		}
		foreach ( array_slice( $courses, 0, Recipe_Index_Query::MAX_SECTIONS ) as $course ) {
			$count = isset( $counts[ $course['slug'] ] ) ? $counts[ $course['slug'] ] : 0;
			$text  = esc_html( $course['name'] ) . ' <span class="cre-ri-n">' . esc_html( number_format_i18n( $count ) ) . '</span>';
			if ( ! $count ) {
				$html .= '<li><span class="cre-ri-off">' . $text . '</span></li>';
			} elseif ( $menu ) {
				$html .= '<li><a href="#cre-ri-course-' . (int) $course['id'] . '">' . $text . '</a></li>';
			} else {
				$html .= '<li><a href="' . esc_url( $this->url( [ 'course' => $course['slug'] ] ) ) . '" rel="nofollow" data-cre-go="' . esc_attr( 'course=' . rawurlencode( $course['slug'] ) ) . '"' . ( in_array( $course['slug'], $this->args['course'], true ) ? ' aria-current="true"' : '' ) . '>' . $text . '</a></li>';
			}
		}
		return $html . '</ul>';
	}

	/**
	 * A row of recipes to browse, scrolled sideways.
	 *
	 * @param string $piece Piece key.
	 * @return string
	 */
	private function recipe_row( $piece ) {
		if ( empty( $this->lists[ $piece ] ) ) {
			return '';
		}
		$options = $this->design['pieces'][ $piece ];
		$auto    = $this->automatic();
		$options = array_merge( $options, isset( $auto[ $piece ] ) ? $auto[ $piece ] : [] );
		$title   = $options['title'];
		$more    = [ 'sort' => isset( $options['first'] ) && 'new' === $options['first'] ? 'newest' : 'rating' ];
		$courses = wp_list_pluck( Recipe_Index_Query::filters()['courses'], 'name', 'slug' );
		switch ( Recipe_Index_Config::kind( $piece ) ) {
			case 'row_time':
				/* translators: %s: a length of time, such as "30 minutes" */
				$title = $title ? $title : sprintf( __( 'Ready in %s', 'mediavine-create' ), Recipe_Index_Config::pieces()['row_time']['options']['time']['values'][ $options['time'] ] );
				$more += [ 'time' => $options['time'] ];
				break;
			case 'row_loved':
				$title = $title ? $title : __( 'Readers’ favorites', 'mediavine-create' );
				$more += [ 'page' => 1 ];
				break;
			case 'row_new':
				$more = [ 'sort' => 'newest' ];
				if ( '' === $options['course'] ) {
					$title = $title ? $title : __( 'New recipes', 'mediavine-create' );
					$more += [ 'page' => 1 ];
				} else {
					/* translators: %s: a course, such as "Dinner" */
					$title = $title ? $title : sprintf( __( 'New in %s', 'mediavine-create' ), $courses[ $options['course'] ] );
					$more += [ 'course' => $options['course'] ];
				}
				break;
			case 'row_diet':
				$title = $title ? $title : Recipe_Index_Query::diet_labels()[ $options['diet'] ];
				$more += [ 'diet' => $options['diet'] ];
				break;
			case 'row_course':
				$title = $title ? $title : $courses[ $options['course'] ];
				$more += [ 'course' => $options['course'] ];
				break;
			case 'row_picks':
				$title = $title ? $title : __( 'Our picks', 'mediavine-create' );
				$more  = [];
				break;
		}
		if ( isset( $more['sort'] ) && $more['sort'] === $this->config['sort'] ) {
			unset( $more['sort'] );
		}

		return '<section class="cre-ri-row" data-cre-browse aria-label="' . esc_attr( $title ) . '"><div class="cre-ri-row-head"><h2 class="cre-ri-heading">' . esc_html( $title ) . '</h2>'
			. ( $more ? '<a href="' . esc_url( $this->url( $more ) ) . '" rel="nofollow" data-cre-go="' . esc_attr( http_build_query( $more, '', '&' ) ) . '">' . esc_html__( 'See all', 'mediavine-create' ) . '<span class="cre-ri-sr">: ' . esc_html( $title ) . '</span></a>' : '' ) . '</div>'
			. '<ul class="cre-ri-items" role="list" tabindex="0" aria-label="' . esc_attr( $title ) . '">' . $this->items( $this->lists[ $piece ], 'grid' ) . '</ul></section>';
	}

	/**
	 * The count and order menu above the results.
	 *
	 * @return string
	 */
	private function bar() {
		return '<div class="cre-ri-bar"><div class="cre-ri-status" role="status">' . esc_html( $this->status() ) . '</div>'
			. ( $this->config['plain'] ? '' : '<a class="cre-ri-clear" href="' . esc_url( $this->url( [] ) ) . '" data-cre-clear rel="nofollow"' . ( $this->is_filtered() ? '' : ' hidden' ) . '>' . esc_html__( 'Clear all', 'mediavine-create' ) . '</a>' )
			. ( $this->config['plain'] || 'hide' === $this->design['pieces']['results']['sorting'] ? '' : $this->sorts() ) . '</div>';
	}

	/**
	 * @return string
	 */
	private function sorts() {
		$choices = Recipe_Index_Query::filters();
		$sorts   = [
			'newest' => __( 'Newest', 'mediavine-create' ),
			'rating' => __( 'Top rated', 'mediavine-create' ),
			'quick'  => __( 'Quickest', 'mediavine-create' ),
			'title'  => __( 'A to Z', 'mediavine-create' ),
		];
		if ( ! $choices['rated'] && 'rating' !== $this->config['sort'] ) {
			unset( $sorts['rating'] );
		}
		if ( ! $choices['timed'] && 'quick' !== $this->config['sort'] ) {
			unset( $sorts['quick'] );
		}

		$html = '<select form="' . esc_attr( $this->form_id ) . '" class="cre-ri-sort" name="cre_sort" aria-label="' . esc_attr__( 'Sort by', 'mediavine-create' ) . '">';
		foreach ( $sorts as $value => $text ) {
			$html .= '<option value="' . esc_attr( $value === $this->config['sort'] ? '' : $value ) . '"' . selected( $value, $this->args['sort'], false ) . '>' . esc_html( $text ) . '</option>';
		}
		return $html . '</select>';
	}

	/**
	 * @return string
	 */
	private function results_region() {
		return '<div class="cre-ri-results" role="region" tabindex="-1" aria-label="' . esc_attr__( 'Recipes', 'mediavine-create' ) . '">' . $this->results() . '</div>';
	}

	/**
	 * The results, after a way out to the site's own search when that sends
	 * readers here.
	 *
	 * @return string
	 */
	private function results() {
		$url = Recipe_Index::is_editor_preview() ? '' : Site_Search::everything_url( $this->args['q'] );

		return ( '' === $url ? '' : '<p class="cre-ri-everything"><a href="' . esc_url( $url ) . '" rel="nofollow">'
			/* translators: %s: what the reader searched for */
			. esc_html( sprintf( __( 'Search everything for “%s”', 'mediavine-create' ), $this->args['q'] ) ) . '</a></p>' ) . $this->recipes();
	}

	/**
	 * The results and page links.
	 *
	 * @return string
	 */
	private function recipes() {
		if ( ! $this->result['total'] ) {
			return $this->no_results();
		}
		$look = $this->config['plain'] ? 'grid' : $this->design['pieces']['results']['look'];
		if ( $this->is_menu() ) {
			return $this->menu();
		}
		$wants   = ! $this->config['plain'] && 'show' === $this->design['pieces']['results']['description'] && 'menu' !== $look;
		$recipes = Recipe_Index_Query::recipes( $this->result['ids'], $wants );
		$lacking = $this->result['close'] && $this->args['with'] ? Recipe_Index_Query::lacking( array_keys( $this->result['ids'] ), $this->args['with'] ) : [];

		return '<ul class="cre-ri-items cre-ri-' . esc_attr( $look ) . '" role="list">' . $this->items( $recipes, $look, false, $lacking ) . '</ul>' . $this->pagination( $this->result );
	}

	/**
	 * Recipes grouped by course.
	 *
	 * @return string
	 */
	private function menu() {
		$courses = [];
		foreach ( Recipe_Index_Query::filters()['courses'] as $course ) {
			$courses[ $course['id'] ] = $course;
		}
		$counts  = $this->facets()['course'];
		$recipes = [];
		if ( $this->is_filtered() ) {
			foreach ( Recipe_Index_Query::recipes( $this->result['ids'] ) as $recipe ) {
				$recipes[ $recipe['id'] ] = $recipe;
			}
		} else {
			foreach ( $this->result['sections'] as $section ) {
				foreach ( $section as $recipe ) {
					$recipes[ $recipe['id'] ] = $recipe;
				}
			}
		}

		$html = '';
		foreach ( $this->result['sections'] as $id => $section ) {
			$items = $this->is_filtered() ? array_values( array_intersect_key( $recipes, $section ) ) : $section;
			if ( ! $items ) {
				continue;
			}
			$course = isset( $courses[ $id ] ) ? $courses[ $id ] : null;
			$count  = $course && isset( $counts[ $course['slug'] ] ) ? $counts[ $course['slug'] ] : 0;
			$html  .= '<section class="cre-ri-section" id="cre-ri-course-' . (int) $id . '"><h2 class="cre-ri-heading">' . esc_html( $course ? $course['name'] : __( 'More recipes', 'mediavine-create' ) )
				. ( $count ? ' <span class="cre-ri-n">' . esc_html( number_format_i18n( $count ) ) . '</span>' : '' ) . '</h2>';
			// A large photo to lead with, when there is one and enough to follow it.
			$has_lead = count( $items ) > 3 && $items[0]['image'];
			$html    .= '<ul class="cre-ri-items cre-ri-menu' . ( $has_lead ? ' cre-ri-has-lead' : '' ) . '" role="list">' . $this->items( $items, 'menu', $has_lead ) . '</ul>';
			if ( $course && $count > count( $items ) ) {
				$html .= '<a class="cre-ri-more" rel="nofollow" href="' . esc_url( $this->url( [ 'course' => $course['slug'] ] ) ) . '" data-cre-go="' . esc_attr( 'course=' . rawurlencode( $course['slug'] ) ) . '">'
					/* translators: 1: number of recipes 2: course, such as "Dinner" */
					. esc_html( sprintf( __( 'See all %1$s in %2$s', 'mediavine-create' ), number_format_i18n( $count ), $course['name'] ) ) . '</a>';
			}
			$html .= '</section>';
		}

		// Also how search engines reach every recipe.
		return $html . '<div class="cre-ri-every"><a href="' . esc_url( $this->url( [ 'page' => 1 ] ) ) . '" data-cre-go="page=1"' . ( $this->is_filtered() ? ' rel="nofollow"' : '' ) . '>' . esc_html__( 'See them all in one list', 'mediavine-create' ) . '</a></div>';
	}

	/**
	 * No paragraphs here: ad networks put ads after those, which would break the grid.
	 *
	 * @param array[] $recipes Recipes.
	 * @param string  $look    'grid', 'rows' or 'menu'.
	 * @param bool    $lead    Whether the first is shown large.
	 * @param array[] $lacking Picked ingredients a recipe doesn't use, by card ID.
	 * @return string
	 */
	private function items( array $recipes, $look, $lead = false, array $lacking = [] ) {
		$details = $this->design['pieces']['results'];
		$courses = 'show' === $details['course'] ? wp_list_pluck( Recipe_Index_Query::filters()['courses'], 'name', 'id' ) : [];
		$html    = '';
		foreach ( $recipes as $index => $recipe ) {
			$is_lead = $lead && 0 === $index;
			$html   .= '<li class="cre-ri-item' . ( $is_lead ? ' cre-ri-lead' : '' ) . '"><div class="cre-ri-photo">' . $this->photo( $recipe['image'], $is_lead ? 'lead' : $look ) . '</div><div class="cre-ri-text">';
			$html   .= '<h3 class="cre-ri-title"><a href="' . esc_url( $recipe['url'] ) . '">' . esc_html( $recipe['title'] ) . '</a></h3>';
			if ( '' !== $recipe['description'] ) {
				$html .= '<div class="cre-ri-description">' . esc_html( wp_html_excerpt( $recipe['description'], 220, '…' ) ) . '</div>';
			}
			if ( ! empty( $lacking[ $recipe['id'] ] ) ) {
				/* translators: %s: ingredients, such as "eggs, flour" */
				$html .= '<div class="cre-ri-lacks">' . esc_html( sprintf( __( 'Doesn’t use: %s', 'mediavine-create' ), implode( ', ', array_map( [ __CLASS__, 'ingredient_name' ], $lacking[ $recipe['id'] ] ) ) ) ) . '</div>';
			}
			if ( 'hide' === $details['time'] ) {
				$recipe['time'] = 0;
			}
			if ( 'hide' === $details['rating'] ) {
				$recipe['rating_count'] = 0;
			}
			$html .= $this->meta( $recipe, isset( $courses[ $recipe['category'] ] ) ? $courses[ $recipe['category'] ] : '' ) . '</div></li>';
		}
		return $html;
	}

	/**
	 * Rating, time and course, whichever the recipe has.
	 *
	 * @param array  $recipe Recipe.
	 * @param string $course Course name or ''.
	 * @return string
	 */
	private function meta( array $recipe, $course ) {
		$parts = [];
		if ( $recipe['time'] >= 60 ) {
			$parts[] = '<span class="cre-ri-time">' . esc_html( self::time( $recipe['time'] ) ) . '</span>';
		}
		if ( $recipe['rating_count'] > 0 && $recipe['rating'] > 0 ) {
			$rating = number_format_i18n( $recipe['rating'], 1 );
			/* translators: 1: average rating 2: number of ratings */
			$label   = sprintf( _n( 'Rated %1$s out of 5 by %2$s reader', 'Rated %1$s out of 5 by %2$s readers', $recipe['rating_count'], 'mediavine-create' ), $rating, number_format_i18n( $recipe['rating_count'] ) );
			$parts[] = '<span class="cre-ri-rating"><span aria-hidden="true"><span class="cre-ri-star">★</span> ' . esc_html( $rating ) . ' <span class="cre-ri-count">(' . esc_html( number_format_i18n( $recipe['rating_count'] ) ) . ')</span></span><span class="cre-ri-sr">' . esc_html( $label ) . '</span></span>';
		}
		if ( '' !== $course ) {
			$parts[] = '<span class="cre-ri-course">' . esc_html( $course ) . '</span>';
		}

		return $parts ? '<div class="cre-ri-meta">' . implode( ' ', $parts ) . '</div>' : '';
	}

	/**
	 * A photo, or a quiet stand-in of the same shape.
	 *
	 * @param int    $image Attachment ID.
	 * @param string $place 'grid', 'rows', 'menu', 'lead' or 'tile'.
	 * @return string
	 */
	private function photo( $image, $place ) {
		$sizes = [
			'grid' => [ 'mv_create_1x1_medium_res', '(max-width: 600px) 45vw, 290px' ],
			'rows' => [ 'mv_create_4x3_medium_res', '(max-width: 600px) 112px, 240px' ],
			'menu' => [ 'mv_create_1x1', '72px' ],
			'lead' => [ 'mv_create_4x3_medium_res', '(max-width: 600px) 92vw, 480px' ],
			'tile' => [ 'mv_create_1x1', '(max-width: 600px) 100px, 150px' ],
		];
		$html  = $image ? wp_get_attachment_image(
			$image,
			$sizes[ $place ][0],
			false,
			[
				// The title next to it names the recipe.
				'alt'      => '',
				'class'    => 'cre-ri-img',
				'loading'  => $this->photos < 4 ? 'eager' : 'lazy',
				'decoding' => 'async',
				'sizes'    => $sizes[ $place ][1],
			]
		) : '';
		++$this->photos;

		return $html ? $html : '<svg class="cre-ri-no-photo" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.25" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 11h16M5 11v5a4 4 0 0 0 4 4h6a4 4 0 0 0 4-4v-5M9 7.5c0-1.5 1-1.5 1-3M13 7.5c0-1.5 1-1.5 1-3"/></svg>';
	}

	/**
	 * @param string $name 'search', 'filters' or 'close'.
	 * @return string
	 */
	private static function icon( $name ) {
		$paths = [
			'search'  => '<circle cx="9" cy="9" r="5.5"/><path d="m13.2 13.2 4 4"/>',
			'filters' => '<path d="M3 6h7m4 0h3M3 14h3m4 0h7"/><circle cx="12" cy="6" r="2"/><circle cx="8" cy="14" r="2"/>',
			'close'   => '<path d="m6 6 8 8m0-8-8 8"/>',
		];
		return '<svg class="cre-ri-icon" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" aria-hidden="true" focusable="false">' . $paths[ $name ] . '</svg>';
	}

	/**
	 * "45 min", "1 hr 30 min", "2 days".
	 *
	 * @param int $seconds Seconds.
	 * @return string
	 */
	private static function time( $seconds ) {
		$minutes = (int) round( $seconds / 60 );
		$days    = intdiv( $minutes, 1440 );
		$hours   = intdiv( $minutes % 1440, 60 );
		$minutes = $minutes % 60;

		$parts = [];
		if ( $days ) {
			/* translators: %s: number of days */
			$parts[] = sprintf( _n( '%s day', '%s days', $days, 'mediavine-create' ), number_format_i18n( $days ) );
		}
		if ( $hours ) {
			/* translators: %s: number of hours, abbreviated */
			$parts[] = sprintf( __( '%s hr', 'mediavine-create' ), number_format_i18n( $hours ) );
		}
		// Nobody plans around the minutes of a two-day brine.
		if ( $minutes && ! $days ) {
			/* translators: %s: number of minutes, abbreviated */
			$parts[] = sprintf( __( '%s min', 'mediavine-create' ), number_format_i18n( $minutes ) );
		}
		return implode( ' ', $parts );
	}

	/**
	 * @param int $count Recipes.
	 * @return string "24 recipes"
	 */
	private function count_label( $count ) {
		/* translators: %s: number of recipes */
		return sprintf( _n( '%s recipe', '%s recipes', $count, 'mediavine-create' ), number_format_i18n( $count ) );
	}

	/**
	 * @return string "Show 24 recipes"
	 */
	private function show_label() {
		if ( ! $this->result['total'] ) {
			return __( 'No recipes match', 'mediavine-create' );
		}
		/* translators: %s: "24 recipes" */
		return sprintf( __( 'Show %s', 'mediavine-create' ), $this->count_label( $this->result['total'] ) );
	}

	/**
	 * No dead ends: say which choice to drop, and what that brings back.
	 *
	 * @return string
	 */
	private function no_results() {
		if ( ! $this->is_filtered() ) {
			return '<div class="cre-ri-empty"><p>' . esc_html__( 'No recipes here yet. Check back soon.', 'mediavine-create' ) . '</p></div>';
		}

		$ways   = [];
		$chosen = $this->chosen_values();
		$searches = '' !== $this->args['q'] || $this->args['with'] || $this->args['without'];
		foreach ( count( $chosen ) > 1 || $searches ? $chosen : [] as $choice ) {
			$args               = $this->args;
			$args[ $choice[0] ] = is_array( $args[ $choice[0] ] ) ? array_diff( $args[ $choice[0] ], [ $choice[1] ] ) : 0;
			/* translators: %s: a filter or search, such as "Vegan" */
			$ways[] = [ Recipe_Index_Query::count_in( $this->result['mix'], $args ), $choice[0], $choice[1], sprintf( __( 'Without %s', 'mediavine-create' ), $choice[2] ) ];
		}
		$parts = [
			/* translators: %s: a filter or search, such as "Vegan" */
			'q'       => sprintf( __( 'Without %s', 'mediavine-create' ), '“' . $this->args['q'] . '”' ),
			'with'    => __( 'Without my ingredients', 'mediavine-create' ),
			'without' => __( 'Without leaving anything out', 'mediavine-create' ),
		];
		$asked = array_filter( array_intersect_key( $this->args, $parts ), static function ( $value ) {
			return [] !== $value && '' !== $value;
		} );
		foreach ( $chosen || count( $asked ) > 1 ? $asked : [] as $key => $value ) {
			$args   = array_merge( $this->args, [ $key => 'q' === $key ? '' : [] ] );
			$mix    = Recipe_Index_Query::mix( $args );
			$ways[] = [ $mix ? Recipe_Index_Query::count_in( $mix, $args ) : 0, $key, '', $parts[ $key ] ];
		}
		rsort( $ways );

		$html = '';
		foreach ( $ways as $way ) {
			if ( $way[0] ) {
				$html .= $this->button( $way[1], $way[2], $way[3], 'cre-ri-add', $way[0] );
			}
		}

		return '<div class="cre-ri-empty"><p><strong>' . esc_html__( 'No recipes match all of that.', 'mediavine-create' ) . '</strong></p>'
			. ( $html ? '<p>' . esc_html__( 'Drop one thing:', 'mediavine-create' ) . '</p><div class="cre-ri-ways">' . $html . '</div>' : '<p>' . esc_html__( 'Try another word, or fewer of them.', 'mediavine-create' ) . '</p>' )
			. '<p><a href="' . esc_url( $this->url( [] ) ) . '" data-cre-clear rel="nofollow">' . esc_html__( 'Show all recipes', 'mediavine-create' ) . '</a></p></div>';
	}

	/**
	 * @param array $result Search result.
	 * @return string
	 */
	private function pagination( array $result ) {
		$page  = $result['page'];
		$pages = $result['pages'];
		if ( $pages < 2 ) {
			return '';
		}

		$html = '<nav class="cre-ri-pages" aria-label="' . esc_attr__( 'Recipe pages', 'mediavine-create' ) . '">';
		if ( $page > 1 ) {
			$html .= $this->page_link( $page - 1, __( 'Previous', 'mediavine-create' ), 'cre-ri-prev', 'prev' );
		}
		$last = 0;
		foreach ( array_unique( [ 1, max( 1, $page - 1 ), $page, min( $pages, $page + 1 ), $pages ] ) as $number ) {
			if ( $number > $last + 1 ) {
				$html .= '<span class="cre-ri-gap" aria-hidden="true">…</span>';
			}
			if ( $number === $page ) {
				$html .= '<span class="cre-ri-page" aria-current="page"><span class="cre-ri-sr">' . esc_html__( 'Page', 'mediavine-create' ) . ' </span>' . esc_html( number_format_i18n( $number ) ) . '</span>';
			} else {
				$html .= $this->page_link( $number, number_format_i18n( $number ), 'cre-ri-page', '' );
			}
			$last = $number;
		}
		if ( $page < $pages ) {
			$html .= $this->page_link( $page + 1, __( 'Next', 'mediavine-create' ), 'cre-ri-next', 'next' );
		}
		return $html . '</nav>';
	}

	/**
	 * @param int    $page  Page number.
	 * @param string $text  Link text.
	 * @param string $class CSS class.
	 * @param string $rel   'prev', 'next' or ''.
	 * @return string
	 */
	private function page_link( $page, $text, $class, $rel ) {
		// Pages of a search are for the reader only; the plain list is how search engines reach every recipe.
		$rel = trim( $rel . ( $this->is_filtered() || $this->args['sort'] !== $this->config['sort'] ? ' nofollow' : '' ) );

		return '<a class="' . esc_attr( $class ) . '" href="' . esc_url( $this->url( [ 'page' => $page ] ) ) . '" data-cre-page="' . esc_attr( $page ) . '"' . ( $rel ? ' rel="' . esc_attr( $rel ) . '"' : '' ) . '>'
			. ( is_numeric( $text ) || 'cre-ri-page' === $class ? '<span class="cre-ri-sr">' . esc_html__( 'Page', 'mediavine-create' ) . ' </span>' : '' ) . esc_html( $text ) . '</a>';
	}

	/**
	 * Address for the reader's choices with some changed.
	 *
	 * @param array $changes Values by choice, without the prefix. [] forgets every choice.
	 * @return string
	 */
	private function url( array $changes ) {
		$query = [];
		if ( $changes ) {
			foreach ( array_filter( array_merge( $this->state(), [ 'page' => '' ], $changes ), 'strlen' ) as $key => $value ) {
				$query[ Recipe_Index::PARAM . $key ] = str_replace( '%2C', ',', rawurlencode( (string) $value ) );
			}
		}
		if ( '' === $this->base_url ) {
			return '?' . build_query( $query );
		}
		return $query ? add_query_arg( $query, $this->base_url ) : $this->base_url;
	}
}
