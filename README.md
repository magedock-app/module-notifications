# magedock/module-notifications

Push notifications on the admin's phone for new orders, new customer accounts and new reviews. Each device picks its events and store views. The store sends them through the MageDock relay (relay.magedock.app), which holds the Apple and Google push keys; the relay gets the notification text and the device tokens, nothing else. Turn it off or change what is shown under Stores > Configuration > MageDock > Push Notifications.

Part of [MageDock](https://magedock.app), the admin app for Magento 2 stores on iOS and
Android. The app works with Magento's own API; these modules add what that API is missing.

It needs `magedock/module-core`, which Composer installs with it.

## Install

```bash
composer require magedock/module-notifications
bin/magento setup:upgrade
```

Or every MageDock module at once: `composer require magedock/magedock`.

Tested with Magento Open Source 2.4.9 on PHP 8.4 (PHP 8.2 to 8.4 supported). Access follows the store's ACL: give the admin role
or integration the resources under "MageDock App".

## License

[OSL-3.0](LICENSE.txt)
