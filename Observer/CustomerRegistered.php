<?php
declare(strict_types=1);

namespace MageDock\Notifications\Observer;

use MageDock\Notifications\Model\Events;
use MageDock\Notifications\Model\Queue;
use MageDock\Notifications\Model\Settings;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

class CustomerRegistered implements ObserverInterface
{
    public function __construct(private readonly Queue $queue, private readonly Settings $settings)
    {
    }

    public function execute(Observer $observer): void
    {
        // Only new accounts: storefront sign-ups, REST/GraphQL and admin-created ones alike.
        $customer = $observer->getEvent()->getCustomerDataObject();
        if (!$customer || !$customer->getId() || $observer->getEvent()->getOrigCustomerDataObject()) {
            return;
        }
        $name = trim($customer->getFirstname() . ' ' . $customer->getLastname());
        $this->queue->add(
            Events::NEW_CUSTOMER,
            (int) $customer->getStoreId() ?: null,
            (string) __('New customer account'),
            $this->settings->showNames() && $name !== '' ? $name : (string) __('A customer created an account.'),
            'magedock:///customer/' . $customer->getId()
        );
    }
}
