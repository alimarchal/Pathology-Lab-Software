import { type FormEvent } from 'react';
import { Head, useForm, usePage } from '@inertiajs/react';
import { Moon, Sun } from 'lucide-react';
import { Button, Input } from '@/components/ui';
import { useTheme } from '@/lib/theme';
import type { SharedProps } from '@/types/shared';

export default function Login() {
    const { theme, toggle } = useTheme();
    const flashError = usePage<SharedProps>().props.flash?.error;
    const { data, setData, post, processing, errors } = useForm({ email: '', password: '', remember: false });

    const submit = (e: FormEvent) => {
        e.preventDefault();
        post('/login');
    };

    return (
        <div className="relative grid min-h-screen place-items-center px-4">
            <Head title="Sign in" />
            <button onClick={toggle} aria-label="Toggle dark mode" className="absolute top-6 right-6 grid size-9 place-items-center rounded-full text-ink-2 hover:bg-hover">
                {theme === 'dark' ? <Sun className="size-[18px]" /> : <Moon className="size-[18px]" />}
            </button>
            <div className="w-full max-w-[380px]">
                <div className="mb-8 flex flex-col items-center text-center">
                    <div className="mb-5 grid size-14 place-items-center rounded-[16px] bg-accent-solid text-2xl font-semibold text-white shadow-md">P</div>
                    <h1 className="text-[28px] leading-9 font-semibold tracking-tight text-ink">Sign in</h1>
                    <p className="mt-1 text-[15px] text-ink-3">to Pathology Lab ERP</p>
                </div>
                {flashError ? <p role="alert" data-testid="login-flash-error" className="mb-4 rounded-2xl bg-danger-soft px-4 py-3 text-[14px] text-danger">{flashError}</p> : null}
                <form onSubmit={submit} className="flex flex-col gap-4 rounded-2xl bg-surface p-6 shadow-md">
                    <Input label="Email" type="email" autoComplete="email" placeholder="you@lab.com" value={data.email} onChange={(e) => setData('email', e.target.value)} required />
                    <Input label="Password" type="password" autoComplete="current-password" placeholder="••••••••" value={data.password} onChange={(e) => setData('password', e.target.value)} error={errors.email ?? errors.password} required />
                    <div className="flex items-center justify-between text-[13px]">
                        <label className="flex items-center gap-2 text-ink-2">
                            <input type="checkbox" checked={data.remember} onChange={(e) => setData('remember', e.target.checked)} className="size-4 rounded accent-[var(--accent)]" /> Remember me
                        </label>
                        <a href="/forgot-password" className="font-medium text-accent hover:underline">Forgot password?</a>
                    </div>
                    <Button type="submit" variant="primary" size="lg" className="mt-1" disabled={processing}>
                        Continue
                    </Button>
                </form>
                <p className="mt-6 text-center text-xs text-ink-3">Protected health information. Access is logged.</p>
            </div>
        </div>
    );
}
