<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PCloud_Backup_Engine {

	private $api;
	private $temp_dir;

	public function __construct() {
		$this->api      = new PCloud_API();
		$this->temp_dir = WP_CONTENT_DIR . '/uploads/pcloud-backup-temp/';
	}

	/**
	 * Execute a full backup cycle.
	 *
	 * @return array|WP_Error  Log entry on success.
	 */
	public function run() {
		$start                         = microtime( true );
		$GLOBALS['pcloud_backup_start'] = $start;
		$settings = get_option( 'pcloud_backup_settings', array() );

		// 1. Prepare temp directory + clean up stale leftover files (> 24 hours old)
		$this->set_step( 'Preparing temp directory…' );
		if ( ! wp_mkdir_p( $this->temp_dir ) ) {
			return $this->fail( 'mkdir_failed', __( 'Cannot create temp directory.', 'wp-pcloud-backup' ) );
		}
		$this->purge_stale_temp();

		// Reset stuck running flag if it's been set for more than 30 minutes
		$running_since = (int) get_option( 'pcloud_backup_running', 0 );
		if ( $running_since && ( time() - $running_since ) > 1800 ) {
			delete_option( 'pcloud_backup_running' );
		}

		// 2. Build zip filename
		$date     = wp_date( 'Y-m-d-Hi' );
		$filename = "backup-{$date}.zip";
		$zip_path = $this->temp_dir . $filename;

		// 3. Create zip archive
		$this->set_step( 'Creating ZIP archive of files…' );
		$zip = new ZipArchive();
		if ( $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) !== true ) {
			return $this->fail( 'zip_open_failed', __( 'Cannot create ZIP archive.', 'wp-pcloud-backup' ) );
		}

		$backup_path = isset( $settings['backup_path'] ) ? trim( $settings['backup_path'], '/' ) : 'wp-content';
		$local_root  = trailingslashit( ABSPATH ) . $backup_path;

		if ( is_dir( $local_root ) ) {
			$this->add_dir_to_zip( $zip, $local_root, $backup_path );
		}

		// 4. Add root-level config and SEO files
		$this->set_step( 'Adding root config and SEO files...' );
		$this->add_root_files_to_zip( $zip );

		// 5. Database backup
		$include_db = isset( $settings['include_db'] ) ? (bool) $settings['include_db'] : true;
		$sql_file   = $this->temp_dir . 'database.sql';

		if ( $include_db ) {
			$this->set_step( 'Dumping database…' );
			$db_result = $this->dump_database( $sql_file );
			if ( is_wp_error( $db_result ) ) {
				$zip->close();
				$this->cleanup( $zip_path, $sql_file );
				return $this->fail( $db_result->get_error_code(), $db_result->get_error_message() );
			}
			$this->set_step( 'Adding database.sql to ZIP…' );
			$zip->addFile( $sql_file, 'database.sql' );
		}

		$this->set_step( 'Finalising ZIP…' );
		$zip->close();

		if ( $include_db && file_exists( $sql_file ) ) {
			unlink( $sql_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}

		$zip_size = filesize( $zip_path );
		$this->set_step( sprintf( 'ZIP ready (%s). Authenticating with pCloud…', size_format( $zip_size ) ) );

		// 7. Authenticate
		$token = $this->api->ensure_auth();
		if ( is_wp_error( $token ) ) {
			$this->cleanup( $zip_path );
			return $this->fail( $token->get_error_code(), $token->get_error_message() );
		}

		// 8. Ensure remote folder exists
		$this->set_step( 'Checking remote folder…' );
		$remote_folder = isset( $settings['remote_folder'] ) ? $settings['remote_folder'] : '/WordPress-Backups';
		$folderid      = $this->api->create_folder_by_path( $remote_folder );
		if ( is_wp_error( $folderid ) ) {
			$this->cleanup( $zip_path );
			return $this->fail( $folderid->get_error_code(), $folderid->get_error_message() );
		}

		// 9. Upload
		$this->set_step( sprintf( 'Uploading %s to pCloud…', $filename ) );
		$meta = $this->api->upload_file( $zip_path, $folderid, $filename );
		if ( is_wp_error( $meta ) ) {
			$this->cleanup( $zip_path );
			return $this->fail( $meta->get_error_code(), $meta->get_error_message() );
		}

		// 10. Delete temp file
		$this->set_step( 'Cleaning up temp files…' );
		$this->cleanup( $zip_path );

		// 11. Apply retention policy
		$this->set_step( 'Applying retention policy…' );
		$retention_days = isset( $settings['retention_days'] ) ? (int) $settings['retention_days'] : 30;
		$this->apply_retention( $folderid, $retention_days );

		// 12. Write log
		$elapsed  = round( microtime( true ) - $start, 2 );
		$log_entry = array(
			'time'     => wp_date( 'Y-m-d H:i:s' ),
			'filename' => $filename,
			'size'     => $zip_size,
			'status'   => 'success',
			'elapsed'  => $elapsed,
			'fileid'   => isset( $meta['fileid'] ) ? $meta['fileid'] : 0,
			'restored' => false,
		);

		$this->write_log( $log_entry );
		$this->clear_step();

		return $log_entry;
	}

	// ------------------------------------------------------------------
	// Private helpers
	// ------------------------------------------------------------------


	/**
	 * Add root-level config and SEO files to the ZIP under the "root/" prefix.
	 * Includes: wp-config.php, .htaccess, robots.txt, ads.txt, sitemap*.xml, security.txt
	 */
	private function add_root_files_to_zip( ZipArchive $zip ) {
		$wp_root = trailingslashit( ABSPATH );

		// Specific files to always include if they exist
		$root_files = array(
			'wp-config.php',
			'.htaccess',
			'robots.txt',
			'ads.txt',
			'security.txt',
		);

		foreach ( $root_files as $file ) {
			$full_path = $wp_root . $file;
			if ( file_exists( $full_path ) && is_file( $full_path ) && filesize( $full_path ) > 0 ) {
				$zip->addFile( $full_path, 'root/' . $file );
			}
		}

		// Glob-based: sitemap*.xml, sitemap*.xsl at root
		$glob_patterns = array( 'sitemap*.xml', 'sitemap*.xsl' );
		foreach ( $glob_patterns as $pattern ) {
			foreach ( glob( $wp_root . $pattern ) as $file_path ) {
				if ( is_file( $file_path ) && filesize( $file_path ) > 0 ) {
					$zip->addFile( $file_path, 'root/' . basename( $file_path ) );
				}
			}
		}

		// .well-known/ directory (security.txt, apple-app-site-association, etc.)
		$well_known = $wp_root . '.well-known';
		if ( is_dir( $well_known ) ) {
			$iterator = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $well_known, RecursiveDirectoryIterator::SKIP_DOTS )
			);
			foreach ( $iterator as $file ) {
				if ( $file->isFile() && $file->getSize() > 0 ) {
					$relative = '.well-known/' . $iterator->getSubPathName();
					$zip->addFile( $file->getRealPath(), 'root/' . $relative );
				}
			}
		}
	}

	private function add_dir_to_zip( ZipArchive $zip, $dir, $base ) {
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);

		foreach ( $iterator as $file ) {
			$file_path   = $file->getRealPath();
			$relative    = $base . '/' . $iterator->getSubPathName();

			// Skip the temp dir itself to avoid recursive inclusion
			if ( strpos( $file_path, $this->temp_dir ) === 0 ) {
				continue;
			}

			if ( $file->isDir() ) {
				$zip->addEmptyDir( $relative );
			} else {
				$zip->addFile( $file_path, $relative );
			}
		}
	}

	private function dump_database( $output_file ) {
		$host = DB_HOST;
		$name = DB_NAME;
		$user = DB_USER;
		$pass = DB_PASSWORD;

		// Use exec() only if it is actually callable (some hosts define but disable it).
		if ( $this->exec_available() ) {
			$pass_arg = escapeshellarg( $pass );

			// Add shell-level timeout on Linux/macOS to prevent mysqldump blocking indefinitely.
			$timeout_prefix = '';
			if ( DIRECTORY_SEPARATOR === '/' ) {
				$t_out = array();
				$t_ret = 0;
				exec( 'command -v timeout 2>/dev/null', $t_out, $t_ret ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
				if ( $t_ret === 0 && ! empty( $t_out[0] ) ) {
					$timeout_prefix = 'timeout 300 ';
				}
			}

			// --connect-timeout=30 prevents hanging when the DB host is unreachable.
			// Redirect stderr to /dev/null so deprecation warnings don't pollute the SQL file.
			$cmd = $timeout_prefix
				. "mysqldump --host=" . escapeshellarg( $host )
				. " --user=" . escapeshellarg( $user )
				. " --password={$pass_arg}"
				. " --connect-timeout=30"
				. " --single-transaction --quick"
				. " " . escapeshellarg( $name )
				. " > " . escapeshellarg( $output_file )
				. " 2>/dev/null";

			$output     = array();
			$return_var = 0;
			exec( $cmd, $output, $return_var ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions

			// Accept mysqldump result only if it exited cleanly AND produced a non-trivial file.
			if ( $return_var === 0 && file_exists( $output_file ) && filesize( $output_file ) > 100 ) {
				return true;
			}

			// mysqldump failed (timed out, not found, or empty output) — fall through to PHP dump.
			error_log( '[pCloud Backup] mysqldump unavailable or failed (exit=' . $return_var . '), switching to PHP dump' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}

		// PHP-based dump via wpdb (chunked to avoid memory exhaustion).
		$this->set_step( 'Dumping database via PHP…' );
		return $this->php_dump_database( $output_file );
	}

	/**
	 * Check whether exec() is truly callable.
	 * `function_exists('exec')` returns true even when exec is in disable_functions.
	 */
	private function exec_available() {
		if ( ! function_exists( 'exec' ) ) {
			return false;
		}
		$disabled = array_map( 'trim', explode( ',', ini_get( 'disable_functions' ) ) );
		return ! in_array( 'exec', $disabled, true );
	}

	private function php_dump_database( $output_file ) {
		global $wpdb;

		$handle = fopen( $output_file, 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( ! $handle ) {
			return new WP_Error( 'sql_open_failed', __( 'Cannot write SQL file.', 'wp-pcloud-backup' ) );
		}

		$tables = $wpdb->get_col( 'SHOW TABLES' );

		foreach ( $tables as $table ) {
			// CREATE TABLE statement
			$create = $wpdb->get_row( "SHOW CREATE TABLE `{$table}`", ARRAY_N ); // phpcs:ignore WordPress.DB
			fwrite( $handle, "\n\nDROP TABLE IF EXISTS `{$table}`;\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			fwrite( $handle, $create[1] . ";\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions

			// Rows — fetch in chunks of 500 to avoid memory exhaustion
			$chunk_size = 500;
			$offset     = 0;

			do {
				$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
					$wpdb->prepare( "SELECT * FROM `{$table}` LIMIT %d OFFSET %d", $chunk_size, $offset ),
					ARRAY_A
				);

				foreach ( $rows as $row ) {
					$values = array_map(
						function ( $val ) {
							return is_null( $val ) ? 'NULL' : "'" . addslashes( $val ) . "'";
						},
						array_values( $row )
					);
					fwrite( $handle, "INSERT INTO `{$table}` VALUES (" . implode( ',', $values ) . ");\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				}

				$offset += $chunk_size;
			} while ( count( $rows ) === $chunk_size );
		}

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		return true;
	}

	private function apply_retention( $folderid, $retention_days ) {
		$items = $this->api->list_folder( $folderid );
		if ( is_wp_error( $items ) || empty( $items ) ) {
			return;
		}

		$cutoff = time() - ( $retention_days * DAY_IN_SECONDS );

		foreach ( $items as $item ) {
			if ( ! empty( $item['isfolder'] ) ) {
				continue;
			}

			// pCloud returns 'modified' as RFC 2822 string — parse with strtotime().
			$modified_raw = isset( $item['modified'] ) ? $item['modified'] : '';
			$modified     = $modified_raw ? (int) strtotime( $modified_raw ) : 0;
			if ( $modified && $modified < $cutoff ) {
				$this->api->delete_file( $item['fileid'] );
			}
		}
	}

	// ------------------------------------------------------------------
	// Step logger — stores current step in wp_options for status polling
	// ------------------------------------------------------------------

	private function set_step( $message ) {
		$entry = array(
			'step'    => $message,
			'elapsed' => round( microtime( true ) - ( $GLOBALS['pcloud_backup_start'] ?? microtime( true ) ), 1 ),
			'ts'      => time(),
		);
		update_option( 'pcloud_backup_step', $entry );
		error_log( '[pCloud Backup] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	}

	private function clear_step() {
		delete_option( 'pcloud_backup_step' );
	}

	private function fail( $code, $message ) {
		error_log( '[pCloud Backup] FAILED (' . $code . '): ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		$this->clear_step();
		return new WP_Error( $code, $message );
	}

	private function cleanup( ...$files ) {
		foreach ( $files as $file ) {
			if ( $file && file_exists( $file ) ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
	}

	/**
	 * Remove files in the temp directory that are older than 24 hours.
	 * Handles leftover zips/sql files from crashed or interrupted backups.
	 */
	private function purge_stale_temp() {
		if ( ! is_dir( $this->temp_dir ) ) {
			return;
		}

		$cutoff = time() - DAY_IN_SECONDS;

		foreach ( glob( $this->temp_dir . '*' ) as $file ) {
			if ( is_file( $file ) && filemtime( $file ) < $cutoff ) {
				unlink( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}
	}

	private function write_log( array $entry ) {
		$log = get_option( 'pcloud_backup_log', array() );
		array_unshift( $log, $entry );
		$log = array_slice( $log, 0, 50 );
		update_option( 'pcloud_backup_log', $log );
	}
}
