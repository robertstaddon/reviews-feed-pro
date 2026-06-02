<?php

namespace SmashBalloon\Reviews\Pro\Services\Upgrade\Routines;

use SmashBalloon\Reviews\Common\Services\Upgrade\Routines\UpgradeRoutine;
use SmashBalloon\Reviews\Pro\Services\BulkUpdate\Bulk_Reviews_Update;

class BulkHistoryRoutine extends UpgradeRoutine
{
	protected $target_version = 1.5;

	/**
	 * Run the Update Script
	 *
	 * @since 1.5
	 */
	public function run()
	{
		Bulk_Reviews_Update::schedule_needed_sources_history();
	}

}
