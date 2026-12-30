<?php
/**
 * What a webhook delivers: orders, products and customers.
 *
 * @package Hookvigil
 */

defined( 'ABSPATH' ) || exit;

/**
 * Everything that differs between an order, a product and a customer in the lists of missed items: how they are found,
 * named and described. Customers are shown by number and link only.
 */
class WWFW_Items {

	/**
	 * Longest product name shown on the screen.
	 */
	const NAME_LENGTH = 80;

	/**
	 * Resource of a topic whose missed items can be listed.
	 *
	 * @param string $topic Webhook topic.
	 * @return string order, product, customer, or '' for other topics.
	 */
	public static function resource( $topic ) {
		$parts = explode( '.', (string) $topic );
		if ( 2 !== count( $parts ) || ! in_array( $parts[1], array( 'created', 'updated' ), true ) ) {
			return '';
		}
		return in_array( $parts[0], array( 'order', 'product', 'customer' ), true ) ? $parts[0] : '';
	}

	/**
	 * Which of these items still exist and are not in the trash.
	 *
	 * @param string $resource Resource.
	 * @param int[]  $ids      IDs.
	 * @return int[]
	 */
	public static function existing( $resource, array $ids ) {
		global $wpdb;
		$found = array();
		foreach ( array_chunk( array_map( 'absint', $ids ), 200 ) as $chunk ) {
			if ( 'product' === $resource ) {
				$in = implode( ',', array_fill( 0, count( $chunk ), '%d' ) );
				// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter -- products of every type and status, also of deactivated plugins; $in is a list of %d placeholders.
				$rows = $wpdb->get_col(
					$wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type IN ( 'product', 'product_variation' ) AND post_status NOT IN ( 'trash', 'auto-draft' ) AND ID IN ( {$in} )", $chunk )
				);
				// phpcs:enable
			} elseif ( 'customer' === $resource ) {
				$rows = get_users(
					array(
						'include' => $chunk,
						'number'  => count( $chunk ),
						'fields'  => 'ID',
					)
				);
			} else {
				$rows = wc_get_orders(
					array(
						'post__in' => $chunk,
						'limit'    => count( $chunk ),
						'return'   => 'ids',
						'type'     => 'shop_order',
						'status'   => self::order_statuses(),
					)
				);
			}
			$found = array_merge( $found, array_map( 'absint', is_array( $rows ) ? $rows : array() ) );
		}
		return $found;
	}

	/**
	 * Items created or changed in a period, by the date WooCommerce moves with the event itself.
	 *
	 * @param string $topic Webhook topic.
	 * @param int    $start Start.
	 * @param int    $end   End.
	 * @param int    $limit Maximum number of items.
	 * @return int[]
	 */
	public static function changed( $topic, $start, $end, $limit ) {
		$resource = self::resource( $topic );
		$created  = ( "{$resource}.created" === $topic );
		if ( 'product' === $resource ) {
			$ids = self::changed_products( $created, $start, $end, $limit );
		} elseif ( 'customer' === $resource ) {
			$ids = get_users( self::changed_customers( $created, $start, $end, $limit ) );
		} else {
			$ids = wc_get_orders(
				array(
					( $created ? 'date_created' : 'date_modified' ) => $start . '...' . $end,
					'limit'   => $limit,
					'orderby' => 'date',
					'order'   => 'ASC',
					'return'  => 'ids',
					'type'    => 'shop_order',
					'status'  => self::order_statuses(),
				)
			);
		}
		return array_map( 'absint', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Products and variations published or modified in a period.
	 *
	 * @param bool $created By the publication date instead of the date of the last change.
	 * @param int  $start   Start.
	 * @param int  $end     End.
	 * @param int  $limit   Maximum number of products.
	 * @return string[]
	 */
	private static function changed_products( $created, $start, $end, $limit ) {
		global $wpdb;
		$local = $created ? 'post_date' : 'post_modified';
		$gmt   = $local . '_gmt';
		// WordPress leaves the GMT date of some drafts empty; their local date is always set.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live data; one read for both kinds of dates.
		return $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type IN ( 'product', 'product_variation' ) AND post_status NOT IN ( 'trash', 'auto-draft' )
				AND ( %i BETWEEN %s AND %s OR ( %i = '0000-00-00 00:00:00' AND %i BETWEEN %s AND %s ) )
				ORDER BY %i, ID LIMIT %d",
				$gmt,
				gmdate( 'Y-m-d H:i:s', $start ),
				gmdate( 'Y-m-d H:i:s', $end ),
				$gmt,
				$local,
				wp_date( 'Y-m-d H:i:s', $start ),
				wp_date( 'Y-m-d H:i:s', $end ),
				$local,
				$limit
			)
		);
		// phpcs:enable
	}

	/**
	 * Query for the users registered or changed in a period. WooCommerce sends customer webhooks for users of any role.
	 *
	 * @param bool $created By the registration date instead of the date of the last change.
	 * @param int  $start   Start.
	 * @param int  $end     End.
	 * @param int  $limit   Maximum number of customers.
	 * @return array
	 */
	private static function changed_customers( $created, $start, $end, $limit ) {
		$query = array(
			'number' => $limit,
			'fields' => 'ID',
			'order'  => 'ASC',
		);
		if ( ! $created ) {
			$query['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- WooCommerce keeps the date of the last change here; read on the webhook page and in the background only.
				'changed' => array(
					'key'     => 'last_update',
					'value'   => array( $start, $end ),
					'compare' => 'BETWEEN',
					'type'    => 'NUMERIC',
				),
			);
			$query['orderby']    = 'changed';
			return $query;
		}
		$query['orderby']    = 'registered';
		$query['date_query'] = array(
			array(
				'after'     => self::date_parts( $start ),
				'before'    => self::date_parts( $end ),
				'inclusive' => true,
			),
		);
		return $query;
	}

	/**
	 * A time in GMT as the parts WP_Date_Query takes literally, without another time zone conversion.
	 *
	 * @param int $time Time.
	 * @return array<string,int>
	 */
	private static function date_parts( $time ) {
		return array_combine( array( 'year', 'month', 'day', 'hour', 'minute', 'second' ), array_map( 'intval', explode( ' ', gmdate( 'Y n j G i s', $time ) ) ) );
	}

	/**
	 * Order statuses without unfinished carts: WooCommerce sends no webhook for checkout drafts.
	 *
	 * @return string[]
	 */
	private static function order_statuses() {
		return array_values( array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft', 'wc-auto-draft' ) ) );
	}

	/**
	 * One item for the screen.
	 *
	 * @param string $resource Resource.
	 * @param int    $id       ID.
	 * @return array{label:string,url:string,created:int,modified:int,facts:string}|null `url` is empty when the current
	 *         user may not edit the item; `facts` is escaped HTML.
	 */
	public static function get( $resource, $id ) {
		if ( 'product' === $resource ) {
			$post = get_post( $id );
			if ( ! $post || ! in_array( $post->post_type, array( 'product', 'product_variation' ), true ) || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
				return null;
			}
			$name = self::product_name( $post );
			if ( mb_strlen( $name ) > self::NAME_LENGTH ) {
				$name = rtrim( mb_substr( $name, 0, self::NAME_LENGTH - 1 ) ) . '…';
			}
			$edit   = 'product_variation' === $post->post_type ? $post->post_parent : $post->ID;
			$url    = $edit ? get_edit_post_link( $edit, 'raw' ) : '';
			$status = get_post_status_object( $post->post_status );
			$sku    = (string) get_post_meta( $post->ID, '_sku', true );
			return array(
				'label'    => '' === $name ? '#' . $post->ID : "{$name} (#{$post->ID})",
				'url'      => $url ? $url : '',
				'created'  => self::post_time( $post, 'date' ),
				'modified' => self::post_time( $post, 'modified' ),
				'facts'    => esc_html( ( $status ? $status->label : $post->post_status ) . ( '' === $sku ? '' : ' · ' . $sku ) ),
			);
		}
		if ( 'customer' === $resource ) {
			$user = get_userdata( $id );
			return $user ? array(
				'label'    => '#' . $user->ID,
				'url'      => (string) get_edit_user_link( $user->ID ),
				'created'  => (int) strtotime( $user->user_registered . ' UTC' ),
				'modified' => (int) get_user_meta( $user->ID, 'last_update', true ),
				'facts'    => '',
			) : null;
		}
		$order = wc_get_order( $id );
		if ( ! $order ) {
			return null;
		}
		return array(
			'label'    => '#' . $order->get_order_number(),
			'url'      => $order->get_edit_order_url(),
			'created'  => $order->get_date_created() ? $order->get_date_created()->getTimestamp() : 0,
			'modified' => $order->get_date_modified() ? $order->get_date_modified()->getTimestamp() : 0,
			'facts'    => esc_html( wc_get_order_status_name( $order->get_status() ) ) . ' · ' . wp_kses_post( $order->get_formatted_order_total() ),
		);
	}

	/**
	 * Time of a product. The GMT date first: the local one is wrong after the store changes its time zone or its clocks.
	 *
	 * @param WP_Post $post  Product or variation.
	 * @param string  $field date or modified.
	 * @return int
	 */
	private static function post_time( $post, $field ) {
		$gmt = $post->{"post_{$field}_gmt"};
		return '0000-00-00 00:00:00' === $gmt ? (int) get_post_timestamp( $post, $field ) : (int) strtotime( $gmt . ' UTC' );
	}

	/**
	 * Name of an item that may be gone: its label, or its number.
	 *
	 * @param string $resource Resource.
	 * @param int    $id       ID.
	 * @return string
	 */
	public static function label( $resource, $id ) {
		$item = self::get( $resource, $id );
		return $item ? $item['label'] : '#' . $id;
	}

	/**
	 * Product name as plain text.
	 *
	 * @param WP_Post $post Product or variation.
	 * @return string
	 */
	private static function product_name( $post ) {
		return trim( html_entity_decode( wp_strip_all_tags( $post->post_title ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * CSV columns before and after the reason, the last response and the time of the last attempt.
	 *
	 * @param string $resource Resource.
	 * @return array{0:string[],1:string[]}
	 */
	public static function csv_columns( $resource ) {
		$dates = array( 'date_created_gmt', 'date_modified_gmt' );
		$site  = array( 'date_created_site', 'date_modified_site' );
		if ( 'product' === $resource ) {
			return array( array_merge( array( 'product_id', 'parent_id', 'type', 'sku', 'name', 'status' ), $dates, $site ), array() );
		}
		if ( 'customer' === $resource ) {
			return array( array_merge( array( 'customer_id' ), $dates, $site ), array( 'edit_link' ) );
		}
		return array( array_merge( array( 'order_id', 'order_number', 'status' ), $dates, array( 'total', 'currency' ), $site ), array() );
	}

	/**
	 * CSV values for csv_columns(), or null when the item is gone.
	 *
	 * @param string $resource Resource.
	 * @param int    $id       ID.
	 * @return array{0:array,1:array}|null
	 */
	public static function csv_values( $resource, $id ) {
		$item = self::get( $resource, $id );
		if ( ! $item ) {
			return null;
		}
		$dates = array(
			$item['created'] ? gmdate( 'Y-m-d H:i:s', $item['created'] ) : '',
			$item['modified'] ? gmdate( 'Y-m-d H:i:s', $item['modified'] ) : '',
		);
		$site  = array(
			$item['created'] ? wp_date( 'Y-m-d H:i:s', $item['created'] ) : '',
			$item['modified'] ? wp_date( 'Y-m-d H:i:s', $item['modified'] ) : '',
		);
		if ( 'product' === $resource ) {
			$post    = get_post( $id );
			$product = wc_get_product( $id );
			$type    = $product ? $product->get_type() : '';
			$sku     = (string) get_post_meta( $id, '_sku', true );
			return array( array_merge( array( $id, $post->post_parent, $type, self::csv_text( $sku ), self::csv_text( self::product_name( $post ) ), $post->post_status ), $dates, $site ), array() );
		}
		if ( 'customer' === $resource ) {
			return array( array_merge( array( $id ), $dates, $site ), array( $item['url'] ) );
		}
		$order = wc_get_order( $id );
		return array( array_merge( array( $id, $order->get_order_number(), $order->get_status() ), $dates, array( $order->get_total(), $order->get_currency() ), $site ), array() );
	}

	/**
	 * Free text for a CSV cell: spreadsheets must not read it as a formula.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function csv_text( $text ) {
		return ( '' !== $text && false !== strpos( "=+-@\t\r", $text[0] ) ) ? "'" . $text : $text;
	}

	/**
	 * A text about items of this kind.
	 *
	 * @param string $resource Resource.
	 * @param string $key      Text key.
	 * @return string
	 */
	public static function text( $resource, $key ) {
		$texts = self::texts();
		return $texts[ $key ][ $resource ];
	}

	/**
	 * All texts that name the kind of item.
	 *
	 * @return array<string,array{order:string,product:string,customer:string}>
	 */
	private static function texts() {
		return array(
			'heading'         => array(
				'order'    => __( 'Outages and missed orders', 'hookvigil-for-woocommerce' ),
				'product'  => __( 'Outages and missed products', 'hookvigil-for-woocommerce' ),
				'customer' => __( 'Outages and missed customers', 'hookvigil-for-woocommerce' ),
			),
			'no_outage'       => array(
				'order'    => __( 'If deliveries keep failing or WooCommerce disables this webhook, the outage and the orders it missed appear here.', 'hookvigil-for-woocommerce' ),
				'product'  => __( 'If deliveries keep failing or WooCommerce disables this webhook, the outage and the products it missed appear here.', 'hookvigil-for-woocommerce' ),
				'customer' => __( 'If deliveries keep failing or WooCommerce disables this webhook, the outage and the customers it missed appear here.', 'hookvigil-for-woocommerce' ),
			),
			'none_left'       => array(
				'order'    => __( 'No undelivered orders are left.', 'hookvigil-for-woocommerce' ),
				'product'  => __( 'No undelivered products are left.', 'hookvigil-for-woocommerce' ),
				'customer' => __( 'No undelivered customers are left.', 'hookvigil-for-woocommerce' ),
			),
			'none_affected'   => array(
				'order'    => __( 'No orders were affected.', 'hookvigil-for-woocommerce' ),
				'product'  => __( 'No products were affected.', 'hookvigil-for-woocommerce' ),
				'customer' => __( 'No customers were affected.', 'hookvigil-for-woocommerce' ),
			),
			'first_50'        => array(
				'order'    => __( 'The first 50 orders are shown. The CSV has all of them.', 'hookvigil-for-woocommerce' ),
				'product'  => __( 'The first 50 products are shown. The CSV has all of them.', 'hookvigil-for-woocommerce' ),
				'customer' => __( 'The first 50 customers are shown. The CSV has all of them.', 'hookvigil-for-woocommerce' ),
			),
			'full'            => array(
				/* translators: %s: number of orders */
				'order'    => __( 'The first 50 orders are shown. The list and the CSV stop at %s orders; there may be more.', 'hookvigil-for-woocommerce' ),
				/* translators: %s: number of products */
				'product'  => __( 'The first 50 products are shown. The list and the CSV stop at %s products; there may be more.', 'hookvigil-for-woocommerce' ),
				/* translators: %s: number of customers */
				'customer' => __( 'The first 50 customers are shown. The list and the CSV stop at %s customers; there may be more.', 'hookvigil-for-woocommerce' ),
			),
			'limits_created'  => array(
				'order'    => '',
				'product'  => __( 'Products are found by their publication date: a new product scheduled for later or backdated is not in this list.', 'hookvigil-for-woocommerce' ),
				'customer' => '',
			),
			'limits_updated'  => array(
				'order'    => '',
				'product'  => __( 'Products are found by the date of their last change, which sales and stock changes in WooCommerce move too. Changes written straight to the database, without WooCommerce, are not in this list.', 'hookvigil-for-woocommerce' ),
				'customer' => __( 'Customers are found by the date of their last change. A changed role and changes written straight to the database are not in this list.', 'hookvigil-for-woocommerce' ),
			),
			'send_label'      => array(
				/* translators: %s: order number */
				'order'    => __( 'Send again: order %s', 'hookvigil-for-woocommerce' ),
				/* translators: %s: product name */
				'product'  => __( 'Send again: product %s', 'hookvigil-for-woocommerce' ),
				/* translators: %s: customer number */
				'customer' => __( 'Send again: customer %s', 'hookvigil-for-woocommerce' ),
			),
			'send_title'      => array(
				/* translators: %s: order number */
				'order'    => __( 'Send order %s again?', 'hookvigil-for-woocommerce' ),
				/* translators: %s: product name */
				'product'  => __( 'Send product %s again?', 'hookvigil-for-woocommerce' ),
				/* translators: %s: customer number */
				'customer' => __( 'Send customer %s again?', 'hookvigil-for-woocommerce' ),
			),
			'send_button'     => array(
				/* translators: %s: order number */
				'order'    => __( 'Send order %s again', 'hookvigil-for-woocommerce' ),
				'product'  => __( 'Send this product again', 'hookvigil-for-woocommerce' ),
				/* translators: %s: customer number */
				'customer' => __( 'Send customer %s again', 'hookvigil-for-woocommerce' ),
			),
			'last_failed'     => array(
				/* translators: 1: time difference, 2: order number, 3: error */
				'order'    => __( 'The last order sent by hand through this webhook was not delivered (%1$s ago, order %2$s: %3$s). Make sure the receiver works before you go on.', 'hookvigil-for-woocommerce' ),
				/* translators: 1: time difference, 2: product name, 3: error */
				'product'  => __( 'The last product sent by hand through this webhook was not delivered (%1$s ago, %2$s: %3$s). Make sure the receiver works before you go on.', 'hookvigil-for-woocommerce' ),
				/* translators: 1: time difference, 2: customer number, 3: error */
				'customer' => __( 'The last customer sent by hand through this webhook was not delivered (%1$s ago, customer %2$s: %3$s). Make sure the receiver works before you go on.', 'hookvigil-for-woocommerce' ),
			),
			'duplicate'       => array(
				/* translators: %s: host name */
				'order'    => __( 'If %s already saved this order, for example because it answered too late, sending it again may create it twice. Look for the order there first.', 'hookvigil-for-woocommerce' ),
				/* translators: %s: host name */
				'product'  => __( 'If %s already saved this product, for example because it answered too late, sending it again may create it twice. Look for the product there first.', 'hookvigil-for-woocommerce' ),
				/* translators: %s: host name */
				'customer' => __( 'If %s already saved this customer, for example because it answered too late, sending it again may create it twice. Look for the customer there first.', 'hookvigil-for-woocommerce' ),
			),
			'fact'            => array(
				'order'    => __( 'Order', 'hookvigil-for-woocommerce' ),
				'product'  => __( 'Product', 'hookvigil-for-woocommerce' ),
				'customer' => __( 'Customer', 'hookvigil-for-woocommerce' ),
			),
			'once'            => array(
				'order'    => __( 'The order is sent once, as it is now. If the delivery fails, it is not repeated and no other order is sent.', 'hookvigil-for-woocommerce' ),
				'product'  => __( 'The product is sent once, as it is now. If the delivery fails, it is not repeated and no other product is sent.', 'hookvigil-for-woocommerce' ),
				'customer' => __( 'The customer is sent once, as saved now, with name, email and addresses. If the delivery fails, it is not repeated and no other customer is sent.', 'hookvigil-for-woocommerce' ),
			),
			'stays_disabled'  => array(
				'order'    => __( 'The webhook stays disabled: new orders are not delivered until you re-enable it.', 'hookvigil-for-woocommerce' ),
				'product'  => __( 'The webhook stays disabled: other products are not delivered until you re-enable it.', 'hookvigil-for-woocommerce' ),
				'customer' => __( 'The webhook stays disabled: other customers are not delivered until you re-enable it.', 'hookvigil-for-woocommerce' ),
			),
			'topic'           => array(
				'order'    => __( 'The topic of this webhook is not an order topic any more.', 'hookvigil-for-woocommerce' ),
				'product'  => __( 'The topic of this webhook is not a product topic any more.', 'hookvigil-for-woocommerce' ),
				'customer' => __( 'The topic of this webhook is not a customer topic any more.', 'hookvigil-for-woocommerce' ),
			),
			'done'            => array(
				/* translators: %s: order number */
				'order'    => __( 'Order %s has already been delivered again.', 'hookvigil-for-woocommerce' ),
				/* translators: %s: product name */
				'product'  => __( 'Product %s has already been delivered again.', 'hookvigil-for-woocommerce' ),
				/* translators: %s: customer number */
				'customer' => __( 'Customer %s has already been delivered again.', 'hookvigil-for-woocommerce' ),
			),
			'unlisted'        => array(
				/* translators: %s: order number */
				'order'    => __( 'Order %s is not in this list any more. It may have been delivered meanwhile or deleted.', 'hookvigil-for-woocommerce' ),
				/* translators: %s: product name */
				'product'  => __( 'Product %s is not in this list any more. It may have been delivered meanwhile or deleted.', 'hookvigil-for-woocommerce' ),
				/* translators: %s: customer number */
				'customer' => __( 'Customer %s is not in this list any more. It may have been delivered meanwhile or deleted.', 'hookvigil-for-woocommerce' ),
			),
			'busy'            => array(
				'order'    => __( 'Another order is being sent right now. Wait until its result appears and try again.', 'hookvigil-for-woocommerce' ),
				'product'  => __( 'Another manual delivery is running right now. Wait until its result appears and try again.', 'hookvigil-for-woocommerce' ),
				'customer' => __( 'Another manual delivery is running right now. Wait until its result appears and try again.', 'hookvigil-for-woocommerce' ),
			),
			'unreadable'      => array(
				/* translators: %s: order number */
				'order'    => __( 'WooCommerce could not read order %s for this webhook. Check in WooCommerce that the webhook\'s user may view orders.', 'hookvigil-for-woocommerce' ),
				/* translators: %s: product name */
				'product'  => __( 'WooCommerce could not read product %s for this webhook. Check in WooCommerce that the webhook\'s user may view products.', 'hookvigil-for-woocommerce' ),
				/* translators: %s: customer number */
				'customer' => __( 'WooCommerce could not read customer %s for this webhook. Check in WooCommerce that the webhook\'s user may view customers.', 'hookvigil-for-woocommerce' ),
			),
			'delivered'       => array(
				/* translators: 1: order number, 2: response */
				'order'    => __( 'Order %1$s was delivered again. The receiver answered: %2$s.', 'hookvigil-for-woocommerce' ),
				/* translators: 1: product name, 2: response */
				'product'  => __( 'Product %1$s was delivered again. The receiver answered: %2$s.', 'hookvigil-for-woocommerce' ),
				/* translators: 1: customer number, 2: response */
				'customer' => __( 'Customer %1$s was delivered again. The receiver answered: %2$s.', 'hookvigil-for-woocommerce' ),
			),
			'failed'          => array(
				/* translators: 1: order number, 2: error */
				'order'    => __( 'Order %1$s was not delivered: %2$s. Nothing else was sent and the attempt is not repeated. The status and the failure counter of the webhook did not change.', 'hookvigil-for-woocommerce' ),
				/* translators: 1: product name, 2: error */
				'product'  => __( 'Product %1$s was not delivered: %2$s. Nothing else was sent and the attempt is not repeated. The status and the failure counter of the webhook did not change.', 'hookvigil-for-woocommerce' ),
				/* translators: 1: customer number, 2: error */
				'customer' => __( 'Customer %1$s was not delivered: %2$s. Nothing else was sent and the attempt is not repeated. The status and the failure counter of the webhook did not change.', 'hookvigil-for-woocommerce' ),
			),
			'error'           => array(
				/* translators: %s: order number */
				'order'    => __( 'Order %s could not be sent because of an error on this site. The details are in WooCommerce → Status → Logs, source "hookvigil".', 'hookvigil-for-woocommerce' ),
				/* translators: %s: product name */
				'product'  => __( 'Product %s could not be sent because of an error on this site. The details are in WooCommerce → Status → Logs, source "hookvigil".', 'hookvigil-for-woocommerce' ),
				/* translators: %s: customer number */
				'customer' => __( 'Customer %s could not be sent because of an error on this site. The details are in WooCommerce → Status → Logs, source "hookvigil".', 'hookvigil-for-woocommerce' ),
			),
			'missed_outage'   => array(
				'order'    => __( 'Orders not delivered during the outage', 'hookvigil-for-woocommerce' ),
				'product'  => __( 'Products not delivered during the outage', 'hookvigil-for-woocommerce' ),
				'customer' => __( 'Customers not delivered during the outage', 'hookvigil-for-woocommerce' ),
			),
			'missed_so_far'   => array(
				'order'    => __( 'Orders not delivered so far', 'hookvigil-for-woocommerce' ),
				'product'  => __( 'Products not delivered so far', 'hookvigil-for-woocommerce' ),
				'customer' => __( 'Customers not delivered so far', 'hookvigil-for-woocommerce' ),
			),
			'missed'          => array(
				'order'    => __( 'Orders not delivered', 'hookvigil-for-woocommerce' ),
				'product'  => __( 'Products not delivered', 'hookvigil-for-woocommerce' ),
				'customer' => __( 'Customers not delivered', 'hookvigil-for-woocommerce' ),
			),
			'note_outage'     => array(
				'order'    => __( 'Events from the outage were not sent again. The webhook page lists the affected orders and offers a CSV.', 'hookvigil-for-woocommerce' ),
				'product'  => __( 'Events from the outage were not sent again. The webhook page lists the affected products and offers a CSV.', 'hookvigil-for-woocommerce' ),
				'customer' => __( 'Events from the outage were not sent again. The webhook page lists the affected customers and offers a CSV.', 'hookvigil-for-woocommerce' ),
			),
			'note_failing'    => array(
				'order'    => __( 'WooCommerce does not repeat failed deliveries. The webhook page lists the affected orders and offers a CSV.', 'hookvigil-for-woocommerce' ),
				'product'  => __( 'WooCommerce does not repeat failed deliveries. The webhook page lists the affected products and offers a CSV.', 'hookvigil-for-woocommerce' ),
				'customer' => __( 'WooCommerce does not repeat failed deliveries. The webhook page lists the affected customers and offers a CSV.', 'hookvigil-for-woocommerce' ),
			),
		);
	}

	/**
	 * A text with a number of items: undelivered, other_failed or more.
	 *
	 * @param string $resource Resource.
	 * @param string $key      Text key.
	 * @param int    $count    Number of items.
	 * @param string $label    The number as shown.
	 * @return string
	 */
	public static function count_text( $resource, $key, $count, $label ) {
		$texts = array(
			'undelivered'  => array(
				/* translators: %s: number of orders */
				'order'    => _n( '%s order was not delivered to this webhook:', '%s orders were not delivered to this webhook:', $count, 'hookvigil-for-woocommerce' ),
				/* translators: %s: number of products */
				'product'  => _n( '%s product was not delivered to this webhook:', '%s products were not delivered to this webhook:', $count, 'hookvigil-for-woocommerce' ),
				/* translators: %s: number of customers */
				'customer' => _n( '%s customer was not delivered to this webhook:', '%s customers were not delivered to this webhook:', $count, 'hookvigil-for-woocommerce' ),
			),
			'other_failed' => array(
				/* translators: %s: number of orders */
				'order'    => _n( 'The last delivery of %s order failed outside the outages above:', 'The last delivery of %s orders failed outside the outages above:', $count, 'hookvigil-for-woocommerce' ),
				/* translators: %s: number of products */
				'product'  => _n( 'The last delivery of %s product failed outside the outages above:', 'The last delivery of %s products failed outside the outages above:', $count, 'hookvigil-for-woocommerce' ),
				/* translators: %s: number of customers */
				'customer' => _n( 'The last delivery of %s customer failed outside the outages above:', 'The last delivery of %s customers failed outside the outages above:', $count, 'hookvigil-for-woocommerce' ),
			),
			'more'         => array(
				/* translators: %s: number of orders */
				'order'    => _n( 'Show %s more order', 'Show %s more orders', $count, 'hookvigil-for-woocommerce' ),
				/* translators: %s: number of products */
				'product'  => _n( 'Show %s more product', 'Show %s more products', $count, 'hookvigil-for-woocommerce' ),
				/* translators: %s: number of customers */
				'customer' => _n( 'Show %s more customer', 'Show %s more customers', $count, 'hookvigil-for-woocommerce' ),
			),
		);
		return sprintf( $texts[ $key ][ $resource ], $label );
	}
}
