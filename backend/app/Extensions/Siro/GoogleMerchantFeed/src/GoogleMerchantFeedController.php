<?php

declare(strict_types=1);

namespace App\Extensions\Siro\GoogleMerchantFeed;

use App\Modules\Catalog\Application\ProductFeed\AbstractProductFeedController;
use App\Modules\Catalog\Application\ProductFeed\AbstractProductFeedService;

/** Thin HTTP layer over the shared product-feed pipeline. Served under /api/ext/siro/google-merchant-feed/. */
final class GoogleMerchantFeedController extends AbstractProductFeedController
{
    public function __construct(private readonly GoogleMerchantFeedService $service = new GoogleMerchantFeedService())
    {
    }

    protected function feedService(): AbstractProductFeedService
    {
        return $this->service;
    }

    protected function channelLabel(): string
    {
        return 'Google Merchant feed';
    }
}
