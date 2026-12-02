<?php
/* Убрать повторы в плановой проверке: один и тот же номер (здание + номер) стоит в списке несколько раз.
 * Из каждой группы остаётся одна незакрытая задача — с наибольшим числом отметок, при равенстве созданная раньше.
 * Остальные копируются в deleted_tasks_archive (planned_duplicate) и удаляются. Закрытые не трогаем.
 * Руководитель и исполнитель (администратор отеля — всегда).
 */
require_once __DIR__ . '/../core/api.php';
require_once __DIR__ . '/../core/room_checks.php';
$me = app_require(['head', 'worker']);
$hid = $me['hotel_id'];
api_require_post();

$rows = db_all("SELECT t.id, COALESCE(a.building, '') AS building, COALESCE(a.asset_key, '#' || t.asset_id) AS room,
                       (SELECT COUNT(*) FROM task_room_checks c WHERE c.task_id = t.id AND c.status <> 'pending') AS marked
                  FROM maintenance_tasks t
                  LEFT JOIN hotel_assets a ON a.id = t.asset_id
                 WHERE t.hotel_id = ? AND t.task_type = 'planned' AND t.status NOT IN ('done', 'completed')
                 ORDER BY t.id ASC", [$hid]);
$groups = [];
foreach ($rows as $r) $groups[$r['building'] . '|' . $r['room']][] = $r;

$drop = [];
$rooms = [];
foreach ($groups as $list) {
    if (count($list) < 2) continue;
    usort($list, fn($x, $y) => ((int)$y['marked'] <=> (int)$x['marked']) ?: ((int)$x['id'] <=> (int)$y['id']));
    $rooms[] = $list[0]['room'];
    foreach (array_slice($list, 1) as $r) $drop[] = (int)$r['id'];
}
$removed = tasks_archive_and_delete($hid, $drop, 'planned_duplicate', $me['id'],
    "task_type = 'planned' AND status NOT IN ('done', 'completed')");
api_ok(['removed' => count($removed), 'removed_ids' => $removed, 'rooms' => $rooms]);
