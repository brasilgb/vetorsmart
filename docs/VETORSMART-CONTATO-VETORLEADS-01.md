# Contatos e chat da página de vendas no VetorLeads

- O formulário da página de vendas (`POST /contato`) grava em `sales_contacts` e envia ao VetorLeads pela fila (`SendSalesContactToCrm`).
- Falhas aparecem em RootAdmin → Contatos Comerciais. `sales:send-contacts` tenta de novo a cada hora, por 7 dias. Repetir o envio não duplica o lead.
- O chat aparece só na página de vendas. Os sites das empresas e o painel não o carregam. A política de segurança (CSP) libera a origem do chat só nessa página e nas de acesso ligadas a ela.
- `sales_contacts` não tem `tenant_id`: são contatos da VetorSmart, não das empresas.

## Configuração

| Variável                | Uso                                      |
| ----------------------- | ---------------------------------------- |
| `VETORLEADS_URL`        | Endereço do VetorLeads, com `https://`   |
| `VETORLEADS_FORM_TOKEN` | Token de integração criado no VetorLeads |
| `VETORCHAT_WIDGET_KEY`  | Chave pública do chat, com 48 caracteres |

No VetorLeads, cadastre o produto VetorSmart em Produtos e serviços e o produto de chat `vetorsmart` com o domínio da página de vendas. Sem as variáveis, o formulário só grava o contato e o chat não aparece.
