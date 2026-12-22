import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { ConfirmAction } from '@/components/vetor-smart/confirm-action';
import { Field, selectClass } from '@/components/vetor-smart/field';
import { emailValidationProps } from '@/lib/email-validation';
import { destroy, store } from '@/routes/tenant/professionals/access';

export type FieldAccess = {
    url: string;
    user: { name: string; email: string } | null;
    candidates: { id: number; name: string }[];
};

type Props = {
    professionalId: number;
    email: string | null;
    access: FieldAccess;
};

/**
 * Access of the professional to the field app: a new login, or the one of someone who already uses the panel.
 */
export function FieldAccessCard({ professionalId, email, access }: Props) {
    const [existing, setExisting] = useState(false);
    const form = useForm({
        user_id: '',
        access_email: email ?? '',
        password: '',
        password_confirmation: '',
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (event: React.FormEvent) => {
        event.preventDefault();
        form.transform((data) =>
            existing ? { user_id: data.user_id } : { ...data, user_id: '' },
        );
        form.post(store.url({ professional: professionalId }), {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    };

    return (
        <Card className="grid gap-4 border-vs-border/70 p-6 shadow-sm">
            <div>
                <h2 className="text-base font-semibold text-vs-text">
                    Aplicativo de campo
                </h2>
                <p className="text-sm text-vs-muted">
                    No celular, o profissional vê só os próprios atendimentos e
                    faz check-in e check-out, mesmo sem internet. Endereço:{' '}
                    <span className="font-medium text-vs-text">
                        {access.url}
                    </span>
                </p>
            </div>

            {access.user ? (
                <div className="flex flex-wrap items-center justify-between gap-3 text-sm">
                    <p className="text-vs-text">
                        Acesso liberado para{' '}
                        <span className="font-medium">{access.user.name}</span>{' '}
                        ({access.user.email})
                    </p>
                    <ConfirmAction
                        trigger={
                            <Button
                                type="button"
                                variant="outline"
                                className="text-vs-danger"
                            >
                                Remover acesso
                            </Button>
                        }
                        title="Remover o acesso ao aplicativo?"
                        description="O profissional deixa de ver a agenda no celular. Registros que ele ainda não enviou não serão aceitos. Quem também usa o painel continua com o painel."
                        confirmLabel="Remover acesso"
                        destructive
                        onConfirm={() =>
                            router.delete(
                                destroy.url({ professional: professionalId }),
                                { preserveScroll: true },
                            )
                        }
                    />
                </div>
            ) : (
                <form onSubmit={submit} className="grid gap-4 md:grid-cols-3">
                    {errors.seats && (
                        <p
                            role="alert"
                            className="rounded-md bg-vs-danger-soft px-3 py-2 text-sm text-vs-danger md:col-span-3"
                        >
                            {errors.seats}
                        </p>
                    )}

                    {access.candidates.length > 0 && (
                        <label className="flex items-center gap-3 text-sm text-vs-text md:col-span-3">
                            <input
                                type="checkbox"
                                checked={existing}
                                onChange={(event) =>
                                    setExisting(event.target.checked)
                                }
                                className="size-4 accent-vs-blue"
                            />
                            Esta pessoa já é usuária da empresa
                        </label>
                    )}

                    {existing ? (
                        <div className="md:col-span-2">
                            <Field
                                id="access-user"
                                label="Usuário"
                                error={errors.user_id}
                            >
                                <select
                                    id="access-user"
                                    value={form.data.user_id}
                                    onChange={(event) =>
                                        form.setData(
                                            'user_id',
                                            event.target.value,
                                        )
                                    }
                                    required
                                    className={selectClass}
                                >
                                    <option value="">Selecione</option>
                                    {access.candidates.map((user) => (
                                        <option key={user.id} value={user.id}>
                                            {user.name}
                                        </option>
                                    ))}
                                </select>
                            </Field>
                        </div>
                    ) : (
                        <>
                            <Field
                                id="access-email"
                                label="E-mail de acesso"
                                error={errors.access_email ?? errors.user_id}
                            >
                                <Input
                                    id="access-email"
                                    type="email"
                                    {...emailValidationProps}
                                    value={form.data.access_email}
                                    onChange={(event) =>
                                        form.setData(
                                            'access_email',
                                            event.target.value,
                                        )
                                    }
                                    required
                                    autoComplete="off"
                                    className="h-10"
                                />
                            </Field>
                            <Field
                                id="access-password"
                                label="Senha inicial"
                                error={errors.password}
                            >
                                <Input
                                    id="access-password"
                                    type="password"
                                    value={form.data.password}
                                    onChange={(event) =>
                                        form.setData(
                                            'password',
                                            event.target.value,
                                        )
                                    }
                                    required
                                    autoComplete="new-password"
                                    className="h-10"
                                />
                            </Field>
                            <Field
                                id="access-password-confirmation"
                                label="Confirmar senha"
                            >
                                <Input
                                    id="access-password-confirmation"
                                    type="password"
                                    value={form.data.password_confirmation}
                                    onChange={(event) =>
                                        form.setData(
                                            'password_confirmation',
                                            event.target.value,
                                        )
                                    }
                                    required
                                    autoComplete="new-password"
                                    className="h-10"
                                />
                            </Field>
                        </>
                    )}

                    <div className="grid gap-2 md:col-span-3">
                        {!existing && (
                            <p className="text-xs text-vs-muted">
                                Um acesso novo conta como um usuário do seu
                                plano.
                            </p>
                        )}
                        <Button
                            type="submit"
                            disabled={form.processing}
                            className="h-10 w-fit bg-vs-blue text-white hover:bg-vs-blue-hover"
                        >
                            Liberar acesso
                        </Button>
                    </div>
                </form>
            )}
        </Card>
    );
}
