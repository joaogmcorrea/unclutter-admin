# Status — Unclutter Admin

> **Para Agentes de IA:** este é o ESTADO do projeto — a última release, o que está em andamento, o que depende do owner, o que só se valida fora do ambiente de teste e a dívida técnica. É **reescrito** a cada fechamento de sessão: item resolvido **sai** daqui (a sessão registra a resolução; aqui nada se acumula). Orçamento: 12 KB (`python3 _docs/docs-check.py`). História em `_docs/sessoes/`; regras vigentes no `CONTEXTO.md`; o que cada arquivo faz, no `SCRIPTS-LOGIC.md`.

**Atualizado em:** 23/12/2026 — publicação no diretório do WordPress.org e v1.3.2.

## Versões

| | versão | como se sabe |
|---|---|---|
| **Última release** | **v1.3.2** (só GitHub) — o WordPress não oferece mais a versão do diretório para a edição do GitHub | tag `v1.3.2` no git e Release no GitHub (repositório `joaogmcorrea/unclutter-admin`); zip `files/unclutter-admin-1.3.2.zip`. No diretório do WordPress.org está a 1.3.1 (`files/unclutter-admin-wporg-1.3.1.zip`): a 1.3.2 não muda o código de lá |
| **Em desenvolvimento** | nada em `[Unreleased]` | `_docs/CHANGELOG.md` |

Histórico no git: tags `v0.4.0`–`v0.8.0` importadas dos snapshots de `versions/` (só o código); `v0.9.0` em diante com o projeto completo. Não há snapshot de 0.1.0–0.3.1, 0.5.0 e 0.7.0.

## Frentes em andamento

- **Diretório do WordPress.org** — **publicado**: 1.3.1 no ar desde 23/12/2026 (r3888237), em `https://wordpress.org/plugins/unclutter-admin`; zip público idêntico ao `-wporg` e instalação pelo diretório testada num WordPress 7.2 limpo. SVN: `https://plugins.svn.wordpress.org/unclutter-admin` (usuário `joaogcorrea`); cópia de trabalho em `~/svn/unclutter-admin`, fora do Dropbox. Ícone (cadeado abrindo ligado a três formas, em traço; estilo pedido pelo owner), banner e 5 screenshots prontos em `_docs/wporg/assets/` e na cópia SVN, com a seção Screenshots no readme (`trunk` e `tags/1.3.1`): ⚠️ **aguardam o owner** aprovar e rodar o `svn commit`.
- ⚠️ **Edição do GitHub × diretório** — a 1.3.2 traz o header `Update URI`, que resolve; falta instalá-la nos sites que já usam o Unclutter Admin do GitHub. Até lá, não aceitar neles a atualização oferecida pelo WordPress e manter a automática desligada: ela traz a edição do diretório e remove o módulo Snippets.

- **Menu Editor no Contei (produção)** — a 0.9.3 está no ar e passou no reteste; a sessão do projeto Contei sobe a versão nova (hoje a 1.3.2, já como Unclutter Admin) e retesta. Bugs novos voltam para cá até não sobrar nenhum.
- **Migrar os sites de clientes para o Unclutter Admin** — entra como plugin novo: enviar o zip e ativar (o WP Admin Toolkit é desativado sozinho, configurações mantidas) e depois excluir o WP Admin Toolkit pelo link "Excluir" (CONTEXTO, "Site que ainda roda o WP Admin Toolkit"). Até lá, sites com o nome antigo seguem funcionando.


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
- `SCRIPTS-LOGIC.md` com 99,9 KB do orçamento de 100 KB (enxugado nas Sessões 28 e 29): a próxima mudança grande pede subir o orçamento ou mover detalhe para guias.

### Admin Panel
- Com o Custom Interface ligado, o `padding: 10px` do `#wpadminbar` soma à largura de 100% e a barra passa da tela: o avatar do usuário fica cortado na direita.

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
- URLs bonitas de autor (`/author/<slug>/`) expõem o slug.
- Usuário proibido mostra duas mensagens juntas no login (genérica + bloqueio) — cosmético.
- 2FA: plugins que autenticam REST com a senha da conta sem `wp_signon` pulam o 2FA (só XML-RPC é coberto); login por AJAX de terceiros recebe 403 para quem tem 2FA; o token do login é preso ao IP; dispositivos lembrados só se esquecem todos de uma vez.
- Integridade não verifica `wp-content` nem a raiz; varredura cortada pelo tempo não é retomada.
