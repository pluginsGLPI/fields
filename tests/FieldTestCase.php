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

namespace GlpiPlugin\Field\Tests;

use DBmysql;
use Glpi\Form\Question;
use PluginFieldsContainer;
use PluginFieldsField;
use PluginFieldsQuestionType;
use PluginFieldsStatusOverride;
use Ticket;

trait FieldTestTrait
{
    /** @var PluginFieldsContainer[] */
    private static array $createdContainers = [];

    /** @var PluginFieldsField[] */
    private static array $createdFields = [];

    public function tearDownFieldTest(): void
    {
        // Re-login to ensure we are logged in
        $this->login();

        // Clean all questions that use QuestionTypeField to avoid issues with foreign key constraints when deleting fields
        array_map(
            fn(Question $question) => $question->delete($question->fields, true),
            iterator_to_array(Question::getSeveralFromDBByCrit(['type' => PluginFieldsQuestionType::class])),
        );

        // Clean created containers
        array_map(
            fn(PluginFieldsContainer $container) => $container->delete($container->fields, true),
            self::$createdContainers,
        );
        self::$createdContainers = [];

        // Clean created fields
        array_map(
            fn(PluginFieldsField $field) => $field->delete($field->fields, true),
            self::$createdFields,
        );
        self::$createdFields = [];

        /** @var DBmysql $DB */
        global $DB;
        $DB->clearSchemaCache();
    }

    public function createFieldContainer(array $inputs): PluginFieldsContainer
    {
        // Re-login to ensure we are logged in
        $this->login();

        $container = $this->createItem(PluginFieldsContainer::class, $inputs, ['itemtypes']);
        self::$createdContainers[] = $container;

        // Re-initialize fields plugin to register new container logic
        plugin_init_fields();

        // Clear DB schema cache to avoid issues with new container
        /** @var DBmysql $DB */
        global $DB;
        $DB->clearSchemaCache();

        return $container;
    }

    public function createField(array $inputs, array $skip_fields = []): PluginFieldsField
    {
        // Re-login to ensure we are logged in
        $this->login();

        $field = $this->createItem(PluginFieldsField::class, $inputs, array_merge(['allowed_values', 'question_types'], $skip_fields));
        self::$createdFields[] = $field;

        // Re-initialize fields plugin to register new field logic
        plugin_init_fields();

        // Clear DB schema cache to avoid issues with new field
        /** @var DBmysql $DB */
        global $DB;
        $DB->clearSchemaCache();

        return $field;
    }

    /**
     * Create a dom container with a text field mandatory only for the given ticket status
     *
     * @return array{PluginFieldsContainer, PluginFieldsField}
     */
    public function createContainerWithFieldMandatoryForStatus(string $label, int $status): array
    {
        $container = $this->createFieldContainer([
            'label'        => $label,
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $field = $this->createField([
            'label'                                     => 'Mandatory For Status Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'mandatory'                                 => 0,
        ]);

        $this->createItem(PluginFieldsStatusOverride::class, [
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'plugin_fields_fields_id'                   => $field->getID(),
            'itemtype'                                  => Ticket::class,
            'states'                                    => [$status],
            'is_readonly'                               => 0,
            'mandatory'                                 => 1,
        ], ['states', PluginFieldsContainer::getForeignKeyField()]);

        return [$container, $field];
    }
}
