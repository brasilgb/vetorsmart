import { cn } from '@/lib/utils';
import type { Progress } from './progress';

const tones: Record<Progress['stage'], string> = {
    todo: 'bg-vs-tint-blue text-vs-ink-blue',
    working: 'bg-vs-tint-orange text-vs-ink-orange',
    left: 'bg-vs-tint-green text-vs-ink-green',
    closed: 'bg-vs-tint-slate text-vs-ink-slate',
};

export function StagePill({ progress }: { progress: Progress }) {
    const unfinished =
        progress.checkOut !== null && progress.checkOut.outcome !== 'completed';

    return (
        <span
            className={cn(
                'shrink-0 rounded-full px-2.5 py-1 text-xs font-semibold',
                unfinished ? tones.closed : tones[progress.stage],
            )}
        >
            {progress.label}
        </span>
    );
}
