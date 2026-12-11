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
use Glpi\DBAL\QueryExpression;
use Glpi\Features\Clonable;
use Glpi\Form\Question;

class PluginFieldsField extends CommonDBChild
{
    use Clonable;

    /**
     * Starting index for search options.
     * @var integer
     */
    public const SEARCH_OPTION_STARTING_INDEX = 76665;

    public static $itemtype = PluginFieldsContainer::class;

    public static $items_id = 'plugin_fields_containers_id';

    public function getForbiddenStandardMassiveAction()
    {
        $forbidden   = parent::getForbiddenStandardMassiveAction();
        $forbidden[] = 'clone';

        return $forbidden;
    }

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

        $table = self::getTable();

        if (!$DB->tableExists($table)) {
            $migration->displayMessage(sprintf(__('Installing %s'), $table));

            $query = "CREATE TABLE IF NOT EXISTS `{$table}` (
                  `id`                                INT            {$default_key_sign} NOT NULL auto_increment,
                  `name`                              VARCHAR(255)   DEFAULT NULL,
                  `label`                             VARCHAR(255)   DEFAULT NULL,
                  `type`                              VARCHAR(255)   DEFAULT NULL,
                  `plugin_fields_containers_id`       INT            {$default_key_sign} NOT NULL DEFAULT '0',
                  `ranking`                           INT            NOT NULL DEFAULT '0',
                  `default_value`                     LONGTEXT       ,
                  `is_active`                         TINYINT        NOT NULL DEFAULT '1',
                  `is_readonly`                       TINYINT        NOT NULL DEFAULT '1',
                  `mandatory`                         TINYINT        NOT NULL DEFAULT '0',
                  `multiple`                          TINYINT        NOT NULL DEFAULT '0',
                  `allowed_values`                    TEXT           ,
                  PRIMARY KEY                         (`id`),
                  KEY `plugin_fields_containers_id`   (`plugin_fields_containers_id`),
                  KEY `is_active`                     (`is_active`),
                  KEY `is_readonly`                   (`is_readonly`)
               ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC;";
            $DB->doQuery($query);
        }

        $migration->displayMessage('Updating ' . $table);

        if (!$DB->fieldExists($table, 'is_active')) {
            $migration->addField($table, 'is_active', 'bool', ['value' => '1']);
            $migration->addKey($table, 'is_active', 'is_active');
        }

        if (!$DB->fieldExists($table, 'is_readonly')) {
            $migration->addField($table, 'is_readonly', 'bool', ['default' => 'false']);
            $migration->addKey($table, 'is_readonly', 'is_readonly');
        }

        if (!$DB->fieldExists($table, 'mandatory')) {
            $migration->addField($table, 'mandatory', 'bool', ['value' => '0']);
        }

        if (!$DB->fieldExists($table, 'multiple')) {
            $migration->addField($table, 'multiple', 'bool', ['value' => '0']);
        }

        //increase the size of column 'type' (25 to 255)
        $migration->changeField($table, 'type', 'type', 'string');

        if (!$DB->fieldExists($table, 'allowed_values')) {
            $migration->addField($table, 'allowed_values', 'text');
        }

        // change default_value from varchar to longtext
        $migration->changeField($table, 'default_value', 'default_value', 'longtext');

        // Yes/No default values were typed as free text, normalize them to 0/1
        $yesno_fields = $DB->request([
            'SELECT' => ['id', 'default_value'],
            'FROM'   => $table,
            'WHERE'  => [
                'type' => 'yesno',
                'NOT'  => ['default_value' => ['0', '1']],
            ],
        ]);
        foreach ($yesno_fields as $yesno_field) {
            $migration->addPostQuery(
                $DB->buildUpdate(
                    $table,
                    ['default_value' => (string) self::normalizeYesNoValue($yesno_field['default_value'])],
                    ['id' => $yesno_field['id']],
                ),
            );
        }

        // Single dropdown default values were typed as free text, an id is expected
        $dropdown_criteria = [
            'OR'   => [
                ['type' => 'dropdown'],
                ['type' => ['LIKE', 'dropdown-%']],
            ],
            'NOT'  => ['default_value' => ['']],
        ];
        // When upgrading from an old version, the multiple column is only added once the migration runs
        if ($DB->fieldExists($table, 'multiple')) {
            $dropdown_criteria['multiple'] = 0;
        }

        $dropdown_fields = $DB->request([
            'SELECT' => ['id', 'default_value'],
            'FROM'   => $table,
            'WHERE'  => $dropdown_criteria,
        ]);
        foreach ($dropdown_fields as $dropdown_field) {
            if (self::isDropdownIdValue($dropdown_field['default_value'])) {
                continue;
            }

            $migration->addPostQuery(
                $DB->buildUpdate(
                    $table,
                    ['default_value' => ''],
                    ['id' => $dropdown_field['id']],
                ),
            );
        }

        $toolbox = new PluginFieldsToolbox();
        $toolbox->fixFieldsNames($migration, ['NOT' => ['type' => 'dropdown']]);

        //move old types to new format
        $migration->addPostQuery(
            $DB->buildUpdate(
                PluginFieldsField::getTable(),
                ['type' => 'dropdown-User'],
                ['type' => 'dropdownuser'],
            ),
        );

        $migration->addPostQuery(
            $DB->buildUpdate(
                PluginFieldsField::getTable(),
                ['type' => 'dropdown-OperatingSystem'],
                ['type' => 'dropdownoperatingsystems'],
            ),
        );

        // 1.18.3 Make search options ID stable over time ad constant across profiles
        if (Config::getConfigurationValue('plugin:fields', 'stable_search_options') !== 'yes') {
            self::migrateToStableSO($migration);
            $migration->addConfig(['stable_search_options' => 'yes'], 'plugin:fields');
        }

        // Update old genericobject_itemtype dropdown fields to customasset_itemtype dropdown fields
        $has_genericobject_fields = $DB->tableExists('glpi_plugin_genericobject_types')
            && countElementsInTable(self::getTable(), [
                'type' => ['LIKE', 'dropdown-PluginGenericobject%'],
            ]) > 0;
        if ($has_genericobject_fields) {
            // Get all types from PluginGenericobject
            $migration_genericobject_itemtypes = PluginFieldsMigration::getGenericObjectTypes();

            foreach ($migration_genericobject_itemtypes as $type) {
                $itemtype = str_replace('\\\\', '\\', $type['itemtype']);
                if (!class_exists($itemtype)) {
                    $migration->addDebugMessage(sprintf(
                        'The itemtype %s does not exist, please check if %s.class.php is present',
                        $itemtype,
                        $type['name'],
                    ));
                    continue;
                }

                // If corresponding customasset_itemtype exists, update field type
                $migration->addPostQuery(
                    $DB->buildUpdate(
                        self::getTable(),
                        [
                            'type' => 'dropdown-' . $itemtype,
                        ],
                        [
                            'type' => ['LIKE', 'dropdown-' . $type['genericobject_itemtype']],
                        ],
                    ),
                );
            }
        }

        return true;
    }

    /**
     * Migrate search options ID stored in DB to their new stable ID.
     *
     * Prior to 1.18.3, search options ID were built using a simple increment and filtered using current profile rights,
     * resulting in following behaviours:
     * - when a container was activated/deactivated/removed, SO ID were potentially changed;
     * - when a field was removed, SO ID were potentially changed;
     * - in a sessionless context (e.g. CLI command/crontask), no SO were available;
     * - when user added a SO in its display preference from a A profile, this SO was sometimes targetting a completely different field on a B profile.
     * All of these behaviours were resulting in unstable display preferences and saved searches.
     *
     * Producing an exact mapping between previous unstable SO ID and new stable SO ID is almost impossible in many cases, due to
     * previously described behaviours. Basically, we cannot know if the current SO ID in database is still correct
     * and what were the profile rights when it was generated.
     */
    private static function migrateToStableSO(Migration $migration): void
    {
        /** @var DBmysql $DB */
        global $DB;

        // Flatten itemtype list
        $itemtypes = array_keys(array_merge([], ...array_values(PluginFieldsToolbox::getGlpiItemtypes())));

        foreach ($itemtypes as $itemtype) {
            // itemtype is stored in a JSON array, so entry is surrounded by double quotes
            $search_string = json_encode($itemtype);
            // Backslashes must be doubled in LIKE clause, according to MySQL documentation:
            // > To search for \, specify it as \\\\; this is because the backslashes are stripped
            // > once by the parser and again when the pattern match is made,
            // > leaving a single backslash to be matched against.
            $search_string = str_replace('\\', '\\\\', $search_string);

            $fields = $DB->request(
                [
                    'SELECT' => [
                        'glpi_plugin_fields_fields.id',
                    ],
                    'FROM'       => 'glpi_plugin_fields_fields',
                    'INNER JOIN' => [
                        'glpi_plugin_fields_containers' => [
                            'FKEY' => [
                                'glpi_plugin_fields_containers' => 'id',
                                'glpi_plugin_fields_fields'     => 'plugin_fields_containers_id',
                                [
                                    'AND' => [
                                        'glpi_plugin_fields_containers.is_active' => 1,
                                    ],
                                ],
                            ],
                        ],
                    ],
                    'WHERE' => [
                        'glpi_plugin_fields_containers.itemtypes' => ['LIKE', '%' . $DB->escape($search_string) . '%'],
                        ['NOT'                                    => ['glpi_plugin_fields_fields.type' => 'header']],
                    ],
                    'ORDERBY' => [
                        'glpi_plugin_fields_fields.id',
                    ],
                ],
            );

            $i = PluginFieldsField::SEARCH_OPTION_STARTING_INDEX;

            foreach ($fields as $field_data) {
                $migration->changeSearchOption(
                    $itemtype,
                    $i,
                    PluginFieldsField::SEARCH_OPTION_STARTING_INDEX + $field_data['id'],
                );

                $i++;
            }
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
        return __('Field', 'fields');
    }

    public function prepareInputForAdd($input)
    {
        //parse name
        $input['name'] = $this->prepareName($input);

        if ($input['multiple'] ?? false) {
            $input['default_value'] = json_encode($input['default_value'] ?: []);
        } elseif (($input['type'] ?? '') === 'yesno' && array_key_exists('default_value', $input)) {
            $input['default_value'] = (string) self::normalizeYesNoValue($input['default_value']);
        } elseif (
            self::isDropdownType((string) ($input['type'] ?? ''))
            && array_key_exists('default_value', $input)
            && !self::isDropdownIdValue($input['default_value'])
        ) {
            $input['default_value'] = '';
        }

        //reject adding when field name is too long for mysql
        if (strlen($input['name']) > 64) {
            Session::AddMessageAfterRedirect(
                __('Field name is too long for database (digits in name are replaced by characters, try to remove them)', 'fields'),
                false,
                ERROR,
            );

            return false;
        }

        if ($input['type'] === 'dropdown') {
            //search if dropdown already exist in this container
            $found = $this->find(
                [
                    'name'                        => $input['name'],
                    'plugin_fields_containers_id' => $input['plugin_fields_containers_id'],
                ],
            );

            //reject adding for same dropdown on same block
            if (!empty($found)) {
                Session::AddMessageAfterRedirect(__("You cannot add same field 'dropdown' on same block", 'fields'), false, ERROR);

                return false;
            }

            //reject adding when dropdown name is too long for mysql table name
            if (strlen(getTableForItemType(PluginFieldsDropdown::getClassname($input['name']))) > 64) {
                Session::AddMessageAfterRedirect(
                    __('Field name is too long for database (digits in name are replaced by characters, try to remove them)', 'fields'),
                    false,
                    ERROR,
                );

                return false;
            }
        }

        // Before adding, add the ranking of the new field
        if (empty($input['ranking'])) {
            $input['ranking'] = $this->getNextRanking();
        }

        //add field to container table
        if ($input['type'] !== 'header') {
            $container_obj = new PluginFieldsContainer();
            $container_obj->getFromDB($input['plugin_fields_containers_id']);
            foreach (PluginFieldsToolbox::decodeJSONItemtypes($container_obj->fields['itemtypes']) as $itemtype) {
                $classname = PluginFieldsContainer::getClassname($itemtype, $container_obj->fields['name']);
                $classname::addField(
                    $input['name'],
                    $input['type'],
                    [
                        'multiple' => (bool) ($input['multiple'] ?? false),
                    ],
                );
            }
        }

        if (isset($input['allowed_values'])) {
            $input['allowed_values'] = json_encode($input['allowed_values']);
        }

        return $input;
    }

    public function prepareInputForUpdate($input)
    {
        if (array_key_exists('name', $input)) {
            unset($input['name']); // system name is immutable after creation
        }

        if (
            array_key_exists('default_value', $input)
            && $this->fields['multiple']
        ) {
            $input['default_value'] = json_encode($input['default_value'] ?: []);
        } elseif (
            array_key_exists('default_value', $input)
            && $this->fields['type'] === 'yesno'
        ) {
            $input['default_value'] = (string) self::normalizeYesNoValue($input['default_value']);
        } elseif (
            array_key_exists('default_value', $input)
            && self::isDropdownType((string) $this->fields['type'])
            && !self::isDropdownIdValue($input['default_value'])
        ) {
            $input['default_value'] = '';
        }

        return $input;
    }

    private function cleanDisplayPreferences($itemtype, $so_id)
    {
        $displayPref = new DisplayPreference();
        $displayPref->deleteByCriteria([
            'itemtype' => $itemtype,
            'num'      => $so_id,
        ]);
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName
    public function pre_deleteItem()
    {
        /**
         * @var DBmysql $DB
         */
        global $DB;

        // Check if the field is used in a form question
        $question = new Question();
        $found = $question->find([
            'type' => PluginFieldsQuestionType::class,
            new QueryExpression(sprintf(
                "JSON_VALUE(%s, '$.field_id') = %s",
                DBmysql::quoteName('extra_data'),
                DBmysql::quoteValue((int) $this->fields['id']),
            )),
        ]);
        if (!empty($found)) {
            $question->getFromDB(current($found)['id']);
            Session::addMessageAfterRedirect(
                msg: $question->formatSessionMessageAfterAction(sprintf(
                    __('The field "%s" cannot be deleted because it is used in a form question', 'fields'),
                    $this->fields['label'],
                )),
                message_type: ERROR,
            );
            return false;
        }

        //retrieve search option ID to clean DiplayPreferences
        $container_obj = new PluginFieldsContainer();
        $container_obj->getFromDB($this->fields['plugin_fields_containers_id']);

        foreach (PluginFieldsToolbox::decodeJSONItemtypes($container_obj->fields['itemtypes']) as $itemtype) {
            $so = PluginFieldsContainer::getAddSearchOptions($itemtype, $this->fields['plugin_fields_containers_id']);
            foreach ($so as $so_id => $so_value) {
                if ($this->fields['type'] == 'glpi_item') {
                    if (
                        $so_value['field']    == 'items_id_' . $this->fields['name']
                        || $so_value['field'] == 'itemtype_' . $this->fields['name']
                    ) {
                        $this->cleanDisplayPreferences($itemtype, $so_id);
                    }
                } elseif ($this->fields['type'] == 'dropdown') {
                    if ($so_value['linkfield'] == 'plugin_fields_' . $this->fields['name'] . 'dropdowns_id') {
                        $this->cleanDisplayPreferences($itemtype, $so_id);
                    }
                } elseif ($so_value['field'] == $this->fields['name']) {
                    $this->cleanDisplayPreferences($itemtype, $so_id);
                }
            }
        }

        //remove field in container table
        if (
            $this->fields['type'] !== 'header'
            && !isset($_SESSION['uninstall_fields'])
            && !isset($_SESSION['delete_container'])
        ) {
            foreach (PluginFieldsToolbox::decodeJSONItemtypes($container_obj->fields['itemtypes']) as $itemtype) {
                $classname = PluginFieldsContainer::getClassname($itemtype, $container_obj->fields['name']);
                $classname::removeField($this->fields['name'], $this->fields['type']);
            }
        }

        //delete label translations
        $translation_obj = new PluginFieldsLabelTranslation();
        $translation_obj->deleteByCriteria([
            'itemtype' => self::getType(),
            'items_id' => $this->fields['id'],
        ]);

        if ($this->fields['type'] === 'dropdown') {
            //load all container (except current one) and check if another use this fields
            $container_obj = new PluginFieldsContainer();
            $all_container = $container_obj->find(['id' => ['!=', $this->fields['plugin_fields_containers_id']]]);

            $use_by_another = false;
            foreach ($all_container as $container_fields) {
                foreach (PluginFieldsToolbox::decodeJSONItemtypes($container_fields['itemtypes']) as $itemtype) {
                    $dropdown_classname = PluginFieldsDropdown::getClassname($this->fields['name']);
                    $classname = PluginFieldsContainer::getClassname($itemtype, $container_fields['name']);
                    $dropdown_fk = getForeignKeyFieldForItemType($dropdown_classname);
                    if ($DB->fieldExists(getTableForItemType($classname), $dropdown_fk)) {
                        $use_by_another = true;
                    }
                }
            }

            if (!$use_by_another) {
                return PluginFieldsDropdown::destroy($this->fields['name']);
            }
        }

        return true;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName
    public function post_purgeItem()
    {
        /** @var DBmysql $DB */
        global $DB;

        $table         = getTableForItemType(self::class);
        $old_container = $this->fields['plugin_fields_containers_id'];
        $old_ranking   = $this->fields['ranking'];

        $DB->update(
            $table,
            [
                'ranking' => new QueryExpression($DB->quoteName('ranking') . ' - 1'),
            ],
            [
                'plugin_fields_containers_id' => $old_container,
                'ranking'                     => ['>', $old_ranking],
            ],
        );
    }

    // name is used as a column name, it must not contain anything else than SQL identifier safe chars
    private function sanitizeSystemName(string $name): string
    {
        return (string) preg_replace('/[^a-z0-9_]/i', '', $name);
    }

    /**
     * parse name for avoid non alphanumeric char in it and conflict with other fields
     * @param  array $input the field form input
     * @return string  the parsed name
     */
    public function prepareName($input, bool $prevent_duplicated = true)
    {
        $toolbox = new PluginFieldsToolbox();

        //contruct field name by processing label (remove non alphanumeric char)
        $input['name'] = $this->sanitizeSystemName($input['name'] ?? '');

        // an empty name cannot be used as a column name
        if ($input['name'] === '') {
            $input['name'] = $toolbox->getSystemNameFromLabel($input['label'] ?? '') . 'field';
        }

        //for dropdown, if already exists, link to it
        if (isset($input['type']) && $input['type'] === 'dropdown') {
            $found = $this->find(['name' => $input['name']]);
            if (!empty($found)) {
                return $input['name'];
            }
        }

        // for dropdowns like dropdown-User, dropdown-Computer, etc...
        $match = [];
        if (isset($input['type']) && preg_match('/^dropdown-(?<type>.+)$/', $input['type'], $match) === 1) {
            $input['name'] = $this->sanitizeSystemName(getForeignKeyFieldForItemType($match['type']) . '_' . $input['name']);
        }

        //check if field name not already exist and not in conflict with itemtype fields name
        $container = new PluginFieldsContainer();
        $container->getFromDB($input['plugin_fields_containers_id']);

        $field      = new self();
        $field_name = $input['name'];

        if ($prevent_duplicated) {
            $i = 2;

            // If method is call during an update, exclude current field from duplication checks.
            $extra_condition = ($input['id'] ?? 0) > 0 ? ['NOT' => ['id' => $input['id']]] : [];

            while (count($field->find(['name' => $field_name] + $extra_condition)) > 0) {
                $field_name = $toolbox->getIncrementedSystemName($input['name'], $i);
                $i++;
            }
        }

        // if it's too long then use a random postfix
        // MySQL/MariaDB official limit for a column name is 64 chars,
        // but there is a bug when trying to drop the column and the real max len is 53 chars
        // FIXME: see: https://bugs.mysql.com/bug.php?id=107165
        if (strlen((string) $field_name) > 52) {
            $rand       = random_int(0, mt_getrandmax());
            $field_name = substr((string) $field_name, 0, 52 - strlen((string) $rand)) . $rand;
        }

        return $field_name;
    }

    /**
     * Get the next ranking for a specified field
     *
     * @return integer
     */
    public function getNextRanking()
    {
        /** @var DBmysql $DB */
        global $DB;

        $iterator = $DB->request([
            'SELECT' => new QueryExpression(
                'max(' . $DB->quoteName('ranking') . ') AS ' . $DB->quoteName('rank'),
            ),
            'FROM'  => self::getTable(),
            'WHERE' => [
                'plugin_fields_containers_id' => $this->fields['plugin_fields_containers_id'],
            ],
        ]);

        if (count($iterator) > 0) {
            $data = $iterator->current();

            return $data['rank'] + 1;
        }

        return 0;
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if (!$withtemplate && $item->getType() === self::class) {
            return static::getTypeName(1);
        }

        if (!($item instanceof CommonDBTM)) {
            return '';
        }

        return self::createTabEntry(
            __('Fields', 'fields'),
            countElementsInTable(
                self::getTable(),
                ['plugin_fields_containers_id' => $item->getID()],
            ),
            null,
            'ti ti-forms',
        );
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        $fup = new self();
        $fup->showSummary($item);

        return true;
    }

    public function defineTabs($options = [])
    {
        $ong = [];
        $this->addDefaultFormTab($ong);
        $this->addStandardTab('PluginFieldsLabelTranslation', $ong, $options);

        return $ong;
    }

    public function showSummary($container)
    {
        /**
         * @var DBmysql $DB
         * @var array   $CFG_GLPI
         */
        global $DB, $CFG_GLPI;

        $cID = $container->fields['id'];

        // Display existing Fields
        $iterator = $DB->request([
            'SELECT' => ['id', 'label'],
            'FROM'   => self::getTable(),
            'WHERE'  => ['plugin_fields_containers_id' => $cID],
            'ORDER'  => 'ranking ASC',
        ]);

        $rand = mt_rand();
        echo sprintf("<div id='viewField%s%d'></div>", $cID, $rand);

        $ajax_params = [
            'type'                        => self::class,
            'parenttype'                  => PluginFieldsContainer::class,
            'plugin_fields_containers_id' => $cID,
            'id'                          => -1,
        ];
        echo "<div class='center'>"
           . sprintf(
               "<a href='#' data-fields-load-target='#viewField%s%d' data-fields-load-url='%s' data-fields-load-params='%s'>",
               $cID,
               $rand,
               htmlescape($CFG_GLPI['root_doc'] . '/ajax/viewsubitem.php'),
               htmlescape(json_encode($ajax_params)),
           );
        echo __('Add a new field', 'fields') . '</a></div><br>';

        if (count($iterator) === 0) {
            echo "<table class='tab_cadre_fixe'><tr class='tab_bg_2'>";
            echo "<th class='b'>" . __('No field for this block', 'fields') . '</th></tr></table>';
        } else {
            echo '<div id="drag">';
            echo Html::hidden('_plugin_fields_containers_id', ['value' => $cID,
                'id'                                                   => 'plugin_fields_containers_id',
            ]);
            echo "<table class='tab_cadre_fixehov'>";
            echo '<tr>';
            echo '<th>' . __('Label') . '</th>';
            echo '<th>' . __('Type') . '</th>';
            echo '<th>' . __('Default values') . '</th>';
            echo '<th>' . __('Mandatory field') . '</th>';
            echo '<th>' . __('Active') . '</th>';
            echo '<th>' . __('Read only', 'fields') . '</th>';
            echo "<th width='16'>&nbsp;</th>";
            echo '</tr>';

            $fields_type = self::getTypes();

            Session::initNavigateListItems('PluginFieldsField', __('Fields list'));

            foreach ($iterator as $data) {
                if ($this->getFromDB($data['id'])) {
                    echo "<tr class='tab_bg_2' style='cursor:pointer'>";

                    echo '<td>';
                    $label = PluginFieldsLabelTranslation::getLabelFor(['itemtype' => self::class] + $data);
                    $label = empty($label) ? NOT_AVAILABLE : htmlspecialchars($label);
                    echo "<a href='" . $CFG_GLPI['root_doc'] . sprintf("/plugins/fields/front/field.form.php?id=%d'>%s</a>", $this->getID(), $label);
                    echo '</td>';
                    echo '<td>' . $fields_type[$this->fields['type']] . '</td>';
                    echo '<td>' ;
                    $dropdown_matches = [];
                    if (
                        preg_match('/^dropdown-(?<class>.+)$/', (string) $this->fields['type'], $dropdown_matches) === 1
                        && !empty($this->fields['default_value'])
                    ) {
                        $itemtype = $dropdown_matches['class'];
                        // Itemtype may not exists (for instance for a deactivated plugin)
                        if (is_a($itemtype, CommonDBTM::class, true)) {
                            $item = new $itemtype();
                            if ($this->fields['multiple']) {
                                $values = json_decode((string) $this->fields['default_value']);
                                $names = [];
                                foreach ($values as $value) {
                                    if ($item->getFromDB($value)) {
                                        $names[] = $item->getName();
                                    }
                                }

                                echo implode(', ', $names);
                            } elseif ($item->getFromDB($this->fields['default_value'])) {
                                echo $item->getName();
                            }
                        }
                    } elseif ($this->fields['type'] === 'dropdown' && !empty($this->fields['default_value'])) {
                        $table = getTableForItemType(PluginFieldsDropdown::getClassname($this->fields['name']));
                        if ($this->fields['multiple']) {
                            echo implode(
                                ', ',
                                Dropdown::getDropdownArrayNames($table, json_decode((string) $this->fields['default_value'])),
                            );
                        } else {
                            echo Dropdown::getDropdownName($table, $this->fields['default_value']);
                        }
                    } elseif ($this->fields['type'] === 'yesno') {
                        echo Dropdown::getYesNo(self::getDefaultValue($this->fields));
                    } else {
                        echo htmlspecialchars((string) $this->fields['default_value']);
                    }

                    echo '</td>';
                    echo "<td align='center'>" . Dropdown::getYesNo($this->fields['mandatory']) . '</td>';
                    echo "<td align='center'>";
                    echo ($this->isActive())
                     ? __('Yes')
                     : '<b class="red">' . __('No') . '</b>';
                    echo '</td>';

                    echo '<td>';
                    echo Dropdown::getYesNo($this->fields['is_readonly']);
                    echo '</td>';

                    echo '<td class="rowhandler control center">';
                    echo '<div class="drag row" style="cursor:move; border: 0;">';
                    echo '<i class="ti ti-grip-horizontal" title="' . __('Move') . '">';
                    echo '</div>';
                    echo '</td>';
                    echo '</tr>';
                }
            }
        }

        echo '</table>';
        echo '</div>';
        echo Html::scriptBlock('$(document).ready(function() {
            redipsInit()
        });');
    }

    public function showForm($ID, $options = [])
    {
        $rand = mt_rand();

        $container = new PluginFieldsContainer();
        if (isset($options['parent_id']) && !empty($options['parent_id'])) {
            $container->getFromDB($options['parent_id']);
        } elseif (
            isset($options['parent'])
                 && $options['parent'] instanceof CommonDBTM
        ) {
            $container = $options['parent'];
        }

        if ($ID > 0) {
            $attrs = ['readonly' => 'readonly'];
            $edit  = true;
        } else {
            $attrs = [];
            // Create item
            $edit                                   = false;
            $options['plugin_fields_containers_id'] = $container->getField('id');
        }

        $this->initForm($ID, $options);
        $this->showFormHeader($options);

        echo '<tr>';
        echo '<td>' . __('Label') . ' : </td>';
        echo "<td colspan='3'>";
        echo Html::hidden('plugin_fields_containers_id', ['value' => $container->getField('id')]);
        echo Html::input(
            'label',
            [
                'value' => $this->fields['label'],
            ] + $attrs,
        );
        echo '</td>';

        echo '</tr>';
        echo '<tr>';
        echo '<td>' . __('Type') . ' : </td>';
        echo "<td colspan='3'>";
        if ($edit) {
            echo self::getTypes(true)[$this->fields['type']];
        } else {
            Dropdown::showFromArray(
                'type',
                self::getTypes(false),
                [
                    'value' => $this->fields['type'],
                    'rand'  => $rand,
                ],
            );
        }

        echo '</td>';
        echo '</tr>';

        echo '<tr id="plugin_fields_specific_fields_' . $rand . '" style="line-height: 46px;">';
        echo '<td>';
        Ajax::updateItemOnSelectEvent(
            'dropdown_type' . $rand,
            'plugin_fields_specific_fields_' . $rand,
            '../ajax/field_specific_fields.php',
            [
                'id'   => $ID,
                'type' => '__VALUE__',
                'rand' => $rand,
            ],
        );
        Ajax::updateItem(
            'plugin_fields_specific_fields_' . $rand,
            '../ajax/field_specific_fields.php',
            [
                'id'   => $ID,
                'type' => $this->fields['type'] ?? '',
                'rand' => $rand,
            ],
        );
        echo '</td>';
        echo '</tr>';

        echo '<tr>';
        echo '<td>' . __('Active') . ' :</td>';
        echo '<td>';
        Dropdown::showYesNo('is_active', $this->fields['is_active']);
        echo '</td>';
        echo '<td>' . __('Mandatory field') . ' : </td>';
        echo '<td>';
        Dropdown::showYesNo('mandatory', $this->fields['mandatory']);
        echo '</td>';
        echo '</tr>';

        echo '<tr>';
        echo '<td>' . __('Read only', 'fields') . ' :</td>';
        echo "<td colspan='3'>";
        Dropdown::showYesNo('is_readonly', $this->fields['is_readonly']);
        echo '</td>';
        echo '</tr>';

        $this->showFormButtons($options);

        return true;
    }

    public static function showForTabContainer($c_id, $item)
    {
        //profile restriction
        $right = PluginFieldsProfile::getRightOnContainer($_SESSION['glpiactiveprofile']['id'], $c_id);
        if ($right < READ) {
            return null;
        }

        $canedit = $right > READ && ($item->isNewItem() || $item->canUpdateItem());

        //get fields for this container
        $field_obj = new self();
        $fields    = $field_obj->find(['plugin_fields_containers_id' => $c_id, 'is_active' => 1], 'ranking');
        $html_fields = self::prepareHtmlFields($fields, $item, $canedit);

        //display fields as tab container
        TemplateRenderer::getInstance()->display('@fields/forms/tab_container.html.twig', [
            'canedit' => $canedit,
            'html_fields' => $html_fields,
            'item'   => $item,
            'c_id'   => $c_id,
        ]);


        return true;
    }

    /**
     * Display dom container
     *
     * @param int         $id       Container's ID
     * @param CommonDBTM  $item     Item
     * @param string      $type     Type (either 'dom' or 'domtab'
     * @param string      $subtype  Requested subtype (used for domtab only)
     *
     * @return void
     */
    public static function showDomContainer($id, $item, $type = 'dom', $subtype = '', $field_options = [])
    {
        if ($id != 0) {
            //get fields for this container
            $field_obj = new self();
            $fields    = $field_obj->find(
                [
                    'plugin_fields_containers_id' => $id,
                    'is_active'                   => 1,
                ],
                'ranking',
            );
        } else {
            $fields = [];
        }

        echo Html::hidden('_plugin_fields_type', ['value' => $type]);
        echo Html::hidden('_plugin_fields_subtype', ['value' => $subtype]);
        echo self::prepareHtmlFields($fields, $item, true, true, false, $field_options);
    }

    /**
     * Display fields in any existing tab
     *
     * @param array $params [item, options]
     *
     * @return void
     */
    public static function showForTab($params)
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $item = $params['item'];

        $functions = array_column(debug_backtrace(), 'function');
        $subtype   = $_SESSION['glpi_tabs'][strtolower((string) $item::getType())] ?? '';
        $type      = str_ends_with((string) $subtype, '$main')
            || in_array('showForm', $functions)
            || in_array('showPrimaryForm', $functions)
            || in_array('showFormHelpdesk', $functions)
            || $item::getType() == ITILSolution::class
                ? 'dom'
                : 'domtab';
        if ($subtype == -1) {
            $type = 'dom';
        }

        // if we are in 'dom' or 'tab' type, no need for subtype ('domtab' specific)
        if ($type !== 'domtab') {
            $subtype = '';
        }

        if ($type === 'dom') {
            // Show reverse links ("referenced by") regardless of whether this
            // itemtype has any Fields container of its own.
            self::showBacklinksForItem($item);
            self::showForwardLinksForItem($item);
        }

        //find container (if not exist, do nothing)
        if (isset($_REQUEST['c_id'])) {
            $c_id = $_REQUEST['c_id'];
        } elseif (!$c_id = PluginFieldsContainer::findContainer($item::class, $type, $subtype)) {
            return;
        }

        $right = PluginFieldsProfile::getRightOnContainer($_SESSION['glpiactiveprofile']['id'], $c_id);
        if ($right < READ) {
            return;
        }

        Html::requireJs('tinymce');

        //need to check if container is usable on this object entity
        $loc_c = new PluginFieldsContainer();
        $loc_c->getFromDB($c_id);

        $entities = [$loc_c->fields['entities_id']];
        if ($loc_c->fields['is_recursive']) {
            $entities = getSonsOf(getTableForItemType('Entity'), $loc_c->fields['entities_id']);
        }

        if ($item->isEntityAssign()) {
            $current_entity = $item->getEntityID();
            if (!in_array($current_entity, $entities)) {
                return;
            }
        }

        //parse REQUEST_URI
        if (!isset($_SERVER['REQUEST_URI'])) {
            return;
        }

        $current_url = $_SERVER['REQUEST_URI'];
        if (
            !str_contains((string) $current_url, '.form.php')
            && !str_contains((string) $current_url, '.injector.php')
            && !str_contains((string) $current_url, '.public.php')
            && !str_contains((string) $current_url, 'ajax/planning')
            && !str_contains((string) $current_url, 'ajax/timeline.php') // ITILSolution load from timeline
        ) {
            return;
        }

        //Retrieve dom container
        $itemtypes = PluginFieldsContainer::getUsedItemtypes($type, true);

        //if no dom containers defined for this itemtype, do nothing (in_array case insensitive)
        if (!in_array(strtolower((string) $item::getType()), array_map(strtolower(...), $itemtypes), true)) {
            return;
        }

        $class = match (true) {
            !($item instanceof CommonITILObject) && $item instanceof CommonDropdown => 'card-body row',
            // @phpstan-ignore-next-line -> Instanceof between CommonDBTM and CommonDropdown will always evaluate to false.
            !($item instanceof CommonITILObject) && !($item instanceof CommonDropdown) => 'card-body d-flex flex-wrap', // lign 969
            default => '',
        };
        $html_id = 'plugin_fields_container_' . mt_rand();

        echo sprintf("<div id='%s' class='", $html_id) . $class . "'>";
        $display_condition = new PluginFieldsContainerDisplayCondition();
        if ($display_condition->computeDisplayContainer($item, $c_id)) {
            self::showDomContainer(
                $c_id,
                $item,
                $type,
                $subtype,
                [],
            );
        }

        echo '</div>';

        //JS to trigger any change and check if container need to be display or not
        $ajax_url = $CFG_GLPI['root_doc'] . '/plugins/fields/ajax/container.php';
        $items_id = $item->isNewItem() ? 0 : $item->getID();
        $js_itemtype = json_encode($item::getType(), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
        $js_type     = json_encode($type, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
        $js_subtype  = json_encode($subtype, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP);
        echo Html::scriptBlock(
            <<<JAVASCRIPT
            function refreshContainer() {
                const data = $('#{$html_id}').closest('form').serializeArray().reduce(
                    function(obj, item) {
                        var multiple_matches = item.name.match(/^(.+)\[\]$/);
                        if (multiple_matches) {
                            var name = multiple_matches[1];
                            if (!(name in obj) || obj[name] == "") {
                                obj[name] = [];
                            } else if (!Array.isArray(obj[name])) {
                                obj[name] = [obj[name]];
                            }
                            obj[name].push(item.value);
                        } else {
                            obj[item.name] = item.value;
                        }
                        return obj;
                    },
                    {}
                );

                // Check current content before refresh, so we only touch the DOM
                // when something actually changed (avoids disrupting other fields'
                // widget state - e.g. an open select2 - on every unrelated change).
                const previousHtml = $('#{$html_id}').html();

                $.ajax(
                    {
                        url: '{$ajax_url}',
                        type: 'GET',
                        data: {
                            action:   'get_fields_html',
                            id:       {$c_id},
                            itemtype: {$js_itemtype},
                            items_id: {$items_id},
                            type:     {$js_type},
                            subtype:  {$js_subtype},
                            input:    data
                        },
                        success: function(data) {
                            // Only refresh if the rendered content actually changed.
                            // Comparing full content (not just empty-vs-non-empty) catches
                            // a single field being hidden/shown while the rest of the
                            // block stays visible, not just the whole block appearing
                            // or disappearing.
                            if (previousHtml.trim() !== data.trim()) {
                                // Close open select2 dropdown that will be replaced
                                $('#{$html_id}').find('.select2-hidden-accessible').select2('close');

                                // Refresh fields HTML
                                $('#{$html_id}').html(data);
                            }
                        }
                    }
                );
            }
            $(
                function () {
                    const form = $('#{$html_id}').closest('form');
                    form.on(
                        'change',
                        'input, select, textarea',
                        function(evt) {
                            if (evt.target.hasAttribute('data-actor-type')) {
                                // Do not handle actor type changes
                                return;
                            }

                            if (evt.target.name == "itilcategories_id" && {$items_id} == 0) {
                                // Do not refresh tab container when form is reloaded
                                // to prevent issues diues to duplicated calls (when object is new)
                                return;
                            }
                            // Note: changes originating from inside the fields container
                            // itself are intentionally NOT excluded here anymore - a
                            // Fields-plugin field can legitimately be the trigger of a
                            // display condition targeting another field/block within the
                            // very same container. This is safe because refreshContainer()
                            // only swaps the DOM when the rendered content actually changed
                            // (see the content comparison above), so unrelated in-container
                            // edits still cause an AJAX round-trip but no visible disruption.
                            refreshContainer();
                        }
                    );

                    var refresh_timeout = null;
                    form.find('textarea').each(
                        function () {
                            const editor = tinymce.get(this.id);
                            if (editor !== null) {
                                editor.on(
                                    'change',
                                    function(evt) {
                                        if ($(evt.target.targetElm).closest('#{$html_id}').length > 0) {
                                            return; // Do nothing if element is inside fields container
                                        }

                                        if (refresh_timeout !== null) {
                                            window.clearTimeout(refresh_timeout);
                                        }
                                        refresh_timeout = window.setTimeout(refreshContainer, 1000);
                                    }
                                );
                            }
                        }
                    );
                }
            );
JAVASCRIPT,
        );
    }

    /**
     * Retrieves the default value of a field
     *
     * @return mixed
     */
    public static function getDefaultValue(array $field)
    {
        $value = null;

        if ($field['type'] === 'yesno') {
            // Yes/No values are stored in an integer column, ignore any non boolean default value
            $value = self::normalizeYesNoValue($field['default_value']);
        } elseif (
            self::isDropdownType((string) $field['type'])
            && (
                ($field['type'] === 'dropdown' && $field['default_value'] === '')
                || (empty($field['multiple']) && $field['default_value'] !== '' && !self::isDropdownIdValue($field['default_value']))
            )
        ) {
            // A single dropdown is stored in an integer column, ignore any default value that is not an id
            $value = 0;
        } elseif ($field['default_value'] !== '') {
            $value = $field['default_value'];

            // shortcut for date/datetime
            if (
                in_array($field['type'], ['date', 'datetime'])
                && $value == 'now'
            ) {
                $value = $_SESSION['glpi_currenttime'];
            }
        }

        return $value;
    }

    /**
     * Whether a field type is a dropdown (plugin dropdown or GLPI itemtype dropdown).
     */
    public static function isDropdownType(string $type): bool
    {
        return $type === 'dropdown' || str_starts_with($type, 'dropdown-');
    }

    /**
     * Whether a default value of a single dropdown is a valid id (a non negative integer that fits in an INT column).
     */
    public static function isDropdownIdValue(mixed $value): bool
    {
        return is_int($value)
            ? ($value >= 0 && $value <= 2147483647)
            : (is_string($value) && ctype_digit($value) && (int) $value <= 2147483647);
    }

    /**
     * Normalize a Yes/No value to 0 or 1.
     */
    public static function normalizeYesNoValue(mixed $value): int
    {
        if (filter_var($value, FILTER_VALIDATE_BOOL)) {
            return 1;
        }

        // Free text values may also contain a localized "Yes" label
        $value = mb_strtolower(trim((string) $value));
        return in_array($value, ['oui', mb_strtolower(__('Yes'))], true) ? 1 : 0;
    }

    public static function prepareHtmlFields(
        $fields,
        $item,
        $canedit = true,
        $show_table = true,
        $massiveaction = false,
        $field_options = [],
    ) {

        if (empty($fields)) {
            return false;
        }

        //get object associated with this fields
        $first_field   = reset($fields);
        $container_obj = new PluginFieldsContainer();
        if (!$container_obj->getFromDB($first_field['plugin_fields_containers_id'])) {
            return false;
        }

        //remove fields that must be hidden for this item, based on the
        //"conditions to hide field" configured on the container
        $displayCondition = new PluginFieldsFieldDisplayCondition();
        $fields = array_filter($fields, static function ($field) use ($displayCondition, $item) {
            return $displayCondition->computeDisplayField(
                $item,
                $field['plugin_fields_containers_id'],
                $field['id'],
            );
        });

        if (empty($fields)) {
            return false;
        }

        // check if current profile can edit fields
        $right = PluginFieldsProfile::getRightOnContainer($_SESSION['glpiactiveprofile']['id'], $container_obj->getID());
        if ($right < READ) {
            return null;
        }

        $canedit = $right > READ && ($item->isNewItem() || $item->canUpdateItem());

        // Fill status overrides if needed
        if (in_array($item->getType(), PluginFieldsStatusOverride::getStatusItemtypes())) {
            $status_overrides = PluginFieldsStatusOverride::getOverridesForItem($container_obj->getID(), $item);
            foreach ($status_overrides as $status_override) {
                if (isset($fields[$status_override['plugin_fields_fields_id']])) {
                    $fields[$status_override['plugin_fields_fields_id']]['is_readonly'] = $status_override['is_readonly'];
                    $fields[$status_override['plugin_fields_fields_id']]['mandatory']   = $status_override['mandatory'];
                }
            }
        }

        $found_v = null;
        if (!$item->isNewItem()) {
            //find row for this object with the items_id
            $classname    = PluginFieldsContainer::getClassname($item->getType(), $container_obj->fields['name']);
            $dbu = new DbUtils();
            $obj = $dbu->getItemForItemtype($classname);
            if ($obj instanceof CommonDBTM) {
                $found_values = $obj->find(
                    [
                        'itemtype'                    => $item::getType(),
                        'plugin_fields_containers_id' => $first_field['plugin_fields_containers_id'],
                        'items_id'                    => $item->getID(),
                    ],
                );
                $found_v = array_shift($found_values);
            }
        }

        // test status for "CommonITILObject" objects
        if ($item instanceof CommonITILObject && in_array($item->fields['status'] ?? null, $item->getClosedStatusArray())) {
            $canedit = false;
        }

        //show all fields
        foreach ($fields as &$field) {
            $field['itemtype'] = self::getType();
            $field['label']    = PluginFieldsLabelTranslation::getLabelFor($field);

            $field['allowed_values'] = empty($field['allowed_values']) ? [] : json_decode((string) $field['allowed_values']);
            if ($field['type'] === 'glpi_item') {
                // Convert allowed values to [$itemtype_class => $itemtype_name] format
                $allowed_itemtypes = [];
                foreach ($field['allowed_values'] as $allowed_itemtype) {
                    if (is_a($allowed_itemtype, CommonDBTM::class, true)) {
                        $allowed_itemtypes[$allowed_itemtype] = $allowed_itemtype::getTypeName(Session::getPluralNumber());
                    }
                }

                $field['allowed_values'] = $allowed_itemtypes;
            }

            //compute classname for 'dropdown-XXXXXX' field
            $dropdown_matches = [];
            if (
                preg_match('/^dropdown-(?<class>.+)$/i', (string) $field['type'], $dropdown_matches)
                && class_exists($dropdown_matches['class'])
            ) {
                $dropdown_class = $dropdown_matches['class'];

                $field['dropdown_class']     = $dropdown_class;
                $field['dropdown_condition'] = [];

                $dbu = new DbUtils();
                $object = $dbu->getItemForItemtype($dropdown_class);
                if ($object !== false) {
                    if ($object->maybeDeleted()) {
                        $field['dropdown_condition']['is_deleted'] = false;
                    }

                    if ($object->maybeActive()) {
                        $field['dropdown_condition']['is_active'] = true;
                    }
                }
            }

            //get value
            $value = null;
            if (is_array($found_v)) {
                if ($field['type'] == 'dropdown') {
                    $value = $found_v['plugin_fields_' . $field['name'] . 'dropdowns_id'];
                } elseif ($field['type'] == 'glpi_item') {
                    $itemtype_key = sprintf('itemtype_%s', $field['name']);
                    $items_id_key = sprintf('items_id_%s', $field['name']);
                    $value        = [
                        'itemtype' => $found_v[$itemtype_key],
                        'items_id' => $found_v[$items_id_key],
                    ];
                } else {
                    $value = $found_v[$field['name']] ?? '';
                }
            }

            if (!$field['is_readonly']) {
                if ($field['type'] == 'dropdown') {
                    $field_name = sprintf('plugin_fields_%sdropdowns_id', $field['name']);
                    if (isset($_SESSION['plugin']['fields']['values_sent'][$field_name])) {
                        $value = $_SESSION['plugin']['fields']['values_sent'][$field_name];
                    } elseif (isset($item->input[$field_name])) {
                        // find from $item->input due to ajax refresh container
                        $value = $item->input[$field_name];
                    }
                } elseif ($field['type'] === 'glpi_item') {
                    if (isset($_SESSION['plugin']['fields']['values_sent']['itemtype_' . $field['name']])) {
                        $value['itemtype'] = $_SESSION['plugin']['fields']['values_sent']['itemtype_' . $field['name']];
                    } elseif (isset($item->input['itemtype_' . $field['name']])) {
                        $value['itemtype'] = $item->input['itemtype_' . $field['name']] ?? '';
                    }

                    if (isset($_SESSION['plugin']['fields']['values_sent']['items_id_' . $field['name']])) {
                        $value['items_id'] = $_SESSION['plugin']['fields']['values_sent']['items_id_' . $field['name']];
                    } elseif (isset($item->input['items_id_' . $field['name']])) {
                        $value['items_id'] = $item->input['items_id_' . $field['name']] ?? '';
                    }
                } elseif (isset($_SESSION['plugin']['fields']['values_sent'][$field['name']])) {
                    $value = $_SESSION['plugin']['fields']['values_sent'][$field['name']];
                } elseif (isset($item->input[$field['name']])) {
                    // find from $item->input due to ajax refresh container
                    $value = $item->input[$field['name']];
                }
            }

            //get default value
            if ($value === null) {
                $value = self::getDefaultValue($field);
            }

            if ($field['multiple'] && !is_array($value)) {
                // Value may be set:
                // - either from a default value in DB (it will be a JSON string),
                // - either from a previous input (it will be an array).
                //
                // -> Decode it only if it is not already an array.
                $decoded = json_decode((string) $value, true);
                $value = is_array($decoded) ? $decoded : [];
            }

            if ($field['multiple'] && is_array($value)) {
                // Flatten any nested arrays caused by corrupted DB data (double-encoded values)
                // so that Dropdown::show() always receives a flat list of scalars.
                $value = array_values(array_filter(
                    array_merge(...array_map(
                        static fn($v) => is_array($v) ? array_values($v) : [$v],
                        array_values($value),
                    )),
                    is_scalar(...),
                ));
            }

            $field['value'] = $value;
        }

        $html = TemplateRenderer::getInstance()->render('@fields/fields.html.twig', [
            'item'          => $item,
            'fields'        => $fields,
            'canedit'       => $canedit,
            'massiveaction' => $massiveaction,
            'container'     => $container_obj,
            'field_options' => $field_options,
        ]);

        unset($_SESSION['plugin']['fields']['values_sent']);

        return $html;
    }

    public static function showSingle($itemtype, $searchOption, $massiveaction = false)
    {
        /** @var DBmysql $DB */
        global $DB;

        //clean dropdown [pre/su]fix if exists
        $cleaned_linkfield = preg_replace(
            '/plugin_fields_(.*)dropdowns_id/',
            '$1',
            (string) $searchOption['linkfield'],
        );

        // itemtype is stored in a JSON array, so entry is surrounded by double quotes
        $search_string = json_encode($itemtype);
        // Backslashes must be doubled in LIKE clause according to MySQL documentation
        // But do not escape backslashes for namespaced itemtypes, as they are already escaped
        if (!str_contains((string) $itemtype, '\\')) {
            $search_string = str_replace('\\', '\\\\', $search_string);
        }

        //find field
        $iterator = $DB->request([
            'SELECT' => [
                'fields.plugin_fields_containers_id',
                'fields.is_readonly',
                'fields.multiple',
                'fields.default_value',
                'fields.mandatory',
            ],
            'FROM'      => self::getTable() . ' AS fields',
            'LEFT JOIN' => [
                'glpi_plugin_fields_containers AS containers' => [
                    'FKEY' => [
                        'containers' => 'id',
                        'fields'     => 'plugin_fields_containers_id',
                    ],
                ],
            ],
            'WHERE' => [
                'fields.name'          => $cleaned_linkfield,
                'containers.itemtypes' => ['LIKE', '%' . $DB->escape($search_string) . '%'],
            ],
        ]);

        if (count($iterator) !== 1) {
            return false;
        }

        $data = $iterator->current();

        //display a hidden post field to store container id
        echo Html::hidden('c_id', ['value' => $data['plugin_fields_containers_id']]);

        //prepare array for function prepareHtmlFields
        $fields = [[
            'id'                          => 0,
            'type'                        => $searchOption['pfields_type'],
            'plugin_fields_containers_id' => $data['plugin_fields_containers_id'],
            'name'                        => $cleaned_linkfield,
            'is_readonly'                 => $data['is_readonly'],
            'default_value'               => $data['default_value'],
            'multiple'                    => $data['multiple'],
            'mandatory'                   => $data['mandatory'],
        ],
        ];

        //show field
        $dbu = new DbUtils();
        $item = $dbu->getItemForItemtype($itemtype);
        $item->getEmpty();

        echo self::prepareHtmlFields($fields, $item, true, false, $massiveaction);

        return true;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName
    public function post_getEmpty()
    {
        $this->fields['is_active'] = 1;
        $this->fields['type']      = 'text';
    }

    public static function getTypes(bool $flat_list = true)
    {
        $common_types = [
            'header'    => __('Header', 'fields'),
            'text'      => __('Text (single line)', 'fields'),
            'textarea'  => __('Text (multiples lines)', 'fields'),
            'richtext'  => __('Rich Text', 'fields'),
            'number'    => __('Number', 'fields'),
            'url'       => __('URL', 'fields'),
            'dropdown'  => __('Dropdown', 'fields'),
            'yesno'     => __('Yes/No', 'fields'),
            'date'      => __('Date', 'fields'),
            'datetime'  => __('Date & time', 'fields'),
            'glpi_item' => __('GLPI item', 'fields'),
        ];

        $all_types = [
            __('Common') => $common_types,
        ];

        foreach (PluginFieldsToolbox::getGlpiItemtypes() as $section => $itemtypes) {
            $all_types[$section] = [];
            foreach ($itemtypes as $itemtype => $itemtype_name) {
                $all_types[$section]['dropdown-' . $itemtype] = $itemtype_name;
            }
        }

        return $flat_list ? array_merge([], ...array_values($all_types)) : $all_types;
    }

    /**
     * List active Fields-plugin fields available as a condition trigger for the
     * given itemtype (ie. fields belonging to an active container attached to
     * that itemtype).
     *
     * @param string $itemtype Trigger itemtype (eg. Ticket::class)
     *
     * @return array ['field_<id>' => 'Container label — Field label']
     */
    public static function getFieldsForItemtype(string $itemtype): array
    {
        $choices = [];

        $container_obj = new PluginFieldsContainer();
        $containers     = $container_obj->find(['is_active' => 1]);

        foreach ($containers as $container) {
            $container_itemtypes = PluginFieldsToolbox::decodeJSONItemtypes((string) $container['itemtypes']);
            if (!is_array($container_itemtypes) || !in_array($itemtype, $container_itemtypes, true)) {
                continue;
            }

            $field_obj = new self();
            $fields    = $field_obj->find([
                'plugin_fields_containers_id' => $container['id'],
                'is_active'                   => 1,
            ], 'ranking');

            foreach ($fields as $field) {
                $field['itemtype']              = self::getType();
                $label                           = PluginFieldsLabelTranslation::getLabelFor($field);
                $choices['field_' . $field['id']] = $container['label'] . ' — ' . $label;
            }
        }

        return $choices;
    }

    /**
     * Resolve the DB column(s) that hold a given field's value in its container's
     * data table.
     *
     * @param array $field Row from the fields table
     *
     * @return array ['value' => column] for simple types, or
     *               ['itemtype' => col, 'items_id' => col] for 'glpi_item'
     */
    public static function getValueColumnsForField(array $field): array
    {
        if ($field['type'] === 'glpi_item') {
            return [
                'itemtype' => 'itemtype_' . $field['name'],
                'items_id' => 'items_id_' . $field['name'],
            ];
        }

        if ($field['type'] === 'dropdown') {
            return ['value' => 'plugin_fields_' . $field['name'] . 'dropdowns_id'];
        }

        // 'dropdown-XXXXX' and plain types (text, textarea, richtext, number, url,
        // date, datetime, yesno) all use a single column, already named
        // $field['name'] (fk-prefixed at creation time for 'dropdown-XXXXX').
        return ['value' => $field['name']];
    }

    /**
     * Resolve the current value of a Fields-plugin field for a given item, to be
     * used as a condition trigger value. Prefers the live/unsaved value already
     * present on $item->input (matches how native field triggers already behave
     * during the dynamic AJAX refresh), falling back to a DB lookup otherwise.
     *
     * @param int        $field_id Id of the PluginFieldsField acting as trigger
     * @param CommonDBTM $item     Item currently displayed
     *
     * @return mixed|null
     */
    public static function getPluginFieldValueForItem(int $field_id, CommonDBTM $item): mixed
    {
        /** @var DBmysql $DB */
        global $DB;

        $field_obj = new self();
        if (!$field_obj->getFromDB($field_id) || !$field_obj->fields['is_active']) {
            return null;
        }

        $container = new PluginFieldsContainer();
        if (!$container->getFromDB($field_obj->fields['plugin_fields_containers_id']) || !$container->fields['is_active']) {
            return null;
        }

        $source_itemtypes = PluginFieldsToolbox::decodeJSONItemtypes((string) $container->fields['itemtypes']);
        if (!is_array($source_itemtypes) || !in_array($item::class, $source_itemtypes, true)) {
            return null;
        }

        $columns      = self::getValueColumnsForField($field_obj->fields);
        $value_column = $columns['items_id'] ?? $columns['value'];

        if (isset($item->input[$value_column])) {
            return $item->input[$value_column];
        }

        if ($item->isNewItem()) {
            return null;
        }

        $classname = PluginFieldsContainer::getClassname($item::class, $container->fields['name']);
        $table     = getTableForItemType($classname);

        if (!$DB->tableExists($table) || !$DB->fieldExists($table, $value_column)) {
            return null;
        }

        $iterator = $DB->request([
            'SELECT' => [$value_column],
            'FROM'   => $table,
            'WHERE'  => ['items_id' => $item->getID()],
        ]);

        $row = $iterator->current();

        return $row ? $row[$value_column] : null;
    }

    /**
     * Find every item that references the given item through a link-type field:
     * either 'glpi_item' (polymorphic: any itemtype, stored as an itemtype/items_id
     * pair) or 'dropdown-XXXXX' (monomorphic: fixed target itemtype XXXXX, stored
     * as a single foreign key column).
     *
     * @param CommonDBTM $item Target item (eg. the Computer being displayed)
     *
     * @return array List of ['item' => CommonDBTM, 'field_label', 'container_label']
     */
    public static function getBacklinksForItem(CommonDBTM $item): array
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($item->isNewItem()) {
            return [];
        }

        $target_itemtype = $item::class;
        $target_id        = $item->getID();

        $field_obj    = new self();
        $link_fields  = $field_obj->find([
            'is_active' => 1,
            'OR'        => [
                ['type' => 'glpi_item'],
                ['type' => 'dropdown-' . $target_itemtype],
            ],
        ]);
        $backlinks    = [];

        foreach ($link_fields as $field) {
            $is_glpi_item = $field['type'] === 'glpi_item';

            if ($is_glpi_item) {
                $allowed_values = empty($field['allowed_values'])
                    ? []
                    : PluginFieldsToolbox::decodeJSONItemtypes((string) $field['allowed_values']);
                if (!empty($allowed_values) && !in_array($target_itemtype, $allowed_values, true)) {
                    // this glpi_item field is restricted to itemtypes that do not include ours
                    continue;
                }
            }
            // else: type is literally 'dropdown-<target_itemtype>' (matched by the query
            // above), so the field always points at this exact itemtype — no further check.

            $container = new PluginFieldsContainer();
            if (!$container->getFromDB($field['plugin_fields_containers_id']) || !$container->fields['is_active']) {
                continue;
            }

            $source_itemtypes = PluginFieldsToolbox::decodeJSONItemtypes((string) $container->fields['itemtypes']);
            if (!is_array($source_itemtypes)) {
                continue;
            }

            foreach ($source_itemtypes as $source_itemtype) {
                if (!class_exists($source_itemtype) || !is_a($source_itemtype, CommonDBTM::class, true)) {
                    continue;
                }

                $classname = PluginFieldsContainer::getClassname($source_itemtype, $container->fields['name']);
                $table     = getTableForItemType($classname);

                if (!$DB->tableExists($table)) {
                    continue;
                }

                if ($is_glpi_item) {
                    $itemtype_column = 'itemtype_' . $field['name'];
                    $items_id_column = 'items_id_' . $field['name'];
                    if (!$DB->fieldExists($table, $itemtype_column) || !$DB->fieldExists($table, $items_id_column)) {
                        continue;
                    }

                    $where  = [
                        $itemtype_column => $target_itemtype,
                        $items_id_column => $target_id,
                    ];
                    $select = ['items_id'];
                } else {
                    // 'dropdown-XXXXX' fields store the value in a single column,
                    // already named (fk field for XXXXX) . '_' . (base field name)
                    // at field creation time - $field['name'] already holds that full name.
                    $value_column = $field['name'];
                    if (!$DB->fieldExists($table, $value_column)) {
                        continue;
                    }

                    $select = ['items_id', $value_column];

                    if (!$field['multiple']) {
                        $where = [$value_column => $target_id];
                    } else {
                        // A 'multiple' dropdown-XXXXX field stores its value as a
                        // JSON-encoded array of ids in that same single column
                        // (eg. "[31,12,20]"), so a plain SQL equality can never
                        // match - fetch every row instead and filter in PHP.
                        $where = [];
                    }
                }

                $iterator = $DB->request([
                    'SELECT' => $select,
                    'FROM'   => $table,
                    'WHERE'  => $where,
                ]);

                foreach ($iterator as $row) {
                    if (!$is_glpi_item && $field['multiple']) {
                        $selected_ids = json_decode((string) $row[$value_column], true);
                        if (!is_array($selected_ids) || !in_array($target_id, $selected_ids, false)) {
                            continue;
                        }
                    }

                    $source_item = new $source_itemtype();
                    if (!$source_item->getFromDB($row['items_id'])) {
                        // stale reference (source item deleted without cleanup)
                        continue;
                    }

                    $backlinks[] = [
                        'item'            => $source_item,
                        'field_label'     => PluginFieldsLabelTranslation::getLabelFor($field + ['itemtype' => self::class]),
                        'container_label' => $container->fields['label'],
                    ];
                }
            }
        }

        return $backlinks;
    }

    /**
     * Find every item that the given item points to through its own link-type
     * fields ('glpi_item' or 'dropdown-XXXXX', single or 'multiple'). This is
     * the forward/outgoing counterpart of getBacklinksForItem().
     *
     * @param CommonDBTM $item Source item (eg. the Ticket/asset being displayed)
     *
     * @return array List of ['item' => CommonDBTM, 'field_label', 'container_label']
     */
    public static function getForwardLinksForItem(CommonDBTM $item): array
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($item->isNewItem()) {
            return [];
        }

        $item_itemtype = $item::class;
        $links         = [];

        $container_obj = new PluginFieldsContainer();
        $containers     = $container_obj->find(['is_active' => 1]);

        foreach ($containers as $container) {
            $container_itemtypes = PluginFieldsToolbox::decodeJSONItemtypes((string) $container['itemtypes']);
            if (!is_array($container_itemtypes) || !in_array($item_itemtype, $container_itemtypes, true)) {
                continue;
            }

            $classname = PluginFieldsContainer::getClassname($item_itemtype, $container['name']);
            $table     = getTableForItemType($classname);
            if (!$DB->tableExists($table)) {
                continue;
            }

            $field_obj = new self();
            $link_fields = $field_obj->find([
                'plugin_fields_containers_id' => $container['id'],
                'is_active'                   => 1,
                'OR'                          => [
                    ['type' => 'glpi_item'],
                    ['type' => ['LIKE', 'dropdown-%']],
                ],
            ], 'ranking');

            if (empty($link_fields)) {
                continue;
            }

            $select     = ['id'];
            $field_meta = [];

            foreach ($link_fields as $field) {
                $dropdown_matches = [];

                if ($field['type'] === 'glpi_item') {
                    $itemtype_column = 'itemtype_' . $field['name'];
                    $items_id_column = 'items_id_' . $field['name'];
                    if ($DB->fieldExists($table, $itemtype_column) && $DB->fieldExists($table, $items_id_column)) {
                        $select[]     = $itemtype_column;
                        $select[]     = $items_id_column;
                        $field_meta[] = [
                            'field'           => $field,
                            'is_glpi_item'    => true,
                            'itemtype_column' => $itemtype_column,
                            'items_id_column' => $items_id_column,
                        ];
                    }
                } elseif (
                    preg_match('/^dropdown-(?<class>.+)$/i', (string) $field['type'], $dropdown_matches)
                    && class_exists($dropdown_matches['class'])
                ) {
                    $value_column = $field['name'];
                    if ($DB->fieldExists($table, $value_column)) {
                        $select[]     = $value_column;
                        $field_meta[] = [
                            'field'         => $field,
                            'is_glpi_item'  => false,
                            'value_column'  => $value_column,
                            'target_class'  => $dropdown_matches['class'],
                        ];
                    }
                }
            }

            if (empty($field_meta)) {
                continue;
            }

            $iterator = $DB->request([
                'SELECT' => array_values(array_unique($select)),
                'FROM'   => $table,
                'WHERE'  => ['items_id' => $item->getID()],
            ]);

            $row = $iterator->current();
            if (!$row) {
                continue;
            }

            foreach ($field_meta as $meta) {
                $field       = $meta['field'];
                $field_label = PluginFieldsLabelTranslation::getLabelFor($field + ['itemtype' => self::class]);

                if ($meta['is_glpi_item']) {
                    $target_itemtype = $row[$meta['itemtype_column']];
                    $target_id       = $row[$meta['items_id_column']];
                    if (empty($target_itemtype) || empty($target_id) || !class_exists($target_itemtype)) {
                        continue;
                    }

                    $target_item = new $target_itemtype();
                    if (!$target_item->getFromDB($target_id)) {
                        continue;
                    }

                    $links[] = [
                        'item'            => $target_item,
                        'field_label'     => $field_label,
                        'container_label' => $container['label'],
                    ];

                    continue;
                }

                $target_ids = [];
                if ($field['multiple']) {
                    $decoded    = json_decode((string) $row[$meta['value_column']], true);
                    $target_ids = is_array($decoded) ? $decoded : [];
                } elseif (!empty($row[$meta['value_column']])) {
                    $target_ids = [$row[$meta['value_column']]];
                }

                foreach ($target_ids as $target_id) {
                    $target_item = new $meta['target_class']();
                    if (!$target_item->getFromDB($target_id)) {
                        continue;
                    }

                    $links[] = [
                        'item'            => $target_item,
                        'field_label'     => $field_label,
                        'container_label' => $container['label'],
                    ];
                }
            }
        }

        return $links;
    }

    /**
     * Echo a "Linked with" block listing every item that $item points to
     * through its own link-type fields (the forward counterpart of
     * showBacklinksForItem()). No-op when there is nothing to show.
     *
     * @param CommonDBTM $item Source item currently displayed
     *
     * @return void
     */
    public static function showForwardLinksForItem(CommonDBTM $item): void
    {
        $links = self::getForwardLinksForItem($item);
        if (empty($links)) {
            return;
        }

        echo "<div class='alert alert-info d-flex flex-column gap-1 mb-3'>";
        echo "<strong>" . __('Linked with', 'fields') . "</strong>";
        echo "<ul class='mb-0 ps-3'>";
        foreach ($links as $link) {
            echo '<li>' . $link['item']->getLink()
                . " <span class='text-muted'>("
                . htmlspecialchars((string) $link['field_label'])
                . ')</span></li>';
        }
        echo '</ul>';
        echo '</div>';
    }

    /**
     * Echo a small "Referenced by" block listing every item that points to $item
     * through a 'glpi_item' field, so the reverse link is visible from the target
     * item's own page. No-op when there is nothing to show.
     *
     * @param CommonDBTM $item Target item currently displayed
     *
     * @return void
     */
    public static function showBacklinksForItem(CommonDBTM $item): void
    {
        $backlinks = self::getBacklinksForItem($item);
        if (empty($backlinks)) {
            return;
        }

        echo "<div class='alert alert-info d-flex flex-column gap-1 mb-3'>";
        echo "<strong>" . __('Linked with', 'fields') . "</strong>";
        echo "<ul class='mb-0 ps-3'>";
        foreach ($backlinks as $backlink) {
            // No field name here: on the target's own page the source field is
            // not meaningful context (the forward list, on the source item,
            // does show it).
            echo '<li>' . $backlink['item']->getLink() . '</li>';
        }
        echo '</ul>';
        echo '</div>';
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName
    public function post_addItem()
    {
        $input = $this->fields;

        //dropdowns : create files
        if ($input['type'] === 'dropdown') {
            //search if dropdown already exist in other container
            $found = $this->find(['id' => ['!=', $input['id']], 'name' => $input['name']]);
            //for dropdown, if already exist, don't create files
            if (empty($found)) {
                PluginFieldsDropdown::create($input);
            }
        }

        //Create label translation
        if (!isset($this->input['clone']) || !$this->input['clone']) {
            PluginFieldsLabelTranslation::createForItem($this);
        }

        $this->applyDefaultValueToExistingItems();
    }

    /**
     * Fill existing items with the default value of this field if it is set.
     */
    private function applyDefaultValueToExistingItems(): void
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($this->fields['type'] === 'header') {
            return;
        }

        if ($this->fields['multiple']) {
            $decoded = json_decode((string) $this->fields['default_value'], true);
            if (!is_array($decoded) || $decoded === []) {
                return;
            }
        } elseif ((string) $this->fields['default_value'] === '') {
            return;
        }

        $value = self::getDefaultValue($this->fields);
        if ($value === null) {
            return;
        }

        // Yes/No columns already default to 0, no need to update existing items
        if ($this->fields['type'] === 'yesno' && $value === 0) {
            return;
        }

        $sql_fields = PluginFieldsMigration::getSQLFields(
            $this->fields['name'],
            $this->fields['type'],
            ['multiple' => (bool) $this->fields['multiple']],
        );

        if (count($sql_fields) !== 1) {
            return;
        }

        $column = array_key_first($sql_fields);

        $container = new PluginFieldsContainer();
        if (!$container->getFromDB($this->fields['plugin_fields_containers_id'])) {
            return;
        }

        foreach (PluginFieldsToolbox::decodeJSONItemtypes($container->fields['itemtypes']) as $itemtype) {
            if (!class_exists($itemtype)) {
                continue;
            }

            $classname = PluginFieldsContainer::getClassname($itemtype, $container->fields['name']);
            $table     = $classname::getTable();

            if (!$DB->tableExists($table)) {
                continue;
            }

            $DB->update($table, [$column => $value], [1]);
        }
    }

    public function rawSearchOptions()
    {
        return [[
            'id'            => 2,
            'table'         => self::getTable(),
            'field'         => 'label',
            'name'          => __('Label'),
            'massiveaction' => false,
            'autocomplete'  => true,
        ], [
            'id'            => 3,
            'table'         => self::getTable(),
            'field'         => 'default_value',
            'name'          => __('Default values'),
            'massiveaction' => false,
            'autocomplete'  => true,
        ]];
    }

    public function prepareInputForClone($input)
    {
        if (array_key_exists('allowed_values', $input) && !empty($input['allowed_values'])) {
            // $input has been transformed with `Toolbox::addslashes_deep()`, and `self::prepareInputForAdd()`
            // is expecting an array, so it have to be unslashed then json decoded.
            $input['allowed_values'] = json_decode((string) $input['allowed_values']);
        } else {
            unset($input['allowed_values']);
        }

        return $input;
    }

    public function getCloneRelations(): array
    {
        return [
            PluginFieldsStatusOverride::class,
            PluginFieldsLabelTranslation::class,
        ];
    }
}
