<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$settings  = get_option( 'pcloud_backup_settings', array() );
$log       = get_option( 'pcloud_backup_log', array() );
$has_token = ( get_option( 'pcloud_auth_token', '' ) !== '' && time() < (int) get_option( 'pcloud_token_expires', 0 ) );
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

	<!-- Remote Backups (pCloud) -->
	<hr>
	<h2><?php esc_html_e( 'Remote Backups (pCloud)', 'wp-pcloud-backup' ); ?></h2>
	<p><?php esc_html_e( 'Scan your configured remote folder on pCloud for existing backup files.', 'wp-pcloud-backup' ); ?></p>
	<p>
		<button type="button" id="pcloud-scan-remote" class="button">
			<?php esc_html_e( 'Scan Remote Backups', 'wp-pcloud-backup' ); ?>
		</button>
		<span id="pcloud-scan-status" style="margin-left:8px;color:#555;"></span>
	</p>
	<div id="pcloud-remote-backups-wrap" style="margin-top:8px;"></div>

	<!-- Local Backup Log -->
	<hr>
	<h2><?php esc_html_e( 'Backup Log', 'wp-pcloud-backup' ); ?></h2>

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
				<?php foreach ( $log as $entry ) : ?>
				<tr>
					<td><?php echo esc_html( $entry['time'] ?? '—' ); ?></td>
					<td><?php echo esc_html( $entry['filename'] ?? '—' ); ?></td>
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
						<?php endif; ?>
					</td>
					<?php endif; ?>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	<?php endif; ?>
</div><!-- .wrap -->
