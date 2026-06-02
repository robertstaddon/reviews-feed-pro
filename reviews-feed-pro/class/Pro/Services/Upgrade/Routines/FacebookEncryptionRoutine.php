<?php

namespace SmashBalloon\Reviews\Pro\Services\Upgrade\Routines;

use SmashBalloon\Reviews\Pro\Integrations\Providers\Facebook;
use Smashballoon\Stubs\Services\ServiceProvider;

class FacebookEncryptionRoutine extends ServiceProvider
{
	protected $target_version = 1.4;
	public function register()
	{
		if ($this->will_run()) {
			$this->update_db_version();
			$this->run();
		}
	}

	protected function will_run()
	{
		$current_schema = (float)get_option('sbr_db_version', 0);
		return $current_schema < (float)$this->target_version;
	}

	protected function update_db_version()
	{
		update_option('sbr_db_version', $this->target_version);
	}

	public function run()
	{
		Facebook::encrypt_facebook_stored_data();
	}


}
