import { useState, useEffect, useRef } from 'react';
import './work.css';

// Тексты нового экрана исполнителя

const mediaSrc = (url) => (url.startsWith('/') || url.startsWith('blob:') || url.startsWith('http')) ? url : `/${url}`;
const normMedia = (item) => {
    const url = typeof item === 'string' ? item : (item?.url || '');
    const isVideo = (typeof item === 'object' && item?.type === 'video') || /\.(mp4|mov|avi|webm)$/i.test(url);
    const comment = (typeof item === 'object' && typeof item?.comment === 'string') ? item.comment.trim() : '';
    return { url: mediaSrc(url), isVideo, queued: typeof item === 'object' && !!item?.localId, comment };
};
const hasPhoto = (media) => (media || []).some(m => !normMedia(m).isVideo);

// «2026-10-16 13:05:00» -> «16.10 · 13:05»
const fmtStamp = (s) => {
    const m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(s || '');
    return m ? `${m[3]}.${m[2]} · ${m[4]}:${m[5]}` : (s || '');
};
const fmtDay = (ymd) => { const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(ymd || ''); return m ? `${m[3]}.${m[2]}` : (ymd || ''); };
const dayBefore = (ymd) => {
    const d = new Date(ymd + 'T12:00:00Z');
    if (isNaN(d)) return '';
    d.setUTCDate(d.getUTCDate() - 1);
    return d.toISOString().slice(0, 10);
};

const stop = (e) => e.stopPropagation();

// ---------- просмотр фото на весь экран ----------
export function PhotoViewer({ items, index, caption, t, onClose }) {
    const [i, setI] = useState(index || 0);
    const x0 = useRef(null);
    const n = items.length;
    const cur = normMedia(items[i] || '');
    useEffect(() => {
        const onKey = (e) => {
            if (e.key === 'Escape') onClose();
            if (e.key === 'ArrowRight') setI(v => (v + 1) % n);
            if (e.key === 'ArrowLeft') setI(v => (v + n - 1) % n);
        };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [n]);
    if (!n) return null;
    const rtl = document.documentElement.dir === 'rtl' || !!document.querySelector('.wk[dir="rtl"]');
    return (
        <div className="wk-viewer" role="dialog" aria-modal="true">
            <div className="wk-v-top">
                <span dir="ltr">{n > 1 ? `${i + 1} / ${n}` : ''}</span>
                <button type="button" aria-label={t.close} onClick={onClose}>×</button>
            </div>
            <div className="wk-v-img"
                onTouchStart={e => { x0.current = e.touches[0].clientX; }}
                onTouchEnd={e => {
                    if (x0.current === null || n < 2) return;
                    let dx = e.changedTouches[0].clientX - x0.current;
                    if (rtl) dx = -dx;
                    if (Math.abs(dx) > 40) setI(v => (v + (dx < 0 ? 1 : n - 1)) % n);
                    x0.current = null;
                }}>
                {cur.isVideo
                    ? <video key={cur.url} src={cur.url} controls autoPlay playsInline />
                    : <img src={cur.url} alt="" />}
                {n > 1 && <>
                    <button type="button" className="wk-v-nav prev" aria-label="‹" onClick={() => setI((i + n - 1) % n)}>‹</button>
                    <button type="button" className="wk-v-nav next" aria-label="›" onClick={() => setI((i + 1) % n)}>›</button>
                </>}
            </div>
            <div className="wk-v-cap">{caption}{cur.comment && <div className="wk-v-cmt">{cur.comment}</div>}</div>
        </div>
    );
}

// ---------- миниатюры ----------
function Photos({ items, caption, ctx, canDelete, onDelete, small }) {
    if (!items || items.length === 0) return null;
    return (
        <div className="wk-photos" onClick={stop}>
            {items.map((item, i) => {
                const m = normMedia(item);
                return (
                    <div key={i} className="wk-ph" style={small ? { width: 76, height: 76 } : undefined}
                        role="button" tabIndex={0} onClick={() => ctx.openViewer(items, i, caption)}>
                        {m.isVideo ? <><video src={m.url} muted playsInline preload="metadata" /><span className="play">▶</span></> : <img src={m.url} alt="" loading="lazy" />}
                        {m.queued && <span className="q" title={ctx.t.waiting}>⏳</span>}
                        {canDelete && canDelete(i) && (
                            <button type="button" className="del" aria-label="×" onClick={(e) => { e.stopPropagation(); onDelete(i); }}>×</button>
                        )}
                    </div>
                );
            })}
        </div>
    );
}

// ---------- фото с комментарием к каждому (плановые) ----------
function PhotoComments({ items, caption, ctx, onDelete, onComment }) {
    if (!items || items.length === 0) return null;
    return (
        <div className="wk-phc-list" onClick={stop}>
            {items.map((item, i) => {
                const m = normMedia(item);
                const val = (typeof item === 'object' && typeof item?.comment === 'string') ? item.comment : '';
                return (
                    <div key={i} className="wk-phc">
                        <div className="wk-ph" role="button" tabIndex={0} onClick={() => ctx.openViewer(items, i, caption)}>
                            {m.isVideo ? <><video src={m.url} muted playsInline preload="metadata" /><span className="play">▶</span></> : <img src={m.url} alt="" loading="lazy" />}
                            {m.queued && <span className="q" title={ctx.t.waiting}>⏳</span>}
                            <button type="button" className="del" aria-label="×" onClick={(e) => { e.stopPropagation(); onDelete(i); }}>×</button>
                        </div>
                        <textarea value={val} placeholder={ctx.t.phCmt} aria-label={ctx.t.phCmt}
                            onChange={e => onComment(i, e.target.value)} />
                    </div>
                );
            })}
        </div>
    );
}

// ---------- плюсик «Комментарий / фото» ----------
function Extra({ ctx, stateKey, notes, mediaCount, allowDisk }) {
    const [open, setOpen] = useState(!!notes);
    const t = ctx.t;
    return (
        <div onClick={stop} style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
            <button type="button" className={'wk-plus' + (open ? ' on' : '')} aria-expanded={open} onClick={() => setOpen(!open)}>
                <b aria-hidden="true" />{t.comment}
                {!open && (notes || mediaCount > 0) ? <small>{[notes ? '✎' : '', mediaCount > 0 ? `${mediaCount}` : ''].filter(Boolean).join(' · ')}</small> : null}
            </button>
            {open && (
                <div className="wk-extra">
                    <textarea value={notes || ''} placeholder={t.ph} onChange={e => ctx.onNotes(stateKey, e.target.value)} />
                    <div className="wk-extra-btns">
                        <button type="button" className="wk-addph" onClick={() => ctx.onCamera(stateKey)}><i className="wk-ico" />{t.addph}</button>
                        {allowDisk && <button type="button" className="wk-addph" style={{ flex: '0 1 auto' }} onClick={() => ctx.onDisk(stateKey)}>{t.disk}</button>}
                    </div>
                </div>
            )}
        </div>
    );
}

function Progress({ left, right, done, total }) {
    return (
        <div className="wk-prog">
            <div className="wk-prog-top"><span>{left}</span><span>{right}</span></div>
            <div className="wk-bar"><span style={{ width: `${total ? Math.round(done / total * 100) : 0}%` }} /></div>
        </div>
    );
}

// ---------- ЗАЯВКИ ----------
export function UrgentList({ ctx, list, top }) {
    const [openId, setOpenId] = useState(null);
    const t = ctx.t;
    return (
        <div className="wk-list grid">
            {top}
            {list.length === 0 && <div className="wk-none">{t.none}</div>}
            {list.map(task => {
                const st = ctx.taskState[task.id] || { notes: '', media: [] };
                const media = st.media || [];
                const own = new Set((task.media || []).map(m => normMedia(m).url));
                const open = openId === task.id;
                const place = task.location || task.asset_key || '—';
                const where = [task.building ? `${t.bld} ${task.building}` : '', task.floor ? `${task.floor} ${t.fl}` : ''].filter(Boolean).join(' · ');
                return (
                    <div key={task.id} className={'wk-tile u' + (open ? ' open' : '')} onClick={() => !open && setOpenId(task.id)}>
                        {open && (
                            <div className="wk-meta" onClick={() => setOpenId(null)} style={{ cursor: 'pointer' }}>
                                <span className="wk-urg">{t.urgent}</span>
                                <span>{fmtStamp(task.created_at)}</span>
                                {task.author_name && <span>{t.author}: {task.author_name}</span>}
                                {where && <span>{where}</span>}
                            </div>
                        )}
                        <div className="wk-row" onClick={() => open && setOpenId(null)} style={open ? { cursor: 'pointer' } : undefined}>
                            <div className="txt">
                                <div className="wk-place">{place}</div>
                                <div className="wk-task">{task.description}</div>
                            </div>
                            {!open && <button type="button" className="wk-done sm" disabled={ctx.closing}
                                onClick={(e) => { e.stopPropagation(); ctx.onClose(task.id, 'urgent'); }}>{t.done}</button>}
                        </div>
                        {open && (
                            <div className="wk-more">
                                <Photos items={media} caption={place} ctx={ctx}
                                    canDelete={(i) => !own.has(normMedia(media[i]).url)}
                                    onDelete={(i) => ctx.onDeleteMedia(task.id, i)} />
                                <Extra ctx={ctx} stateKey={task.id} notes={st.notes} mediaCount={media.length - own.size} />
                                <button type="button" className="wk-done lg" disabled={ctx.closing}
                                    onClick={() => ctx.onClose(task.id, 'urgent')}>{t.doneLg}</button>
                            </div>
                        )}
                    </div>
                );
            })}
        </div>
    );
}

// ---------- РЕГЛАМЕНТ ----------
export function RoutineList({ ctx, list, todayStr }) {
    const [openId, setOpenId] = useState(null);
    const t = ctx.t;
    const isActive = (task) => task.status !== 'done' || ctx.repeatIds.has(task.id);
    const active = list.filter(isActive).sort((a, b) => (b.requires_ocr ? 1 : 0) - (a.requires_ocr ? 1 : 0));
    const done = list.filter(x => !isActive(x));
    const doneCount = list.filter(x => x.status === 'done').length;
    const yesterday = dayBefore(todayStr);

    // Фото счётчика: сразу открываем плитку и камеру
    const shoot = (task) => { setOpenId(task.id); ctx.onCamera('r' + task.id); };

    return (
        <>
            <Progress total={list.length} done={doneCount}
                left={`${t.today}, ${fmtDay(todayStr)}`}
                right={<>{t.made} <b>{doneCount}</b> {t.of} {list.length}</>} />
            <div className="wk-list">
                {list.length === 0 && <div className="wk-none">{t.none}</div>}
                {active.map(task => {
                    const key = 'r' + task.id;
                    const st = ctx.taskState[key] || { notes: '', media: [] };
                    const media = st.media || [];
                    const open = openId === task.id;
                    const meter = !!task.requires_ocr;
                    const shot = meter && hasPhoto(media);
                    const repeat = ctx.repeatIds.has(task.id);
                    const lastLbl = task.last_date === yesterday ? t.yest : (task.last_date ? `${t.lastOn} ${fmtDay(task.last_date)}` : '');
                    return (
                        <div key={task.id} className={'wk-tile' + (meter ? ' meter' : '') + (open ? ' open' : '')} onClick={() => !open && setOpenId(task.id)}>
                            <div className="wk-row" onClick={() => open && setOpenId(null)} style={open ? { cursor: 'pointer' } : undefined}>
                                <div className="txt">
                                    <div className="wk-place">{task.description}</div>
                                    {meter && task.last_value != null && task.last_value !== '' && (
                                        <div className="wk-sub">{lastLbl}: <b><bdi>{task.last_value} {task.last_unit || ''}</bdi></b></div>
                                    )}
                                    {meter && shot && !open && <div className="wk-sub" style={{ color: 'var(--done)', fontWeight: 700 }}>✓ {t.photo}</div>}
                                </div>
                                {!open && (meter
                                    ? (shot
                                        ? <button type="button" className="wk-done sm" disabled={ctx.closing} onClick={(e) => { e.stopPropagation(); ctx.onClose(task.id, 'routine'); }}>{t.done}</button>
                                        : <button type="button" className="wk-done sm" onClick={(e) => { e.stopPropagation(); shoot(task); }}><i className="wk-ico" />{t.photo}</button>)
                                    : <button type="button" className="wk-done sm" disabled={ctx.closing} onClick={(e) => { e.stopPropagation(); ctx.onClose(task.id, 'routine'); }}>{t.done}</button>)}
                            </div>
                            {open && (
                                <div className="wk-more" onClick={stop}>
                                    {repeat && (
                                        <div className="wk-note">🔁 {t.repeatNote}
                                            <button type="button" onClick={() => { ctx.onCancelRepeat(task); setOpenId(null); }}>{t.cancel}</button>
                                        </div>
                                    )}
                                    {meter && !shot && (
                                        <button type="button" className="wk-cam" onClick={() => ctx.onCamera(key)}><i className="wk-ico" />{t.shoot}</button>
                                    )}
                                    {shot ? (
                                        <div className="wk-shot">
                                            <Photos items={media} caption={task.description} ctx={ctx} small
                                                canDelete={() => false} onDelete={(i) => ctx.onDeleteMedia(key, i)} />
                                            <div className="wk-shot-txt">
                                                <span>{t.shotOk}</span>
                                                <button type="button" className="wk-again" onClick={() => ctx.onRetake(key)}>{t.retake}</button>
                                            </div>
                                        </div>
                                    ) : (
                                        <Photos items={media} caption={task.description} ctx={ctx}
                                            canDelete={() => true} onDelete={(i) => ctx.onDeleteMedia(key, i)} />
                                    )}
                                    {(!meter || shot) && (
                                        <button type="button" className="wk-done lg" disabled={ctx.closing}
                                            onClick={() => ctx.onClose(task.id, 'routine')}>{meter ? t.ready : t.doneLg}</button>
                                    )}
                                    <Extra ctx={ctx} stateKey={key} notes={st.notes} mediaCount={media.length} allowDisk={meter} />
                                </div>
                            )}
                        </div>
                    );
                })}
                {done.length > 0 && <div className="wk-sec">{t.doneToday}</div>}
                {done.map(task => {
                    const val = task.ocr_value ? `${task.ocr_value} ${task.ocr_unit || ''}` : (task.requires_ocr ? t.valPhoto : '');
                    return (
                        <div key={task.id} className="wk-d">
                            <span className="nm">{task.description}</span>
                            <span className={'ok' + (task._queued ? ' q' : '')}>
                                {task._queued ? t.waiting : <>✓ {task.done_at || ''}{val ? <> · <bdi>{val}</bdi></> : null}</>}
                            </span>
                            {!task._queued && <button type="button" className="wk-again" onClick={() => { ctx.onRepeat(task); setOpenId(task.id); }}>{t.again}</button>}
                        </div>
                    );
                })}
            </div>
        </>
    );
}

// ---------- ПЛАНОВЫЕ ----------
const ICONS = { ok: '✓', defect: '!', fixed: '⇄', repaired: '🔧' };
const chkStatus = (item) => item.status || (item.done ? 'ok' : 'pending');

export function PlannedList({ ctx, list, top }) {
    const [openId, setOpenId] = useState(null);
    const [ask, setAsk] = useState(null);         // номер, который спрашиваем «убрать?»
    const [removing, setRemoving] = useState(null);
    const [askDup, setAskDup] = useState(false);
    const [dupBusy, setDupBusy] = useState(false);
    // Массовое удаление (руководитель): режим выбора номеров
    const [selMode, setSelMode] = useState(false);
    const [sel, setSel] = useState(() => new Set());
    const [askMany, setAskMany] = useState(false);
    const [manyBusy, setManyBusy] = useState(false);
    const toggleSel = (id) => setSel(prev => { const n = new Set(prev); n.has(id) ? n.delete(id) : n.add(id); return n; });
    const exitSel = () => { setSelMode(false); setSel(new Set()); };
    const doRemoveMany = async () => {
        setAskMany(false);
        setManyBusy(true);
        const ok = await ctx.onRemoveMany([...sel]);
        setManyBusy(false);
        if (ok) exitSel();
    };
    const t = ctx.t;
    // Один и тот же номер (здание + номер) в списке несколько раз
    const roomKey = (task) => `${task.building || ''}|${task.room_name || ''}`;
    const counts = {};
    list.forEach(task => { const k = roomKey(task); counts[k] = (counts[k] || 0) + 1; });
    const extra = Object.values(counts).reduce((a, n) => a + (n > 1 ? n - 1 : 0), 0);
    const doRemoveDup = async () => {
        setAskDup(false);
        setDupBusy(true);
        await ctx.onRemoveDuplicates();
        setDupBusy(false);
    };
    const doRemove = async () => {
        const task = ask;
        setAsk(null);
        setRemoving(task.id);
        const ok = await ctx.onRemovePlanned(task);
        setRemoving(null);
        if (ok) setOpenId(null);
    };
    return (
        <>
            {list.length > 0 && (
                <div className="wk-prog" style={{ flexDirection: 'row', justifyContent: 'space-between', alignItems: 'baseline', fontSize: 15, color: 'var(--ink-soft)' }}>
                    <span>{t.rooms}</span><span>{t.roomsLeft}: <b style={{ fontSize: 20, color: 'var(--ink)' }}>{list.length}</b></span>
                </div>
            )}
            <div className="wk-list grid">
                {top}
                {ctx.onRemoveMany && list.length > 0 && !selMode && (
                    <button type="button" className="wk-rm wk-dupall" onClick={() => { setOpenId(null); setSelMode(true); }}>{t.selBtn}</button>
                )}
                {selMode && (
                    <div className="wk-selbar">
                        <div className="wk-sub">{t.selHint}</div>
                        <div className="row">
                            <button type="button" onClick={() => setSel(sel.size === list.length ? new Set() : new Set(list.map(x => x.id)))}>
                                {sel.size === list.length ? t.selNone : t.selAll} (<bdi>{list.length}</bdi>)</button>
                            <button type="button" onClick={exitSel}>{t.cancel}</button>
                        </div>
                        <button type="button" className="del" disabled={!sel.size || manyBusy} onClick={() => setAskMany(true)}>
                            {manyBusy ? t.rmBusy : t.selDel} (<bdi>{sel.size}</bdi>)</button>
                    </div>
                )}
                {ctx.onRemoveDuplicates && extra > 0 && !selMode && (
                    <button type="button" className="wk-rm wk-dupall" disabled={dupBusy} onClick={() => setAskDup(true)}>
                        {dupBusy ? t.rmBusy : t.dupBtn} (<bdi>{extra}</bdi>)
                    </button>
                )}
                {list.length === 0 && <div className="wk-none">{t.none}</div>}
                {list.map(task => {
                    const st = ctx.taskState[task.id] || { notes: '', media: [], checklist: [] };
                    const chk = st.checklist || [];
                    const marked = chk.filter(i => chkStatus(i) !== 'pending').length;
                    const def = chk.some(i => chkStatus(i) === 'defect');
                    const left = chk.length - marked;
                    const open = openId === task.id;
                    const sub = [task.building ? `${t.bld} ${task.building}` : '', task.floor ? `${task.floor} ${t.fl}` : ''].filter(Boolean).join(' · ');
                    return (
                        <div key={task.id} className={'wk-tile room' + (def ? ' def' : '') + (open ? ' open' : '') + (selMode ? ' selmode' : '') + (sel.has(task.id) ? ' picked' : '')}
                            onClick={() => selMode ? toggleSel(task.id) : !open && setOpenId(task.id)}>
                            <div className="wk-row" onClick={() => open && setOpenId(null)} style={{ alignItems: 'flex-start', cursor: open ? 'pointer' : undefined }}>
                                <div className="txt">
                                    <div className="wk-place">{t.room} {task.room_name}</div>
                                    {sub && <div className="wk-sub">{sub}</div>}
                                    {counts[roomKey(task)] > 1 && <div className="wk-dup">{t.dupTag}</div>}
                                </div>
                                {selMode
                                    ? <span className={'wk-pick' + (sel.has(task.id) ? ' on' : '')}>{sel.has(task.id) ? '✓' : ''}</span>
                                    : <span className={'wk-chip' + (chk.length && marked === chk.length ? ' full' : def ? ' def' : '')}><bdi>{marked} / {chk.length}</bdi></span>}
                            </div>
                            {open && !selMode && (
                                <div className="wk-more" onClick={stop}>
                                    {left > 0 && <button type="button" className="wk-allok" onClick={() => ctx.onAllOk(task.id)}>{t.allok}</button>}
                                    <div className="wk-legend">
                                        {['ok', 'defect', 'fixed', 'repaired'].map(k => <span key={k}><b className={k}>{ICONS[k]}</b>{t['opt_' + k]}</span>)}
                                    </div>
                                    <div className="wk-rows">
                                        {chk.map(item => {
                                            const s = chkStatus(item);
                                            return (
                                                <div key={item.id} className={'wk-r1' + (s !== 'pending' ? ' s-' + s : '')}>
                                                    <div className="ln">
                                                        <span className="nm">{item.text}
                                                            {s !== 'pending' && item.by_name && item.by !== ctx.meId && <small className="wk-ci-by">{item.by_name}</small>}
                                                        </span>
                                                        {['ok', 'defect', 'fixed', 'repaired'].map(k => (
                                                            <button key={k} type="button" className={'ic ' + k + (s === k ? ' on' : '')} aria-pressed={s === k}
                                                                aria-label={t['opt_' + k]} title={t['opt_' + k]}
                                                                onClick={() => ctx.onChecklist(task.id, item.id, s === k ? 'pending' : k)}>{ICONS[k]}</button>
                                                        ))}
                                                    </div>
                                                    {s === 'repaired'
                                                        ? <RepairComment key={item.id + ':' + (item.comment || '')} t={t} item={item}
                                                            onSave={(v) => ctx.onChecklistComment(task.id, item.id, v)} />
                                                        : item.comment ? <div className="cm">{item.comment_tr || item.comment}</div> : null}
                                                </div>
                                            );
                                        })}
                                    </div>
                                    <PhotoComments items={st.media || []} caption={`${t.room} ${task.room_name}`} ctx={ctx}
                                        onDelete={(i) => ctx.onDeleteMedia(task.id, i)}
                                        onComment={(i, v) => ctx.onMediaComment(task.id, i, v)} />
                                    <Extra ctx={ctx} stateKey={task.id} notes={st.notes} mediaCount={(st.media || []).length} />
                                    <button type="button" className="wk-done lg" disabled={ctx.closing || left > 0}
                                        onClick={() => ctx.onClose(task.id, 'planned')}>{t.roomDone}</button>
                                    {left > 0 && <div className="wk-left">{t.left}: {left}</div>}
                                    {ctx.onRemovePlanned && (
                                        <button type="button" className="wk-rm" disabled={removing === task.id}
                                            onClick={() => setAsk(task)}>{removing === task.id ? t.rmBusy : t.rmRoom}</button>
                                    )}
                                </div>
                            )}
                        </div>
                    );
                })}
            </div>
            {ask && <RemoveRoomConfirm t={t} text={t.rmQ.replace('{room}', ask.room_name)} onCancel={() => setAsk(null)} onConfirm={doRemove} />}
            {askMany && <RemoveRoomConfirm t={t} yes={t.selDel} text={t.selQ.replace('{n}', sel.size)} onCancel={() => setAskMany(false)} onConfirm={doRemoveMany} />}
            {askDup && <RemoveRoomConfirm t={t} text={t.dupQ.replace('{n}', extra)} onCancel={() => setAskDup(false)} onConfirm={doRemoveDup} />}
        </>
    );
}

// Окно «Убрать номер … из плановой проверки?»: убирается только после «Убрать»;
// «Отмена», нажатие на фон или Esc — ничего не меняется
// Комментарий к пункту «Отремонтировано»: что сделали. Сохраняется, когда поле теряет фокус.
// В поле — исходный текст; если комментарий написан на другом языке, под полем перевод.
function RepairComment({ t, item, onSave }) {
    const [v, setV] = useState(item.comment || '');
    const save = () => { if (v.trim() !== String(item.comment || '').trim()) onSave(v.trim()); };
    return (
        <div className="wk-rcm">
            <textarea rows={1} value={v} placeholder={t.repairCmt} onChange={e => setV(e.target.value)} onBlur={save} />
            {item.comment_tr && v.trim() === String(item.comment || '').trim() && <div className="cm">{item.comment_tr}</div>}
        </div>
    );
}

export function RemoveRoomConfirm({ t, text, yes, onCancel, onConfirm }) {
    useEffect(() => {
        const onKey = (e) => { if (e.key === 'Escape') onCancel(); };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [onCancel]);
    return (
        <div className="wk-ask" onClick={onCancel}>
            <div className="wk-ask-box" role="dialog" aria-modal="true" onClick={stop}>
                <div className="wk-ask-q">{text}</div>
                <div className="wk-ask-btns">
                    <button type="button" autoFocus className="no" onClick={onCancel}>{t.cancel}</button>
                    <button type="button" className="yes" onClick={onConfirm}>{yes || t.rmYes}</button>
                </div>
            </div>
        </div>
    );
}
