<?php
namespace Mediavine\Create;

/**
 * Finds the published recipes for the recipe index.
 *
 * Every read is bounded. Which posts readers may open is checked in SQL every
 * time recipes are listed, never cached, so a post that turns private drops out
 * at once. The filter choices (filters()) and the recipes everyone sees before
 * searching (lists()) are cached until a card, post or term changes.
 */
class Recipe_Index_Query {

	/** Transient holding the recipes shown before anyone searches. */
	const LISTS_TRANSIENT = 'cre_recipe_index_lists';

	/** Transient holding the filter choices. */
	const FILTERS_TRANSIENT = 'cre_recipe_index_filters';

	/** Part of a result: it has everything asked for, as it was asked. */
	const EXACT = [
		'close'   => false,
		'instead' => '',
	];

	/** Transient holding the ingredients readers can pick. */
	const INGREDIENTS_TRANSIENT = 'cre_recipe_index_ingredients';

	/** Most ingredients offered, and picked at once. */
	const MAX_INGREDIENTS = 1500;
	const MAX_PICKS       = 12;

	/** Most recipes one page of results may hold. */
	const MAX_PER_PAGE = 60;

	/** Longest search text used, in characters. */
	const MAX_SEARCH_LENGTH = 100;

	/** Most words of the search text used. */
	const MAX_TERMS = 6;

	/** Most choices offered in one filter. */
	const MAX_CHOICES = 100;

	/** Most cards that can be pointed at a post other than their main one. */
	const MAX_MOVED = 200;

	/** Most values used from one filter in a search. */
	const MAX_VALUES = 20;

	/** Total-time choices, in minutes. */
	const TIMES = [ 15, 30, 45, 60 ];

	/** Stars that count as top rated. Most averages sit above 4, so less would leave nothing out. */
	const TOP_RATING = '4.5';

	/** Courses given a section of their own in the menu, and photos in the course row. */
	const MAX_SECTIONS = 20;

	/** Recipes in each section of the menu. */
	const PER_SECTION = 7;

	const SORTS = [ 'newest', 'rating', 'quick', 'title' ];

	/** Words that say nothing about a recipe. "mac and cheese" should not need "and" to match. */
	const IGNORED_WORDS = [ 'a', 'an', 'and', 'for', 'in', 'of', 'or', 'recipe', 'recipes', 'the', 'to', 'with' ];

	/**
	 * Whether the caches were dropped and not rebuilt since, in this request.
	 *
	 * @var bool
	 */
	private static $flushed = false;

	/**
	 * Ingredients for the editor's preview without the table, kept for one request.
	 *
	 * @var array[]|null
	 */
	private static $sampled = null;

	/**
	 * Clean a set of raw search values. Anything unusable becomes "no filter".
	 *
	 * @param array $raw Raw values, from a URL, the REST route or block settings.
	 * @return array
	 */
	public static function sanitize( $raw ) {
		$get = static function ( $key ) use ( $raw ) {
			return isset( $raw[ $key ] ) && is_scalar( $raw[ $key ] ) ? (string) $raw[ $key ] : '';
		};

		$search = wp_check_invalid_utf8( substr( $get( 'q' ), 0, 2000 ), true );
		$search = trim( mb_substr( sanitize_text_field( $search ), 0, self::MAX_SEARCH_LENGTH ) );

		$list = static function ( $key, callable $clean ) use ( $get ) {
			$values = array_slice( explode( ',', substr( $get( $key ), 0, 4000 ) ), 0, self::MAX_VALUES );
			return array_values( array_unique( array_filter( array_map( $clean, $values ), 'strlen' ) ) );
		};

		$with    = $list( 'with', [ __CLASS__, 'ingredient_key' ] );
		$without = array_diff( $list( 'without', [ __CLASS__, 'ingredient_key' ] ), $with );

		$time = (int) $get( 'time' );
		$sort = $get( 'sort' );

		return [
			'q'        => $search,
			'with'     => array_slice( $with, 0, self::MAX_PICKS ),
			'without'  => array_slice( array_values( $without ), 0, self::MAX_PICKS ),
			'course'   => $list( 'course', 'sanitize_title' ),
			'cuisine'  => $list( 'cuisine', 'sanitize_title' ),
			'diet'     => $list(
				'diet',
				static function ( $diet ) {
					return isset( self::diet_labels()[ $diet ] ) ? $diet : '';
				}
			),
			'time'     => in_array( $time, self::TIMES, true ) ? $time : 0,
			'rating'   => $get( 'rating' ) ? self::TOP_RATING : '',
			'sort'     => in_array( $sort, self::SORTS, true ) ? $sort : 'newest',
			// 0: no page asked for, so the recipes to browse may come first.
			'page'     => max( 0, min( 100000, (int) $get( 'page' ) ) ),
			'per_page' => max( 1, min( self::MAX_PER_PAGE, (int) $get( 'per_page' ) ) ),
		];
	}

	/**
	 * Run a search.
	 *
	 * @param array $args     Values from sanitize().
	 * @param bool  $sections Whether to group the recipes by course instead of paging.
	 * @return array|null { ids: array<int,int> card ID => post ID, total: int, page: int, pages: int, mix: array[], sections: array, close: bool whether no recipe has everything asked for, instead: string the words searched for after fixing their spelling }; null after a database error.
	 */
	public static function search( array $args, $sections = false ) {
		global $wpdb;

		// Only worth keeping where a persistent object cache is installed.
		// Any post or card change makes a new key.
		$key    = md5( wp_json_encode( [ $args, $sections ] ) ) . ':' . wp_cache_get_last_changed( 'posts' ) . ':' . wp_cache_get_last_changed( 'cre_recipe_index' );
		$cached = wp_cache_get( $key, 'cre_recipe_index' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$mix   = self::mix( $args );
		$close = self::EXACT;
		if ( [] === $mix && ( '' !== $args['q'] || $args['with'] ) && Recipe_Index_Table::is_ready() ) {
			$found = self::closest( $args );
			if ( $found ) {
				list( $args, $mix, $close ) = $found;
				// Grouped by course, the closest wouldn't come first.
				$sections = $sections && ! $close['close'];
			}
		}
		if ( null === $mix || $wpdb->last_error ) {
			return null;
		}
		// Without the search table there is no mix, only the plain list of everything.
		$total  = $mix || self::is_search( $args ) ? self::count_in( $mix, $args ) : self::filters()['total'];
		$pages  = (int) max( 1, ceil( $total / $args['per_page'] ) );
		$page   = max( 1, min( $args['page'], $pages ) );
		$result = [
			'ids'      => [],
			'total'    => $total,
			'page'     => $page,
			'pages'    => $pages,
			'mix'      => $mix,
			'sections' => [],
		] + $close;

		if ( $total && $sections ) {
			$result['sections'] = self::sections( $args );
			$result['ids']      = $result['sections'] ? array_replace( ...array_values( $result['sections'] ) ) : [];
		} elseif ( $total ) {
			$result['ids'] = self::ids( $args, $args['per_page'], ( $page - 1 ) * $args['per_page'] );
		}
		if ( $wpdb->last_error ) {
			return null;
		}
		wp_cache_set( $key, $result, 'cre_recipe_index', 5 * MINUTE_IN_SECONDS );

		return $result;
	}

	/**
	 * How many recipes match, and the first few. For the site's own search,
	 * where nothing can be filtered: one query, where search() needs two.
	 *
	 * @param array $args  Values from sanitize().
	 * @param int   $limit Most recipes to return.
	 * @return array|null { total: int, ids: array<int,int> card ID => post ID }; null after a database error.
	 */
	public static function matches( array $args, $limit ) {
		global $wpdb;

		if ( ! self::terms( $args['q'] ) ) {
			return [
				'total' => 0,
				'ids'   => [],
			];
		}

		$key    = md5( wp_json_encode( [ 'matches', $args, $limit ] ) ) . ':' . wp_cache_get_last_changed( 'posts' ) . ':' . wp_cache_get_last_changed( 'cre_recipe_index' );
		$cached = wp_cache_get( $key, 'cre_recipe_index' );
		if ( is_array( $cached ) ) {
			return $cached;
		}

		$ids = self::ids( $args, 20000 );
		if ( $wpdb->last_error ) {
			return null;
		}
		$found = [
			'total' => count( $ids ),
			'ids'   => array_slice( $ids, 0, $limit, true ),
		];
		wp_cache_set( $key, $found, 'cre_recipe_index', 5 * MINUTE_IN_SECONDS );

		return $found;
	}

	/**
	 * Matching cards in order.
	 *
	 * @param array $args   Values from sanitize().
	 * @param int   $limit  Most cards.
	 * @param int   $offset Cards to skip.
	 * @return array<int,int> Card ID => post ID.
	 */
	private static function ids( array $args, $limit, $offset = 0 ) {
		$ids = [];
		foreach ( self::rows( 'c.id, p.ID AS post_id', $args, $limit, $offset ) as $row ) {
			$ids[ (int) $row->id ] = (int) $row->post_id;
		}
		return $ids;
	}

	/**
	 * @param string $columns SQL columns; never reader input.
	 * @param array  $args    Values from sanitize().
	 * @param int    $limit   Most rows.
	 * @param int    $offset  Rows to skip.
	 * @return object[]
	 */
	private static function rows( $columns, array $args, $limit, $offset = 0 ) {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- every value in these parts is bound with prepare() where it is built
		return (array) $wpdb->get_results(
			"SELECT {$columns} " . self::from_sql() . self::filter_sql( $args ) . ' ORDER BY ' . self::order_sql( $args )
			. $wpdb->prepare( ' LIMIT %d OFFSET %d', $limit, $offset )
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * The first matching cards of each course, biggest course first. Recipes
	 * without a course, or in a course past the limit, come last under 0.
	 *
	 * One pass over the matches: asking per course would repeat a text search
	 * for each.
	 *
	 * @param array $args Values from sanitize().
	 * @param int   $per  Most cards from each.
	 * @return array<int,array<int,int>> Term ID => card ID => post ID.
	 */
	private static function sections( array $args, $per = self::PER_SECTION ) {
		$courses  = wp_list_pluck( array_slice( self::filters()['courses'], 0, self::MAX_SECTIONS ), 'id' );
		$sections = array_fill_keys( array_merge( $courses, [ 0 ] ), [] );
		foreach ( self::rows( 'c.id, p.ID AS post_id, s.category', $args, 20000 ) as $row ) {
			$course = isset( $sections[ (int) $row->category ] ) ? (int) $row->category : 0;
			if ( count( $sections[ $course ] ) < $per ) {
				$sections[ $course ][ (int) $row->id ] = (int) $row->post_id;
			}
		}
		return array_filter( $sections );
	}

	/**
	 * How many recipes there are of each kind: a row per mix of course, cuisine,
	 * diet, time and rating. Every count on the page is a sum of these, so no
	 * number needs a query of its own.
	 *
	 * @param array $args Values from sanitize(); the filters among them don't count.
	 * @return array[]|null Rows of [ course ID, cuisine ID, diet, minutes, top rated, recipes ]; null after a database error.
	 */
	public static function mix( array $args ) {
		if ( ! self::is_search( $args ) ) {
			return self::filters()['mix'];
		}
		$search = array_intersect_key( $args, array_flip( [ 'q', 'with', 'without', 'loose' ] ) );

		return self::read_mix( self::from_sql() . self::filter_sql( $search + self::sanitize( [] ) ) );
	}

	/**
	 * Whether the reader asked for words or ingredients.
	 *
	 * @param array $args Values from sanitize().
	 * @return bool
	 */
	private static function is_search( array $args ) {
		return '' !== $args['q'] || $args['with'] || $args['without'];
	}

	/**
	 * When no recipe has everything asked for: the same search with misspelled
	 * words put right or, failing that, for recipes that have any of it.
	 *
	 * @param array $args Values from sanitize().
	 * @return array|null { args, mix, [ close, instead ] }; null when nothing comes close.
	 */
	private static function closest( array $args ) {
		global $wpdb;

		$terms = self::terms( $args['q'] );
		if ( $terms ) {
			$hits = [];
			foreach ( $terms as $term ) {
				$hits[] = 'SUM(' . self::term_sql( $term ) . ')';
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- built with prepare()
			$hits  = (array) $wpdb->get_row( 'SELECT ' . implode( ', ', $hits ) . ' ' . self::from_sql(), ARRAY_N );
			$fixed = self::fix_spelling( $terms, array_filter( $hits ) );
			if ( $fixed !== $terms ) {
				$terms     = $fixed;
				$args['q'] = implode( ' ', $terms );
				$mix       = self::mix( $args );
				if ( $mix ) {
					return [ $args, $mix, [ 'instead' => $args['q'] ] + self::EXACT ];
				}
			}
		}
		// Any recipe has an "a" or a "1" somewhere.
		$terms     = array_filter( $terms, static function ( $term ) {
			return strlen( $term ) > 1 && ! in_array( $term, self::IGNORED_WORDS, true );
		} );
		$args['q'] = implode( ' ', $terms );
		if ( count( $terms ) + count( $args['with'] ) < 2 ) {
			return null;
		}

		$args['loose'] = true;
		$mix           = self::mix( $args );

		return $mix ? [ $args, $mix, [ 'close' => true ] + self::EXACT ] : null;
	}

	/**
	 * Swap words found nowhere for the most alike word in this site's recipe
	 * titles and ingredients.
	 *
	 * @param string[] $terms Search words.
	 * @param array    $found Positions of the words that were found, as keys.
	 * @return string[]
	 */
	private static function fix_spelling( array $terms, array $found ) {
		global $wpdb;

		$wrong = array_filter(
			array_diff_key( $terms, $found ),
			static function ( $term ) {
				return strlen( $term ) > 3 && strlen( $term ) < 40 && preg_match( '/^\p{Latin}+$/u', $term );
			}
		);
		if ( ! $wrong ) {
			return $terms;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- built with prepare()
		$text  = implode( ' ', (array) $wpdb->get_col( 'SELECT s.title ' . self::from_sql() . ' LIMIT 20000' ) ) . ' ' . implode( ' ', wp_list_pluck( self::ingredients(), 0 ) );
		$known = array_count_values( (array) preg_split( '/[^\p{L}]+/u', self::lower( $text ), -1, PREG_SPLIT_NO_EMPTY ) );
		foreach ( $wrong as $index => $term ) {
			$plain = remove_accents( $term );
			$best  = [ strlen( $plain ) > 5 ? 3 : 2, 0 ];
			foreach ( $known as $word => $count ) {
				$word = (string) $word;
				if ( $word[0] !== $plain[0] || abs( strlen( $word ) - strlen( $plain ) ) > 2 ) {
					continue;
				}
				$distance = levenshtein( $plain, remove_accents( $word ) );
				if ( $distance < $best[0] || ( $distance === $best[0] && $best[1] && $count > $best[1] ) ) {
					$best            = [ $distance, $count ];
					$terms[ $index ] = $word;
				}
			}
		}

		return $terms;
	}

	/**
	 * The key of an ingredient in a URL: one of this site's, or whatever a
	 * reader without JavaScript typed.
	 *
	 * @param string $value Key or text.
	 * @return string
	 */
	private static function ingredient_key( $value ) {
		$key = substr( sanitize_title( $value ), 0, 180 );
		if ( '' === $key || isset( self::ingredients()[ $key ] ) ) {
			return $key;
		}
		$read = Recipe_Index_Ingredients::key( str_replace( '-', ' ', sanitize_text_field( $value ) ) );

		return '' === $read ? $key : $read;
	}

	/**
	 * Ingredient names from the newest recipes readers can open, for a site
	 * without the table.
	 *
	 * @return object[] Rows with names and labels.
	 */
	private static function sample() {
		global $wpdb;

		// IDs first, so the database doesn't sort the copies themselves.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- built with prepare()
		$ids = implode( ',', array_map( 'intval', $wpdb->get_col( 'SELECT c.id ' . self::from_sql() . ' ORDER BY c.id DESC LIMIT 40' ) ) );
		if ( '' === $ids ) {
			return [];
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- $ids is a list of integers
		return Recipe_Index_Table::sample( $wpdb->get_col( "SELECT published FROM {$wpdb->prefix}mv_creations WHERE id IN ({$ids})" ) );
	}

	/**
	 * The ingredients in the recipes readers can open, most used first.
	 *
	 * @return array[] [ name, recipes ] by key.
	 */
	public static function ingredients() {
		$ready = Recipe_Index_Table::is_ready();
		if ( ! $ready && ! Recipe_Index::is_editor_preview() ) {
			return [];
		}
		$list = $ready ? get_transient( self::INGREDIENTS_TRANSIENT ) : self::$sampled;
		if ( is_array( $list ) ) {
			return $list;
		}

		$rows = Recipe_Index_Table::quietly(
			static function () use ( $ready ) {
				global $wpdb;

				$wpdb->last_error = '';
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- built with prepare()
				$rows = $ready ? $wpdb->get_results( 'SELECT s.names, s.labels ' . self::from_sql() . ' LIMIT 20000' ) : self::sample();
				return $wpdb->last_error ? null : $rows;
			}
		);
		if ( null === $rows ) {
			return [];
		}

		$counts = [];
		$labels = [];
		foreach ( $rows as $row ) {
			$parts = explode( '|', $row->names );
			$own   = explode( ',', trim( $parts[0], ',' ) );
			foreach ( array_filter( array_combine( $own, array_pad( explode( ',', $row->labels ), count( $own ), '' ) ), 'strlen' ) as $key => $label ) {
				$labels[ $key ][ $label ] = ( isset( $labels[ $key ][ $label ] ) ? $labels[ $key ][ $label ] : 0 ) + 1;
			}
			foreach ( array_filter( explode( ',', str_replace( '|', '', $row->names ) ), 'strlen' ) as $key ) {
				$counts[ $key ] = ( isset( $counts[ $key ] ) ? $counts[ $key ] : 0 ) + 1;
			}
		}
		arsort( $counts );

		// On a big site, a name only one recipe has is more often a stray note than an ingredient.
		$least = count( $rows ) > 200 ? 2 : 1;
		$list  = [];
		foreach ( array_intersect_key( $counts, $labels ) as $key => $count ) {
			if ( $count < $least || count( $list ) >= self::MAX_INGREDIENTS ) {
				break;
			}
			// Called what this site mostly calls it.
			arsort( $labels[ $key ] );
			$list[ $key ] = [ (string) key( $labels[ $key ] ), $count ];
		}
		if ( $ready ) {
			self::$flushed = false;
			set_transient( self::INGREDIENTS_TRANSIENT, $list, 12 * HOUR_IN_SECONDS );
		} else {
			self::$sampled = $list;
		}

		return $list;
	}

	/**
	 * Which picked ingredients each recipe doesn't use.
	 *
	 * @param int[]    $ids  Card IDs.
	 * @param string[] $with Ingredient keys.
	 * @return array<int,string[]> Keys by card ID.
	 */
	public static function lacking( array $ids, array $with ) {
		global $wpdb;

		$lacking = [];
		$holders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery -- own table; $holders is a list of %d
		foreach ( $ids && $with ? (array) $wpdb->get_results( $wpdb->prepare( 'SELECT creation, names FROM ' . Recipe_Index_Table::table() . " WHERE creation IN ({$holders})", $ids ) ) : [] as $row ) {
			$lacking[ (int) $row->creation ] = array_values(
				array_filter(
					$with,
					static function ( $key ) use ( $row ) {
						return false === strpos( $row->names, ",{$key}," );
					}
				)
			);
		}
		return $lacking;
	}

	/**
	 * @param string $from FROM/WHERE SQL.
	 * @return array[]|null See mix().
	 */
	private static function read_mix( $from ) {
		global $wpdb;

		$minutes = 'CASE WHEN COALESCE(s.total_time, 0) <= 0 THEN 0';
		foreach ( self::TIMES as $time ) {
			$minutes .= sprintf( ' WHEN s.total_time <= %d THEN %d', $time * 60, $time );
		}
		$minutes .= ' ELSE 999 END';

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- $from is built with prepare(); the rest is constants
		$rows = $wpdb->get_results(
			"SELECT COALESCE(s.category, 0), COALESCE(s.secondary_term, 0), COALESCE(s.suitable_for_diet, ''), {$minutes} AS minutes,
				(COALESCE(c.rating_count, 0) > 0 AND COALESCE(c.rating, 0) >= " . self::TOP_RATING . ") AS top, COUNT(*)
			{$from} GROUP BY 1, 2, 3, 4, 5",
			ARRAY_N
		);
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		if ( $wpdb->last_error ) {
			return null;
		}

		return array_map(
			static function ( $row ) {
				return [ (int) $row[0], (int) $row[1], (string) $row[2], (int) $row[3], (int) $row[4], (int) $row[5] ];
			},
			(array) $rows
		);
	}

	/**
	 * Recipes in a mix that pass the reader's filters.
	 *
	 * @param array[] $mix  Rows from mix().
	 * @param array   $args Values from sanitize().
	 * @return int
	 */
	public static function count_in( array $mix, array $args ) {
		$wanted = self::wanted( $args );
		$total  = 0;
		foreach ( $mix as $row ) {
			$total += self::passes( $row, $wanted ) ? $row[5] : 0;
		}
		return $total;
	}

	/**
	 * How many recipes each filter value would show, given the other filters.
	 *
	 * @param array[] $mix     Rows from mix().
	 * @param array   $args    Values from sanitize().
	 * @param bool    $narrow  Whether a value is added to the ones chosen in its own filter, instead of replacing them.
	 * @return array<string,array<string,int>> Count by filter and value.
	 */
	public static function facets( array $mix, array $args, $narrow = false ) {
		$filters = self::filters();
		$slugs   = [ wp_list_pluck( $filters['courses'], 'slug', 'id' ), wp_list_pluck( $filters['cuisines'], 'slug', 'id' ) ];
		$wanted  = self::wanted( $args );
		$counts  = [
			'course'  => [],
			'cuisine' => [],
			'diet'    => [],
			'time'    => [],
			'rating'  => [],
		];
		$add     = static function ( $filter, $value, $count ) use ( &$counts ) {
			$counts[ $filter ][ $value ] = ( isset( $counts[ $filter ][ $value ] ) ? $counts[ $filter ][ $value ] : 0 ) + $count;
		};

		foreach ( array_keys( $counts ) as $index => $filter ) {
			$others = $wanted;
			if ( ! $narrow ) {
				unset( $others[ $index ] );
			}
			foreach ( $mix as $row ) {
				$value = $row[ $index ];
				if ( ! $value || ! self::passes( $row, $others ) ) {
					continue;
				}
				if ( $index < 2 ) {
					if ( isset( $slugs[ $index ][ $value ] ) ) {
						$add( $filter, $slugs[ $index ][ $value ], $row[5] );
					}
				} elseif ( 'time' === $filter ) {
					foreach ( self::TIMES as $time ) {
						if ( $value <= $time ) {
							$add( $filter, $time, $row[5] );
						}
					}
				} elseif ( 'rating' === $filter ) {
					$add( $filter, self::TOP_RATING, $row[5] );
				} else {
					$add( $filter, $value, $row[5] );
					if ( 'VeganDiet' === $value ) {
						$add( $filter, 'VegetarianDiet', $row[5] );
					}
				}
			}
		}

		return $counts;
	}

	/**
	 * What each column of a mix row must hold.
	 *
	 * @param array $args Values from sanitize().
	 * @return array<int,mixed>
	 */
	private static function wanted( array $args ) {
		$wanted = [];
		if ( $args['course'] ) {
			$wanted[0] = array_flip( self::term_ids( 'courses', $args['course'] ) );
		}
		if ( $args['cuisine'] ) {
			$wanted[1] = array_flip( self::term_ids( 'cuisines', $args['cuisine'] ) );
		}
		if ( $args['diet'] ) {
			$wanted[2] = array_flip( self::diets_for( $args['diet'] ) );
		}
		if ( $args['time'] ) {
			$wanted[3] = $args['time'];
		}
		if ( $args['rating'] ) {
			$wanted[4] = 1;
		}
		return $wanted;
	}

	/**
	 * @param array $row    Row from mix().
	 * @param array $wanted Result of wanted().
	 * @return bool
	 */
	private static function passes( array $row, array $wanted ) {
		foreach ( $wanted as $index => $want ) {
			if ( is_array( $want ) ? ! isset( $want[ $row[ $index ] ] ) : ( ! $row[ $index ] || ( 3 === $index && $row[ $index ] > $want ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * IDs of courses or cuisines. An old link to one no recipe uses any more finds nothing.
	 *
	 * @param string   $source 'courses' or 'cuisines'.
	 * @param string[] $slugs  Term slugs.
	 * @return int[]
	 */
	private static function term_ids( $source, array $slugs ) {
		return array_values( array_map( 'intval', array_intersect_key( wp_list_pluck( self::filters()[ $source ], 'id', 'slug' ), array_flip( $slugs ) ) ) );
	}

	/**
	 * Card values that suit a diet: vegan recipes are vegetarian too.
	 *
	 * @param string[] $diets Chosen diets.
	 * @return string[]
	 */
	private static function diets_for( array $diets ) {
		return in_array( 'VegetarianDiet', $diets, true ) ? array_values( array_unique( array_merge( $diets, [ 'VeganDiet' ] ) ) ) : $diets;
	}

	/**
	 * Several lists of recipes at once, for before anyone searches.
	 *
	 * The lists and what they show are cached; whether each recipe may still be
	 * shown is not.
	 *
	 * @param array[]       $wanted By name: [ args: array for sanitize(), limit: int ], [ sections: int recipes per course, args ], or [ picks: int[] card IDs ].
	 * @param callable|null $choose Gets the card IDs of every list but sections, and returns the ones to show.
	 * @return array[] By name: recipes, or recipes by course ID for sections.
	 */
	public static function lists( array $wanted, $choose = null ) {
		$ready = Recipe_Index_Table::is_ready();
		$cache = $ready ? get_transient( self::LISTS_TRANSIENT ) : null;
		$cache = is_array( $cache ) && isset( $cache['lists'], $cache['recipes'] ) && count( $cache['lists'] ) < 60 ? $cache : [
			'lists'   => [],
			'recipes' => [],
		];
		$new   = false;
		$lists = [];
		$posts = [];
		foreach ( $wanted as $name => $list ) {
			$key = md5( wp_json_encode( $list ) );
			if ( ! isset( $cache['lists'][ $key ] ) ) {
				if ( isset( $list['picks'] ) ) {
					$cache['lists'][ $key ] = [ self::picks( $list['picks'] ) ];
				} else {
					$args                   = self::sanitize( $list['args'] ) + array_intersect_key(
						$list['args'],
						[
							'rank' => 1,
							'min'  => 1,
						]
					);
					$cache['lists'][ $key ] = isset( $list['sections'] ) ? self::sections( $args, $list['sections'] ) : [ self::ids( $args, $list['limit'] ) ];
				}
				$new = true;
			}
			$lists[ $name ] = $cache['lists'][ $key ];
			foreach ( $lists[ $name ] as $ids ) {
				$posts += $ids;
			}
		}
		if ( ! $posts ) {
			return array_fill_keys( array_keys( $wanted ), [] );
		}

		$open = self::still_open( array_keys( $posts ) );
		$flat = [];
		foreach ( $lists as $name => $groups ) {
			foreach ( $groups as $group => $ids ) {
				$lists[ $name ][ $group ] = array_keys( array_intersect_key( $ids, $open ) );
			}
			if ( ! isset( $wanted[ $name ]['sections'] ) ) {
				$flat[ $name ] = $lists[ $name ][0];
			}
		}
		foreach ( $choose ? $choose( $flat ) : [] as $name => $ids ) {
			$lists[ $name ] = [ $ids ];
		}

		$needed = [];
		foreach ( $lists as $groups ) {
			foreach ( $groups as $ids ) {
				$needed += array_intersect_key( $posts, array_flip( $ids ) );
			}
		}
		$missing = array_diff_key( $needed, $cache['recipes'] );
		if ( $missing ) {
			foreach ( self::recipes( $missing ) as $recipe ) {
				$cache['recipes'][ $recipe['id'] ] = $recipe;
			}
			$new = true;
		}
		if ( $new && $ready && ! $GLOBALS['wpdb']->last_error ) {
			self::$flushed = false;
			set_transient( self::LISTS_TRANSIENT, $cache, HOUR_IN_SECONDS );
		}

		// Kept recipes come without their photos: get those in one go.
		$images = array_filter( wp_list_pluck( array_intersect_key( $cache['recipes'], $needed ), 'image' ) );
		if ( $images ) {
			_prime_post_caches( array_unique( $images ), false, true );
		}

		$found = [];
		foreach ( $lists as $name => $groups ) {
			foreach ( $groups as $group => $ids ) {
				$groups[ $group ] = [];
				foreach ( $ids as $id ) {
					if ( isset( $cache['recipes'][ $id ] ) ) {
						$groups[ $group ][] = $cache['recipes'][ $id ];
					}
				}
			}
			$found[ $name ] = isset( $wanted[ $name ]['sections'] ) ? array_filter( $groups ) : $groups[0];
		}

		return $found;
	}

	/**
	 * Cards picked by hand that readers can open, in the order given.
	 *
	 * @param int[] $ids Card IDs.
	 * @return array<int,int> Card ID => post ID.
	 */
	private static function picks( array $ids ) {
		global $wpdb;

		if ( ! $ids ) {
			return [];
		}
		$holders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery -- $holders is a list of %d; the rest is prepared
		$rows  = (array) $wpdb->get_results( 'SELECT c.id, p.ID AS post_id ' . self::from_sql() . $wpdb->prepare( " AND c.id IN ({$holders})", $ids ) );
		$found = array_map( 'intval', wp_list_pluck( $rows, 'post_id', 'id' ) );

		return array_replace( array_intersect_key( array_flip( $ids ), $found ), $found );
	}

	/**
	 * For the editor: recipes to pick from, or the ones already picked.
	 *
	 * @param string $search  Words from the title; '' for the newest recipes.
	 * @param int[]  $include Cards to return instead, those readers can't open too.
	 * @return array[] { id, title, image: URL, available: bool }
	 */
	public static function to_pick( $search, array $include = [] ) {
		global $wpdb;

		$terms = [];
		$saved = [];
		if ( $include ) {
			$posts = self::picks( $include );
		} else {
			$sql   = '';
			$terms = array_slice( (array) preg_split( '/\s+/', $search, -1, PREG_SPLIT_NO_EMPTY ), 0, self::MAX_TERMS );
			foreach ( $terms as $term ) {
				$sql .= $wpdb->prepare( ' AND (s.title LIKE %s OR p.post_title LIKE %s)', '%' . $wpdb->esc_like( $term ) . '%', '%' . $wpdb->esc_like( $term ) . '%' );
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- built with prepare()
			$rows  = (array) $wpdb->get_results( 'SELECT c.id, p.ID AS post_id, s.title ' . self::from_sql() . $sql . ' ORDER BY p.post_date DESC, c.id DESC LIMIT 20' );
			$posts = array_map( 'intval', wp_list_pluck( $rows, 'post_id', 'id' ) );
			$saved = Recipe_Index_Table::is_ready() ? [] : wp_list_pluck( $rows, 'title', 'id' );
		}

		$found = [];
		foreach ( self::recipes( $posts ) as $recipe ) {
			// Without the table, the search read the title as last saved. Go by the published one.
			if ( isset( $saved[ $recipe['id'] ] ) && trim( wp_strip_all_tags( $saved[ $recipe['id'] ] ) ) !== $recipe['title']
				&& ! self::has_words( $terms, [ $recipe['title'], get_post_field( 'post_title', $posts[ $recipe['id'] ], 'raw' ) ] ) ) {
				continue;
			}
			$found[ $recipe['id'] ] = [
				'id'        => $recipe['id'],
				'title'     => html_entity_decode( $recipe['title'], ENT_QUOTES, 'UTF-8' ),
				'image'     => $recipe['image'] ? (string) wp_get_attachment_image_url( $recipe['image'], 'thumbnail' ) : '',
				'available' => true,
			];
		}
		foreach ( $include as $id ) {
			// Its title could be one its author hasn't published.
			$found += [
				$id => [
					'id'        => $id,
					'title'     => __( 'Recipe not available', 'mediavine-create' ),
					'image'     => '',
					'available' => false,
				],
			];
		}

		return array_values( $include ? array_replace( array_flip( $include ), $found ) : $found );
	}

	/**
	 * Whether each word is in one of the titles, ignoring case and accents as
	 * the database does.
	 *
	 * @param string[] $words  Words to find.
	 * @param string[] $titles Titles to look in.
	 * @return bool
	 */
	private static function has_words( array $words, array $titles ) {
		$plain  = static function ( $text ) {
			return self::lower( remove_accents( (string) $text ) );
		};
		$titles = $plain( implode( "\n", $titles ) );
		foreach ( $words as $word ) {
			if ( false === strpos( $titles, $plain( $word ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * The given cards readers can open right now.
	 *
	 * @param int[] $ids Card IDs.
	 * @return array<int,int> Keyed by card ID.
	 */
	private static function still_open( array $ids ) {
		global $wpdb;

		$holders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery -- $holders is a list of %d; the rest is prepared
		return array_flip( array_map( 'intval', $wpdb->get_col( 'SELECT c.id ' . self::from_sql() . $wpdb->prepare( " AND c.id IN ({$holders})", $ids ) ) ) );
	}

	/**
	 * What to show for each found card, in order.
	 *
	 * Text comes from the card's published copy, so edits that were saved but
	 * never published don't leak.
	 *
	 * @param array<int,int> $ids         Card ID => post ID, from search().
	 * @param bool           $description Whether to include descriptions, which means reading every published copy.
	 * @return array[]
	 */
	public static function recipes( array $ids, $description = false ) {
		global $wpdb;

		if ( ! $ids ) {
			return [];
		}

		$ready   = Recipe_Index_Table::is_ready();
		$copies  = $description || ! $ready;
		$columns = 'c.id, c.rating, c.rating_count' . ( $copies ? ', c.published' : '' ) . ( $ready ? ', s.title, s.category, s.total_time, s.thumbnail_id' : '' );
		$join    = $ready ? 'INNER JOIN ' . Recipe_Index_Table::table() . ' s ON s.creation = c.id' : '';
		$holders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery -- $holders is a list of %d; the rest is constants
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$columns} FROM {$wpdb->prefix}mv_creations c {$join} WHERE c.id IN ({$holders})",
				array_keys( $ids )
			),
			OBJECT_K
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery

		_prime_post_caches( array_values( array_unique( $ids ) ), true, true );

		$recipes = [];
		$images  = [];
		foreach ( $ids as $id => $post_id ) {
			$row  = isset( $rows[ $id ] ) ? $rows[ $id ] : null;
			$copy = $row && $copies ? json_decode( (string) $row->published ) : null;
			if ( ! $row || ( $copies && ! is_object( $copy ) ) ) {
				continue;
			}
			$card = $ready ? $row : $copy;

			$image = empty( $card->thumbnail_id ) ? (int) get_post_thumbnail_id( $post_id ) : (int) $card->thumbnail_id;
			if ( $image ) {
				$images[] = $image;
			}

			$title     = isset( $card->title ) && is_scalar( $card->title ) ? trim( wp_strip_all_tags( (string) $card->title ) ) : '';
			$recipes[] = [
				'id'           => $id,
				'url'          => get_permalink( $post_id ),
				'title'        => '' === $title ? get_the_title( $post_id ) : $title,
				'description'  => $copy && isset( $copy->description ) && is_scalar( $copy->description ) ? trim( wp_strip_all_tags( strip_shortcodes( (string) $copy->description ), true ) ) : '',
				'image'        => $image,
				'category'     => isset( $card->category ) && is_numeric( $card->category ) ? (int) $card->category : 0,
				'time'         => Recipe_Index_Table::seconds( $card ),
				'rating'       => (float) $row->rating,
				'rating_count' => (int) $row->rating_count,
			];
		}

		if ( $images ) {
			_prime_post_caches( array_values( array_unique( $images ) ), false, true );
		}

		return $recipes;
	}

	/**
	 * The filter choices this site has recipes for, plus which cards live in a
	 * post other than their main one. Cached until a card, post or term changes.
	 *
	 * @return array
	 */
	public static function filters() {
		$ready   = Recipe_Index_Table::is_ready();
		$filters = get_transient( self::FILTERS_TRANSIENT );
		if ( is_array( $filters ) && isset( $filters['ready'] ) && $filters['ready'] === $ready ) {
			return $filters;
		}

		$preview = ! $ready && Recipe_Index::is_editor_preview();
		$filters = Recipe_Index_Table::quietly(
			static function () use ( $ready, $preview ) {
				return self::build_filters( $ready || $preview );
			}
		);
		if ( ! $filters ) {
			return self::no_filters();
		}
		// A preview made from the cards themselves can hold unpublished choices.
		if ( ! $preview ) {
			self::$flushed    = false;
			$filters['ready'] = $ready;
			set_transient( self::FILTERS_TRANSIENT, $filters, 12 * HOUR_IN_SECONDS );
		}

		return $filters;
	}

	/**
	 * Drop the cached choices and searches after a change.
	 */
	public static function flush() {
		if ( self::$flushed ) {
			return;
		}
		self::$flushed = true;
		self::delete_cached();
		// Again at the end, in case another visit cached them halfway through a long import.
		if ( ! has_action( 'shutdown', [ __CLASS__, 'delete_cached' ] ) ) {
			add_action( 'shutdown', [ __CLASS__, 'delete_cached' ] );
			// After that, so the pages aren't rebuilt from old choices.
			add_action( 'shutdown', [ Recipe_Index::class, 'clear_pages' ], 11 );
		}
	}

	/**
	 * Delete the caches right away. Use flush() instead.
	 */
	public static function delete_cached() {
		self::$sampled = null;
		delete_transient( self::FILTERS_TRANSIENT );
		delete_transient( self::LISTS_TRANSIENT );
		delete_transient( self::INGREDIENTS_TRANSIENT );
		wp_cache_set( 'last_changed', microtime(), 'cre_recipe_index' );
	}

	/**
	 * Diet names by the value stored on a card.
	 *
	 * @return array<string,string>
	 */
	public static function diet_labels() {
		return [
			'DiabeticDiet'   => __( 'Diabetic', 'mediavine-create' ),
			'GlutenFreeDiet' => __( 'Gluten-Free', 'mediavine-create' ),
			'HalalDiet'      => __( 'Halal', 'mediavine-create' ),
			'HinduDiet'      => __( 'Hindu', 'mediavine-create' ),
			'KosherDiet'     => __( 'Kosher', 'mediavine-create' ),
			'LowCalorieDiet' => __( 'Low-Calorie', 'mediavine-create' ),
			'LowFatDiet'     => __( 'Low-Fat', 'mediavine-create' ),
			'LowLactoseDiet' => __( 'Low-Lactose', 'mediavine-create' ),
			'LowSaltDiet'    => __( 'Low-Salt', 'mediavine-create' ),
			'VeganDiet'      => __( 'Vegan', 'mediavine-create' ),
			'VegetarianDiet' => __( 'Vegetarian', 'mediavine-create' ),
		];
	}

	/**
	 * @return array Filters with nothing to choose from.
	 */
	private static function no_filters() {
		return [
			'total'    => 0,
			'rated'    => 0,
			'timed'    => false,
			'courses'  => [],
			'cuisines' => [],
			'diets'    => [],
			'times'    => [],
			'ratings'  => [],
			'mix'      => [],
			'moved'    => [],
		];
	}

	/**
	 * @param bool $choices Whether to look for choices, or only count recipes for the plain list.
	 * @return array|null Null after a database error.
	 */
	private static function build_filters( $choices ) {
		global $wpdb;

		$moved = self::find_moved_cards();
		$from  = self::from_sql( $moved );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- $from is built with prepare()
		$counts = (array) $wpdb->get_row( "SELECT COUNT(*) AS total, SUM(c.rating_count > 0) AS rated {$from}", ARRAY_A );
		$mix    = $choices && ! $wpdb->last_error ? self::read_mix( $from ) : [];
		if ( $wpdb->last_error || null === $mix ) {
			return null;
		}
		$total = isset( $counts['total'] ) ? (int) $counts['total'] : 0;
		$found = [
			'total' => $total,
			'moved' => $moved,
		];
		if ( ! $choices ) {
			return array_merge( self::no_filters(), $found );
		}

		$sums = array_fill( 0, 5, [] );
		foreach ( $mix as $row ) {
			foreach ( $sums as $index => $values ) {
				$sums[ $index ][ $row[ $index ] ] = ( isset( $values[ $row[ $index ] ] ) ? $values[ $row[ $index ] ] : 0 ) + $row[5];
			}
		}
		$within = static function ( $minutes ) use ( $sums ) {
			$sum = 0;
			foreach ( $sums[3] as $time => $count ) {
				$sum += $time && $time <= $minutes ? $count : 0;
			}
			return $sum;
		};
		// A choice that matches everything, or nothing, doesn't narrow anything.
		$narrows = static function ( $count ) use ( $total ) {
			return $count && $count < $total;
		};

		arsort( $sums[2] );
		return array_merge(
			$found,
			[
				'rated'    => isset( $counts['rated'] ) ? (int) $counts['rated'] : 0,
				'timed'    => $total > ( isset( $sums[3][0] ) ? $sums[3][0] : 0 ),
				'courses'  => self::term_choices( $sums[0], 'category' ),
				'cuisines' => self::term_choices( $sums[1], 'mv_cuisine' ),
				'diets'    => array_values( array_intersect( array_keys( $sums[2] ), array_keys( self::diet_labels() ) ) ),
				'times'    => array_values(
					array_filter(
						self::TIMES,
						static function ( $minutes ) use ( $narrows, $within ) {
							return $narrows( $within( $minutes ) );
						}
					)
				),
				'ratings'  => $narrows( isset( $sums[4][1] ) ? $sums[4][1] : 0 ) ? [ self::TOP_RATING ] : [],
				'mix'      => $mix,
			]
		);
	}

	/**
	 * The courses or cuisines recipes use, most used first.
	 *
	 * @param array<int,int> $counts   Recipes by term ID.
	 * @param string         $taxonomy Taxonomy.
	 * @return array[] { id, slug, name }
	 */
	private static function term_choices( array $counts, $taxonomy ) {
		unset( $counts[0] );
		arsort( $counts );
		$counts = array_slice( $counts, 0, self::MAX_CHOICES, true );
		if ( ! $counts ) {
			return [];
		}

		$terms = get_terms(
			[
				'taxonomy'   => $taxonomy,
				'include'    => array_keys( $counts ),
				'hide_empty' => false,
				'orderby'    => 'include',
			]
		);

		$choices = [];
		foreach ( is_array( $terms ) ? $terms : [] as $term ) {
			if ( 'category' === $taxonomy && (int) get_option( 'default_category' ) === $term->term_id && 'uncategorized' === $term->slug ) {
				continue;
			}
			$choices[] = [
				'id'   => $term->term_id,
				'slug' => $term->slug,
				'name' => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
			];
		}

		return $choices;
	}

	/**
	 * Cards whose main post readers can't open, but which are also in a post
	 * they can.
	 *
	 * @return array<int,int> Card ID => post ID.
	 */
	private static function find_moved_cards() {
		global $wpdb;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery -- visible_sql() is prepared; $holders is a list of %d
		$visible = self::visible_sql();
		$rows    = $wpdb->get_results(
			"SELECT c.id, c.associated_posts FROM {$wpdb->prefix}mv_creations c
			LEFT JOIN {$wpdb->posts} p ON p.ID = c.canonical_post_id AND {$visible}
			WHERE c.type = 'recipe' AND p.ID IS NULL AND c.associated_posts LIKE '[%'
				AND c.associated_posts <> CONCAT('[\"', COALESCE(c.canonical_post_id, 0), '\"]')
			ORDER BY c.id DESC LIMIT 500"
		);

		$candidates = [];
		foreach ( (array) $rows as $row ) {
			$posts = json_decode( $row->associated_posts, true );
			$posts = is_array( $posts ) ? array_filter( array_map( 'absint', array_filter( $posts, 'is_scalar' ) ) ) : [];
			if ( $posts ) {
				$candidates[ (int) $row->id ] = array_slice( $posts, 0, 20 );
			}
		}
		if ( ! $candidates ) {
			return [];
		}

		$post_ids = array_values( array_unique( array_merge( ...array_values( $candidates ) ) ) );
		$holders  = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		$open     = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT p.ID FROM {$wpdb->posts} p WHERE p.ID IN ({$holders})", $post_ids ) . " AND {$visible}" ) );
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders,WordPress.DB.DirectDatabaseQuery

		$moved = [];
		foreach ( $candidates as $id => $posts ) {
			$found = array_values( array_intersect( $posts, $open ) );
			if ( $found ) {
				$moved[ $id ] = $found[0];
			}
		}

		return array_slice( $moved, 0, self::MAX_MOVED, true );
	}

	/**
	 * SQL: post `p` is one any visitor can open without a password.
	 *
	 * @return string
	 */
	private static function visible_sql() {
		global $wpdb;

		$types   = array_values( array_diff( array_filter( get_post_types(), 'is_post_type_viewable' ), [ 'attachment' ] ) );
		$types   = $types ? $types : [ 'post' ];
		$holders = implode( ',', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders -- $holders is a list of %s
		return $wpdb->prepare( "p.post_status = 'publish' AND p.post_password = '' AND p.post_type IN ({$holders})", $types );
	}

	/**
	 * FROM and WHERE for every recipe readers can reach. Like every public card
	 * route, it leaves out cards that aren't published (see
	 * Creations::is_publicly_visible()). `c` is the card row, which can hold
	 * unpublished edits; `s` has a row only for published cards and holds what
	 * is published, so match on that. Naming c.published here would make the
	 * database read every copy.
	 *
	 * @param array<int,int>|null $moved Result of find_moved_cards(); null reads the cached one.
	 * @return string
	 */
	private static function from_sql( $moved = null ) {
		global $wpdb;

		$moved   = null === $moved ? self::filters()['moved'] : $moved;
		$post_id = 'c.canonical_post_id';
		if ( $moved ) {
			$post_id = 'CASE c.id';
			foreach ( $moved as $card => $post ) {
				$post_id .= sprintf( ' WHEN %d THEN %d', $card, $post );
			}
			$post_id .= ' ELSE c.canonical_post_id END';
		}

		// Until the table is ready there is only the plain list, and the editor's
		// preview: both can take the few values they need from the card itself.
		$source = Recipe_Index_Table::is_ready()
			? Recipe_Index_Table::table() . ' s ON s.creation = c.id'
			: "{$wpdb->prefix}mv_creations s ON s.id = c.id AND s.published IS NOT NULL";

		return "FROM {$wpdb->prefix}mv_creations c INNER JOIN {$wpdb->posts} p ON p.ID = {$post_id}
			INNER JOIN {$source}
			WHERE c.type = 'recipe' AND " . self::visible_sql();
	}

	/**
	 * SQL for the reader's search and filters.
	 *
	 * @param array $args Values from sanitize().
	 * @return string
	 */
	private static function filter_sql( array $args ) {
		global $wpdb;

		$sql = '';

		foreach ( [
			'course'  => [ 'courses', 'category' ],
			'cuisine' => [ 'cuisines', 'secondary_term' ],
		] as $arg => $source ) {
			if ( $args[ $arg ] ) {
				$ids  = self::term_ids( $source[0], $args[ $arg ] );
				$sql .= $ids ? sprintf( ' AND s.%s IN (%s)', $source[1], implode( ',', $ids ) ) : ' AND 1 = 0';
			}
		}

		if ( $args['diet'] ) {
			$diets   = self::diets_for( $args['diet'] );
			$holders = implode( ',', array_fill( 0, count( $diets ), '%s' ) );
			$sql    .= $wpdb->prepare( " AND s.suitable_for_diet IN ({$holders})", $diets ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders -- $holders is a list of %s
		}
		if ( $args['time'] ) {
			$sql .= $wpdb->prepare( ' AND s.total_time > 0 AND s.total_time <= %d', $args['time'] * 60 );
		}
		if ( $args['rating'] ) {
			$sql .= $wpdb->prepare( ' AND c.rating_count > 0 AND c.rating >= %f', $args['rating'] );
		}
		if ( ! empty( $args['min'] ) ) {
			$sql .= $wpdb->prepare( ' AND c.rating_count >= %d', $args['min'] );
		}

		// Leaving out butter leaves out peanut butter too: better one recipe too few.
		foreach ( $args['without'] as $key ) {
			$sql .= $wpdb->prepare( " AND REPLACE(s.names, ',', '--') NOT LIKE %s", '%-' . $wpdb->esc_like( $key ) . '-%' );
		}

		// Every word must appear somewhere on the recipe, in any order, so
		// "brown sugar chocolate chips" finds recipes using both.
		$wanted = self::wanted_sql( $args );
		if ( $wanted ) {
			$sql .= ' AND (' . implode( empty( $args['loose'] ) ? ' AND ' : ' OR ', $wanted ) . ')';
		}

		return $sql;
	}

	/**
	 * SQL for each word and ingredient asked for.
	 *
	 * @param array $args Values from sanitize().
	 * @return string[]
	 */
	private static function wanted_sql( array $args ) {
		global $wpdb;

		$wanted = array_map( [ __CLASS__, 'term_sql' ], self::terms( $args['q'] ) );
		foreach ( $args['with'] as $key ) {
			$wanted[] = $wpdb->prepare( 's.names LIKE %s', '%,' . $wpdb->esc_like( $key ) . ',%' );
		}
		return $wanted;
	}

	/**
	 * SQL: a recipe has a word somewhere.
	 *
	 * @param string $term Search word.
	 * @return string
	 */
	private static function term_sql( $term ) {
		$any = [
			self::match_sql( 's.title', $term ),
			self::match_sql( 'p.post_title', $term ),
			self::match_sql( 's.keywords', $term ),
			self::match_sql( 's.ingredients', $term ),
		];
		foreach ( [
			'category'       => 'courses',
			'secondary_term' => 'cuisines',
		] as $column => $source ) {
			$ids = [];
			foreach ( self::filters()[ $source ] as $choice ) {
				if ( self::name_matches( $choice['name'], $term ) ) {
					$ids[] = (int) $choice['id'];
				}
			}
			if ( $ids ) {
				$any[] = "s.{$column} IN (" . implode( ',', $ids ) . ')';
			}
		}

		// COALESCE: one missing value would make the whole test unknown, and a count of matches with it.
		return 'COALESCE(' . implode( ' OR ', $any ) . ', 0)';
	}

	/**
	 * @param array $args Values from sanitize().
	 * @return string
	 */
	private static function order_sql( array $args ) {
		$orders = [
			'newest' => 'p.post_date DESC, c.id DESC',
			// Weighed by the number of ratings, so a single 5-star rating doesn't beat 200 averaging 4.9.
			'rating' => '(COALESCE(c.rating, 0) * COALESCE(c.rating_count, 0) + 20) / (COALESCE(c.rating_count, 0) + 5) DESC, c.rating_count DESC, c.id DESC',
			'quick'  => '(COALESCE(s.total_time, 0) = 0), s.total_time, c.id DESC',
			'title'  => 's.title, c.id',
		];
		$ranks  = [
			'highest' => 'c.rating DESC, c.rating_count DESC, c.id DESC',
			'most'    => 'c.rating_count DESC, c.rating DESC, c.id DESC',
		];
		if ( isset( $args['rank'], $ranks[ $args['rank'] ] ) ) {
			return $ranks[ $args['rank'] ];
		}

		// Dishes named after the search come before dishes that only use it.
		$named = [];
		foreach ( self::terms( $args['q'] ) as $term ) {
			$named[] = self::match_sql( 's.title', $term );
		}

		return ( empty( $args['loose'] ) ? '' : '(' . implode( ' + ', array_map( static function ( $sql ) {
			return "({$sql})";
		}, self::wanted_sql( $args ) ) ) . ') DESC, ' )
			. ( $named ? 'CASE WHEN ' . implode( ' AND ', $named ) . ' THEN 0 ELSE 1 END, ' : '' ) . $orders[ $args['sort'] ];
	}

	/**
	 * The words to look for.
	 *
	 * @param string $search Sanitized search text.
	 * @return string[]
	 */
	public static function terms( $search ) {
		$words = preg_split( '/[^\p{L}\p{M}\p{N}\'’]+/u', self::lower( $search ), -1, PREG_SPLIT_NO_EMPTY );
		$words = array_values( array_unique( array_filter( array_map( static function ( $word ) {
			// Not trim(): it works on bytes, and cuts letters that share one with ’.
			return (string) preg_replace( "/^['’]+|['’]+$/u", '', $word );
		}, $words ? $words : [] ), 'strlen' ) ) );

		$useful = array_values( array_filter( $words, static function ( $word ) {
			return ! in_array( $word, self::IGNORED_WORDS, true ) && ( strlen( $word ) > 1 );
		} ) );

		return array_slice( $useful ? $useful : $words, 0, self::MAX_TERMS );
	}

	/**
	 * Lowercase, on hosts without mbstring too.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function lower( $text ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $text ) : strtolower( $text );
	}

	/**
	 * Other whole words that mean the same as a search word: its singular or plural.
	 *
	 * @param string $term Lowercase word.
	 * @return string[]
	 */
	private static function word_forms( $term ) {
		if ( mb_strlen( $term ) < 4 || ! preg_match( '/^\p{Latin}+$/u', $term ) || 'ss' === substr( $term, -2 ) ) {
			return [];
		}
		if ( 'ies' === substr( $term, -3 ) ) {
			return [ substr( $term, 0, -1 ), substr( $term, 0, -3 ) . 'y' ];
		}
		if ( 'es' === substr( $term, -2 ) ) {
			return [ substr( $term, 0, -1 ), substr( $term, 0, -2 ) ];
		}
		if ( 's' === substr( $term, -1 ) ) {
			return [ substr( $term, 0, -1 ) ];
		}
		if ( preg_match( '/[^aeiou]y$/', $term ) ) {
			return [ substr( $term, 0, -1 ) . 'ies' ];
		}
		return [];
	}

	/**
	 * SQL: a text column contains a word starting with the term, or its
	 * singular or plural. "egg" finds eggs but not veggies. Uses LIKE, so the
	 * table's collation makes "creme" find "Crème".
	 *
	 * @param string $column Column or expression; never reader input.
	 * @param string $term   Lowercase word.
	 * @return string
	 */
	private static function match_sql( $column, $term ) {
		global $wpdb;

		$like = $wpdb->esc_like( $term );
		// Scripts that don't put spaces between words.
		if ( ! preg_match( '/^[\p{Latin}\p{N}\p{M}\'’]+$/u', $term ) ) {
			return $wpdb->prepare( "{$column} LIKE %s", "%{$like}%" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		}

		$words = "CONCAT(' ', {$column}, ' ')";
		foreach ( [ '-', '(', ')', ',', '/', '.' ] as $mark ) {
			$words = "REPLACE({$words}, '{$mark}', ' ')";
		}

		$forms = self::word_forms( $term );
		$short = $like;
		$sql   = $wpdb->prepare( "{$words} LIKE %s", "% {$like}%" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $forms as $form ) {
			$sql .= $wpdb->prepare( " OR {$words} LIKE %s", "% {$form} %" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			// Longest shared beginning, for the cheap check below.
			while ( 0 !== strpos( $form, $short ) ) {
				$short = mb_substr( $short, 0, -1 );
			}
		}

		// The plain LIKE rules out most rows before the REPLACEs run.
		return $wpdb->prepare( "({$column} LIKE %s AND ({$sql}))", "%{$short}%" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
	}

	/**
	 * match_sql() for a course or cuisine name.
	 *
	 * @param string $name Term name.
	 * @param string $term Lowercase word.
	 * @return bool
	 */
	private static function name_matches( $name, $term ) {
		$name = ' ' . preg_replace( '/[^\p{L}\p{N}]+/u', ' ', remove_accents( self::lower( $name ) ) ) . ' ';
		if ( false !== strpos( $name, ' ' . remove_accents( $term ) ) ) {
			return true;
		}
		foreach ( self::word_forms( $term ) as $form ) {
			if ( false !== strpos( $name, ' ' . remove_accents( $form ) . ' ' ) ) {
				return true;
			}
		}
		return false;
	}
}
