<?php
declare(strict_types=1);

namespace MageDock\Notifications\Api;

use MageDock\Core\Api\Data\ResultInterface;

/**
 * Devices of the MageDock app that get push notifications. A device belongs to the admin user or
 * integration whose token registered it; events are only sent while that user may see them.
 */
interface DeviceManagementInterface
{
    /**
     * Settings form of this device (events, store views). Unknown token: the form for a new registration.
     *
     * @param string $token
     * @return \MageDock\Core\Api\Data\ResultInterface
     */
    public function getDevice(string $token): ResultInterface;

    /**
     * Register or refresh this device; called by the app on every start with its current push token.
     *
     * @param string $token
     * @param string $platform ios or android
     * @param string $environment production or sandbox
     * @param string $label device name, e.g. "Pieter's iPhone"
     * @param string|null $previousToken token this one replaces after the OS rotated it
     * @return \MageDock\Core\Api\Data\ResultInterface
     */
    public function register(
        string $token,
        string $platform,
        string $environment = 'production',
        string $label = '',
        ?string $previousToken = null
    ): ResultInterface;

    /**
     * @param string $token
     * @param mixed $values events (codes), store_ids (empty = all), label
     * @return \MageDock\Core\Api\Data\ResultInterface
     */
    public function save(string $token, $values): ResultInterface;

    /**
     * @param string $token
     * @return \MageDock\Core\Api\Data\ResultInterface
     */
    public function remove(string $token): ResultInterface;

    /**
     * Send a test notification to this device right away.
     *
     * @param string $token
     * @return \MageDock\Core\Api\Data\ResultInterface
     */
    public function test(string $token): ResultInterface;

    /**
     * All registered devices (MageDock_Notifications::manage).
     *
     * @param int $page
     * @param int $pageSize
     * @param string $sort
     * @param string $dir
     * @param string $search
     * @param string $filters
     * @return \MageDock\Core\Api\Data\ResultInterface
     */
    public function getList(
        int $page = 1,
        int $pageSize = 20,
        string $sort = '',
        string $dir = '',
        string $search = '',
        string $filters = ''
    ): ResultInterface;

    /**
     * @param int[] $ids
     * @return \MageDock\Core\Api\Data\ResultInterface
     */
    public function delete(array $ids): ResultInterface;
}
