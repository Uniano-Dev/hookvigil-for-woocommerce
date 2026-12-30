<?php
// Demo store for manual review and wordpress.org screenshots. Reserved .example domains only.
require_once '/wordpress/wp-load.php';

update_option( 'blogname', 'Harbor Supply Co.' );
update_option( 'timezone_string', 'Europe/Berlin' );
update_option( 'woocommerce_coming_soon', 'no' );
update_option( 'wwfw_settings', array( 'email_enabled' => true, 'email_recipients' => 'ops@harbor-supply.example' ) );
wp_set_current_user( 1 );

function demo_webhook( $name, $topic, $url ) {
	$w = new WC_Webhook();
	$w->set_name( $name );
	$w->set_user_id( 1 );
	$w->set_topic( $topic );
	$w->set_delivery_url( $url );
	$w->set_status( 'active' );
	$w->save();
	return $w->get_id();
}
function demo_order( $first, $last, $total ) {
	$o = wc_create_order();
	$o->set_billing_first_name( $first );
	$o->set_billing_last_name( $last );
	$o->set_billing_email( strtolower( $first ) . '@customer.example' );
	$o->set_total( $total );
	$o->set_status( 'processing' );
	$o->save();
	return $o->get_id();
}

function demo_orders( array $customers ) {
	$ids = array();
	foreach ( $customers as $c ) {
		$ids[] = demo_order( $c[0], $c[1], $c[2] );
	}
	return $ids;
}
function demo_product( $name, $sku, $price, array $props = array(), $class = 'WC_Product_Simple' ) {
	$p = new $class();
	$p->set_props( array_merge( array( 'name' => $name, 'sku' => $sku, 'regular_price' => $price ), $props ) );
	return $p->save();
}
function demo_customer( $first, $last ) {
	$c = new WC_Customer();
	$c->set_props( array( 'username' => strtolower( $first ), 'password' => wp_generate_password(), 'email' => strtolower( $first ) . '@customer.example', 'first_name' => $first, 'last_name' => $last ) );
	return $c->save();
}
function demo_receiver( $host, $code ) {
	update_option( 'demo_hosts', array_merge( get_option( 'demo_hosts', array() ), array( $host => $code ) ) );
}
function demo_deliver( $webhook_id, array $orders, $code ) {
	$host = wp_parse_url( wc_get_webhook( $webhook_id )->get_delivery_url(), PHP_URL_HOST );
	demo_receiver( $host, $code );
	foreach ( $orders as $order_id ) {
		wc_get_webhook( $webhook_id )->deliver( $order_id );
	}
}

$orders = demo_orders( array( array( 'Maya', 'Fischer', 84.50 ), array( 'Jonas', 'Keller', 132.00 ), array( 'Clara', 'Rossi', 59.90 ), array( 'Lukas', 'Brandt', 240.75 ), array( 'Ines', 'Duarte', 76.20 ), array( 'Tom', 'Larsen', 118.00 ), array( 'Anna', 'Wolf', 45.30 ) ) );
$ledger = demo_webhook( 'Accounting sync', 'order.updated', 'https://ledger.harbor-supply.example/woo' );
$crm    = demo_webhook( 'CRM deals sync', 'order.updated', 'https://crm.harbor-supply.example/woo/deals' );
$tpl    = demo_webhook( 'Fulfilment export', 'order.updated', 'https://3pl.harbor-supply.example/inbound' );
$erp    = demo_webhook( 'ERP order import', 'order.created', 'https://erp.harbor-supply.example/api/orders' );

demo_deliver( $crm, array_merge( $orders, array_slice( $orders, 0, 5 ) ), 200 );
demo_deliver( $tpl, $orders, 200 );
// A streak that healed by itself, then a single failure.
demo_deliver( $ledger, array_slice( $orders, 0, 4 ), 502 );
WWFW_Monitor::dispatch_alerts();
sleep( 2 );
demo_deliver( $ledger, array( $orders[4] ), 200 );
WWFW_Monitor::dispatch_alerts();
demo_deliver( $ledger, array( $orders[5] ), 504 );
demo_deliver( $ledger, array( $orders[6] ), 200 );
// Failing right now, still active.
demo_deliver( $tpl, array_slice( $orders, 0, 4 ), 502 );
// A marketplace feed of products: seven failed deliveries, then a sale, a new price and a new product.
update_option( 'woocommerce_manage_stock', 'yes' );
$size = new WC_Product_Attribute();
$size->set_name( 'Size' );
$size->set_options( array( 'M', 'L' ) );
$size->set_variation( true );
$jacket   = demo_product( 'Harbor rain jacket', 'HRJ', '', array( 'attributes' => array( $size ) ), 'WC_Product_Variable' );
$products = array(
	demo_product( '', 'HRJ-M', '129', array( 'parent_id' => $jacket, 'attributes' => array( 'size' => 'M' ) ), 'WC_Product_Variation' ),
	demo_product( '', 'HRJ-L', '129', array( 'parent_id' => $jacket, 'attributes' => array( 'size' => 'L' ) ), 'WC_Product_Variation' ),
	demo_product( 'Canvas tote bag', 'TOTE-01', '24' ),
	demo_product( 'Enamel mug, navy', 'MUG-NVY', '16', array( 'manage_stock' => true, 'stock_quantity' => 40 ) ),
	demo_product( 'Rope dog leash', 'LEASH-R', '32' ),
	demo_product( 'Beeswax candle', 'CNDL-3', '18' ),
	demo_product( 'Merino beanie, charcoal', 'BEAN-CH', '35' ),
);
$lamp     = demo_product( 'Brass storm lantern', 'LAMP-BR', '89', array( 'manage_stock' => true, 'stock_quantity' => 12 ) );
$blanket  = demo_product( 'Wool deck blanket', 'BLNK-W', '110' );
$market   = demo_webhook( 'Marketplace product feed', 'product.updated', 'https://feed.harbor-supply.example/products' );
sleep( 1 );
demo_deliver( $market, $products, 503 );
sleep( 1 );
$sale = wc_create_order();
$sale->add_product( wc_get_product( $lamp ), 2 );
$sale->calculate_totals();
$sale->payment_complete();
$price = wc_get_product( $blanket );
$price->set_regular_price( '95' );
$price->save();
demo_product( 'Waxed cotton apron', 'APRN-W', '54' );
sleep( 1 ); // Keep the sale out of the outage below.
// Seven failed deliveries disable the webhook, then four more orders come in.
demo_deliver( $erp, $orders, 503 );
sleep( 1 );
demo_orders( array( array( 'Liam', 'Novak', 129.00 ), array( 'Sofia', 'Marin', 46.90 ), array( 'Noah', 'Berg', 212.40 ), array( 'Emma', 'Weiss', 58.00 ) ) );
// Contacts for the newsletter: three customers failed.
$people = array( demo_customer( 'Maya', 'Fischer' ), demo_customer( 'Jonas', 'Keller' ), demo_customer( 'Clara', 'Rossi' ) );
demo_deliver( demo_webhook( 'Newsletter contacts', 'customer.updated', 'https://contacts.harbor-supply.example/woo' ), $people, 401 );
// Background tasks of another plugin: a stock sync that stopped running and review requests that keep failing.
// Loopback requests are refused here, so the queue never runs and the numbers stay as seeded.
for ( $i = 0; $i < 18; $i++ ) {
	as_schedule_single_action( time() - ( 190 - $i * 7 ) * MINUTE_IN_SECONDS, 'harbor_stock_sync', array( 'batch' => $i + 1 ), 'harbor-stock' );
}
for ( $i = 0; $i < 6; $i++ ) {
	$task = as_schedule_single_action( time() - ( 50 - $i * 5 ) * MINUTE_IN_SECONDS, 'harbor_review_requests', array( 'order' => $i + 1 ), 'harbor-reviews' );
	ActionScheduler::store()->log_execution( $task );
	ActionScheduler::store()->mark_failure( $task );
}
as_schedule_single_action( time() - 95 * MINUTE_IN_SECONDS, 'harbor_newsletter_digest', array(), 'harbor-mail' );
WWFW_Monitor::run_checks();
// The ERP works again, so "Send again" can be tried in the demo. The fulfilment service still fails.
demo_receiver( 'erp.harbor-supply.example', 200 );
demo_receiver( 'feed.harbor-supply.example', 200 );

// Telegram configured after the alert went out, so the screen shows a saved (masked) token without a fake send result.
update_option(
	'wwfw_settings',
	array(
		'email_enabled'    => true,
		'email_recipients' => 'ops@harbor-supply.example',
		'telegram_enabled' => true,
		'telegram_token'   => '7012345678:AAHdemoTokenNotRealDemoTokenx9Qk',
		'telegram_chat_id' => '-1001987654321',
	)
);
echo "seeded\n";
