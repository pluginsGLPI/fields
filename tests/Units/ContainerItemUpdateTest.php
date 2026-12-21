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

namespace GlpiPlugin\Field\Tests\Units;

use Auth;
use Change;
use Computer;
use DBmysql;
use Glpi\Tests\DbTestCase;
use Glpi\Tests\GLPITestCase;
use GlpiPlugin\Field\Tests\FieldTestTrait;
use PluginFieldsContainer;
use PluginFieldsContainerDisplayCondition;
use PluginFieldsDropdown;
use Ticket;
use Entity;
use Location;
use Notification;
use Problem;
use Supplier;
use User;

require_once __DIR__ . '/../FieldTestCase.php';

/**
 * Tests covering ticket/ITIL updates containing both native fields and plugin Fields.
 *
 * These tests reproduce the bug where API update calls update only native fields
 * and silently skip plugin fields injected by the Fields plugin.
 *
 * Scenarios covered:
 *  - Hook registration guard: CRUD hooks are registered even without an active session
 *  - API-like context: update and create with plugin fields after session-less init
 *  - Single DOM container, update with both native and plugin fields (main bug scenario)
 *  - Single DOM container, update with explicit c_id in payload
 *  - DOM + TAB containers, each updated independently via c_id
 *  - Constraint: only one DOM container per itemtype
 *  - Create with plugin fields
 *  - Successive updates round-trip
 *  - Ticket update without plugin fields (regression guard)
 */
final class ContainerItemUpdateTest extends DbTestCase
{
    use FieldTestTrait;

    public function setUp(): void
    {
        GLPITestCase::setUp();

        $GLOBALS['GLPI_IS_COMMAND_LINE'] = false;
        // A real web request always carries a client IP; without it SessionTracker::recordNewSession()
        // would try to insert a NULL ip_address when login() is called under the faked web context.
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    protected function login(string $user_name = TU_USER, string $user_pass = ""): Auth
    {
        $auth = parent::login($user_name, $user_pass);
        // Items are created in the root entity: make it active so that canUpdateItem() passes its entity check.
        $this->setEntity(0, true);

        return $auth;
    }

    public function tearDown(): void
    {
        unset($GLOBALS['GLPI_IS_COMMAND_LINE'], $_SERVER['REMOTE_ADDR']);

        global $DB;
        $DB->setMustUnsanitizeData(false); // Be sure to switch back to disabled unsanitization.

        $container = new PluginFieldsContainer();
        foreach ($container->find() as $container_fields) {
            $container->delete($container_fields, true);
        }

        GLPITestCase::tearDown();
    }


    // -----------------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------------

    /**
     * Read Fields plugin values for a given item from its container table.
     *
     * @param string $itemtype  e.g. Ticket::class
     * @param int    $items_id  The item ID
     * @param int    $c_id      The container ID
     * @return array|false      Row from the container table, or false if none
     */
    private function getPluginFieldValues(string $itemtype, int $items_id, int $c_id): array|false
    {
        $container = new PluginFieldsContainer();
        $container->getFromDB($c_id);

        $classname = PluginFieldsContainer::getClassname($itemtype, $container->fields['name']);
        $obj = new $classname();
        $rows = $obj->find([
            'plugin_fields_containers_id' => $c_id,
            'items_id'                    => $items_id,
        ]);

        return count($rows) > 0 ? current($rows) : false;
    }

    /**
     * Update a ticket, skipping plugin field verification in the native item.
     * Plugin fields are stored in a separate table and cannot be retrieved from
     * $item->fields, so they must be excluded from DbTestCase::updateItem checks.
     */
    private function updateTicket(int $ticket_id, array $input, array $plugin_field_names = []): void
    {
        $this->updateItem(Ticket::class, $ticket_id, $input, $plugin_field_names);
    }

    /**
     * Simulate REST API lifecycle: clear session, re-init plugin (as during
     * GLPI boot with no session cookie), then restore the session (as the
     * API does via token auth after boot).
     */
    private function simulateApiBoot(): array
    {
        $saved_session = $_SESSION;
        $_SESSION = [];

        /** @var array $PLUGIN_HOOKS */
        global $PLUGIN_HOOKS;
        unset(
            $PLUGIN_HOOKS['pre_item_update']['fields'],
            $PLUGIN_HOOKS['pre_item_add']['fields'],
            $PLUGIN_HOOKS['item_add']['fields'],
            $PLUGIN_HOOKS['pre_item_purge']['fields'],
        );

        plugin_init_fields();

        // Restore session (simulates API::retrieveSession with token auth)
        $_SESSION = $saved_session;

        return $saved_session;
    }

    // -----------------------------------------------------------------------
    // Tests: hook registration guard (catches the API regression)
    // -----------------------------------------------------------------------

    /**
     * CRUD hooks must be registered even when no PHP session / login exists.
     *
     * This is the root cause of the API regression: plugin_init_fields() runs
     * during GLPI boot, before the REST API session is established (token auth).
     * If the hooks are only registered when Session::getLoginUserID() is truthy,
     * they are silently skipped for API calls.
     */
    public function testCrudHooksRegisteredWithoutSession(): void
    {
        $this->login();

        $this->createFieldContainer([
            'label'        => 'Hook Guard Container',
            'type'         => 'tab',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        // Simulate API boot: no session, no login
        $saved_session = $_SESSION;
        $_SESSION = [];

        /** @var array $PLUGIN_HOOKS */
        global $PLUGIN_HOOKS;
        unset(
            $PLUGIN_HOOKS['pre_item_update']['fields'],
            $PLUGIN_HOOKS['pre_item_add']['fields'],
            $PLUGIN_HOOKS['item_add']['fields'],
            $PLUGIN_HOOKS['pre_item_purge']['fields'],
        );

        try {
            plugin_init_fields();

            $this->assertArrayHasKey(
                Ticket::class,
                $PLUGIN_HOOKS['pre_item_update']['fields'] ?? [],
                'pre_item_update hook must be registered without active session',
            );
            $this->assertArrayHasKey(
                Ticket::class,
                $PLUGIN_HOOKS['pre_item_add']['fields'] ?? [],
                'pre_item_add hook must be registered without active session',
            );
            $this->assertArrayHasKey(
                Ticket::class,
                $PLUGIN_HOOKS['item_add']['fields'] ?? [],
                'item_add hook must be registered without active session',
            );
            $this->assertArrayHasKey(
                Ticket::class,
                $PLUGIN_HOOKS['pre_item_purge']['fields'] ?? [],
                'pre_item_purge hook must be registered without active session',
            );
        } finally {
            $_SESSION = $saved_session;
            plugin_init_fields();
        }
    }

    // -----------------------------------------------------------------------
    // Tests: API-like context (session-less init then session restore)
    // -----------------------------------------------------------------------

    /**
     * Simulate the full REST API lifecycle:
     * 1. Boot GLPI (init plugins) — no session exists yet
     * 2. Restore session (API token auth)
     * 3. Update a ticket with plugin fields
     * 4. Assert plugin fields are persisted
     *
     * This catches the exact regression reported by the client.
     */
    public function testUpdateTicketInApiLikeContext(): void
    {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'API Context Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $field = $this->createField([
            'label'                                     => 'API Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
        ]);
        $field_name = $field->fields['name'];

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket for API test',
            'content'     => 'Test',
            'entities_id' => 0,
        ]);

        $this->simulateApiBoot();

        $ticket_item = new Ticket();
        $result = $ticket_item->update([
            'id'        => $ticket->getID(),
            'name'      => 'API updated name',
            $field_name => 'api plugin value',
        ]);
        $this->assertTrue($result);

        $ticket->getFromDB($ticket->getID());
        $this->assertSame('API updated name', $ticket->fields['name']);

        $plugin_row = $this->getPluginFieldValues(Ticket::class, $ticket->getID(), $container->getID());
        $this->assertNotFalse($plugin_row, 'Plugin fields row must exist after API-like update.');
        $this->assertSame('api plugin value', $plugin_row[$field_name]);
    }

    /**
     * Same as above but for ticket creation (POST in the API).
     */
    public function testCreateTicketInApiLikeContext(): void
    {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'API Create Context Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $field = $this->createField([
            'label'                                     => 'API Create Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
        ]);
        $field_name = $field->fields['name'];

        $this->simulateApiBoot();

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket created via API',
            'content'     => 'Test creation',
            'entities_id' => 0,
            $field_name   => 'api create value',
        ], [$field_name]);

        $plugin_row = $this->getPluginFieldValues(Ticket::class, $ticket->getID(), $container->getID());
        $this->assertNotFalse($plugin_row, 'Plugin fields row must exist after API-like creation.');
        $this->assertSame('api create value', $plugin_row[$field_name]);
    }

    public function testCreateIsBlockedWhenMandatoryDomFieldIsMissing(): void
    {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Mandatory Create Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $field = $this->createField([
            'label'                                     => 'Mandatory Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'mandatory'                                 => 1,
        ]);
        $field_name = $field->fields['name'];

        $this->simulateApiBoot();

        // Creation with the mandatory field omitted must be rejected.
        $ticket = new Ticket();
        $ticket_id = $ticket->add([
            'name'        => 'Ticket without mandatory field',
            'content'     => 'Test creation',
            'entities_id' => 0,
        ]);
        $this->assertFalse($ticket_id, 'Creation must be blocked when a mandatory dom field is missing.');
        $this->hasSessionMessageThatContains(
            __('Some mandatory fields are empty', 'fields'),
            ERROR,
        );
        $this->hasSessionMessageThatContains(
            __('The form or source creating this item does not provide the mandatory fields above: map them to it, or make them optional.', 'fields'),
            ERROR,
        );

        // Creation with the mandatory field filled must succeed.
        $ticket = new Ticket();
        $ticket_id = $ticket->add([
            'name'        => 'Ticket with mandatory field',
            'content'     => 'Test creation',
            'entities_id' => 0,
            $field_name   => 'filled value',
        ]);
        $this->assertGreaterThan(0, $ticket_id);

        $plugin_row = $this->getPluginFieldValues(Ticket::class, $ticket_id, $container->getID());
        $this->assertNotFalse($plugin_row);
        $this->assertSame('filled value', $plugin_row[$field_name]);
    }

    public function testCreateWithFakedFormMarkerAndMissingMandatoryDomField(): void
    {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Mandatory Faked Form Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $this->createField([
            'label'                                     => 'Mandatory Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'mandatory'                                 => 1,
        ]);

        $this->simulateApiBoot();

        // a web request only submits strings: it cannot pass itself off as a GLPI form
        $ticket = new Ticket();
        $this->assertFalse($ticket->add([
            'name'                               => 'Ticket with faked form marker',
            'content'                            => 'Test creation',
            'entities_id'                        => 0,
            PluginFieldsContainer::FROM_FORM_KEY => '1',
        ]));
        $this->hasSessionMessageThatContains(__('Some mandatory fields are empty', 'fields'), ERROR);
        $this->hasSessionMessageThatContains(
            __('The form or source creating this item does not provide the mandatory fields above: map them to it, or make them optional.', 'fields'),
            ERROR,
        );
    }

    public function testCreateWithAssignedTechnicianAndMandatoryDomField(): void
    {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Mandatory Assign Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $field = $this->createField([
            'label'                                     => 'Mandatory Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'mandatory'                                 => 1,
        ]);
        $field_name = $field->fields['name'];

        $this->simulateApiBoot();

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket with mandatory field and technician',
            'content'     => 'Test creation',
            'entities_id' => 0,
            '_actors'     => [
                'assign' => [
                    ['itemtype' => User::class, 'items_id' => getItemByTypeName(User::class, 'tech', true)],
                ],
            ],
            $field_name   => 'filled value',
        ], [$field_name]);
        $this->hasNoSessionMessage(ERROR);
        $this->assertSame(Ticket::ASSIGNED, $ticket->fields['status']);

        $plugin_row = $this->getPluginFieldValues(Ticket::class, $ticket->getID(), $container->getID());
        $this->assertNotFalse($plugin_row);
        $this->assertSame('filled value', $plugin_row[$field_name]);
    }

    public function testCreateFromFormWithAssignedTechnicianAndMandatoryDomField(): void
    {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Mandatory Assign Form Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $field = $this->createField([
            'label'                                     => 'Mandatory Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'mandatory'                                 => 1,
        ]);
        $field_name = $field->fields['name'];

        $this->simulateApiBoot();

        // the ticket form submits the dom container id
        $_REQUEST['c_id'] = $container->getID();

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket from form with mandatory field and technician',
            'content'     => 'Test creation',
            'entities_id' => 0,
            '_actors'     => [
                'assign' => [
                    ['itemtype' => User::class, 'items_id' => getItemByTypeName(User::class, 'tech', true)],
                ],
            ],
            $field_name   => 'filled value',
        ], [$field_name]);
        $this->hasNoSessionMessage(ERROR);
        $this->assertSame(Ticket::ASSIGNED, $ticket->fields['status']);

        $plugin_row = $this->getPluginFieldValues(Ticket::class, $ticket->getID(), $container->getID());
        $this->assertNotFalse($plugin_row);
        $this->assertSame('filled value', $plugin_row[$field_name]);
    }

    public function testCreateWithAssignedTechnicianAndMandatoryTabField(): void
    {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Mandatory Assign Tab Container',
            'type'         => 'tab',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $this->createField([
            'label'                                     => 'Mandatory Tab Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'mandatory'                                 => 1,
        ]);

        $this->simulateApiBoot();

        // tab fields can't be filled before the item exists: the status update
        // triggered by the assigned technician must not be blocked by them
        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket with mandatory tab field and technician',
            'content'     => 'Test creation',
            'entities_id' => 0,
            '_actors'     => [
                'assign' => [
                    ['itemtype' => User::class, 'items_id' => getItemByTypeName(User::class, 'tech', true)],
                ],
            ],
        ]);
        $this->hasNoSessionMessage(ERROR);
        $this->assertSame(Ticket::ASSIGNED, $ticket->fields['status']);
        $this->assertFalse($this->getPluginFieldValues(Ticket::class, $ticket->getID(), $container->getID()));
    }

    public function testAssignTechnicianIsNotBlockedByFieldMandatoryForAssignedStatus(): void
    {
        $this->login();

        [$container, $field] = $this->createContainerWithFieldMandatoryForStatus('Mandatory When Assigned Container', Ticket::ASSIGNED);
        $field_name = $field->fields['name'];

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket without technician',
            'content'     => 'Test assignment',
            'entities_id' => 0,
        ]);
        $this->assertSame(Ticket::INCOMING, $ticket->fields['status']);

        // the ticket form submits the dom container, its empty field and the current status
        $_REQUEST['c_id'] = $container->getID();

        $this->updateItem(Ticket::class, $ticket->getID(), [
            'status'      => Ticket::INCOMING,
            '_actors'     => [
                'assign' => [
                    ['itemtype' => User::class, 'items_id' => getItemByTypeName(User::class, 'tech', true)],
                ],
            ],
            $field_name   => '',
        ], ['status', '_actors', $field_name]);
        $this->hasNoSessionMessage(ERROR);

        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertSame(Ticket::ASSIGNED, $ticket->fields['status']);
    }

    public function testManualStatusChangeIsStillBlockedByFieldMandatoryForThisStatus(): void
    {
        $this->login();

        [$container, $field] = $this->createContainerWithFieldMandatoryForStatus('Mandatory When Solved Container', Ticket::SOLVED);
        $field_name = $field->fields['name'];

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket to solve',
            'content'     => 'Test solve',
            'entities_id' => 0,
        ]);

        $_REQUEST['c_id'] = $container->getID();

        $this->assertFalse($ticket->update([
            'id'        => $ticket->getID(),
            'status'    => Ticket::SOLVED,
            $field_name => '',
        ]));
        $this->hasSessionMessages(ERROR, ['Some mandatory fields are empty : Mandatory For Status Field']);

        $this->assertTrue($ticket->getFromDB($ticket->getID()));
        $this->assertSame(Ticket::INCOMING, $ticket->fields['status']);
    }

    public function testCreateIsNotBlockedForInventoryCreatedItem(): void
    {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Mandatory Inventory Container',
            'type'         => 'dom',
            'itemtypes'    => [Computer::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $this->createField([
            'label'                                     => 'Mandatory Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'mandatory'                                 => 1,
        ]);

        $this->createItem(Computer::class, [
            'name'        => 'Computer created by the inventory agent',
            'entities_id' => 0,
            'is_dynamic'  => 1,
        ], ['is_dynamic']);
    }

    public function testCreateIsNotBlockedInApiContext(): void
    {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Mandatory Api Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $this->createField([
            'label'                                     => 'Mandatory Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'mandatory'                                 => 1,
        ]);

        $this->simulateApiBoot();

        $_SERVER['REQUEST_URI']     = '/apirest.php/Ticket';
        $this->assertTrue(isAPI());

        $this->createItem(Ticket::class, [
            'name'        => 'Ticket created via the REST API',
            'content'     => 'Test creation',
            'entities_id' => 0,
        ]);
    }

    public function testCreateIsNotBlockedWhenMandatoryTabOrDomtabFieldIsMissing(): void
    {
        $this->login();

        // TAB container with a mandatory field.
        $tab_container = $this->createFieldContainer([
            'label'        => 'Mandatory Tab Container',
            'type'         => 'tab',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $this->createField([
            'label'                                     => 'Mandatory Tab Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $tab_container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'mandatory'                                 => 1,
        ]);

        // DOMTAB container with a mandatory field, attached to a specific tab.
        $domtab_container = $this->createFieldContainer([
            'label'        => 'Mandatory Domtab Container',
            'type'         => 'domtab',
            'subtype'      => Notification::class . '$1',
            'itemtypes'    => [Entity::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $this->createField([
            'label'                                     => 'Mandatory Domtab Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $domtab_container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'mandatory'                                 => 1,
        ]);

        // Creation with no plugin field must not block the creation.
        $ticket = new Ticket();
        $ticket_id = $ticket->add([
            'name'        => 'Ticket with mandatory tab field missing',
            'content'     => 'Test creation',
            'entities_id' => 0,
        ]);
        $this->assertGreaterThan(0, $ticket_id, 'A mandatory tab field must not block creation.');

        // Creation forcing the "domtab" container resolution via explicit c_id:
        // it must not block the creation either.
        $ticket = new Ticket();
        $ticket_id = $ticket->add([
            'name'        => 'Ticket with mandatory domtab field missing',
            'content'     => 'Test creation',
            'entities_id' => 0,
            'c_id'        => $domtab_container->getID(),
        ]);
        $this->assertGreaterThan(0, $ticket_id, 'A mandatory domtab field must not block creation.');
    }

    /**
     * A mandatory TAB field left empty must block a later update, even when
     * that update never touches the Tab (e.g. a plain status change on the
     * main form). Regression test for GH issue #1268.
     */
    public function testUpdateIsBlockedWhenMandatoryTabFieldWasNeverFilled(): void
    {
        $this->login();

        // Problem is used here (not Ticket) since it has no pre-existing "dom"
        // container in this environment, which would otherwise take priority
        // over the "tab" container when no explicit c_id is given.
        $tab_container = $this->createFieldContainer([
            'label'        => 'Mandatory Tab Update Container',
            'type'         => 'tab',
            'itemtypes'    => [Problem::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $this->createField([
            'label'                                     => 'Mandatory Tab Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $tab_container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'mandatory'                                 => 1,
        ]);

        $problem = $this->createItem(Problem::class, [
            'name'        => 'Problem with mandatory tab field missing',
            'content'     => 'Test',
            'entities_id' => 0,
        ]);

        // Update the main form only, without ever opening the Tab.
        $updated = $problem->update([
            'id'   => $problem->getID(),
            'name' => 'Renamed while tab field still empty',
        ]);

        $this->assertFalse($updated, 'Update must be blocked while a mandatory tab field is empty.');
        $this->hasSessionMessageThatContains(
            __('Some mandatory fields are empty', 'fields'),
            ERROR,
        );

        $problem->getFromDB($problem->getID());
        $this->assertNotSame('Renamed while tab field still empty', $problem->fields['name']);
    }

    /**
     * Once a mandatory TAB field has been filled, later updates that don't
     * touch the Tab must not be wrongly blocked.
     */
    public function testUpdateIsNotBlockedWhenMandatoryTabFieldIsAlreadyFilled(): void
    {
        $this->login();

        $tab_container = $this->createFieldContainer([
            'label'        => 'Mandatory Tab Filled Container',
            'type'         => 'tab',
            'itemtypes'    => [Problem::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $field = $this->createField([
            'label'                                     => 'Mandatory Tab Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $tab_container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'mandatory'                                 => 1,
        ]);
        $field_name = $field->fields['name'];

        $problem = $this->createItem(Problem::class, [
            'name'        => 'Problem with mandatory tab field',
            'content'     => 'Test',
            'entities_id' => 0,
        ]);

        // Fill the mandatory tab field through its own container update.
        $this->updateItem(Problem::class, $problem->getID(), [
            'id'        => $problem->getID(),
            'c_id'      => $tab_container->getID(),
            $field_name => 'filled value',
        ], [$field_name, 'c_id']);

        // A later update that doesn't touch the tab must succeed.
        $updated = $problem->update([
            'id'   => $problem->getID(),
            'name' => 'Renamed after tab field was filled',
        ]);
        $this->assertTrue($updated, 'Update must not be blocked once the mandatory tab field is filled.');

        $problem->getFromDB($problem->getID());
        $this->assertSame('Renamed after tab field was filled', $problem->fields['name']);
    }

    /**
     * A leftover column named after a dropdown field (ex: field recreated with another type)
     * must not hide the stored dropdown value when an update is checked against stored values.
     */
    public function testUpdateIsNotBlockedByLeftoverColumnNamedAfterMandatoryDropdownField(): void
    {
        /** @var DBmysql $DB */
        global $DB;

        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Dropdown Leftover Column Container',
            'type'         => 'dom',
            'itemtypes'    => [Change::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $field = $this->createField([
            'label'                                     => 'Environment',
            'type'                                      => 'dropdown',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'mandatory'                                 => 1,
        ]);
        $field_name   = $field->fields['name'];
        $dropdown_key = sprintf('plugin_fields_%sdropdowns_id', $field_name);
        $value        = $this->createItem(PluginFieldsDropdown::getClassname($field_name), ['name' => 'Production']);

        $change = $this->createItem(Change::class, [
            'name'        => 'Change with a mandatory dropdown field',
            'content'     => 'Test',
            'entities_id' => 0,
            'c_id'        => $container->getID(),
            $dropdown_key => $value->getID(),
        ], ['c_id', $dropdown_key]);

        $table = getTableForItemType(PluginFieldsContainer::getClassname(Change::class, $container->fields['name']));
        $DB->doQuery(sprintf('ALTER TABLE %s ADD %s INT NOT NULL DEFAULT 0', $DB->quoteName($table), $DB->quoteName($field_name)));

        // Update without submitted plugin values (ex: closing on solution approval)
        $updated = $change->update([
            'id'   => $change->getID(),
            'name' => 'Renamed with the leftover column',
        ]);

        $this->assertTrue($updated);
        $this->assertEmpty($_SESSION['MESSAGE_AFTER_REDIRECT'][ERROR] ?? []);
        $change->getFromDB($change->getID());
        $this->assertSame('Renamed with the leftover column', $change->fields['name']);
    }

    /**
     * Update a ticket with explicit c_id through an API-like context.
     */
    public function testUpdateTicketWithExplicitCidInApiLikeContext(): void
    {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'API Explicit CID Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $field = $this->createField([
            'label'                                     => 'API CID Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
        ]);
        $field_name = $field->fields['name'];

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket for API c_id test',
            'content'     => 'Test',
            'entities_id' => 0,
        ]);

        $this->simulateApiBoot();

        $ticket_item = new Ticket();
        $result = $ticket_item->update([
            'id'        => $ticket->getID(),
            'c_id'      => $container->getID(),
            $field_name => 'explicit cid api value',
        ]);
        $this->assertTrue($result);

        $plugin_row = $this->getPluginFieldValues(Ticket::class, $ticket->getID(), $container->getID());
        $this->assertNotFalse($plugin_row, 'Plugin fields row must exist after API-like update with c_id.');
        $this->assertSame('explicit cid api value', $plugin_row[$field_name]);
    }

    // -----------------------------------------------------------------------
    // Tests: single container, auto-detection (no c_id in payload)
    // -----------------------------------------------------------------------

    /**
     * Main bug scenario: when a ticket is updated with both native and plugin fields,
     * BOTH should be persisted.
     * The container is found automatically (no c_id in payload).
     *
     * This is the scenario reported by the client via the legacy REST API:
     * PUT /apirest.php/Ticket/1  {"input": {"name": "new name", "mycustomfield": "value"}}
     * Only native fields were updated, plugin fields were silently ignored.
     */
    public function testUpdateTicketNativeAndPluginFieldsWithAutoDetect(): void
    {
        $this->login();

        // Arrange: one DOM container with one text field for Ticket
        $container = $this->createFieldContainer([
            'label'        => 'Main Bug Test Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $field = $this->createField([
            'label'                                     => 'My Text Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
        ]);
        $field_name = $field->fields['name'];

        // Arrange: create a ticket without plugin fields first
        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Initial name',
            'content'     => 'Initial content',
            'entities_id' => 0,
        ]);

        // Act: update with BOTH native and plugin fields (no c_id) — simulating REST API call
        $this->updateTicket($ticket->getID(), [
            'id'        => $ticket->getID(),
            'name'      => 'Updated name',
            $field_name => 'my plugin value',
        ], [$field_name]);

        // Assert: native field updated
        $ticket->getFromDB($ticket->getID());
        $this->assertSame('Updated name', $ticket->fields['name']);

        // Assert: plugin field also updated (main bug scenario)
        $plugin_row = $this->getPluginFieldValues(Ticket::class, $ticket->getID(), $container->getID());
        $this->assertNotFalse($plugin_row, 'Plugin fields row should exist after update.');
        $this->assertSame('my plugin value', $plugin_row[$field_name]);
    }

    /**
     * Plugin fields should also be saved when the ticket is CREATED
     * with plugin fields in the input.
     */
    public function testCreateTicketWithPluginFields(): void
    {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Create Test Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $field = $this->createField([
            'label'                                     => 'Creation Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
        ]);
        $field_name = $field->fields['name'];

        // Act: create ticket with plugin field inline
        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket with plugin fields',
            'content'     => 'Test',
            'entities_id' => 0,
            $field_name   => 'created value',
        ], [$field_name]);

        // Assert: plugin field was saved at creation
        $plugin_row = $this->getPluginFieldValues(Ticket::class, $ticket->getID(), $container->getID());
        $this->assertNotFalse($plugin_row, 'Plugin fields row should exist after creation.');
        $this->assertSame('created value', $plugin_row[$field_name]);
    }

    /**
     * Plugin fields should be updated when an explicit c_id is provided in the
     * update payload — the documented way to target a specific container.
     *
     * REST API equivalent:
     * PUT /apirest.php/Ticket/1  {"input": {"c_id": 5, "mycustomfield": "value"}}
     */
    public function testUpdateTicketWithExplicitContainerId(): void
    {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Explicit CID Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $field = $this->createField([
            'label'                                     => 'Explicit Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
        ]);
        $field_name = $field->fields['name'];

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket for explicit c_id',
            'content'     => 'Test',
            'entities_id' => 0,
        ]);

        // Act: update with explicit c_id in payload alongside plugin field
        $this->updateTicket($ticket->getID(), [
            'id'        => $ticket->getID(),
            'name'      => 'Updated with c_id',
            'c_id'      => $container->getID(),
            $field_name => 'explicit value',
        ], [$field_name, 'c_id']);

        // Assert: plugin field updated
        $plugin_row = $this->getPluginFieldValues(Ticket::class, $ticket->getID(), $container->getID());
        $this->assertNotFalse($plugin_row, 'Plugin fields row should exist after update with explicit c_id.');
        $this->assertSame('explicit value', $plugin_row[$field_name]);
    }

    /**
     * Updating only native ticket fields (without any plugin field)
     * must still work and must not crash the plugin hook.
     * Regression guard: the plugin hook must not break native-only updates.
     */
    public function testUpdateTicketNativeFieldsOnlyRegressionGuard(): void
    {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Regression Guard Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $this->createField([
            'label'                                     => 'Unused Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
        ]);

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket only native',
            'content'     => 'Test',
            'entities_id' => 0,
        ]);

        // Act: update only native fields — plugin hook must not break this
        $this->updateTicket($ticket->getID(), [
            'id'   => $ticket->getID(),
            'name' => 'New native name',
        ]);

        // Assert: native field updated
        $ticket->getFromDB($ticket->getID());
        $this->assertSame('New native name', $ticket->fields['name']);
    }

    // -----------------------------------------------------------------------
    // Tests: DOM container + TAB container for the same itemtype
    // -----------------------------------------------------------------------

    /**
     * A ticket can have one DOM container and one TAB container.
     * Each container's fields are updateable via its explicit c_id.
     */
    public function testUpdateTicketDomAndTabContainersWithExplicitCid(): void
    {
        $this->login();

        // DOM container
        $dom_container = $this->createFieldContainer([
            'label'        => 'DOM Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $dom_field = $this->createField([
            'label'                                     => 'DOM Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $dom_container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
        ]);
        $dom_field_name = $dom_field->fields['name'];

        // TAB container (multiple TAB containers per itemtype ARE allowed)
        $tab_container = $this->createFieldContainer([
            'label'        => 'TAB Container',
            'type'         => 'tab',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $tab_field = $this->createField([
            'label'                                     => 'TAB Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $tab_container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
        ]);
        $tab_field_name = $tab_field->fields['name'];

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'DOM + TAB ticket',
            'content'     => 'Test',
            'entities_id' => 0,
        ]);

        // Act: update DOM container fields with explicit c_id
        $this->updateTicket($ticket->getID(), [
            'id'            => $ticket->getID(),
            'c_id'          => $dom_container->getID(),
            $dom_field_name => 'dom value',
        ], [$dom_field_name, 'c_id']);

        // Act: update TAB container fields with explicit c_id
        $this->updateTicket($ticket->getID(), [
            'id'            => $ticket->getID(),
            'c_id'          => $tab_container->getID(),
            $tab_field_name => 'tab value',
        ], [$tab_field_name, 'c_id']);

        // Assert: DOM container field updated
        $dom_row = $this->getPluginFieldValues(Ticket::class, $ticket->getID(), $dom_container->getID());
        $this->assertNotFalse($dom_row, 'DOM container plugin fields row should exist.');
        $this->assertSame('dom value', $dom_row[$dom_field_name]);

        // Assert: TAB container field updated
        $tab_row = $this->getPluginFieldValues(Ticket::class, $ticket->getID(), $tab_container->getID());
        $this->assertNotFalse($tab_row, 'TAB container plugin fields row should exist.');
        $this->assertSame('tab value', $tab_row[$tab_field_name]);
    }

    /**
     * The plugin must prevent creating two DOM containers for the same itemtype.
     * This is an intentional design constraint.
     */
    public function testOnlyOneDomContainerAllowedPerItemtype(): void
    {
        $this->login();

        // Create first DOM container for Ticket
        $this->createFieldContainer([
            'label'        => 'First DOM Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        // Attempt to create a second DOM container for the same itemtype.
        // itemtypes must be passed as an array (prepareInputForAdd converts it internally).
        $container2 = new PluginFieldsContainer();
        $result = $container2->add([
            'label'        => 'Second DOM Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $this->assertFalse((bool) $result, 'Creating a second DOM container for the same itemtype must be rejected.');

        // message should be checked manually
        $this->hasSessionMessages(ERROR, ["You cannot add several blocks with type 'Insertion in the form' on same object"]);
    }

    // -----------------------------------------------------------------------
    // Tests: successive updates
    // -----------------------------------------------------------------------

    /**
     * Successive updates should overwrite previous plugin field values.
     * A native-only update must NOT erase previously set plugin field values.
     */
    public function testSuccessiveUpdatesOverwritePluginFieldValues(): void
    {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Successive Updates Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);

        $field = $this->createField([
            'label'                                     => 'Successive Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
        ]);
        $field_name = $field->fields['name'];

        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Ticket for successive updates',
            'content'     => 'Test',
            'entities_id' => 0,
        ]);

        // First update: set plugin field
        $this->updateTicket($ticket->getID(), [
            'id'        => $ticket->getID(),
            $field_name => 'first value',
        ], [$field_name]);

        $row = $this->getPluginFieldValues(Ticket::class, $ticket->getID(), $container->getID());
        $this->assertNotFalse($row, 'Plugin field row should exist after first update.');
        $this->assertSame('first value', $row[$field_name]);

        // Second update: overwrite plugin field value
        $this->updateTicket($ticket->getID(), [
            'id'        => $ticket->getID(),
            $field_name => 'second value',
        ], [$field_name]);

        $row = $this->getPluginFieldValues(Ticket::class, $ticket->getID(), $container->getID());
        $this->assertSame('second value', $row[$field_name]);

        // Third update: native field only — plugin value must remain unchanged
        $this->updateTicket($ticket->getID(), [
            'id'   => $ticket->getID(),
            'name' => 'Native-only update',
        ]);

        $row = $this->getPluginFieldValues(Ticket::class, $ticket->getID(), $container->getID());
        $this->assertSame(
            'second value',
            $row[$field_name],
            'Plugin value must not be erased by a native-only update.',
        );
    }

    /**
     * A mandatory DOM field must not block creation/update when its container is
     * hidden by a display condition.
     */
    public function testNotBlockedWhenMandatoryDomContainerIsHidden(): void
    {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Hidden Mandatory Dom Container',
            'type'         => 'dom',
            'itemtypes'    => [Ticket::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $this->createField([
            'label'                                     => 'Mandatory Field',
            'type'                                      => 'text',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'mandatory'                                 => 1,
        ]);

        // Hide the container for incidents.
        $this->createItem(PluginFieldsContainerDisplayCondition::class, [
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'itemtype'                                  => Ticket::class,
            'search_option'                             => 14, // type
            'condition'                                 => PluginFieldsContainerDisplayCondition::SHOW_CONDITION_EQ,
            'value'                                     => Ticket::INCIDENT_TYPE,
        ]);

        // The container is visible for requests
        $ticket = new Ticket();
        $ticket_id = $ticket->add([
            'name'        => 'Request with visible mandatory field',
            'content'     => 'Test',
            'entities_id' => 0,
            'type'        => Ticket::DEMAND_TYPE,
        ]);
        $this->assertFalse($ticket_id, 'A mandatory field in a visible container must block creation.');
        $this->hasSessionMessageThatContains(
            __('Some mandatory fields are empty', 'fields'),
            ERROR,
        );
        $this->hasSessionMessageThatContains(
            __('The form or source creating this item does not provide the mandatory fields above: map them to it, or make them optional.', 'fields'),
            ERROR,
        );

        $ticket = new Ticket();
        $ticket = $this->createItem(Ticket::class, [
            'name'        => 'Incident with hidden mandatory field',
            'content'     => 'Test',
            'entities_id' => 0,
            'type'        => Ticket::INCIDENT_TYPE,
        ]);

        $is_updated = $ticket->update([
            'id'   => $ticket->getID(),
            'type' => Ticket::DEMAND_TYPE,
        ]);
        $this->assertFalse($is_updated);
        $this->hasSessionMessageThatContains(
            __('Some mandatory fields are empty', 'fields'),
            ERROR,
        );
    }

    public function testCloneThroughMassiveActionIsNotBlockedByMandatoryGlpiItemField(): void
    {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Mandatory GLPI item Clone Container',
            'type'         => 'dom',
            'itemtypes'    => [Computer::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $field = $this->createField([
            'label'                                     => 'Mandatory GLPI item',
            'type'                                      => 'glpi_item',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'mandatory'                                 => 1,
            'allowed_values'                            => [Supplier::class],
        ]);
        $itemtype_key = 'itemtype_' . $field->fields['name'];
        $items_id_key = 'items_id_' . $field->fields['name'];

        $supplier = $this->createItem(Supplier::class, [
            'name'        => 'Supplier for clone',
            'entities_id' => 0,
        ]);
        $computer = $this->createItem(Computer::class, [
            'name'        => 'Computer with mandatory GLPI item',
            'entities_id' => 0,
            $itemtype_key => Supplier::class,
            $items_id_key => $supplier->getID(),
        ], [$itemtype_key, $items_id_key]);

        // The "Clone" massive action, also used from the item form, does not submit the plugin fields
        $_REQUEST['massiveaction'] = 1;
        try {
            $clone_id = $computer->clone();
        } finally {
            unset($_REQUEST['massiveaction']);
        }

        $this->assertGreaterThan(0, $clone_id, 'Clone must not be blocked by a mandatory GLPI item field.');
    }

    public function testCloneThroughMassiveActionIsNotBlockedByMandatoryDropdownWithEmptyDefault(): void
    {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Mandatory dropdown Clone Container',
            'type'         => 'dom',
            'itemtypes'    => [Computer::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $field = $this->createField([
            'label'                                     => 'Mandatory dropdown',
            'type'                                      => 'dropdown',
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'mandatory'                                 => 1,
            'default_value'                             => '0',
        ]);
        $dropdown_key = 'plugin_fields_' . $field->fields['name'] . 'dropdowns_id';
        $option       = $this->createItem(PluginFieldsDropdown::getClassname($field->fields['name']), ['name' => 'Option']);

        $computer = $this->createItem(Computer::class, [
            'name'        => 'Computer with mandatory dropdown',
            'entities_id' => 0,
            $dropdown_key => $option->getID(),
        ], [$dropdown_key]);

        // The "Clone" massive action, also used from the item form, does not submit the plugin fields
        $_REQUEST['massiveaction'] = 1;
        try {
            $clone_id = $computer->clone();
        } finally {
            unset($_REQUEST['massiveaction']);
        }

        $this->assertGreaterThan(0, $clone_id, 'Clone must not be blocked by a mandatory dropdown field with an empty default value.');
    }

    public function testCloneThroughMassiveActionIsNotBlockedByMandatoryItemtypeDropdownWithEmptyDefault(): void
    {
        $this->login();

        $container = $this->createFieldContainer([
            'label'        => 'Itemtype dropdown Clone',
            'type'         => 'dom',
            'itemtypes'    => [Computer::class],
            'is_active'    => 1,
            'entities_id'  => 0,
            'is_recursive' => 1,
        ]);
        $field = $this->createField([
            'label'                                     => 'Mandatory itemtype dropdown',
            'type'                                      => 'dropdown-' . Location::class,
            PluginFieldsContainer::getForeignKeyField() => $container->getID(),
            'ranking'                                   => 1,
            'is_active'                                 => 1,
            'is_readonly'                               => 0,
            'mandatory'                                 => 1,
            'default_value'                             => '0',
        ]);
        $location = $this->createItem(Location::class, ['name' => 'Location for clone ' . random_int(1, PHP_INT_MAX), 'entities_id' => 0]);

        $computer = $this->createItem(Computer::class, [
            'name'                  => 'Computer with mandatory itemtype dropdown',
            'entities_id'           => 0,
            $field->fields['name']  => $location->getID(),
        ], [$field->fields['name']]);

        // The "Clone" massive action, also used from the item form, does not submit the plugin fields
        $_REQUEST['massiveaction'] = 1;
        try {
            $clone_id = $computer->clone();
        } finally {
            unset($_REQUEST['massiveaction']);
        }

        $this->assertGreaterThan(0, $clone_id, 'Clone must not be blocked by a mandatory itemtype dropdown field with an empty default value.');
    }
}
