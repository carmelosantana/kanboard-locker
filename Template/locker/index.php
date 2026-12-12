<?php
$e = fn ($value) => $this->text->e((string)$value);
$base = ['plugin'=>'Locker','project_id'=>$projectId];
$url = fn ($params=[]) => $this->url->href('LockerController','index',$params+$base);
$filters = ['q'=>$search,'room'=>$room];
$state = ['archived'=>(int)$archived,'q'=>$search];
$update = $this->url->href('LockerController','update',$base+$filters);
$values = $draft ?: $current;
$stamp = fn ($time) => (new DateTimeImmutable('@'.$time))->setTimezone($zone)->format($format);
$hidden = function () use ($current) { ?>
    <?= $this->form->csrf() ?>
    <input type="hidden" name="item_id" value="<?= (int)($current['id'] ?? 0) ?>">
    <input type="hidden" name="revision" value="<?= (int)($current['revision'] ?? 0) ?>">
<?php };
?>
<div class="locker">
    <div class="locker-row locker-head">
        <h1><i class="fa fa-archive" aria-hidden="true"></i> Locker</h1>
        <?php if (count($projects)>1): ?>
            <details><summary><?= $e($projects[$projectId] ?? 'Choose project') ?></summary>
            <?php foreach ($projects as $pid=>$label): ?>
                <a href="<?= $url(['project_id'=>$pid]) ?>"><?= $e($label) ?></a>
            <?php endforeach ?>
            </details>
        <?php else: ?><strong><?= $e($projects[$projectId] ?? '') ?></strong><?php endif ?>
    </div>
    <?php if (!$projectId): ?>
        <p>Join a project to start an inventory.</p>
    <?php elseif (!$current): ?>
        <div class="locker-row locker-head">
            <h2><?= $archived ? 'Archived items' : 'Household inventory' ?></h2>
            <a class="locker-archive" href="<?= $url(['archived'=>(int)!$archived]) ?>"><?= $archived ? 'Inventory' : 'Archive' ?></a>
        </div>
        <nav class="locker-row locker-rooms" aria-label="Filter by room">
            <a href="<?= $url($state) ?>" aria-current="<?= $room===''?'page':'false' ?>">All rooms · <?= count($items) ?></a>
            <?php foreach ($rooms as $label=>$count): ?>
                <a href="<?= $url(['room'=>$label]+$state) ?>" aria-current="<?= $room===(string)$label?'page':'false' ?>"><?= $e($label) ?> · <?= $count ?></a>
            <?php endforeach ?>
        </nav>
        <?php if ($items): ?>
        <form method="get" action="<?= $e($this->url->dir()) ?>" class="locker-row locker-search">
            <?php foreach ($base+['archived'=>(int)$archived,'room'=>$room,'controller'=>'LockerController','action'=>'index'] as $key=>$value): ?>
                <input type="hidden" name="<?= $key ?>" value="<?= $e($value) ?>">
            <?php endforeach ?>
            <input name="q" type="search" value="<?= $e($search) ?>" aria-label="Find an item" placeholder="Find an item">
            <button class="btn">Search</button>
            <?php if ($search!==''): ?><a href="<?= $url(['room'=>$room,'archived'=>(int)$archived]) ?>">Clear</a><?php endif ?>
        </form>
        <?php endif ?>
        <div class="locker-grid">
            <?php $found=false; foreach ($items as $item):
                if (($room!=='' && $room!==$item['room']) || mb_stripos($item['name'],$search)===false) continue;
                $found=true; ?>
                <a class="locker-panel locker-item" href="<?= $url(['item_id'=>$item['id']]+$state+$filters) ?>">
                    <span><?= $e($item['room']) ?></span>
                    <strong><?= $e($item['name']) ?> <i class="fa fa-angle-right" aria-hidden="true"></i></strong>
                    <?php if ($item['warranty']): ?><span>Warranty ends <?= $e($item['warranty']) ?></span><?php endif ?>
                    <?php if (in_array('Open',array_column($item['repairs'],'status'),true)): ?><b>Repair open</b><?php endif ?>
                </a>
            <?php endforeach ?>
            <?php if (!$found): ?><p><?= $items ? 'No matching items.' : ($archived ? 'No archived items.' : 'Add an item to create your first room.') ?></p><?php endif ?>
        </div>
    <?php else: ?>
        <a class="locker-back" href="<?= $url($state+$filters) ?>">← <?= $archived ? 'Archive' : ($room!==''?$e($room):'All rooms') ?></a>
        <section class="locker-panel">
            <div class="locker-row locker-head">
                <div><span><?= $e($current['room']) ?></span><h2><?= $e($current['name']) ?></h2></div>
                <?php if ($canRepair): ?>
                    <form action="<?= $update ?>" method="post"><?php $hidden() ?>
                        <button class="btn btn-blue" name="kind" value="repair">Start repair</button>
                    </form>
                <?php endif ?>
            </div>
            <div class="locker-row">
                <span>Paid <strong><?= $e($current['price'] === '' ? '—' : $current['price']) ?></strong></span>
                <span>Warranty <?= $current['warranty'] && $current['warranty']<$today?'expired':'ends' ?> <strong><?= $e($current['warranty'] ?: '—') ?></strong></span>
            </div>
            <?php foreach ($current['repairs'] as $task): ?>
                <?php if (isset($task['id'])): ?>
                    <a class="locker-task" href="<?= $this->url->href('TaskViewController','show',['project_id'=>$projectId,'task_id'=>$task['id']]) ?>">Repair #<?= $task['id'] ?> · <?= $task['status'] ?></a>
                <?php else: ?><p>Repair <?= $task['status']==='Pending'?'pending · Check the project board before contacting a manager.':'unavailable' ?></p><?php endif ?>
            <?php endforeach ?>
        </section>
    <?php endif ?>
    <?php if ($canEdit): ?>
        <details class="locker-panel locker-edit" <?= !$current?'open':'' ?>>
            <summary><?= $current?'Edit or move item':'Add item' ?></summary>
            <?php if ($errors): ?><div role="alert" class="alert alert-error">
                <?php foreach ($errors as $key=>$message): ?><p id="locker-error-<?= $key ?>"><?= $e($message) ?></p><?php endforeach ?>
            </div><?php endif ?>
            <form method="post" action="<?= $update ?>" class="locker-grid">
                <?php $hidden() ?>
                <input type="hidden" name="request_key" value="<?= bin2hex(random_bytes(16)) ?>">
                <label>Item<input type="text" name="name" <?= isset($errors['name'])?'aria-invalid="true" aria-describedby="locker-error-name"':'' ?> maxlength="120" required value="<?= $e($values['name'] ?? '') ?>" placeholder="Stand mixer"></label>
                <label>Room<input type="text" name="room" <?= isset($errors['room'])?'aria-invalid="true" aria-describedby="locker-error-room"':'' ?> list="locker-rooms" maxlength="80" required value="<?= $e($values['room'] ?? $room) ?>" placeholder="Kitchen"></label>
                <datalist id="locker-rooms"><?php foreach ($rooms as $label=>$count): ?><option value="<?= $e($label) ?>"></option><?php endforeach ?></datalist>
                <label>Price paid<input type="number" min="0" max="999999999999.99" step="0.01" name="price" <?= isset($errors['price'])?'aria-invalid="true" aria-describedby="locker-error-price"':'' ?> value="<?= $e($values['price'] ?? '') ?>"></label>
                <label>Warranty ends<input type="date" name="warranty" <?= isset($errors['warranty'])?'aria-invalid="true" aria-describedby="locker-error-warranty"':'' ?> value="<?= $e($values['warranty'] ?? '') ?>"></label>
                <button class="btn btn-blue" name="kind" value="<?= $current?'edit':'add' ?>"><?= $current?'Save changes':'Add item' ?></button>
            </form>
        </details>
    <?php endif ?>
    <?php if ($current): ?>
        <section class="locker-panel">
            <h2>Photos &amp; receipts</h2>
            <div class="locker-row locker-files">
                <?php foreach ($history as $event): if (!isset($event['file'])) continue;
                    $file=$event['file']; $params=['project_id'=>$projectId,'file_id'=>$file['id']]; ?>
                    <a href="<?= $this->url->href('FileViewerController','download',$params) ?>">
                        <?php if ($file['image']): ?><img src="<?= $this->url->href('FileViewerController','image',$params) ?>" alt=""><?php else: ?><i class="fa fa-file-pdf-o" aria-hidden="true"></i><?php endif ?>
                        <?= $e($file['name']) ?>
                    </a>
                <?php endforeach ?>
            </div>
            <?php if ($canAttach): ?>
                <form action="<?= $update ?>" method="post" enctype="multipart/form-data" class="locker-row">
                    <?php $hidden() ?>
                    <input type="file" name="attachment" required accept=".jpg,.jpeg,.png,.pdf" aria-label="Choose a file">
                    <button name="kind" value="photo" class="btn">Add photo</button>
                    <button name="kind" value="receipt" class="btn">Add receipt</button>
                </form>
                <small>Project files · JPG or PNG up to 16 MP, or PDF receipts · 5 MB max</small>
            <?php endif ?>
        </section>
        <section class="locker-panel">
            <h2>Item history</h2>
            <?php foreach ($history as $event): ?>
                <div class="locker-row"><time><?= $e($stamp($event['happened'])) ?></time>
                    <span><?= $e($event['summary']) ?><?= isset($event['repair'])?' · '.$event['repair']['status']:'' ?><?= in_array($event['kind'],['photo','receipt']) && !$event['file_id']?' · Unavailable':'' ?></span>
                </div>
            <?php endforeach ?>
        </section>
        <?php if ($manager): ?>
            <details class="locker-manage"><summary><?= $archived?'Restore item':'Archive item' ?></summary>
                <form method="post" action="<?= $update ?>"><?php $hidden() ?>
                    <p>Project files and tasks stay in place.</p>
                    <button class="btn" name="kind" value="<?= $archived?'restore':'archive' ?>">Confirm <?= $archived?'restore':'archive' ?></button>
                </form>
            </details>
        <?php endif ?>
    <?php endif ?>
</div>
