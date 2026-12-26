<?php
namespace Mediavine\Create;

/**
 * What a recipe index holds and how it is arranged, saved as one value: a
 * preset and only the changes made to it:
 * {"v":1,"preset":"front","changes":{"rows":["search","row_diet","row_diet:2",
 * "results"],"pieces":{"row_diet:2":{"diet":"VeganDiet"}}}}.
 *
 * Every section has an ID: its kind, and a number when the page holds more than
 * one of that kind.
 *
 * Reading is forgiving, so an old, damaged or hand-edited value never breaks a
 * page: unknown sections and values are skipped and the preset fills the gaps.
 */
class Recipe_Index_Config {

	const VERSION = 1;

	const DEFAULT_PRESET = 'front';

	/** Longest saved value read, in bytes. */
	const MAX_LENGTH = 8000;

	/** Longest title a publisher can give a section. */
	const MAX_LABEL = 60;

	/** Sections the page can't work without. */
	const REQUIRED = [ 'search', 'results' ];

	/** Rows of recipes. A page can hold several of each. */
	const RECIPE_ROWS = [ 'row_time', 'row_loved', 'row_new', 'row_diet', 'row_course', 'row_picks' ];

	/** Most rows of recipes on a page. Each is a query and a dozen photos. */
	const MAX_RECIPE_ROWS = 10;

	/** Most recipes picked by hand for one row. */
	const MAX_PICKS = 24;

	const FILTERS = [ 'time', 'course', 'diet', 'rating', 'cuisine' ];

	/** The presets. A piece's first value is its default; `pieces` holds what differs. */
	const PRESETS = [
		'front' => [
			'rows'   => [ 'search', 'courses', 'row_time', 'row_loved', 'row_diet', 'results' ],
			'pieces' => [],
		],
		'side'  => [
			'rows'   => [ 'search', 'ingredients', 'quick', 'results' ],
			'pieces' => [
				'search'  => [ 'filters' => 'side' ],
				'results' => [ 'narrow' => 'hide' ],
			],
		],
		'menu'  => [
			'rows'   => [ 'search', 'courses', 'quick', 'results' ],
			'pieces' => [
				'search'  => [ 'filters' => 'none' ],
				'courses' => [ 'look' => 'names' ],
				'results' => [
					'look'   => 'menu',
					'sort'   => 'rating',
					'narrow' => 'hide',
				],
			],
		],
	];

	/**
	 * The presets with their names, for the editor.
	 *
	 * @return array[]
	 */
	public static function presets() {
		$text = [
			'front' => [ __( 'Front page', 'mediavine-create' ), __( 'Course photos and rows of recipes to browse, with search on top.', 'mediavine-create' ) ],
			'side'  => [ __( 'Side checklist', 'mediavine-create' ), __( 'Every filter in view beside the recipes. Best for big collections.', 'mediavine-create' ) ],
			'menu'  => [ __( 'The menu', 'mediavine-create' ), __( 'Recipes grouped by course, like a restaurant menu.', 'mediavine-create' ) ],
		];

		$presets = [];
		foreach ( self::PRESETS as $key => $preset ) {
			$presets[] = array_merge(
				[
					'value'       => $key,
					'label'       => $text[ $key ][0],
					'description' => $text[ $key ][1],
				],
				$preset
			);
		}

		return $presets;
	}

	/**
	 * Every kind of section a page can hold and what can be changed about it.
	 *
	 * An option without `values` is free text. One with `choices` names a list
	 * from the site's own recipes; '' picks for the publisher, as `auto` says.
	 * `recipes` is a list of card IDs.
	 *
	 * @return array[] Keyed by kind.
	 */
	public static function pieces() {
		static $pieces = [];
		$locale        = determine_locale();
		if ( isset( $pieces[ $locale ] ) ) {
			return $pieces[ $locale ];
		}

		$shown  = [
			'show' => __( 'Show', 'mediavine-create' ),
			'hide' => __( 'Hide', 'mediavine-create' ),
		];
		$hidden = array_reverse( $shown, true );
		$option = static function ( $label, array $values ) {
			return [
				'label'  => $label,
				'values' => $values,
			];
		};
		$counts = static function ( array $numbers ) {
			return array_combine( $numbers, array_map( 'number_format_i18n', $numbers ) );
		};
		$ratings = [];
		foreach ( [ 1, 3, 5, 10, 25, 50, 100 ] as $number ) {
			/* translators: %s: number of ratings */
			$ratings[ $number ] = sprintf( _n( '%s rating', '%s ratings', $number, 'mediavine-create' ), number_format_i18n( $number ) );
		}
		$row    = static function ( $label, $note, array $extra ) use ( $option, $counts ) {
			return [
				'label'   => $label,
				'note'    => $note,
				'repeat'  => true,
				'options' => array_merge(
					[ 'title' => [ 'label' => __( 'Title', 'mediavine-create' ) ] ],
					$extra,
					[ 'count' => $option( __( 'Recipes', 'mediavine-create' ), $counts( [ 8, 4, 6, 12 ] ) ) ]
				),
			];
		};
		$first  = [
			'first' => $option(
				__( 'Show first', 'mediavine-create' ),
				[
					'loved' => __( 'Readers’ favorites', 'mediavine-create' ),
					'new'   => __( 'Newest', 'mediavine-create' ),
				]
			),
		];

		$pieces[ $locale ] = [
			'search'      => [
				'label'   => __( 'Search Box', 'mediavine-create' ),
				'note'    => __( 'Always on. Filters live here too.', 'mediavine-create' ),
				'options' => [
					'filters' => $option(
						__( 'Filters', 'mediavine-create' ),
						[
							'top'  => __( 'Button beside the search box', 'mediavine-create' ),
							'side' => __( 'List at the side', 'mediavine-create' ),
							'none' => __( 'No filters', 'mediavine-create' ),
						]
					),
					'time'    => $option( __( 'Time', 'mediavine-create' ), $shown ),
					'course'  => $option( __( 'Course', 'mediavine-create' ), $shown ),
					'diet'    => $option( __( 'Diet', 'mediavine-create' ), $shown ),
					'rating'  => $option( __( 'Rating', 'mediavine-create' ), $shown ),
					'cuisine' => $option( __( 'Cuisine', 'mediavine-create' ), $shown ),
				],
			],
			'ingredients' => [
				'label'   => __( 'Ingredients', 'mediavine-create' ),
				'note'    => __( 'Readers pick what they have and see what they can cook.', 'mediavine-create' ),
				'options' => [
					'title'   => [ 'label' => __( 'Title', 'mediavine-create' ) ],
					'popular' => $option( __( 'Suggest common ingredients', 'mediavine-create' ), $shown ),
					'without' => $option( __( 'Let readers leave some out', 'mediavine-create' ), $shown ),
				],
			],
			'courses'     => [
				'label'   => __( 'Courses', 'mediavine-create' ),
				'note'    => __( 'Jump to dinner, desserts and so on.', 'mediavine-create' ),
				'options' => [
					'look' => $option(
						__( 'Style', 'mediavine-create' ),
						[
							'photos' => __( 'Photos', 'mediavine-create' ),
							'names'  => __( 'Names', 'mediavine-create' ),
						]
					),
				],
			],
			'quick'       => [
				'label'   => __( 'Quick Filters', 'mediavine-create' ),
				'note'    => __( 'One-tap buttons.', 'mediavine-create' ),
				'options' => [
					'time'    => $option( __( 'Under 30 min', 'mediavine-create' ), $shown ),
					'rating'  => $option( __( 'Top rated', 'mediavine-create' ), $shown ),
					'diet'    => $option( __( 'Diets', 'mediavine-create' ), $shown ),
					'cuisine' => $option( __( 'Cuisines', 'mediavine-create' ), $hidden ),
				],
			],
			'row_picks'   => [
				'label'   => __( 'Hand-Picked Recipes', 'mediavine-create' ),
				'note'    => __( 'Recipes you choose, in your order.', 'mediavine-create' ),
				'repeat'  => true,
				'options' => [
					'title'   => [ 'label' => __( 'Title', 'mediavine-create' ) ],
					'recipes' => [
						'label'   => __( 'Recipes', 'mediavine-create' ),
						'recipes' => self::MAX_PICKS,
					],
				],
			],
			'row_time'    => $row(
				__( 'Quick Recipes', 'mediavine-create' ),
				__( 'Ready in 30 minutes, or a time you choose.', 'mediavine-create' ),
				[
					'time' => $option(
						__( 'Ready in', 'mediavine-create' ),
						[
							30 => __( '30 minutes', 'mediavine-create' ),
							15 => __( '15 minutes', 'mediavine-create' ),
							45 => __( '45 minutes', 'mediavine-create' ),
							60 => __( '1 hour', 'mediavine-create' ),
						]
					),
				] + $first
			),
			'row_loved'   => $row(
				__( 'Readers’ Favorites', 'mediavine-create' ),
				__( 'Your best-rated recipes.', 'mediavine-create' ),
				[
					'rank' => $option(
						__( 'Rank by', 'mediavine-create' ),
						[
							'balanced' => __( 'Balanced', 'mediavine-create' ),
							'highest'  => __( 'Highest rated', 'mediavine-create' ),
							'most'     => __( 'Most rated', 'mediavine-create' ),
						]
					) + [
						'help' => [
							'balanced' => __( 'Counts both stars and number of ratings, so 4.9 from 400 readers beats 5.0 from one.', 'mediavine-create' ),
							'highest'  => __( 'Most stars first, however few ratings. Raise the minimum below to be stricter.', 'mediavine-create' ),
							'most'     => __( 'The recipes rated by the most readers first, whatever their stars.', 'mediavine-create' ),
						],
					],
					'min'  => $option( __( 'Only with at least', 'mediavine-create' ), $ratings ),
				]
			),
			'row_new'     => $row(
				__( 'Newest Recipes', 'mediavine-create' ),
				__( 'Your latest posts.', 'mediavine-create' ),
				[
					'course' => [
						'label'   => __( 'Course', 'mediavine-create' ),
						'choices' => 'courses',
						'auto'    => __( 'Every course', 'mediavine-create' ),
					],
				]
			),
			'row_diet'    => $row(
				__( 'Recipes for a Diet', 'mediavine-create' ),
				__( 'One diet, such as vegan.', 'mediavine-create' ),
				[
					'diet' => [
						'label'   => __( 'Diet', 'mediavine-create' ),
						'choices' => 'diets',
						'auto'    => __( 'The one with the most recipes', 'mediavine-create' ),
					],
				] + $first
			),
			'row_course'  => $row(
				__( 'Recipes from a Course', 'mediavine-create' ),
				__( 'One course, such as dinner.', 'mediavine-create' ),
				[
					'course' => [
						'label'   => __( 'Course', 'mediavine-create' ),
						'choices' => 'courses',
						'auto'    => __( 'The one with the most recipes', 'mediavine-create' ),
					],
				] + $first
			),
			'results'     => [
				'label'   => __( 'All Recipes', 'mediavine-create' ),
				'note'    => __( 'Always last, so every recipe can be found.', 'mediavine-create' ),
				'options' => [
					'look'        => $option(
						__( 'Style', 'mediavine-create' ),
						[
							'grid' => __( 'Photo grid', 'mediavine-create' ),
							'rows' => __( 'Photo and text rows', 'mediavine-create' ),
							'menu' => __( 'Grouped by course', 'mediavine-create' ),
						]
					),
					'count'       => $option( __( 'Recipes per page', 'mediavine-create' ), $counts( [ 12, 24, 36, 48, 60 ] ) ),
					'sort'        => $option(
						__( 'Show first', 'mediavine-create' ),
						[
							'newest' => __( 'Newest', 'mediavine-create' ),
							'rating' => __( 'Top rated', 'mediavine-create' ),
							'quick'  => __( 'Quickest', 'mediavine-create' ),
							'title'  => __( 'A to Z', 'mediavine-create' ),
						]
					),
					'sorting'     => $option( __( 'Sort menu', 'mediavine-create' ), $shown ),
					'narrow'      => $option( __( 'Suggest filters after a search', 'mediavine-create' ), $shown ),
					'time'        => $option( __( 'Time', 'mediavine-create' ), $shown ),
					'rating'      => $option( __( 'Rating', 'mediavine-create' ), $shown ),
					'course'      => $option( __( 'Course', 'mediavine-create' ), $hidden ),
					'description' => $option( __( 'Description', 'mediavine-create' ), $hidden ),
				],
			],
		];

		foreach ( $pieces[ $locale ] as $key => &$piece ) {
			// The rules normalize_rows() keeps, for the editor.
			$piece['required'] = in_array( $key, self::REQUIRED, true );
			$piece['repeat']   = ! empty( $piece['repeat'] );
			foreach ( $piece['options'] as &$info ) {
				// Said outright, because JavaScript sorts number keys.
				$info['default'] = isset( $info['values'] ) ? (string) key( $info['values'] ) : '';
			}
			unset( $info );
		}
		unset( $piece );

		return $pieces[ $locale ];
	}

	/**
	 * Fill a saved value in from its preset.
	 *
	 * @param mixed $raw JSON string or array.
	 * @return array `preset`, `rows` and every piece's options in `pieces`.
	 */
	public static function resolve( $raw ) {
		$raw     = self::decode( $raw );
		$key     = isset( $raw['preset'] ) && is_string( $raw['preset'] ) && isset( self::PRESETS[ $raw['preset'] ] ) ? $raw['preset'] : self::DEFAULT_PRESET;
		$preset  = self::PRESETS[ $key ];
		$changes = isset( $raw['changes'] ) && is_array( $raw['changes'] ) ? $raw['changes'] : [];
		$rows    = isset( $changes['rows'] ) && is_array( $changes['rows'] ) ? self::normalize_rows( $changes['rows'] ) : [];

		$design = [
			'preset' => $key,
			'rows'   => $rows ? $rows : $preset['rows'],
			'pieces' => [],
		];
		$kinds = self::pieces();
		// Kinds that aren't in use too: their settings are kept for when they are put back.
		foreach ( array_unique( array_merge( $design['rows'], array_keys( $kinds ) ) ) as $piece ) {
			$design['pieces'][ $piece ] = [];
			foreach ( $kinds[ self::kind( $piece ) ]['options'] as $option => $info ) {
				$value = isset( $changes['pieces'][ $piece ][ $option ] ) && is_scalar( $changes['pieces'][ $piece ][ $option ] ) ? (string) $changes['pieces'][ $piece ][ $option ] : null;
				if ( isset( $info['choices'] ) ) {
					// Checked against the site's recipes when it is used: they change.
					$value = null !== $value && preg_match( '/^[A-Za-z0-9_%-]{1,200}$/', $value ) ? $value : '';
				} elseif ( isset( $info['recipes'] ) ) {
					$value = implode( ',', array_slice( wp_parse_id_list( substr( (string) $value, 0, 1000 ) ), 0, $info['recipes'] ) );
					$value = '0' === $value ? '' : $value;
				} elseif ( ! isset( $info['values'] ) ) {
					$value = null === $value ? '' : self::label( $value );
				} elseif ( null === $value || ! isset( $info['values'][ $value ] ) ) {
					$value = isset( $preset['pieces'][ $piece ][ $option ] ) ? $preset['pieces'][ $piece ][ $option ] : $info['default'];
				}
				$design['pieces'][ $piece ][ $option ] = $value;
			}
		}

		return $design;
	}

	/**
	 * Clean a value: the preset and only what differs from it.
	 *
	 * @param mixed $raw JSON string or array.
	 * @return string JSON, or '' for the default preset unchanged.
	 */
	public static function sanitize( $raw ) {
		$design = self::resolve( $raw );
		$preset = self::resolve( [ 'preset' => $design['preset'] ] );

		$changes = [];
		$kinds   = self::pieces();
		if ( $design['rows'] !== $preset['rows'] ) {
			$changes['rows'] = $design['rows'];
		}
		foreach ( $design['pieces'] as $piece => $options ) {
			// A second section of a kind starts from the kind's own defaults.
			$from    = isset( $preset['pieces'][ $piece ] ) ? $preset['pieces'][ $piece ] : wp_list_pluck( $kinds[ self::kind( $piece ) ]['options'], 'default' );
			$changed = array_diff_assoc( $options, $from );
			if ( $changed ) {
				$changes['pieces'][ $piece ] = $changed;
			}
		}
		if ( ! $changes && self::DEFAULT_PRESET === $design['preset'] ) {
			return '';
		}

		return (string) wp_json_encode(
			[
				'v'       => self::VERSION,
				'preset'  => $design['preset'],
				'changes' => (object) $changes,
			],
			JSON_UNESCAPED_UNICODE
		);
	}

	/**
	 * The kind of a section: "row_diet:2" is a row_diet.
	 *
	 * @param string $id Section ID.
	 * @return string
	 */
	public static function kind( $id ) {
		return explode( ':', $id, 2 )[0];
	}

	/**
	 * Keep only arrangements that work: a search box and results always, results
	 * last, and no more rows of recipes than a page can load quickly.
	 *
	 * @param array $rows Section IDs.
	 * @return string[] IDs, or [] when no known section is left.
	 */
	public static function normalize_rows( array $rows ) {
		$kinds = self::pieces();
		$found = [];
		$count = 0;
		foreach ( $rows as $id ) {
			if ( ! is_string( $id ) || in_array( $id, $found, true ) || ! preg_match( '/^([a-z_]+)(:[1-9]\d?)?$/', $id, $match ) || ! isset( $kinds[ $match[1] ] ) ) {
				continue;
			}
			$repeats = $kinds[ $match[1] ]['repeat'];
			if ( ( isset( $match[2] ) && ! $repeats ) || ( $repeats && ++$count > self::MAX_RECIPE_ROWS ) ) {
				continue;
			}
			$found[] = $id;
		}
		if ( ! $found ) {
			return [];
		}
		if ( ! in_array( 'search', $found, true ) ) {
			array_unshift( $found, 'search' );
		}

		return array_merge( array_values( array_diff( $found, [ 'results' ] ) ), [ 'results' ] );
	}

	/**
	 * Whether a design holds a section.
	 *
	 * @param array  $design Result of resolve().
	 * @param string $id     Section ID.
	 * @return bool
	 */
	public static function has( array $design, $id ) {
		return in_array( $id, $design['rows'], true );
	}

	/**
	 * The rows of recipes in a design, in order.
	 *
	 * @param array $design Result of resolve().
	 * @return array<string,string> Kind by section ID.
	 */
	public static function recipe_rows( array $design ) {
		$rows = array_combine( $design['rows'], array_map( [ __CLASS__, 'kind' ], $design['rows'] ) );

		return array_intersect( $rows, self::RECIPE_ROWS );
	}

	/**
	 * Filters the panel offers.
	 *
	 * @param array $design Result of resolve().
	 * @return string[]
	 */
	public static function panel_filters( array $design ) {
		if ( 'none' === $design['pieces']['search']['filters'] ) {
			return [];
		}
		return array_values(
			array_filter(
				self::FILTERS,
				static function ( $filter ) use ( $design ) {
					return 'show' === $design['pieces']['search'][ $filter ];
				}
			)
		);
	}

	/**
	 * @param string $label Publisher's own words: plain text, one line, short.
	 * @return string
	 */
	private static function label( $label ) {
		$label = str_replace( '\\', '', sanitize_text_field( $label ) );

		return trim( mb_substr( $label, 0, self::MAX_LABEL ) );
	}

	/**
	 * @param mixed $raw JSON string or array.
	 * @return array
	 */
	private static function decode( $raw ) {
		if ( is_string( $raw ) ) {
			$raw = strlen( $raw ) <= self::MAX_LENGTH ? json_decode( $raw, true ) : null;
		}

		return is_array( $raw ) ? $raw : [];
	}
}
