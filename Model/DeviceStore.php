<?php
declare(strict_types=1);

namespace MageDock\Notifications\Model;

use Magento\Framework\App\ResourceConnection;

/**
 * Rows of magedock_notification_device. events/store_ids are JSON in the table and arrays here.
 */
class DeviceStore
{
    private const TABLE = 'magedock_notification_device';

    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    public function byToken(string $token): ?array
    {
        $c = $this->resource->getConnection();
        $row = $c->fetchRow($c->select()->from($this->table())->where('token_hash = ?', self::hash($token)));
        return $row ? $this->decode($row) : null;
    }

    /**
     * @return array<int, array> all devices, newest first
     */
    public function all(): array
    {
        $c = $this->resource->getConnection();
        return array_map([$this, 'decode'], $c->fetchAll($c->select()->from($this->table())->order('device_id DESC')));
    }

    public function insert(array $data): int
    {
        $c = $this->resource->getConnection();
        $c->insert($this->table(), $this->encode($data));
        return (int) $c->lastInsertId($this->table());
    }

    public function update(int $deviceId, array $data): void
    {
        $this->resource->getConnection()->update($this->table(), $this->encode($data), ['device_id = ?' => $deviceId]);
    }

    /**
     * @param int[] $ids
     */
    public function delete(array $ids): int
    {
        return $ids ? $this->resource->getConnection()->delete($this->table(), ['device_id IN (?)' => $ids]) : 0;
    }

    private function table(): string
    {
        return $this->resource->getTableName(self::TABLE);
    }

    private function encode(array $data): array
    {
        foreach (['events', 'store_ids'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = $data[$key] === null ? null : json_encode(array_values($data[$key]));
            }
        }
        if (isset($data['token'])) {
            $data['token_hash'] = self::hash($data['token']);
        }
        return $data;
    }

    private function decode(array $row): array
    {
        $row['device_id'] = (int) $row['device_id'];
        $row['user_type'] = (int) $row['user_type'];
        $row['user_id'] = (int) $row['user_id'];
        $row['events'] = $row['events'] !== null ? (json_decode($row['events'], true) ?: []) : [];
        $row['store_ids'] = $row['store_ids'] !== null ? array_map('intval', json_decode($row['store_ids'], true) ?: []) : [];
        return $row;
    }
}
