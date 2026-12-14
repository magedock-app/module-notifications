<?php
declare(strict_types=1);

namespace MageDock\Notifications\Model;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\FlagManager;

/**
 * Talks to the MageDock push relay. On first use the store asks the relay for a store key, kept
 * encrypted in the flag table; the relay only pushes to tokens registered with that same key.
 */
class Relay
{
    private const FLAG = 'magedock_notifications_relay';

    private ?Client $client = null;

    public function __construct(
        private readonly Settings $settings,
        private readonly FlagManager $flagManager,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    public function registerDevice(string $token, string $platform, string $environment): void
    {
        $this->call('POST', '/v1/devices', ['token' => $token, 'platform' => $platform, 'environment' => $environment]);
    }

    public function removeDevice(string $token): void
    {
        $this->call('DELETE', '/v1/devices/' . rawurlencode($token), null, [404]);
    }

    /**
     * @param string[] $tokens at most 100
     * @param array<string, string> $data
     * @return array<string, array{ok: bool, gone?: bool, error?: string}> by token
     */
    public function push(array $tokens, string $title, string $body, array $data, ?string $threadId = null): array
    {
        $response = $this->call('POST', '/v1/push', array_filter([
            'tokens' => array_values($tokens),
            'title' => $title,
            'body' => $body,
            'data' => $data ?: null,
            'thread_id' => $threadId,
        ], static fn ($v) => $v !== null));
        $results = [];
        foreach ($response['results'] ?? [] as $result) {
            $results[$result['token']] = $result;
        }
        return $results;
    }

    /**
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, ?array $json, array $okStatuses = [], bool $retried = false): array
    {
        $relay = $this->relay();
        try {
            $response = $this->client()->request($method, $relay['url'] . $path, array_filter([
                'headers' => ['Authorization' => 'Bearer ' . $relay['key'], 'Accept' => 'application/json'],
                'json' => $json,
            ], static fn ($v) => $v !== null));
        } catch (GuzzleException $e) {
            throw new LocalizedException(__('The MageDock relay can\'t be reached: %1', $e->getMessage()));
        }
        $status = $response->getStatusCode();
        $data = json_decode((string) $response->getBody(), true) ?: [];
        if ($status === 401 && !$retried) {
            // The relay forgot this store (or the key was removed there): register again once.
            $this->flagManager->deleteFlag(self::FLAG);
            return $this->call($method, $path, $json, $okStatuses, true);
        }
        if ($status >= 300 && !in_array($status, $okStatuses, true)) {
            throw new LocalizedException(__('The MageDock relay answered %1: %2', $status, $data['error'] ?? ''));
        }
        return $data;
    }

    /**
     * @return array{url: string, key: string}
     */
    private function relay(): array
    {
        $url = $this->settings->relayUrl();
        $flag = $this->flagManager->getFlagData(self::FLAG);
        if (is_array($flag) && ($flag['url'] ?? '') === $url && !empty($flag['key'])) {
            return ['url' => $url, 'key' => $this->encryptor->decrypt($flag['key'])];
        }
        try {
            $response = $this->client()->request('POST', $url . '/v1/stores');
        } catch (GuzzleException $e) {
            throw new LocalizedException(__('The MageDock relay can\'t be reached: %1', $e->getMessage()));
        }
        $data = json_decode((string) $response->getBody(), true) ?: [];
        if ($response->getStatusCode() !== 201 || empty($data['key'])) {
            throw new LocalizedException(__('The MageDock relay answered %1: %2', $response->getStatusCode(), $data['error'] ?? ''));
        }
        $this->flagManager->saveFlag(self::FLAG, [
            'url' => $url, 'store_id' => $data['store_id'], 'key' => $this->encryptor->encrypt($data['key']),
        ]);
        return ['url' => $url, 'key' => $data['key']];
    }

    private function client(): Client
    {
        return $this->client ??= new Client(['timeout' => 20, 'connect_timeout' => 5, 'http_errors' => false]);
    }
}
