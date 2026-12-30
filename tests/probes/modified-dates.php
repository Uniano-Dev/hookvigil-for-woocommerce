<?php
/**
 * Probe, not a test: which WooCommerce actions fire product.* / customer.* webhooks, and do they also move the dates
 * the "changed while disabled" list would read? Prints one line per action.
 */

require dirname( __DIR__ ) . '/scenarios/helpers.php';
echo 'ENV: PHP ' . PHP_VERSION . ', WordPress ' . get_bloginfo( 'version' ) . ', WooCommerce ' . WC_VERSION . "\n";
t_login_admin();
update_option( 'woocommerce_manage_stock', 'yes' );

$GLOBALS['fired'] = array();
foreach ( array(
	'product.created'  => array( 'woocommerce_new_product', 'woocommerce_new_product_variation' ),
	'product.updated'  => array( 'woocommerce_update_product', 'woocommerce_update_product_variation' ),
	'customer.created' => array( 'user_register', 'woocommerce_created_customer', 'woocommerce_new_customer' ),
	'customer.updated' => array( 'profile_update', 'woocommerce_update_customer' ),
) as $topic => $hooks ) {
	foreach ( $hooks as $hook ) {
		add_action(
			$hook,
			static function ( $id ) use ( $topic ) {
				$GLOBALS['fired'][ $topic ][ is_object( $id ) ? $id->get_id() : (int) $id ] = true;
			},
			1
		);
	}
}

function p_stamp( $kind, $id ) {
	if ( 'product' === $kind ) {
		clean_post_cache( $id );
		$post = get_post( $id );
		return $post ? strtotime( $post->post_modified_gmt . ' UTC' ) : 0;
	}
	wp_cache_delete( $id, 'user_meta' );
	return (int) get_user_meta( $id, 'last_update', true );
}

/**
 * Run an action one second after the last one and compare the events with the dates.
 */
function p_action( $label, $kind, array $ids, callable $do ) {
	sleep( 1 );
	$before           = array();
	foreach ( $ids as $name => $id ) {
		$before[ $name ] = p_stamp( $kind, $id );
	}
	$GLOBALS['fired'] = array();
	try {
		$new = $do();
	} catch ( Throwable $e ) {
		echo "{$label}: THREW " . $e->getMessage() . "\n";
		return 0;
	}
	$out = array();
	foreach ( $ids as $name => $id ) {
		$event = isset( $GLOBALS['fired'][ $kind . '.updated' ][ $id ] );
		$moved = p_stamp( $kind, $id ) > $before[ $name ];
		$out[] = "{$name}: event " . ( $event ? 'yes' : 'no' ) . ', date ' . ( $moved ? 'moved' : 'same' ) . ( $event !== $moved ? '  <-- DIFFERENT' : '' );
	}
	echo "{$label} | " . implode( ' | ', $out ) . "\n";
	return $new;
}

$simple = new WC_Product_Simple();
$simple->set_props( array( 'name' => 'Simple', 'regular_price' => '10', 'manage_stock' => true, 'stock_quantity' => 50, 'sku' => 'S1' ) );
$simple->save();
$plain = new WC_Product_Simple();
$plain->set_props( array( 'name' => 'No stock control', 'regular_price' => '10' ) );
$plain->save();

$attribute = new WC_Product_Attribute();
$attribute->set_name( 'Size' );
$attribute->set_options( array( 'S', 'M' ) );
$attribute->set_variation( true );
$parent = new WC_Product_Variable();
$parent->set_props( array( 'name' => 'Variable', 'manage_stock' => true, 'stock_quantity' => 20 ) );
$parent->set_attributes( array( $attribute ) );
$parent->save();
$own = new WC_Product_Variation();
$own->set_props( array( 'parent_id' => $parent->get_id(), 'regular_price' => '12', 'manage_stock' => true, 'stock_quantity' => 9, 'attributes' => array( 'size' => 'S' ) ) );
$own->save();
$shared = new WC_Product_Variation();
$shared->set_props( array( 'parent_id' => $parent->get_id(), 'regular_price' => '12', 'attributes' => array( 'size' => 'M' ) ) );
$shared->save();
$p = array( 'simple' => $simple->get_id(), 'plain' => $plain->get_id(), 'parent' => $parent->get_id(), 'own' => $own->get_id(), 'shared' => $shared->get_id() );

function p_sell( array $ids, $customer = 0 ) {
	$order = wc_create_order( array( 'customer_id' => $customer ) );
	foreach ( $ids as $id ) {
		$order->add_product( wc_get_product( $id ), 1 );
	}
	$order->calculate_totals();
	$order->payment_complete();
	return $order->get_id();
}

echo "\nPRODUCTS\n";
$sold = p_action( 'sale of the simple product', 'product', $p, static function () use ( $p ) { return p_sell( array( $p['simple'] ) ); } );
p_action( 'sale of a product without stock control', 'product', $p, static function () use ( $p ) { return p_sell( array( $p['plain'] ) ); } );
p_action( 'sale of a variation with its own stock', 'product', $p, static function () use ( $p ) { return p_sell( array( $p['own'] ) ); } );
p_action( 'sale of a variation with the stock of the parent', 'product', $p, static function () use ( $p ) { return p_sell( array( $p['shared'] ) ); } );
p_action( 'cancel the first sale (stock back)', 'product', $p, static function () use ( $sold ) { wc_get_order( $sold )->update_status( 'cancelled' ); } );
p_action( 'wc_update_product_stock()', 'product', $p, static function () use ( $p ) { wc_update_product_stock( $p['simple'], 5 ); } );
p_action( 'wc_update_product_stock( updating = true )', 'product', $p, static function () use ( $p ) { wc_update_product_stock( $p['simple'], 4, 'set', true ); } );
p_action( 'price of the simple product', 'product', $p, static function () use ( $p ) { $x = wc_get_product( $p['simple'] ); $x->set_regular_price( '11' ); $x->save(); } );
p_action( 'price of a variation', 'product', $p, static function () use ( $p ) { $x = wc_get_product( $p['own'] ); $x->set_regular_price( '13' ); $x->save(); } );
p_action( 'variation description', 'product', $p, static function () use ( $p ) { $x = wc_get_product( $p['own'] ); $x->set_description( 'text' ); $x->save(); } );
p_action( 'save without changes', 'product', $p, static function () use ( $p ) { wc_get_product( $p['simple'] )->save(); wc_get_product( $p['own'] )->save(); } );
p_action( 'only custom meta through the product', 'product', $p, static function () use ( $p ) { $x = wc_get_product( $p['simple'] ); $x->update_meta_data( 'x', time() ); $x->save(); } );
p_action( 'only custom meta, save_meta_data()', 'product', $p, static function () use ( $p ) { $x = wc_get_product( $p['simple'] ); $x->update_meta_data( 'x', time() + 5 ); $x->save_meta_data(); } );
p_action( 'update_post_meta( _price )', 'product', $p, static function () use ( $p ) { update_post_meta( $p['simple'], '_price', '15' ); } );
p_action( 'wp_update_post( title )', 'product', $p, static function () use ( $p ) { wp_update_post( array( 'ID' => $p['simple'], 'post_title' => 'Renamed' ) ); } );
p_action( 'REST PUT price', 'product', $p, static function () use ( $p ) { $r = new WP_REST_Request( 'PUT', '/wc/v3/products/' . $p['simple'] ); $r->set_param( 'regular_price', '21' ); $s = rest_do_request( $r ); if ( $s->is_error() ) { throw new Exception( wp_json_encode( $s->get_data() ) ); } } );
p_action( 'scheduled sale starts', 'product', $p, static function () use ( $p ) { $x = wc_get_product( $p['simple'] ); $x->set_sale_price( '5' ); $x->set_date_on_sale_from( time() - 60 ); $x->save(); wc_scheduled_sales(); } );
p_action( 'review approved', 'product', $p, static function () use ( $p ) { $c = wp_insert_comment( array( 'comment_post_ID' => $p['simple'], 'comment_type' => 'review', 'comment_approved' => 1, 'comment_content' => 'ok' ) ); update_comment_meta( $c, 'rating', 5 ); wp_update_comment_count( $p['simple'] ); WC_Comments::clear_transients( $p['simple'] ); } );
p_action( 'untrash', 'product', $p, static function () use ( $p ) { wp_trash_post( $p['plain'] ); wp_untrash_post( $p['plain'] ); } );

p_action( 'refund with restock', 'product', $p, static function () use ( $p ) {
	$order = wc_get_order( p_sell( array( $p['simple'] ) ) );
	sleep( 1 );
	$GLOBALS['fired'] = array();
	$items            = array();
	foreach ( $order->get_items() as $item_id => $item ) {
		$items[ $item_id ] = array( 'qty' => 1, 'refund_total' => 1, 'refund_tax' => array() );
	}
	$refund = wc_create_refund( array( 'order_id' => $order->get_id(), 'amount' => 1, 'line_items' => $items, 'restock_items' => true ) );
	if ( is_wp_error( $refund ) ) {
		throw new Exception( $refund->get_error_message() );
	}
} );
p_action( 'CSV import updates the price', 'product', $p, static function () use ( $p ) {
	require_once WC_ABSPATH . 'includes/import/class-wc-product-csv-importer.php';
	$file = wp_upload_dir()['basedir'] . '/probe-import.csv'; // The importer accepts .csv and .txt only.
	file_put_contents( $file, "ID,SKU,Regular price\n{$p['simple']},S1,33\n" );
	$importer = new WC_Product_CSV_Importer( $file, array( 'update_existing' => true, 'parse' => true, 'mapping' => array( 'ID' => 'id', 'SKU' => 'sku', 'Regular price' => 'regular_price' ) ) );
	$result   = $importer->import();
	if ( empty( $result['updated'] ) ) {
		throw new Exception( 'import: ' . wp_json_encode( $result ) );
	}
} );
foreach ( array( 'instock' => 'draft to publish through the product' ) as $label ) {
	p_action( $label, 'product', $p, static function () use ( $p ) { $x = wc_get_product( $p['plain'] ); $x->set_status( 'draft' ); $x->save(); $x->set_status( 'publish' ); $x->save(); } );
}
echo "\nADMIN DRAFT, THEN PUBLISH\n";
$draft = wp_insert_post( array( 'post_type' => 'product', 'post_title' => 'Admin draft', 'post_status' => 'draft' ) );
$post  = get_post( $draft );
echo "draft: post_date_gmt {$post->post_date_gmt}, post_date {$post->post_date}, modified_gmt {$post->post_modified_gmt}, modified {$post->post_modified}\n";
sleep( 12 );
wp_update_post( array( 'ID' => $draft, 'post_status' => 'publish' ) );
$post = get_post( $draft );
echo "published 12 s later: post_date_gmt {$post->post_date_gmt}, modified_gmt {$post->post_modified_gmt}, now " . gmdate( 'Y-m-d H:i:s' ) . "\n";

echo "\nNEW PRODUCTS (created event / post_date)\n";
foreach ( array( 'publish' => array(), 'draft' => array( 'status' => 'draft' ), 'scheduled' => array( 'status' => 'future', 'date_created' => time() + DAY_IN_SECONDS ), 'backdated' => array( 'date_created' => time() - 30 * DAY_IN_SECONDS ) ) as $label => $props ) {
	$GLOBALS['fired'] = array();
	$x                = new WC_Product_Simple();
	$x->set_props( array_merge( array( 'name' => $label ), $props ) );
	$x->save();
	$post = get_post( $x->get_id() );
	echo "{$label}: created event " . ( isset( $GLOBALS['fired']['product.created'][ $x->get_id() ] ) ? 'yes' : 'no' ) . ", updated event " . ( isset( $GLOBALS['fired']['product.updated'][ $x->get_id() ] ) ? 'yes' : 'no' ) . ", post_date_gmt {$post->post_date_gmt}, post_date {$post->post_date}, modified {$post->post_modified_gmt}, now " . gmdate( 'Y-m-d H:i:s' ) . "\n";
}

echo "\nCUSTOMERS\n";
$GLOBALS['fired'] = array();
$id               = wc_create_new_customer( 'a@example.com', 'custa', 'secret-Pass-1' );
echo 'wc_create_new_customer: ' . wp_json_encode( $GLOBALS['fired'] ) . ', registered ' . get_userdata( $id )->user_registered . ', last_update ' . wp_json_encode( get_user_meta( $id, 'last_update', true ) ) . ', now ' . time() . "\n";
$GLOBALS['fired'] = array();
$r                = new WP_REST_Request( 'POST', '/wc/v3/customers' );
$r->set_body_params( array( 'email' => 'b@example.com', 'first_name' => 'B', 'username' => 'custb', 'password' => 'secret-Pass-1' ) );
$s   = rest_do_request( $r );
$idb = isset( $s->get_data()['id'] ) ? $s->get_data()['id'] : 0;
echo 'REST create: ' . wp_json_encode( $GLOBALS['fired'] ) . ', last_update ' . wp_json_encode( get_user_meta( $idb, 'last_update', true ) ) . "\n";
$GLOBALS['fired'] = array();
$ide              = wp_insert_user( array( 'user_login' => 'editor1', 'user_pass' => 'secret-Pass-1', 'user_email' => 'e@example.com', 'role' => 'editor' ) );
echo 'wp_insert_user editor: ' . wp_json_encode( $GLOBALS['fired'] ) . ', last_update ' . wp_json_encode( get_user_meta( $ide, 'last_update', true ) ) . "\n";
$c = array( 'customer' => $id );
p_action( 'address through WC_Customer', 'customer', $c, static function () use ( $id ) { $x = new WC_Customer( $id ); $x->set_billing_city( 'Lviv' ); $x->save(); } );
p_action( 'WC_Customer saved without changes', 'customer', $c, static function () use ( $id ) { $x = new WC_Customer( $id ); $x->save(); } );
p_action( 'wp_update_user email', 'customer', $c, static function () use ( $id ) { wp_update_user( array( 'ID' => $id, 'user_email' => 'c@example.com' ) ); } );
p_action( 'update_user_meta billing_phone', 'customer', $c, static function () use ( $id ) { update_user_meta( $id, 'billing_phone', '1' ); update_user_meta( $id, 'billing_phone', '2' ); } );
p_action( 'update_user_meta last_name', 'customer', $c, static function () use ( $id ) { update_user_meta( $id, 'last_name', 'Z' . time() ); } );
p_action( 'paid order of the customer', 'customer', $c, static function () use ( $p, $id ) { p_sell( array( $p['simple'] ), $id ); } );
p_action( 'role changed', 'customer', $c, static function () use ( $id ) { ( new WP_User( $id ) )->set_role( 'subscriber' ); } );
p_action( 'login', 'customer', $c, static function () use ( $id ) { do_action( 'wp_login', get_userdata( $id )->user_login, get_userdata( $id ) ); } );

echo "\nPAYLOADS through WC_Webhook::build_payload()\n";
foreach ( array( array( 'product.updated', $p['simple'] ), array( 'product.updated', $p['own'] ), array( 'product.updated', $p['parent'] ), array( 'product.updated', 999999 ), array( 'customer.updated', $id ), array( 'customer.updated', $ide ), array( 'customer.updated', 999999 ) ) as $case ) {
	$w    = wc_get_webhook( t_make_webhook( 'probe', $case[0], 'ok-receiver.example.com' ) );
	$body = $w->build_payload( $case[1] );
	echo "{$case[0]} {$case[1]}: " . ( isset( $body['id'] ) ? 'id ' . $body['id'] . ( isset( $body['type'] ) ? ', type ' . $body['type'] : '' ) . ( isset( $body['parent_id'] ) ? ', parent ' . $body['parent_id'] : '' ) : wp_json_encode( $body ) ) . "\n";
}
$log = $GLOBALS['wpdb'];
$w   = wc_get_webhook( t_make_webhook( 'probe object', 'product.updated', 'ok-receiver.example.com' ) );
$w->deliver( wc_get_product( $p['simple'] ) );
echo 'delivery with a product object as the argument, resource_id in our log: ' . $log->get_var( $log->prepare( 'SELECT resource_id FROM %i ORDER BY id DESC LIMIT 1', WWFW_Delivery_Log::table() ) ) . "\n";
echo "RESULT: probe done\n";
