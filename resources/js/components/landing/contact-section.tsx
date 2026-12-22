import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import InputError from '@/components/input-error';
import { Spinner } from '@/components/ui/spinner';
import { store as storeContact } from '@/routes/sales-contact';
import {
    landingButtonPrimary,
    landingCard,
    landingFocusRing,
} from './landing-layout';

const control = `w-full rounded-lg border border-vs-line bg-white px-3.5 py-3 text-base text-vs-text ${landingFocusRing}`;

const fields = [
    {
        name: 'name',
        label: 'Nome',
        type: 'text',
        autoComplete: 'name',
        maxLength: 120,
        required: true,
    },
    {
        name: 'email',
        label: 'E-mail',
        type: 'email',
        autoComplete: 'email',
        maxLength: 160,
        required: true,
    },
    {
        name: 'phone',
        label: 'WhatsApp com DDD (opcional)',
        type: 'tel',
        autoComplete: 'tel',
        maxLength: 30,
        required: false,
    },
    {
        name: 'company_name',
        label: 'Empresa (opcional)',
        type: 'text',
        autoComplete: 'organization',
        maxLength: 160,
        required: false,
    },
] as const;

/** Contact form for who still has a question before signing up. */
export function ContactSection() {
    const form = useForm({
        name: '',
        email: '',
        phone: '',
        company_name: '',
        message: '',
        website: '',
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.post(storeContact.url(), {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    return (
        <form
            onSubmit={submit}
            className={`${landingCard} mx-auto grid max-w-3xl gap-5 p-6 sm:grid-cols-2 sm:p-8`}
        >
            {fields.map((field) => {
                const error = form.errors[field.name];

                return (
                    <div
                        key={field.name}
                        className="grid content-start gap-1.5"
                    >
                        <label
                            htmlFor={`contact-${field.name}`}
                            className="text-sm font-medium text-vs-text"
                        >
                            {field.label}
                        </label>
                        <input
                            id={`contact-${field.name}`}
                            type={field.type}
                            autoComplete={field.autoComplete}
                            maxLength={field.maxLength}
                            required={field.required}
                            value={form.data[field.name]}
                            onChange={(event) =>
                                form.setData(field.name, event.target.value)
                            }
                            aria-invalid={Boolean(error)}
                            aria-describedby={
                                error
                                    ? `contact-${field.name}-error`
                                    : undefined
                            }
                            className={control}
                        />
                        <InputError
                            id={`contact-${field.name}-error`}
                            message={error}
                        />
                    </div>
                );
            })}

            <div className="grid gap-1.5 sm:col-span-2">
                <label
                    htmlFor="contact-message"
                    className="text-sm font-medium text-vs-text"
                >
                    Como podemos ajudar?
                </label>
                <textarea
                    id="contact-message"
                    rows={4}
                    required
                    maxLength={2000}
                    value={form.data.message}
                    onChange={(event) =>
                        form.setData('message', event.target.value)
                    }
                    aria-invalid={Boolean(form.errors.message)}
                    aria-describedby={
                        form.errors.message
                            ? 'contact-message-error'
                            : undefined
                    }
                    className={control}
                />
                <InputError
                    id="contact-message-error"
                    message={form.errors.message}
                />
            </div>

            {/* Only robots see and fill this one in. */}
            <div className="hidden" aria-hidden="true">
                <input
                    name="website"
                    tabIndex={-1}
                    autoComplete="off"
                    value={form.data.website}
                    onChange={(event) =>
                        form.setData('website', event.target.value)
                    }
                />
            </div>

            <div className="flex flex-col gap-3 sm:col-span-2 sm:flex-row sm:items-center sm:justify-between">
                <p className="text-sm text-vs-muted">
                    Usamos seus dados só para responder a este contato.
                </p>
                <button
                    type="submit"
                    disabled={form.processing}
                    className={`${landingButtonPrimary} min-h-12 disabled:opacity-60`}
                >
                    {form.processing && <Spinner />}
                    {form.processing ? 'Enviando…' : 'Enviar mensagem'}
                </button>
            </div>
        </form>
    );
}
