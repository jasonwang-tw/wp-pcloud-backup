<?php
/**
 * Plugin Name: WP pCloud Backup
 * Plugin URI:  https://jasonwang.tw
 * Description: Automatically backup WordPress files and database to pCloud storage.
 * Version:     1.4.0
 * Author:      Jason
 * Author URI:  https://jasonwang.tw
 * License:     GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: wp-pcloud-backup
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PCLOUD_BACKUP_VERSION', '1.4.0' );
define( 'PCLOUD_BACKUP_FILE', __FILE__ );
define( 'PCLOUD_BACKUP_DIR', plugin_dir_path( __FILE__ ) );

require_once PCLOUD_BACKUP_DIR . 'includes/class-pcloud-api.php';
require_once PCLOUD_BACKUP_DIR . 'includes/class-backup-engine.php';
require_once PCLOUD_BACKUP_DIR . 'includes/class-restore-engine.php';
require_once PCLOUD_BACKUP_DIR . 'includes/class-scheduler.php';
require_once PCLOUD_BACKUP_DIR . 'admin/class-admin-page.php';

register_activation_hook( __FILE__, 'pcloud_backup_activate' );
register_deactivation_hook( __FILE__, 'pcloud_backup_deactivate' );

function pcloud_backup_activate() {
	$scheduler = new PCloud_Scheduler();
	$scheduler->schedule();
}

function pcloud_backup_deactivate() {
	$scheduler = new PCloud_Scheduler();
	$scheduler->unschedule();
}

add_action( 'plugins_loaded', function () {
	if ( is_admin() ) {
		new PCloud_Admin_Page();
	}
	new PCloud_Scheduler();
} );
