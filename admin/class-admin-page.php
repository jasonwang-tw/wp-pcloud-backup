<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PCloud_Admin_Page {

	const OPTION_KEY = 'pcloud_backup_settings';

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'wp_ajax_pcloud_test_connection', array( $this, 'ajax_test_connection' ) );
		add_action( 'wp_ajax_pcloud_validate_token', array( $this, 'ajax_validate_token' ) );
		add_action( 'wp_ajax_pcloud_manual_backup', array( $this, 'ajax_manual_backup' ) );
		add_action( 'wp_ajax_pcloud_backup_status', array( $this, 'ajax_backup_status' ) );
		add_action( 'wp_ajax_pcloud_restore_backup', array( $this, 'ajax_restore_backup' ) );
		add_action( 'wp_ajax_pcloud_delete_backup', array( $this, 'ajax_delete_backup' ) );
		add_action( 'wp_ajax_pcloud_get_debug_log', array( $this, 'ajax_get_debug_log' ) );
		add_action( 'wp_ajax_pcloud_cancel_backup', array( $this, 'ajax_cancel_backup' ) );
		add_action( 'wp_ajax_pcloud_scan_remote_backups', array( $this, 'ajax_scan_remote_backups' ) );
		add_action( 'wp_ajax_pcloud_restore_status', array( $this, 'ajax_restore_status' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
	}

	public function add_menu() {
		add_menu_page(
			__( 'pCloud Backup', 'wp-pcloud-backup' ),
			__( 'pCloud Backup', 'wp-pcloud-backup' ),
			'manage_options',
			'pcloud-backup',
			array( $this, 'render_page' ),
			'dashicons-cloud-upload',
			80
		);
	}

	public function enqueue_scripts( $hook ) {
		if ( $hook !== 'toplevel_page_pcloud-backup' ) {
			return;
		}

		wp_enqueue_script(
			'pcloud-backup-admin',
			plugin_dir_url( PCLOUD_BACKUP_FILE ) . 'admin/admin.js',
			array( 'jquery' ),
			PCLOUD_BACKUP_VERSION,
			true
		);

		wp_localize_script(
			'pcloud-backup-admin',
			'pcloudBackup',
			array(
				'ajax_url'   => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'pcloud_backup_nonce' ),
				'i18n'       => array(
					'testing'        => __( 'Testing…', 'wp-pcloud-backup' ),
					'backing_up'     => __( 'Backup running in background', 'wp-pcloud-backup' ),
					'restoring'      => __( 'Restoring…', 'wp-pcloud-backup' ),
					'confirm_restore'=> __( 'This will overwrite existing files and database. Are you sure?', 'wp-pcloud-backup' ),
					'success'        => __( 'Success', 'wp-pcloud-backup' ),
					'error'          => __( 'Error', 'wp-pcloud-backup' ),
					'btn_test'       => __( 'Test Connection', 'wp-pcloud-backup' ),
					'btn_backup'     => __( 'Run Backup Now', 'wp-pcloud-backup' ),
					'btn_restore'    => __( 'Restore', 'wp-pcloud-backup' ),
					'progress_label' => __( 'Backup in progress… this may take several minutes.', 'wp-pcloud-backup' ),
					'progress_done'  => __( 'Backup completed!', 'wp-pcloud-backup' ),
					'progress_error' => __( 'Backup failed.', 'wp-pcloud-backup' ),
					'confirm_delete' => __( 'This will permanently delete the backup from pCloud. Continue?', 'wp-pcloud-backup' ),
					'confirm_cancel' => __( 'Cancel the running backup and clear temp files?', 'wp-pcloud-backup' ),
					'confirm_restore_wpconfig'      => __( 'Also restore wp-config.php?

This file contains database credentials and secret keys.

OK = yes, restore wp-config.php
Cancel = skip (safe default)', 'wp-pcloud-backup' ),
					'confirm_restore_wpconfig_mode' => __( 'Choose restore mode for wp-config.php:

OK  →  Keep current DB credentials
       (safe — same environment, only restores secret keys & custom settings)

Cancel  →  Full restore
           (use backup DB credentials — for server migration only)
           ⚠️ Site will break if DB settings differ from current environment', 'wp-pcloud-backup' ),
					'deleting'       => __( 'Deleting…', 'wp-pcloud-backup' ),
					'btn_delete'     => __( 'Delete', 'wp-pcloud-backup' ),
					'btn_show_log'         => __( 'Show Log', 'wp-pcloud-backup' ),
					'btn_hide_log'         => __( 'Hide Log', 'wp-pcloud-backup' ),
					'btn_scan'             => __( 'Scan Remote Backups', 'wp-pcloud-backup' ),
					'restore_progress_label' => __( 'Restore in progress… this may take several minutes.', 'wp-pcloud-backup' ),
					'restore_progress_done'  => __( 'Restore completed!', 'wp-pcloud-backup' ),
					'restore_progress_error' => __( 'Restore failed.', 'wp-pcloud-backup' ),
					'scanning'             => __( 'Scanning…', 'wp-pcloud-backup' ),
					'no_remote_backups'    => __( 'No backup files found in remote folder.', 'wp-pcloud-backup' ),
					'remote_backups_found' => __( 'backup(s) found', 'wp-pcloud-backup' ),
					'col_modified'         => __( 'Modified', 'wp-pcloud-backup' ),
					'col_filename'         => __( 'Filename', 'wp-pcloud-backup' ),
					'col_size'             => __( 'Size', 'wp-pcloud-backup' ),
					'col_actions'          => __( 'Actions', 'wp-pcloud-backup' ),
					'btn_refresh_remote'   => __( 'Refresh from pCloud', 'wp-pcloud-backup' ),
					'orphan_title'         => __( 'Also found on pCloud (not in local log):', 'wp-pcloud-backup' ),
				),
			)
		);

		wp_enqueue_style(
			'pcloud-backup-admin',
			plugin_dir_url( PCLOUD_BACKUP_FILE ) . 'admin/admin.css',
			array(),
			PCLOUD_BACKUP_VERSION
		);
	}

	public function register_settings() {
		register_setting(
			'pcloud_backup_options_group',
			self::OPTION_KEY,
			array(
				'sanitize_callback' => array( $this, 'sanitize_settings' ),
			)
		);

		// Section: Account
		add_settings_section(
			'pcloud_account_section',
			__( 'pCloud Account', 'wp-pcloud-backup' ),
			null,
			'pcloud-backup'
		);

		add_settings_field(
			'username',
			__( 'Email', 'wp-pcloud-backup' ),
			array( $this, 'field_text' ),
			'pcloud-backup',
			'pcloud_account_section',
			array( 'key' => 'username', 'type' => 'email' )
		);

		add_settings_field(
			'password',
			__( 'Password', 'wp-pcloud-backup' ),
			array( $this, 'field_password' ),
			'pcloud-backup',
			'pcloud_account_section',
			array( 'key' => 'password' )
		);

		add_settings_field(
			'server',
			__( 'Server', 'wp-pcloud-backup' ),
			array( $this, 'field_select' ),
			'pcloud-backup',
			'pcloud_account_section',
			array(
				'key'     => 'server',
				'options' => array(
					'us' => __( 'US (api.pcloud.com)', 'wp-pcloud-backup' ),
					'eu' => __( 'EU (eapi.pcloud.com)', 'wp-pcloud-backup' ),
				),
			)
		);

		// Section: Backup
		add_settings_section(
			'pcloud_backup_section',
			__( 'Backup Settings', 'wp-pcloud-backup' ),
			null,
			'pcloud-backup'
		);

		add_settings_field(
			'backup_path',
			__( 'Local Backup Path', 'wp-pcloud-backup' ),
			array( $this, 'field_text' ),
			'pcloud-backup',
			'pcloud_backup_section',
			array( 'key' => 'backup_path', 'description' => __( 'Relative to ABSPATH (e.g. wp-content)', 'wp-pcloud-backup' ) )
		);

		add_settings_field(
			'include_db',
			__( 'Include Database', 'wp-pcloud-backup' ),
			array( $this, 'field_checkbox' ),
			'pcloud-backup',
			'pcloud_backup_section',
			array( 'key' => 'include_db', 'label' => __( 'Include database backup in archive', 'wp-pcloud-backup' ) )
		);

		add_settings_field(
			'remote_folder',
			__( 'Remote Folder', 'wp-pcloud-backup' ),
			array( $this, 'field_text' ),
			'pcloud-backup',
			'pcloud_backup_section',
			array( 'key' => 'remote_folder', 'description' => __( 'pCloud path (e.g. /WordPress-Backups)', 'wp-pcloud-backup' ) )
		);

		add_settings_field(
			'frequency',
			__( 'Backup Frequency', 'wp-pcloud-backup' ),
			array( $this, 'field_select' ),
			'pcloud-backup',
			'pcloud_backup_section',
			array(
				'key'     => 'frequency',
				'options' => array(
					'daily'   => __( 'Daily', 'wp-pcloud-backup' ),
					'weekly'  => __( 'Weekly', 'wp-pcloud-backup' ),
					'monthly' => __( 'Monthly', 'wp-pcloud-backup' ),
				),
			)
		);

		add_settings_field(
			'retention_days',
			__( 'Retention Days', 'wp-pcloud-backup' ),
			array( $this, 'field_number' ),
			'pcloud-backup',
			'pcloud_backup_section',
			array( 'key' => 'retention_days', 'min' => 1, 'max' => 365 )
		);
	}

	public function sanitize_settings( $input ) {
		$old      = get_option( self::OPTION_KEY, array() );
		$api      = new PCloud_API();
		$clean    = array();

		$clean['username']       = sanitize_email( $input['username'] ?? '' );
		$clean['server']         = in_array( $input['server'] ?? '', array( 'us', 'eu' ), true ) ? $input['server'] : 'us';
		$clean['backup_path']    = sanitize_text_field( $input['backup_path'] ?? 'wp-content' );
		$clean['include_db']     = ! empty( $input['include_db'] );
		$clean['remote_folder']  = '/' . ltrim( sanitize_text_field( $input['remote_folder'] ?? 'WordPress-Backups' ), '/' );
		$clean['retention_days']  = max( 1, (int) ( $input['retention_days'] ?? 30 ) );
		$clean['direct_token']   = sanitize_text_field( $input['direct_token'] ?? '' );

		// Time fields
		$clean['backup_hour']     = max( 0, min( 23, (int) ( $input['backup_hour']   ?? 2 ) ) );
		$clean['backup_minute']   = in_array( (int) ( $input['backup_minute'] ?? 0 ), array( 0, 15, 30, 45 ), true )
			? (int) $input['backup_minute']
			: 0;
		$clean['backup_weekday']  = max( 0, min( 6, (int) ( $input['backup_weekday']  ?? 1 ) ) );
		$clean['backup_monthday'] = max( 1, min( 28, (int) ( $input['backup_monthday'] ?? 1 ) ) );

		// Frequency — always reschedule when any schedule-related field changes
		$new_freq = in_array( $input['frequency'] ?? '', array( 'daily', 'weekly', 'monthly' ), true )
			? $input['frequency']
			: 'daily';
		$clean['frequency'] = $new_freq;

		$schedule_changed =
			( $old['frequency']     ?? 'daily' ) !== $new_freq ||
			( $old['backup_hour']   ?? 2 )       !== $clean['backup_hour'] ||
			( $old['backup_minute'] ?? 0 )       !== $clean['backup_minute'] ||
			( $old['backup_weekday']  ?? 1 )     !== $clean['backup_weekday'] ||
			( $old['backup_monthday'] ?? 1 )     !== $clean['backup_monthday'];

		if ( $schedule_changed ) {
			$scheduler = new PCloud_Scheduler();
			$scheduler->reschedule( $clean );
		}

		// Password: only re-encrypt if a new value was submitted
		$raw_password = $input['password'] ?? '';
		if ( $raw_password !== '' ) {
			// Check if the submitted value is different from the stored encrypted value
			$clean['password'] = $api->encrypt_password( $raw_password );
		} else {
			$clean['password'] = $old['password'] ?? '';
		}

		return $clean;
	}

	// ------------------------------------------------------------------
	// Field renderers
	// ------------------------------------------------------------------

	public function field_text( $args ) {
		$settings = get_option( self::OPTION_KEY, array() );
		$key      = $args['key'];
		$type     = $args['type'] ?? 'text';
		$value    = esc_attr( $settings[ $key ] ?? '' );
		$desc     = isset( $args['description'] ) ? '<p class="description">' . esc_html( $args['description'] ) . '</p>' : '';
		echo '<input type="' . esc_attr( $type ) . '" name="' . esc_attr( self::OPTION_KEY ) . '[' . esc_attr( $key ) . ']" value="' . $value . '" class="regular-text">' . $desc; // phpcs:ignore WordPress.Security.EscapeOutput
	}

	public function field_password( $args ) {
		$key = $args['key'];
		echo '<input type="password" name="' . esc_attr( self::OPTION_KEY ) . '[' . esc_attr( $key ) . ']" value="" class="regular-text" placeholder="' . esc_attr__( 'Leave blank to keep existing password', 'wp-pcloud-backup' ) . '">';
	}

	public function field_select( $args ) {
		$settings = get_option( self::OPTION_KEY, array() );
		$key      = $args['key'];
		$current  = $settings[ $key ] ?? '';
		echo '<select name="' . esc_attr( self::OPTION_KEY ) . '[' . esc_attr( $key ) . ']">';
		foreach ( $args['options'] as $val => $label ) {
			echo '<option value="' . esc_attr( $val ) . '"' . selected( $current, $val, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select>';
	}

	public function field_checkbox( $args ) {
		$settings = get_option( self::OPTION_KEY, array() );
		$key      = $args['key'];
		$checked  = ! empty( $settings[ $key ] );
		echo '<label><input type="checkbox" name="' . esc_attr( self::OPTION_KEY ) . '[' . esc_attr( $key ) . ']" value="1"' . checked( $checked, true, false ) . '> ' . esc_html( $args['label'] ) . '</label>';
	}

	public function field_number( $args ) {
		$settings = get_option( self::OPTION_KEY, array() );
		$key      = $args['key'];
		$value    = (int) ( $settings[ $key ] ?? 30 );
		$min      = (int) ( $args['min'] ?? 1 );
		$max      = (int) ( $args['max'] ?? 365 );
		echo '<input type="number" name="' . esc_attr( self::OPTION_KEY ) . '[' . esc_attr( $key ) . ']" value="' . esc_attr( $value ) . '" min="' . esc_attr( $min ) . '" max="' . esc_attr( $max ) . '" class="small-text">';
	}

	// ------------------------------------------------------------------
	// Page render
	// ------------------------------------------------------------------

	public function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'wp-pcloud-backup' ) );
		}
		require_once PCLOUD_BACKUP_DIR . 'admin/views/settings.php';
	}

	// ------------------------------------------------------------------
	// AJAX handlers
	// ------------------------------------------------------------------

	public function ajax_test_connection() {
		check_ajax_referer( 'pcloud_backup_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-pcloud-backup' ) ) );
		}

		// Force fresh token
		delete_option( 'pcloud_auth_token' );
		delete_option( 'pcloud_token_expires' );

		$api    = new PCloud_API();
		$result = $api->get_token();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array( 'message' => __( 'Connection successful!', 'wp-pcloud-backup' ) ) );
	}

	/**
	 * Validate the Access Token (posted, or the saved/cached one) against
	 * pCloud /userinfo and return the account email + storage usage.
	 */
	public function ajax_validate_token() {
		check_ajax_referer( 'pcloud_backup_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-pcloud-backup' ) ) );
		}

		// Validate the token currently in the field (may be unsaved); fall back
		// to the saved/cached token when the field is left blank.
		$token = isset( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';
		$api   = new PCloud_API();
		$info  = $api->validate_token( $token );

		if ( is_wp_error( $info ) ) {
			wp_send_json_error( array( 'message' => $info->get_error_message() ) );
		}

		$usage = '';
		if ( ! empty( $info['quota'] ) ) {
			$usage = sprintf(
				/* translators: 1: used storage, 2: total storage */
				__( '%1$s of %2$s used', 'wp-pcloud-backup' ),
				size_format( $info['used'] ),
				size_format( $info['quota'] )
			);
		}

		wp_send_json_success(
			array(
				'message' => sprintf(
					/* translators: %s = pCloud account email */
					__( 'Token valid — signed in as %s', 'wp-pcloud-backup' ),
					$info['email']
				),
				'usage'   => $usage,
			)
		);
	}

	public function ajax_manual_backup() {
		check_ajax_referer( 'pcloud_backup_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-pcloud-backup' ) ) );
		}

		$started_at = time();
		update_option( 'pcloud_backup_running', $started_at );

		// Close the HTTP connection immediately so the browser doesn't wait.
		// PHP continues executing after the response is flushed.
		$payload = wp_json_encode(
			array(
				'success' => true,
				'data'    => array(
					'status'     => 'started',
					'started_at' => $started_at,
					'message'    => __( 'Backup started in background…', 'wp-pcloud-backup' ),
				),
			)
		);

		header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
		header( 'Content-Length: ' . strlen( $payload ) );
		header( 'Connection: close' );

		// Discard any existing output buffers and send the response.
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		echo $payload; // phpcs:ignore WordPress.Security.EscapeOutput

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} else {
			flush();
		}

		// --- Browser connection is now closed; continue in background ---
		ignore_user_abort( true );
		set_time_limit( 600 );

		$engine = new PCloud_Backup_Engine();
		$engine->run();

		delete_option( 'pcloud_backup_running' );
		exit;
	}

	public function ajax_backup_status() {
		check_ajax_referer( 'pcloud_backup_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-pcloud-backup' ) ) );
		}

		$started_at = isset( $_GET['started_at'] ) ? (int) $_GET['started_at'] : 0;
		$running    = (int) get_option( 'pcloud_backup_running', 0 );

		// Detect stuck flag: if running for more than 30 minutes, treat as failed
		if ( $running && ( time() - $running ) > 1800 ) {
			delete_option( 'pcloud_backup_running' );
			wp_send_json_success( array(
				'status'  => 'done',
				'result'  => 'error',
				'message' => __( 'Backup timed out. Check server logs or try again.', 'wp-pcloud-backup' ),
			) );
		}

		// Still in progress
		if ( $running && $running >= $started_at ) {
			$step = get_option( 'pcloud_backup_step', array() );
			wp_send_json_success( array(
				'status'  => 'running',
				'step'    => isset( $step['step'] )    ? $step['step']    : '',
				'elapsed' => isset( $step['elapsed'] ) ? $step['elapsed'] : 0,
			) );
		}

		// Find log entry created after the backup started
		$log = get_option( 'pcloud_backup_log', array() );
		foreach ( $log as $entry ) {
			$entry_ts = isset( $entry['time'] ) ? strtotime( $entry['time'] ) : 0;
			if ( $entry_ts >= $started_at ) {
				wp_send_json_success(
					array(
						'status'   => 'done',
						'filename' => $entry['filename'],
						'size'     => size_format( $entry['size'] ),
						'elapsed'  => $entry['elapsed'],
						'result'   => $entry['status'],
						'message'  => $entry['status'] === 'success'
							? __( 'Backup completed successfully.', 'wp-pcloud-backup' )
							: __( 'Backup finished with errors.', 'wp-pcloud-backup' ),
					)
				);
			}
		}

		// Still running (log not written yet)
		wp_send_json_success( array( 'status' => 'running' ) );
	}

	public function ajax_restore_backup() {
		check_ajax_referer( 'pcloud_backup_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-pcloud-backup' ) ) );
		}

		$fileid   = isset( $_POST['fileid'] ) ? (int) $_POST['fileid'] : 0;
		$filename = isset( $_POST['filename'] ) ? sanitize_file_name( wp_unslash( $_POST['filename'] ) ) : '';

		if ( ! $fileid || ! $filename ) {
			wp_send_json_error( array( 'message' => __( 'Invalid restore parameters.', 'wp-pcloud-backup' ) ) );
		}

		$started_at = time();
		update_option( 'pcloud_restore_running', $started_at );
		delete_option( 'pcloud_restore_last_result' );

		// Close the HTTP connection immediately so the browser doesn't wait.
		$payload = wp_json_encode(
			array(
				'success' => true,
				'data'    => array(
					'status'     => 'started',
					'started_at' => $started_at,
					'message'    => __( 'Restore started in background…', 'wp-pcloud-backup' ),
				),
			)
		);

		header( 'Content-Type: application/json; charset=' . get_option( 'blog_charset' ) );
		header( 'Content-Length: ' . strlen( $payload ) );
		header( 'Connection: close' );

		while ( ob_get_level() ) {
			ob_end_clean();
		}
		echo $payload; // phpcs:ignore WordPress.Security.EscapeOutput

		if ( function_exists( 'fastcgi_finish_request' ) ) {
			fastcgi_finish_request();
		} else {
			flush();
		}

		// --- Browser connection is now closed; continue in background ---
		ignore_user_abort( true );
		set_time_limit( 600 );

		$allowed_modes = array( 'none', 'keep_db', 'full' );
		$wp_config_mode = isset( $_POST['restore_wp_config_mode'] )
			? sanitize_text_field( wp_unslash( $_POST['restore_wp_config_mode'] ) )
			: 'none';
		if ( ! in_array( $wp_config_mode, $allowed_modes, true ) ) {
			$wp_config_mode = 'none';
		}

		$options = array(
			'restore_wp_config_mode' => $wp_config_mode,
		);

		$engine = new PCloud_Restore_Engine();
		$result = $engine->run( $fileid, $filename, $options );

		if ( is_wp_error( $result ) ) {
			update_option( 'pcloud_restore_last_result', array(
				'result'     => 'error',
				'message'    => $result->get_error_message(),
				'started_at' => $started_at,
			) );
		} else {
			update_option( 'pcloud_restore_last_result', array(
				'result'     => 'success',
				'message'    => __( 'Restore completed successfully.', 'wp-pcloud-backup' ),
				'filename'   => $filename,
				'started_at' => $started_at,
			) );
		}

		delete_option( 'pcloud_restore_running' );
		exit;
	}

	public function ajax_restore_status() {
		check_ajax_referer( 'pcloud_backup_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-pcloud-backup' ) ) );
		}

		$started_at = isset( $_GET['started_at'] ) ? (int) $_GET['started_at'] : 0;
		$running    = (int) get_option( 'pcloud_restore_running', 0 );

		// Stuck detection: > 30 minutes
		if ( $running && ( time() - $running ) > 1800 ) {
			delete_option( 'pcloud_restore_running' );
			wp_send_json_success( array(
				'status'  => 'done',
				'result'  => 'error',
				'message' => __( 'Restore timed out. Check server logs.', 'wp-pcloud-backup' ),
			) );
		}

		// Check for completion result first (may be written slightly before flag is cleared)
		$last = get_option( 'pcloud_restore_last_result', array() );
		if ( ! empty( $last ) && isset( $last['started_at'] ) && $last['started_at'] >= $started_at && ! $running ) {
			wp_send_json_success( array(
				'status'  => 'done',
				'result'  => $last['result'],
				'message' => $last['message'],
			) );
		}

		// Still running — return current step
		$step = get_option( 'pcloud_restore_step', array() );
		wp_send_json_success( array(
			'status'  => 'running',
			'step'    => isset( $step['step'] )    ? $step['step']    : '',
			'elapsed' => isset( $step['elapsed'] ) ? $step['elapsed'] : 0,
		) );
	}

	public function ajax_delete_backup() {
		check_ajax_referer( 'pcloud_backup_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-pcloud-backup' ) ) );
		}

		$fileid   = isset( $_POST['fileid'] ) ? (int) $_POST['fileid'] : 0;
		$filename = isset( $_POST['filename'] ) ? sanitize_file_name( wp_unslash( $_POST['filename'] ) ) : '';

		if ( ! $fileid || ! $filename ) {
			wp_send_json_error( array( 'message' => __( 'Invalid parameters.', 'wp-pcloud-backup' ) ) );
		}

		// Delete from pCloud
		$api    = new PCloud_API();
		$result = $api->delete_file( $fileid );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		// Remove from local log
		$log = get_option( 'pcloud_backup_log', array() );
		$log = array_values( array_filter( $log, function ( $entry ) use ( $filename ) {
			return isset( $entry['filename'] ) && $entry['filename'] !== $filename;
		} ) );
		update_option( 'pcloud_backup_log', $log );

		wp_send_json_success( array( 'message' => __( 'Backup deleted successfully.', 'wp-pcloud-backup' ) ) );
	}

	public function ajax_get_debug_log() {
		check_ajax_referer( 'pcloud_backup_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-pcloud-backup' ) ) );
		}

		$lines   = array();
		$running = (int) get_option( 'pcloud_backup_running', 0 );
		$step    = get_option( 'pcloud_backup_step', array() );

		// Current step from wp_options
		if ( $running ) {
			$elapsed = time() - $running;
			$lines[] = sprintf( '[Running for %ds]', $elapsed );
		}
		if ( ! empty( $step['step'] ) ) {
			$lines[] = 'Current step: ' . $step['step'];
		}
		if ( ! empty( $step['elapsed'] ) ) {
			$lines[] = 'Step elapsed: ' . $step['elapsed'] . 's';
		}

		// Last 60 lines from PHP error log that contain [pCloud Backup]
		$error_log_path = ini_get( 'error_log' );
		if ( $error_log_path && is_readable( $error_log_path ) ) {
			$all  = file( $error_log_path );
			$pcl  = array_filter( $all, function ( $l ) {
				return strpos( $l, '[pCloud Backup]' ) !== false;
			} );
			$pcl  = array_slice( array_values( $pcl ), -60 );
			if ( $pcl ) {
				$lines[] = '';
				$lines[] = '--- PHP error_log (last 60 pCloud entries) ---';
				foreach ( $pcl as $line ) {
					$lines[] = rtrim( $line );
				}
			}
		} else {
			$lines[] = '';
			$lines[] = 'PHP error_log not readable (path: ' . ( $error_log_path ?: 'unknown' ) . ')';
			$lines[] = 'Check your server\'s error log manually for [pCloud Backup] entries.';
		}

		wp_send_json_success( array( 'log' => implode( "\n", $lines ) ) );
	}

	public function ajax_cancel_backup() {
		check_ajax_referer( 'pcloud_backup_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-pcloud-backup' ) ) );
		}

		// Clear running flags
		delete_option( 'pcloud_backup_running' );
		delete_option( 'pcloud_backup_step' );

		// Delete leftover temp files
		$temp_dir = WP_CONTENT_DIR . '/uploads/pcloud-backup-temp/';
		if ( is_dir( $temp_dir ) ) {
			foreach ( glob( $temp_dir . '*' ) as $file ) {
				if ( is_file( $file ) ) {
					unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				}
			}
		}

		wp_send_json_success( array( 'message' => __( 'Backup cancelled and temp files cleared.', 'wp-pcloud-backup' ) ) );
	}

	public function ajax_scan_remote_backups() {
		check_ajax_referer( 'pcloud_backup_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'wp-pcloud-backup' ) ) );
		}

		$settings      = get_option( self::OPTION_KEY, array() );
		$remote_folder = isset( $settings['remote_folder'] ) ? $settings['remote_folder'] : '/WordPress-Backups';

		$api   = new PCloud_API();
		$items = $api->list_folder_by_path( $remote_folder );

		if ( is_wp_error( $items ) ) {
			wp_send_json_error( array( 'message' => $items->get_error_message() ) );
		}

		$backups = array();
		foreach ( $items as $item ) {
			if ( ! empty( $item['isfolder'] ) ) {
				continue;
			}
			$name = isset( $item['name'] ) ? $item['name'] : '';
			if ( strtolower( substr( $name, -4 ) ) !== '.zip' ) {
				continue;
			}
			$modified_raw = isset( $item['modified'] ) ? $item['modified'] : '';
			$modified_ts  = $modified_raw ? strtotime( $modified_raw ) : 0;

			$backups[] = array(
				'fileid'   => isset( $item['fileid'] ) ? (int) $item['fileid'] : 0,
				'filename' => sanitize_file_name( $name ),
				'size'     => isset( $item['size'] ) ? size_format( (int) $item['size'] ) : '—',
				'modified' => $modified_ts ? wp_date( 'Y-m-d H:i:s', $modified_ts ) : '—',
			);
		}

		// Sort newest first (backup-YYYY-MM-DD-HHii.zip sorts correctly by filename)
		usort( $backups, function ( $a, $b ) {
			return strcmp( $b['filename'], $a['filename'] );
		} );

		wp_send_json_success( array(
			'backups' => $backups,
			'folder'  => $remote_folder,
			'count'   => count( $backups ),
		) );
	}
}
