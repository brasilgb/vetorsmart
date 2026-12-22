const tones: Record<string, string> = {
    requested: 'bg-vs-tint-orange text-vs-ink-orange',
    triaged: 'bg-vs-tint-violet text-vs-ink-violet',
    scheduled: 'bg-vs-tint-blue text-vs-ink-blue',
    in_progress: 'bg-vs-tint-cyan text-vs-ink-cyan',
    completed: 'bg-vs-tint-green text-vs-ink-green',
};

/** Colours of a request or appointment status. Closed without completion (or unknown) stays neutral. */
export function statusTone(status: string): string {
    return tones[status] ?? 'bg-vs-tint-slate text-vs-ink-slate';
}

/** Status of a request or appointment. The label is always written, so the meaning never depends on colour alone. */
export function StatusPill({
    status,
    label,
}: {
    status: string;
    label: string;
}) {
    return (
        <span
            className={`inline-flex w-fit items-center rounded-full px-2 py-0.5 text-xs font-medium whitespace-nowrap ${statusTone(status)}`}
        >
            {label}
        </span>
    );
}
