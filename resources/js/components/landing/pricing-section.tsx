import { Link } from '@inertiajs/react';
import { ArrowRight, CircleCheck, Clock, Users, type LucideIcon } from 'lucide-react';
import { useState } from 'react';
import { register } from '@/routes';
import { landingButtonPrimary, landingFocusRing } from './landing-layout';
import type { CapabilityStatus } from './section-shell';

export type LandingOffer = {
    code: string;
    name: string;
    description: string | null;
    trial_days: number;
    included_users: number | null;
    extra_user_price: string | null;
    promotion_percent: number;
    promotion_until: string | null;
    cycles: {
        interval: string;
        label: string;
        months: number;
        total: string;
        monthly_equivalent: string;
        savings_percent: number;
    }[];
};

type PlanItem = { label: string; status: CapabilityStatus };

const items: PlanItem[] = [
    { label: 'Site profissional com seu domínio', status: 'available' },
    { label: 'Clientes, serviços e profissionais', status: 'available' },
    { label: 'Agenda com reserva de horário', status: 'available' },
    { label: 'Atendimento virtual no site, 24 horas, com agendamento', status: 'available' },
    { label: 'Solicitações de serviço, da triagem à conclusão', status: 'available' },
    { label: 'Propostas com aprovação do cliente por link', status: 'available' },
    { label: 'Painel Meu Crescimento', status: 'available' },
    { label: 'Acesso responsivo no celular, tablet e computador', status: 'available' },
    { label: 'Interpretação por modelo de IA', status: 'development' },
    { label: 'App de campo para a equipe, com check-in sem internet', status: 'available' },
];

const itemIcon: Record<CapabilityStatus, { icon: LucideIcon; className: string; label: string }> = {
    available: { icon: CircleCheck, className: 'text-emerald-600', label: 'Disponível' },
    development: { icon: Clock, className: 'text-vs-ink-orange', label: 'Em desenvolvimento' },
    soon: { icon: Clock, className: 'text-vs-ink-slate', label: 'Em breve' },
};

/**
 * The two plans side by side and the cycle they share. Prices and conditions come from the plans managed in the RootAdmin,
 * never from this file. Both plans have the same features, so the list appears once, below them. Each feature that is
 * not ready shows its real status as text, so it is never conveyed by colour alone.
 */
export function PricingSection({ plans }: { plans: LandingOffer[] }) {
    const cycles = plans[0]?.cycles ?? [];
    const [interval, setInterval] = useState(cycles[0]?.interval);

    return (
        <div className="mx-auto max-w-4xl">
            {cycles.length > 1 && (
                <fieldset className="mx-auto max-w-md">
                    <legend className="sr-only">Forma de pagar</legend>
                    <div className="grid grid-cols-3 gap-1 rounded-xl border border-vs-line bg-white p-1">
                        {cycles.map((option) => (
                            <button
                                key={option.interval}
                                type="button"
                                aria-pressed={option.interval === interval}
                                onClick={() => setInterval(option.interval)}
                                className={`flex min-h-12 flex-col items-center justify-center rounded-lg px-2 text-sm font-semibold transition-colors ${landingFocusRing} ${option.interval === interval ? 'bg-vs-blue-hover text-white' : 'text-slate-600 hover:text-vs-text'}`}
                            >
                                {option.label}
                                {option.savings_percent > 0 && (
                                    <span className={`text-xs font-medium ${option.interval === interval ? 'text-white' : 'text-emerald-700'}`}>economize {option.savings_percent}%</span>
                                )}
                            </button>
                        ))}
                    </div>
                </fieldset>
            )}

            <ul className="mt-6 grid gap-5 md:grid-cols-2">
                {plans.map((plan) => {
                    const cycle = plan.cycles.find((option) => option.interval === interval);

                    return (
                        <li key={plan.code} className="flex flex-col rounded-2xl border-2 border-vs-blue-hover/20 bg-white p-6 shadow-lg sm:p-8">
                            <h3 className="font-display text-xl font-bold text-vs-text">{plan.name}</h3>
                            <p className="mt-1 text-sm leading-relaxed text-vs-muted">{plan.description}</p>

                            {cycle ? (
                                <div aria-live="polite">
                                    <p className="mt-5 flex items-baseline gap-1.5 text-vs-text">
                                        <span className="font-display text-4xl font-extrabold tracking-tight">{cycle.monthly_equivalent}</span>
                                        <span className="text-sm font-medium text-vs-muted">/mês</span>
                                    </p>
                                    <p className="mt-1 text-sm text-vs-muted">
                                        {cycle.months === 1 ? 'Cobrado mês a mês, sem fidelidade.' : `${cycle.total} cobrados de uma vez a cada ${cycle.months} meses.`}
                                    </p>
                                </div>
                            ) : (
                                <p className="mt-5 text-sm text-vs-muted">Valor sob consulta.</p>
                            )}

                            {plan.promotion_percent > 0 && (
                                <p className="mt-2 text-sm font-semibold text-emerald-700">
                                    {plan.promotion_percent}% de desconto na contratação{plan.promotion_until && ` até ${plan.promotion_until}`}.
                                </p>
                            )}

                            <p className="mt-5 flex items-start gap-3 border-t border-slate-100 pt-5 text-sm text-vs-text">
                                <Users aria-hidden="true" className="mt-0.5 size-4 shrink-0 text-vs-blue-hover" />
                                <span>
                                    {plan.included_users === null ? 'Usuários sem limite' : plan.included_users === 1 ? 'Um usuário' : `${plan.included_users} usuários incluídos`}
                                    {plan.extra_user_price && <span className="mt-0.5 block text-vs-muted">Cada usuário a mais: {plan.extra_user_price} por mês</span>}
                                </span>
                            </p>

                            <div className="mt-auto pt-6">
                                <Link href={register({ query: { plano: plan.code } })} className={`w-full ${landingButtonPrimary}`}>
                                    Testar o {plan.name} grátis
                                    <ArrowRight aria-hidden="true" className="size-4" />
                                </Link>
                                <p className="mt-3 text-center text-xs text-vs-muted">{plan.trial_days} dias grátis, sem cartão.</p>
                            </div>
                        </li>
                    );
                })}
            </ul>

            <div className="mt-8 rounded-2xl border border-vs-line bg-white p-6 sm:p-8">
                <h3 className="font-display text-lg font-bold text-vs-text">Os dois planos têm todos os recursos</h3>
                <ul className="mt-4 grid gap-3.5 text-sm md:grid-cols-2">
                    {items.map((item) => {
                        const { icon: Icon, className, label } = itemIcon[item.status];

                        return (
                            <li key={item.label} className="flex items-start gap-3">
                                <Icon aria-hidden="true" className={`mt-0.5 size-4 shrink-0 ${className}`} />
                                <span className="text-vs-text">
                                    {item.label}
                                    {item.status !== 'available' && <span className="mt-0.5 block text-xs text-vs-muted">{label}</span>}
                                </span>
                            </li>
                        );
                    })}
                </ul>
            </div>
        </div>
    );
}
