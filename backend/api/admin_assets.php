<?php
/* Админка → Объекты (таблица hotel_assets): номера и прочие объекты текущего отеля по корпусам и этажам.
 * Номер = asset_key из одних цифр; другой объект = английский ключ из справочника названий
 * (asset_dictionary.term_key), название на языке берётся оттуда.
 *
 * GET  ?action=list&lang=xx
 * POST ?action=save      {id?, building, floor, asset_key, facility?: {key?, name?, icon?}}
 *                        facility — зона отеля (ресторан, бар, бассейн…): key из каталога или своё name;
 *                        название заводится в справочнике как зона, asset_key берётся оттуда
 *                        extras?: [check_id] — дополнительные объекты номера (пункты чек-листа only_extra: джакузи, второй телевизор)
 *                        hidden?: [check_id] — стандартные пункты, которых в номере нет (дверь душевой в номере для гостей с инвалидностью)
 * POST ?action=delete    {id, force?}
 * POST ?action=generate  {building, floor, from, to}   — номера с from по to, существующие пропускаются
 */
require_once __DIR__ . '/../core/admin.php';
require_once __DIR__ . '/../core/room_checks.php';
$me = admin_require();
$hid = $me['hotel_id'];

$action = $_GET['action'] ?? 'list';
if ($action !== 'list') api_require_post();

function asset_load(int $id): ?array
{
    global $hid;
    return admin_fetch_one("SELECT * FROM hotel_assets WHERE id = ? AND hotel_id = ?", [$id, $hid]);
}

function asset_usage(int $id): int
{
    global $hid;
    return admin_count("SELECT COUNT(*) FROM maintenance_tasks WHERE asset_id = ? AND hotel_id = ?", [$id, $hid]);
}

function asset_exists(string $building, string $floor, string $key, int $exceptId = 0): bool
{
    global $hid;
    return admin_count("SELECT COUNT(*) FROM hotel_assets
                        WHERE hotel_id = ? AND COALESCE(building, '') = ? AND COALESCE(floor, '') = ? AND asset_key = ? AND id <> ?",
        [$hid, $building, $floor, $key, $exceptId]) > 0;
}

if ($action === 'list') {
    $lang = api_lang($me);
    $usage = db_exec("SELECT asset_id, COUNT(*) FROM maintenance_tasks WHERE hotel_id = ? AND asset_id IS NOT NULL GROUP BY asset_id", [$hid])
        ->fetchAll(PDO::FETCH_KEY_PAIR);
    $items = [];
    foreach (admin_fetch_all("SELECT a.id, a.building, a.floor, a.asset_key, d.names, d.kind, d.icon
                              FROM hotel_assets a
                              LEFT JOIN asset_dictionary d ON d.hotel_id = a.hotel_id AND d.term_key = a.asset_key
                              WHERE a.hotel_id = ?
                              ORDER BY a.building, CASE WHEN a.floor ~ '^-?[0-9]+$' THEN a.floor::int END, a.floor,
                                       (a.asset_key ~ '^[0-9]+$'),
                                       CASE WHEN a.asset_key ~ '^[0-9]+$' THEN a.asset_key::bigint END, a.asset_key", [$hid]) as $r) {
        $items[] = [
            'id' => (int)$r['id'],
            'building' => (string)($r['building'] ?? ''),
            'floor' => (string)($r['floor'] ?? ''),
            'asset_key' => (string)$r['asset_key'],
            'name' => ($r['names'] !== null ? i18n_pick($r['names'], $lang) : '') ?: (string)$r['asset_key'],
            'is_room' => preg_match('/^[0-9]+$/', (string)$r['asset_key']) ? 1 : 0,
            'is_facility' => $r['kind'] === 'facility' ? 1 : 0,
            'icon' => $r['kind'] === 'facility' ? ($r['icon'] ?: '📍') : null,
            'usage' => (int)($usage[$r['id']] ?? 0),
            'extras' => [],
            'hidden' => [],
        ];
    }
    // Пункты чек-листа: дополнительные объекты и стандартные; что назначено каждому номеру и чего в нём нет
    $extraItems = $stdItems = [];
    foreach (admin_fetch_all("SELECT id, names, only_extra FROM room_checklist_dict WHERE hotel_id = ? ORDER BY sort_order, id", [$hid]) as $x) {
        $row = ['id' => (int)$x['id'], 'name' => i18n_pick($x['names'], $lang) ?: '#' . $x['id']];
        if ($x['only_extra']) $extraItems[] = $row; else $stdItems[] = $row;
    }
    $byAsset = $hiddenBy = [];
    foreach (admin_fetch_all("SELECT x.asset_id, x.check_id FROM room_extra_checks x JOIN hotel_assets a ON a.id = x.asset_id WHERE a.hotel_id = ?", [$hid]) as $x) {
        $byAsset[(int)$x['asset_id']][] = (int)$x['check_id'];
    }
    foreach (admin_fetch_all("SELECT h.asset_id, h.check_id FROM room_hidden_checks h JOIN hotel_assets a ON a.id = h.asset_id WHERE a.hotel_id = ?", [$hid]) as $x) {
        $hiddenBy[(int)$x['asset_id']][] = (int)$x['check_id'];
    }
    foreach ($items as &$it) {
        $it['extras'] = $byAsset[$it['id']] ?? [];
        $it['hidden'] = $hiddenBy[$it['id']] ?? [];
    }
    unset($it);
    $terms = [];
    foreach (admin_fetch_all("SELECT term_key, names, kind, icon FROM asset_dictionary WHERE hotel_id = ?", [$hid]) as $t) {
        $terms[] = ['key' => $t['term_key'], 'name' => i18n_pick($t['names'], $lang) ?: $t['term_key'],
                    'is_facility' => $t['kind'] === 'facility' ? 1 : 0, 'icon' => $t['kind'] === 'facility' ? ($t['icon'] ?: '📍') : null];
    }
    usort($terms, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
    admin_ok(['items' => $items, 'terms' => $terms, 'catalog' => facility_catalog($lang), 'icons' => FACILITY_ICONS,
              'extra_items' => $extraItems, 'std_items' => $stdItems]);
}

$in = admin_input();
$clean = fn($v) => trim(preg_replace('/\s+/u', ' ', (string)$v));

if ($action === 'save') {
    $id = (int)($in['id'] ?? 0);
    $building = $clean($in['building'] ?? '');
    $floor = $clean($in['floor'] ?? '');
    $key = $clean($in['asset_key'] ?? '');
    $fac = is_array($in['facility'] ?? null) ? $in['facility'] : null;
    $newTerm = false;
    if ($fac) {
        $icon = facility_icon($fac['icon'] ?? null);
        $cat = facility_find((string)($fac['key'] ?? ''));
        if ($cat) {
            $key = $cat['key'];
            $names = $cat['names'];
            $icon = $icon ?? $cat['icon'];
        } else {
            $name = clean_text($fac['name'] ?? '', 80);
            $key = (string)($fac['key'] ?? '');
            $existing = $key !== '' ? db_one("SELECT names FROM asset_dictionary WHERE hotel_id = ? AND term_key = ?", [$hid, $key]) : null;
            if ($existing) {
                $names = db_json($existing['names']);
            } else {
                if ($name === '') admin_fail('key_required');
                $src = app_normalize_lang($me['lang']);
                $names = i18n_complete([$src => $name], ['en'], $src);
                $key = $names['en'] ?? $name;
            }
        }
        if (preg_match('/^[0-9]+$/', $key)) admin_fail('bad_facility');
        $newTerm = !db_value("SELECT 1 FROM asset_dictionary WHERE hotel_id = ? AND term_key = ?", [$hid, $key]);
        facility_ensure($hid, $key, $names, $icon ?? '📍');
        if ($icon !== null) db_exec("UPDATE asset_dictionary SET icon = ? WHERE hotel_id = ? AND term_key = ?", [$icon, $hid, $key]);
    }
    if ($key === '') admin_fail('key_required');
    if (asset_exists($building, $floor, $key, $id)) admin_fail('asset_exists');

    // Дополнительные объекты номера и стандартные пункты, которых в нём нет: список заменяется целиком (только у номеров).
    // Незакрытые плановые задачи номера получают (или теряют) эти пункты сразу.
    $saveExtras = function (int $assetId) use ($in, $key, $me, $hid) {
        $changed = false;
        foreach ([['extras', 'room_extra_checks', true], ['hidden', 'room_hidden_checks', false]] as [$field, $table, $extraFlag]) {
            if (!array_key_exists($field, $in)) continue;
            $want = preg_match('/^[0-9]+$/', $key) && is_array($in[$field])
                ? array_values(array_unique(array_filter(array_map('intval', $in[$field])))) : [];
            $had = array_map('intval', array_column(admin_fetch_all("SELECT check_id FROM $table WHERE asset_id = ?", [$assetId]), 'check_id'));
            sort($had);
            sort($want);
            if ($had === $want) continue;
            admin_exec("DELETE FROM $table WHERE asset_id = ?", [$assetId]);
            foreach ($want as $cid) {
                admin_exec("INSERT INTO $table (asset_id, check_id)
                            SELECT ?, id FROM room_checklist_dict WHERE id = ? AND hotel_id = ? AND only_extra = ?
                            ON CONFLICT DO NOTHING", [$assetId, $cid, $hid, $extraFlag]);
            }
            admin_audit($me, 'update', $table, $assetId, ['checks' => $had], ['checks' => $want]);
            $changed = true;
        }
        if ($changed) {
            try { room_checks_sync($hid); } catch (Throwable $e) { error_log('hotels: room_checks sync: ' . $e->getMessage()); }
        }
    };

    if ($id === 0) {
        $newId = (int)db_value("INSERT INTO hotel_assets (hotel_id, building, floor, asset_key) VALUES (?, ?, ?, ?) RETURNING id",
            [$hid, $building, $floor, $key]);
        admin_audit($me, 'insert', 'hotel_assets', $newId, null, asset_load($newId));
        $saveExtras($newId);
        // Новое название зоны дописывается на остальные языки отеля уже после ответа
        if ($newTerm) api_ok_then(['id' => $newId], fn() => i18n_fill_hotel($hid, app_hotel_langs($me['hotel'])));
        admin_ok(['id' => $newId]);
    }
    $before = asset_load($id);
    if (!$before) admin_fail('not_found');
    admin_exec("UPDATE hotel_assets SET building = ?, floor = ?, asset_key = ? WHERE id = ? AND hotel_id = ?", [$building, $floor, $key, $id, $hid]);
    admin_audit($me, 'update', 'hotel_assets', $id, $before, asset_load($id));
    $saveExtras($id);
    if ($newTerm) api_ok_then([], fn() => i18n_fill_hotel($hid, app_hotel_langs($me['hotel'])));
    admin_ok();
}

if ($action === 'delete') {
    $id = (int)($in['id'] ?? 0);
    $before = asset_load($id);
    if (!$before) admin_fail('not_found');
    $usage = asset_usage($id);
    if ($usage > 0 && empty($in['force'])) admin_fail('in_use', ['usage' => $usage]);
    admin_exec("DELETE FROM hotel_assets WHERE id = ? AND hotel_id = ?", [$id, $hid]);
    admin_exec("DELETE FROM room_extra_checks WHERE asset_id = ?", [$id]);
    admin_exec("DELETE FROM room_hidden_checks WHERE asset_id = ?", [$id]);
    admin_audit($me, 'delete', 'hotel_assets', $id, $before, null);
    admin_ok();
}

if ($action === 'generate') {
    $building = $clean($in['building'] ?? '');
    $floor = $clean($in['floor'] ?? '');
    $from = (int)($in['from'] ?? 0);
    $to = (int)($in['to'] ?? 0);
    if ($from <= 0 || $to < $from) admin_fail('bad_range');
    if ($to - $from > 300) admin_fail('range_too_big');

    $added = [];
    $skipped = 0;
    for ($n = $from; $n <= $to; $n++) {
        $key = (string)$n;
        // Номер уникален в корпусе (этаж мог быть записан иначе)
        if (admin_count("SELECT COUNT(*) FROM hotel_assets WHERE hotel_id = ? AND COALESCE(building, '') = ? AND asset_key = ?", [$hid, $building, $key]) > 0) {
            $skipped++;
            continue;
        }
        $added[] = (int)db_value("INSERT INTO hotel_assets (hotel_id, building, floor, asset_key) VALUES (?, ?, ?, ?) RETURNING id",
            [$hid, $building, $floor, $key]);
    }
    if ($added) {
        admin_audit($me, 'generate', 'hotel_assets', "$building/$floor/$from-$to", null,
            ['building' => $building, 'floor' => $floor, 'from' => $from, 'to' => $to, 'ids' => $added]);
    }
    admin_ok(['added' => count($added), 'skipped' => $skipped]);
}

admin_fail('bad_action');
