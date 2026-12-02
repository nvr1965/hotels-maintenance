<?php
/* Отметки пунктов чек-листа плановой проверки — сразу на сервер, чтобы все, кто работает в этом номере,
 * видели их (WorkerDashboard подтягивает список каждые несколько секунд).
 * POST {marks: [{task_id, check_id, status, comment?}]}; status: pending | ok | defect | fixed | repaired.
 * Только незакрытые плановые задачи своего отеля. Кто отметил — из сессии.
 * Комментарий хранится на языке автора, коллегам и в отчёте показывается в переводе.
 */
require_once __DIR__ . '/../core/api.php';
$me = app_require();
$hid = $me['hotel_id'];
api_require_post();

$marks = is_array(api_input()['marks'] ?? null) ? array_slice(api_input()['marks'], 0, 200) : [];
$lang = app_normalize_lang($me['lang'] ?? 'en');
$allowed = ['pending', 'ok', 'defect', 'fixed', 'repaired'];
$open = "AND EXISTS (SELECT 1 FROM maintenance_tasks t WHERE t.id = c.task_id AND t.hotel_id = ?
                     AND t.task_type = 'planned' AND t.status NOT IN ('done', 'completed'))";
$saved = 0;
$newComments = [];
foreach ($marks as $m) {
    if (!is_array($m)) continue;
    $taskId = (int)($m['task_id'] ?? 0);
    $checkId = (int)($m['check_id'] ?? 0);
    $status = (string)($m['status'] ?? '');
    if ($taskId <= 0 || $checkId <= 0 || !in_array($status, $allowed, true)) continue;
    $n = db_exec("UPDATE task_room_checks c SET status = ?, marked_by = CASE WHEN ? = 'pending' THEN NULL ELSE ?::int END, marked_at = now()
                  WHERE c.task_id = ? AND c.check_id = ? $open",
        [$status, $status, $me['id'], $taskId, $checkId, $hid])->rowCount();
    if (array_key_exists('comment', $m) && (is_string($m['comment']) || $m['comment'] === null)) {
        $cmt = $m['comment'] === null ? '' : mb_substr(trim($m['comment']), 0, 1000);
        // Комментарий тот же — перевод не сбрасываем
        db_exec("UPDATE task_room_checks c SET comment = ?, comment_lang = ?
                 WHERE c.task_id = ? AND c.check_id = ? AND COALESCE(c.comment ->> COALESCE(c.comment_lang, ''), '') IS DISTINCT FROM ? $open",
            [$cmt === '' ? [] : [$lang => $cmt], $cmt === '' ? null : $lang, $taskId, $checkId, $cmt, $hid]);
        if ($cmt !== '') $newComments[] = ['task_id' => $taskId, 'check_id' => $checkId];
    }
    if ($n) $saved++;
}
if (!$newComments) api_ok(['saved' => $saved]);

// Сначала ответ телефону, потом перевод новых комментариев на языки отеля, чтобы коллеги и отчёт
// видели их на своём языке без ожидания переводчика
api_ok_then(['saved' => $saved], function () use ($newComments, $me) {
    $langs = app_hotel_langs($me['hotel']);
    foreach ($newComments as $c) {
        $row = db_one("SELECT id, comment, comment_lang FROM task_room_checks WHERE task_id = ? AND check_id = ?", [$c['task_id'], $c['check_id']]);
        if (!$row) continue;
        $map = i18n_complete(db_json($row['comment']), $langs, $row['comment_lang']);
        db_exec("UPDATE task_room_checks SET comment = ? WHERE id = ?", [$map, $row['id']]);
    }
});
