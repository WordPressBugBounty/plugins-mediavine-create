<?php
namespace Mediavine\Create;

/**
 * The published words of every card and filter values of every recipe, one
 * small row each. The recipe index and "Look inside recipe cards" search it.
 *
 * Card rows hold autosaved edits, so matching them would let readers find text
 * that isn't published. The published copy is large JSON, too slow to search.
 * This table repeats the few published values the search needs.
 *
 * It is only a copy: made when a site first shows the search, and thrown away
 * and made again when anything goes wrong with it. Nothing that happens here
 * may affect saving or showing a card.
 */
class Recipe_Index_Table {

	const TABLE = 'mv_recipe_index';

	/** Option holding the state: absent, FILLING or READY. Rename the values when the columns change, and the table is made again. */
	const STATE   = 'cre_recipe_index_state';
	const FILLING = 'filling-4';
	const READY   = 'ready-4';

	/** Transient set after a failure, so the next try waits. */
	const RETRY      = 'cre_recipe_index_retry';
	const RETRY_WAIT = 15 * MINUTE_IN_SECONDS;

	/** Carries on filling in the background. */
	const FILL_HOOK = 'cre_recipe_index_fill';

	/** Cards read at a time while filling: published copies can be 30 KB or more. */
	const FILL_BATCH = 50;

	/**
	 * Hook everything up.
	 */
	public static function init() {
		// Every write of a published copy goes through the card model.
		add_filter( 'mv_dbi_after_create_mv_creations', [ __CLASS__, 'store' ] );
		add_filter( 'mv_dbi_after_update_mv_creations', [ __CLASS__, 'store' ] );
		add_action( self::FILL_HOOK, [ __CLASS__, 'fill_in_background' ] );
	}

	/**
	 * @return string Table name with the site's prefix.
	 */
	public static function table() {
		global $wpdb;

		return $wpdb->prefix . self::TABLE;
	}

	/**
	 * Whether the table holds every published card.
	 *
	 * @return bool
	 */
	public static function is_ready() {
		return self::READY === get_option( self::STATE );
	}

	/**
	 * Whether the last try failed and the next one is waiting.
	 *
	 * @return bool
	 */
	public static function has_failed() {
		return (bool) get_transient( self::RETRY );
	}

	/**
	 * Make and fill the table if that hasn't been done. Called when the search
	 * is shown, so sites that don't use it never get the table.
	 *
	 * @param float $seconds Time to spend filling. The rest continues in the background.
	 * @return bool Whether the table can be searched.
	 */
	public static function prepare( $seconds = 1.0 ) {
		if ( self::is_ready() ) {
			return true;
		}
		if ( ! self::is_wanted() || self::has_failed() ) {
			return false;
		}

		return (bool) self::quietly(
			static function () use ( $seconds ) {
				global $wpdb;

				// One visit does the work; others meanwhile get the plain list.
				$lock = 'cre_ri_' . md5( DB_NAME . self::table() );
				// phpcs:disable WordPress.DB.DirectDatabaseQuery -- a lock has no API
				if ( '0' === $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) ) ) {
					return false;
				}
				$ready = self::make( $seconds );
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
				// phpcs:enable WordPress.DB.DirectDatabaseQuery

				return $ready;
			}
		);
	}

	/**
	 * Whether anything on the site searches the table: the recipe index, or
	 * "Look inside recipe cards", which is on every plan.
	 *
	 * @return bool
	 */
	private static function is_wanted() {
		return Recipe_Index::is_available() || \Mediavine\Settings::get_setting( Plugin::$settings_group . '_enhanced_search' );
	}

	/**
	 * Fill the table in the background, unless that is planned or has just failed.
	 */
	public static function prepare_later() {
		if ( ! self::has_failed() && ! wp_next_scheduled( self::FILL_HOOK ) ) {
			wp_schedule_single_event( time(), self::FILL_HOOK );
		}
	}

	/**
	 * Whether the table itself can be read. A search can also fail because of
	 * what the reader typed, which is no reason to make the table again.
	 *
	 * @return bool
	 */
	public static function works() {
		return (bool) self::quietly(
			static function () {
				global $wpdb;

				$wpdb->last_error = '';
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- fixed names
				$wpdb->query( 'SELECT creation, title, keywords, words, ingredients, names, labels, category, secondary_term, suitable_for_diet, total_time, thumbnail_id FROM ' . self::table() . ' LIMIT 1' );

				return '' === $wpdb->last_error;
			}
		);
	}

	/**
	 * Home posts of the cards whose published words match.
	 *
	 * Never read the published copies here: the database loads the whole ~30 KB
	 * of every card it looks at, which made searches several times slower.
	 *
	 * @param string $like LIKE pattern, escaped with esc_like().
	 * @return int[]|null Null after a database error.
	 */
	public static function posts_with( $like ) {
		return self::quietly(
			static function () use ( $like ) {
				global $wpdb;

				$wpdb->last_error = '';
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- own table names
				$ids = $wpdb->get_col(
					$wpdb->prepare(
						'SELECT DISTINCT c.canonical_post_id FROM ' . self::table() . " s JOIN {$wpdb->prefix}mv_creations c ON c.id = s.creation
						WHERE c.canonical_post_id > 0 AND (s.title LIKE %s OR s.keywords LIKE %s OR s.words LIKE %s OR s.ingredients LIKE %s)",
						$like,
						$like,
						$like,
						$like
					)
				);
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery

				return '' === $wpdb->last_error ? array_map( 'intval', $ids ) : null;
			}
		);
	}

	/**
	 * Throw the table's contents away after a problem. The next time the search
	 * is shown it is made again.
	 *
	 * @param bool $wait Whether making it is what failed, so the next try should wait.
	 */
	public static function reset( $wait = false ) {
		delete_option( self::STATE );
		if ( $wait ) {
			set_transient( self::RETRY, 1, self::RETRY_WAIT );
		}
		Recipe_Index_Query::delete_cached();
	}

	/**
	 * Keep a card's row in step with its published copy.
	 *
	 * @param mixed $card Card row.
	 * @return mixed $card, unchanged.
	 */
	public static function store( $card ) {
		$row = is_array( $card ) ? (object) $card : $card;
		if ( ! is_object( $row ) || empty( $row->id ) || empty( $row->type ) || ! property_exists( $row, 'published' ) ) {
			return $card;
		}

		self::quietly(
			static function () use ( $row ) {
				if ( self::stored_state() && ! self::write_newest( $row ) ) {
					self::reset();
				}
			}
		);

		return $card;
	}

	/**
	 * Run something without letting a database problem reach the code around it:
	 * the card model treats any error left on $wpdb as its own.
	 *
	 * @param callable $task Work to do.
	 * @return mixed Its result; null when it threw.
	 */
	public static function quietly( callable $task ) {
		global $wpdb;

		$error      = $wpdb->last_error;
		$insert_id  = $wpdb->insert_id;
		$suppressed = $wpdb->suppress_errors( true );
		try {
			return $task();
		} catch ( \Throwable $problem ) {
			return null;
		} finally {
			$wpdb->suppress_errors( $suppressed );
			$wpdb->last_error = $error;
			$wpdb->insert_id  = $insert_id;
		}
	}

	/**
	 * The state in the database now. A long request can hold an older one, and
	 * would then skip a card that a fill in another request has already read.
	 *
	 * @return string
	 */
	private static function stored_state() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- must not come from a cache
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::STATE ) );
	}

	/**
	 * Create the table if needed and fill it.
	 *
	 * @param float $seconds Time to spend filling.
	 * @return bool Whether it is complete.
	 */
	private static function make( $seconds ) {
		global $wpdb;

		$state = self::stored_state();
		if ( self::READY === $state ) {
			wp_cache_delete( self::STATE, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
			return true;
		}

		if ( self::FILLING !== $state ) {
			$table = self::table();
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- own table; a leftover one may be out of date
			$wpdb->query( "DROP TABLE IF EXISTS {$table}" );
			$wpdb->query(
				"CREATE TABLE {$table} (
				creation bigint(20) NOT NULL,
				title longtext,
				keywords longtext,
				words longtext,
				ingredients longtext,
				names longtext,
				labels longtext,
				category bigint(20) NOT NULL DEFAULT 0,
				secondary_term bigint(20) NOT NULL DEFAULT 0,
				suitable_for_diet varchar(191) NOT NULL DEFAULT '',
				total_time bigint(20) NOT NULL DEFAULT 0,
				thumbnail_id bigint(20) NOT NULL DEFAULT 0,
				PRIMARY KEY  (creation)
				) {$wpdb->get_charset_collate()}"
			);
			$wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			if ( $wpdb->last_error ) {
				self::reset( true );
				return false;
			}
			// Before any card is read: from here on, publishing a card writes its row.
			update_option( self::STATE, self::FILLING );
		}

		$done = self::fill( $seconds );
		if ( null === $done ) {
			self::reset( true );
			return false;
		}
		if ( ! $done ) {
			self::prepare_later();
			return false;
		}

		update_option( self::STATE, self::READY );
		Recipe_Index_Query::delete_cached();

		return true;
	}

	/**
	 * Add published cards that have no row yet.
	 *
	 * @param float $seconds Time to spend.
	 * @return bool|null Whether all are in; null after an error.
	 */
	private static function fill( $seconds ) {
		global $wpdb;

		$cards = $wpdb->prefix . 'mv_creations';
		$table = self::table();
		$end   = microtime( true ) + $seconds;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- table names and integers
		// Two steps, because naming the published column at all makes the database read every copy.
		$missing = $wpdb->get_col( "SELECT c.id FROM {$cards} c LEFT JOIN {$table} s ON s.creation = c.id WHERE s.creation IS NULL ORDER BY c.id DESC" );
		if ( $wpdb->last_error ) {
			return null;
		}
		foreach ( array_chunk( array_map( 'intval', $missing ), self::FILL_BATCH ) as $ids ) {
			if ( microtime( true ) > $end ) {
				return false;
			}
			$rows = $wpdb->get_results( "SELECT id, published FROM {$cards} WHERE published IS NOT NULL AND id IN (" . implode( ',', $ids ) . ')' );
			foreach ( (array) $rows as $row ) {
				// IGNORE: a row that appeared since was written by a publish, so it is newer.
				if ( ! self::write( $row, 'INSERT IGNORE' ) ) {
					return null;
				}
			}
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery

		return true;
	}

	/**
	 * Write a card's row, then look again: when two people publish at the same
	 * moment, the older write can land last.
	 *
	 * @param object $row Card row with id and published.
	 * @return bool False after a database error.
	 */
	private static function write_newest( $row ) {
		global $wpdb;

		$newest = (object) [
			'id'        => $row->id,
			'published' => $row->published,
		];
		for ( $try = 0; $try < 3; $try++ ) {
			$written = $newest->published;
			if ( ! self::write( $newest, 'REPLACE' ) ) {
				return false;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- must not come from a cache
			$newest->published = $wpdb->get_var( $wpdb->prepare( "SELECT published FROM {$wpdb->prefix}mv_creations WHERE id = %d", $row->id ) );
			if ( (string) $written === (string) $newest->published ) {
				break;
			}
		}

		return true;
	}

	/**
	 * @param object $row  Card row with id and published.
	 * @param string $verb 'REPLACE' or 'INSERT IGNORE'.
	 * @return bool False after a database error.
	 */
	private static function write( $row, $verb ) {
		global $wpdb;

		if ( empty( $row->published ) ) {
			return false !== $wpdb->delete( self::table(), [ 'creation' => (int) $row->id ], [ '%d' ] ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- own table
		}

		// A copy that can't be read gets an empty row, which no search finds.
		$published = json_decode( (string) $row->published );
		$published = is_object( $published ) ? $published : (object) [];
		$text      = static function ( $key ) use ( $published ) {
			return isset( $published->$key ) && is_scalar( $published->$key ) ? trim( wp_strip_all_tags( (string) $published->$key ) ) : '';
		};

		$lines = self::ingredients( isset( $published->ingredients ) ? $published->ingredients : [] );
		$names = self::names_and_labels( $lines );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- own table; $verb is a constant
		return false !== $wpdb->query(
			$wpdb->prepare(
				"{$verb} INTO " . self::table() . ' (creation, title, keywords, words, ingredients, names, labels, category, secondary_term, suitable_for_diet, total_time, thumbnail_id) VALUES (%d, %s, %s, %s, %s, %s, %s, %d, %d, %s, %d, %d)', // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
				(int) $row->id,
				self::storable( 'title', $text( 'title' ) ),
				self::storable( 'keywords', $text( 'keywords' ) ),
				self::storable( 'words', self::words( $published ) ),
				self::storable( 'ingredients', implode( ', ', $lines ) ),
				self::storable( 'names', $names[0] ),
				self::storable( 'labels', $names[1] ),
				(int) $text( 'category' ),
				(int) $text( 'secondary_term' ),
				substr( $text( 'suitable_for_diet' ), 0, 191 ),
				self::seconds( $published ),
				absint( $text( 'thumbnail_id' ) )
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Text without the characters an older database can't store, such as emoji.
	 * One of them would make the whole row fail, and the table never be ready.
	 *
	 * @param string $column Column name.
	 * @param string $value  Text.
	 * @return string
	 */
	private static function storable( $column, $value ) {
		global $wpdb;

		if ( 'utf8mb4' === $wpdb->charset ) {
			return $value;
		}
		$value = $wpdb->strip_invalid_text_for_column( self::table(), $column, $value );

		return is_string( $value ) ? $value : '';
	}

	/**
	 * The rest of what a reader can read on a card: its texts, materials, tools
	 * and list items. Ingredients have their own column.
	 *
	 * @param object $published Published copy.
	 * @return string
	 */
	private static function words( $published ) {
		$parts = [];
		foreach ( [ 'description', 'instructions', 'notes' ] as $key ) {
			if ( isset( $published->$key ) && is_scalar( $published->$key ) ) {
				$parts[] = (string) $published->$key;
			}
		}
		foreach ( [ 'materials', 'tools' ] as $key ) {
			$parts = array_merge( $parts, self::ingredients( isset( $published->$key ) ? $published->$key : [] ) );
		}
		foreach ( isset( $published->list_items ) ? (array) $published->list_items : [] as $item ) {
			if ( is_object( $item ) && isset( $item->title ) && is_scalar( $item->title ) ) {
				$parts[] = (string) $item->title;
			}
		}

		// The space keeps the last word of one paragraph apart from the first of the next.
		$text = wp_strip_all_tags( str_replace( '<', ' <', implode( "\n", $parts ) ) );

		return trim( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Ingredient names as they are stored: ",egg,brown-sugar,|,sugar," and
	 * "eggs,light brown sugar". After the bar is what they also count as.
	 *
	 * @param string[] $lines Ingredient lines.
	 * @return string[] { names, labels }
	 */
	private static function names_and_labels( array $lines ) {
		$read = Recipe_Index_Ingredients::read( $lines );

		return [
			',' . implode( ',', array_keys( $read['names'] ) ) . ',' . ( $read['kinds'] ? '|,' . implode( ',', $read['kinds'] ) . ',' : '' ),
			implode( ',', $read['names'] ),
		];
	}

	/**
	 * Names from some published recipes, for the editor's preview on a site
	 * that has no table.
	 *
	 * @return object[] Rows with names and labels.
	 */
	public static function sample() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- fixed names
		$copies = $wpdb->get_col( "SELECT published FROM {$wpdb->prefix}mv_creations WHERE type = 'recipe' AND published IS NOT NULL ORDER BY id DESC LIMIT 40" );
		$rows   = [];
		foreach ( $copies as $copy ) {
			$copy   = json_decode( $copy );
			$names  = self::names_and_labels( self::ingredients( isset( $copy->ingredients ) ? $copy->ingredients : [] ) );
			$rows[] = (object) [
				'names'  => $names[0],
				'labels' => $names[1],
			];
		}
		return $rows;
	}

	/**
	 * Total time of a published copy, which holds it split into units.
	 *
	 * @param object $published Published copy.
	 * @return int Seconds.
	 */
	public static function seconds( $published ) {
		$time = isset( $published->total_time ) ? $published->total_time : 0;
		$time = is_object( $time ) && isset( $time->original ) ? $time->original : $time;

		return is_numeric( $time ) ? (int) $time : 0;
	}

	/**
	 * @param mixed $groups Published ingredients, materials or tools: rows by group name.
	 * @return string[] Their lines.
	 */
	private static function ingredients( $groups ) {
		$lines = [];
		foreach ( is_array( $groups ) || is_object( $groups ) ? (array) $groups : [] as $group ) {
			foreach ( is_array( $group ) || is_object( $group ) ? (array) $group : [] as $row ) {
				foreach ( [ 'original_text', 'item' ] as $key ) {
					if ( is_object( $row ) && ! empty( $row->$key ) && is_scalar( $row->$key ) ) {
						$lines[] = trim( wp_strip_all_tags( (string) $row->$key ) );
						break;
					}
				}
			}
		}
		return $lines;
	}

	/**
	 * Cron: carry on filling.
	 */
	public static function fill_in_background() {
		self::prepare( 20 );
	}
}
