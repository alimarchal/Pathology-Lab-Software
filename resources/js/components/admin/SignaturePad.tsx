import { useCallback, useEffect, useRef, useState } from 'react';
import { Eraser } from 'lucide-react';
import { Button } from '@/components/ui';

/**
 * Draw a signature with a finger, stylus or mouse. Pointer events cover touch and mouse; the canvas never scrolls the page while drawing
 * (touch-action: none). Exports a transparent 600x250 PNG, ready for the signature upload endpoint.
 */
export function SignaturePad({ label, clearLabel, useLabel, onUse, busy }: { label: string; clearLabel: string; useLabel: string; onUse: (png: Blob) => void; busy?: boolean }) {
    const ref = useRef<HTMLCanvasElement>(null);
    const drawing = useRef(false);
    const [dirty, setDirty] = useState(false);

    const ctx = () => ref.current?.getContext('2d') ?? null;
    useEffect(() => {
        const c = ctx();
        if (!c) return;
        c.lineWidth = 4; c.lineCap = 'round'; c.lineJoin = 'round'; c.strokeStyle = '#111c4e';
    }, []);

    const pos = (e: React.PointerEvent<HTMLCanvasElement>) => {
        const r = e.currentTarget.getBoundingClientRect();
        return { x: ((e.clientX - r.left) / r.width) * e.currentTarget.width, y: ((e.clientY - r.top) / r.height) * e.currentTarget.height };
    };
    const down = (e: React.PointerEvent<HTMLCanvasElement>) => {
        const c = ctx(); if (!c) return;
        e.currentTarget.setPointerCapture(e.pointerId);
        drawing.current = true;
        const p = pos(e); c.beginPath(); c.moveTo(p.x, p.y); c.lineTo(p.x + 0.1, p.y + 0.1); c.stroke(); setDirty(true);
    };
    const move = (e: React.PointerEvent<HTMLCanvasElement>) => {
        if (!drawing.current) return;
        const c = ctx(); if (!c) return;
        const p = pos(e); c.lineTo(p.x, p.y); c.stroke();
    };
    const up = () => { drawing.current = false; };
    const clear = useCallback(() => { const c = ctx(); if (c && ref.current) c.clearRect(0, 0, ref.current.width, ref.current.height); setDirty(false); }, []);
    const use = () => ref.current?.toBlob((b) => { if (b) onUse(b); }, 'image/png');

    return (
        <div className="flex flex-col gap-2">
            <canvas
                ref={ref} width={600} height={250} role="img" aria-label={label}
                className="aspect-[12/5] w-full touch-none rounded-lg border border-dashed border-[var(--border)] bg-white"
                onPointerDown={down} onPointerMove={move} onPointerUp={up} onPointerCancel={up} onPointerLeave={up}
            />
            <div className="flex flex-wrap gap-2">
                <Button size="sm" icon={<Eraser className="size-4" aria-hidden />} onClick={clear} disabled={!dirty}>{clearLabel}</Button>
                <Button size="sm" variant="primary" onClick={use} disabled={!dirty} loading={busy}>{useLabel}</Button>
            </div>
        </div>
    );
}
