<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PCloud_API {

	private $base_url;
	private $token = null;

	public function __construct() {
		$settings   = get_option( 'pcloud_backup_settings', array() );
		$server     = isset( $settings['server'] ) ? $settings['server'] : 'us';
		$this->base_url = ( $server === 'eu' )
			? 'https://eapi.pcloud.com'
			: 'https://api.pcloud.com';
	}

	/**
	 * Retrieve a fresh token from pCloud using username/password.
	 *
	 * @return string|WP_Error Token string on success.
	 */
	public function get_token() {
		$settings = get_option( 'pcloud_backup_settings', array() );
		$username = isset( $settings['username'] ) ? $settings['username'] : '';
		$password = isset( $settings['password'] ) ? $this->decrypt_password( $settings['password'] ) : '';

		if ( empty( $username ) || empty( $password ) ) {
			return new WP_Error( 'missing_credentials', __( 'pCloud username or password is not set.', 'wp-pcloud-backup' ) );
		}

		$response = wp_remote_post(
			$this->base_url . '/userinfo',
			array(
				'body'    => array(
					'getauth'  => 1,
					'logout'   => 1,
					'username' => $username,
					'password' => $password,
				),
				'timeout' => 30,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		// pCloud blocks password logins from an unrecognised server/IP by demanding
		// an extra verification "code" (sent to email) — even when 2FA is disabled.
		// Known cases: result 2318 (2FA) and the generic "Please provide 'code'." error.
		$result_code   = isset( $body['result'] ) ? (int) $body['result'] : 0;
		$err_text      = isset( $body['error'] ) ? (string) $body['error'] : '';
		$mentions_code = ( stripos( $err_text, "provide 'code'" ) !== false ) || ( stripos( $err_text, 'code' ) !== false );
		if ( empty( $body['auth'] ) && ( 2318 === $result_code || $mentions_code ) ) {
			return new WP_Error(
				'verification_required',
				__( 'pCloud is blocking automatic password login from this server and requires a verification code. Paste a pCloud Access Token in the "Access Token" field below instead — see the instructions there.', 'wp-pcloud-backup' )
			);
		}

		if ( empty( $body['auth'] ) ) {
			$msg = '' !== $err_text ? $err_text : __( 'Unknown pCloud API error.', 'wp-pcloud-backup' );
			return new WP_Error( 'auth_failed', $msg );
		}

		$token   = $body['auth'];
		$expires = time() + ( 3600 * 24 * 30 ); // cache 30 days

		update_option( 'pcloud_auth_token', $token );
		update_option( 'pcloud_token_expires', $expires );

		$this->token = $token;
		return $token;
	}

	/**
	 * Return a valid token, refreshing if necessary.
	 * Priority: direct_token setting > cached token > username/password auth.
	 *
	 * @return string|WP_Error
	 */
	public function ensure_auth() {
		if ( $this->token ) {
			return $this->token;
		}

		// 1. Direct token takes highest priority — never expires automatically.
		$settings     = get_option( 'pcloud_backup_settings', array() );
		$direct_token = isset( $settings['direct_token'] ) ? trim( $settings['direct_token'] ) : '';
		if ( $direct_token !== '' ) {
			$this->token = $direct_token;
			return $this->token;
		}

		// 2. Cached token from username/password flow.
		$cached  = get_option( 'pcloud_auth_token', '' );
		$expires = (int) get_option( 'pcloud_token_expires', 0 );

		if ( $cached && time() < $expires ) {
			$this->token = $cached;
			return $this->token;
		}

		// 3. Re-authenticate with username/password.
		return $this->get_token();
	}

	/**
	 * Validate a pCloud auth token by calling /userinfo.
	 *
	 * @param string $token Optional. Token to validate. Defaults to the
	 *                      currently configured token (direct token / cache).
	 * @return array|WP_Error  Array with email + used/quota on success.
	 */
	public function validate_token( $token = '' ) {
		if ( '' === $token ) {
			$token = $this->ensure_auth();
			if ( is_wp_error( $token ) ) {
				return $token;
			}
		}

		if ( empty( $token ) ) {
			return new WP_Error( 'no_token', __( 'No token provided.', 'wp-pcloud-backup' ) );
		}

		$response = wp_remote_get(
			add_query_arg( array( 'auth' => $token ), $this->base_url . '/userinfo' ),
			array( 'timeout' => 30 )
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! isset( $body['result'] ) || (int) $body['result'] !== 0 ) {
			$msg = isset( $body['error'] ) ? $body['error'] : __( 'Token is invalid or expired.', 'wp-pcloud-backup' );
			return new WP_Error( 'invalid_token', $msg );
		}

		return array(
			'email' => isset( $body['email'] ) ? $body['email'] : '',
			'used'  => isset( $body['usedquota'] ) ? (int) $body['usedquota'] : 0,
			'quota' => isset( $body['quota'] ) ? (int) $body['quota'] : 0,
		);
	}

	/**
	 * Recursively create a folder path on pCloud and return the leaf folder id.
	 *
	 * @param string $path  e.g. "/WordPress-Backups"
	 * @return int|WP_Error folder id
	 */
	public function create_folder_by_path( $path ) {
		$token = $this->ensure_auth();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_get(
			add_query_arg(
				array(
					'auth' => $token,
					'path' => $path,
				),
				$this->base_url . '/createfolderifnotexists'
			),
			array( 'timeout' => 30 )
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( isset( $body['metadata']['folderid'] ) ) {
			return (int) $body['metadata']['folderid'];
		}

		// Fallback: create recursively segment by segment
		$segments = array_filter( explode( '/', $path ) );
		$current  = '/';
		$folderid = 0;

		foreach ( $segments as $segment ) {
			$current .= $segment . '/';
			$res      = wp_remote_get(
				add_query_arg(
					array(
						'auth' => $token,
						'path' => rtrim( $current, '/' ),
					),
					$this->base_url . '/createfolderifnotexists'
				),
				array( 'timeout' => 30 )
			);

			if ( is_wp_error( $res ) ) {
				return $res;
			}

			$data = json_decode( wp_remote_retrieve_body( $res ), true );
			if ( isset( $data['metadata']['folderid'] ) ) {
				$folderid = (int) $data['metadata']['folderid'];
			} else {
				return new WP_Error( 'folder_create_failed', sprintf( __( 'Could not create pCloud folder: %s', 'wp-pcloud-backup' ), $current ) );
			}
		}

		return $folderid;
	}

	/**
	 * Upload a local file to pCloud via multipart POST (streaming via native cURL).
	 *
	 * Uses CURLFile so the file is streamed from disk instead of loaded into memory,
	 * making it safe for large archives.
	 *
	 * @param string $local_path  Absolute path to local file.
	 * @param int    $folderid    pCloud folder id.
	 * @param string $filename    Remote filename.
	 * @return array|WP_Error     pCloud metadata on success.
	 */
	public function upload_file( $local_path, $folderid, $filename ) {
		$token = $this->ensure_auth();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		if ( ! file_exists( $local_path ) ) {
			return new WP_Error( 'file_not_found', __( 'Local backup file not found.', 'wp-pcloud-backup' ) );
		}

		if ( ! function_exists( 'curl_init' ) ) {
			return new WP_Error( 'no_curl', __( 'PHP cURL extension is required for uploading files.', 'wp-pcloud-backup' ) );
		}

		$url = add_query_arg(
			array(
				'auth'     => $token,
				'folderid' => $folderid,
				'filename' => rawurlencode( $filename ),
			),
			$this->base_url . '/uploadfile'
		);

		$curl_file = new CURLFile( $local_path, 'application/zip', $filename );

		$ch = curl_init(); // phpcs:ignore WordPress.WP.AlternativeFunctions
		curl_setopt_array( // phpcs:ignore WordPress.WP.AlternativeFunctions
			$ch,
			array(
				CURLOPT_URL            => $url,
				CURLOPT_POST           => true,
				CURLOPT_POSTFIELDS     => array( 'filename' => $curl_file ),
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT        => 600,
				CURLOPT_CONNECTTIMEOUT => 30,
				CURLOPT_SSL_VERIFYPEER => true,
			)
		);

		$raw  = curl_exec( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$err  = curl_error( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		$code = curl_getinfo( $ch, CURLINFO_HTTP_CODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		curl_close( $ch ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		if ( $raw === false ) {
			return new WP_Error( 'curl_error', $err );
		}

		$data = json_decode( $raw, true );

		if ( empty( $data['metadata'] ) || $data['result'] !== 0 ) {
			$msg = isset( $data['error'] ) ? $data['error'] : __( 'Upload failed.', 'wp-pcloud-backup' );
			return new WP_Error( 'upload_failed', $msg );
		}

		return $data['metadata'][0];
	}

	/**
	 * List the contents of a pCloud folder by path.
	 * Returns an empty array if the folder does not exist yet.
	 *
	 * @param string $path  e.g. "/WordPress-Backups"
	 * @return array|WP_Error  Array of pCloud metadata items.
	 */
	public function list_folder_by_path( $path ) {
		$token = $this->ensure_auth();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_get(
			add_query_arg(
				array(
					'auth' => $token,
					'path' => $path,
				),
				$this->base_url . '/listfolder'
			),
			array( 'timeout' => 30 )
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		// Non-zero result means folder not found or other error — treat as empty.
		if ( ! isset( $data['result'] ) || $data['result'] !== 0 ) {
			return array();
		}

		return isset( $data['metadata']['contents'] ) ? $data['metadata']['contents'] : array();
	}

	/**
	 * List the contents of a pCloud folder.
	 *
	 * @param int $folderid
	 * @return array|WP_Error  Array of pCloud metadata items.
	 */
	public function list_folder( $folderid ) {
		$token = $this->ensure_auth();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_get(
			add_query_arg(
				array(
					'auth'     => $token,
					'folderid' => $folderid,
				),
				$this->base_url . '/listfolder'
			),
			array( 'timeout' => 30 )
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! isset( $data['metadata']['contents'] ) ) {
			return array();
		}

		return $data['metadata']['contents'];
	}

	/**
	 * Delete a file from pCloud by file id.
	 *
	 * @param int $fileid
	 * @return true|WP_Error
	 */
	public function delete_file( $fileid ) {
		$token = $this->ensure_auth();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_post(
			$this->base_url . '/deletefile',
			array(
				'body'    => array(
					'auth'   => $token,
					'fileid' => $fileid,
				),
				'timeout' => 30,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( isset( $data['result'] ) && $data['result'] === 0 ) {
			return true;
		}

		$msg = isset( $data['error'] ) ? $data['error'] : __( 'Delete failed.', 'wp-pcloud-backup' );
		return new WP_Error( 'delete_failed', $msg );
	}

	/**
	 * Get a download link for a pCloud file.
	 *
	 * @param int $fileid
	 * @return string|WP_Error  Download URL.
	 */
	public function get_file_link( $fileid ) {
		$token = $this->ensure_auth();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$response = wp_remote_get(
			add_query_arg(
				array(
					'auth'   => $token,
					'fileid' => $fileid,
				),
				$this->base_url . '/getfilelink'
			),
			array( 'timeout' => 30 )
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( empty( $data['hosts'] ) || empty( $data['path'] ) ) {
			$msg = isset( $data['error'] ) ? $data['error'] : __( 'Could not get file link.', 'wp-pcloud-backup' );
			return new WP_Error( 'filelink_failed', $msg );
		}

		return 'https://' . $data['hosts'][0] . $data['path'];
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	public function encrypt_password( $plain ) {
		$key    = defined( 'AUTH_KEY' ) ? AUTH_KEY : 'fallback-key-change-me';
		$iv_len = openssl_cipher_iv_length( 'AES-256-CBC' );
		$iv     = openssl_random_pseudo_bytes( $iv_len );
		$enc    = openssl_encrypt( $plain, 'AES-256-CBC', $key, 0, $iv );
		return base64_encode( $iv . $enc ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	public function decrypt_password( $stored ) {
		$key      = defined( 'AUTH_KEY' ) ? AUTH_KEY : 'fallback-key-change-me';
		$decoded  = base64_decode( $stored ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		$iv_len   = openssl_cipher_iv_length( 'AES-256-CBC' );
		$iv       = substr( $decoded, 0, $iv_len );
		$enc      = substr( $decoded, $iv_len );
		return openssl_decrypt( $enc, 'AES-256-CBC', $key, 0, $iv );
	}
}
