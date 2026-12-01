<?php
/**
 * Manual re-sending of one missed order.
 */

t_section( 'Manual re-send' );
t_enable_all_channels();
t_reset_capture();

// Every request that leaves WooCommerce, in order.
$GLOBALS['wwfw_sent'] = array();
$count_requests       = static function ( $pre, $args, $url ) {
	$GLOBALS['wwfw_sent'][] = array( $url, isset( $args['body'] ) ? $args['body'] : '', isset( $args['headers'] ) ? $args['headers'] : array() );
	return $pre;
};
add_filter( 'pre_http_request', $count_requests, 1, 3 );

/**
 * Number of requests since the last call.
 */
function t_sent() {
	$sent                 = $GLOBALS['wwfw_sent'];
	$GLOBALS['wwfw_sent'] = array();
	return $sent;
}

/**
 * Call the admin-post handler. Returns "redirect: url" or "die: code".
 */
function t_post_resend( $webhook_id, $order_id, $key, $opened, array $with = array() ) {
	$with = array_merge(
		array(
			'method' => 'POST',
			'nonce'  => wp_create_nonce( 'wwfw_resend_' . $webhook_id . '_' . $order_id ),
		),
		$with
	);
	$_POST = array(
		'webhook_id' => (string) $webhook_id,
		'order_id'   => (string) $order_id,
		'incident'   => $key,
		'opened'     => (string) $opened,
		'_wpnonce'   => $with['nonce'],
	);
	$_REQUEST                  = $_POST;
	$_SERVER['REQUEST_METHOD'] = $with['method'];
	$redirect                  = static function ( $url ) {
		throw new RuntimeException( 'redirect: ' . $url );
	};
	$die                       = static function () {
		return static function ( $message, $title = '', $args = array() ) {
			$code = is_int( $title ) ? $title : ( is_int( $args ) ? $args : ( isset( $args['response'] ) ? $args['response'] : 500 ) );
			throw new RuntimeException( 'die: ' . $code );
		};
	};
	add_filter( 'wp_redirect', $redirect );
	add_filter( 'wp_die_handler', $die );
	$result = 'nothing happened';
	try {
		WWFW_Admin::handle_resend();
	} catch ( RuntimeException $e ) {
		$result = $e->getMessage();
	}
	remove_filter( 'wp_redirect', $redirect );
	remove_filter( 'wp_die_handler', $die );
	$_POST                     = array();
	$_REQUEST                  = array();
	$_SERVER['REQUEST_METHOD'] = 'GET';
	return $result;
}

/**
 * Text of the result notice, read the way the page shows it.
 */
function t_resend_notice() {
	$html = t_page( array() );
	return preg_match( '#<div class="notice notice-(success|error|warning) is-dismissible"><p>(.*?)</p></div>#s', $html, $m ) ? $m[1] . ': ' . html_entity_decode( $m[2], ENT_QUOTES ) : '';
}

// An outage with seven failed and three skipped orders.
t_receiver( 503 );
$hook   = t_make_webhook( 'Resend ERP', 'order.created', 'switch-receiver.example.com' );
$failed = t_make_orders( 7 );
foreach ( $failed as $id ) {
	t_deliver( $hook, $id );
}
sleep( 1 );
$skipped  = t_make_orders( 3 );
$incident = WWFW_Incidents::find_open( 'webhook_disabled:' . $hook );
$key      = $incident['key'];
$opened   = (int) $incident['opened_at'];
$orders   = WWFW_Missed_Orders::collect( $incident );
t_assert( 7 === count( $orders['failed'] ) && 3 === count( array_intersect( $orders['skipped'], $skipped ) ) && array() === $orders['resent'], 'outage with 7 failed and 3 skipped orders' );

// Page and confirmation.
t_sent();
$html = t_page( array( 'webhook' => $hook ) );
t_assert( 10 === substr_count( $html, '>Send again</a>' ) && false !== strpos( $html, 'aria-label="Send again: order #' . $failed[0] . '"' ), 'every listed order has a "Send again" control with a spoken label' );
t_assert( false !== strpos( $html, "HTTP 503 Service Unavailable\u{00A0}· " ) && false !== strpos( $html, 'Created ' ), 'rows say why each order is listed' );
$confirm = array(
	'webhook'  => $hook,
	'resend'   => $failed[0],
	'incident' => $key,
	'opened'   => $opened,
);
$html    = t_page( $confirm );
t_assert( false !== strpos( $html, 'Send order #' . $failed[0] . ' again?' ) && false !== strpos( $html, 'Resend ERP' ) && false !== strpos( $html, 'switch-receiver.example.com' ), 'confirmation names order, webhook and host' );
t_assert( false !== strpos( $html, 'A duplicate is possible.' ) && false !== strpos( $html, 'sent once, as it is now' ) && false !== strpos( $html, 'HTTP 503 Service Unavailable' ), 'confirmation warns about a duplicate and shows the reason' );
t_assert( false !== strpos( $html, 'The webhook stays disabled' ), 'confirmation says that the webhook stays disabled' );
t_assert( false !== strpos( $html, '<form method="post"' ) && false !== strpos( $html, 'name="_wpnonce"' ) && false === strpos( $html, '<script' ), 'confirmation is a plain POST form with a nonce' );
t_assert( array() === t_sent(), 'the page and the confirmation send nothing' );

// Wrong person, wrong way (US3).
t_assert( 'die: 405' === t_post_resend( $hook, $failed[0], $key, $opened, array( 'method' => 'GET' ) ), 'GET is refused' );
t_assert( 0 === strpos( t_post_resend( $hook, $failed[0], $key, $opened, array( 'nonce' => 'x' ) ), 'die:' ), 'a wrong nonce is refused' );
t_assert( 0 === strpos( t_post_resend( $hook, $failed[0], $key, $opened, array( 'nonce' => wp_create_nonce( 'wwfw_resend_' . $hook . '_' . $failed[1] ) ) ), 'die:' ), 'the nonce of another order is refused' );
$customer = wp_insert_user(
	array(
		'user_login' => 'resend-customer',
		'user_pass'  => 'x',
		'role'       => 'subscriber',
	)
);
wp_set_current_user( $customer );
t_assert( 'die: 403' === t_post_resend( $hook, $failed[0], $key, $opened ), 'a user without manage_woocommerce is refused' );
t_login_admin();
t_assert( array() === t_sent(), 'nothing was sent by the refused calls' );

// Receiver still down: stop on the first error (US2).
$row_before = WWFW_Delivery_Log::last_row();
$result     = t_post_resend( $hook, $failed[0], $key, $opened );
$sent       = t_sent();
t_assert( 0 === strpos( $result, 'redirect: ' ) && false !== strpos( $result, 'webhook=' . $hook ) && 1 === count( $sent ), 'one click makes one request and returns to the webhook' );
t_assert( 0 === strpos( $sent[0][0], 'https://switch-receiver.example.com/' ) && 'order.created' === $sent[0][2]['X-WC-Webhook-Topic'] && false !== strpos( $sent[0][1], '"id":' . $failed[0] ), 'the native delivery of this order, with the headers of WooCommerce' );
$notice = t_resend_notice();
t_assert( 0 === strpos( $notice, 'error: Order #' . $failed[0] . ' was not delivered: HTTP 503 Service Unavailable.' ) && false !== strpos( $notice, 'Nothing else was sent and the attempt is not repeated' ), 'the notice names order and error and says that nothing is repeated' );
t_assert( '' === t_resend_notice(), 'the notice is shown once' );
t_assert( WWFW_Delivery_Log::last_row() === $row_before + 1, 'the attempt is in the delivery history' );
$webhook = wc_get_webhook( $hook );
t_assert( 'disabled' === $webhook->get_status() && 10 === count( WWFW_Missed_Orders::order_ids( WWFW_Incidents::find( $key, $opened ) ) ), 'the order stays listed, the webhook stays disabled' );
$html = t_page( array_merge( $confirm, array( 'resend' => $failed[1] ) ) );
t_assert( false !== strpos( $html, 'was not delivered (' ) && false !== strpos( $html, 'order #' . $failed[0] . ': HTTP 503 Service Unavailable' ), 'the next confirmation shows the failed attempt' );
$state = WWFW_Plugin::state( 'resend_failed' );
WWFW_Plugin::update_state( array( 'resend_failed' => array( $hook => array( $failed[0], '503', time() - 601 ) ) ) );
t_assert( null === WWFW_Resend::last_failure( $hook ), 'after ten minutes it is not shown any more' );
WWFW_Plugin::update_state( array( 'resend_failed' => $state ) );

// Receiver works again (US1).
t_receiver( 200 );
$alerts_before = count( $GLOBALS['wwfw_t']['alerts'] );
$mail_text     = WWFW_Alert::for_incident( WWFW_Incidents::find( $key, $opened ), 'reminder' )['text'];
t_sent();
t_post_resend( $hook, $failed[0], $key, $opened );
$sent = t_sent();
t_assert( 1 === count( $sent ), 'one request for a failed order' );
$notice = t_resend_notice();
t_assert( 'success: Order #' . $failed[0] . ' was delivered again. The receiver answered: HTTP 200 OK.' === $notice, 'success notice with the answer' );
$incident = WWFW_Incidents::find( $key, $opened );
$orders   = WWFW_Missed_Orders::collect( $incident );
t_assert( ! isset( $orders['failed'][ $failed[0] ] ) && isset( $orders['resent'][ $failed[0] ] ) && abs( time() - $orders['resent'][ $failed[0] ] ) < 60, 'the order is delivered again, with its time' );
t_assert( 'disabled' === wc_get_webhook( $hook )->get_status() && ! $incident['closed_at'], 'the webhook stays disabled and the outage open' );
t_assert( null === WWFW_Resend::last_failure( $hook ), 'a success ends the failure note' );
t_post_resend( $hook, $skipped[1], $key, $opened );
t_resend_notice();
$incident = WWFW_Incidents::find( $key, $opened );
$orders   = WWFW_Missed_Orders::collect( $incident );
t_assert( ! in_array( $skipped[1], $orders['skipped'], true ) && isset( $orders['resent'][ $skipped[1] ] ), 'a skipped order leaves the list as well' );
$html = t_page( array( 'webhook' => $hook ) );
t_assert( false !== strpos( $html, 'Delivered again (2):' ) && false !== strpos( $html, '8 orders were not delivered' ) && 8 === substr_count( $html, '>Send again</a>' ), 'the page marks them and counts 8' );
$csv = wp_list_pluck( t_csv( 'output_csv', $incident ), 0 );
t_assert( 8 === count( $csv ) - 1 && ! in_array( (string) $failed[0], $csv, true ) && ! in_array( (string) $skipped[1], $csv, true ), 'the CSV has the 8 undelivered orders' );
t_assert( false !== strpos( $mail_text, 'Orders not delivered' ) && WWFW_Alert::for_incident( $incident, 'reminder' )['text'] !== $mail_text, 'the alert counts them as delivered' );
t_assert( count( $GLOBALS['wwfw_t']['alerts'] ) === $alerts_before, 'no alert was sent' );
t_sent();
t_post_resend( $hook, $failed[0], $key, $opened );
t_assert( array() === t_sent() && 'warning: Nothing was sent. Order #' . $failed[0] . ' has already been delivered again.' === t_resend_notice(), 'a second tab sends nothing' );
t_assert( false !== strpos( t_page( $confirm ), 'has already been delivered again' ), 'its confirmation says so too' );

// The mark outlives the delivery history and the end of the outage.
WWFW_Monitor::reenable( $hook );
WWFW_Missed_Orders::keep_before_prune();
global $wpdb;
$wpdb->query( $wpdb->prepare( 'UPDATE %i SET created_at = %s WHERE webhook_id = %d', WWFW_Delivery_Log::table(), gmdate( 'Y-m-d H:i:s', time() - 8 * DAY_IN_SECONDS ), $hook ) );
WWFW_Delivery_Log::prune();
$orders = WWFW_Missed_Orders::collect( WWFW_Incidents::find( $key, $opened ) );
t_assert( 2 === count( $orders['resent'] ) && 6 === count( $orders['failed'] ) && ! in_array( $skipped[1], $orders['skipped'], true ), 'after pruning: still 2 delivered again, 6 failed' );
t_sent();
t_post_resend( $hook, $failed[2], $key, $opened );
t_assert( 1 === count( t_sent() ) && 0 === strpos( t_resend_notice(), 'success' ), 'an order of a closed outage can be sent again' );
$orders = WWFW_Missed_Orders::collect( WWFW_Incidents::find( $key, $opened ) );
t_assert( 3 === count( $orders['resent'] ) && ! isset( $orders['failed'][ $failed[2] ] ), 'and is marked' );

// Only a listed order.
$stranger = t_make_order();
$other_hook = t_make_webhook( 'Resend other', 'order.created', 'ok-receiver.example.com' );
t_sent();
t_post_resend( $hook, $stranger, 'webhook_disabled:999', $opened );
t_assert( array() === t_sent() && false !== strpos( t_resend_notice(), 'not in this list any more' ), 'an unknown outage: nothing sent' );
t_post_resend( $hook, 999999, $key, $opened );
t_assert( array() === t_sent() && false !== strpos( t_resend_notice(), 'not in this list any more' ), 'an unknown order: nothing sent' );
t_post_resend( $other_hook, $failed[3], $key, $opened );
t_assert( array() === t_sent() && false !== strpos( t_resend_notice(), 'not in this list any more' ), 'the outage of another webhook: nothing sent' );
wc_get_order( $failed[4] )->delete( true );
t_post_resend( $hook, $failed[4], $key, $opened );
t_assert( array() === t_sent() && false !== strpos( t_resend_notice(), 'or deleted' ), 'a deleted order: nothing sent' );
t_assert( false !== strpos( t_page( array_merge( $confirm, array( 'resend' => $failed[4] ) ) ), 'Nothing was sent.' ), 'its confirmation says so' );

// Paused webhook, other topic, held back by a plugin, missing webhook.
$set = static function ( $status, $topic ) use ( $hook ) {
	$webhook = wc_get_webhook( $hook );
	$webhook->set_status( $status );
	$webhook->set_topic( $topic );
	$webhook->save();
};
$set( 'paused', 'order.created' );
t_sent();
t_post_resend( $hook, $failed[3], $key, $opened );
t_assert( array() === t_sent() && false !== strpos( t_resend_notice(), 'This webhook is paused' ), 'a paused webhook: nothing sent' );
t_assert( false === strpos( t_page( array( 'webhook' => $hook ) ), '>Send again</a>' ), 'and no "Send again" on its page' );
$set( 'active', 'product.updated' );
t_post_resend( $hook, $failed[3], $key, $opened );
t_assert( array() === t_sent() && false !== strpos( t_resend_notice(), 'not an order topic any more' ), 'another topic: nothing sent' );
$set( 'active', 'order.created' );
add_filter( 'woocommerce_webhook_should_deliver', '__return_false' );
t_post_resend( $hook, $failed[3], $key, $opened );
remove_filter( 'woocommerce_webhook_should_deliver', '__return_false' );
t_assert( array() === t_sent() && false !== strpos( t_resend_notice(), 'Another plugin on this site holds back' ), 'held back by another plugin: nothing sent' );
t_post_resend( 987654, $failed[3], $key, $opened );
t_assert( array() === t_sent() && false !== strpos( t_resend_notice(), 'no longer exists' ), 'a missing webhook: nothing sent' );

// Two clicks at once.
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
t_assert( WP_Upgrader::create_lock( WWFW_Resend::LOCK, WWFW_Resend::LOCK_SECONDS ), 'lock is free after every call' );
t_post_resend( $hook, $failed[3], $key, $opened );
t_assert( array() === t_sent() && false !== strpos( t_resend_notice(), 'Another order is being sent right now' ), 'while one re-send runs, a second one sends nothing' );
update_option( WWFW_Resend::LOCK . '.lock', time() - WWFW_Resend::LOCK_SECONDS - 1 );
t_post_resend( $hook, $failed[3], $key, $opened );
t_assert( 1 === count( t_sent() ) && 0 === strpos( t_resend_notice(), 'success' ), 'a lock left behind frees itself' );
t_assert( false === get_option( WWFW_Resend::LOCK . '.lock' ), 'the lock is removed' );

// A failed attempt harms nothing.
t_receiver( 503 );
$edge = t_make_webhook( 'Resend edge', 'order.created', 'switch-receiver.example.com' );
$ids  = t_make_orders( 6 );
foreach ( $ids as $id ) {
	t_deliver( $edge, $id );
}
$streak = WWFW_Incidents::find_open( 'webhook_failing:' . $edge );
t_assert( 'active' === wc_get_webhook( $edge )->get_status() && 6 === (int) wc_get_webhook( $edge )->get_failure_count() && $streak, 'one failure away from being disabled' );
t_reset_capture();
for ( $i = 0; $i < 3; $i++ ) {
	t_post_resend( $edge, $ids[0], $streak['key'], (int) $streak['opened_at'] );
	t_resend_notice();
}
$webhook = wc_get_webhook( $edge );
t_assert( 'active' === $webhook->get_status() && 6 === (int) $webhook->get_failure_count(), 'three failed attempts: still active, counter still 6' );
WWFW_Monitor::check_webhooks();
t_assert( 1 === count( WWFW_Incidents::for_webhook( $edge ) ) && ! WWFW_Incidents::find( $streak['key'], (int) $streak['opened_at'] )['closed_at'], 'no outage opened or closed' );
t_assert( array() === $GLOBALS['wwfw_t']['alerts'] && array() === $GLOBALS['wwfw_t']['mails'], 'no alert' );
$webhook = t_deliver( $edge, $ids[1] );
t_assert( 'disabled' === $webhook->get_status(), 'the next real failure disables the webhook as before' );

// A connection error, and no early alert from manual failures alone.
$early = t_make_webhook( 'Resend early', 'order.created', 'switch-receiver.example.com' );
$one   = t_make_orders( 2 );
t_deliver( $early, $one[0] );
t_deliver( $early, $one[1] );
$other_key = WWFW_Missed_Orders::OTHER_PREFIX . $early;
t_receiver( 'http_request_failed' );
for ( $i = 0; $i < 4; $i++ ) {
	t_post_resend( $early, $one[0], $other_key, 0 );
	$notice = t_resend_notice();
}
WWFW_Monitor::check_webhooks();
t_assert( false !== strpos( $notice, 'Connection failed (http_request_failed)' ) && array() === WWFW_Incidents::for_webhook( $early ) && 2 === (int) wc_get_webhook( $early )->get_failure_count(), 'manual failures open no streak and leave the counter at 2' );

// Other failed deliveries.
t_assert( 2 === substr_count( t_page( array( 'webhook' => $early ) ), '>Send again</a>' ), 'other failed deliveries have "Send again" too' );
t_receiver( 200 );
t_post_resend( $early, $one[0], $other_key, 0 );
t_assert( 0 === strpos( t_resend_notice(), 'success' ), 'and can be delivered' );
$html = t_page( array( 'webhook' => $early ) );
t_assert( false !== strpos( $html, 'Delivered again (1):' ) && 1 === substr_count( $html, '>Send again</a>' ), 'and are marked' );
t_sent();
t_post_resend( $early, $one[0], $other_key, 0 );
t_assert( array() === t_sent() && false !== strpos( t_resend_notice(), 'has already been delivered again' ), 'only once' );
t_post_resend( $early, $one[1], $other_key, 0 );
t_resend_notice();
t_assert( false !== strpos( t_page( array( 'webhook' => $early ) ), 'No failed deliveries are left' ), 'the last one leaves a clear text' );
$marks = WWFW_Plugin::state( 'resent_other' );
$marks[ $early ][ $one[0] ] = time() - 8 * DAY_IN_SECONDS;
WWFW_Plugin::update_state( array( 'resent_other' => $marks ) );
t_assert( array( $one[1] ) === array_keys( WWFW_Missed_Orders::other_resent( $early, array() ) ), 'marks end with the delivery history' );
WWFW_Resend::prune();
t_assert( array( $one[1] ) === array_keys( WWFW_Plugin::state( 'resent_other' )[ $early ] ), 'and are pruned' );

// order.updated: changed after the re-send while still disabled.
t_receiver( 503 );
$upd  = t_make_webhook( 'Resend updated', 'order.updated', 'switch-receiver.example.com' );
$base = t_make_order();
t_fail_until_disabled( $upd, $base );
sleep( 1 );
$changed = t_make_order();
$inc     = WWFW_Incidents::find_open( 'webhook_disabled:' . $upd );
t_receiver( 200 );
sleep( 1 );
t_post_resend( $upd, $changed, $inc['key'], (int) $inc['opened_at'] );
t_resend_notice();
$orders = WWFW_Missed_Orders::collect( WWFW_Incidents::find( $inc['key'], (int) $inc['opened_at'] ) );
t_assert( isset( $orders['resent'][ $changed ] ) && ! in_array( $changed, $orders['skipped'], true ), 'order.updated: delivered again' );
sleep( 1 );
$order = wc_get_order( $changed );
$order->set_total( 25 );
$order->set_date_modified( time() ); // Posts storage does not move it when only the meta changes; the edit screen and status changes do.
$order->save();
$orders = WWFW_Missed_Orders::collect( WWFW_Incidents::find( $inc['key'], (int) $inc['opened_at'] ) );
t_assert( in_array( $changed, $orders['skipped'], true ) && ! isset( $orders['resent'][ $changed ] ), 'changed later while disabled: listed again' );
t_sent();
t_post_resend( $upd, $changed, $inc['key'], (int) $inc['opened_at'] );
t_resend_notice();
$sent = t_sent();
t_assert( 1 === count( $sent ) && false !== strpos( $sent[0][1], '"total":"25.00"' ), 'and sent with its current data' );

// Success on a failing webhook ends the streak.
t_receiver( 503 );
$heal  = t_make_webhook( 'Resend heal', 'order.created', 'switch-receiver.example.com' );
$three = t_make_orders( 3 );
foreach ( $three as $id ) {
	t_deliver( $heal, $id );
}
$streak = WWFW_Incidents::find_open( 'webhook_failing:' . $heal );
t_receiver( 200 );
t_post_resend( $heal, $three[0], $streak['key'], (int) $streak['opened_at'] );
t_resend_notice();
$streak = WWFW_Incidents::find( $streak['key'], (int) $streak['opened_at'] );
$orders = WWFW_Missed_Orders::collect( $streak );
t_assert( $streak['closed_at'] && 2 === count( $orders['failed'] ) && array( $three[0] ) === array_keys( $orders['resent'] ) && 0 === (int) wc_get_webhook( $heal )->get_failure_count(), 'a success on a failing webhook ends the streak; the order is marked in it' );

// The webhook's user may not read the order.
$webhook = wc_get_webhook( $heal );
$webhook->set_user_id( $customer );
$webhook->save();
t_sent();
t_post_resend( $heal, $three[1], $streak['key'], (int) $streak['opened_at'] );
t_assert( array() === t_sent() && false !== strpos( t_resend_notice(), 'WooCommerce could not read order #' . $three[1] ), 'an error instead of the order is not sent' );
t_assert( 0 === (int) wc_get_webhook( $heal )->get_failure_count() && false === WWFW_Resend::running(), 'and leaves the webhook alone' );
$webhook->set_user_id( t_login_admin() );
$webhook->save();

// A connector that reshapes the payload still works; an exception is caught and the user restored.
$reshape = static function ( $payload ) {
	return array(
		'code'    => 'A',
		'message' => 'own format',
	);
};
add_filter( 'woocommerce_webhook_payload', $reshape );
t_post_resend( $heal, $three[1], $streak['key'], (int) $streak['opened_at'] );
remove_filter( 'woocommerce_webhook_payload', $reshape );
t_assert( 0 === strpos( t_resend_notice(), 'success' ), 'a connector may reshape the payload' );
$break = static function () {
	throw new RuntimeException( 'test error' );
};
$me = get_current_user_id();
add_filter( 'woocommerce_webhook_payload', $break );
t_sent();
t_post_resend( $heal, $three[2], $streak['key'], (int) $streak['opened_at'] );
remove_filter( 'woocommerce_webhook_payload', $break );
t_assert( array() === t_sent() && get_current_user_id() === $me && false !== strpos( t_resend_notice(), 'because of an error on this site' ), 'an exception is caught, reported, and the user restored' );
t_assert( false === get_option( WWFW_Resend::LOCK . '.lock' ) && false === WWFW_Resend::running(), 'and the lock and the flag are freed' );

// One action per attempt, nothing scheduled, no bulk control.
$events = array();
$listen = static function ( ...$args ) use ( &$events ) {
	$events[] = $args;
};
add_action( 'wwfw_order_resent', $listen, 10, 4 );
t_post_resend( $heal, $three[2], $streak['key'], (int) $streak['opened_at'] );
remove_action( 'wwfw_order_resent', $listen );
t_assert( array( array( $heal, $three[2], 'delivered', '200' ) ) === $events, 'wwfw_order_resent fires once with the result' );
t_resend_notice();
$html = t_page( array( 'webhook' => $hook ) );
t_assert( false === strpos( $html, 'type="checkbox"' ) && false === stripos( $html, 'Send all' ), 'no bulk control' );

// More than ten orders are folded, more than fifty point to the CSV.
t_receiver( 503 );
$many = t_make_webhook( 'Resend many', 'order.created', 'switch-receiver.example.com' );
add_filter( 'woocommerce_max_webhook_delivery_failures', $big = static function () {
	return 500;
} );
foreach ( t_make_orders( 53 ) as $id ) {
	t_deliver( $many, $id );
}
remove_filter( 'woocommerce_max_webhook_delivery_failures', $big );
$html = t_page( array( 'webhook' => $many ) );
t_assert( 50 === substr_count( $html, '>Send again</a>' ) && false !== strpos( $html, 'Show 40 more orders' ) && false !== strpos( $html, 'The first 50 orders are shown' ), '10 visible, 40 folded, the rest in the CSV' );

// Stored data: no bodies, no customer data.
$stored = wp_json_encode( array( get_option( WWFW_Incidents::OPTION ), get_option( WWFW_Plugin::STATE_OPTION ), get_user_meta( $me, WWFW_Resend::RESULT_META, true ) ) );
t_assert( false === strpos( $stored, 'buyer@example.com' ) && false === strpos( $stored, 'billing' ) && false === strpos( $stored, '"total"' ), 'no body and no customer data is stored' );

// Leave something for the uninstall check.
WWFW_Resend::store_result( $heal, $three[0], array( 'kind' => 'delivered', 'code' => '200' ) );
WP_Upgrader::create_lock( WWFW_Resend::LOCK, 120 );
remove_filter( 'pre_http_request', $count_requests, 1 );
t_receiver( 200 );
