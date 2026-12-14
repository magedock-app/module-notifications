<?php
declare(strict_types=1);

namespace MageDock\Notifications\Model;

use Magento\Authorization\Model\Acl\AclRetriever;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\ResourceConnection;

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
        private readonly Events $events,
        private readonly ResourceConnection $resource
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
                $this->cache[$key] = $userType === UserContextInterface::USER_TYPE_ADMIN
                    ? $this->adminResources($userId)
                    : $this->aclRetriever->getAllowedResourcesByUser($userType, $userId);
            } catch (\Throwable) {
                $this->cache[$key] = [];
            }
        }
        return $this->cache[$key];
    }

    /**
     * An admin user's rules live on the user's role (the group), not on the user's own role row, which is
     * where AclRetriever::getAllowedResourcesByUser() looks (that works for integrations only).
     *
     * @return string[]
     */
    private function adminResources(int $userId): array
    {
        $db = $this->resource->getConnection();
        $active = $db->fetchOne($db->select()->from($this->resource->getTableName('admin_user'), 'is_active')
            ->where('user_id = ?', $userId));
        if (!$active) {
            return [];
        }
        $roleId = $db->fetchOne($db->select()->from($this->resource->getTableName('authorization_role'), 'parent_id')
            ->where('user_id = ?', $userId)
            ->where('user_type = ?', (string) UserContextInterface::USER_TYPE_ADMIN)
            ->where('role_type = ?', 'U'));
        return $roleId ? $this->aclRetriever->getAllowedResourcesByRole((int) $roleId) : [];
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
