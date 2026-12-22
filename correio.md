No WSL, abra gateway/vetorsmart e corrija os botões do site público
do VetorSmart. Trabalhe localmente e preserve as alterações existentes.
Não faça push, deploy ou mudanças na VPS.

Problemas observados:
- “Solicitar orçamento” não leva o visitante a uma página útil.
- “Falar no WhatsApp” abre a página genérica do WhatsApp em vez da
  conversa com o prestador para combinar uma visita de orçamento.

1. Reproduza os dois problemas em um site local de prestador e registre
   o href gerado, o destino e a causa. Comece por
   resources/views/website/site.blade.php, pelo helper $requestLink,
   pelas rotas públicas e por resources/views/website/solicitar.blade.php.

2. Faça “Solicitar orçamento” abrir o formulário público do prestador
   correto. Quando o clique vier de um card de serviço, pré-selecione
   esse serviço. Confira os CTAs do cabeçalho, da seção principal, dos
   cards e do rodapé. Reaproveite o fluxo existente de solicitação e
   verifique se o envio gera uma solicitação para a empresa correta.
   Preserve a origem da solicitação quando o acesso vier do Portal
   Regional. Valide se o serviço recebido pertence à empresa do site.

3. Faça “Falar no WhatsApp” abrir a conversa direta com o número
   configurado pelo prestador, usando wa.me com número internacional
   em dígitos e mensagem codificada na URL. Confira o formato dos
   números já cadastrados e reutilize a normalização existente, se
   houver. Para números brasileiros com DDD e sem DDI, acrescente 55.
   Preserve números internacionais válidos. Se o contato estiver
   ausente ou inválido, omita o CTA e mantenha o formulário disponível.

   Mensagem sugerida:
   “Olá! Gostaria de agendar uma visita para orçamento. Quais horários
   estão disponíveis?”

   O visitante deve poder editar e enviar a mensagem. A visita só é
   combinada na conversa.

4. Valide com Playwright em desktop e celular. Clique nos CTAs, confira
   o formulário, o serviço pré-selecionado e o envio com dados de teste.
   No WhatsApp, confira o número completo e a mensagem decodificada no
   link, sem disparar mensagem real. Cubra o caso de prestador sem
   WhatsApp e o de serviço de outra empresa.

Ao terminar, reporte a causa de cada problema, os arquivos alterados,
os resultados dos testes e o comando mais rápido para repetir a
validação local.
