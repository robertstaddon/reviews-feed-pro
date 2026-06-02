<?php

namespace SmashBalloon\Reviews\Pro;

use SmashBalloon\Reviews\Common\Container;
use SmashBalloon\Reviews\Common\Services\UsageTrackingService;
use SmashBalloon\Reviews\Pro\Integrations\Forms\CollectionSubmissionReviews;
use SmashBalloon\Reviews\Pro\Integrations\Forms\FormsManager;
use SmashBalloon\Reviews\Pro\Integrations\Forms\SubmissionsManager;
use SmashBalloon\Reviews\Pro\Integrations\LicenseManagerService;
use SmashBalloon\Reviews\Pro\Integrations\Providers\AliExpress;
use SmashBalloon\Reviews\Pro\Integrations\Providers\Airbnb;
use SmashBalloon\Reviews\Pro\Integrations\Providers\BookingCom;
use SmashBalloon\Reviews\Pro\Integrations\Providers\EDD;
use SmashBalloon\Reviews\Pro\Integrations\Providers\TripAdvisor;
use SmashBalloon\Reviews\Pro\Integrations\Providers\WooCommerce;
use SmashBalloon\Reviews\Pro\Services\BulkUpdate\Bulk_EDD_Reviews_Update;
use SmashBalloon\Reviews\Pro\Services\BulkUpdate\Bulk_External_Reviews_Update;
use SmashBalloon\Reviews\Pro\Services\BulkUpdate\Bulk_Reviews_Update;
use SmashBalloon\Reviews\Pro\Services\BulkUpdate\Bulk_WooCommerce_Reviews_Update;
use SmashBalloon\Reviews\Pro\Services\EDD_Review_Cache_Handler;
use SmashBalloon\Reviews\Pro\Services\ShortcodeService;
use SmashBalloon\Reviews\Pro\Services\WooCommerce_Review_Cache_Handler;
use SmashBalloon\Reviews\Pro\Services\Upgrade\RoutineManagerService;

class ServiceContainer extends \SmashBalloon\Reviews\Common\ServiceContainer
{
	public function register(): void
	{
		//Register pro services
		$this->services[] = LicenseManagerService::class;
		$this->services[] = ShortcodeService::class;
		#$this->services[] = Facebook::class;
		$this->services[] = TripAdvisor::class;

		// New provider integrations
		$this->services[] = WooCommerce::class;
		$this->services[] = WooCommerce_Review_Cache_Handler::class;
		$this->services[] = EDD::class;
		$this->services[] = EDD_Review_Cache_Handler::class;
		$this->services[] = Airbnb::class;
		$this->services[] = BookingCom::class;
		$this->services[] = AliExpress::class;

		$this->services[] = Platform_Data::class;
		$this->services[] = RoutineManagerService::class;
		$this->services[] = UsageTrackingService::class;
		$this->services[] = Bulk_Reviews_Update::class;
		$this->services[] = Bulk_WooCommerce_Reviews_Update::class;
		$this->services[] = Bulk_EDD_Reviews_Update::class;
		$this->services[] = Bulk_External_Reviews_Update::class;
		$this->services[] = FormsManager::class;
		$this->services[] = SubmissionsManager::class;
		$this->services[] = CollectionSubmissionReviews::class;

		foreach ($this->services as $service) {
			Container::getInstance()->get($service)->register();
		}
	}
}
