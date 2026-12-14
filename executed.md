# Execução: botões do site público (Solicitar orçamento e Falar no WhatsApp)

Data: 12/12/2026. Local: máquina de desenvolvimento (WSL), `gateway/vetorsmart/`, branch `main`. Nada foi enviado ao remoto, implantado ou alterado na VPS.

O `correio.md` mudou desde a execução anterior (GROWTH-03.1 local), e o conteúdo anterior deste arquivo foi substituído. As alterações locais que já existiam foram preservadas: CSP, apelido `rootadmin:create` e remoção da confirmação de e-mail.

## Parecer

- **"Falar no WhatsApp":** corrigido. Agora abre a conversa com o número completo, com DDI, e com a mensagem sugerida.
- **"Solicitar orçamento":** no site publicado, o botão já levava ao formulário certo. A falha reproduzida estava na prévia do Meu Site, onde o botão era `#`. Corrigido.
- **Testes:** 21 testes novos. A suíte completa passou: 940 aprovados, 15 pulados, nenhuma falha.
- **Validação no navegador:** Playwright em desktop e celular, todas as 34 verificações ok.

## 1. Reprodução

Site local de prestador: TecLar Assistência Técnica, `http://localhost:8000/assistencia-tecnica/teclar`, com WhatsApp cadastrado como `(51) 90000-0404`.

| Botão | href gerado | Destino | Causa |
|---|---|---|---|
| Falar no WhatsApp (seção principal e rodapé) | `https://wa.me/51900000404` | O WhatsApp lê `51` como código do Peru: número inexistente e página genérica, sem mensagem | O template tirava a formatação do número (`preg_replace('/\D+/', '', …)`) mas não acrescentava o 55 e não montava a mensagem. Não usava a normalização que já existia em `App\Support\WhatsApp`. A página de atendimento (`atendimento.blade.php`) tinha o mesmo defeito. |
| Solicitar orçamento (site publicado: cabeçalho, seção principal, cards e rodapé) | `…/assistencia-tecnica/teclar/solicitar`, ou `?servico=N` nos cards | Formulário da empresa, com o serviço pré-selecionado | Sem defeito. Conferido também no subdomínio (`https://climatotal.vetorsmart.test/solicitar`, resposta 200) e nos cards do Portal Regional (`…/solicitar?origem=portal&ref=…`). |
| Solicitar orçamento (prévia do Meu Site) | `#` | Fica na mesma página | Em `WebsiteController::preview`, o link de solicitação era fixo em `#`. |

A falha relatada no site publicado não se repetiu por nenhum dos três caminhos locais: endereço por caminho, subdomínio e portal. Se ela continua em produção, vale conferir lá o endereço público (`platform.public_url`) e o esquema (`platform.public_scheme`). Esses dois valores montam o link, e eu não tenho acesso a eles daqui.

## 2. Correções

### Falar no WhatsApp

- **Normalização:** `App\Support\WhatsApp::number()` é usado pelo site, pelas propostas, pelos lembretes e pelo pedido de avaliação.
  - Número brasileiro com DDD e sem DDI recebe 55. O 0 de longa distância é ignorado.
  - Número já com 55 é mantido.
  - Número escrito com `+` ou `00` é tratado como internacional e mantido se tiver de 8 a 15 dígitos.
  - Qualquer outro formato é recusado.
- **Mensagem:** a sugerida no correio fica em `WhatsApp::SITE_VISIT_MESSAGE` e vai codificada no link (`?text=`). O visitante pode editar antes de enviar.
- **Site** (`site.blade.php`): o botão da seção principal e o contato do rodapé usam o link normalizado e abrem em nova aba.
  - Com número ausente ou inválido, o botão some.
  - No rodapé, o número inválido aparece só como texto.
  - O formulário continua disponível.
- **Página de atendimento** (`atendimento.blade.php`): mesmo link, e sem link quando o número é inválido.

### Solicitar orçamento

- **Prévia do Meu Site:** o botão abre o formulário público real da empresa quando o site está no ar. Enquanto não há formulário público (site nunca publicado ou fora do ar), continua `#`.
- **Fluxo de envio** (`SiteRequestController`, sem mudanças):
  - a solicitação vai para a empresa do endereço;
  - um serviço de outra empresa, ou não publicado, não é pré-selecionado nem anexado;
  - a origem Portal Regional continua vindo só do registro feito no servidor (`PortalReferral`).

## 3. Testes

| Verificação | Resultado |
|---|---|
| `tests/Feature/Websites/SiteCallToActionTest.php` (novo) | 21/21 |
| Suíte completa | 940 aprovados, 15 pulados, 0 falhas |
| Pint | ok |
| PHPStan | 12 erros, todos já existentes e em arquivos não alterados |

O teste novo cobre:
- os 5 CTAs de orçamento e o serviço pré-selecionado;
- o envio criando a solicitação para a empresa certa, com o serviço escolhido;
- o serviço de outra empresa, que não é pré-selecionado nem anexado;
- o número e a mensagem decodificada do WhatsApp;
- um número internacional mantido;
- a empresa sem WhatsApp e a empresa com número inválido;
- a prévia antes e depois de publicar;
- 13 formatos de número.

A suíte completa foi rodada com `APP_URL=http://localhost`. Com o `APP_URL=http://localhost:8000` do `.env` local, um teste de prévia do Meu Site (`SitesPortalLocationTest`) falha, mas isso já acontecia antes e não tem relação com esta mudança.

### Playwright (desktop 1366 px e celular 390 px)

- **Cliques:** todos os botões "Solicitar orçamento" foram clicados (cabeçalho, seção principal, 7 cards e rodapé). Todos abrem `/assistencia-tecnica/teclar/solicitar`, e os cards chegam com o serviço do card selecionado.
- **WhatsApp:** o link aponta para `https://wa.me/5551900000404`, e a mensagem decodificada é igual à sugerida. As chamadas a `wa.me` e `whatsapp.com` foram bloqueadas no navegador e nenhuma aconteceu.
- **Envio:** com dados de teste, a confirmação aparece. Foram criadas as solicitações #16 e #17, as duas da TecLar, com origem `public_site`, serviço "Conserto de micro-ondas" e situação "triagem feita".
- **Empresa sem WhatsApp:** criei uma empresa local para este caso, "Limpa Já (demo)" (`/limpeza/sem-whats`). O site dela fica sem botão nem link de WhatsApp, e "Solicitar orçamento" continua lá.
- **Serviço de outra empresa:** abrindo o formulário da TecLar com `?servico=8`, que é o serviço da Limpa Já, o serviço não aparece na lista nem fica selecionado.
- Nenhum erro de página.
- Capturas em `/tmp/claude-1000/s/261710720643/scratchpad/shots/`.

## 4. Arquivos alterados

- `app/Support/WhatsApp.php`: normalização internacional e mensagem do site.
- `resources/views/website/site.blade.php`: botão e contato do WhatsApp.
- `resources/views/website/atendimento.blade.php`: contato do WhatsApp.
- `app/Http/Controllers/Tenant/WebsiteController.php`: link de orçamento na prévia.
- `tests/Feature/Websites/SiteCallToActionTest.php`: novo.

## 5. Repetir a validação

O jeito mais rápido:

```
php artisan test tests/Feature/Websites/SiteCallToActionTest.php
```

No navegador, com `php artisan serve` e `npm run dev` rodando:

```
cd /tmp/claude-1000/s/261710720643/scratchpad/pw && CHROME_BIN=$(ls ~/.cache/ms-playwright/chromium-1243/chrome-linux64/chrome) node cta.cjs ../shots
```

Esse script está numa pasta temporária, fora do repositório.

## Pendências

1. A falha de "Solicitar orçamento" no site publicado não se repetiu localmente. Se ela ainda aparece em produção, falta saber o endereço exato onde foi vista.
2. No painel, a ficha do cliente (`CustomerController`, linha 148) ainda monta o link do WhatsApp do cliente sem a normalização. Isso fica fora do site público e não foi alterado.
3. Dados de teste locais: as solicitações #16 e #17 da TecLar e a empresa "Limpa Já (demo)".
4. Nada foi commitado.
