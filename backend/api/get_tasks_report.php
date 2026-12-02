<?php
// Отчёт по заявкам за даты: созданные или выполненные в периоде
require_once __DIR__ . '/../core/api.php';
$me = app_require(['head', 'viewer']);
$hid = $me['hotel_id'];
$lang = api_lang($me);

$from = app_valid_date($_GET['from'] ?? null) ?? date('Y-m-d');
$to   = app_valid_date($_GET['to'] ?? null) ?? $from;
if ($from > $to) [$from, $to] = [$to, $from];
$typeFilter = $_GET['type'] ?? 'all'; // all | current | planned

$rows = db_all("SELECT mt.id, mt.task_type, mt.status, mt.created_at, mt.updated_at, mt.description, mt.description_lang,
                       mt.media, extract(epoch FROM mt.created_at)::bigint AS created_ts,
                       ha.building, ha.floor, ha.asset_key, d.names AS loc_names,
                       creator.display_name AS creator_name, doer.display_name AS worker_name
                FROM maintenance_tasks mt
                LEFT JOIN hotel_assets ha ON ha.id = mt.asset_id
                LEFT JOIN asset_dictionary d ON d.hotel_id = ha.hotel_id AND d.term_key = ha.asset_key -- название объекта на языке отчёта
                LEFT JOIN users creator ON creator.id = COALESCE(mt.creator_id, mt.user_id)
                LEFT JOIN users doer ON doer.id = mt.worker_id
                WHERE mt.hotel_id = ? AND (mt.created_at::date BETWEEN ? AND ?
                       OR (mt.status = 'done' AND mt.updated_at::date BETWEEN ? AND ?))
                  AND (? = 'all' OR mt.task_type = ?)
                ORDER BY mt.created_at DESC
                LIMIT 1000", [$hid, $from, $to, $from, $to, in_array($typeFilter, ['current', 'planned'], true) ? $typeFilter : 'all', $typeFilter]);
$rows = i18n_rows_on_the_fly('maintenance_tasks', $rows, 'description', $lang);

// Для плановых задач исполнителей может быть несколько (task_workers)
$assigned = [];
if ($rows) {
    foreach (db_all("SELECT tw.task_id, w.display_name AS name FROM task_workers tw JOIN users w ON w.id = tw.worker_id
                     WHERE tw.task_id IN (" . sql_int_list(array_column($rows, 'id')) . ")") as $tw) {
        $assigned[(int)$tw['task_id']][] = $tw['name'];
    }
}
foreach ($rows as &$r) {
    $r['id'] = (int)$r['id'];
    $place = ($r['loc_names'] !== null ? i18n_pick($r['loc_names'], $lang) : '') ?: $r['asset_key'];
    $r['room'] = $r['building'] ? ($r['building'] . '-' . $r['floor'] . ' / ' . $place) : ($place ?? null);
    $r['assigned_workers'] = $assigned[$r['id']] ?? [];
    $r['completed_at'] = $r['status'] === 'done' ? $r['updated_at'] : null;

    // Фото/видео заявки делим на фото автора (после «Создал») и исполнителя (после «Выполнил»)
    $media = json_decode((string)($r['media'] ?? '[]'), true);
    $media = is_array($media) ? array_values(array_filter($media, function ($m) {
        $u = is_string($m) ? $m : (is_array($m) ? ($m['url'] ?? '') : '');
        return is_string($u) && $u !== '' && !str_starts_with($u, 'blob:');
    })) : [];
    $createdTs = (int)($r['created_ts'] ?? 0);
    $hasMarks = false; // есть ли пометки «чьё фото» (заявки после обновления)
    foreach ($media as $m) if (is_array($m) && isset($m['by'])) { $hasMarks = true; break; }
    $r['media'] = $media;
    $r['media_creator'] = $r['media_worker'] = [];
    foreach ($media as $m) {
        $u = is_string($m) ? $m : $m['url'];
        if (is_array($m) && isset($m['by'])) {
            $isCreator = $m['by'] === 'creator';
        } elseif ($hasMarks) {
            $isCreator = false; // фото автора помечены при создании, без пометки — исполнителя
        } elseif (preg_match('/task_(\d{9,11})_[0-9a-z]+\./', $u, $mm) && $createdTs > 0) {
            // Старые заявки без пометок: время загрузки в имени файла; фото автора грузятся до записи заявки
            $isCreator = (int)$mm[1] <= $createdTs + 10;
        } else {
            $isCreator = false;
        }
        $r[$isCreator ? 'media_creator' : 'media_worker'][] = $m;
    }
    unset($r['building'], $r['floor'], $r['asset_key'], $r['loc_names'], $r['updated_at'], $r['description_lang'], $r['created_ts']);
}
unset($r);
api_ok(['from' => $from, 'to' => $to, 'tasks' => $rows]);
