# AcheGrupo — Diretório de grupos de WhatsApp
## Pedido nº 371 — SEXTA leva: mais 50 grupos garimpados
- **Ordem do dono em 2026-12-28:** alimentar o site com MAIS 50 grupos de WhatsApp reais, como GARIMPADOS (fixos, só saem com 'apagar garimpados'), com foto obrigatória, nome e descrição verdadeiros, categoria certa, priorizando as categorias mais vazias, sem repetir grupo já no site e com curadoria dura (nada de casa de aposta, golpe, ilegal ou risco com menor).
- **Aplicado:** `garimpados6_data()` + `seed_garimpados6()` + `maybe_seed_garimpados6()` em `lib.php`, gatilho na home em `index.php` e script `seed-garimpados6.php` (mesmo padrão das levas 1 a 5, marcador `data/garimpados6-seeded.txt`). Fonte: diretório público GruposdoWPP. Cada um dos 50 convites foi conferido na página oficial do WhatsApp (grupo existe, nome real) e cada foto retornou HTTP 200 antes de entrar na lista; nenhum código repete as levas 1 a 5. Fora da lista por curadoria: apostas/cassino, IPTV/pirataria, venda de contas de jogo, grupos descontinuados e adulto. Distribuição: Investimentos 2, TV 1, Vídeos 1, Concursos 1, Notícias 1, Desenhos 1, Vagas de Emprego 1 e reforço nas demais categorias (Jogos 5, Promoções e Cupons 4, Educação e Cursos 4, Tecnologia 4, Esportes 3, Academia e Fitness 3, e 2 em Moda e Beleza, Achadinhos, Negócios, Carros e Motos, Religião, Figurinhas, Pets e Animais, Receitas, Música e Outros 1).
- **Conferência:** após o deploy, a home dispara o seed uma vez; conferir os novos grupos nas buscas/categorias do site no ar e o total de garimpados (levas 1 a 5 somavam 208 dados semeados).
## Pedido nº 248 — Ranking SEMPRE sincronizado com os cliques reais
- **Ordem do dono em 2026-12-25 13:14:** cliques do Ranking sempre atualizados e reais, fáceis de entender.
- **Fonte única:** `groups_whats.clicks` — é dele que saem a página de Ranking (pódio e lista), a posição e os cliques no Meu Painel, as Análises do cliente e o ranking das Análises do admin, todos lidos do banco na abertura da página, com a MESMA ordenação (`clicks DESC, views DESC, created_at DESC`).
- **Correções:** (1) `security_headers()` agora manda `no-store` também pra `?p=ranking` (antes só admin e painel — o navegador/CDN podia servir uma cópia congelada do Ranking). (2) O 1º clique no Entrar com a estratégia Shopee ativa (nº 77) NÃO somava no contador do grupo (só abria o app); agora soma em `clicks` + série diária + total, igual a qualquer clique no Entrar — o redirecionamento pro app não muda. (3) O ranking de cliques do admin (`admin_analytics`) usava desempate por nome; agora usa o mesmo desempate do Ranking (`created_at DESC`), pra posição nunca divergir. (4) Abrir o Ranking não conta mais impressão (`fetch_groups(..., false)`). (5) Origem `ranking` virou origem válida nos eventos de clique (antes caía como 'direto').
- **Teste:** cliques reais no Entrar de um grupo no site no ar e conferência do número/posição no Ranking e no Meu Painel batendo com o admin (ver relato da publicação).
## Pedido nº 246 — LIMPEZA: apagar TODOS os grupos e contas de TESTE
- **Ordem do dono em 2026-12-25 01:53:** tirar do site todos os grupos de teste e todas as contas de clientes/usuários de teste criadas nas rodadas de teste da Central (ex.: 127A, 127B, 127C), deixando só conteúdo de verdade.
- **Aplicado (`lib.php`):** `cleanup_test_data_246()` roda UMA vez dentro de `db()` (marcador `cleanup246_done_v1` em `site_settings`). Grupo de teste = critério do nº 169 (nome com 127A/127B/127C ou palavra teste/testes/test/testing), descrição assumida de teste ('grupo de teste'/'teste do dono') ou dono comprovadamente de teste. Conta de teste = nome/e-mail com token de teste (teste/test/qa/exemplo/example/fake) ou domínio fictício (example.*, *.test, *.invalid, *.example). Apagar um grupo apaga também os registros ligados (notificações, estatísticas diárias, votos de link, denúncias, curtidas, salvos, eventos de clique, pagamentos não pagos e o registro do dia grátis); apagar uma conta apaga tokens, convites de afiliado, notificações, salvos e pagamentos não pagos dela.
- **Travas duras:** grupo `source='garimpado'` NUNCA é apagado (garimpado só sai com o comando 'apagar garimpados') e a conta dona dos garimpados fica; conta admin e o e-mail admin do config nunca são apagados; grupo/conta com pagamento REAL (pago/aprovado, valor > 0, id do provedor preenchido e não-teste) NÃO é apagado. Na dúvida, não apaga: o item fica gravado como `skipped_duvida` em `cleanup246_audit` pro dono decidir. Tudo que foi apagado também fica em `cleanup246_audit` (kind/item_id/label/detail/action) e os totais em `site_settings` (`cleanup246_groups_deleted`, `cleanup246_users_deleted`, `cleanup246_skipped`).
- **Conferência antes do deploy (site no ar):** busca por 'teste' e o sitemap mostravam exatamente 3 grupos de teste aprovados: nº 90 'Grupo Teste Afiliado 127A', nº 91 'Grupo Teste Convidado 127A' e nº 157 'Grupo teste QA 214'. Após o deploy, conferir as buscas por teste/127/QA zeradas e o sitemap sem esses grupos.
## Pedido nº 243 — CORREÇÃO: pop-up do Monte seu pacote EXATAMENTE igual ao mockup v1
- **Reprovado pelo dono em 2026-12-25 00:12:** o pop-up do nº 240 saiu totalmente diferente do desenho aprovado. Refeito SÓ o visual, funções idênticas (mesma barrinha 12–720h de 12 em 12, mesmo campo `custom_hours240`, mesmo checkout Pix `?p=destacar`).
- **Cartão branco SUSPENSO no meio da tela** (também no celular, nada de folha de baixo): centrado, cantos bem arredondados (28px), sombra suave, página escurecida e levemente desfocada atrás.
- **Dentro, na ordem do mockup:** raio dourado em círculo dourado clarinho + título 'Monte seu pacote' + X em círculo cinza no canto; subtítulo cinza 'Arraste e escolha quanto tempo de destaque você quer'; número gigante '72 horas' com pílula verde '3 dias' ao lado (abre em 72h, como no desenho); barrinha verde com bolinha grande verde de borda branca e sombra, trilho preenchido em verde até a bolinha, pontas 12h/720h; caixa verde clarinha com 'Preço por 12h', 'Quantidade — N impulsos de 12h' e 'Total' verde grande, linhas separadas por fiozinho; linha da economia com etiquetinha em círculo verde-claro: 'No pacote de 30 impulsos cada 12h sai por R$ 2,03' (preço em negrito, vindo do melhor pacote pronto); botão verde grande 'Pagar R$ X com ◆ Pix'; rodapé cinza 'Pix gerado aqui no site, ativação automática'.
- **Saíram do pop-up** (não estavam no mockup): caixas amarelas de Horas/Dias, botão Cancelar, texto do saldo sem validade e o rodapé fixo separado.
## Pedido nº 240 — Pop-up do Monte seu pacote + SALDO de impulsos no Meu Painel (parte 2 do nº 239)
- **Pop-up (`?p=planos`, `index.php`):** o botão 'Montar pacote agora' abre um POP-UP (`.pl240-modal`, mesmo padrão dos pop-ups do painel: centrado no desktop, folha de baixo no celular, fecha no X/Cancelar/fundo/Esc) com barrinha de **12 em 12h, de 12h até 720h**; caixas lado a lado com **HORAS e DIAS** equivalentes (72h = 3 dias); resumo ao vivo com **preço por 12h (valor-mestre do motor do nº 239)**, **quantidade de impulsos** e **TOTAL**; frase de economia ao vivo com o melhor pacote pronto (menor preço por impulso: "no pacote de N impulsos cada 12h sai por R$ X — você economizaria R$ Y nesta quantidade"); botão **'Pagar R$ X com Pix'** que envia pro checkout Pix próprio do site (`?p=destacar`, campo novo `custom_hours240`).
- **Saldo de impulsos (`lib.php`):** compra de pacote pronto ou montado grava `payments.impulse_qty240`; na confirmação do pagamento (`confirm_payment`/`confirm_order_payment`, após a trava de ativação única do nº 223) os impulsos viram **SALDO em `users.impulse_balance240`, SEM validade** (`impulse_credit240`), em vez de aplicar direto num grupo. Compras comuns/antigas (sem `impulse_qty240`) seguem o fluxo anterior.
- **Meu Painel (`index.php`):** cartão dourado de saldo com a quantidade, "sem validade", formulário pra usar em qualquer grupo aprovado (grupo + quantidade) e botão rápido "Usar 1 impulso neste grupo (+12h Premium)" em cada grupo no ar. Uso pela rota `?p=usar-impulso240` → `impulse_use240()`: baixa atômica do saldo e **+12h por impulso no `highlight_until`, somando** se já houver destaque ativo.
- **Teste:** (ver relato da publicação) compra simulada do pacote de 10 em cópia local SQLite: saldo 10 → uso de 1 impulso → saldo 9 e +12h conferidos no grupo; páginas no ar conferidas após o deploy.
## Pedido nº 233 — CORREÇÃO do nº 232: SÓ o FAQ entra; os outros itens ficam de fora por enquanto
- **Decisão do dono em 2026-12-24 19:14:** do pacote SEO do nº 232, aplicar SOMENTE o bloco de perguntas e respostas (FAQ) no fim da inicial, antes do rodapé, em caixinhas expansíveis no estilo que o site já tem, com as buscas reais do assunto e respostas próprias. Regra de segurança mantida: nada de mexer no design nem na estrutura aprovados.
- **Mantido (item 1 do nº 232):** seção "Como fazer no WhatsApp: criar, entrar, sair e divulgar grupos" (`#como-whatsapp`), depois do FAQ existente, com as 6 perguntas de `faq_como232()` e entrada no schema FAQPage da home.
- **Retirados nesta correção (voltaram ao estado anterior ao nº 232 e ficam só como ideia pra quando o dono mandar):** (2) textinho de abertura nas categorias + editor no Admin > Categorias; (3) nome/alt descritivos das fotos (alt voltou a "Foto do grupo de WhatsApp <nome>", uploads voltaram ao nome padrão e o sitemap de imagens saiu); (4) regeneração do sitemap a cada publicação (cache do `sitemap.php` voltou a 1h, sem namespace de imagens).
## Pedido nº 232 — Pacote SEO seguro (estudo do gruposwhats.app): SÓ ACRÉSCIMOS, sem mexer no design nem na estrutura [itens 2, 3 e 4 substituídos pela correção nº 233 acima]
- **Aprovado pelo dono em 2026-12-24 19:11 com a condição:** só blocos NOVOS em áreas novas; nada muda de lugar nem de aparência no que já foi aprovado. Nenhum CSS novo, nenhuma classe visual nova nas páginas públicas — os blocos novos reusam as classes existentes (.box, .seo-text, .faq-box/.faq-q/.faq-a).
- **(1) Bloco novo no FIM da inicial, antes do rodapé:** seção "Como fazer no WhatsApp: criar, entrar, sair e divulgar grupos" (`#como-whatsapp`), DEPOIS do FAQ existente (que não muda), em caixinhas expansíveis no mesmo estilo, com as 6 buscas reais — como criar, como entrar pelo link, como sair, como excluir, como adicionar alguém e como divulgar um grupo de WhatsApp — com respostas próprias (`faq_como232()` em `lib.php`) e entrada no schema FAQPage da home.
- **(2) Textinho de abertura em cada categoria:** bloco NOVO logo depois da busca e antes dos resultados (`category_intro_html232()`), mirando 'grupos de whatsapp de <tema>', com texto padrão gerado de `category_seo()` e texto personalizado editável no **Admin > Categorias** (bloco novo "Textos de abertura das categorias (SEO)", salva em `site_settings` como `cat_intro_232_<slug>`; vazio volta ao padrão; máx. 600 caracteres). Nenhum cartão muda de lugar, ordem ou aparência. Área Adulto 18+ fica fora (noindex/portão).
- **(3) Fotos dos grupos descritivas (invisível pro visitante):** alt de TODAS as fotos públicas de grupo (cartão comum, Premium, ranking e página do grupo) padronizado pra `grupo de whatsapp <nome>` (`group_photo_alt232()`); uploads NOVOS de foto/banner de grupo ganham nome de arquivo `grupo-de-whatsapp-<nome>-xxxx.webp` (`process_image_upload(..., $seoName232)`); foto externa do WhatsApp não pode ser renomeada, então ela entra no **sitemap de imagens** com `<image:title>grupo de whatsapp <nome></image:title>`.
- **(4) Sitemap regenerado a cada publicação:** o `sitemap.php` já era dinâmico (montado do banco a cada requisição — grupo publicado/aprovado entra sozinho na próxima leitura); o cache caiu de 1h pra 5 min e o sitemap ganhou o namespace de imagens do item 3.
## Pedido nº 230 — URGENTE Antifraude: botão LIBERAR não funcionava (grupo voltava pros bloqueados)
- **Relato do dono em 2026-12-24 18:39:** na lista de bloqueados, clicar em 'Liberar — publicar este grupo' não fazia nada visível: o grupo continuava bloqueado e não publicava (caso do print: 'FIGURINHAS INFINITA', duplicado removido no nº 146).
- **Causa raiz:** `dedupe_figurin_infinita_146()` roda em TODA carga de `db()`: o clique até aprovava, mas na página seguinte a rotina via 2 aprovados com o mesmo nome e rebloqueava o liberado em silêncio. Além disso, a ação não conferia o resultado gravado nem mostrava confirmação específica, e falha de CSRF caía na aba errada.
- **Correção (`lib.php` + `index.php`):** (1) nova `approved_duplicate_for_230()` — se já existe grupo IGUAL no ar (mesmo convite ou mesmo nome normalizado, link não quebrado), o Liberar NÃO publica o segundo e mostra AVISO VERMELHO na tela nomeando o grupo já publicado (nº e nome) e o caminho pra publicar este no lugar (bloquear/excluir o do ar primeiro); nunca falha em silêncio. (2) Coluna `released_by_owner_230`: a liberação do dono é marcada e a deduplicação do nº 146 NUNCA mais desfaz uma liberação expressa do dono. (3) Após gravar, a ação RELÊ o status: só com `approved` confirmado mostra a confirmação verde 'Grupo "…" liberado e PUBLICADO! Ele saiu da lista de bloqueados e já está no ar' (flash na tela, cartão sai da lista no reload); se não gravou, mostra erro visível. (4) CSRF vencido volta pra aba de origem (Antifraude) com o aviso, não pra Grupos.
## Pedido nº 225 — Admin Clientes: 'Detalhe' vira BOTÃO VERDE com POP-UP completo do cliente
- **Pedido do dono em 2026-12-24 18:23:** o linkzinho 'Detalhe' de cada cliente no Admin > Clientes vira um BOTÃO destacado em VERDE e abre um POP-UP com TODAS as informações do cliente.
- **Aplicado (só `index.php`, aba `clientes` do admin):** botão `.btn-detalhe225` (fundo verde #00a859, texto branco, negrito, sombra) no lugar do link; cada cliente ganha um modal próprio (`.cli225-overlay`/`.cli225-modal`) que abre no clique, fecha no X, no botão Fechar, clicando fora ou com Esc.
- **Blocos do pop-up (tudo de dados reais do banco, nada inventado):** grade de resumo (total INVESTIDO = soma dos `payments` aprovados do cliente, entradas/cliques, visualizações, impressões, nº de grupos, destaques ativos, nº de sites e nº de pagamentos aprovados) · bloco Conta (cadastro, nº da conta, e-mail, banido) · bloco Sites e grupos (site desta instalação — AcheLinks Grupos WhatsApp, `gruposwhatsapp.achelinks.com.br` — com cada grupo dele: categoria, status, plano/vencimento pelo `planLabel`, cliques/entradas, visualizações, estado do link, cadastro e atalho Ver grupo) · bloco Destaques ativos · bloco Investimento com cada pagamento aprovado (valor, grupo, plano, data) e o total. A linha do cliente na lista também passou a mostrar o total investido.
- **Nota de escopo:** os sites da família têm bancos separados; este pop-up reúne, pelo casamento conta/e-mail, os sites com presença encontrados no banco desta instalação (hoje, este site). Nenhum número de outro site foi inventado.
## Pedido nº 223 — Segurança do assinante, parte 2: NUNCA cobrar duplicado (complemento do nº 222)
- **Pedido do dono em 2026-12-24 18:09:** evitar COBRANÇAS DUPLICADAS. Aplicado no checkout próprio, em `lib.php` + `index.php` + `cron.php`:
- **(1) Identificação única da compra:** nova `checkout_key223()` (usuário+grupo+plano+duração+valor) gravada em `payments.checkout_key`. O POST de confirmação roda sob trava de arquivo por compra (`checkout_lock223`) e, enquanto um Pix daquela compra estiver aguardando, `find_reusable_pending223()` REUSA a mesma linha e redireciona pra página do MESMO Pix — clique duplo, F5/recarregar o POST, tentar de novo ou repetir a chamada nunca cria linha nova nem chama o provedor de novo (a geração por linha já usava X-Idempotency-Key, nº 109/111). Linha cuja geração de Pix falhou é reusada na retentativa (mesma idempotência). Pix vencido/cancelado não é reusado. O botão "Gerar Pix" também se desativa ao enviar (texto "Gerando seu Pix…").
- **(2) Um pagamento = uma ativação só:** nova `claim_activation223()` — UPDATE atômico `pending → approved` com `activation_count=1` e `paid_db_at223=CURRENT_TIMESTAMP` (relógio do banco). Webhook repetido, polling da página e cron ao mesmo tempo: só o primeiro reivindica e ativa; os demais veem 0 linhas e não somam nem um minuto a mais. `confirm_payment()` e `confirm_order_payment()` passaram a usar o claim + a detecção abaixo.
- **(3) Duplicidade mesmo assim = detecta, devolve e avisa:** `duplicate_original223()` reconhece a mesma compra paga duas vezes (mesmo id do provedor em duas linhas, ou Pix coexistentes: a segunda linha foi criada antes de a primeira ser paga/ativada — comparação sempre no relógio do banco, `created_at` × `paid_db_at223`). `handle_duplicate223()` NÃO ativa de novo, marca a linha `duplicate_refunded`/`duplicate` com `duplicate_of`, pede o reembolso integral automático na API oficial (Orders: `POST /v1/orders/{id}/refund`; fluxo antigo: `POST /v1/payments/{id}/refunds`, com X-Idempotency-Key própria), avisa o comprador no sininho, registra em `autonomia_log` + `duplicate_last_223` e mostra o alerta na aba Admin > Pagamentos (se o reembolso automático falhar, o alerta pede a devolução manual e a Central tenta de novo a cada ciclo). `duplicate_scan223()` roda em `autonomia_run()`/cron como rede de segurança (retenta reembolsos e trata pares aprovados coexistentes, sempre com a original = quem ativou primeiro). Renovação legítima (linha criada DEPOIS da ativação anterior) não é duplicidade e ativa normal.
- **Teste (cópia local SQLite, PHP 8.3, servidor embutido):** lint OK nos 4 arquivos; 3 POSTs de confirmação seguidos (clique duplo + recarregar) geraram UMA linha de pagamento só; com Pix salvo, novo POST deu 302 pra `?p=pix&pay=` da MESMA linha; claim chamado 3× ativou 1×; segunda linha coexistente paga foi marcada duplicada sem mudar `highlight_until`; renovação posterior ativou normal e a varredura não gerou falso positivo. Reembolso real não foi exercitado (sem token de produção no ambiente de teste): o caminho usa os endpoints oficiais documentados e, se o provedor recusar, a linha fica `duplicate` com alerta no admin e retentativa automática — nunca some em silêncio.
## Pedido nº 199 — Checkout: caixa 'Por que destacar' RECOLHIDA (3 motivos + botão expandir) e CPF/pagamento na frente
- **Pedido do dono em 2026-12-24 15:50:** no checkout do destaque, a caixa enorme 'Por que destacar no AcheLinks?' ocupava a tela toda e empurrava CPF/pagamento pra baixo.
- **Aplicado:** nova `plan_benefits_collapsed_html_199()` em `lib.php`, usada SÓ no checkout (`?p=destacar`, página 'Checkout do destaque' em `index.php`): título + só os 3 primeiros motivos visíveis; motivos 4 (Topo da categoria) e 5 (Divulgação no Facebook) ficam escondidos (`hidden`) atrás do botãozinho **Expandir** (vira **Recolher** ao abrir, com `aria-expanded`). Quem não expandir vê a página limpa, com o campo de CPF e o botão de gerar o Pix logo na frente, sem rolar pela caixa inteira. As demais páginas que usam a caixa completa (`plan_benefits_html()`) não mudaram.
## Pedido nº 194 — Botãozinho RANKING ao lado do título Premium na inicial
- **Pedido do dono em 2026-12-24 15:33:** no espaço vazio à direita do título da seção Premium da inicial, um botãozinho de Ranking com troféuzinho, pra pessoa clicar e ir direto pra página de Ranking (nº 186/187).
- **Aplicado:** link `.premium-rank-btn194` dentro do `.premium-head` (em `index.php`, no `$premium133`), com `margin-left:auto` (fica à direita, alinhado com o título), ícone `trophy` já existente em `icon_svg()` e destino `?p=ranking`. CSS no fim de `assets/style.css`; versão do CSS subida pra `style.css?v=194`.
- **Visual:** pequeno e discreto — pílula creme de borda dourada fina, texto dourado escuro de .78rem, sem poluir a seção; encolhe um pouco em telas ≤380px.
## Pedido nº 192 — Meu Painel: posição no RANKING em destaque em cada grupo
- **Pedido do dono em 2026-12-24 15:28:** em cada grupo do cliente no Meu Painel, um bloco visível com a posição dele no ranking de cliques, pra ele ver que existe um ranking e se motivar a subir nele.
- **Regra igual à da página de Ranking (nº 186/187):** grupos no ar (aprovado, link ok, dentro do prazo), sem adulto e sem grupo de teste, ordenados por `clicks DESC, views DESC, created_at DESC`; a página mostra o top 50. O painel consulta a lista elegível inteira (sem contar impressão) só pra localizar quem está além do 50.
- **No ranking (1º–50º):** faixa dourada em destaque no cartão, com troféu, "Seu grupo está em N° no ranking", os cliques reais e toque levando pra `?p=ranking`.
- **Além do 50º:** faixa motivadora com a posição atual e "Faltam X cliques pra você entrar no ranking" — X = cliques do 50º − cliques do grupo + 1, dos cliques reais.
- **Fora por situação:** faixa verde-clara dizendo que ainda não está no ranking e o motivo real (em análise, bloqueado, fora do ar ou link quebrado; grupo 18+ não entra no ranking geral), com os cliques que faltam pra superar o último colocado quando há ranking, sem prometer entrada só com cliques. Nenhum número inventado.
- **Visual:** bloco compacto `.mp-rank192` dentro do cartão aprovado do painel (entre as estatísticas e o tempo restante), sem poluir o cartão; CSS embutido no `layout()` de `index.php`.
## Pedido nº 185 — Cabeçalho novo: só logo, sino e Meu Painel + menu de 3 tracinhos com gaveta de Categorias
- **Cabeçalho:** ficam SÓ a logo, o sino de notificações (quando logado) e o botão **Meu Painel**. Saiu o **Sair** do cabeçalho (a função continua existindo **dentro do Meu Painel**, link "Sair da conta" no topo do painel), saiu o Admin e, deslogado, saíram Entrar/Enviar grupo do cabeçalho (Meu Painel leva pra tela de entrar; Divulgar segue no menu inferior).
- **Três tracinhos:** botão hambúrguer ao lado da logo abre a **janelinha lateral (gaveta)** da esquerda, com fechar no X, no fundo escuro ou no Esc.
- **Categorias na gaveta:** bloco Categorias mostra as **4 primeiras** e o botão **Ver todas as categorias** EXPANDE o resto (vira "Ver menos" e CONTRAI). Links usam `category_url()` (Adulto +18 passa pelo portão de idade). A gaveta fica preparada pra novos blocos (marcador `drawer-blocks-185` no HTML).
- CSS do nº 185 no `layout()` de `index.php` e no fim de `assets/style.css`; versão do CSS subida pra `style.css?v=185`.
## Pedido nº 171 — Novo benefício do destaque: 'seu grupo no topo da categoria'
- **Pedido do dono em 2026-12-24 12:17:** o benefício 'o seu grupo no topo da categoria' entra nos textos de benefícios E funciona de verdade.
- **Textos:** item novo nº 4 nas três versões do quadro 'Por que destacar no AcheGrupo?' (`plan_benefits_text()`, `plan_benefits_list_html()` e `plan_benefits_html()` em `lib.php`, usadas no FAQ, no Meu Painel e no checkout): "Topo da categoria: seu grupo no topo da categoria dele — quando alguém clica na categoria do seu grupo, ele aparece primeiro, lá em destaque no topo daquela categoria, com o selo Premium." Na página de planos (`?p=planos`), a fileira de benefícios ganhou o 4º item **Topo da categoria** (ícone de troféu dourado), ao lado de Topo da home, Selo Premium e Mais cliques.
- **Funcionando:** nova garantia dura `category_paid_first_171()` em `lib.php`, aplicada em `index.php` DEPOIS da ordenação por recomendação (nº 159) sempre que a página é de categoria: todo grupo com destaque ativo vem antes de todos os grátis, no topo daquela categoria (ordem relativa dentro de cada bloco preservada), paginado já nessa ordem. O tratamento premium é o do `group_card()` (moldura dourada, selo PREMIUM, botão dourado). Quando a categoria tem grupo destacado, a página 1 mostra no topo a faixa dourada "Em destaque nesta categoria: N grupo(s) destacado(s) aparece(m) primeiro, aqui no topo desta categoria, com o selo Premium."
- **Sem mudar o nº 143:** na inicial o pago segue SÓ no carrossel Premium (fora de Em Alta/Recentes) — categoria é outra superfície.

## Pedido nº 167 — APROVADO FINAL: seção Premium exatamente no design do mockup v11
- **Aprovado pelo dono em 2026-12-24 09:33 e aplicado:** a seção Premium da inicial fica EXATAMENTE como `cartao-premium-achegrupo-mockup-v11.webp`. Este pedido consolida e substitui os nºs 162 a 166.
- **Título da seção:** só a coroa dourada + "Premium" (sem subtítulo).
- **Cartão:** creme de borda dourada fina com textura (brilho dourado suave em diagonal, coroa de marca d'água quase invisível no canto superior direito, brilhinhos discretos); selo dourado PREMIUM dentro do cartão, em cima da foto com uma distâncinha, um pouquinho pra esquerda; foto redonda (112px, anel dourado) mais embaixo alinhada ao texto; nome em letra limpa; descrição em 2 linhas; impressões à esquerda e botão verde "Entrar no grupo" à direita sobre a linha fina dourada; mesma altura em todos os cartões do carrossel.
- CSS consolidado no bloco do nº 167 no fim de `assets/style.css`; versão do CSS subida pra `style.css?v=167`.

## Pedido nº 156 — Quarta leva de garimpados: 61 grupos novos em 21 categorias
- **Nova leva de garimpagem (ordem do dono em 2026-12-24 01:55):** 61 grupos reais garimpados em diretórios públicos (GruposBrasil, GruposdoWPP, OnGrupos e páginas oficiais dos grupos), mirando ~50 entradas novas e priorizando as categorias com poucos grupos e as categorias novas do nº 135. Distribuição: Vagas de Emprego 6, Promoções e Cupons 5, Amizade 4, Viagem e Turismo 4, Negócios 4, Profissões 4, Concursos 3, Moda e Beleza 3, Religião 3, Desenhos 3, Redes Sociais 3, Vídeos 3, Esportes 2, Memes e Zoeira 2, Carros e Motos 2, Receitas 2, Notícias 2, Figurinhas 2, Jogos 2, Pets e Animais 1, Frases e Mensagens 1.
- **Regras das levas anteriores mantidas:** links de convite oficiais `chat.whatsapp.com` copiados de páginas reais (nunca montados), zero duplicados contra os 81 convites já cadastrados (conferido por código de convite), NADA de aposta/sinais, rifas ou dinheiro fácil, nada com qualquer insinuação envolvendo menores e nenhum grupo adulto nesta leva.
- **Cadastro:** dados em `garimpados4_data()`/`seed_garimpados4()` (`lib.php`), uma única vez pelo `seed-garimpados4.php` ou pelo gatilho `maybe_seed_garimpados4()` na home (marcador `data/garimpados4-seeded.txt`). Entram com `source='garimpado'` (só interno, nº 21) e FIXOS sem prazo de 24h (nº 37), marcados pra futura remoção quando o dono disser "apagar garimpados". Na inserção cada convite é revalidado (`probe_invite`): revogado/quebrado não entra; duplicado nunca entra.

## Pedido n. 148 - Correcao do endereco oficial para gruposwhatsapp.achelinks.com.br
- Endereco oficial novo: https://gruposwhatsapp.achelinks.com.br (corrige o endereco do Pedido n. 142).
- - Servidor: dominio estacionado no site whatsapp.achelinks.com.br, mesma pasta public_html e mesmo deploy Git; DNS conferido, SSL vitalicio solicitado.
  - - Codigo: site_url, Sitemap e .htaccess passam pro endereco novo; o host antigo (e www) redireciona tudo com 301 pro novo.
## Pedido nº 146 — Contagem aberta, busca paginada e duplicado de Figurinhas removido
- **Conta aberta (admin):** o total antigo somava o cadastro inteiro (91) enquanto as páginas só mostram quem está no ar (~21). Agora `group_counts_open()`/`group_counts_open_text()` em `lib.php` separam, com a mesma regra das listas públicas (aprovado + dentro do prazo + link não quebrado): **no ar agora / expirados-fora do ar / aguardando análise / bloqueados / total do cadastro**. A conta aberta aparece na Visão Geral e na aba Grupos do admin; o cartão "Grupos no ar" usa a mesma conta. Nas Análises, grupos por categoria e pagos × gratuitos ativos também só contam quem está no ar; na aba Categorias a coluna virou "Grupos no ar".
- **Busca e categoria alcançam todos:** busca/categoria não cortam mais no LIMIT 60 padrão — buscam todos os grupos no ar que casam (pool de 1000) e paginam de 20 em 20 (parâmetro `sp`, "X grupo(s) no ar · Página X de Y", botões Anterior/Próxima, âncora `#resultados`), no mesmo estilo da paginação dos Recentes (nº 145).
- **Duplicado removido:** `FIGURINHAS INFINITA` aparecia 2× em Figurinhas. `dedupe_figurin_infinita_146()` (roda em `db()`, idempotente) mantém no ar só a linha de maior alcance e tira as demais do ar como bloqueadas com o motivo registrado (nada apagado; reversível no admin). Reforço: `fetch_groups()` nunca mostra o mesmo convite 2× na mesma lista.

## Pedido nº 142 — Migração pro endereço whatsapp.achelinks.com.br
- **Endereço oficial novo:** `https://whatsapp.achelinks.com.br` (domínio mãe `achelinks.com.br` comprado na Hostinger em 2026-12-23, fatura paga de R$ 39,99, status Ativo conferido no hPanel antes de migrar).
- **`site_url`:** atualizado no `config.php` do servidor pro endereço novo (dele derivam links, retorno/webhook do Pix/Mercado Pago e SEO) e no `config.example.php`; fallbacks de URL em `lib.php`/`index.php` e a linha `Sitemap:` do `robots.txt` também apontam pro novo. Caixa de e-mail e o usuário interno dos garimpados NÃO mudaram.
- **Endereço antigo não quebra:** `achegrupo.store` e `www.achegrupo.store` redirecionam TUDO com **301 permanente** pro mesmo caminho em `https://whatsapp.achelinks.com.br` (regra no `.htaccess`).
- **Servidor (hPanel):** site próprio `whatsapp.achelinks.com.br` criado com implantação Git do mesmo repositório (auto-deploy na main), SSL vitalício ativo, mesmo banco SQLite e uploads copiados do site antigo; conferido no ar (inicial, sitemap, robots e 301 do antigo).
## Pedido nº 139 — Notificação de link quebrado com botão CORRIGIR LINK (complemento do nº 138)
- **Botão na notificação:** toda notificação aberta do tipo `link_broken` (a do nº 138, disparada quando um visitante avisa que o link não funcionou, e as da revalidação do nº 3) agora traz o botão verde **CORRIGIR LINK** na caixinha do sininho — renderizado na hora a partir de `type`+`group_id`, então vale também pras notificações abertas criadas antes desta mudança. O **e-mail** da notificação (`notify_owner_link_broken()` em `lib.php`) também traz a ação, com o endereço direto da correção.
- **Destino direto pra edição daquele grupo:** o botão leva pra `?p=painel&corrigir=<id>#corrigir-<id>` — o painel abre já no cartão daquele grupo, com o formulário de correção destacado (título, explicação, âncora e foco no campo) e o botão **CORRIGIR LINK — Salvar e validar**. O alerta de link quebrado no topo do painel também ganhou um CORRIGIR LINK por grupo quebrado.
- **Ao salvar, valida na hora e volta ao normal:** o salvamento usa o handler `?p=atualizar-link` (o mesmo do nº 2/3): valida o link novo na hora (`fetch_invite_meta()` — formato oficial do WhatsApp, duplicado e carência do grátis seguem barrados, com erro voltando pra própria correção daquele grupo); link aceito atualiza o grupo, limpa `link_down_since`/votos de quebra, resolve sozinha a notificação aberta (`resolve_link_notifications()`) e mostra a confirmação de que o grupo voltou ao normal com o selo "Link funcionando" — o aviso de problema some do painel e do sininho.

## Pedido nº 137 — Cards da inicial: SÓ impressões (olhinho); visualizações e cliques só dentro da página do grupo
- **Correção do nº 136 (vale esta, não a anterior):** nos CARDS da tela inicial e das listas (cartão comum `group_card()` e cartão Premium `premium_card()`, em `lib.php`) o contador é SÓ o olhinho com o total de **IMPRESSÕES** reais do grupo — cada exibição do cartão nas listas conta 1 impressão (`record_impressions()`, pedido nº 27), somando o histórico real já registrado na coluna `impressions`.
- **Visualizações e cliques NÃO aparecem mais no card:** eles ficam DENTRO da página do grupo (as duas caixinhas de contadores seguem lá, sem mudança) e continuam no Meu Painel e nas Análises/admin como estavam. Nenhum número inventado.
- **Número exibido já inclui a exibição atual:** `record_impressions()` agora recebe as linhas por referência e soma 1 também no contador em memória, então o total mostrado no cartão é exatamente o total gravado no banco naquela carga da página.

## Pedido nº 134 — Meu Painel: Destacar vai pro checkout, sem pagar nem seletor no cartão + texto da caixa verde
- Reforço do nº 130 a partir do print do dono de 2026-12-23 21:30: conferido o bloco inteiro do Meu Painel (`?p=painel`) — nenhum cartão tem formulário de pagamento, seletor de plano/prorrogação expressa nem botão "Pagar com Pix e manter no ar"; os únicos formulários do cartão são Editar, Atualizar link (sem custo, quando quebrado) e Excluir. Os botões **Destacar meu grupo / Prolongar / Fazer upgrade** seguem como links pra página de planos/checkout (`?p=planos&grupo=<id>`), onde a pessoa escolhe o plano e paga lá.
- **Caixa verde:** sai a ideia de "Escolha um plano logo abaixo — Pix aqui no site"; a caixa verde final do painel (`mp-benefits-final`) ganhou o complemento: "Pra ganhar mais tempo de divulgação, clique no botão **DESTACAR MEU GRUPO** do seu grupo: ele leva pra página de planos, onde você escolhe o plano e paga lá, no checkout do site."
- Versão do CSS subida pra `style.css?v=134` pra furar cache de quem ainda via o painel antigo no aparelho.

## Pedido nº 133 — Premium no topo da inicial, logo abaixo das categorias, em carrossel no design aprovado v4
- **Posição:** a seção Premium (só grupos pagos, destaque ativo) segue no topo da inicial, **logo abaixo da fileira de categorias** e acima do Em Alta e dos Recentes (que seguem em lista, do nº 132).
- **Design v4** (`secao-premium-carrossel-achegrupo-mockup-v4.webp`; v1 exagerado e v2 sem o toque foram superados): minimalista com toque premium suave. Slide mais **estreito que a tela** (86% no celular; o próximo cartão aparece pela metade do lado, convidando a deslizar). Cartão novo `premium_card()` em `lib.php`: creme clarinho, **borda dourada fina** (1,5px), brilho dourado suave no canto superior direito, sombra quente discreta, **foto redonda com anel dourado**, selo **PREMIUM** dourado pequeno (só ele, sem VIP), nome em **letra elegante serifada**, resumo curto (primeira frase, até 12 palavras, `premium_summary()`), cliques e botão verde **Entrar no grupo** na base; cartão inteiro clicável pra página do grupo.
- **Cabeçalho da seção:** coroa dourada (ícone SVG novo `crown` em `icon_svg()`), "Premium" e o subtítulo "Grupos pagos selecionados". Embaixo do carrossel, **bolinhas de posição** (a ativa vira pílula dourada) e "deslize para ver mais ›"; o script das bolinhas agora mede a largura real do slide (86% + gap).
- CSS do nº 133 em `assets/style.css` e embutido no layout (`style.css?v=133`).

## Pedido nº 132 — Inicial reorganizada: Premium em carrossel, Em Alta e Recentes em lista
- **Premium (antiga "Destaques"):** a seção só de grupos pagos (destaque ativo, fixa, sem rotação) virou **carrossel** na inicial: um grupo por slide (`.premium-track` com rolagem horizontal e snap, bolinhas `.premium-dots` clicáveis e a dica "Deslize para o lado"), no lugar da grade.
- **Selo do pago é só Premium:** a fitinha "VIP" sobre a foto saiu do cartão (`group_card()` em `lib.php`), as classes do cartão pago viraram `card-premium`/`btn-join-premium` (mesmo visual dourado) e o único selo visível do pago é o **Premium amarelo** (`premium_badge()`).
- **Em Alta em lista vertical com Ver mais:** Em Alta e Recentes usam `.home-list` (um anúncio abaixo do outro, cartão em linha: foto redonda à esquerda, informações e botão Entrar à direita). Em Alta mostra **4** e o restante fica num `<details class="home-more">` com o **"Ver mais"**; Recentes mostra tudo em lista. A rotação inteligente do nº 115 segue valendo pras duas seções.
- CSS do nº 132 em `assets/style.css` e embutido no layout (`style.css?v=132`). Testado localmente (PHP + SQLite, dados de teste): seções na ordem Premium → Em Alta → Recentes, 2 slides Premium, Em Alta com 4 antes do Ver mais e nenhum "VIP"/"Destaques" na inicial.

## Pedido nº 131 — Horário de Brasília no site inteiro + atividades do admin compactas
- **Fuso corrigido:** nenhum fuso era definido e o PHP usava o do servidor (o registro do admin aparecia 2h na frente: 23h quando em Fortaleza/Brasília eram 21h). Agora `lib.php` — carregado por todos os pontos de entrada (index, cron, webhook, sitemap, seeds) — faz `date_default_timezone_set('America/Sao_Paulo')` no topo, `db()` executa `SET time_zone = '-03:00'` na conexão MySQL (os `created_at` com `CURRENT_TIMESTAMP` nascem na hora local) e o `.htaccess` reforça `php_value date.timezone "America/Sao_Paulo"` quando o PHP roda como módulo. Vale pra tudo que grava/exibe hora: registro de atividades, publicações, vencimentos, cliques, painel do cliente e admin. Registros novos a partir do deploy já nascem certos; registros antigos gravados na hora do servidor não foram reescritos (mexer neles deslocaria vencimentos).
- **Atividades recentes compactas:** na Visão Geral do admin o bloco virou um `<details>` contraído por padrão — só a barrinha com título + contagem + "Expandir"; no toque expande (vira "Contrair") com a lista em caixa de altura limitada (220px, rolagem interna), sem poluir a tela inicial do painel. CSS `.acts-*` em `assets/style.css`.

## Pedido nº 130 — Meu Painel: sem pagar dentro do painel + caixa verde única no fim da lista
- **Nada de pagar dentro do Meu Painel:** removidos de cada cartão o seletor de planos (que incluía a opção de prorrogação expressa) e o botão de pagar com Pix, além das caixas de oferta com botões de pagamento (expressa/planos) e do convite pra pagar do dia grátis. A caixa do grupo expirado (`expired_panel_actions_html()` em `lib.php`) também perdeu os formulários de pagamento e os benefícios repetidos. Pagamento é só no checkout: os botões **Destacar meu grupo / Prolongar / Fazer upgrade** de cada cartão agora levam pra página de planos (`?p=planos&grupo=<id>`), onde a pessoa escolhe o plano e segue pro pagamento.
- **Caixa verde única e sempre por último:** a caixa de informações **'Por que destacar no AcheGrupo?'** (benefícios, sem convite pra pagar embaixo) aparece **uma vez só**, acrescentada depois do laço dos cartões, no **final da lista de links** do painel — quando a pessoa cadastra links novos, os cartões entram e a caixa desce, ficando depois do último link, nunca no meio nem repetida por cartão. A linha curta do nº 129 que entrava no meio da lista (depois do primeiro grupo) foi removida.

## Pedido nº 125 — Afiliados 'Compartilhe e ganhe' (20 min configurável)
- Página do cliente `?p=compartilhar` igual ao mockup v3 (ícones grandes, blocos uniformes): saldo de destaque, Como funciona em 3 passos, Seu link de convite com Copiar/Compartilhar (WhatsApp), Seus resultados e o aviso do bônus/teto. O passo 3 usa SEMPRE o valor configurado (`affiliate_reward_minutes()` em `lib.php`, `site_settings.affiliate_reward_minutes`, padrão **20 min** — o mockup ainda dizia 30, regra final do dono é 20 configurável), nunca fixo.
- Regras: prêmio de 20 min (configurável) por convidado que publicar o **primeiro grupo aprovado** (cadastro normal ou aprovação manual no admin); convidado não paga nada e ganha **+6h** no primeiro anúncio grátis (soma no `free_expires_at`); teto de **48h/mês** por afiliado; saldo em `users.affiliate_balance_minutes` acumula no Meu Painel e é usado quando quiser (`?p=usar-saldo-afiliado`: vira `highlight_until` do grupo escolhido, somando ao destaque ativo). Convite: link `?p=criar-conta&ref=<código>` (código único por usuário em `users.affiliate_code`, guardado em sessão+cookie de 30 dias no clique), registro em `referrals125` no cadastro da conta (criar-conta e entrar-conta/register).
- Painel: grupo ativo ganha os botões **DESTACAR** e **COMPARTILHAR E GANHAR** (o segundo abre a página); o Meu Painel mostra o saldo acumulado.
- Admin (Comercial > **Afiliados**): configuração dos minutos do prêmio (padrão 20, salva em `site_settings`) e a lista de cada afiliado com **saldo em minutos** e **quantas pessoas trouxe** (entraram / publicaram o 1º grupo / total ganho).

## Pedido nº 124 — Página de planos aprovada (mockup v4)
- Nova página `?p=planos` igual ao mockup v4 aprovado em 2026-12-23 19:21: título "Destaque seu grupo" (grupo em verde), subtítulo "Mais gente entrando no seu grupo, todos os dias", benefícios em fileira única (Topo da home · Selo Premium · Mais cliques), seção "Escolha o plano" com cartões idênticos e alinhados (bolinha na mesma coluna à esquerda, preço à direita), planos e preços vindos da configuração do admin (`plans_config()` — hoje 7d R$ 9,90 · 15d R$ 19,90 com selo dourado "MAIS ESCOLHIDO" e pré-selecionado · 30d R$ 29,90), prorrogação expressa +24h R$ 2,90 em cartão dourado destacado com selo "RÁPIDO" e botão próprio "Prolongar agora", seção "Quem já divulgou aqui" com o carrossel de avaliações do nº 94 (mesmas frases) e a lista "Publicados agora há pouco" com grupos REAIS recém-publicados (mesma consulta do nº 94, atualiza sozinha, com tempo relativo), e botão fixo "Continuar pro pagamento" que envia pro checkout Pix do próprio site (nº 109/111, POST `?p=destacar`) com o grupo escolhido (seletor quando a conta tem mais de um grupo aprovado). Sem grupo/conta, os botões levam pra entrar/cadastrar grupo. CSS próprio `pl124` embutido na página; helpers em `lib.php` (`plans_reviews_html_124`, `plans_recent_html_124`, `plans_time_ago_124`).

## Pedido nº 123 — Cartões de links do Meu Painel compactos, botão Análises e botões alinhados
- Cartão compacto: saíram a linha completa de estatísticas (impressões/plano) e o bloco Status do link/verificado em; no cartão fica só visualizações · cliques, de forma sutil. Botão Análises em cada cartão abre as estatísticas completas daquele link. Botões de ação (Destacar/Prolongar, Análises, Editar, Excluir) alinhados na mesma fileira e altura (flex:1 1 0, min-height 47px) em todos os cartões. CSS na versão style.css?v=123.

## Pedido nº 117 — Painel do cliente aprovado (mockup v1), com estado vazio
- Meu Painel refeito igual ao mockup aprovado em 2026-12-23 18:30 (`painel-cliente-achegrupo-mockup-v1.webp`), com os 3 ajustes do dono: (1) SEM o cabeçalho com logo do desenho — o site mantém o cabeçalho dele e o painel começa no título "Meu Painel" + subtítulo "Gerencie seus grupos publicados" + cartão de resumo verde-claro (grupos publicados e cliques no total, contados dos dados reais); (2) SEM a barra de navegação de baixo do desenho — o site mantém a dele e o painel vai do título até o último grupo; (3) ESTADO VAZIO: conta sem nenhum link cadastrado vê só o estado vazio limpo ("Você ainda não divulgou nenhum grupo" + botão "Divulgar meu primeiro grupo"), sem cartão de resumo e sem cartões de grupo — os cartões só aparecem quando cadastra um link.
- Cada grupo no seu cartão (`.mp-card`): foto redonda (ou inicial do nome sem foto), nome, selo da situação (PREMIUM · Destaque dourado, ● No ar · Grátis verde, Expirado cinza; bloqueado/em análise quando for o caso), cliques, tempo restante ("Restam X dias/horas", "Saiu do ar ontem/hoje/em dd/mm", fixo pros garimpados) com barrinha de progresso e botões por situação: Prolongar (Premium), Destacar meu grupo (no ar grátis), Fazer upgrade (expirado) — todos apontando pras opções de plano/Pix do próprio cartão —, Editar (novo handler `?p=editar-grupo`, só do dono: nome, categoria, descrição e regras) e Excluir (handler que já existia). Alertas de link quebrado/expirados, status do link, estatísticas, atualizar link quebrado e os formulários de plano/expressa/expirado seguem dentro do cartão. CSS do nº 117 embutido no `layout()` em `index.php`, versão do CSS subida pra `style.css?v=117`.

## Pedido nº 116 — Botões de categoria de volta ao tamanho menor
- Os botões/chips de categoria da inicial tinham aumentado (pedido nº 88: círculo de 68px, ícone de 40px, largura de 88px). Voltaram ao tamanho menor e compacto: círculo `.cat-icon` de 48px (44px em telas ≤380px), ícone `.ic-cat` de 26px (24px), `.cat-row a` com largura máxima de 64px, fonte de .74rem e espaçamento de 10px; chips `.chips a` com padding de 6px 11px e fonte de .85rem. Proporcionais ao restante da página, sem perder a legibilidade no celular.
- Correção aplicada nos dois lugares onde o tamanho grande vivia: `assets/style.css` (bloco do nº 116 no fim do arquivo) e o CSS embutido no `layout()` em `index.php` (que vem depois do link do CSS e venceria o arquivo externo), com a versão do CSS subida pra `style.css?v=116` pra furar o cache.

## Pedido nº 113 — Antifraude: botões com nome, falso positivo de adulto e fluxo certo
- **Botões com nome e texto sempre visível:** todos os botões da aba Antifraude usam a classe `adm-act` com cor de texto forçada (no CSS inline do admin e no `style.css?v=113`; `.btn-ghost` também ganhou cor explícita) — nada de botão branco sem texto. Nomes claros: "Liberar — publicar este grupo", "Manter bloqueado", "Revalidar link (não libera nem bloqueia)", "Bloquear este grupo", "Excluir definitivamente", "Manter publicado — limpar marcação (já revisei)", "Voltar pra Antifraude (decidir de novo)". Ação destrutiva (Bloquear/Excluir/Liberar) pede confirmação com o nome do grupo. Novas ações no handler: `keep_blocked`, `delete_group` e `restore_blocked`; liberar grupo fora da categoria adulta também tira a marca `is_adult`.
- **Grupo que sumiu:** nova seção "Grupos recentes — todos os status" na Antifraude, com os 20 grupos mais recentes de qualquer status e o botão "Voltar pra Antifraude", que devolve o grupo pra lista de bloqueados pra o dono decidir de novo, sabendo.
- **Falso positivo de adulto corrigido:** detecção de adulto só com sinal real — palavra-chave adulta no nome/descrição (safada, novinha e similares) e/ou imagem explícita. A palavra "figurinhas" é removida do texto antes da busca: "figurinhas" sozinho NUNCA é adulto. `novinha/novinho` saiu da lista de referência a menor (é palavra adulta, não idade). Correção única no banco (`fix_adult_false_positive_113()`, marca `fix113_done`): tira `is_adult` sem palavra adulta real, devolve grupo de figurinhas pra categoria Figurinhas e LIBERA grupo bloqueado só por motivo adulto sem palavra adulta real.
- **Fluxo certo:** a análise é silenciosa pro cliente; bloqueio automático SÓ no claro (aposta/slot/cassino, golpe inequívoco, ilegal — incluindo referência sexual a menor — e link que não é o convite oficial). O resto publica e o sinalizado cai no admin com TUDO: nome, foto, categoria, descrição, LINK do grupo, cliente (nome/e-mail via JOIN) e motivo, pro dono dar o veredito final. Adulto fora da área 18+, descrição explícita dentro do +18 e links extras no texto viraram sinalização (revisão), não bloqueio.

## Pedido nº 111 — Checkout TRANSPARENTE do Mercado Pago (Orders API) com Pix
- Complemento técnico do nº 109, conforme a documentação oficial do Mercado Pago: o "checkout invisível" é o **Checkout Transparente** e, no Brasil, a criação passa pela **Orders API**. A página de checkout do próprio site (identidade visual do AcheGrupo, sem sair do site) agora cria o Pix por `POST /v1/orders` (`mp_create_pix_order_111()` em `lib.php`: `type=online`, `processing_mode=automatic`, `total_amount`, pagador com e-mail/nome/CPF, `transactions.payments[0]` com `amount`, `payment_method={id: pix, type: bank_transfer}` e `expiration_time=PT30M`; idempotência `achegrupo-order-<nº do pedido>`). A resposta traz `transactions.payments[0].payment_method.qr_code` (copia e cola) e `qr_code_base64` (imagem) — exibidos na página `?p=pix` como no nº 109. Nova coluna `mp_order_id` (migração automática em `db()`) guarda o `ORD...`; o id da transação (`PAY...`) segue em `mp_payment_id`.
- **Confirmação sozinha, dois caminhos:** (1) **webhook** (`webhook.php`) aceita a notificação de **order** (evento de Order assinado no painel do MP — Suas integrações > Webhooks — apontando pra `webhook.php`) e confirma com `confirm_order_payment()`; (2) o **polling** da página (`?p=pix-status` → `payment_sync_status()`) consulta `GET /v1/orders/{id}`. Só ativa com order `processed`/`accredited`, valor pago cobrindo o valor da linha e `external_reference` = nº do pedido (idempotente, igual à trava do nº 35). Order cancelada/expirada/falha marca a linha pra página avisar o comprador.
- **Reserva sem regressão:** se a Orders API recusar a criação, o erro real fica em `pix_last_error_111` (Admin > Configurações > Integrações, linha do nº 111) e o fluxo do nº 109 (`POST /v1/payments`) gera o Pix como reserva — nenhum checkout trava por causa da troca de API.
- **Requisitos de conta (fora do código):** Access Token de **produção** no `config.php` (o site já tem) e **chave Pix cadastrada** na conta do Mercado Pago. Se o erro da API indicar falta de chave, o admin grava o passo exato em `pix_key_hint_111` (app/site do MP > área Pix > cadastrar chave Pix na mesma conta do token) e a linha do nº 111 no admin mostra esse passo ao dono.
- **Teste de produção pendente do dono:** o sandbox do MP não processa Pix, então a prova final é um Pix real de valor simbólico (prorrogação expressa) pago no banco do dono, conferindo a confirmação cair (página/webhook) e o plano ativar. Sem o pagamento real do dono, essa etapa não tem como ser concluída pelo código.

## Pedido nº 109 — Checkout PRÓPRIO com Pix, sem sair do site
- Sai o redirecionamento pra tela externa de pagamento (a antiga preferência de checkout foi aposentada): planos (7/20/30 dias), prorrogação expressa (+24h) e renovação passam TODOS pelo checkout na própria página, com o design do site.
- Fluxo: a pessoa escolhe o plano em `?p=destacar` → confirma na página de checkout do site informando o **CPF de quem vai pagar** (a API de Pix exige o documento do pagador; validado por `cpf_valid_109()` e NÃO gravado no banco — vai só na chamada) → o site cria o Pix direto na API de pagamentos (`POST /v1/payments`, `payment_method_id=pix`, com a credencial que já funcionava no site, chave de idempotência = nº do pedido) → redireciona pra página DO SITE `?p=pix&pay=<id>`, que mostra o **QR Code** e o **código copia e cola** ali mesmo (guardados na linha do pagamento: `pix_qr_base64`, `pix_copy_paste`, `pix_expires_at` — migração automática em `db()`; Pix vale 30 min). Sem o CPF, a primeira versão publicada em 2026-12-23 recusava a geração ("Não foi possível gerar o Pix agora") — o erro real da API fica registrado em `pix_last_error_109` e aparece em Admin > Configurações > Integrações.
- Confirmação sozinha, sem a pessoa sair do site: a página do Pix pergunta a cada 5s pra `?p=pix-status&pay=<id>` (JSON, só do dono do pagamento), que reconsulta o pagamento na API (`payment_sync_status()` em `lib.php`) e ativa via `confirm_payment()`; o **webhook** (`webhook.php`) segue como segundo caminho, com a mesma confirmação reconsultada e idempotente de antes. Pago = destaque/expressa ativado na hora, sem comprovante e sem ativação manual.
- **Nada de nome/logo do provedor pro comprador na hora de pagar:** removidos do resumo do checkout, do botão, dos botões do painel ("Pagar com Pix e manter no ar"), das caixas de oferta (pós-cadastro, prazo acabando, grupo expirado, grupo fora do ar), do FAQ, dos termos e dos e-mails de vencimento. O provedor segue citado só nas áreas internas do dono (admin) e neste README. O CSP `form-action` voltou a ser só `'self'`.
- Teste pendente de pagamento real: gerar um Pix de valor simbólico (expressa) numa conta de teste, pagar e conferir a confirmação cair (página/webhook) e o plano ativar — exige o pagamento no banco do dono.

## Pedido nº 103 — Antifraude calibrada: cautelosa, NÃO rígida
- `antifraud()` (`lib.php`) agora retorna `[status, motivoInterno, notaRevisao, mensagemPublica]` e só bloqueia (`blocked`) com sinal **forte e claro**: link que não é o convite oficial `chat.whatsapp.com`, marca de aposta conhecida (Blaze, Betano, Bet365, Pixbet, Sportingbet, Tigrinho, Fortune Tiger/Ox) ou combinação de termos de aposta (2+ famílias, ou 1 família + contexto de aposta/dinheiro — variações da mesma palavra contam como 1 sinal só), frase inequívoca de golpe (Pix em dobro, lucro/renda garantida, senha do cartão, código de verificação etc.) ou 2+ sinais fracos de golpe combinados, adulto explícito/marca adulta fora da categoria Adulto 18+, descrição explícita em grupo +18, risco envolvendo menor (+18: qualquer referência; demais categorias: contexto sexual com menor ou pedofilia) e 3+ links extras no texto.
- **Sinal fraco/duvidoso não barra mais:** 1 termo genérico isolado (aposta, esquema, clique e ganhe, sexo/+18 fora de contexto etc.), 1–2 links extras ou menção comum a menor fora de contexto adulto → o grupo **publica** e fica marcado **internamente** na nova coluna `review_note` (migração automática em `db()`), visível só na aba **Admin > Antifraude > "Publicados marcados pra revisão posterior"**, com ações "Limpar marcação (revisado)" e "Bloquear". Grupo legítimo comum aprova limpo, sem marcação.
- Regras claras de formulário/negócio seguem com mensagem pública própria: banner obrigatório, formato das imagens, descrição mínima, duplicado no ar e carência de 7 dias do grátis. Status de bloqueio padronizado em `blocked` (a antifraude antiga gravava `block`, que a lista de bloqueados do admin não enxergava; a aba Antifraude também lista os legados).
- **Bloqueio com tela clara (nº 102/58):** ao barrar por fraude/proibido, a pessoa vê mensagem pública **genérica e clara** ("Este grupo não pôde ser publicado. Confira se o link é o convite oficial…"), sem citar a análise antifraude; o motivo detalhado fica só no banco/admin e na notificação interna.
- Testado: grupo legítimo comum (Figurinhas) aprova limpo; grupo com termo fraco isolado aprova com marcação de revisão; caso claro de fraude (aposta com marca + Pix em dobro) bloqueia com mensagem pública genérica.

## Pedido nº 90 — Título da home com frases digitando
- Sai o título fixo "Encontre seu grupo de WhatsApp" da home. No lugar, um efeito de digitação no H1 do hero: digita a frase, pausa, apaga e digita a próxima, em ciclo, com cursor verde piscando.
- Frases do ciclo (na ordem): "Grupo de namoro", "Grupo +18", "Grupo de amizade", "Grupo de figurinhas", "Grupo de futebol", "Grupo de vagas de emprego" e "Grupo de promoções e cupons". A primeira frase já aparece escrita (sem JavaScript o título não fica vazio) e o H1 tem `aria-label` descritivo pra leitores de tela.
- Respeita `prefers-reduced-motion`: nesse caso não digita/apaga, só troca a frase inteira a cada 2,6s e o cursor não pisca.
- Nas páginas de categoria o título segue fixo ("Grupos de WhatsApp de <categoria>"), sem animação. CSS do nº 90 em `assets/style.css` (`?v=90`) e embutido no layout; script leve inline junto ao hero, sem dependências.

## Pedido nº 80 — Painel admin organizado: UM cabeçalho só e nada repetido
- **Cabeçalho único no admin:** o `layout()` detecta as páginas do admin (título `Admin`) e NÃO empilha mais o cabeçalho público do site, o rodapé nem o menu inferior nelas. No admin vale só o cabeçalho do modelo aprovado (nº 79): logo à esquerda, sininho (denúncias) e círculo de perfil (Segurança) à direita, título "Painel Administrativo", as 4 áreas e as sub-abas da área ativa. Vale também pras telas de acesso ao admin (login, criar/redefinir senha, bloqueado, acesso negado), que antes abriam com o cabeçalho público em cima.
- **Visão Geral sem repetição:** seletor de período único (a pílula); os indicadores passaram a ser do período escolhido (visitas, cliques, conversão, novos grupos) + grupos no ar e clientes cadastrados; o Resumo financeiro e moderação segue com os totais (recebido MP, destaques ativos, bloqueados, denúncias). Saíram da Visão Geral os blocos que duplicavam outras abas: lista de destaques ativos/vencendo (= Comercial > Planos), últimos pagamentos e receita por dia (= Comercial > Pagamentos) e o gráfico/resumo de período duplicado (= Visão Geral > Análises). Ficam na Visão Geral, uma vez só: indicadores, resumo, atividades recentes e acessos rápidos, com uma linha apontando onde cada detalhe mora.
- **Cada ferramenta no seu submenu (mapa do nº 75/76):** Visão Geral = Visão Geral + Análises (rótulo corrigido, sem "(em Visão Geral)"); Operação = Grupos, Clientes, Categorias, Denúncias, Antifraude; Comercial = Planos, Banners (rótulo corrigido, sem "e destaques" — destaque é em Planos), Pagamentos, Shopee; Configurações = E-mail, Gerais, Integrações, Administradores, Segurança. Nenhuma função foi removida; visual da referência (nº 79) mantido. CSS público com versão nova (`style.css?v=80`) pra furar o cache.

## Pedido nº 79 — Visual do admin igual à referência do dono (estrutura do nº 76 fica)
- Só o VISUAL mudou; estrutura, abas, rotas (`aba=`) e funções do nº 76 seguem iguais. Cabeçalho do admin com logo à esquerda e sininho (denúncias, com ponto quando há abertas) + círculo de perfil (Segurança) à direita; título "Painel Administrativo" + subtítulo cinza "Gerencie e acompanhe tudo do AcheGrupo".
- 4 botões de área COM ÍCONE (casa=Visão Geral, camadas=Operação, gráfico=Comercial, engrenagem=Configurações): ativo PREENCHIDO no verde da marca `#00a859` com texto/ícone brancos, inativos brancos com borda cinza. Abaixo, as sub-abas da área ativa em pílulas (ativa verde-clara). Sem verde-azulado (teal) no admin.
- Seções com ícone verde no título e seletor de período em pílula ("Últimos 30 dias" etc., ligando no `periodo` que já existia). Cartões brancos arredondados: ícone em quadradinho verde-claro, NÚMERO GRANDE VERDE, rótulo cinza e mini onda verde-clara no canto inferior direito. Visão Geral: "Principais indicadores" (Grupos no ar, Visitas, Cliques em Entrar, Clientes) e "Resumo financeiro e moderação" (Recebido MP, Destaques ativos, Bloqueados antifraude, Denúncias) — mesmos dados reais de antes.
- Acessos rápidos em grade de quadradinhos com ícone de linha verde + nome: Grupos, Clientes, Planos, Banners, Denúncias, E-mail, Shopee e Análises (os mesmos destinos de antes). Mesma linguagem visual (fundo branco/cinza claro, verde da marca, cartões e títulos) aplicada a Operação, Comercial e Configurações via o CSS do admin.

## Pedido nº 77 — Shopee em 2 cliques no botão Entrar (SUBSTITUI o nº 74)
- SEM tela de passagem (a do nº 74 foi removida). Fluxo do concorrente, decisão do dono em 2026-12-23: **1º clique** em Entrar no grupo abre a Shopee pelo **link de aplicativo** (abre direto no app da Shopee, não na web), plantando o rastreio de afiliado (sub_id achegrupo); a pessoa volta e continua **na mesma página**. **2º clique** vai pro convite do grupo e conta o clique do grupo.
- Com JavaScript, `shopee_flow_script()` (em `index.php`, só entra quando a estratégia está ativa) intercepta o 1º clique: marca o cookie, conta o clique da Shopee por beacon na rota `?p=shopee&via=js` (sem sair da página) e abre o link de aplicativo em nova aba/app. Sem JavaScript, a reserva é o servidor: `?p=entrar` sem cookie conta a Shopee, marca o cookie e redireciona pro link de aplicativo; com cookie, vai direto pro grupo.
- Marcação por cookie `achegrupo_shopee`, validade configurável no admin (padrão **24h**; chave `shopee_cookie_hours`). Dentro da validade, todo clique vai direto pro grupo.
- Admin > **Shopee**: liga/desliga (`shopee_passage_enabled`), campo do **link de aplicativo** (`shopee_app_link`; vazio cai pro link já salvo em `shopee_affiliate_link` do nº 74), validade em horas e **contadores separados** — Shopee (`primeiro_shopee`) x grupo (`shopee_grupo`), também separados na aba Análises. Desligado ou link vazio = Entrar direto pro grupo.
- Portão de idade (+18), link quebrado e grupo fora do ar seguem valendo antes de qualquer clique.

## Pedido nº 69 — SEO: guias de Promoções e Futebol + 404 real de guia
- Novos guias em `guides()` (`lib.php`), no mesmo formato dos guias de Figurinhas e Vagas: `/guia/grupos-de-whatsapp-de-promocoes-e-cupons/` (ligado à categoria Promoções e Cupons, com alerta anti-golpe de cupom) e `/guia/grupos-de-whatsapp-de-futebol/` (ligado à categoria Futebol, sem aposta: casa de aposta segue bloqueada).
- Como `sitemap.php` lista todos os `guides()`, os 2 guias novos entram no sitemap automaticamente.
- Guia inexistente (`?p=guia` com slug fora de `guides()`) agora responde HTTP 404 de verdade (`http_response_code(404)` em `index.php`), em vez de 200 com "Guia não encontrado".

## Pedido nº 49 — Cuidados com grupos +18
- Grupos +18 só aparecem dentro da área/categoria Adulto 18+ (nunca na home, destaques ou listas gerais; sitemap também os exclui).
- Portão de idade: tela "Você tem 18 anos ou mais?" antes da lista e também antes da página do grupo e do botão Entrar — sem confirmar, nada adulto é entregue.
- Nada explícito no site: foto e banner de grupo +18 nunca são exibidos (cartão, página do grupo e Open Graph usam um selo neutro 18+); valem só nome, descrição (antifraude barra descrição explícita e qualquer referência a menor) e link. Foto remota do convite é descartada no cadastro +18.
- Aviso na área e na página do grupo adulto: o AcheGrupo é só um diretório, não administra nem participa dos grupos; o conteúdo é responsabilidade dos donos de cada grupo.
- Botão Denunciar em todo grupo +18 com motivos prontos e análise prioritária (reports.priority, admin lista prioritárias primeiro); suspeita envolvendo menor = remoção imediata de todos os grupos do anunciante + banimento da conta (users.banned).
- Termos de uso em ?p=termos cobrindo a área adulta, linkados no rodapé e no portão de idade.

## Pedido nº 59 — Terceira leva de garimpados: 17 grupos Adulto +18
- 17 grupos adultos garimpados em 2026-12-22 (Grupoteca 10, GruposZap 1, GruposdoWPP 1, GruposBrasil 2, HotClube 3), com nome confirmado na página de convite do WhatsApp e convite ativo conferido no navegador; dados em `garimpados3_data()`/`seed_garimpados3()` (`lib.php`), cadastro único pelo `seed-garimpados3.php` ou pelo gatilho `maybe_seed_garimpados3()` na home (marcador `data/garimpados3-seeded.txt`).
- Entram na categoria Adulto 18+ com `is_adult=1`, `source='garimpado'` só interno (nº 21) e FIXOS sem prazo de 24h (nº 37), valendo todas as regras do nº 49: só dentro da área Adulto, atrás da confirmação de maioridade, fora da home/destaques/busca geral/sitemap, e foto nunca exibida (selo neutro 18+).
- Na inserção cada convite é revalidado (`probe_invite`): revogado/quebrado não entra; duplicado de link já existente é barrado. Descrições não explícitas e sem referência a menor de idade.

Site 100% automático: o dono só recebe o dinheiro na conta (Mercado Pago).
Sem atendimento, sem comprovante, sem ativação manual.

## Como funciona
- **Visitante (grátis, sem cadastro):** busca, Destaques, Em alta, Recentes e categorias.
  Adulto 18+ fica em área separada, atrás de confirmação de maioridade.
  Página do grupo: foto, categoria, descrição/regras, cliques, selo de destaque,
  botão Entrar (link oficial `chat.whatsapp.com`) e Denunciar.
- **Cadastro em 2 etapas (pedido nº 1):** (1) o cliente cola o link de convite — o site valida e busca nome e foto do grupo automaticamente; (2) **banner obrigatório** (horizontal 2:1, até 10 MB, recorte e otimização automáticos com GD; sem banner não conclui), foto (a buscada do link ou enviada), categoria, nome, descrição (mínimo 20 caracteres), regras por caixinhas, cidade/estado opcionais e aviso por e-mail na aprovação. A página do grupo mostra o banner no topo, foto, nome, descrição, regras e o botão Entrar.
- **Dono de grupo:** conta grátis, cadastra o grupo. A **antifraude** (`lib.php`) analisa banner, foto, nome e descrição
  aprova ou bloqueia na hora: link oficial válido, sem golpe/spam,
  **casa de aposta bloqueada sempre**, adulto só na categoria Adulto 18+.
- **Destaque pago:** 7 dias R$ 9,90 · 20 dias R$ 19,90 · 30 dias R$ 29,90.
  Checkout do **Mercado Pago** no próprio site. O webhook (`webhook.php`)
  confirma o pagamento na API do Mercado Pago e ativa o destaque na hora;
  renovação soma ao vencimento; vencido sai do destaque sozinho.
- **Status do link (pedido nº 2):** selo "✓ Link funcionando" (verde) ou
  "✕ Link não está funcionando" (vermelho) no cartão e na página do grupo, com a
  data da última verificação. Na página do grupo, o visitante vota com
  "O link não funcionou" / "Entrei, está funcionando" (1 voto por visitante a
  cada 24h; 3+ avisos de quebra disparam a queda do selo mesmo sem resposta do
  WhatsApp). O site revalida os convites sozinho: durante as visitas e no
  `cron.php` (destaques a cada 6h, demais a cada 24h); resultado inconclusivo
  nunca derruba o selo. Link revogado/expirado/grupo lotado sai de todas as
  listas até o dono atualizar o link pelo painel (sem custo, com validação na
  hora e selo voltando sozinho). O painel mostra alerta destacado quando algum
  link do cliente cai e avisa o dono por e-mail na transição.
- **Painel do anunciante + notificação de link quebrado (pedido nº 3):** quem
  divulga tem conta e painel próprios com a lista dos grupos dele, cliques de
  cada um, status do link e plano/vencimento, além de uma central de
  **notificações** (sininho com contador de não lidas no menu). Quando um
  visitante marca "O link não funcionou" **ou** a revalidação automática
  detecta o link caído, o sistema notifica o anunciante **na hora**: grava o
  aviso no painel (tabela `notifications`) e envia e-mail pro cadastro dele
  pedindo um link de convite novo no WhatsApp e a atualização pelo painel.
  Enquanto o aviso estiver aberto não repete (sem spam); ao atualizar o link
  (validado na hora) ou a revalidação confirmar que voltou, o aviso é
  resolvido sozinho e o selo volta pra "Link funcionando". No painel dá pra
  marcar notificações como lidas (uma ou todas).
- **Visibilidade grátis x pago (pedido nº 4):** GRÁTIS entra só na lista da
  categoria e nos Recentes, com cartão simples, depois dos pagos na busca e na
  categoria, sem selo e com estatísticas básicas no painel. PAGO (Destaque):
  faixa de Destaques na home, topo da categoria e da busca, selo dourado de
  Destaque + selo de Verificado, cartão maior mostrando o banner na lista,
  prioridade no Em Alta, presença nos "Grupos relacionados" das páginas de
  outros grupos (pagos primeiro), estatísticas completas no painel e
  prioridade na revalidação de link (a cada 6h, contra 24h do grátis). A home
  e as primeiras posições são sempre de quem paga (`paid_first_order()` e
  `group_card()`/`panel_stats_html()` em `lib.php`).
- **Grátis só por 1 dia (pedido nº 5):** todo grupo aprovado — inclusive os
  garimpados de outros sites, que entram pela mesma aprovação — fica visível
  por apenas **24 horas** a partir da aprovação (`free_expires_at` em
  `lib.php`) e depois **some do site sozinho**: listas, busca, página do
  grupo e botão Entrar (`visible_sql()`/`is_visible_on_site()`). Os únicos
  que ficam são os **pagos**, pelo prazo do plano (`highlight_until`: 7, 20
  ou 30 dias); pagar depois que o grátis venceu faz o grupo voltar pelo
  prazo do plano. No painel, cada grupo grátis mostra a **contagem
  regressiva** do dia grátis e o botão **"Pagar e manter no ar (Mercado
  Pago)"**; o sistema avisa no painel e por e-mail quando faltam **6h ou
  menos** e quando o grupo **sai do ar** (`process_free_expiry()`, tipos de
  notificação `free_expiring`/`free_expired`, uma vez por grupo, rodando no
  `cron.php` e nas visitas à home/painel). Grupos aprovados antes da regra
  recebem o prazo no backfill da migração (aprovação + 24h).
- **Grupos garimpados (pedido nº 6):** 13 grupos reais garimpados em
  2026-12-21 nos diretórios GruposBrasil e GruposZap (Amizade, Figurinhas,
  Promoções e Cupons ×2, Vagas de Emprego, Futebol ×2, Jogos ×2, Tecnologia,
  Música, Filmes e Séries e Vendas), cadastrados com foto e descrição como
  divulgação **gratuita**, marcados com `source='garimpado'` e o selo
  "Garimpado · grátis" no cartão (`garimpados_data()`/`seed_garimpados()` em
  `lib.php`). O cadastro roda uma única vez pelo `seed-garimpados.php`
  (idempotente, com marcador em `data/`); os links foram normalizados pra
  forma oficial `chat.whatsapp.com/<código>` e o status do link é verificado
  na hora do cadastro. Como todo grátis (pedido nº 5), ficam no ar por 24h;
  permanência longa é de quem paga. Sem apostas, rifas, adulto ou renda fácil.
- **Segunda leva de garimpados (pedido nº 36):** mais 50 grupos garimpados em
  2026-12-22 (GruposBrasil 18, BuscaGrupos 10, GruposdeWhats 10, GruposZap 9,
  AllGrupos 3), sem repetir os 13 da primeira leva, nas mesmas condições:
  `source='garimpado'` só interno (sem tag pública, pedido nº 21), grátis por
  24h. Dados em `garimpados2_data()`/`seed_garimpados2()` (`lib.php`), cadastro
  único pelo `seed-garimpados2.php` (marcador próprio em `data/`). Antes de
  inserir, cada convite é **revalidado** na página oficial do WhatsApp: quem
  falhar fica de fora; duplicado de link já existente no banco é barrado.
- **Prorrogação expressa (pedido nº 8):** quando o prazo (grátis ou pago)
  está acabando, o painel mostra a oferta "Quer que seu grupo fique mais
  tempo?" com os cliques do grupo e a opção mais barata e rápida ao lado dos
  planos de 7/20/30 dias: **+24 horas por R$ 2,90** (`express_price()` em
  `lib.php`; nos pagamentos, `plan_days = 1`). Não é destaque: ela prorroga o
  prazo ativo — soma +24h no `free_expires_at` de quem está no dia grátis
  (ou já saiu do ar) e +24h no `highlight_until` de quem está num plano
  pago (`activate_paid_period()`). Checkout do Mercado Pago com ativação
  automática pelo webhook, igual aos planos; os avisos de dia grátis
  acabando/saindo do ar também citam a prorrogação expressa.
- **Oferta automática quando o prazo está acabando (pedido nº 7):** quando
  o prazo está perto de acabar — **faltando 6h no dia grátis** ou **2 dias
  no plano pago** — o sistema oferece a extensão sozinho, sem atendimento:
  aviso no **painel** (tabela `notifications`) e **e-mail** com a pergunta
  **“Quer que seu grupo fique mais tempo?”**, os **cliques que o grupo já
  recebeu** (pra pessoa ver o valor antes de decidir) e os planos pra
  continuar (**7 dias R$ 9,90 · 20 dias R$ 19,90 · 30 dias R$ 29,90**, além
  da prorrogação expressa de +24h por R$ 2,90 do pedido nº 8). No painel, a
  caixa da oferta traz **um botão direto pro checkout do Mercado Pago pra
  cada opção**. Quando o prazo acaba, vai um **lembrete final** (grátis:
  `free_expired` em `process_free_expiry()`; pago: `highlight_expired` em
  `expire_highlights()`, antes de tirar do destaque) com o mesmo convite
  pra reativar. Cada aviso sai **uma vez por ciclo** (`free_warned_at`,
  `highlight_warned_at` e cia.) e o pagamento novo **rearma** os avisos
  (`activate_paid_period()`). Roda no `cron.php` e nas visitas à home e ao
  painel (`process_expiry_offers()` em `lib.php`).
- **Grupo expirado fica no painel (pedido nº 11):** quando o prazo acaba
  (dia grátis ou plano pago), o grupo sai da página inicial, do feed de
  grupos, das categorias e da busca (`visible_sql()`/`is_visible_on_site()`
  em todas as listas públicas, página do grupo, botão Entrar e sitemap),
  mas **não some do cadastro/painel do anunciante e nada é apagado**: no
  painel ele continua listado com o selo **"⛔ Expirado — fora do ar"**,
  a data em que expirou (`expired_at`, gravada em `expire_highlights()` e
  `process_free_expiry()`; `is_expired_group()`/`group_expired_at()` em
  `lib.php`), os **cliques que recebeu** e uma caixa bem visível com as
  duas opções de reativação pelo Mercado Pago: **"🔄 Prolongar"**
  (prorrogação expressa de +24h por R$ 2,90) e **"★ Fazer upgrade"**
  (plano de 7, 20 ou 30 dias) — `expired_panel_actions_html()` em
  `lib.php`. O topo do painel avisa quantos e quais grupos expiraram.
  Pagamento confirmado **limpa o `expired_at`** e o grupo volta ao ar
  (`activate_paid_period()`).
- **Mesmo grupo só de graça a cada 7 dias (pedido nº 10, substitui o nº 9):**
  quando a pessoa cadastra, o link fica **salvo** na tabela permanente
  `free_trial_registry` (código do convite + nome normalizado + foto + dono +
  `used_at`, com backfill dos grupos já aprovados usando o `created_at`) e o
  site identifica **aquele grupo inteiro** por ele. Se ela tentar mandar o
  **mesmo link/grupo de graça antes de 7 dias**, a antifraude **barra**
  (`find_free_reuse()` em `lib.php`, etapa 7) e mostra o aviso: *"Você só
  pode mandar o mesmo grupo de graça a cada 7 dias"* — com a data do último
  uso, quando libera de novo e a saída pelos planos (**prorrogação expressa
  de +24h por R$ 2,90** ou planos de **7/20/30 dias**). A identificação vale
  também com **outra conta** ou **link novo do mesmo grupo**: mesmo código
  de convite em qualquer conta; ou nome normalizado igual + mesmo anunciante
  (user_id/e-mail); ou nome normalizado igual + mesma foto. **Passados 7
  dias**, o mesmo grupo pode usar o dia grátis de novo e o registro é
  atualizado com a nova data (`register_free_use()`, upsert por código).
  Atualizar o link pelo painel registra o código novo pro mesmo grupo
  **preservando a data original** (não libera outro grátis nem reinicia a
  carência) e barra código que seja de outro grupo. Grupo **diferente** da
  mesma pessoa usa o grátis normalmente — a carência é por grupo, não por
  pessoa. Textos da regra no cadastro, no painel e na mensagem de aprovação.
- **Admin do dono:** bloqueados pela antifraude, denúncias, destaques
  ativos/vencendo, pagamentos e valores recebidos, visitas e cliques.
- **Senha do admin (pedido nº 34):** no primeiro acesso a `?p=admin`, o
  próprio dono cria a senha dele direto na página (nunca pelo chat). A senha
  fica só como hash forte (`password_hash`) em `site_settings`
  (`admin_pass_hash`), sem senha padrão; sem ela, ninguém abre o admin.
  Após 5 tentativas erradas seguidas, o acesso bloqueia por 15 minutos;
  a sessão do admin é segura (cookie HttpOnly/SameSite) e vale por 2h.
  Redefinição só pelo e-mail do dono (`admin_email`): link de uso único,
  válido por 1h, enviado pra esse e-mail. No painel, o dono também troca a
  senha (com a atual) e encerra o acesso.

## Instalação na Hostinger (uma única vez)
1. hPanel → Sites → Criar site com o **domínio gratuito da Hostinger**
   (subdomínio dela). NÃO usar rodolfovideomaker.com.
2. hPanel → Bancos de dados → criar um MySQL (ou deixe vazio e o site usa
   SQLite local automaticamente).
3. Envie os arquivos deste repositório para `public_html` (Git Deployment da
   Hostinger apontando para este repo, ou Gerenciador de Arquivos).
4. No servidor, copie `config.example.php` para `config.php` e preencha:
   - `site_url`: endereço público do site;
   - `db_*`: dados do MySQL criado (opcional);
   - `mp_access_token`: Access Token de produção do Mercado Pago do dono
     (mercadopago.com.br → Suas integrações → Credenciais);
   - `admin_email`: e-mail do dono — é pra ele que vai o link de
     redefinição da senha do admin (pedido nº 34).
   O `config.php` NÃO vai para o GitHub (está no `.gitignore`).
5. Cron no hPanel chamando `cron.php` (sugerido: a cada hora) — processa os avisos do dia grátis de 24h (pedido nº 5), a oferta automática de extensão (pedido nº 7), expira
   destaques vencidos e revalida os links de convite (pedido nº 2). Sem cron,
   o site também revalida de forma limitada durante as visitas.

Sem Supabase. PHP + MySQL/SQLite, roda em hospedagem compartilhada.

## SEO (Agente de SEO — rodada 2026-12-22)
- Títulos/descrições únicos por página: home, cada categoria (`category_seo()` em lib.php), cada grupo (nome + categoria + cidade/UF + trecho da descrição) e guias; canonical, Open Graph/Twitter, robots (busca e área 18+ com noindex; painel/admin/conta com noindex).
- URLs amigáveis via .htaccess: `/categoria/<slug>/`, `/grupo/<id>-<slug>/` e `/guia/<slug>/` (URLs antigas `?p=` continuam funcionando e apontam canonical para a amigável).
- `sitemap.php` dinâmico servido em `/sitemap.xml` (home, 17 categorias públicas, 4 guias e grupos visíveis) + `robots.txt` com a linha do sitemap.
- Dados estruturados schema.org: WebSite + SearchAction e FAQPage na home, CollectionPage + BreadcrumbList nas categorias, WebPage + BreadcrumbList na página do grupo e Article nos guias.
- Conteúdo: seção "Como funciona + FAQ" na home, texto próprio em cada categoria e 4 guias (`guides()` em lib.php): como entrar, como divulgar, como criar grupo e segurança.
- Velocidade: imagens com loading lazy/decoding async e alt descritivo, gzip (mod_deflate) e cache de 30 dias para CSS/imagens no .htaccess.

## Pedido nº 15 — Ilustrações no lugar de emojis + site bonito e organizado (2026-12-22)
- TODOS os emojis da interface foram trocados por ícones SVG desenhados (`icon_svg()` em lib.php, traço único, cor do texto): ícones das 18 categorias + "Todas", selos (Destaque/Verificado/Link funcionando), barra inferior (Início/Categorias/Divulgar/Meu Painel), títulos de seção (Destaques/Em alta/Recentes/Resultados), avisos do painel (expirado, link quebrado, notificações, prorrogação expressa, carência de 7 dias) e estados vazios. Nenhum emoji restante no código das páginas (conferido por varredura + renderização local).
- Revisão visual (opção 1 aprovada): CSS do pedido nº 15 em assets/style.css (?v=15) e embutido no layout — seções com respiro e títulos com ícone, grade de cartões uniformes (mesma altura, alinhados, nome/meta organizados), hero e categorias com círculos limpos, selos e botões alinhados com os ícones, estados vazios ilustrados com ícone grande, mobile-first.
- Testado localmente (PHP + SQLite): home, categoria, página do grupo, busca vazia, painel (grupo pago e expirado), cadastro e login renderizando com os novos ícones e sem nenhum emoji.

## Pedido nº 19 — Cabeçalho bonito e organizado
- Cabeçalho refeito (`layout()` em `index.php` + bloco nº 19 em `assets/style.css`, também embutido no HTML e CSS em `?v=19`): barra branca fixa no topo, limpa, com a **logo oficial** do AcheGrupo à esquerda (`assets/logo-achegrupo.webp`, recorte fiel da logo aprovada pelo dono), poucos itens e bem espaçados — nada amontoado nem duplicado.
- **DIVULGAR GRUPO em destaque:** botão verde forte (#25D366) em formato de pílula, com sombra, sempre visível no cabeçalho (visitante e logado), porque é por ele que as pessoas divulgam os grupos delas. O **Entrar** fica discreto ao lado (texto simples); logado mostra Meu painel/Sair discretos ao lado do mesmo botão.
- Conferido no ar em largura de celular (360px): logo, Entrar e Divulgar grupo cabem numa linha só, sem rolagem lateral.

## Pedido nº 20 — Imagem e botão grandes, contador de visualizações e selo VIP
- **Cartões verticais com imagem GRANDE** (`group_card()` em `lib.php`): a imagem do grupo ocupa o topo inteiro do cartão (banner quando existe; senão a foto do grupo em tamanho grande, proporção 2:1) e o botão **Entrar no grupo** é bem grande, em largura total, verde forte com sombra — impossível se perder. Vale pra home, categorias, busca e relacionados.
- **Página do grupo:** foto grande ao lado do nome (`.detail-head`/`.detail-photo`), banner no topo quando existe e botão **Entrar no grupo** gigante (`.btn-join-xl`).
- **Contador de visualizações:** coluna `views` em `groups_whats` (migração automática), `register_group_view()` soma 1 a cada visita à página do grupo; a página mostra "N pessoas viram este grupo · C cliques no botão Entrar" (`.stats-line`, com ícone de olho) e o painel do dono mostra Visualizações + Cliques nas estatísticas.
- **Selo VIP forte** pra quem está PAGANDO (destaque ativo): faixa **VIP** dourada sobre a imagem do cartão, moldura dourada grossa e botão dourado no cartão VIP (`.card-vip`), e selo **VIP** grande dourado na página do grupo (`vip_badge(true)`/`.badge-vip-lg`) — substitui o selo antigo de "Destaque" nos cartões e na página do grupo.
- CSS do pedido nº 20 em `assets/style.css` (?v=20) e embutido no layout. Testado localmente (PHP + SQLite): home com cartão grátis e VIP, página do grupo VIP (visualizações 77→78 ao visitar) e página do grupo grátis (10→11, sem nenhum selo VIP).


## Pedido nº 33 — Bug do link de convite rejeitado (2026-12-22)
- Causa: a validação usava uma regex rígida (só aceitava `https://chat.whatsapp.com/CODIGO` exato) e rejeitava o link quando a sonda do servidor ao WhatsApp respondia como quebrada — mas o WhatsApp bloqueia essa sonda (HTTP 403), então links bons pareciam inválidos.
- Correção: `normalize_invite_url()` em `lib.php` aceita o link colado como a pessoa copia (http ou https, com `/invite/` antes do código, barra no fim, query string, texto de compartilhamento em volta e códigos com `_` ou `-`) e guarda sempre a forma canônica `https://chat.whatsapp.com/CODIGO`. A sonda agora serve só para tentar pegar nome/foto do grupo e nunca rejeita no cadastro; link com formato inválido ou que não seja do WhatsApp continua barrado.

## Pedido nº 32 — Carrossel de banners na inicial + gerenciar banners no admin (2026-12-22)
- **Na página inicial, embaixo das categorias e antes dos grupos:** carrossel de banners **retangulares** (largos e baixos, 1200×400 / 3:1, recorte automático no envio) com os avisos e anúncios do dono do site. O carrossel **passa sozinho** a cada 5 segundos (pausa por 8s depois que a pessoa mexe) e também **passa com o dedo** (rolagem horizontal com snap + bolinhas de navegação). Banner pode ter **link opcional** (quando é anúncio, abre o link ao tocar). Sem nenhum banner ativo, o carrossel não aparece.
- **No admin (`?p=admin`, seção "Banners da página inicial (carrossel)"):** o dono **envia** banner novo (imagem, título opcional, link opcional, ordem e ativo/inativo), **troca** a imagem, **edita** título/link/ordem/ativo, **apaga** (com confirmação; apaga também o arquivo) e **define a ordem** (campo de ordem e botões subir/descer). Salvou no admin, a inicial muda **na hora**.
- Em `lib.php`: tabela `home_banners` (migração automática em `db()`), `home_banners()`, `home_banners_html()`, `banner_valid_link()` (link só http/https válido ou vazio), `banner_delete_file()` e o tipo de upload `homebanner` em `process_image_upload()` (máx. 10 MB, JPG/PNG/WebP, saída 1200×400). CSS do nº 32 em `assets/style.css` e embutido no layout (`style.css?v=40`).

## Pedido nº 37 — Grupos garimpados FIXOS, sem o prazo de 24 horas (2026-12-22)
- Decisão do dono: os grupos de origem `garimpado` (as duas levas: 13 + 50 = 63 grupos) ficam FIXOS no site por enquanto, sem o prazo de 24 horas dos grátis normais, como conteúdo de preenchimento até o dono decidir mudar.
- Em `lib.php`: `is_garimpado()`/`garimpado_fixed_until()`; `is_visible_on_site()` e `visible_sql()` tratam garimpado aprovado como sempre visível (feed, categorias, busca, página do grupo e sitemap); `process_free_expiry()` ignora garimpados (sem aviso de vencimento nem saída do ar); migração automática em `db()` fixa os já cadastrados (`free_expires_at = '9999-12-31 23:59:59'`, `expired_at = NULL` onde `source='garimpado'`); os seeds das duas levas já nascem com a data fixa.
- Grupo grátis de cadastro normal continua com as 24h (pedido nº 5) — a exceção vale SÓ pros garimpados. Origem continua só interna, sem tag pública (pedido nº 21).

## Pedido nº 35 — Segurança contra hackers (2026-12-22, resultado item a item)
Autorização expressa do dono (2026-12-22) para processar e publicar este pacote, só no achegrupo.store.
1. **HTTPS forçado:** regra 301 no `.htaccess` (fora localhost) somada ao redirecionamento da Hostinger — conferido no ar (http → https).
2. **Admin protegido:** senha só como hash forte (`password_hash`, pedido nº 34), bloqueio de 15 min após 5 tentativas erradas, sessão segura de 2h com CSRF e dono-only (pedido nº 44). NOVO neste pedido: a mesma trava de 5 erros/15 min vale pro login de usuário comum (`login_attempts`), e login/cadastro regeneram o ID da sessão.
3. **Arquivos sensíveis inacessíveis:** `.htaccess` nega `config.php`/`config.example.php`/`lib.php`/`cron.php`/`seed-*.php`/`README.md`, qualquer `.sqlite/.sql/.gz/.log/.zip/.bak/.env`, e as pastas `/data/` e `/.git/` inteiras. A chave do Mercado Pago vive só no `config.php` do servidor (fora do GitHub, no `.gitignore`) e nunca aparece em página — conferido no ar (config.php e lib.php retornam 403).
4. **Anti SQL Injection / anti XSS:** todas as consultas com dados externos usam consultas preparadas (PDO com `ATTR_EMULATE_PREPARES=false` a partir deste pedido; `query()`/`exec()` restantes são SQL fixo do código ou com valores forçados a inteiro) e toda saída usa `e()` (`htmlspecialchars` ENT_QUOTES).
5. **Upload só imagem real:** `getimagesize` + tipos JPEG/PNG/WebP apenas, teto de tamanho (5 MB foto / 10 MB banner) e de dimensões (8000px), nome aleatório, re-encodificação via GD pra `.jpg` (se o GD não decodificar, o arquivo bruto NÃO é salvo) e `uploads/.htaccess` sem execução de código.
6. **Cabeçalhos e cookies:** HSTS, X-Frame-Options SAMEORIGIN, X-Content-Type-Options nosniff, Referrer-Policy, Permissions-Policy e CSP básica via `.htaccess` (`mod_headers`) e `security_headers()` nas páginas dinâmicas; `X-Powered-By` removido. Cookies de sessão HttpOnly + SameSite=Lax + Secure sob HTTPS (pedido nº 34).
7. **Webhook do Mercado Pago validado:** o aviso sozinho não ativa nada — `confirm_payment()` reconsulta o pagamento na API oficial do MP, exige `approved`, valor ≥ valor da linha e `external_reference` batendo com a linha antes de ativar/renovar o destaque (idempotente).
8. **Backup diário:** `make_daily_backup()` roda no `cron.php` no máximo 1x/dia, salva dump `.sql.gz` (e cópia do SQLite quando é o banco) em `data/backups/` (pasta negada ao navegador), mantendo os últimos 7 dias. Scripts internos (`cron.php`, `seed-*.php`) fechados na web: só CLI ou chave `cron_key` do config.

## Pedido nº 48 — Foto quadrada pro redondinho + prévia do anúncio no cadastro (2026-12-22)
- **Imagem do grupo no formato certo:** na etapa 2 do cadastro, uma caixa de aviso (`.photo-guide`) pede a foto já **quadrada (1:1)**, explica que ela aparece **dentro de um círculo** no anúncio e que o importante (rosto, logo ou produto) tem que ficar **no centro** — o sistema recorta em círculo a partir do centro, sem cortar o principal (o upload de foto já recortava em quadrado centrado 512×512 em `process_image_upload()`). O rótulo do campo de foto repete a orientação e a foto encontrada pelo link já é mostrada no redondinho, do jeito que vai ficar.
- **Pré-visualização ao vivo:** ainda na etapa 2, antes do botão "Publicar grátis", entra a **prévia do cartão de verdade** (mesmas classes do cartão público: foto redonda, nome, resuminho de até 5 palavras com a mesma regra do `card_summary()`, "0 cliques" e botão Entrar no grupo). Um script leve atualiza a prévia **na hora** conforme a pessoa digita nome/descrição, troca a categoria ou escolhe outra foto (foto escolhida aparece via `URL.createObjectURL`, sem enviar nada antes da hora).
- CSS do nº 48 em `assets/style.css` (?v=48) e embutido no layout.

## Pedido nº 66 — E-mail de redefinição não chegava: envio consertado (2026-12-22)
- **Diagnóstico (DNS público de achegrupo.store, conferido em 2026-12-22):** SPF era `v=spf1 -all` (NENHUM servidor autorizado a enviar pelo domínio), DMARC em `p=reject`, sem DKIM publicado e MX nulo (`0 .`) — ou seja, sem serviço de e-mail ativo no domínio. O `mail()` antigo (só um `From:` cru, sem envelope sender, Message-ID/Date, MIME nem autenticação) retornava "enviado" localmente (o falso positivo do nº 51) e o e-mail era rejeitado/descartado pelos provedores: por isso NENHUM e-mail de redefinição chegava, nem na caixa de spam.
- **Mailer novo (`send_site_mail()` em `lib.php`, `notify_email()` vira wrapper):** com SMTP autenticado configurado no `config.php` do servidor (`mail_smtp_host/port/secure/user/pass`, ver `config.example.php`), envia por SMTP SSL/TLS com AUTH (cliente SMTP próprio em PHP puro, sem dependência), From alinhado à conta autenticada — caminho que passa em SPF/DKIM/DMARC. Sem SMTP, o `mail()` vai completo (envelope `-f`, From com nome codificado, Reply-To, Message-ID, Date, MIME, assunto UTF-8 codificado). O resultado REAL (transporte + motivo da falha) fica em `data/mail.log`, sem corpo/link/token, e as telas de redefinição mostram erro quando o envio falha — nada de "enviado" falso.
- **Esqueci-senha da CONTA criado (não existia):** `?p=esqueci-senha` + `?p=redefinir-senha` com token de uso único (hash no banco, tabela `user_reset_tokens`, validade 1h), link "Esqueci minha senha" na tela de entrar, resposta genérica pra e-mail sem conta, e após redefinir o usuário já entra logado no painel e a trava de login é limpa. O esqueci do ADMIN usa o mesmo mailer novo.
- **Admin → aba E-mail:** diagnóstico ao vivo do DNS (`mail_dns_status()`: SPF/DKIM/DMARC/MX + problemas encontrados), transporte em uso, últimos envios do `mail.log` e botão "Enviar e-mail de teste pro meu e-mail".
- **Testado localmente (PHP + SQLite + servidor SMTP local de captura):** esqueci da conta gerou e capturou o e-mail com o link, o link redefiniu a senha (uso único: reusar o link falha), login com a senha nova entrou no painel; esqueci do admin gerou e capturou o e-mail com o link e o link redefiniu a senha do admin caindo direto no admin. Sintaxe PHP conferida.
- **Passo ÚNICO que só o dono faz no hPanel (não dá pra fazer pelo código):** E-mails → criar a caixa `no-reply@achegrupo.store` e definir a senha dela (a Hostinger publica MX/SPF/DKIM do domínio ao ativar o e-mail), ativar o DKIM e preencher `mail_smtp_pass` (e conferir host/usuário) no `config.php` do servidor. Sem esse passo, o DNS do domínio continua rejeitando e-mail de `@achegrupo.store` em qualquer código. Depois dele, conferir na aba Admin → E-mail e com o botão de teste: o e-mail tem que cair na caixa de entrada do `admin_email`.

## Pedido nº 67 — Dono define a senha da CONTA com código único (2026-12-22)
- Como o e-mail de redefinição não chega, foi criado UM caminho único: a tela `?p=definir-senha-codigo`, revelada na tela de login quando o e-mail digitado é o do dono (`admin_email`). Só a conta do dono usa esse caminho.
- O código tem 8 caracteres, fica guardado SÓ como hash SHA-256 (no código-fonte vai só o hash esperado; o código em si só aparece na nota de conclusão do pedido na Central de Sites), é armado na primeira abertura da tela após a publicação, vale por 30 minutos, aceita no máximo 5 tentativas e morre ao ser usado ou vencer (nunca é rearmado).
- Ao salvar, a nova senha da conta é gravada com `password_hash`, conferida por releitura (`password_verify`), a trava de login é limpa, o dono entra logado e cai em `?p=admin` — onde cria a senha do admin (o hash do admin segue vazio).

## Pedido nº 222 — Segurança dos assinantes: alteração nenhuma cancela benefício pago (2026-12-24)
- **Cofre separado:** direitos pagos moram também em `benefit_highlight_ledger222` (destaque por grupo: `highlight_until`, dono, status, nome e snapshot JSON do grupo) e `benefit_balance_ledger222` (saldo de minutos do Compartilhe e ganhe por usuário), tabelas separadas do que edições/migrações/configurações mexem. Backfill em `db()` protege todo destaque ativo e saldo já existentes; `activate_paid_period`, o prêmio/bônus de afiliado e o uso de saldo registram o benefício novo no cofre na hora.
- **Antes/depois:** `benefits222_snapshot_all()` salva o estado dos benefícios ativos antes de alterações sensíveis (`save_plans_config` faz isso sozinho; `benefits222_guard()` envolve qualquer outra) e `benefits222_verify_and_restore()` confere um por um depois. A Central Autônoma (`autonomia_run`) e o `cron.php` repetem a conferência a cada ciclo; `expire_highlights` confere logo após vencer o que venceu.
- **Restauro automático com compensação:** destaque encurtado/apagado (ou grupo apagado) é restaurado do cofre sem o cliente reclamar — grupo volta do snapshot, destaque volta ao vencimento protegido **+ compensação** do tempo desde a última conferência (teto 24h); saldo cortado volta ao valor do cofre. Vencimento **natural** não é restaurado. Uso legítimo do saldo baixa o cofre junto (`forceExact` em `affiliate_use_balance`). Tudo registrado em `autonomia_log` (`beneficio222_*`).
- **Plano/preço novo só pra compra nova:** salvar planos só escreve `site_settings plan_*`; pagamento já feito vale pelo `amount` + `plan_hours` gravados no checkout — mudar preço/duração nunca encurta destaque de quem já pagou.
- **Teste:** destaque ativo de teste atravessou troca de preço de plano e dano simulado (destaque encurtado, saldo cortado e grupo apagado) e saiu intacto/restaurado do outro lado; vencimento natural seguiu sem restauro.

## Agente de SEO — rodada 2026-12-24 (job 45 da Central)
- **Guia novo de namoro (#55):** `grupos-de-whatsapp-de-namoro` em `guides()` (lib.php) — título/descrição próprios, texto com como encontrar grupos de namoro, conversa com respeito e segurança ao conhecer alguém online, link interno pra categoria Namoro. Entra sozinho no sitemap (sitemap.php itera `guides()`).
- **Guia novo de jogos (#56):** `grupos-de-whatsapp-de-jogos` em `guides()` — squads, dicas e novidades, jogar limpo sem golpe/aposta, link interno pra categoria Jogos. Idem no sitemap.
- **BreadcrumbList nos guias (#57):** schema dos guias virou `@graph` com Article + BreadcrumbList (AcheGrupo › Guias › guia atual) e trilha visual (Início › Guias › título) no topo do artigo, em `index.php` (handler `?p=guia`).
- **Links internos:** rodapé ganhou os links dos guias de namoro e jogos.
- **Auditoria da rodada:** home/categoria/grupo já tinham título e descrição próprios, canonical, hreflang, OG/Twitter, WebSite+FAQPage na home, CollectionPage+BreadcrumbList nas categorias e BreadcrumbList nas páginas de grupo; robots.txt e sitemap.xml (188 URLs) conferidos no ar. Velocidade: imagens com dimensão fixa, lazy e WebP, CSS com cache immutable; TTFB medido ~0,8–1,0s. PageSpeed oficial não rodou (API pública retornou cota excedida 429) — item #37 segue aberto.

## Pedido nº 249 — Vigia de novos inscritos em todos os sites da Central (2026-12-25)
- **Ordem do dono (25/12 13:19):** vigiar os painéis de TODOS os sites da Central e avisar o dono, com relatoriozinho (qual site + nome da pessoa + dados básicos do cadastro), SEMPRE que uma pessoa nova se inscrever/virar cliente — na conversa principal e no WhatsApp dele, em tempo real. Vale pra todo site atual e pros que nascerem: site novo da Central já nasce com este mesmo módulo (é o molde da família).
- **Neste site (módulo em `lib.php`, prefixo `signup_watch249_`):** detecção pelo cadastro REAL (tabela `users`); livro-caixa `signup_watch249` com `user_id UNIQUE` = UM aviso por pessoa, sem repetir nunca; baseline na primeira execução (maior id existente vira `signup_watch249_baseline_uid`) pra cliente antigo não gerar enxurrada — só conta quem se inscreve depois que o vigia ligou. Fora do vigia: conta do dono (admin) e contas-sistema `@achegrupo.store`.
- **Aviso imediato:** as duas telas de criar conta (`criar-conta` e `entrar-conta` modo register) chamam `signup_watch249_on_register()` logo após o INSERT — sai na hora: (a) notificação no sininho da conta do dono (`notifications`, type `new_signup249`); (b) e-mail completo pro `admin_email` via `notify_email()`; (c) a linha fica pendente na fila externa até a Central confirmar.
- **Fila externa + endpoint:** `signup-watch.php` (protegido pela `cron_key`, igual aos scripts internos do nº 35): `?action=pending` roda a varredura e devolve os avisos pendentes (site, nome, e-mail, data do cadastro, nº de grupos e o texto do relatório); `?action=ack` com os ids confirma a entrega na conversa principal + WhatsApp e só aí a pendência baixa. Sem ack, o aviso NUNCA some da fila.
- **Autocorreção:** o `cron.php` roda `signup_watch249_scan()` a cada ciclo via `autonomia_retry` — pega quem o gatilho imediato não pegou, reentrega canal interno que falhou (tentativas e último erro registrados na linha) e mantém a contagem de pendentes externos na saída do cron (`vigia249_novos=` / `vigia249_pendentes_externos=`).
- **Admin:** nova aba Operação → **Novos inscritos**, com cada inscrito novo, data, grupos e o estado de cada canal (sininho, e-mail, Central conversa+WhatsApp confirmado/aguardando). Abrir a aba roda a varredura na hora.
