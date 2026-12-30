<?php
/**
 * Runs every scenario in one Playground boot, or only those whose number is given: node tests/run-scenarios.mjs 8.4 11 13.
 */

require __DIR__ . '/helpers.php';

echo 'ENV: PHP ' . PHP_VERSION . ', WordPress ' . get_bloginfo( 'version' ) . ', WooCommerce ' . WC_VERSION . ', order storage ' . ( Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ? 'HPOS' : 'posts' ) . ', plugin ' . WWFW_VERSION . "\n";

$only = defined( 'WWFW_T_ONLY' ) ? explode( ',', WWFW_T_ONLY ) : array();
foreach ( array( '01-disable-alert.php', '02-health-reenable.php', '03-missed-orders.php', '04-queue-health.php', '06-settings-validation.php', '07-alert-format.php', '08-notice-scope.php', '09-failed-deliveries.php', '10-early-alert.php', '11-resend.php', '12-queue-tasks.php', '13-products-customers.php', '05-uninstall.php' ) as $file ) {
	if ( $only && ! in_array( substr( $file, 0, 2 ), $only, true ) ) {
		continue;
	}
	try {
		require __DIR__ . '/' . $file;
	} catch ( Throwable $e ) {
		t_assert( false, $file . ' threw ' . get_class( $e ) . ': ' . $e->getMessage() . ' at ' . basename( $e->getFile() ) . ':' . $e->getLine() );
	}
}

t_summary();
