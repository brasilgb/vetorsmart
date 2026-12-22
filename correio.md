# VetorSmart — Sites das empresas, Portal Regional e localização automática

Trabalhe em gateway/vetorsmart. Leia o correio.md, o executed.md e os relatórios recentes de Websites, Portal, Jornada e Meu Crescimento. Confirme a versão atual e reaproveite o catálogo de serviços, o editor de sites, o fluxo de publicação, o cadastro de municípios e a atribuição comercial existentes.

O objetivo é que o visitante encontre uma empresa que atende no seu município, confie no que vê no site e consiga solicitar o serviço certo. O assinante deve conseguir preparar e publicar esse site respondendo a perguntas simples.

## 1. Melhorar os sites públicos das empresas

- Cabeçalho com logo ou nome da empresa, navegação para Serviços, Quem somos, Onde atendemos e Contato, e botão principal “Solicitar orçamento”.
- Hero com foto própria da empresa, da equipe ou de um trabalho realizado. Ofereça uma imagem padrão por segmento quando faltar foto própria. Mostre o que a empresa faz, onde atende e como solicitar orçamento já na primeira tela.
- Seção “Quem somos” com apresentação, foto opcional e diferenciais. Exiba certificações, tempo de atuação e avaliações somente quando houver informação fornecida com fonte identificável.
- Seção “Serviços oferecidos” ligada ao catálogo. O assinante escolhe quais serviços publicar e em que ordem. Cada serviço pode ter descrição, foto e preço público ou “Sob consulta”. O botão abre o formulário com o serviço selecionado e permite trocá-lo. Valide o layout com um e com vários serviços. A quantidade de serviços é independente do número de usuários da equipe.
- Seção “Onde atendemos” com município-base, municípios atendidos e modalidade de atendimento. Deixe claro se a empresa recebe clientes, atende no endereço do cliente ou oferece ambas as opções.
- Rodapé com contatos públicos, horários, região e links úteis. Mostre endereço e “Como chegar” somente quando a empresa optar por publicar o endereço. Oculte campos opcionais vazios.
- Ofereça paletas por segmento e ajuste da cor principal. Garanta contraste, foco visível, navegação por teclado e boa leitura em celular. Use “Agendar online” quando o destino realmente permitir agendar. Para o chat, use “Atendimento online”.

## 2. Simplificar o editor “Meu site” e melhorar o SEO

Organize a edição no painel com perguntas em linguagem simples:

1. Como sua empresa deve aparecer no site?
2. Qual foto representa melhor seu trabalho?
3. O que sua empresa faz e o que a diferencia?
4. Onde fica sua empresa e em quais municípios ela atende?
5. O cliente vai até você, você vai até o cliente ou ambos?
6. Quais serviços você quer mostrar e em que ordem?
7. Quais contatos, horários e endereço podem aparecer publicamente?
8. Quais cores combinam com sua empresa?
9. Como sua empresa deve aparecer no Google?

Sugira título e descrição com base no nome, nos serviços e na região. Permita editar os dois e mostre uma prévia do resultado de busca. Reutilize o fluxo de rascunho, prévia em desktop e celular e publicação. Preserve os dados dos sites existentes.

Gere um H1 claro, título, meta description, canonical, dados de compartilhamento e dados estruturados a partir das informações públicas. Use imagens otimizadas e textos alternativos adequados. Confira canonical e sitemap quando a empresa tiver endereço padrão e subdomínio. Preserve as regras de indexação dos sites publicados e o noindex da prévia e da homologação.

## 3. Melhorar o Portal Regional

- Na busca principal, destaque serviço e município. Mantenha categoria e nome da empresa em “Mais filtros”, com uma maneira clara de limpar os filtros.
- Busque pela área atendida. Uma empresa sediada em Montenegro, RS, deve aparecer em uma busca por Salvador do Sul, RS, se declarou atender naquele município.
- Nos resultados, mostre nome, principais serviços, cidade-base, área atendida e acesso ao site. Use rótulos como “Sede em Montenegro, RS” e “Atende em Salvador do Sul, RS”.
- Diferencie um portal ainda sem empresas, uma região sem cobertura e uma busca sem correspondência. Em cada caso, ofereça uma ação adequada, como trocar o município, ampliar a região ou limpar os filtros.
- Preserve a participação voluntária e a regra de listar somente empresas elegíveis com site publicado. Organize a homologação de uma região piloto com prestadores reais que tenham autorizado a publicação. Enquanto não houver essa autorização, use dados controlados em homologação e registre o que falta validar em produção.

## 4. Implementar localização automática

- Adicione “Usar minha localização” ao lado do campo Município na busca do portal e no formulário de orçamento dos sites das empresas.
- Em HTTPS, solicite a permissão do navegador quando o visitante clicar. Mostre um estado de carregamento e mantenha a seleção manual acessível durante todo o fluxo.
- Use geocodificação reversa para obter município e UF e associar o resultado ao cadastro oficial já usado pelo VetorSmart. Avalie a integração existente ou selecione um provedor compatível com o volume esperado. Documente limites, configuração e tratamento de falhas.
- Mostre “Encontramos Salvador do Sul, RS” e permita confirmar ou alterar. Se houver recusa, demora, erro ou resultado ambíguo, oriente o visitante a escolher o município manualmente.
- Ao seguir do portal para o site da empresa, mantenha o município confirmado até o formulário. O visitante pode corrigi-lo, inclusive para solicitar atendimento em outra cidade. Se o município estiver fora da área cadastrada, mostre a cobertura da empresa e permita revisar a seleção.
- Use as coordenadas somente para identificar o município. Passe entre as páginas apenas o identificador ou o nome do município e a UF. Grave no pedido o município confirmado. Mantenha coordenadas precisas fora de URLs, logs da aplicação e métricas.
- Preserve a atribuição do Portal Regional durante a navegação e o envio do pedido. A cidade sugerida ou confirmada serve para localização e cobertura.

## 5. Homologar a jornada completa

Valide em desktop e celular:

1. Localização automática em Salvador do Sul, RS, com opção de corrigir o município.
2. Busca que encontra uma empresa sediada em Montenegro, RS, com cobertura em Salvador do Sul.
3. Card que distingue sede de área atendida e leva ao site da empresa.
4. Site com imagem no hero, apresentação, três serviços, área atendida, horários e rodapé.
5. Clique em um serviço que abre o orçamento com serviço e município preenchidos e editáveis.
6. Pedido de homologação que chega à empresa correta com o município confirmado e, quando iniciado pelo portal, aparece no Meu Crescimento com a origem comercial correspondente.
7. Localização negada ou indisponível, busca sem resultado, site com um único serviço e empresa sem foto própria.
8. Prévia, publicação, SEO e isolamento de edição e publicação entre empresas.

Você está autorizado a implementar, testar, fazer commit e push e implantar pelo fluxo do projeto, dentro deste escopo. Tome as decisões técnicas de rotina e siga até a homologação. Se depender de uma credencial externa ou da adesão de uma empresa real, conclua os itens independentes e registre o bloqueio específico. Preserve a landing comercial, a cobrança e os fluxos operacionais existentes.

Ao fechar, atualize o executed.md com funcionalidades entregues, URLs de homologação, evidências em desktop e celular, testes executados, eventuais migrations, SHAs publicados e o que ainda depende de validação em produção.
