import type { Payload, StepKey } from '../types';

export interface StepProps {
    s: Payload;
    merge: (p: Partial<Payload>) => void;
    go: (step: StepKey) => void;
    prev: StepKey | null;
    next: StepKey | null;
}
