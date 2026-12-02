<?php
/* Убрать номер из плановой проверки, если он попал туда по ошибке (Работа → Плановые → номер).
 * Руководитель и исполнитель (администратор отеля — всегда). POST {task_id}.
 * Удаляется только незакрытая плановая задача; копия — в deleted_tasks_archive (planned_mistake).
 */
require_once __DIR__ . '/../core/api.php';
require_once __DIR__ . '/../core/room_checks.php';
$me = app_require(['head', 'worker']);
$hid = $me['hotel_id'];
api_require_post();

$taskId = (int)(api_input()['task_id'] ?? 0);
if ($taskId <= 0) api_fail('task_id_required');

$row = db_one("SELECT task_type, status FROM maintenance_tasks WHERE id = ? AND hotel_id = ?", [$taskId, $hid]);
// Уже нет (убрал кто-то другой) — для интерфейса это успех, номер просто исчезнет из списка
if (!$row) api_ok(['already' => true]);
if (strtolower(trim((string)$row['task_type'])) !== 'planned') api_fail('not_planned');
if (in_array($row['status'], ['done', 'completed'], true)) api_fail('already_done');

tasks_archive_and_delete($hid, [$taskId], 'planned_mistake', $me['id'], "task_type = 'planned' AND status NOT IN ('done', 'completed')");
api_ok();
