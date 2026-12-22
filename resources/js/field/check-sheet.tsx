import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import type { FieldAppointment, Outcome } from './types';

type Props = {
    appointment: FieldAppointment;
    mode: 'check_in' | 'check_out';
    onClose: () => void;
    onConfirm: (outcome: Outcome | null, note: string | null) => void;
};

const options = (
    isVisit: boolean,
): { value: Outcome; label: string; hint: string }[] => [
    {
        value: 'completed',
        label: isVisit ? 'Visita feita' : 'Serviço concluído',
        hint: isVisit
            ? 'O escritório monta a proposta com o que você escrever.'
            : 'O cliente é avisado da conclusão, se tiver e-mail cadastrado.',
    },
    {
        value: 'pending',
        label: 'Ficou pendente',
        hint: 'Falta algo. O atendimento continua aberto para o escritório.',
    },
    ...(isVisit
        ? []
        : [
              {
                  value: 'not_performed' as const,
                  label: 'Não foi realizado',
                  hint: 'Encerra o pedido sem o serviço feito.',
              },
          ]),
];

/** Confirmation at the bottom of the screen, within reach of the thumb: a check cannot be undone. */
export function CheckSheet({ appointment, mode, onClose, onConfirm }: Props) {
    const [outcome, setOutcome] = useState<Outcome | null>(null);
    const [note, setNote] = useState('');

    const noteRequired =
        outcome !== null && (outcome !== 'completed' || appointment.is_visit);
    const ready =
        mode === 'check_in' ||
        (outcome !== null && (!noteRequired || note.trim() !== ''));

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        if (ready) {
            onConfirm(
                mode === 'check_out' ? outcome : null,
                note.trim() || null,
            );
        }
    };

    return (
        <Sheet open onOpenChange={(open) => !open && onClose()}>
            <SheetContent
                side="bottom"
                className="max-h-[92dvh] overflow-y-auto rounded-t-2xl pb-[max(1rem,env(safe-area-inset-bottom))]"
            >
                <form
                    onSubmit={submit}
                    className="mx-auto grid w-full max-w-lg gap-4"
                >
                    <SheetHeader className="pb-0">
                        <SheetTitle className="text-lg">
                            {mode === 'check_in'
                                ? 'Você chegou ao local?'
                                : 'Como ficou o atendimento?'}
                        </SheetTitle>
                        <SheetDescription>
                            {appointment.customer ?? 'Cliente'} ·{' '}
                            {appointment.title}
                        </SheetDescription>
                    </SheetHeader>

                    <div className="grid gap-4 px-4">
                        {mode === 'check_out' && (
                            <>
                                <fieldset className="grid gap-2">
                                    <legend className="sr-only">
                                        Resultado
                                    </legend>
                                    {options(appointment.is_visit).map(
                                        (option) => (
                                            <label
                                                key={option.value}
                                                className="flex min-h-14 cursor-pointer items-start gap-3 rounded-xl border border-vs-border p-3 has-checked:border-vs-blue has-checked:bg-vs-canvas-blue"
                                            >
                                                <input
                                                    type="radio"
                                                    name="outcome"
                                                    value={option.value}
                                                    checked={
                                                        outcome === option.value
                                                    }
                                                    onChange={() =>
                                                        setOutcome(option.value)
                                                    }
                                                    className="mt-1 size-4 shrink-0 accent-vs-blue"
                                                />
                                                <span>
                                                    <span className="block font-medium">
                                                        {option.label}
                                                    </span>
                                                    <span className="block text-sm text-vs-muted">
                                                        {option.hint}
                                                    </span>
                                                </span>
                                            </label>
                                        ),
                                    )}
                                </fieldset>
                                <div className="grid gap-1.5">
                                    <label
                                        htmlFor="note"
                                        className="text-sm font-medium"
                                    >
                                        {appointment.is_visit
                                            ? 'O que você viu no local'
                                            : 'Observação'}
                                        {!noteRequired && ' (opcional)'}
                                    </label>
                                    <textarea
                                        id="note"
                                        rows={3}
                                        maxLength={450}
                                        value={note}
                                        onChange={(event) =>
                                            setNote(event.target.value)
                                        }
                                        required={noteRequired}
                                        className="w-full rounded-xl border border-vs-border bg-white p-3 text-base focus-visible:ring-[3px] focus-visible:ring-vs-blue/30 focus-visible:outline-none"
                                    />
                                </div>
                            </>
                        )}

                        <p className="text-sm text-vs-muted">
                            Registramos a hora e a sua localização somente neste
                            momento.
                        </p>
                        <Button
                            type="submit"
                            disabled={!ready}
                            className="h-14 bg-vs-blue text-base text-white hover:bg-vs-blue-hover"
                        >
                            {mode === 'check_in'
                                ? 'Confirmar check-in'
                                : 'Confirmar check-out'}
                        </Button>
                    </div>
                </form>
            </SheetContent>
        </Sheet>
    );
}
