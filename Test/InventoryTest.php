<?php
namespace Kanboard\Plugin\Locker\Test;

use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Server;
use Kanboard\Core\Security\Role;
use Kanboard\Plugin\Locker\Api\Procedure;
use Kanboard\Plugin\Locker\Model\Inventory;
use Kanboard\Plugin\Locker\Plugin;
use KanboardTests\units\Base;

class InventoryTest extends Base
{
    private int $project;
    private Inventory $model;

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__."/../Schema/".ucfirst(DB_DRIVER).".php";
        \Kanboard\Plugin\Locker\Schema\version_1($this->container["db"]->getConnection());
        $this->container['api'] = new class extends Server {
            public bool $global = false;
            public function getUsername(): string { return $this->global ? 'jsonrpc' : 'listener'; }
        };
        (new Plugin($this->container))->initialize();
        $this->model = $this->container['lockerInventory'];
        $this->project = $this->container['projectModel']->create(['name' => 'Home']);
        $this->login('editor', Role::PROJECT_MANAGER);
    }

    private function login(string $name, string $role = ''): void
    {
        $users = $this->container['userModel'];
        $id = $users->create(['username' => $name, 'role' => Role::APP_USER]);
        if ($role !== '') {
            $this->container['projectUserRoleModel']->addUser($this->project, $id, $role);
        }
        $this->container['userSession']->initialize($users->getById($id));
    }

    private const ITEM = ['name'=>'Mixer','room'=>'Kitchen','price'=>'100.00','warranty'=>'2028-05-19'];

    public function testRoomMovePreservesEvidenceAndRepair(): void
    {
        $m = $this->model;
        $p = $this->project;
        $rpc = new Procedure($this->container);
        $key = bin2hex(random_bytes(16));
        $id = $m->add($p, self::ITEM, $key);
        self::assertGreaterThan(0, $id);
        self::assertSame($id, $m->add($p, self::ITEM, $key));
        self::assertTrue($m->change($p, $id, 1, 'receipt', [], 'sale.pdf', '%PDF-1.4'));
        self::assertTrue($m->change($p, $id, 2, 'repair'));
        self::assertFalse($m->change($p, $id, 2, 'repair'));
        self::assertFalse($m->change($p, $id, 3, 'repair'));
        self::assertTrue($m->change($p, $id, 3, 'edit', ['room'=>'Garage'] + self::ITEM));
        self::assertSame([], $rpc->getHouseholdItems($p, 'Kitchen'));
        $rows = $rpc->getHouseholdItems($p, 'Garage');
        self::assertCount(1, $rows);
        self::assertSame(['id','name','room','price','warranty','repairs'], array_keys($rows[0]));
        $task = $rows[0]['repairs'][0];
        self::assertSame('Open', $task['status']);
        self::assertSame('sale.pdf', $m->history($p,$id)[2]['file']['name']);
        $this->container['taskStatusModel']->close($task['id']);
        self::assertSame('Closed', $m->history($p,$id)[1]['repair']['status']);
        self::assertTrue($m->change($p,$id,4,'repair'));
        $this->container['db']->table('tasks')->eq('id',$task['id'])->remove();
        self::assertSame(['status'=>'Unavailable'], $m->history($p,$id)[2]['repair']);
        self::assertTrue($m->change($p,$id,5,'archive'));
        self::assertSame([], $m->all($p));
    }

    public function testScopeAndRoles(): void
    {
        $p = $this->project;
        $rpc = new Procedure($this->container);
        $this->login('member', Role::PROJECT_MEMBER);
        $id = $this->model->add($p, self::ITEM, bin2hex(random_bytes(16)));
        self::assertGreaterThan(0,$id);
        self::assertFalse($this->model->change($p,$id,1,'archive'));
        $this->login('reader', Role::PROJECT_VIEWER);
        self::assertCount(1,$rpc->getHouseholdItems($p));
        self::assertFalse($this->model->change($p,$id,1,'repair'));
        $this->login('other');
        self::assertSame([], $this->model->history($p,$id));
        $this->expectException(AccessDeniedException::class);
        $rpc->getHouseholdItems($p);
    }

    public function testValidationAndGlobalToken(): void
    {
        $rpc = new Procedure($this->container);
        foreach (['name'=>' ', 'room'=>'', 'price'=>'-1', 'warranty'=>'2027-02-30'] as $key=>$value) {
            self::assertSame(0,$this->model->add($this->project, [$key=>$value]+self::ITEM, bin2hex(random_bytes(16))));
        }
        foreach ([0, true, 1.1, [], '1x', 999999] as $bad) {
            try {
                $rpc->getHouseholdItems($bad);
                self::fail('Expected denial');
            } catch (AccessDeniedException) {
                self::assertTrue(true);
            }
        }
        $this->container['api']->global = true;
        $this->expectException(AccessDeniedException::class);
        $rpc->getHouseholdItems($this->project);
    }

    public function testListenerCommitsThenFails(): void
    {
        $p = $this->project;
        $m = $this->model;
        $id = $m->add($p,self::ITEM,bin2hex(random_bytes(16)));
        $other = $this->container['taskCreationModel']->create(['project_id'=>$p,'title'=>'Repair Mixer']);
        $this->container['hook']->on('model:task:creation:aftersave', function () {
            $this->container['db']->closeTransaction();
            throw new \RuntimeException('Interrupted after native commit');
        });
        self::assertTrue($m->change($p,$id,1,'repair'));
        $task = $m->history($p,$id)[0]['repair'];
        self::assertSame('Open',$task['status']);
        self::assertNotEquals($other,$task['id']);
        self::assertFalse($m->change($p,$id,2,'repair'));
        self::assertSame(2,(int)$this->container['db']->table('tasks')->eq('project_id',$p)->count());
    }

    public function testListenerCancelsTaskAndPendingPreventsRetry(): void
    {
        $p = $this->project;
        $m = $this->model;
        $id = $m->add($p,self::ITEM,bin2hex(random_bytes(16)));
        $this->container['hook']->on('model:task:creation:aftersave', function () {
            $this->container['db']->cancelTransaction();
        });
        self::assertFalse($m->change($p,$id,1,'repair'));
        self::assertSame([], $m->all($p)[$id]['repairs']);
        $this->container['db']->table('locker_events')->eq('item_id',$id)
            ->update(['kind'=>'starting','happened'=>time()-600]);
        self::assertSame([['status'=>'Pending']],$m->all($p)[$id]['repairs']);
        self::assertFalse($m->change($p,$id,1,'repair'));
    }

    public function testStaleEditsAndRestoration(): void
    {
        $p = $this->project;
        $m = $this->model;
        $id = $m->add($p,self::ITEM,bin2hex(random_bytes(16)));
        self::assertTrue($m->change($p,$id,1,'edit',['room'=>'Loft','price'=>'20']+self::ITEM));
        self::assertStringContainsString('price',$m->history($p,$id)[0]['summary']);
        self::assertFalse($m->change($p,$id,1,'edit',self::ITEM));
        self::assertTrue($m->change($p,$id,2,'archive'));
        self::assertFalse($m->change($p,$id,2,'restore'));
        self::assertTrue($m->change($p,$id,3,'restore'));
        self::assertSame('Loft',$m->all($p)[$id]['room']);
    }
}
