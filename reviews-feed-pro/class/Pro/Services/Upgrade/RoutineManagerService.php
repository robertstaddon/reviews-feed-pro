<?php

namespace SmashBalloon\Reviews\Pro\Services\Upgrade;

use SmashBalloon\Reviews\Common\Container;
use SmashBalloon\Reviews\Pro\Services\Upgrade\Routines\BulkHistoryRoutine;
use SmashBalloon\Reviews\Pro\Services\Upgrade\Routines\FacebookEncryptionRoutine;
use SmashBalloon\Reviews\Pro\Services\Upgrade\Routines\FormSubmissionsRoutine;

class RoutineManagerService extends \SmashBalloon\Reviews\Common\Services\Upgrade\RoutineManagerService
{
	/**
	 * a list of upgrade routines to be executed,
	 * keep the correct order, newer is always at the end of the list.
	 * @var UpgradeRoutine[]
	 */
	private $routines = [
		FacebookEncryptionRoutine::class,
		BulkHistoryRoutine:: class,
		FormSubmissionsRoutine::class
	];

	/**
	* Register Routine Services
	*
	* @since 1.0
	*/
	public function register()
	{
		$container = Container::get_instance();
		foreach ($this->routines as $routine) {
			$container->get($routine)->register();
		}
	}
}
