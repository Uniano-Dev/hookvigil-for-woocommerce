<?php
/**
 * Admin screens and actions.
 *
 * @package Hookvigil
 */

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce → Hookvigil.
 */
class WWFW_Admin {

	const PAGE       = 'wwfw';
	const CAPABILITY = 'manage_woocommerce';
	const GROUP      = 'wwfw_settings_group';

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_init', array( __CLASS__, 'fallback_checks' ), 20 );
		add_action( 'admin_notices', array( __CLASS__, 'notices' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		add_action( 'admin_post_wwfw_reenable', array( __CLASS__, 'handle_reenable' ) );
		add_action( 'admin_post_wwfw_test_alert', array( __CLASS__, 'handle_test_alert' ) );
		add_action( 'admin_post_wwfw_resend', array( __CLASS__, 'handle_resend' ) );
		add_action( 'admin_post_wwfw_missed_csv', array( __CLASS__, 'handle_missed_csv' ) );
		add_action( 'admin_post_wwfw_snooze_notice', array( __CLASS__, 'handle_snooze_notice' ) );
		add_filter( 'option_page_capability_' . self::GROUP, array( __CLASS__, 'capability' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( WWFW_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Capability for saving settings.
	 *
	 * @return string
	 */
	public static function capability() {
		return self::CAPABILITY;
	}

	/**
	 * Submenu under WooCommerce.
	 */
	public static function menu() {
		add_submenu_page(
			'woocommerce',
			__( 'Hookvigil', 'hookvigil-for-woocommerce' ),
			__( 'Hookvigil', 'hookvigil-for-woocommerce' ),
			self::CAPABILITY,
			self::PAGE,
			array( __CLASS__, 'render' )
		);
	}

	/**
	 * Stylesheet for the plugin's own page only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public static function enqueue( $hook_suffix ) {
		if ( false === strpos( (string) $hook_suffix, self::PAGE ) ) {
			return;
		}
		wp_enqueue_style( 'wwfw-admin', plugins_url( 'assets/admin.css', WWFW_FILE ), array(), WWFW_VERSION );
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url( array( 'tab' => 'settings' ) ) ) . '">' . esc_html__( 'Settings', 'hookvigil-for-woocommerce' ) . '</a>' );
		return $links;
	}

	/**
	 * Register the settings option.
	 */
	public static function register_settings() {
		register_setting(
			self::GROUP,
			WWFW_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'WWFW_Settings', 'sanitize' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Run checks from an admin request when the background queue has not run them for 10 minutes.
	 */
	public static function fallback_checks() {
		if ( ! current_user_can( self::CAPABILITY ) || wp_doing_ajax() ) {
			return;
		}
		$last = (int) WWFW_Plugin::state( 'last_check_at' );
		if ( $last > time() - 10 * MINUTE_IN_SECONDS || get_transient( 'wwfw_fallback_lock' ) ) {
			return;
		}
		set_transient( 'wwfw_fallback_lock', 1, 5 * MINUTE_IN_SECONDS );
		WWFW_Monitor::run_checks();
	}

	/**
	 * Admin notices: disabled webhooks (WooCommerce screens only, can be hidden for 24 hours) and stale checks.
	 */
	public static function notices() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$screen = get_current_screen();
		$ours   = $screen && false !== strpos( (string) $screen->id, self::PAGE );
		// Not on the Dashboard or the Plugins screen: only where store owners manage WooCommerce.
		$where = $screen && ( $ours || false !== strpos( (string) $screen->id, 'woocommerce' ) || 'edit-shop_order' === $screen->id );
		if ( ! $where ) {
			return;
		}

		$disabled = self::disabled_signature();
		if ( $disabled['count'] && ! $ours && ! self::notice_snoozed( $disabled['signature'] ) ) {
			$snooze = wp_nonce_url( add_query_arg( 'action', 'wwfw_snooze_notice', admin_url( 'admin-post.php' ) ), 'wwfw_snooze_notice' );
			printf(
				'<div class="notice notice-error"><p>%s <a href="%s">%s</a> &middot; <a href="%s">%s</a></p></div>',
				esc_html(
					sprintf(
						/* translators: %d: number of webhooks */
						_n( '%d WooCommerce webhook is disabled. New events are not reaching the connected system.', '%d WooCommerce webhooks are disabled. New events are not reaching the connected systems.', $disabled['count'], 'hookvigil-for-woocommerce' ),
						$disabled['count']
					)
				),
				esc_url( self::url() ),
				esc_html__( 'Review', 'hookvigil-for-woocommerce' ),
				esc_url( $snooze ),
				esc_html__( 'Hide for 24 hours', 'hookvigil-for-woocommerce' )
			);
		}

		$last = (int) WWFW_Plugin::state( 'last_check_at' );
		if ( $ours && $last && $last < time() - 30 * MINUTE_IN_SECONDS ) {
			printf(
				'<div class="notice notice-warning"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: human time difference */
						__( 'Background checks last ran %s ago. Scheduled tasks (WP-Cron / Action Scheduler) may not be running on this site, which also delays webhook deliveries.', 'hookvigil-for-woocommerce' ),
						human_time_diff( $last )
					)
				)
			);
		}
	}

	/**
	 * Number of disabled webhooks and a signature of the current set (changes when another webhook is disabled).
	 *
	 * @return array{count:int,signature:string}
	 */
	private static function disabled_signature() {
		$keys = array();
		foreach ( WWFW_Incidents::open_incidents() as $incident ) {
			if ( 'webhook_disabled' === $incident['type'] ) {
				$keys[] = $incident['key'] . '@' . (int) $incident['opened_at'];
			}
		}
		sort( $keys );
		return array(
			'count'     => count( $keys ),
			'signature' => md5( implode( '|', $keys ) ),
		);
	}

	/**
	 * Whether the current user hid the notice for this set of disabled webhooks less than 24 hours ago.
	 *
	 * @param string $signature Current signature.
	 * @return bool
	 */
	public static function notice_snoozed( $signature ) {
		$snooze = get_user_meta( get_current_user_id(), 'wwfw_notice_snoozed', true );
		return is_array( $snooze )
			&& isset( $snooze['until'], $snooze['signature'] )
			&& (int) $snooze['until'] > time()
			&& $snooze['signature'] === $signature;
	}

	/**
	 * Hide the disabled-webhook notice for 24 hours for the current user (admin-post).
	 */
	public static function handle_snooze_notice() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'hookvigil-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'wwfw_snooze_notice' );
		self::snooze_notice();
		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url( 'admin.php?page=wc-admin' ) );
		exit;
	}

	/**
	 * Store the 24-hour snooze for the current set of disabled webhooks.
	 */
	public static function snooze_notice() {
		$disabled = self::disabled_signature();
		update_user_meta(
			get_current_user_id(),
			'wwfw_notice_snoozed',
			array(
				'until'     => time() + DAY_IN_SECONDS,
				'signature' => $disabled['signature'],
			)
		);
	}

	/**
	 * Page router.
	 */
	public static function render() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to view this page.', 'hookvigil-for-woocommerce' ) );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only navigation.
		$tab        = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'health';
		$webhook_id = isset( $_GET['webhook'] ) ? absint( $_GET['webhook'] ) : 0;
		$notice     = isset( $_GET['wwfw_notice'] ) ? sanitize_key( wp_unslash( $_GET['wwfw_notice'] ) ) : '';
		$resend     = isset( $_GET['resend'] ) ? absint( $_GET['resend'] ) : 0;
		$incident   = isset( $_GET['incident'] ) ? sanitize_text_field( wp_unslash( $_GET['incident'] ) ) : '';
		$opened     = isset( $_GET['opened'] ) ? absint( $_GET['opened'] ) : 0;
		// phpcs:enable

		echo '<div class="wrap wwfw-wrap"><div class="wwfw-header">';
		echo '<img class="wwfw-logo" src="' . esc_url( plugins_url( 'assets/icon.svg', WWFW_FILE ) ) . '" width="40" height="40" alt="">';
		echo '<h1>' . esc_html__( 'Hookvigil', 'hookvigil-for-woocommerce' ) . '</h1></div>';
		echo '<hr class="wp-header-end">';
		self::render_action_notice( $notice );
		self::render_resend_notice();

		echo '<nav class="nav-tab-wrapper wwfw-tabs">';
		foreach ( array(
			'health'   => __( 'Health', 'hookvigil-for-woocommerce' ),
			'settings' => __( 'Alerts & settings', 'hookvigil-for-woocommerce' ),
		) as $key => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( self::url( array( 'tab' => $key ) ) ),
				( $key === $tab ) ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';

		if ( 'settings' === $tab ) {
			self::render_settings();
		} elseif ( $webhook_id && $resend ) {
			self::render_resend( $webhook_id, $resend, $incident, $opened );
		} elseif ( $webhook_id ) {
			self::render_webhook( $webhook_id );
		} else {
			self::render_health();
		}
		echo '</div>';
	}

	/**
	 * Health tab.
	 */
	private static function render_health() {
		$ids      = WC_Data_Store::load( 'webhook' )->search_webhooks( array( 'limit' => -1 ) );
		$webhooks = array();
		foreach ( $ids as $id ) {
			$webhook = wc_get_webhook( $id );
			if ( $webhook ) {
				$webhooks[ (int) $id ] = $webhook;
			}
		}
		$disabled = 0;
		$failing  = array();
		foreach ( $webhooks as $id => $webhook ) {
			if ( 'disabled' === $webhook->get_status() ) {
				++$disabled;
			} elseif ( self::is_failing( $webhook ) ) {
				$failing[ $id ] = true;
			}
		}
		$attention = $disabled + count( $failing );
		$queue = WWFW_Monitor::queue_status();
		$last  = (int) WWFW_Plugin::state( 'last_check_at' );

		// Summary strip.
		if ( empty( $webhooks ) ) {
			$tone     = 'info';
			$headline = __( 'No webhooks to watch yet', 'hookvigil-for-woocommerce' );
		} elseif ( $attention ) {
			$tone     = $disabled ? 'danger' : 'warn';
			$headline = sprintf(
				/* translators: 1: number of disabled or failing webhooks, 2: total number of webhooks */
				_n( '%1$d of %2$d webhooks needs attention', '%1$d of %2$d webhooks need attention', $attention, 'hookvigil-for-woocommerce' ),
				$attention,
				count( $webhooks )
			);
		} else {
			$tone     = 'ok';
			$headline = sprintf(
				/* translators: %d: number of webhooks */
				_n( '%d webhook is active', 'All %d webhooks are active', count( $webhooks ), 'hookvigil-for-woocommerce' ),
				count( $webhooks )
			);
		}
		if ( ! $queue['applicable'] ) {
			$queue_text = __( 'Delivery queue: not applicable (Action Scheduler is not available).', 'hookvigil-for-woocommerce' );
		} elseif ( $queue['overdue'] ) {
			$tone       = ( 'danger' === $tone ) ? $tone : 'warn';
			$queue_text = sprintf(
				/* translators: 1: number of deliveries, 2: minutes */
				__( 'Delivery queue: %1$d deliveries overdue, the oldest has waited %2$d minutes.', 'hookvigil-for-woocommerce' ),
				$queue['overdue'],
				$queue['oldest_minutes']
			);
		} else {
			$queue_text = sprintf(
				/* translators: %d: number of failed actions */
				__( 'Delivery queue: no overdue deliveries, %d failed jobs in the last 24 h.', 'hookvigil-for-woocommerce' ),
				$queue['failed_24h']
			);
		}
		$check_text = $last
			/* translators: %s: human time difference */
			? sprintf( __( 'Last check %s ago', 'hookvigil-for-woocommerce' ), human_time_diff( $last ) )
			: __( 'The first check has not run yet', 'hookvigil-for-woocommerce' );

		echo '<div class="wwfw-summary wwfw-tone-' . esc_attr( $tone ) . '">';
		echo '<span class="wwfw-dot" aria-hidden="true"></span><div>';
		echo '<p class="wwfw-summary-title">' . esc_html( $headline ) . '</p>';
		echo '<p class="wwfw-summary-meta">' . esc_html( $check_text ) . ' · ' . esc_html( $queue_text ) . '</p>';
		echo '</div></div>';

		if ( empty( $webhooks ) ) {
			echo '<div class="wwfw-empty"><p><strong>' . esc_html__( 'This store has no webhooks yet.', 'hookvigil-for-woocommerce' ) . '</strong></p>';
			echo '<p>' . esc_html__( 'Connectors to ERPs, CRMs and automation tools usually create them. Hookvigil starts watching each new webhook automatically.', 'hookvigil-for-woocommerce' ) . '</p>';
			echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=advanced&section=webhooks' ) ) . '">' . esc_html__( 'Open WooCommerce webhooks', 'hookvigil-for-woocommerce' ) . '</a></p></div>';
			self::render_tasks();
			return;
		}

		$columns = array(
			'status'  => __( 'Status', 'hookvigil-for-woocommerce' ),
			'host'    => __( 'Delivers to', 'hookvigil-for-woocommerce' ),
			'success' => __( 'Last success', 'hookvigil-for-woocommerce' ),
			'streak'  => __( 'Failure streak', 'hookvigil-for-woocommerce' ),
			'volume'  => __( 'Sent / failed, 24 h', 'hookvigil-for-woocommerce' ),
			'error'   => __( 'Last error', 'hookvigil-for-woocommerce' ),
			'actions' => __( 'Actions', 'hookvigil-for-woocommerce' ),
		);

		// Core list-table markup: on narrow screens core CSS keeps the primary column and common.js expands rows.
		echo '<table class="wp-list-table widefat striped table-view-list wwfw-webhooks"><thead><tr>';
		echo '<th scope="col" class="column-primary">' . esc_html__( 'Webhook', 'hookvigil-for-woocommerce' ) . '</th>';
		foreach ( $columns as $key => $heading ) {
			$label = ( 'actions' === $key ) ? '<span class="screen-reader-text">' . esc_html( $heading ) . '</span>' : esc_html( $heading );
			echo '<th scope="col" class="column-' . esc_attr( $key ) . '">' . $label . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
		echo '</tr></thead><tbody>';

		foreach ( $webhooks as $id => $webhook ) {
			$stats  = WWFW_Delivery_Log::stats( $id );
			$status = isset( $failing[ $id ] ) ? 'failing' : $webhook->get_status();
			$cells  = array(
				'status'  => self::status_badge( $status ),
				'host'    => esc_html( (string) wp_parse_url( $webhook->get_delivery_url(), PHP_URL_HOST ) ),
				'success' => esc_html( self::ago( $stats['last_success'] ) ),
				'streak'  => esc_html( number_format_i18n( (int) $webhook->get_failure_count() ) ),
				'volume'  => esc_html( number_format_i18n( $stats['deliveries'] ) . ' / ' . number_format_i18n( $stats['failures'] ) ),
				'error'   => ( '' !== $stats['last_error'] )
					? esc_html( WWFW_Alert::describe_error( $stats['last_error'] ) ) . '<br><span class="wwfw-muted">' . esc_html( self::ago( $stats['last_error_at'] ) ) . '</span>'
					: '<span class="wwfw-muted">—</span>',
				'actions' => ( 'disabled' === $status ) ? self::reenable_button( $id ) : '',
			);
			echo '<tr class="wwfw-row-' . esc_attr( $status ) . '">';
			echo '<td class="column-primary">';
			echo '<a class="row-title" href="' . esc_url( self::url( array( 'webhook' => $id ) ) ) . '">' . esc_html( $webhook->get_name() ) . '</a>';
			echo '<code class="wwfw-topic">' . esc_html( $webhook->get_topic() ) . '</code>';
			echo '<span class="wwfw-mobile-status">' . self::status_badge( $status ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in status_badge().
			echo '<button type="button" class="toggle-row"><span class="screen-reader-text">' . esc_html__( 'Show more details', 'hookvigil-for-woocommerce' ) . '</span></button></td>';
			foreach ( $columns as $key => $heading ) {
				echo '<td class="column-' . esc_attr( $key ) . '" data-colname="' . esc_attr( $heading ) . '">' . $cells[ $key ] . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every cell escaped above.
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
		echo '<p class="description wwfw-footnote">' . esc_html__( 'Delivery figures cover deliveries recorded since this plugin was activated. Request and response bodies are never stored.', 'hookvigil-for-woocommerce' ) . '</p>';
		self::render_tasks();
	}

	/**
	 * Background tasks of every plugin in the Action Scheduler queue: status, counts and the top hooks.
	 */
	private static function render_tasks() {
		$tasks     = WWFW_Monitor::tasks_status();
		$threshold = (int) WWFW_Settings::get( 'tasks_alert' );

		echo '<h2 class="wwfw-section">' . esc_html__( 'Background tasks', 'hookvigil-for-woocommerce' ) . '</h2>';
		if ( ! $tasks['applicable'] ) {
			echo '<div class="wwfw-empty"><p>' . esc_html__( 'Action Scheduler is not loaded on this site, so there is no background queue to show.', 'hookvigil-for-woocommerce' ) . '</p></div>';
			return;
		}

		$overdue = $tasks['overdue'];
		$failed  = $tasks['failed_1h'];
		$problem = $threshold > 0 && ( $overdue >= $threshold || $failed >= $threshold );
		if ( $overdue && ( ! $problem || $overdue >= $threshold ) ) {
			/* translators: %s: number of tasks */
			$headline = sprintf( _n( '%s background task is overdue', '%s background tasks are overdue', $overdue, 'hookvigil-for-woocommerce' ), number_format_i18n( $overdue ) );
		} elseif ( $failed ) {
			/* translators: %s: number of tasks */
			$headline = sprintf( _n( '%s background task failed in the last hour', '%s background tasks failed in the last hour', $failed, 'hookvigil-for-woocommerce' ), number_format_i18n( $failed ) );
		} else {
			$headline = __( 'Background tasks run on time', 'hookvigil-for-woocommerce' );
		}
		$tone = $problem ? 'warn' : ( ( $overdue || $failed ) ? 'info' : 'ok' );

		$facts = array(
			$overdue
				/* translators: 1: number of tasks, 2: waiting time such as "3 hours" */
				? sprintf( __( 'Overdue: %1$s, the oldest waits %2$s', 'hookvigil-for-woocommerce' ), number_format_i18n( $overdue ), WWFW_Alert::duration( $tasks['oldest_minutes'] ) )
				: __( 'Overdue: none', 'hookvigil-for-woocommerce' ),
			/* translators: 1: tasks failed in the last hour, 2: tasks failed in the last 24 hours */
			sprintf( __( 'Failed: %1$s in the last hour, %2$s in 24 h', 'hookvigil-for-woocommerce' ), number_format_i18n( $failed ), number_format_i18n( $tasks['failed_24h'] ) ),
		);
		$rule = $threshold
			/* translators: 1: waiting time such as "1 hour", 2: number of tasks */
			? sprintf( _n( 'A task counts as overdue %1$s after its time. Alert at %2$s task.', 'A task counts as overdue %1$s after its time. Alert at %2$s tasks.', $threshold, 'hookvigil-for-woocommerce' ), WWFW_Alert::duration( $tasks['minutes'] ), number_format_i18n( $threshold ) )
			/* translators: %s: waiting time such as "1 hour" */
			: sprintf( __( 'A task counts as overdue %s after its time. Alerts for background tasks are off.', 'hookvigil-for-woocommerce' ), WWFW_Alert::duration( $tasks['minutes'] ) );

		echo '<div class="wwfw-tasks wwfw-tone-' . esc_attr( $tone ) . '"><div class="wwfw-tasks-head">';
		echo '<span class="wwfw-dot" aria-hidden="true"></span><div>';
		echo '<p class="wwfw-summary-title">' . esc_html( $headline ) . '</p>';
		echo '<p class="wwfw-summary-meta">' . esc_html( implode( ' · ', $facts ) ) . '</p>';
		echo '<p class="wwfw-summary-meta wwfw-muted">' . esc_html__( 'Tasks of every plugin in the Action Scheduler queue.', 'hookvigil-for-woocommerce' ) . ' ' . esc_html( $rule ) . ' <a href="' . esc_url( self::url( array( 'tab' => 'settings' ) ) . '#wwfw-tasks-alert' ) . '">' . esc_html__( 'Change', 'hookvigil-for-woocommerce' ) . '</a></p>';
		echo '</div></div>';

		if ( $tasks['hooks'] ) {
			$columns = array(
				'overdue' => __( 'Overdue', 'hookvigil-for-woocommerce' ),
				'failed'  => __( 'Failed, 24 h', 'hookvigil-for-woocommerce' ),
				'oldest'  => __( 'Oldest waiting', 'hookvigil-for-woocommerce' ),
				'open'    => __( 'Open', 'hookvigil-for-woocommerce' ),
			);
			echo '<table class="wp-list-table widefat striped table-view-list wwfw-hooks"><thead><tr>';
			echo '<th scope="col" class="column-primary">' . esc_html__( 'Hook', 'hookvigil-for-woocommerce' ) . '</th>';
			foreach ( $columns as $key => $heading ) {
				$label = ( 'open' === $key ) ? '<span class="screen-reader-text">' . esc_html( $heading ) . '</span>' : esc_html( $heading );
				echo '<th scope="col" class="column-' . esc_attr( $key ) . '">' . $label . '</th>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			}
			echo '</tr></thead><tbody>';
			foreach ( $tasks['hooks'] as $hook ) {
				$links = array();
				if ( $hook['overdue'] ) {
					$links[] = '<a href="' . esc_url( self::scheduled_actions_url( 'past-due', $hook['hook'] ) ) . '">' . esc_html__( 'Past-due', 'hookvigil-for-woocommerce' ) . '</a>';
				}
				if ( $hook['failed'] ) {
					$links[] = '<a href="' . esc_url( self::scheduled_actions_url( 'failed', $hook['hook'] ) ) . '">' . esc_html__( 'Failed', 'hookvigil-for-woocommerce' ) . '</a>';
				}
				$cells = array(
					'overdue' => esc_html( number_format_i18n( $hook['overdue'] ) ),
					'failed'  => esc_html( number_format_i18n( $hook['failed'] ) ),
					'oldest'  => $hook['overdue'] ? esc_html( WWFW_Alert::duration( $hook['oldest_minutes'] ) ) : '<span class="wwfw-muted">—</span>',
					'open'    => implode( ' · ', $links ),
				);
				echo '<tr><td class="column-primary"><code class="wwfw-hook">' . esc_html( $hook['hook'] ) . '</code>';
				echo '<span class="wwfw-mobile-status wwfw-muted">' . esc_html( WWFW_Alert::hook_counts( $hook['overdue'], $hook['failed'] ) ) . '</span>';
				echo '<button type="button" class="toggle-row"><span class="screen-reader-text">' . esc_html__( 'Show more details', 'hookvigil-for-woocommerce' ) . '</span></button></td>';
				foreach ( $columns as $key => $heading ) {
					echo '<td class="column-' . esc_attr( $key ) . '" data-colname="' . esc_attr( $heading ) . '">' . $cells[ $key ] . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- every cell escaped above.
				}
				echo '</tr>';
			}
			echo '</tbody></table>';
		}

		echo '<p class="wwfw-tasks-links">';
		echo '<a class="button" href="' . esc_url( self::scheduled_actions_url( 'past-due' ) ) . '">' . esc_html__( 'Past-due tasks', 'hookvigil-for-woocommerce' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( self::scheduled_actions_url( 'failed' ) ) . '">' . esc_html__( 'Failed tasks', 'hookvigil-for-woocommerce' ) . '</a>';
		echo '</p></div>';
	}

	/**
	 * WooCommerce → Status → Scheduled Actions, filtered by status and optionally by hook.
	 *
	 * @param string $status past-due|failed.
	 * @param string $hook   Hook name or ''.
	 * @return string
	 */
	private static function scheduled_actions_url( $status, $hook = '' ) {
		$args = array(
			'page'   => 'wc-status',
			'tab'    => 'action-scheduler',
			'status' => $status,
		);
		if ( '' !== $hook ) {
			$args['s'] = $hook;
		}
		return add_query_arg( array_map( 'rawurlencode', $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Webhook details with outage history and missed orders.
	 *
	 * @param int $webhook_id Webhook ID.
	 */
	private static function render_webhook( $webhook_id ) {
		$webhook = wc_get_webhook( $webhook_id );
		echo '<p class="wwfw-back"><a href="' . esc_url( self::url() ) . '">&larr; ' . esc_html__( 'All webhooks', 'hookvigil-for-woocommerce' ) . '</a></p>';
		if ( ! $webhook ) {
			echo '<div class="wwfw-empty"><p><strong>' . esc_html__( 'This webhook no longer exists.', 'hookvigil-for-woocommerce' ) . '</strong></p>';
			echo '<p>' . esc_html__( 'It may have been deleted in WooCommerce or by the connector that created it.', 'hookvigil-for-woocommerce' ) . '</p></div>';
			return;
		}

		echo '<div class="wwfw-title"><h2>' . esc_html( $webhook->get_name() ) . '</h2>' . self::status_badge( self::is_failing( $webhook ) ? 'failing' : $webhook->get_status() ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in status_badge().
		echo '<p class="wwfw-route"><code>' . esc_html( $webhook->get_topic() ) . '</code> → ' . esc_html( (string) wp_parse_url( $webhook->get_delivery_url(), PHP_URL_HOST ) ) . '</p>';
		if ( 'disabled' === $webhook->get_status() ) {
			echo '<p>' . self::reenable_button( $webhook_id ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in reenable_button().
		}

		$resource = WWFW_Items::resource( $webhook->get_topic() );
		echo '<h3>' . esc_html( '' === $resource ? __( 'Outages', 'hookvigil-for-woocommerce' ) : WWFW_Items::text( $resource, 'heading' ) ) . '</h3>';
		$incidents = WWFW_Incidents::for_webhook( $webhook_id );
		$listed    = array();
		foreach ( array_slice( $incidents, 0, WWFW_Missed_Orders::SHOWN ) as $incident ) {
			$items = self::render_outage( $incident, $webhook );
			if ( WWFW_Items::resource( $incident['topic'] ) === $resource ) {
				$listed = array_merge( $listed, $items );
			}
		}
		if ( count( $incidents ) > WWFW_Missed_Orders::SHOWN ) {
			/* translators: %d: number of outages */
			echo '<p class="description">' . esc_html( sprintf( __( 'Only the latest %d outages are shown.', 'hookvigil-for-woocommerce' ), WWFW_Missed_Orders::SHOWN ) ) . '</p>';
		}
		if ( empty( $incidents ) ) {
			echo '<div class="wwfw-empty wwfw-tone-ok"><p><strong>' . esc_html__( 'No outages in the last 30 days.', 'hookvigil-for-woocommerce' ) . '</strong></p>';
			echo '<p>' . esc_html( '' === $resource ? __( 'If deliveries keep failing or WooCommerce disables this webhook, the outage appears here.', 'hookvigil-for-woocommerce' ) : WWFW_Items::text( $resource, 'no_outage' ) ) . '</p></div>';
		}

		if ( '' === $resource ) {
			return;
		}
		$other  = WWFW_Missed_Orders::other_failed( $webhook_id, $listed );
		$resent = WWFW_Missed_Orders::other_resent( $webhook_id, array_merge( $listed, array_keys( $other ) ) );
		if ( $other || $resent ) {
			$key = WWFW_Missed_Orders::OTHER_PREFIX . $webhook_id;
			echo '<h3>' . esc_html__( 'Other failed deliveries', 'hookvigil-for-woocommerce' ) . '</h3><div class="wwfw-outage">';
			if ( $other ) {
				echo '<p>' . esc_html( WWFW_Items::count_text( $resource, 'other_failed', count( $other ), self::count_label( count( $other ) ) ) ) . '</p>';
				self::render_order_rows( array_keys( $other ), '', $other, $webhook, $webhook->get_topic(), $key, 0, count( $other ) );
			} else {
				echo '<p>' . esc_html__( 'No failed deliveries are left outside the outages above.', 'hookvigil-for-woocommerce' ) . '</p>';
			}
			self::render_resent( $resent, $resource );
			if ( $other ) {
				self::render_csv_button( $key, 0 );
			}
			$days = (int) WWFW_Settings::get( 'retention_days' );
			/* translators: %d: number of days */
			echo '<p class="description">' . esc_html( sprintf( _n( 'This list covers the delivery history, kept for %d day.', 'This list covers the delivery history, kept for %d days.', $days, 'hookvigil-for-woocommerce' ), $days ) ) . '</p></div>';
		}
	}

	/**
	 * One outage with the items it missed.
	 *
	 * @param array      $incident Incident.
	 * @param WC_Webhook $webhook  Webhook.
	 * @return int[] IDs listed as not delivered.
	 */
	private static function render_outage( array $incident, $webhook ) {
		$is_failing = ( 'webhook_failing' === $incident['type'] );
		$from       = WWFW_Alert::format_time( (int) $incident['opened_at'], ! $incident['closed_at'] ) . ( $incident['opened_approx'] ? ' ' . __( '(approx.)', 'hookvigil-for-woocommerce' ) : '' );
		$to         = WWFW_Alert::format_time( (int) $incident['closed_at'] );
		$tone       = $incident['closed_at'] ? 'ok' : ( $is_failing ? 'warn' : 'danger' );
		if ( $is_failing && $incident['closed_at'] ) {
			/* translators: 1: start time, 2: end time */
			$period = sprintf( __( 'Deliveries failed from %1$s to %2$s', 'hookvigil-for-woocommerce' ), $from, $to );
		} elseif ( $is_failing ) {
			/* translators: %s: start time */
			$period = sprintf( __( 'Deliveries failing since %s, the webhook is still active', 'hookvigil-for-woocommerce' ), $from );
		} elseif ( $incident['closed_at'] ) {
			/* translators: 1: start time, 2: end time */
			$period = sprintf( __( 'Disabled from %1$s to %2$s', 'hookvigil-for-woocommerce' ), $from, $to );
		} else {
			/* translators: %s: start time */
			$period = sprintf( __( 'Disabled since %s, still disabled', 'hookvigil-for-woocommerce' ), $from );
		}
		echo '<div class="wwfw-outage wwfw-tone-' . esc_attr( $tone ) . '">';
		echo '<p class="wwfw-outage-period"><strong>' . esc_html( $period ) . '</strong></p>';

		if ( ! WWFW_Missed_Orders::supports( $incident['topic'] ) ) {
			$text = $is_failing
				? __( 'Missed items cannot be listed for this topic. Every delivery in the period above failed.', 'hookvigil-for-woocommerce' )
				: __( 'Missed items cannot be listed for this topic. Every event in the window above was skipped.', 'hookvigil-for-woocommerce' );
			echo '<p>' . esc_html( $text ) . '</p></div>';
			return array();
		}

		$resource = WWFW_Items::resource( $incident['topic'] );
		$orders   = WWFW_Missed_Orders::collect( $incident );
		$failed   = array_keys( $orders['failed'] );
		$skipped  = $orders['skipped'];
		$all      = array_merge( $failed, $skipped );
		// What the dates cannot tell is said where the list is, also when it is empty.
		$limits = $is_failing ? '' : WWFW_Items::text( $resource, "{$resource}.created" === $incident['topic'] ? 'limits_created' : 'limits_updated' );
		if ( empty( $all ) ) {
			echo '<p>' . esc_html( WWFW_Items::text( $resource, $orders['resent'] ? 'none_left' : 'none_affected' ) ) . '</p>';
			self::render_resent( $orders['resent'], $resource );
			self::render_hint( $limits );
			echo '</div>';
			return array();
		}

		echo '<p>' . esc_html( WWFW_Items::count_text( $resource, 'undelivered', count( $all ), self::count_label( count( $all ) ) ) ) . '</p>';
		if ( $failed ) {
			/* translators: %s: number of orders, products or customers */
			$label = $is_failing ? '' : sprintf( __( 'Delivery failed (%s):', 'hookvigil-for-woocommerce' ), number_format_i18n( count( $failed ) ) );
			self::render_order_rows( $failed, $label, $orders['failed'], $webhook, $incident['topic'], $incident['key'], (int) $incident['opened_at'], count( $all ) );
		}
		if ( $skipped ) {
			/* translators: %s: number of orders, products or customers */
			$label = $failed ? sprintf( __( 'While the webhook was disabled (%s):', 'hookvigil-for-woocommerce' ), number_format_i18n( count( $skipped ) ) ) : '';
			self::render_order_rows( $skipped, $label, array(), $webhook, $incident['topic'], $incident['key'], (int) $incident['opened_at'], count( $all ) );
		}
		self::render_hint( $limits );
		if ( WWFW_Items::resource( $webhook->get_topic() ) !== $resource ) {
			self::render_hint( WWFW_Items::text( $resource, 'topic' ) );
		}
		self::render_resent( $orders['resent'], $resource );
		self::render_csv_button( $incident['key'], (int) $incident['opened_at'] );
		echo '</div>';
		return $all;
	}

	/**
	 * A short explanation under a list.
	 *
	 * @param string $text Text, or '' for none.
	 */
	private static function render_hint( $text ) {
		if ( '' !== $text ) {
			echo '<p class="description">' . esc_html( $text ) . '</p>';
		}
	}

	/**
	 * Name of an item as a link, or as plain text when the current user may not edit it.
	 *
	 * @param array  $item  Result of WWFW_Items::get().
	 * @param string $class CSS class.
	 * @return string Escaped HTML.
	 */
	private static function item_link( array $item, $class = '' ) {
		$class = '' === $class ? '' : ' class="' . esc_attr( $class ) . '"';
		return '' === $item['url']
			? '<span' . $class . '>' . esc_html( $item['label'] ) . '</span>'
			: '<a' . $class . ' href="' . esc_url( $item['url'] ) . '">' . esc_html( $item['label'] ) . '</a>';
	}

	/**
	 * The first 50 items, one per row: the first ten visible, the others folded.
	 *
	 * @param int[]      $order_ids IDs of orders, products or customers.
	 * @param string     $label     Label above the rows.
	 * @param array      $failed    ID => [ last response code, time of the last attempt ].
	 * @param WC_Webhook $webhook   Webhook.
	 * @param string     $topic     Topic of the outage.
	 * @param string     $key       Incident key.
	 * @param int        $opened    Opening time of the incident.
	 * @param int        $total     Number of items in the whole list.
	 */
	private static function render_order_rows( array $order_ids, $label, array $failed, $webhook, $topic, $key, $opened, $total ) {
		$resource   = WWFW_Items::resource( $topic );
		$can_send   = '' === WWFW_Resend::webhook_refusal( $webhook, $resource );
		$send_label = WWFW_Items::text( $resource, 'send_label' );
		$rows       = array();
		foreach ( array_slice( $order_ids, 0, 50 ) as $order_id ) {
			$item = WWFW_Items::get( $resource, $order_id );
			if ( ! $item ) {
				continue;
			}
			$row  = '<li>' . self::item_link( $item, 'product' === $resource ? 'wwfw-order wwfw-product' : 'wwfw-order' );
			$row .= '<span class="wwfw-order-why">' . esc_html( self::why_listed( $item, isset( $failed[ $order_id ] ) ? $failed[ $order_id ] : null, $topic ) ) . '</span>';
			if ( $can_send ) {
				$url = self::url(
					array(
						'webhook'  => $webhook->get_id(),
						'resend'   => $order_id,
						'incident' => $key,
						'opened'   => $opened,
					)
				);

				$row .= '<a class="button button-small" href="' . esc_url( $url ) . '" aria-label="' . esc_attr( sprintf( $send_label, $item['label'] ) ) . '">' . esc_html__( 'Send again', 'hookvigil-for-woocommerce' ) . '</a>';
			}
			$rows[] = $row . '</li>';
		}

		if ( '' !== $label ) {
			echo '<p class="wwfw-orders-label">' . esc_html( $label ) . '</p>';
		}
		echo '<ul class="wwfw-orders">' . implode( '', array_slice( $rows, 0, 10 ) ) . '</ul>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each row escaped above.
		$folded = array_slice( $rows, 10 );
		if ( $folded ) {
			$more = WWFW_Items::count_text( $resource, 'more', count( $folded ), number_format_i18n( count( $folded ) ) );
			echo '<details class="wwfw-more"><summary>' . esc_html( $more ) . '</summary><ul class="wwfw-orders">' . implode( '', $folded ) . '</ul></details>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each row escaped above.
		}
		if ( count( $order_ids ) > 50 ) {
			self::render_hint(
				$total >= WWFW_Missed_Orders::LIMIT
					? sprintf( WWFW_Items::text( $resource, 'full' ), number_format_i18n( WWFW_Missed_Orders::LIMIT ) )
					: WWFW_Items::text( $resource, 'first_50' )
			);
		}
	}

	/**
	 * Why an item is listed.
	 *
	 * @param array      $item    Result of WWFW_Items::get().
	 * @param array|null $attempt [ last response code, time of the last attempt ] of a failed delivery.
	 * @param string     $topic   Topic of the outage.
	 * @return string
	 */
	private static function why_listed( array $item, $attempt, $topic ) {
		if ( $attempt ) {
			return WWFW_Alert::describe_error( $attempt[0] ) . "\u{00A0}· " . WWFW_Alert::format_time( $attempt[1], false );
		}
		$created = 1 === preg_match( '/\.created$/', $topic );
		$date    = $created ? $item['created'] : $item['modified'];
		if ( ! $date ) {
			return '';
		}
		$time = WWFW_Alert::format_time( $date, false );
		return $created
			/* translators: %s: date and time */
			? sprintf( __( 'Created %s', 'hookvigil-for-woocommerce' ), $time )
			/* translators: %s: date and time */
			: sprintf( __( 'Changed %s', 'hookvigil-for-woocommerce' ), $time );
	}

	/**
	 * Items delivered again by hand.
	 *
	 * @param array<int,int> $resent   ID => time of the manual delivery.
	 * @param string         $resource Resource.
	 */
	private static function render_resent( array $resent, $resource ) {
		if ( ! $resent ) {
			return;
		}
		arsort( $resent );
		$links = array();
		foreach ( array_slice( $resent, 0, 50, true ) as $order_id => $time ) {
			$item = WWFW_Items::get( $resource, $order_id );
			if ( $item ) {
				$links[] = '<span class="wwfw-resent-order">' . self::item_link( $item ) . ' <span class="wwfw-muted">' . esc_html( WWFW_Alert::format_time( $time, false ) ) . '</span></span>';
			}
		}
		/* translators: %s: number of orders, products or customers */
		echo '<p class="wwfw-resent"><span class="wwfw-orders-label">' . esc_html( sprintf( __( 'Delivered again (%s):', 'hookvigil-for-woocommerce' ), number_format_i18n( count( $resent ) ) ) ) . '</span> ';
		echo implode( ' ', $links ) . ( count( $resent ) > 50 ? ' …' : '' ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- each link escaped above.
	}

	/**
	 * Confirmation before an item is sent again.
	 *
	 * @param int    $webhook_id Webhook ID.
	 * @param int    $order_id   Order ID.
	 * @param string $key        Incident key.
	 * @param int    $opened     Opening time of the incident.
	 */
	private static function render_resend( $webhook_id, $order_id, $key, $opened ) {
		$webhook  = wc_get_webhook( $webhook_id );
		$orders   = WWFW_Resend::orders( $webhook_id, $key, $opened );
		$resource = $orders ? $orders['resource'] : WWFW_Missed_Orders::webhook_resource( $webhook_id );
		$resource = '' === $resource ? 'order' : $resource;
		$item     = WWFW_Items::get( $resource, $order_id );
		$refusal  = WWFW_Resend::refusal( $webhook, $order_id, $key, $opened, $resource );
		$back     = self::url( array( 'webhook' => $webhook_id ) );
		echo '<p class="wwfw-back"><a href="' . esc_url( $back ) . '">&larr; ' . esc_html( $webhook ? $webhook->get_name() : __( 'All webhooks', 'hookvigil-for-woocommerce' ) ) . '</a></p>';
		if ( '' !== $refusal || ! $item ) {
			echo '<div class="wwfw-empty"><p><strong>' . esc_html__( 'Nothing was sent.', 'hookvigil-for-woocommerce' ) . '</strong></p><p>' . esc_html( self::refusal_text( '' === $refusal ? 'unlisted' : $refusal, $order_id, $resource ) ) . '</p></div>';
			return;
		}

		$host = (string) wp_parse_url( $webhook->get_delivery_url(), PHP_URL_HOST );
		echo '<div class="wwfw-card"><h2>' . esc_html( sprintf( WWFW_Items::text( $resource, 'send_title' ), $item['label'] ) ) . '</h2>';

		$failure = WWFW_Resend::last_failure( $webhook_id );
		if ( $failure ) {
			echo '<div class="notice notice-error inline"><p>' . esc_html(
				sprintf(
					WWFW_Items::text( $failure[3], 'last_failed' ),
					human_time_diff( $failure[2] ),
					WWFW_Items::label( $failure[3], $failure[0] ),
					WWFW_Alert::describe_error( $failure[1] )
				)
			) . '</p></div>';
		}
		echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'A duplicate is possible.', 'hookvigil-for-woocommerce' ) . '</strong> ' . esc_html(
			sprintf( WWFW_Items::text( $resource, 'duplicate' ), $host )
		) . '</p></div>';

		echo '<dl class="wwfw-facts">';
		echo '<dt>' . esc_html( WWFW_Items::text( $resource, 'fact' ) ) . '</dt><dd>' . self::item_link( $item ) . ( '' === $item['facts'] ? '' : ' · ' . $item['facts'] ) . '</dd>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in item_link() and WWFW_Items::get().
		echo '<dt>' . esc_html__( 'Why it is listed', 'hookvigil-for-woocommerce' ) . '</dt><dd>' . esc_html( self::why_listed( $item, isset( $orders['failed'][ $order_id ] ) ? $orders['failed'][ $order_id ] : null, $orders['topic'] ) ) . '</dd>';
		echo '<dt>' . esc_html__( 'Webhook', 'hookvigil-for-woocommerce' ) . '</dt><dd>' . esc_html( $webhook->get_name() ) . ' <code>' . esc_html( $webhook->get_topic() ) . '</code></dd>';
		echo '<dt>' . esc_html__( 'Delivers to', 'hookvigil-for-woocommerce' ) . '</dt><dd>' . esc_html( $host ) . '</dd>';
		echo '</dl>';
		echo '<p>' . esc_html( WWFW_Items::text( $resource, 'once' ) );
		if ( 'disabled' === $webhook->get_status() ) {
			echo ' ' . esc_html( WWFW_Items::text( $resource, 'stays_disabled' ) );
		}
		echo '</p>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		foreach ( array(
			'action'     => 'wwfw_resend',
			'webhook_id' => $webhook_id,
			'order_id'   => $order_id,
			'resource'   => $resource,
			'incident'   => $key,
			'opened'     => $opened,
		) as $name => $value ) {
			echo '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( (string) $value ) . '">';
		}
		wp_nonce_field( self::resend_nonce( $webhook_id, $order_id, $resource ) );
		echo '<p class="wwfw-actions"><button type="submit" class="button button-primary">';
		echo esc_html( sprintf( WWFW_Items::text( $resource, 'send_button' ), $item['label'] ) );
		echo '</button> <a class="button" href="' . esc_url( $back ) . '">' . esc_html__( 'Cancel', 'hookvigil-for-woocommerce' ) . '</a></p></form></div>';
	}

	/**
	 * Nonce action of a re-send: bound to the webhook and the item.
	 *
	 * @param int    $webhook_id Webhook ID.
	 * @param int    $order_id   ID of the order, product or customer.
	 * @param string $resource   Resource.
	 * @return string
	 */
	private static function resend_nonce( $webhook_id, $order_id, $resource ) {
		return 'wwfw_resend_' . $webhook_id . '_' . $order_id . ( 'order' === $resource ? '' : '_' . $resource );
	}

	/**
	 * Why nothing was sent.
	 *
	 * @param string $reason   Result kind of WWFW_Resend.
	 * @param int    $order_id ID of the order, product or customer.
	 * @param string $resource Resource.
	 * @return string
	 */
	private static function refusal_text( $reason, $order_id, $resource ) {
		$texts = array(
			'no_webhook' => __( 'This webhook no longer exists.', 'hookvigil-for-woocommerce' ),
			'paused'     => __( 'This webhook is paused. Activate it in WooCommerce first.', 'hookvigil-for-woocommerce' ),
			'held'       => __( 'Another plugin on this site holds back deliveries of this webhook.', 'hookvigil-for-woocommerce' ),
		);
		if ( isset( $texts[ $reason ] ) ) {
			return $texts[ $reason ];
		}
		return in_array( $reason, array( 'topic', 'done', 'unlisted', 'busy', 'unreadable' ), true )
			? sprintf( WWFW_Items::text( $resource, $reason ), WWFW_Items::label( $resource, $order_id ) )
			: '';
	}

	/**
	 * Result of the last manual re-send of this user.
	 */
	private static function render_resend_notice() {
		$result = WWFW_Resend::take_result();
		if ( ! $result ) {
			return;
		}
		$resource = $result['resource'];
		$label    = WWFW_Items::label( $resource, $result['order'] );
		$type     = 'error';
		if ( 'delivered' === $result['kind'] ) {
			$type = 'success';
			$text = sprintf( WWFW_Items::text( $resource, 'delivered' ), $label, WWFW_Alert::describe_error( $result['code'] ) );
		} elseif ( 'failed' === $result['kind'] ) {
			$text = sprintf( WWFW_Items::text( $resource, 'failed' ), $label, WWFW_Alert::describe_error( $result['code'] ) );
		} elseif ( 'error' === $result['kind'] ) {
			$text = sprintf( WWFW_Items::text( $resource, 'error' ), $label );
		} else {
			$type = 'warning';
			$text = __( 'Nothing was sent.', 'hookvigil-for-woocommerce' ) . ' ' . self::refusal_text( $result['kind'], $result['order'], $resource );
		}
		printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $type ), esc_html( $text ) );
	}

	/**
	 * "Download CSV" button.
	 *
	 * @param string $key    Incident key.
	 * @param int    $opened Opening time of the incident.
	 */
	private static function render_csv_button( $key, $opened ) {
		$csv = wp_nonce_url(
			add_query_arg(
				array(
					'action'   => 'wwfw_missed_csv',
					'incident' => $key,
					'opened'   => $opened,
				),
				admin_url( 'admin-post.php' )
			),
			'wwfw_missed_csv'
		);
		echo '<p><a class="button" href="' . esc_url( $csv ) . '">' . esc_html__( 'Download CSV', 'hookvigil-for-woocommerce' ) . '</a></p>';
	}

	/**
	 * Number of items, "1,000+" when the list is full.
	 *
	 * @param int $count Number of items.
	 * @return string
	 */
	private static function count_label( $count ) {
		return number_format_i18n( $count ) . ( $count >= WWFW_Missed_Orders::LIMIT ? '+' : '' );
	}

	/**
	 * Whether deliveries of an active webhook keep failing.
	 *
	 * @param WC_Webhook $webhook Webhook.
	 * @return bool
	 */
	private static function is_failing( $webhook ) {
		return 'active' === $webhook->get_status() && null !== WWFW_Incidents::find_open( 'webhook_failing:' . (int) $webhook->get_id() );
	}

	/**
	 * Settings tab.
	 */
	private static function render_settings() {
		$s = WWFW_Settings::all();
		// Custom admin pages do not print the "Settings saved" notice on their own.
		settings_errors();
		echo '<form method="post" action="options.php">';
		settings_fields( self::GROUP );
		$name = WWFW_Settings::OPTION;
		?>
		<h2><?php esc_html_e( 'Email', 'hookvigil-for-woocommerce' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Send email alerts', 'hookvigil-for-woocommerce' ); ?></th>
				<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[email_enabled]" value="1" <?php checked( $s['email_enabled'] ); ?>> <?php esc_html_e( 'Enabled', 'hookvigil-for-woocommerce' ); ?></label></td>
			</tr>
			<tr>
				<th scope="row"><label for="wwfw-email"><?php esc_html_e( 'Recipients', 'hookvigil-for-woocommerce' ); ?></label></th>
				<td><input id="wwfw-email" class="regular-text" type="text" name="<?php echo esc_attr( $name ); ?>[email_recipients]" value="<?php echo esc_attr( $s['email_recipients'] ); ?>">
				<p class="description"><?php esc_html_e( 'Separate several addresses with commas.', 'hookvigil-for-woocommerce' ); ?></p></td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'Telegram', 'hookvigil-for-woocommerce' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Send Telegram alerts', 'hookvigil-for-woocommerce' ); ?></th>
				<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[telegram_enabled]" value="1" <?php checked( $s['telegram_enabled'] ); ?>> <?php esc_html_e( 'Enabled', 'hookvigil-for-woocommerce' ); ?></label></td>
			</tr>
			<tr>
				<th scope="row"><label for="wwfw-tg-token"><?php esc_html_e( 'Bot token', 'hookvigil-for-woocommerce' ); ?></label></th>
				<td><input id="wwfw-tg-token" class="regular-text" type="password" autocomplete="off" name="<?php echo esc_attr( $name ); ?>[telegram_token]" value="" placeholder="<?php echo esc_attr( WWFW_Settings::mask( $s['telegram_token'] ) ); ?>">
				<?php if ( '' !== $s['telegram_token'] ) : ?>
					<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[telegram_clear]" value="1"> <?php esc_html_e( 'Remove saved token', 'hookvigil-for-woocommerce' ); ?></label>
				<?php endif; ?>
				<p class="description"><?php esc_html_e( 'Create a bot with @BotFather. Leave empty to keep the saved token.', 'hookvigil-for-woocommerce' ); ?></p></td>
			</tr>
			<tr>
				<th scope="row"><label for="wwfw-tg-chat"><?php esc_html_e( 'Chat ID', 'hookvigil-for-woocommerce' ); ?></label></th>
				<td><input id="wwfw-tg-chat" class="regular-text" type="text" name="<?php echo esc_attr( $name ); ?>[telegram_chat_id]" value="<?php echo esc_attr( $s['telegram_chat_id'] ); ?>"></td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'Slack', 'hookvigil-for-woocommerce' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Send Slack alerts', 'hookvigil-for-woocommerce' ); ?></th>
				<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[slack_enabled]" value="1" <?php checked( $s['slack_enabled'] ); ?>> <?php esc_html_e( 'Enabled', 'hookvigil-for-woocommerce' ); ?></label></td>
			</tr>
			<tr>
				<th scope="row"><label for="wwfw-slack"><?php esc_html_e( 'Incoming webhook URL', 'hookvigil-for-woocommerce' ); ?></label></th>
				<td><input id="wwfw-slack" class="regular-text" type="password" autocomplete="off" name="<?php echo esc_attr( $name ); ?>[slack_webhook_url]" value="" placeholder="<?php echo esc_attr( WWFW_Settings::mask( $s['slack_webhook_url'] ) ); ?>">
				<?php if ( '' !== $s['slack_webhook_url'] ) : ?>
					<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[slack_clear]" value="1"> <?php esc_html_e( 'Remove saved URL', 'hookvigil-for-woocommerce' ); ?></label>
				<?php endif; ?>
				<p class="description"><?php esc_html_e( 'Leave empty to keep the saved URL.', 'hookvigil-for-woocommerce' ); ?></p></td>
			</tr>
		</table>

		<h2><?php esc_html_e( 'Thresholds', 'hookvigil-for-woocommerce' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="wwfw-streak"><?php esc_html_e( 'Early alert after (failed deliveries in a row)', 'hookvigil-for-woocommerce' ); ?></label></th>
				<td><input id="wwfw-streak" type="number" min="0" max="100" name="<?php echo esc_attr( $name ); ?>[streak_alert]" value="<?php echo esc_attr( (string) $s['streak_alert'] ); ?>">
				<p class="description">
				<?php
				/* translators: %d: number of failed deliveries in a row */
				echo esc_html( sprintf( __( 'WooCommerce disables a webhook after %d failed deliveries in a row. Choose a lower number to hear about it before that. 0 turns early alerts off.', 'hookvigil-for-woocommerce' ), WWFW_Monitor::disable_limit() ) );
				?>
				</p></td>
			</tr>
			<tr>
				<th scope="row"><label for="wwfw-backlog"><?php esc_html_e( 'Overdue delivery alert after (minutes)', 'hookvigil-for-woocommerce' ); ?></label></th>
				<td><input id="wwfw-backlog" type="number" min="5" max="240" name="<?php echo esc_attr( $name ); ?>[backlog_minutes]" value="<?php echo esc_attr( (string) $s['backlog_minutes'] ); ?>"></td>
			</tr>
			<tr id="wwfw-tasks-alert">
				<th scope="row"><label for="wwfw-tasks"><?php esc_html_e( 'Background task alert at (tasks)', 'hookvigil-for-woocommerce' ); ?></label></th>
				<td><input id="wwfw-tasks" type="number" min="0" max="10000" name="<?php echo esc_attr( $name ); ?>[tasks_alert]" value="<?php echo esc_attr( (string) $s['tasks_alert'] ); ?>">
				<p class="description"><?php esc_html_e( 'Watches the tasks of every plugin in the Action Scheduler queue: emails, syncs, subscriptions, imports. You get an alert when this many tasks are overdue, or failed in the last hour, and a notice when they run on time again. 0 turns this alert off.', 'hookvigil-for-woocommerce' ); ?></p></td>
			</tr>
			<tr>
				<th scope="row"><label for="wwfw-tasks-minutes"><?php esc_html_e( 'A background task is overdue after (minutes)', 'hookvigil-for-woocommerce' ); ?></label></th>
				<td><input id="wwfw-tasks-minutes" type="number" min="15" max="1440" name="<?php echo esc_attr( $name ); ?>[tasks_minutes]" value="<?php echo esc_attr( (string) $s['tasks_minutes'] ); ?>">
				<p class="description"><?php esc_html_e( 'On stores with little traffic WP-Cron runs less often; a longer time avoids alerts about tasks that are only a little late.', 'hookvigil-for-woocommerce' ); ?></p></td>
			</tr>
			<tr>
				<th scope="row"><label for="wwfw-reminder"><?php esc_html_e( 'Remind every (hours) while a problem is open', 'hookvigil-for-woocommerce' ); ?></label></th>
				<td><input id="wwfw-reminder" type="number" min="1" max="168" name="<?php echo esc_attr( $name ); ?>[reminder_hours]" value="<?php echo esc_attr( (string) $s['reminder_hours'] ); ?>"></td>
			</tr>
			<tr>
				<th scope="row"><label for="wwfw-retention"><?php esc_html_e( 'Keep delivery history (days)', 'hookvigil-for-woocommerce' ); ?></label></th>
				<td><input id="wwfw-retention" type="number" min="1" max="30" name="<?php echo esc_attr( $name ); ?>[retention_days]" value="<?php echo esc_attr( (string) $s['retention_days'] ); ?>"></td>
			</tr>
		</table>
		<?php
		submit_button();
		echo '</form>';

		echo '<h2>' . esc_html__( 'Test', 'hookvigil-for-woocommerce' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="wwfw_test_alert">';
		wp_nonce_field( 'wwfw_test_alert' );
		submit_button( __( 'Send test alert', 'hookvigil-for-woocommerce' ), 'secondary', 'submit', false );
		echo '</form>';

		$last = WWFW_Plugin::state( 'last_alert_results' );
		if ( is_array( $last ) && ! empty( $last['results'] ) ) {
			/* translators: %s: human time difference */
			echo '<h3>' . esc_html( sprintf( __( 'Last alert (%s ago)', 'hookvigil-for-woocommerce' ), human_time_diff( (int) $last['time'] ) ) ) . '</h3><ul class="wwfw-results">';
			foreach ( $last['results'] as $channel => $result ) {
				printf(
					'<li><strong>%s</strong> <span class="wwfw-status wwfw-status-%s"><span class="wwfw-dot" aria-hidden="true"></span>%s</span> <span class="wwfw-muted">%s</span></li>',
					esc_html( ucfirst( $channel ) ),
					$result['ok'] ? 'active' : 'disabled',
					$result['ok'] ? esc_html__( 'Sent', 'hookvigil-for-woocommerce' ) : esc_html__( 'Failed', 'hookvigil-for-woocommerce' ),
					esc_html( $result['message'] )
				);
			}
			echo '</ul>';
		}
	}

	/**
	 * Re-enable a webhook (admin-post).
	 */
	public static function handle_reenable() {
		$webhook_id = isset( $_GET['webhook_id'] ) ? absint( $_GET['webhook_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the ID is part of the nonce action checked below.
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'hookvigil-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'wwfw_reenable_' . $webhook_id );
		$ok = WWFW_Monitor::reenable( $webhook_id );
		wp_safe_redirect( self::url( array( 'wwfw_notice' => $ok ? 'reenabled' : 'reenable_failed' ) ) );
		exit;
	}

	/**
	 * Send one missed order, product or customer again (admin-post, POST only).
	 */
	public static function handle_resend() {
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_die( esc_html__( 'Use "Send again" in the list of the webhook and confirm there.', 'hookvigil-for-woocommerce' ), 405 );
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'hookvigil-for-woocommerce' ), 403 );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- the IDs and the kind of item are part of the nonce action checked below.
		$webhook_id = isset( $_POST['webhook_id'] ) ? absint( $_POST['webhook_id'] ) : 0;
		$order_id   = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		// A form opened before the update to 0.7.0 is about an order.
		$resource = isset( $_POST['resource'] ) ? WWFW_Items::resource( sanitize_key( wp_unslash( $_POST['resource'] ) ) . '.updated' ) : 'order';
		// phpcs:enable
		check_admin_referer( self::resend_nonce( $webhook_id, $order_id, $resource ) );
		$key    = isset( $_POST['incident'] ) ? sanitize_text_field( wp_unslash( $_POST['incident'] ) ) : '';
		$opened = isset( $_POST['opened'] ) ? absint( $_POST['opened'] ) : 0;

		// WooCommerce waits up to a minute for the receiver.
		wc_set_time_limit( 120 );
		WWFW_Resend::store_result( $webhook_id, $order_id, WWFW_Resend::send( $webhook_id, $order_id, $key, $opened, $resource ), $resource );
		wp_safe_redirect( self::url( array( 'webhook' => $webhook_id ) ) );
		exit;
	}

	/**
	 * Send a test alert (admin-post).
	 */
	public static function handle_test_alert() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'hookvigil-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'wwfw_test_alert' );
		$alert = WWFW_Alert::test();
		WWFW_Notifier::send( $alert['subject'], $alert['text'], $alert );
		wp_safe_redirect( self::url( array( 'tab' => 'settings' ) ) );
		exit;
	}

	/**
	 * Download missed orders, products or customers as CSV (admin-post).
	 */
	public static function handle_missed_csv() {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'hookvigil-for-woocommerce' ), 403 );
		}
		check_admin_referer( 'wwfw_missed_csv' );
		$key      = isset( $_GET['incident'] ) ? sanitize_text_field( wp_unslash( $_GET['incident'] ) ) : '';
		$opened   = isset( $_GET['opened'] ) ? absint( $_GET['opened'] ) : 0;
		if ( 0 === strpos( $key, WWFW_Missed_Orders::OTHER_PREFIX ) ) {
			$webhook = wc_get_webhook( absint( substr( $key, strlen( WWFW_Missed_Orders::OTHER_PREFIX ) ) ) );
			if ( ! $webhook || ! WWFW_Missed_Orders::supports( $webhook->get_topic() ) ) {
				wp_die( esc_html__( 'Webhook not found.', 'hookvigil-for-woocommerce' ), 404 );
			}
			WWFW_Missed_Orders::output_other_csv( $webhook->get_id() );
			exit;
		}
		$incident = WWFW_Incidents::find( $key, $opened );
		if ( ! $incident || ! WWFW_Missed_Orders::supports( $incident['topic'] ) ) {
			wp_die( esc_html__( 'Outage not found.', 'hookvigil-for-woocommerce' ), 404 );
		}
		WWFW_Missed_Orders::output_csv( $incident );
		exit;
	}

	/**
	 * Result notice after an admin action.
	 *
	 * @param string $notice Notice key.
	 */
	private static function render_action_notice( $notice ) {
		$messages = array(
			'reenabled'       => array( 'success', __( 'Webhook re-enabled and its failure counter reset.', 'hookvigil-for-woocommerce' ) ),
			'reenable_failed' => array( 'error', __( 'The webhook could not be re-enabled.', 'hookvigil-for-woocommerce' ) ),
		);
		if ( isset( $messages[ $notice ] ) ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $messages[ $notice ][0] ), esc_html( $messages[ $notice ][1] ) );
		}
	}

	/**
	 * "Re-enable and reset" button HTML (escaped).
	 *
	 * @param int $webhook_id Webhook ID.
	 * @return string
	 */
	private static function reenable_button( $webhook_id ) {
		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action'     => 'wwfw_reenable',
					'webhook_id' => $webhook_id,
				),
				admin_url( 'admin-post.php' )
			),
			'wwfw_reenable_' . $webhook_id
		);
		return '<a class="button button-primary" href="' . esc_url( $url ) . '">' . esc_html__( 'Re-enable and reset', 'hookvigil-for-woocommerce' ) . '</a>';
	}

	/**
	 * Status badge HTML (escaped).
	 *
	 * @param string $status Webhook status.
	 * @return string
	 */
	private static function status_badge( $status ) {
		$labels = array(
			'active'   => __( 'Active', 'hookvigil-for-woocommerce' ),
			'paused'   => __( 'Paused', 'hookvigil-for-woocommerce' ),
			'disabled' => __( 'Disabled', 'hookvigil-for-woocommerce' ),
			'failing'  => __( 'Failing', 'hookvigil-for-woocommerce' ),
		);
		$label  = isset( $labels[ $status ] ) ? $labels[ $status ] : ucfirst( (string) $status );
		return '<span class="wwfw-status wwfw-status-' . esc_attr( $status ) . '"><span class="wwfw-dot" aria-hidden="true"></span>' . esc_html( $label ) . '</span>';
	}

	/**
	 * "x ago" for a GMT datetime string.
	 *
	 * @param string $gmt_datetime Datetime (GMT) or empty.
	 * @return string
	 */
	private static function ago( $gmt_datetime ) {
		if ( '' === $gmt_datetime ) {
			return '—';
		}
		$ts = strtotime( $gmt_datetime . ' UTC' );
		/* translators: %s: human time difference */
		return $ts ? sprintf( __( '%s ago', 'hookvigil-for-woocommerce' ), human_time_diff( $ts ) ) : '—';
	}

	/**
	 * Admin page URL.
	 *
	 * @param array $args Query args.
	 * @return string
	 */
	public static function url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}
}
