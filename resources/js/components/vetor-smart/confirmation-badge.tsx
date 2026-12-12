export type CustomerConfirmation = { key: 'confirmed' | 'reminded' | 'pending' | 'awaiting_team'; label: string } | null;

const tones: Record<NonNullable<CustomerConfirmation>['key'], string> = {
    confirmed: 'bg-vs-tint-green text-vs-ink-green',
    reminded: 'bg-vs-tint-orange text-vs-ink-orange',
    pending: 'bg-vs-tint-slate text-vs-ink-slate',
    awaiting_team: 'bg-vs-tint-orange text-vs-ink-orange',
};

/**
 * The customer's answer to an active appointment (link of the reminder e-mail or of the WhatsApp message).
 */
export function ConfirmationBadge({ confirmation }: { confirmation: CustomerConfirmation }) {
    if (confirmation === null) {
        return null;
    }

    return (
        <span className={`inline-flex w-fit items-center rounded-full px-2 py-0.5 text-xs font-medium ${tones[confirmation.key]}`}>
            {confirmation.label}
        </span>
    );
}
