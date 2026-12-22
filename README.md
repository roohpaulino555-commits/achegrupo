# AcheGrupo — Diretório de grupos de WhatsApp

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
- **Admin do dono:** bloqueados pela antifraude, denúncias, destaques
  ativos/vencendo, pagamentos e valores recebidos, visitas e cliques.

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
   - `admin_email`: e-mail do dono — a conta com esse e-mail vira admin.
   O `config.php` NÃO vai para o GitHub (está no `.gitignore`).
5. (Opcional) Cron diário no hPanel chamando `cron.php` — o site já expira
   destaques vencidos a cada visita, o cron é só reforço.

Sem Supabase. PHP + MySQL/SQLite, roda em hospedagem compartilhada.
