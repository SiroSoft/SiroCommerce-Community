<?php

declare(strict_types=1);

namespace App\Extensions\Siro\MetaCatalogFeed;

use App\Modules\Catalog\Application\ProductFeed\AbstractProductFeedController;
use App\Modules\Catalog\Application\ProductFeed\AbstractProductFeedService;

/** Thin HTTP layer over the shared product-feed pipeline. Served under /api/ext/siro/meta-catalog-feed/. */
final class MetaCatalogFeedController extends AbstractProductFeedController
{
    public function __construct(private readonly MetaCatalogFeedService $service = new MetaCatalogFeedService())
    {
    }

    protected function feedService(): AbstractProductFeedService
    {
        return $this->service;
    }

    protected function channelLabel(): string
    {
        return 'Meta Catalog feed';
    }
}
