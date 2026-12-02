<?php
// Плановые обходы: по заявке на каждый выбранный номер, с исполнителями и пунктами чек-листа отеля.
// Создают руководитель и исполнитель (одинаково: выбирают исполнителей и номера).
require_once __DIR__ . '/../core/api.php';
require_once __DIR__ . '/../core/room_checks.php';
$me = app_require(['head', 'worker']);
$hid = $me['hotel_id'];
$lang = api_lang($me);
$input = api_input();

$workerIds = array_values(array_unique(array_filter(array_map('intval', $input['worker_ids'] ?? []))));
$roomIds   = array_values(array_unique(array_filter(array_map('intval', $input['room_ids'] ?? []))));
$desc      = trim((string)($input['description'] ?? ''));
// Без текста — стандартное описание сразу на всех языках отеля; свой текст — на языке автора (остальные переводятся при показе)
$descMap = [$lang => $desc];
if ($desc === '') {
    $descMap = [];
    foreach (array_unique(array_merge([$lang], app_hotel_langs($me['hotel']))) as $l) $descMap[$l] = ui_t('planned_default_desc', $l);
}

// Только люди и номера текущего отеля
if ($workerIds) {
    $workerIds = array_map('intval', array_column(db_all("SELECT user_id FROM hotel_members WHERE hotel_id = ? AND active
                                                           AND user_id IN (" . sql_int_list($workerIds) . ")", [$hid]), 'user_id'));
}
if ($roomIds) {
    $roomIds = array_map('intval', array_column(db_all("SELECT id FROM hotel_assets WHERE hotel_id = ?
                                                         AND id IN (" . sql_int_list($roomIds) . ")", [$hid]), 'id'));
}
if (!$workerIds || !$roomIds) api_fail('workers_and_rooms_required');

$created = 0;
$skipped = 0;
$today = date('Y-m-d'); // по часовому поясу отеля (app_require)
db_tx(function () use ($roomIds, $workerIds, $hid, $me, $descMap, $lang, $today, &$created, &$skipped) {
    // Два одновременных нажатия «Создать проверки» не должны создать один номер дважды: создание идёт по очереди
    db_exec("SELECT pg_advisory_xact_lock(?)", [crc32('planned_create') + $hid]);
    foreach ($roomIds as $assetId) {
        // Номер с незакрытой или сегодня закрытой плановой задачей пропускаем. Тот же номер — то же здание
        // и номер комнаты, даже если в объектах он записан дважды под разными id.
        if (db_value("SELECT t.id FROM maintenance_tasks t
                      JOIN hotel_assets a ON a.id = t.asset_id
                      JOIN hotel_assets r ON r.id = ?
                      WHERE t.hotel_id = ? AND t.task_type = 'planned'
                        AND (t.status NOT IN ('done', 'completed') OR t.updated_at::date = ?::date)
                        AND (t.asset_id = r.id OR (a.asset_key = r.asset_key AND a.building IS NOT DISTINCT FROM r.building))
                      LIMIT 1", [$assetId, $hid, $today])) {
            $skipped++;
            continue;
        }
        $taskId = (int)db_value("INSERT INTO maintenance_tasks (hotel_id, task_type, asset_id, creator_id, description, description_lang, status)
                                 VALUES (?, 'planned', ?, ?, ?, ?, 'in_progress') RETURNING id",
            [$hid, $assetId, $me['id'], $descMap, $lang]);
        foreach ($workerIds as $wid) db_exec("INSERT INTO task_workers (task_id, worker_id) VALUES (?, ?)", [$taskId, $wid]);
        room_checks_fill_task($taskId); // общие пункты + дополнительные объекты этого номера
        $created++;
    }
});
api_ok(['created' => $created, 'skipped' => $skipped]);
