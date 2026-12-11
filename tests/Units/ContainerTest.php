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

use Auth;
use Computer;
use DBmysql;
use Glpi\Tests\DbTestCase;
use Glpi\Tests\GLPITestCase;
use GlpiPlugin\Field\Tests\FieldTestTrait;
use Laminas\Mail\Storage\Message;
use MailCollector;
use Migration;
use Monitor;
use PHPUnit\Framework\Attributes\DataProvider;
use PluginFieldsContainer;
use PluginFieldsDropdown;
use PluginFieldsField;
use PluginFieldsMigration;
use PluginFieldsToolbox;
use Search;
use Session;
use Ticket;
use UserEmail;

require_once __DIR__ . '/../FieldTestCase.php';

final class ContainerTest extends DbTestCase
{
    use FieldTestTrait;

    protected function login(string $user_name = TU_USER, string $user_pass = ""): Auth
    {
        $auth = parent::login($user_name, $user_pass);
        // Items are created in the root entity: make it active so that canUpdateItem() passes its entity check.
        $this->setEntity(0, true);

        return $auth;
    }

    public function setUp(): void
    {
        GLPITestCase::setUp();
        $this->login();

        $GLOBALS['GLPI_IS_COMMAND_LINE'] = false;
        // A real web request always carries a client IP; without it SessionTracker::recordNewSession()
        // would try to insert a NULL ip_address when login() is called under the faked web context.
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    public function tearDown(): void
    {
        unset($GLOBALS['GLPI_IS_COMMAND_LINE'], $_SERVER['REMOTE_ADDR']);

        // A purge with an oversized name fails on DROP TABLE and leaks the container, even when the test failed before restoring it
        /** @var DBmysql $DB */
        global $DB;
        foreach (self::$createdContainers as $container) {
            $DB->update(
                PluginFieldsContainer::getTable(),
                ['name' => $container->fields['name']],
                ['id' => $container->getID(), 'name' => str_repeat('a', 100)],
            );
        }

        $this->tearDownFieldTest();
        GLPITestCase::tearDown();
    }

    public static function provideInvalidItemtypes(): iterable
    {
        yield 'missing itemtypes' => [
            'input' => [
                'name'  => 'test_container',
                'label' => 'Test Container',
                'type'  => 'tab',
            ],
        ];

        yield 'empty itemtypes array' => [
            'input' => [
                'name'      => 'test_container',
                'label'     => 'Test Container',
                'type'      => 'tab',
                'itemtypes' => [],
            ],
        ];

        yield 'empty itemtypes string' => [
            'input' => [
                'name'      => 'test_container',
                'label'     => 'Test Container',
                'type'      => 'tab',
                'itemtypes' => '',
            ],
        ];
    }

    #[DataProvider('provideInvalidItemtypes')]
    public function testAddWithoutItemtypesIsRejected(array $input): void
    {
        $container = new PluginFieldsContainer();
        $result = $container->add($input);

        $this->assertFalse($result);
    }

    public static function provideMalformedItemtypes(): iterable
    {
        yield 'path separator' => ['itemtype' => '../Computer'];
        yield 'leading digit' => ['itemtype' => '1Computer'];
        yield 'whitespace' => ['itemtype' => 'Computer Model'];
    }

    #[DataProvider('provideMalformedItemtypes')]
    public function testAddWithMalformedItemtypeIsRejected(string $itemtype): void
    {
        $container = new PluginFieldsContainer();
        $result = $container->add([
            'label'        => 'Malformed itemtype',
            'type'         => 'tab',
            'itemtypes'    => [$itemtype],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $this->assertFalse($result);
        $this->hasSessionMessages(ERROR, ['At least one selected object is not a valid element type']);
    }

    #[DataProvider('provideMalformedItemtypes')]
    public function testUpdateWithMalformedItemtypeIsRejected(string $itemtype): void
    {
        $container = $this->createFieldContainer([
            'label'        => 'UpdMalformed ' . $this->getUniqueString(),
            'type'         => 'tab',
            'itemtypes'    => [Computer::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $original_itemtypes = $container->fields['itemtypes'];

        $result = $container->update([
            'id'        => $container->getID(),
            'itemtypes' => json_encode([$itemtype]),
        ]);

        $this->assertFalse($result);
        $this->hasSessionMessages(ERROR, ['At least one selected object is not a valid element type']);
        $container->getFromDB($container->getID());
        $this->assertSame($original_itemtypes, $container->fields['itemtypes']);
    }

    public function testUpdateWithValidItemtypesReencodesThem(): void
    {
        $container = $this->createFieldContainer([
            'label'        => 'UpdValid ' . $this->getUniqueString(),
            'type'         => 'tab',
            'itemtypes'    => [Computer::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $result = $container->update([
            'id'        => $container->getID(),
            'itemtypes' => json_encode([Computer::class, Monitor::class]),
        ]);

        $this->assertTrue($result);
        $container->getFromDB($container->getID());
        $this->assertSame(
            [Computer::class, Monitor::class],
            PluginFieldsToolbox::decodeJSONItemtypes($container->fields['itemtypes']),
        );
    }

    public function testAddWithNamespacedItemtypeSucceeds(): void
    {
        $definition  = $this->initAssetDefinition('ns' . substr((string) $this->getUniqueString(), 0, 6));
        $asset_class = $definition->getAssetClassName();

        $container = $this->createFieldContainer([
            'label'        => 'Ns ' . substr((string) $this->getUniqueString(), 0, 4),
            'type'         => 'tab',
            'itemtypes'    => [$asset_class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $this->assertContains($asset_class, PluginFieldsToolbox::decodeJSONItemtypes($container->fields['itemtypes']));
    }

    public function testAddWithValidItemtypesSucceeds(): void
    {
        $container = $this->createFieldContainer([
            'label'        => 'ValidItemtypes ' . $this->getUniqueString(),
            'type'         => 'tab',
            'itemtypes'    => [Computer::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $this->assertGreaterThan(0, $container->getID());
    }

    public function testAddDomtabWithIncompatibleItemtypeIsRejected(): void
    {
        $container = new PluginFieldsContainer();
        $result = $container->add([
            'label'        => 'Domtab with invalid item type',
            'type'         => 'domtab',
            'subtype'      => '',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $this->assertFalse($result);
    }

    public static function provideMandatoryFieldTypes(): iterable
    {
        yield 'text'     => ['type' => 'text',     'default_value' => 'Text default',      'expected_value' => 'Text default'];
        yield 'textarea' => ['type' => 'textarea', 'default_value' => 'Textarea default',  'expected_value' => 'Textarea default'];
        yield 'url'      => ['type' => 'url',      'default_value' => 'https://example.org', 'expected_value' => 'https://example.org'];
        yield 'number'   => ['type' => 'number',   'default_value' => '42',                'expected_value' => '42'];
        yield 'date'     => ['type' => 'date',     'default_value' => '2024-01-01',        'expected_value' => '2024-01-01'];
        yield 'datetime' => ['type' => 'datetime', 'default_value' => '2024-01-01 10:00:00', 'expected_value' => '2024-01-01 10:00:00'];
        yield 'dropdown'          => ['type' => 'dropdown', 'default_value' => null, 'expected_value' => null, 'multiple' => false];
        yield 'dropdown multiple' => ['type' => 'dropdown', 'default_value' => null, 'expected_value' => null, 'multiple' => true];
        yield 'dropdown itemtype computer'          => ['type' => 'dropdown-Computer', 'default_value' => null, 'expected_value' => null, 'multiple' => false];
        yield 'dropdown itemtype computer multiple' => ['type' => 'dropdown-Computer', 'default_value' => null, 'expected_value' => null, 'multiple' => true];
    }

    #[DataProvider('provideMandatoryFieldTypes')]
    public function testMailCollectorImportRespectsMandatoryFieldDefaultValue(
        string $type,
        array|string|null $default_value,
        array|int|string|null $expected_value,
        bool $multiple = false,
    ): void {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Mail Collector Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $field_input = [
            'label'                                      => 'Mandatory Field',
            'type'                                        => $type,
            'multiple'                                    => $multiple ? 1 : 0,
            PluginFieldsContainer::getForeignKeyField()  => $container->getID(),
            'ranking'                                    => 1,
            'is_active'                                  => 1,
            'is_readonly'                                => 0,
            'mandatory'                                  => 1,
        ];

        if ($multiple) {
            $field_input['default_value'] = [];
        }

        $field = $this->createField($field_input, $multiple ? ['default_value'] : []);

        $field_name = $field->fields['name'];
        $row_key    = $type === 'dropdown' ? 'plugin_fields_' . $field_name . 'dropdowns_id' : $field_name;

        if ($type === 'dropdown') {
            $dropdown_classname = PluginFieldsDropdown::getClassname($field_name);

            if ($multiple) {
                $option_ids = [
                    $this->createItem($dropdown_classname, ['name' => 'Default option 1'])->getID(),
                    $this->createItem($dropdown_classname, ['name' => 'Default option 2'])->getID(),
                ];

                $default_value  = $option_ids;
                $expected_value = $option_ids;
            } else {
                $option_id = $this->createItem($dropdown_classname, ['name' => 'Default option'])->getID();
                $default_value  = (string) $option_id;
                $expected_value = $option_id;
            }
        } elseif ($type === 'dropdown-Computer') {
            if ($multiple) {
                $option_ids = [
                    $this->createItem(Computer::class, ['name' => 'Default option 1', 'entities_id' => 0])->getID(),
                    $this->createItem(Computer::class, ['name' => 'Default option 2', 'entities_id' => 0])->getID(),
                ];

                $default_value  = $option_ids;
                $expected_value = $option_ids;
            } else {
                $option_id = $this->createItem(Computer::class, ['name' => 'Default option', 'entities_id' => 0])->getID();
                $default_value  = $option_id;
                $expected_value = $option_id;
            }
        }

        $collector = $this->createItem(
            MailCollector::class,
            [
                'name'            => 'test-collector-' . $this->getUniqueString(),
                'is_active'       => 1,
                'requester_field' => MailCollector::REQUESTER_FIELD_FROM,
                'mail_server'     => 'imap.test.glpi.com',
                'server_type'     => '/imap',
            ],
            ['mail_server', 'server_type'],
        );

        $sender_email = 'mailcollector-test-' . $this->getUniqueString() . '@test.glpi.com';
        $this->createItem(UserEmail::class, [
            'users_id'   => Session::getLoginUserID(),
            'is_default' => 1,
            'email'      => $sender_email,
        ]);

        $message = new Message([
            'headers' => [
                'From'       => sprintf('Test requester <%s>', $sender_email),
                'To'         => 'helpdesk@glpi.com',
                'Subject'    => 'Ticket',
                'Message-Id' => '<' . uniqid('mailcollector-test-', true) . '@glpi-test.com>',
                'Date'       => 'Mon, 01 Jan 2024 12:00:00 +0000',
            ],
            'content' => 'This is a test email imported via the mail collector.',
        ]);

        $tkt = $collector->buildTicket(1, $message, ['mailgates_id' => $collector->getID(), 'play_rules' => false]);
        $tkt['entities_id'] = 0;
        $this->createItem(Ticket::class, $tkt, ['users_id', 'itemtype']);

        $this->updateItem(
            PluginFieldsField::class,
            $field->getID(),
            ['default_value' => $default_value],
            $multiple ? ['default_value'] : [],
        );

        $tkt = $collector->buildTicket(2, $message, ['mailgates_id' => $collector->getID(), 'play_rules' => false]);
        $tkt['entities_id'] = 0;
        $ticket = $this->createItem(Ticket::class, $tkt, ['users_id', 'itemtype']);

        $classname = PluginFieldsContainer::getClassname(Ticket::class, $container->fields['name']);
        $obj = getItemForItemtype($classname);
        $obj->getFromDBByCrit([
            'plugin_fields_containers_id' => $container->getID(),
            'items_id'                    => $ticket->getID(),
        ]);
        $container_ticket_fields_value = $obj->fields;
        $stored_value = $multiple ? json_decode((string) $container_ticket_fields_value[$row_key], true)
                                    : $container_ticket_fields_value[$row_key];
        $this->assertEquals($expected_value, $stored_value);
    }

    private function getDefaultValueStored(Ticket $ticket, PluginFieldsContainer $container, string $field_name, bool $multiple = false): mixed
    {
        $classname = PluginFieldsContainer::getClassname(Ticket::class, $container->fields['name']);
        $obj = getItemForItemtype($classname);
        $obj->getFromDBByCrit([
            'plugin_fields_containers_id' => $container->getID(),
            'items_id'                    => $ticket->getID(),
        ]);

        $stored = $obj->fields[$field_name];

        return $multiple ? json_decode((string) $stored, true) : $stored;
    }

    public static function provideFieldTypesForDefaultValueBackfill(): iterable
    {
        yield 'text'     => ['type' => 'text',     'created_default' => 'created default text',       'updated_default' => 'updated default text'];
        yield 'textarea' => ['type' => 'textarea', 'created_default' => 'created default textarea',   'updated_default' => 'updated default textarea'];
        yield 'richtext' => ['type' => 'richtext', 'created_default' => 'created default richtext',   'updated_default' => 'updated default richtext'];
        yield 'url'      => ['type' => 'url',      'created_default' => 'https://example.org/created', 'updated_default' => 'https://example.org/updated'];
        yield 'number'   => ['type' => 'number',   'created_default' => '42',                          'updated_default' => '99'];
        yield 'yesno'    => ['type' => 'yesno',    'created_default' => '1',                           'updated_default' => '0'];
        yield 'date'     => ['type' => 'date',     'created_default' => '2024-01-01',                  'updated_default' => '2024-02-02'];
        yield 'datetime' => ['type' => 'datetime', 'created_default' => '2024-01-01 10:00:00',         'updated_default' => '2024-02-02 11:00:00'];
        yield 'dropdown itemtype computer'          => ['type' => 'dropdown-Computer', 'created_default' => null, 'updated_default' => null, 'multiple' => false];
        yield 'dropdown itemtype computer multiple' => ['type' => 'dropdown-Computer', 'created_default' => null, 'updated_default' => null, 'multiple' => true];
    }

    #[DataProvider('provideFieldTypesForDefaultValueBackfill')]
    public function testDefaultValueIsAppliedToExistingItemsOnlyAtFieldCreation(
        string $type,
        mixed $created_default,
        mixed $updated_default,
        bool $multiple = false,
    ): void {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Backfill Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        // A first field so tickets already get a row in the container table.
        $existing_field = $this->createField([
            'label'                                     => 'Existing Field',
            'type'                                       => 'text',
            PluginFieldsContainer::getForeignKeyField()  => $container->getID(),
            'ranking'                                    => 1,
            'is_active'                                  => 1,
            'is_readonly'                                => 0,
        ]);
        $existing_field_name = $existing_field->fields['name'];

        // Tickets already existing before the new field is created.
        $ticket1 = $this->createItem(Ticket::class, [
            'name'              => 'Ticket 1 ' . $this->getUniqueString(),
            'content'           => 'Test',
            'entities_id'       => 0,
            $existing_field_name => 'value 1',
        ], [$existing_field_name]);

        $ticket2 = $this->createItem(Ticket::class, [
            'name'              => 'Ticket 2 ' . $this->getUniqueString(),
            'content'           => 'Test',
            'entities_id'       => 0,
            $existing_field_name => 'value 2',
        ], [$existing_field_name]);

        if ($type === 'dropdown-Computer') {
            [$computer1, $computer2] = $this->createItems(Computer::class, [
                ['name' => 'Computer 1', 'entities_id' => 0],
                ['name' => 'Computer 2', 'entities_id' => 0],
            ]);

            $created_default = $multiple ? [$computer1->getID()] : $computer1->getID();
            $updated_default = $multiple ? [$computer2->getID()] : $computer2->getID();
        }

        // Create a new field with a default value on the same container.
        $new_field = $this->createField(
            [
                'label'                                     => 'New Field',
                'type'                                       => $type,
                'multiple'                                   => $multiple ? 1 : 0,
                PluginFieldsContainer::getForeignKeyField()  => $container->getID(),
                'ranking'                                    => 2,
                'is_active'                                  => 1,
                'is_readonly'                                => 0,
                'default_value'                              => $created_default,
            ],
            $multiple ? ['default_value'] : [],
        );
        $new_field_name = $new_field->fields['name'];

        $readValue = function (Ticket $ticket) use ($container, $new_field_name, $multiple): mixed {
            $stored = $this->getDefaultValueStored($ticket, $container, $new_field_name);

            return $multiple ? json_decode((string) $stored, true) : $stored;
        };

        // Assert: the default value was applied to all objects that already existed.
        $this->assertEquals($created_default, $readValue($ticket1));
        $this->assertEquals($created_default, $readValue($ticket2));

        // Change the default value afterwards, through an update, not a creation.
        $this->updateItem(
            PluginFieldsField::class,
            $new_field->getID(),
            ['default_value' => $updated_default],
            $multiple ? ['default_value'] : [],
        );

        // The update must not retroactively change existing objects values.
        $this->assertEquals($created_default, $readValue($ticket1));
        $this->assertEquals($created_default, $readValue($ticket2));

        // Sanity check: a ticket created after the update still gets the new default,
        // proving the update did take effect, just not retroactively.
        $ticket3 = $this->createItem(Ticket::class, [
            'name'        => 'Ticket 3 ' . $this->getUniqueString(),
            'content'     => 'Test',
            'entities_id' => 0,
        ]);
        $this->assertEquals($updated_default, $readValue($ticket3));
    }

    public function testYesNoDefaultValueIsNormalized(): void
    {
        /** @var DBmysql $DB */
        global $DB;

        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'YesNo Default Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $field = $this->createField(
            [
                'label'                                     => 'YesNo Field',
                'type'                                      => 'yesno',
                PluginFieldsContainer::getForeignKeyField() => $container->getID(),
                'ranking'                                   => 1,
                'is_active'                                 => 1,
                'is_readonly'                               => 0,
                'default_value'                             => 'yes',
            ],
            ['default_value'],
        );
        $this->assertSame('1', $field->fields['default_value']);

        $this->updateItem(PluginFieldsField::class, $field->getID(), ['default_value' => 'Non'], ['default_value']);
        $this->assertTrue($field->getFromDB($field->getID()));
        $this->assertSame('0', $field->fields['default_value']);

        // Legacy data: default value typed as free text before the Yes/No selector was used
        $DB->update(PluginFieldsField::getTable(), ['default_value' => 'Non'], ['id' => $field->getID()]);

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'YesNo ticket ' . $this->getUniqueString(),
            'content'     => 'Test',
            'entities_id' => 0,
        ]);

        $this->assertEquals(0, $this->getDefaultValueStored($ticket, $container, $field->fields['name']));
    }

    /**
     * Create a ticket container holding one dropdown field and one active text field
     * (so that a row is always written for the new ticket).
     *
     * @return array{0: PluginFieldsContainer, 1: PluginFieldsField}
     */
    private function createContainerWithDropdownField(int $is_active, string $default_value): array
    {
        $container = $this->createFieldContainer([
            'label'        => 'Dropdown Default Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $this->createField([
            'label'                                     => 'Text Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'default_value'                             => 'text default',
        ]);

        $field = $this->createField([
            'label'                                     => 'City',
            'type'                                      => 'dropdown',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 2,
            'is_active'                                 => $is_active,
            'is_readonly'                               => 0,
            'default_value'                             => $default_value,
        ], ['default_value']);

        return [$container, $field];
    }

    private function getStoredDropdownValue(Ticket $ticket, PluginFieldsContainer $container, PluginFieldsField $field): mixed
    {
        $classname = PluginFieldsContainer::getClassname(Ticket::class, $container->fields['name']);
        $obj = getItemForItemtype($classname);
        $this->assertTrue($obj->getFromDBByCrit([
            'plugin_fields_containers_id' => $container->getID(),
            'items_id'                    => $ticket->getID(),
        ]));

        return $obj->fields[sprintf('plugin_fields_%sdropdowns_id', $field->fields['name'])];
    }

    public function testInactiveDropdownFieldDefaultValueIsIgnoredOnItemCreation(): void
    {
        [$container, $field] = $this->createContainerWithDropdownField(0, '5');

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Inactive dropdown ticket ' . $this->getUniqueString(),
            'content'     => 'Test',
            'entities_id' => 0,
        ]);

        $this->assertEmpty($this->getStoredDropdownValue($ticket, $container, $field));
    }

    public function testDropdownNonNumericDefaultValueDoesNotBreakItemCreation(): void
    {
        /** @var DBmysql $DB */
        global $DB;

        [$container, $field] = $this->createContainerWithDropdownField(1, '');

        // Legacy data: a free text default value saved before the dropdown selector was used
        $DB->update(PluginFieldsField::getTable(), ['default_value' => 'Luanda'], ['id' => $field->getID()]);

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Non numeric dropdown ticket ' . $this->getUniqueString(),
            'content'     => 'Test',
            'entities_id' => 0,
        ]);

        $this->assertEquals(0, $this->getStoredDropdownValue($ticket, $container, $field));
    }

    public function testReadonlyDropdownNonNumericDefaultValueDoesNotBreakItemCreation(): void
    {
        /** @var DBmysql $DB */
        global $DB;

        [$container, $field] = $this->createContainerWithDropdownField(1, '');

        // Legacy data: a free text default value on a read-only dropdown field
        $DB->update(
            PluginFieldsField::getTable(),
            ['default_value' => 'Luanda', 'is_readonly' => 1],
            ['id' => $field->getID()],
        );

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Read-only dropdown ticket ' . $this->getUniqueString(),
            'content'     => 'Test',
            'entities_id' => 0,
        ]);

        $this->assertEquals(0, $this->getStoredDropdownValue($ticket, $container, $field));
    }

    private function createGlpiDropdownField(PluginFieldsContainer $container, string $default_value, int $is_readonly = 0): PluginFieldsField
    {
        return $this->createField([
            'label'                                     => 'Owner',
            'type'                                      => 'dropdown-User',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 2,
            'is_active'                                 => 1,
            'is_readonly'                               => $is_readonly,
            'default_value'                             => $default_value,
        ], ['default_value']);
    }

    public function testReadonlyGlpiDropdownNonNumericDefaultValueDoesNotBreakItemCreation(): void
    {
        /** @var DBmysql $DB */
        global $DB;

        [$container] = $this->createContainerWithDropdownField(1, '');
        $field = $this->createGlpiDropdownField($container, '');

        // Legacy data: a free text default value on a read-only GLPI dropdown field
        $DB->update(
            PluginFieldsField::getTable(),
            ['default_value' => 'Luanda', 'is_readonly' => 1],
            ['id' => $field->getID()],
        );

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Read-only GLPI dropdown ticket ' . $this->getUniqueString(),
            'content'     => 'Test',
            'entities_id' => 0,
        ]);

        $this->assertEquals(0, $this->getDefaultValueStored($ticket, $container, $field->fields['name']));
    }

    public function testGlpiDropdownDefaultValueIsNormalizedOnSave(): void
    {
        [$container] = $this->createContainerWithDropdownField(1, '');
        $field = $this->createGlpiDropdownField($container, 'abc');
        $this->assertSame('', $field->fields['default_value']);

        $this->updateItem(PluginFieldsField::class, $field->getID(), ['default_value' => '7']);
        $this->assertTrue($field->getFromDB($field->getID()));
        $this->assertSame('7', $field->fields['default_value']);
    }

    public function testDropdownDefaultValueIsNormalizedOnSave(): void
    {
        [, $field] = $this->createContainerWithDropdownField(1, 'abc');
        $this->assertSame('', $field->fields['default_value']);

        $this->updateItem(PluginFieldsField::class, $field->getID(), ['default_value' => '7']);
        $this->assertTrue($field->getFromDB($field->getID()));
        $this->assertSame('7', $field->fields['default_value']);

        $this->updateItem(PluginFieldsField::class, $field->getID(), ['default_value' => 'Luanda'], ['default_value']);
        $this->assertTrue($field->getFromDB($field->getID()));
        $this->assertSame('', $field->fields['default_value']);
    }

    public function testDropdownDefaultValueOutOfIntegerRangeIsNormalizedOnSave(): void
    {
        [, $field] = $this->createContainerWithDropdownField(1, '');

        $this->updateItem(PluginFieldsField::class, $field->getID(), ['default_value' => '2147483648'], ['default_value']);
        $this->assertTrue($field->getFromDB($field->getID()));
        $this->assertSame('', $field->fields['default_value']);

        $this->updateItem(PluginFieldsField::class, $field->getID(), ['default_value' => '2147483647'], ['default_value']);
        $this->assertTrue($field->getFromDB($field->getID()));
        $this->assertSame('2147483647', $field->fields['default_value']);
    }

    public function testMigrationNormalizesYesNoDefaultValues(): void
    {
        /** @var DBmysql $DB */
        global $DB;

        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'YesNo Migration Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $cases = [
            // legacy default value => expected default value
            'Non' => '0',
            'yes' => '1',
            'Oui' => '1',
            ''    => '0',
            '0'   => '0',
            '1'   => '1',
        ];

        $fields_ids = [];
        foreach (array_keys($cases) as $i => $legacy_value) {
            $field = $this->createField([
                'label'                                     => 'YesNo Migration Field ' . $i,
                'type'                                      => 'yesno',
                PluginFieldsContainer::getForeignKeyField() => $container->getID(),
                'ranking'                                   => $i + 1,
                'is_active'                                 => 1,
                'is_readonly'                               => 0,
            ]);

            // Legacy data: default value typed as free text before the Yes/No selector was used
            $DB->update(PluginFieldsField::getTable(), ['default_value' => (string) $legacy_value], ['id' => $field->getID()]);
            $fields_ids[$legacy_value] = $field->getID();
        }

        $migration = new PluginFieldsMigration('0');
        PluginFieldsField::installBaseData($migration, '0');
        $migration->executeMigration();

        foreach ($cases as $legacy_value => $expected_value) {
            $field = PluginFieldsField::getById($fields_ids[$legacy_value]);
            $this->assertSame($expected_value, $field->fields['default_value'], (string) $legacy_value);
        }
    }

    public function testMigrationNormalizesDropdownDefaultValues(): void
    {
        /** @var DBmysql $DB */
        global $DB;

        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Dropdown Migration Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $cases = [
            // [type, multiple, legacy default value, expected default value]
            ['dropdown', 0, 'Luanda', ''],
            ['dropdown', 0, '5', '5'],
            ['dropdown', 0, '', ''],
            ['dropdown', 0, '2147483648', ''],
            ['dropdown', 0, '-1', ''],
            ['dropdown', 0, null, null],
            ['dropdown', 1, '[5,6]', '[5,6]'],
            ['dropdown-User', 0, 'Luanda', ''],
            ['dropdown-User', 0, '7', '7'],
        ];

        $fields_ids = [];
        foreach ($cases as $i => [$type, $multiple, $legacy_value]) {
            $field = $this->createField([
                'label'                                     => 'Dropdown Migration Field ' . $i,
                'type'                                      => $type,
                'multiple'                                  => $multiple,
                PluginFieldsContainer::getForeignKeyField() => $container->getID(),
                'ranking'                                   => $i + 1,
                'is_active'                                 => 1,
                'is_readonly'                               => 0,
                'default_value'                             => '',
            ], ['default_value']);

            // Legacy data: default value typed as free text before an id was expected
            $DB->update(PluginFieldsField::getTable(), ['default_value' => $legacy_value], ['id' => $field->getID()]);
            $fields_ids[$i] = $field->getID();
        }

        $migration = new PluginFieldsMigration('0');
        PluginFieldsField::installBaseData($migration, '0');
        $migration->executeMigration();

        foreach ($cases as $i => [$type, $multiple, $legacy_value, $expected_value]) {
            $field = PluginFieldsField::getById($fields_ids[$i]);
            $this->assertSame(
                $expected_value,
                $field->fields['default_value'],
                sprintf('%s (multiple: %d): %s', $type, $multiple, var_export($legacy_value, true)),
            );
        }
    }

    public function testMultipleDropdownDefaultValueSurvivesUpdate(): void
    {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Multiple Dropdown Default Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $field = $this->createField([
            'label'                                     => 'Cities',
            'type'                                      => 'dropdown',
            'multiple'                                  => 1,
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'default_value'                             => [5, 6],
        ], ['default_value']);
        $this->assertSame('[5,6]', $field->fields['default_value']);

        // Update without default_value in the input: the default must be kept
        $this->updateItem(PluginFieldsField::class, $field->getID(), ['label' => 'Cities renamed']);
        $this->assertTrue($field->getFromDB($field->getID()));
        $this->assertSame('Cities renamed', $field->fields['label']);
        $this->assertSame('[5,6]', $field->fields['default_value']);

        // Update with a new default_value: the default must be replaced
        $this->updateItem(PluginFieldsField::class, $field->getID(), ['default_value' => [7]], ['default_value']);
        $this->assertTrue($field->getFromDB($field->getID()));
        $this->assertSame('[7]', $field->fields['default_value']);
    }

    public static function provideFieldTypesForSearchDefaultValue(): iterable
    {
        yield 'text'     => ['type' => 'text',     'default_value' => 'search default text'];
        yield 'textarea' => ['type' => 'textarea', 'default_value' => 'search default textarea'];
        yield 'richtext' => ['type' => 'richtext', 'default_value' => 'search default richtext'];
        yield 'url'      => ['type' => 'url',      'default_value' => 'https://example.org/search-default'];
        yield 'number'   => ['type' => 'number',   'default_value' => '42'];
        yield 'yesno'    => ['type' => 'yesno',    'default_value' => '1'];
        yield 'yesno no' => ['type' => 'yesno',    'default_value' => '0'];
        yield 'date'     => ['type' => 'date',     'default_value' => '2024-01-01'];
        yield 'date now' => ['type' => 'date',     'default_value' => 'now'];
        yield 'datetime' => ['type' => 'datetime', 'default_value' => '2024-01-01 10:00:00'];
        yield 'dropdown'                            => ['type' => 'dropdown',          'multiple' => false];
        yield 'dropdown multiple'                   => ['type' => 'dropdown',          'multiple' => true];
        yield 'dropdown itemtype computer'          => ['type' => 'dropdown-Computer', 'multiple' => false];
        yield 'dropdown itemtype computer multiple' => ['type' => 'dropdown-Computer', 'multiple' => true];
    }

    #[DataProvider('provideFieldTypesForSearchDefaultValue')]
    public function testSearchoptionsShowsDefaultValueFieldWithoutAnyRow(
        string $type,
        ?string $default_value = null,
        bool $multiple = false,
    ): void {
        $this->login();
        $entities_id = $_SESSION['glpiactive_entity'];

        $container = $this->createFieldContainer([
            'label'        => 'Search Default Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => $entities_id,
            'is_recursive' => 1,
        ]);

        // Ticket created before the field exists
        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Search default ticket ' . $this->getUniqueString(),
            'content'     => 'Test',
            'entities_id' => $entities_id,
        ]);

        $expected_displayname = null;

        if ($type === 'dropdown-Computer') {
            [$option1, $option2] = $this->createItems(Computer::class, [
                ['name' => 'Search default option 1 ' . $this->getUniqueString(), 'entities_id' => $entities_id],
                ['name' => 'Search default option 2 ' . $this->getUniqueString(), 'entities_id' => $entities_id],
            ]);

            $default_value = $multiple ? [$option1->getID(), $option2->getID()] : (string) $option1->getID();
            $expected_displayname = $multiple
                ? implode('<br />', [$option1->fields['name'], $option2->fields['name']])
                : $option1->fields['name'];
        }

        $field_input = [
            'label'                                      => 'Search Default Field',
            'type'                                       => $type,
            'multiple'                                   => $multiple ? 1 : 0,
            PluginFieldsContainer::getForeignKeyField()  => $container->getID(),
            'ranking'                                    => 1,
            'is_active'                                  => 1,
            'is_readonly'                                => 0,
        ];

        // The default value for dropdown type fields can only be set after the field is created,
        // because it requires the creation of dropdown items first.
        if ($type !== 'dropdown') {
            $field_input['default_value'] = $default_value;
        } elseif ($multiple) {
            $field_input['default_value'] = [];
        }

        $field = $this->createField($field_input, $multiple ? ['default_value'] : []);

        if ($type === 'dropdown') {
            $dropdown_classname = PluginFieldsDropdown::getClassname($field->fields['name']);
            [$option1, $option2] = $this->createItems($dropdown_classname, [
                ['name' => 'Search default option 1 ' . $this->getUniqueString()],
                ['name' => 'Search default option 2 ' . $this->getUniqueString()],
            ]);

            $default_value = $multiple ? [$option1->getID(), $option2->getID()] : (string) $option1->getID();
            $expected_displayname = $multiple
                ? implode('<br />', [$option1->fields['name'], $option2->fields['name']])
                : $option1->fields['name'];

            $this->updateItem(
                PluginFieldsField::class,
                $field->getID(),
                ['default_value' => $default_value],
                $multiple ? ['default_value'] : [],
            );
        }

        $searchopt = Search::getOptions(Ticket::class);
        $so_id = PluginFieldsField::SEARCH_OPTION_STARTING_INDEX + $field->getID();
        $this->assertArrayHasKey($so_id, $searchopt);

        $data = Search::getDatas(
            Ticket::class,
            [
                'is_deleted' => 0,
                'start'      => 0,
                'criteria'   => [
                    ['field' => 'view', 'searchtype' => 'contains', 'value' => $ticket->fields['name']],
                ],
            ],
            [$so_id],
        );

        $this->assertSame(1, $data['data']['totalcount']);
        $row = current($data['data']['rows']);

        if ($type === 'dropdown-Computer' || $type === 'dropdown') {
            $this->assertTrue(isset($row['Ticket_' . $so_id]['displayname']));
            $this->assertSame($expected_displayname, $row['Ticket_' . $so_id]['displayname']);
        } elseif ($default_value === 'now') {
            // 'now' is resolved to the current server time at query time,
            // not stored as the literal string 'now'.
            $this->assertMatchesRegularExpression(
                '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
                (string) $row['raw']['ITEM_Ticket_' . $so_id],
            );
        } elseif ($type === 'yesno') {
            $this->assertSame((int) $default_value, $row['raw']['ITEM_Ticket_' . $so_id]);
        } else {
            $this->assertSame($default_value, $row['raw']['ITEM_Ticket_' . $so_id]);
        }
    }

    public function testSearchoptionsKeepsYesnoStoredValueAsInteger(): void
    {
        $this->login();
        $entities_id = $_SESSION['glpiactive_entity'];

        $container = $this->createFieldContainer([
            'label'        => 'Search Yesno Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => $entities_id,
            'is_recursive' => 1,
        ]);

        $field = $this->createField([
            'label'                                     => 'Search Yesno Field',
            'type'                                      => 'yesno',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'default_value'                             => '0',
        ]);

        // Ticket created after the field, so its row stores the default value
        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Search yesno ticket ' . $this->getUniqueString(),
            'content'     => 'Test',
            'entities_id' => $entities_id,
        ]);
        $this->assertSame(0, $this->getDefaultValueStored($ticket, $container, $field->fields['name']));

        $so_id = PluginFieldsField::SEARCH_OPTION_STARTING_INDEX + $field->getID();
        $data = Search::getDatas(
            Ticket::class,
            [
                'is_deleted' => 0,
                'start'      => 0,
                'criteria'   => [
                    ['field' => 'view', 'searchtype' => 'contains', 'value' => $ticket->fields['name']],
                ],
            ],
            [$so_id],
        );

        $this->assertSame(1, $data['data']['totalcount']);
        $row = current($data['data']['rows']);
        $this->assertSame(0, $row['raw']['ITEM_Ticket_' . $so_id]);
    }

    public function testInstallUserDataDisablesOversizedContainerName(): void
    {
        /** @var DBmysql $DB */
        global $DB;

        // Bypass prepareInputForAdd's own length guard to simulate a container
        // whose name was corrupted/imported before this length was enforced.
        $DB->insert(PluginFieldsContainer::getTable(), [
            'name'         => str_repeat('a', 100),
            'label'        => 'Oversized ' . $this->getUniqueString(),
            'itemtypes'    => json_encode([Computer::class]),
            'type'         => 'tab',
            'entities_id'  => 0,
            'is_recursive' => 1,
            'is_active'    => 1,
        ]);
        $container_id = $DB->insertId();

        try {
            $result = PluginFieldsContainer::installUserData(new Migration('1.24.4'), '1.24.4');
            $this->assertTrue($result);

            $container = new PluginFieldsContainer();
            $this->assertTrue($container->getFromDB($container_id));
            $this->assertSame(0, (int) $container->fields['is_active']);
        } finally {
            $DB->delete(PluginFieldsContainer::getTable(), ['id' => $container_id]);
        }
    }

    public function testRenameOversizedContainerSucceeds(): void
    {
        $container = $this->createFieldContainer([
            'label'        => 'RenameMe ' . $this->getUniqueString(),
            'type'         => 'tab',
            'itemtypes'    => [Computer::class],
            'is_active'    => 0,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        /** @var DBmysql $DB */
        global $DB;
        $DB->update(PluginFieldsContainer::getTable(), ['name' => str_repeat('a', 100)], ['id' => $container->getID()]);

        $new_name          = 'Renamed' . str_replace('-', '', $this->getUniqueString());
        $expected_new_name = (new PluginFieldsToolbox())->getSystemNameFromLabel($new_name);

        $result = PluginFieldsContainer::renameOversizedContainer($container->getID(), $new_name);
        $this->assertTrue($result);

        $reloaded = new PluginFieldsContainer();
        $this->assertTrue($reloaded->getFromDB($container->getID()));
        $this->assertSame($expected_new_name, $reloaded->fields['name']);
        $this->assertSame(1, (int) $reloaded->fields['is_active']);

        $table = getTableForItemType(PluginFieldsContainer::getClassname(Computer::class, $expected_new_name));
        $this->assertTrue($DB->tableExists($table));

        // The reactivated container must be genuinely usable, not just flagged active.
        $field = $this->createField([
            'label'                                      => 'Serial extra ' . str_replace('-', '', $this->getUniqueString()),
            'type'                                        => 'text',
            PluginFieldsContainer::getForeignKeyField()   => $container->getID(),
            'ranking'                                     => 1,
            'is_active'                                   => 1,
            'is_readonly'                                 => 0,
        ]);
        $field_name = $field->fields['name'];

        $computer = $this->createItem(Computer::class, [
            'name'        => 'Computer for rename test',
            'entities_id' => 0,
        ]);
        $computer_item = new Computer();
        $this->assertTrue($computer_item->update([
            'id'        => $computer->getID(),
            $field_name => 'real value',
        ]));

        $rows = $DB->request(['FROM' => $table, 'WHERE' => ['items_id' => $computer->getID()]]);
        $this->assertCount(1, $rows);
        $this->assertSame('real value', $rows->current()[$field_name]);
    }

    public function testRenameOversizedContainerRecoversDataFromOrphanTable(): void
    {
        // Simulate a container that had a real, working table on an older GLPI/plugin
        // version: the container row gets its name overwritten by a migration step
        // (losing the link to its own table), while the physical table survives untouched.
        $container = $this->createFieldContainer([
            'label'        => 'RealData ' . $this->getUniqueString(),
            'type'         => 'tab',
            'itemtypes'    => [Computer::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $field = $this->createField([
            'label'                                      => 'Serial extra ' . str_replace('-', '', $this->getUniqueString()),
            'type'                                        => 'text',
            PluginFieldsContainer::getForeignKeyField()   => $container->getID(),
            'ranking'                                     => 1,
            'is_active'                                   => 1,
            'is_readonly'                                 => 0,
        ]);
        $field_name = $field->fields['name'];

        $computer = $this->createItem(Computer::class, [
            'name'        => 'Computer with real data',
            'entities_id' => 0,
        ]);
        $computer_item = new Computer();
        $this->assertTrue($computer_item->update([
            'id'        => $computer->getID(),
            $field_name => 'data from an older version',
        ]));

        $old_table = getTableForItemType(PluginFieldsContainer::getClassname(Computer::class, $container->fields['name']));

        /** @var DBmysql $DB */
        global $DB;
        $DB->update(PluginFieldsContainer::getTable(), ['name' => str_repeat('a', 100)], ['id' => $container->getID()]);

        $new_name = 'Recovered' . str_replace('-', '', $this->getUniqueString());

        $result = PluginFieldsContainer::renameOversizedContainer($container->getID(), $new_name);
        $this->assertTrue($result);

        $new_table = getTableForItemType(PluginFieldsContainer::getClassname(Computer::class, $new_name));
        $this->assertFalse($DB->tableExists($old_table));
        $this->assertTrue($DB->tableExists($new_table));

        $rows = $DB->request(['FROM' => $new_table, 'WHERE' => ['items_id' => $computer->getID()]]);
        $this->assertCount(1, $rows);
        $this->assertSame('data from an older version', $rows->current()[$field_name]);
    }

    public function testRenameOversizedContainerKeepsFieldColumnsOfEmptyOrphanTable(): void
    {
        $container = $this->createFieldContainer([
            'label'        => 'EmptyData ' . $this->getUniqueString(),
            'type'         => 'tab',
            'itemtypes'    => [Computer::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $field = $this->createField([
            'label'                                      => 'Serial extra ' . str_replace('-', '', $this->getUniqueString()),
            'type'                                        => 'text',
            PluginFieldsContainer::getForeignKeyField()   => $container->getID(),
            'ranking'                                     => 1,
            'is_active'                                   => 1,
            'is_readonly'                                 => 0,
        ]);
        $field_name = $field->fields['name'];

        $old_table = getTableForItemType(PluginFieldsContainer::getClassname(Computer::class, $container->fields['name']));

        /** @var DBmysql $DB */
        global $DB;
        $this->assertSame(0, countElementsInTable($old_table));
        $DB->update(PluginFieldsContainer::getTable(), ['name' => str_repeat('a', 100)], ['id' => $container->getID()]);

        $new_name = 'EmptyRecovered' . str_replace('-', '', $this->getUniqueString());

        $this->assertTrue(PluginFieldsContainer::renameOversizedContainer($container->getID(), $new_name));

        $new_table = getTableForItemType(PluginFieldsContainer::getClassname(Computer::class, $new_name));
        $this->assertFalse($DB->tableExists($old_table));
        $this->assertTrue($DB->fieldExists($new_table, $field_name));

        $computer = $this->createItem(Computer::class, [
            'name'        => 'Computer after empty rename',
            'entities_id' => 0,
        ]);
        $computer_item = new Computer();
        $this->assertTrue($computer_item->update([
            'id'        => $computer->getID(),
            $field_name => 'saved after rename',
        ]));

        $rows = $DB->request(['FROM' => $new_table, 'WHERE' => ['items_id' => $computer->getID()]]);
        $this->assertCount(1, $rows);
        $this->assertSame('saved after rename', $rows->current()[$field_name]);
    }

    public function testRenameOversizedContainerFailsForUnknownContainer(): void
    {
        $result = PluginFieldsContainer::renameOversizedContainer(999999999, 'whatever');

        $this->assertFalse($result);
    }

    public function testRenameOversizedContainerFailsWhenNameIsStillTooLong(): void
    {
        $container = $this->createFieldContainer([
            'label'        => 'StillTooLong ' . $this->getUniqueString(),
            'type'         => 'tab',
            'itemtypes'    => [Computer::class],
            'is_active'    => 0,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        /** @var DBmysql $DB */
        global $DB;
        $DB->update(PluginFieldsContainer::getTable(), ['name' => str_repeat('a', 100)], ['id' => $container->getID()]);

        $result = PluginFieldsContainer::renameOversizedContainer($container->getID(), str_repeat('a', 100));

        $this->assertFalse($result);

        $reloaded = new PluginFieldsContainer();
        $this->assertTrue($reloaded->getFromDB($container->getID()));
        $this->assertSame(str_repeat('a', 100), $reloaded->fields['name']);
        $this->assertSame(0, (int) $reloaded->fields['is_active']);
    }

    public static function invalidRenameNameProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'blank' => ['   '];
        yield 'non alphanumeric' => ['!!!'];
    }

    #[DataProvider('invalidRenameNameProvider')]
    public function testRenameOversizedContainerFailsWithInvalidName(string $new_name): void
    {
        $container = $this->createFieldContainer([
            'label'        => 'InvalidName ' . $this->getUniqueString(),
            'type'         => 'tab',
            'itemtypes'    => [Computer::class],
            'is_active'    => 0,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        /** @var DBmysql $DB */
        global $DB;
        $DB->update(PluginFieldsContainer::getTable(), ['name' => str_repeat('a', 100)], ['id' => $container->getID()]);

        $result = PluginFieldsContainer::renameOversizedContainer($container->getID(), $new_name);

        $this->assertFalse($result);

        $reloaded = new PluginFieldsContainer();
        $this->assertTrue($reloaded->getFromDB($container->getID()));
        $this->assertSame(str_repeat('a', 100), $reloaded->fields['name']);
        $this->assertSame(0, (int) $reloaded->fields['is_active']);
    }

    public function testUpdateCannotReactivateOversizedContainer(): void
    {
        $container = $this->createFieldContainer([
            'label'        => 'NoReactivate ' . $this->getUniqueString(),
            'type'         => 'tab',
            'itemtypes'    => [Computer::class],
            'is_active'    => 0,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        /** @var DBmysql $DB */
        global $DB;
        $DB->update(PluginFieldsContainer::getTable(), ['name' => str_repeat('a', 100)], ['id' => $container->getID()]);

        $updater = new PluginFieldsContainer();
        $this->assertFalse($updater->update([
            'id'        => $container->getID(),
            'is_active' => 1,
        ]));
        $this->hasSessionMessages(ERROR, ['Table name too long: rename the container to reactivate it.']);

        $reloaded = new PluginFieldsContainer();
        $this->assertTrue($reloaded->getFromDB($container->getID()));
        $this->assertSame(0, (int) $reloaded->fields['is_active']);
    }

    public function testRenameOversizedContainerFailsOnNameCollision(): void
    {
        $existing = $this->createFieldContainer([
            'label'        => 'Existing ' . $this->getUniqueString(),
            'type'         => 'tab',
            'itemtypes'    => [Computer::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $container = $this->createFieldContainer([
            'label'        => 'Colliding ' . $this->getUniqueString(),
            'type'         => 'tab',
            'itemtypes'    => [Computer::class],
            'is_active'    => 0,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        /** @var DBmysql $DB */
        global $DB;
        $DB->update(PluginFieldsContainer::getTable(), ['name' => str_repeat('a', 100)], ['id' => $container->getID()]);

        $result = PluginFieldsContainer::renameOversizedContainer($container->getID(), $existing->fields['name']);

        $this->assertFalse($result);

        $reloaded = new PluginFieldsContainer();
        $this->assertTrue($reloaded->getFromDB($container->getID()));
        $this->assertSame(0, (int) $reloaded->fields['is_active']);
    }

    public function testValuesAreReadAndPurgedForTheirItemtypeOnly(): void
    {
        $container = $this->createFieldContainer([
            'label'        => 'Itemtype values ' . $this->getUniqueString(),
            'type'         => 'tab',
            'itemtypes'    => [Computer::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $field = $this->createField([
            'label'                                     => 'Itemtype text ' . str_replace('-', '', $this->getUniqueString()),
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
        ]);
        $field_name = $field->fields['name'];

        $computer = $this->createItem(Computer::class, [
            'name'        => 'Computer with itemtype values',
            'entities_id' => 0,
        ]);
        $this->assertTrue((new Computer())->update([
            'id'        => $computer->getID(),
            $field_name => 'computer value',
        ]));

        // Values row of another itemtype sharing the same items_id
        /** @var DBmysql $DB */
        global $DB;
        $table = getTableForItemType(PluginFieldsContainer::getClassname(Computer::class, $container->fields['name']));
        $DB->insert($table, [
            'items_id'                                  => $computer->getID(),
            'itemtype'                                  => Monitor::class,
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            $field_name                                 => 'monitor value',
        ]);

        $this->assertTrue((new Computer())->update([
            'id'        => $computer->getID(),
            $field_name => 'updated computer value',
        ]));

        $values = [];
        foreach ($DB->request(['FROM' => $table, 'WHERE' => ['items_id' => $computer->getID()]]) as $row) {
            $values[$row['itemtype']] = $row[$field_name];
        }

        $this->assertSame([Computer::class => 'updated computer value', Monitor::class => 'monitor value'], $values);

        $this->assertTrue((new Computer())->delete(['id' => $computer->getID()], true));

        $rows = $DB->request(['FROM' => $table, 'WHERE' => ['items_id' => $computer->getID()]]);
        $this->assertCount(1, $rows);
        $this->assertSame(Monitor::class, $rows->current()['itemtype']);
    }
}
