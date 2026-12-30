<?php
/**
 * 0.7.0: missed products and customers. P01-P33 are the rows of specs/011-products-customers/spec.md.
 */

t_section( '0.7.0 products and customers' );
t_enable_all_channels();
$me = t_login_admin();
WWFW_Monitor::dispatch_alerts(); // Flush what earlier scenarios left.
t_reset_capture();
global $wpdb;
$table = WWFW_Delivery_Log::table();
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
WP_Upgrader::release_lock( WWFW_Resend::LOCK ); // Scenario 11 leaves it and a result for the uninstall check.
WWFW_Resend::take_result();
if ( PHP_VERSION_ID < 80000 ) {
	// The WebAssembly build of PHP 7.4 crashes in libxml_clear_errors() while WooCommerce styles an email; this scenario needs none.
	foreach ( WC()->mailer()->get_emails() as $email ) {
		add_filter( 'woocommerce_email_enabled_' . $email->id, '__return_false' );
	}
}

/**
 * Requests sent since the last call that carry an event. WooCommerce also pings the address with the webhook ID on a save
 * until the first success (9.0 also right after it); a ping has no topic header.
 */
function t_sent_events() {
	return array_values(
		array_filter(
			t_sent(),
			static function ( $request ) {
				return isset( $request[2]['X-WC-Webhook-Topic'] );
			}
		)
	);
}

/**
 * New product; returns its ID.
 */
function t_make_product( $name, array $props = array(), $class = 'WC_Product_Simple' ) {
	$product = new $class();
	$product->set_props( array_merge( array( 'name' => $name, 'regular_price' => '10' ), $props ) );
	return $product->save();
}

/**
 * New customer with personal data that must never show up; returns the ID.
 */
function t_make_customer( $login ) {
	$customer = new WC_Customer();
	$customer->set_username( $login );
	$customer->set_password( 'secret-Pass-1' );
	$customer->set_email( $login . '@private.example' );
	$customer->set_first_name( 'Zeldamina' );
	$customer->set_last_name( 'Quxworthy' );
	$customer->set_billing_address_1( 'Hidden Lane 77' );
	$customer->set_billing_phone( '+380441112233' );
	return $customer->save();
}

/**
 * Whether a text has personal data of t_make_customer().
 */
function t_personal( $text ) {
	return 1 === preg_match( '/private\.example|Zeldamina|Quxworthy|Hidden Lane|380441112233/', $text );
}

/**
 * Deliver each item once to a new webhook that fails. Returns the webhook ID.
 */
function t_failed_items( $name, $topic, array $ids ) {
	$hook = t_make_webhook( $name, $topic, 'switch-receiver.example.com' );
	t_receiver( 503 );
	foreach ( $ids as $id ) {
		t_deliver( $hook, $id );
	}
	return $hook;
}

/**
 * Items of an incident, fresh.
 */
function t_items( array $incident ) {
	return WWFW_Missed_Orders::collect( WWFW_Incidents::find( $incident['key'], (int) $incident['opened_at'] ) );
}

/**
 * Send one item of an incident again. Returns the notice.
 */
function t_send_item( $hook, $id, array $incident, $resource, array $with = array() ) {
	t_post_resend( $hook, $id, $incident['key'], (int) $incident['opened_at'], array_merge( array( 'resource' => $resource ), $with ) );
	return t_resend_notice();
}

/**
 * The confirmation page of an item.
 */
function t_confirm( $hook, $id, array $incident ) {
	return t_page(
		array(
			'webhook'  => $hook,
			'resend'   => $id,
			'incident' => $incident['key'],
			'opened'   => (int) $incident['opened_at'],
		)
	);
}

/**
 * Text of a page without tags.
 */
function t_plain( $html ) {
	return html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES, 'UTF-8' );
}

/**
 * Write a row into the delivery log.
 */
function t_log_row( $hook, $topic, $id, $success ) {
	$GLOBALS['wpdb']->insert(
		WWFW_Delivery_Log::table(),
		array(
			'webhook_id'  => $hook,
			'topic'       => $topic,
			'resource_id' => $id,
			'status_code' => $success ? '200' : '503',
			'success'     => $success ? 1 : 0,
			'created_at'  => gmdate( 'Y-m-d H:i:s' ),
		)
	);
}

/**
 * Set the dates of a product directly.
 */
function t_date_product( $id, $field, $time ) {
	$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( $field => wp_date( 'Y-m-d H:i:s', $time ), $field . '_gmt' => gmdate( 'Y-m-d H:i:s', $time ) ), array( 'ID' => $id ) );
	clean_post_cache( $id );
}

// P01: the acceptance check of the feature.
$mugs = array( t_make_product( 'Mug', array( 'sku' => 'MUG-1' ) ), t_make_product( 'Plate' ), t_make_product( 'Spoon' ) );
$feed = t_failed_items( 'Product feed', 'product.updated', $mugs );
WWFW_Monitor::dispatch_alerts();
$failing = WWFW_Incidents::find_open( 'webhook_failing:' . $feed );
$items   = t_items( $failing );
t_assert( array_keys( $items['failed'] ) === $mugs && array() === $items['skipped'], 'P01 three failed product.updated deliveries list three products' );
$html = t_page( array( 'webhook' => $feed ) );
t_assert( false !== strpos( $html, 'Outages and missed products' ) && false !== strpos( $html, '3 products were not delivered to this webhook:' ) && 3 === substr_count( $html, '>Send again</a>' ), 'P01 the page lists them with "Send again"' );
t_assert( false !== strpos( $html, '>Mug (#' . $mugs[0] . ')</a>' ) && false !== strpos( $html, 'post=' . $mugs[0] . '&' ) && false === stripos( t_plain( $html ), 'order' ), 'P01 each has its name, number and link; no word about orders', substr( t_plain( $html ), max( 0, (int) stripos( t_plain( $html ), 'order' ) - 200 ), 400 ) );
$csv = t_csv( 'output_csv', $failing, 13 );
t_assert( 4 === count( $csv ) && 'product_id,parent_id,type,sku,name,status,date_created_gmt,date_modified_gmt,date_created_site,date_modified_site,reason,last_response,last_attempt_gmt' === implode( ',', $csv[0] ), 'P01 the CSV has a header and three rows' );
t_assert( array( (string) $mugs[0], '0', 'simple', 'MUG-1', 'Mug', 'publish' ) === array_slice( $csv[1], 0, 6 ) && array( 'delivery_failed', '503' ) === array_slice( $csv[1], 10, 2 ), 'P01 a CSV row describes the product and the failure' );
$mail = isset( $GLOBALS['wwfw_t']['mails'][0] ) ? $GLOBALS['wwfw_t']['mails'][0] : array( 'message' => '' );
t_assert( 1 === preg_match( '/Products not delivered so far\W{0,12}3\b/', t_plain( str_replace( '>', '> ', $mail['message'] ) ) ), 'P01 the email says 3' );
$chats = 0;
foreach ( $GLOBALS['wwfw_t']['http'] as $request ) {
	$body   = is_array( $request['body'] ) ? implode( ' ', array_filter( $request['body'], 'is_string' ) ) : str_replace( '\n', ' ', $request['body'] );
	$chats += preg_match( '/Products not delivered so far\W{0,12}(b\W{0,3})?3\b/', t_plain( $body ) );
}
t_assert( 2 === $chats, 'P01 Telegram and Slack say 3', $GLOBALS['wwfw_t']['http'] );
t_assert( false !== strpos( WWFW_Alert::for_incident( $failing, 'recovered' )['text'], 'lists the affected products' ), 'P01 the notice after the failures points to the list of products', WWFW_Alert::for_incident( $failing, 'recovered' )['text'] );

// P02: variation of a new product.
$attribute = new WC_Product_Attribute();
$attribute->set_name( 'Size' );
$attribute->set_options( array( 'S', 'M' ) );
$attribute->set_variation( true );
$shirt     = t_make_product( 'Shirt', array( 'attributes' => array( $attribute ) ), 'WC_Product_Variable' );
$variation = t_make_product( '', array( 'parent_id' => $shirt, 'attributes' => array( 'size' => 'S' ), 'sku' => 'SHIRT-S' ), 'WC_Product_Variation' );
$created   = t_failed_items( 'New products', 'product.created', array( $variation, $mugs[1], $mugs[2] ) );
$new       = WWFW_Incidents::find_open( 'webhook_failing:' . $created );
$html      = t_page( array( 'webhook' => $created ) );
t_assert( 1 === preg_match( '#post=' . $shirt . '&[^>]*>Shirt - S \(\#' . $variation . '\)</a>#', $html ), 'P02 a variation is named with its product and links to the product page' );
$csv = t_csv( 'output_csv', $new, 13 );
t_assert( array( (string) $variation, (string) $shirt, 'variation', 'SHIRT-S' ) === array_slice( $csv[1], 0, 4 ), 'P02 the CSV has the number of the parent' );

// P03: customers by number only.
$people = array( t_make_customer( 'p03-a' ), t_make_customer( 'p03-b' ), t_make_customer( 'p03-c' ) );
foreach ( array( 'customer.created', 'customer.updated' ) as $topic ) {
	$crm  = t_failed_items( 'CRM ' . $topic, $topic, $people );
	$case = WWFW_Incidents::find_open( 'webhook_failing:' . $crm );
	$html = t_page( array( 'webhook' => $crm ) );
	t_assert( false !== strpos( $html, '3 customers were not delivered to this webhook:' ) && 1 === preg_match( '#user_id=' . $people[0] . '[^>]*>\#' . $people[0] . '</a>#', $html ) && false !== strpos( $html, 'HTTP 503' ), "P03 {$topic}: number, link, answer" );
	$csv = t_csv( 'output_csv', $case, 9 );
	t_assert( 4 === count( $csv ) && 'customer_id,date_created_gmt,date_modified_gmt,date_created_site,date_modified_site,reason,last_response,last_attempt_gmt,edit_link' === implode( ',', $csv[0] ) && false !== strpos( $csv[1][8], 'user_id=' . $people[0] ), "P03 {$topic}: CSV with number, dates, reason and link" );
	t_assert( ! t_personal( $html . wp_json_encode( $csv ) . WWFW_Alert::for_incident( $case, 'open' )['text'] ), "P03 {$topic}: no name, email or address on the page, in the CSV and in the alert" );
}

// P28 and P04: confirmation, then one delivery.
$cases = array(
	array( $feed, $mugs[0], $failing, 'product', 'Send product Mug (#' . $mugs[0] . ') again?', 'Look for the product there first' ),
	array( $created, $variation, $new, 'product', 'Send product Shirt - S (#' . $variation . ') again?', 'Look for the product there first' ),
	array( $crm, $people[0], $case, 'customer', 'Send customer #' . $people[0] . ' again?', 'Look for the customer there first' ),
);
t_sent();
foreach ( $cases as $n => $row ) {
	list( $hook, $id, $inc, $resource, $title, $warning ) = $row;
	$html = t_confirm( $hook, $id, $inc );
	$text = t_plain( $html );
	t_assert( false !== strpos( $text, $title ) && false !== strpos( $text, 'A duplicate is possible.' ) && false !== strpos( $text, $warning ) && false !== strpos( $html, 'name="resource" value="' . $resource . '"' ), "P28 confirmation {$n} names the item and warns about a duplicate" );
	t_assert( ( 'customer' === $resource ) === ( false !== strpos( $text, 'with name, email and addresses' ) ) && ! t_personal( $html ), "P28 confirmation {$n}: personal data is announced for customers only, and not shown" );
}
$crm_new  = t_failed_items( 'CRM new', 'customer.created', array( $people[1] ) );
$other_of = static function ( $hook ) {
	return array(
		'key'       => WWFW_Missed_Orders::OTHER_PREFIX . $hook,
		'opened_at' => 0,
	);
};
t_assert( false !== strpos( t_plain( t_confirm( $crm_new, $people[1], $other_of( $crm_new ) ) ), 'A duplicate is possible.' ), 'P28 customer.created: the same warning' );
t_sent();
t_assert( 'die: 405' === t_post_resend( $feed, $mugs[0], $failing['key'], (int) $failing['opened_at'], array( 'resource' => 'product', 'method' => 'GET' ) ), 'P28 no form, no delivery' );
t_assert( 0 === strpos( t_post_resend( $feed, $mugs[0], $failing['key'], (int) $failing['opened_at'], array( 'resource' => 'product', 'nonce' => wp_create_nonce( 'wwfw_resend_' . $feed . '_' . $mugs[0] ) ) ), 'die:' ), 'P28 the key of an order form does not fit a product' );
t_assert( array() === t_sent(), 'P28 nothing was sent' );

// P05: the receiver is still down.
$count  = (int) wc_get_webhook( $feed )->get_failure_count();
$notice = t_send_item( $feed, $mugs[0], $failing, 'product' );
$sent   = t_sent_events();
t_assert( 0 === strpos( $notice, 'error: Product Mug (#' . $mugs[0] . ') was not delivered: HTTP 503' ) && 1 === count( $sent ), 'P05 the error is shown after one attempt', array( $notice, $sent ) );
t_assert( 3 === count( t_items( $failing )['failed'] ) && 'active' === wc_get_webhook( $feed )->get_status() && $count === (int) wc_get_webhook( $feed )->get_failure_count(), 'P05 the product stays listed, status and failure counter are the same' );
t_assert( false !== strpos( t_plain( t_confirm( $feed, $mugs[1], $failing ) ), 'The last product sent by hand through this webhook was not delivered' ), 'P05 the next confirmation warns about it' );

t_receiver( 200 );
$mug = wc_get_product( $mugs[0] );
$mug->set_regular_price( '99' );
$mug->save();
$events = array();
$listen = static function ( ...$args ) use ( &$events ) {
	$events[] = $args;
};
add_action( 'wwfw_product_resent', $listen, 10, 4 );
t_sent();
$notice = t_send_item( $feed, $mugs[0], $failing, 'product' );
$sent   = t_sent_events();
remove_action( 'wwfw_product_resent', $listen );
t_assert( 1 === count( $sent ) && 'product.updated' === $sent[0][2]['X-WC-Webhook-Topic'] && false !== strpos( $sent[0][1], '"id":' . $mugs[0] . ',' ) && false !== strpos( $sent[0][1], '"regular_price":"99"' ), 'P04 one delivery of this product with its data of now' );
t_assert( 'success: Product Mug (#' . $mugs[0] . ') was delivered again. The receiver answered: HTTP 200 OK.' === $notice && array( array( $feed, $mugs[0], 'delivered', '200' ) ) === $events, 'P04 the result is shown and announced once', array( $notice, $events ) );
$items = t_items( $failing );
t_assert( array( $mugs[1], $mugs[2] ) === array_keys( $items['failed'] ) && array( $mugs[0] ) === array_keys( $items['resent'] ), 'P04 only this product moves to "Delivered again"' );
t_assert( 1 === preg_match( '#Delivered again \(1\):.*Mug \(\#' . $mugs[0] . '\)#s', t_page( array( 'webhook' => $feed ) ) ), 'P04 the page shows it there' );
t_sent();
$notice = t_send_item( $crm, $people[0], $case, 'customer' );
$sent   = t_sent_events();
t_assert( 1 === count( $sent ) && false !== strpos( $sent[0][1], '"id":' . $people[0] . ',' ) && 'success: Customer #' . $people[0] . ' was delivered again. The receiver answered: HTTP 200 OK.' === $notice, 'P04 a customer is delivered once and named by number', array( $notice, count( $sent ) ) );
t_assert( array( $people[0] ) === array_keys( t_items( $case )['resent'] ) && 2 === count( t_items( $case )['failed'] ), 'P04 the other customers stay' );

// P06: twice, and while another one is running.
t_sent();
$notice = t_send_item( $feed, $mugs[0], $failing, 'product' );
t_assert( array() === t_sent() && 'warning: Nothing was sent. Product Mug (#' . $mugs[0] . ') has already been delivered again.' === $notice, 'P06 the same form again sends nothing', $notice );
WP_Upgrader::create_lock( WWFW_Resend::LOCK, WWFW_Resend::LOCK_SECONDS );
$notice = t_send_item( $feed, $mugs[1], $failing, 'product' );
WP_Upgrader::release_lock( WWFW_Resend::LOCK );
t_assert( array() === t_sent() && false !== strpos( $notice, 'Another manual delivery is running right now' ), 'P06 nothing is sent while another delivery runs' );

// P29: delivered by itself while the form was open.
t_deliver( $feed, $mugs[1] );
t_sent();
$notice = t_send_item( $feed, $mugs[1], $failing, 'product' );
t_assert( array() === t_sent() && false !== strpos( $notice, 'Product Plate (#' . $mugs[1] . ') is not in this list any more. It may have been delivered meanwhile' ), 'P29 a product delivered meanwhile is not sent again' );

// P12: other numbers.
$foreign = array( t_make_order(), wp_insert_post( array( 'post_title' => 'A page', 'post_type' => 'page', 'post_status' => 'publish' ) ), t_make_product( 'Stranger' ), 0 );
t_sent();
foreach ( $foreign as $id ) {
	$notice = t_send_item( $feed, $id, $failing, 'product' );
	t_assert( array() === t_sent() && false !== strpos( $notice, 'not in this list any more' ), "P12 number {$id} is not in the list and not sent" );
}

// P08: a disabled webhook and what happens meanwhile.
update_option( 'woocommerce_manage_stock', 'yes' );
$quiet  = t_make_product( 'Untouched' );
$early  = t_make_product( 'Changed before' );
$sold   = t_make_product( 'Sold', array( 'manage_stock' => true, 'stock_quantity' => 10 ) );
$priced = t_make_product( 'New price' );
$late   = t_make_product( 'Changed after' );
$calm   = t_make_customer( 'p08-calm' );
$moved  = t_make_customer( 'p08-moved' );
sleep( 1 );
$down = array();
foreach ( array( 'product.created', 'product.updated', 'customer.created', 'customer.updated' ) as $topic ) {
	$down[ $topic ] = t_make_webhook( 'Down ' . $topic, $topic, 'switch-receiver.example.com' );
	t_receiver( 503 );
	t_fail_until_disabled( $down[ $topic ], 0 === strpos( $topic, 'product' ) ? $mugs[2] : $people[2] );
}
sleep( 2 );
$order = wc_create_order();
$order->add_product( wc_get_product( $sold ), 1 );
$order->calculate_totals();
$order->payment_complete();
$x = wc_get_product( $priced );
$x->set_regular_price( '12' );
$x->save();
$x = wc_get_product( $variation );
$x->set_regular_price( '13' );
$x->save();
$fresh  = t_make_product( 'Fresh' );
$x      = new WC_Customer( $moved );
$x->set_billing_city( 'Lviv' );
$x->save();
$joined = t_make_customer( 'p08-joined' );
$window = array();
foreach ( $down as $topic => $hook ) {
	$window[ $topic ] = WWFW_Incidents::find_open( 'webhook_disabled:' . $hook );
}
$skipped = static function ( $topic ) use ( $window ) {
	return t_items( $window[ $topic ] )['skipped'];
};
$list = $skipped( 'product.updated' );
sort( $list );
$want = array( $sold, $priced, $variation, $fresh );
sort( $want );
t_assert( $want === $list, 'P08 product.updated: sale, price, variation and new product are listed, untouched ones are not' );
t_assert( array( $fresh ) === $skipped( 'product.created' ), 'P08 product.created: only the new product' );
$list = $skipped( 'customer.updated' );
sort( $list );
t_assert( array( $moved, $joined ) === $list, 'P08 customer.updated: the changed and the new customer' );
t_assert( array( $joined ) === $skipped( 'customer.created' ), 'P08 customer.created: only the new customer' );
$html = t_page( array( 'webhook' => $down['product.updated'] ) );
t_assert( false !== strpos( $html, '5 products were not delivered' ) && false !== strpos( $html, 'Delivery failed (1):' ) && false !== strpos( $html, 'While the webhook was disabled (4):' ) && false !== strpos( $html, 'Changed ' ), 'P08 the page counts both reasons' );
t_assert( false !== strpos( WWFW_Alert::for_incident( $window['product.updated'], 'reminder' )['text'], '5 (1 failed, 4 while disabled)' ), 'P08 so does the alert' );
$csv = t_csv( 'output_csv', $window['product.updated'], 13 );
t_assert( 6 === count( $csv ) && array( 'webhook_disabled', '', '' ) === array_slice( $csv[5], 10 ), 'P08 so does the CSV' );
$html = t_page( array( 'webhook' => $down['customer.updated'] ) );
t_assert( false !== strpos( $html, '3 customers were not delivered' ) && ! t_personal( $html ), 'P08 customers are counted and shown by number' );
$before = did_action( 'woocommerce_update_product' );
WC_Post_Data::do_deferred_product_sync(); // WooCommerce does this at the end of the request: the price range of the parent.
t_assert( did_action( 'woocommerce_update_product' ) > $before && in_array( $shirt, $skipped( 'product.updated' ), true ), 'P08 the parent WooCommerce updates after a variation is listed too' );

// The edges of the window, and P09: any time zone.
$t0 = time() - 5 * HOUR_IN_SECONDS;
$t1 = $t0 + HOUR_IN_SECONDS;
foreach ( array( 'UTC', 'Pacific/Auckland', 'America/St_Johns' ) as $zone ) {
	update_option( 'timezone_string', $zone );
	foreach ( array( 'post_modified' => 'product.updated', 'post_date' => 'product.created' ) as $field => $topic ) {
		$found = array();
		foreach ( array( $t0 - 1, $t0, $t1, $t1 + 1 ) as $n => $time ) {
			t_date_product( $quiet, $field, $time );
			if ( in_array( $quiet, WWFW_Items::changed( $topic, $t0, $t1, 1000 ), true ) ) {
				$found[] = $n;
			}
		}
		t_assert( array( 1, 2 ) === $found, "P09 {$zone}, {$topic}: both edges are inside, a second further is not" );
	}
	$found = array();
	foreach ( array( $t0 - 1, $t0, $t1, $t1 + 1 ) as $n => $time ) {
		update_user_meta( $calm, 'last_update', $time );
		$wpdb->update( $wpdb->users, array( 'user_registered' => gmdate( 'Y-m-d H:i:s', $time ) ), array( 'ID' => $calm ) );
		clean_user_cache( $calm );
		$found[] = (int) in_array( $calm, WWFW_Items::changed( 'customer.updated', $t0, $t1, 1000 ), true ) . (int) in_array( $calm, WWFW_Items::changed( 'customer.created', $t0, $t1, 1000 ), true );
	}
	t_assert( array( '00', '11', '11', '00' ) === $found, "P09 {$zone}, customers: the same" );
	$row = WWFW_Items::csv_values( 'product', $quiet )[0];
	t_assert( gmdate( 'Y-m-d H:i:s', $t1 + 1 ) === $row[7] && wp_date( 'Y-m-d H:i:s', $t1 + 1 ) === $row[9], "P09 {$zone}: the CSV has GMT and site time" );
}
$real = strtotime( get_post( $priced )->post_modified_gmt . ' UTC' );
$born = strtotime( get_post( $priced )->post_date_gmt . ' UTC' );
foreach ( array( 'America/St_Johns', 'Europe/Athens' ) as $zone ) { // PHP 7.4 does not know Europe/Kyiv.
	update_option( 'timezone_string', $zone );
	$item = WWFW_Items::get( 'product', $priced );
	t_assert( get_option( 'timezone_string' ) === $zone && $real === $item['modified'] && $born === $item['created'], "P09 the store moved to {$zone}: the times of older products stay right" );
}

// P31: drafts without a GMT date.
$draft = wp_insert_post( array( 'post_type' => 'product', 'post_title' => 'Admin draft', 'post_status' => 'draft' ) );
t_assert( '0000-00-00 00:00:00' === get_post( $draft )->post_date_gmt, 'INFO precondition: WordPress stores no GMT date for a draft' );
$now = time();
t_assert( in_array( $draft, WWFW_Items::changed( 'product.created', $now - 60, $now + 5, 1000 ), true ) && ! in_array( $draft, WWFW_Items::changed( 'product.created', $now - 7200, $now - 3600, 1000 ), true ), 'P31 a draft without a GMT date is found by its local date' );
t_assert( abs( WWFW_Items::get( 'product', $draft )['created'] - $now ) < 10, 'P31 and its time is right' );
$wpdb->update( $wpdb->posts, array( 'post_date' => wp_date( 'Y-m-d H:i:s', $now - DAY_IN_SECONDS ) ), array( 'ID' => $draft ) );
clean_post_cache( $draft );
t_assert( ! in_array( $draft, WWFW_Items::changed( 'product.created', $now - 60, $now + 5, 1000 ), true ), 'P31 a draft from yesterday is not a new product of today' );
wp_update_post( array( 'ID' => $draft, 'post_status' => 'publish' ) );
t_assert( in_array( $draft, WWFW_Items::changed( 'product.created', $now - 60, time() + 5, 1000 ), true ), 'P31 published during the outage: listed, as WooCommerce fires product.created then' );

// P24: other dates of new products.
$states = array(
	'draft'     => t_make_product( 'New draft', array( 'status' => 'draft' ) ),
	'scheduled' => t_make_product( 'Later', array( 'status' => 'future', 'date_created' => time() + DAY_IN_SECONDS ) ),
	'backdated' => t_make_product( 'Older', array( 'date_created' => time() - 30 * DAY_IN_SECONDS ) ),
);
$list = $skipped( 'product.created' );
t_assert( in_array( $states['draft'], $list, true ) && ! in_array( $states['scheduled'], $list, true ) && ! in_array( $states['backdated'], $list, true ), 'P24 a new draft is listed; scheduled and backdated products cannot be found' );
t_assert( false !== strpos( t_page( array( 'webhook' => $down['product.created'] ) ), 'a new product scheduled for later or backdated is not in this list' ), 'P24 the page says so' );

// P33: changes past WooCommerce.
$wpdb->update( $wpdb->postmeta, array( 'meta_value' => '55' ), array( 'post_id' => $late, 'meta_key' => '_price' ) ); // phpcs:ignore
wp_cache_flush();
t_assert( ! in_array( $late, $skipped( 'product.updated' ), true ) && false !== strpos( t_page( array( 'webhook' => $down['product.updated'] ) ), 'Changes written straight to the database, without WooCommerce, are not in this list' ), 'P33 a direct change in the database is not listed, and the page says so' );
t_assert( false !== strpos( t_page( array( 'webhook' => $down['customer.updated'] ) ), 'A changed role and changes written straight to the database are not in this list' ), 'P33 the same for customers' );
$readme = file_get_contents( WWFW_T_PLUGIN_DIR . 'readme.txt' );
t_assert( false !== strpos( $readme, 'straight to the database' ), 'P33 so does the readme' );

// P07: changed after the re-send while still disabled.
t_receiver( 200 );
sleep( 1 );
t_send_item( $down['product.updated'], $priced, $window['product.updated'], 'product' );
t_send_item( $down['product.created'], $fresh, $window['product.created'], 'product' );
t_send_item( $down['customer.updated'], $moved, $window['customer.updated'], 'customer' );
t_assert( ! in_array( $priced, $skipped( 'product.updated' ), true ) && ! in_array( $fresh, $skipped( 'product.created' ), true ) && ! in_array( $moved, $skipped( 'customer.updated' ), true ) && 'disabled' === wc_get_webhook( $down['product.updated'] )->get_status(), 'P07 delivered again: not listed, the webhook stays disabled' );
sleep( 2 );
foreach ( array( $priced, $fresh ) as $id ) {
	$x = wc_get_product( $id );
	$x->set_regular_price( '77' );
	$x->save();
}
$x = new WC_Customer( $moved );
$x->set_billing_city( 'Odesa' );
$x->save();
t_assert( in_array( $priced, $skipped( 'product.updated' ), true ) && in_array( $moved, $skipped( 'customer.updated' ), true ), 'P07 updated: a later change lists them again' );
t_assert( ! in_array( $fresh, $skipped( 'product.created' ), true ), 'P07 created: one delivery is enough' );

// P26: changed while disabled and again after the webhook is enabled.
WWFW_Monitor::reenable( $down['product.updated'] );
sleep( 1 );
$x = wc_get_product( $sold );
$x->set_regular_price( '31' );
$x->save();
t_receiver( 200 );
t_deliver( $down['product.updated'], $sold );
$x = wc_get_product( $priced );
$x->set_regular_price( '32' );
$x->save();
t_receiver( 503 );
t_deliver( $down['product.updated'], $priced );
$items = t_items( $window['product.updated'] );
$other = WWFW_Missed_Orders::other_failed( $down['product.updated'], WWFW_Missed_Orders::listed( $down['product.updated'] ) );
t_assert( ! in_array( $sold, $items['skipped'], true ) && ! isset( $other[ $sold ] ), 'P26 changed again and delivered: not listed' );
t_assert( isset( $other[ $priced ] ), 'P26 changed again and failed: listed as a failed delivery' );
sleep( 1 );
$x = wc_get_product( $late );
$x->set_regular_price( '33' );
$x->save();
t_assert( ! in_array( $late, t_items( $window['product.updated'] )['skipped'], true ), 'P08 changed after the outage: not listed' );

// P27: several failures of one product, then a normal success.
sleep( 1 ); // The opening second belongs to the outage; keep the product changed above out of it.
$one  = t_make_product( 'One' );
$many = t_make_webhook( 'Many failures', 'product.updated', 'switch-receiver.example.com' );
t_receiver( 503 );
t_fail_until_disabled( $many, $one );
sleep( 1 );
$x = wc_get_product( $one );
$x->set_regular_price( '5' );
$x->save();
$inc = WWFW_Incidents::find_open( 'webhook_disabled:' . $many );
t_assert( array( $one ) === WWFW_Missed_Orders::order_ids( $inc ) && false !== strpos( WWFW_Alert::for_incident( $inc, 'open' )['text'], 'Products not delivered so far: 1' ), 'P27 one row and "1" in the alert', array( $one, WWFW_Missed_Orders::order_ids( $inc ), WWFW_Alert::for_incident( $inc, 'open' )['text'] ) );
WWFW_Monitor::reenable( $many );
sleep( 1 );
$x->set_regular_price( '6' );
$x->save();
t_receiver( 200 );
t_deliver( $many, $one );
$inc = WWFW_Incidents::find( $inc['key'], (int) $inc['opened_at'] );
t_assert( array() === WWFW_Missed_Orders::order_ids( $inc ) && 1 === count( t_csv( 'output_csv', $inc, 13 ) ) && false !== strpos( t_page( array( 'webhook' => $many ) ), 'No products were affected.' ), 'P27 after a success it is gone from list, count and CSV', array( t_items( $inc ), t_csv( 'output_csv', $inc, 13 ) ) );

// P10 and P11: the topic changes, the numbers are the same.
$orders = t_make_orders( 3 );
$switch = t_failed_items( 'Switch', 'order.updated', $orders );
$old    = WWFW_Incidents::find_open( 'webhook_failing:' . $switch );
$hook   = wc_get_webhook( $switch );
$hook->set_topic( 'product.updated' );
$hook->save();
$same = array( t_make_product( 'Same number A' ), t_make_product( 'Same number B' ) );
t_log_row( $switch, 'product.updated', $same[0], false );
t_log_row( $switch, 'order.updated', $same[0], true );
t_log_row( $switch, 'order.updated', $same[1], false );
$other = WWFW_Missed_Orders::other_failed( $switch, WWFW_Missed_Orders::listed( $switch ) );
t_assert( array( $same[0] ) === array_keys( $other ), 'P10 a success of order N does not hide product N, a failure of order N does not list product N' );
$html = t_page( array( 'webhook' => $switch ) );
t_assert( false !== strpos( $html, '3 orders were not delivered' ) && false !== strpos( $html, 'not an order topic any more' ) && 1 === substr_count( $html, '>Send again</a>' ) && false !== strpos( $html, 'last delivery of 1 product failed' ), 'P10 the old outage keeps its orders without a button and says why' );
t_receiver( 200 );
t_sent();
t_post_resend( $switch, $orders[0], $old['key'], (int) $old['opened_at'] );
t_assert( array() === t_sent() && false !== strpos( t_resend_notice(), 'The topic of this webhook is not an order topic any more.' ), 'P11 an order form opened before the change sends nothing' );
t_assert( false !== strpos( t_send_item( $switch, $same[0], $old, 'product' ), 'not a product topic any more' ) && array() === t_sent(), 'P11 a product cannot be sent from an outage of orders' );
t_assert( false !== strpos( t_plain( t_confirm( $switch, $orders[0], $old ) ), 'not an order topic any more' ), 'P11 the confirmation says so' );

// P13: gone.
$gone = array( t_make_product( 'Trashed' ), t_make_product( 'Deleted' ), t_make_product( 'Stays' ) );
$hook = t_failed_items( 'Gone', 'product.updated', $gone );
$inc  = WWFW_Incidents::find_open( 'webhook_failing:' . $hook );
wp_trash_post( $gone[0] );
wc_get_product( $gone[1] )->delete( true );
t_assert( array( $gone[2] ) === WWFW_Missed_Orders::order_ids( $inc ) && 2 === count( t_csv( 'output_csv', $inc, 13 ) ) && false !== strpos( t_page( array( 'webhook' => $hook ) ), '1 product was not delivered' ), 'P13 a trashed and a deleted product leave list, count and CSV' );
$left  = array( t_make_customer( 'p13-a' ), t_make_customer( 'p13-b' ), t_make_customer( 'p13-c' ) );
$hook  = t_failed_items( 'Gone people', 'customer.updated', $left );
$inc   = WWFW_Incidents::find_open( 'webhook_failing:' . $hook );
wp_delete_user( $left[0] );
t_assert( array( $left[1], $left[2] ) === WWFW_Missed_Orders::order_ids( $inc ), 'P13 a deleted user leaves the list' );
t_receiver( 200 );
t_sent();
t_assert( false !== strpos( t_send_item( $hook, $left[0], $inc, 'customer' ), 'Customer #' . $left[0] . ' is not in this list any more' ) && array() === t_sent(), 'P13 and cannot be sent' );

// P14: another plugin passes the product itself.
$object = t_make_product( 'Object' );
$hook   = t_make_webhook( 'Object', 'product.updated', 'switch-receiver.example.com' );
t_receiver( 503 );
t_deliver( $hook, wc_get_product( $object ) );
t_assert( array( $object ) === array_keys( WWFW_Missed_Orders::other_failed( $hook, array() ) ), 'P14 a product passed as an object is logged and listed by its number' );

// P15: the user of the webhook may not read customers.
$hook = t_failed_items( 'No rights', 'customer.updated', array( $people[1] ) );
$w    = wc_get_webhook( $hook );
$w->set_user_id( $people[2] );
$w->save();
t_receiver( 200 );
t_sent();
t_assert( false !== strpos( t_send_item( $hook, $people[1], $other_of( $hook ), 'customer' ), 'WooCommerce could not read customer #' . $people[1] ) && array() === t_sent(), 'P15 an error instead of the customer is not sent' );
t_assert( array( $people[1] ) === array_keys( WWFW_Missed_Orders::other_failed( $hook, array() ) ) && array() === WWFW_Missed_Orders::other_resent( $hook, array() ), 'P15 and nothing is marked' );

// P16: a shop manager looks at an administrator.
$hook    = t_failed_items( 'Admin data', 'customer.updated', array( $me ) );
$manager = wp_insert_user( array( 'user_login' => 'p16-manager', 'user_pass' => 'secret-Pass-1', 'user_email' => 'p16@private.example', 'role' => 'shop_manager' ) );
wp_set_current_user( $manager );
$_GET = array( 'page' => 'wwfw', 'webhook' => $hook );
ob_start();
WWFW_Admin::render();
$html = ob_get_clean();
$_GET = array();
t_login_admin();
t_assert( false !== strpos( $html, '<span class="wwfw-order">#' . $me . '</span>' ) && false === strpos( $html, 'user_id=' . $me ) && false !== strpos( $html, 'The last delivery of 1 customer failed' ), 'P16 a user they may not edit is a number without a link' );

// P17: data of 0.6.0.
$past  = t_make_order();
$hook  = t_make_webhook( 'Old marks', 'order.created', 'switch-receiver.example.com' );
$marks = WWFW_Plugin::state( 'resent_other' );
$marks = is_array( $marks ) ? $marks : array();
WWFW_Plugin::update_state( array( 'resent_other' => array( $hook => array( $past => time() - 60 ) ) + $marks, 'resend_failed' => array( $hook => array( $past, '503', time() - 5 ) ) ) );
t_assert( array( $past ) === array_keys( WWFW_Missed_Orders::other_resent( $hook, array() ) ) && 'order' === WWFW_Resend::last_failure( $hook )[3], 'P17 marks and failures of 0.6.0 are about orders' );
update_user_meta( $me, WWFW_Resend::RESULT_META, array( 'kind' => 'delivered', 'code' => '200', 'order' => $past, 'webhook' => $hook, 'time' => time() ) );
t_assert( 0 === strpos( t_resend_notice(), 'success: Order #' . $past . ' was delivered again' ), 'P17 a result of 0.6.0 is about an order' );

// P18: going back to 0.6.0. It reads marks by webhook ID, walks through all of them when pruning, and reads three
// values of a failure.
$hook = t_failed_items( 'Rollback', 'product.updated', array( $mugs[0] ) );
t_receiver( 200 );
t_send_item( $hook, $mugs[0], $other_of( $hook ), 'product' );
$marks = WWFW_Plugin::state( 'resent_other' );
$shape = isset( $marks[ $hook . ':product' ][ $mugs[0] ] ) && ! isset( $marks[ $hook ] );
foreach ( $marks as $marked ) {
	$shape = $shape && is_array( $marked ) && array_filter( $marked, 'is_int' ) === $marked;
}
t_assert( $shape, 'P18 marks of products have their own key and the shape 0.6.0 knows' );
$marks[ $hook . ':product' ][ $mugs[0] ] = time() - 8 * DAY_IN_SECONDS;
WWFW_Plugin::update_state( array( 'resent_other' => $marks ) );
WWFW_Resend::prune();
t_assert( ! isset( WWFW_Plugin::state( 'resent_other' )[ $hook . ':product' ] ), 'P18 and end with the delivery history' );

// P19: the history is pruned.
$inc    = $window['customer.created'];
$before = t_items( $inc );
$wpdb->query( $wpdb->prepare( 'UPDATE %i SET created_at = %s WHERE webhook_id = %d', $table, gmdate( 'Y-m-d H:i:s', time() - 9 * DAY_IN_SECONDS ), $down['customer.created'] ) );
WWFW_Incidents::update( $inc['key'], $inc['opened_at'], array( 'failing_since' => time() - 9 * DAY_IN_SECONDS ) );
WWFW_Delivery_Log::prune();
$left_rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE webhook_id = %d', $table, $down['customer.created'] ) );
$after     = t_items( $inc );
t_assert( 0 === $left_rows && array( $people[2] ) === array_keys( $before['failed'] ) && array_keys( $before['failed'] ) === array_keys( $after['failed'] ) && $before['skipped'] === $after['skipped'] && '503' === $after['failed'][ $people[2] ][0], 'P19 the list of the outage outlives the history' );

// P20: topics without a list.
foreach ( array( 'product.deleted', 'product.restored', 'customer.deleted', 'coupon.updated', 'action.woocommerce_add_to_cart' ) as $topic ) {
	t_assert( '' === WWFW_Items::resource( $topic ), "P20 {$topic} has no list" );
}
$hook = t_failed_items( 'Coupons', 'coupon.updated', array( 1, 2, 3 ) );
$html = t_page( array( 'webhook' => $hook ) );
t_assert( false !== strpos( $html, 'Missed items cannot be listed for this topic. Every delivery in the period above failed.' ) && false === strpos( $html, '>Send again</a>' ) && false === strpos( $html, 'Download CSV' ), 'P20 the page says what is known, without buttons' );
$text = WWFW_Alert::for_incident( WWFW_Incidents::find_open( 'webhook_failing:' . $hook ), 'open' )['text'];
t_assert( false === strpos( $text, 'not delivered so far' ) && false === strpos( $text, 'CSV' ), 'P20 the alert has no number' );
$hook = t_make_webhook( 'Coupons quiet', 'coupon.updated', 'ok-receiver.example.com' );
t_assert( false !== strpos( t_page( array( 'webhook' => $hook ) ), 'the outage appears here' ), 'P20 a healthy one promises no list' );

// P21: names.
$names = array( t_make_product( '<b>Bold</b> "quoted" & Чашка' ), t_make_product( '=1+1' ), t_make_product( 'Empty' ), t_make_product( str_repeat( 'Long name ', 20 ) ) );
$wpdb->update( $wpdb->posts, array( 'post_title' => '<script>alert(1)</script>Чашка "A&B"' ), array( 'ID' => $names[0] ) );
$wpdb->update( $wpdb->posts, array( 'post_title' => '' ), array( 'ID' => $names[2] ) );
array_map( 'clean_post_cache', $names );
$hook = t_failed_items( 'Names', 'product.updated', $names );
$inc  = WWFW_Incidents::find_open( 'webhook_failing:' . $hook );
$html = t_page( array( 'webhook' => $hook ) );
t_assert( false === strpos( $html, '<script>alert' ) && false !== strpos( $html, 'Чашка &quot;A&amp;B&quot; (#' . $names[0] . ')' ), 'P21 a name is plain, escaped text' );
t_assert( false !== strpos( $html, '>#' . $names[2] . '</a>' ), 'P21 a product without a name is its number' );
t_assert( 1 === preg_match( '#>(Long name [^<]*…) \(\#' . $names[3] . '\)</a>#u', $html, $m ) && mb_strlen( $m[1] ) <= 80, 'P21 a long name is cut on the page' );
$csv = t_csv( 'output_csv', $inc, 13 );
t_assert( "'=1+1" === $csv[2][4] && 'Чашка "A&B"' === $csv[1][4] && strlen( $csv[4][4] ) > 150, 'P21 the CSV has full names and no formula' );
foreach ( array( '+1', '-1', '@a', "\t1" ) as $risky ) {
	$cell = new ReflectionMethod( 'WWFW_Items', 'csv_text' );
	$cell->setAccessible( true );
	t_assert( "'" . $risky === $cell->invoke( null, $risky ), 'P21 no formula: ' . trim( $risky ) );
}

// P25: a product type of a plugin that is not active any more.
$typed = t_make_product( 'Bundle' );
wp_insert_term( 'yith_bundle', 'product_type' );
wp_set_object_terms( $typed, 'yith_bundle', 'product_type' );
wp_cache_flush();
$hook = t_failed_items( 'Types', 'product.updated', array( $typed ) );
t_assert( false !== strpos( t_page( array( 'webhook' => $hook ) ), 'Bundle (#' . $typed . ')' ) && 2 === count( t_csv( 'output_other_csv', $hook, 13 ) ), 'P25 a product of an unknown type is listed and exported' );

// P30: the receiver echoes the body.
$echo = static function ( $response, $args ) {
	if ( is_array( $response ) && isset( $args['body'] ) && is_string( $args['body'] ) ) {
		$response['body']                = $args['body'];
		$response['response']['message'] = 'p03-b@private.example';
	}
	return $response;
};
add_filter( 'pre_http_request', $echo, 11, 2 );
$hook   = t_failed_items( 'Echo', 'customer.updated', array( $people[1], $people[2], $moved ) );
$inc    = WWFW_Incidents::find_open( 'webhook_failing:' . $hook );
$result = t_send_item( $hook, $people[1], $inc, 'customer' );
t_receiver( 200 );
$result .= t_send_item( $hook, $people[1], $inc, 'customer' );
remove_filter( 'pre_http_request', $echo, 11 );
$inc = WWFW_Incidents::find( $inc['key'], (int) $inc['opened_at'] );
t_assert( false !== strpos( $result, 'was delivered again' ) && ! t_personal( $result . t_page( array( 'webhook' => $hook ) ) . wp_json_encode( t_csv( 'output_csv', $inc, 9 ) ) . WWFW_Alert::for_incident( $inc, 'open' )['text'] ), 'P30 an echoed body appears nowhere: result, page, CSV, alert' );

// P23: what is stored.
$stored = wp_json_encode( array( get_option( WWFW_Incidents::OPTION ), get_option( WWFW_Plugin::STATE_OPTION ), get_user_meta( $me, WWFW_Resend::RESULT_META, true ), $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i', $table ) ) ), JSON_UNESCAPED_UNICODE );
t_assert( ! t_personal( $stored ) && false === strpos( $stored, 'Чашка' ) && false === strpos( $stored, 'Shirt' ), 'P23 no names, emails or product titles in the options and the log' );
$lost = WWFW_Incidents::find( $window['customer.created']['key'], (int) $window['customer.created']['opened_at'] )['lost'];
t_assert( array( 'string', 'integer' ) === array_map( 'gettype', reset( $lost ) ), 'P23 with an outage: number, code and time only' );

// P22 and P32: long lists.
$tz    = wp_timezone_string();
$start = time() - 3 * DAY_IN_SECONDS;
$bulk  = static function ( $count ) use ( $wpdb, $start ) {
	for ( $i = 0; $i < $count; $i += 100 ) {
		$rows = array();
		for ( $n = $i; $n < min( $count, $i + 100 ); $n++ ) {
			$gmt    = gmdate( 'Y-m-d H:i:s', $start + 10 );
			$site   = wp_date( 'Y-m-d H:i:s', $start + 10 );
			$rows[] = "( 1, '{$site}', '{$gmt}', '{$site}', '{$gmt}', '', 'Bulk {$n}', '', 'publish', 'product', '', '', '' )";
		}
		$wpdb->query( "INSERT INTO {$wpdb->posts} ( post_author, post_date, post_date_gmt, post_modified, post_modified_gmt, post_content, post_title, post_excerpt, post_status, post_type, to_ping, pinged, post_content_filtered ) VALUES " . implode( ', ', $rows ) ); // phpcs:ignore
	}
};
$hook = t_make_webhook( 'Bulk', 'product.updated', 'switch-receiver.example.com' );
WWFW_Incidents::open( array( 'key' => 'webhook_disabled:' . $hook, 'type' => 'webhook_disabled', 'webhook_id' => $hook, 'topic' => 'product.updated', 'alert_pending' => '' ) );
$inc = WWFW_Incidents::find_open( 'webhook_disabled:' . $hook );
WWFW_Incidents::update( $inc['key'], $inc['opened_at'], array( 'opened_at' => $start, 'first_row' => WWFW_Delivery_Log::last_row() + 1 ) );
WWFW_Incidents::close( $inc['key'], false );
WWFW_Incidents::update( $inc['key'], $start, array( 'closed_at' => $start + 60 ) );
$inc = WWFW_Incidents::find( $inc['key'], $start );
t_assert( $inc && array() === WWFW_Missed_Orders::order_ids( $inc ), 'INFO precondition: an empty outage three days ago' );
$bulk( 53 );
$html = t_page( array( 'webhook' => $hook ) );
t_assert( false !== strpos( $html, '53 products were not delivered' ) && 50 === substr_count( $html, '>Send again</a>' ) && false !== strpos( $html, 'Show 40 more products' ) && false !== strpos( $html, 'The first 50 products are shown. The CSV has all of them.' ), 'P22 10 visible, 40 folded, the rest in the CSV' );
$bulk( 946 );
$name = static function ( $count ) {
	return WWFW_Missed_Orders::csv_name( 'missed-products-webhook-1', $count );
};
$html = t_page( array( 'webhook' => $hook ) );
t_assert( false !== strpos( $html, '999 products were not delivered' ) && false !== strpos( $html, 'The CSV has all of them' ) && 'missed-products-webhook-1.csv' === $name( 999 ), 'P32 999: exact, the CSV has all' );
foreach ( array( 1000, 1001 ) as $total ) {
	$bulk( 1 );
	$html = t_page( array( 'webhook' => $hook ) );
	t_assert( false !== strpos( $html, '1,000+ products were not delivered' ) && false !== strpos( $html, 'The list and the CSV stop at 1,000 products; there may be more.' ) && 'missed-products-webhook-1-first-1000.csv' === $name( $total ), "P32 {$total}: \"1,000+\", the page and the file name say that the list is cut" );
}
t_assert( 1001 === count( t_csv( 'output_csv', $inc, 13 ) ), 'P22 the CSV has a header and 1,000 rows' );
t_assert( false !== strpos( WWFW_Alert::for_incident( $inc, 'recovered' )['text'], 'Products not delivered during the outage: 1,000+' ), 'P22 the alert says 1,000+' );
$wpdb->query( "DELETE FROM {$wpdb->posts} WHERE post_title LIKE 'Bulk %'" );

// Leave something for the uninstall check.
$x = WWFW_Plugin::state( 'resent_other' );
t_assert( is_array( $x ), 'marks of products are in the option the uninstall removes' );
update_option( 'timezone_string', '' );
t_receiver( 200 );

// Leave the lock for the uninstall check, as scenario 11 did.
WP_Upgrader::create_lock( WWFW_Resend::LOCK, 120 );
