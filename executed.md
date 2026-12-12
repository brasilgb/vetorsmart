# Execução: operação, agenda e sites (desenvolvimento local)

Data: 12/12/2026. Local: máquina de desenvolvimento (WSL), `gateway/vetorsmart/`. Nada foi implantado na VPS.

O registro anterior deste arquivo (SMTP-01 e GROWTH-03.1, 20/11/2026) foi substituído e continua no git, no commit `bd54ed2`.

## Parecer

- **Concluído:** 12 commits em 4 branches empilhadas, todas enviadas ao GitHub (`brasilgb/vetorsmart`).
- **Ainda não está em produção:** nenhum PR foi mergeado e nada foi implantado.
- **Testes:** suíte completa com 949 testes (934 aprovados, 15 pulados, 0 falhas). Pint ok, tsc ok, build ok.
- **Verificação visual:** não foi feita. O Chrome não estava conectado e não há usuário de demonstração com senha conhecida no banco local. O teste manual ficou com o usuário.

## Branches (cada uma parte da anterior)

| Ordem | Branch | Base para o PR | Commits |
|---|---|---|---|
| 1 | `feat/site-slot-picker` | `main` | `807d029` a `ea2a4c9` |
| 2 | `fix/site-audit` | `feat/site-slot-picker` | `0cc7148` a `e9c33a0` |
| 3 | `feat/confirmation-policy` | `fix/site-audit` | `cdf22b4`, `cf2599f` |

Para mergear, siga essa ordem. Também dá para abrir um único PR de `feat/confirmation-policy` para `main` com tudo junto. O `gh` não está instalado, então os PRs são abertos pelo navegador.

## O que foi feito

### Agenda e operação

1. **Lembrete e confirmação pelo cliente** (`807d029`)
   - Lembrete por e-mail antes do horário, com link assinado para confirmar presença ou cancelar.
   - Selo de resposta do cliente na agenda e na solicitação.
2. **Proposta/orçamento** (`9995976`)
   - Itens com valores em centavos.
   - Envio por e-mail e WhatsApp.
   - Página pública do cliente para aprovar ou recusar, com motivo.
   - Revisão, cancelamento e numeração por empresa.
   - Tabela `quotes`.
3. **Visita técnica** (`0f63574`)
   - Um serviço marcado com "exige avaliação" só agenda o atendimento depois de uma proposta aprovada. Antes disso, agenda-se uma visita técnica (60 min por padrão).
   - Registro do resultado da visita.
   - Colunas `kind` e `visit_findings` em `appointments`.
4. **Intervalo de deslocamento** (`435ecf6`)
   - Minutos livres entre atendimentos do mesmo profissional, de 0 a 120.
   - Configurado em Configurações > Preferências.
5. **Avaliação no Google** (`96340c6`)
   - O e-mail de serviço concluído inclui o botão "Avaliar no Google".
   - A solicitação concluída oferece o pedido pronto para enviar por WhatsApp.
6. **Política de confirmação de agendamento** (`cdf22b4`). A configuração existia, mas não tinha efeito. Agora:
   - **Sem confirmação:** o agendamento já vale, e o cliente só pode cancelar.
   - **Cliente confirma:** o fluxo do item 1.
   - **Confirmação pela equipe:** o agendamento feito pelo cliente (site ou assistente) reserva o horário e espera a equipe confirmar ou recusar na solicitação.
   - A migration muda as empresas que estavam com `manual` (padrão antigo, nunca aplicado) para `customer_confirmation`. Assim nenhuma empresa muda de comportamento sem escolher.
   - Nova coluna `appointments.awaiting_team_at`.
7. **Configurações** (`cf2599f`)
   - A cor da marca passa a colorir as páginas de proposta e de agendamento do cliente. Quando a cor não tem contraste suficiente sobre branco, ela é escurecida. Também vira a cor inicial de um site novo.
   - "Modos de atendimento" e "Mensagem de boas-vindas" saíram da tela. Não tinham efeito e duplicavam o Meu Site e o Assistente. As colunas e a API foram mantidas.

### Sites

8. **Escolha de horário no formulário do site** (`ea2a4c9`)
   - O cliente vê os horários livres dos próximos 30 dias e já sai agendado.
   - Endpoint `/solicitar/horarios`, com limite de taxa próprio.
9. **Site sai do ar com assinatura suspensa ou cancelada** (`0cc7148`). Vale para o site e para o portal regional.
10. **Domínio próprio** (`c0e8d95`)
    - O pedido de domínio pendente expira em 72 h.
    - O domínio verificado é reverificado todo dia (`domains:recheck`, às 04:10).
    - Depois de 3 falhas seguidas, o domínio volta a pendente e o dono da empresa é avisado.
11. **Proteção contra abuso** (`69ddc1c`)
    - Tetos por site, além dos tetos por IP, no assistente e no formulário.
    - Armadilha de tempo no formulário: envio em menos de 3 s ou com o campo adulterado é tratado como robô.
12. **Aviso de alterações não publicadas** no Meu Site (`e9c33a0`).

## Migrations novas (rodam no deploy)

- `quotes` e `quote_items`.
- Em `appointments`: `kind` e `visit_findings`.
- Em `tenant_domains`: `last_checked_at` e `check_failures`.
- Em `appointments`: `awaiting_team_at`, mais a troca do padrão de `tenant_settings.confirmation_policy`.

## O que falta

### Para colocar em produção

1. Abrir e mergear os PRs na ordem da tabela de branches.
2. Implantar na VPS e rodar `php artisan migrate --force`.
3. Conferir se o scheduler roda os comandos novos: o lembrete de agendamento e o `domains:recheck`.
4. Fazer o teste manual no painel:
   - proposta e página do cliente;
   - visita técnica;
   - intervalo de deslocamento;
   - as três políticas de confirmação;
   - seletor de horário no site;
   - cor da marca.

### Dependem da VPS

5. **HTTPS para domínio próprio do cliente:** certificado automático para cada domínio verificado. Está planejado e não foi feito.
6. **Subdomínios** `nome.vetorsmart.com.br`: ativar `PLATFORM_SUBDOMAIN_SITES` e o DNS curinga.
7. **SMTP-01:** continua bloqueada até haver a senha do SMTP institucional no `.env` da infra-abrasil. Sem ela, `MAIL_MAILER` segue `log`, e nenhum dos e-mails novos chega ao cliente: lembrete, proposta, confirmação e avaliação.

### Opcionais, para depois

8. Remover da API v1 os campos `service_modes` e `welcome_message`, que ficaram sem uso. Hoje são mantidos para não quebrar integrações.
9. Para testar localmente: definir `PLATFORM_DEMO_PASSWORD` e rodar o `VetorSmartDemoSeeder`.

## Restrições cumpridas

- Nenhuma alteração na VPS, em `.env`, compose, Nginx ou credenciais.
- Cobrança e autenticação: nada alterado.
- Nenhuma dependência nova.
- O push de cada branch foi feito só com autorização explícita.
