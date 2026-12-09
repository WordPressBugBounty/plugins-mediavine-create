<?php
namespace Mediavine\Create;

class Supplies extends Plugin {

	public static $instance = null;

	public $api_root = 'mv-create';

	public $api_version = 'v1';

	public $api = null;

	private $table_name = 'mv_supplies';

	public $schema = [
		'type'          => 'varchar(20)',
		'creation'      => [
			'type' => 'bigint(20)',
			'key'  => true,
		],
		'uid'           => 'varchar(16)',
		'original_text' => 'longtext',
		'item'          => 'longtext',
		'note'          => 'longtext',
		'link'          => 'longtext',
		'`group`'       => 'longtext',
		'position'      => 'mediumint(9)',
		'amount'        => 'longtext',
		'unit'          => 'longtext',
		'max_amount'    => 'longtext',
		'nofollow'      => [
			'type'    => 'tinyint(1)',
			'default' => 1,
		],
	];

	/**
	 * Length of generated uids.
	 */
	const UID_LENGTH = 8;

	/**
	 * Characters used for generated uids (lowercase so they are safe in shortcode ids).
	 */
	const UID_ALPHABET = 'abcdefghijklmnopqrstuvwxyz0123456789';

	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->init();
		}
		return self::$instance;
	}

	public static function get_creation_supplies( $creation_id, $type = null ) {
		global $wpdb;
		$table       = self::$models_v2->mv_supplies->table_name;
		$creation_id = intval( $creation_id );

		// ORDER BY identifiers cannot use prepare() %s — they become quoted string
		// literals and sorting silently no-ops. Interpolate only allowlisted columns.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
		$prepared_statement = $wpdb->prepare( "SELECT * FROM {$table} WHERE creation = %d ORDER BY type, position ASC", [ $creation_id ] );

		if ( $type ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
			$prepared_statement = $wpdb->prepare( "SELECT * FROM {$table} WHERE creation = %d AND type = %s ORDER BY type, position ASC", [ $creation_id, $type ] );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,PluginCheck.Security.DirectDB.UnescapedDBParameter -- direct $wpdb access on custom/plugin tables; values bound via prepare() where applicable
		return $wpdb->get_results( $prepared_statement );
	}

	public static function put_supplies_in_groups_array( $supplies = [] ) {
		$output = [];
		if ( is_array( $supplies ) ) {
			foreach ( $supplies as $supply ) {

				if ( ! isset( $output[ $supply->group ] ) ) {
					$output[ $supply->group ] = [];
				}
				$output[ $supply->group ][] = (array) $supply;

				usort( $output[ $supply->group ], [ '\Mediavine\Create\Supplies', 'sort_supply' ] );
			}
		}
		return $output;
	}

	function init() {
		$this->api = new Supplies_API();

		add_filter( 'mv_custom_schema', [ $this, 'custom_schema' ] );
		add_filter( 'mv_dbi_before_create_mv_supplies', [ __CLASS__, 'ensure_uid_before_create' ] );
		add_action( 'rest_api_init', [ $this, 'routes' ] );
	}

	public function custom_schema( $tables ) {
		$tables[] = [
			'version'    => self::DB_VERSION,
			'table_name' => $this->table_name,
			'schema'     => $this->schema,
		];
		return $tables;
	}

	/**
	 * Whether a value is usable as a supply uid.
	 *
	 * Matches the id charset the `[cre_supply]` shortcode accepts.
	 *
	 * @param mixed $uid Candidate uid.
	 * @return bool
	 */
	public static function is_valid_uid( $uid ) {
		return is_string( $uid ) && 1 === preg_match( '/^[A-Za-z0-9_-]{1,16}$/', $uid );
	}

	/**
	 * Generate a uid that is not in `$taken`.
	 *
	 * @param string[] $taken Uids already used in the card.
	 * @return string
	 */
	public static function generate_uid( array $taken = [] ) {
		$taken = array_flip( $taken );
		$max   = strlen( self::UID_ALPHABET ) - 1;
		do {
			$uid = '';
			for ( $i = 0; $i < self::UID_LENGTH; $i++ ) {
				$uid .= self::UID_ALPHABET[ wp_rand( 0, $max ) ];
			}
		} while ( isset( $taken[ $uid ] ) );
		return $uid;
	}

	/**
	 * Uids already used by a card's supplies.
	 *
	 * @param int $creation_id Card id.
	 * @return string[]
	 */
	public static function get_creation_uids( $creation_id ) {
		global $wpdb;
		$table = self::$models_v2->mv_supplies->table_name;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- direct $wpdb access on custom/plugin tables; values bound via prepare()
		$uids = $wpdb->get_col( $wpdb->prepare( "SELECT uid FROM {$table} WHERE creation = %d AND uid IS NOT NULL AND uid <> ''", [ intval( $creation_id ) ] ) );
		return is_array( $uids ) ? $uids : [];
	}

	/**
	 * Filter for `mv_dbi_before_create_mv_supplies`.
	 *
	 * Every insert path (REST, restore, duplicate, importers) goes through the
	 * model, so this one hook guarantees a supply always has a valid uid that is
	 * unique in its card: a provided uid is kept, a missing/invalid one is filled,
	 * and a uid already used by another row of the card is regenerated (the first
	 * row inserted keeps it).
	 *
	 * @param array $data Row about to be inserted.
	 * @return array
	 */
	public static function ensure_uid_before_create( $data ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		$taken = ! empty( $data['creation'] ) ? self::get_creation_uids( $data['creation'] ) : [];
		$uid   = isset( $data['uid'] ) ? $data['uid'] : null;

		if ( ! self::is_valid_uid( $uid ) || in_array( $uid, $taken, true ) ) {
			$uid = self::generate_uid( $taken );
		}

		$data['uid'] = $uid;
		return $data;
	}

	/**
	 * Match incoming supply texts to previous rows so a re-import keeps uids.
	 *
	 * Exact `original_text` only (each previous row used once). Position never
	 * decides, matching the editor's text view: an edited line gets a new uid.
	 *
	 * @param array    $previous Previous rows as objects/arrays with `uid` and `original_text`, in order.
	 * @param string[] $texts    Incoming original_text values, in order.
	 * @return array<int,string> Map of incoming index => uid (unmatched indexes are absent).
	 */
	public static function match_previous_uids( array $previous, array $texts ) {
		$previous = array_values( $previous );
		$used     = [];
		$map      = [];

		foreach ( $texts as $index => $text ) {
			foreach ( $previous as $prev_index => $row ) {
				$row = (array) $row;
				if ( isset( $used[ $prev_index ] ) || empty( $row['uid'] ) ) {
					continue;
				}
				if ( (string) ( $row['original_text'] ?? '' ) === (string) $text ) {
					$map[ $index ]       = $row['uid'];
					$used[ $prev_index ] = true;
					break;
				}
			}
		}

		return $map;
	}

	public static function delete_all_supplies( $creation_id, $type ) {
		return self::$models_v2->mv_supplies->delete(
			[
				'where' => [
					'creation' => $creation_id,
					'type'     => $type,
				],
			]
		);
	}

	public static function sort_supply( $a, $b ) {
		$a = (array) $a;
		$b = (array) $b;

		if ( is_null( $a['position'] ) || is_null( $b['position'] ) ) {
			return 0;
		}
		if ( $a['position'] < $b['position'] ) {
			return -1;
		}
		if ( $a['position'] > $b['position'] ) {
			return 1;
		}
		return 0;
	}

	public static function prepare_supplies( $supplies ) {
		$supplies_list = [];
		$groups        = [];
		$no_group      = [];
		if ( is_array( $supplies ) ) {
			foreach ( $supplies as $supply ) {
				if ( ! empty( $supply->group ) ) {
					$groups[ $supply->group ][] = $supply;
				} else {
					$no_group[] = $supply;
				}
			}
			// Uses long key that likely will never be used as a real group title
			$supplies_list = array_merge( [ 'mv-has-no-group' => $no_group ], $groups );

		}
		return $supplies_list;
	}

	function routes() {
		$namespace = $this->api_root . '/' . $this->api_version;

		register_rest_route(
			$namespace, '/supplies', [
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => function ( \WP_REST_Request $request ) {
						return \Mediavine\Create\API_Services::middleware(
							[
								[ $this->api, 'create' ],
							],
							$request
						);
					},
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

		register_rest_route(
			$namespace, '/creations/(?P<id>\d+)/supplies', [
				[
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => function ( \WP_REST_Request $request ) {
						return \Mediavine\Create\API_Services::middleware(
							[
								[ $this->api, 'read_creation_supplies' ],
							],
							$request
						);
					},
					'args'                => \Mediavine\Create\API\V1\CreationsArgs\validate_id(),
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
				[
					'methods'             => \WP_REST_Server::EDITABLE,
					'callback'            => function ( \WP_REST_Request $request ) {
						return \Mediavine\Create\API_Services::middleware(
							[
								[ $this->api, 'set_supplies' ],
							],
							$request
						);
					},
					'args'                => \Mediavine\Create\API\V1\CreationsArgs\validate_id(),
					'permission_callback' => [ \Mediavine\Permissions::class, 'editor' ],
				],
			]
		);

	}
}

