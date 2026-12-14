<?php
declare(strict_types=1);

namespace MageDock\Notifications\Model;

use MageDock\Core\Api\ExtensionInterface;
use MageDock\Core\Model\Grid\GridQuery;
use Magento\Framework\AuthorizationInterface;

/**
 * What MageDock_Notifications adds to the app: push notification settings for this device, and for
 * admins who manage them, all registered devices.
 *
 * The app registers its push token with notifications.register on every start (and when the OS
 * rotates it), sending the old token as previousToken. The settings screen needs the token too:
 * "device_params" lists what the app fills in from its own push registration.
 */
class Extension implements ExtensionInterface
{
    public function __construct(private readonly AuthorizationInterface $authorization)
    {
    }

    public function getCode(): string
    {
        return 'notifications';
    }

    public function getModuleName(): string
    {
        return 'MageDock_Notifications';
    }

    public function getProtocol(): int
    {
        return 1;
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function getDefinition(): array
    {
        $group = ['section' => 'system', 'group' => 'groupMageDock', 'group_title' => 'MageDock'];
        $menu = [
            $group + ['id' => 'notifications', 'title' => 'Push Notifications',
                'icon' => ['ios' => 'bell.badge', 'android' => 'notifications'], 'screen' => 'notifications.device'],
        ];
        if ($this->authorization->isAllowed('MageDock_Notifications::manage')) {
            $menu[] = $group + ['id' => 'notification_devices', 'title' => 'Notification Devices',
                'icon' => ['ios' => 'iphone.radiowaves.left.and.right', 'android' => 'devices'], 'screen' => 'notifications.devices'];
        }
        $acl = 'MageDock_Notifications::notifications';
        $manage = 'MageDock_Notifications::manage';
        return [
            'title' => 'Push Notifications',
            'menu' => $menu,
            // The app calls this itself with its push token; it isn't a screen.
            'registration' => ['endpoint' => 'notifications.register', 'events' => array_keys((new Events())->labels())],
            'screens' => [
                'notifications.device' => [
                    'type' => 'form', 'title' => 'Push Notifications', 'load' => 'notifications.device',
                    'device_params' => ['token'],
                    // Payload: "registered", "enabled", "status" (text to show above the form), "can_test".
                    'actions' => ['save' => 'notifications.save', 'delete' => 'notifications.remove'],
                    'delete_confirm' => 'Stop push notifications on this device?',
                    'buttons' => [
                        ['id' => 'test', 'label' => 'Send Test Notification', 'endpoint' => 'notifications.test',
                            'device_params' => ['token'], 'visible_if' => ['can_test' => true]],
                    ],
                ],
                'notifications.devices' => [
                    'type' => 'grid', 'title' => 'Notification Devices', 'load' => 'notifications.devices', 'selectable' => true,
                    'mass_actions' => [
                        ['id' => 'delete', 'label' => 'Delete', 'endpoint' => 'notifications.devices.delete', 'ids_param' => 'ids',
                            'confirm' => 'These devices will stop getting push notifications.', 'destructive' => true],
                    ],
                ],
            ],
            'endpoints' => [
                'notifications.device' => ['method' => 'GET', 'path' => '/V1/magedock/notifications/device', 'query' => ['token'], 'acl' => $acl],
                'notifications.register' => ['method' => 'POST', 'path' => '/V1/magedock/notifications/device/register',
                    'body' => ['token', 'platform', 'environment', 'label', 'previousToken'], 'acl' => $acl],
                'notifications.save' => ['method' => 'PUT', 'path' => '/V1/magedock/notifications/device/save', 'body' => ['token', 'values'], 'acl' => $acl],
                'notifications.remove' => ['method' => 'POST', 'path' => '/V1/magedock/notifications/device/remove', 'body' => ['token'], 'acl' => $acl],
                'notifications.test' => ['method' => 'POST', 'path' => '/V1/magedock/notifications/device/test', 'body' => ['token'], 'acl' => $acl],
                'notifications.devices' => ['method' => 'GET', 'path' => '/V1/magedock/notifications/devices', 'query' => GridQuery::PARAMS, 'acl' => $manage],
                'notifications.devices.delete' => ['method' => 'POST', 'path' => '/V1/magedock/notifications/devices/delete', 'body' => ['ids'], 'acl' => $manage],
            ],
        ];
    }
}
