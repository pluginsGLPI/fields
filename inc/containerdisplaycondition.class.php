<?php

/**
 * -------------------------------------------------------------------------
 * Fields plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of Fields.
 *
 * Fields is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 2 of the License, or
 * (at your option) any later version.
 *
 * Fields is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Fields. If not, see <http://www.gnu.org/licenses/>.
 * -------------------------------------------------------------------------
 * @copyright Copyright (C) 2013-2023 by Fields plugin team.
 * @license   GPLv2 https://www.gnu.org/licenses/gpl-2.0.html
 * @link      https://github.com/pluginsGLPI/fields
 * -------------------------------------------------------------------------
 */
use Glpi\Application\View\TemplateRenderer;
use Glpi\Features\Clonable;

class PluginFieldsContainerDisplayCondition extends CommonDBChild
{
    use Clonable;

    public static $itemtype = PluginFieldsContainer::class;

    public static $items_id = 'plugin_fields_containers_id';

    public const SHOW_CONDITION_EQ        = 1;

    public const SHOW_CONDITION_NE        = 2;

    public const SHOW_CONDITION_LT        = 3;

    public const SHOW_CONDITION_GT        = 4;

    public const SHOW_CONDITION_REGEX     = 5;

    public const SHOW_CONDITION_UNDER     = 6;

    public const SHOW_CONDITION_NOT_UNDER = 7;

    /**
     * Install or update plugin base data.
     *
     * @param Migration $migration Migration instance
     * @param string    $version   Plugin current version
     *
     * @return boolean
     */
    public static function installBaseData(Migration $migration, $version)
    {
        /** @var DBmysql $DB */
        global $DB;
        $default_charset   = DBConnection::getDefaultCharset();
        $default_collation = DBConnection::getDefaultCollation();
        $default_key_sign  = DBConnection::getDefaultPrimaryKeySignOption();
        $table             = self::getTable();

        if (!$DB->tableExists($table)) {
            $migration->displayMessage(sprintf(__('Installing %s'), $table));
            $query = "CREATE TABLE IF NOT EXISTS `{$table}` (
                  `id`                                INT            {$default_key_sign} NOT NULL auto_increment,
                  `plugin_fields_containers_id`       INT            {$default_key_sign} NOT NULL DEFAULT '0',
                  `itemtype`                          VARCHAR(100)   DEFAULT NULL,
                  `search_option`                            VARCHAR(255)   DEFAULT NULL,
                  `condition`                         VARCHAR(255)   DEFAULT NULL,
                  `value`                             VARCHAR(255)   DEFAULT NULL,
                  `is_visible`                        TINYINT        NOT NULL DEFAULT '0',
                  PRIMARY KEY                         (`id`),
                  KEY `plugin_fields_containers_id_itemtype`       (`plugin_fields_containers_id`, `itemtype`)
               ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC;";
            $DB->doQuery($query);
        }

        return true;
    }

    /**
     * Get display condition comparison operators.
     *
     *
     */
    private static function getComparisonOperators(
        bool $only_simple_conditions = false,
        bool $with_treedropdown_conditions = false,
    ): array {
        $conditions = [
            self::SHOW_CONDITION_EQ => '=',
            self::SHOW_CONDITION_NE => '≠',
        ];

        if ($with_treedropdown_conditions) {
            $conditions[self::SHOW_CONDITION_UNDER]     = __('under', 'fields');
            $conditions[self::SHOW_CONDITION_NOT_UNDER] = __('not under', 'fields');
        }

        if (!$only_simple_conditions) {
            $conditions[self::SHOW_CONDITION_LT]    = '<';
            $conditions[self::SHOW_CONDITION_GT]    = '>';
            $conditions[self::SHOW_CONDITION_REGEX] = __('regular expression matches', 'fields');
        }

        return $conditions;
    }

    public static function getConditionName($condition)
    {
        switch ($condition) {
            case self::SHOW_CONDITION_EQ:
                echo '=';
                break;
            case self::SHOW_CONDITION_NE:
                echo '≠';
                break;
            case self::SHOW_CONDITION_LT:
                echo '<';
                break;
            case self::SHOW_CONDITION_GT:
                echo '>';
                break;
            case self::SHOW_CONDITION_REGEX:
                echo __('regular expression matches', 'fields');
                break;
            case self::SHOW_CONDITION_UNDER:
                echo __('under', 'fields');
                break;
            case self::SHOW_CONDITION_NOT_UNDER:
                echo __('not under', 'fields');
                break;
        }
    }

    public static function uninstall()
    {
        /** @var DBmysql $DB */
        global $DB;
        $DB->doQuery('DROP TABLE IF EXISTS `' . self::getTable() . '`');

        return true;
    }

    public static function getTypeName($nb = 0)
    {
        return _n('Condition to hide block', 'Conditions to hide block', $nb, 'fields');
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!($item instanceof CommonDBTM)) {
            return '';
        }

        return self::createTabEntry(
            self::getTypeName(Session::getPluralNumber()),
            countElementsInTable(self::getTable(), ['plugin_fields_containers_id' => $item->getID()]),
            null,
            'ti ti-eye-off',
        );
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($item instanceof PluginFieldsContainer) {
            self::showForTabContainer($item);

            return true;
        }

        return false;
    }

    public static function getDisplayConditionForContainer(int $container_id): array
    {
        /** @var DBmysql $DB */
        global $DB;
        $iterator = $DB->request([
            'SELECT' => [
                self::getTable() . '.*',
            ],
            'FROM'  => self::getTable(),
            'WHERE' => [
                'plugin_fields_containers_id' => $container_id,
            ],
        ]);

        $conditions = [];
        foreach ($iterator as $data) {
            $conditions[] = $data;
        }

        return $conditions;
    }

    public function getItemtypesForContainer(int $container_id): array
    {
        /** @var DBmysql $DB */
        global $DB;

        $results = [];

        $iterator = $DB->request([
            'SELECT' => ['itemtypes'],
            'FROM'   => PluginFieldsContainer::getTable(),
            'WHERE'  => [
                'id' => $container_id,
            ],
        ]);

        if (count($iterator) > 0) {
            $itemtypes = $iterator->current()['itemtypes'];
            $itemtypes = importArrayFromDB($itemtypes);
            foreach ($itemtypes as $itemtype) {
                $results[$itemtype] = $itemtype::getTypeName();
            }
        }

        return $results;
    }

    public static function getFieldName($so_id, $itemtype)
    {
        if (str_starts_with((string) $so_id, 'field_')) {
            $field_id = (int) substr((string) $so_id, strlen('field_'));
            $field    = new PluginFieldsField();
            if ($field->getFromDB($field_id)) {
                echo PluginFieldsLabelTranslation::getLabelFor($field->fields + ['itemtype' => PluginFieldsField::class]);
            }

            return;
        }

        echo Search::getOptions($itemtype)[$so_id]['name'];
    }

    public static function showItemtypeFieldForm($itemtype)
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $rand = mt_rand();

        $out = Dropdown::showFromArray('search_option', self::getGroupedSearchOptions($itemtype), ['display_emptychoice' => true, 'display' => false, 'rand' => $rand]);

        $out .= Ajax::updateItemOnSelectEvent(
            'dropdown_search_option' . $rand,
            'results_condition',
            $CFG_GLPI['root_doc'] . '/plugins/fields/ajax/container_display_condition.php',
            [
                'search_option_id' => '__VALUE__',
                'itemtype'         => $itemtype,
                'action'           => 'get_condition_switch_so',
            ],
        );

        echo $out;
    }

    public static function showSearchOptionCondition($searchoption_id, $itemtype, ?string $condition = null, ?string $value = null)
    {
        if (str_starts_with((string) $searchoption_id, 'field_')) {
            $field_id  = (int) substr((string) $searchoption_id, strlen('field_'));
            $field_obj = new PluginFieldsField();

            $twig_params = [
                'rand'            => random_int(0, mt_getrandmax()),
                'is_dropdown'     => false,
                'is_specific'     => false,
                'is_list_values'  => false,
                'condition'       => $condition,
                'value'           => $value,
                'list_conditions' => self::getComparisonOperators(),
            ];

            if ($field_obj->getFromDB($field_id)) {
                $field_type       = $field_obj->fields['type'];
                $dropdown_matches = [];

                if ($field_type === 'dropdown') {
                    // Plugin's own managed dropdown (flat list, not a tree).
                    $twig_params['is_dropdown']       = true;
                    $twig_params['dropdown_itemtype']  = PluginFieldsDropdown::getClassname($field_obj->fields['name']);
                    $twig_params['dropdown_option']    = [];
                    $twig_params['list_conditions']    = self::getComparisonOperators(true, false);
                } elseif (
                    preg_match('/^dropdown-(?<class>.+)$/i', (string) $field_type, $dropdown_matches)
                    && class_exists($dropdown_matches['class'])
                ) {
                    // Linked to a real GLPI itemtype's own dropdown.
                    $twig_params['is_dropdown']       = true;
                    $twig_params['dropdown_itemtype']  = $dropdown_matches['class'];
                    $twig_params['dropdown_option']    = [];
                    $twig_params['list_conditions']    = self::getComparisonOperators(
                        true,
                        is_a($dropdown_matches['class'], CommonTreeDropdown::class, true),
                    );
                } elseif ($field_type === 'yesno') {
                    $twig_params['is_specific']     = true;
                    $twig_params['is_list_values']  = true;
                    $twig_params['list_values']     = [0 => __('No'), 1 => __('Yes')];
                    $twig_params['list_conditions'] = self::getComparisonOperators(true);
                }
                // else: text/textarea/richtext/number/url/date/datetime/glpi_item -
                // no datatype-specific picker available, fall back to the plain
                // value input with the generic comparison operators (set above).
            }

            TemplateRenderer::getInstance()->display('@fields/forms/container_display_condition_so_condition.html.twig', $twig_params);

            return;
        }

        $so = Search::getOptions($itemtype)[$searchoption_id];

        $itemtypetable = $itemtype::getTable();

        $twig_params = [
            'rand'           => random_int(0, mt_getrandmax()),
            'is_dropdown'    => false,
            'is_specific'    => false,
            'is_list_values' => false,
            'condition'      => $condition,
            'value'          => $value,
        ];

        if ($so['datatype'] == 'dropdown' || ($so['datatype'] == 'itemlink' && $so['table'] !== $itemtypetable)) {
            $twig_params['is_dropdown']       = true;
            //No need to call getItemTypeForTable if we are in the case of a custom asset
            $twig_params['dropdown_itemtype'] = $so['itemtype'] ?? getItemTypeForTable($so['table']);

            $twig_params['list_conditions']   = self::getComparisonOperators(
                true,
                is_a($twig_params['dropdown_itemtype'], CommonTreeDropdown::class, true),
            );

            $twig_params['dropdown_option'] = [];
            if ($twig_params['dropdown_itemtype'] == User::class) {
                $twig_params['dropdown_option'] = ['right' => 'all'];
            }
        } elseif ($so['datatype'] == 'specific' && get_parent_class($itemtype) == CommonITILObject::getType()) {
            $twig_params['list_conditions'] = self::getComparisonOperators(true);
            $twig_params['is_specific']     = true;
            switch ($so['field']) {
                case 'status':
                    $twig_params['is_list_values'] = true;
                    $twig_params['list_values']    = $itemtype::getAllStatusArray(false);
                    break;
                case 'type':
                    $twig_params['is_list_values'] = true;
                    $twig_params['list_values']    = $itemtype::getTypes();
                    break;
                case 'impact':
                case 'urgency':
                case 'priority':
                    $dbu = new DbUtils();
                    $twig_params['item']           = $dbu->getItemForItemtype($itemtype);
                    $twig_params['itemtype_field'] = $so['field'];
                    break;
                case 'global_validation':
                    $twig_params['is_list_values'] = true;
                    $twig_params['list_values']    = CommonITILValidation::getAllStatusArray(false, true);
                    break;
            }
        } else {
            $twig_params['list_conditions'] = self::getComparisonOperators();
        }

        TemplateRenderer::getInstance()->display('@fields/forms/container_display_condition_so_condition.html.twig', $twig_params);
    }

    public static function getRawValue($searchoption_id, $itemtype, $value)
    {
        if (str_starts_with((string) $searchoption_id, 'field_')) {
            $field_id  = (int) substr((string) $searchoption_id, strlen('field_'));
            $field_obj = new PluginFieldsField();

            if ($field_obj->getFromDB($field_id)) {
                $field_type       = $field_obj->fields['type'];
                $dropdown_matches = [];

                if ($field_type === 'dropdown') {
                    $classname = PluginFieldsDropdown::getClassname($field_obj->fields['name']);
                    $dbu       = new DbUtils();
                    $dropdown  = $dbu->getItemForItemtype($classname);
                    if ($dropdown !== false && $dropdown->getFromDB($value)) {
                        echo $dropdown->fields['name'];

                        return;
                    }
                } elseif (
                    preg_match('/^dropdown-(?<class>.+)$/i', (string) $field_type, $dropdown_matches)
                    && class_exists($dropdown_matches['class'])
                ) {
                    $dbu      = new DbUtils();
                    $dropdown = $dbu->getItemForItemtype($dropdown_matches['class']);
                    if ($dropdown !== false && $dropdown->getFromDB($value)) {
                        echo $dropdown->fields['name'];

                        return;
                    }
                } elseif ($field_type === 'yesno') {
                    echo $value ? __('Yes') : __('No');

                    return;
                }
            }

            echo $value;

            return;
        }

        $so            = Search::getOptions($itemtype)[$searchoption_id];
        $itemtypetable = $itemtype::getTable();

        $raw_value = '';

        if ($so['datatype'] == 'dropdown' || ($so['datatype'] == 'itemlink' && $so['table'] !== $itemtypetable)) {
            //No need to call getItemTypeForTable if we are in the case of a custom asset
            $dropdown_itemtype = $so['itemtype'] ?? getItemTypeForTable($so['table']);

            $dbu = new DbUtils();
            $dropdown = $dbu->getItemForItemtype($dropdown_itemtype);
            if ($dropdown->getFromDB($value)) {
                $raw_value = $dropdown->fields['name'];
            }
        } elseif ($so['datatype'] == 'specific' && get_parent_class($itemtype) == CommonITILObject::getType()) {
            switch ($so['field']) {
                case 'status':
                    $raw_value = $itemtype::getStatus($value);
                    break;
                case 'impact':
                    $raw_value = $itemtype::getImpactName($value);
                    break;
                case 'type':
                    $raw_value = $itemtype::getTicketTypeName($value);
                    break;
                case 'urgency':
                    $raw_value = $itemtype::getUrgencyName($value);
                    break;
                case 'priority':
                    $raw_value = $itemtype::getPriorityName($value);
                    break;
                case 'global_validation':
                    $raw_value = CommonITILValidation::getStatus($value);
                    break;
            }
        } else {
            $raw_value = $value;
        }

        echo $raw_value;
    }

    public static function removeBlackListedOption($array, $itemtype_class)
    {
        $dbu = new DbUtils();
        $itemtype_object = $dbu->getItemForItemtype($itemtype_class);
        $allowed_so      = [];

        //remove "Common"
        unset($array['common']);

        $allowed_table = [getTableForItemType($itemtype_class), User::getTable(), Group::getTable()];
        if ($itemtype_object->maybeLocated()) {
            $allowed_table[] = Location::getTable();
        }

        //use relation.constant.php to allow some tables (exclude Location which is managed using `CommonDBTM::maybeLocated()`)
        foreach (getDbRelations() as $relation) {
            foreach ($relation as $main_table => $foreignKey) {
                if (
                    $main_table == getTableForItemType($itemtype_class)
                ) {
                    foreach ($foreignKey as $foreign_class) {
                        if (!is_array($foreign_class) && getTableNameForForeignKeyField($foreign_class) != getTableForItemType(Location::getType())) {
                            $allowed_table[] = getTableForItemType(getItemtypeForForeignKeyField($foreign_class));
                        }
                    }
                }
            }
        }

        if ($itemtype_object->isEntityAssign()) {
            $allowed_table[] = getTableForItemType(Entity::getType());
        }

        //allow specific datatype
        $allowed_datatype = ['email', 'weblink', 'specific', 'itemlink', 'string', 'text', 'number', 'dropdown', 'decimal', 'integer', 'bool'];
        foreach ($array as $subKey => $subArray) {
            if (
                isset($subArray['table']) && in_array($subArray['table'], $allowed_table)
                                          && (isset($subArray['datatype']) && in_array($subArray['datatype'], $allowed_datatype))
                                          && !isset($subArray['nosearch']) //Exclude SO with no search
                                          && !isset($subArray['usehaving']) //Exclude count SO ex: Ticket -> Number of sons tickets
                                          && !isset($subArray['forcegroupby']) //Exclude 1-n relation ex: Ticket_User
                                          && !isset($subArray['computation']) //Exclude SO with computation Ex : Ticket -> Time to own exceeded
            ) {
                $allowed_so[$subKey] = $subArray['name'];
            }
        }

        return $allowed_so;
    }

    public function computeDisplayContainer($item, $container_id)
    {
        //load all condition for itemtype and container
        $displayCondition = new self();
        $found_dc         = $displayCondition->find(['itemtype' => $item::class, 'plugin_fields_containers_id' => $container_id]);

        if (count($found_dc)) {
            $display = true;
            foreach ($found_dc as $data) {
                $displayCondition->getFromDB($data['id']);
                $result = $displayCondition->checkCondition($item);
                if (!$result) {
                    return $result;
                }
            }

            return $display;
        } else {
            //no condition found -> display container
            return true;
        }
    }

    public function checkCondition($item)
    {
        $value     = $this->fields['value'];
        $condition = $this->fields['condition'];

        if (str_starts_with((string) $this->fields['search_option'], 'field_')) {
            $field_id      = (int) substr((string) $this->fields['search_option'], strlen('field_'));
            $trigger_value = PluginFieldsField::getPluginFieldValueForItem($field_id, $item);

            return $this->evaluateCondition($trigger_value, $condition, $value);
        }

        $searchOption  = Search::getOptions($item::class)[$this->fields['search_option']];
        $fields        = array_merge($item->fields, $item->input);
        $trigger_value = $fields[$searchOption['linkfield']] ?? null;

        return $this->evaluateCondition($trigger_value, $condition, $value, $searchOption);
    }

    /**
     * Compare a trigger value against the configured condition/value.
     *
     * @param mixed      $trigger_value Current value of the trigger field
     * @param string     $condition     One of the SHOW_CONDITION_* constants
     * @param string     $value         Configured comparison value
     * @param array|null $searchOption  Native search option row (only needed/available
     *                                  for UNDER/NOT_UNDER, which require tree lookups
     *                                  and are not supported for Fields-plugin triggers)
     *
     * @return bool true if the block/field must be displayed, false if it must be hidden
     */
    private function evaluateCondition($trigger_value, $condition, $value, ?array $searchOption = null): bool
    {
        switch ($condition) {
            case self::SHOW_CONDITION_EQ:
                // '='
                if ($value == $trigger_value) {
                    return false;
                }

                break;
            case self::SHOW_CONDITION_NE:
                // '≠'
                if ($value != $trigger_value) {
                    return false;
                }

                break;
            case self::SHOW_CONDITION_LT:
            case self::SHOW_CONDITION_GT:
                // '<';
                if ($trigger_value > $value) {
                    return false;
                }

                break;
            case self::SHOW_CONDITION_REGEX:
                //'regex';
                if (self::checkRegex($value) && preg_match_all($value . 'i', (string) $trigger_value) > 0) {
                    return false;
                }

                break;
            case self::SHOW_CONDITION_UNDER:
                if ($searchOption === null) {
                    // Not supported for Fields-plugin field triggers (no tree data).
                    break;
                }

                $sons = getSonsOf($searchOption['table'], $value);
                if (in_array($trigger_value, $sons)) {
                    return false;
                }

                break;
            case self::SHOW_CONDITION_NOT_UNDER:
                if ($searchOption === null) {
                    break;
                }

                $sons = getSonsOf($searchOption['table'], $value);
                if (!in_array($trigger_value, $sons)) {
                    return false;
                }

                break;
        }

        return true;
    }

    public static function checkRegex($regex)
    {
        // Avoid php notice when validating the regular expression
        set_error_handler(fn($errno, $errstr, $errfile, $errline) => true);
        $isValid = preg_match($regex, '') !== false;
        restore_error_handler();

        return $isValid;
    }

    public function prepareInputForAdd($input)
    {
        // itemtype, search_option, condition, value must all be set
        if (!isset($input['itemtype'], $input['search_option'], $input['condition'])) {
            Session::addMessageAfterRedirect(
                __('You must specify an item type, search option and condition.', 'fields'),
                true,
                ERROR,
            );

            return false;
        }

        return parent::prepareInputForAdd($input);
    }

    public function prepareInputForUpdate($input)
    {
        // itemtype, search_option, condition, value must all be set
        if (!isset($input['itemtype'], $input['search_option'], $input['condition'])) {
            Session::addMessageAfterRedirect(
                __('You must specify an item type, search option and condition.', 'fields'),
                true,
                ERROR,
            );

            return false;
        }

        return parent::prepareInputForUpdate($input);
    }

    public static function showForTabContainer(CommonGLPI $item, $options = [])
    {
        if (!$item instanceof CommonDBTM) {
            return;
        }

        $displayCondition_id = $options['displaycondition_id'] ?? 0;
        $display_condition   = null;

        if ($displayCondition_id) {
            $display_condition = new self();
            $display_condition->getFromDB($displayCondition_id);
        }

        $container_id = $item->getID();
        $has_fields   = countElementsInTable(PluginFieldsField::getTable(), [
            'plugin_fields_containers_id' => $container_id,
        ]) > 0;
        $twig_params = [
            'container_id'                 => $container_id,
            'container_display_conditions' => self::getDisplayConditionForContainer($container_id),
            'has_fields'                   => $has_fields,
        ];

        TemplateRenderer::getInstance()->display('@fields/container_display_conditions.html.twig', $twig_params);
    }

    /**
     * Build the same grouped (native + Fields-plugin) option list used by both
     * the "add" cascading dropdown (showItemtypeFieldForm) and the "edit" form
     * (showForm), so a condition already using a plugin-field trigger keeps
     * showing it as selected when reopened for editing.
     *
     * @param string $itemtype Trigger itemtype
     *
     * @return array
     */
    public static function getGroupedSearchOptions(string $itemtype): array
    {
        $grouped_options = [
            __('Standard fields', 'fields') => self::removeBlackListedOption(Search::getOptions($itemtype), $itemtype),
        ];

        $plugin_fields = PluginFieldsField::getFieldsForItemtype($itemtype);
        if (!empty($plugin_fields)) {
            $grouped_options[__('Fields plugin fields', 'fields')] = $plugin_fields;
        }

        return $grouped_options;
    }

    public function showForm($ID, array $options = [])
    {
        $container_id = $options['plugin_fields_containers_id'];

        $twig_params = [
            'container_display_condition' => $this,
            'container_id'                => $container_id,
            'container_itemtypes'         => $this->getItemtypesForContainer($container_id),
            'search_options'              => $this->isNewItem() || empty($this->fields['itemtype'])
                ? []
                : self::getGroupedSearchOptions($this->fields['itemtype']),
        ];
        TemplateRenderer::getInstance()->display('@fields/forms/container_display_condition.html.twig', $twig_params);

        return true;
    }

    public function getCloneRelations(): array
    {
        return [];
    }
}
