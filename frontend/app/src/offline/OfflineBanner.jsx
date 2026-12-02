import { useEffect, useState, useRef } from 'react';
import Icon from '../components/mgr/Icon';
import { subscribe, flush, onSent, refreshCounts, retryFailed, askPersistentStorage, failedOps, discardOp } from './outbox';
import { uiText, dirOf } from '../i18n';

// Тексты без эмодзи: значок рисуется рядом одноцветным SVG

// Запускает отправку очереди (при старте, при появлении сети, при возврате в приложение, раз в 30 с)
// и сообщает о дошедших операциях через onDelivered.
export function useOutbox(userId, onDelivered) {
    const [st, setSt] = useState({ pending: 0, failed: 0, sending: false, offline: false });
    const cbRef = useRef(onDelivered);
    cbRef.current = onDelivered;

    useEffect(() => {
        if (!userId) return;
        askPersistentStorage();
        const unsub = subscribe(setSt);
        const unsent = onSent((op, data) => cbRef.current?.(op, data));
        const kick = () => flush(userId);
        const onVisible = () => { if (document.visibilityState === 'visible') kick(); };
        window.addEventListener('online', kick);
        document.addEventListener('visibilitychange', onVisible);
        const timer = setInterval(() => {
            if (document.visibilityState === 'visible') kick();
        }, 30000);
        refreshCounts(userId).then(kick);
        return () => {
            unsub();
            unsent();
            window.removeEventListener('online', kick);
            document.removeEventListener('visibilitychange', onVisible);
            clearInterval(timer);
        };
    }, [userId]);

    return st;
}

const pad2 = (n) => String(n).padStart(2, '0');
const fmtTime = (ms) => { const d = new Date(ms); return `${pad2(d.getDate())}.${pad2(d.getMonth() + 1)} ${pad2(d.getHours())}:${pad2(d.getMinutes())}`; };
const btnStyle = (bg, color) => ({ flex: 'none', minHeight: '38px', padding: '8px 12px', borderRadius: '9px', border: 0, background: bg, color, fontWeight: 700, cursor: 'pointer', fontSize: '14px', fontFamily: 'inherit', whiteSpace: 'nowrap' });

export default function OfflineBanner({ userId, lang, status }) {
    const t = uiText('offline', lang);
    // «Нет связи» показывает общая полоска сверху (pwa.js); здесь — что ждёт отправки
    const { pending, failed, sending } = status;
    const [open, setOpen] = useState(false);
    const [list, setList] = useState([]);
    useEffect(() => {
        if (!open || !userId) return;
        let alive = true;
        failedOps(userId).then((l) => { if (alive) setList(l); });
        return () => { alive = false; };
    }, [open, userId, failed, sending]);
    useEffect(() => { if (!failed) setOpen(false); }, [failed]);

    if (!pending && !failed) return null;
    const dir = dirOf(lang);
    const bad = failed > 0 && !sending;
    const why = (code) => t['e_' + code] || code || '—';
    const remove = async (op) => {
        if (!window.confirm(t.del_confirm)) return;
        await discardOp(userId, op.id);
        setList((l) => l.filter((o) => o.id !== op.id));
    };

    return (
        <div dir={dir} role="status" style={{
            marginTop: '10px', padding: '10px 12px', borderRadius: '12px',
            background: bad ? '#fdecea' : '#fef9c3', color: bad ? '#8f2a18' : '#713f12', fontSize: '15px', fontWeight: 700, lineHeight: 1.3, textAlign: 'start'
        }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: '8px', flexWrap: 'wrap' }}>
                <Icon name={sending ? 'refresh' : bad ? 'warn' : 'clock'} />
                <span style={{ flex: '1 1 auto', minWidth: 0 }}>
                    {sending ? t.sending : pending > 0 ? t.pending(pending) : ''}
                    {failed > 0 && <span style={{ color: '#a3301c', marginInlineStart: pending > 0 || sending ? '10px' : 0, whiteSpace: 'nowrap' }}>{t.failed(failed)}</span>}
                </span>
                {failed > 0 && (
                    <button type="button" onClick={() => setOpen((v) => !v)} style={btnStyle('#fff', '#8f2a18')}>
                        {open ? t.hide : t.details}
                    </button>
                )}
                {!sending && (
                    <button type="button" onClick={() => (failed > 0 ? retryFailed(userId) : flush(userId))} style={btnStyle('#2a5f96', '#fff')}>
                        {failed > 0 ? t.retry : t.send_now}
                    </button>
                )}
            </div>
            {open && list.length > 0 && (
                <div style={{ marginTop: '10px', display: 'flex', flexDirection: 'column', gap: '8px' }}>
                    {list.map((op) => {
                        const photos = (op.fileIds || []).length;
                        const taskNo = op.kind === 'close' && op.payload?.task_id ? `${t.k_task}${op.payload.task_id}` : '';
                        return (
                            <div key={op.id} style={{ background: '#fff', borderRadius: '10px', padding: '10px 12px', color: '#3b2a22', fontWeight: 400, display: 'flex', gap: '10px', alignItems: 'center' }}>
                                <div style={{ flex: '1 1 auto', minWidth: 0, overflowWrap: 'anywhere' }}>
                                    <div style={{ fontWeight: 700 }}>{t['k_' + op.kind] || op.kind}{op.label ? ': ' : ''}<bdi>{op.label}</bdi></div>
                                    <div style={{ fontSize: '13px', color: '#7d726a' }}>
                                        <bdi>{fmtTime(op.doneAt || op.createdAt)}</bdi>
                                        {taskNo && <> · <bdi>{taskNo}</bdi></>}
                                        {photos > 0 && <> · <bdi>{photos}</bdi> {t.photos}</>}
                                    </div>
                                    <div style={{ fontSize: '13px', color: '#a3301c' }}>{t.why}: {why(op.error)} <bdi style={{ color: '#9a8f87' }}>({op.error})</bdi></div>
                                </div>
                                <button type="button" onClick={() => remove(op)} style={btnStyle('#fdecea', '#a3301c')}>{t.del}</button>
                            </div>
                        );
                    })}
                </div>
            )}
        </div>
    );
}
