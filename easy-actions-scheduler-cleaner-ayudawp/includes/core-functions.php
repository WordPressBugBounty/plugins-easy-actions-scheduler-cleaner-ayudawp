<?php
/**
 * Core functions for Easy Actions Scheduler Cleaner
 *
 * @package EasyActionsSchedulerCleanerAyudaWP
 * @since 1.0.1
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin activation handler
 *
 * @since 1.0.1
 */
function easc_on_activation() {
	// Check if Actions Scheduler table exists.
	if ( ! easc_table_exists() ) {
		deactivate_plugins( EASC_PLUGIN_BASENAME );
		wp_die(
			esc_html__( 'Actions Scheduler table not found.', 'easy-actions-scheduler-cleaner-ayudawp' ),
			esc_html__( 'Plugin Activation Error', 'easy-actions-scheduler-cleaner-ayudawp' ),
			array( 'back_link' => true )
		);
	}

	// Schedule redirect to plugin page.
	easc_add_request_options();
	update_option( 'easy_actions_scheduler_cleaner_ayudawp_redirect', 1, true );
}

/**
 * Create, once, the options that are read on admin screens.
 *
 * Reading an option that does not exist costs a query on every request of a site
 * without a persistent object cache, so these two always exist and are
 * autoloaded: the redirect flag stays at 0 instead of being deleted, and the
 * schedule settings start as an empty array, which reads as the defaults.
 *
 * @since 1.3.2
 */
function easc_add_request_options() {
	easc_add_option_if_missing( 'easy_actions_scheduler_cleaner_ayudawp_redirect', 0 );
	easc_add_option_if_missing( 'easc_schedule_settings', array() );
}

/**
 * Add an autoloaded option without ever overwriting an existing one.
 *
 * add_option() is not enough: after a failed get_option() in the same request it
 * skips its own check and updates the row that another request may have created.
 *
 * @since 1.3.2
 * @param string $option Option name.
 * @param mixed  $value  Initial value.
 */
function easc_add_option_if_missing( $option, $value ) {
	global $wpdb;

	if ( array_key_exists( $option, wp_load_alloptions() ) ) {
		return;
	}

	$inserted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- An insert that must not overwrite an existing row; the option caches are dropped below.
		$wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'yes')",
			$option,
			maybe_serialize( $value )
		)
	);

	if ( $inserted ) {
		wp_cache_delete( $option, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}
}

/**
 * Plugin deactivation handler
 *
 * Clears scheduled cron event and any in-flight background steps on deactivation.
 *
 * @since 1.1.0
 */
function easc_on_deactivation() {
	$timestamp = wp_next_scheduled( 'easc_scheduled_cleanup' );
	if ( $timestamp ) {
		wp_unschedule_event( $timestamp, 'easc_scheduled_cleanup' );
	}

	if ( function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( 'easc_scheduled_cleanup_step', null, 'easc' );
	}
	delete_transient( 'easc_cleanup_state' );
}

/**
 * Check if Actions Scheduler table exists
 *
 * @since 1.0.0
 * @return bool
 */
function easc_table_exists() {
	global $wpdb;

	$cache_key    = 'easc_table_exists_' . md5( $wpdb->prefix );
	$table_exists = wp_cache_get( $cache_key, 'easy_actions_scheduler_cleaner_ayudawp' );

	if ( false === $table_exists ) {
		$table_name = $wpdb->prefix . 'actionscheduler_actions';
		// Direct database call necessary to check table existence.
		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_set( $cache_key, $table_exists, 'easy_actions_scheduler_cleaner_ayudawp', 300 );
	}

	return $table_exists;
}

/**
 * Check if Actions Scheduler logs table exists
 *
 * @since 1.0.0
 * @return bool
 */
function easc_logs_table_exists() {
	global $wpdb;

	$cache_key    = 'easc_logs_table_exists_' . md5( $wpdb->prefix );
	$table_exists = wp_cache_get( $cache_key, 'easy_actions_scheduler_cleaner_ayudawp' );

	if ( false === $table_exists ) {
		$table_name = $wpdb->prefix . 'actionscheduler_logs';
		// Direct database call necessary to check table existence.
		$table_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name; // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_set( $cache_key, $table_exists, 'easy_actions_scheduler_cleaner_ayudawp', 300 );
	}

	return $table_exists;
}

/**
 * Get current database status
 *
 * @since 1.0.0
 * @return array|false Database status counts or false on error
 */
function easc_get_database_status() {
	global $wpdb;

	$counts = wp_cache_get( 'easc_status_counts', 'easy_actions_scheduler_cleaner_ayudawp' );
	if ( false === $counts ) {
		// Direct database call necessary for complex GROUP BY operations.
		$counts = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			"SELECT status, COUNT(*) as count FROM {$wpdb->prefix}actionscheduler_actions GROUP BY status"
		);
		wp_cache_set( 'easc_status_counts', $counts, 'easy_actions_scheduler_cleaner_ayudawp', 300 );
	}

	return $counts;
}

/**
 * Get count by specific status
 *
 * @since 1.1.0
 * @param string $status Action status.
 * @return int
 */
function easc_get_count_by_status( $status ) {
	$counts = easc_get_database_status();
	if ( ! $counts ) {
		return 0;
	}

	foreach ( $counts as $row ) {
		if ( $row->status === $status ) {
			return (int) $row->count;
		}
	}

	return 0;
}

/**
 * Get current logs count
 *
 * @since 1.0.0
 * @return int Logs count or 0 on error
 */
function easc_get_logs_count() {
	global $wpdb;

	if ( ! easc_logs_table_exists() ) {
		return 0;
	}

	$count = wp_cache_get( 'easc_logs_count', 'easy_actions_scheduler_cleaner_ayudawp' );
	if ( false === $count ) {
		// Direct database call necessary for COUNT operations.
		$count = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_logs" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$count = $count ? (int) $count : 0;
		wp_cache_set( 'easc_logs_count', $count, 'easy_actions_scheduler_cleaner_ayudawp', 300 );
	}

	return $count;
}

/**
 * Is this a "large" site that probably needs scheduled cleanup?
 *
 * Default threshold of 500 000 records (actions + logs) is the point where
 * synchronous manual cleanup starts to be uncomfortable on shared hosting.
 * Filterable via `easc_large_site_threshold`. It compares the stored total of
 * easc_get_cached_record_total(), not a live count.
 *
 * @since 1.3.0
 * @return bool
 */
function easc_is_large_site() {
	$threshold = (int) apply_filters( 'easc_large_site_threshold', 500000 );
	return easc_get_cached_record_total() >= $threshold;
}

/**
 * Total records (actions + logs), counted at most once every 12 hours.
 *
 * For what runs on every admin screen: counting both tables there costs four
 * queries and, on a large site, a good part of a second. The result is kept in
 * an autoloaded option, so reading it costs no query. Emails and the plugin page
 * keep using live counts. Relies on `easc_get_total_record_count()` from
 * notification-functions.php (loaded after this file but resolved at call time).
 *
 * @since 1.3.2
 * @return int
 */
function easc_get_cached_record_total() {
	$cached = get_option( 'easc_record_total' );

	if ( is_array( $cached ) && isset( $cached['total'], $cached['checked'] ) ) {
		$age = time() - (int) $cached['checked'];
		if ( $age >= 0 && $age < 12 * HOUR_IN_SECONDS ) {
			return (int) $cached['total'];
		}
	}

	$total = easc_table_exists() ? easc_get_total_record_count() : 0;

	update_option(
		'easc_record_total',
		array(
			'total'   => $total,
			'checked' => time(),
		),
		true
	);

	return $total;
}

/**
 * Forget the stored record total, so that the next read counts again.
 *
 * The option is emptied rather than deleted: a missing option costs a query.
 *
 * @since 1.3.2
 */
function easc_invalidate_record_total() {
	update_option( 'easc_record_total', array(), true );
}

/**
 * Days after which a pending action counts as past-due
 *
 * Action Scheduler has no "past-due" status: these are pending actions that
 * have not run yet, and once deleted they never will. Hence the margin.
 *
 * @since 1.3.2
 * @return int
 */
function easc_get_past_due_days() {
	return 7;
}

/**
 * Get old pending actions count
 *
 * @since 1.1.0
 * @param int $days Number of days to consider old. Default 30.
 * @return int
 */
function easc_get_old_pending_count( $days = 30 ) {
	global $wpdb;

	$cutoff_date = gmdate( 'Y-m-d H:i:s', strtotime( '-' . absint( $days ) . ' days' ) );

	// Direct database call necessary for filtered COUNT.
	$count = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE status = 'pending' AND scheduled_date_gmt < %s",
			$cutoff_date
		)
	);

	return $count ? (int) $count : 0;
}

/**
 * Deactivate plugin and redirect
 *
 * @since 1.0.0
 */
function easc_deactivate_plugin() {
	deactivate_plugins( EASC_PLUGIN_BASENAME );
	wp_safe_redirect( admin_url( 'plugins.php?deactivate=true&plugin_status=all&paged=1' ) );
	exit;
}

/**
 * Get default schedule settings
 *
 * @since 1.1.0
 * @return array
 */
function easc_get_default_schedule_settings() {
	return array(
		'enabled'   => false,
		'frequency' => 'weekly',
		'types'     => array(
			'complete'    => array(
				'enabled'   => true,
				'threshold' => 100,
			),
			'failed'      => array(
				'enabled'   => true,
				'threshold' => 50,
			),
			'canceled'    => array(
				'enabled'   => true,
				'threshold' => 50,
			),
			'past-due'    => array(
				'enabled'   => false,
				'threshold' => 50,
				'days'      => easc_get_past_due_days(),
			),
			'pending_old' => array(
				'enabled'   => true,
				'threshold' => 100,
				'days'      => 30,
			),
			'logs'        => array(
				'enabled'   => true,
				'threshold' => 500,
			),
		),
	);
}

/**
 * Get schedule settings
 *
 * @since 1.1.0
 * @return array
 */
function easc_get_schedule_settings() {
	$defaults = easc_get_default_schedule_settings();
	$settings = wp_parse_args( get_option( 'easc_schedule_settings', array() ), $defaults );

	// Until 1.3.2 the past-due type came ticked and deleted nothing, so that tick
	// was never a choice to delete. It counts only if saved since, with the days.
	if ( isset( $settings['types']['past-due'] ) && empty( $settings['types']['past-due']['days'] ) ) {
		$settings['types']['past-due']['enabled'] = false;
	}

	return $settings;
}
