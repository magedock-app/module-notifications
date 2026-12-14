<?php
declare(strict_types=1);

namespace MageDock\Notifications\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;

class Settings
{
    public function __construct(private readonly ScopeConfigInterface $scopeConfig)
    {
    }

    public function enabled(): bool
    {
        return $this->scopeConfig->isSetFlag('magedock_notifications/general/enabled');
    }

    public function showAmounts(): bool
    {
        return $this->scopeConfig->isSetFlag('magedock_notifications/general/show_amounts');
    }

    public function showNames(): bool
    {
        return $this->scopeConfig->isSetFlag('magedock_notifications/general/show_names');
    }

    public function relayUrl(): string
    {
        return rtrim((string) $this->scopeConfig->getValue('magedock_notifications/general/relay_url'), '/');
    }
}
