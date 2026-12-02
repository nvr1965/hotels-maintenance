<?php
// Данные для экрана «Создать плановые задачи» (WorkerDashboard → openPlannedCreate):
// список исполнителей и номерной фонд «здание → этаж → номера».
// Ответ: { success, workers: [{id, name}], buildings: [{name, floors: [{name, rooms: [{id, name, last?}]}]}], busy, done_today }
// (Раньше здесь лежала копия get_planned_report.php, и форма открывалась пустой.)
require_once __DIR__ . '/../core/api.php';
// Форма одинаковая у руководителя и исполнителя
$me = app_require(['head', 'worker']);
$hid = $me['hotel_id'];

header('Content-Type: application/json; charset=utf-8');

// ---- Исполнители отеля (только роль worker, заблокированных не показываем) ----
$workers = [];
foreach (db_all("SELECT u.id, u.display_name FROM hotel_members m JOIN users u ON u.id = m.user_id AND u.active
                 WHERE m.hotel_id = ? AND m.role = 'worker' AND m.active ORDER BY u.display_name ASC", [$hid]) as $w) {
    $workers[] = ['id' => (int)$w['id'], 'name' => $w['display_name']];
}

// ---- Номера: только объекты с числовым ключом (комнаты), сгруппированные по зданию и этажу ----
// Номера с незакрытой плановой задачей и проверенные сегодня (по времени отеля) в форму не попадают
// (busy и done_today — сколько скрыто). Номер — это здание + номер комнаты, даже если в объектах он записан
// дважды; повторная запись того же номера тоже не показывается.
$today = date('Y-m-d');
$busyKeys = $doneKeys = [];
foreach (db_all("SELECT DISTINCT a.building, a.asset_key, (t.status IN ('done', 'completed')) AS is_done
                 FROM maintenance_tasks t JOIN hotel_assets a ON a.id = t.asset_id
                 WHERE t.hotel_id = ? AND t.task_type = 'planned'
                   AND (t.status NOT IN ('done', 'completed') OR t.updated_at::date = ?::date)", [$hid, $today]) as $r) {
    $k = (string)$r['building'] . '|' . (string)$r['asset_key'];
    if ($r['is_done']) $doneKeys[$k] = true; else $busyKeys[$k] = true;
}

// Проверенные за последние 7 дней (но не сегодня): показываются с датой последней проверки,
// такой номер включают только после вопроса «Вы уверены?»
$lastKeys = [];
foreach (db_all("SELECT a.building, a.asset_key, MAX(t.updated_at::date) AS last_day
                 FROM maintenance_tasks t JOIN hotel_assets a ON a.id = t.asset_id
                 WHERE t.hotel_id = ? AND t.task_type = 'planned' AND t.status IN ('done', 'completed')
                   AND t.updated_at::date BETWEEN ?::date - 6 AND ?::date - 1
                 GROUP BY a.building, a.asset_key", [$hid, $today, $today]) as $r) {
    $lastKeys[(string)$r['building'] . '|' . (string)$r['asset_key']] = $r['last_day'];
}

$tree = [];
$seen = [];
$busy = $doneToday = 0;
foreach (db_all("SELECT id, building, floor, asset_key
                 FROM hotel_assets
                 WHERE hotel_id = ? AND asset_key ~ '^[0-9]{1,15}$'
                 ORDER BY building ASC, CASE WHEN floor ~ '^-?[0-9]{1,9}$' THEN floor::int END DESC NULLS LAST, asset_key::bigint ASC, id ASC", [$hid]) as $r) {
    $b = (string)($r['building'] ?? '');
    $f = (string)($r['floor'] ?? '');
    $key = $b . '|' . (string)$r['asset_key'];
    if (isset($seen[$key])) continue;
    $seen[$key] = true;
    if (isset($busyKeys[$key])) { $busy++; continue; }
    if (isset($doneKeys[$key])) { $doneToday++; continue; }
    $room = ['id' => (int)$r['id'], 'name' => $r['asset_key']];
    if (isset($lastKeys[$key])) $room['last'] = $lastKeys[$key];
    $tree[$b][$f][] = $room;
}

$buildings = [];
foreach ($tree as $bName => $floors) {
    $floorList = [];
    foreach ($floors as $fName => $rooms) {
        $floorList[] = ['name' => (string)$fName, 'rooms' => $rooms];
    }
    $buildings[] = ['name' => (string)$bName, 'floors' => $floorList];
}

echo json_encode(['success' => true, 'workers' => $workers, 'buildings' => $buildings, 'busy' => $busy, 'done_today' => $doneToday]);
exit;
