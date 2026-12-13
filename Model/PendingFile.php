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
        try {
            $this->db->table(self::TABLE)->eq('project_id',$project)->eq('path',$this->paths[0])->remove();
        } catch (\Throwable $error) {
            $this->logger->error('Locker file row cleanup failed ('.$error::class.')');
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
