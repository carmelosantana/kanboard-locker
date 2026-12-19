<?php
namespace Kanboard\Plugin\Locker\Model;

/** The handlers behind mcp-tools.json. Every call checks the caller's role in the project, as the Locker page does. */
final class McpTools extends McpBase
{
    private const FIELDS = ['name' => '', 'room' => '', 'price' => '', 'warranty' => ''];
    private const REPAIRS = 3;

    public function handlers(): array
    {
        return [
            'listItems' => $this->listItems(...),
            'getItem' => $this->getItem(...),
            'addItem' => $this->addItem(...),
            'updateItem' => $this->updateItem(...),
            'startRepair' => $this->startRepair(...),
            'archiveItem' => $this->archiveItem(...),
            'restoreItem' => $this->restoreItem(...),
        ];
    }

    private function listItems(array $args): array
    {
        $project = $this->project($args);
        $query = trim($args['query'] ?? '');
        $room = $args['room'] ?? '';
        $rows = array_filter($this->lockerInventory->all($project, $args['archived'] ?? false), static fn ($row) =>
            ($room === '' || $row['room'] === $room)
            && ($query === '' || mb_stripos($row['name'], $query) !== false || mb_stripos($row['room'], $query) !== false));
        return $this->page($rows, $args, self::row(...));
    }

    private function getItem(array $args): array
    {
        $project = $this->project($args);
        return ['item' => $this->item($project, $args['item_id'])]
            + $this->page($this->lockerInventory->history($project, $args['item_id']), $args, static fn ($event) => [
                'happened' => date('c', (int) $event['happened']), 'kind' => $event['kind'], 'summary' => $event['summary'],
                'repair' => isset($event['repair']) ? self::repair($event['repair']) : null,
                'file' => isset($event['file']) ? ['id' => (int) $event['file']['id'], 'name' => $event['file']['name']] : null,
            ]);
    }

    private function addItem(array $args): array
    {
        $project = $this->project($args, 'add');
        $data = $this->data($args + self::FIELDS);
        $id = $this->lockerInventory->add($project, $data, $this->requestKey($args));
        return ['item' => $this->item($project, $id ?: $this->refuse('The item was not added. Try again.'))];
    }

    private function updateItem(array $args): array
    {
        $project = $this->project($args, 'edit');
        $item = $this->item($project, $args['item_id']);
        $data = $this->data($args + $item);
        $this->current($item, $args);
        // Locker refuses an edit that changes nothing. Here it is already what the caller asked for.
        return $data === array_intersect_key($item, self::FIELDS) ? ['item' => $item] : $this->change($project, $item, 'edit', $data);
    }

    private function startRepair(array $args): array
    {
        $project = $this->project($args, 'repair');
        $item = $this->item($project, $args['item_id']);
        $this->current($item, $args);
        $repairs = array_column($this->lockerInventory->all($project)[$item['id']]['repairs'], 'status');
        if (in_array('Open', $repairs, true)) {
            $this->refuse('A repair is already open. Close its task first.');
        }
        if (in_array('Pending', $repairs, true)) {
            $this->refuse('An earlier repair was interrupted and is still pending. Check the board and ask a project manager.');
        }
        return $this->change($project, $item, 'repair');
    }

    private function archiveItem(array $args): array
    {
        $project = $this->project($args, 'archive');
        $item = $this->item($project, $args['item_id']);
        $this->current($item, $args);
        return $this->change($project, $item, 'archive');
    }

    private function restoreItem(array $args): array
    {
        $project = $this->project($args, 'restore');
        $item = $this->item($project, $args['item_id']);
        $this->current($item, $args, true);
        return $this->change($project, $item, 'restore');
    }

    /** The project's id, once the caller may do $action in it. */
    private function project(array $args, string $action = 'read'): int
    {
        $this->caller();
        return $this->lockerInventory->allowed($args['project_id'], $action) ? $args['project_id'] : $this->deny();
    }

    private function item(int $project, int $id): array
    {
        return self::row($this->lockerInventory->all($project)[$id] ?? $this->lockerInventory->all($project, true)[$id] ?? $this->deny());
    }

    /** The four typed fields, once they are valid. */
    private function data(array $values): array
    {
        $data = array_map(trim(...), array_replace(self::FIELDS, array_intersect_key($values, self::FIELDS)));
        $this->check($this->lockerInventory->errors($data));
        return $data;
    }

    private function current(array $item, array $args, bool $archived = false): void
    {
        if ($item['archived'] !== $archived) {
            $this->refuse($archived ? 'The item is not archived.' : 'The item is archived. Restore the item first.');
        }
        if ($item['revision'] !== $args['revision']) {
            $this->refuse('The item has changed since that revision. Read it again before changing it.');
        }
    }

    private function change(int $project, array $item, string $kind, array $data = []): array
    {
        if (!$this->lockerInventory->change($project, $item['id'], $item['revision'], $kind, $data)) {
            $this->refuse($kind === 'repair'
                ? 'Could not confirm the repair. Check the item\'s history and the project board before trying again.'
                : 'The item changed in the meantime. Read it again before changing it.');
        }
        return ['item' => $this->item($project, $item['id'])];
    }

    private static function row(array $row): array
    {
        return ['id' => (int) $row['id'], 'name' => $row['name'], 'room' => $row['room'], 'price' => $row['price'],
            'warranty' => $row['warranty'], 'archived' => (bool) $row['archived'], 'revision' => (int) $row['revision'],
            'repairs' => array_map(self::repair(...), array_slice($row['repairs'], 0, self::REPAIRS))];
    }

    private static function repair(array $repair): array
    {
        return ['task_id' => $repair['id'] ?? null, 'status' => $repair['status']];
    }
}
