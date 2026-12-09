<?php

namespace Mediavine\Create;

/**
 * Self-rescheduling cron sweep that gives every existing supply row a uid.
 *
 * Scheduled from the `mv_create_plugin_updated` chain and run on the
 * `mv_create_supplies_uid_backfill` cron hook; both registrations live in
 * Plugin::init(). New and re-saved rows get a uid at insert time (see
 * Supplies::ensure_uid_before_create), so this only repairs rows saved before
 * the `uid` column existed. It only ever fills empty uids; it never rewrites
 * an existing one, so it is safe to run alongside publisher saves.
 */
class Supplies_Uid_Backfill {

	/**
	 * Cron hook name.
	 */
	const HOOK = 'mv_create_supplies_uid_backfill';

	/**
	 * Rows handled per run.
	 */
	const BATCH_SIZE = 200;

	/**
	 * Schedule the sweep if it is not already queued.
	 *
	 * @return void
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::HOOK );
		}
	}

	/**
	 * Cron callback for self::HOOK. Actions return nothing; see run_batch().
	 *
	 * @return void
	 */
	public static function run() {
		self::run_batch();
	}

	/**
	 * Fill one batch of missing uids, rescheduling until none are left.
	 *
	 * @return int Number of rows updated in this batch.
	 */
	public static function run_batch() {
		global $wpdb;

		$table = $wpdb->prefix . 'mv_supplies';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-time migration on a plugin table; values bound via prepare()
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, creation FROM {$table} WHERE uid IS NULL OR uid = '' ORDER BY creation, id LIMIT %d",
				self::BATCH_SIZE
			)
		);

		if ( empty( $rows ) ) {
			return 0;
		}

		$taken_by_creation = [];
		$updated           = 0;

		foreach ( $rows as $row ) {
			$creation = (int) $row->creation;

			if ( ! isset( $taken_by_creation[ $creation ] ) ) {
				$taken_by_creation[ $creation ] = Supplies::get_creation_uids( $creation );
			}

			$uid = Supplies::generate_uid( $taken_by_creation[ $creation ] );

			// Guarded so a publisher save (which fills uids itself) is never overwritten.
			$result = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$table} SET uid = %s WHERE id = %d AND ( uid IS NULL OR uid = '' )",
					$uid,
					(int) $row->id
				)
			);

			if ( $result ) {
				$taken_by_creation[ $creation ][] = $uid;
				++$updated;
			}
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching

		// Reschedule only while progress is being made, so a failing UPDATE can't loop forever.
		if ( $updated > 0 && count( $rows ) >= self::BATCH_SIZE ) {
			wp_schedule_single_event( time() + 10, self::HOOK );
		}

		return $updated;
	}
}
