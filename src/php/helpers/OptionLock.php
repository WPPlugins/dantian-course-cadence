<?php
/**
 * An atomic, self-expiring lock held in one wp_options row.
 *
 * @package    DantianCourseCadence
 * @subpackage Helpers
 */

namespace DantianCourseCadence;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Option-row lock, core's WP_Upgrader::create_lock() pattern made exclusive.
 *
 * `add_option()` is not atomic (it checks with get_option() and then upserts), so two racing
 * callers would both get true. `INSERT IGNORE` on the unique option_name is: exactly one caller
 * inserts the row. A lock older than its stale age belongs to a run that died without releasing
 * it; it is reclaimed with a compare-and-delete on the value just read, so two callers
 * reclaiming at once cannot both succeed. Release is a compare-and-delete on the holder's own
 * token, so a run that outlived its stale age and was reclaimed cannot delete its successor's
 * lock.
 *
 * The row is written with autoload `off` (WP 6.6+), so it never enters alloptions. Every name
 * used here must be listed in StoredNames::CACHE_OPTIONS, so every uninstall removes a crashed
 * run's row.
 *
 * The weekly dispatch keeps its own copy of this pattern (EmailService): it is [HARD] send code.
 */
final class OptionLock {

	/**
	 * Take the lock.
	 *
	 * @param string $name        Option name of the lock row.
	 * @param int    $stale_after Seconds after which a held lock is treated as abandoned.
	 * @return string|null The token written (pass it to release()), or null when another run
	 *                     holds a live lock.
	 *
	 * @phpstan-impure It writes to the table, so a second call can return a different answer.
	 */
	public static function acquire( string $name, int $stale_after ): ?string {
		global $wpdb;

		// The timestamp prefix keeps the token's age parseable; the suffix makes each holder's
		// token unique, so a release can only ever match the run that wrote it.
		$token = time() . ':' . wp_generate_password( 8, false );
		if ( self::insert( $name, $token ) ) {
			return $token;
		}

		// Read the holder's token straight from the table: the row was written with a raw
		// INSERT, so the options cache knows nothing about it.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the lock must be read from the table itself; a cached value is exactly the race this lock closes.
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) );
		if ( null !== $held && (int) $held > time() - $stale_after ) {
			return null;
		}

		if ( null !== $held ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- compare-and-delete on the stale value: only one reclaiming run can remove it.
			$reclaimed = $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, $name, $held ) );
			if ( 1 !== $reclaimed ) {
				return null;
			}
			if ( class_exists( Logger::class ) ) {
				Logger::log_warning(
					'OptionLock — reclaimed a stale lock',
					[
						'lock'      => $name,
						'locked_at' => (int) $held,
					]
				);
			}
		}

		return self::insert( $name, $token ) ? $token : null;
	}

	/**
	 * Release the lock this run took. A token that is not the holder's deletes nothing.
	 *
	 * @param string $name  Option name of the lock row.
	 * @param string $token The value acquire() returned.
	 */
	public static function release( string $name, string $token ): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- releases only this run's own lock row; delete_option() cannot compare the value.
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, $name, $token ) );
		wp_cache_delete( $name, 'options' );
	}

	/**
	 * Atomically insert the lock row; true only for the one caller whose row landed.
	 *
	 * @param string $name  Option name of the lock row.
	 * @param string $token Value to store.
	 *
	 * @phpstan-impure It writes to the table, so a second call can return a different answer.
	 */
	private static function insert( string $name, string $token ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- INSERT IGNORE is the atomic test-and-set the lock needs; add_option() is not atomic. Autoload 'off' (WP 6.6+).
		$inserted = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $wpdb->options, $name, $token ) );
		return 1 === $inserted;
	}
}
