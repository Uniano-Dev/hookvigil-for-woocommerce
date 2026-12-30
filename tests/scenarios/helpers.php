<?php
/**
 * Test helpers for Playground scenario runs. Not shipped with the plugin.
 */

// Record every PHP notice, warning and deprecation raised in the plugin's own files, whatever
// error_reporting says, so a clean run proves the plugin is quiet on this PHP and WordPress.
$GLOBALS['wwfw_notices'] = array();
define( 'WWFW_T_PLUGIN_DIR', '/wordpress/wp-content/plugins/hookvigil-for-woocommerce/' );
$GLOBALS['wwfw_notice_handler'] = static function ( $errno, $errstr, $errfile, $errline ) {
	// "Cannot modify header information" is expected here only: the CLI runner prints its own output before
	// the CSV download sends headers. In a real request nothing is printed first.
	if ( 0 === strpos( (string) $errfile, WWFW_T_PLUGIN_DIR ) && false === strpos( $errstr, 'Cannot modify header information' ) ) {
		$GLOBALS['wwfw_notices'][] = "PHP {$errno}: {$errstr} at " . basename( $errfile ) . ":{$errline}";
	}
	return false;
};
set_error_handler( $GLOBALS['wwfw_notice_handler'] );

require_once '/wordpress/wp-load.php';

// WordPress-level deprecations and _doing_it_wrong() calls that come from the plugin's code.
foreach ( array( 'deprecated_function_run', 'deprecated_constructor_run', 'deprecated_class_run', 'deprecated_file_included', 'deprecated_argument_run', 'deprecated_hook_run', 'doing_it_wrong_run' ) as $wwfw_hook ) {
	add_action(
		$wwfw_hook,
		static function ( $what ) use ( $wwfw_hook ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace -- test helper.
			foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $frame ) {
				if ( isset( $frame['file'] ) && 0 === strpos( $frame['file'], WWFW_T_PLUGIN_DIR ) ) {
					$GLOBALS['wwfw_notices'][] = "{$wwfw_hook}: {$what} from " . basename( $frame['file'] ) . ':' . $frame['line'];
					return;
				}
			}
		}
	);
}

require_once ABSPATH . 'wp-admin/includes/admin.php';

$GLOBALS['wwfw_t'] = array(
	'pass'   => 0,
	'fail'   => 0,
	'mails'  => array(),
	'http'   => array(),
	'alerts' => array(),
);

/**
 * Record an assertion. $seen is printed when it fails.
 */
function t_assert( $cond, $msg, $seen = null ) {
	if ( $cond ) {
		++$GLOBALS['wwfw_t']['pass'];
		echo "PASS: {$msg}\n";
	} else {
		++$GLOBALS['wwfw_t']['fail'];
		echo "FAIL: {$msg}\n";
		if ( null !== $seen ) {
			echo '  SEEN: ' . substr( is_string( $seen ) ? $seen : (string) wp_json_encode( $seen, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), 0, 3000 ) . "\n";
		}
	}
}

function t_section( $name ) {
	echo "\n== {$name} ==\n";
}

function t_reset_capture() {
	$GLOBALS['wwfw_t']['mails']  = array();
	$GLOBALS['wwfw_t']['http']   = array();
	$GLOBALS['wwfw_t']['alerts'] = array();
}

// Capture email instead of sending.
add_filter(
	'pre_wp_mail',
	static function ( $null, $atts ) {
		$GLOBALS['wwfw_t']['mails'][] = $atts;
		return true;
	},
	10,
	2
);

// Fake HTTP: receiver hosts answer by name, alert services answer 200.
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$code = null;
		if ( 'switch-receiver.example.com' === $host ) {
			$code = $GLOBALS['wwfw_receiver'];
			if ( is_string( $code ) ) {
				return new WP_Error( $code, 'test' );
			}
		}
		if ( 'failing-receiver.example.com' === $host ) {
			$code = 500;
		} elseif ( 'ok-receiver.example.com' === $host ) {
			$code = 200;
		} elseif ( 'api.telegram.org' === $host || 'hooks.slack.com' === $host ) {
			$GLOBALS['wwfw_t']['http'][] = array(
				'host' => $host,
				'url'  => $url,
				'body' => $args['body'],
			);
			$code = 200;
		}
		if ( null === $code ) {
			return $pre;
		}
		return array(
			'headers'  => array(),
			'body'     => '{}',
			'response' => array(
				'code'    => $code,
				'message' => 'test',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	},
	10,
	3
);

// Errors the plugin writes to the WooCommerce log, for the SEEN lines.
$GLOBALS['wwfw_log'] = array();
add_filter(
	'woocommerce_logger_log_message',
	static function ( $message, $level, $context ) {
		if ( isset( $context['source'] ) && 'hookvigil' === $context['source'] ) {
			$GLOBALS['wwfw_log'][] = $message;
		}
		return $message;
	},
	10,
	3
);

add_action(
	'wwfw_alert_sent',
	static function ( $incident, $event, $results ) {
		$GLOBALS['wwfw_t']['alerts'][] = array(
			'key'     => $incident['key'],
			'event'   => $event,
			'results' => $results,
		);
	},
	10,
	3
);

/**
 * Admin user as current user.
 */
function t_login_admin() {
	$admins = get_users(
		array(
			'role'   => 'administrator',
			'number' => 1,
		)
	);
	wp_set_current_user( $admins[0]->ID );
	return $admins[0]->ID;
}

/**
 * Create an active webhook.
 */
function t_make_webhook( $name, $topic, $host ) {
	$webhook = new WC_Webhook();
	$webhook->set_name( $name );
	$webhook->set_user_id( t_login_admin() );
	$webhook->set_topic( $topic );
	$webhook->set_delivery_url( 'https://' . $host . '/hook' );
	$webhook->set_secret( 'test-secret' );
	$webhook->set_status( 'active' );
	$webhook->save();
	return $webhook->get_id();
}

/**
 * Create a simple order.
 */
function t_make_order() {
	$order = wc_create_order();
	$order->set_billing_email( 'buyer@example.com' );
	$order->set_total( 10 );
	$order->save();
	return $order->get_id();
}

/**
 * Several orders.
 */
function t_make_orders( $count ) {
	$ids = array();
	for ( $i = 0; $i < $count; $i++ ) {
		$ids[] = t_make_order();
	}
	return $ids;
}

/**
 * What switch-receiver.example.com answers: an HTTP code, or a WP_Error code as a string.
 */
function t_receiver( $answer ) {
	$GLOBALS['wwfw_receiver'] = $answer;
}
t_receiver( 200 );

/**
 * HTML of a plugin page.
 */
function t_page( array $args ) {
	t_login_admin();
	$_GET = array_merge( array( 'page' => 'wwfw' ), $args );
	ob_start();
	WWFW_Admin::render();
	$_GET = array();
	return ob_get_clean();
}

/**
 * Rows of a CSV download: 12 columns for orders, 13 for products, 9 for customers.
 */
function t_csv( $method, $arg, $columns = 12 ) {
	ob_start();
	@call_user_func( array( 'WWFW_Missed_Orders', $method ), $arg ); // phpcs:ignore -- headers cannot be sent in CLI.
	$rows = array();
	foreach ( explode( "\n", trim( ob_get_clean() ) ) as $line ) {
		$row = str_getcsv( $line, ',', '"', '' );
		if ( $columns === count( $row ) ) {
			$rows[] = $row;
		}
	}
	return $rows;
}

/**
 * Deliver once (synchronously through core) and return the fresh webhook object.
 */
function t_deliver( $webhook_id, $arg ) {
	$webhook = wc_get_webhook( $webhook_id );
	$webhook->deliver( $arg );
	return wc_get_webhook( $webhook_id );
}

/**
 * Deliver until WooCommerce disables the webhook. Returns number of attempts.
 */
function t_fail_until_disabled( $webhook_id, $arg, $max = 15 ) {
	for ( $i = 1; $i <= $max; $i++ ) {
		$webhook = t_deliver( $webhook_id, $arg );
		if ( 'disabled' === $webhook->get_status() ) {
			return $i;
		}
	}
	return -1;
}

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
 * Call the admin-post handler; `resource` in $with for a product or customer. Returns "redirect: url" or "die: code".
 */
function t_post_resend( $webhook_id, $order_id, $key, $opened, array $with = array() ) {
	$with = array_merge(
		array(
			'method' => 'POST',
			'nonce'  => wp_create_nonce( 'wwfw_resend_' . $webhook_id . '_' . $order_id . ( isset( $with['resource'] ) ? '_' . $with['resource'] : '' ) ),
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
	if ( isset( $with['resource'] ) ) {
		$_POST['resource'] = $with['resource'];
	}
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

function t_enable_all_channels() {
	update_option(
		WWFW_Settings::OPTION,
		array(
			'email_enabled'     => true,
			'email_recipients'  => 'owner@example.com',
			'telegram_enabled'  => true,
			'telegram_token'    => '123456:SECRET-TOKEN-abcdef',
			'telegram_chat_id'  => '42',
			'slack_enabled'     => true,
			'slack_webhook_url' => 'https://hooks.slack.com/services/T000/B000/SECRETPATH',
		)
	);
}

function t_summary() {
	$current = set_error_handler( 'is_null' );
	restore_error_handler();
	t_assert( $current === $GLOBALS['wwfw_notice_handler'], 'Notice capture stayed active for the whole run' );
	foreach ( $GLOBALS['wwfw_notices'] as $notice ) {
		echo "NOTICE: {$notice}\n";
	}
	t_assert( array() === $GLOBALS['wwfw_notices'], 'No PHP notices, warnings, deprecations or doing_it_wrong from the plugin (' . count( $GLOBALS['wwfw_notices'] ) . ')' );
	$t = $GLOBALS['wwfw_t'];
	echo "\nRESULT: {$t['pass']} passed, {$t['fail']} failed\n";
}
