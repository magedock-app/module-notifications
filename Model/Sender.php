<?php
declare(strict_types=1);

namespace MageDock\Notifications\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Sends queued messages to the devices that subscribed to the event, may see it, and watch that store view.
 */
class Sender
{
    private const MAX_ATTEMPTS = 5;
    private const BATCH = 50;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly DeviceStore $devices,
        private readonly Access $access,
        private readonly Relay $relay,
        private readonly StoreManagerInterface $storeManager,
        private readonly DateTime $dateTime,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @return int messages handled
     */
    public function run(): int
    {
        $c = $this->resource->getConnection();
        $table = $this->resource->getTableName('magedock_notification_queue');
        $messages = $c->fetchAll($c->select()->from($table)->where('sent_at IS NULL')->where('attempts < ?', self::MAX_ATTEMPTS)
            ->order('message_id ASC')->limit(self::BATCH));
        if (!$messages) {
            $this->cleanUp();
            return 0;
        }
        $devices = $this->devices->all();
        $this->access->reset();
        foreach ($messages as $message) {
            $error = null;
            try {
                $this->send($message, $devices);
            } catch (\Throwable $e) {
                $error = mb_substr($e->getMessage(), 0, 255);
                $this->logger->warning('MageDock notification ' . $message['message_id'] . ' not sent: ' . $error);
            }
            $c->update($table, [
                'attempts' => (int) $message['attempts'] + 1,
                'error' => $error,
                'sent_at' => $error === null ? $this->dateTime->gmtDate() : null,
            ], ['message_id = ?' => $message['message_id']]);
        }
        $this->cleanUp();
        return count($messages);
    }

    /**
     * Push one message to one device now (the app's "Send Test Notification").
     *
     * @return array{ok: bool, gone?: bool, error?: string}
     */
    public function sendNow(array $device, string $title, string $body, array $data = []): array
    {
        $result = $this->relay->push([$device['token']], $title, $body, $data + $this->baseData(null), $this->threadId())[$device['token']]
            ?? ['ok' => false, 'error' => 'no answer'];
        $this->record([$device['token'] => $device], [$device['token'] => $result]);
        return $result;
    }

    private function send(array $message, array $devices): void
    {
        $storeId = $message['store_id'] !== null ? (int) $message['store_id'] : null;
        $targets = [];
        foreach ($devices as $device) {
            if (!$device['relay_registered'] || !in_array($message['event'], $device['events'], true)) {
                continue;
            }
            if ($storeId !== null && $device['store_ids'] && !in_array($storeId, $device['store_ids'], true)) {
                continue;
            }
            if (!$this->access->canReceive($device, $message['event'])) {
                continue;
            }
            $targets[$device['token']] = $device;
        }
        $data = $this->baseData($storeId) + ['event' => $message['event']] + ($message['route'] ? ['route' => $message['route']] : []);
        foreach (array_chunk($targets, 100, true) as $chunk) {
            $results = $this->relay->push(array_keys($chunk), $message['title'], $message['body'], $data, $this->threadId());
            $this->record($chunk, $results);
        }
    }

    /**
     * Last result per device; tokens the relay reports as gone are deleted.
     */
    private function record(array $devices, array $results): void
    {
        $gone = [];
        foreach ($devices as $token => $device) {
            $result = $results[$token] ?? null;
            if (!$result) {
                continue;
            }
            if (!empty($result['gone'])) {
                $gone[] = $device['device_id'];
                continue;
            }
            $this->devices->update($device['device_id'], $result['ok']
                ? ['last_sent_at' => $this->dateTime->gmtDate(), 'last_error' => null]
                : ['last_error' => mb_substr((string) ($result['error'] ?? 'failed'), 0, 255)]);
        }
        $this->devices->delete($gone);
    }

    /**
     * What the app needs to open the right store profile: the store's base URL and its admin hint.
     */
    private function baseData(?int $storeId): array
    {
        $store = $this->storeManager->getStore($storeId ?? $this->storeManager->getDefaultStoreView()->getId());
        return [
            'store_url' => rtrim((string) $store->getBaseUrl(\Magento\Framework\UrlInterface::URL_TYPE_WEB, true), '/'),
            'store_view' => (string) $store->getName(),
        ];
    }

    private function threadId(): string
    {
        $default = $this->storeManager->getDefaultStoreView();
        return substr(sha1((string) $default->getBaseUrl()), 0, 16);
    }

    private function cleanUp(): void
    {
        $c = $this->resource->getConnection();
        $c->delete($this->resource->getTableName('magedock_notification_queue'), [
            'created_at < ?' => $this->dateTime->gmtDate('Y-m-d H:i:s', time() - 7 * 86400),
        ]);
    }
}
