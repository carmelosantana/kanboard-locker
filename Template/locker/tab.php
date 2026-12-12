<?php if (!empty($project['id']) && $this->app->lockerInventory->allowed((int) $project['id'])): ?>
<li><?= $this->url->icon('archive', t('Locker'), 'LockerController', 'index', ['plugin' => 'Locker', 'project_id' => $project['id']]) ?></li>
<?php endif ?>
