<?php
namespace Kanboard\Plugin\Locker\Model;

use Kanboard\Core\Base;
use Kanboard\Core\Security\Role;

final class Inventory extends Base
{
    public function allowed(int $project, string $action = 'read'): bool
    {
        $user = (int)$this->userSession->getId();
        if ($project < 1 || !$user || !$this->userModel->isActive($user)
            || empty($this->projectModel->getById($project)['is_active'])) {
            return false;
        }
        $role = $this->projectUserRoleModel->getUserRole($project, $user);
        return match ($action) {
            'read' => !empty($role),
            'archive', 'restore' => $role === Role::PROJECT_MANAGER,
            'edit', 'add', 'photo', 'receipt' => in_array($role, [Role::PROJECT_MANAGER,Role::PROJECT_MEMBER], true),
            // A repair also creates a task in the first column.
            'repair' => $this->allowed($project, 'edit')
                && $this->helper->projectRole->canCreateTaskInColumn($project, $this->columnModel->getFirstColumnId($project))
                && $this->helper->user->hasProjectAccess('TaskCreationController', 'save', $project),
            default => false,
        };
    }

    public function errors(array $data): array
    {
        $errors = [];
        foreach (['name'=>120,'room'=>80] as $key=>$max) {
            if (!is_string($data[$key] ?? null) || trim($data[$key]) === '' || mb_strlen($data[$key])>$max) {
                $errors[$key] = 'Enter '.($key==='name'?'an item name':'a room').' of up to '.$max.' characters.';
            }
        }
        if (!is_string($data['price'] ?? null) || ($data['price'] !== ''
            && !preg_match('/^[0-9]{1,12}(\.[0-9]{1,2})?$/D',$data['price']))) {
            $errors['price'] = 'Enter a nonnegative price with up to two decimal places.';
        }
        $date = $data['warranty'] ?? null;
        if (!is_string($date) || ($date !== '' && (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$date,$m)
            || !checkdate($m[2],$m[3],$m[1])))) {
            $errors['warranty'] = 'Enter a valid warranty end date.';
        }
        return $errors;
    }

    public function all(int $project, bool $archived = false): array
    {
        if (!$this->allowed($project)) {
            return [];
        }
        $items = [];
        foreach ($this->db->table('locker_items')->eq('project_id',$project)->eq('archived',(int)$archived)
            ->asc('name')->findAll() as $row) {
            $items[$row['id']] = $row + ['repairs'=>[]];
        }
        $query = $this->db->getConnection()->prepare("SELECT e.item_id,e.kind,t.id,t.is_active
            FROM locker_events e JOIN locker_items i ON i.id=e.item_id
            LEFT JOIN tasks t ON t.id=e.task_id AND t.project_id=i.project_id
            WHERE i.project_id=? AND i.archived=? AND e.kind IN ('repair','starting') ORDER BY e.revision DESC");
        $query->execute([$project,(int)$archived]);
        foreach ($query as $row) {
            if (isset($items[$row['item_id']])) {
                $items[$row['item_id']]['repairs'][] = $this->status($row);
            }
        }
        return $items;
    }

    private function status(array $row): array
    {
        if ($row['kind'] === 'starting') {
            return ['status'=>'Pending'];
        }
        return empty($row['id']) ? ['status'=>'Unavailable']
            : ['id'=>(int)$row['id'],'status'=>$row['is_active'] ? 'Open' : 'Closed'];
    }

    public function history(int $project, int $id): array
    {
        if (!$this->allowed($project)) {
            return [];
        }
        $query = $this->db->getConnection()->prepare('SELECT e.summary,e.happened,e.kind,t.id,t.is_active,
            f.id AS file_id,f.name AS filename,f.is_image
            FROM locker_events e JOIN locker_items i ON i.id=e.item_id
            LEFT JOIN tasks t ON t.id=e.task_id AND t.project_id=i.project_id
            LEFT JOIN project_has_files f ON f.id=e.file_id AND f.project_id=i.project_id
            WHERE i.project_id=? AND i.id=? ORDER BY e.revision DESC');
        $query->execute([$project,$id]);
        $events = [];
        foreach ($query->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (in_array($row['kind'],['repair','starting'],true)) {
                $row['repair'] = $this->status($row);
            }
            if ($row['file_id']) {
                $row['file'] = ['id'=>$row['file_id'],'name'=>$row['filename'],'image'=>$row['is_image']];
            }
            $events[] = $row;
        }
        return $events;
    }

    private function record(int $id, int $revision, string $kind, string $summary, ?int $task=null, ?int $file=null): bool
    {
        return $this->db->table('locker_events')->insert([
            'item_id'=>$id, 'revision'=>$revision, 'kind'=>$kind, 'summary'=>$summary,
            'happened'=>time(), 'task_id'=>$task, 'file_id'=>$file,
        ]);
    }

    public function add(int $project, array $data, string $key): int
    {
        if (!$this->allowed($project,'add') || $this->errors($data) || !preg_match('/^[a-f0-9]{32}$/D',$key)) {
            return 0;
        }
        $existing = fn () => (int)$this->db->table('locker_items')->eq('project_id',$project)
            ->eq('request_key',$key)->findOneColumn('id');
        if ($id = $existing()) {
            return $id;
        }
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            $id = (int)$this->db->table('locker_items')->persist([
                'project_id'=>$project,'request_key'=>$key,'name'=>trim($data['name']),
                'room'=>trim($data['room']),'price'=>$data['price'],'warranty'=>$data['warranty'],
            ]);
            if ($id && $this->record($id,1,'add','Added to '.trim($data['room']))) {
                $pdo->commit();
                return $id;
            }
        } catch (\Throwable $e) {
            $pdo->rollBack();
            return $existing() ?: throw $e;
        }
        $pdo->rollBack();
        return $existing();
    }

    private function claim(int $project, int $id, int $revision, bool $archived): bool
    {
        $claim = $this->db->getConnection()->prepare('UPDATE locker_items SET revision=revision+1
            WHERE id=? AND project_id=? AND revision=? AND archived=?');
        $claim->execute([$id,$project,$revision,(int)$archived]);
        return $claim->rowCount() === 1;
    }

    public function change(int $project, int $id, int $revision, string $kind, array $data=[],
        string $filename='', string $content=''): bool
    {
        if (!in_array($kind,['edit','repair','photo','receipt','archive','restore'],true)
            || !$this->allowed($project,$kind) || ($kind === 'edit' && $this->errors($data))) {
            return false;
        }
        if ($kind === 'receipt' || $kind === 'photo') {
            return $this->attach($project,$id,$revision,$kind,$filename,$content);
        }
        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        try {
            if (!$this->claim($project,$id,$revision,$kind === 'restore')) {
                return false;
            }
            $row = $this->db->table('locker_items')->eq('id',$id);
            $old = $row->findOne();
            $updates = [];
            switch ($kind) {
                case 'edit':
                    $updates = ['room'=>trim($data['room']),'name'=>trim($data['name']),
                        'price'=>$data['price'],'warranty'=>$data['warranty']];
                    $changed = array_diff_assoc($updates,$old);
                    if (!$changed) {
                        return false;
                    }
                    $parts = [];
                    if (isset($changed['room'])) {
                        $parts[] = 'Moved from '.$old['room'].' to '.$updates['room'];
                        unset($changed['room']);
                    }
                    if ($changed) {
                        $parts[] = 'Updated '.implode(', ',array_keys($changed));
                    }
                    $summary = implode(' · ',$parts);
                    break;
                case 'archive':
                case 'restore':
                    $summary = $kind === 'archive' ? 'Archived' : 'Restored';
                    $updates = ['archived'=>(int)($kind === 'archive')];
                    break;
                case 'repair':
                    foreach ($this->history($project,$id) as $event) {
                        if (($event['repair']['status'] ?? '') === 'Open'
                            || $event['kind'] === 'starting') {
                            return false;
                        }
                    }
                    // Kanboard's by-reference task hooks still run during creation.
                    // Reserve the repair first so another tab cannot start a second one.
                    if (!$this->record($id,$revision+1,'starting','Repair requested')) {
                        return false;
                    }
                    return $this->startRepair($project,$id,$revision+1,$old['name']);
            }
            if ($updates && !$this->db->table('locker_items')->eq('id',$id)->update($updates)) {
                return false;
            }
            if (!$this->record($id,$revision+1,$kind,$summary)) {
                return false;
            }
            $this->db->closeTransaction();
            return true;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    private function attach(int $project, int $id, int $revision, string $kind, string $filename, string $content): bool
    {
        if (!$this->validFile($kind,$filename,$content)
            || !$this->db->table('locker_items')->eq('project_id',$project)->eq('id',$id)
                ->eq('archived',0)->eq('revision',$revision)->exists()) {
            return false;
        }
        $events = new NativeEvents($this->container);
        $upload = $events->files();
        $pdo = $this->db->getConnection();
        $committed = false;
        $pdo->beginTransaction();
        try {
            // Detect even a commit followed by a new transaction. Leave the revision
            // untouched until the native upload returns in our original transaction.
            $pdo->exec('SAVEPOINT locker_upload');
            $file = $upload->uploadContent($project,$filename,$content,false);
            if (!$file || !$pdo->inTransaction() || $pdo->exec('RELEASE SAVEPOINT locker_upload') === false
                || !$this->claim($project,$id,$revision,false)
                || !$this->record($id,$revision+1,$kind,ucfirst($kind).' attached',file:$file)) {
                return false;
            }
            $committed = $pdo->commit();
        } catch (\Throwable $error) {
            $this->logger->warning('Locker upload interrupted for item '.$id.' ('.$error::class.')');
            return false;
        } finally {
            if (!$committed) {
                $this->db->cancelTransaction();
                $upload->discard($project);
            }
        }
        if ($committed) {
            $events->deliver();
        }
        return $committed;
    }

    private function startRepair(int $project, int $id, int $revision, string $name): bool
    {
        // Core listeners can commit, roll back or throw after creating the task.
        // A returned ID alone does not establish that either record survived.
        $reference = 'locker-'.bin2hex(random_bytes(16));
        $events = new NativeEvents($this->container);
        try {
            $events->tasks()->create([
                'project_id'=>$project, 'title'=>'Repair '.$name, 'reference'=>$reference,
            ]);
        } catch (\Throwable $error) {
            $this->logger->warning('Locker repair interrupted for item '.$id.' ('.$error::class.')');
            $this->db->cancelTransaction();
        }
        $matches = $this->db->table('tasks')->eq('project_id',$project)->eq('reference',$reference)->findAll();
        if (count($matches) !== 1) {
            return false;
        }
        $task = (int)$matches[0]['id'];
        $event = fn () => $this->db->table('locker_events')->eq('item_id',$id)->eq('revision',$revision);
        $event()->eq('kind','starting')->update(['kind'=>'repair','summary'=>'Repair started','task_id'=>$task]);
        if (!$event()->eq('kind','repair')->eq('task_id',$task)->exists()) {
            return false;
        }
        $this->db->closeTransaction();
        $events->deliver();
        return true;
    }

    private function validFile(string $kind, string $name, string $content): bool
    {
        if (!$content || strlen($content)>5242880 || strlen($name)>200 || basename($name)!==$name
            || preg_match('/[\x00-\x1F\x7F\\\\]/',$name)) {
            return false;
        }
        $ext = strtolower(pathinfo($name,PATHINFO_EXTENSION));
        if ($kind==='receipt' && $ext==='pdf') {
            return str_starts_with($content,'%PDF-');
        }
        $image = @getimagesizefromstring($content);
        return $image && $image[0]*$image[1] <= 16000000
            && (($image[2]===IMAGETYPE_PNG && $ext==='png')
            || ($image[2]===IMAGETYPE_JPEG && in_array($ext,['jpg','jpeg'],true)));
    }
}
