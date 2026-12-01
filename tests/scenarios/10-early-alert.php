<?php
/**
 * 0.4.0 US3: alert after N failed deliveries in a row, before WooCommerce disables the webhook.
 */

t_section( '0.4.0 early alert' );
t_enable_all_channels();
t_login_admin();
WWFW_Monitor::dispatch_alerts(); // Flush what earlier scenarios left.

/**
 * Alerts of one webhook since the last reset, as "type:event" strings.
 */
function t_alerts_of( $webhook_id ) {
	$found = array();
	foreach ( $GLOBALS['wwfw_t']['alerts'] as $alert ) {
		if ( in_array( $alert['key'], array( 'webhook_failing:' . $webhook_id, 'webhook_disabled:' . $webhook_id ), true ) ) {
			$found[] = strtok( $alert['key'], ':' ) . ':' . $alert['event'];
		}
	}
	return $found;
}

/**
 * Webhook on the switchable receiver with N failed deliveries.
 */
function t_failing_webhook( $name, $topic, $failures ) {
	$id = t_make_webhook( $name, $topic, 'switch-receiver.example.com' );
	t_receiver( 503 );
	t_fail( $id, $failures );
	return $id;
}

/**
 * Fail N deliveries of new orders. Returns the order IDs.
 */
function t_fail( $webhook_id, $failures ) {
	$orders = t_make_orders( $failures );
	foreach ( $orders as $order_id ) {
		t_deliver( $webhook_id, $order_id );
	}
	return $orders;
}

t_assert( 3 === WWFW_Settings::get( 'streak_alert' ), 'an installation without the setting gets the default 3' );

// N-1, then N.
as_unschedule_all_actions( 'wwfw_dispatch_alerts' );
t_reset_capture();
$crm = t_failing_webhook( 'Early CRM', 'order.created', 2 );
WWFW_Monitor::run_checks();
t_assert( array() === t_alerts_of( $crm ) && array() === WWFW_Incidents::for_webhook( $crm ), '2 failures: no alert' );
t_reset_capture();
t_fail( $crm, 1 );
$incident = WWFW_Incidents::find_open( 'webhook_failing:' . $crm );
t_assert( null !== $incident && array() === $GLOBALS['wwfw_t']['mails'] && array() === $GLOBALS['wwfw_t']['http'], '3rd failure: recorded, nothing sent inside the delivery' );
t_assert( as_has_scheduled_action( 'wwfw_dispatch_alerts' ), 'alert queued for the background' );
WWFW_Monitor::dispatch_alerts();
t_assert( array( 'webhook_failing:open' ) === t_alerts_of( $crm ) && 1 === count( $GLOBALS['wwfw_t']['mails'] ) && 2 === count( $GLOBALS['wwfw_t']['http'] ), 'exactly one alert on every channel' );
$webhook = wc_get_webhook( $crm );
t_assert( 'active' === $webhook->get_status() && 3 === (int) $webhook->get_failure_count(), 'alerted 4 failures before WooCommerce disables the webhook' );
$mail = $GLOBALS['wwfw_t']['mails'][0];
t_assert( false !== strpos( $mail['subject'], 'Deliveries failing: "Early CRM" (order.created)' ) && false !== strpos( $mail['subject'], 'switch-receiver.example.com' ), 'subject names the webhook, topic and host' );
$alert = WWFW_Alert::for_incident( $incident, 'open' );
foreach ( array( 'still active', 'Failed in a row: 3', 'HTTP 503 Service Unavailable', 'Failing since:', 'Orders not delivered so far: 3', 'after 7 failed deliveries' ) as $needle ) {
	t_assert( false !== strpos( $alert['text'], $needle ), "alert text has \"{$needle}\"" );
}
t_assert( 'warn' === $alert['tone'], 'amber tone' );
t_fail( $crm, 1 );
WWFW_Monitor::run_checks();
t_assert( array( 'webhook_failing:open' ) === t_alerts_of( $crm ), 'the 4th failure and a periodic check send nothing more' );

// Health screen and the admin notice.
$html = t_page( array() );
t_assert( false !== strpos( $html, 'wwfw-status-failing' ) && false !== strpos( $html, 'wwfw-row-failing' ) && false !== strpos( $html, 'need' ), 'Health shows the webhook as Failing' );
t_assert( false !== strpos( t_page( array( 'webhook' => $crm ) ), 'wwfw-status-failing' ), 'webhook page shows Failing' );
set_current_screen( 'woocommerce_page_wc-orders' );
$signature = new ReflectionMethod( 'WWFW_Admin', 'disabled_signature' );
$signature->setAccessible( true );
$before = $signature->invoke( null );
WWFW_Incidents::remove( 'webhook_failing:' . $crm );
t_assert( $before === $signature->invoke( null ), 'the admin notice ignores failing webhooks' );
WWFW_Incidents::open( $incident );
WWFW_Incidents::update( $incident['key'], $incident['opened_at'], array( 'last_alert_at' => time(), 'alert_pending' => '', 'alerted_at' => time() ) );
set_current_screen( 'front' );

// Reminder.
WWFW_Incidents::update( $incident['key'], $incident['opened_at'], array( 'last_alert_at' => time() - 25 * HOUR_IN_SECONDS ) );
t_reset_capture();
WWFW_Monitor::dispatch_alerts();
t_assert( in_array( 'webhook_failing:reminder', t_alerts_of( $crm ), true ) && false !== strpos( wp_json_encode( wp_list_pluck( $GLOBALS['wwfw_t']['mails'], 'subject' ) ), 'Still failing' ), 'reminder while it keeps failing' );

// Recovery.
t_reset_capture();
t_receiver( 200 );
t_deliver( $crm, t_make_order() );
t_assert( array() === $GLOBALS['wwfw_t']['mails'], 'nothing sent inside the successful delivery' );
WWFW_Monitor::dispatch_alerts();
WWFW_Monitor::run_checks();
t_assert( array( 'webhook_failing:recovered' ) === t_alerts_of( $crm ), '"Deliveries work again" sent once' );
$alert = WWFW_Alert::for_incident( WWFW_Incidents::for_webhook( $crm )[0], 'recovered' );
t_assert( false !== strpos( $alert['subject'], 'Deliveries work again: "Early CRM"' ) && false !== strpos( $alert['text'], 'Orders not delivered: 4' ) && 'ok' === $alert['tone'], 'recovery alert names the number of lost orders' );
t_assert( false === strpos( t_page( array( 'webhook' => $crm ) ), 'wwfw-status-failing' ), 'badge is back to Active' );

// Flapping: at most one early alert per hour.
t_reset_capture();
t_receiver( 503 );
t_fail( $crm, 3 );
WWFW_Monitor::run_checks();
t_assert( array() === t_alerts_of( $crm ) && null !== WWFW_Incidents::find_open( 'webhook_failing:' . $crm ), 'second streak within the hour is recorded without an alert' );
foreach ( WWFW_Incidents::for_webhook( $crm ) as $row ) {
	if ( ! empty( $row['alerted_at'] ) ) {
		WWFW_Incidents::update( $row['key'], $row['opened_at'], array( 'alerted_at' => time() - HOUR_IN_SECONDS - 1 ) );
	}
}
WWFW_Monitor::run_checks();
t_assert( array( 'webhook_failing:open' ) === t_alerts_of( $crm ), 'a streak that outlives the hour is alerted' );

// Hand-over to the disabled outage.
t_reset_capture();
t_fail( $crm, 4 );
t_assert( 'disabled' === wc_get_webhook( $crm )->get_status(), 'webhook disabled by the streak' );
WWFW_Monitor::dispatch_alerts();
WWFW_Monitor::run_checks();
t_assert( array( 'webhook_disabled:open' ) === t_alerts_of( $crm ), 'only the disable alert, no "works again"' );
$list = WWFW_Incidents::for_webhook( $crm );
t_assert( 2 === count( $list ) && 'webhook_disabled' === $list[0]['type'] && 7 === count( WWFW_Missed_Orders::collect( $list[0] )['failed'] ), 'one outage covers the whole streak' );

// The hourly limit survives the hand-over.
WWFW_Monitor::reenable( $crm );
WWFW_Monitor::dispatch_alerts();
t_reset_capture();
t_fail( $crm, 3 );
WWFW_Monitor::run_checks();
t_assert( array() === t_alerts_of( $crm ) && null !== WWFW_Incidents::find_open( 'webhook_failing:' . $crm ), 'no second early alert within the hour after a disable' );

// Disabled before the background job runs.
t_reset_capture();
$fast = t_failing_webhook( 'Fast', 'order.created', 7 );
WWFW_Monitor::dispatch_alerts();
t_assert( array( 'webhook_disabled:open' ) === t_alerts_of( $fast ), 'seven quick failures send only the disable alert' );

// Streak over before the background job runs.
t_reset_capture();
$short = t_failing_webhook( 'Short', 'order.created', 3 );
t_receiver( 200 );
t_deliver( $short, t_make_order() );
WWFW_Monitor::run_checks();
t_assert( array() === t_alerts_of( $short ) && 1 === count( WWFW_Incidents::for_webhook( $short ) ), 'a streak over before the job runs sends nothing and is kept in the history' );

// Paused and deleted.
$paused = t_failing_webhook( 'Paused', 'order.created', 3 );
WWFW_Monitor::dispatch_alerts();
$webhook = wc_get_webhook( $paused );
$webhook->set_status( 'paused' );
$webhook->save();
t_reset_capture();
WWFW_Monitor::run_checks();
t_assert( array() === t_alerts_of( $paused ) && null === WWFW_Incidents::find_open( 'webhook_failing:' . $paused ), 'paused webhook closes the streak silently' );
$webhook = wc_get_webhook( $paused );
$webhook->set_status( 'active' );
$webhook->save();
WWFW_Monitor::run_checks();
t_assert( null === WWFW_Incidents::find_open( 'webhook_failing:' . $paused ) && 1 === count( WWFW_Incidents::for_webhook( $paused ) ), 're-activated webhook does not report the old streak again' );

$deleted = t_failing_webhook( 'Deleted', 'order.created', 3 );
WWFW_Monitor::dispatch_alerts();
wc_get_webhook( $deleted )->delete( true );
t_reset_capture();
WWFW_Monitor::run_checks();
t_assert( array() === t_alerts_of( $deleted ) && null === WWFW_Incidents::find_open( 'webhook_failing:' . $deleted ), 'deleted webhook closes the streak silently' );

// A counter reset without a success says nothing, with a recorded success it recovers.
foreach ( array( 'reset' => 0, 'missed' => 1 ) as $case => $alerts ) {
	$id = t_failing_webhook( 'Counter ' . $case, 'order.created', 3 );
	WWFW_Monitor::dispatch_alerts();
	if ( 'missed' === $case ) {
		WWFW_Delivery_Log::insert( array( 'webhook_id' => $id, 'topic' => 'order.created', 'resource_id' => 1, 'status_code' => '200', 'success' => 1, 'duration_ms' => 1 ) );
	}
	$webhook = wc_get_webhook( $id );
	$webhook->set_failure_count( 0 );
	$webhook->save();
	t_reset_capture();
	WWFW_Monitor::run_checks();
	t_assert( null === WWFW_Incidents::find_open( 'webhook_failing:' . $id ) && $alerts === count( t_alerts_of( $id ) ), "counter reset ({$case}): {$alerts} recovery alert(s)" );
}

// The periodic check opens what the callback missed, but never from the counter alone.
$scan = t_failing_webhook( 'Scan', 'order.created', 3 );
WWFW_Incidents::remove( 'webhook_failing:' . $scan );
WWFW_Monitor::check_webhooks();
t_assert( null !== WWFW_Incidents::find_open( 'webhook_failing:' . $scan ), 'the periodic check records a missed streak' );
$counter = t_make_webhook( 'Counter only', 'order.created', 'ok-receiver.example.com' );
$webhook = wc_get_webhook( $counter );
$webhook->set_failure_count( 6 );
$webhook->save();
WWFW_Monitor::check_webhooks();
t_assert( null === WWFW_Incidents::find_open( 'webhook_failing:' . $counter ), 'an old failure counter alone (issue 70247) is no streak' );

// Re-enabled in WooCommerce without a reset.
$core = t_failing_webhook( 'Core re-enable', 'order.created', 7 );
WWFW_Monitor::dispatch_alerts();
$webhook = wc_get_webhook( $core );
$webhook->set_status( 'active' );
$webhook->save();
t_reset_capture();
WWFW_Monitor::run_checks();
t_assert( array( 'webhook_disabled:recovered' ) === t_alerts_of( $core ) && null === WWFW_Incidents::find_open( 'webhook_failing:' . $core ), 're-enabled without a reset: no early alert for old failures' );

// Off, and topics that are not orders.
update_option( WWFW_Settings::OPTION, array_merge( get_option( WWFW_Settings::OPTION ), array( 'streak_alert' => 0 ) ) );
$off = t_failing_webhook( 'Off', 'order.created', 5 );
WWFW_Monitor::check_webhooks();
t_assert( array() === WWFW_Incidents::for_webhook( $off ), '0 turns early alerts off' );
t_assert( null === WWFW_Incidents::find_open( 'webhook_failing:' . $scan ), 'and closes open streaks' );
t_enable_all_channels();

$product    = new WC_Product_Simple();
$product->set_name( 'Test product' );
$product_id = $product->save();
$feed       = t_make_webhook( 'Early feed', 'product.updated', 'switch-receiver.example.com' );
t_receiver( 503 );
for ( $i = 0; $i < 3; $i++ ) {
	t_deliver( $feed, $product_id );
}
$incident = WWFW_Incidents::find_open( 'webhook_failing:' . $feed );
$alert    = $incident ? WWFW_Alert::for_incident( $incident, 'open' ) : array( 'text' => '' );
t_assert( $incident && false === strpos( $alert['text'], 'Orders not delivered' ) && false !== strpos( $alert['text'], 'Failed in a row: 3' ), 'other topics are alerted without an order count' );
t_assert( false !== strpos( t_page( array( 'webhook' => $feed ) ), 'Every delivery in the period above failed' ), 'other topics: the page says what is known' );

// The real limit of the shop.
$raise = static function () {
	return 18;
};
add_filter( 'woocommerce_max_webhook_delivery_failures', $raise );
t_assert( 20 === WWFW_Monitor::disable_limit() && false !== strpos( WWFW_Alert::for_incident( $incident, 'open' )['text'], 'after 20 failed deliveries' ), 'the alert names the limit set by the shop' );
t_assert( false !== strpos( t_page( array( 'tab' => 'settings' ) ), 'after 20 failed deliveries' ), 'the settings screen too' );
remove_filter( 'woocommerce_max_webhook_delivery_failures', $raise );

// Setting.
$clean = static function ( $value ) {
	return WWFW_Settings::sanitize( array( 'streak_alert' => $value ) )['streak_alert'];
};
t_assert( array( 0, 3, 5, 100, 0 ) === array_map( $clean, array( '0', '', '5', '500', '-4' ) ), 'setting limited to 0-100, empty means the default' );
$html = t_page( array( 'tab' => 'settings' ) );
t_assert( false !== strpos( $html, '[streak_alert]' ) && false !== strpos( $html, 'after 7 failed deliveries' ), 'settings screen explains the limit' );

// Store First: an error inside never breaks a delivery, and a healthy delivery writes nothing.
$ok_hook = t_make_webhook( 'Healthy', 'order.created', 'ok-receiver.example.com' );
$written = 0;
$count   = static function () use ( &$written ) {
	++$written;
};
add_action( 'update_option_' . WWFW_Incidents::OPTION, $count );
as_unschedule_all_actions( 'wwfw_dispatch_alerts' );
t_deliver( $ok_hook, t_make_order() );
t_assert( 0 === $written && ! as_has_scheduled_action( 'wwfw_dispatch_alerts' ), 'a healthy delivery writes no option and queues no job' );
remove_action( 'update_option_' . WWFW_Incidents::OPTION, $count );
$break = static function () {
	throw new RuntimeException( 'test error' );
};
add_filter( 'option_' . WWFW_Incidents::OPTION, $break );
$webhook = t_deliver( $ok_hook, t_make_order() );
remove_filter( 'option_' . WWFW_Incidents::OPTION, $break );
t_assert( 0 === (int) $webhook->get_failure_count(), 'an error inside the plugin does not break the delivery' );

// No secrets.
$all = wp_json_encode( array( $GLOBALS['wwfw_t']['mails'], wp_list_pluck( $GLOBALS['wwfw_t']['http'], 'body' ) ) );
t_assert( false === strpos( $all, 'SECRET-TOKEN' ) && false === strpos( $all, 'test-secret' ) && false === strpos( $all, 'buyer@example.com' ), 'no secrets or customer data in alerts' );
$_GET = array();
