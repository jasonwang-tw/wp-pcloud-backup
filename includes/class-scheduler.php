<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class PCloud_Scheduler {

	const HOOK = 'pcloud_backup_cron_hook';

	public function __construct() {
		add_filter( 'cron_schedules', array( $this, 'add_schedules' ) );
		add_action( self::HOOK, array( $this, 'run_backup' ) );
	}

	/**
	 * Register weekly and monthly cron schedules.
	 */
	public function add_schedules( $schedules ) {
		if ( ! isset( $schedules['weekly'] ) ) {
			$schedules['weekly'] = array(
				'interval' => 7 * DAY_IN_SECONDS,
				'display'  => __( 'Once Weekly', 'wp-pcloud-backup' ),
			);
		}
		if ( ! isset( $schedules['monthly'] ) ) {
			$schedules['monthly'] = array(
				'interval' => 30 * DAY_IN_SECONDS,
				'display'  => __( 'Once Monthly', 'wp-pcloud-backup' ),
			);
		}
		return $schedules;
	}

	/**
	 * Schedule the cron event, starting at the user-specified time.
	 */
	public function schedule() {
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			$settings   = get_option( 'pcloud_backup_settings', array() );
			$recurrence = $this->get_recurrence( $settings['frequency'] ?? 'daily' );
			$start      = $this->calculate_next_run( $settings );
			wp_schedule_event( $start, $recurrence, self::HOOK );
		}
	}

	/**
	 * Remove the cron event.
	 */
	public function unschedule() {
		$timestamp = wp_next_scheduled( self::HOOK );
		if ( $timestamp ) {
			wp_unschedule_event( $timestamp, self::HOOK );
		}
	}

	/**
	 * Reschedule with updated settings.
	 */
	public function reschedule( $settings ) {
		$this->unschedule();
		$recurrence = $this->get_recurrence( $settings['frequency'] ?? 'daily' );
		$start      = $this->calculate_next_run( $settings );
		wp_schedule_event( $start, $recurrence, self::HOOK );
	}

	/**
	 * Run backup — called by cron.
	 */
	public function run_backup() {
		$engine = new PCloud_Backup_Engine();
		$engine->run();
	}

	// ------------------------------------------------------------------
	// Private helpers
	// ------------------------------------------------------------------

	/**
	 * Calculate the Unix timestamp for the next scheduled run based on settings.
	 *
	 * @param array $settings
	 * @return int  Unix timestamp (UTC)
	 */
	public function calculate_next_run( $settings ) {
		$frequency  = $settings['frequency']    ?? 'daily';
		$hour       = (int) ( $settings['backup_hour']     ?? 2 );
		$minute     = (int) ( $settings['backup_minute']   ?? 0 );
		$weekday    = (int) ( $settings['backup_weekday']  ?? 1 ); // 0=Sun … 6=Sat
		$monthday   = (int) ( $settings['backup_monthday'] ?? 1 ); // 1–28

		$tz  = wp_timezone();
		$now = new DateTime( 'now', $tz );

		switch ( $frequency ) {

			case 'weekly':
				$day_names = array( 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday' );
				$target    = new DateTime( 'this ' . $day_names[ $weekday ], $tz );
				$target->setTime( $hour, $minute, 0 );
				if ( $target <= $now ) {
					$target->modify( '+1 week' );
				}
				break;

			case 'monthly':
				$monthday = min( $monthday, 28 ); // safe upper bound for all months
				$target   = new DateTime( 'now', $tz );
				$target->setDate( (int) $now->format( 'Y' ), (int) $now->format( 'm' ), $monthday );
				$target->setTime( $hour, $minute, 0 );
				if ( $target <= $now ) {
					$target->modify( '+1 month' );
					$target->setDate( (int) $target->format( 'Y' ), (int) $target->format( 'm' ), $monthday );
				}
				break;

			case 'daily':
			default:
				$target = new DateTime( 'now', $tz );
				$target->setTime( $hour, $minute, 0 );
				if ( $target <= $now ) {
					$target->modify( '+1 day' );
				}
				break;
		}

		return $target->getTimestamp();
	}

	private function get_recurrence( $frequency ) {
		switch ( $frequency ) {
			case 'weekly':
				return 'weekly';
			case 'monthly':
				return 'monthly';
			case 'daily':
			default:
				return 'daily';
		}
	}
}
