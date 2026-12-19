<?php
namespace Kanboard\Plugin\Locker\Schema;

const VERSION = 1;

function version_1(\PDO $pdo): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS locker_items (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        project_id INTEGER NOT NULL,
        request_key CHAR(32) NOT NULL,
        name VARCHAR(120) NOT NULL,
        room VARCHAR(80) NOT NULL,
        price VARCHAR(16) NOT NULL,
        warranty VARCHAR(10) NOT NULL,
        revision INTEGER NOT NULL DEFAULT 1,
        archived INTEGER NOT NULL DEFAULT 0,
        UNIQUE(project_id,request_key),
        FOREIGN KEY(project_id) REFERENCES projects(id) ON DELETE CASCADE
    )');
    $pdo->exec('CREATE TABLE IF NOT EXISTS locker_events (
        item_id INTEGER NOT NULL,
        revision INTEGER NOT NULL,
        happened INTEGER NOT NULL,
        summary VARCHAR(255) NOT NULL,
        kind VARCHAR(16) NOT NULL,
        task_id INTEGER,
        file_id INTEGER,
        PRIMARY KEY(item_id,revision),
        FOREIGN KEY(item_id) REFERENCES locker_items(id) ON DELETE CASCADE,
        FOREIGN KEY(task_id) REFERENCES tasks(id) ON DELETE SET NULL,
        FOREIGN KEY(file_id) REFERENCES project_has_files(id) ON DELETE SET NULL
    )');
}
