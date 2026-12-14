<?php
declare(strict_types=1);

namespace MageDock\Notifications\Observer;

use MageDock\Notifications\Model\Events;
use MageDock\Notifications\Model\Queue;
use MageDock\Notifications\Model\Settings;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;

/**
 * "New order #000000123" / "Jane Doe · $84.00 · 2 item(s)". Runs after the order is saved, so it has an id.
 */
class OrderPlaced implements ObserverInterface
{
    public function __construct(private readonly Queue $queue, private readonly Settings $settings)
    {
    }

    public function execute(Observer $observer): void
    {
        /** @var Order $order */
        $order = $observer->getEvent()->getOrder();
        if (!$order || !$order->getIncrementId()) {
            return;
        }
        $parts = [];
        if ($this->settings->showNames()) {
            $name = trim($order->getCustomerFirstname() . ' ' . $order->getCustomerLastname());
            if ($name === '' && $order->getBillingAddress()) {
                $name = trim($order->getBillingAddress()->getFirstname() . ' ' . $order->getBillingAddress()->getLastname());
            }
            $parts[] = $name !== '' ? $name : (string) __('Guest');
        }
        if ($this->settings->showAmounts()) {
            $parts[] = strip_tags((string) $order->formatPriceTxt($order->getGrandTotal()));
        }
        $parts[] = (string) __('%1 item(s)', (int) $order->getTotalQtyOrdered());
        $this->queue->add(
            Events::NEW_ORDER,
            (int) $order->getStoreId() ?: null,
            (string) __('New order #%1', $order->getIncrementId()),
            implode(' · ', $parts),
            $order->getId() ? 'magedock:///order/' . $order->getId() : null
        );
    }
}
