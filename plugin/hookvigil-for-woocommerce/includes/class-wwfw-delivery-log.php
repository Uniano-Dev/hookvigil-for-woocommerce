<?php
/**
 * Delivery metadata log.
 *
 * @package Hookvigil
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores one metadata row per webhook delivery. Bodies are never stored.
 */
class WWFW_Delivery_Log {

	const DB_VERSION = '2';

	/**
	 * Table name with prefix.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'wwfw_deliveries';
	}

	/**
	 * Create or upgrade the table.
	 */
	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			webhook_id bigint(20) unsigned NOT NULL DEFAULT 0,
			topic varchar(100) NOT NULL DEFAULT '',
			resource_id bigint(20) unsigned NOT NULL DEFAULT 0,
			status_code varchar(60) NOT NULL DEFAULT '',
			success tinyint(1) NOT NULL DEFAULT 0,
			duration_ms int(10) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY webhook_time (webhook_id,created_at),
			KEY webhook_resource (webhook_id,resource_id),
			KEY created_at (created_at)
		) {$charset};";

		dbDelta( $sql );
		WWFW_Plugin::update_state( array( 'db_version' => self::DB_VERSION ) );
	}

	/**
	 * Callback for `woocommerce_webhook_delivery`.
	 *
	 * @param array          $http_args  Request args (unused, may contain the payload).
	 * @param array|WP_Error $response   Response or error.
	 * @param float          $duration   Duration in seconds.
	 * @param mixed          $arg        Resource argument (usually an ID).
	 * @param int            $webhook_id Webhook ID.
	 */
	public static function capture( $http_args, $response, $duration, $arg, $webhook_id ) {
		try {
			$answer  = self::answer( $response );
			$success = $answer['success'];

			$topic   = '';
			$webhook = wc_get_webhook( $webhook_id );
			if ( $webhook ) {
				$topic = $webhook->get_topic();
			}

			self::insert(
				array(
					'webhook_id'  => absint( $webhook_id ),
					'topic'       => $topic,
					'resource_id' => self::resource_id( $arg ),
					'status_code' => $answer['code'],
					'success'     => $success ? 1 : 0,
					'duration_ms' => (int) round( (float) $duration * 1000 ),
				)
			);

			// A failed manual re-send is reported on the screen; it is not a problem of its own.
			if ( $webhook && ( $success || ! WWFW_Resend::running() ) ) {
				WWFW_Monitor::on_delivery( $webhook, $success );
			}
		} catch ( Throwable $e ) {
			WWFW_Plugin::log_error( 'capture', $e );
		}
	}

	/**
	 * ID of the delivered resource. Another plugin may pass the product or order itself.
	 *
	 * @param mixed $arg Argument of the delivery.
	 * @return int
	 */
	private static function resource_id( $arg ) {
		if ( $arg instanceof WC_Data ) {
			$arg = $arg->get_id();
		}
		return is_numeric( $arg ) ? absint( $arg ) : 0;
	}

	/**
	 * What the receiver answered: the same rule WooCommerce uses.
	 *
	 * @param array|WP_Error $response Response or error.
	 * @return array{code:string,success:bool}
	 */
	public static function answer( $response ) {
		if ( is_wp_error( $response ) ) {
			return array(
				'code'    => substr( (string) $response->get_error_code(), 0, 60 ),
				'success' => false,
			);
		}
		$http = (int) wp_remote_retrieve_response_code( $response );
		return array(
			'code'    => (string) $http,
			'success' => ( $http >= 200 && $http < 303 ),
		);
	}

	/**
	 * Insert a row.
	 *
	 * @param array $row Row without id/created_at.
	 */
	public static function insert( array $row ) {
		global $wpdb;
		$row['created_at'] = isset( $row['created_at'] ) ? $row['created_at'] : gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom table.
		$wpdb->insert(
			self::table(),
			$row,
			array( '%d', '%s', '%d', '%s', '%d', '%d', '%s' )
		);
	}

	/**
	 * Per-webhook statistics for the last 24 hours plus last success and last error.
	 *
	 * @param int $webhook_id Webhook ID.
	 * @return array{deliveries:int,failures:int,last_success:string,last_error:string,last_error_at:string}
	 */
	public static function stats( $webhook_id ) {
		global $wpdb;
		$table = self::table();
		$since = gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, live data.
		$counts = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT COUNT(*) AS deliveries, COALESCE(SUM(success = 0), 0) AS failures FROM %i WHERE webhook_id = %d AND created_at >= %s",
				$table,
				$webhook_id,
				$since
			)
		);
		$last_success = $wpdb->get_var(
			$wpdb->prepare( "SELECT MAX(created_at) FROM %i WHERE webhook_id = %d AND success = 1", $table, $webhook_id )
		);
		$last_error = $wpdb->get_row(
			$wpdb->prepare( "SELECT status_code, created_at FROM %i WHERE webhook_id = %d AND success = 0 ORDER BY created_at DESC, id DESC LIMIT 1", $table, $webhook_id )
		);
		// phpcs:enable

		return array(
			'deliveries'    => $counts ? (int) $counts->deliveries : 0,
			'failures'      => $counts ? (int) $counts->failures : 0,
			'last_success'  => $last_success ? (string) $last_success : '',
			'last_error'    => $last_error ? (string) $last_error->status_code : '',
			'last_error_at' => $last_error ? (string) $last_error->created_at : '',
		);
	}

	/**
	 * Current streak of failed deliveries: the failures after the last success.
	 *
	 * @param int   $webhook_id Webhook ID.
	 * @param int[] $after      End of the previous outage: [ last row ID, timestamp ]. Earlier failures belong to it.
	 * @param int   $until      Look at the log as it was at this time (0 = now).
	 * @return array{length:int,since:int,first_row:int}
	 */
	public static function streak( $webhook_id, array $after = array( 0, 0 ), $until = 0 ) {
		global $wpdb;
		$table = self::table();
		$until = gmdate( 'Y-m-d H:i:s', $until ? $until : time() + DAY_IN_SECONDS );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, live data.
		$success = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, created_at FROM %i WHERE webhook_id = %d AND success = 1 AND created_at <= %s ORDER BY created_at DESC, id DESC LIMIT 1", $table, $webhook_id, $until )
		);
		$from_id = max( $success ? (int) $success->id : 0, (int) $after[0] );
		$from    = $success ? (string) $success->created_at : '1970-01-01 00:00:00';
		if ( ! $after[0] && $after[1] ) {
			$from = max( $from, gmdate( 'Y-m-d H:i:s', $after[1] + 1 ) );
		}
		$streak = $wpdb->get_row(
			$wpdb->prepare( "SELECT COUNT(*) AS failures, MIN(id) AS first_row, MIN(created_at) AS since FROM %i WHERE webhook_id = %d AND success = 0 AND id > %d AND created_at >= %s AND created_at <= %s", $table, $webhook_id, $from_id, $from, $until )
		);
		// phpcs:enable

		return array(
			'length'    => $streak ? (int) $streak->failures : 0,
			'since'     => ( $streak && $streak->since ) ? (int) strtotime( $streak->since . ' UTC' ) : 0,
			'first_row' => $streak ? (int) $streak->first_row : 0,
		);
	}

	/**
	 * Resources whose last delivery to a webhook failed, with the last response code and the time of that attempt.
	 * Rows of another resource never count: the topic of a webhook can change, and the same number may be an order and
	 * a product.
	 *
	 * @param int    $webhook_id Webhook ID.
	 * @param string $resource   Resource: order, product or customer.
	 * @param int    $since      Failures from this time on.
	 * @param int    $first_row  Failures from this row ID on (0 = any).
	 * @param int    $last_row   Failures up to this row ID (0 = any).
	 * @param int    $until      Failures up to this time (0 = now).
	 * @param int    $limit      Maximum number of resources.
	 * @return array<int,array{0:string,1:int}>
	 */
	public static function failed_resources( $webhook_id, $resource, $since, $first_row, $last_row, $until, $limit ) {
		global $wpdb;
		$table   = self::table();
		$created = $resource . '.created';
		$updated = $resource . '.updated';

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, live data.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT d.resource_id, d.status_code, d.created_at FROM %i d
				INNER JOIN ( SELECT MAX(id) AS last_id FROM %i WHERE webhook_id = %d AND success = 0 AND resource_id > 0 AND topic IN ( %s, %s ) AND created_at >= %s AND created_at <= %s AND id >= %d AND id <= %d GROUP BY resource_id ) f ON f.last_id = d.id
				WHERE NOT EXISTS ( SELECT 1 FROM %i s WHERE s.webhook_id = d.webhook_id AND s.resource_id = d.resource_id AND s.success = 1 AND s.id > d.id AND s.topic IN ( %s, %s ) )
				ORDER BY d.id LIMIT %d",
				$table,
				$table,
				$webhook_id,
				$created,
				$updated,
				gmdate( 'Y-m-d H:i:s', $since ),
				gmdate( 'Y-m-d H:i:s', $until ? $until : time() + DAY_IN_SECONDS ),
				$first_row,
				$last_row ? $last_row : PHP_INT_MAX,
				$table,
				$created,
				$updated,
				$limit
			)
		);
		// phpcs:enable

		$failed = array();
		foreach ( (array) $rows as $row ) {
			$failed[ (int) $row->resource_id ] = array( (string) $row->status_code, (int) strtotime( $row->created_at . ' UTC' ) );
		}
		return $failed;
	}

	/**
	 * Which of these resources have a successful delivery in the log.
	 *
	 * @param int    $webhook_id Webhook ID.
	 * @param string $resource   Resource: order, product or customer.
	 * @param int[]  $ids        Resource IDs.
	 * @return int[]
	 */
	public static function delivered_resources( $webhook_id, $resource, array $ids ) {
		global $wpdb;
		$delivered = array();
		foreach ( array_chunk( array_map( 'absint', $ids ), 200 ) as $chunk ) {
			$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- custom table; $in is a list of %d placeholders.
			$rows = $wpdb->get_col(
				$wpdb->prepare( "SELECT DISTINCT resource_id FROM %i WHERE webhook_id = %d AND success = 1 AND topic IN ( %s, %s ) AND resource_id IN ( {$in} )", array_merge( array( self::table(), $webhook_id, $resource . '.created', $resource . '.updated' ), $chunk ) )
			);
			// phpcs:enable
			$delivered = array_merge( $delivered, array_map( 'absint', $rows ) );
		}
		return $delivered;
	}

	/**
	 * Whether a delivery of this webhook succeeded after a row.
	 *
	 * @param int $webhook_id Webhook ID.
	 * @param int $row        Row ID.
	 * @param int $since      Time of that row.
	 * @return bool
	 */
	public static function succeeded_after( $webhook_id, $row, $since ) {
		global $wpdb;
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, live data.
		return (bool) $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM %i WHERE webhook_id = %d AND success = 1 AND id > %d AND created_at >= %s LIMIT 1", self::table(), $webhook_id, $row, gmdate( 'Y-m-d H:i:s', $since ) )
		);
		// phpcs:enable
	}

	/**
	 * ID of the newest row.
	 *
	 * @return int
	 */
	public static function last_row() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table, live data.
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX(id) FROM %i", self::table() ) );
	}

	/**
	 * Delete rows older than the retention setting, in batches. Outages keep their own list of lost orders first.
	 */
	public static function prune() {
		global $wpdb;
		try {
			WWFW_Missed_Orders::keep_before_prune();
			WWFW_Resend::prune();
		} catch ( Throwable $e ) {
			WWFW_Plugin::log_error( 'keep_before_prune', $e );
		}
		$table  = self::table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - (int) WWFW_Settings::get( 'retention_days' ) * DAY_IN_SECONDS );

		for ( $i = 0; $i < 20; $i++ ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- custom table.
			$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE created_at < %s LIMIT 5000", $table, $cutoff ) );
			if ( ! $deleted || $deleted < 5000 ) {
				break;
			}
		}
	}

	/**
	 * Drop the table (uninstall).
	 */
	public static function drop() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- uninstall cleanup of own table.
		$wpdb->query( $wpdb->prepare( "DROP TABLE IF EXISTS %i", $table ) );
	}
}
