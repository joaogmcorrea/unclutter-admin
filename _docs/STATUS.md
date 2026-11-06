# Status — WP Admin Toolkit

> **Para Agentes de IA:** este é o ESTADO do projeto — a última release, o que está em andamento, o que depende do owner, o que só se valida fora do ambiente de teste e a dívida técnica. É **reescrito** a cada fechamento de sessão: item resolvido **sai** daqui (a sessão registra a resolução; aqui nada se acumula). Orçamento: 12 KB (`python3 _docs/docs-check.py`). História em `_docs/sessoes/`; regras vigentes no `CONTEXTO.md`; o que cada arquivo faz, no `SCRIPTS-LOGIC.md`.

**Atualizado em:** 06/11/2026 — Sessão 25 (grupo oculto do Smart Renaming no sidebar; v0.9.2).

## Versões

| | versão | como se sabe |
|---|---|---|
| **Última release** | **v0.9.2** — grupo oculto do Smart Renaming não aparece mais no menu lateral | tag `v0.9.2` no git; zip em `files/wp-admin-toolkit-0.9.2.zip` (`bash _docs/empacotar.sh 0.9.2`) |
| **Em desenvolvimento** | nada em `[Unreleased]` | `_docs/CHANGELOG.md` |

Histórico no git: tags `v0.4.0`–`v0.8.0` importadas dos snapshots de `versions/` (só o código); `v0.9.0` em diante com o projeto completo. Não há snapshot de 0.1.0–0.3.1, 0.5.0 e 0.7.0.

## Frentes em andamento

- **Atualizar os sites de clientes para a 0.9.2** — os instalados por zip do Finder ganham uma segunda cópia na primeira atualização: seguir a ordem segura do CONTEXTO (desativar a antiga → ativar a nova → excluir a antiga).

## Decisões do owner em aberto

- **Manter os dados ao excluir o plugin** — hoje o `uninstall.php` apaga tudo (exceto com outra cópia instalada); muitos plugins só apagam com uma opção marcada ("Apagar todos os dados ao excluir").
- **Site em que os ajustes se perderam** — só voltam por backup do banco na hospedagem (Sessão 24).
- **`versions/`** — os snapshots já viraram commits e tags; a pasta pode ser apagada (está no `.gitignore`). Os `Archive.zip` dentro de `0.8.0/` e `0.9.0/` são os pacotes feitos à mão.
- **Git dentro do Dropbox** — o `.git` sincroniza junto; editar o projeto em duas máquinas ao mesmo tempo pode corromper o repositório. Alternativas: usar só uma máquina, ou tirar o `.git` da sincronização e ter um remoto (GitHub privado).
- **Guias normativos** — destilar das sessões as regras gerais (armadilhas de WP/PHP, teste no Playground, segurança) em `_docs/guias/`.
- **`.agent/`** — workflows antigos do Antigravity, ainda falam em `versionar.sh` e `MEMORIA` como diário: manter, atualizar ou arquivar.
- **Snippets "em todo lugar" agora rodam na tela de login com URL customizada** (efeito da correção da v0.9.0) — conferir se algum snippet de cliente assumia o contrário.

## Validar fora do Playground

- **AVIF em imagens grandes:** o PHP em WebAssembly falha acima de ~300 px ("Encoding of color planes failed"); o plugin registra o erro e serve WebP. Validar num servidor com libavif.
- **WebP animado:** o ImageMagick do Playground grava só 1 quadro (o plugin descarta e mantém o GIF). Validar com ImageMagick + libwebp com animação.

## Dívida técnica e limitações conhecidas (não bloqueiam)

### Docs
- `SCRIPTS-LOGIC.md` com 96 KB do orçamento de 100 KB: quando o fiscal acusar, enxugar ou subir o orçamento.

### Menu Editor
- Renomear/ocultar/trocar ícone de um **custom item** aparece no editor, mas não no sidebar (opções chaveadas pelo id `custom_…`; quem aplica casa pelo slug real; o hide roda antes de os custom items entrarem).
- Modo Smart: itens sem grupo ficam abaixo do header do último grupo e não recolhem com ele.
- Modo Smart com WooCommerce: o filtro `menu_order` do WooCommerce põe Produtos logo depois de WooCommerce, depois do nosso reagrupamento — no sidebar, Produtos fica fora da ordem do editor e, se estiver noutro grupo, no meio do grupo errado.

### Snippets
- Single-use que chama `exit`/`die` não roda de novo (correto), mas fica `publish` em vez de `draft`.

### Imagens
- WP 5.8–5.9 não têm `wp_content_img_tag` (só imagens de template ganham `<picture>`).
- CSS de tema escrito como `figure > img` quebra com o `<picture>` no meio.
- Mudar a qualidade exige "Re-otimizar tudo"; imagens editadas no editor do WP (`-e123`) só com "Otimizar agora".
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
