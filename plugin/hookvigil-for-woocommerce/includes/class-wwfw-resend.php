<?php
/**
 * Manual re-sending of one missed order, product or customer.
 *
 * @package Hookvigil
 */

defined( 'ABSPATH' ) || exit;

/**
 * Sends one listed item once more through the webhook itself. One click is one delivery: nothing is repeated and
 * no other item follows. A failed attempt leaves the webhook as it was.
 */
class WWFW_Resend {

	const LOCK         = 'wwfw_resend';
	const LOCK_SECONDS = 120;
	const RESULT_META  = 'wwfw_resend_result';

	/**
	 * How long a failed attempt is shown before the next one, in seconds.
	 */
	const FAILURE_SHOWN = 600;

	/**
	 * Whether a manual delivery is running in this request.
	 *
	 * @var bool
	 */
	private static $running = false;

	/**
	 * Whether a manual delivery is running in this request.
	 *
	 * @return bool
	 */
	public static function running() {
		return self::$running;
	}

	/**
	 * Items of an outage, or of the failed deliveries outside any outage, of this webhook.
	 *
	 * @param int    $webhook_id Webhook ID.
	 * @param string $key        Incident key, or the key of the other failed deliveries.
	 * @param int    $opened     Opening time of the incident.
	 * @return array{failed:array,skipped:int[],resent:array<int,int>,topic:string,resource:string}|null
	 */
	public static function orders( $webhook_id, $key, $opened ) {
		if ( WWFW_Missed_Orders::OTHER_PREFIX . (int) $webhook_id === $key ) {
			$webhook = wc_get_webhook( $webhook_id );
			$listed  = WWFW_Missed_Orders::listed( $webhook_id );
			$failed  = WWFW_Missed_Orders::other_failed( $webhook_id, $listed );
			$topic   = $webhook ? $webhook->get_topic() : '';
			return array(
				'failed'   => $failed,
				'skipped'  => array(),
				'resent'   => WWFW_Missed_Orders::other_resent( $webhook_id, array_merge( $listed, array_keys( $failed ) ) ),
				'topic'    => $topic,
				'resource' => WWFW_Items::resource( $topic ),
			);
		}
		$incident = WWFW_Incidents::find( $key, $opened );
		if ( ! $incident || (int) $incident['webhook_id'] !== (int) $webhook_id ) {
			return null;
		}
		return array_merge(
			WWFW_Missed_Orders::collect( $incident ),
			array(
				'topic'    => $incident['topic'],
				'resource' => WWFW_Items::resource( $incident['topic'] ),
			)
		);
	}

	/**
	 * Whether items of a kind can be sent again through this webhook.
	 *
	 * @param WC_Webhook|null|false $webhook  Webhook.
	 * @param string                $resource Resource of the listed items.
	 * @return string Empty, or the reason: no_webhook, topic, paused.
	 */
	public static function webhook_refusal( $webhook, $resource = 'order' ) {
		if ( ! $webhook ) {
			return 'no_webhook';
		}
		if ( '' === $resource || WWFW_Items::resource( $webhook->get_topic() ) !== $resource ) {
			return 'topic';
		}
		return 'paused' === $webhook->get_status() ? 'paused' : '';
	}

	/**
	 * Why an item cannot be sent again now.
	 *
	 * @param WC_Webhook|null|false $webhook  Webhook.
	 * @param int                   $order_id ID of the order, product or customer.
	 * @param string                $key      Incident key.
	 * @param int                   $opened   Opening time of the incident.
	 * @param string                $resource Resource the user was shown.
	 * @return string Empty, or the reason: no_webhook, topic, paused, done, unlisted, held.
	 */
	public static function refusal( $webhook, $order_id, $key, $opened, $resource = 'order' ) {
		$refusal = self::webhook_refusal( $webhook, $resource );
		if ( '' !== $refusal ) {
			return $refusal;
		}
		$orders = self::orders( (int) $webhook->get_id(), $key, $opened );
		if ( $orders && $orders['resource'] !== $resource ) {
			// The same number can be an order and a product: never send the one the user did not see.
			return 'topic';
		}
		if ( $orders && isset( $orders['resent'][ $order_id ] ) ) {
			return 'done';
		}
		if ( ! $orders || ( ! isset( $orders['failed'][ $order_id ] ) && ! in_array( $order_id, $orders['skipped'], true ) ) ) {
			return 'unlisted';
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound, WooCommerce.Commenting.CommentHooks.MissingHookComment -- WooCommerce core filter: another plugin may deliver or block by itself.
		return apply_filters( 'woocommerce_webhook_should_deliver', true, $webhook, $order_id ) ? '' : 'held';
	}

	/**
	 * Send one item again.
	 *
	 * @param int    $webhook_id Webhook ID.
	 * @param int    $order_id   ID of the order, product or customer.
	 * @param string $key        Incident key.
	 * @param int    $opened     Opening time of the incident.
	 * @param string $resource   Resource the user confirmed: order, product or customer.
	 * @return array{kind:string,code:string} kind: delivered, failed, unreadable, error, busy or a reason of refusal().
	 */
	public static function send( $webhook_id, $order_id, $key, $opened, $resource = 'order' ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		if ( ! WP_Upgrader::create_lock( self::LOCK, self::LOCK_SECONDS ) ) {
			return self::result( 'busy' );
		}
		try {
			$webhook = wc_get_webhook( $webhook_id );
			$refusal = self::refusal( $webhook, $order_id, $key, $opened, $resource );
			return '' === $refusal ? self::deliver( $webhook, $order_id, $key, $opened, $resource ) : self::result( $refusal );
		} catch ( Throwable $e ) {
			WWFW_Plugin::log_error( 'resend', $e );
			return self::result( 'error' );
		} finally {
			WP_Upgrader::release_lock( self::LOCK );
		}
	}

	/**
	 * Deliver once and record the result.
	 *
	 * @param WC_Webhook $webhook  Webhook.
	 * @param int        $order_id ID of the order, product or customer.
	 * @param string     $key      Incident key.
	 * @param int        $opened   Opening time of the incident.
	 * @param string     $resource Resource.
	 * @return array{kind:string,code:string}
	 */
	private static function deliver( $webhook, $order_id, $key, $opened, $resource ) {
		$webhook_id = (int) $webhook->get_id();
		$user_id    = get_current_user_id();
		$started    = time();
		$answer     = null;
		$unreadable = false;

		$listen = static function ( $http_args, $response, $duration, $arg, $id ) use ( &$answer, $webhook_id ) {
			if ( (int) $id === $webhook_id ) {
				$answer = WWFW_Delivery_Log::answer( $response );
			}
		};
		// WooCommerce puts the error text into the body when the webhook's user may not read the item.
		$guard = static function ( $payload ) use ( &$unreadable ) {
			if ( is_array( $payload ) && isset( $payload['code'], $payload['message'] ) && ! isset( $payload['id'] ) ) {
				$unreadable = true;
				throw new RuntimeException( 'WooCommerce returned an error instead of the item.' );
			}
			return $payload;
		};
		// A manual attempt never makes WooCommerce disable the webhook.
		$no_limit = static function () {
			return PHP_INT_MAX;
		};

		add_action( 'woocommerce_webhook_delivery', $listen, PHP_INT_MIN, 5 );
		add_filter( 'woocommerce_webhook_payload', $guard, PHP_INT_MIN );
		add_filter( 'woocommerce_max_webhook_delivery_failures', $no_limit, PHP_INT_MAX );
		self::$running = true;
		try {
			$webhook->deliver( $order_id );
		} catch ( Throwable $e ) {
			WWFW_Plugin::log_error( 'resend', $e );
		} finally {
			self::$running = false;
			remove_action( 'woocommerce_webhook_delivery', $listen, PHP_INT_MIN );
			remove_filter( 'woocommerce_webhook_payload', $guard, PHP_INT_MIN );
			remove_filter( 'woocommerce_max_webhook_delivery_failures', $no_limit, PHP_INT_MAX );
			wp_set_current_user( $user_id );
		}

		if ( null === $answer ) {
			return self::result( $unreadable ? 'unreadable' : 'error' );
		}
		if ( $answer['success'] ) {
			self::record_success( $webhook_id, $order_id, $key, $opened, $started, $resource );
		} else {
			self::record_failure( $webhook_id, $order_id, $answer['code'], $resource );
		}
		$kind = $answer['success'] ? 'delivered' : 'failed';

		/**
		 * Fires after an item was sent again by hand: wwfw_order_resent, wwfw_product_resent, wwfw_customer_resent.
		 *
		 * @param int    $webhook_id Webhook ID.
		 * @param int    $order_id   ID of the order, product or customer.
		 * @param string $kind       delivered|failed.
		 * @param string $code       HTTP status or error code.
		 */
		do_action( "wwfw_{$resource}_resent", $webhook_id, $order_id, $kind, $answer['code'] );

		return self::result( $kind, $answer['code'] );
	}

	/**
	 * Mark the item as delivered again.
	 *
	 * @param int    $webhook_id Webhook ID.
	 * @param int    $order_id   ID of the order, product or customer.
	 * @param string $key        Incident key.
	 * @param int    $opened     Opening time of the incident.
	 * @param int    $time       Time of the delivery.
	 * @param string $resource   Resource.
	 */
	private static function record_success( $webhook_id, $order_id, $key, $opened, $time, $resource ) {
		$incident = WWFW_Incidents::find( $key, $opened );
		$failures = self::state( 'resend_failed' );
		unset( $failures[ $webhook_id ] );
		$state = array( 'resend_failed' => $failures );
		if ( $incident ) {
			$resent              = empty( $incident['resent'] ) ? array() : $incident['resent'];
			$resent[ $order_id ] = $time;
			WWFW_Incidents::update( $key, $opened, array( 'resent' => $resent ) );
		} else {
			$marks                 = WWFW_Missed_Orders::marks_key( $webhook_id, $resource );
			$state['resent_other'] = self::state( 'resent_other' );

			$state['resent_other'][ $marks ][ $order_id ] = $time;
		}
		WWFW_Plugin::update_state( $state );
	}

	/**
	 * Remember the failed attempt and take it out of WooCommerce's failure counter.
	 *
	 * @param int    $webhook_id Webhook ID.
	 * @param int    $order_id   ID of the order, product or customer.
	 * @param string $code       HTTP status or error code.
	 * @param string $resource   Resource.
	 */
	private static function record_failure( $webhook_id, $order_id, $code, $resource ) {
		$webhook = wc_get_webhook( $webhook_id );
		if ( $webhook && (int) $webhook->get_failure_count() > 0 ) {
			$webhook->set_failure_count( (int) $webhook->get_failure_count() - 1 );
			$webhook->save();
		}
		$failures                = self::state( 'resend_failed' );
		$failures[ $webhook_id ] = array( (int) $order_id, $code, time(), $resource );
		WWFW_Plugin::update_state( array( 'resend_failed' => $failures ) );
	}

	/**
	 * The last failed attempt of a webhook, if it is recent and nothing was delivered by hand since.
	 *
	 * @param int $webhook_id Webhook ID.
	 * @return array|null [ ID, code, time, resource ].
	 */
	public static function last_failure( $webhook_id ) {
		$failures = self::state( 'resend_failed' );
		if ( empty( $failures[ $webhook_id ] ) || $failures[ $webhook_id ][2] < time() - self::FAILURE_SHOWN ) {
			return null;
		}
		$failure    = $failures[ $webhook_id ];
		$failure[3] = isset( $failure[3] ) ? $failure[3] : 'order';
		return $failure;
	}

	/**
	 * Remove marks that outlived the delivery history.
	 */
	public static function prune() {
		$cutoff = time() - (int) WWFW_Settings::get( 'retention_days' ) * DAY_IN_SECONDS;
		$marks  = array();
		foreach ( self::state( 'resent_other' ) as $key => $items ) {
			$items = array_filter(
				$items,
				static function ( $time ) use ( $cutoff ) {
					return $time >= $cutoff;
				}
			);
			if ( $items ) {
				$marks[ $key ] = $items;
			}
		}
		$failures = array_filter(
			self::state( 'resend_failed' ),
			static function ( $failure ) {
				return $failure[2] >= time() - self::FAILURE_SHOWN;
			}
		);
		WWFW_Plugin::update_state(
			array(
				'resent_other'  => $marks,
				'resend_failed' => $failures,
			)
		);
	}

	/**
	 * Keep a result for the notice on the next page of this user.
	 *
	 * @param int    $webhook_id Webhook ID.
	 * @param int    $order_id   ID of the order, product or customer.
	 * @param array  $result     Result of send().
	 * @param string $resource   Resource.
	 */
	public static function store_result( $webhook_id, $order_id, array $result, $resource = 'order' ) {
		update_user_meta(
			get_current_user_id(),
			self::RESULT_META,
			array(
				'kind'     => $result['kind'],
				'code'     => $result['code'],
				'order'    => (int) $order_id,
				'resource' => $resource,
				'webhook'  => (int) $webhook_id,
				'time'     => time(),
			)
		);
	}

	/**
	 * Take the stored result of this user: shown once, for five minutes at most.
	 *
	 * @return array|null
	 */
	public static function take_result() {
		$result = get_user_meta( get_current_user_id(), self::RESULT_META, true );
		if ( ! is_array( $result ) || ! isset( $result['kind'], $result['code'], $result['order'], $result['webhook'], $result['time'] ) ) {
			return null;
		}
		delete_user_meta( get_current_user_id(), self::RESULT_META );
		// A result stored by 0.6.0 is about an order.
		$result['resource'] = isset( $result['resource'] ) ? $result['resource'] : 'order';
		return $result['time'] >= time() - 5 * MINUTE_IN_SECONDS ? $result : null;
	}

	/**
	 * A list from the state option.
	 *
	 * @param string $key Key.
	 * @return array
	 */
	private static function state( $key ) {
		$value = WWFW_Plugin::state( $key );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Result of an attempt.
	 *
	 * @param string $kind Kind.
	 * @param string $code HTTP status or error code.
	 * @return array{kind:string,code:string}
	 */
	private static function result( $kind, $code = '' ) {
		return array(
			'kind' => $kind,
			'code' => $code,
		);
	}
}
