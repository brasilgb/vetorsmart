export type FieldCheck = {
    id: number;
    label: string;
    at: string;
    outcome: string | null;
    note: string | null;
    conflict: string | null;
    map_url: string | null;
};

/** Check-in and check-out sent by the professional from the field app. */
export function FieldChecks({ checks }: { checks: FieldCheck[] }) {
    if (checks.length === 0) {
        return null;
    }

    return (
        <ul className="grid gap-1 rounded-md bg-vs-surface px-3 py-2 text-vs-text">
            {checks.map((check) => (
                <li key={check.id}>
                    <span className="font-medium">{check.label}: </span>
                    {[check.at, check.outcome, check.note]
                        .filter(Boolean)
                        .join(' · ')}{' '}
                    {check.map_url ? (
                        <a
                            href={check.map_url}
                            target="_blank"
                            rel="noopener noreferrer"
                            className="font-medium text-vs-link hover:underline"
                        >
                            Ver local no mapa
                        </a>
                    ) : (
                        <span className="text-vs-muted">(sem localização)</span>
                    )}
                    {check.conflict && (
                        <p className="text-vs-danger">
                            A solicitação não mudou: {check.conflict}
                        </p>
                    )}
                </li>
            ))}
        </ul>
    );
}
