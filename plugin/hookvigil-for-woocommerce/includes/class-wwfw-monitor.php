<?php
/**
 * Checks and alert dispatch.
 *
 * @package Hookvigil
 */

defined( 'ABSPATH' ) || exit;

/**
 * Detects disabled webhooks and stuck deliveries, and dispatches alerts.
 */
class WWFW_Monitor {

	const DELIVERY_HOOK = 'woocommerce_deliver_webhook_async';
	const QUEUE_KEY     = 'queue_backlog';
	const TASKS_KEY     = 'queue_tasks';
	const TOP_HOOKS     = 5;

	/**
	 * Callback for `woocommerce_webhook_disabled_due_delivery_failures`.
	 * Runs inside the delivery (possibly a shopper request), so it only records and enqueues.
	 *
	 * @param int $webhook_id Webhook ID.
	 */
	public static function on_disabled( $webhook_id ) {
		try {
			$webhook = wc_get_webhook( $webhook_id );
			self::open_webhook_incident( $webhook, $webhook_id, false );
			self::enqueue_dispatch();
		} catch ( Throwable $e ) {
			WWFW_Plugin::log_error( 'on_disabled', $e );
		}
	}

	/**
	 * Called after every delivery. Constant work: one option read; writes only when a streak of failures starts or ends.
	 *
	 * @param WC_Webhook $webhook Webhook after the delivery.
	 * @param bool       $success Whether the delivery succeeded.
	 */
	public static function on_delivery( $webhook, $success ) {
		try {
			$id = (int) $webhook->get_id();
			if ( $success ) {
				if ( WWFW_Incidents::find_open( 'webhook_failing:' . $id ) && WWFW_Incidents::close( 'webhook_failing:' . $id ) ) {
					self::enqueue_dispatch();
				}
				return;
			}
			$threshold = (int) WWFW_Settings::get( 'streak_alert' );
			if ( $threshold > 0 && 'active' === $webhook->get_status() && (int) $webhook->get_failure_count() >= $threshold && self::open_streak( $webhook ) ) {
				self::enqueue_dispatch();
			}
		} catch ( Throwable $e ) {
			WWFW_Plugin::log_error( 'on_delivery', $e );
		}
	}

	/**
	 * On which failure in a row WooCommerce disables a webhook (7 by default).
	 *
	 * @return int
	 */
	public static function disable_limit() {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WooCommerce.Commenting.CommentHooks.MissingHookComment -- WooCommerce core filter.
		return max( 1, (int) apply_filters( 'woocommerce_max_webhook_delivery_failures', 5 ) + 2 );
	}

	/**
	 * Full periodic check.
	 */
	public static function run_checks() {
		try {
			self::check_webhooks();
			self::check_queue();
			self::check_tasks();
			WWFW_Plugin::update_state( array( 'last_check_at' => time() ) );
			self::dispatch_alerts();
		} catch ( Throwable $e ) {
			WWFW_Plugin::log_error( 'run_checks', $e );
		}
	}

	/**
	 * Open incidents for disabled webhooks, close incidents for webhooks that are active again or gone.
	 */
	public static function check_webhooks() {
		$disabled = array();
		$active   = array();
		$existing = array();

		$data_store = WC_Data_Store::load( 'webhook' );
		foreach ( $data_store->search_webhooks( array( 'limit' => -1 ) ) as $id ) {
			$webhook = wc_get_webhook( $id );
			if ( ! $webhook ) {
				continue;
			}
			$existing[ (int) $id ] = $webhook->get_status();
			if ( 'disabled' === $webhook->get_status() ) {
				$disabled[ (int) $id ] = $webhook;
			} elseif ( 'active' === $webhook->get_status() ) {
				$active[ (int) $id ] = $webhook;
			}
		}

		foreach ( $disabled as $id => $webhook ) {
			self::open_webhook_incident( $webhook, $id, true );
		}

		foreach ( WWFW_Incidents::open_incidents() as $incident ) {
			if ( 'webhook_disabled' !== $incident['type'] ) {
				continue;
			}
			$id = (int) $incident['webhook_id'];
			if ( ! isset( $existing[ $id ] ) ) {
				// Webhook deleted: close without a recovery notice.
				WWFW_Incidents::close( $incident['key'], false );
			} elseif ( 'disabled' !== $existing[ $id ] ) {
				WWFW_Incidents::close( $incident['key'] );
			}
		}

		self::check_streaks( $active );
	}

	/**
	 * Close streaks that ended unnoticed and open those the delivery callback did not record.
	 *
	 * @param WC_Webhook[] $active Active webhooks by ID.
	 */
	private static function check_streaks( array $active ) {
		$threshold = (int) WWFW_Settings::get( 'streak_alert' );

		foreach ( WWFW_Incidents::open_incidents() as $incident ) {
			if ( 'webhook_failing' !== $incident['type'] ) {
				continue;
			}
			$id = (int) $incident['webhook_id'];
			if ( ! isset( $active[ $id ] ) || $threshold < 1 ) {
				// Paused, deleted or early alerts turned off: nothing recovered, so nothing is announced.
				WWFW_Incidents::close( $incident['key'], false );
			} elseif ( 0 === (int) $active[ $id ]->get_failure_count() ) {
				// Counter reset. "Works again" only with a recorded success.
				WWFW_Incidents::close( $incident['key'], WWFW_Delivery_Log::succeeded_after( $id, (int) $incident['first_row'], (int) $incident['opened_at'] ) );
			}
		}

		if ( $threshold < 1 ) {
			return;
		}
		foreach ( $active as $id => $webhook ) {
			// The counter survives re-enabling, so only failures in the log after the last outage count here.
			if ( (int) $webhook->get_failure_count() >= $threshold ) {
				$streak = WWFW_Delivery_Log::streak( $id, WWFW_Incidents::previous_end( array( 'webhook_id' => $id ) ) );
				if ( $streak['length'] >= $threshold ) {
					self::open_streak( $webhook );
				}
			}
		}
	}

	/**
	 * Look for overdue and failed webhook delivery actions.
	 *
	 * @return array{overdue:int,oldest_minutes:int,failed_24h:int,applicable:bool}
	 */
	public static function queue_status() {
		$status = array(
			'overdue'        => 0,
			'oldest_minutes' => 0,
			'failed_24h'     => 0,
			'applicable'     => function_exists( 'as_get_scheduled_actions' ),
		);
		if ( ! $status['applicable'] ) {
			return $status;
		}

		$threshold = time() - (int) WWFW_Settings::get( 'backlog_minutes' ) * MINUTE_IN_SECONDS;
		$overdue   = as_get_scheduled_actions(
			array(
				'hook'     => self::DELIVERY_HOOK,
				'status'   => ActionScheduler_Store::STATUS_PENDING,
				'date'     => gmdate( 'Y-m-d H:i:s', $threshold ),
				'date_compare' => '<=',
				'per_page' => 500,
				'orderby'  => 'date',
				'order'    => 'ASC',
			),
			'ids'
		);
		$status['overdue'] = count( $overdue );
		if ( $status['overdue'] > 0 ) {
			$oldest = ActionScheduler::store()->get_date( reset( $overdue ) );
			if ( $oldest ) {
				$status['oldest_minutes'] = (int) floor( ( time() - $oldest->getTimestamp() ) / MINUTE_IN_SECONDS );
			}
		}

		$failed               = as_get_scheduled_actions(
			array(
				'hook'         => self::DELIVERY_HOOK,
				'status'       => ActionScheduler_Store::STATUS_FAILED,
				'date'         => gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ),
				'date_compare' => '>=',
				'per_page'     => 500,
			),
			'ids'
		);
		$status['failed_24h'] = count( $failed );

		return $status;
	}

	/**
	 * Open or close the queue backlog incident.
	 */
	public static function check_queue() {
		$status = self::queue_status();
		if ( ! $status['applicable'] ) {
			return;
		}
		if ( $status['overdue'] > 0 ) {
			WWFW_Incidents::open(
				array(
					'key'     => self::QUEUE_KEY,
					'type'    => 'queue_backlog',
					'details' => sprintf( '%d|%d', $status['overdue'], $status['oldest_minutes'] ),
				)
			);
			$open = WWFW_Incidents::find_open( self::QUEUE_KEY );
			if ( $open ) {
				WWFW_Incidents::update( self::QUEUE_KEY, $open['opened_at'], array( 'details' => sprintf( '%d|%d', $status['overdue'], $status['oldest_minutes'] ) ) );
			}
		} else {
			WWFW_Incidents::close( self::QUEUE_KEY );
		}
	}

	/**
	 * Overdue and failed actions of every hook in the Action Scheduler queue. Read only: nothing is run,
	 * cancelled or changed, and the arguments of actions are never read.
	 *
	 * @return array{applicable:bool,minutes:int,overdue:int,oldest_minutes:int,failed_1h:int,failed_24h:int,hooks:array}
	 */
	public static function tasks_status() {
		$minutes = (int) WWFW_Settings::get( 'tasks_minutes' );
		$status  = array(
			'applicable'     => class_exists( 'ActionScheduler' ) && class_exists( 'ActionScheduler_Store' ) && function_exists( 'as_get_datetime_object' ),
			'minutes'        => $minutes,
			'overdue'        => 0,
			'oldest_minutes' => 0,
			'failed_1h'      => 0,
			'failed_24h'     => 0,
			'hooks'          => array(),
		);
		if ( ! $status['applicable'] ) {
			return $status;
		}

		$store   = ActionScheduler::store();
		$now     = time();
		// The stores filter by date only when it is a DateTime object.
		$overdue = array(
			'status'       => ActionScheduler_Store::STATUS_PENDING,
			'date'         => as_get_datetime_object( $now - $minutes * MINUTE_IN_SECONDS ),
			'date_compare' => '<=',
		);
		$failed  = array(
			'status'           => ActionScheduler_Store::STATUS_FAILED,
			'modified'         => as_get_datetime_object( $now - DAY_IN_SECONDS ),
			'modified_compare' => '>=',
		);

		$status['overdue']    = (int) $store->query_actions( $overdue, 'count' );
		$status['failed_24h'] = (int) $store->query_actions( $failed, 'count' );
		if ( $status['failed_24h'] ) {
			$status['failed_1h'] = (int) $store->query_actions( array_merge( $failed, array( 'modified' => as_get_datetime_object( $now - HOUR_IN_SECONDS ) ) ), 'count' );
		}
		if ( $status['overdue'] ) {
			$oldest = $store->query_actions(
				array_merge(
					$overdue,
					array(
						'per_page' => 1,
						'orderby'  => 'date',
						'order'    => 'ASC',
					)
				)
			);
			$date   = $oldest ? $store->get_date( reset( $oldest ) ) : null;
			if ( $date ) {
				$status['oldest_minutes'] = self::minutes_since( $date->getTimestamp(), $now );
			}
		}
		if ( $status['overdue'] || $status['failed_24h'] ) {
			$status['hooks'] = self::top_hooks( $store, $overdue, $failed, $now );
		}
		return $status;
	}

	/**
	 * The hooks with the most overdue and failed actions.
	 *
	 * @param ActionScheduler_Store $store   Store.
	 * @param array                 $overdue Query for overdue actions.
	 * @param array                 $failed  Query for actions failed in the last 24 hours.
	 * @param int                   $now     Current time.
	 * @return array[] Up to TOP_HOOKS entries: hook, overdue, failed, oldest_minutes.
	 */
	private static function top_hooks( $store, array $overdue, array $failed, $now ) {
		global $wpdb;
		$hooks = array();
		$add   = static function ( $hook, $field, $count, $oldest = 0 ) use ( &$hooks ) {
			$hook = (string) $hook;
			if ( ! isset( $hooks[ $hook ] ) ) {
				$hooks[ $hook ] = array(
					'hook'    => $hook,
					'overdue' => 0,
					'failed'  => 0,
					'oldest'  => 0,
				);
			}
			$hooks[ $hook ][ $field ] += (int) $count;
			if ( $oldest && ( ! $hooks[ $hook ]['oldest'] || $oldest < $hooks[ $hook ]['oldest'] ) ) {
				$hooks[ $hook ]['oldest'] = (int) $oldest;
			}
		};

		if ( $store instanceof ActionScheduler_DBStore && ! empty( $wpdb->actionscheduler_actions ) ) {
			// One grouped read per kind; the indexes of the Action Scheduler table cover status and dates.
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only count of the Action Scheduler table, no API groups by hook.
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT hook, COUNT(*) AS n, MIN(scheduled_date_gmt) AS oldest FROM %i WHERE status = %s AND scheduled_date_gmt <= %s GROUP BY hook ORDER BY n DESC LIMIT 20',
					$wpdb->actionscheduler_actions,
					ActionScheduler_Store::STATUS_PENDING,
					gmdate( 'Y-m-d H:i:s', $overdue['date']->getTimestamp() )
				),
				ARRAY_A
			);
			foreach ( (array) $rows as $row ) {
				$add( $row['hook'], 'overdue', $row['n'], strtotime( $row['oldest'] . ' UTC' ) );
			}
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT hook, COUNT(*) AS n FROM %i WHERE status = %s AND last_attempt_gmt >= %s GROUP BY hook ORDER BY n DESC LIMIT 20',
					$wpdb->actionscheduler_actions,
					ActionScheduler_Store::STATUS_FAILED,
					gmdate( 'Y-m-d H:i:s', $failed['modified']->getTimestamp() )
				),
				ARRAY_A
			);
			// phpcs:enable
			foreach ( (array) $rows as $row ) {
				$add( $row['hook'], 'failed', $row['n'] );
			}
		} else {
			// Other stores: a sample of the oldest 200 actions of each kind through the public API.
			$sample = array(
				'per_page' => 200,
				'orderby'  => 'date',
				'order'    => 'ASC',
			);
			foreach ( $store->query_actions( array_merge( $overdue, $sample ) ) as $id ) {
				$date = $store->get_date( $id );
				$add( $store->fetch_action( $id )->get_hook(), 'overdue', 1, $date ? $date->getTimestamp() : 0 );
			}
			foreach ( $store->query_actions( array_merge( $failed, $sample ) ) as $id ) {
				$add( $store->fetch_action( $id )->get_hook(), 'failed', 1 );
			}
		}

		usort(
			$hooks,
			static function ( $a, $b ) {
				$diff = ( $b['overdue'] + $b['failed'] ) - ( $a['overdue'] + $a['failed'] );
				return $diff ? $diff : strcmp( $a['hook'], $b['hook'] );
			}
		);
		$top = array();
		foreach ( array_slice( $hooks, 0, self::TOP_HOOKS ) as $hook ) {
			$top[] = array(
				'hook'           => $hook['hook'],
				'overdue'        => $hook['overdue'],
				'failed'         => $hook['failed'],
				'oldest_minutes' => $hook['oldest'] ? self::minutes_since( $hook['oldest'], $now ) : 0,
			);
		}
		return $top;
	}

	/**
	 * Open, update or close the incident for overdue and failed background tasks of every hook.
	 */
	public static function check_tasks() {
		$threshold = (int) WWFW_Settings::get( 'tasks_alert' );
		if ( $threshold < 1 ) {
			// Turned off: nothing recovered, so nothing is announced.
			WWFW_Incidents::close( self::TASKS_KEY, false );
			return;
		}
		$status = self::tasks_status();
		if ( ! $status['applicable'] ) {
			return;
		}
		if ( $status['overdue'] >= $threshold || $status['failed_1h'] >= $threshold ) {
			unset( $status['applicable'] );
			$details = (string) wp_json_encode( $status );
			WWFW_Incidents::open(
				array(
					'key'     => self::TASKS_KEY,
					'type'    => 'queue_tasks',
					'details' => $details,
				)
			);
			$open = WWFW_Incidents::find_open( self::TASKS_KEY );
			if ( $open && $open['details'] !== $details ) {
				WWFW_Incidents::update( self::TASKS_KEY, $open['opened_at'], array( 'details' => $details ) );
			}
		} else {
			WWFW_Incidents::close( self::TASKS_KEY );
		}
	}

	/**
	 * Whole minutes between a time and now.
	 *
	 * @param int $timestamp Earlier time.
	 * @param int $now       Current time.
	 * @return int
	 */
	private static function minutes_since( $timestamp, $now ) {
		return max( 0, (int) floor( ( $now - (int) $timestamp ) / MINUTE_IN_SECONDS ) );
	}

	/**
	 * Send pending alerts: new incidents, reminders, recoveries.
	 */
	public static function dispatch_alerts() {
		$reminder = (int) WWFW_Settings::get( 'reminder_hours' ) * HOUR_IN_SECONDS;
		$now      = time();

		foreach ( WWFW_Incidents::all() as $incident ) {
			$event = '';
			if ( 'open' === $incident['alert_pending'] && empty( $incident['closed_at'] ) ) {
				$event = 'open';
			} elseif ( 'recovered' === $incident['alert_pending'] ) {
				$event = 'recovered';
			} elseif ( empty( $incident['closed_at'] ) && $incident['last_alert_at'] && ( $now - $incident['last_alert_at'] ) >= $reminder ) {
				$event = 'reminder';
			}
			if ( '' === $event ) {
				continue;
			}

			$fields = array(
				'alert_pending' => '',
				'last_alert_at' => $now,
			);
			if ( 'webhook_failing' === $incident['type'] && 'open' === $event ) {
				if ( self::streak_alerted_after( (int) $incident['webhook_id'], $now - HOUR_IN_SECONDS ) ) {
					// A flapping receiver: the alert waits until the hour is over or the streak ends.
					continue;
				}
				$fields['alerted_at'] = $now;
			}
			if ( 'queue_tasks' === $incident['type'] && 'open' === $event ) {
				if ( self::tasks_alerted_after( $now - HOUR_IN_SECONDS ) ) {
					// The queue went back and forth: the alert waits until the hour is over or the problem ends.
					continue;
				}
				$fields['alerted_at'] = $now;
			}

			// Mark first so a slow or failing channel never causes repeated sends.
			WWFW_Incidents::update( $incident['key'], $incident['opened_at'], $fields );

			$alert   = WWFW_Alert::for_incident( $incident, $event );
			$results = WWFW_Notifier::send( $alert['subject'], $alert['text'], $alert );

			/**
			 * Fires after alerts for an incident were sent.
			 *
			 * @param array  $incident Incident.
			 * @param string $event    open|reminder|recovered.
			 * @param array  $results  Per-channel results.
			 */
			do_action( 'wwfw_alert_sent', $incident, $event, $results );
		}
	}

	/**
	 * Subject and plain text for an incident event (kept for compatibility; see WWFW_Alert).
	 *
	 * @param array  $incident Incident.
	 * @param string $event    open|reminder|recovered.
	 * @return string[] [ subject, text ].
	 */
	public static function message( array $incident, $event ) {
		$alert = WWFW_Alert::for_incident( $incident, $event );
		return array( $alert['subject'], $alert['text'] );
	}

	/**
	 * Re-enable a webhook and reset its failure counter (works around WooCommerce issue #70247).
	 *
	 * @param int $webhook_id Webhook ID.
	 * @return bool
	 */
	public static function reenable( $webhook_id ) {
		$webhook = wc_get_webhook( $webhook_id );
		if ( ! $webhook ) {
			return false;
		}
		$webhook->set_failure_count( 0 );
		$webhook->set_status( 'active' );
		$webhook->save();
		WWFW_Incidents::close( 'webhook_disabled:' . (int) $webhook_id );
		WWFW_Incidents::close( 'webhook_failing:' . (int) $webhook_id, false );
		return true;
	}

	/**
	 * Open an incident for a disabled webhook.
	 *
	 * @param WC_Webhook|false $webhook    Webhook object.
	 * @param int              $webhook_id Webhook ID.
	 * @param bool             $from_scan  True when found by the periodic scan.
	 */
	private static function open_webhook_incident( $webhook, $webhook_id, $from_scan ) {
		if ( WWFW_Incidents::find_open( 'webhook_disabled:' . (int) $webhook_id ) ) {
			return;
		}
		$opened_at = time();
		if ( $from_scan && $webhook && $webhook->get_date_modified() ) {
			$opened_at = $webhook->get_date_modified()->getTimestamp();
		}

		// The failures that led here become part of this outage.
		$failing = WWFW_Incidents::find_open( 'webhook_failing:' . (int) $webhook_id );
		if ( $failing ) {
			$since     = (int) $failing['failing_since'];
			$first_row = (int) $failing['first_row'];
		} else {
			$streak    = WWFW_Delivery_Log::streak( $webhook_id, WWFW_Incidents::previous_end( array( 'webhook_id' => (int) $webhook_id ) ) );
			$since     = $streak['length'] ? $streak['since'] : $opened_at;
			$first_row = $streak['first_row'];
		}

		WWFW_Incidents::open(
			array(
				'key'           => 'webhook_disabled:' . (int) $webhook_id,
				'type'          => 'webhook_disabled',
				'webhook_id'    => (int) $webhook_id,
				'topic'         => $webhook ? $webhook->get_topic() : '',
				'name'          => $webhook ? $webhook->get_name() : '',
				'opened_at'     => $opened_at,
				'opened_approx' => $from_scan,
				'failing_since' => $since,
				'first_row'     => $first_row,
				'lost'          => ( $failing && ! empty( $failing['lost'] ) ) ? $failing['lost'] : array(),
				// Keeps the hourly limit of early alerts across the hand-over.
				'alerted_at'    => ( $failing && ! empty( $failing['alerted_at'] ) ) ? $failing['alerted_at'] : 0,
			)
		);
		if ( $failing ) {
			WWFW_Incidents::remove( $failing['key'] );
		}
	}

	/**
	 * Record a streak of failed deliveries of an active webhook.
	 *
	 * @param WC_Webhook $webhook Webhook.
	 * @return bool True when a new streak was recorded.
	 */
	private static function open_streak( $webhook ) {
		$id = (int) $webhook->get_id();
		// An outage that is still open was re-enabled a moment ago; the next check closes it first.
		if ( WWFW_Incidents::find_open( 'webhook_failing:' . $id ) || WWFW_Incidents::find_open( 'webhook_disabled:' . $id ) ) {
			return false;
		}
		$streak = WWFW_Delivery_Log::streak( $id, WWFW_Incidents::previous_end( array( 'webhook_id' => $id ) ) );
		$since  = $streak['length'] ? $streak['since'] : time();
		return WWFW_Incidents::open(
			array(
				'key'           => 'webhook_failing:' . $id,
				'type'          => 'webhook_failing',
				'webhook_id'    => $id,
				'topic'         => $webhook->get_topic(),
				'name'          => $webhook->get_name(),
				'opened_at'     => $since,
				'failing_since' => $since,
				// The plugin may have been installed in the middle of a streak.
				'opened_approx' => $streak['length'] < (int) $webhook->get_failure_count(),
				'first_row'     => $streak['first_row'],
			)
		);
	}

	/**
	 * Whether an early alert for this webhook was sent after a time.
	 *
	 * @param int $webhook_id Webhook ID.
	 * @param int $after      Timestamp.
	 * @return bool
	 */
	private static function streak_alerted_after( $webhook_id, $after ) {
		foreach ( WWFW_Incidents::for_webhook( $webhook_id ) as $incident ) {
			if ( ! empty( $incident['alerted_at'] ) && $incident['alerted_at'] > $after ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether an alert about background tasks was sent after a time.
	 *
	 * @param int $after Timestamp.
	 * @return bool
	 */
	private static function tasks_alerted_after( $after ) {
		foreach ( WWFW_Incidents::all() as $incident ) {
			if ( 'queue_tasks' === $incident['type'] && ! empty( $incident['alerted_at'] ) && $incident['alerted_at'] > $after ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Send pending alerts in the background.
	 */
	private static function enqueue_dispatch() {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( 'wwfw_dispatch_alerts', array(), 'wwfw' );
		}
	}
}
