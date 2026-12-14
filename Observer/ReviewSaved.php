<?php
declare(strict_types=1);

namespace MageDock\Notifications\Observer;

use MageDock\Notifications\Model\Events;
use MageDock\Notifications\Model\Queue;
use MageDock\Notifications\Model\Settings;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Review\Model\Review;
use Magento\Store\Model\Store;

/**
 * New reviews written by customers or guests (not ones an admin adds).
 */
class ReviewSaved implements ObserverInterface
{
    public function __construct(
        private readonly Queue $queue,
        private readonly Settings $settings,
        private readonly ProductRepositoryInterface $productRepository
    ) {
    }

    public function execute(Observer $observer): void
    {
        /** @var Review $review */
        $review = $observer->getEvent()->getObject() ?? $observer->getEvent()->getDataObject();
        if (!$review instanceof Review || !$review->isObjectNew() || (int) $review->getStoreId() === Store::DEFAULT_STORE_ID) {
            return;
        }
        $product = '';
        try {
            $product = (string) $this->productRepository->getById((int) $review->getEntityPkValue())->getName();
        } catch (\Throwable) {
        }
        $title = $product !== '' ? (string) __('New review of %1', $product) : (string) __('New review');
        $body = (string) $review->getTitle();
        if ($this->settings->showNames() && $review->getNickname()) {
            $body = sprintf('%s: %s', $review->getNickname(), $body);
        }
        $pending = (int) $review->getStatusId() === Review::STATUS_PENDING;
        $this->queue->add(
            Events::NEW_REVIEW,
            (int) $review->getStoreId() ?: null,
            $title,
            $pending ? (string) __('%1 (pending approval)', $body) : $body,
            'magedock:///x/reviews/reviews.form?reviewId=' . $review->getId()
        );
    }
}
