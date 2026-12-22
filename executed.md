# Execução: VETORSMART-SITES-01 — Sites das empresas, Portal Regional e localização automática

Data: 20/11/2026, das 19:20 às 20:30 UTC. Local: VPS `srv1990862`, `gateway/vetorsmart/` (branch `main`, remoto `origin` = `brasilgb/vetorsmart`). Relatório completo em `docs/VETORSMART-SITES-01.md`.

## Análise do correio

O `correio.md` mudou desde a última execução, que tratou da GROWTH-03.2, do SMTP-01 e da WILDCARD-01.5 (cópia em `backups/vetorsmart_growth032_20261120_185721/correio.md`). Agora ele traz cinco frentes: sites públicos, editor "Meu site" e SEO, Portal Regional, localização automática e homologação da jornada. O conteúdo anterior deste arquivo foi substituído (cópia em `backups/vetorsmart_sites01_20261120_200309/executed.md`).

## Parecer

**Concluída e em produção (`fd35157`, relatório em `0eaab3c`).** Há uma pendência externa: nenhuma empresa real aderiu ao Portal Regional, então o portal foi validado com dados controlados.

## Funcionalidades entregues

### Site público
- **Cabeçalho:** logomarca ou nome; menu com Serviços, Quem somos, Onde atendemos e Contato; botão "Solicitar orçamento".
- **Hero:** foto própria, ou ilustração padrão do segmento quando não há foto. Mostra o que a empresa faz, onde atende e o botão de orçamento.
- **Quem somos:** apresentação, foto e diferenciais. Certificações, tempo de atuação e avaliações só aparecem com a fonte.
- **Serviços oferecidos:** na ordem escolhida, cada um com descrição, foto e preço ou "Sob consulta". O botão abre o formulário com o serviço já escolhido, e dá para trocá-lo lá. Um serviço único tem layout próprio.
- **Onde atendemos:** sede, municípios atendidos e modalidade (vem até nós, vamos até você ou ambos).
- **Rodapé:** contatos, horários, região e links úteis. O endereço e o "Como chegar" só aparecem por opção da empresa; campos vazios ficam ocultos.
- **Cores:** paletas por segmento e cor livre, escurecida automaticamente até o contraste de 4,5:1.
- **Botão online:** "Agendar online" só quando há agenda real; senão, "Atendimento online".

### Editor "Meu site" e SEO
- **Editor:** nove perguntas em linguagem simples, cada uma salva só a sua parte do rascunho. Há prévia no computador e no celular, e o fluxo de rascunho e publicação foi mantido.
- **SEO:**
  - título e descrição sugeridos, editáveis, com prévia do resultado de busca;
  - H1 claro, canonical, Open Graph e Twitter card;
  - JSON-LD com `areaServed` por município, horários e catálogo de serviços;
  - o `noindex` da prévia e da homologação foi mantido.

### Portal Regional
- **Busca:** serviço, município e "Usar minha localização" em destaque. Categoria, nome da empresa e estado ficam em "Mais filtros", junto com "Limpar".
- **Área atendida:** a busca considera os municípios que a empresa declarou atender. Uma empresa de Montenegro que atende Salvador do Sul aparece nessa busca.
- **Cards:** "Sede em Montenegro, RS" e "Atende em Salvador do Sul, RS", com acesso ao site da empresa.
- **Estados vazios:** portal sem empresas, região sem cobertura e busca sem correspondência têm mensagens e ações próprias.

### Localização automática
- **Onde:** no portal e no formulário de orçamento.
- **Como:** a permissão é pedida só no clique. Aparece "Encontramos Salvador do Sul, RS", com Confirmar e Escolher outro. Em caso de recusa, demora, erro ou resultado ambíguo, o visitante escolhe o município manualmente.
- **Provedor:** Nominatim/OpenStreetMap, configurável, com limites e tratamento de falhas documentados no relatório.
- **Privacidade:** só o código IBGE passa entre as páginas. A posição é arredondada e não fica em URLs, logs nem métricas (conferido em produção).
- **No pedido:** o município confirmado é gravado e aparece no detalhe da solicitação. A atribuição do Portal Regional foi preservada.

### Correção encontrada na homologação de produção
- **Envio de imagens:** o GD da imagem Docker não tinha JPEG nem WebP, então o envio de logomarca e fotos nunca funcionou em produção (defeito vindo da WEBSITES-10). Corrigido, e o healthcheck agora recusa um container sem esses formatos.
- **Persistência:** as imagens dos sites estavam no sistema de arquivos do container e seriam perdidas a cada deploy. Passaram para o volume persistente `volumes/vetorsmart-websites`.

## URLs de homologação

- **Site da empresa de teste #10:** https://homologhomologacaovetorsmart.vetorsmart.com.br/ (versão 6, `noindex`).
- **Formulário:** https://homologhomologacaovetorsmart.vetorsmart.com.br/solicitar
- **Portal Regional:** https://portal.vetorsmart.com.br/ (ainda sem empresas participantes).
- **Jornada completa do portal:** validada num ambiente local com dados controlados (`portal.localhost` e `localhost`, MySQL descartável): Frio Serra (Montenegro, atende Salvador do Sul e mais 3 municípios) e Luz Vale (um serviço, sem foto).

## Evidências (desktop e celular)

| Homologação | Resultado |
|---|---|
| Local, dados controlados (Playwright) | **96/96** |
| Produção, empresa #10 (Playwright) | **40/40** |

- **Itens cobertos:** os 8 itens do correio.
- **Acessibilidade:** axe WCAG 2.1 AA sem violações nas páginas públicas.
- **Layout:** sem rolagem horizontal.
- **Teclado:** chega a "Solicitar orçamento" na 7ª tabulação, com foco visível.
- **Erros:** nenhum erro de JS ou de CSP.
- **Isolamento:** a empresa B recebe 404 no pedido da #10.
- **Arquivos:** capturas, resultados e roteiros em `backups/vetorsmart_sites01_20261120_200309/homolog/`.

## Testes executados

| Verificação | Resultado |
|---|---|
| Suíte completa (MySQL 8.4 descartável) | **905 testes: 890 aprovados, 15 pulados, 0 falhas** |
| `SitesPortalLocationTest` (dentro da suíte) | 16 testes novos |
| PHPStan / Pint / TypeScript / build | 0 erros / ok / ok / ok |

## Migrations

- **Nome:** `2026_11_20_200000_create_municipalities_and_service_areas`.
- **Cria:** `municipalities` (5.571 municípios do IBGE) e `portal_listing_areas`.
- **Altera:** `portal_listings.municipality_id` e `service_requests.municipality_id`.
- **Execução:** ensaiada numa cópia do dump em rede isolada e aplicada em produção (676 ms).

## SHAs publicados

| Item | Valor |
|---|---|
| SHA anterior (produção) | `d83f6b5` (imagens `rollback-pre-sites01`: web `9dc82465d089`, worker `8eba63ada926`, scheduler `a52a59daeb5d`) |
| App | `8e0adb3` (funcionalidades), `fd35157` (GD e volume), `0eaab3c` (relatório) |
| Infra | `e6c1da6` (volume das imagens e submódulo) |
| Em produção | `fd35157` (web `vetorsmart-14`, imagem `df9c516b974c`; worker `cb0e0cd8fa27`; scheduler `bfc381f4e370`) |
| Trocas | 2, sem 502: 530/530 respostas 200 em cada, VetorOS 106/106 |
| Backup | `backups/vetorsmart_sites01_20261120_200309/` (dump com permissão 600 e `.sha256`, correio, executed, compose e sondas) |

## Saúde depois das mudanças

- **Containers:** web, worker e scheduler healthy.
- **Banco:** `migrate:status` sem pendências.
- **Logs:** nenhum ERROR desde a troca. O único registro do dia é o 554 do teste de SMTP das 19:05, já conhecido.
- **Sites:** vetorsmart.com.br, portal, subdomínio da #10, vetoros.com.br, abrasilsistemas.com.br e vetorleads.com.br respondem 200.

## Pendências e o que depende de validação em produção

1. **Região piloto real:** depende da adesão de prestadores reais ao Portal Regional, com autorização de publicação. Com eles, falta validar em produção a busca por área atendida, o card "Atende em" e o pedido iniciado no portal aparecendo no Meu Crescimento com a origem Portal Regional. Tudo isso já está validado com dados controlados.
2. **Sites já publicados:** só ganham a área estruturada e o novo layout de serviços depois de a empresa responder às perguntas e publicar de novo.
3. **Endereço no site:** agora é publicado só por opção (padrão: desligado).
4. **Geocodificação:** a instância pública do Nominatim atende o volume atual. Com crescimento, avaliar instância própria ou provedor pago.
5. **Dados de teste na #10:**
   - versão 6 do site;
   - serviço 7;
   - pedidos #7 e #8;
   - foto em `volumes/vetorsmart-websites/10`.

   Saem com `homolog:purge`.
6. **Infra:** as alterações locais do proprietário no `docker-compose.yml` (SMTP e volumes de outros sistemas) continuam sem commit. Só a linha do volume das imagens do VetorSmart foi versionada.
7. **Pendências anteriores sem mudança:** a entrega e o clique da confirmação do SMTP-01 seguem pendentes, porque falta uma caixa de homologação real.

## Restrições cumpridas

- Landing comercial, cobrança, Efí e autenticação: não foram alterados.
- Fluxos operacionais existentes (triagem, agenda, atribuição): preservados e cobertos pela suíte.
- Nginx não foi recriado. MySQL e Redis não foram alterados. O `.env` da infra não foi alterado.
- Recursos temporários removidos: MySQL descartável, servidor local, rede de ensaio e imagem do Playwright.
- Nenhuma credencial em relatórios ou commits.
