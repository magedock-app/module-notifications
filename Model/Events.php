<?php
declare(strict_types=1);

namespace MageDock\Notifications\Model;

/**
 * The events a device can subscribe to, and the admin resource a user needs to receive each one.
 */
class Events
{
    public const NEW_ORDER = 'new_order';
    public const NEW_CUSTOMER = 'new_customer';
    public const NEW_REVIEW = 'new_review';

    /** code => [label, any of these resources] */
    private const EVENTS = [
        self::NEW_ORDER => ['New Orders', ['Magento_Sales::sales_order']],
        self::NEW_CUSTOMER => ['New Customer Accounts', ['Magento_Customer::manage']],
        self::NEW_REVIEW => ['New Reviews', ['Magento_Review::reviews_all', 'Magento_Review::pending']],
    ];

    /** Events a new device gets until the user changes them. */
    public const DEFAULTS = [self::NEW_ORDER];

    /**
     * @return array<string, string> code => label
     */
    public function labels(): array
    {
        return array_map(static fn ($e) => $e[0], self::EVENTS);
    }

    public function exists(string $code): bool
    {
        return isset(self::EVENTS[$code]);
    }

    /**
     * @param string[] $allowedResources what AclRetriever returns for the user
     */
    public function allowed(string $code, array $allowedResources): bool
    {
        if (in_array('Magento_Backend::all', $allowedResources, true)) {
            return true;
        }
        return (bool) array_intersect(self::EVENTS[$code][1] ?? [], $allowedResources);
    }
}
