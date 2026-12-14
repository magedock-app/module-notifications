<?php
declare(strict_types=1);

namespace MageDock\Notifications\Model;

use Magento\Authorization\Model\Acl\AclRetriever;

/**
 * What a device's owner may see now: checked again at send time, so a role change or a removed user
 * stops notifications without touching the device.
 */
class Access
{
    /** @var array<string, string[]> */
    private array $cache = [];

    public function __construct(
        private readonly AclRetriever $aclRetriever,
        private readonly Events $events
    ) {
    }

    /**
     * @return string[] allowed resources; empty when the user is gone or inactive
     */
    public function resources(int $userType, int $userId): array
    {
        $key = $userType . ':' . $userId;
        if (!isset($this->cache[$key])) {
            try {
                $this->cache[$key] = $this->aclRetriever->getAllowedResourcesByUser($userType, $userId);
            } catch (\Throwable) {
                $this->cache[$key] = [];
            }
        }
        return $this->cache[$key];
    }

    public function canReceive(array $device, string $event): bool
    {
        return $this->events->allowed($event, $this->resources($device['user_type'], $device['user_id']));
    }

    public function reset(): void
    {
        $this->cache = [];
    }
}
