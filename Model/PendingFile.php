<?php
namespace Kanboard\Plugin\Locker\Model;

use Kanboard\Model\ProjectFileModel;

final class PendingFile extends ProjectFileModel
{
    public NativeEvents $queueManager;
    private array $paths = [];

    public function generatePath($id, $filename)
    {
        // Core keys include the filename and second. A retry must own distinct objects.
        $path = parent::generatePath($id, $filename.bin2hex(random_bytes(16)));
        $this->paths[] = $path;
        if ($this->isImage($filename)) {
            $this->paths[] = $this->getThumbnailPath($path);
        }
        return $path;
    }

    public function discard(int $project): void
    {
        if (!$this->paths) {
            return;
        }
        // Rollback may have removed the row already. Never emit a destroy event
        // for an upload whose create event was discarded.
        $row = $this->db->table(self::TABLE)->eq('project_id',$project)->eq('path',$this->paths[0]);
        try {
            $row->remove();
            $gone = !$row->exists();
        } catch (\Throwable $error) {
            $gone = false;
            $this->logger->error('Locker file row cleanup failed ('.$error::class.')');
        }
        if (!$gone) {
            // A surviving row must keep its objects, or the project lists a file it cannot serve.
            $this->logger->error('Locker left an unlinked file in project '.$project.' ('.$this->paths[0].')');
            return;
        }
        foreach ($this->paths as $path) {
            try {
                if ($this->objectStorage->remove($path) === false) {
                    $this->logger->error('Locker could not remove a discarded upload');
                }
            } catch (\Throwable $error) {
                $this->logger->error('Locker upload cleanup failed ('.$error::class.')');
            }
        }
    }
}
