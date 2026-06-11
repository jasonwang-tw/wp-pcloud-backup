/* global pcloudBackup, jQuery */
( function ( $ ) {
	'use strict';

	var ajaxUrl = pcloudBackup.ajax_url;
	var nonce   = pcloudBackup.nonce;
	var i18n    = pcloudBackup.i18n;

	// ----------------------------------------------------------------
	// Helpers
	// ----------------------------------------------------------------
	function showNotice( type, message ) {
		var cls = type === 'error' ? 'notice-error' : 'notice-success';
		$( '#pcloud-notices' ).html(
			'<div class="notice ' + cls + ' is-dismissible"><p>' + message + '</p></div>'
		);
	}

	function showError( message ) {
		$( '#pcloud-error-box' ).text( message ).show();
	}

	function clearError() {
		$( '#pcloud-error-box' ).hide().text( '' );
	}

	// Progress bar helpers
	var progressTimer  = null;
	var progressValue  = 0;
	var progressTarget = 0;

	function startProgress() {
		progressValue  = 0;
		progressTarget = 85; // animate to 85%; remaining 15% fills on completion
		$( '#pcloud-progress-wrap' ).show();
		$( '#pcloud-progress-bar-inner' ).css( 'width', '0%' );
		$( '#pcloud-progress-label' ).text( i18n.progress_label );
		clearInterval( progressTimer );

		// Ease toward target over ~120 seconds (estimated backup time)
		progressTimer = setInterval( function () {
			if ( progressValue < progressTarget ) {
				// slow-down as we approach target
				var step = ( progressTarget - progressValue ) * 0.015;
				step = Math.max( step, 0.2 );
				progressValue = Math.min( progressValue + step, progressTarget );
				$( '#pcloud-progress-bar-inner' ).css( 'width', progressValue.toFixed( 1 ) + '%' );
			}
		}, 800 );
	}

	function finishProgress( success ) {
		clearInterval( progressTimer );
		$( '#pcloud-progress-bar-inner' ).css( 'width', success ? '100%' : progressValue.toFixed( 1 ) + '%' );
		if ( success ) {
			$( '#pcloud-progress-bar-inner' ).css( 'background', 'linear-gradient(90deg,#28a745,#48c75e)' );
			$( '#pcloud-progress-label' ).text( i18n.progress_done );
		} else {
			$( '#pcloud-progress-bar-inner' ).css( 'background', '#dc3545' );
			$( '#pcloud-progress-label' ).text( i18n.progress_error );
		}
	}

	function resetProgress() {
		clearInterval( progressTimer );
		$( '#pcloud-progress-wrap' ).hide();
		$( '#pcloud-progress-bar-inner' ).css( { width: '0%', background: '' } );
		$( '#pcloud-progress-label' ).text( '' );
	}

	// ----------------------------------------------------------------
	// Frequency selector: show/hide weekday / monthday fields
	// ----------------------------------------------------------------
	function updateScheduleFields() {
		var freq = $( '#pcloud_frequency' ).val();
		$( '#pcloud-weekday-wrap' ).toggle( freq === 'weekly' );
		$( '#pcloud-monthday-wrap' ).toggle( freq === 'monthly' );
	}

	$( '#pcloud_frequency' ).on( 'change', updateScheduleFields );
	updateScheduleFields(); // init on load

	// ----------------------------------------------------------------
	// Sync with pCloud — update Backup Log actions + show orphan files
	// ----------------------------------------------------------------
	function syncWithPCloud( isRefresh ) {
		var $rows       = $( '#pcloud-backup-log tbody tr[data-fileid]' );
		var $refreshBtn = $( '#pcloud-refresh-remote' );
		var $status     = $( '#pcloud-refresh-status' );
		var $orphanWrap = $( '#pcloud-orphan-backups-wrap' );

		if ( isRefresh ) {
			$refreshBtn.prop( 'disabled', true ).text( i18n.scanning );
			$status.css( 'color', '#555' ).text( '' );
			// Reset log rows to "Checking..." state
			$rows.each( function () {
				$( this ).find( '.pcloud-log-actions-loading' ).show();
				$( this ).find( '.pcloud-log-actions-btns' ).hide();
				$( this ).find( '.pcloud-log-actions-missing' ).hide();
			} );
			$orphanWrap.empty();
		}

		$.get( ajaxUrl, {
			action: 'pcloud_scan_remote_backups',
			nonce:  nonce
		} ).done( function ( response ) {
			var remoteById = {};
			if ( response.success && response.data && response.data.backups ) {
				response.data.backups.forEach( function ( b ) {
					if ( b.fileid ) { remoteById[ parseInt( b.fileid, 10 ) ] = b; }
				} );
			}

			// Update Backup Log action buttons
			var logFileIds = {};
			$rows.each( function () {
				var $row = $( this );
				var fid  = parseInt( $row.data( 'fileid' ), 10 );
				if ( fid ) { logFileIds[ fid ] = true; }
				$row.find( '.pcloud-log-actions-loading' ).hide();
				if ( remoteById[ fid ] ) {
					$row.find( '.pcloud-log-actions-btns' ).show();
				} else {
					$row.find( '.pcloud-log-actions-missing' ).show();
				}
			} );

			// Show pCloud-only files (on pCloud but not in local log)
			var orphans = [];
			Object.keys( remoteById ).forEach( function ( fid ) {
				if ( ! logFileIds[ parseInt( fid, 10 ) ] ) {
					orphans.push( remoteById[ fid ] );
				}
			} );

			if ( orphans.length ) {
				var $section = $( '<div></div>' );
				$section.append(
					$( '<p style="font-weight:600;color:#555;margin-bottom:6px;"></p>' )
						.text( i18n.orphan_title )
				);
				var $table = $( '<table class="widefat striped"></table>' );
				var $thead = $( '<thead><tr></tr></thead>' );
				$thead.find( 'tr' )
					.append( $( '<th></th>' ).text( i18n.col_modified ) )
					.append( $( '<th></th>' ).text( i18n.col_filename ) )
					.append( $( '<th></th>' ).text( i18n.col_size ) )
					.append( $( '<th></th>' ).text( i18n.col_actions ) );
				var $tbody = $( '<tbody></tbody>' );
				orphans.forEach( function ( b ) {
					var $restore = $( '<button type="button" class="button pcloud-restore-btn"></button>' )
						.text( i18n.btn_restore )
						.attr( 'data-fileid', b.fileid )
						.attr( 'data-filename', b.filename );
					var $del = $( '<button type="button" class="button pcloud-delete-btn"></button>' )
						.text( i18n.btn_delete )
						.css( { color: '#a00', 'border-color': '#a00', 'margin-left': '4px' } )
						.attr( 'data-fileid', b.fileid )
						.attr( 'data-filename', b.filename );
					$( '<tr></tr>' )
						.append( $( '<td></td>' ).text( b.modified ) )
						.append( $( '<td></td>' ).text( b.filename ) )
						.append( $( '<td></td>' ).text( b.size ) )
						.append( $( '<td style="white-space:nowrap;"></td>' ).append( $restore ).append( $del ) )
						.appendTo( $tbody );
				} );
				$table.append( $thead ).append( $tbody );
				$section.append( $table );
				$orphanWrap.html( $section );
			}

			if ( isRefresh ) {
				$status.css( 'color', 'green' ).text(
					'\u2713 ' + Object.keys( remoteById ).length + ' ' + i18n.remote_backups_found
				);
			}
		} ).fail( function () {
			$rows.each( function () {
				$( this ).find( '.pcloud-log-actions-loading' ).hide();
				$( this ).find( '.pcloud-log-actions-missing' ).show();
			} );
			if ( isRefresh ) {
				$status.css( 'color', 'red' ).text( i18n.error );
			}
		} ).always( function () {
			if ( isRefresh ) {
				$refreshBtn.prop( 'disabled', false ).text( i18n.btn_refresh_remote );
			}
		} );
	}

	$( '#pcloud-refresh-remote' ).on( 'click', function () { syncWithPCloud( true ); } );

	// ----------------------------------------------------------------
	// Test Connection
	// ----------------------------------------------------------------
	$( '#pcloud-test-connection' ).on( 'click', function () {
		var $btn = $( this );
		var $res = $( '#pcloud-test-result' );
		$btn.prop( 'disabled', true ).text( i18n.testing );
		$res.text( '' );

		$.post( ajaxUrl, {
			action: 'pcloud_test_connection',
			nonce:  nonce
		} ).done( function ( response ) {
			if ( response.success ) {
				$res.css( 'color', 'green' ).text( '\u2713 ' + response.data.message );
				syncWithPCloud( false ); // auto-sync log after successful connection
			} else {
				$res.css( 'color', 'red' ).text( '\u2717 ' + response.data.message );
			}
		} ).fail( function () {
			$res.css( 'color', 'red' ).text( i18n.error );
		} ).always( function () {
			$btn.prop( 'disabled', false ).text( i18n.btn_test );
		} );
	} );

	// ----------------------------------------------------------------
	// Validate Access Token
	// ----------------------------------------------------------------
	$( '#pcloud-validate-token' ).on( 'click', function () {
		var $btn  = $( this );
		var $res  = $( '#pcloud-token-result' );
		var token = $( '#pcloud_direct_token' ).val();
		var orig  = $btn.text();

		$btn.prop( 'disabled', true ).text( i18n.testing );
		$res.text( '' );

		$.post( ajaxUrl, {
			action: 'pcloud_validate_token',
			nonce:  nonce,
			token:  token
		} ).done( function ( response ) {
			if ( response.success ) {
				var msg = '✓ ' + response.data.message;
				if ( response.data.usage ) {
					msg += ' (' + response.data.usage + ')';
				}
				$res.css( 'color', 'green' ).text( msg );
			} else {
				$res.css( 'color', 'red' ).text( '✗ ' + response.data.message );
			}
		} ).fail( function () {
			$res.css( 'color', 'red' ).text( i18n.error );
		} ).always( function () {
			$btn.prop( 'disabled', false ).text( orig );
		} );
	} );

	// ----------------------------------------------------------------
	// Manual Backup — fire-and-forget + polling
	// ----------------------------------------------------------------
	var backupPollTimer = null;

	function pollBackupStatus( startedAt, $btn ) {
		var pollTime = new Date().toLocaleTimeString();

		$.get( ajaxUrl, {
			action:     'pcloud_backup_status',
			nonce:      nonce,
			started_at: startedAt
		} ).done( function ( response ) {
			if ( ! response.success ) {
				console.error( '[pCloud Backup]', pollTime, 'Poll error:', response );
				clearInterval( backupPollTimer );
				finishProgress( false );
				showError( response.data.message );
				$btn.prop( 'disabled', false ).text( i18n.btn_backup );
				return;
			}

			var data = response.data;
			console.log( '[pCloud Backup]', pollTime, 'status=' + data.status,
				data.step    ? '| step: '    + data.step    : '',
				data.elapsed ? '| elapsed: ' + data.elapsed + 's' : ''
			);

			if ( data.status === 'running' && data.step ) {
				$( '#pcloud-progress-label' ).text( data.step );
			}

			if ( data.status === 'done' ) {
				clearInterval( backupPollTimer );

				$( '#pcloud-cancel-backup' ).hide();
				if ( data.result === 'success' ) {
					console.log( '[pCloud Backup] Done —', data.filename, data.size, data.elapsed + 's' );
					finishProgress( true );
					clearError();
					$( '#pcloud-backup-result' )
						.css( 'color', 'green' )
						.text( '\u2713 ' + data.message + ' — ' + data.filename + ' (' + data.size + ', ' + data.elapsed + 's)' );
					setTimeout( function () { window.location.reload(); }, 2500 );
				} else {
					console.error( '[pCloud Backup] Failed:', data.message );
					finishProgress( false );
					showError( data.message );
					$btn.prop( 'disabled', false ).text( i18n.btn_backup );
				}
			}
			// status === 'running' → keep polling
		} ).fail( function ( xhr, status, err ) {
			console.warn( '[pCloud Backup]', pollTime, 'Poll network error:', status, err );
			// network hiccup — keep polling
		} );
	}

	$( '#pcloud-manual-backup' ).on( 'click', function () {
		var $btn = $( this );
		var $res = $( '#pcloud-backup-result' );

		$btn.prop( 'disabled', true ).text( i18n.backing_up );
		$res.css( 'color', '' ).text( '' );
		clearError();
		resetProgress();

		$.post( ajaxUrl, {
			action: 'pcloud_manual_backup',
			nonce:  nonce
		} ).done( function ( response ) {
			if ( ! response.success ) {
				showError( response.data.message );
				$btn.prop( 'disabled', false ).text( i18n.btn_backup );
				return;
			}

			var startedAt = response.data.started_at;

			startProgress();
			$res.css( 'color', '#555' ).text( i18n.backing_up );
			$( '#pcloud-cancel-backup' ).show();

			// Poll every 8 seconds, first check after 15s
			setTimeout( function () {
				pollBackupStatus( startedAt, $btn );
				backupPollTimer = setInterval( function () {
					pollBackupStatus( startedAt, $btn );
				}, 8000 );
			}, 15000 );

		} ).fail( function ( xhr ) {
			var msg = i18n.error;
			try {
				var json = JSON.parse( xhr.responseText );
				if ( json && json.data && json.data.message ) { msg = json.data.message; }
			} catch ( e ) {}
			showError( msg );
			$btn.prop( 'disabled', false ).text( i18n.btn_backup );
		} );
	} );

	// ----------------------------------------------------------------
	// Debug Log panel
	// ----------------------------------------------------------------
	function loadDebugLog() {
		$( '#pcloud-debug-log-content' ).text( 'Loading…' );
		$.get( ajaxUrl, {
			action: 'pcloud_get_debug_log',
			nonce:  nonce
		} ).done( function ( response ) {
			if ( response.success ) {
				var txt = response.data.log || '(no log entries yet)';
				$( '#pcloud-debug-log-content' ).text( txt );
				// Auto-scroll to bottom
				var el = document.getElementById( 'pcloud-debug-log-content' );
				el.scrollTop = el.scrollHeight;
			} else {
				$( '#pcloud-debug-log-content' ).text( 'Error: ' + response.data.message );
			}
		} ).fail( function () {
			$( '#pcloud-debug-log-content' ).text( 'Network error.' );
		} );
	}

	$( '#pcloud-show-debug-log' ).on( 'click', function () {
		var $wrap = $( '#pcloud-debug-log-wrap' );
		if ( $wrap.is( ':visible' ) ) {
			$wrap.hide();
			$( this ).text( i18n.btn_show_log );
		} else {
			$wrap.show();
			$( this ).text( i18n.btn_hide_log );
			loadDebugLog();
		}
	} );

	$( '#pcloud-refresh-log' ).on( 'click', loadDebugLog );

	// Force Clear Stuck Backup
	$( '#pcloud-clear-stuck' ).on( 'click', function () {
		if ( ! window.confirm( i18n.confirm_cancel ) ) { return; }
		var $btn = $( this );
		$btn.prop( 'disabled', true );
		$.post( ajaxUrl, {
			action: 'pcloud_cancel_backup',
			nonce:  nonce
		} ).done( function ( response ) {
			if ( response.success ) {
				loadDebugLog();
				clearInterval( backupPollTimer );
				resetProgress();
				clearError();
				$( '#pcloud-manual-backup' ).prop( 'disabled', false ).text( i18n.btn_backup );
				$( '#pcloud-cancel-backup' ).hide();
				$( '#pcloud-backup-result' ).css( 'color', '#555' ).text( response.data.message );
			}
		} ).always( function () {
			$btn.prop( 'disabled', false );
		} );
	} );

	// Cancel Backup button (shown during active backup)
	$( '#pcloud-cancel-backup' ).on( 'click', function () {
		if ( ! window.confirm( i18n.confirm_cancel ) ) { return; }
		$.post( ajaxUrl, {
			action: 'pcloud_cancel_backup',
			nonce:  nonce
		} ).done( function ( response ) {
			if ( response.success ) {
				clearInterval( backupPollTimer );
				resetProgress();
				clearError();
				$( '#pcloud-manual-backup' ).prop( 'disabled', false ).text( i18n.btn_backup );
				$( '#pcloud-cancel-backup' ).hide();
				$( '#pcloud-backup-result' ).css( 'color', '#555' ).text( response.data.message );
				if ( $( '#pcloud-debug-log-wrap' ).is( ':visible' ) ) { loadDebugLog(); }
			}
		} );
	} );

	// ----------------------------------------------------------------
	// Delete remote backup
	// ----------------------------------------------------------------
	$( document ).on( 'click', '.pcloud-delete-btn', function () {
		var $btn     = $( this );
		var $row     = $btn.closest( 'tr' );
		var fileid   = $btn.data( 'fileid' );
		var filename = $btn.data( 'filename' );

		if ( ! window.confirm( i18n.confirm_delete + '\n\n' + filename ) ) {
			return;
		}

		$btn.prop( 'disabled', true ).text( i18n.deleting );

		$.post( ajaxUrl, {
			action:   'pcloud_delete_backup',
			nonce:    nonce,
			fileid:   fileid,
			filename: filename
		} ).done( function ( response ) {
			if ( response.success ) {
				$row.fadeOut( 300, function () { $( this ).remove(); } );
			} else {
				showNotice( 'error', response.data.message );
				$btn.prop( 'disabled', false ).text( i18n.btn_delete );
			}
		} ).fail( function () {
			showNotice( 'error', i18n.error );
			$btn.prop( 'disabled', false ).text( i18n.btn_delete );
		} );
	} );

	// ----------------------------------------------------------------
	// Restore — fire-and-forget + polling
	// ----------------------------------------------------------------
	var restoreProgressTimer = null;
	var restoreProgressValue = 0;
	var restorePollTimer     = null;

	function startRestoreProgress() {
		restoreProgressValue = 0;
		$( '#pcloud-restore-progress-wrap' ).show();
		$( '#pcloud-restore-progress-bar-inner' ).css( { width: '0%', background: '' } );
		$( '#pcloud-restore-progress-label' ).text( i18n.restore_progress_label );
		clearInterval( restoreProgressTimer );

		restoreProgressTimer = setInterval( function () {
			if ( restoreProgressValue < 85 ) {
				var step = ( 85 - restoreProgressValue ) * 0.015;
				step = Math.max( step, 0.2 );
				restoreProgressValue = Math.min( restoreProgressValue + step, 85 );
				$( '#pcloud-restore-progress-bar-inner' ).css( 'width', restoreProgressValue.toFixed( 1 ) + '%' );
			}
		}, 800 );
	}

	function finishRestoreProgress( success ) {
		clearInterval( restoreProgressTimer );
		$( '#pcloud-restore-progress-bar-inner' ).css( 'width', success ? '100%' : restoreProgressValue.toFixed( 1 ) + '%' );
		if ( success ) {
			$( '#pcloud-restore-progress-bar-inner' ).css( 'background', 'linear-gradient(90deg,#28a745,#48c75e)' );
			$( '#pcloud-restore-progress-label' ).text( i18n.restore_progress_done );
		} else {
			$( '#pcloud-restore-progress-bar-inner' ).css( 'background', '#dc3545' );
			$( '#pcloud-restore-progress-label' ).text( i18n.restore_progress_error );
		}
	}

	function resetRestoreProgress() {
		clearInterval( restoreProgressTimer );
		$( '#pcloud-restore-progress-wrap' ).hide();
		$( '#pcloud-restore-progress-bar-inner' ).css( { width: '0%', background: '' } );
		$( '#pcloud-restore-progress-label' ).text( '' );
	}

	function pollRestoreStatus( startedAt, $btn ) {
		$.get( ajaxUrl, {
			action:     'pcloud_restore_status',
			nonce:      nonce,
			started_at: startedAt
		} ).done( function ( response ) {
			if ( ! response.success ) {
				clearInterval( restorePollTimer );
				finishRestoreProgress( false );
				showNotice( 'error', response.data.message );
				$btn.prop( 'disabled', false ).text( i18n.btn_restore );
				return;
			}

			var data = response.data;

			if ( data.status === 'running' && data.step ) {
				$( '#pcloud-restore-progress-label' ).text( data.step );
			}

			if ( data.status === 'done' ) {
				clearInterval( restorePollTimer );
				if ( data.result === 'success' ) {
					finishRestoreProgress( true );
					showNotice( 'success', data.message );
					setTimeout( function () { window.location.reload(); }, 2500 );
				} else {
					finishRestoreProgress( false );
					showNotice( 'error', data.message );
					$btn.prop( 'disabled', false ).text( i18n.btn_restore );
				}
			}
		} ).fail( function () {
			// network hiccup — keep polling
		} );
	}

	$( document ).on( 'click', '.pcloud-restore-btn', function () {
		var $btn     = $( this );
		var fileid   = $btn.data( 'fileid' );
		var filename = $btn.data( 'filename' );

		if ( ! window.confirm( i18n.confirm_restore ) ) {
			return;
		}

		$btn.prop( 'disabled', true ).text( i18n.restoring );
		resetRestoreProgress();

		$.post( ajaxUrl, {
			action:   'pcloud_restore_backup',
			nonce:    nonce,
			fileid:   fileid,
			filename: filename
		} ).done( function ( response ) {
			if ( ! response.success ) {
				showNotice( 'error', response.data.message );
				$btn.prop( 'disabled', false ).text( i18n.btn_restore );
				return;
			}

			var startedAt = response.data.started_at;
			startRestoreProgress();

			// Scroll to top so progress bar is visible
			$( 'html, body' ).animate( { scrollTop: 0 }, 300 );

			// Poll every 5 seconds, first check after 5s
			setTimeout( function () {
				pollRestoreStatus( startedAt, $btn );
				restorePollTimer = setInterval( function () {
					pollRestoreStatus( startedAt, $btn );
				}, 5000 );
			}, 5000 );

		} ).fail( function () {
			showNotice( 'error', i18n.error );
			$btn.prop( 'disabled', false ).text( i18n.btn_restore );
		} );
	} );

	// Auto-sync on page load
	syncWithPCloud( false );

} )( jQuery );
