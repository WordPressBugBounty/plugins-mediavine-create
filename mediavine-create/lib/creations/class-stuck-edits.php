<?php

namespace Mediavine\Create;

/**
 * Publishes card edits that got stuck on 3.4.0 to 3.4.2.
 *
 * Those versions stopped publishing a card's autosaved edits when its post was
 * updated. This runs once per site after the update, in the background, and
 * publishes a card only when the stored data shows that an earlier version
 * would have: see check(). Anything it can't tell is left alone and counted.
 *
 * Remove by August 2027, with its registrations in Plugin::init().
 */
class Stuck_Edits {

	/** Cron hook name. */
	const HOOK = 'cre_create_stuck_edits_batch';

	/** Progress and results, kept for support. See Site Health > Info. */
	const OPTION = 'cre_create_stuck_edits';

	const LOCK = 'cre_create_stuck_edits_lock';

	/** When 3.4.0 came out (UTC). No site had it earlier. */
	const SINCE = '2026-12-26 21:23:18';

	/** Cards looked at per run. */
	const BATCH_SIZE = 10;

	/** Seconds after which a run leaves the rest for the next one. */
	const TIME_LIMIT = 10;

	/** Seconds before a run counts as lost, or late. */
	const LATE = 600;

	/** Failed searches for cards, about LATE apart, before giving up. */
	const MAX_ERRORS = 5;

	/** The editor refreshes its lock at least this often, less what closing it takes off. */
	const LOCK_SLACK = 300;

	/**
	 * Decide, on the first update to a version with this class, whether there is
	 * anything to look for. Later calls only restart a run that lost its event.
	 *
	 * @param string $last_version Version the site updated from.
	 * @return void
	 */
	public static function start( $last_version ) {
		if ( false !== get_option( self::OPTION ) ) {
			self::resume();
			return;
		}

		// A new site starts on the current version.
		$had_bug = version_compare( $last_version, '3.4.0', '>=' ) && version_compare( $last_version, Plugin::VERSION, '<' );
		add_option(
			self::OPTION,
			[
				'status'    => $had_bug ? 'running' : 'done',
				'before'    => gmdate( 'Y-m-d H:i:s' ),
				'after_id'  => 0,
				'trying'    => [],
				'replacing' => '',
				'errors'    => 0,
				'published' => [],
				'skipped'   => [],
			],
			'',
			false
		);
		self::resume();
	}

	/**
	 * Deactivating the plugin can lose the event.
	 *
	 * @return void
	 */
	public static function resume() {
		$state = get_option( self::OPTION );
		if ( is_array( $state ) && 'running' === $state['status'] && ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK );
		}
	}

	/**
	 * For sites where WP-Cron doesn't run: do a batch at the end of an admin page.
	 *
	 * @return void
	 */
	public static function run_if_late() {
		if ( ! is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}
		$due = wp_next_scheduled( self::HOOK );
		if ( ! $due ) {
			self::resume(); // Lost its event.
			return;
		}
		if ( $due > time() - self::LATE ) {
			return;
		}
		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		}
		self::run();
	}

	/**
	 * Cron callback: one batch.
	 *
	 * @return void
	 */
	public static function run() {
		if ( ! self::lock() ) {
			return;
		}

		wp_cache_delete( self::OPTION, 'options' );
		$state = get_option( self::OPTION );
		if ( ! is_array( $state ) || 'running' !== $state['status'] ) {
			self::unlock();
			return;
		}

		/**
		 * Return false to leave cards with stuck edits as they are.
		 *
		 * @param bool $republish Default true.
		 */
		if ( ! apply_filters( 'cre_create_republish_stuck_edits', true ) ) {
			$state['status'] = 'off';
			update_option( self::OPTION, $state );
			self::unlock();
			return;
		}

		// Before any work, so a run that is cut off gets another.
		self::schedule_next( self::LATE );

		$stop  = time() + self::TIME_LIMIT;
		$cards = self::next_cards( $state );
		if ( null === $cards ) {
			$state['errors'] = ( $state['errors'] ?? 0 ) + 1;
			if ( $state['errors'] >= self::MAX_ERRORS ) {
				$state['status'] = 'failed';
				wp_clear_scheduled_hook( self::HOOK );
			}
			update_option( self::OPTION, $state );
			self::unlock();
			return;
		}
		$state['errors'] = 0;
		foreach ( $cards as $card_id ) {
			if ( time() >= $stop ) {
				break;
			}
			$state = self::handle( (int) $card_id, $state );
		}

		if ( $cards ) {
			self::schedule_next( 30 );
		} else {
			$state['status'] = 'done';
			update_option( self::OPTION, $state );
			wp_clear_scheduled_hook( self::HOOK );
		}
		self::unlock();
	}

	/**
	 * @param int   $card_id Card ID.
	 * @param array $state   Progress.
	 * @return array Progress, saved.
	 */
	private static function handle( $card_id, $state ) {
		// Cut off twice on the same card: go on without it.
		$tries  = ( $state['trying'][ $card_id ] ?? 0 ) + 1;
		$result = 'failed';
		if ( $tries <= 2 ) {
			$state['trying'] = [ $card_id => $tries ];
			update_option( self::OPTION, $state );

			$errors = self::count_errors();
			$card   = Plugin::$models_v2->mv_creations->find_one( $card_id );
			$result = is_object( $card ) ? self::check( $card, $state['before'] ) : '';
			if ( self::count_errors() !== $errors ) {
				$result = 'failed';
			}
			if ( '' === $result && ! empty( $state['replacing'] ) ) {
				// Cut off while publishing. A rated card then no longer looks like it's waiting.
				$result = is_object( $card ) && self::fingerprint( $card ) !== $state['replacing'] ? 'published' : 'failed';
			}
			if ( 'publish' === $result ) {
				$state['replacing'] = self::fingerprint( $card );
				update_option( self::OPTION, $state );
				$result = self::publish( $card ) ? 'published' : 'failed';
			}
		}

		if ( 'published' === $result ) {
			$state['published'][] = $card_id;
		} elseif ( '' !== $result ) {
			$state['skipped'][ $result ][] = $card_id;
		}
		$state['trying']    = [];
		$state['replacing'] = '';
		$state['after_id']  = $card_id;
		update_option( self::OPTION, $state );

		return $state;
	}

	/**
	 * @param object $card Card row.
	 * @return string Hash of what readers see, without what a new rating changes in it.
	 */
	private static function fingerprint( $card ) {
		$published = (array) json_decode( $card->published ?: '', true );
		unset( $published['rating'], $published['rating_count'], $published['modified'], $published['json_ld'] );

		return md5( (string) wp_json_encode( $published ) );
	}

	/**
	 * A failed query reads as "nothing found", which must never make a card look
	 * safe to publish. WordPress lists every failed one, also those in its own functions.
	 *
	 * @return int Failed queries so far in this request.
	 */
	private static function count_errors() {
		return count( (array) ( $GLOBALS['EZSQL_ERROR'] ?? [] ) );
	}

	/**
	 * Whether 3.3.1 would have published a card's saved edits.
	 *
	 * It did so on every update of the only post a card was in. So edits that
	 * are older than such an update and still not public got stuck.
	 *
	 * @param object $card   Card row.
	 * @param string $before When this site got this version (UTC). Later updates publish by themselves.
	 * @return string `publish`, empty when nothing is waiting, or why the card is left alone.
	 */
	private static function check( $card, $before ) {
		if ( ! self::has_waiting_edits( $card ) ) {
			return '';
		}

		$posts = json_decode( $card->associated_posts ?: '[]', true );
		$posts = array_unique( array_filter( array_map( 'intval', is_array( $posts ) ? $posts : [] ) ) );
		if ( 1 !== count( $posts ) ) {
			return $posts ? 'several_posts' : 'no_post';
		}
		$post = get_post( reset( $posts ) );
		if ( ! $post || 'publish' !== $post->post_status || '' !== $post->post_password || ! Creations::is_post_open_to_visitors( $post ) ) {
			return 'post_not_public';
		}

		$edited = self::last_edit( $card );
		if ( $post->post_modified_gmt <= $edited || $post->post_modified_gmt >= $before ) {
			return 'post_not_updated_since';
		}

		// Publishing the card would also publish those lists, with their unfinished edits.
		if ( self::is_in_synced_list( $card->id ) ) {
			return 'in_synced_list';
		}
		// It may have been in two posts at the time.
		if ( self::is_used_elsewhere( $card, $post->ID ) ) {
			return 'used_elsewhere';
		}
		if ( Card_Placements::is_held( $post->ID, $card->id ) || ! self::was_updated_by_publisher( $post, $edited ) ) {
			return 'unknown_editor';
		}

		return 'publish';
	}

	/**
	 * @param object $card Card row.
	 * @return bool
	 */
	private static function has_waiting_edits( $card ) {
		$published = json_decode( $card->published ?: '', true );
		if ( ! $published || ! is_array( $published ) ) {
			return false; // Never published, which its first visit does.
		}
		$modified = $published['modified'] ?? '';
		if ( ! is_numeric( $modified ) ) {
			return $modified !== $card->modified;
		}

		// A rating replaced the date. Each publish also leaves a revision.
		$revision = self::latest_revision( $card->id );
		return ! $revision || $revision->created < $card->modified;
	}

	/**
	 * @param object $card Card row.
	 * @return string When the card or anything in it was last saved (UTC).
	 */
	private static function last_edit( $card ) {
		global $wpdb;

		$dates = [ (string) $card->modified ];
		foreach ( [ 'mv_supplies', 'mv_nutrition', 'mv_products_map', 'mv_relations' ] as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin table, literal name
			$dates[] = (string) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(modified) FROM {$wpdb->prefix}{$table} WHERE creation = %d", $card->id ) );
		}

		return max( $dates );
	}

	/**
	 * @param int $card_id Card ID.
	 * @return bool Whether a list has the card as an item that follows it.
	 */
	private static function is_in_synced_list( $card_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin table
		return (bool) $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}mv_relations WHERE sync_with_post = 1 AND content_type = 'card' AND relation_id = %d LIMIT 1", $card_id ) );
	}

	/**
	 * @param object $card    Card row.
	 * @param int    $post_id The post it's in.
	 * @return bool Whether another post has, or had, the card. Trashed ones count.
	 */
	private static function is_used_elsewhere( $card, $post_id ) {
		global $wpdb;

		foreach ( [ (int) $card->original_post_id, (int) $card->canonical_post_id ] as $other ) {
			if ( $other && $other !== $post_id && get_post( $other ) ) {
				return true;
			}
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- every post type and status
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type <> 'revision' AND ID <> %d AND post_content LIKE %s AND post_content REGEXP %s LIMIT 1",
				$post_id,
				'%' . $wpdb->esc_like( '[mv_create' ) . '%' . (int) $card->id . '%',
				Card_Placements::pattern_for( $card->id )
			)
		);
	}

	/**
	 * Whether someone had the post open in its editor when it was updated, and
	 * nobody without Create access can have been the one who updated it. Rules
	 * out dates changed in bulk by another plugin.
	 *
	 * @param \WP_Post $post   Post.
	 * @param string   $edited When the card was last saved (UTC).
	 * @return bool
	 */
	private static function was_updated_by_publisher( $post, $edited ) {
		global $wpdb;

		$lock    = explode( ':', (string) get_post_meta( $post->ID, '_edit_lock', true ) );
		$updated = strtotime( $post->post_modified_gmt . ' UTC' );
		if ( empty( $lock[1] ) || (int) $lock[0] < $updated - self::LOCK_SLACK ) {
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- get_posts() can't compare GMT dates
		$users   = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT post_author FROM {$wpdb->posts} WHERE post_parent = %d AND post_type = 'revision' AND post_modified_gmt >= %s", $post->ID, $edited ) );
		$users[] = $lock[1];
		// Opened again later, which hides who had it open for the update.
		if ( (int) $lock[0] > $updated + self::LOCK_SLACK ) {
			$users[] = $post->post_author;
		}
		foreach ( array_unique( array_map( 'intval', $users ) ) as $user_id ) {
			if ( ! \Mediavine\Permissions::user_has_access( $user_id ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Publish as Save does, page caches included, after keeping what readers
	 * see now as a revision.
	 *
	 * @param object $card Card row.
	 * @return bool
	 */
	private static function publish( $card ) {
		$revision = self::latest_revision( $card->id );
		if ( ! $revision || $revision->published_data !== $card->published ) {
			$kept = Revisions::get_instance()->create( $card->id, $card->published );
			if ( ! $kept || is_wp_error( $kept ) ) {
				return false;
			}
		}

		$result = Creations::publish_creation( (int) $card->id );
		return $result && ! is_wp_error( $result );
	}

	/**
	 * @param int $card_id Card ID.
	 * @return object|null
	 */
	private static function latest_revision( $card_id ) {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin table
		return $wpdb->get_row( $wpdb->prepare( "SELECT created, published_data FROM {$wpdb->prefix}mv_revisions WHERE creation = %d ORDER BY id DESC LIMIT 1", $card_id ) );
	}

	/**
	 * @param array $state Progress.
	 * @return string[]|null Published cards saved since 3.4.0 came out, or null if the query failed.
	 */
	private static function next_cards( $state ) {
		global $wpdb;

		$errors = self::count_errors();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- plugin table
		$cards = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}mv_creations WHERE id > %d AND modified >= %s AND modified < %s AND published <> '' ORDER BY id LIMIT %d",
				$state['after_id'],
				self::SINCE,
				$state['before'],
				self::BATCH_SIZE
			)
		);

		return self::count_errors() === $errors ? $cards : null;
	}

	/**
	 * @param int $seconds From now.
	 * @return void
	 */
	private static function schedule_next( $seconds ) {
		wp_clear_scheduled_hook( self::HOOK ); // Or WordPress refuses one so close to it.
		wp_schedule_single_event( time() + $seconds, self::HOOK );
	}

	/**
	 * One run at a time. Straight to the database, as an object cache can lie.
	 *
	 * @return bool
	 */
	private static function lock() {
		global $wpdb;

		$until = time() + self::LATE - 60;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$locked = (bool) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::LOCK, $until ) )
			|| (bool) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d", $until, self::LOCK, time() ) );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery

		return $locked;
	}

	/**
	 * @return void
	 */
	private static function unlock() {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->delete( $wpdb->options, [ 'option_name' => self::LOCK ] );
	}

	/**
	 * Results in Tools > Site Health > Info, for support.
	 *
	 * @param array $info Sections.
	 * @return array
	 */
	public static function debug_information( $info ) {
		$state = get_option( self::OPTION );
		if ( ! is_array( $state ) || ( 'done' === $state['status'] && ! $state['published'] && ! $state['skipped'] ) ) {
			return $info;
		}

		$fields = [
			'status'    => [
				'label' => __( 'Status', 'mediavine-create' ),
				'value' => $state['status'],
			],
			'published' => [
				'label' => __( 'Published', 'mediavine-create' ),
				'value' => self::describe( $state['published'] ),
			],
		];
		foreach ( $state['skipped'] as $reason => $cards ) {
			$fields[ $reason ] = [
				/* translators: %s: short reason in English */
				'label' => sprintf( __( 'Left alone: %s', 'mediavine-create' ), $reason ),
				'value' => self::describe( $cards ),
			];
		}
		$info['cre_create_stuck_edits'] = [
			'label'  => __( 'Create card changes that weren\'t live', 'mediavine-create' ),
			'fields' => $fields,
		];

		return $info;
	}

	/**
	 * @param int[] $cards Card IDs.
	 * @return string
	 */
	private static function describe( $cards ) {
		return count( $cards ) . ( $cards ? ' (' . implode( ', ', array_slice( $cards, 0, 100 ) ) . ')' : '' );
	}
}
