import { useEffect, useState } from 'react';
import { CheckCircle2 } from 'lucide-react';
import { PublicShell } from '@/components/appointments/PublicShell';
import { SlotPicker } from '@/components/appointments/SlotPicker';
import { Button, Card, Input, Textarea } from '@/components/ui';
import { DateField, PhoneInput } from '@/components/form';
import { HttpError, http } from '@/lib/http';
import { useI18n } from '@/lib/i18n';
import { aptType, shiftDay } from '@/lib/appointments';
import type { AptType, DaySlots } from '@/types/appointments';

interface Page {
    lab: string;
    branch: { name: string; phone: string | null; address: string | null; city: string | null };
    types: AptType[];
    max_advance_days: number;
    min_notice_minutes: number;
    today: string;
    urls: { slots: string; submit: string };
}

/** Optional public booking page (signed link, off by default). Honeypot field `website` is hidden from people and left empty. */
export default function PublicBooking({ page }: { page: Page }) {
    const { t } = useI18n();
    const [type, setType] = useState<AptType>(page.types[0] ?? 'lab_visit');
    const [date, setDate] = useState(shiftDay(page.today, 1));
    const [day, setDay] = useState<DaySlots | null>(null);
    const [start, setStart] = useState('');
    const [name, setName] = useState('');
    const [phone, setPhone] = useState('');
    const [address, setAddress] = useState('');
    const [website, setWebsite] = useState('');
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [err, setErr] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [done, setDone] = useState<{ appointment_no: string; when?: string } | null>(null);

    useEffect(() => {
        const u = new URL(page.urls.slots);
        u.searchParams.set('type', type);
        u.searchParams.set('date', date);
        http<{ data: DaySlots }>('GET', u.toString())
            .then((r) => { setDay(r.data); setStart((c) => (r.data.slots.some((s) => s.start === c && s.open > 0) ? c : '')); })
            .catch((e) => { setDay(null); setErr(e instanceof HttpError ? e.message : null); });
    }, [type, date, page.urls.slots]);

    const submit = async () => {
        setBusy(true);
        setErr(null);
        setErrors({});
        try {
            const r = await http<{ data: { appointment_no: string; when?: string } }>('POST', page.urls.submit, { body: { type, date, slot_start: start, name, phone, ...(type === 'home_collection' ? { address } : {}), website } });
            setDone(r.data);
        } catch (e) {
            if (e instanceof HttpError) { setErrors(e.firstErrors); setErr(Object.keys(e.errors).length ? null : e.message); } else setErr(t('common.loadError'));
        } finally {
            setBusy(false);
        }
    };

    if (done) {
        return (
            <PublicShell title={t('pub.bookTitle')} lab={page.lab}>
                <Card className="p-6 text-center" data-testid="public-booked">
                    <CheckCircle2 className="mx-auto size-10 text-success" aria-hidden />
                    <h1 className="mt-3 text-xl font-semibold text-ink">{t('pub.requested')}</h1>
                    <p className="mt-1 text-[14px] text-ink-2">{done.when}</p>
                    <p className="ltr-iso mt-1 text-[13px] text-ink-3">{done.appointment_no}</p>
                    <p className="mt-3 text-[13px] text-ink-2">{t('pub.requestedDesc')}</p>
                </Card>
            </PublicShell>
        );
    }
    return (
        <PublicShell title={t('pub.bookTitle')} lab={page.lab} width="max-w-[560px]">
            <Card className="p-6" data-testid="public-booking">
                <p className="text-[13px] text-ink-3">{page.lab} · {page.branch.name}</p>
                <h1 className="mt-1 text-xl font-semibold tracking-tight text-ink">{t('pub.bookTitle')}</h1>
                <form className="mt-5 flex flex-col gap-4" onSubmit={(e) => { e.preventDefault(); void submit(); }}>
                    {page.types.length > 1 ? (
                        <div role="radiogroup" aria-label={t('apt.col.type')} className="flex gap-2">
                            {page.types.map((x) => <button key={x} type="button" role="radio" aria-checked={type === x} onClick={() => { setType(x); setStart(''); }} className={`h-9 rounded-full px-4 text-[13px] font-medium ${type === x ? 'bg-accent-solid text-white' : 'bg-surface text-ink-2 ring-1 ring-line'}`}>{aptType(x)}</button>)}
                        </div>
                    ) : null}
                    <DateField label={t('apt.field.date')} value={date} onChange={(v) => { setDate(v); setStart(''); }} min={page.today} max={shiftDay(page.today, page.max_advance_days)} />
                    <SlotPicker label={t('apt.field.slot')} slots={day?.slots ?? []} value={start} onChange={setStart} closed={day?.closed} />
                    {errors.slot_start ? <p role="alert" className="text-xs text-danger">{errors.slot_start}</p> : null}
                    <Input label={t('patient.name')} value={name} onChange={(e) => setName(e.target.value)} error={errors.name} required autoComplete="name" />
                    <PhoneInput label={t('patient.phone')} value={phone} onChange={setPhone} error={errors.phone} required />
                    {type === 'home_collection' ? <Textarea label={t('apt.field.address')} value={address} onChange={(e) => setAddress(e.target.value)} error={errors.address} rows={2} required /> : null}
                    <div aria-hidden className="absolute -start-[9999px] h-0 w-0 overflow-hidden"><label>Website<input tabIndex={-1} autoComplete="off" value={website} onChange={(e) => setWebsite(e.target.value)} name="website" /></label></div>
                    {err ? <p role="alert" className="text-[14px] text-danger" data-testid="public-error">{err}</p> : null}
                    <Button variant="primary" size="lg" type="submit" loading={busy} disabled={start === '' || name.trim().length < 2 || phone.length < 7} data-testid="public-submit">{t('pub.request')}</Button>
                    <p className="text-xs text-ink-3">{t('pub.privacy')}</p>
                </form>
            </Card>
        </PublicShell>
    );
}
