<?php
declare(strict_types=1);

namespace MageDock\Config\Model;

use MageDock\Core\Api\ExtensionInterface;

/**
 * What MageDock_Config adds to the app: Stores > Settings > Configuration.
 */
class Extension implements ExtensionInterface
{
    public function getCode(): string
    {
        return 'config';
    }

    public function getModuleName(): string
    {
        return 'MageDock_Config';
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
        return [
            'title' => 'Configuration',
            'menu' => [
                [
                    'id' => 'config',
                    // Same section/group ids as the app's src/features/registry.ts and
                    // the admin menu id from docs/admin-layout.
                    'section' => 'stores',
                    'group' => 'groupSettings',
                    'after' => 'allStores',
                    'admin_menu_id' => 'Magento_Config::system_config',
                    'title' => 'Configuration',
                    'icon' => ['ios' => 'gearshape', 'android' => 'settings'],
                    'screen' => 'config.sections',
                ],
            ],
            'screens' => [
                'config.sections' => [
                    'type' => 'list',
                    'title' => 'Configuration',
                    'load' => 'config.sections',
                    // Tapping an item opens this screen with the item's id as :sectionId.
                    'item_screen' => 'config.section',
                    'item_param' => 'sectionId',
                ],
                'config.section' => [
                    'type' => 'form',
                    'load' => 'config.section',
                    'scoped' => true,
                    'actions' => ['save' => 'config.save'],
                ],
            ],
            'endpoints' => [
                'config.sections' => [
                    'method' => 'GET',
                    'path' => '/V1/magedock/config/sections',
                    'acl' => 'MageDock_Config::config',
                ],
                'config.section' => [
                    'method' => 'GET',
                    'path' => '/V1/magedock/config/sections/:sectionId',
                    'query' => ['scope', 'scopeId'],
                    'acl' => 'MageDock_Config::config',
                ],
                'config.save' => [
                    'method' => 'PUT',
                    'path' => '/V1/magedock/config/section',
                    'body' => ['sectionId', 'values', 'inherit', 'scope', 'scopeId'],
                    'acl' => 'MageDock_Config::config_save',
                ],
            ],
        ];
    }
}
