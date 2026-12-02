<?php
/* Массово убрать ошибочные плановые задачи (Работа → Плановые → «Выбрать задачи для удаления»).
 * Только руководитель и администратор отеля. POST {ids: [task_id, …]}, не больше 500 за раз.
 * Удаляются только незакрытые плановые задачи; каждая целиком копируется в deleted_tasks_archive (planned_mistake).
 */
require_once __DIR__ . '/../core/api.php';
require_once __DIR__ . '/../core/room_checks.php';
$me = app_require(['head']);
api_require_post();

$ids = is_array(api_input()['ids'] ?? null) ? array_slice(api_input()['ids'], 0, 500) : [];
$ids = array_values(array_filter(array_map('intval', $ids), fn($v) => $v > 0));
if (!$ids) api_fail('nothing_selected');

$removed = tasks_archive_and_delete($me['hotel_id'], $ids, 'planned_mistake', $me['id'],
    "task_type = 'planned' AND status NOT IN ('done', 'completed')");
api_ok(['removed' => count($removed), 'removed_ids' => $removed]);
