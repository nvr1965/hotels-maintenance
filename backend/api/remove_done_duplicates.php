<?php
/* Удалить повторы выполненных плановых задач за период (Отчёты → Плановые, руководитель).
 * POST {from, to, ids}: ids — повторы, которые руководитель видел в отчёте и подтвердил.
 * Удаляется только то, что и сейчас считается повтором (planned_done_duplicates); запись, которая
 * остаётся у номера, не удаляется никогда. Копия каждой задачи — в deleted_tasks_archive (done_duplicate).
 */
require_once __DIR__ . '/../core/api.php';
require_once __DIR__ . '/../core/room_checks.php';
$me = app_require(['head']);
$hid = $me['hotel_id'];
api_require_post();
$in = api_input();

$from = app_valid_date($in['from'] ?? null);
$to = app_valid_date($in['to'] ?? null);
if (!$from || !$to) api_fail('bad_date');
if ($from > $to) [$from, $to] = [$to, $from];
$asked = array_values(array_unique(array_filter(array_map('intval', is_array($in['ids'] ?? null) ? $in['ids'] : []))));
if (!$asked) api_fail('nothing_selected');

$allowed = [];
foreach (planned_done_duplicates($hid, $from, $to) as $g) foreach ($g['drop'] as $id) $allowed[$id] = true;
$ids = array_values(array_filter($asked, fn($id) => isset($allowed[$id])));

$removed = tasks_archive_and_delete($hid, $ids, 'done_duplicate', $me['id'],
    "task_type = 'planned' AND status IN ('done', 'completed')");
api_ok(['removed' => count($removed), 'removed_ids' => $removed]);
