<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PCloud_Restore_Engine {

	private $api;
	private $temp_dir;

	public function __construct() {
		$this->api      = new PCloud_API();
		$this->temp_dir = WP_CONTENT_DIR . '/uploads/pcloud-restore-temp/';
	}

	/**
	 * Download a backup from pCloud and restore it.
	 *
	 * @param int    $fileid    pCloud file id.
	 * @param string $filename  Original filename (for logging).
	 * @return true|WP_Error
	 */
	public function run( $fileid, $filename, $options = array() ) {
		$start                          = microtime( true );
		$GLOBALS['pcloud_restore_start'] = $start;

		// 1. Ensure valid token
		$this->set_step( 'Authenticating with pCloud…' );
		$token = $this->api->ensure_auth();
		if ( is_wp_error( $token ) ) {
			return $this->fail( $token->get_error_code(), $token->get_error_message() );
		}

		// 2. Get download link
		$this->set_step( 'Getting download link…' );
		$download_url = $this->api->get_file_link( (int) $fileid );
		if ( is_wp_error( $download_url ) ) {
			return $this->fail( $download_url->get_error_code(), $download_url->get_error_message() );
		}

		// 3. Prepare temp dir
		if ( ! wp_mkdir_p( $this->temp_dir ) ) {
			return $this->fail( 'mkdir_failed', __( 'Cannot create restore temp directory.', 'wp-pcloud-backup' ) );
		}

		$zip_path = $this->temp_dir . sanitize_file_name( $filename );

		// 4. Download zip
		$this->set_step( sprintf( 'Downloading %s… (this may take several minutes)', $filename ) );
		$dl = wp_remote_get(
			$download_url,
			array(
				'timeout'  => 600,
				'stream'   => true,
				'filename' => $zip_path,
			)
		);

		if ( is_wp_error( $dl ) ) {
			return $this->fail( $dl->get_error_code(), $dl->get_error_message() );
		}

		$http_code = wp_remote_retrieve_response_code( $dl );
		if ( $http_code !== 200 ) {
			$this->cleanup_dir( $this->temp_dir );
			return $this->fail( 'download_failed', sprintf( __( 'Download returned HTTP %d.', 'wp-pcloud-backup' ), $http_code ) );
		}

		// 5. Extract
		$this->set_step( 'Extracting files…' );
		$zip = new ZipArchive();
		if ( $zip->open( $zip_path ) !== true ) {
			$this->cleanup_dir( $this->temp_dir );
			return $this->fail( 'zip_open_failed', __( 'Cannot open downloaded ZIP.', 'wp-pcloud-backup' ) );
		}

		// Check for database.sql
		$has_db  = ( $zip->locateName( 'database.sql' ) !== false );
		$sql_tmp = $this->temp_dir . 'database.sql';

		if ( $has_db ) {
			$zip->extractTo( $this->temp_dir, array( 'database.sql' ) );
		}

		// Extract remaining files to ABSPATH
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$entry = $zip->getNameIndex( $i );
			if ( $entry === 'database.sql' ) {
				continue;
			}

			// Handle root/ prefix: map root/xxx -> ABSPATH/xxx
			if ( strpos( $entry, 'root/' ) === 0 ) {
				$rel = substr( $entry, strlen( 'root/' ) );

				// Skip the root/ directory entry itself
				if ( $rel === '' || substr( $rel, -1 ) === '/' ) {
					continue;
				}

				// Skip dynamically-generated sitemap files
				if ( preg_match( '/^sitemap.*\.(xml|xsl)$/i', $rel ) ) {
					continue;
				}

				// wp-config.php: handle restore mode
				if ( $rel === 'wp-config.php' ) {
					$mode = isset( $options['restore_wp_config_mode'] ) ? $options['restore_wp_config_mode'] : 'none';
					if ( $mode === 'none' ) {
						continue;
					}
					$contents = $zip->getFromIndex( $i );
					$this->restore_root_wpconfig( $contents, $mode );
					continue;
				}

				$dest = rtrim( ABSPATH, '/' ) . '/' . $rel;
				wp_mkdir_p( dirname( $dest ) );
				$contents = $zip->getFromIndex( $i );
				file_put_contents( $dest, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions
				continue;
			}

			$dest = ABSPATH . $entry;
			$dir  = dirname( $dest );

			if ( substr( $entry, -1 ) === '/' ) {
				wp_mkdir_p( $dest );
				continue;
			}

			wp_mkdir_p( $dir );
			$contents = $zip->getFromIndex( $i );
			file_put_contents( $dest, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}

		$zip->close();

		// 6. Import database
		if ( $has_db && file_exists( $sql_tmp ) ) {
			$this->set_step( 'Importing database…' );

			// Save the current domain BEFORE import so we can search-replace after.
			$current_siteurl = get_option( 'siteurl' );
			$current_home    = get_option( 'home' );

			$db_result = $this->import_database( $sql_tmp );
			if ( is_wp_error( $db_result ) ) {
				$this->cleanup_dir( $this->temp_dir );
				return $this->fail( $db_result->get_error_code(), $db_result->get_error_message() );
			}

			// Flush object cache — the import rewrote the DB, stale cache must be cleared.
			wp_cache_flush();

			// Read the backup's siteurl directly from DB (bypasses object cache).
			$backup_siteurl = $this->get_option_direct( 'siteurl' );
			$backup_home    = $this->get_option_direct( 'home' );

			// Replace every occurrence of the backup domain with the current domain,
			// including inside PHP-serialized strings (handles widgets, meta, etc.).
			if ( $backup_siteurl && $backup_siteurl !== $current_siteurl ) {
				$this->set_step( sprintf( 'Replacing domain %s → %s…', $backup_siteurl, $current_siteurl ) );
				$this->search_replace_url( $backup_siteurl, $current_siteurl );

				// Also handle protocol variant (http ↔ https) so images uploaded
				// before an SSL migration are not left with the old domain.
				$backup_siteurl_alt = $this->toggle_protocol( $backup_siteurl );
				if ( $backup_siteurl_alt && $backup_siteurl_alt !== $current_siteurl ) {
					$this->search_replace_url( $backup_siteurl_alt, $current_siteurl );
				}

				// Safety-net: direct SQL REPLACE on post_content so image src attrs
				// are guaranteed to be updated even if PHP chunked pass missed any.
				$this->set_step( sprintf( 'Fixing image URLs in post content %s → %s…', $backup_siteurl, $current_siteurl ) );
				$this->fix_post_content_urls( $backup_siteurl, $current_siteurl );
				if ( $backup_siteurl_alt && $backup_siteurl_alt !== $current_siteurl ) {
					$this->fix_post_content_urls( $backup_siteurl_alt, $current_siteurl );
				}
			}
			if ( $backup_home && $backup_home !== $current_home && $backup_home !== $backup_siteurl ) {
				$this->search_replace_url( $backup_home, $current_home );
				$backup_home_alt = $this->toggle_protocol( $backup_home );
				if ( $backup_home_alt && $backup_home_alt !== $current_home ) {
					$this->search_replace_url( $backup_home_alt, $current_home );
				}
				$this->fix_post_content_urls( $backup_home, $current_home );
			}

			// Force-write the current domain to options (safety net).
			update_option( 'siteurl', $current_siteurl );
			update_option( 'home', $current_home );
		}

		// 7. Cleanup temp
		$this->set_step( 'Cleaning up…' );
		$this->cleanup_dir( $this->temp_dir );

		// 8. Mark log entry as restored
		$this->mark_log_restored( $filename );
		$this->clear_step();

		return true;
	}

	// ------------------------------------------------------------------
	// Step logger
	// ------------------------------------------------------------------

	private function set_step( $message ) {
		$entry = array(
			'step'    => $message,
			'elapsed' => round( microtime( true ) - ( $GLOBALS['pcloud_restore_start'] ?? microtime( true ) ), 1 ),
			'ts'      => time(),
		);
		update_option( 'pcloud_restore_step', $entry );
		error_log( '[pCloud Restore] ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	}

	private function clear_step() {
		delete_option( 'pcloud_restore_step' );
	}

	private function fail( $code, $message ) {
		error_log( '[pCloud Restore] FAILED (' . $code . '): ' . $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		$this->clear_step();
		return new WP_Error( $code, $message );
	}

	// ------------------------------------------------------------------
	// Private helpers
	// ------------------------------------------------------------------


	/**
	 * Write wp-config.php from backup contents.
	 *
	 * Modes:
	 *   'keep_db'  — restore backup content but overwrite DB_* constants and
	 *                $table_prefix with current runtime values (safe for same env).
	 *   'full'     — write backup content as-is (for full migration).
	 *
	 * @param string $contents  Raw file contents from the ZIP.
	 * @param string $mode      'keep_db' | 'full'
	 */
	private function restore_root_wpconfig( $contents, $mode ) {
		if ( $mode === 'keep_db' ) {
			global $wpdb;

			// Replace DB_* define() lines with current runtime values.
			$db_map = array(
				'DB_HOST'     => DB_HOST,
				'DB_NAME'     => DB_NAME,
				'DB_USER'     => DB_USER,
				'DB_PASSWORD' => DB_PASSWORD,
				'DB_CHARSET'  => DB_CHARSET,
			);

			foreach ( $db_map as $constant => $value ) {
				$escaped = addslashes( $value );
				$contents = preg_replace(
					'/define\s*\(\s*[\'"]{1}' . preg_quote( $constant, '/' ) . '[\'"]{1}\s*,\s*[\'"][^\'"]*[\'"]\s*\)/',
					"define( '" . $constant . "', '" . $escaped . "' )",
					$contents
				);
			}

			// Replace $table_prefix
			$prefix   = addslashes( $wpdb->base_prefix );
			$contents = preg_replace(
				'/\$table_prefix\s*=\s*[\'"][^\'"]*[\'"]/',
				"\$table_prefix = '" . $prefix . "'",
				$contents
			);
		}

		$dest = rtrim( ABSPATH, '/' ) . '/wp-config.php';
		file_put_contents( $dest, $contents ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		error_log( '[pCloud Restore] wp-config.php restored (mode: ' . $mode . ')' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	}

	private function import_database( $sql_file ) {
		if ( $this->exec_available() ) {
			$host     = DB_HOST;
			$name     = DB_NAME;
			$user     = DB_USER;
			$pass     = DB_PASSWORD;
			$pass_arg = escapeshellarg( $pass );

			$cmd = "mysql --host=" . escapeshellarg( $host )
				. " --user=" . escapeshellarg( $user )
				. " --password={$pass_arg}"
				. " " . escapeshellarg( $name )
				. " < " . escapeshellarg( $sql_file )
				. " 2>/dev/null";

			$output     = array();
			$return_var = 0;
			exec( $cmd, $output, $return_var ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions

			if ( $return_var === 0 ) {
				return true;
			}

			// mysql CLI not found or failed — fall through to PHP import.
			error_log( '[pCloud Restore] mysql CLI failed (exit=' . $return_var . '), switching to PHP import' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
		}

		// Fallback: wpdb line-by-line import
		$this->set_step( 'Importing database via PHP…' );
		return $this->php_import_database( $sql_file );
	}

	private function exec_available() {
		if ( ! function_exists( 'exec' ) ) {
			return false;
		}
		$disabled = array_map( 'trim', explode( ',', ini_get( 'disable_functions' ) ) );
		return ! in_array( 'exec', $disabled, true );
	}

	private function php_import_database( $sql_file ) {
		global $wpdb;

		$sql = file_get_contents( $sql_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		if ( $sql === false ) {
			return new WP_Error( 'sql_read_failed', __( 'Cannot read SQL file.', 'wp-pcloud-backup' ) );
		}

		// Split statements by semicolon (naive but functional for mysqldump output)
		$statements = explode( ";\n", $sql );
		foreach ( $statements as $stmt ) {
			$stmt = trim( $stmt );
			if ( $stmt === '' ) {
				continue;
			}
			$wpdb->query( $stmt ); // phpcs:ignore WordPress.DB
		}

		return true;
	}

	private function mark_log_restored( $filename ) {
		$log = get_option( 'pcloud_backup_log', array() );
		foreach ( $log as &$entry ) {
			if ( isset( $entry['filename'] ) && $entry['filename'] === $filename ) {
				$entry['restored'] = true;
				break;
			}
		}
		unset( $entry );
		update_option( 'pcloud_backup_log', $log );
	}

	/**
	 * Read a wp_options value directly from the DB, bypassing the object cache.
	 */
	private function get_option_direct( $name ) {
		global $wpdb;
		return $wpdb->get_var( // phpcs:ignore WordPress.DB
			$wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name )
		);
	}

	/**
	 * Toggle the protocol of a URL between http:// and https://.
	 * Returns the toggled URL, or null if the URL uses neither protocol.
	 */
	private function toggle_protocol( $url ) {
		if ( strpos( $url, 'https://' ) === 0 ) {
			return 'http://' . substr( $url, 8 );
		}
		if ( strpos( $url, 'http://' ) === 0 ) {
			return 'https://' . substr( $url, 7 );
		}
		return null;
	}

	/**
	 * Directly update wp_posts.post_content and wp_posts.guid using MySQL's
	 * REPLACE() function.  This is a safety net for image src attributes that
	 * the PHP-chunked search_replace_url may have missed (e.g. very large rows,
	 * protocol mismatches, or memory pressure).  post_content is never serialised
	 * so a plain SQL REPLACE is safe and efficient.
	 *
	 * @param string $old  Old domain/URL to find.
	 * @param string $new  New domain/URL to use.
	 */
	private function fix_post_content_urls( $old, $new ) {
		global $wpdb;

		$like = '%' . $wpdb->esc_like( $old ) . '%';

		// post_content: inline <img src>, Gutenberg block markup, classic editor HTML
		$wpdb->query( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"UPDATE {$wpdb->posts} SET post_content = REPLACE(post_content, %s, %s) WHERE post_content LIKE %s",
				$old,
				$new,
				$like
			)
		);

		// guid: stores the canonical attachment URL; used by some themes/plugins
		$wpdb->query( // phpcs:ignore WordPress.DB
			$wpdb->prepare(
				"UPDATE {$wpdb->posts} SET guid = REPLACE(guid, %s, %s) WHERE guid LIKE %s",
				$old,
				$new,
				$like
			)
		);

		error_log( '[pCloud Restore] fix_post_content_urls: ' . $old . ' → ' . $new ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	}

	/**
	 * Replace $old with $new across every text/varchar/longtext column in every table.
	 * Handles PHP-serialized strings by unserializing, replacing, then re-serializing
	 * so that byte-count headers stay correct.
	 *
	 * Processes rows in chunks of 100 to avoid memory exhaustion.
	 */
	private function search_replace_url( $old, $new ) {
		global $wpdb;

		$tables = $wpdb->get_col( 'SHOW TABLES' ); // phpcs:ignore WordPress.DB

		foreach ( $tables as $table ) {
			// Identify text-like columns and the primary key.
			$columns = $wpdb->get_results( "SHOW COLUMNS FROM `{$table}`" ); // phpcs:ignore WordPress.DB
			$text_cols = array();
			$primary   = null;

			foreach ( $columns as $col ) {
				if ( preg_match( '/text|varchar|longtext|mediumtext|tinytext/i', $col->Type ) ) {
					$text_cols[] = $col->Field;
				}
				if ( $col->Key === 'PRI' && $primary === null ) {
					$primary = $col->Field;
				}
			}

			if ( empty( $text_cols ) || $primary === null ) {
				continue;
			}

			$offset = 0;
			do {
				$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB
					$wpdb->prepare( "SELECT * FROM `{$table}` LIMIT %d OFFSET %d", 100, $offset ),
					ARRAY_A
				);

				foreach ( $rows as $row ) {
					$set_parts  = array();
					$set_values = array();

					foreach ( $text_cols as $col ) {
						$original = isset( $row[ $col ] ) ? $row[ $col ] : null;
						if ( $original === null || strpos( $original, $old ) === false ) {
							continue;
						}

						$replaced = $this->replace_in_value( $original, $old, $new );
						if ( $replaced !== $original ) {
							$set_parts[]  = "`{$col}` = %s";
							$set_values[] = $replaced;
						}
					}

					if ( ! empty( $set_parts ) ) {
						$set_values[] = $row[ $primary ];
						$wpdb->query( // phpcs:ignore WordPress.DB
							$wpdb->prepare(
								"UPDATE `{$table}` SET " . implode( ', ', $set_parts ) . " WHERE `{$primary}` = %s",
								$set_values
							)
						);
					}
				}

				$offset += 100;
			} while ( count( $rows ) === 100 );
		}
	}

	/**
	 * Replace $old with $new inside a single DB value.
	 * If the value is a serialized PHP string, unserialize first so that
	 * string-length prefixes are recalculated correctly after replacement.
	 */
	private function replace_in_value( $value, $old, $new ) {
		if ( is_serialized( $value ) ) {
			$data = @unserialize( $value ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
			$data = $this->replace_recursive( $data, $old, $new );
			return serialize( $data ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		}
		return str_replace( $old, $new, $value );
	}

	/**
	 * Recursively walk arrays/objects and replace strings.
	 */
	private function replace_recursive( $data, $old, $new ) {
		if ( is_string( $data ) ) {
			return str_replace( $old, $new, $data );
		}
		if ( is_array( $data ) ) {
			foreach ( $data as $k => $v ) {
				$data[ $k ] = $this->replace_recursive( $v, $old, $new );
			}
			return $data;
		}
		if ( is_object( $data ) ) {
			foreach ( get_object_vars( $data ) as $k => $v ) {
				$data->$k = $this->replace_recursive( $v, $old, $new );
			}
			return $data;
		}
		return $data;
	}

	private function cleanup_dir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		$files = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);

		foreach ( $files as $file ) {
			if ( $file->isDir() ) {
				rmdir( $file->getRealPath() ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			} else {
				unlink( $file->getRealPath() ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			}
		}

		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
}
