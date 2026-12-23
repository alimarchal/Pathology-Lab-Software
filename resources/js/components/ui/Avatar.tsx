import { cn } from '@/lib/cn';

const PALETTE = ['bg-[#005ec2]', 'bg-[#1a7f37]', 'bg-[#a85400]', 'bg-[#8944ab]', 'bg-[#c4164a]', 'bg-[#0b7285]', 'bg-[#4f46c8]', 'bg-[#7a5c3e]'];

const hash = (s: string): number => Math.abs([...s].reduce((h, c) => (h * 31 + c.charCodeAt(0)) | 0, 0));
const initials = (name: string): string => name.split(/\s+/).filter(Boolean).slice(0, 2).map((w) => w[0]?.toUpperCase() ?? '').join('');

const sizes = { sm: 'size-8 text-[12px]', md: 'size-10 text-[14px]', lg: 'size-14 text-[18px]' } as const;

/** Coloured initials; the colour is stable per name. Decorative: the name is always written beside it. */
export function Avatar({ name, size = 'sm', className }: { name: string; size?: keyof typeof sizes; className?: string }) {
    return (
        <span className={cn('inline-grid shrink-0 place-items-center rounded-full font-semibold text-white select-none', sizes[size], PALETTE[hash(name) % PALETTE.length], className)} aria-hidden>
            <span className="ltr-iso">{initials(name) || '?'}</span>
        </span>
    );
}
