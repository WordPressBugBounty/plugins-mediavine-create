<?php

namespace Mediavine\Create\Importers\Helpers;

/**
 * Keeps two import requests from working on the same post or recipe at once.
 *
 * A slow request can still be running when the screen sends the next one.
 */
class Lock {

	/**
	 * Seconds to wait for the other request.
	 *
	 * @var int
	 */
	public static $wait = 5;

	/**
	 * Take a lock. The database drops it if the request dies.
	 *
	 * @param string $name What to lock.
	 * @return bool False when another request has it.
	 */
	public static function take( $name ) {
		global $wpdb;
		// Only "0" means someone else has it. Databases without locks return null, and importing must still work there.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- not data
		return '0' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', self::key( $name ), self::$wait ) );
	}

	/**
	 * Let go of a lock.
	 *
	 * @param string $name What was locked.
	 * @return void
	 */
	public static function release( $name ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- not data
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', self::key( $name ) ) );
	}

	/**
	 * Locks are shared by every site on the database server, so name them per site.
	 *
	 * @param string $name What to lock.
	 * @return string At most 64 characters.
	 */
	public static function key( $name ) {
		global $wpdb;
		return 'cre_import_' . md5( DB_NAME . $wpdb->prefix . $name );
	}
}
