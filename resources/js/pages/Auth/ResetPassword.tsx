import { type FormEvent } from 'react';
import { Head, useForm } from '@inertiajs/react';
import { Button, Input } from '@/components/ui';

export default function ResetPassword({ token, email }: { token: string; email: string }) {
    const { data, setData, post, processing, errors } = useForm({ token, email, password: '', password_confirmation: '' });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        post('/reset-password');
    };

    return (
        <div className="relative grid min-h-screen place-items-center px-4">
            <Head title="Choose a new password" />
            <div className="w-full max-w-[380px]">
                <div className="mb-8 text-center">
                    <h1 className="text-[28px] leading-9 font-semibold tracking-tight text-ink">New password</h1>
                    <p className="mt-1 text-[15px] text-ink-3">Use at least 10 characters with upper and lower case letters and a number.</p>
                </div>
                <form onSubmit={submit} className="flex flex-col gap-4 rounded-2xl bg-surface p-6 shadow-md">
                    <Input label="Email" type="email" autoComplete="email" value={data.email} onChange={(e) => setData('email', e.target.value)} error={errors.email} required />
                    <Input label="New password" type="password" autoComplete="new-password" value={data.password} onChange={(e) => setData('password', e.target.value)} error={errors.password} required />
                    <Input label="Repeat new password" type="password" autoComplete="new-password" value={data.password_confirmation} onChange={(e) => setData('password_confirmation', e.target.value)} required />
                    <Button type="submit" variant="primary" size="lg" disabled={processing}>Change password</Button>
                </form>
            </div>
        </div>
    );
}
