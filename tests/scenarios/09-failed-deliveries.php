<?php
/**
 * 0.4.0 US1 + US2: the list of missed orders includes failed deliveries.
 */

t_section( '0.4.0 failed deliveries in the list' );
t_enable_all_channels();
t_login_admin();
global $wpdb;
$table = WWFW_Delivery_Log::table();

// US1: 7 different orders with failed deliveries, then 4 orders while disabled.
$failed = t_make_orders( 7 );
$erp    = t_make_webhook( 'Eleven orders', 'order.created', 'switch-receiver.example.com' );
t_receiver( 503 );
foreach ( $failed as $n => $order_id ) {
	$webhook = t_deliver( $erp, $order_id );
	if ( 5 === $n ) {
		t_assert( 'active' === $webhook->get_status(), 'webhook still active after 6 failures' );
	}
}
t_assert( 'disabled' === $webhook->get_status(), 'WooCommerce disabled the webhook on the 7th failure' );
sleep( 1 );
$skipped  = t_make_orders( 4 );
$key      = 'webhook_disabled:' . $erp;
$incident = WWFW_Incidents::find_open( $key );
$orders   = WWFW_Missed_Orders::collect( $incident );
t_assert( array_keys( $orders['failed'] ) === $failed && $orders['skipped'] === $skipped, '7 failed + 4 while disabled are listed by reason' );
t_assert( WWFW_Missed_Orders::order_ids( $incident ) === array_merge( $failed, $skipped ), 'the list has all 11 orders (0.3.1: 4)' );
t_assert( '503' === $orders['failed'][ $failed[0] ][0] && abs( time() - $orders['failed'][ $failed[0] ][1] ) < 60, 'code and time of the last attempt known' );
t_assert( 1 === count( WWFW_Incidents::for_webhook( $erp ) ), 'streak and disable are one outage' );

$html = t_page( array( 'webhook' => $erp ) );
t_assert( false !== strpos( $html, '11 orders were not delivered' ) && false !== strpos( $html, 'Delivery failed (7):' ) && false !== strpos( $html, 'While the webhook was disabled (4):' ), 'webhook page shows 11 = 7 + 4' );
$linked = true;
foreach ( array_merge( $failed, $skipped ) as $order_id ) {
	$linked = $linked && false !== strpos( $html, '#' . $order_id . '</a>' );
}
t_assert( $linked, 'webhook page links every order' );
t_assert( false === strpos( $html, 'Other failed deliveries' ), 'orders of an outage are not repeated below it' );

$csv = t_csv( 'output_csv', $incident );
t_assert( 12 === count( $csv ) && array( 'reason', 'last_response', 'last_attempt_gmt' ) === array_slice( $csv[0], 9 ), 'CSV has a header with the new columns at the end and 11 rows' );
t_assert( array( 'delivery_failed', '503' ) === array_slice( $csv[1], 9, 2 ) && 1 === preg_match( '/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $csv[1][11] ), 'CSV row of a failed delivery' );
t_assert( array( 'webhook_disabled', '', '' ) === array_slice( $csv[11], 9 ), 'CSV row of an order created while disabled' );
t_assert( 'order_id,order_number,status,date_created_gmt,date_modified_gmt,total,currency,date_created_site,date_modified_site' === implode( ',', array_slice( $csv[0], 0, 9 ) ), 'existing CSV columns unchanged' );

foreach ( array( 'open', 'reminder', 'recovered' ) as $event ) {
	$alert = WWFW_Alert::for_incident( $incident, $event );
	t_assert( false !== strpos( $alert['text'], '11 (7 failed, 4 while disabled)' ), "{$event} alert counts 11 and the split" );
}

// Jobs queued before the disable run after it.
t_deliver( $erp, $skipped[0] );
$orders = WWFW_Missed_Orders::collect( WWFW_Incidents::find_open( $key ) );
t_assert( 8 === count( $orders['failed'] ) && 3 === count( $orders['skipped'] ), 'an order that failed after the disable is listed once' );
t_assert( 1 === count( WWFW_Incidents::for_webhook( $erp ) ), 'a failure of a disabled webhook opens no second outage' );

// Unfinished carts, trashed and unknown orders.
$draft = wc_create_order( array( 'status' => 'checkout-draft' ) );
t_assert( 'checkout-draft' === wc_get_order( $draft->get_id() )->get_status() && isset( wc_get_order_statuses()['wc-checkout-draft'] ), 'INFO precondition: checkout drafts are a registered order status' );
t_assert( ! in_array( $draft->get_id(), WWFW_Missed_Orders::order_ids( WWFW_Incidents::find_open( $key ) ), true ), 'a checkout draft is not listed' );
wc_get_order( $failed[6] )->delete( false );
t_assert( ! in_array( $failed[6], WWFW_Missed_Orders::order_ids( WWFW_Incidents::find_open( $key ) ), true ), 'a trashed order is not listed' );

// A later success removes an order.
t_receiver( 200 );
t_deliver( $erp, $failed[0] );
t_assert( ! in_array( $failed[0], WWFW_Missed_Orders::order_ids( WWFW_Incidents::find_open( $key ) ), true ), 'an order delivered later leaves the list' );
t_receiver( 503 );

// Pruning: history is gone, the list stays.
$expected = WWFW_Missed_Orders::collect( WWFW_Incidents::find_open( $key ) );
$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET created_at = DATE_SUB(created_at, INTERVAL 9 DAY) WHERE webhook_id = %d", $erp ) ); // phpcs:ignore
WWFW_Incidents::update( $key, $incident['opened_at'], array( 'failing_since' => $incident['failing_since'] - 9 * DAY_IN_SECONDS ) );
WWFW_Delivery_Log::prune();
t_assert( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE webhook_id = {$erp}" ), 'delivery history pruned' ); // phpcs:ignore
$after = WWFW_Missed_Orders::collect( WWFW_Incidents::find_open( $key ) );
t_assert( array_keys( $expected['failed'] ) === array_keys( $after['failed'] ) && 6 === count( $after['failed'] ), 'failed deliveries stay listed after pruning' );
WWFW_Delivery_Log::prune();
t_assert( array_keys( WWFW_Missed_Orders::collect( WWFW_Incidents::find_open( $key ) )['failed'] ) === array_keys( $after['failed'] ), 'and after the next pruning' );
$lost = WWFW_Incidents::find_open( $key )['lost'];
t_assert( array( 'string', 'integer' ) === array_map( 'gettype', reset( $lost ) ) && 2 === count( reset( $lost ) ), 'only order ID, code and time are kept' );
t_receiver( 200 );
t_deliver( $erp, $failed[1] );
t_assert( ! in_array( $failed[1], array_keys( WWFW_Missed_Orders::collect( WWFW_Incidents::find_open( $key ) )['failed'] ), true ), 'a kept order leaves the list when it is delivered later' );

// Two outages of one webhook do not mix.
WWFW_Monitor::reenable( $erp );
t_receiver( 503 );
$second = t_make_orders( 7 );
foreach ( $second as $order_id ) {
	t_deliver( $erp, $order_id );
}
$list = WWFW_Incidents::for_webhook( $erp );
t_assert( 2 === count( $list ) && array_keys( WWFW_Missed_Orders::collect( $list[0] )['failed'] ) === $second, 'second outage lists only its own failures' );
t_assert( array() === array_intersect( $second, array_keys( WWFW_Missed_Orders::collect( $list[1] )['failed'] ) ), 'first outage does not take failures of the second' );

// An outage recorded by 0.3.x has no start of the failures.
$old_orders = t_make_orders( 7 );
$old        = t_make_webhook( 'Recorded by 0.3.1', 'order.created', 'switch-receiver.example.com' );
foreach ( $old_orders as $order_id ) {
	t_deliver( $old, $order_id );
}
$stored = get_option( WWFW_Incidents::OPTION );
foreach ( $stored as $i => $row ) {
	if ( 'webhook_disabled:' . $old === $row['key'] ) {
		unset( $stored[ $i ]['failing_since'], $stored[ $i ]['first_row'], $stored[ $i ]['lost'], $stored[ $i ]['alerted_at'] );
	}
}
update_option( WWFW_Incidents::OPTION, $stored );
t_assert( array_keys( WWFW_Missed_Orders::collect( WWFW_Incidents::find_open( 'webhook_disabled:' . $old ) )['failed'] ) === $old_orders, 'an outage recorded before the update lists its failed deliveries' );
WWFW_Delivery_Log::prune();
t_assert( 7 === count( WWFW_Incidents::find_open( 'webhook_disabled:' . $old )['lost'] ), 'and keeps them' );

// US2: a streak that healed by itself.
t_section( '0.4.0 streaks that healed and single failures' );
$healed_orders = t_make_orders( 4 );
$ok_order      = t_make_order();
$healed        = t_make_webhook( 'Healed', 'order.created', 'switch-receiver.example.com' );
foreach ( $healed_orders as $order_id ) {
	t_deliver( $healed, $order_id );
}
$html = t_page( array( 'webhook' => $healed ) );
t_assert( false !== strpos( $html, 'Deliveries failing since' ) && false !== strpos( $html, 'wwfw-tone-warn' ) && false !== strpos( $html, '4 orders were not delivered' ), 'open streak shown on the webhook page' );
sleep( 1 );
t_receiver( 200 );
$webhook = t_deliver( $healed, $ok_order );
$list    = WWFW_Incidents::for_webhook( $healed );
t_assert( 'active' === $webhook->get_status() && 1 === count( $list ) && $list[0]['closed_at'] > 0, 'streak closed by the first success' );
t_assert( WWFW_Missed_Orders::order_ids( $list[0] ) === $healed_orders, 'healed streak lists its 4 orders (0.3.1: none)' );
$html = t_page( array( 'webhook' => $healed ) );
t_assert( false !== strpos( $html, 'Deliveries failed from' ) && false === strpos( $html, 'Other failed deliveries' ), 'healed streak shown on the webhook page' );
t_assert( 1 === preg_match( '/Deliveries failed from [^(<]+ to [^(<]+\([^)<]+\)</', $html ), 'a period names the time zone once' );
t_assert( 5 === count( t_csv( 'output_csv', $list[0] ) ), 'CSV of a healed streak' );
WWFW_Delivery_Log::prune();
t_assert( WWFW_Missed_Orders::order_ids( WWFW_Incidents::for_webhook( $healed )[0] ) === $healed_orders, 'the list does not change on pruning' );

// Single failures between successes.
$single = t_make_order();
t_receiver( 'http_request_failed' );
t_deliver( $healed, $single );
t_receiver( 200 );
t_deliver( $healed, $ok_order );
$html = t_page( array( 'webhook' => $healed ) );
t_assert( 1 === count( WWFW_Incidents::for_webhook( $healed ) ), 'a single failure is no outage' );
t_assert( false !== strpos( $html, 'Other failed deliveries' ) && false !== strpos( $html, '#' . $single . '</a>' ) && false !== strpos( $html, 'kept for 7 days' ), 'a single failure is listed under Other failed deliveries with its time limit' );
t_assert( false !== strpos( $html, 'incident=failed_deliveries%3A' . $healed ) || false !== strpos( $html, 'incident=failed_deliveries:' . $healed ), 'with its own CSV link' );
$csv = t_csv( 'output_other_csv', $healed );
t_assert( 2 === count( $csv ) && (string) $single === $csv[1][0] && array( 'delivery_failed', 'http_request_failed' ) === array_slice( $csv[1], 9, 2 ), 'CSV of other failed deliveries' );
t_deliver( $healed, $single );
t_assert( false === strpos( t_page( array( 'webhook' => $healed ) ), 'Other failed deliveries' ), 'the block disappears when the order is delivered' );

// Early alert off: the same orders are listed as other failed deliveries.
update_option( WWFW_Settings::OPTION, array_merge( get_option( WWFW_Settings::OPTION ), array( 'streak_alert' => 0 ) ) );
$off_orders = t_make_orders( 4 );
$off        = t_make_webhook( 'Alert off', 'order.created', 'switch-receiver.example.com' );
t_receiver( 503 );
foreach ( $off_orders as $order_id ) {
	t_deliver( $off, $order_id );
}
t_receiver( 200 );
t_deliver( $off, $ok_order );
t_assert( array() === WWFW_Incidents::for_webhook( $off ) && array_keys( WWFW_Missed_Orders::other_failed( $off, array() ) ) === $off_orders, 'with the early alert off, the orders are under Other failed deliveries' );
t_enable_all_channels();

// Topics without a list: nothing to show, no error.
$coupons = t_make_webhook( 'Coupons 09', 'coupon.updated', 'switch-receiver.example.com' );
t_assert( false === strpos( t_page( array( 'webhook' => $coupons ) ), 'Other failed deliveries' ), 'no list for topics without one' );

// Cap: open incidents are never dropped.
$stored = get_option( WWFW_Incidents::OPTION );
$many   = array();
for ( $i = 0; $i < 260; $i++ ) {
	$many[] = array_merge( $stored[0], array( 'key' => 'test:' . $i, 'type' => 'test', 'webhook_id' => 0, 'opened_at' => time(), 'closed_at' => time(), 'alert_pending' => '' ) );
}
update_option( WWFW_Incidents::OPTION, array_merge( $many, array( array_merge( $stored[0], array( 'key' => 'test:open', 'type' => 'test', 'webhook_id' => 0, 'closed_at' => 0, 'alert_pending' => '' ) ) ) ) );
WWFW_Incidents::open( array( 'key' => 'test:new', 'type' => 'test', 'alert_pending' => '' ) );
t_assert( 200 === count( WWFW_Incidents::all() ) && WWFW_Incidents::find_open( 'test:open' ) && WWFW_Incidents::find_open( 'test:new' ), 'a full history drops closed incidents only' );
update_option( WWFW_Incidents::OPTION, $stored );

// The upgrade adds the index to an existing table.
$wpdb->query( "ALTER TABLE {$table} DROP INDEX webhook_resource" ); // phpcs:ignore
WWFW_Plugin::update_state( array( 'db_version' => '1' ) );
WWFW_Delivery_Log::install();
t_assert( false !== strpos( wp_json_encode( $wpdb->get_results( "SHOW INDEX FROM {$table}" ) ), 'webhook_resource' ) && '2' === WWFW_Plugin::state( 'db_version' ), 'database upgrade adds the index' ); // phpcs:ignore
