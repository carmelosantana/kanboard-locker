<?php
namespace Kanboard\Plugin\Locker\Test;

require_once __DIR__.'/McpTestCase.php';

use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Http\Request;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Locker\Controller\LockerController;

final class McpToolsTest extends McpTestCase
{
    private const TABLES = ['locker_items', 'locker_events', 'tasks'];
    private const MIXER = ['name' => 'Mixer', 'room' => 'Kitchen', 'price' => '100.00', 'warranty' => '2028-05-19'];
    private int $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->project = (int) $this->container['projectModel']->create(['name' => 'Home']);
        $this->signInAs('manager', $this->project, Role::PROJECT_MANAGER);
    }

    private function ask(string $handler, array $args = []): array
    {
        return $this->call($handler, $args + ['project_id' => $this->project]);
    }

    private function add(array $values = []): array
    {
        return $this->ask('addItem', $values + self::MIXER)['item'];
    }

    /** A write on an item with the revision it has now. */
    private function write(string $handler, int $id, array $args = []): array
    {
        return $this->ask($handler, $args + ['item_id' => $id, 'revision' => $this->item($id)['revision']])['item'];
    }

    private function item(int $id): array
    {
        return $this->ask('getItem', ['item_id' => $id])['item'];
    }

    /** Catches: a create that needs the optional fields, or one that adds twice for a repeated request_key. */
    public function testAddReturnsTheItemOnce(): void
    {
        $plain = $this->ask('addItem', ['name' => ' Lamp ', 'room' => 'Hall'])['item'];
        self::assertSame(['id' => $plain['id'], 'name' => 'Lamp', 'room' => 'Hall', 'price' => '', 'warranty' => '',
            'archived' => false, 'revision' => 1, 'repairs' => []], $plain);
        $first = $this->add(['request_key' => 'mixer']);
        self::assertSame($first, $this->add(['request_key' => 'mixer']));
        self::assertNotSame($first['id'], $this->add(['request_key' => 'mixer 2'])['id']);
        self::assertNotSame($this->add()['id'], $this->add(['request_key' => ''])['id']);

        // The key is the caller's own: another member's same word is another item.
        $this->signInAs('member', $this->project, Role::PROJECT_MEMBER);
        self::assertNotSame($first['id'], $this->add(['request_key' => 'mixer'])['id']);
    }

    /** Catches: filters that match too much, and archived items in the active list. */
    public function testListFilters(): void
    {
        $mixer = $this->add()['id'];
        $this->add(['name' => 'Kitchen scale', 'room' => 'Pantry']);
        $this->add(['name' => 'Bike', 'room' => 'Garage']);
        $this->write('archiveItem', $this->add(['name' => 'Old mixer'])['id']);
        $names = fn (array $args) => array_column($this->ask('listItems', $args)['items'], 'name');
        self::assertSame(['Bike', 'Kitchen scale', 'Mixer'], $names([]));
        self::assertSame(['Kitchen scale', 'Mixer'], $names(['query' => 'KITCHEN']));
        self::assertSame(['Mixer'], $names(['room' => 'Kitchen']));
        self::assertSame(['Old mixer'], $names(['archived' => true]));
        self::assertSame($this->item($mixer), $this->ask('listItems', ['query' => 'mixer'])['items'][0]);
    }

    /** Catches: an update that clears what was left out, or a lost field message. */
    public function testUpdateMergesAndExplains(): void
    {
        $id = $this->add()['id'];
        self::assertSame(array_replace($this->item($id), ['room' => 'Garage', 'revision' => 2]),
            $this->write('updateItem', $id, ['room' => 'Garage']));
        self::assertSame(['100.00', '2028-05-19'], [$this->item($id)['price'], $this->item($id)['warranty']]);
        self::assertSame('', $this->write('updateItem', $id, ['warranty' => ''])['warranty']);
        self::assertSame(3, $this->write('updateItem', $id, ['room' => 'Garage'])['revision'], 'nothing changed');

        $before = $this->rows(...self::TABLES);
        foreach (['name' => ' ', 'room' => '', 'price' => '-1', 'warranty' => '2026-02-31'] as $field => $bad) {
            self::assertInvalid(fn () => $this->write('updateItem', $id, [$field => $bad]), "$field: Enter");
            self::assertInvalid(fn () => $this->add([$field => $bad]), "$field: Enter");
        }
        self::assertInvalid(fn () => $this->add(['name' => '', 'price' => 'x']), 'characters.; price: Enter');
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: a write that takes any revision. */
    public function testStaleRevisionsAreRefused(): void
    {
        $id = $this->add()['id'];
        $this->write('updateItem', $id, ['room' => 'Garage']);
        $before = $this->rows(...self::TABLES);
        foreach (['updateItem', 'startRepair', 'archiveItem'] as $handler) {
            foreach ([1, 3] as $revision) {
                self::assertInvalid(fn () => $this->ask($handler, ['item_id' => $id, 'revision' => $revision, 'room' => 'Loft']), 'changed since');
            }
        }
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: a second task for one repair, whether the first is open or was interrupted. */
    public function testOnlyOneRepairAtATime(): void
    {
        $id = $this->add()['id'];
        $repair = $this->write('startRepair', $id)['repairs'][0];
        self::assertSame('Open', $repair['status']);
        self::assertSame('Repair Mixer', $this->container['taskFinderModel']->getById($repair['task_id'])['title']);
        self::assertInvalid(fn () => $this->write('startRepair', $id), 'already open');
        $this->container['taskStatusModel']->close($repair['task_id']);
        self::assertSame([['Open'], ['Closed']], array_map(fn ($row) => [$row['status']], $this->write('startRepair', $id)['repairs']));

        $other = $this->add()['id'];
        $this->container['db']->table('locker_events')->eq('item_id', $other)->update(['kind' => 'starting']);
        self::assertInvalid(fn () => $this->write('startRepair', $other), 'Check the board');
        self::assertSame(2, $this->container['db']->table('tasks')->count());
        $this->write('archiveItem', $other);
        foreach (['startRepair', 'updateItem', 'archiveItem'] as $handler) {
            self::assertInvalid(fn () => $this->write($handler, $other, ['room' => 'Loft']), 'Restore the item first');
        }
        self::assertFalse($this->write('restoreItem', $other)['archived']);
        self::assertInvalid(fn () => $this->write('restoreItem', $other), 'not archived');
    }

    /** Catches: an interrupted creation reported as success. */
    public function testInterruptedRepairSaysToCheckTheBoard(): void
    {
        $id = $this->add()['id'];
        $this->container['hook']->on('model:task:creation:aftersave', fn () => $this->container['db']->cancelTransaction());
        self::assertInvalid(fn () => $this->write('startRepair', $id), 'project board before');
    }

    /** Catches: history without its files and repairs, or with a path or internal ids. */
    public function testHistoryNamesFilesWithoutPaths(): void
    {
        $this->container['objectStorage']->method('put');
        $id = $this->add()['id'];
        self::assertTrue($this->container['lockerInventory']->change($this->project, $id, 1, 'receipt', [], 'sale.pdf', '%PDF-1.4'));
        $this->write('startRepair', $id);
        $this->signIn('manager', 'Asia/Tokyo');
        $get = $this->ask('getItem', ['item_id' => $id]);
        self::assertSame(['repair', 'receipt', 'add'], array_column($get['items'], 'kind'));
        self::assertSame(['happened', 'kind', 'summary', 'repair', 'file'], array_keys($get['items'][0]));
        self::assertSame($get['item']['repairs'][0], $get['items'][0]['repair']);
        self::assertSame(['id', 'name'], array_keys($get['items'][1]['file']));
        self::assertSame('sale.pdf', $get['items'][1]['file']['name']);
        self::assertStringEndsWith('+09:00', $get['items'][2]['happened']);
    }

    /** Catches: a dropped or weakened project check on any action, for every role below the required one. */
    public function testRolesOnEveryAction(): void
    {
        $id = $this->add()['id'];
        $old = $this->add()['id'];
        $this->write('archiveItem', $old);
        $this->container['projectRoleModel']->create($this->project, 'helper');
        $on = fn (string $handler, int $item) => $this->ask($handler, self::MIXER + ['item_id' => $item, 'revision' => $item === $old ? 2 : 1]);
        $read = ['listItems', 'getItem'];
        $member = ['addItem', 'updateItem', 'startRepair'];
        $manager = ['archiveItem' => $id, 'restoreItem' => $old];
        $before = $this->rows(...self::TABLES);

        foreach (['viewer' => Role::PROJECT_VIEWER, 'helper' => 'helper', 'member' => Role::PROJECT_MEMBER] as $name => $role) {
            $this->signInAs($name, $this->project, $role);
            foreach ($read as $handler) {
                self::assertNotEmpty($on($handler, $id), "$name $handler");
            }
            foreach ($manager as $handler => $item) {
                self::assertDenied(fn () => $on($handler, $item), "$name $handler");
            }
            foreach ($name === 'member' ? [] : $member as $handler) {
                self::assertDenied(fn () => $on($handler, $id), "$name $handler");
            }
        }
        $refuseAll = function (string $why) use ($on, $id, $read, $member, $manager): void {
            foreach ([...$read, ...$member, ...array_keys($manager)] as $handler) {
                self::assertDenied(fn () => $on($handler, $id), "$why $handler");
            }
        };
        foreach (['stranger', 'admin'] as $name) {
            $this->signIn($name);
            $refuseAll($name);
        }
        $this->signIn('manager');
        $home = $this->project;
        $this->project = 99999;
        $refuseAll('missing project');
        $this->project = $home;
        $this->container['projectModel']->disable($home);
        $refuseAll('disabled project');
        self::assertSame($before, $this->rows(...self::TABLES));

        $this->container['projectModel']->enable($home);
        $this->signIn('member');
        foreach ($member as $handler) {
            self::assertNotEmpty($on($handler, $handler === 'startRepair' ? $this->add()['id'] : $id)['item'], "member $handler");
        }
    }

    /** Catches: an item reached through another project the caller also manages. */
    public function testItemsOfAnotherProjectAreDenied(): void
    {
        $id = $this->add()['id'];
        $this->project = (int) $this->container['projectModel']->create(['name' => 'Cabin']);
        $this->container['projectUserRoleModel']->addUser($this->project, $this->users['manager'], Role::PROJECT_MANAGER);
        $this->container['memoryCache']->flush();
        $before = $this->rows(...self::TABLES);
        foreach ([$id, 99999] as $foreign) {
            foreach (['getItem', 'updateItem', 'startRepair', 'archiveItem', 'restoreItem'] as $handler) {
                self::assertDenied(fn () => $this->ask($handler, ['item_id' => $foreign, 'revision' => 1] + self::MIXER), $handler);
            }
        }
        self::assertSame($before, $this->rows(...self::TABLES));
    }

    /** Catches: a repair task from someone the board would not let create one, on the tool or the page. */
    public function testRepairNeedsTheRightToCreateTasks(): void
    {
        $this->signInAs('member', $this->project, Role::PROJECT_MEMBER);
        $id = $this->add()['id'];
        $this->container['projectAccessMap']->add('TaskCreationController', '*', Role::PROJECT_MANAGER);
        self::assertDenied(fn () => $this->write('startRepair', $id));
        self::assertSame('Garage', $this->write('updateItem', $id, ['room' => 'Garage'])['room']);

        $this->container['request'] = new Request($this->container, ['REQUEST_METHOD' => 'POST'],
            ['project_id' => $this->project], ['kind' => 'repair', 'item_id' => $id, 'revision' => 2], [], []);
        try {
            (new LockerController($this->container))->update();
            self::fail('The page started a repair');
        } catch (AccessForbiddenException) {
            self::assertSame(0, $this->container['db']->table('tasks')->count());
        }
    }

    public function testListsArePagedAndWriteNothing(): void
    {
        $id = $this->add(['name' => 'Item 1'])['id'];
        foreach (range(2, 51) as $n) {
            $this->add(['name' => "Item $n"]);
            $this->write('updateItem', $id, ['price' => "$n"]);
        }
        $before = $this->rows(...self::TABLES);
        self::assertPagesOf51(fn (array $args) => $this->ask('listItems', $args));
        self::assertPagesOf51(fn (array $args) => $this->ask('getItem', $args + ['item_id' => $id]));
        self::assertSame($before, $this->rows(...self::TABLES));
    }
}
