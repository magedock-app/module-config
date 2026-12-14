<?php
declare(strict_types=1);

namespace MageDock\Config\Model;

use MageDock\Config\Api\ConfigManagementInterface;
use MageDock\Core\Api\Data\ResultInterface;
use MageDock\Core\Model\Result;
use Magento\Config\Model\Config\Factory as ConfigFactory;
use Magento\Config\Model\Config\Reader\Source\Deployed\SettingChecker;
use Magento\Config\Model\Config\Structure;
use Magento\Config\Model\Config\Structure\Element\Field;
use Magento\Config\Model\Config\Structure\Element\Group;
use Magento\Config\Model\Config\Structure\Element\Section;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\InputException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Stores > Configuration, read and written through the same models the admin uses:
 * Structure (system.xml) for the form, Config::getConfigDataValue() for values and
 * inheritance, Config::save() for backend models, validation and the
 * admin_system_config_changed_section_* event.
 */
class ConfigManagement implements ConfigManagementInterface
{
    /** Field types the app can render. Others come back with "supported": false. */
    private const SUPPORTED_TYPES = ['text', 'textarea', 'select', 'multiselect', 'allowspecific', 'obscure', 'password', 'label'];

    /** Backend models whose value isn't a plain string (serialized grids and the like). */
    private const UNSUPPORTED_BACKENDS = [
        \Magento\Config\Model\Config\Backend\Serialized::class,
        \Magento\Config\Model\Config\Backend\Serialized\ArraySerialized::class,
        \Magento\Config\Model\Config\Backend\File::class,
        \Magento\Config\Model\Config\Backend\Image::class,
    ];

    private const SECRET_TYPES = ['obscure', 'password'];
    private const SECRET_PLACEHOLDER = '******';

    public function __construct(
        private readonly Structure $structure,
        private readonly ConfigFactory $configFactory,
        private readonly StoreManagerInterface $storeManager,
        private readonly SettingChecker $settingChecker
    ) {
    }

    /**
     * @inheritdoc
     */
    public function getSections(): ResultInterface
    {
        $tabs = [];
        foreach ($this->structure->getTabs() as $tab) {
            $sections = [];
            foreach ($tab->getChildren() as $section) {
                /** @var Section $section */
                if (!$section->isAllowed()) {
                    continue;
                }
                $sections[] = ['id' => $section->getId(), 'label' => (string) $section->getLabel()];
            }
            if ($sections) {
                $tabs[] = ['id' => $tab->getId(), 'label' => (string) $tab->getLabel(), 'sections' => $sections];
            }
        }
        return new Result(['tabs' => $tabs]);
    }

    /**
     * @inheritdoc
     */
    public function getSection(string $sectionId, string $scope = 'default', int $scopeId = 0): ResultInterface
    {
        return new Result($this->buildSection($sectionId, $scope, $scopeId));
    }

    private function buildSection(string $sectionId, string $scope, int $scopeId): array
    {
        [$scopeType, $scopeId, $scopeCode] = $this->resolveScope($scope, $scopeId);
        $section = $this->loadSection($sectionId, $scopeType);
        $config = $this->createConfig($sectionId, $scopeType, $scopeId);

        $groups = [];
        foreach ($section->getChildren() as $group) {
            if ($group instanceof Group) {
                $groups[] = $this->describeGroup($group, $config, $scopeType, $scopeCode);
            }
        }

        return [
            'id' => $section->getId(),
            'label' => (string) $section->getLabel(),
            'scope' => ['type' => $scopeType, 'id' => $scopeId, 'code' => $scopeCode],
            'groups' => array_values(array_filter($groups)),
        ];
    }

    /**
     * @inheritdoc
     */
    public function saveSection(
        string $sectionId,
        $values = [],
        array $inherit = [],
        string $scope = 'default',
        int $scopeId = 0
    ): ResultInterface {
        if (!is_array($values)) {
            throw new InputException(__('"values" must be an object of field path => value.'));
        }
        [$scopeType, $scopeId, $scopeCode] = $this->resolveScope($scope, $scopeId);
        $this->loadSection($sectionId, $scopeType);

        $groups = [];
        foreach ($values as $path => $value) {
            $field = $this->requireField((string) $path, $sectionId, $scopeType, $scopeCode);
            if (in_array($field->getType(), self::SECRET_TYPES, true) && $value === self::SECRET_PLACEHOLDER) {
                continue;
            }
            $this->setGroupValue($groups, (string) $path, ['value' => $value]);
        }
        foreach ($inherit as $path) {
            $this->requireField((string) $path, $sectionId, $scopeType, $scopeCode);
            $this->setGroupValue($groups, (string) $path, ['inherit' => 1]);
        }

        if ($groups) {
            $config = $this->configFactory->create(['data' => [
                'section' => $sectionId,
                'website' => $scopeType === 'websites' ? (string) $scopeId : '',
                'store' => $scopeType === 'stores' ? (string) $scopeId : '',
                'groups' => $groups,
            ]]);
            $config->save();
        }

        return $this->getSection($sectionId, $scopeType, $scopeId);
    }

    /**
     * [scope type, scope id, scope code] for default / websites / stores.
     */
    private function resolveScope(string $scope, int $scopeId): array
    {
        switch ($scope) {
            case 'default':
                return ['default', 0, null];
            case 'websites':
            case 'website':
                $website = $this->storeManager->getWebsite($scopeId);
                return ['websites', (int) $website->getId(), $website->getCode()];
            case 'stores':
            case 'store':
                $store = $this->storeManager->getStore($scopeId);
                return ['stores', (int) $store->getId(), $store->getCode()];
        }
        throw new InputException(__('Scope must be default, websites or stores.'));
    }

    /**
     * Structure elements know scopes as default / website / store.
     */
    private function elementScope(string $scopeType): string
    {
        return ['default' => 'default', 'websites' => 'website', 'stores' => 'store'][$scopeType];
    }

    private function loadSection(string $sectionId, string $scopeType): Section
    {
        $section = $this->structure->getElement($sectionId);
        // Unknown ids come back as an empty placeholder without a tab.
        if (!$section instanceof Section || empty($section->getData()['tab'])) {
            throw new NoSuchEntityException(__('Configuration section "%1" doesn\'t exist.', $sectionId));
        }
        if (!$section->isAllowed()) {
            throw new AuthorizationException(__('You may not open configuration section "%1".', $sectionId));
        }
        // Visibility (showInDefault/Website/Store) of the section and everything below it.
        $section->setData($section->getData(), $this->elementScope($scopeType));
        if (!$section->isVisible()) {
            throw new NoSuchEntityException(__('Section "%1" has nothing to set in this scope.', $sectionId));
        }
        return $section;
    }

    private function createConfig(string $sectionId, string $scopeType, int $scopeId): \Magento\Config\Model\Config
    {
        return $this->configFactory->create(['data' => [
            'section' => $sectionId,
            'website' => $scopeType === 'websites' ? (string) $scopeId : '',
            'store' => $scopeType === 'stores' ? (string) $scopeId : '',
        ]]);
    }

    private function describeGroup(
        Group $group,
        \Magento\Config\Model\Config $config,
        string $scopeType,
        ?string $scopeCode
    ): ?array {
        $fields = [];
        $groups = [];
        foreach ($group->getChildren() as $child) {
            if ($child instanceof Field) {
                $fields[] = $this->describeField($child, $config, $scopeType, $scopeCode);
            } elseif ($child instanceof Group) {
                $nested = $this->describeGroup($child, $config, $scopeType, $scopeCode);
                if ($nested) {
                    $groups[] = $nested;
                }
            }
        }
        if (!$fields && !$groups) {
            return null;
        }
        return [
            'id' => $group->getPath(),
            'label' => (string) $group->getLabel(),
            'comment' => $this->plain($group->getComment()),
            'fields' => $fields,
            'groups' => $groups,
        ];
    }

    private function describeField(
        Field $field,
        \Magento\Config\Model\Config $config,
        string $scopeType,
        ?string $scopeCode
    ): array {
        $path = $field->getPath();
        $configPath = $field->getConfigPath() ?: $path;
        $type = (string) $field->getType();
        $inherited = null;
        $value = $config->getConfigDataValue($configPath, $inherited);
        $secret = in_array($type, self::SECRET_TYPES, true);

        $supported = in_array($type, self::SUPPORTED_TYPES, true)
            && !$this->hasUnsupportedBackend($field);
        $options = null;
        if (in_array($type, ['select', 'multiselect', 'allowspecific'], true)) {
            $options = $field->hasOptions() ? $this->normalizeOptions($field->getOptions()) : null;
            $supported = $supported && $options !== null;
        }

        if ($secret) {
            $out = null;
        } elseif ($type === 'multiselect') {
            $out = ($value === null || $value === '') ? [] : explode(',', (string) $value);
        } else {
            $out = is_scalar($value) || $value === null ? $value : null;
        }

        return [
            'id' => $path,
            'config_path' => $configPath,
            'label' => (string) $field->getLabel(),
            'type' => $type,
            'supported' => $supported,
            'value' => $out,
            'has_value' => $value !== null && $value !== '',
            'options' => $options,
            'comment' => $this->plain($field->getComment(is_scalar($value) ? (string) $value : '')),
            'tooltip' => $this->plain($field->getTooltip()),
            'scope_label' => $field->showInStore() ? 'store_view' : ($field->showInWebsite() ? 'website' : 'global'),
            'required' => str_contains((string) $field->getValidation(), 'required-entry'),
            'validation' => $field->getValidation() ?: null,
            'locked' => $this->settingChecker->isReadOnly($configPath, $scopeType, $scopeCode),
            'inherit' => $this->describeInherit($field, $scopeType, (bool) $inherited),
            'depends' => $this->describeDepends($field),
        ];
    }

    private function hasUnsupportedBackend(Field $field): bool
    {
        $class = ltrim((string) ($field->getData()['backend_model'] ?? ''), '\\');
        if ($class === '') {
            return false;
        }
        foreach (self::UNSUPPORTED_BACKENDS as $unsupported) {
            if ($class === $unsupported || is_subclass_of($class, $unsupported)) {
                return true;
            }
        }
        return false;
    }

    private function describeInherit(Field $field, string $scopeType, bool $inherited): ?array
    {
        if ($scopeType === 'default') {
            return $field->canRestore() ? ['label' => 'Use system value', 'active' => $inherited] : null;
        }
        if ($scopeType === 'websites') {
            return $field->showInDefault() ? ['label' => 'Use Default Value', 'active' => $inherited] : null;
        }
        return $field->showInWebsite()
            ? ['label' => 'Use Website', 'active' => $inherited]
            : ($field->showInDefault() ? ['label' => 'Use Default Value', 'active' => $inherited] : null);
    }

    /**
     * "Show only when field X has value Y" rules, as field paths in this section.
     */
    private function describeDepends(Field $field): array
    {
        $rules = [];
        foreach ($field->getData()['depends']['fields'] ?? [] as $dep) {
            $rules[] = [
                'field' => isset($dep['dependPath']) ? implode('/', $dep['dependPath']) : ($dep['id'] ?? ''),
                'values' => isset($dep['separator'])
                    ? explode($dep['separator'], (string) ($dep['value'] ?? ''))
                    : [(string) ($dep['value'] ?? '')],
                'negative' => !empty($dep['negative']),
            ];
        }
        return $rules;
    }

    private function normalizeOptions(array $options): array
    {
        $out = [];
        foreach ($options as $key => $option) {
            if (!is_array($option)) {
                // Plain value => label source models.
                $out[] = ['value' => (string) $key, 'label' => (string) $option];
            } elseif (is_array($option['value'] ?? null)) {
                $out[] = ['label' => (string) ($option['label'] ?? ''), 'options' => $this->normalizeOptions($option['value'])];
            } else {
                $out[] = ['value' => (string) ($option['value'] ?? ''), 'label' => (string) ($option['label'] ?? '')];
            }
        }
        return $out;
    }

    private function requireField(string $path, string $sectionId, string $scopeType, ?string $scopeCode): Field
    {
        $parts = explode('/', $path);
        if (count($parts) < 3 || $parts[0] !== $sectionId) {
            throw new InputException(__('"%1" is not a field of section "%2".', $path, $sectionId));
        }
        $field = $this->structure->getElementByPathParts($parts);
        if (!$field instanceof Field) {
            throw new InputException(__('"%1" is not a field of section "%2".', $path, $sectionId));
        }
        $field->setData($field->getData(), $this->elementScope($scopeType));
        if (!$field->isVisible()) {
            throw new InputException(__('"%1" can\'t be set in this scope.', $path));
        }
        $configPath = $field->getConfigPath() ?: $path;
        if ($this->settingChecker->isReadOnly($configPath, $scopeType, $scopeCode)) {
            throw new InputException(__('"%1" is locked in app/etc/env.php or config.php.', $path));
        }
        return $field;
    }

    /**
     * groups[g][groups][sub][fields][f] = $data, the shape the admin form posts.
     */
    private function setGroupValue(array &$groups, string $path, array $data): void
    {
        $parts = explode('/', $path);
        array_shift($parts);
        $fieldId = array_pop($parts);
        $ref = &$groups[array_shift($parts)];
        foreach ($parts as $groupId) {
            $ref = &$ref['groups'][$groupId];
        }
        $ref['fields'][$fieldId] = $data;
    }

    private function plain($text): ?string
    {
        $text = trim(strip_tags((string) $text));
        return $text === '' ? null : $text;
    }
}
