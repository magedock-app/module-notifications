<?php
declare(strict_types=1);

namespace MageDock\Notifications\Model;

use MageDock\Core\Api\Data\ResultInterface;
use MageDock\Core\Model\Grid\GridBuilder;
use MageDock\Core\Model\Grid\GridQuery;
use MageDock\Core\Model\Result;
use MageDock\Notifications\Api\DeviceManagementInterface;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Integration\Api\IntegrationServiceInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\User\Model\UserFactory;

class DeviceManagement implements DeviceManagementInterface
{
    private const IOS_TOKEN = '/^[0-9a-f]{64,200}$/i';
    private const ANDROID_TOKEN = '/^[\w:\-.]{20,4096}$/';

    public function __construct(
        private readonly DeviceStore $devices,
        private readonly Events $events,
        private readonly Access $access,
        private readonly Relay $relay,
        private readonly Sender $sender,
        private readonly Settings $settings,
        private readonly UserContextInterface $userContext,
        private readonly AuthorizationInterface $authorization,
        private readonly StoreManagerInterface $storeManager,
        private readonly UserFactory $userFactory,
        private readonly IntegrationServiceInterface $integrationService,
        private readonly GridBuilder $gridBuilder
    ) {
    }

    /**
     * @inheritdoc
     */
    public function getDevice(string $token): ResultInterface
    {
        $device = $this->own($token, false);
        $owner = $this->owner();
        $allowed = $this->allowedEvents($owner[0], $owner[1]);
        $eventOptions = [];
        foreach ($this->events->labels() as $code => $label) {
            if (in_array($code, $allowed, true)) {
                $eventOptions[] = ['value' => $code, 'label' => $label];
            }
        }
        $fields = [
            ['id' => 'events', 'label' => 'Notify Me About', 'type' => 'checkboxes', 'options' => $eventOptions,
                'value' => array_values(array_intersect($device['events'] ?? Events::DEFAULTS, $allowed))],
        ];
        if (!$this->storeManager->isSingleStoreMode()) {
            $stores = [];
            foreach ($this->storeManager->getStores() as $store) {
                $stores[] = ['value' => (string) $store->getId(), 'label' => $store->getName()];
            }
            $fields[] = ['id' => 'store_ids', 'label' => 'Store Views', 'type' => 'multiselect', 'options' => $stores,
                'value' => array_map('strval', $device['store_ids'] ?? []), 'comment' => 'Leave empty for all store views.'];
        }
        $fields[] = ['id' => 'label', 'label' => 'Device Name', 'type' => 'text', 'value' => $device['label'] ?? null];

        $status = null;
        if (!$this->settings->enabled()) {
            $status = 'Push notifications are turned off for this store (Stores > Configuration > MageDock > Push Notifications).';
        } elseif ($device && !$device['relay_registered']) {
            $status = 'This device is not registered with the MageDock relay yet: ' . ($device['last_error'] ?? 'try again later.');
        } elseif ($device && $device['last_error']) {
            $status = 'Last notification failed: ' . $device['last_error'];
        }

        return new Result([
            'id' => $device ? $device['device_id'] : null,
            'label' => 'Push Notifications',
            'registered' => $device !== null,
            'enabled' => $this->settings->enabled(),
            'status' => $status,
            'last_sent_at' => $device['last_sent_at'] ?? null,
            'can_delete' => $device !== null,
            'can_test' => $device !== null && (bool) $device['relay_registered'] && $this->settings->enabled(),
            'groups' => [['id' => 'device', 'label' => 'This Device', 'groups' => [], 'fields' => $fields]],
        ]);
    }

    /**
     * @inheritdoc
     */
    public function register(
        string $token,
        string $platform,
        string $environment = 'production',
        string $label = '',
        ?string $previousToken = null
    ): ResultInterface {
        $this->validate($token, $platform, $environment);
        [$userType, $userId] = $this->owner();
        $device = $this->devices->byToken($token);
        if (!$device && $previousToken) {
            $previous = $this->own($previousToken, false);
            if ($previous) {
                $this->devices->update($previous['device_id'], ['token' => $token]);
                $device = $this->devices->byToken($token);
                $this->tryRelay(fn () => $this->relay->removeDevice($previousToken));
            }
        }
        $data = ['platform' => $platform, 'environment' => $environment, 'user_type' => $userType, 'user_id' => $userId]
            + ($label !== '' ? ['label' => mb_substr($label, 0, 255)] : []);
        if ($device) {
            // A token moves to whoever registers it last (e.g. after switching store profiles or users).
            if ($device['user_type'] !== $userType || $device['user_id'] !== $userId) {
                $data['events'] = Events::DEFAULTS;
                $data['store_ids'] = null;
            }
            $this->devices->update($device['device_id'], $data);
            $deviceId = $device['device_id'];
        } else {
            $deviceId = $this->devices->insert($data + ['token' => $token, 'events' => Events::DEFAULTS, 'store_ids' => null]);
        }
        $error = $this->tryRelay(fn () => $this->relay->registerDevice($token, $platform, $environment));
        $this->devices->update($deviceId, ['relay_registered' => $error === null ? 1 : 0, 'last_error' => $error]);
        return new Result([
            'message' => (string) ($error === null ? __('This device gets push notifications.') : __('Saved, but the MageDock relay can\'t be reached yet: %1', $error)),
            'id' => $deviceId,
            'registered' => $error === null,
        ]);
    }

    /**
     * @inheritdoc
     */
    public function save(string $token, $values): ResultInterface
    {
        if (!is_array($values)) {
            throw new InputException(__('"values" must be an object.'));
        }
        $device = $this->own($token, false) ?? $this->registerOnSave($token, $values);
        $data = [];
        if (array_key_exists('events', $values)) {
            $allowed = $this->allowedEvents($device['user_type'], $device['user_id']);
            $events = array_values(array_unique(array_map('strval', (array) $values['events'])));
            foreach ($events as $event) {
                if (!$this->events->exists($event)) {
                    throw new InputException(__('Unknown event "%1".', $event));
                }
                if (!in_array($event, $allowed, true)) {
                    throw new AuthorizationException(__('You may not get notifications about %1.', $this->events->labels()[$event]));
                }
            }
            $data['events'] = $events;
        }
        if (array_key_exists('store_ids', $values)) {
            $ids = array_values(array_unique(array_map('intval', (array) $values['store_ids'])));
            $data['store_ids'] = $ids ?: null;
        }
        if (array_key_exists('label', $values)) {
            $data['label'] = mb_substr((string) $values['label'], 0, 255) ?: null;
        }
        if ($data) {
            $this->devices->update($device['device_id'], $data);
        }
        return new Result(['message' => (string) __('You saved the notification settings.'), 'id' => $device['device_id']]);
    }

    /**
     * @inheritdoc
     */
    public function remove(string $token): ResultInterface
    {
        $device = $this->own($token, true);
        $this->devices->delete([$device['device_id']]);
        $this->tryRelay(fn () => $this->relay->removeDevice($token));
        return new Result(['message' => (string) __('This device no longer gets push notifications.'), 'count' => 1]);
    }

    /**
     * @inheritdoc
     */
    public function test(string $token): ResultInterface
    {
        $device = $this->own($token, true);
        if (!$device['relay_registered']) {
            $error = $this->tryRelay(fn () => $this->relay->registerDevice($token, $device['platform'], $device['environment']));
            if ($error !== null) {
                throw new LocalizedException(__('The MageDock relay can\'t be reached: %1', $error));
            }
            $this->devices->update($device['device_id'], ['relay_registered' => 1, 'last_error' => null]);
        }
        $result = $this->sender->sendNow($device, (string) __('MageDock test'), (string) __('Push notifications work for %1.', $this->storeName()), ['event' => 'test']);
        if (empty($result['ok'])) {
            throw new LocalizedException(__('The test notification failed: %1', $result['error'] ?? ''));
        }
        return new Result(['message' => (string) __('Test notification sent.'), 'count' => 1]);
    }

    /**
     * @inheritdoc
     */
    public function getList(
        int $page = 1,
        int $pageSize = 20,
        string $sort = '',
        string $dir = '',
        string $search = '',
        string $filters = ''
    ): ResultInterface {
        $query = GridQuery::fromParams($page, $pageSize, $sort ?: 'device_id', $sort ? $dir : 'desc', $search, $filters);
        $labels = $this->events->labels();
        $rows = [];
        foreach ($this->devices->all() as $device) {
            $rows[] = [
                'device_id' => $device['device_id'],
                'label' => $device['label'],
                'owner' => $this->ownerName($device['user_type'], $device['user_id']),
                'platform' => $device['platform'],
                'events' => implode(', ', array_map(static fn ($e) => $labels[$e] ?? $e, $device['events'])),
                'registered' => (bool) $device['relay_registered'],
                'last_sent_at' => $device['last_sent_at'],
                'last_error' => $device['last_error'],
                'created_at' => $device['created_at'],
            ];
        }
        $columns = [
            'device_id' => ['label' => 'ID', 'type' => 'number'],
            'label' => ['label' => 'Device', 'type' => 'text', 'search' => true],
            'owner' => ['label' => 'User', 'type' => 'text', 'search' => true],
            'platform' => ['label' => 'Platform', 'type' => 'options', 'options' => ['ios' => 'iOS', 'android' => 'Android']],
            'events' => ['label' => 'Events', 'type' => 'text', 'sortable' => false],
            'registered' => ['label' => 'Registered', 'type' => 'boolean', 'options' => ['1' => 'Yes', '0' => 'No']],
            'last_sent_at' => ['label' => 'Last Notification', 'type' => 'datetime'],
            'last_error' => ['label' => 'Last Error', 'type' => 'text', 'hidden' => true],
            'created_at' => ['label' => 'Added', 'type' => 'datetime'],
        ];
        return new Result($this->gridBuilder->fromRows($rows, $columns, $query, 'device_id'));
    }

    /**
     * @inheritdoc
     */
    public function delete(array $ids): ResultInterface
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            throw new InputException(__('Please select device(s).'));
        }
        $tokens = [];
        foreach ($this->devices->all() as $device) {
            if (in_array($device['device_id'], $ids, true)) {
                $tokens[] = $device['token'];
            }
        }
        $count = $this->devices->delete($ids);
        foreach ($tokens as $token) {
            $this->tryRelay(fn () => $this->relay->removeDevice($token));
        }
        return new Result(['message' => (string) __('A total of %1 record(s) have been deleted.', $count), 'count' => $count]);
    }

    /**
     * The device for this token, if it belongs to the caller (or the caller manages all devices).
     */
    /**
     * Saving the settings of a device the store doesn't know yet registers it first: the app may have got its
     * token (permission just granted) after its start-up registration. Platform and environment come from
     * the values when the app sends them, else from the token's format (production).
     */
    private function registerOnSave(string $token, array $values): array
    {
        if ($token === '' || $this->devices->byToken($token)) {
            return $this->own($token, true); // someone else's device: not found for this user
        }
        $platform = (string) ($values['platform'] ?? (preg_match(self::IOS_TOKEN, $token) ? 'ios' : 'android'));
        $environment = (string) ($values['environment'] ?? 'production');
        $this->register($token, $platform, $environment, (string) ($values['label'] ?? ''));
        return $this->own($token, true);
    }

    private function own(string $token, bool $required): ?array
    {
        $device = $token !== '' ? $this->devices->byToken($token) : null;
        if ($device) {
            [$type, $id] = $this->owner();
            if (($device['user_type'] !== $type || $device['user_id'] !== $id) && !$this->authorization->isAllowed('MageDock_Notifications::manage')) {
                $device = null;
            }
        }
        if (!$device && $required) {
            throw new NoSuchEntityException(__('This device isn\'t registered for push notifications.'));
        }
        return $device;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function owner(): array
    {
        $type = (int) $this->userContext->getUserType();
        $id = (int) $this->userContext->getUserId();
        if (!in_array($type, [UserContextInterface::USER_TYPE_ADMIN, UserContextInterface::USER_TYPE_INTEGRATION], true) || !$id) {
            throw new AuthorizationException(__('Push notifications need an admin or integration token.'));
        }
        return [$type, $id];
    }

    /**
     * @return string[]
     */
    private function allowedEvents(int $userType, int $userId): array
    {
        $resources = $this->access->resources($userType, $userId);
        return array_values(array_filter(array_keys($this->events->labels()), fn ($e) => $this->events->allowed($e, $resources)));
    }

    private function validate(string $token, string $platform, string $environment): void
    {
        if (!in_array($platform, ['ios', 'android'], true)) {
            throw new InputException(__('"platform" must be ios or android.'));
        }
        if (!in_array($environment, ['production', 'sandbox'], true)) {
            throw new InputException(__('"environment" must be production or sandbox.'));
        }
        if (!preg_match($platform === 'ios' ? self::IOS_TOKEN : self::ANDROID_TOKEN, $token)) {
            throw new InputException(__('"token" isn\'t a valid %1 push token.', $platform));
        }
    }

    private function tryRelay(callable $call): ?string
    {
        try {
            $call();
            return null;
        } catch (\Throwable $e) {
            return mb_substr($e->getMessage(), 0, 255);
        }
    }

    private function ownerName(int $type, int $id): string
    {
        try {
            if ($type === UserContextInterface::USER_TYPE_ADMIN) {
                $user = $this->userFactory->create()->load($id);
                return $user->getId() ? (string) $user->getUserName() : (string) __('Removed user #%1', $id);
            }
            return (string) __('Integration: %1', $this->integrationService->get($id)->getName());
        } catch (\Throwable) {
            return (string) __('Removed integration #%1', $id);
        }
    }

    private function storeName(): string
    {
        return (string) $this->storeManager->getDefaultStoreView()->getFrontendName() ?: (string) $this->storeManager->getDefaultStoreView()->getName();
    }
}
