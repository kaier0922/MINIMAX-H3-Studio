<?php
declare(strict_types=1);

function ensure_postprocess_tables(): void
{
    static $ready = false;
    if ($ready) return;
    db()->exec("CREATE TABLE IF NOT EXISTS postprocess_jobs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        job_code VARCHAR(48) NOT NULL,
        external_request_id VARCHAR(128) NOT NULL,
        title VARCHAR(160) NOT NULL,
        operation VARCHAR(40) NOT NULL DEFAULT 'assemble',
        status VARCHAR(20) NOT NULL DEFAULT 'queued',
        stage VARCHAR(120) NOT NULL DEFAULT '',
        input_tasks_json LONGTEXT NOT NULL,
        input_files_json LONGTEXT NOT NULL,
        output_filename VARCHAR(255) NOT NULL DEFAULT '',
        output_subfolder VARCHAR(240) NOT NULL DEFAULT '',
        metadata_json LONGTEXT NOT NULL,
        error_text TEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        started_at DATETIME NULL,
        finished_at DATETIME NULL,
        updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id), UNIQUE KEY uq_postprocess_code (job_code),
        UNIQUE KEY uq_postprocess_external (external_request_id),
        KEY ix_postprocess_status_created (status, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    db()->exec("CREATE TABLE IF NOT EXISTS postprocess_job_events (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        job_id BIGINT UNSIGNED NOT NULL,
        status VARCHAR(20) NOT NULL,
        stage VARCHAR(120) NOT NULL DEFAULT '',
        message VARCHAR(500) NOT NULL DEFAULT '',
        details_json TEXT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id), KEY ix_postprocess_event (job_id, created_at),
        CONSTRAINT fk_postprocess_event_job FOREIGN KEY (job_id) REFERENCES postprocess_jobs(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $ready = true;
}

function postprocess_output_path(string $filename, string $subfolder = ''): ?string
{
    if ($filename === '' || $filename !== basename($filename) || preg_match('/[\r\n]/', $filename)) return null;
    $subfolder = trim(str_replace('\\', '/', $subfolder), '/');
    if ($subfolder !== '' && (strpos($subfolder, '..') !== false || strpos($subfolder, ':') !== false || preg_match('/[\r\n]/', $subfolder))) return null;
    $root = realpath(app_config()['output_dir']);
    if (!$root || !is_dir($root)) return null;
    $candidate = realpath($root . DIRECTORY_SEPARATOR . ($subfolder !== '' ? str_replace('/', DIRECTORY_SEPARATOR, $subfolder) . DIRECTORY_SEPARATOR : '') . $filename);
    if (!$candidate || strpos($candidate, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($candidate) || !is_readable($candidate)) return null;
    return $candidate;
}

function postprocess_job_list(int $limit = 100): array
{
    ensure_postprocess_tables();
    $limit = max(1, min(200, $limit));
    $rows = db()->query('SELECT id,job_code,external_request_id,title,operation,status,stage,input_tasks_json,input_files_json,output_filename,output_subfolder,metadata_json,error_text,created_at,started_at,finished_at,updated_at FROM postprocess_jobs ORDER BY id DESC LIMIT ' . $limit)->fetchAll();
    $eventMap = [];
    $ids = array_map(static function ($row) { return (int)$row['id']; }, $rows);
    if ($ids) {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $q = db()->prepare('SELECT job_id,status,stage,message,created_at FROM postprocess_job_events WHERE job_id IN (' . $marks . ') ORDER BY id DESC LIMIT 500');
        $q->execute($ids);
        foreach ($q->fetchAll() as $event) {
            $id = (int)$event['job_id'];
            if (count($eventMap[$id] ?? []) < 5) $eventMap[$id][] = $event;
        }
    }
    foreach ($rows as &$row) {
        foreach (['input_tasks_json','input_files_json','metadata_json'] as $field) {
            $row[$field] = json_decode((string)$row[$field], true) ?: [];
        }
        $row['output_available'] = postprocess_output_path((string)$row['output_filename'], (string)$row['output_subfolder']) !== null;
        $row['download_ready'] = $row['output_available'] && !in_array((string)$row['status'], ['failed', 'cancelled'], true);
        $row['events'] = $eventMap[(int)$row['id']] ?? [];
    }
    unset($row);
    return $rows;
}

function postprocess_add_event(int $jobId, string $status, string $stage, string $message, array $details = []): void
{
    $json = json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $q = db()->prepare('INSERT INTO postprocess_job_events(job_id,status,stage,message,details_json) VALUES(?,?,?,?,?)');
    $q->execute([$jobId, $status, $stage, mb_substr($message, 0, 500), $json === false ? '{}' : $json]);
}
