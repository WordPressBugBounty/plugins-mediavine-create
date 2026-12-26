<?php
/**
 * Unit Conversion Service
 *
 * Handles unit conversion for recipe ingredients via the Create Studio API.
 *
 * @package Create
 */

namespace Mediavine\Create;

use Mediavine\Settings;

/**
 * Unit Conversion service class.
 *
 * Calls the Create Studio batch conversion API, caches results
 * in the creation metadata JSON field, and exposes a REST endpoint
 * for manual conversion triggers.
 */
class Unit_Conversion extends Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Unit_Conversion|null
	 */
	private static $instance = null;

	/**
	 * Metadata key used to store conversion data.
	 *
	 * @var string
	 */
	const METADATA_KEY = 'unit_conversions';

	/**
	 * Floor metadata schema version. Bumping this invalidates cached blobs
	 * whose version trails it, forcing a fresh fetch from Studio on next
	 * page render. The version actually stored on each cached blob comes
	 * from the schema_version field of the Studio /conversions/batch
	 * response, so cached.version is always whatever Studio reported the
	 * last time the plugin fetched.
	 *
	 * v4 matches Studio's bump for the dbId-keyed conversions shape
	 * (create-studio#82). Plugin-side cached blobs under the previous
	 * positional-keyed shape get invalidated on next page render.
	 *
	 * v5 invalidates plugin-side caches alongside the unit-conversion
	 * widget update so visitors get the new widget plus a fresh response
	 * payload on first render after upgrade.
	 *
	 * @var int
	 */
	const VERSION = 5;

	/**
	 * Plugin-side revision of how cached conversions are built, independent of Studio's schema version.
	 * Cached blobs below it are rebuilt on next render.
	 *
	 * 2: amounts come from the ingredient text instead of mismatched stored columns, and a result is only
	 *    cached when the rows didn't change while Studio was converting them.
	 * 3: entries keep the amount before rounding (`raw`), so other serving sizes scale from it.
	 * 4: more unit spellings convert ("2 tblspn"). A revision 3 blob is only rebuilt when it lacks a row that
	 *    converts now, so most cards don't ask Studio again.
	 *
	 * @var int
	 */
	const CACHE_REVISION = 4;

	/**
	 * How long to keep conversions from a Create Studio that didn't apply the site's rules yet. They show
	 * as they are until then, and the next render after it asks again.
	 *
	 * @var int
	 */
	const PROVISIONAL_TTL = DAY_IN_SECONDS;

	/**
	 * Create_Studio_Client options for a conversion made while a reader's page renders: give up after a few
	 * seconds, and don't ask again for a minute after a failure. An update can leave every card on a site to
	 * convert again, so a slow Create Studio would otherwise hold up each recipe page for the full timeout.
	 * Meanwhile the reader's browser asks Studio itself, and Studio then has the plugin store the amounts. These
	 * short waits don't count toward the circuit breaker, which would pause plan syncs too.
	 *
	 * @var array
	 */
	const READER_REQUEST = [
		'timeout'      => 5,
		'critical'     => false,
		'trip_breaker' => false,
		'failure_ttl'  => MINUTE_IN_SECONDS,
	];

	/**
	 * Map of Unicode fraction characters to their ASCII equivalents.
	 *
	 * @var string[]
	 */
	const UNICODE_FRACTION_MAP = [
		"\xC2\xBC"     => '1/4',   // ¼
		"\xC2\xBD"     => '1/2',   // ½
		"\xC2\xBE"     => '3/4',   // ¾
		"\xE2\x85\x93" => '1/3',   // ⅓
		"\xE2\x85\x94" => '2/3',   // ⅔
		"\xE2\x85\x95" => '1/5',   // ⅕
		"\xE2\x85\x96" => '2/5',   // ⅖
		"\xE2\x85\x97" => '3/5',   // ⅗
		"\xE2\x85\x98" => '4/5',   // ⅘
		"\xE2\x85\x99" => '1/6',   // ⅙
		"\xE2\x85\x9A" => '5/6',   // ⅚
		"\xE2\x85\x9B" => '1/8',   // ⅛
		"\xE2\x85\x9C" => '3/8',   // ⅜
		"\xE2\x85\x9D" => '5/8',   // ⅝
		"\xE2\x85\x9E" => '7/8',   // ⅞
	];

	/**
	 * Units that are convertible from US customary to metric.
	 *
	 * @var string[]
	 */
	const CONVERTIBLE_UNITS = [
		// Same spellings as Create Studio's conversion tables (packages/shared/src/utils/units.ts).
		// Case is kept from the text, so Studio still tells T (tablespoon) from t (teaspoon).
		'cup',
		'cups',
		'c',
		'tbsp',
		'tbsps',
		'tbs',
		'tablespoon',
		'tablespoons',
		'T',
		'tsp',
		'tsps',
		'teaspoon',
		'teaspoons',
		't',
		'fl oz',
		'fluid oz',
		'fluid ounce',
		'fluid ounces',
		'pint',
		'pints',
		'pt',
		'quart',
		'quarts',
		'qt',
		'gallon',
		'gallons',
		'gal',
		'oz',
		'ounce',
		'ounces',
		'lb',
		'lbs',
		'pound',
		'pounds',
		'stick',
		'sticks',
		'ml',
		'milliliter',
		'milliliters',
		'cl',
		'centiliter',
		'centiliters',
		'dl',
		'deciliter',
		'deciliters',
		'l',
		'liter',
		'liters',
		'litre',
		'litres',
		'g',
		'gram',
		'grams',
		'kg',
		'kilogram',
		'kilograms',
		'kilo',
		'kilos',
	];

	/**
	 * Less common spellings, abbreviations and typos the ingredient editor accepts (ALIASES in
	 * IngredientEditor/units.ts), sent to the conversion API under their standard spelling. Lowercase. Create Studio
	 * has the same list (packages/shared/src/utils/units.ts): change them together.
	 *
	 * @var string[]
	 */
	const UNIT_CANONICAL = [
		'tbs'         => 'tbsp',
		'tbsps'       => 'tbsp',
		'tbl'         => 'tbsp',
		'tbls'        => 'tbsp',
		'tblsp'       => 'tbsp',
		'tblsps'      => 'tbsp',
		'tblspn'      => 'tbsp',
		'tblspns'     => 'tbsp',
		'tbspn'       => 'tbsp',
		'tbspns'      => 'tbsp',
		'tablesp'     => 'tbsp',
		'tablespn'    => 'tbsp',
		'tblspoon'    => 'tbsp',
		'tablspoon'   => 'tbsp',
		'tablespon'   => 'tbsp',
		'tablepoon'   => 'tbsp',
		'tabelspoon'  => 'tbsp',
		'tablespoom'  => 'tbsp',
		'tsps'        => 'tsp',
		'tspn'        => 'tsp',
		'tspns'       => 'tsp',
		'teasp'       => 'tsp',
		'teaspn'      => 'tsp',
		'tspoon'      => 'tsp',
		'teaspns'     => 'tsp',
		'teaspon'     => 'tsp',
		'teapoon'     => 'tsp',
		'tespoon'     => 'tsp',
		'teaspoom'    => 'tsp',
		'cp'          => 'cup',
		'cps'         => 'cup',
		'floz'        => 'fl oz',
		'fl. oz'      => 'fl oz',
		'fl.oz'       => 'fl oz',
		'pt'          => 'pint',
		'qt'          => 'quart',
		'gal'         => 'gallon',
		'gals'        => 'gallon',
		'ozs'         => 'oz',
		'onz'         => 'oz',
		'lbd'         => 'lb',
		'mls'         => 'ml',
		'millilitre'  => 'ml',
		'millilitres' => 'ml',
		'centilitre'  => 'cl',
		'centilitres' => 'cl',
		'decilitre'   => 'dl',
		'decilitres'  => 'dl',
		'ltr'         => 'l',
		'ltrs'        => 'l',
		'gr'          => 'g',
		'grs'         => 'g',
		'grm'         => 'g',
		'grms'        => 'g',
		'gramme'      => 'g',
		'grammes'     => 'g',
		'kgs'         => 'kg',
		'kilogramme'  => 'kg',
		'kilogrammes' => 'kg',
	];

	/**
	 * Setting that stores the site-wide conversion style: `{"preset":"home_cook","rules":{...overrides}}`.
	 *
	 * @var string
	 */
	const STYLE_SETTING = 'mv_create_unit_conversion_style';

	/**
	 * What each rule does when it is absent. Studio treats a missing key as this value, so rules at their
	 * legacy value are left out of the hash. `us_numbers` has none: absent differs from an explicit
	 * `fractions` (which also snaps oz and lb), so it is always hashed when set.
	 *
	 * @var string[]
	 */
	const LEGACY_RULES = [
		'dry'        => 'weight',
		'large'      => 'switch',
		'liquids'    => 'volume',
		'oz_liquids' => 'weight',
		'rounding'   => 'standard',
		'small'      => 'round',
		'us_dry'     => 'weight',
	];

	/**
	 * Accepted values per rule.
	 *
	 * @var array<string, string[]>
	 */
	const RULE_VALUES = [
		'dry'        => [ 'weight', 'volume' ],
		'large'      => [ 'switch', 'stay' ],
		'liquids'    => [ 'volume', 'weight' ],
		'oz_liquids' => [ 'weight', 'fluid' ],
		'rounding'   => [ 'standard', 'kitchen', 'exact' ],
		'small'      => [ 'round', 'decimal', 'keep', 'weigh' ],
		'us_dry'     => [ 'weight', 'volume' ],
		'us_numbers' => [ 'fractions', 'decimals' ],
	];

	/**
	 * Style presets. The panel stores the preset name plus whatever the publisher changed; Studio only ever
	 * sees the resolved rules.
	 *
	 * @var array<string, array<string, string>>
	 */
	const PRESETS = [
		'home_cook'       => [
			'dry'        => 'weight',
			'small'      => 'keep',
			'rounding'   => 'kitchen',
			'large'      => 'switch',
			'liquids'    => 'volume',
			'oz_liquids' => 'fluid',
			'us_numbers' => 'fractions',
			'us_dry'     => 'weight',
		],
		'baker'           => [
			'dry'        => 'weight',
			'small'      => 'weigh',
			'rounding'   => 'exact',
			'large'      => 'switch',
			'liquids'    => 'weight',
			'oz_liquids' => 'fluid',
			'us_numbers' => 'decimals',
			'us_dry'     => 'weight',
		],
		'exact'           => [
			'dry'        => 'weight',
			'small'      => 'decimal',
			'rounding'   => 'exact',
			'large'      => 'stay',
			'liquids'    => 'volume',
			'oz_liquids' => 'fluid',
			'us_numbers' => 'decimals',
			'us_dry'     => 'weight',
		],
		'classic_volumes' => [
			'dry'        => 'volume',
			'small'      => 'keep',
			'rounding'   => 'standard',
			'large'      => 'switch',
			'liquids'    => 'volume',
			'oz_liquids' => 'fluid',
			'us_numbers' => 'fractions',
			'us_dry'     => 'volume',
		],
	];

	/**
	 * Preset used when the stored style names none.
	 *
	 * @var string
	 */
	const DEFAULT_PRESET = 'home_cook';

	/**
	 * Units that are metric. Everything else the parser knows is US customary. Lowercase.
	 *
	 * @var string[]
	 */
	const METRIC_UNITS = [ 'ml', 'milliliter', 'milliliters', 'cl', 'centiliter', 'centiliters', 'dl', 'deciliter', 'deciliters', 'l', 'liter', 'liters', 'litre', 'litres', 'g', 'gram', 'grams', 'kg', 'kilogram', 'kilograms', 'kilo', 'kilos' ];

	/**
	 * Most rows the preview route converts in one request.
	 *
	 * @var int
	 */
	const PREVIEW_MAX_ROWS = 60;

	/**
	 * Keep only known rules with known values.
	 *
	 * @param mixed $rules Candidate rules.
	 * @return array<string, string>
	 */
	public static function sanitize_rules( $rules ) {
		$out = [];
		if ( ! is_array( $rules ) ) {
			return $out;
		}
		foreach ( self::RULE_VALUES as $key => $allowed ) {
			if ( isset( $rules[ $key ] ) && is_string( $rules[ $key ] ) && in_array( $rules[ $key ], $allowed, true ) ) {
				$out[ $key ] = $rules[ $key ];
			}
		}
		return $out;
	}

	/**
	 * Read the stored style: preset name and the rules changed from it.
	 *
	 * @param mixed $raw JSON string, array, or null to read the setting.
	 * @return array { preset: string, rules: array } Home cook with no changes when nothing valid is saved.
	 */
	public static function stored_style( $raw = null ) {
		if ( null === $raw ) {
			$raw = Settings::get_setting( self::STYLE_SETTING, '' );
		}
		if ( is_string( $raw ) ) {
			$raw = '' === trim( $raw ) ? null : json_decode( $raw, true );
		}
		if ( ! is_array( $raw ) ) {
			$raw = [];
		}
		$preset = isset( $raw['preset'] ) && is_string( $raw['preset'] ) && isset( self::PRESETS[ $raw['preset'] ] ) ? $raw['preset'] : self::DEFAULT_PRESET;
		return [
			'preset' => $preset,
			'rules'  => self::sanitize_rules( $raw['rules'] ?? [] ),
		];
	}

	/**
	 * The site's resolved rules: preset values with the publisher's changes on top. A site that never saved a
	 * style gets Home cook, the default preset.
	 *
	 * @param mixed $raw Stored style (JSON string or array), or null to read the setting.
	 * @return array<string, string>
	 */
	public static function resolved_rules( $raw = null ) {
		$style = self::stored_style( $raw );
		$rules = array_merge( self::PRESETS[ $style['preset'] ], $style['rules'] );
		ksort( $rules );
		return $rules;
	}

	/**
	 * Short fingerprint of rules, the same as Create Studio's: first 12 hex characters of the SHA-256 of the
	 * canonical JSON (sorted keys, no whitespace) of the rules that differ from the legacy default
	 * (`us_numbers` is always kept). Empty when none remain.
	 *
	 * @param array|null $rules Resolved rules, or null for the site's.
	 * @return string
	 */
	public static function rules_hash( $rules = null ) {
		$rules = self::sanitize_rules( null === $rules ? self::resolved_rules() : $rules );
		$rules = array_filter(
			$rules,
			function ( $value, $key ) {
				return ! isset( self::LEGACY_RULES[ $key ] ) || self::LEGACY_RULES[ $key ] !== $value;
			},
			ARRAY_FILTER_USE_BOTH
		);
		if ( empty( $rules ) ) {
			return '';
		}
		ksort( $rules );
		return substr( hash( 'sha256', wp_json_encode( $rules, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ), 0, 12 );
	}

	/**
	 * Rules for data-cs-config: an object (empty only if the site's rules resolve to none).
	 *
	 * @return array|\stdClass
	 */
	public static function config_rules() {
		$rules = self::resolved_rules();
		return empty( $rules ) ? new \stdClass() : $rules;
	}

	/**
	 * Get the singleton instance.
	 *
	 * @return Unit_Conversion
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Initialize the service.
	 *
	 * @return void
	 */
	public function init() {
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
		add_action( 'mv_post_update_recipe_card', [ $this, 'invalidate_cache' ] );
	}

	/**
	 * Register REST API routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		$namespace = $this->api_route . '/' . $this->api_version;

		register_rest_route(
			$namespace,
			'/creations/(?P<id>\d+)/conversions',
			[
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => [ $this, 'handle_conversion_request' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
					'args'                => [
						'id' => [
							'required'          => true,
							'validate_callback' => function ( $param ) {
								return is_numeric( $param );
							},
						],
					],
				],
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => [ $this, 'handle_conversions_read' ],
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
					'args'                => [
						'id' => [
							'required'          => true,
							'validate_callback' => function ( $param ) {
								return is_numeric( $param );
							},
						],
					],
				],
			]
		);

		register_rest_route(
			$namespace,
			'/unit-conversion/preview',
			[
				'methods'             => \WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'handle_preview' ],
				'permission_callback' => [ \Mediavine\Permissions::class, 'admin' ],
			]
		);
	}

	/**
	 * Preview what the given rules do to a card's ingredients or to sample lines (Settings panel).
	 *
	 * Body: `rules` (object), optional `scales` (each row also gets its amounts at those serving sizes), and either `creation_id` (that card's published ingredients) or `rows` (lines
	 * of ingredient text, parsed like real rows). Nothing is cached or saved.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_preview( \WP_REST_Request $request ) {
		if ( ! GateKeeper::can_access( GateKeeper::FEATURE_UNIT_CONVERSION ) ) {
			return new \WP_Error(
				'forbidden',
				__( 'Unit conversion is not available on your current plan.', 'mediavine-create' ),
				[ 'status' => 403 ]
			);
		}

		$rules       = self::sanitize_rules( $request->get_param( 'rules' ) );
		$creation_id = (int) $request->get_param( 'creation_id' );
		$lines       = $request->get_param( 'rows' );
		$rows        = [];

		if ( $creation_id > 0 ) {
			$creation = self::$models_v2->mv_creations->find_one_by_id( $creation_id );
			if ( empty( $creation ) ) {
				return new \WP_Error( 'not_found', __( 'Creation not found', 'mediavine-create' ), [ 'status' => 404 ] );
			}
			$rows = $this->preview_rows_from_creation( $creation );
		} elseif ( is_array( $lines ) ) {
			$rows = $this->preview_rows_from_text( $lines );
		} else {
			return new \WP_Error( 'missing_rows', __( 'Send a creation_id or rows to preview.', 'mediavine-create' ), [ 'status' => 400 ] );
		}

		$rows = array_slice( $rows, 0, self::PREVIEW_MAX_ROWS );

		$send = [];
		foreach ( $rows as $row ) {
			if ( ! empty( $row['_send'] ) ) {
				$send[] = $row['_send'];
			}
		}

		$conversions = [];
		$rules_hash  = self::rules_hash( $rules );
		if ( ! empty( $send ) ) {
			$response = $this->call_conversion_api( $creation_id, $send, $rules, (array) $request->get_param( 'scales' ) );
			if ( is_wp_error( $response ) ) {
				return new \WP_Error(
					'preview_unavailable',
					__( 'Preview unavailable right now.', 'mediavine-create' ),
					[ 'status' => 502 ]
				);
			}
			foreach ( (array) ( $response['conversions'] ?? [] ) as $conversion ) {
				if ( isset( $conversion['id'] ) && ! empty( $conversion['convertible'] ) ) {
					$conversions[ (string) $conversion['id'] ] = $conversion;
				}
			}
			if ( isset( $response['rules_hash'] ) && is_string( $response['rules_hash'] ) ) {
				$rules_hash = $response['rules_hash'];
			}
		}

		$out = [];
		foreach ( $rows as $row ) {
			unset( $row['_send'] );
			$found = $conversions[ (string) $row['id'] ] ?? null;
			if ( $found ) {
				$row['conversion'] = [
					'amount'     => $found['amount'] ?? null,
					'max_amount' => $found['max_amount'] ?? null,
					'unit'       => $found['unit'] ?? null,
					'system'     => $found['system'] ?? ( 'metric' === $row['system'] ? 'us_customary' : 'metric' ),
				];
				if ( ! empty( $found['keep'] ) ) {
					$row['conversion']['keep'] = true;
				}
				foreach ( (array) ( $found['scaled'] ?? [] ) as $scale => $scaled ) {
					if ( isset( $scaled['amount'], $scaled['unit'] ) ) {
						$row['conversion']['scaled'][ (string) $scale ] = [
							'amount'     => (string) $scaled['amount'],
							'max_amount' => $scaled['max_amount'] ?? null,
							'unit'       => (string) $scaled['unit'],
						];
					}
				}
			}
			$out[] = $row;
		}

		return new \WP_REST_Response(
			[
				'data' => [
					'rows'       => $out,
					'rules_hash' => $rules_hash,
				],
			],
			200
		);
	}

	/**
	 * Which system a unit belongs to.
	 *
	 * @param string $unit Unit as written.
	 * @return string 'metric' or 'us_customary'.
	 */
	public function unit_system( $unit ) {
		return in_array( strtolower( $this->normalize_unit( $unit ) ), self::METRIC_UNITS, true ) ? 'metric' : 'us_customary';
	}

	/**
	 * Preview rows from lines of ingredient text, parsed the way real rows are.
	 *
	 * @param array $lines Ingredient lines.
	 * @return array
	 */
	private function preview_rows_from_text( array $lines ) {
		$rows = [];
		foreach ( array_slice( array_values( $lines ), 0, self::PREVIEW_MAX_ROWS ) as $i => $line ) {
			if ( ! is_string( $line ) || '' === trim( $line ) ) {
				continue;
			}
			$rows[] = $this->preview_row( $i + 1, mb_substr( sanitize_text_field( $line ), 0, 300 ), '', null );
		}
		return $rows;
	}

	/**
	 * Preview rows from a card's published ingredients (grouped), or its live rows when never published.
	 *
	 * @param object $creation Creation row.
	 * @return array
	 */
	private function preview_rows_from_creation( $creation ) {
		$published = ! empty( $creation->published ) ? json_decode( $creation->published, true ) : null;
		$groups    = is_array( $published ) && ! empty( $published['ingredients'] ) && is_array( $published['ingredients'] ) ? $published['ingredients'] : null;
		if ( null === $groups ) {
			$groups = Supplies::put_supplies_in_groups_array( Supplies::get_creation_supplies( (int) $creation->id, 'ingredients' ) );
		}

		$rows = [];
		foreach ( $groups as $group => $group_rows ) {
			if ( ! is_array( $group_rows ) ) {
				continue;
			}
			foreach ( $group_rows as $supply ) {
				$supply = (object) $supply;
				$text   = $this->plain_text( $supply->original_text ?? '' );
				if ( '' === $text ) {
					continue;
				}
				$label  = 'mv-has-no-group' === $group ? '' : $this->plain_text( $group );
				$rows[] = $this->preview_row( (int) ( $supply->id ?? count( $rows ) + 1 ), $text, $label, $supply );
			}
		}
		return $rows;
	}

	/**
	 * One preview row. `_send` is what goes to Studio (absent when the row isn't convertible).
	 *
	 * @param int         $id     Row id.
	 * @param string      $text   Ingredient text.
	 * @param string      $group  Group label.
	 * @param object|null $supply Supply row, when it comes from a card.
	 * @return array
	 */
	private function preview_row( $id, $text, $group, $supply ) {
		$parsed = $this->parse_amount_unit( $text );
		$send   = null;
		if ( $supply ) {
			$supply->id            = $id;
			$supply->original_text = $text;
			$send                  = $this->ingredient_for_conversion( $supply );
		} elseif ( $parsed ) {
			$unit = $this->normalize_unit( $parsed['unit'] );
			if ( $this->is_convertible_unit( $unit ) ) {
				$send = [
					'id'         => $id,
					'amount'     => $parsed['amount'],
					'unit'       => $unit,
					'item'       => $parsed['item'],
					'max_amount' => $parsed['max_amount'],
				];
			}
		}

		$item = $send ? $send['item'] : $text;
		$note = '';
		if ( false !== strpos( $item, ',' ) ) {
			list( $item, $note ) = array_map( 'trim', explode( ',', $item, 2 ) );
		}

		return [
			'id'          => $id,
			'text'        => $text,
			'group'       => $group,
			'amount'      => $send ? $send['amount'] : null,
			'max_amount'  => $send ? $send['max_amount'] : null,
			'unit'        => $send ? $send['unit'] : null,
			'item'        => $item,
			'note'        => $note,
			'system'      => $send ? $this->unit_system( $send['unit'] ) : 'us_customary',
			'conversion'  => null,
			'convertible' => null !== $send,
			'no_scale'    => $supply && $this->row_settings( $supply )['no_scale'],
			'_send'       => $send,
		];
	}

	/**
	 * Handle a REST request to convert a creation's saved ingredients again (the editor's "Refresh conversions").
	 *
	 * Only the stored automatic amounts are replaced: per-ingredient settings live on the ingredient rows and the
	 * published card isn't touched. A failure leaves the stored amounts as they were. `data` holds the conversions
	 * plus `status` (`ready`, or `empty` when nothing is convertible) and `by_uid` for the editor.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_conversion_request( \WP_REST_Request $request ) {
		// Pro-tier feature: the route registers on every install, but only
		// tiers that can access unit conversion may trigger a conversion.
		if ( ! GateKeeper::can_access( GateKeeper::FEATURE_UNIT_CONVERSION ) ) {
			return new \WP_Error(
				'forbidden',
				__( 'Unit conversion is not available on your current plan.', 'mediavine-create' ),
				[ 'status' => 403 ]
			);
		}

		$creation_id = (int) $request->get_param( 'id' );

		$creation = self::$models_v2->mv_creations->find_one_by_id( $creation_id );

		if ( empty( $creation ) ) {
			return new \WP_Error(
				'not_found',
				__( 'Creation not found', 'mediavine-create' ),
				[ 'status' => 404 ]
			);
		}

		$sent   = $this->get_convertible_ingredients( $creation_id );
		$result = $this->convert_creation( $creation_id, true );

		if ( is_wp_error( $result ) ) {
			if ( 'conversion_not_saved' === $result->get_error_code() ) {
				return $result;
			}
			$reconnect = self::reconnect_error( $result );
			if ( $reconnect ) {
				return $reconnect;
			}
			return new \WP_Error(
				'conversion_unavailable',
				__( 'Couldn’t reach Create Studio, so nothing changed. Wait a few minutes, then refresh.', 'mediavine-create' ),
				[ 'status' => 502 ]
			);
		}

		// A save replaced the rows while Studio was converting: convert_creation() didn't store the result, and
		// its row ids may be gone. No rows at all is a save between its delete and its inserts.
		if ( $this->get_convertible_ingredients( $creation_id ) !== $sent || empty( Supplies::get_creation_supplies( $creation_id, 'ingredients' ) ) ) {
			return new \WP_Error(
				'conversion_conflict',
				__( 'The recipe was being saved, so nothing changed. Wait a moment, then refresh.', 'mediavine-create' ),
				[ 'status' => 409 ]
			);
		}

		if ( empty( $sent ) ) {
			// Amounts stored when something was convertible no longer apply.
			$this->invalidate_cache( $creation );
		}

		// Cached pages still hold the old amounts.
		\Mediavine\Cache_Manager::clear_by_id( json_decode( (string) $creation->associated_posts, true ) );

		$by_uid = $this->conversions_by_uid( $creation_id, $result );

		return new \WP_REST_Response(
			[
				'data' => array_merge(
					$result,
					[
						'status' => empty( $sent ) ? 'empty' : 'ready',
						'by_uid' => empty( $by_uid ) ? new \stdClass() : $by_uid,
					]
				),
			],
			200
		);
	}

	/**
	 * The error to show when a conversion failed because of the site's connection, which trying again can't fix:
	 * it has no token, or Create Studio rejected it. A 403 isn't read that way, since firewalls answer with it too.
	 *
	 * @param \WP_Error $error Error from convert_creation().
	 * @return \WP_Error|null Null for any other failure.
	 */
	private static function reconnect_error( $error ) {
		if ( 'no_token' === $error->get_error_code() ) {
			return new \WP_Error(
				'no_token',
				__( 'This site isn’t connected to Create Studio. Connect it in Create’s Settings to refresh conversions.', 'mediavine-create' ),
				[ 'status' => 401 ]
			);
		}
		$data = $error->get_error_data();
		if ( 'conversion_api_error' === $error->get_error_code() && 401 === (int) ( $data['status'] ?? 0 ) ) {
			return new \WP_Error(
				'token_rejected',
				__( 'This site’s connection to Create Studio has stopped working. Reconnect it in Create’s Settings to refresh conversions.', 'mediavine-create' ),
				[ 'status' => 401 ]
			);
		}
		return null;
	}

	/**
	 * Handle a REST read of the automatic conversions for a creation, keyed by ingredient uid.
	 *
	 * The editor shows these next to the per-ingredient controls. Uses the cache and computes once when
	 * there is none. A Studio failure is not an error for the editor: it gets `status: unavailable`.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function handle_conversions_read( \WP_REST_Request $request ) {
		if ( ! GateKeeper::can_access( GateKeeper::FEATURE_UNIT_CONVERSION ) ) {
			return new \WP_Error(
				'forbidden',
				__( 'Unit conversion is not available on your current plan.', 'mediavine-create' ),
				[ 'status' => 403 ]
			);
		}

		$creation_id = (int) $request->get_param( 'id' );

		if ( empty( self::$models_v2->mv_creations->find_one_by_id( $creation_id ) ) ) {
			return new \WP_Error(
				'not_found',
				__( 'Creation not found', 'mediavine-create' ),
				[ 'status' => 404 ]
			);
		}

		$result = $this->convert_creation( $creation_id, false );

		if ( is_wp_error( $result ) ) {
			$reconnect = self::reconnect_error( $result );
			return new \WP_REST_Response(
				[
					'data' => [
						'status'        => 'unavailable',
						// Set when the site has to be reconnected, so the editor doesn't offer to try again.
						'message'       => $reconnect ? $reconnect->get_error_message() : null,
						'source_system' => 'us_customary',
						'version'       => self::VERSION,
						'ingredients'   => new \stdClass(),
					],
				],
				200
			);
		}

		$by_uid = $this->conversions_by_uid( $creation_id, $result );

		return new \WP_REST_Response(
			[
				'data' => [
					'status'        => 'ready',
					'source_system' => $result['source_system'] ?? 'us_customary',
					'version'       => isset( $result['version'] ) ? (int) $result['version'] : self::VERSION,
					'ingredients'   => empty( $by_uid ) ? new \stdClass() : $by_uid,
				],
			],
			200
		);
	}

	/**
	 * Map a creation's conversions (keyed by live row id) onto row uids.
	 *
	 * @param int        $creation_id The creation ID.
	 * @param array|null $data        Conversion data with an `ingredients` map keyed by live row id.
	 * @return array uid => { amount, unit, max_amount }. Rows without a uid are skipped.
	 */
	public function conversions_by_uid( $creation_id, $data ) {
		if ( empty( $data['ingredients'] ) || ! is_array( $data['ingredients'] ) ) {
			return [];
		}

		$out = [];
		foreach ( (array) Supplies::get_creation_supplies( $creation_id, 'ingredients' ) as $supply ) {
			$id = (string) $supply->id;
			if ( empty( $supply->uid ) || ! isset( $data['ingredients'][ $id ] ) ) {
				continue;
			}
			$out[ (string) $supply->uid ] = $data['ingredients'][ $id ];
		}
		return $out;
	}

	/**
	 * Per-ingredient settings from a supply row.
	 *
	 * @param array|object $supply Supply row.
	 * @return array { mode: auto|manual|off, manual: array|null, no_scale: bool }
	 */
	public function row_settings( $supply ) {
		$supply   = (object) $supply;
		$setting  = ! empty( $supply->conversion ) ? json_decode( Supplies::normalize_conversion_setting( $supply->conversion ) ?? '', true ) : null;
		$mode     = is_array( $setting ) && isset( $setting['mode'] ) ? $setting['mode'] : 'auto';
		$no_scale = ! empty( $supply->no_scale ) && '0' !== (string) $supply->no_scale;

		return [
			'mode'     => $mode,
			'manual'   => 'manual' === $mode ? $setting : null,
			'no_scale' => $no_scale,
		];
	}

	/**
	 * Put per-ingredient settings over the cached Studio conversions.
	 *
	 * The cache stays pure Studio output. Rows set to "don't convert" lose their entry, and manual rows get
	 * theirs written, flagged `manual` so the widget never replaces it. `$rows` are the ingredient rows the
	 * markup emits as data-ingredient-id, so the keys line up however the cache was re-keyed.
	 *
	 * @param array|null $data Conversion data from Creations_Views::get_unit_conversion_data(), or null.
	 * @param array      $rows Flat list of ingredient rows (arrays or objects).
	 * @return array|null
	 */
	public function apply_overrides( $data, array $rows ) {
		$off    = [];
		$manual = [];

		foreach ( $rows as $row ) {
			$row = (array) $row;
			if ( ! isset( $row['id'] ) || '' === (string) $row['id'] ) {
				continue;
			}
			$settings = $this->row_settings( $row );
			if ( 'off' === $settings['mode'] ) {
				$off[] = (string) $row['id'];
			} elseif ( 'manual' === $settings['mode'] ) {
				$manual[ (string) $row['id'] ] = [
					'amount'     => (string) $settings['manual']['amount'],
					'unit'       => (string) $settings['manual']['unit'],
					'max_amount' => $settings['manual']['max_amount'] ?? null,
					'manual'     => true,
					'from_unit'  => $this->written_unit( $row, $settings['manual'] ),
				];
			}
		}

		if ( empty( $off ) && empty( $manual ) ) {
			return $data;
		}

		if ( empty( $data ) ) {
			if ( empty( $manual ) ) {
				return $data;
			}
			$data = [
				'enabled'        => true,
				'default_system' => Settings::get_setting( 'mv_create_unit_conversion_default_system', 'auto' ),
				'source_system'  => 'us_customary',
				'label'          => Settings::get_setting( 'mv_create_unit_conversion_label', 'Unit Conversion' ),
				'conversions'    => [],
				'rules'          => self::config_rules(),
				'version'        => self::VERSION,
			];
		}

		$conversions = isset( $data['conversions'] ) ? (array) $data['conversions'] : [];
		foreach ( $off as $id ) {
			unset( $conversions[ $id ] );
		}
		foreach ( $manual as $id => $entry ) {
			$conversions[ $id ] = $entry;
		}

		$data['conversions'] = empty( $conversions ) ? new \stdClass() : $conversions;
		return $data;
	}

	/**
	 * The unit a hand-set amount replaces, as the line writes it ("cups", "tbsp."): the widget swaps the amount and
	 * that word, and takes an empty unit to mean the line has none. The block editor leaves the unit column empty, so
	 * the line is read first, then the column, then the unit the amount was set for.
	 *
	 * @param array $row    Supply row.
	 * @param array $manual The row's hand-set conversion.
	 * @return string
	 */
	private function written_unit( array $row, array $manual ) {
		// A "/" or footnote mark stuck to the unit ("2 cups/480 ml", "2 cups*") still ends the word the widget replaces.
		$text   = preg_replace( '#(?<=[a-z.])[/*]#i', ' ', $this->plain_text( $row['original_text'] ?? '' ), 1 );
		$parsed = $this->parse_amount_unit( $text );
		if ( $parsed ) {
			return $parsed['unit'] . $parsed['period'];
		}
		$column = trim( (string) ( $row['unit'] ?? '' ) );
		return '' !== $column ? $column : trim( (string) ( $manual['from']['unit'] ?? '' ) );
	}

	/**
	 * Attributes for an ingredient's list item: kept out of conversion (tagged all item, or set to "don't
	 * convert") and kept out of servings scaling. Leading space included; empty when neither applies.
	 *
	 * @param array|object $ingredient Supply row.
	 * @return string Escaped attribute string.
	 */
	public function row_attributes( $ingredient ) {
		$settings = $this->row_settings( $ingredient );
		$attrs    = '';

		if ( 'off' === $settings['mode'] || $this->is_excluded_from_conversion( $ingredient ) ) {
			$attrs .= ' data-cs-no-conversion';
		}
		if ( $settings['no_scale'] && GateKeeper::can_access( GateKeeper::FEATURE_SERVINGS_ADJUSTMENT ) ) {
			$attrs .= ' data-cs-no-scale';
		}

		return $attrs;
	}

	/**
	 * Convert ingredients for a creation, using cached data when available.
	 *
	 * @param int   $creation_id The creation ID.
	 * @param bool  $force       Whether to bypass the cache.
	 * @param array $options     Create_Studio_Client request options, e.g. READER_REQUEST.
	 * @return array|\WP_Error The conversion data or a WP_Error.
	 */
	public function convert_creation( $creation_id, $force = false, $options = [] ) {
		if ( ! $force && ! Plugin_Context::is_dev_mode() ) {
			$cached = $this->get_cached_conversions( $creation_id );
			if ( ! empty( $cached ) ) {
				return $cached;
			}
		}

		$ingredients = $this->get_convertible_ingredients( $creation_id );

		if ( empty( $ingredients ) ) {
			return [];
		}

		$response = $this->call_conversion_api( $creation_id, $ingredients, null, [], $options );

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		// A 200 without conversions isn't Studio's answer (a proxy or firewall page). There may be good amounts to
		// keep when forced; otherwise it is stored as a provisional result, so pages don't ask again on every view.
		if ( $force && ! is_array( $response['conversions'] ?? null ) ) {
			return new \WP_Error( 'conversion_api_error', __( 'Unit conversion API request failed', 'mediavine-create' ), [ 'status' => 502 ] );
		}

		$formatted = $this->format_api_response( $response );

		// A supplies save replaces every row (delete, then insert one at a time) and drops the cache when it
		// finishes. A render that read the rows mid-save gets back from Studio after that and would cache a
		// result for only some rows, which then sticks. Cache only when the rows still match what was sent.
		if ( $this->get_convertible_ingredients( $creation_id ) === $ingredients ) {
			$saved = $this->save_conversions( $creation_id, $formatted );
			if ( $force && ! $saved ) {
				return new \WP_Error(
					'conversion_not_saved',
					__( 'Couldn’t save the new conversions, so nothing changed. Wait a moment, then refresh.', 'mediavine-create' ),
					[ 'status' => 500 ]
				);
			}
		}

		return $formatted;
	}

	/**
	 * Get ingredients from a creation that have convertible units.
	 *
	 * @param int $creation_id The creation ID.
	 * @return array List of ingredient data for the API.
	 */
	public function get_convertible_ingredients( $creation_id ) {
		$supplies = Supplies::get_creation_supplies( $creation_id, 'ingredients' );

		if ( empty( $supplies ) ) {
			return [];
		}

		$ingredients = [];

		foreach ( $supplies as $supply ) {
			$ingredient = $this->ingredient_for_conversion( $supply );
			if ( null !== $ingredient ) {
				$ingredients[] = $ingredient;
			}
		}

		return $ingredients;
	}

	/**
	 * Whether the author tagged a row as all item so it stays whole ("7 cups brand soda"): an item but no
	 * amount or unit, the item isn't what parsing the text gives, and the item itself holds the amount and
	 * unit. Like the editor (IngredientEditor/model.ts), a row whose stored item is just the food ("butter"
	 * for "1 cup butter, softened") still reads as 1 cup. These rows are never converted.
	 *
	 * @param string     $item   Item column.
	 * @param string     $amount Amount column.
	 * @param string     $unit   Unit column.
	 * @param array|null $parsed parse_amount_unit() of the row's text.
	 * @return bool
	 */
	private function tagged_item_only( $item, $amount, $unit, $parsed ) {
		$squash = function ( $s ) {
			return trim( (string) preg_replace( '/\s+/u', ' ', (string) $s ) );
		};
		return $parsed && '' !== $item && '' === $amount && '' === $unit && $squash( $item ) !== $squash( $parsed['item'] )
			&& null !== $this->parse_amount_unit( $item );
	}

	/**
	 * Whether an ingredient row is kept out of unit conversion on purpose (tagged all item). The card marks
	 * these rows so the reader widget doesn't count them as missing conversions.
	 *
	 * @param array|object $supply Supply row.
	 * @return bool
	 */
	public function is_excluded_from_conversion( $supply ) {
		$supply = (object) $supply;
		if ( empty( $supply->original_text ) ) {
			return false;
		}
		return $this->tagged_item_only(
			isset( $supply->item ) ? trim( (string) $supply->item ) : '',
			isset( $supply->amount ) ? trim( (string) $supply->amount ) : '',
			isset( $supply->unit ) ? trim( (string) $supply->unit ) : '',
			$this->parse_amount_unit( wp_strip_all_tags( (string) $supply->original_text ) )
		);
	}

	/**
	 * Ingredient text without its formatting: an item sent as "<strong>flour</strong>" matches no known food,
	 * so it would convert by volume instead of weight.
	 *
	 * @param string $html Ingredient text, which can hold inline HTML and entities.
	 * @return string
	 */
	private function plain_text( $html ) {
		return trim( html_entity_decode( wp_strip_all_tags( (string) $html ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Amount, unit and item to convert for one ingredient row, or null when it has nothing convertible.
	 *
	 * The text readers see wins over the amount / unit columns when it starts with an amount and a known unit.
	 * Cards imported from other recipe plugins years ago carry columns that don't match their text ("1" stored
	 * for "1 3/4 cups", "4" for "3/4 cup", nothing for "¾ cup"), and pairing a stored amount with a unit read
	 * from the text converted the wrong quantity. The columns are used when the text doesn't parse, and a row
	 * the author tagged as all item (an item that isn't the parsed one, no amount or unit) is left alone.
	 *
	 * @param object $supply Supply row.
	 * @return array|null
	 */
	private function ingredient_for_conversion( $supply ) {
		$stored     = isset( $supply->item ) ? trim( (string) $supply->item ) : '';
		$amount     = isset( $supply->amount ) ? $this->normalize_amount( (string) $supply->amount ) : '';
		$unit       = isset( $supply->unit ) ? trim( (string) $supply->unit ) : '';
		$max_amount = ! empty( $supply->max_amount ) ? $this->normalize_amount( (string) $supply->max_amount ) : null;

		$parsed = ! empty( $supply->original_text )
			? $this->parse_amount_unit( wp_strip_all_tags( (string) $supply->original_text ) )
			: null;

		// The stored item, tags and all, like is_excluded_from_conversion(): the classic editor can't read an amount
		// behind a tag, so a fully bold line is stored as all item and must still convert.
		if ( $this->tagged_item_only( $stored, $amount, $unit, $parsed ) ) {
			return null;
		}

		$item = $this->plain_text( $stored );
		if ( $parsed ) {
			$amount     = $parsed['amount'];
			$max_amount = $parsed['max_amount'];
			$unit       = $parsed['unit'];
			// The classic editor doesn't know every unit: "1 cp parsley" is stored with no unit and the item "cp parsley".
			$unit_in_item = '' === trim( (string) ( $supply->unit ?? '' ) ) && preg_match( '/^' . preg_quote( $unit, '/' ) . '\.?(?=\s|$)/i', $item );
			if ( '' === $item || $unit_in_item || null !== $this->parse_amount_unit( $item ) ) {
				$item = $parsed['item'];
			}
		}

		$unit = $this->normalize_unit( $unit );

		if ( '' === $unit || '' === $amount || ! $this->is_convertible_unit( $unit ) ) {
			return null;
		}

		return [
			'id'         => (int) $supply->id,
			'amount'     => $amount,
			'unit'       => $unit,
			'item'       => $item,
			'max_amount' => $max_amount,
		];
	}

	/**
	 * The amount and unit an ingredient's text starts with, read the same way conversion reads it.
	 *
	 * @param string $text Ingredient text as readers see it.
	 * @return array|null As parse_amount_unit().
	 */
	public function read_amount_unit( $text ) {
		return $this->parse_amount_unit( $this->plain_text( $text ) );
	}

	/**
	 * Parse amount, unit and item from an ingredient text string.
	 *
	 * Handles "2 cups flour", "1 1/2 tbsp sugar", "3/4 cup milk", "1  3/4 cups salt", "½ cup sugar" and ranges
	 * ("2-3 cups", "1 to 2 tbsp").
	 *
	 * @param string $text The ingredient text.
	 * @return array|null Array with 'amount', 'max_amount' (string|null), 'unit', 'period' ("tbsp.") and 'item', or null if not parseable.
	 */
	private function parse_amount_unit( $text ) {
		// Unicode fractions become " 3/4" so "1¾" and "1 ¾" read as "1 3/4"; runs of spaces collapse.
		$text = strtr( html_entity_decode( (string) $text, ENT_QUOTES, 'UTF-8' ), array_map( fn( $f ) => ' ' . $f, self::UNICODE_FRACTION_MAP ) );
		$text = trim( preg_replace( '/\s+/u', ' ', $text ) );
		// A leading "11/2" is one and a half missing its space (a fraction glued to a whole number), as Studio reads
		// it. Only the amount at the start: numbers in the item stay as written ("1 lb 21/25 count shrimp").
		$text = preg_replace( '/^(\d)(\d+\/\d+)/', '$1 $2', $text, 1 );

		$number        = '\d+(?:\.\d+)?(?:\s+\d+\/\d+|\/\d+)?';
		$units_escaped = array_map(
			function ( $u ) {
				return preg_quote( $u, '/' );
			},
			array_unique( array_merge( self::CONVERTIBLE_UNITS, array_keys( self::UNIT_CANONICAL ) ) )
		);
		// Sort longest first so "tablespoons" matches before "tbsp".
		usort(
			$units_escaped,
			function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);
		$units_pattern = '(' . implode( '|', $units_escaped ) . ')';

		// The unit ends at a space, a , ; or :, a "(", or the end ("1 3/4 cups, packed brown sugar"), never mid-word
		// ("cupcakes"). Same rule as Studio's parser.
		if ( preg_match( '/^(' . $number . ')(?:\s*([-–—]|to)\s*(' . $number . '))?\s+' . $units_pattern . '(\.?)(?:(?:\s*[,;:]\s*|\s+|(?=\())(.*))?$/iu', $text, $m ) ) {
			$amount = trim( $m[1] );
			$max    = isset( $m[3] ) && '' !== $m[3] ? trim( $m[3] ) : null;
			// "1-1/2" is one and a half written with a hyphen, not a range down to 1/2 (the editor's hyphenMixed()).
			if ( null !== $max && '-' === $m[2] && preg_match( '/^\d+$/', $amount ) && preg_match( '/^(\d+)\/(\d+)$/', $max, $f ) && (int) $f[2] > 0 && (int) $f[1] < (int) $f[2] ) {
				$amount = $amount . ' ' . $max;
				$max    = null;
			}
			return [
				'amount'     => $amount,
				'max_amount' => $max,
				'unit'       => trim( $m[4] ),
				'period'     => $m[5] ?? '',
				'item'       => isset( $m[6] ) ? trim( $m[6] ) : '',
			];
		}

		return null;
	}

	/**
	 * Normalize an amount string by replacing Unicode fractions with ASCII equivalents.
	 *
	 * Handles Unicode fraction characters (e.g., "½" → "1/2") and mixed amounts
	 * (e.g., "1½" → "1 1/2"). Fractional strings like "1/2" and "1 1/2" are passed
	 * through as-is since the API handles parsing.
	 *
	 * @param string $amount The amount string to normalize.
	 * @return string The normalized amount string.
	 */
	public function normalize_amount( $amount ) {
		$amount = trim( $amount );

		if ( '' === $amount ) {
			return $amount;
		}

		// Replace Unicode fraction characters with ASCII equivalents.
		$normalized = strtr( $amount, self::UNICODE_FRACTION_MAP );

		// If a Unicode fraction was appended directly to a whole number (e.g., "1½" became "11/2"),
		// insert a space between the whole number and the fraction.
		if ( $normalized !== $amount ) {
			$normalized = preg_replace( '/(\d)(\d+\/\d+)/', '$1 $2', $normalized );
		}

		return $normalized;
	}

	/**
	 * Tidy a unit for matching and for the API: trim, drop a trailing period ("Tbsp.", "gal.") and spell
	 * common abbreviations in full ("tbs" to "tbsp", "gal" to "gallon"). Other units keep their case.
	 *
	 * @param string $unit The unit as written.
	 * @return string
	 */
	private function normalize_unit( $unit ) {
		$unit  = trim( rtrim( trim( (string) $unit ), '.' ) );
		$lower = strtolower( $unit );

		return self::UNIT_CANONICAL[ $lower ] ?? $unit;
	}

	/**
	 * Check whether a unit string is convertible.
	 *
	 * @param string $unit The unit to check.
	 * @return bool
	 */
	public function is_convertible_unit( $unit ) {
		$normalized = strtolower( $this->normalize_unit( $unit ) );

		foreach ( self::CONVERTIBLE_UNITS as $convertible ) {
			if ( strtolower( $convertible ) === $normalized ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Call the Create Studio batch conversion API.
	 *
	 * @param int        $creation_id The creation ID.
	 * @param array      $ingredients The list of ingredients to convert.
	 * @param array|null $rules  Rules to convert with; null for the site's.
	 * @param array      $scales      Also ask for amounts at these serving sizes, e.g. [ 2, 3 ].
	 * @param array      $options     Create_Studio_Client request options.
	 * @return array|\WP_Error The API response data or a WP_Error.
	 */
	private function call_conversion_api( $creation_id, $ingredients, $rules = null, $scales = [], $options = [] ) {
		$rules = null === $rules ? self::resolved_rules() : self::sanitize_rules( $rules );
		$body  = [
			'creation_id'   => $creation_id,
			'source_system' => 'us_customary',
			'ingredients'   => $ingredients,
		];
		if ( ! empty( $rules ) ) {
			$body['rules'] = $rules;
		}
		$scales = array_values( array_filter( array_map( 'floatval', array_filter( $scales, 'is_numeric' ) ) ) );
		if ( $scales ) {
			$body['scales'] = $scales;
		}
		$response = Create_Studio_Client::request(
			'POST',
			'/conversions/batch',
			$body,
			null,
			array_merge( [ 'record_health' => false ], $options )
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		if ( empty( $response['success'] ) ) {
			return new \WP_Error(
				'conversion_api_error',
				__( 'Unit conversion API request failed', 'mediavine-create' ),
				[
					'status'       => $response['status_code'] ?? 500,
					'api_response' => $response['data'] ?? null,
				]
			);
		}

		return $response['data'];
	}

	/**
	 * Format the API response for metadata storage.
	 *
	 * @param array $api_response The raw API response data.
	 * @return array Formatted conversion data for metadata.
	 */
	private function format_api_response( $api_response ) {
		$ingredients_map = [];

		if ( ! empty( $api_response['conversions'] ) ) {
			foreach ( $api_response['conversions'] as $conversion ) {
				if ( empty( $conversion['convertible'] ) ) {
					continue;
				}

				$id = (string) $conversion['id'];

				// "Leave this row as written" (a small amount under the Keep spoons rule).
				if ( ! empty( $conversion['keep'] ) ) {
					$ingredients_map[ $id ] = [ 'keep' => true ];
					continue;
				}

				$ingredients_map[ $id ] = [
					'amount'     => $conversion['amount'],
					'unit'       => $conversion['unit'],
					'max_amount' => $conversion['max_amount'] ?? null,
				];
				// The system converted to, so the editor can tell which side of a row is the written one.
				if ( isset( $conversion['system'] ) && in_array( $conversion['system'], [ 'us_customary', 'metric' ], true ) ) {
					$ingredients_map[ $id ]['system'] = $conversion['system'];
				}
				$raw = self::sanitize_raw( $conversion['raw'] ?? null );
				if ( null !== $raw ) {
					$ingredients_map[ $id ]['raw'] = $raw;
				}
			}
		}

		// The API detects each ingredient's actual system and returns the
		// dominant one here. For all-metric recipes this comes back as 'metric'
		// (previously hard-coded as 'us_customary', which mis-labeled the data
		// to the widget and produced a dead toggle).
		$detected_source = $api_response['source_system'] ?? 'us_customary';
		if ( ! in_array( $detected_source, [ 'us_customary', 'metric' ], true ) ) {
			$detected_source = 'us_customary';
		}

		// Trust Studio's reported schema version when present so the plugin's
		// cached blob carries the same value as whatever the API just produced.
		$schema_version = isset( $api_response['schema_version'] ) && is_numeric( $api_response['schema_version'] )
			? (int) $api_response['schema_version']
			: self::VERSION;

		// Studio's fingerprint of the rules it used; a different site fingerprint later means stale.
		$applied_rules = isset( $api_response['rules_hash'] ) && is_string( $api_response['rules_hash'] );

		$formatted = [
			'version'       => $schema_version,
			'revision'      => self::CACHE_REVISION,
			'source_system' => $detected_source,
			'generated_at'  => gmdate( 'c' ),
			'rules_hash'    => $applied_rules ? $api_response['rules_hash'] : self::rules_hash(),
			'ingredients'   => $ingredients_map,
		];
		if ( ! $applied_rules ) {
			$formatted['provisional'] = true;
		}
		return $formatted;
	}

	/**
	 * The amount before rounding, as Studio sent it: `written` when the author wrote the converted amount in
	 * the line, or the number and its unit. Null when missing or not usable.
	 *
	 * @param mixed $raw Value from the API response.
	 * @return array|null
	 */
	private static function sanitize_raw( $raw ) {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		if ( ! empty( $raw['written'] ) ) {
			return [ 'written' => true ];
		}
		if ( ! isset( $raw['amount'], $raw['unit'] ) || ! is_numeric( $raw['amount'] ) || ! in_array( $raw['unit'], [ 'g', 'mL', 'oz', 'cups' ], true ) ) {
			return null;
		}
		$out = [
			'amount' => (float) $raw['amount'],
			'unit'   => $raw['unit'],
		];
		foreach ( [ 'max_amount', 'spoon_ml' ] as $key ) {
			if ( isset( $raw[ $key ] ) && is_numeric( $raw[ $key ] ) ) {
				$out[ $key ] = (float) $raw[ $key ];
			}
		}
		return $out;
	}

	/**
	 * Get cached conversion data from creation metadata.
	 *
	 * @param int  $creation_id   The creation ID.
	 * @param bool $allow_partial Also return older data that lacks a row which converts now, for when Create
	 *                            Studio can't be reached.
	 * @return array|null The cached conversion data, or null if not found.
	 */
	public function get_cached_conversions( $creation_id, $allow_partial = false ) {
		$creation = self::$models_v2->mv_creations->find_one_by_id( $creation_id );

		if ( empty( $creation ) || empty( $creation->metadata ) ) {
			return null;
		}

		$metadata = json_decode( $creation->metadata, true );

		if ( empty( $metadata[ self::METADATA_KEY ] ) ) {
			return null;
		}

		$cached = $metadata[ self::METADATA_KEY ];

		// Invalidate when the cached version trails the plugin's floor. The
		// stored cached['version'] comes from the Studio API response, so
		// schema bumps on the server flow into newly-cached blobs naturally;
		// the floor only invalidates pre-existing blobs when this constant
		// itself moves forward.
		if ( empty( $cached['version'] ) || (int) $cached['version'] < self::VERSION ) {
			return null;
		}

		$revision = (int) ( $cached['revision'] ?? 1 );
		if ( $revision < 3 ) {
			return null;
		}

		// Converted under other rules than the site has now (the style was saved since).
		if ( (string) ( $cached['rules_hash'] ?? '' ) !== self::rules_hash() ) {
			return null;
		}

		// Studio hadn't learned the site's rules when it made these. Ask again once a day.
		if ( ! empty( $cached['provisional'] ) && time() - (int) strtotime( (string) ( $cached['generated_at'] ?? '' ) ) > self::PROVISIONAL_TTL ) {
			return null;
		}

		if ( ! $allow_partial && $revision < self::CACHE_REVISION && $this->lacks_convertible_row( $creation_id, $cached ) ) {
			return null;
		}

		return $cached;
	}

	/**
	 * Whether a card has a convertible row with no entry in its cached conversions.
	 *
	 * @param int   $creation_id The creation ID.
	 * @param array $cached      The cached conversion data.
	 * @return bool
	 */
	private function lacks_convertible_row( $creation_id, $cached ) {
		$entries = isset( $cached['ingredients'] ) && is_array( $cached['ingredients'] ) ? $cached['ingredients'] : [];
		foreach ( $this->get_convertible_ingredients( $creation_id ) as $ingredient ) {
			if ( ! isset( $entries[ (string) $ingredient['id'] ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Save conversion data to creation metadata.
	 *
	 * @param int   $creation_id    The creation ID.
	 * @param array $conversion_data The formatted conversion data.
	 * @return bool Whether the save succeeded.
	 */
	public function save_conversions( $creation_id, $conversion_data ) {
		$creation = self::$models_v2->mv_creations->find_one_by_id( $creation_id );

		if ( empty( $creation ) ) {
			return false;
		}

		$metadata = [];
		if ( ! empty( $creation->metadata ) ) {
			$metadata = json_decode( $creation->metadata, true );
			if ( ! is_array( $metadata ) ) {
				$metadata = [];
			}
		}

		$metadata[ self::METADATA_KEY ] = $conversion_data;

		$updated = self::$models_v2->mv_creations->update(
			[
				'id'       => $creation_id,
				'metadata' => wp_json_encode( $metadata ),
			]
		);

		return ! is_wp_error( $updated );
	}

	/**
	 * Move cached conversions to new supply row ids (supplies are re-inserted on every save).
	 *
	 * @param int   $creation_id The creation ID.
	 * @param array $map         Old row id => new row id.
	 * @return bool True when there was nothing to move or every entry moved; false when an entry has no new id.
	 */
	public function rekey_cache( $creation_id, $map ) {
		$creation = self::$models_v2->mv_creations->find_one_by_id( $creation_id );
		if ( empty( $creation ) || empty( $creation->metadata ) ) {
			return true;
		}
		$metadata = json_decode( $creation->metadata, true );
		if ( ! is_array( $metadata ) || empty( $metadata[ self::METADATA_KEY ]['ingredients'] ) || ! is_array( $metadata[ self::METADATA_KEY ]['ingredients'] ) ) {
			return true;
		}

		$moved = [];
		foreach ( $metadata[ self::METADATA_KEY ]['ingredients'] as $old_id => $entry ) {
			if ( ! isset( $map[ (string) $old_id ] ) ) {
				return false;
			}
			$moved[ $map[ (string) $old_id ] ] = $entry;
		}
		$metadata[ self::METADATA_KEY ]['ingredients'] = $moved;

		self::$models_v2->mv_creations->update(
			[
				'id'       => $creation_id,
				'metadata' => wp_json_encode( $metadata ),
			]
		);
		return true;
	}

	/**
	 * Invalidate the conversion cache when a recipe card is updated.
	 *
	 * Hooked to `mv_post_update_recipe_card`.
	 *
	 * @param object $creation The updated creation object.
	 * @return void
	 */
	public function invalidate_cache( $creation ) {
		if ( empty( $creation->id ) ) {
			return;
		}

		$existing = self::$models_v2->mv_creations->find_one_by_id( $creation->id );

		if ( empty( $existing ) || empty( $existing->metadata ) ) {
			return;
		}

		$metadata = json_decode( $existing->metadata, true );

		if ( ! is_array( $metadata ) || ! isset( $metadata[ self::METADATA_KEY ] ) ) {
			return;
		}

		unset( $metadata[ self::METADATA_KEY ] );

		self::$models_v2->mv_creations->update(
			[
				'id'       => $creation->id,
				'metadata' => wp_json_encode( $metadata ),
			]
		);
	}
}
