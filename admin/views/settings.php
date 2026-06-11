<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$settings     = get_option( 'pcloud_backup_settings', array() );
$log          = get_option( 'pcloud_backup_log', array() );
$direct_token = isset( $settings['direct_token'] ) ? trim( $settings['direct_token'] ) : '';
$cached_valid = ( get_option( 'pcloud_auth_token', '' ) !== '' && time() < (int) get_option( 'pcloud_token_expires', 0 ) );
// A token is available if a manual Access Token is set, or a cached token is still valid.
$has_token    = ( '' !== $direct_token ) || $cached_valid;
?>
<div class="wrap">
	<h1><?php esc_html_e( 'pCloud Backup', 'wp-pcloud-backup' ); ?></h1>

	<div id="pcloud-notices"></div>

	<!-- Restore Progress (shown during active restore) -->
	<div id="pcloud-restore-progress-wrap" style="display:none;margin:12px 0;">
		<div id="pcloud-restore-progress-bar-outer">
			<div id="pcloud-restore-progress-bar-inner"></div>
		</div>
		<div id="pcloud-restore-progress-label"></div>
	</div>

	<form method="post" action="options.php">
		<?php settings_fields( 'pcloud_backup_options_group' ); ?>

		<!-- Account section -->
		<h2 class="title"><?php esc_html_e( 'pCloud Account', 'wp-pcloud-backup' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="pcloud_username"><?php esc_html_e( 'Email', 'wp-pcloud-backup' ); ?></label></th>
				<td>
					<input type="email" id="pcloud_username"
						name="pcloud_backup_settings[username]"
						value="<?php echo esc_attr( $settings['username'] ?? '' ); ?>"
						class="regular-text">
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="pcloud_password"><?php esc_html_e( 'Password', 'wp-pcloud-backup' ); ?></label></th>
				<td>
					<input type="password" id="pcloud_password"
						name="pcloud_backup_settings[password]"
						value=""
						autocomplete="current-password"
						class="regular-text"
						placeholder="<?php esc_attr_e( 'Leave blank to keep current password', 'wp-pcloud-backup' ); ?>">
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="pcloud_server"><?php esc_html_e( 'Server', 'wp-pcloud-backup' ); ?></label></th>
				<td>
					<select id="pcloud_server" name="pcloud_backup_settings[server]">
						<option value="us" <?php selected( $settings['server'] ?? 'us', 'us' ); ?>>
							<?php esc_html_e( 'US (api.pcloud.com)', 'wp-pcloud-backup' ); ?>
						</option>
						<option value="eu" <?php selected( $settings['server'] ?? 'us', 'eu' ); ?>>
							<?php esc_html_e( 'EU (eapi.pcloud.com)', 'wp-pcloud-backup' ); ?>
						</option>
					</select>
					&nbsp;
					<button type="button" id="pcloud-test-connection" class="button">
						<?php esc_html_e( 'Test Connection', 'wp-pcloud-backup' ); ?>
					</button>
					<span id="pcloud-test-result" style="margin-left:8px;"></span>
				</td>
			</tr>
			<tr>
				<th scope="row">
					<label for="pcloud_direct_token"><?php esc_html_e( 'Access Token', 'wp-pcloud-backup' ); ?></label>
					<span style="display:block;font-weight:600;color:#2271b1;font-size:11px;margin-top:2px;"><?php esc_html_e( '★ Recommended', 'wp-pcloud-backup' ); ?></span>
				</th>
				<td>
					<input type="password" id="pcloud_direct_token"
						name="pcloud_backup_settings[direct_token]"
						value="<?php echo esc_attr( $direct_token ); ?>"
						class="regular-text"
						placeholder="<?php esc_attr_e( 'Paste your pCloud auth token here', 'wp-pcloud-backup' ); ?>">
					<button type="button" id="pcloud-validate-token" class="button" style="margin-left:6px;">
						<?php esc_html_e( 'Validate Token', 'wp-pcloud-backup' ); ?>
					</button>
					<span id="pcloud-token-result" style="margin-left:8px;"></span>

					<?php if ( '' !== $direct_token ) : ?>
						<p class="description" style="color:#1a7f37;font-weight:600;margin-top:8px;">
							<span class="dashicons dashicons-yes-alt" style="vertical-align:middle;"></span>
							<?php esc_html_e( 'An Access Token is saved and will be used for all backups. Click "Validate Token" to confirm it still works.', 'wp-pcloud-backup' ); ?>
						</p>
					<?php else : ?>
						<p class="description" style="color:#b32d2e;font-weight:600;margin-top:8px;">
							<span class="dashicons dashicons-warning" style="vertical-align:middle;"></span>
							<?php esc_html_e( 'No Access Token saved. Automatic password login is blocked by pCloud on most servers, so paste a token below.', 'wp-pcloud-backup' ); ?>
						</p>
					<?php endif; ?>

					<div style="background:#f6f7f7;border:1px solid #dcdcde;border-radius:4px;padding:10px 14px;margin-top:8px;max-width:640px;">
						<strong><?php esc_html_e( 'How to get your token (about 30 seconds):', 'wp-pcloud-backup' ); ?></strong>
						<ol style="margin:8px 0 4px 18px;">
							<li><?php
								printf(
									/* translators: %s = pCloud web URL */
									wp_kses( __( 'Log in to pCloud in your browser at <a href="%s" target="_blank" rel="noopener">my.pcloud.com</a>.', 'wp-pcloud-backup' ), array( 'a' => array( 'href' => array(), 'target' => array(), 'rel' => array() ) ) ),
									'https://my.pcloud.com'
								);
							?></li>
							<li><?php echo wp_kses( __( 'Press <strong>F12</strong> to open Developer Tools, then open the <strong>Network</strong> tab.', 'wp-pcloud-backup' ), array( 'strong' => array() ) ); ?></li>
							<li><?php echo wp_kses( __( 'Click any folder in pCloud so it makes an API request to <code>eapi.pcloud.com</code> (or <code>api.pcloud.com</code>).', 'wp-pcloud-backup' ), array( 'strong' => array(), 'code' => array() ) ); ?></li>
							<li><?php echo wp_kses( __( 'Click that request and copy the long value of the <code>auth=</code> parameter from its URL.', 'wp-pcloud-backup' ), array( 'code' => array() ) ); ?></li>
							<li><?php echo wp_kses( __( 'Paste it above, click <strong>Validate Token</strong>, then <strong>Save Settings</strong>.', 'wp-pcloud-backup' ), array( 'strong' => array() ) ); ?></li>
						</ol>
						<p class="description" style="margin:4px 0 0;">
							<?php esc_html_e( 'This token matches your trusted browser device and is valid for about one year. Leave the Password field blank when using a token.', 'wp-pcloud-backup' ); ?>
						</p>
					</div>
				</td>
			</tr>
		</table>

		<!-- Backup settings section -->
		<h2 class="title"><?php esc_html_e( 'Backup Settings', 'wp-pcloud-backup' ); ?></h2>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="pcloud_backup_path"><?php esc_html_e( 'Local Backup Path', 'wp-pcloud-backup' ); ?></label></th>
				<td>
					<input type="text" id="pcloud_backup_path"
						name="pcloud_backup_settings[backup_path]"
						value="<?php echo esc_attr( $settings['backup_path'] ?? 'wp-content' ); ?>"
						class="regular-text">
					<p class="description"><?php esc_html_e( 'Relative to WordPress root (e.g. wp-content)', 'wp-pcloud-backup' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Include Database', 'wp-pcloud-backup' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="pcloud_backup_settings[include_db]" value="1"
							<?php checked( ! empty( $settings['include_db'] ) ); ?>>
						<?php esc_html_e( 'Include database backup in archive', 'wp-pcloud-backup' ); ?>
					</label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="pcloud_remote_folder"><?php esc_html_e( 'Remote Folder', 'wp-pcloud-backup' ); ?></label></th>
				<td>
					<input type="text" id="pcloud_remote_folder"
						name="pcloud_backup_settings[remote_folder]"
						value="<?php echo esc_attr( $settings['remote_folder'] ?? '/WordPress-Backups' ); ?>"
						class="regular-text">
					<p class="description"><?php esc_html_e( 'pCloud path (e.g. /WordPress-Backups)', 'wp-pcloud-backup' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Backup Schedule', 'wp-pcloud-backup' ); ?></th>
				<td>
					<?php
					$freq     = $settings['frequency']    ?? 'daily';
					$hour     = (int) ( $settings['backup_hour']     ?? 2 );
					$minute   = (int) ( $settings['backup_minute']   ?? 0 );
					$weekday  = (int) ( $settings['backup_weekday']  ?? 1 );
					$monthday = (int) ( $settings['backup_monthday'] ?? 1 );
					?>

					<!-- Frequency -->
					<select id="pcloud_frequency" name="pcloud_backup_settings[frequency]">
						<option value="daily"   <?php selected( $freq, 'daily' ); ?>><?php esc_html_e( 'Daily', 'wp-pcloud-backup' ); ?></option>
						<option value="weekly"  <?php selected( $freq, 'weekly' ); ?>><?php esc_html_e( 'Weekly', 'wp-pcloud-backup' ); ?></option>
						<option value="monthly" <?php selected( $freq, 'monthly' ); ?>><?php esc_html_e( 'Monthly', 'wp-pcloud-backup' ); ?></option>
					</select>

					<!-- Weekly: day of week -->
					<span id="pcloud-weekday-wrap" style="margin-left:8px;<?php echo $freq !== 'weekly' ? 'display:none;' : ''; ?>">
						<label><?php esc_html_e( 'on', 'wp-pcloud-backup' ); ?>&nbsp;
						<select name="pcloud_backup_settings[backup_weekday]">
							<?php
							$days = array(
								0 => __( 'Sunday', 'wp-pcloud-backup' ),
								1 => __( 'Monday', 'wp-pcloud-backup' ),
								2 => __( 'Tuesday', 'wp-pcloud-backup' ),
								3 => __( 'Wednesday', 'wp-pcloud-backup' ),
								4 => __( 'Thursday', 'wp-pcloud-backup' ),
								5 => __( 'Friday', 'wp-pcloud-backup' ),
								6 => __( 'Saturday', 'wp-pcloud-backup' ),
							);
							foreach ( $days as $val => $label ) {
								echo '<option value="' . esc_attr( $val ) . '"' . selected( $weekday, $val, false ) . '>' . esc_html( $label ) . '</option>';
							}
							?>
						</select></label>
					</span>

					<!-- Monthly: day of month -->
					<span id="pcloud-monthday-wrap" style="margin-left:8px;<?php echo $freq !== 'monthly' ? 'display:none;' : ''; ?>">
						<label><?php esc_html_e( 'on day', 'wp-pcloud-backup' ); ?>&nbsp;
						<input type="number" name="pcloud_backup_settings[backup_monthday]"
							value="<?php echo esc_attr( $monthday ); ?>"
							min="1" max="28" class="small-text">
						</label>
					</span>

					<!-- Time (all frequencies) -->
					<span style="margin-left:8px;">
						<?php esc_html_e( 'at', 'wp-pcloud-backup' ); ?>&nbsp;
						<select name="pcloud_backup_settings[backup_hour]">
							<?php for ( $h = 0; $h < 24; $h++ ) : ?>
								<option value="<?php echo esc_attr( $h ); ?>" <?php selected( $hour, $h ); ?>>
									<?php echo esc_html( str_pad( $h, 2, '0', STR_PAD_LEFT ) ); ?>
								</option>
							<?php endfor; ?>
						</select>
						:
						<select name="pcloud_backup_settings[backup_minute]">
							<?php foreach ( array( 0, 15, 30, 45 ) as $m ) : ?>
								<option value="<?php echo esc_attr( $m ); ?>" <?php selected( $minute, $m ); ?>>
									<?php echo esc_html( str_pad( $m, 2, '0', STR_PAD_LEFT ) ); ?>
								</option>
							<?php endforeach; ?>
						</select>
					</span>

					<?php
					// Show next scheduled run
					$next_ts = wp_next_scheduled( 'pcloud_backup_cron_hook' );
					if ( $next_ts ) {
						echo '<p class="description">' . esc_html(
							sprintf(
								/* translators: %s = next scheduled date/time */
								__( 'Next run: %s', 'wp-pcloud-backup' ),
								wp_date( 'Y-m-d H:i', $next_ts )
							)
						) . '</p>';
					}
					?>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="pcloud_retention_days"><?php esc_html_e( 'Retention Days', 'wp-pcloud-backup' ); ?></label></th>
				<td>
					<input type="number" id="pcloud_retention_days"
						name="pcloud_backup_settings[retention_days]"
						value="<?php echo esc_attr( $settings['retention_days'] ?? 30 ); ?>"
						min="1" max="365" class="small-text">
					<p class="description"><?php esc_html_e( 'Backups older than this many days will be deleted from pCloud.', 'wp-pcloud-backup' ); ?></p>
				</td>
			</tr>
		</table>

		<?php submit_button( __( 'Save Settings', 'wp-pcloud-backup' ) ); ?>
	</form>

	<!-- Manual Backup -->
	<hr>
	<h2><?php esc_html_e( 'Manual Backup', 'wp-pcloud-backup' ); ?></h2>
	<p><?php esc_html_e( 'Run a backup immediately, outside the scheduled cycle.', 'wp-pcloud-backup' ); ?></p>

	<button type="button" id="pcloud-manual-backup" class="button button-primary">
		<?php esc_html_e( 'Run Backup Now', 'wp-pcloud-backup' ); ?>
	</button>
	<button type="button" id="pcloud-cancel-backup" class="button" style="margin-left:6px;display:none;">
		<?php esc_html_e( 'Cancel Backup', 'wp-pcloud-backup' ); ?>
	</button>
	<button type="button" id="pcloud-show-debug-log" class="button" style="margin-left:6px;">
		<?php esc_html_e( 'Show Log', 'wp-pcloud-backup' ); ?>
	</button>
	<span id="pcloud-backup-result" style="margin-left:10px;"></span>

	<div id="pcloud-progress-wrap">
		<div id="pcloud-progress-bar-outer">
			<div id="pcloud-progress-bar-inner"></div>
		</div>
		<div id="pcloud-progress-label"></div>
	</div>

	<div id="pcloud-error-box"></div>

	<!-- Debug Log Panel -->
	<div id="pcloud-debug-log-wrap" style="display:none;margin-top:12px;">
		<strong><?php esc_html_e( 'Backup Debug Log', 'wp-pcloud-backup' ); ?></strong>
		<pre id="pcloud-debug-log-content" style="
			background:#1e1e1e;color:#d4d4d4;font-size:12px;line-height:1.6;
			padding:12px 16px;border-radius:4px;max-height:300px;overflow-y:auto;
			margin-top:6px;white-space:pre-wrap;word-break:break-all;
		"><?php esc_html_e( 'Loading…', 'wp-pcloud-backup' ); ?></pre>
		<p style="margin-top:4px;">
			<button type="button" id="pcloud-refresh-log" class="button button-small">
				<?php esc_html_e( 'Refresh', 'wp-pcloud-backup' ); ?>
			</button>
			<button type="button" id="pcloud-clear-stuck" class="button button-small" style="margin-left:6px;color:#a00;border-color:#a00;">
				<?php esc_html_e( 'Force Clear Stuck Backup', 'wp-pcloud-backup' ); ?>
			</button>
		</p>
	</div>

	<!-- Backup Log -->
	<hr>
	<h2 style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
		<?php esc_html_e( 'Backup Log', 'wp-pcloud-backup' ); ?>
		<?php if ( $has_token ) : ?>
		<button type="button" id="pcloud-refresh-remote" class="button" style="font-size:13px;font-weight:normal;">
			<?php esc_html_e( 'Refresh from pCloud', 'wp-pcloud-backup' ); ?>
		</button>
		<span id="pcloud-refresh-status" style="font-size:13px;color:#555;font-weight:normal;"></span>
		<?php endif; ?>
	</h2>

	<?php
	$per_page    = 10;
	$log_all     = $log;
	$total       = count( $log_all );
	$total_pages = max( 1, (int) ceil( $total / $per_page ) );
	$paged       = max( 1, min( $total_pages, (int) ( isset( $_GET['paged'] ) ? $_GET['paged'] : 1 ) ) );
	$offset      = ( $paged - 1 ) * $per_page;
	$log_page    = array_slice( $log_all, $offset, $per_page );
	?>

	<?php if ( empty( $log ) ) : ?>
		<p><?php esc_html_e( 'No backups have been made yet.', 'wp-pcloud-backup' ); ?></p>
	<?php else : ?>
		<table class="widefat striped" id="pcloud-backup-log">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Time', 'wp-pcloud-backup' ); ?></th>
					<th><?php esc_html_e( 'Filename', 'wp-pcloud-backup' ); ?></th>
					<th><?php esc_html_e( 'Size', 'wp-pcloud-backup' ); ?></th>
					<th><?php esc_html_e( 'Status', 'wp-pcloud-backup' ); ?></th>
					<th><?php esc_html_e( 'Duration', 'wp-pcloud-backup' ); ?></th>
					<?php if ( $has_token ) : ?>
					<th><?php esc_html_e( 'Actions', 'wp-pcloud-backup' ); ?></th>
					<?php endif; ?>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $log_page as $entry ) : ?>
				<tr data-fileid="<?php echo esc_attr( $entry['fileid'] ?? '' ); ?>">
					<td><?php echo esc_html( $entry['time'] ?? '&#x2014;' ); ?></td>
					<td><?php echo esc_html( $entry['filename'] ?? '&#x2014;' ); ?></td>
					<td><?php echo esc_html( size_format( $entry['size'] ?? 0 ) ); ?></td>
					<td>
						<?php if ( ! empty( $entry['restored'] ) ) : ?>
							<span style="color:#0073aa;"><?php esc_html_e( 'Restored', 'wp-pcloud-backup' ); ?></span>
						<?php elseif ( ( $entry['status'] ?? '' ) === 'success' ) : ?>
							<span style="color:green;"><?php esc_html_e( 'Success', 'wp-pcloud-backup' ); ?></span>
						<?php else : ?>
							<span style="color:red;"><?php echo esc_html( $entry['status'] ?? 'unknown' ); ?></span>
						<?php endif; ?>
					</td>
					<td><?php echo esc_html( ( $entry['elapsed'] ?? 0 ) . 's' ); ?></td>
					<?php if ( $has_token ) : ?>
					<td style="white-space:nowrap;">
						<?php if ( ! empty( $entry['fileid'] ) ) : ?>
							<span class="pcloud-log-actions-loading" style="color:#888;font-size:12px;"><?php esc_html_e( 'Checking...', 'wp-pcloud-backup' ); ?></span>
							<span class="pcloud-log-actions-btns" style="display:none;">
								<button type="button" class="button pcloud-restore-btn"
									data-fileid="<?php echo esc_attr( $entry['fileid'] ); ?>"
									data-filename="<?php echo esc_attr( $entry['filename'] ?? '' ); ?>">
									<?php esc_html_e( 'Restore', 'wp-pcloud-backup' ); ?>
								</button>
								<button type="button" class="button pcloud-delete-btn"
									style="color:#a00;border-color:#a00;margin-left:4px;"
									data-fileid="<?php echo esc_attr( $entry['fileid'] ); ?>"
									data-filename="<?php echo esc_attr( $entry['filename'] ?? '' ); ?>">
									<?php esc_html_e( 'Delete', 'wp-pcloud-backup' ); ?>
								</button>
							</span>
							<span class="pcloud-log-actions-missing" style="display:none;color:#aaa;font-size:12px;">&#x2014;</span>
						<?php endif; ?>
					</td>
					<?php endif; ?>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php if ( $total_pages > 1 ) :
			$base_url = admin_url( 'admin.php?page=pcloud-backup' );
		?>
		<div class="tablenav bottom" style="margin-top:8px;">
			<div class="tablenav-pages">
				<span class="displaying-num">
					<?php echo esc_html( sprintf( _n( '%s item', '%s items', $total, 'wp-pcloud-backup' ), number_format_i18n( $total ) ) ); ?>
				</span>
				<span class="pagination-links">
					<?php if ( $paged > 1 ) : ?>
						<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $paged - 1, $base_url ) ); ?>">&lsaquo;</a>
					<?php endif; ?>
					<span class="paging-input" style="margin:0 6px;">
						<?php echo esc_html( sprintf( '%1$s / %2$s', $paged, $total_pages ) ); ?>
					</span>
					<?php if ( $paged < $total_pages ) : ?>
						<a class="button" href="<?php echo esc_url( add_query_arg( 'paged', $paged + 1, $base_url ) ); ?>">&rsaquo;</a>
					<?php endif; ?>
				</span>
			</div>
		</div>
		<?php endif; ?>
	<?php endif; ?>

	<!-- pCloud-only backups (files on pCloud not in local log) -->
	<div id="pcloud-orphan-backups-wrap" style="margin-top:16px;"></div>

</div><!-- .wrap -->
