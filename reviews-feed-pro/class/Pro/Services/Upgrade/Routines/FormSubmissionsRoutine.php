<?php

namespace SmashBalloon\Reviews\Pro\Services\Upgrade\Routines;

use SmashBalloon\Reviews\Common\Services\Upgrade\Routines\UpgradeRoutine;
use SmashBalloon\Reviews\Pro\Services\BulkUpdate\Bulk_Reviews_Update;

class FormSubmissionsRoutine extends UpgradeRoutine
{
	protected $target_version = 1.6;

	/**
	 * Run the Update Script
	 *
	 * @since 1.6
	 */
	public function run()
	{
		$this->create_table();
	}


	/**
	 * Create Form Submissions List
	 *
	 * @since 1.6
	 */
	public function create_table()
	{
		global $wpdb;

		$table_name = esc_sql($wpdb->prefix . SBR_FORM_SUBMISSIONS);

		if ($wpdb->get_var("show tables like '$table_name'") !== $table_name) {
			$sql = "CREATE TABLE " . $table_name . " (
				id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
				submission_id  VARCHAR(50) DEFAULT '' NOT NULL,
                plugin VARCHAR(50) DEFAULT '' NOT NULL,
                form_id INT NOT NULL,
	            rating INT(1) UNSIGNED NOT NULL,
                content LONGTEXT NOT NULL,
	            date DATETIME,
	            json_data LONGTEXT DEFAULT '' NOT NULL,
	            used_in LONGTEXT DEFAULT '' NOT NULL,
	            archived_in LONGTEXT DEFAULT '' NOT NULL,
	            deleted_in LONGTEXT DEFAULT '' NOT NULL
            );";
			$wpdb->query($sql);
		}
	}

}
