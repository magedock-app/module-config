# magedock/module-config

Stores > Configuration in the app: sections, groups, fields and values per scope (default, website, store view), and saving them, as far as the user's ACL allows.

Part of [MageDock](https://magedock.app), the admin app for Magento 2 stores on iOS and
Android. The app works with Magento's own API; these modules add what that API is missing.

It needs `magedock/module-core`, which Composer installs with it.

## Install

```bash
composer require magedock/module-config
bin/magento setup:upgrade
```

Or every MageDock module at once: `composer require magedock/magedock`.

Tested with Magento Open Source 2.4.9 on PHP 8.4 (PHP 8.2 to 8.5 supported). Access follows the store's ACL: give the admin role
or integration the resources under "MageDock App".

## License

[OSL-3.0](LICENSE.txt)
