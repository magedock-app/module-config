<?php
declare(strict_types=1);

namespace MageDock\Config\Api;

/**
 * Stores > Configuration over REST, with the admin's own structure (system.xml), scopes,
 * backend models and section ACL.
 *
 * @api
 */
interface ConfigManagementInterface
{
    /**
     * Tabs and sections the caller may open (GET /V1/magedock/config/sections).
     *
     * @return \MageDock\Core\Api\Data\ResultInterface
     */
    public function getSections(): \MageDock\Core\Api\Data\ResultInterface;

    /**
     * One section as a MageDock form: groups, fields, values for the scope
     * (GET /V1/magedock/config/sections/:sectionId?scope=websites&scopeId=1).
     *
     * @param string $sectionId
     * @param string $scope default, websites or stores
     * @param int $scopeId
     * @return \MageDock\Core\Api\Data\ResultInterface
     */
    public function getSection(string $sectionId, string $scope = 'default', int $scopeId = 0): \MageDock\Core\Api\Data\ResultInterface;

    /**
     * Save changed fields of one section, the way the admin's Save Config does.
     *
     * @param string $sectionId
     * @param mixed $values field path => new value ("web/seo/use_rewrites" => "1")
     * @param string[] $inherit field paths to set back to "Use Default"/"Use Website"
     * @param string $scope default, websites or stores
     * @param int $scopeId
     * @return \MageDock\Core\Api\Data\ResultInterface the section as getSection() returns it after saving
     */
    public function saveSection(
        string $sectionId,
        $values = [],
        array $inherit = [],
        string $scope = 'default',
        int $scopeId = 0
    ): \MageDock\Core\Api\Data\ResultInterface;
}
