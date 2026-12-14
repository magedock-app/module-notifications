<?php
/**
 * MageDock_Notifications: Push notifications through the MageDock relay for the MageDock app.
 */
declare(strict_types=1);

use Magento\Framework\Component\ComponentRegistrar;

ComponentRegistrar::register(ComponentRegistrar::MODULE, 'MageDock_Notifications', __DIR__);
