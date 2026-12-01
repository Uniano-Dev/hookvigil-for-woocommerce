<?php
// Keeps the demo store to itself in every request, not only while it is seeded: known receivers answer here,
// other hosts of the demo and the alert services are refused, mail becomes files in tests/demo/out.
defined( 'ABSPATH' ) || exit;

add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) {
		$host  = (string) wp_parse_url( $url, PHP_URL_HOST );
		$hosts = get_option( 'demo_hosts', array() );
		if ( ! isset( $hosts[ $host ] ) ) {
			return new WP_Error( 'demo_store', 'Requests to other sites are off in this demo.' );
		}
		return array( 'headers' => array(), 'body' => '', 'response' => array( 'code' => $hosts[ $host ], 'message' => get_status_header_desc( $hosts[ $host ] ) ), 'cookies' => array(), 'filename' => null );
	},
	PHP_INT_MAX,
	3
);

// Keep alert emails as files instead of sending them (screenshot 4 shows the real HTML).
add_filter( 'pre_wp_mail', static function ( $pre, $atts ) {
	if ( is_dir( '/demo/out' ) || mkdir( '/demo/out' ) ) {
		$base = '/demo/out/alert-' . microtime( true );
		$html = false !== strpos( implode( "\n", (array) $atts['headers'] ), 'text/html' );
		file_put_contents( $base . ( $html ? '.html' : '.txt' ), $atts['message'] );
		file_put_contents( $base . '.meta.txt', 'To: ' . implode( ', ', (array) $atts['to'] ) . "\nSubject: " . $atts['subject'] . "\n" );
	}
	return true;
}, 10, 2 );
