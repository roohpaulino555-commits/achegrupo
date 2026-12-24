# Pacote-base de segurança — OBRIGATÓRIO em todo site da Central de Sites

Ordem do dono em 2026-12-24 (pedido nº 181 da Central de Sites): a segurança
aplicada neste site (AcheLinks Grupos WhatsApp, pacote original do pedido
nº 35) é o **padrão obrigatório de TODO site novo criado na Central**, e vale
também para todos os sites atuais. A Central já nasce com o pacote completo
— não é preciso pedir de novo, site por site.

## Regra de entrega (trava)

**Nenhum site é entregue antes de o pacote inteiro ser aplicado e conferido
no ar, item a item**, como foi feito neste site no pedido nº 35. Se um item
não puder ser aplicado, o site não é entregue: o motivo é reportado ao dono.

## Os 10 itens obrigatórios

1. **HTTPS forçado** — todo acesso HTTP redireciona (301) para HTTPS e a
   resposta HTTPS leva HSTS. Aqui: regra no `.htaccess` + CDN da hospedagem.
2. **Trava contra senha em sequência (brute force)** — erros seguidos de
   login bloqueiam temporariamente a combinação conta+IP. Aqui: 5 erros =
   15 minutos de bloqueio, para cliente e admin (`login_attempts` no
   `lib.php`).
3. **Arquivos internos e de configuração bloqueados para visitante** —
   config, código interno, cron, seeds, backups, banco, logs, `.git` e
   `data/` retornam 403. Aqui: `FilesMatch`/`RedirectMatch` no `.htaccess`
   + `internal_script_guard()` (scripts internos só via CLI ou chave).
4. **Banco com consultas preparadas (anti-injeção SQL)** — toda consulta
   com dado do usuário usa `prepare()` com parâmetros; nada de montar SQL
   colando `$_GET`/`$_POST` no texto da consulta.
5. **Proteção anti-XSS nas saídas** — tudo que veio do usuário/banco e vai
   para o HTML passa pela função de escape (`e()` = `htmlspecialchars`
   com `ENT_QUOTES`, UTF-8), além dos cabeçalhos de segurança e do CSP.
6. **Painel administrativo visível só para o dono** — área admin exige
   sessão do dono (e-mail do dono + senha própria do admin); visitante e
   cliente comum não veem nem acessam. Aqui: `is_owner_user()` +
   `admin_session_ok()` no `lib.php`.
7. **CSRF nos formulários** — todo POST é protegido: token CSRF da sessão
   (campo `csrf_token` / cabeçalho `X-CSRF-Token`; no admin, o token
   `admin_csrf`) ou, como defesa em profundidade, origem da requisição
   conferida contra o host do site — POST de outro site leva 403. Aqui:
   `csrf_guard()` chamado no topo do `index.php` (pedido nº 181); o
   webhook de pagamento é outro ponto de entrada e se protege
   reconsultando o pagamento na API oficial do provedor.
8. **Login persistente seguro** — cookie de "manter conectado" com
   `httpOnly` + `Secure` (no HTTPS) + `SameSite=Lax`, token aleatório
   forte e **só o hash (SHA-256) do token guardado no banco**; trocar a
   senha ou sair revoga os tokens. Aqui: `user_remember_*` e
   `admin_remember_*` no `lib.php`. O cookie de sessão segue o mesmo
   padrão (`session_set_cookie_params` no `index.php`).
9. **Credenciais de pagamento só no servidor, nunca expostas** — token do
   Mercado Pago fica só no `config.php` do servidor (fora do GitHub,
   coberto pelo `.gitignore` e bloqueado no `.htaccess`); o navegador e o
   código público só veem "configurado / não configurado".
10. **Senhas guardadas com hash forte** — `password_hash()`
    (`PASSWORD_DEFAULT`) no cadastro, na troca e na redefinição; a
    conferência é com `password_verify()`. Senha em texto puro, nunca.

## Conferência no ar (fazer a cada entrega)

- [ ] `http://` do domínio responde 301 para `https://`
- [ ] Cabeçalhos: HSTS, `X-Content-Type-Options: nosniff`,
      `Referrer-Policy`, `Permissions-Policy` e CSP presentes
- [ ] `/config.php`, `/lib.php`, arquivo interno/seed, `/.git/` e `/data/`
      retornam 403
- [ ] 5 senhas erradas seguidas no login disparam o bloqueio temporário
- [ ] Painel admin sem login do dono não abre (pede a senha do admin)
- [ ] POST de outro site (Origin diferente) em formulário retorna 403
- [ ] Cookies de sessão e de "manter conectado": `HttpOnly`, `Secure`,
      `SameSite=Lax`; no banco, só existe o hash do token
- [ ] Nenhuma credencial de pagamento aparece no HTML/JS público nem no
      repositório (só no `config.php` do servidor)
- [ ] Senhas no banco estão como hash (`$2y$...`/argon), nunca em texto

## Neste site (nº 181, 2026-12-24)

Pacote do nº 35 já estava aplicado. O nº 181 fechou as brechas restantes:
CSRF geral de todos os formulários (item 7, `csrf_guard()`) e os três
arquivos internos que faltavam na lista de bloqueio do `.htaccess`
(`seed-garimpados4.php`, `fix-fotos.php`, `optimize-images.php` — eles já
tinham a trava por chave, agora têm também o 403 do servidor). Conferência
item a item feita no ar após a publicação.
