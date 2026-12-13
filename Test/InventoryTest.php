<?php
namespace Kanboard\Plugin\Locker\Test;

use JsonRPC\Exception\AccessDeniedException;
use JsonRPC\Server;
use Kanboard\Core\Security\Role;
use Kanboard\Job\ProjectFileEventJob;
use Kanboard\Model\ProjectFileModel;
use Kanboard\Model\TaskModel;
use Kanboard\Plugin\Locker\Api\Procedure;
use Kanboard\Plugin\Locker\Model\Inventory;
use Kanboard\Plugin\Locker\Plugin;
use KanboardTests\units\Base;

class InventoryTest extends Base
{
    private int $project;
    private Inventory $model;
    private array $objects = [];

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
        $storage = $this->container['objectStorage'];
        $storage->method('put')->willReturnCallback(function ($path, $data) {
            $this->objects[$path] = $data;
        });
        $storage->method('remove')->willReturnCallback(function ($path) {
            unset($this->objects[$path]);
            return true;
        });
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
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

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

    public function testReceiptListenerCommitsThenThrows(): void
    {
        $this->checkAttachmentListener('receipt','sale.pdf','%PDF-1.4',function () {
            $this->container['db']->closeTransaction();
            throw new \RuntimeException('Listener interrupted');
        });
    }

    public function testPhotoListenerCancelsWithoutThrowing(): void
    {
        $this->checkAttachmentListener('photo','mixer.png',base64_decode(self::PNG),function () {
            $this->container['db']->cancelTransaction();
        });
    }

    private function checkAttachmentListener(string $kind, string $name, string $data, callable $listener): void
    {
        $p = $this->project;
        $id = $this->model->add($p,self::ITEM,bin2hex(random_bytes(16)));
        $seen = [];
        $this->dispatcher->addListener(ProjectFileModel::EVENT_CREATE,function ($event) use (&$seen,$id,$listener) {
            $db = $this->container['db'];
            $seen[] = [$db->getConnection()->inTransaction(), (int)$event['file']['id'],
                (int)$db->table('locker_events')->eq('item_id',$id)->eq('revision',2)->findOneColumn('file_id')];
            $listener();
        });
        $attach = fn () => $this->model->change($p,$id,1,$kind,[],$name,$data);
        self::assertTrue($attach());
        self::assertFalse($attach());
        self::assertSame(2,(int)$this->model->all($p)[$id]['revision']);
        $files = $this->container['projectFileModel']->getAll($p);
        self::assertCount(1,$files);
        $file = $files[0];
        self::assertSame([[false,(int)$file['id'],(int)$file['id']]],$seen);
        self::assertSame($data,$this->objects[$file['path']]);
        self::assertCount($kind === 'photo' ? 2 : 1,$this->objects);
        $history = $this->model->history($p,$id);
        self::assertSame([$kind,'add'],array_column($history,'kind'));
        self::assertEquals($file['id'],$history[0]['file']['id']);
    }

    public function testUnexpectedCommitDuringFileCreationAllowsSameRevisionRetry(): void
    {
        $this->checkInterruptedUpload('closeTransaction');
    }

    public function testUnexpectedRollbackDuringFileCreationAllowsSameRevisionRetry(): void
    {
        $this->checkInterruptedUpload('cancelTransaction');
    }

    private function checkInterruptedUpload(string $operation): void
    {
        $p = $this->project;
        $id = $this->model->add($p,self::ITEM,bin2hex(random_bytes(16)));
        $job = new class($this->container) extends ProjectFileEventJob {
            public ?string $interrupt = null;
            public function withParams($fileId, $eventName)
            {
                if ($this->interrupt) {
                    $this->db->{$this->interrupt}();
                    $this->interrupt = null;
                }
                return parent::withParams($fileId,$eventName);
            }
        };
        $job->interrupt = $operation;
        $this->container['projectFileEventJob'] = $job;
        $delivered = [];
        $this->dispatcher->addListener(ProjectFileModel::EVENT_CREATE,function ($event) use (&$delivered) {
            $delivered[] = $event['file']['id'];
        });
        $attach = fn () => $this->model->change($p,$id,1,'receipt',[],'sale.pdf','%PDF-1.4');
        self::assertFalse($attach());
        self::assertSame(1,(int)$this->model->all($p)[$id]['revision']);
        self::assertSame([],$this->container['projectFileModel']->getAll($p));
        self::assertSame([],$this->objects);
        self::assertSame([],$delivered);
        self::assertSame(['add'],array_column($this->model->history($p,$id),'kind'));
        self::assertTrue($attach());
        $file = $this->container['projectFileModel']->getAll($p)[0];
        self::assertSame([$file['id']],$delivered);
        self::assertSame([$file['path']=>'%PDF-1.4'],$this->objects);
        self::assertEquals($file['id'],$this->model->history($p,$id)[0]['file']['id']);
        self::assertSame(2,(int)$this->model->all($p)[$id]['revision']);
    }

    public function testFailedRowCleanupKeepsTheStoredFile(): void
    {
        $p = $this->project;
        $db = $this->container['db'];
        $id = $this->model->add($p,self::ITEM,bin2hex(random_bytes(16)));
        // A row that references the new file makes its deletion fail on every engine.
        $db->getConnection()->exec('CREATE TABLE locker_test_hold (file_id INT, FOREIGN KEY (file_id) REFERENCES project_has_files(id))');
        try {
            $job = new class($this->container) extends ProjectFileEventJob {
                public bool $hold = true;
                public function withParams($fileId, $eventName)
                {
                    if ($this->hold) {
                        $this->hold = false;
                        $this->db->closeTransaction();
                        $this->db->table('locker_test_hold')->insert(['file_id'=>$fileId]);
                    }
                    return parent::withParams($fileId,$eventName);
                }
            };
            $this->container['projectFileEventJob'] = $job;
            $attach = fn () => $this->model->change($p,$id,1,'photo',[],'held.png',base64_decode(self::PNG));
            self::assertFalse($attach());
            self::assertSame(1,(int)$this->model->all($p)[$id]['revision']);
            $files = $this->container['projectFileModel']->getAll($p);
            self::assertCount(1,$files);
            self::assertArrayHasKey($files[0]['path'],$this->objects);
            self::assertCount(2,$this->objects);
            $kept = $this->objects;
            self::assertTrue($attach());
            self::assertCount(2,$this->container['projectFileModel']->getAll($p));
            self::assertSame($kept,array_intersect_key($this->objects,$kept));
            self::assertCount(4,$this->objects);
            self::assertSame(2,(int)$this->model->all($p)[$id]['revision']);
        } finally {
            $db->getConnection()->exec('DROP TABLE locker_test_hold');
        }
    }

    public function testFailedHistoryWriteDiscardsOnlyTheNewPhotoAndThumbnail(): void
    {
        $p = $this->project;
        $db = $this->container['db'];
        $id = $this->model->add($p,self::ITEM,bin2hex(random_bytes(16)));
        $attach = fn ($rev) => $this->model->change($p,$id,$rev,'photo',[],'same.png',base64_decode(self::PNG));
        self::assertTrue($attach(1));
        $original = $this->objects;
        $db->table('locker_events')->insert(['item_id'=>$id,'revision'=>3,'happened'=>time(),
            'kind'=>'edit','summary'=>'Reserved revision']);
        self::assertFalse($attach(2));
        self::assertSame($original,$this->objects);
        self::assertCount(1,$this->container['projectFileModel']->getAll($p));
        self::assertSame(2,(int)$this->model->all($p)[$id]['revision']);
        $db->table('locker_events')->eq('item_id',$id)->eq('revision',3)->remove();
        self::assertTrue($attach(2));
        self::assertCount(4,$this->objects);
    }

    public function testRepairNotificationsRunIndependentlyAfterLinking(): void
    {
        $p = $this->project;
        $id = $this->model->add($p,self::ITEM,bin2hex(random_bytes(16)));
        $seen = [];
        $db = $this->container['db'];
        $this->dispatcher->addListener(TaskModel::EVENT_CREATE_UPDATE,function () use (&$seen,$db) {
            $seen[] = $db->getConnection()->inTransaction();
            $db->closeTransaction();
            throw new \RuntimeException('Listener interrupted');
        });
        $this->dispatcher->addListener(TaskModel::EVENT_CREATE,function ($event) use (&$seen,$db,$id) {
            $seen[] = $db->getConnection()->inTransaction();
            $seen[] = (int)$event['task']['id'];
            $seen[] = (int)$db->table('locker_events')->eq('item_id',$id)->eq('kind','repair')->findOneColumn('task_id');
            $db->cancelTransaction();
        });
        self::assertTrue($this->model->change($p,$id,1,'repair'));
        $task = $this->model->history($p,$id)[0]['repair']['id'];
        self::assertSame([false,false,$task,$task],$seen);
        self::assertFalse($this->model->change($p,$id,2,'repair'));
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
        $notifications = 0;
        $this->dispatcher->addListener(TaskModel::EVENT_CREATE,function () use (&$notifications) {
            $notifications++;
        });
        $this->container['hook']->on('model:task:creation:aftersave', function () {
            $this->container['db']->cancelTransaction();
        });
        self::assertFalse($m->change($p,$id,1,'repair'));
        self::assertSame(0,$notifications);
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
