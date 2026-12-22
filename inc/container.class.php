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

use Glpi\DBAL\QueryExpression;
use Glpi\DBAL\QueryFunction;
use Glpi\Features\Clonable;

class PluginFieldsContainer extends CommonDBTM
{
    use Clonable;

    /**
     * Input key marking an item created by a GLPI form, with the boolean true: its mandatory fields are not enforced
     * (a web request only submits strings, it cannot fake this boolean set by the form destination)
     */
    public const FROM_FORM_KEY = '_plugin_fields_from_form';

    public static string $rightname = 'config';

    /**
     * Values of the items being added, not stored yet
     */
    private static ?WeakMap $pending_values = null;

    /** @var array<int, array<string, mixed>>|null */
    private static ?array $containers = null;

    public static function canCreate(): bool
    {
        return self::canUpdate();
    }

    public static function canPurge(): bool
    {
        return self::canUpdate();
    }

    public static function titleList()
    {
        echo "<div class='center'><a class='vsubmit' href='regenerate_files.php'><i class='pointer fa fa-refresh'></i>&nbsp;"
            . __('Regenerate container files', 'fields') . "</a>&nbsp;&nbsp;<a class='vsubmit' href='export_to_yaml.php'><i class='pointer fa fa-refresh'></i>&nbsp;"
            . __('Export to YAML', 'fields') . '</a></div><br>';
    }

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
                  `id`           INT            {$default_key_sign} NOT NULL auto_increment,
                  `name`         VARCHAR(255)   DEFAULT NULL,
                  `label`        VARCHAR(255)   DEFAULT NULL,
                  `itemtypes`    LONGTEXT       DEFAULT NULL,
                  `type`         VARCHAR(255)   DEFAULT NULL,
                  `subtype`      VARCHAR(255)   DEFAULT NULL,
                  `entities_id`  INT            {$default_key_sign} NOT NULL DEFAULT '0',
                  `is_recursive` TINYINT        NOT NULL DEFAULT '0',
                  `is_active`    TINYINT        NOT NULL DEFAULT '0',
                  PRIMARY KEY    (`id`),
                  KEY            `entities_id`  (`entities_id`)
               ) ENGINE=InnoDB DEFAULT CHARSET={$default_charset} COLLATE={$default_collation} ROW_FORMAT=DYNAMIC;";
            $DB->doQuery($query);
        }

        // multiple itemtype for one container
        if (!$DB->fieldExists($table, 'itemtypes')) {
            $migration->changeField($table, 'itemtype', 'itemtypes', 'longtext');
            $migration->migrationOneTable($table);

            $DB->update(
                $table,
                [
                    'itemtypes' => new QueryExpression(
                        sprintf(
                            'CONCAT(%s, %s, %s)',
                            $DB->quoteValue('[\"'),
                            $DB->quoteName('itemtype'),
                            $DB->quoteValue('\"]'),
                        ),
                    ),
                ],
                [1],
            );
        }

        //add display preferences for this class
        $d_pref = new DisplayPreference();
        $found  = $d_pref->find(['itemtype' => self::class]);
        if (count($found) === 0) {
            for ($i = 2; $i <= 5; $i++) {
                $DB->updateOrInsert(
                    DisplayPreference::getTable(),
                    [
                        'itemtype' => self::class,
                        'num'      => $i,
                        'rank'     => $i - 1,
                        'users_id' => 0,
                    ],
                    [
                        'itemtype' => self::class,
                        'num'      => $i,
                        'users_id' => 0,
                    ],
                );
            }
        }

        if (!$DB->fieldExists($table, 'subtype')) {
            $migration->addField($table, 'subtype', 'VARCHAR(255) DEFAULT NULL', ['after' => 'type']);
            $migration->migrationOneTable($table);
        }


        // Get containers with PluginGenericobject itemtype
        $data = $DB->request([
            'FROM'   => $table,
            'WHERE'  => [
                new QueryExpression(
                    $table . ".itemtypes LIKE '%PluginGenericobject%'",
                ),
            ],
        ]);

        if (count($data) > 0) {

            // Get itemtypes from PluginGenericobject
            if ($DB->tableExists('glpi_plugin_genericobject_types')) {
                $migration_genericobject_itemtype = PluginFieldsMigration::getGenericObjectTypes();

                // Get containers with PluginGenericobject itemtype
                $result = $DB->request([
                    'FROM'   => $table,
                    'WHERE'  => [
                        new QueryExpression(
                            $table . ".itemtypes LIKE '%PluginGenericobject%'",
                        ),
                    ],
                ]);

                $container_class = new self();
                foreach ($result as $container) {
                    self::generateTemplate($container);
                    $container_name = $container['name'];
                    foreach (json_decode((string) $container['itemtypes']) as $itemtype) {
                        $classname = self::getClassname($itemtype, $container['name']);
                        // prevent usage of plugin class if not loaded
                        if (!class_exists($classname)) {
                            continue;
                        }

                        $old_table = $classname::getTable();
                        // Rename genericobject container table
                        if (
                            $DB->tableExists($old_table)
                            && isset($migration_genericobject_itemtype[$itemtype])
                            && str_contains($old_table, 'glpi_plugin_fields_plugingenericobject' . $migration_genericobject_itemtype[$itemtype]['genericobject_name'])
                        ) {
                            $new_itemtype = $migration_genericobject_itemtype[$itemtype]['itemtype'];
                            // Limit table names to 64 chars (MySQL limit)
                            while (strlen(getTableForItemType(self::getClassname($new_itemtype, $container_name))) > 64) {
                                $container_name = substr((string) $container_name, 0, -1);
                            }

                            $new_table = getTableForItemType(self::getClassname($new_itemtype, $container_name));
                            $migration->renameTable($old_table, $new_table);
                        }
                    }

                    // Update old genericobject itemtypes in container
                    $map = array_column($migration_genericobject_itemtype, 'itemtype', 'genericobject_itemtype');
                    $itemtypes = strtr($container['itemtypes'], $map);
                    $update_data = [
                        'id'        => $container['id'],
                        'itemtypes' => $itemtypes,
                        'label'     => $container['label'],
                    ];
                    if ($container_name !== $container['name']) {
                        $update_data['name'] = $container_name;
                    }

                    $container_class->update($update_data);
                }
            } else {
                throw new RuntimeException(
                    'The Fields plugin is referencing a GenericObject class, but the corresponding table glpi_plugin_genericobject_types could not be found in the database.',
                );
            }
        }

        return true;
    }

    /**
     * Install or update user data.
     *
     * @param Migration $migration Migration instance
     * @param string    $version   Plugin current version
     *
     * @return boolean
     */
    public static function installUserData(Migration $migration, $version)
    {
        /** @var DBmysql $DB */
        global $DB;

        // Quarantine generated class files: hides stale ones from the autoloader, purged once migration succeeds.
        foreach (glob(PLUGINFIELDS_CLASS_PATH . '/*.class.php') ?: [] as $existing_file) {
            if (str_ends_with($existing_file, 'dropdown.class.php')) {
                continue;
            }

            rename($existing_file, $existing_file . '.bak');
        }

        // Disable oversized-table containers instead of crashing.
        $obj               = new self();
        $active_containers = $obj->find(['is_active' => 1]);
        foreach ($active_containers as $container) {
            if (empty($container['itemtypes'])) {
                continue;
            }

            $itemtypes = PluginFieldsToolbox::decodeJSONItemtypes($container['itemtypes']);
            if (!is_array($itemtypes)) {
                continue;
            }

            $too_long = false;
            foreach ($itemtypes as $itemtype) {
                $table = getTableForItemType(self::getClassname($itemtype, $container['name']));
                if (strlen($table) > 64) {
                    $too_long = true;
                    break;
                }
            }

            if (!$too_long) {
                continue;
            }

            $DB->update(
                self::getTable(),
                ['is_active' => 0],
                ['id' => $container['id']],
            );

            $migration->addWarningMessage(sprintf(
                __('Container #%1$d (%2$s) disabled: table name too long. Rename it from its edit form to reactivate it.', 'fields'),
                $container['id'],
                $container['name'],
            ));
        }

        // -> 0.90-1.3: generated class moved
        // Drop them, they will be regenerated
        $obj        = new self();
        $containers = $obj->find();
        foreach ($containers as $container) {
            $itemtypes = [];
            if (!empty($container['itemtypes'])) {
                $decoded = PluginFieldsToolbox::decodeJSONItemtypes($container['itemtypes'], true);
                if (is_array($decoded)) {
                    $itemtypes = $decoded;
                }
            }

            foreach ($itemtypes as $itemtype) {
                $sysname        = self::getSystemName($itemtype, $container['name']);
                $class_filename = basename($sysname) . '.class.php';
                if (file_exists(PLUGINFIELDS_DIR . ('/inc/' . $class_filename))) {
                    unlink(PLUGINFIELDS_DIR . ('/inc/' . $class_filename));
                }

                $injclass_filename = basename($sysname) . 'injection.class.php';
                if (file_exists(PLUGINFIELDS_DIR . ('/inc/' . $injclass_filename))) {
                    unlink(PLUGINFIELDS_DIR . ('/inc/' . $injclass_filename));
                }
            }
        }

        // Regenerate container classes to ensure they can be used
        $migration->displayMessage(__('Regenerate containers files', 'fields'));
        $obj        = new self();
        $containers = $obj->find();
        foreach ($containers as $container) {
            self::generateTemplate($container);
        }

        // Fix containers names that were generated prior to Fields 1.9.2.
        $bad_named_containers = $DB->request(
            [
                'FROM'  => self::getTable(),
                'WHERE' => [
                    'name' => [
                        'REGEXP',
                        $DB->escape('\d+'),
                    ],
                ],
            ],
        );

        if ($bad_named_containers->count() > 0) {
            $migration->displayMessage(__('Fix container names', 'fields'));

            $toolbox = new PluginFieldsToolbox();

            foreach ($bad_named_containers as $container) {
                $old_name = $container['name'];

                // Update container name
                $new_name = $toolbox->getSystemNameFromLabel($container['label']);
                foreach (PluginFieldsToolbox::decodeJSONItemtypes($container['itemtypes']) as $itemtype) {
                    while (strlen(getTableForItemType(self::getClassname($itemtype, $new_name))) > 64) {
                        // limit tables names to 64 chars (MySQL limit)
                        $new_name = substr($new_name, 0, -1);
                    }
                }

                $container['name'] = $new_name;
                $container_obj     = new PluginFieldsContainer();
                $container_obj->update(
                    $container,
                    false,
                );

                // Rename container tables and itemtype if needed
                foreach (PluginFieldsToolbox::decodeJSONItemtypes($container['itemtypes']) as $itemtype) {
                    $migration->renameItemtype(
                        self::getClassname($itemtype, $old_name),
                        self::getClassname($itemtype, $new_name),
                    );
                }
            }
        }

        //Computer OS tab is no longer part of computer object. Moving to main
        $ostab = self::findContainer(Computer::class, 'domtab', Computer::class . '$1');
        if ($ostab) {
            //check if we already have a container on Computer main tab
            $comptab = self::findContainer(Computer::class, 'dom');
            if ($comptab) {
                $oscontainer = new PluginFieldsContainer();
                $oscontainer->getFromDB($ostab);

                $compcontainer = new PluginFieldsContainer();
                $compcontainer->getFromDB($comptab);

                $fields = new PluginFieldsField();
                $fieldsdata = $fields->find(['plugin_fields_containers_id' => $ostab]);

                $classname = self::getClassname(Computer::class, $oscontainer->fields['name']);
                $dbu = new DbUtils();
                $osdata    = $dbu->getItemForItemtype($classname);
                $classname = self::getClassname(Computer::class, $compcontainer->fields['name']);
                $compdata  = $dbu->getItemForItemtype($classname);

                $fieldnames = [];
                //add fields to compcontainer
                foreach ($fieldsdata as $field) {
                    $newname    = $field['name'];
                    $compfields = $fields->find(['plugin_fields_containers_id' => $comptab, 'name' => $newname]);
                    if ($compfields) {
                        $newname .= '_os';
                        $DB->update(
                            'glpi_plugin_fields_fields',
                            [
                                'name' => $newname,
                            ],
                            [
                                'name'                        => $field['name'],
                                'plugin_fields_containers_id' => $ostab,
                            ],
                        );
                    }

                    if ($compdata instanceof PluginFieldsAbstractContainerInstance) {
                        $compdata->addField($newname, $field['type']);
                    }

                    $fieldnames[$field['name']] = $newname;
                }

                $DB->update(
                    'glpi_plugin_fields_fields',
                    [
                        'plugin_fields_containers_id' => $comptab,
                    ],
                    [
                        'plugin_fields_containers_id' => $ostab,
                    ],
                );
                $DB->delete(
                    'glpi_plugin_fields_containers',
                    [
                        'id' => $ostab,
                    ],
                );

                //migrate existing data
                $existings = $osdata->find();
                foreach ($existings as $existing) {
                    $data = [];
                    foreach ($fieldnames as $oldname => $newname) {
                        $data[$newname] = $existing[$oldname];
                    }

                    $compdata->add($data);
                }

                //drop old table
                $DB->doQuery('DROP TABLE ' . $osdata::getTable());
            } else {
                $DB->update(
                    'glpi_plugin_fields_containers',
                    [
                        'type'    => 'dom',
                        'subtype' => null,
                    ],
                    [
                        'id' => $ostab,
                    ],
                );
            }
        }


        //Ticket Solution tab no longer exist disable it
        //Problem Solution tab no longer exist disable it
        //Change Analysis / Solution / Plans no longer exist disable it
        $DB->update(
            'glpi_plugin_fields_containers',
            [
                'is_active' => 0,
            ],
            [
                'type' => 'domtab',
                [
                    'OR' => [
                        ['subtype' => ['LIKE', 'Ticket$2']],
                        ['subtype' => ['LIKE', 'Problem$2']],
                        ['subtype' => ['LIKE', 'Change$%']],
                    ],
                ],
            ],
        );

        // Ensure data is update before regenerating files.
        $migration->executeMigration();

        // Regenerate files and install missing tables
        $migration->displayMessage(__('Updating generated containers files', 'fields'));

        $obj        = new self();
        $containers = $obj->find();
        foreach ($containers as $container) {
            $itemtypes = PluginFieldsToolbox::decodeJSONItemtypes($container['itemtypes']);
            if (is_array($itemtypes)) {
                foreach ($itemtypes as $itemtype) {
                    if (strlen(getTableForItemType(self::getClassname($itemtype, $container['name']))) > 64) {
                        // Table name still too long: the container was just disabled above, skip it.
                        continue 2;
                    }
                }
            }

            self::create($container);
        }

        // Migration succeeded: remaining quarantined files are stale for good.
        foreach (glob(PLUGINFIELDS_CLASS_PATH . '/*.class.php.bak') ?: [] as $stale_file) {
            unlink($stale_file);
        }

        return true;
    }

    public static function uninstall()
    {
        /** @var DBmysql $DB */
        global $DB;

        //uninstall container table and class
        $obj        = new self();
        $containers = $obj->find();
        foreach ($containers as $container) {
            $obj->delete(['id' => $container['id']]);
        }

        //drop global container table
        $DB->doQuery('DROP TABLE IF EXISTS `' . self::getTable() . '`');

        //delete display preferences for this item
        $pref = new DisplayPreference();
        $pref->deleteByCriteria([
            'itemtype' => self::class,
        ]);

        return true;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName
    public function post_getEmpty()
    {
        $this->fields['is_active']    = 1;
        $this->fields['is_recursive'] = 1;
    }

    public function rawSearchOptions()
    {
        return [[
            'id'            => 1,
            'table'         => self::getTable(),
            'field'         => 'name',
            'name'          => __('Name'),
            'datatype'      => 'itemlink',
            'itemlink_type' => static::class,
            'massiveaction' => false,
        ], [
            'id'            => 2,
            'table'         => self::getTable(),
            'field'         => 'label',
            'name'          => __('Label'),
            'datatype'      => 'itemlink',
            'itemlink_type' => static::class,
            'massiveaction' => false,
            'autocomplete'  => true,
        ], [
            'id'            => 3,
            'table'         => self::getTable(),
            'field'         => 'itemtypes',
            'name'          => __('Associated item type'),
            'datatype'      => 'specific',
            'massiveaction' => false,
            'nosearch'      => true,
        ], [
            'id'            => 4,
            'table'         => self::getTable(),
            'field'         => 'type',
            'name'          => __('Type'),
            'searchtype'    => ['equals', 'notequals'],
            'massiveaction' => false,
        ], [
            'id'         => 5,
            'table'      => self::getTable(),
            'field'      => 'is_active',
            'name'       => __('Active'),
            'datatype'   => 'bool',
            'searchtype' => ['equals', 'notequals'],
        ], [
            'id'            => 6,
            'table'         => 'glpi_entities',
            'field'         => 'completename',
            'name'          => __('Entity'),
            'massiveaction' => false,
            'datatype'      => 'dropdown',
        ], [
            'id'            => 7,
            'table'         => self::getTable(),
            'field'         => 'is_recursive',
            'name'          => __('Child entities'),
            'massiveaction' => false,
            'datatype'      => 'bool',
        ], [
            'id'            => 8,
            'table'         => self::getTable(),
            'field'         => 'id',
            'name'          => __('ID'),
            'datatype'      => 'number',
            'massiveaction' => false,
        ]];
    }

    public static function getSpecificValueToDisplay($field, $values, array $options = [])
    {
        if (!is_array($values)) {
            $values = [$field => $values];
        }

        switch ($field) {
            case 'type':
                $types = self::getTypes();

                return $types[$values[$field]];
            case 'itemtypes':
                $types = PluginFieldsToolbox::decodeJSONItemtypes($values[$field]);
                $obj   = '';
                $count = count($types);
                $i     = 1;
                foreach ($types as $type) {
                    // prevent usage of plugin class if not loaded
                    if (!class_exists($type)) {
                        continue;
                    }

                    $name_type = getItemForItemtype($type);

                    if ($name_type !== false) {
                        $obj .= $name_type->getTypeName(2);
                        if ($count > $i) {
                            $obj .= ', ';
                        }

                        $i++;
                    }
                }

                return $obj;
        }

        return '';
    }

    public function getValueToSelect($field_id_or_search_options, $name = '', $values = '', $options = [])
    {
        switch ($field_id_or_search_options['table'] . '.' . $field_id_or_search_options['field']) {
            // For searchoption "Type"
            case $this->getTable() . '.type':
                $options['display'] = false;

                return Dropdown::showFromArray($name, self::getTypes(), $options);
            case $this->getTable() . '.itemtypes':
                $options['display'] = false;

                return Dropdown::showFromArray($name, self::getItemtypes(false), $options);
        }

        return parent::getValueToSelect($field_id_or_search_options, $name, $values, $options);
    }

    public function defineTabs($options = [])
    {
        $ong = [];
        $this->addDefaultFormTab($ong);
        $this->addStandardTab('PluginFieldsField', $ong, $options);
        $this->addStandardTab('PluginFieldsStatusOverride', $ong, $options);
        $this->addStandardTab('PluginFieldsProfile', $ong, $options);
        $this->addStandardTab('PluginFieldsContainerDisplayCondition', $ong, $options);
        $this->addStandardTab('PluginFieldsLabelTranslation', $ong, $options);

        return $ong;
    }


    public function prepareInputForUpdate($input)
    {
        // sanitize label only; name is intentionally left untouched here (see migration callers)
        if (isset($input['label']) && !empty($input['label'])) {
            $input['label'] = PluginFieldsToolbox::sanitizeLabel((string) $input['label']);
        }

        if (isset($input['itemtypes'])) {
            $itemtypes = is_array($input['itemtypes'])
                ? $input['itemtypes']
                : PluginFieldsToolbox::decodeJSONItemtypes((string) $input['itemtypes']);
            if (!is_array($itemtypes) || $itemtypes === [] || !$this->areValidItemtypeNames($itemtypes)) {
                Session::AddMessageAfterRedirect(__('At least one selected object is not a valid element type', 'fields'), false, ERROR);

                return false;
            }

            $input['itemtypes'] = json_encode(array_values($itemtypes));
        }

        if (
            (int) ($input['is_active'] ?? 0) === 1
            && $this->getOversizedTable($input['name'] ?? null) !== null
        ) {
            Session::AddMessageAfterRedirect(__('Table name too long: rename the container to reactivate it.', 'fields'), false, ERROR);

            return false;
        }

        return $input;
    }

    /**
     * Get the first generated table name exceeding the MySQL 64 chars limit.
     *
     * @param string|null $name Container name to check, defaults to the current one.
     */
    private function getOversizedTable(?string $name = null): ?string
    {
        $name ??= $this->fields['name'];
        $itemtypes = PluginFieldsToolbox::decodeJSONItemtypes($this->fields['itemtypes'] ?? '');
        if (!is_array($itemtypes)) {
            return null;
        }

        foreach ($itemtypes as $itemtype) {
            $table = getTableForItemType(self::getClassname($itemtype, $name));
            if (strlen($table) > 64) {
                return $table;
            }
        }

        return null;
    }

    private function areValidItemtypeNames(array $itemtypes): bool
    {
        foreach ($itemtypes as $itemtype) {
            if (!is_string($itemtype) || preg_match('/^[A-Za-z_][A-Za-z0-9_\\\\]*$/', $itemtype) !== 1) {
                return false;
            }
        }

        return true;
    }

    public function prepareInputForAdd($input)
    {
        if (empty($input['itemtypes'])) {
            Session::AddMessageAfterRedirect(
                __(
                    'You cannot add block without associated element type',
                    'fields',
                ),
                false,
                ERROR,
            );

            return false;
        }

        if (!is_array($input['itemtypes'])) {
            $input['itemtypes'] = [$input['itemtypes']];
        }

        if (!$this->areValidItemtypeNames($input['itemtypes'])) {
            Session::AddMessageAfterRedirect(__('At least one selected object is not a valid element type', 'fields'), false, ERROR);

            return false;
        }

        if ($input['type'] === 'dom') {
            //check for already exist dom container with this itemtype
            $found = $this->find(['type' => 'dom']);
            if (count($found) > 0) {
                foreach (array_column($found, 'itemtypes') as $founditemtypes) {
                    foreach (PluginFieldsToolbox::decodeJSONItemtypes($founditemtypes) as $founditemtype) {
                        if (in_array($founditemtype, $input['itemtypes'])) {
                            Session::AddMessageAfterRedirect(__("You cannot add several blocks with type 'Insertion in the form' on same object", 'fields'), false, ERROR);

                            return false;
                        }
                    }
                }
            }
        }

        if ($input['type'] === 'domtab') {
            //check for already exist domtab container with this itemtype on this tab
            $found = $this->find(['type' => 'domtab', 'subtype' => $input['subtype']]);
            if (count($found) > 0) {
                foreach (array_column($found, 'itemtypes') as $founditemtypes) {
                    foreach (PluginFieldsToolbox::decodeJSONItemtypes($founditemtypes) as $founditemtype) {
                        if (in_array($founditemtype, $input['itemtypes'])) {
                            Session::AddMessageAfterRedirect(__("You cannot add several blocks with type 'Insertion in the form of a specific tab' on same object tab", 'fields'), false, ERROR);

                            return false;
                        }
                    }
                }
            }

            $accepted_itemtypes = array_keys(array_merge(...array_values(self::getItemtypes(true))));
            foreach ($input['itemtypes'] as $itemtype) {
                if (!in_array($itemtype, $accepted_itemtypes)) {
                    Session::AddMessageAfterRedirect(__("At least one selected object cannot be linked with type 'Insertion in the form of a specific tab'.", 'fields'), false, ERROR);

                    return false;
                }
            }
        }

        $input = PluginFieldsToolbox::prepareLabel($input);

        //reject adding when container name is too long for mysql table name
        foreach ($input['itemtypes'] as $itemtype) {
            $tmp = getTableForItemType(self::getClassname($itemtype, $input['name']));
            if (strlen($tmp) > 64) {
                Session::AddMessageAfterRedirect(
                    __('Container name is too long for database (digits in name are replaced by characters, try to remove them)', 'fields'),
                    false,
                    ERROR,
                );

                return false;
            }
        }

        //check for already existing container with same name
        $found = $this->find(['name' => $input['name']]);
        if (count($found) > 0) {
            foreach (array_column($found, 'itemtypes') as $founditemtypes) {
                foreach (PluginFieldsToolbox::decodeJSONItemtypes($founditemtypes) as $founditemtype) {
                    if (in_array($founditemtype, $input['itemtypes'])) {
                        Session::AddMessageAfterRedirect(__('You cannot add several blocs with identical name on same object', 'fields'), false, ERROR);

                        return false;
                    }
                }
            }
        }

        $input['itemtypes'] = json_encode($input['itemtypes']);

        return $input;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName
    public function post_addItem()
    {
        self::$containers = null;

        if (!isset($this->input['clone']) || !$this->input['clone']) {
            //create profiles associated to this container
            PluginFieldsProfile::createForContainer($this);
            //Create label translation
            PluginFieldsLabelTranslation::createForItem($this);
        }

        self::create($this->fields);
    }

    public static function create($fields)
    {
        //create class file
        if (!self::generateTemplate($fields)) {
            return false;
        }

        foreach (PluginFieldsToolbox::decodeJSONItemtypes($fields['itemtypes']) as $itemtype) {
            //install table for receive field
            if (class_exists($itemtype)) {
                $classname = self::getClassname($itemtype, $fields['name']);
                $classname::install();
            }
        }

        return null;
    }

    public static function generateTemplate($fields)
    {
        if (!isset($fields['itemtypes'], $fields['name'], $fields['id'], $fields['label'])) {
            return false;
        }

        $itemtypes = [];
        if ((string) $fields['itemtypes'] !== '') {
            $decoded = PluginFieldsToolbox::decodeJSONItemtypes($fields['itemtypes'], true);
            if (is_array($decoded)) {
                $itemtypes = $decoded;
            }
        }

        $fields['name'] = PluginFieldsToolbox::sanitizeLabel((string) $fields['name']);
        $fields['id'] = (int) PluginFieldsToolbox::sanitizeLabel((string) $fields['id']);
        $fields['label'] = PluginFieldsToolbox::sanitizeLabel((string) $fields['label']);

        foreach ($itemtypes as $itemtype) {
            $sysname   = self::getSystemName($itemtype, $fields['name']);
            $classname = self::getClassname($itemtype, $fields['name']);
            $class_filename = basename($sysname) . '.class.php';
            $injection_filename = basename($sysname) . 'injection.class.php';

            // prevent usage of plugin class if not loaded
            if (!class_exists($itemtype)) {
                //remove file
                if (file_exists(PLUGINFIELDS_CLASS_PATH . ('/' . $class_filename))) {
                    unlink(PLUGINFIELDS_CLASS_PATH . ('/' . $class_filename));
                }

                if (file_exists(PLUGINFIELDS_CLASS_PATH . ('/' . $injection_filename))) {
                    unlink(PLUGINFIELDS_CLASS_PATH . ('/' . $injection_filename));
                }

                continue;
            }

            if ($sysname === '' || $sysname === '0' || ($classname === '' || $classname === '0')) {
                continue;
            }

            $template_class = file_get_contents(PLUGINFIELDS_DIR . '/templates/container.class.tpl');
            $template_class = str_replace(
                ['%%CLASSNAME%%', '%%ITEMTYPE%%', '%%CONTAINER%%', '%%ITEMTYPE_RIGHT%%'],
                [
                    $classname,
                    var_export($itemtype, true),
                    var_export($fields['id'], true),
                    var_export($itemtype::$rightname, true),
                ],
                $template_class,
            );

            $class_filename = basename($sysname) . '.class.php';
            $filepath = rtrim(PLUGINFIELDS_CLASS_PATH, '/') . '/' . $class_filename;
            if (file_put_contents($filepath, $template_class) === false) {
                Toolbox::logInFile('php-errors', 'Error : class file creation - ' . $class_filename);
                return false;
            }

            // Generate Datainjection files
            $template_class = file_get_contents(PLUGINFIELDS_DIR . '/templates/injection.class.tpl');
            if ($template_class === false) {
                Toolbox::logInFile('php-errors', 'Error: unable to load injection.class.tpl template.');
                return false;
            }

            $template_class = str_replace(
                ['%%CLASSNAME%%', '%%ITEMTYPE%%', '%%CONTAINER_ID%%', '%%CONTAINER_NAME%%'],
                [
                    $classname,
                    var_export($itemtype, true),
                    var_export($fields['id'], true),
                    var_export($fields['label'], true),
                ],
                $template_class,
            );

            $class_filename = basename($sysname) . 'injection.class.php';
            $filepath = rtrim(PLUGINFIELDS_CLASS_PATH, '/') . '/' . $class_filename;
            if (file_put_contents($filepath, $template_class) === false) {
                Toolbox::logInFile('php-errors', 'Error: datainjection class file creation - ' . $class_filename);
                return false;
            }
        }

        return true;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName
    public function post_updateItem($history = true)
    {
        parent::post_updateItem($history);
        self::$containers = null;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName
    public function post_purgeItem()
    {
        parent::post_purgeItem();
        self::$containers = null;
    }

    // phpcs:ignore PSR1.Methods.CamelCapsMethodName
    public function pre_deleteItem()
    {
        /** @var DBmysql $DB */
        global $DB;

        $_SESSION['delete_container'] = true;

        foreach (PluginFieldsToolbox::decodeJSONItemtypes($this->fields['itemtypes']) as $itemtype) {
            $classname          = self::getClassname($itemtype, $this->fields['name']);
            $sysname            = self::getSystemName($itemtype, $this->fields['name']);
            $class_filename     = basename($sysname) . '.class.php';
            $injection_filename = basename($sysname) . 'injection.class.php';

            //delete fields
            $field_obj = new PluginFieldsField();
            $field_obj->deleteByCriteria([
                'plugin_fields_containers_id' => $this->fields['id'],
            ]);

            //delete display condition
            $field_obj = new PluginFieldsContainerDisplayCondition();
            $field_obj->deleteByCriteria([
                'plugin_fields_containers_id' => $this->fields['id'],
            ]);

            //delete profiles
            $profile_obj = new PluginFieldsProfile();
            $profile_obj->deleteByCriteria([
                'plugin_fields_containers_id' => $this->fields['id'],
            ]);

            //delete label translations
            $translation_obj = new PluginFieldsLabelTranslation();
            $translation_obj->deleteByCriteria([
                'itemtype' => static::class,
                'items_id' => $this->fields['id'],
            ]);

            //delete table
            if (class_exists($classname)) {
                $classname::uninstall();
            } else {
                //class does not exists; try to remove any existing table
                $tablename = getTableForItemType($classname);
                $DB->doQuery(sprintf('DROP TABLE IF EXISTS `%s`', $tablename));
            }

            //clean session
            unset($_SESSION['delete_container']);

            //remove file
            if (file_exists(PLUGINFIELDS_CLASS_PATH . ('/' . $class_filename))) {
                unlink(PLUGINFIELDS_CLASS_PATH . ('/' . $class_filename));
            }

            if (file_exists(PLUGINFIELDS_CLASS_PATH . ('/' . $injection_filename))) {
                unlink(PLUGINFIELDS_CLASS_PATH . ('/' . $injection_filename));
            }
        }

        return true;
    }

    public static function preItemPurge($item)
    {
        /** @var DBmysql $DB */
        global $DB;

        $itemtype           = $item::class;
        $containers         = new self();
        $founded_containers = $containers->find();
        foreach ($founded_containers as $container) {
            $itemtypes = PluginFieldsToolbox::decodeJSONItemtypes($container['itemtypes']);
            if (in_array($itemtype, $itemtypes)) {
                $classname = self::getClassname($itemtype, $container['name']);
                if (!$DB->tableExists(getTableForItemType($classname))) {
                    // Disabled oversized container: no table to purge from.
                    continue;
                }

                $fields = new $classname();
                $fields->deleteByCriteria(['itemtype' => $itemtype, 'items_id' => $item->fields['id']], true);
            }
        }

        return true;
    }

    public static function getTypeName($nb = 0)
    {
        return __('Block', 'fields');
    }

    /**
     * Rename an oversized-table container, then reactivate it.
     *
     * @param int    $id       Container ID.
     * @param string $new_name New internal name.
     */
    public static function renameOversizedContainer(int $id, string $new_name): bool
    {
        /** @var DBmysql $DB */
        global $DB;

        $container = new self();
        if (!$container->getFromDB($id)) {
            Session::AddMessageAfterRedirect(sprintf(__('Unknown container #%d.', 'fields'), $id), false, ERROR);

            return false;
        }

        $itemtypes = PluginFieldsToolbox::decodeJSONItemtypes($container->fields['itemtypes']);
        if (!is_array($itemtypes) || $itemtypes === []) {
            Session::AddMessageAfterRedirect(__('No associated item type.', 'fields'), false, ERROR);

            return false;
        }

        if ($container->getOversizedTable() === null) {
            Session::AddMessageAfterRedirect(__('Container is not oversized.', 'fields'), false, ERROR);

            return false;
        }

        // getSystemNameFromLabel() falls back to a random name when no alphanumeric char remains
        if (preg_match('/[\da-z]/i', $new_name) !== 1) {
            Session::AddMessageAfterRedirect(__('Invalid name.', 'fields'), false, ERROR);

            return false;
        }

        $toolbox  = new PluginFieldsToolbox();
        $new_name = $toolbox->getSystemNameFromLabel($new_name);

        $too_long_tables = [];
        foreach ($itemtypes as $itemtype) {
            $table = getTableForItemType(self::getClassname($itemtype, $new_name));
            if (strlen($table) > 64) {
                $too_long_tables[] = $table;
            }
        }

        if ($too_long_tables !== []) {
            Session::AddMessageAfterRedirect(sprintf(
                __('Still too long: %s.', 'fields'),
                implode(', ', $too_long_tables),
            ), false, ERROR);

            return false;
        }

        $found = $container->find(['name' => $new_name]);
        foreach ($found as $other) {
            if ((int) $other['id'] === $id) {
                continue;
            }

            $other_itemtypes = PluginFieldsToolbox::decodeJSONItemtypes($other['itemtypes']);
            if (is_array($other_itemtypes) && array_intersect($itemtypes, $other_itemtypes) !== []) {
                Session::AddMessageAfterRedirect(__('Name already used for this item type.', 'fields'), false, ERROR);

                return false;
            }
        }

        $plugin = new Plugin();
        $plugin->getFromDBbyDir('fields');

        $migration = new Migration((string) ($plugin->fields['version'] ?? ''));

        $old_name = $container->fields['name'];

        foreach ($itemtypes as $itemtype) {
            $new_table = getTableForItemType(self::getClassname($itemtype, $new_name));
            $old_table = getTableForItemType(self::getClassname($itemtype, $old_name));

            if ($new_table !== $old_table && $DB->tableExists($new_table)) {
                Session::AddMessageAfterRedirect(sprintf(__('Table %s already exists.', 'fields'), $new_table), false, ERROR);

                return false;
            }
        }

        $claimed_orphans = [];
        $data_preserved  = false;
        foreach ($itemtypes as $itemtype) {
            $new_table = getTableForItemType(self::getClassname($itemtype, $new_name));

            $old_table = getTableForItemType(self::getClassname($itemtype, $old_name));
            if (!$DB->tableExists($old_table)) {
                $old_table = self::findOrphanTableForContainer($id, $itemtype, $claimed_orphans);
            }

            if ($old_table === null || !$DB->tableExists($old_table)) {
                continue;
            }

            $claimed_orphans[] = $old_table;

            // Rename even when empty: install() only creates base columns, not the custom field ones.
            if (countElementsInTable($old_table) > 0) {
                $data_preserved = true;
            }

            $migration->renameTable($old_table, $new_table);
        }

        $DB->clearSchemaCache();

        $migration->executeMigration();

        $container->update([
            'id'        => $id,
            'name'      => $new_name,
            'is_active' => 1,
        ]);

        $container->getFromDB($id);
        self::create($container->fields);

        $message = $data_preserved
            ? sprintf(__('Renamed to "%s" and reactivated, existing data preserved.', 'fields'), $new_name)
            : sprintf(__('Renamed to "%s" and reactivated, no existing data found.', 'fields'), $new_name);
        Session::AddMessageAfterRedirect($message, false, INFO);

        return true;
    }

    /**
     * Find an orphaned table belonging to this container.
     *
     * @param int      $container_id     Container ID.
     * @param string   $itemtype         Item type the orphan table must have been generated for.
     * @param string[] $already_claimed  Orphan tables already assigned to another itemtype in this call.
     */
    private static function findOrphanTableForContainer(int $container_id, string $itemtype, array $already_claimed): ?string
    {
        /** @var DBmysql $DB */
        global $DB;

        $orphaned = array_diff(
            PluginFieldsMigration::checkContainerTablesConsistency()['orphaned'],
            $already_claimed,
        );

        // Primary match: `plugin_fields_containers_id` and `itemtype` are both DEFAULTed
        // at table creation time, a link that survives any later name corruption. Matching
        // on both is required when a container spans several item types, since every one
        // of its orphan tables shares the same `plugin_fields_containers_id` default.
        $by_default = [];
        foreach ($orphaned as $table) {
            $matches_container = false;
            $matches_itemtype  = false;
            foreach ($DB->listFields($table) as $column) {
                if ($column['Field'] === 'plugin_fields_containers_id' && (int) $column['Default'] === $container_id) {
                    $matches_container = true;
                }

                if ($column['Field'] === 'itemtype' && $column['Default'] === $itemtype) {
                    $matches_itemtype = true;
                }
            }

            if ($matches_container && $matches_itemtype) {
                $by_default[] = $table;
            }
        }

        if (count($by_default) === 1) {
            return $by_default[0];
        }

        // Fallback for tables predating that default: match by custom field columns.
        $expected_columns = PluginFieldsMigration::getValidFieldsForContainer($container_id);
        if ($expected_columns === []) {
            return null;
        }

        sort($expected_columns);

        $base_columns = ['id', 'items_id', 'itemtype', 'plugin_fields_containers_id', 'entities_id'];
        $candidates   = [];
        foreach (array_diff($orphaned, $by_default) as $table) {
            $columns = array_diff(array_column($DB->listFields($table), 'Field'), $base_columns);
            sort($columns);

            if ($columns === $expected_columns) {
                $candidates[] = $table;
            }
        }

        return count($candidates) === 1 ? $candidates[0] : null;
    }

    public function showForm($ID, $options = [])
    {
        /** @var array $CFG_GLPI */
        global $CFG_GLPI;

        $this->initForm($ID, $options);

        if (!$this->isNewID($ID)) {
            $btn_url    = $CFG_GLPI['root_doc'] . '/plugins/fields/front/export_to_yaml.php?id=' . $ID;
            $btn_label  = __('Export to YAML', 'fields');
            $export_btn = <<<HTML
                <a href="{$btn_url}" class="btn btn-ghost-secondary"
                   title="{$btn_label}"
                   data-bs-toggle="tooltip" data-bs-placement="bottom">
                    <i class="fas fa-file-export fa-lg"></i>
                </a>
HTML;
            $options['header_toolbar'] = [$export_btn];
        }

        $this->showFormHeader($options);
        $rand = mt_rand();

        echo '<tr>';
        echo "<td width='20%'>" . __('Label') . ' : </td>';
        echo "<td width='30%'>";
        echo Html::input(
            'label',
            [
                'value' => $this->fields['label'],
            ],
        );
        echo '</td>';
        echo "<td width='20%'>&nbsp;</td>";
        echo "<td width='30%'>&nbsp;</td>";
        echo '</tr>';

        echo '<tr>';
        echo '<td>' . __('Type') . ' : </td>';
        echo '<td>';
        if ($ID > 0) {
            $types = self::getTypes();
            echo $types[$this->fields['type']];
        } else {
            Dropdown::showFromArray(
                'type',
                self::getTypes(),
                [
                    'value' => $this->fields['type'],
                    'rand'  => $rand,
                ],
            );
            Ajax::updateItemOnSelectEvent(
                'dropdown_type' . $rand,
                'itemtypes_' . $rand,
                '../ajax/container_itemtypes_dropdown.php',
                [
                    'type'     => '__VALUE__',
                    'itemtype' => $this->fields['itemtypes'],
                    'subtype'  => $this->fields['subtype'],
                    'rand'     => $rand,
                ],
            );
        }

        echo '</td>';
        echo '<td>' . __('Associated item type') . ' : </td>';
        echo '<td>';
        if ($ID > 0) {
            $types = PluginFieldsToolbox::decodeJSONItemtypes($this->fields['itemtypes']);
            $obj   = '';
            $count = count($types);
            $i     = 1;
            foreach ($types as $type) {
                // prevent usage of plugin class if not loaded
                if (!class_exists($type)) {
                    continue;
                }

                $name_type = getItemForItemtype($type);
                if ($name_type !== false) {
                    $obj .= $name_type->getTypeName(2);
                    if ($count > $i) {
                        $obj .= ', ';
                    }

                    $i++;
                }
            }

            echo $obj;
        } else {
            echo sprintf("&nbsp;<span id='itemtypes_%d'>", $rand);
            self::showFormItemtype([
                'rand'    => $rand,
                'subtype' => $this->fields['subtype'],
                'type'    => $this->fields['type'],
            ]);
            echo '</span>';
        }

        echo '</td>';
        echo '</tr>';

        $display = "style='display:none'";
        if (!empty($this->fields['subtype'])) {
            $display = '';
        }

        echo sprintf("<tr id='tab_tr' %s>", $display);
        echo "<td colspan='2'></td>";
        echo '<td>' . __('Tab', 'fields') . ' : </td>';
        echo '<td>';
        echo sprintf("&nbsp;<span id='subtype_%d'></span>", $rand);
        if ($ID > 0 && !empty($this->fields['subtype'])) {
            $itemtypes = PluginFieldsToolbox::decodeJSONItemtypes($this->fields['itemtypes'], true);
            $itemtype  = array_shift($itemtypes);
            $dbu = new DbUtils();
            $item = $dbu->getItemForItemtype($itemtype);
            $item->getEmpty();
            $tabs = self::getSubtypes($item);
            echo $tabs[$this->fields['subtype']];
        }

        echo '</td>';
        echo '</tr>';

        echo '<tr>';
        echo '<td>' . __('Active') . ' : </td>';
        echo '<td>';
        $oversized_table = $this->isNewID($ID) ? null : $this->getOversizedTable();
        if ($oversized_table !== null) {
            // Reactivation goes through the rename form below.
            echo Dropdown::getYesNo(0);
        } else {
            Dropdown::showYesNo('is_active', $this->fields['is_active']);
        }

        echo '</td>';
        echo '<td>' . __('Entity') . ' : </td>';
        echo '<td>';
        Entity::dropdown(
            [
                'name'  => 'entities_id',
                'value' => $this->fields['entities_id'],
            ],
        );
        echo '</td>';
        echo '</tr>';

        echo '<tr>';
        echo '<td>' . __('Child entities') . ' : </td>';
        echo '<td>';
        Dropdown::showYesNo('is_recursive', $this->fields['is_recursive']);
        echo '</td>';
        echo '</tr>';

        if ($oversized_table !== null) {
            echo '<tr class="tab_bg_2">';
            echo '<td colspan="2">';
            echo sprintf(__('Table name too long (%s):', 'fields'), $oversized_table);
            echo '</td>';
            echo '<td>';
            echo Html::input('new_name', ['placeholder' => __('New name', 'fields')]);
            echo '</td>';
            echo '<td>';
            echo '<button type="submit" name="rename_oversized" class="btn btn-primary">' . __('Rename and reactivate', 'fields') . '</button>';
            echo '</td>';
            echo '</tr>';
        }

        $this->showFormButtons($options);

        return true;
    }

    public static function showFormItemtype($params = [])
    {
        $is_domtab = isset($params['type']) && $params['type'] == 'domtab';
        $values    = self::getItemtypes($is_domtab);

        //remove ITISolution from values if type is tab
        if (!isset($params['type']) || (isset($params['type']) && $params['type'] == 'tab')) {
            unset($values[__('Assistance')]['ITILSolution']);
        }

        $rand = $params['rand'];
        Dropdown::showFromArray(
            'itemtypes',
            $values,
            [
                'rand'                => $rand,
                'multiple'            => !$is_domtab,
                'width'               => 200,
                'display_emptychoice' => $is_domtab,
                'required'            => true,
            ],
        );

        if ($is_domtab) {
            Ajax::updateItemOnSelectEvent(
                ['dropdown_type' . $rand, 'dropdown_itemtypes' . $rand],
                'subtype_' . $rand,
                '../ajax/container_subtype_dropdown.php',
                [
                    'type'     => '__VALUE0__',
                    'itemtype' => '__VALUE1__',
                    'subtype'  => $params['subtype'],
                    'rand'     => $rand,
                ],
            );
        }
    }

    /**
     * Show subtype selection form
     *
     * @param array   $params  Parameters
     * @param boolean $display Whether to display or not; defaults to false
     *
     * @return string|null
     */
    public static function showFormSubtype($params, $display = false)
    {
        $out = '';
        $tab_tr_display = 'hide';
        if (isset($params['type']) && $params['type'] == 'domtab' && class_exists($params['itemtype'])) {
            $dbu = new DbUtils();
            $item = $dbu->getItemForItemtype($params['itemtype']);
            if ($item !== false) {
                $item->getEmpty();

                $tabs = self::getSubtypes($item);

                if (count($tabs)) {
                    // delete Log of array (don't work with this tab)
                    $tabs_to_remove = ['Log$1', 'Document_Item$1'];
                    foreach ($tabs_to_remove as $tab_to_remove) {
                        if (isset($tabs[$tab_to_remove])) {
                            unset($tabs[$tab_to_remove]);
                        }
                    }

                    // For delete <sup class='tab_nb'>number</sup> :
                    foreach ($tabs as &$value) {
                        $results = [];
                        if (preg_match_all('#<sup.*>(.+)</sup>#', (string) $value, $results)) {
                            $value = str_replace($results[0][0], '', $value);
                        }
                    }

                    $params['subtype'] ??= null;

                    $out .= Dropdown::showFromArray(
                        'subtype',
                        $tabs,
                        ['value'      => $params['subtype'],
                            'width'   => '100%',
                            'display' => false,
                        ],
                    );
                    $tab_tr_display = 'show';
                }
            }
        }

        $out .= sprintf("<div hidden data-fields-tab-tr='%s'></div>", $tab_tr_display);
        $out .= Html::script('/plugins/fields/js/container_subtype.js', [], false);

        if ($display === false) {
            return $out;
        }

        echo $out;

        return null;
    }

    /**
     * Get supported item types
     *
     * @param boolean $is_domtab Domtab or not
     *
     * @return array
     */
    public static function getItemtypes($is_domtab)
    {
        $all_itemtypes = PluginFieldsToolbox::getGlpiItemtypes();

        if ($is_domtab) {
            // Filter items that do not have tab handled
            $dbu = new DbUtils();
            foreach ($all_itemtypes as $section => $itemtypes) {
                $all_itemtypes[$section] = array_filter(
                    $itemtypes,
                    function ($itemtype) use ($dbu) {
                        $item = $dbu->getItemForItemtype($itemtype);
                        $item->getEmpty();
                        return count(self::getSubtypes($item)) > 0;
                    },
                    ARRAY_FILTER_USE_KEY,
                );
            }

            // Filter groupts that do not have items handled
            $all_itemtypes = array_filter($all_itemtypes);
        }

        return $all_itemtypes;
    }

    public static function getTypes()
    {
        return [
            'tab'    => __('Add tab', 'fields'),
            'dom'    => __('Insertion in the form (before save button)', 'fields'),
            'domtab' => __('Insertion in the form of a specific tab (before save button)', 'fields'),
        ];
    }

    public static function getEntries($type = 'tab', $full = false): array
    {
        /** @var DBmysql $DB */
        global $DB;

        if (!$DB->tableExists(self::getTable())) {
            return [];
        }

        $itemtypes = [];
        $found     = array_filter(
            self::getContainers(),
            fn(array $container): bool => $container['is_active'] == 1 && ($type === 'all' || $container['type'] === $type),
        );

        if (
            $found === []
            || Session::isCron()
            || !isset($_SESSION['glpiactiveprofile']['id'])
            || $_SESSION['glpiactiveprofile']['id'] == null
        ) {
            return $itemtypes;
        }

        // First pass: entity restriction. Visibility is computed once per entity instead of
        // once per container, as getSonsOf() of a high level entity can be thousands of rows.
        $visible           = [];
        $active_entities   = array_flip($_SESSION['glpiactiveentities']);
        $visible_by_entity = [];
        foreach ($found as $item) {
            if (!isset($active_entities[(int) $item['entities_id']])) {
                if ($item['is_recursive'] == 1) {
                    $visible_by_entity[$item['entities_id']] ??= array_intersect_key(
                        array_flip(getSonsOf('glpi_entities', $item['entities_id'])),
                        $active_entities,
                    ) !== [];
                    if (!$visible_by_entity[$item['entities_id']]) {
                        continue;
                    }
                } else {
                    continue;
                }
            }

            $visible[$item['id']] = $item;
        }

        // Rights of the active profile on all visible containers, in a single query.
        $rights = PluginFieldsProfile::getRightsOnContainers(
            (int) $_SESSION['glpiactiveprofile']['id'],
            array_keys($visible),
        );

        foreach ($visible as $item) {
            //profiles restriction
            if (($rights[$item['id']] ?? 0) < READ) {
                continue;
            }

            $jsonitemtypes = PluginFieldsToolbox::decodeJSONItemtypes($item['itemtypes']);
            //show more info or not
            foreach ($jsonitemtypes as $v) {
                if ($full) {
                    //check for translation
                    $item['itemtype']             = static::class;
                    $label                        = PluginFieldsLabelTranslation::getLabelFor($item);
                    $itemtypes[$v][$item['name']] = $label;
                } else {
                    $itemtypes[] = $v;
                }
            }
        }

        return $itemtypes;
    }

    public static function getUsedItemtypes($type = 'all', $must_be_active = false)
    {
        $itemtypes = [];
        $containers = array_filter(
            self::getContainers(),
            fn(array $container): bool => ($type === 'all' || $container['type'] === $type)
                && (!$must_be_active || $container['is_active'] == 1),
        );

        foreach (array_unique(array_column($containers, 'itemtypes')) as $json_itemtypes) {
            $jsonitemtype = PluginFieldsToolbox::decodeJSONItemtypes($json_itemtypes);
            if (is_array($jsonitemtype)) {
                $itemtypes = array_merge($itemtypes, $jsonitemtype);
            }
        }

        return $itemtypes;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private static function getContainers(): array
    {
        return self::$containers ??= (new self())->find([], 'label');
    }

    public function getTabNameForItem(CommonGLPI $item, $withtemplate = 0)
    {
        if ($withtemplate) {
            //Do not display tab from template or from item created from template
            return '';
        }

        $itemtypes = self::getEntries('tab', true);
        if (isset($itemtypes[$item::class]) && $item instanceof CommonDBTM) {
            $tabs_entries = [];
            $container    = new self();
            foreach ($itemtypes[$item::class] as $tab_name => $tab_label) {
                // needs to check if entity of item is in hierachy of $tab_name
                foreach ($container->find(['is_active' => 1, 'name' => $tab_name]) as $data) {
                    $dataitemtypes = PluginFieldsToolbox::decodeJSONItemtypes($data['itemtypes']);
                    if (in_array($item::class, $dataitemtypes)) {
                        $entities = [$data['entities_id']];
                        if ($data['is_recursive']) {
                            $entities = getSonsOf(getTableForItemType('Entity'), $data['entities_id']);
                        }

                        if (!$item->isEntityAssign() || in_array($item->fields['entities_id'], $entities)) {
                            $display_condition = new PluginFieldsContainerDisplayCondition();
                            if ($display_condition->computeDisplayContainer($item, $data['id'])) {
                                $tabs_entries[$data['id']] = self::createTabEntry($data['label'], 0, null, PluginFieldsContainer::getIcon());
                            }
                        }
                    }
                }
            }

            return $tabs_entries;
        }

        return '';
    }

    public static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0)
    {
        if ($withtemplate) {
            //Do not display tab from template or from item created from template
            return false;
        }

        //retrieve container for current tab
        $container = new self();
        if ($container->getFromDB($tabnum)) {
            $dataitemtypes = PluginFieldsToolbox::decodeJSONItemtypes($container->fields['itemtypes']);
            if (in_array($item::class, $dataitemtypes)) {
                return PluginFieldsField::showForTabContainer($container->fields['id'], $item);
            }
        }

        return true;
    }

    /**
     * Check that current user is allowed to update the item the fields values are attached to
     *
     * @param string  $itemtype Item type
     * @param integer $items_id Item id
     */
    public static function canUpdateTargetItem(string $itemtype, int $items_id): bool
    {
        return self::canTargetItem($itemtype, $items_id, UPDATE);
    }

    /**
     * Check that current user is allowed to read the item the fields values are attached to
     *
     * @param string  $itemtype Item type
     * @param integer $items_id Item id
     */
    public static function canReadTargetItem(string $itemtype, int $items_id): bool
    {
        return self::canTargetItem($itemtype, $items_id, READ);
    }

    private static function canTargetItem(string $itemtype, int $items_id, int $right): bool
    {
        $item = (new DbUtils())->getItemForItemtype($itemtype);

        return $item instanceof CommonDBTM && $item->can($items_id, $right);
    }

    /**
     * Insert values submited by fields container
     *
     * @param array   $data          data posted
     * @param string  $itemtype      Item type
     * @param boolean $massiveaction Is a massive action
     *
     * @return boolean
     */
    public function updateFieldsValues($data, $itemtype, $massiveaction = false)
    {
        /** @var DBmysql $DB */
        global $DB;

        if (self::validateValues($data, $itemtype, $massiveaction) === false) {
            return false;
        }

        //Get object classname
        $container_obj = new PluginFieldsContainer();
        $container_obj->getFromDB($data['plugin_fields_containers_id']);

        $items_id  = $data['items_id'];
        $classname = self::getClassname($itemtype, $container_obj->fields['name']);

        $obj = new $classname();

        $exist = $obj->getFromDBByCrit(['itemtype' => $itemtype, 'items_id' => $items_id]);

        // Convert "multiple" values into a JSON string
        $multiple_fields_iterator = $DB->request([
            'FROM'  => PluginFieldsField::getTable(),
            'WHERE' => [
                'is_active'                   => 1,
                'multiple'                    => 1,
                'plugin_fields_containers_id' => $data['plugin_fields_containers_id'],
            ],
        ]);
        foreach ($multiple_fields_iterator as $field_data) {
            $field_name = $field_data['name'];
            if ($field_data['type'] === 'dropdown') {
                $field_name = 'plugin_fields_' . $field_data['name'] . 'dropdowns_id';
            }

            if (array_key_exists($field_name, $data)) {
                if (isset($data['multiple_dropdown_action']) && $data['multiple_dropdown_action'] === 'append' && $exist) {
                    // Add new values to existing ones
                    $existing_values = json_decode($obj->fields[$field_name] ?? '[]', true);
                    $new_values      = is_array($data[$field_name]) ? $data[$field_name] : [$data[$field_name]];
                    $new_values      = $this->flattenScalars($new_values);
                    $data[$field_name] = json_encode(array_values(array_unique(array_merge($existing_values, $new_values))));

                } else {
                    $value = $data[$field_name];
                    $value = is_array($value) ? $this->flattenScalars($value) : [];
                    $data[$field_name] = json_encode($value);
                }
            } elseif (array_key_exists('_' . $field_name . '_defined', $data)) {
                $data[$field_name] = json_encode([]);
            }
        }

        $container_obj = new PluginFieldsContainer();
        $container_obj->getFromDB($data['plugin_fields_containers_id']);

        $items_id  = $data['items_id'];
        $classname = self::getClassname($itemtype, $container_obj->fields['name']);

        $dbu = new DbUtils();
        $obj = $dbu->getItemForItemtype($classname);

        if ($obj !== false) {
            if ($obj->getFromDBByCrit(['itemtype' => $itemtype, 'items_id' => $items_id]) === false) {
                // add fields data
                $obj->add($data);
            } else {
                // update fields data
                $data['id'] = $obj->fields['id'];
                $obj->update($data);
            }

            // Add files and images for richtext fields
            $this->addRichTextFiles($obj);

            //construct history on itemtype object (Historical tab)
            self::constructHistory(
                $obj->input['plugin_fields_containers_id'],
                $items_id,
                $itemtype,
                $obj->input,
                $obj,
            );

            return true;
        }

        return false;
    }

    private function addRichTextFiles(CommonDBTM $object): void
    {
        /** @var DBmysql $DB */
        global $DB;

        $richtext_fields_iterator = $DB->request([
            'FROM'  => PluginFieldsField::getTable(),
            'WHERE' => [
                'is_active'                   => 1,
                'type'                        => 'richtext',
                'plugin_fields_containers_id' => $object->input['plugin_fields_containers_id'],
            ],
        ]);
        foreach ($richtext_fields_iterator as $field_data) {
            $field_name = $field_data['name'];

            $object->input = $object->addFiles(
                $object->input,
                [
                    'force_update'  => true,
                    'name'          => $field_name,
                    'content_field' => $field_name,
                ],
            );

            // remove uploaded file input to ensure they will not be added to history
            unset($object->input[sprintf('_%s', $field_name)]);
            unset($object->input[sprintf('_prefix_%s', $field_name)]);
            unset($object->input[sprintf('_tag_%s', $field_name)]);
        }
    }

    /**
     * Add log in "itemtype" object on fields values update
     * @param  int    $containers_id container id
     * @param  int    $items_id      item id
     * @param  string $itemtype      item type
     * @param  array  $data          values send by update form
     * @param  object  $field_obj    field object
     * @return void
     */
    public static function constructHistory(
        $containers_id,
        $items_id,
        $itemtype,
        $data,
        $field_obj,
    ) {
        // Don't log few itemtypes
        $dbu = new DbUtils();
        $obj = $dbu->getItemForItemtype($itemtype);
        if ($obj->dohistory == false) {
            return;
        }

        //get searchoptions
        $searchoptions = self::getAddSearchOptions($itemtype, $containers_id);

        //define non-data keys
        $blacklist_k = [
            'plugin_fields_containers_id' => 0,
            'items_id'                    => 0,
            'itemtype'                    => $itemtype,
            'update_fields_values'        => 0,
            '_glpi_csrf_token'            => 0,
        ];

        //remove non-data keys
        $data = array_diff_key($data, $blacklist_k);

        //add/update values condition
        if (!isset($data['id'])) {
            // -- add new item --

            foreach ($data as $key => $value) {
                //log only not empty values
                //do not log if value is empty or if dom name is part of file upload
                if (!empty($value) && !str_contains((string) $key, '_uploader_')) {
                    //prepare log
                    $changes = [0, 'N/A', $value];

                    //find searchoption
                    foreach ($searchoptions as $id_search_option => $searchoption) {
                        if ($searchoption['linkfield'] == $key) {
                            $changes[0] = $id_search_option;

                            if ($searchoption['datatype'] === 'dropdown') {
                                //manage dropdown values
                                $changes = [$id_search_option,
                                    '',
                                    Dropdown::getDropdownName($searchoption['table'], $value),
                                ];
                            } elseif ($searchoption['datatype'] === 'bool') {
                                //manage bool values
                                $changes = [$id_search_option, '', Dropdown::getYesNo($value)];
                            } elseif ($searchoption['datatype'] === 'specific') {
                                //manage specific values
                                $changes = [
                                    $id_search_option,
                                    '',
                                    PluginFieldsAbstractContainerInstance::getSpecificValueToDisplay(
                                        $key,
                                        $value,
                                        [
                                            'searchopt' => $searchoption,
                                            'separator' => ', ',
                                        ],
                                    ),
                                ];
                            }
                        }
                    }

                    //add log
                    Log::history($items_id, $itemtype, $changes);
                }
            }
        } else {
            // -- update existing item --

            // construct $updates
            $updates = [];
            if ($field_obj->updates) {
                foreach ($field_obj->updates as $key) {
                    $updates[$key] = [0, $field_obj->oldvalues[$key], $field_obj->input[$key]];
                }
            }

            //for all change find searchoption
            foreach ($updates as $key => $changes) {
                foreach ($searchoptions as $id_search_option => $searchoption) {
                    if ($searchoption['field'] == $key || $searchoption['linkfield'] == $key) {
                        $changes[0] = $id_search_option;

                        if ($searchoption['datatype'] === 'dropdown') {
                            //manage dropdown values
                            $changes[1] = Dropdown::getDropdownName($searchoption['table'], $changes[1]);
                            $changes[2] = Dropdown::getDropdownName($searchoption['table'], $changes[2]);
                        } elseif ($searchoption['datatype'] === 'bool') {
                            //manage bool values
                            $changes[1] = Dropdown::getYesNo($changes[1]);
                            $changes[2] = Dropdown::getYesNo($changes[2]);
                        } elseif ($searchoption['datatype'] === 'specific') {
                            //manage specific values
                            $changes[1] = PluginFieldsAbstractContainerInstance::getSpecificValueToDisplay(
                                $key,
                                $changes[1],
                                [
                                    'searchopt' => $searchoption,
                                    'separator' => ', ',
                                ],
                            );
                            $changes[2] = PluginFieldsAbstractContainerInstance::getSpecificValueToDisplay(
                                $key,
                                $changes[2],
                                [
                                    'searchopt' => $searchoption,
                                    'separator' => ', ',
                                ],
                            );
                        }
                    }
                }

                //add log
                Log::history($items_id, $itemtype, $changes);
            }
        }
    }

    private static function isMandatoryCheckBypassed(array $data): bool
    {
        return isCommandLine()
            || Session::isCron()
            || isAPI()
            || !empty($data['_auto_import'])
            || !empty($data['is_dynamic'])
            || self::isCreatedFromForm($data);
    }

    /**
     * check data inserted
     * display a message when not ok
     *
     * @param array   $data          Data send by form
     * @param string  $itemtype      Item type
     * @param boolean $massiveaction ?
     * @param boolean $is_creation   True when validating a new item with nothing submitted
     *
     * @return boolean
     */
    public static function validateValues($data, $itemtype, $massiveaction, $is_creation = false)
    {
        /** @var DBmysql $DB */
        global $DB;

        $valid         = true;
        $empty_errors  = [];
        $number_errors = [];
        $url_errors = [];
        $reference_errors = [];

        $container = new self();
        $container->getFromDB($data['plugin_fields_containers_id']);

        $field_obj = new PluginFieldsField();
        $fields    = $field_obj->find([
            'plugin_fields_containers_id' => $data['plugin_fields_containers_id'],
        ]);

        $status_value      = null;
        $status_field_name = PluginFieldsStatusOverride::getStatusFieldName($itemtype);
        if ($container->fields['type'] === 'dom') {
            $status_value = $data[$status_field_name] ?? null;
        } else {
            $dbu = new DbUtils();
            $relatedItem = $dbu->getItemForItemtype($itemtype);
            $status_value = $relatedItem->fields[$status_field_name] ?? null;
        }

        // Apply status overrides
        $status_overrides = $status_value !== null
            ? PluginFieldsStatusOverride::getOverridesForItemtypeAndStatus($container->getID(), $itemtype, $status_value)
            : [];

        foreach ($status_overrides as $status_override) {
            if (isset($fields[$status_override['plugin_fields_fields_id']])) {
                $fields[$status_override['plugin_fields_fields_id']]['is_readonly'] = $status_override['is_readonly'];
                $fields[$status_override['plugin_fields_fields_id']]['mandatory']   = $status_override['mandatory'];
            }
        }

        $stored_values = self::getStoredValues($container, $itemtype, (int) ($data['items_id'] ?? 0));

        foreach ($fields as $field) {
            if (!$field['is_active']) {
                continue;
            }

            if ($field['type'] == 'yesno' || $field['type'] == 'header') {
                continue;
            }

            $name  = $field['name'];
            $value = null;

            if ($field['type'] == 'glpi_item') {
                $itemtype_key = sprintf('itemtype_%s', $name);
                $items_id_key = sprintf('items_id_%s', $name);

                // not submitted during a massive action (ex: clone) as for the other field types
                if ($massiveaction && !isset($data[$items_id_key])) {
                    continue;
                }

                $is_unchanged_reference = isset($stored_values[$itemtype_key], $stored_values[$items_id_key], $data[$itemtype_key], $data[$items_id_key])
                    && $stored_values[$itemtype_key] === $data[$itemtype_key]
                    && (int) $stored_values[$items_id_key] === (int) $data[$items_id_key];
                if (!$is_unchanged_reference && isset($data[$items_id_key]) && (int) $data[$items_id_key] > 0) {
                    $value = self::isValidItemReference($field, $data[$itemtype_key] ?? null, (int) $data[$items_id_key])
                        ? (int) $data[$items_id_key]
                        : null;
                    if ($value === null) {
                        $field['itemtype']  = PluginFieldsField::class;
                        $reference_errors[] = PluginFieldsLabelTranslation::getLabelFor($field);
                        $valid              = false;
                        continue;
                    }
                }
            } else {
                // Key chosen from the field type: a leftover column named after the field must not hide a dropdown value
                $value_key = $field['type'] === 'dropdown' ? sprintf('plugin_fields_%sdropdowns_id', $name) : $name;
                if (isset($data[$value_key])) {
                    $value = $data[$value_key];
                } elseif ($massiveaction) {
                    continue;
                }
            }

            //translate label
            $field['itemtype'] = PluginFieldsField::class;
            $field['label']    = PluginFieldsLabelTranslation::getLabelFor($field);

            if (
                !self::isMandatoryCheckBypassed($data)
                && $field['mandatory'] == 1
                && (
                    empty($value)
                    || (($field['type'] === 'dropdown' || preg_match('/^dropdown-.+/i', (string) $field['type'])) && $value == 0)
                    || (in_array($field['type'], ['date', 'datetime']) && $value == 'NULL')
                    || ($field['multiple'] && is_string($value) && json_decode($value, true) === [])
                )
            ) {
                $empty_errors[] = $field['label'];
                $valid          = false;
            } elseif ($field['type'] == 'number' && !empty($value) && !is_numeric($value)) {
                // Check number fields
                $number_errors[] = $field['label'];
                $valid           = false;
            } elseif ($field['type'] == 'url' && !empty($value)) {
                if (filter_var($value, FILTER_VALIDATE_URL) === false) {
                    $url_errors[] = $field['label'];
                    $valid        = false;
                }
            }
        }

        if ($empty_errors !== []) {
            Session::AddMessageAfterRedirect(__('Some mandatory fields are empty', 'fields')
                                          . ' : ' . implode(', ', $empty_errors), false, ERROR);
            if ($is_creation) {
                Session::AddMessageAfterRedirect(
                    __('The form or source creating this item does not provide the mandatory fields above: map them to it, or make them optional.', 'fields'),
                    false,
                    ERROR,
                );
            }
        }

        if ($number_errors !== []) {
            Session::AddMessageAfterRedirect(__('Some numeric fields contains non numeric values', 'fields')
                                          . ' : ' . implode(', ', $number_errors), false, ERROR);
        }

        if ($url_errors !== []) {
            Session::AddMessageAfterRedirect(__('Some URL fields contains invalid links', 'fields')
                                          . ' : ' . implode(', ', $url_errors), false, ERROR);
        }

        if ($reference_errors !== []) {
            Session::AddMessageAfterRedirect(__('Some item fields reference an invalid item', 'fields')
                                          . ' : ' . implode(', ', $reference_errors), false, ERROR);
        }

        return $valid;
    }

    /**
     * Status of the item for this request: the submitted one when present, otherwise the persisted one.
     */
    private static function getStatusValue(CommonDBTM $item): ?int
    {
        $status_field_name = PluginFieldsStatusOverride::getStatusFieldName($item::class);
        foreach ([$item->input, $item->fields] as $source) {
            if (array_key_exists($status_field_name, $source) && $source[$status_field_name] !== '') {
                return (int) $source[$status_field_name];
            }
        }

        return null;
    }

    public static function removeReadonlyValues(array $data, CommonDBTM $item): array
    {
        $container_id = (int) $data['plugin_fields_containers_id'];
        $fields       = (new PluginFieldsField())->find([
            'plugin_fields_containers_id' => $container_id,
            'is_active'                   => 1,
        ]);

        $status_value = self::getStatusValue($item);
        $status_overrides = $status_value !== null
            ? PluginFieldsStatusOverride::getOverridesForItemtypeAndStatus($container_id, $item::class, $status_value)
            : [];
        foreach ($status_overrides as $status_override) {
            if (isset($fields[$status_override['plugin_fields_fields_id']])) {
                $fields[$status_override['plugin_fields_fields_id']]['is_readonly'] = $status_override['is_readonly'];
            }
        }

        $container = new self();
        $container->getFromDB($container_id);

        $stored_values = self::getStoredValues($container, $item::class, (int) $item->getID());

        foreach ($fields as $field) {
            if (!$field['is_readonly']) {
                continue;
            }

            $dropdown_key = sprintf('plugin_fields_%sdropdowns_id', $field['name']);
            unset($data[sprintf('_%s_defined', $field['name'])], $data[sprintf('_%s_defined', $dropdown_key)]);
            foreach ([
                $field['name'],
                $dropdown_key,
                sprintf('itemtype_%s', $field['name']),
                sprintf('items_id_%s', $field['name']),
            ] as $input_key) {
                unset($data[$input_key]);
                if (array_key_exists($input_key, $stored_values)) {
                    $data[$input_key] = $field['multiple']
                        ? json_decode((string) $stored_values[$input_key], true)
                        : $stored_values[$input_key];
                }
            }

            if ($item->isNewItem()) {
                $data += self::getDefaultInput($field);
            }
        }

        return $data;
    }

    private static function getDefaultInput(array $field): array
    {
        $default = PluginFieldsField::getDefaultValue($field);
        if ($default === null) {
            return [];
        }

        $input_key = $field['type'] === 'dropdown'
            ? sprintf('plugin_fields_%sdropdowns_id', $field['name'])
            : $field['name'];

        if (!$field['multiple']) {
            return [$input_key => $default];
        }

        $decoded = json_decode((string) $default, true);

        return is_array($decoded) && $decoded !== [] ? [$input_key => $decoded] : [];
    }

    private static function getStoredValues(self $container, string $itemtype, int $items_id): array
    {
        if ($items_id <= 0 || $container->isNewItem()) {
            return [];
        }

        $values_obj = (new DbUtils())->getItemForItemtype(self::getClassname($itemtype, $container->fields['name']));
        if ($values_obj === false || !$values_obj->getFromDBByCrit(['itemtype' => $itemtype, 'items_id' => $items_id])) {
            return [];
        }

        return $values_obj->fields;
    }

    private static function isValidItemReference(array $field, mixed $itemtype, int $items_id): bool
    {
        $allowed_itemtypes = json_decode((string) $field['allowed_values'], true);
        if (
            !is_string($itemtype)
            || !is_a($itemtype, CommonDBTM::class, true)
            || !is_array($allowed_itemtypes)
            || !in_array($itemtype, $allowed_itemtypes, true)
        ) {
            return false;
        }

        $item = new $itemtype();

        // Automated writes (CLI, cron, inventory) run without a user whose rights could be checked
        return Session::getLoginUserID() === false || Session::isInventory()
            ? $item->getFromDB($items_id)
            : $item->can($items_id, READ);
    }

    public static function findContainer($itemtype, $type = 'tab', $subtype = '')
    {
        $condition = [
            'is_active' => 1,
            ['type'     => $type],
        ];

        if ($subtype != '') {
            if ($subtype == $itemtype . '$main') {
                $condition[] = ['type' => 'dom'];
            } else {
                $condition[]          = ['type' => ['!=', 'dom']];
                $condition['subtype'] = $subtype;
            }
        }

        $container = new PluginFieldsContainer();
        $itemtypes = $container->find($condition);
        $id        = false; // default value when no container matches criterion
        if (count($itemtypes) < 1) {
            return false;
        }

        foreach ($itemtypes as $data) {
            $dataitemtypes = PluginFieldsToolbox::decodeJSONItemtypes($data['itemtypes']);
            if (in_array($itemtype, $dataitemtypes) && Session::haveAccessToEntity($data['entities_id'], $data['is_recursive'])) {
                $id = $data['id'];
            }
        }

        //profiles restriction
        if (isset($_SESSION['glpiactiveprofile']['id']) && $_SESSION['glpiactiveprofile']['id'] != null && $id > 0) {
            $right = PluginFieldsProfile::getRightOnContainer($_SESSION['glpiactiveprofile']['id'], $id);
            if ($right < READ) {
                return false;
            }
        }

        return $id;
    }

    /**
     * Find the active tab containers of the item's type having at least one field submitted in the item input
     *
     * @param CommonDBTM $item Item instance
     *
     * @return int[]
     */
    private static function findSubmittedTabContainers(CommonDBTM $item): array
    {
        $container  = new self();
        $containers = $container->find([
            'is_active' => 1,
            'type'      => ['!=', 'dom'],
        ]);

        $c_ids = [];
        foreach ($containers as $data) {
            if (
                in_array($item::class, PluginFieldsToolbox::decodeJSONItemtypes($data['itemtypes']))
                && Session::haveAccessToEntity($data['entities_id'], $data['is_recursive'])
            ) {
                $c_ids[] = (int) $data['id'];
            }
        }

        if ($c_ids === []) {
            return [];
        }

        $fields = (new PluginFieldsField())->find([
            'plugin_fields_containers_id' => $c_ids,
            'is_active'                   => 1,
            'type'                        => ['!=', 'header'],
        ], 'plugin_fields_containers_id');

        $submitted = [];
        foreach ($fields as $field) {
            $input_keys = [
                $field['name'],
                sprintf('plugin_fields_%sdropdowns_id', $field['name']),
                sprintf('items_id_%s', $field['name']),
            ];
            if (array_intersect($input_keys, array_keys($item->input)) !== []) {
                $submitted[] = (int) $field['plugin_fields_containers_id'];
            }
        }

        return array_values(array_unique($submitted));
    }

    public static function findAllContainers($itemtype)
    {
        $condition = ['is_active' => 1];

        $container = new PluginFieldsContainer();
        $itemtypes = $container->find($condition);

        if (empty($itemtypes)) {
            return false;
        }

        $ids = [];
        foreach ($itemtypes as $data) {
            $dataitemtypes = PluginFieldsToolbox::decodeJSONItemtypes($data['itemtypes']);
            if (in_array($itemtype, $dataitemtypes) && Session::haveAccessToEntity($data['entities_id'], $data['is_recursive'])) {
                $id = $data['id'];
                //profiles restriction
                if (isset($_SESSION['glpiactiveprofile']['id']) && $_SESSION['glpiactiveprofile']['id'] != null && $id > 0) {
                    $right = PluginFieldsProfile::getRightOnContainer($_SESSION['glpiactiveprofile']['id'], $id);
                    if ($right >= READ) {
                        $ids[] = $id;
                    }
                }
            }
        }

        return $ids;
    }

    /**
     * Post item hook for add
     * Do store data in db
     *
     * @param CommonDBTM $item Item instance
     *
     * @return CommonDBTM|true
     */
    public static function postItemAdd(CommonDBTM $item)
    {
        self::$pending_values?->offsetUnset($item);

        if (array_key_exists('_plugin_fields_data', $item->input)) {
            $container = new self();
            foreach (self::getSubmittedContainersData($item) as $data) {
                $data['itemtype'] = $item::class;
                $data['items_id'] = $item->getID();
                $data['entities_id'] = $item->isEntityAssign() ? $item->getEntityID() : 0;
                //update data
                if (!$container->updateFieldsValues($data, $item::class, isset($_REQUEST['massiveaction']))) {
                    $item->input = [];
                    return $item;
                }
            }

            return true;
        }

        return true;
    }

    /**
     * Pre item hook for update
     * Do store data in db
     *
     * @param CommonDBTM $item Item instance
     *
     * @return boolean
     */
    public static function preItemUpdate(CommonDBTM $item)
    {
        self::preItem($item);
        if (array_key_exists('_plugin_fields_data', $item->input)) {
            // Only save plugin fields if the user can update this specific item.
            // Automated contexts (cron jobs, API without active profile) bypass this check.
            if (
                isset($_SESSION['glpiactiveprofile']['id'])
                && !$item->canUpdateItem()
            ) {
                unset($item->input['_plugin_fields_data']);
                Session::addMessageAfterRedirect(
                    __('You do not have the right to modify the fields of this item', 'fields'),
                    false,
                    WARNING,
                );
                return true;
            }

            $container = new self();
            foreach (self::getSubmittedContainersData($item) as $data) {
                $data['itemtype'] = $item::class;
                $data['entities_id'] = $item->isEntityAssign() ? $item->getEntityID() : 0;
                //update data
                if (!$container->updateFieldsValues($data, $item::class, isset($_REQUEST['massiveaction']))) {
                    return false;
                }
            }

            $item->input['date_mod'] = $_SESSION['glpi_currenttime'];

            return true;
        }

        return true;
    }

    /**
     * Get the data to store for each submitted container
     *
     * @param CommonDBTM $item Item instance
     *
     * @return array<int, array<string, mixed>>
     */
    private static function getSubmittedContainersData(CommonDBTM $item): array
    {
        $data = $item->input['_plugin_fields_data'];

        // data of a single container
        if (array_key_exists('plugin_fields_containers_id', $data)) {
            return [$data];
        }

        return $data;
    }

    /**
     * Pre item hook for add and update
     * Validates and store plugin data in item object
     *
     * @param CommonDBTM $item Item instance
     *
     * @return boolean
     */
    public static function preItem(CommonDBTM $item)
    {
        //update only refreshing the modification date (ex: an item or a document linked to a ticket): no field to check nor store
        if (
            !$item->isNewItem()
            && array_diff(array_keys($item->input), ['id', 'date_mod', '_do_update_date_mod', '_forcenotif', '_disablenotif', '_no_history']) === []
        ) {
            return false;
        }

        //find container(s) (if none exist, do nothing)
        if (isset($item->input['c_id'])) {
            $c_ids = [$item->input['c_id']];
        } elseif (isset($_REQUEST['c_id'])) {
            $c_ids = [$_REQUEST['c_id']];
        } elseif (isset($_REQUEST['_plugin_fields_type'])) {
            // an explicit context is targeted (e.g. a domtab's own subtab form)
            $type    = $_REQUEST['_plugin_fields_type'];
            $subtype = $type === 'domtab' ? $_REQUEST['_plugin_fields_subtype'] : '';
            $c_id    = self::findContainer($item::class, $type, $subtype);
            $c_ids   = $c_id === false ? [] : [$c_id];
        } else {
            // generic add/update: both the "dom" and "tab" containers can carry
            // mandatory fields that must be enforced, even though only "dom"
            // fields are actually submitted inline with the main form
            // other tab containers whose fields are submitted (ex: massive action on a GLPI item
            // dropdown field for which the core never displays the plugin field nor its c_id input)
            $c_ids = array_values(array_unique(array_filter(
                [
                    self::findContainer($item::class, 'dom'),
                    ...self::findSubmittedTabContainers($item),
                    self::findContainer($item::class, 'tab'),
                ],
                static fn($id) => $id !== false,
            )));
        }

        if ($c_ids === []) {
            return false;
        }

        if ($item->fields === []) {
            $item->fields = $item->input;
        }

        $submitted_data = [];
        foreach ($c_ids as $c_id) {
            $loc_c = new PluginFieldsContainer();
            $loc_c->getFromDB($c_id);

            // check rights on $c_id
            // The profile check is only enforced when an active user profile is present in session.
            // Automated contexts (cron jobs, API token sessions without profile) bypass the check
            // so that plugin fields can still be persisted — authentication is already enforced
            // at a higher level by the GLPI API/cron layer.
            if (isset($_SESSION['glpiactiveprofile']['id']) && $_SESSION['glpiactiveprofile']['id'] != null && $c_id > 0) {
                $right = PluginFieldsProfile::getRightOnContainer($_SESSION['glpiactiveprofile']['id'], $c_id);
                if (($right > READ) === false) {
                    continue;
                }
            }

            // need to check if container is usable on this object entity
            $entities = [$loc_c->fields['entities_id']];
            if ($loc_c->fields['is_recursive']) {
                $entities = getSonsOf(getTableForItemType('Entity'), $loc_c->fields['entities_id']);
            }

            if ($item->isEntityAssign() && !in_array($item->getEntityID(), $entities)) {
                continue;
            }

            $result = self::checkContainerMandatory($item, $loc_c);
            if ($result === false) {
                $item->input = [];

                return false;
            }

            if ($result !== []) {
                $submitted_data[] = $result;
            }
        }

        if ($item->isNewItem()) {
            $values_by_container = [];
            foreach ($submitted_data as $data) {
                $values_by_container[(int) $data['plugin_fields_containers_id']] = $data;
            }

            self::$pending_values ??= new WeakMap();
            self::$pending_values[$item] = $values_by_container;
        }

        if ($submitted_data !== []) {
            $item->input['_plugin_fields_data'] = $submitted_data;

            return true;
        }

        return false;
    }

    /**
     * Values by container of an item being added
     * or null if the item is not being added
     *
     * @return array<int, array<string, mixed>>|null
     */
    private static function getPendingEntry(CommonDBTM $item): ?array
    {
        if (!self::$pending_values instanceof WeakMap || $item->isNewItem()) {
            return null;
        }

        foreach (self::$pending_values as $added_item => $values) {
            if ($added_item::class === $item::class && (int) $added_item->getID() === (int) $item->getID()) {
                return $values;
            }
        }

        return null;
    }

    /**
     * Whether the input (of an item, or the data of its fields) comes from a GLPI form
     */
    private static function isCreatedFromForm(array $input): bool
    {
        return ($input[self::FROM_FORM_KEY] ?? null) === true;
    }

    /**
     * Whether the item is being added
     */
    private static function isBeingAdded(CommonDBTM $item): bool
    {
        return self::getPendingEntry($item) !== null;
    }

    /**
     * Container values of an item being added, not stored yet
     *
     * @return array<string, mixed>
     */
    private static function getPendingValues(CommonDBTM $item, int $c_id): array
    {
        return self::getPendingEntry($item)[$c_id] ?? [];
    }

    /**
     * Validate a single container's mandatory fields for the given item, using
     * either the values submitted in this request or, if none were submitted
     * for this container, the item's already persisted values.
     *
     * @return array|false The data to persist, an empty array if nothing was
     *                      submitted but validation passed, or false if a
     *                      mandatory field is missing (an error message has
     *                      then been queued by validateValues()).
     */
    private static function checkContainerMandatory(CommonDBTM $item, PluginFieldsContainer $loc_c): array|false
    {
        $c_id = $loc_c->getID();

        if (false !== ($data = self::populateData($c_id, $item))) {
            // read-only fields keep their stored value, or their default on creation
            $data = self::removeReadonlyValues($data, $item);

            if (self::validateValues($data, $item::class, isset($_REQUEST['massiveaction'])) === false) {
                return false;
            }

            return $data;
        }

        //nothing submitted for this container in this request (e.g. untouched Tab)
        //tab containers can't be filled before the item exists, so skip on creation
        if ($item->isNewItem() && $loc_c->fields['type'] !== 'dom') {
            return [];
        }

        //update triggered while the item is being added (ex: approval, document): the add has just checked the mandatory fields
        if (self::isBeingAdded($item)) {
            return [];
        }

        if (!empty($item->input['_from_assignment']) || self::isCreatedFromForm($item->input)) {
            return [];
        }

        //container hidden by its display conditions: its fields can't be filled
        $display_condition = new PluginFieldsContainerDisplayCondition();
        if (!$display_condition->computeDisplayContainer($item, $c_id)) {
            return [];
        }

        $status_field_name = PluginFieldsStatusOverride::getStatusFieldName($item::class);
        $data = ['plugin_fields_containers_id' => $c_id];
        if ($item->input['_auto_import'] ?? false) {
            $data['_auto_import'] = true;
        }

        if (!empty($item->input['is_dynamic'])) {
            $data['is_dynamic'] = true;
        }

        if (($status_value = self::getStatusValue($item)) !== null) {
            $data[$status_field_name] = $status_value;
        }

        if (!$item->isNewItem()) {
            // merge already persisted values to avoid false positives,
            // or the values still to be stored when the item is being added
            $classname = self::getClassname($item::class, $loc_c->fields['name']);
            $dbu       = new DbUtils();
            $obj       = $dbu->getItemForItemtype($classname);
            if ($obj !== false && $obj->getFromDBByCrit(['itemtype' => $item::class, 'items_id' => $item->getID()])) {
                $data += $obj->fields;
            } else {
                $data += self::getPendingValues($item, $c_id);
            }
        }

        if (self::validateValues($data, $item::class, isset($_REQUEST['massiveaction']), $item->isNewItem()) === false) {
            return false;
        }

        return [];
    }

    /**
     * Flatten a one-level-deep array of mixed scalars/arrays into a flat array of scalars.
     *
     * @param array<mixed, mixed> $values
     * @return array<mixed, mixed> $values the flattened array with only scalar values
     */
    private function flattenScalars(array $values): array
    {
        $flat = [];
        foreach ($values as $v) {
            array_push($flat, ...(is_array($v) ? $v : [$v]));
        }

        return array_values(array_filter($flat, is_scalar(...)));
    }

    /**
     * Populates fields data from item
     *
     * @param integer    $c_id Container ID
     * @param CommonDBTM $item Item instance
     *
     * @return array|false
     */
    private static function populateData($c_id, CommonDBTM $item)
    {
        //find fields associated to found container
        $field_obj = new PluginFieldsField();
        $fields    = $field_obj->find(
            [
                'plugin_fields_containers_id' => $c_id,
                'type'                        => ['!=', 'header'],
                'is_active'                   => 1,
            ],
            'ranking',
        );

        //prepare data to update
        $data = ['plugin_fields_containers_id' => $c_id];
        if (!$item->isNewItem()) {
            //no ID yet while creating
            $data['items_id'] = $item->getID();
        }

        // Carry over the "automated import" markers so mandatory fields can be relaxed
        // for items created without a human filling a form.
        if (!empty($item->input['_auto_import'])) {
            $data['_auto_import'] = true;
        }

        if (!empty($item->input['is_dynamic'])) {
            $data['is_dynamic'] = true;
        }

        if (self::isCreatedFromForm($item->input)) {
            $data[self::FROM_FORM_KEY] = true;
        }

        // Add status so it can be used with status overrides
        $data[PluginFieldsStatusOverride::getStatusFieldName($item::class)] = self::getStatusValue($item);

        $has_fields = false;
        foreach ($fields as $field) {
            if ($field['type'] == 'glpi_item') {
                $itemtype_key = sprintf('itemtype_%s', $field['name']);
                $items_id_key = sprintf('items_id_%s', $field['name']);

                if (!isset($item->input[$itemtype_key], $item->input[$items_id_key])) {
                    continue; // not a valid input
                }

                $has_fields          = true;
                $data[$itemtype_key] = $item->input[$itemtype_key];
                $data[$items_id_key] = $item->input[$items_id_key];

                continue; // bypass unique field handling
            }

            if (isset($item->input[$field['name']])) {
                //standard field
                $input = $field['name'];
            } else {
                //dropdown field
                $input = 'plugin_fields_' . $field['name'] . 'dropdowns_id';
            }

            if (isset($item->input[$input])) {
                $has_fields = true;
                // Before is_number check, help user to have a number correct, during a massive action of a number field
                if ($field['type'] == 'number') {
                    $item->input[$input] = str_replace(',', '.', $item->input[$input]);
                }

                $data[$input] = $item->input[$input];
                if ($field['type'] === 'richtext') {
                    $filename_input = sprintf('_%s', $input);
                    $prefix_input   = sprintf('_prefix_%s', $input);
                    $tag_input      = sprintf('_tag_%s', $input);

                    $data[$filename_input] = $item->input[$filename_input] ?? [];
                    $data[$prefix_input]   = $item->input[$prefix_input]   ?? [];
                    $data[$tag_input]      = $item->input[$tag_input]      ?? [];
                }
            } elseif ($field['multiple']) {
                //the absence of the field in the input may be due to the fact that the input allows multiple selection
                // ex my_dom[]
                //in these conditions, the input is never sent by the browser
                $data['multiple_dropdown_action'] = $_POST['multiple_dropdown_action'] ?? 'assign';
                //handle multi dropdown field
                if ($field['type'] == 'dropdown') {
                    $multiple_key         = sprintf('plugin_fields_%sdropdowns_id', $field['name']);
                    $multiple_key_defined = '_' . $multiple_key . '_defined';
                    //values are defined by user
                    if (isset($item->input[$multiple_key])) {
                        $data[$multiple_key] = $item->input[$multiple_key];
                        $has_fields          = true;
                    } elseif (
                        isset($item->input[$multiple_key_defined])
                        && $item->input[$multiple_key_defined]
                    ) { //multi dropdown is empty or has been emptied
                        $data[$multiple_key] = [];
                        $has_fields          = true;
                    } elseif (isset($_REQUEST['massiveaction'])) { // called from massiveaction
                        if (isset($_POST[$multiple_key])) {
                            $data[$multiple_key] = $_POST[$multiple_key];
                            $has_fields          = true;
                        }
                    } elseif ($item->isNewItem()) {
                        $default = PluginFieldsField::getDefaultValue($field);
                        $decoded = json_decode((string) $default, true);
                        if (is_array($decoded) && $decoded !== []) {
                            $data[$multiple_key] = $decoded;
                            $has_fields          = true;
                        }
                    }
                }

                //managed multi GLPI item dropdown field
                if (preg_match('/^dropdown-(?<type>.+)$/', (string) $field['type'], $match) === 1) {
                    $defined_key = '_' . $field['name'] . '_defined';
                    //values are defined by user
                    if (isset($item->input[$field['name']])) {
                        $data[$field['name']] = $item->input[$field['name']];
                        $has_fields           = true;
                    } elseif ($item->isNewItem()) {
                        $default = PluginFieldsField::getDefaultValue($field);
                        $decoded = json_decode((string) $default, true);
                        if (is_array($decoded) && $decoded !== []) {
                            $data[$field['name']] = $decoded;
                            $has_fields           = true;
                        } else {
                            $data[$field['name']] = [];
                        }
                    } elseif (
                        isset($item->input[$defined_key])
                        && $item->input[$defined_key]
                    ) { //multi dropdown is empty or has been emptied
                        $data[$field['name']] = [];
                        $has_fields           = true;
                    } elseif (
                        isset($_REQUEST['massiveaction'])
                        && isset($_POST[$field['name']])
                    ) { // called from massiveaction
                        $data[$field['name']] = $_POST[$field['name']];
                        $has_fields           = true;
                    }
                }
            } elseif ($item->isNewItem()) {
                $default = PluginFieldsField::getDefaultValue($field);
                // an empty dropdown default (0) is not a value, submitting it would fail a mandatory check (ex: clone)
                $is_dropdown = $field['type'] === 'dropdown' || str_starts_with((string) $field['type'], 'dropdown-');
                if ($default !== null && (!$is_dropdown || (int) $default !== 0)) {
                    $default_key = $field['type'] === 'dropdown'
                        ? 'plugin_fields_' . $field['name'] . 'dropdowns_id'
                        : $field['name'];
                    $data[$default_key] = $default;
                    $has_fields         = true;
                }
            }
        }

        if ($has_fields) {
            return $data;
        }

        return false;
    }

    public static function getAddSearchOptions($itemtype, $containers_id = false)
    {
        /** @var DBmysql $DB */
        global $DB;

        $opt = [];

        // itemtype is stored in a JSON array, so entry is surrounded by double quotes
        $search_string = json_encode($itemtype);
        // Backslashes must be doubled in LIKE clause, according to MySQL documentation:
        // > To search for \, specify it as \\\\; this is because the backslashes are stripped
        // > once by the parser and again when the pattern match is made,
        // > leaving a single backslash to be matched against.

        // But do not escape backslashes for CustomAsset, as they are alrady escaped
        if (!str_contains($search_string, 'CustomAsset')) {
            $search_string = str_replace('\\', '\\\\', $search_string);
        }

        $request = [
            'SELECT' => [
                'glpi_plugin_fields_fields.id AS field_id',
                'glpi_plugin_fields_fields.name AS field_name',
                'glpi_plugin_fields_fields.label AS field_label',
                'glpi_plugin_fields_fields.type',
                'glpi_plugin_fields_fields.is_readonly',
                'glpi_plugin_fields_fields.allowed_values',
                'glpi_plugin_fields_fields.multiple',
                'glpi_plugin_fields_fields.default_value',
                'glpi_plugin_fields_containers.id AS container_id',
                'glpi_plugin_fields_containers.name AS container_name',
                'glpi_plugin_fields_containers.label AS container_label',
                (
                    Session::isCron()
                        ? new QueryExpression(sprintf('%s AS %s', READ + CREATE, $DB->quoteName('right')))
                        : 'glpi_plugin_fields_profiles.right'
                ),
            ],
            'DISTINCT'   => true,
            'FROM'       => 'glpi_plugin_fields_fields',
            'INNER JOIN' => [
                'glpi_plugin_fields_containers' => [
                    'FKEY' => [
                        'glpi_plugin_fields_containers' => 'id',
                        'glpi_plugin_fields_fields'     => 'plugin_fields_containers_id',
                    ],
                ],
                'glpi_plugin_fields_profiles' => [
                    'FKEY' => [
                        'glpi_plugin_fields_containers' => 'id',
                        'glpi_plugin_fields_profiles'   => 'plugin_fields_containers_id',
                    ],
                ],
            ],
            'WHERE' => [
                'glpi_plugin_fields_containers.is_active' => 1,
                'glpi_plugin_fields_containers.itemtypes' => ['LIKE', '%' . $DB->escape($search_string) . '%'],
                'glpi_plugin_fields_profiles.right'       => ['>', 0],
                'glpi_plugin_fields_fields.is_active'     => 1,
                ['NOT'                                    => ['glpi_plugin_fields_fields.type' => 'header']],
            ],
            'ORDERBY' => [
                'glpi_plugin_fields_fields.id',
            ],
        ];
        if ($containers_id !== false) {
            $request['WHERE'][] = ['glpi_plugin_fields_containers.id' => $containers_id];
        }

        if (!Session::isCron()) {
            $request['WHERE'][] = ['glpi_plugin_fields_profiles.profiles_id' => (int) $_SESSION['glpiactiveprofile']['id']];
        }
        $request['WHERE'][] = getEntitiesRestrictCriteria(
            'glpi_plugin_fields_containers',
            '',
            $_SESSION['glpiactiveentities'] ?? 0,
            true,
            true,
        );

        $iterator = $DB->request($request);
        foreach ($iterator as $data) {
            $i = PluginFieldsField::SEARCH_OPTION_STARTING_INDEX + $data['field_id'];

            $tablename = getTableForItemType(self::getClassname($itemtype, $data['container_name']));

            //get translations
            $container = [
                'itemtype' => PluginFieldsContainer::class,
                'id'       => $data['container_id'],
                'label'    => $data['container_label'],
            ];
            $data['container_label'] = PluginFieldsLabelTranslation::getLabelFor($container);

            $field = [
                'itemtype' => PluginFieldsField::class,
                'id'       => $data['field_id'],
                'label'    => $data['field_label'],
            ];
            $data['field_label'] = PluginFieldsLabelTranslation::getLabelFor($field);

            // Default SO params
            $opt[$i]['table']                  = $tablename;
            $opt[$i]['field']                  = $data['field_name'];
            $opt[$i]['name']                   = $data['container_label'] . ' - ' . $data['field_label'];
            $opt[$i]['linkfield']              = $data['field_name'];
            $opt[$i]['joinparams']['jointype'] = 'itemtype_item';

            $opt[$i]['pfields_type']      = $data['type'];
            $opt[$i]['pfields_fields_id'] = $data['field_id'];

            if ($data['type'] === 'dropdown') {
                $opt[$i]['is_multiple'] = $data['multiple'];
            }

            if ($data['is_readonly']) {
                $opt[$i]['massiveaction'] = false;
            }

            switch ($data['type']) {
                case 'yesno':
                    $opt[$i]['datatype'] = 'bool';
                    break;
                case 'textarea':
                    $opt[$i]['datatype'] = 'text';
                    break;
                case 'number':
                    // change datatype to string to get `is` / `is not` operator
                    $opt[$i]['datatype'] = 'string';
                    $opt[$i]['searchtype'] = ['contains', 'notcontains', 'equals', 'notequals'];
                    break;
                case 'date':
                case 'datetime':
                    $opt[$i]['datatype'] = $data['type'];
                    $opt[$i]['maybefuture'] = true;
                    break;
                case 'url':
                    $opt[$i]['datatype'] = 'weblink';
                    break;
                default:
                    $opt[$i]['datatype'] = 'string';
            }

            if (
                (string) $data['default_value'] !== ''
                && !in_array($data['type'], ['dropdown', 'glpi_item'], true)
                && !preg_match('/^dropdown-.+$/i', (string) $data['type'])
            ) {
                $default_expression = match (true) {
                    in_array($data['type'], ['date', 'datetime'], true) && $data['default_value'] === 'now' => QueryFunction::now(),
                    // a quoted default would make COALESCE return a string instead of the INT column type
                    $data['type'] === 'yesno' => new QueryExpression((string) (int) $data['default_value']),
                    default => new QueryExpression($DB::quoteValue($data['default_value'])),
                };

                $opt[$i]['computation'] = QueryFunction::coalesce([
                    'TABLE.' . $data['field_name'],
                    $default_expression,
                ]);
            }

            $dropdown_matches = [];
            if ($data['type'] === 'dropdown') {
                $field_name = 'plugin_fields_' . $data['field_name'] . 'dropdowns_id';

                if ($data['multiple']) {
                    $opt[$i]['table']      = $tablename;
                    $opt[$i]['field']      = $field_name;
                    $opt[$i]['searchtype'] = ['equals', 'notequals'];
                    $opt[$i]['datatype']   = 'specific';
                } else {
                    $opt[$i]['table']     = 'glpi_plugin_fields_' . $data['field_name'] . 'dropdowns';
                    $opt[$i]['field']     = 'completename';
                    $opt[$i]['linkfield'] = $field_name;
                    $opt[$i]['datatype']  = 'dropdown';

                    $opt[$i]['forcegroupby'] = true;

                    $opt[$i]['joinparams']['jointype']                             = '';
                    $opt[$i]['joinparams']['beforejoin']['table']                  = $tablename;
                    $opt[$i]['joinparams']['beforejoin']['joinparams']['jointype'] = 'itemtype_item';

                    self::addDropdownDefaultValueComputation($opt[$i], (string) $data['default_value']);
                }
            } elseif (
                preg_match('/^dropdown-(?<class>.+)$/i', (string) $data['type'], $dropdown_matches)
                && class_exists($dropdown_matches['class'])
            ) {
                if ($data['multiple']) {
                    $opt[$i]['datatype']   = 'specific';
                    $opt[$i]['searchtype'] = ['equals', 'notequals'];
                } else {
                    $opt[$i]['table']    = getTableForItemType($dropdown_matches['class']);
                    $opt[$i]['field']    = is_a($dropdown_matches['class'], CommonTreeDropdown::class, true)
                        ? 'completename'
                        : 'name';
                    $opt[$i]['itemtype'] = $dropdown_matches['class'];
                    $opt[$i]['right']    = 'all';
                    $opt[$i]['datatype'] = 'dropdown';

                    $opt[$i]['forcegroupby'] = true;

                    $opt[$i]['joinparams']['jointype']                             = '';
                    $opt[$i]['joinparams']['beforejoin']['table']                  = $tablename;
                    $opt[$i]['joinparams']['beforejoin']['joinparams']['jointype'] = 'itemtype_item';

                    self::addDropdownDefaultValueComputation($opt[$i], (string) $data['default_value']);
                }
            } elseif ($data['type'] === 'glpi_item') {
                $itemtype_field = sprintf('itemtype_%s', $data['field_name']);
                $items_id_field = sprintf('items_id_%s', $data['field_name']);

                $opt[$i]['table']                  = $tablename;
                $opt[$i]['field']                  = $itemtype_field;
                $opt[$i]['linkfield']              = $itemtype_field;
                $opt[$i]['name']                   = $data['container_label'] . ' - ' . $data['field_label'] . ' - ' . _n('Associated item type', 'Associated item types', Session::getPluralNumber());
                $opt[$i]['datatype']               = 'itemtypename';
                $opt[$i]['types']                  = empty($data['allowed_values']) ? [] : json_decode((string) $data['allowed_values']);
                $opt[$i]['additionalfields']       = ['itemtype'];
                $opt[$i]['joinparams']['jointype'] = 'itemtype_item';
                $opt[$i]['forcegroupby']           = true;
                $opt[$i]['massiveaction']          = false;
                $i++;

                $opt[$i]['table']                  = $tablename;
                $opt[$i]['field']                  = $items_id_field;
                $opt[$i]['linkfield']              = $items_id_field;
                $opt[$i]['name']                   = $data['container_label'] . ' - ' . $data['field_label'] . ' - ' . __('Associated item ID');
                $opt[$i]['massiveaction']          = false;
                $opt[$i]['joinparams']['jointype'] = 'itemtype_item';
                $opt[$i]['datatype']               = 'text';
                $opt[$i]['additionalfields']       = ['itemtype'];
            }
        }

        return $opt;
    }

    /**
     * Add a computation to the search option for a dropdown field to use a default value if the field is null.
     */
    private static function addDropdownDefaultValueComputation(array &$searchoption, string $default_value): void
    {
        /** @var DBmysql $DB */
        global $DB;

        if ($default_value === '') {
            return;
        }

        $default_name = Dropdown::getDropdownName($searchoption['table'], (int) $default_value);
        if ($default_name === '') {
            return;
        }

        $searchoption['computation'] = QueryFunction::coalesce([
            'TABLE.' . $searchoption['field'],
            new QueryExpression($DB::quoteValue($default_name)),
        ]);
    }

    /**
     * Get subtypes for specified itemtype.
     * Was previously retrieved using $item::defineTabs() but
     * this is not relevant with actual core.
     *
     * @param CommonDBTM $item Item instance
     *
     * @return array
     */
    private static function getSubtypes($item)
    {
        $tabs = [];
        switch ($item::class) {
            case Entity::class:
                $tabs = [
                    'Entity$2' => __('Address'),
                    'Entity$3' => __('Advanced information'),
                    'Entity$4' => __('Notifications'),
                    'Entity$5' => __('Assistance'),
                    'Entity$6' => __('Assets'),
                ];
                break;
            default:
                //Toolbox::logDebug('Item type ' . $item::getType() . ' does not have any preconfigured subtypes!');
                /* For debug purposes
                $tabs = $item->defineTabs();
                list($id, ) = each($tabs);
                // delete first element of array ($main)
                unset($tabs[$id]);*/
                break;
        }

        return $tabs;
    }

    /**
     * Retrieve the class name corresponding to an itemtype for given container.
     *
     * @param string $itemtype       Name of associated itemtype
     * @param string $container_name Name of container
     * @param string $suffix         Suffix to add
     */
    public static function getClassname(string $itemtype, string $container_name, string $suffix = ''): string
    {
        return sprintf(
            'PluginFields%s%s',
            ucfirst(self::getSystemName($itemtype, $container_name)),
            $suffix,
        );
    }

    /**
     * Retrieve the system name corresponding to an itemtype for given container.
     *
     * @param string $itemtype       Name of associated itemtype
     * @param string $container_name Name of container
     */
    protected static function getSystemName(string $itemtype, string $container_name): string
    {
        return strtolower(str_replace('\\', '', $itemtype) . preg_replace('/s$/', '', $container_name));
    }

    public static function getIcon()
    {
        return 'fas fa-tasks';
    }

    public static function getNameField()
    {
        return 'label';
    }

    public function prepareInputForClone($input)
    {
        if (array_key_exists('itemtypes', $input) && !empty($input['itemtypes'])) {
            // $input has been transformed with `Toolbox::addslashes_deep()`, and `self::prepareInputForAdd()`
            // is expecting an array, so it have to be unslashed then json decoded.
            $input['itemtypes'] = PluginFieldsToolbox::decodeJSONItemtypes($input['itemtypes']);
        } else {
            unset($input['itemtypes']);
        }

        return $input;
    }

    public function getCloneRelations(): array
    {
        return [
            PluginFieldsContainerDisplayCondition::class,
            PluginFieldsField::class,
            PluginFieldsLabelTranslation::class,
            PluginFieldsProfile::class,
        ];
    }
}
