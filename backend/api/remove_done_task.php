<?php
/* Удалить одну ошибочно занесённую ВЫПОЛНЕННУЮ плановую проверку (Отчёты → Плановые, руководитель).
 * POST {id}. Задача целиком копируется в deleted_tasks_archive (done_mistake). Файлы фото не удаляются.
 */
require_once __DIR__ . '/../core/api.php';
require_once __DIR__ . '/../core/room_checks.php';
$me = app_require(['head']);
api_require_post();

$id = (int)(api_input()['id'] ?? 0);
if ($id <= 0) api_fail('invalid_input');

$removed = tasks_archive_and_delete($me['hotel_id'], [$id], 'done_mistake', $me['id'],
    "task_type = 'planned' AND status IN ('done', 'completed')");
if (!$removed) api_fail('not_found');
api_ok(['removed' => $id]);
