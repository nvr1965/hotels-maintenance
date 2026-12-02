<?php
/* Пункты проверки номера (room_checklist_dict) в плановых задачах.
 *
 * Обычный пункт проверяется во всех номерах, кроме тех, где его нет (room_hidden_checks: например
 * в номере для гостей с инвалидностью нет двери душевой). Пункт only_extra («дополнительный объект»:
 * джакузи, второй телевизор, занавеска для душа) проверяется только в номерах, которым он назначен
 * (room_extra_checks). Настраивается в админке → Объекты → номер. Порядок пунктов общий для всех
 * номеров отеля: room_checklist_dict.sort_order (стрелки в Справочниках).
 *
 * room_checks_sync() приводит незакрытые плановые задачи отеля к справочнику: новые пункты (и
 * назначенные номеру дополнительные объекты) появляются сразу, без пересоздания обхода; снятые
 * с номера пункты убираются, если по ним ещё ничего не отмечено. Закрытые задачи не трогаются.
 * Подключается из API (нужны db_* и sql_int_list из api.php).
 */
require_once __DIR__ . '/db.php';

/** SQL-условие «пункт d относится к задаче t» (d — room_checklist_dict, t — maintenance_tasks). */
function room_check_applies_sql(): string
{
    return "((NOT d.only_extra AND NOT EXISTS (SELECT 1 FROM room_hidden_checks h WHERE h.check_id = d.id AND h.asset_id = t.asset_id))
             OR (d.only_extra AND EXISTS (SELECT 1 FROM room_extra_checks x WHERE x.check_id = d.id AND x.asset_id = t.asset_id)))";
}

/** Дописать недостающие пункты в незакрытые плановые задачи отеля и убрать неотмеченные лишние. */
function room_checks_sync(int $hotelId): void
{
    $applies = room_check_applies_sql();
    $open = "t.hotel_id = ? AND t.task_type = 'planned' AND t.status NOT IN ('done', 'completed')";
    db_tx(function () use ($hotelId, $applies, $open) {
        // Два одновременных запроса не должны записать один пункт дважды
        db_exec("SELECT pg_advisory_xact_lock(?)", [crc32('room_checks') + $hotelId]);
        db_exec("INSERT INTO task_room_checks (task_id, check_id, status)
                 SELECT t.id, d.id, 'pending'
                   FROM maintenance_tasks t
                   JOIN room_checklist_dict d ON d.hotel_id = t.hotel_id
                  WHERE $open AND $applies
                    AND NOT EXISTS (SELECT 1 FROM task_room_checks c WHERE c.task_id = t.id AND c.check_id = d.id)", [$hotelId]);
        db_exec("DELETE FROM task_room_checks c
                  USING maintenance_tasks t, room_checklist_dict d
                  WHERE t.id = c.task_id AND d.id = c.check_id
                    AND $open AND c.status = 'pending' AND (c.comment = '{}'::jsonb OR c.comment IS NULL) AND NOT $applies", [$hotelId]);
    });
}

/** Пункты для новой плановой задачи $taskId: общие + дополнительные объекты её номера. */
function room_checks_fill_task(int $taskId): void
{
    db_exec("INSERT INTO task_room_checks (task_id, check_id, status)
             SELECT t.id, d.id, 'pending' FROM maintenance_tasks t
             JOIN room_checklist_dict d ON d.hotel_id = t.hotel_id
             WHERE t.id = ? AND " . room_check_applies_sql() . "
             ORDER BY d.sort_order, d.id", [$taskId]);
}

/**
 * Задачи целиком (задача, отметки чек-листа, исполнители) — в deleted_tasks_archive, затем удалить.
 * $where — дополнительное условие на maintenance_tasks (что можно удалять), проверяется под блокировкой.
 * Возвращает id удалённых задач. Файлы фото на диске не трогаются.
 */
function tasks_archive_and_delete(int $hotelId, array $ids, string $reason, int $byUserId, string $where): array
{
    $ids = array_values(array_filter(array_unique(array_map('intval', $ids)), fn($v) => $v > 0));
    if (!$ids) return [];
    return db_tx(function () use ($hotelId, $ids, $reason, $byUserId, $where) {
        $list = sql_int_list($ids);
        $tasks = db_exec("SELECT * FROM maintenance_tasks WHERE hotel_id = ? AND id IN ($list) AND ($where) FOR UPDATE", [$hotelId])->fetchAll();
        if (!$tasks) return [];
        $byTask = [];
        foreach ($tasks as $t) $byTask[(int)$t['id']] = ['task' => $t, 'checks' => [], 'workers' => []];
        $keep = sql_int_list(array_keys($byTask));
        foreach (db_exec("SELECT * FROM task_room_checks WHERE task_id IN ($keep)")->fetchAll() as $c) $byTask[(int)$c['task_id']]['checks'][] = $c;
        foreach (db_exec("SELECT * FROM task_workers WHERE task_id IN ($keep)")->fetchAll() as $w) $byTask[(int)$w['task_id']]['workers'][] = $w;
        foreach ($byTask as $tid => $data) {
            db_exec("INSERT INTO deleted_tasks_archive (hotel_id, task_id, deleted_by, reason, data) VALUES (?, ?, ?, ?, ?::jsonb)",
                [$hotelId, $tid, $byUserId, $reason, json_encode($data, JSON_UNESCAPED_UNICODE)]);
        }
        db_exec("DELETE FROM task_room_checks WHERE task_id IN ($keep)");
        db_exec("DELETE FROM task_workers WHERE task_id IN ($keep)");
        db_exec("DELETE FROM maintenance_tasks WHERE hotel_id = ? AND id IN ($keep)", [$hotelId]);
        return array_keys($byTask);
    });
}

/**
 * Повторы среди ВЫПОЛНЕННЫХ плановых задач отеля: один номер (здание + номер) закрыт несколько раз в задачах,
 * созданных в один день (номер случайно попал в обход дважды). В группе остаётся одна запись: где больше
 * отмеченных пунктов, потом больше фото, потом есть примечание, потом закрытая раньше.
 * @return array<int, array{keep:int, drop:int[], room:string, day:string}>
 */
function planned_done_duplicates(int $hotelId, string $from, string $to): array
{
    $rows = db_all("SELECT t.id, t.media, t.notes, t.updated_at, t.created_at::date AS day,
                           COALESCE(a.building, '') AS building, COALESCE(a.asset_key, '#' || t.asset_id) AS room,
                           (SELECT COUNT(*) FROM task_room_checks c WHERE c.task_id = t.id AND c.status <> 'pending') AS marked
                      FROM maintenance_tasks t
                      LEFT JOIN hotel_assets a ON a.id = t.asset_id
                     WHERE t.hotel_id = ? AND t.task_type = 'planned' AND t.status IN ('done', 'completed')
                       AND t.created_at::date BETWEEN ? AND ?
                     ORDER BY t.id ASC", [$hotelId, $from, $to]);
    $groups = [];
    foreach ($rows as $r) {
        $m = json_decode((string)($r['media'] ?? '[]'), true);
        $r['photos'] = is_array($m) ? count($m) : 0;
        $r['has_notes'] = trim((string)($r['notes'] ?? '')) !== '' ? 1 : 0;
        $groups[$r['building'] . '|' . $r['room'] . '|' . $r['day']][] = $r;
    }
    $out = [];
    foreach ($groups as $list) {
        if (count($list) < 2) continue;
        usort($list, fn($x, $y) =>
            ((int)$y['marked'] <=> (int)$x['marked'])
            ?: ($y['photos'] <=> $x['photos'])
            ?: ($y['has_notes'] <=> $x['has_notes'])
            ?: strcmp((string)$x['updated_at'], (string)$y['updated_at'])
            ?: ((int)$x['id'] <=> (int)$y['id']));
        $out[] = [
            'keep' => (int)$list[0]['id'],
            'drop' => array_map(fn($r) => (int)$r['id'], array_slice($list, 1)),
            'room' => ($list[0]['building'] !== '' ? $list[0]['building'] . ' / ' : '') . $list[0]['room'],
            'day'  => $list[0]['day'],
        ];
    }
    return $out;
}
