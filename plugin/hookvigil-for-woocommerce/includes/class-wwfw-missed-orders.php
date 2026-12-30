<?php
/**
 * Orders, products and customers a webhook did not deliver.
 *
 * @package Hookvigil
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns an outage into a list of items: those whose delivery failed and those created or changed while the webhook
 * was disabled. The topic decides whether the items are orders, products or customers (WWFW_Items). Stores IDs only.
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
	 * Whether the missed items of a topic can be listed.
	 *
	 * @param string $topic Webhook topic.
	 * @return bool
	 */
	public static function supports( $topic ) {
		return '' !== WWFW_Items::resource( $topic );
	}

	/**
	 * All items of an outage, failed deliveries first.
	 *
	 * @param array $incident Incident.
	 * @return int[]
	 */
	public static function order_ids( array $incident ) {
		$orders = self::collect( $incident );
		return array_merge( array_keys( $orders['failed'] ), $orders['skipped'] );
	}

	/**
	 * Items of an outage by reason.
	 *
	 * @param array $incident Incident of type webhook_disabled or webhook_failing.
	 * @return array{failed:array<int,array{0:string,1:int}>,skipped:int[],resent:array<int,int>} `failed` maps the
	 *         ID to the last response code and the time of the last attempt; `skipped` lists items created (created
	 *         topics) or changed (updated topics) while the webhook was disabled; `resent` maps items delivered again
	 *         by hand to the time of that delivery.
	 */
	public static function collect( array $incident ) {
		if ( ! self::supports( $incident['topic'] ) ) {
			return array(
				'failed'  => array(),
				'skipped' => array(),
				'resent'  => array(),
			);
		}

		$resource = WWFW_Items::resource( $incident['topic'] );
		$resent   = empty( $incident['resent'] ) ? array() : $incident['resent'];
		$failed   = self::existing( $resource, self::failed( $incident ) );
		$skipped  = array();
		if ( 'webhook_failing' !== $incident['type'] ) {
			$skipped = array_values( array_diff( self::changed_while_disabled( $incident ), array_keys( $failed ) ) );
			$skipped = array_values( array_diff( $skipped, self::up_to_date( $resent, $skipped, $incident['topic'] ) ) );
		}

		return array(
			'failed'  => $failed,
			'skipped' => array_slice( $skipped, 0, max( 0, self::LIMIT - count( $failed ) ) ),
			'resent'  => self::existing( $resource, array_diff_key( $resent, $failed, array_flip( $skipped ) ) ),
		);
	}

	/**
	 * Items delivered again by hand that have not changed since. For created topics one delivery is enough.
	 *
	 * @param array<int,int> $resent  ID => time of the manual delivery.
	 * @param int[]          $skipped Items to look at.
	 * @param string         $topic   Webhook topic.
	 * @return int[]
	 */
	private static function up_to_date( array $resent, array $skipped, $topic ) {
		$ids      = array_values( array_intersect( array_keys( $resent ), $skipped ) );
		$resource = WWFW_Items::resource( $topic );
		if ( "{$resource}.updated" !== $topic ) {
			return $ids;
		}
		return array_filter(
			$ids,
			static function ( $id ) use ( $resent, $resource ) {
				$item = WWFW_Items::get( $resource, $id );
				return ! $item || $item['modified'] <= $resent[ $id ];
			}
		);
	}

	/**
	 * Resource of the current topic of a webhook.
	 *
	 * @param int $webhook_id Webhook ID.
	 * @return string order, product, customer or ''.
	 */
	public static function webhook_resource( $webhook_id ) {
		$webhook = wc_get_webhook( $webhook_id );
		return $webhook ? WWFW_Items::resource( $webhook->get_topic() ) : '';
	}

	/**
	 * Key of the marks of manual deliveries outside any outage. Orders keep the plain webhook ID of 0.5.0.
	 *
	 * @param int    $webhook_id Webhook ID.
	 * @param string $resource   Resource.
	 * @return int|string
	 */
	public static function marks_key( $webhook_id, $resource ) {
		return 'order' === $resource ? (int) $webhook_id : (int) $webhook_id . ':' . $resource;
	}

	/**
	 * Items outside any outage that were delivered again by hand, for as long as the delivery history is kept.
	 *
	 * @param int   $webhook_id Webhook ID.
	 * @param int[] $listed     Items listed as not delivered.
	 * @return array<int,int> ID => time of the manual delivery.
	 */
	public static function other_resent( $webhook_id, array $listed ) {
		$resource = self::webhook_resource( $webhook_id );
		if ( '' === $resource ) {
			return array();
		}
		$marks  = WWFW_Plugin::state( 'resent_other' );
		$key    = self::marks_key( $webhook_id, $resource );
		$items  = ( is_array( $marks ) && ! empty( $marks[ $key ] ) ) ? $marks[ $key ] : array();
		$cutoff = time() - (int) WWFW_Settings::get( 'retention_days' ) * DAY_IN_SECONDS;
		$items  = array_filter(
			$items,
			static function ( $time ) use ( $cutoff ) {
				return $time >= $cutoff;
			}
		);
		return self::existing( $resource, array_diff_key( $items, array_flip( $listed ) ) );
	}

	/**
	 * Items whose last delivery failed and which no outage shown for the webhook lists.
	 *
	 * @param int   $webhook_id Webhook ID.
	 * @param int[] $listed     IDs listed in outages.
	 * @return array<int,array{0:string,1:int}>
	 */
	public static function other_failed( $webhook_id, array $listed ) {
		$resource = self::webhook_resource( $webhook_id );
		if ( '' === $resource ) {
			return array();
		}
		$failed = WWFW_Delivery_Log::failed_resources( $webhook_id, $resource, 0, 0, 0, 0, self::LIMIT + count( $listed ) );
		$failed = array_diff_key( $failed, array_flip( $listed ) );
		return self::existing( $resource, array_slice( $failed, 0, self::LIMIT, true ) );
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
	 * Failed deliveries of an outage: those kept earlier plus those in the log, without items delivered later.
	 *
	 * @param array $incident Incident.
	 * @return array<int,array{0:string,1:int}>
	 */
	private static function failed( array $incident ) {
		$webhook_id = (int) $incident['webhook_id'];
		$resource   = WWFW_Items::resource( $incident['topic'] );
		$range      = self::range( $incident );
		$in_log     = WWFW_Delivery_Log::failed_resources( $webhook_id, $resource, $range['since'], $range['first_row'], $range['last_row'], $range['until'], self::LIMIT );
		$kept       = empty( $incident['lost'] ) ? array() : array_diff_key( $incident['lost'], $in_log );
		if ( $kept ) {
			// A kept item has no failure left in the log, or was delivered since: any success now in the log is newer.
			$kept = array_diff_key( $kept, array_flip( WWFW_Delivery_Log::delivered_resources( $webhook_id, $resource, array_keys( $kept ) ) ) );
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
	 * Items created (created topics) or changed (updated topics) while the webhook was disabled.
	 *
	 * @param array $incident Incident.
	 * @return int[]
	 */
	private static function changed_while_disabled( array $incident ) {
		$end = empty( $incident['closed_at'] ) ? time() : (int) $incident['closed_at'];
		return WWFW_Items::changed( $incident['topic'], (int) $incident['opened_at'], $end, self::LIMIT );
	}

	/**
	 * Keep only items that still exist and are not in the trash.
	 *
	 * @param string $resource Resource.
	 * @param array  $items    ID => details.
	 * @return array
	 */
	private static function existing( $resource, array $items ) {
		return $items ? array_intersect_key( $items, array_flip( WWFW_Items::existing( $resource, array_keys( $items ) ) ) ) : array();
	}

	/**
	 * Stream a CSV of an outage to the browser.
	 *
	 * @param array $incident Incident.
	 */
	public static function output_csv( array $incident ) {
		$resource = WWFW_Items::resource( $incident['topic'] );
		self::stream_csv(
			sprintf( 'missed-%ss-webhook-%d-%s', $resource, (int) $incident['webhook_id'], gmdate( 'Ymd-His', (int) $incident['opened_at'] ) ),
			$resource,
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
			sprintf( 'failed-deliveries-webhook-%d-%s', (int) $webhook_id, gmdate( 'Ymd-His' ) ),
			self::webhook_resource( $webhook_id ),
			array(
				'failed'  => self::other_failed( $webhook_id, self::listed( $webhook_id ) ),
				'skipped' => array(),
			)
		);
	}

	/**
	 * Items listed in the outages shown for a webhook, of the kind its topic has now.
	 *
	 * @param int $webhook_id Webhook ID.
	 * @return int[]
	 */
	public static function listed( $webhook_id ) {
		$listed   = array();
		$resource = self::webhook_resource( $webhook_id );
		foreach ( array_slice( WWFW_Incidents::for_webhook( $webhook_id ), 0, self::SHOWN ) as $incident ) {
			if ( WWFW_Items::resource( $incident['topic'] ) === $resource ) {
				$listed = array_merge( $listed, self::order_ids( $incident ) );
			}
		}
		return array_values( array_unique( $listed ) );
	}

	/**
	 * File name of a CSV: a list cut at the limit says so.
	 *
	 * @param string $name  File name without extension.
	 * @param int    $count Number of rows.
	 * @return string
	 */
	public static function csv_name( $name, $count ) {
		return $name . ( $count >= self::LIMIT ? '-first-' . self::LIMIT : '' ) . '.csv';
	}

	/**
	 * Send the CSV.
	 *
	 * @param string $filename File name without extension.
	 * @param string $resource Resource.
	 * @param array  $items    Result of collect().
	 */
	private static function stream_csv( $filename, $resource, array $items ) {
		$ids = array_merge( array_keys( $items['failed'] ), $items['skipped'] );
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=' . self::csv_name( $filename, count( $ids ) ) );

		$out     = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming download.
		$columns = WWFW_Items::csv_columns( $resource );
		self::csv_row( $out, array_merge( $columns[0], array( 'reason', 'last_response', 'last_attempt_gmt' ), $columns[1] ) );
		foreach ( $ids as $id ) {
			$values = WWFW_Items::csv_values( $resource, $id );
			if ( ! $values ) {
				continue;
			}
			$attempt = isset( $items['failed'][ $id ] ) ? $items['failed'][ $id ] : null;
			$why     = array(
				$attempt ? 'delivery_failed' : 'webhook_disabled',
				$attempt ? $attempt[0] : '',
				$attempt ? gmdate( 'Y-m-d H:i:s', $attempt[1] ) : '',
			);
			self::csv_row( $out, array_merge( $values[0], $why, $values[1] ) );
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
