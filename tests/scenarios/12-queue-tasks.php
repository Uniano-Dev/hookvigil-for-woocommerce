<?php
/**
 * Spec 010: overdue and failed background tasks of every hook (a foreign plugin's hooks here).
 */

t_section( 'Spec 010 background tasks of every plugin' );
t_reset_capture();

$tq_store = ActionScheduler::store();

/**
 * Set the background task settings.
 */
function t_tq_settings( $alert, $minutes = 60 ) {
	update_option( WWFW_Settings::OPTION, array_merge( WWFW_Settings::all(), array( 'tasks_alert' => $alert, 'tasks_minutes' => $minutes, 'email_enabled' => true, 'email_recipients' => 'ops@harbor-supply.example' ) ) );
}

/**
 * Mails about background tasks since the last capture reset.
 */
function t_tq_mails() {
	return array_values(
		array_filter(
			$GLOBALS['wwfw_t']['mails'],
			static function ( $mail ) {
				return false !== strpos( $mail['subject'], 'ackground task' );
			}
		)
	);
}

/**
 * Pending actions of a hook, scheduled some minutes ago (negative: in the future).
 */
function t_tq_late( $hook, $count, $minutes_ago ) {
	$ids = array();
	for ( $i = 0; $i < $count; $i++ ) {
		$ids[] = as_schedule_single_action( time() - $minutes_ago * MINUTE_IN_SECONDS, $hook, array( 'item' => wp_rand() ), 'acme-sync' );
	}
	return $ids;
}

/**
 * Failed actions of a hook whose last attempt was some minutes ago.
 */
function t_tq_fail( $hook, $count, $minutes_ago ) {
	$store = ActionScheduler::store();
	$ids   = array();
	for ( $i = 0; $i < $count; $i++ ) {
		$id = as_schedule_single_action( time() - 5 * MINUTE_IN_SECONDS, $hook, array( 'item' => wp_rand() ), 'acme-sync' );
		$store->log_execution( $id );
		$store->mark_failure( $id );
		$ids[] = $id;
	}
	t_tq_set_attempt( $ids, $minutes_ago );
	return $ids;
}

/**
 * Move the last attempt of actions to some minutes ago.
 */
function t_tq_set_attempt( array $ids, $minutes_ago ) {
	global $wpdb;
	$when = gmdate( 'Y-m-d H:i:s', time() - $minutes_ago * MINUTE_IN_SECONDS );
	foreach ( $ids as $id ) {
		$wpdb->update( $wpdb->actionscheduler_actions, array( 'last_attempt_gmt' => $when, 'last_attempt_local' => $when ), array( 'action_id' => $id ) );
	}
}

/**
 * The entry of a hook in the top list, or null.
 */
function t_tq_top_hook( array $status, $hook ) {
	foreach ( $status['hooks'] as $entry ) {
		if ( $entry['hook'] === $hook ) {
			return $entry;
		}
	}
	return null;
}

// Whatever earlier scenarios and WooCommerce itself left in the queue stays below the threshold used here.
WWFW_Incidents::close( WWFW_Monitor::TASKS_KEY, false );
$tq_base = WWFW_Monitor::tasks_status();
t_assert( $tq_base['applicable'], 'Action Scheduler is available to the whole-queue watch' );
$tq_limit = max( $tq_base['overdue'], $tq_base['failed_1h'] ) + 5;
t_tq_settings( $tq_limit );

// Below the threshold: 4 overdue tasks of a foreign hook, one only 30 minutes late, one in the future.
$tq_sync = array_merge( t_tq_late( 'acme_sync_inventory', 3, 180 ), t_tq_late( 'acme_sync_inventory', 1, 100 ) );
t_tq_late( 'acme_sync_inventory', 1, 30 );
t_tq_late( 'acme_sync_inventory', 1, -60 );
$status = WWFW_Monitor::tasks_status();
t_assert( $tq_base['overdue'] + 4 === $status['overdue'], 'four foreign tasks counted as overdue; 30 minutes late and future ones are not' );
$entry = t_tq_top_hook( $status, 'acme_sync_inventory' );
t_assert( $entry && 4 === $entry['overdue'] && 0 === $entry['failed'], 'the foreign hook is in the top list with 4 overdue tasks' );
t_assert( $entry && $entry['oldest_minutes'] >= 179 && $entry['oldest_minutes'] <= 181, 'oldest overdue task of the hook waits about 180 minutes' );
t_assert( $status['oldest_minutes'] >= 179, 'oldest overdue task of the whole queue waits at least 180 minutes' );
WWFW_Monitor::run_checks();
t_assert( null === WWFW_Incidents::find_open( WWFW_Monitor::TASKS_KEY ) && ! t_tq_mails(), 'below the threshold: no incident, no alert' );

// US1-1: two more overdue tasks reach the threshold; one check gives one alert.
$tq_sync = array_merge( $tq_sync, t_tq_late( 'acme_sync_inventory', $tq_limit - 4 - $tq_base['overdue'], 120 ) );
t_reset_capture();
WWFW_Monitor::run_checks();
$incident = WWFW_Incidents::find_open( WWFW_Monitor::TASKS_KEY );
$mails    = t_tq_mails();
t_assert( null !== $incident, 'threshold reached: background task incident opened in one check' );
t_assert( 1 === count( $mails ) && false !== strpos( $mails[0]['subject'], 'background tasks are overdue (oldest 3 hours)' ), 'one alert with the overdue count and the oldest waiting time in the subject' );
$text = $mails ? $mails[0]['message'] : '';
t_assert( false !== strpos( $text, 'acme_sync_inventory' ) && false !== strpos( $text, ( $tq_limit - $tq_base['overdue'] ) . ' overdue' ), 'the alert names the foreign hook with its overdue count' );
t_assert( false !== strpos( $text, 'Scheduled Actions' ), 'the alert says where every task and its log are' );

// US1-2: same queue, next check: no duplicate.
t_reset_capture();
WWFW_Monitor::run_checks();
t_assert( ! t_tq_mails(), 'no duplicate alert while the problem stays' );

// US2: Health screen with the problem.
$html = t_page( array() );
t_assert( false !== strpos( $html, 'Background tasks' ) && false !== strpos( $html, 'background tasks are overdue' ), 'Health shows the background tasks panel with the problem' );
t_assert( false !== strpos( $html, '<code class="wwfw-hook">acme_sync_inventory</code>' ), 'Health lists the foreign hook' );
t_assert( false !== strpos( $html, 'tab=action-scheduler&#038;status=past-due&#038;s=acme_sync_inventory' ), 'Health links to the past-due tasks of the hook' );
t_assert( false !== strpos( $html, 'wwfw-tasks wwfw-tone-warn' ), 'the panel is marked as a warning' );

// Slack and Telegram formats of the alert.
$alert = WWFW_Alert::for_incident( $incident, 'open' );
$slack = WWFW_Alert::slack_payload( $alert );
$tg    = WWFW_Alert::telegram_html( $alert );
t_assert( false !== strpos( wp_json_encode( $slack ), 'acme_sync_inventory' ) && count( $slack['blocks'][1]['fields'] ) <= 10, 'Slack alert names the hook and stays within 10 fields' );
t_assert( false !== strpos( $tg, '<b>acme_sync_inventory:</b>' ), 'Telegram alert names the hook' );

// US1-4: the tasks ran (here: removed); recovery notice once.
as_unschedule_all_actions( 'acme_sync_inventory' );
t_reset_capture();
WWFW_Monitor::run_checks();
$mails = t_tq_mails();
t_assert( null === WWFW_Incidents::find_open( WWFW_Monitor::TASKS_KEY ), 'incident closed when the queue runs on time' );
t_assert( 1 === count( $mails ) && false !== strpos( $mails[0]['subject'], 'Background tasks run on time again' ), 'one recovery notice' );

// US1-7 and US1-3: failures right after the last alert wait for the hour, then name the failing hook.
$tq_failed = t_tq_fail( 'acme_send_report', $tq_limit - $tq_base['failed_1h'], 10 );
t_reset_capture();
WWFW_Monitor::run_checks();
$incident = WWFW_Incidents::find_open( WWFW_Monitor::TASKS_KEY );
t_assert( null !== $incident && ! t_tq_mails(), 'failures reach the threshold, but the alert waits: the last one was sent less than an hour ago' );
foreach ( WWFW_Incidents::all() as $old ) {
	if ( 'queue_tasks' === $old['type'] && ! empty( $old['alerted_at'] ) ) {
		WWFW_Incidents::update( $old['key'], $old['opened_at'], array( 'alerted_at' => time() - 2 * HOUR_IN_SECONDS ) );
	}
}
t_reset_capture();
WWFW_Monitor::run_checks();
$mails = t_tq_mails();
t_assert( 1 === count( $mails ) && false !== strpos( $mails[0]['subject'], 'background tasks failed in the last hour' ), 'after the hour: one alert about failed tasks' );
t_assert( $mails && false !== strpos( $mails[0]['message'], 'acme_send_report' ) && false !== strpos( $mails[0]['message'], 'failed in 24 h' ), 'the alert names the failing hook' );
$entry = t_tq_top_hook( WWFW_Monitor::tasks_status(), 'acme_send_report' );
t_assert( $entry && count( $tq_failed ) === $entry['failed'] && 0 === $entry['overdue'], 'top list counts the failed tasks of the hook' );

// Failures older than an hour: recovery; still shown for 24 hours on the screen.
t_tq_set_attempt( $tq_failed, 90 );
t_reset_capture();
WWFW_Monitor::run_checks();
$mails  = t_tq_mails();
$status = WWFW_Monitor::tasks_status();
t_assert( null === WWFW_Incidents::find_open( WWFW_Monitor::TASKS_KEY ) && 1 === count( $mails ) && false !== strpos( $mails[0]['subject'], 'run on time again' ), 'failures older than an hour: incident closed with one recovery notice' );
t_assert( $status['failed_24h'] >= count( $tq_failed ) && $status['failed_1h'] === $tq_base['failed_1h'], 'failed tasks stay in the 24-hour count only' );

// Flapping: the problem comes back within the hour and ends before it: nothing is sent.
$tq_flap = t_tq_late( 'acme_sync_inventory', $tq_limit, 75 );
t_reset_capture();
WWFW_Monitor::run_checks();
t_assert( null !== WWFW_Incidents::find_open( WWFW_Monitor::TASKS_KEY ) && ! t_tq_mails(), 'problem back within the hour: incident open, alert waits' );
as_unschedule_all_actions( 'acme_sync_inventory' );
t_reset_capture();
WWFW_Monitor::run_checks();
t_assert( null === WWFW_Incidents::find_open( WWFW_Monitor::TASKS_KEY ) && ! t_tq_mails(), 'problem gone before its alert: no alert and no recovery notice' );

// US1-5: threshold 0 turns it off; an open incident closes silently.
foreach ( WWFW_Incidents::all() as $old ) {
	if ( 'queue_tasks' === $old['type'] && ! empty( $old['alerted_at'] ) ) {
		WWFW_Incidents::update( $old['key'], $old['opened_at'], array( 'alerted_at' => time() - 2 * HOUR_IN_SECONDS ) );
	}
}
t_tq_late( 'acme_sync_inventory', $tq_limit, 75 );
t_reset_capture();
WWFW_Monitor::run_checks();
t_assert( 1 === count( t_tq_mails() ), 'problem again after the hour: alert sent' );
t_tq_settings( 0 );
t_reset_capture();
WWFW_Monitor::run_checks();
t_assert( null === WWFW_Incidents::find_open( WWFW_Monitor::TASKS_KEY ) && ! t_tq_mails(), 'threshold 0: incident closed without a recovery notice' );
$html = t_page( array() );
t_assert( false !== strpos( $html, 'Alerts for background tasks are off' ) && false !== strpos( $html, 'wwfw-tasks wwfw-tone-info' ), 'Health says the alert is off and still shows the counts' );

// Hook names are escaped on the screen.
as_unschedule_all_actions( 'acme_sync_inventory' );
t_tq_late( 'acme_<b>odd</b>', 1, 120 );
$html = t_page( array() );
t_assert( false !== strpos( $html, 'acme_&lt;b&gt;odd&lt;/b&gt;' ) && false === strpos( $html, 'acme_<b>odd' ), 'a hook name with HTML is escaped' );
as_unschedule_all_actions( 'acme_<b>odd</b>' );

// Read only: the watch never changed another plugin's actions.
$pending = as_get_scheduled_actions( array( 'hook' => 'acme_send_report', 'status' => ActionScheduler_Store::STATUS_FAILED, 'per_page' => 100 ), 'ids' );
t_assert( count( $pending ) === count( $tq_failed ), 'failed foreign tasks are still there, untouched' );

// Settings: defaults and limits.
$out = WWFW_Settings::sanitize( array( 'email_enabled' => '1', 'email_recipients' => 'a@harbor-supply.example' ) );
t_assert( 5 === $out['tasks_alert'] && 60 === $out['tasks_minutes'], 'defaults: alert at 5 tasks, overdue after 60 minutes' );
$out = WWFW_Settings::sanitize( array( 'email_enabled' => '1', 'email_recipients' => 'a@harbor-supply.example', 'tasks_alert' => '-3', 'tasks_minutes' => '2' ) );
t_assert( 0 === $out['tasks_alert'] && 15 === $out['tasks_minutes'], 'limits: negative alert becomes 0 (off), 2 minutes becomes 15' );
$out = WWFW_Settings::sanitize( array( 'email_enabled' => '1', 'email_recipients' => 'a@harbor-supply.example', 'tasks_alert' => '999999', 'tasks_minutes' => '99999' ) );
t_assert( 10000 === $out['tasks_alert'] && 1440 === $out['tasks_minutes'], 'limits: at most 10000 tasks and 1440 minutes' );
$html = t_page( array( 'tab' => 'settings' ) );
t_assert( false !== strpos( $html, 'name="wwfw_settings[tasks_alert]"' ) && false !== strpos( $html, 'id="wwfw-tasks-alert"' ), 'settings screen has the background task fields' );

// Clean up for the scenarios that follow.
foreach ( $tq_failed as $id ) {
	$tq_store->delete_action( $id );
}
update_option( WWFW_Settings::OPTION, array_merge( WWFW_Settings::all(), array( 'tasks_alert' => 5, 'tasks_minutes' => 60 ) ) );
WWFW_Incidents::close( WWFW_Monitor::TASKS_KEY, false );

// US2-1: nothing overdue or failed: the panel says so. Failures left by earlier scenarios are moved out of the
// 24 hours for this check and put back afterwards.
global $wpdb;
$tq_kept = $wpdb->get_results( $wpdb->prepare( "SELECT action_id, last_attempt_gmt, last_attempt_local FROM {$wpdb->actionscheduler_actions} WHERE status = %s", ActionScheduler_Store::STATUS_FAILED ), ARRAY_A );
$tq_old  = gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS );
foreach ( $tq_kept as $row ) {
	$wpdb->update( $wpdb->actionscheduler_actions, array( 'last_attempt_gmt' => $tq_old, 'last_attempt_local' => $tq_old ), array( 'action_id' => $row['action_id'] ) );
}
$status = WWFW_Monitor::tasks_status();
if ( 0 === $status['overdue'] ) {
	$html = t_page( array() );
	t_assert( 0 === $status['failed_24h'] && false !== strpos( $html, 'Background tasks run on time' ) && false !== strpos( $html, 'wwfw-tasks wwfw-tone-ok' ) && false === strpos( $html, 'wwfw-hooks' ), 'Health says background tasks run on time, with no hook list' );
} else {
	echo 'INFO: the queue of this install has its own overdue tasks; the on-time panel is not checked: ', wp_json_encode( $status ), "\n";
}
foreach ( $tq_kept as $row ) {
	$wpdb->update( $wpdb->actionscheduler_actions, array( 'last_attempt_gmt' => $row['last_attempt_gmt'], 'last_attempt_local' => $row['last_attempt_local'] ), array( 'action_id' => $row['action_id'] ) );
}

// US2-3: a store without webhooks still shows the panel.
$tq_no_webhooks = static function ( $query ) {
	global $wpdb;
	return preg_replace( '/(' . preg_quote( $wpdb->prefix, '/' ) . 'wc_webhooks\s+WHERE\s+)1=1/', '${1}1=0', $query );
};
add_filter( 'query', $tq_no_webhooks );
wp_cache_flush();
$html = t_page( array() );
remove_filter( 'query', $tq_no_webhooks );
wp_cache_flush();
t_assert( false !== strpos( $html, 'This store has no webhooks yet.' ) && false !== strpos( $html, 'wwfw-tasks' ), 'a store without webhooks still shows the background tasks panel' );
t_reset_capture();
