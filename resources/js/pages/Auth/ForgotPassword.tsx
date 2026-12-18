import { type FormEvent } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { Button, Input } from '@/components/ui';

export default function ForgotPassword() {
    const { flash } = usePage<{ flash?: { success?: string } }>().props;
    const { data, setData, post, processing, errors } = useForm({ email: '' });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        post('/forgot-password');
    };

    return (
        <div className="relative grid min-h-screen place-items-center px-4">
            <Head title="Forgot password" />
            <div className="w-full max-w-[380px]">
                <div className="mb-8 text-center">
                    <h1 className="text-[28px] leading-9 font-semibold tracking-tight text-ink">Forgot password</h1>
                    <p className="mt-1 text-[15px] text-ink-3">We will e-mail you a link to choose a new one.</p>
                </div>
                <form onSubmit={submit} className="flex flex-col gap-4 rounded-2xl bg-surface p-6 shadow-md">
                    <Input label="Email" type="email" autoComplete="email" placeholder="you@lab.com" value={data.email} onChange={(e) => setData('email', e.target.value)} error={errors.email} required />
                    {flash?.success && <p role="status" className="text-[13px] text-ink-2">{flash.success}</p>}
                    <Button type="submit" variant="primary" size="lg" disabled={processing}>Send link</Button>
                    <Link href="/login" className="text-center text-[13px] font-medium text-accent hover:underline">Back to sign in</Link>
                </form>
                <p className="mt-6 text-center text-xs text-ink-3">Patients: ask at the counter to reset your portal password.</p>
            </div>
        </div>
    );
}
