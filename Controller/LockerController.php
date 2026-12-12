<?php
namespace Kanboard\Plugin\Locker\Controller;

use Kanboard\Controller\BaseController;
use Kanboard\Core\Controller\AccessForbiddenException;
use Kanboard\Core\Controller\PageNotFoundException;

final class LockerController extends BaseController
{
    public function index(): void
    {
        $this->render();
    }

    private function render(array $draft = [], array $errors = []): void
    {
        $inventory = $this->lockerInventory;
        $projects = $this->projectUserRoleModel->getActiveProjectsByUser($this->userSession->getId());
        $project = $this->request->getIntegerParam('project_id',(int)array_key_first($projects));
        if ($project && !$inventory->allowed($project)) {
            throw new AccessForbiddenException();
        }
        $archived = $this->request->getIntegerParam('archived') === 1;
        $items = $inventory->all($project,$archived);
        $id = $this->request->getIntegerParam('item_id');
        if ($id && !isset($items[$id])) {
            throw new PageNotFoundException();
        }
        $room = $this->request->getStringParam('room');
        $search = $this->request->getStringParam('q');
        $search = is_string($search) ? trim($search) : "";
        $room = is_string($room) ? $room : "";
        $rooms = array_count_values(array_column($items,'room'));
        ksort($rooms,SORT_NATURAL | SORT_FLAG_CASE);
        $current = $items[$id] ?? [];
        $history = $id ? $inventory->history($project,$id) : [];
        $canEdit = $inventory->allowed($project,'edit') && !$archived;
        $manager = $inventory->allowed($project,'archive');
        $canRepair = $canEdit && $this->helper->projectRole->canCreateTaskInColumn($project,$this->columnModel->getFirstColumnId($project))
            && $this->helper->user->hasProjectAccess('TaskCreationController','save',$project)
            && !array_intersect(['Open','Pending'],array_column($current['repairs'] ?? [],'status'));
        $canAttach = $canEdit && $this->helper->user->hasProjectAccess('ProjectFileController','save',$project);
        $projectId = $project;
        $zone = new \DateTimeZone($this->userSession->getTimezone() ?: date_default_timezone_get());
        $today = (new \DateTimeImmutable('now',$zone))->format('Y-m-d');
        $format = $this->dateParser->getUserDateTimeFormat();
        $title = 'Locker';
        $this->response->html($this->helper->layout->app('Locker:locker/index',compact(
            'projects','projectId','archived','items','room','rooms','search','current','history',
            'canEdit','manager','canRepair','canAttach','title','draft','errors','today','zone','format'
        )));
    }

    public function update(): void
    {
        $project = $this->request->getIntegerParam('project_id');
        $field = function (string $name): string {
            $value = $this->request->getRawValue($name);
            return is_string($value) ? trim($value) : '';
        };
        $kind = $field('kind');
        $upload = in_array($kind,['photo','receipt'],true);
        if (!$this->request->isPost() || !$this->lockerInventory->allowed($project,$kind)
            || ($kind === 'repair' && !$this->helper->projectRole->canCreateTaskInColumn($project,$this->columnModel->getFirstColumnId($project)))
            || ($kind === 'repair' && !$this->helper->user->hasProjectAccess('TaskCreationController','save',$project))
            || ($upload && !$this->helper->user->hasProjectAccess('ProjectFileController','save',$project))) {
            throw new AccessForbiddenException();
        }
        $this->checkCSRFForm();
        $id = (int)$field('item_id');
        $data = [];
        foreach (['name','room','price','warranty'] as $key) {
            $data[$key] = $field($key);
        }
        if ($kind === 'add') {
            $errors = $this->lockerInventory->errors($data);
            if ($errors) {
                $this->render($data,$errors);
                return;
            }
            $id = $this->lockerInventory->add($project,$data,$field('request_key'));
            $ok = $id > 0;
        } else {
            $file = $this->request->getFileInfo('attachment');
            $content = '';
            if ($upload && ($file['error'] ?? -1) === UPLOAD_ERR_OK && $file['size'] <= 5242880
                && is_uploaded_file($file['tmp_name'])) {
                $content = file_get_contents($file['tmp_name']);
            }
            $ok = $this->lockerInventory->change($project,$id,(int)$field('revision'),$kind,$data,
                $file['name'] ?? '',$content);
        }
        $route = ['plugin'=>'Locker','project_id'=>$project];
        foreach (['q','room'] as $filter) {
            $value = $this->request->getStringParam($filter);
            if (is_string($value) && $value !== '') {
                $route[$filter] = $value;
            }
        }
        if (!$ok) {
            $this->flash->failure(match ($kind) {
                'repair' => t('Could not confirm the repair. Check the timeline and project board before retrying.'),
                'photo','receipt' => t('Could not attach the file. Check the file type and size, then reload the item.'),
                default => t('No changes saved. Check your details and reload the item.'),
            });
        }
        if ($id && !in_array($kind,['archive','restore'],true) && isset($this->lockerInventory->all($project)[$id])) {
            $route['item_id'] = $id;
        }
        $this->response->redirect($this->helper->url->to('LockerController','index',$route));
    }
}
