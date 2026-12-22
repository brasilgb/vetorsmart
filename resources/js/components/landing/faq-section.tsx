import { ChevronDown } from 'lucide-react';
import { landingFocusRing } from './landing-layout';
import type { LandingOffer } from './pricing-section';

const faqs = (plans: LandingOffer[]) => [
    { q: 'Para quem é o VetorSmart?', a: 'Para prestadores de serviços, autônomos, técnicos especializados e pequenas empresas que precisam de presença digital profissional e de uma operação organizada, sem complicação técnica.' },
    { q: 'Preciso instalar algum programa?', a: 'Não. O VetorSmart funciona no navegador do celular, do tablet ou do computador. A equipe de campo também pode instalar o app na tela inicial do celular, direto do navegador, e registrar check-in e check-out sem internet. No iPhone, os registros pendentes são enviados com o app aberto.' },
    { q: 'O que já está disponível hoje?', a: 'Cadastro de empresa, painel com indicadores operacionais, clientes, serviços, profissionais, equipe e permissões, solicitações de serviço, propostas com aprovação por link, agenda com reserva de horário, lembretes de atendimento, o painel Meu Crescimento, pedido de avaliação no Google, o Meu Site com publicação e domínio próprio e o atendimento virtual no site, com agendamento e passagem para um atendente.' },
    { q: 'O que ainda está em desenvolvimento?', a: 'A interpretação das mensagens por modelo de IA e o atendimento automático pelo WhatsApp. Cada um aparece com a indicação do estágio atual.' },
    { q: 'Preciso informar CNPJ, endereço ou cartão para começar?', a: 'Não. O cadastro pede somente o nome da empresa, o segmento e os dados do responsável. Os demais dados podem ser preenchidos depois.' },
    {
        q: 'Como funciona o período de teste?',
        a: `São ${plans[0]?.trial_days} dias com todos os recursos, sem informar cartão. Você só paga se decidir contratar.`,
    },
    {
        q: 'Qual é a diferença entre os planos?',
        a: 'Só a quantidade de pessoas que usam o painel. O Profissional é para quem trabalha sozinho, com um usuário. O Equipe inclui mais usuários e permite contratar outros. Você pode trocar de plano em Minha Assinatura.',
    },
    {
        q: 'O preço pode mudar depois que eu contratar?',
        a: 'O valor contratado é mantido: mudanças de preço não alteram cobranças já contratadas. Depois do primeiro pagamento, a troca de plano ou de ciclo vale a partir do período seguinte.',
    },
    { q: 'Meus dados ficam separados dos de outras empresas?', a: 'Sim. Cada empresa enxerga somente os próprios registros, e o acesso é verificado no servidor a cada requisição.' },
];

/** Accessible accordion in Stitch cards: native disclosure, keyboard operable, with visible focus. */
export function FaqSection({ plans }: { plans: LandingOffer[] }) {
    return (
        <div className="mx-auto grid max-w-4xl gap-2">
            {faqs(plans).map((faq) => (
                <details key={faq.q} className="group overflow-hidden rounded-xl border border-vs-line bg-white shadow-xs">
                    <summary className={`flex cursor-pointer list-none items-center justify-between gap-4 rounded-xl px-6 py-4 text-left font-display text-lg font-bold text-vs-text transition-colors marker:content-none hover:text-vs-blue-hover ${landingFocusRing}`}>
                        {faq.q}
                        <ChevronDown aria-hidden="true" className="size-5 shrink-0 text-vs-muted transition-transform duration-200 group-open:rotate-180 motion-reduce:transition-none" />
                    </summary>
                    <p className="px-6 pb-4 text-base leading-relaxed text-vs-muted">{faq.a}</p>
                </details>
            ))}
        </div>
    );
}
