<?php
namespace Kanboard\Plugin\Locker\Model;

use Kanboard\Core\Base;
use Kanboard\Job\BaseJob;
use Kanboard\Job\TaskEventJob;
use Kanboard\Model\TaskCreationModel;

// Keep the shared Kanboard queue untouched. Only this change's models push here.
final class NativeEvents extends Base
{
    private array $pending = [];

    public function files(): PendingFile
    {
        $model = new PendingFile($this->container);
        $model->queueManager = $this;
        return $model;
    }

    public function tasks(): TaskCreationModel
    {
        $model = new class($this->container) extends TaskCreationModel {
            public NativeEvents $queueManager;
        };
        $model->queueManager = $this;
        return $model;
    }

    public function push(BaseJob $job): void
    {
        if ($job instanceof TaskEventJob) {
            // Core groups create_update and create. Give each its own delivery.
            [$id,$names,$changes,$values,$task] = $job->getJobParams();
            foreach ($names as $name) {
                $this->pending[] = (clone $job)->withParams($id,[$name],$changes,$values,$task);
            }
        } else {
            $this->pending[] = clone $job;
        }
    }

    public function deliver(): void
    {
        foreach ($this->pending as $job) {
            try {
                $this->queueManager->push($job);
            } catch (\Throwable $error) {
                $this->logger->error('Locker delivery failed for '.$job::class.' ('.$error::class.')');
            }
        }
    }
}
