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

declare(strict_types=1);

namespace GlpiPlugin\Field\Tests\Units;

use Computer;
use Entity;
use Glpi\Tests\DbTestCase;
use Glpi\Tests\GLPITestCase;
use GlpiPlugin\Field\Tests\FieldTestTrait;
use PluginFieldsContainer;
use PluginFieldsLabelTranslation;

require_once __DIR__ . '/../FieldTestCase.php';

final class LabelTranslationTest extends DbTestCase
{
    use FieldTestTrait;

    public function setUp(): void
    {
        GLPITestCase::setUp();
        $this->login();
    }

    public function tearDown(): void
    {
        $this->tearDownFieldTest();
        GLPITestCase::tearDown();
    }

    public function testTranslationChangesRefreshCachedLabels(): void
    {
        $container = $this->createFieldContainer([
            'label'     => 'Label cache ' . $this->getUniqueString(),
            'type'      => 'tab',
            'itemtypes' => [Computer::class],
            'is_active' => 1,
        ]);
        $item = [
            'itemtype' => PluginFieldsContainer::class,
            'id'       => $container->getID(),
            'label'    => $container->fields['label'],
        ];

        // Translation created with the container, in the session language
        $translation = new PluginFieldsLabelTranslation();
        $this->assertTrue($translation->getFromDBByCrit([
            'itemtype' => PluginFieldsContainer::class,
            'items_id' => $container->getID(),
            'language' => $_SESSION['glpilanguage'],
        ]));
        $this->assertSame($item['label'], PluginFieldsLabelTranslation::getLabelFor($item));

        $this->updateItem(PluginFieldsLabelTranslation::class, $translation->getID(), ['label' => 'Updated label']);
        $this->assertSame('Updated label', PluginFieldsLabelTranslation::getLabelFor($item));

        $this->assertTrue($translation->delete(['id' => $translation->getID()], true));
        $this->assertSame($item['label'], PluginFieldsLabelTranslation::getLabelFor($item));

        $language = $_SESSION['glpilanguage'];
        try {
            $_SESSION['glpilanguage'] = 'fr_FR';
            $this->assertSame($item['label'], PluginFieldsLabelTranslation::getLabelFor($item));

            $this->createItem(PluginFieldsLabelTranslation::class, [
                'itemtype' => PluginFieldsContainer::class,
                'items_id' => $container->getID(),
                'language' => 'fr_FR',
                'label'    => 'Translated label',
            ]);
            $this->assertSame('Translated label', PluginFieldsLabelTranslation::getLabelFor($item));
        } finally {
            $_SESSION['glpilanguage'] = $language;
        }
    }

    public function testContainerTabNameIsTranslated(): void
    {
        $container = $this->createFieldContainer([
            'label'        => 'Tab name ' . $this->getUniqueString(),
            'type'         => 'tab',
            'itemtypes'    => [Computer::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $this->createItem(PluginFieldsLabelTranslation::class, [
            'itemtype' => PluginFieldsContainer::class,
            'items_id' => $container->getID(),
            'language' => 'fr_FR',
            'label'    => 'Translated tab name',
        ]);
        $computer = $this->createItem(Computer::class, [
            'name'        => 'Computer ' . $this->getUniqueString(),
            'entities_id' => getItemByTypeName(Entity::class, '_test_root_entity', true),
        ]);

        $language = $_SESSION['glpilanguage'];
        try {
            $_SESSION['glpilanguage'] = 'fr_FR';
            $tabs = $container->getTabNameForItem($computer);
            $this->assertStringContainsString('Translated tab name', $tabs[$container->getID()]);
            $this->assertStringNotContainsString($container->fields['label'], $tabs[$container->getID()]);

            // Without translation in the session language, the label of the container is used
            $_SESSION['glpilanguage'] = 'es_ES';
            $tabs = $container->getTabNameForItem($computer);
            $this->assertStringContainsString($container->fields['label'], $tabs[$container->getID()]);
        } finally {
            $_SESSION['glpilanguage'] = $language;
        }
    }
}
