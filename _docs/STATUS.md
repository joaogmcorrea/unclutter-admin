# Status — WP Admin Toolkit

> **Para Agentes de IA:** este é o ESTADO do projeto — a última release, o que está em andamento, o que depende do owner, o que só se valida fora do ambiente de teste e a dívida técnica. É **reescrito** a cada fechamento de sessão: item resolvido **sai** daqui (a sessão registra a resolução; aqui nada se acumula). Orçamento: 12 KB (`python3 _docs/docs-check.py`). História em `_docs/sessoes/`; regras vigentes no `CONTEXTO.md`; o que cada arquivo faz, no `SCRIPTS-LOGIC.md`.

**Atualizado em:** 08/12/2026 — Sessão 28 (Smart Renaming e três rodadas de revisão em todos os módulos; v1.1.0).

## Versões

| | versão | como se sabe |
|---|---|---|
| **Última release** | **v1.1.0** — Smart Renaming (itens novos classificados, SITE primeiro, renomes do WooCommerce, teclado) e correções das rodadas de revisão (Segurança/2FA, Snippets, Utilities, Imagens, Logs) | tag `v1.1.0` no git e Release no GitHub; zips `files/wp-admin-toolkit-1.1.0.zip` (`empacotar.sh`) e `files/site-admin-toolkit-1.1.0.zip` (`empacotar-wporg.sh`, edição do diretório, também na Release). No diretório, a submissão em revisão é a 1.1.0 |
| **Em desenvolvimento** | nada em `[Unreleased]` | `_docs/CHANGELOG.md` |

Histórico no git: tags `v0.4.0`–`v0.8.0` importadas dos snapshots de `versions/` (só o código); `v0.9.0` em diante com o projeto completo. Não há snapshot de 0.1.0–0.3.1, 0.5.0 e 0.7.0.

## Frentes em andamento

- **Diretório do WordPress.org** — "Site Admin Toolkit" (slug `site-admin-toolkit`, conta `joaogcorrea`) submetido em 08/12/2026 com a 0.9.6 (varredura automática: Pass) e atualizado para a 1.0.0 e a 1.1.0 no mesmo dia. ⚠️ **Aguarda o owner:** a revisão manual já respondeu ("Being Reviewed — waiting on action from you"; e-mail "[WordPress Plugin Directory] Review in Progress: Site Admin Toolkit", de 08/12/2026). O conteúdo do e-mail ainda não foi lido aqui: responder ao e-mail avisando da 1.1.0 e tratar os pontos pedidos. A revisão manual leva de 1 a 10 dias e responde por e-mail para contato@hodesign.com.br. Resposta da revisão volta para cá. Versão nova antes da aprovação: na própria página de envio, "Upload updated … plugin for review" (não submeter de novo pelo formulário); depois de aprovado, atualizações vão por SVN.

- **Menu Editor no Contei (produção)** — a 0.9.3 está no ar e passou no reteste; a sessão do projeto Contei sobe a versão nova (hoje a 1.1.0) e retesta. Bugs novos voltam para cá até não sobrar nenhum.
- **Atualizar os demais sites de clientes para a 1.1.0** — os instalados por zip do Finder ganham uma segunda cópia na primeira atualização: seguir a ordem segura do CONTEXTO (desativar a antiga → ativar a nova → excluir a antiga).


## Decisões do owner em aberto

- **Smart: "Pedidos" de plugin com `manage_options` como loja (M6 do relatório da Sessão 28)** — ficou de fora: regra por título/slug arrisca falso positivo.
- **Contei (produção, Smart ligado): "Pedidos" no grupo LOJA** — depois de atualizar o plugin, o item sem grupo aparece sob "OUTROS"; levá-lo para LOJA é arrastar no editor. A heurística nova de LOJA só vale para grupos gerados do zero (Restaurar + religar o Smart).

- **Manter os dados ao excluir o plugin** — hoje o `uninstall.php` apaga tudo (exceto com outra cópia instalada); muitos plugins só apagam com uma opção marcada ("Apagar todos os dados ao excluir").
- **Site em que os ajustes se perderam** — só voltam por backup do banco na hospedagem (Sessão 24).
- **`versions/`** — os snapshots já viraram commits e tags; a pasta pode ser apagada (está no `.gitignore`). Os `Archive.zip` dentro de `0.8.0/` e `0.9.0/` são os pacotes feitos à mão.
- **Git dentro do Dropbox** — o `.git` sincroniza junto; editar o projeto em duas máquinas ao mesmo tempo pode corromper o repositório. Agora há remoto (`origin` no GitHub, público): dá para tirar o `.git` da sincronização e trabalhar por clone.
- **Guias normativos** — destilar das sessões as regras gerais (armadilhas de WP/PHP, teste no Playground, segurança) em `_docs/guias/`.
- **`.agent/`** — workflows antigos do Antigravity, ainda falam em `versionar.sh` e `MEMORIA` como diário: manter, atualizar ou arquivar.
- **Snippets "em todo lugar" agora rodam na tela de login com URL customizada** (efeito da correção da v0.9.0) — conferir se algum snippet de cliente assumia o contrário.

## Validar fora do Playground

- **Menu Editor num site real com WooCommerce + HPOS** (ex.: Contei): badge do "Pedidos" ao renomear, ordem de Produtos e o grupo OUTROS. O Playground usou o WooCommerce atual e menus de teste com badge aninhado.

- **AVIF em imagens grandes:** o PHP em WebAssembly falha acima de ~300 px ("Encoding of color planes failed"); o plugin registra o erro e serve WebP. Validar num servidor com libavif.
- **WebP animado:** o ImageMagick do Playground grava só 1 quadro (o plugin descarta e mantém o GIF). Validar com ImageMagick + libwebp com animação.

## Dívida técnica e limitações conhecidas (não bloqueiam)

### Docs
- `SCRIPTS-LOGIC.md` com 99 KB do orçamento de 100 KB (enxugado na Sessão 28): a próxima mudança grande pede subir o orçamento ou mover detalhe para guias.

### Menu Editor
- Custom links antigos cujo destino foi salvo como slug cru de página (`woocommerce`, `wc-admin&…`) viraram `http://woocommerce` no save e são links externos quebrados; refazer o link (o editor agora oferece a URL certa).
- Separadores nativos aparecem no editor só como uma linha sob o item (modo plano); não dá para arrastá-los nem removê-los.

### Logs
- Falhas de login simultâneas na 1ª tentativa (mesmo usuário + IP) podem criar linhas separadas em vez de uma só com o total.

### Snippets
- Single-use que chama `exit`/`die` não roda de novo (correto), mas fica `publish` em vez de `draft`.

### Imagens
- WP 5.8–5.9 não têm `wp_content_img_tag` (só imagens de template ganham `<picture>`).
- CSS de tema escrito como `figure > img` quebra com o `<picture>` no meio.
- Mudar a qualidade exige "Re-otimizar tudo".
- A varredura do lote é lenta em bibliotecas com 50 mil+ imagens; o EXIF que o WP guarda no banco (`image_meta`) não é limpo.
- Código morto: handlers de WebP antigos em `admin.js`.

### Logs
- Fatais antes de `plugins_loaded` não são capturados; plugin que chama `set_error_handler` sem encadear corta os avisos.
- Plugins que substituem `wp_mail()` (FluentSMTP etc.) podem deixar e-mails como "Pendente".
- Atrás de proxy/CDN o IP é o do proxy (só `REMOTE_ADDR`, de propósito).
- Não registra edições só de meta/termos nem de rascunhos; login com nome que o WP limpa até ficar vazio não gera registro (o core não dispara `wp_login_failed`).

### Segurança e 2FA
- Bloqueio por IPv6 é por endereço, não por /64. Fonte "Cloudflare" não confere se o `REMOTE_ADDR` é da Cloudflare; `X-Forwarded-For` é falsificável se o proxy não sobrescrever o cabeçalho (há aviso na tela).
- "Esqueci a senha" ainda revela "usuário não encontrado"; URLs bonitas de autor (`/author/<slug>/`) expõem o slug.
- Usuário proibido mostra duas mensagens juntas no login (genérica + bloqueio) — cosmético.
- 2FA: plugins que autenticam REST com a senha da conta sem `wp_signon` pulam o 2FA (só XML-RPC é coberto); login por AJAX de terceiros recebe 403 para quem tem 2FA; o token do login é preso ao IP; dispositivos lembrados só se esquecem todos de uma vez.
- Integridade não verifica `wp-content` nem a raiz; varredura cortada pelo tempo não é retomada.
