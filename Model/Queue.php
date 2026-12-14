<?php
declare(strict_types=1);

namespace MageDock\Notifications\Model;

use Magento\Framework\App\ResourceConnection;
use Psr\Log\LoggerInterface;

/**
 * Observers add a row here; the cron job sends it. A failure here never breaks the storefront.
 */
class Queue
{
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Settings $settings,
        private readonly LoggerInterface $logger
    ) {
    }

    public function add(string $event, ?int $storeId, string $title, string $body, ?string $route): void
    {
        if (!$this->settings->enabled()) {
            return;
        }
        try {
            $this->resource->getConnection()->insert($this->resource->getTableName('magedock_notification_queue'), [
                'event' => $event,
                'store_id' => $storeId,
                'title' => mb_substr($title, 0, 255),
                'body' => mb_substr($body, 0, 1024),
                'route' => $route,
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('MageDock notification not queued: ' . $e->getMessage());
        }
    }
}
