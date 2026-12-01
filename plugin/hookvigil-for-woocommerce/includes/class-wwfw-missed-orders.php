<?php
/**
 * Orders a webhook did not deliver.
 *
 * @package Hookvigil
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns an outage into a list of orders: those whose delivery failed and those created or changed while
 * the webhook was disabled. Reads the delivery log and WooCommerce orders; stores order IDs only.
 */
class WWFW_Missed_Orders {

	const LIMIT = 1000;

	/**
	 * Number of outages shown on the webhook page.
	 */
	const SHOWN = 20;

	/**
	 * Incident key prefix of the failed deliveries outside any outage.
	 */
	const OTHER_PREFIX = 'failed_deliveries:';

	/**
	 * Whether a topic is an order topic this class can resolve.
	 *
	 * @param string $topic Webhook topic.
	 * @return bool
	 */
	public static function supports( $topic ) {
		return in_array( $topic, array( 'order.created', 'order.updated' ), true );
	}

	/**
	 * All orders of an outage, failed deliveries first.
	 *
	 * @param array $incident Incident.
	 * @return int[]
	 */
	public static function order_ids( array $incident ) {
		$orders = self::collect( $incident );
		return array_merge( array_keys( $orders['failed'] ), $orders['skipped'] );
	}

	/**
	 * Orders of an outage by reason.
	 *
	 * @param array $incident Incident of type webhook_disabled or webhook_failing.
	 * @return array{failed:array<int,array{0:string,1:int}>,skipped:int[],resent:array<int,int>} `failed` maps the order
	 *         ID to the last response code and the time of the last attempt; `skipped` lists orders created
	 *         (order.created) or changed (order.updated) while the webhook was disabled; `resent` maps orders
	 *         delivered again by hand to the time of that delivery.
	 */
	public static function collect( array $incident ) {
		if ( ! self::supports( $incident['topic'] ) ) {
			return array(
				'failed'  => array(),
				'skipped' => array(),
				'resent'  => array(),
			);
		}

		$resent  = empty( $incident['resent'] ) ? array() : $incident['resent'];
		$failed  = self::existing( self::failed( $incident ) );
		$skipped = array();
		if ( 'webhook_failing' !== $incident['type'] ) {
			$skipped = array_values( array_diff( self::changed_while_disabled( $incident ), array_keys( $failed ) ) );
			$skipped = array_values( array_diff( $skipped, self::up_to_date( $resent, $skipped, $incident['topic'] ) ) );
		}

		return array(
			'failed'  => $failed,
			'skipped' => array_slice( $skipped, 0, max( 0, self::LIMIT - count( $failed ) ) ),
			'resent'  => self::existing( array_diff_key( $resent, $failed, array_flip( $skipped ) ) ),
		);
	}

	/**
	 * Orders delivered again by hand that have not changed since. For order.created one delivery is enough.
	 *
	 * @param array<int,int> $resent  Order ID => time of the manual delivery.
	 * @param int[]          $skipped Orders to look at.
	 * @param string         $topic   Webhook topic.
	 * @return int[]
	 */
	private static function up_to_date( array $resent, array $skipped, $topic ) {
		$ids = array_values( array_intersect( array_keys( $resent ), $skipped ) );
		if ( 'order.updated' !== $topic ) {
			return $ids;
		}
		return array_filter(
			$ids,
			static function ( $id ) use ( $resent ) {
				$order    = wc_get_order( $id );
				$modified = $order ? $order->get_date_modified() : null;
				return ! $modified || $modified->getTimestamp() <= $resent[ $id ];
			}
		);
	}

	/**
	 * Orders outside any outage that were delivered again by hand, for as long as the delivery history is kept.
	 *
	 * @param int   $webhook_id Webhook ID.
	 * @param int[] $listed     Orders listed as not delivered.
	 * @return array<int,int> Order ID => time of the manual delivery.
	 */
	public static function other_resent( $webhook_id, array $listed ) {
		$marks  = WWFW_Plugin::state( 'resent_other' );
		$orders = ( is_array( $marks ) && ! empty( $marks[ $webhook_id ] ) ) ? $marks[ $webhook_id ] : array();
		$cutoff = time() - (int) WWFW_Settings::get( 'retention_days' ) * DAY_IN_SECONDS;
		$orders = array_filter(
			$orders,
			static function ( $time ) use ( $cutoff ) {
				return $time >= $cutoff;
			}
		);
		return self::existing( array_diff_key( $orders, array_flip( $listed ) ) );
	}

	/**
	 * Orders whose last delivery failed and which no outage shown for the webhook lists.
	 *
	 * @param int   $webhook_id Webhook ID.
	 * @param int[] $listed     Order IDs listed in outages.
	 * @return array<int,array{0:string,1:int}>
	 */
	public static function other_failed( $webhook_id, array $listed ) {
		$failed = WWFW_Delivery_Log::failed_resources( $webhook_id, 0, 0, 0, 0, self::LIMIT + count( $listed ) );
		$failed = array_diff_key( $failed, array_flip( $listed ) );
		return self::existing( array_slice( $failed, 0, self::LIMIT, true ) );
	}

	/**
	 * Store the failed deliveries of every shown outage in the outage itself, so its list stays complete after
	 * the delivery history is pruned. Runs before pruning.
	 */
	public static function keep_before_prune() {
		foreach ( WWFW_Incidents::all() as $incident ) {
			if ( empty( $incident['webhook_id'] ) || ! self::supports( $incident['topic'] ) ) {
				continue;
			}
			$lost = self::failed( $incident );
			$kept = isset( $incident['lost'] ) ? $incident['lost'] : array();
			if ( $lost !== $kept ) {
				WWFW_Incidents::update( $incident['key'], $incident['opened_at'], array( 'lost' => $lost ) );
			}
		}
	}

	/**
	 * Failed deliveries of an outage: those kept earlier plus those in the log, without orders delivered later.
	 *
	 * @param array $incident Incident.
	 * @return array<int,array{0:string,1:int}>
	 */
	private static function failed( array $incident ) {
		$webhook_id = (int) $incident['webhook_id'];
		$range      = self::range( $incident );
		$in_log     = WWFW_Delivery_Log::failed_resources( $webhook_id, $range['since'], $range['first_row'], $range['last_row'], $range['until'], self::LIMIT );
		$kept       = empty( $incident['lost'] ) ? array() : array_diff_key( $incident['lost'], $in_log );
		if ( $kept ) {
			// A kept order has no failure left in the log, or was delivered since: any success now in the log is newer.
			$kept = array_diff_key( $kept, array_flip( WWFW_Delivery_Log::delivered_resources( $webhook_id, array_keys( $kept ) ) ) );
		}
		return array_slice( $kept + $in_log, 0, self::LIMIT, true );
	}

	/**
	 * Part of the delivery log that belongs to an outage.
	 *
	 * @param array $incident Incident.
	 * @return array{since:int,first_row:int,last_row:int,until:int}
	 */
	private static function range( array $incident ) {
		$opened = (int) $incident['opened_at'];
		$closed = (int) $incident['closed_at'];
		$last   = isset( $incident['last_row'] ) ? (int) $incident['last_row'] : 0;

		if ( isset( $incident['first_row'] ) ) {
			$first = (int) $incident['first_row'];
			$since = empty( $incident['failing_since'] ) ? $opened : (int) $incident['failing_since'];
		} else {
			// Recorded by a version before 0.4.0: look the streak up.
			$streak = WWFW_Delivery_Log::streak( (int) $incident['webhook_id'], WWFW_Incidents::previous_end( $incident ), $opened );
			$first  = $streak['first_row'];
			$since  = $streak['length'] ? min( $streak['since'], $opened ) : $opened;
		}

		return array(
			'since'     => $since,
			'first_row' => $first,
			'last_row'  => $last,
			'until'     => ( $closed && ! $last ) ? $closed : 0,
		);
	}

	/**
	 * Orders created (order.created) or changed (order.updated) while the webhook was disabled.
	 *
	 * @param array $incident Incident.
	 * @return int[]
	 */
	private static function changed_while_disabled( array $incident ) {
		$start = (int) $incident['opened_at'];
		$end   = empty( $incident['closed_at'] ) ? time() : (int) $incident['closed_at'];
		$field = ( 'order.created' === $incident['topic'] ) ? 'date_created' : 'date_modified';

		$ids = wc_get_orders(
			array(
				$field    => $start . '...' . $end,
				'limit'   => self::LIMIT,
				'orderby' => 'date',
				'order'   => 'ASC',
				'return'  => 'ids',
				'type'    => 'shop_order',
				'status'  => self::statuses(),
			)
		);

		return array_map( 'absint', is_array( $ids ) ? $ids : array() );
	}

	/**
	 * Keep only orders that still exist and are not in the trash.
	 *
	 * @param array $failed Order ID => details.
	 * @return array
	 */
	private static function existing( array $failed ) {
		$found = array();
		foreach ( array_chunk( array_keys( $failed ), 200 ) as $chunk ) {
			$ids   = wc_get_orders(
				array(
					'post__in' => $chunk,
					'limit'    => count( $chunk ),
					'return'   => 'ids',
					'type'     => 'shop_order',
					'status'   => self::statuses(),
				)
			);
			$found = array_merge( $found, array_map( 'absint', is_array( $ids ) ? $ids : array() ) );
		}
		return array_intersect_key( $failed, array_flip( $found ) );
	}

	/**
	 * Order statuses without unfinished carts: WooCommerce sends no webhook for checkout drafts.
	 *
	 * @return string[]
	 */
	private static function statuses() {
		return array_values( array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft', 'wc-auto-draft' ) ) );
	}

	/**
	 * Stream a CSV of an outage to the browser.
	 *
	 * @param array $incident Incident.
	 */
	public static function output_csv( array $incident ) {
		self::stream_csv(
			sprintf( 'missed-orders-webhook-%d-%s.csv', (int) $incident['webhook_id'], gmdate( 'Ymd-His', (int) $incident['opened_at'] ) ),
			self::collect( $incident )
		);
	}

	/**
	 * Stream a CSV of the failed deliveries outside any outage.
	 *
	 * @param int $webhook_id Webhook ID.
	 */
	public static function output_other_csv( $webhook_id ) {
		self::stream_csv(
			sprintf( 'failed-deliveries-webhook-%d-%s.csv', (int) $webhook_id, gmdate( 'Ymd-His' ) ),
			array(
				'failed'  => self::other_failed( $webhook_id, self::listed( $webhook_id ) ),
				'skipped' => array(),
			)
		);
	}

	/**
	 * Orders listed in the outages shown for a webhook.
	 *
	 * @param int $webhook_id Webhook ID.
	 * @return int[]
	 */
	public static function listed( $webhook_id ) {
		$listed = array();
		foreach ( array_slice( WWFW_Incidents::for_webhook( $webhook_id ), 0, self::SHOWN ) as $incident ) {
			$listed = array_merge( $listed, self::order_ids( $incident ) );
		}
		return array_values( array_unique( $listed ) );
	}

	/**
	 * Send the CSV.
	 *
	 * @param string $filename File name.
	 * @param array  $orders   Result of collect().
	 */
	private static function stream_csv( $filename, array $orders ) {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . $filename );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming download.
		self::csv_row( $out, array( 'order_id', 'order_number', 'status', 'date_created_gmt', 'date_modified_gmt', 'total', 'currency', 'date_created_site', 'date_modified_site', 'reason', 'last_response', 'last_attempt_gmt' ) );
		foreach ( array_merge( array_keys( $orders['failed'] ), $orders['skipped'] ) as $order_id ) {
			$order = wc_get_order( $order_id );
			if ( ! $order ) {
				continue;
			}
			$created  = $order->get_date_created();
			$modified = $order->get_date_modified();
			$attempt  = isset( $orders['failed'][ $order_id ] ) ? $orders['failed'][ $order_id ] : null;
			self::csv_row(
				$out,
				array(
					$order_id,
					$order->get_order_number(),
					$order->get_status(),
					$created ? gmdate( 'Y-m-d H:i:s', $created->getTimestamp() ) : '',
					$modified ? gmdate( 'Y-m-d H:i:s', $modified->getTimestamp() ) : '',
					$order->get_total(),
					$order->get_currency(),
					$created ? wp_date( 'Y-m-d H:i:s', $created->getTimestamp() ) : '',
					$modified ? wp_date( 'Y-m-d H:i:s', $modified->getTimestamp() ) : '',
					$attempt ? 'delivery_failed' : 'webhook_disabled',
					$attempt ? $attempt[0] : '',
					$attempt ? gmdate( 'Y-m-d H:i:s', $attempt[1] ) : '',
				)
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streaming download.
	}

	/**
	 * Write one RFC 4180 CSV row. Passing every argument keeps PHP 8.4+ free of the fputcsv() escape deprecation.
	 *
	 * @param resource $out Output stream.
	 * @param array    $row Row values.
	 */
	private static function csv_row( $out, array $row ) {
		fputcsv( $out, $row, ',', '"', '' );
	}
}
