# Roadmap — WP Admin Toolkit

> Lista ordenada de milestones futuros. Itens concluídos migram pro `CHANGELOG.md`; decisões e aprendizados vão pra `MEMORIA.md`. Este arquivo é o "o que ainda falta".

## Estado atual
- **v0.8.0** lançada (05/11/2026): correções da validação num WordPress real + Fase 1 (UX/arquitetura, Snippets CSS/JS) + Fase 2 (Imagens e Logs). Detalhes no `CHANGELOG.md`.
- **v0.9.0** lançada (05/11/2026): pacote de Segurança + 2FA e correção da URL de login customizada — ver seção Segurança.
- **Próximo:** validar AVIF em imagens grandes e WebP animado num servidor real (não testáveis no Playground) e as pendências menores abaixo.

## Curto prazo (antes/junto do lançamento)

### Correções encontradas na validação ✅ (lançadas na v0.8.0)
- [x] **CRÍTICO — admin perde `manage_options` com o plugin ativo.** O fix de capability da v0.7.1 mapeou os meta caps `edit_post`/`read_post`/`delete_post` do CPT para `manage_options`; o WP registra isso em `$post_type_meta_caps` e passa a tratar TODO `current_user_can('manage_options')` como `delete_post` sem post → `do_not_allow`. Some "Configurações" e a página do plugin para todos os admins. Fix: `capability_type => ['wpat_snippet','wpat_snippets']` e mapear só os caps primitivos (`class-snippets.php`).
- [x] **CRÍTICO — XSS armazenado no SVG (2 bypasses confirmados no navegador).** (a) `<x:script>` com `xmlns:x` = SVG: o filtro comparava `tagName` (`x:script`) em vez de `localName`; (b) `xlink:href="java&#9;script:..."`: o navegador ignora TAB/LF no esquema da URL. Também `'foreignObject'` na lista nunca casava (comparação em minúsculas). Fix em `sanitize_svg_content` (`class-utilities.php`).
- [x] **Caixa "Código PHP" some no editor de snippet.** ID da metabox == ID do `<textarea>` (`wpat_snippet_code`); `$('#wpat_snippet_code')` pegava a `<div>`, o CodeMirror quebrava (TypeError) e escondia a caixa. Fix: metabox `wpat_snippet_code_box` + seletor `textarea#wpat_snippet_code`.
- [x] **Auto-hide de Comentários não funcionava em site novo.** A ativação cria `wpat_menu_editor` com `enabled = false` e o Menu Editor só aplica customizações com `enabled = 1`. Fix: o auto-hide também liga `enabled`.
- [x] **Editor do menu mostrava ordem errada (modo flat).** `capture_menu` lia `$menu` antes do `uksort` do WP (Posts/Páginas vinham depois de Comentários); o 1º auto-save gravava essa ordem no sidebar. Fix: ordenar a cópia capturada com `strnatcasecmp`.

### Validação manual num site real — resultado (04/11/2026)
Ambiente: WP 7.1.4, PHP 8.3, Playground local, usuários admin/editor/author. Resultados com as 5 correções acima aplicadas na cópia de teste:
- [x] **Snippets — capability:** Author/Editor recebem 403 em `post-new.php`, `edit.php` e `post.php?action=edit` do CPT; Editor continua editando posts normais.
- [x] **Snippets — backslashes:** `\d`, `\n`, `\strlen`, `C:\Users` intactos no save, na execução e no roundtrip export→import.
- [x] **Snippets — WSOD:** snippet ativo com `function` + `add_action` atualizado sem tela branca.
- [x] **Snippets — clobber:** single-use rodou e foi rebaixado durante o save de outro snippet; nenhum sobrescrito.
- [x] **SVG:** `xlink:href="javascript:"` e `<use xlink:href="data:">` removidos; SVG malformado rejeitado com mensagem. (Bypasses extras → ver correções acima.)
- [x] **Menu Editor — auto-hide Comments:** só funciona com a correção do `enabled`; reverter pelo editor (Aplicar sem roles) devolve o item na posição certa.
- [x] **Menu Editor — link externo:** redirect para `https://example.com/?a=1&b=2&c=3` completo.
- [~] **Menu Editor — custom item em grupo/posição:** topo no modo flat ✅; vai pro grupo certo no modo agrupado ✅, mas **sempre no fim do grupo** (posição do drag dentro do grupo não é salva).
- [x] **Menu Editor — modo flat:** sem separadores empilhados no fim (obs.: os separadores nativos somem de vez no modo flat).
- [x] **Admin bar — "Todos":** marca/desmarca todas e salva. (Obs.: desmarcar tudo salva `[]`, que o template exibe como "todas marcadas".)
- [x] **Settings — auto-save:** 3 cliques rápidos, os 3 persistidos.
- [~] **Restrição de acesso + AJAX:** `wpat_save_settings` passa a dar 403 ✅; mas os endpoints do **Menu Editor e dos Snippets ignoram a restrição** (testado `wpat_get_menu_structure` e `wpat_toggle_snippet`).
- [x] **Extra — erro de sintaxe no snippet:** força rascunho + aviso vermelho com a mensagem do parser.

### Fase 1 (v0.8.0) — UX/arquitetura ✅ concluída e testada no Playground (04/11/2026)
- [x] Restrição de acesso nos 5 AJAX do Menu Editor, nos 5 dos Snippets e nas telas nativas do CPT (editar/novo/lista/revisão) — 403 testado com aba antiga aberta.
- [x] Custom item: posição dentro do grupo persistida (`groups[].items[]` com o id) — testado arrastando entre Posts e Comentários + reload. Bônus: link que aponta pra página já existente no menu não some mais.
- [x] Modal de ocultar coerente com o contrato (`[]` = todas marcadas; todas marcadas grava `[]`).
- [x] Modo flat preserva os separadores nativos (ancorados ao item anterior; sem duplicados/início/fim).
- [x] `error_log` de debug removidos do `ajax_save_menu` (`debug.log` vazio na sessão de teste).
- [x] Sanitizador SVG por allowlist própria em PHP (sem dependência) — 12 vetores testados isolados + 4 no navegador; SVG de Illustrator/Inkscape preservado.
- [x] Snippets v2: tipos CSS e JS (`_wpat_type`), CodeMirror troca de modo ao vivo, filtro/badge na lista, export/import com tipo.
- [x] Smart Rename religado reaproveita os grupos (nome de grupo + posição de custom item sobreviveram ao OFF→ON).
- [x] Trava atômica do single-use (`wpat_su_lock_<id>`); religar pela lista faz rodar de novo.

### Pendências menores encontradas na Fase 1 (não bloqueiam)
- [ ] Renomear/ocultar/trocar ícone de um **custom item** aparece no editor mas não no sidebar (as opções são chaveadas pelo id `custom_…`, o código que aplica casa pelo slug real; e o hide roda antes de os custom items serem adicionados).
- [ ] Smart mode: itens sem grupo ficam abaixo do header do último grupo no sidebar e não recolhem com ele.
- [ ] `class-core.php` manda os grupos pro script do sidebar mesmo pra usuários fora de `apply_to_roles` (headers injetados sobre um menu que não foi reagrupado pra eles).
- [ ] Single-use que chama `exit`/`die`: não roda de novo (correto), mas fica `publish` em vez de `draft`.

## Fase 2 (v0.8.0) — Imagens + Logs ✅ concluída e testada no Playground (05/11/2026)
- [x] AVIF com detecção do servidor · [x] miniaturas · [x] conversão em lote · [x] exclusões · [x] GIF animado · [x] EXIF · [x] log de conversões · [x] `<picture>` com fallback · [x] lazy loading (ajuste do limiar do core)
- [x] Logs do sistema: atividades por usuário, e-mails (com corpo), erros do PHP

### Pendências / limitações conhecidas da Fase 2 (não bloqueiam)
- [ ] **AVIF não validado em imagens grandes:** o PHP em WebAssembly do Playground falha ao codificar AVIF acima de ~300px ("Encoding of color planes failed"); o plugin registra como erro e serve WebP. Validar num servidor real com libavif.
- [ ] **WebP animado não validado:** o ImageMagick do Playground grava só 1 quadro (o plugin descarta e mantém o GIF). Validar num servidor com ImageMagick + libwebp com animação.
- [ ] Imagens: WP 5.8–5.9 não têm `wp_content_img_tag` (só imagens de template ganham `<picture>`); CSS de tema escrito como `figure > img` quebra com o `<picture>` no meio; mudar a qualidade exige "Re-otimizar tudo"; imagens editadas no editor do WP (`-e123`) só com "Otimizar agora"; varredura do lote é lenta em bibliotecas de 50k+ imagens; o EXIF que o WP guarda no banco (`image_meta`) não é limpo.
- [ ] Logs: fatais antes de `plugins_loaded` não são capturados; plugin que chama `set_error_handler` sem encadear corta os avisos; plugins que substituem `wp_mail()` (FluentSMTP etc.) podem deixar e-mails "Pendente"; atrás de proxy/CDN o IP é o do proxy (só `REMOTE_ADDR`, de propósito); não registra edições só de meta/termos nem de rascunhos.
- [ ] Logs: o login com nome de usuário que o WP limpa até ficar vazio (ex.: só tags HTML) não gera registro — o próprio core não dispara `wp_login_failed`.
- [ ] Código morto: handlers de WebP antigos em `admin.js`.

## Segurança ✅ lançada na v0.9.0 (05/11/2026)
Escopo definido pela análise do Wordfence 9.0.2 (só o essencial e útil; sem WAF, scanner de malware, bloqueio por país, tráfego ao vivo, passkeys ou reCAPTCHA — dependem de serviços proprietários ou pesam no servidor).
- [x] Força bruta (+ usuários proibidos, IPs liberados, origem do IP) · [x] erros de login mascarados · [x] descoberta de usuários · [x] XML-RPC · [x] senhas de aplicativo · [x] PHP em uploads · [x] alertas por e-mail
- [x] 2FA (TOTP + recuperação + lembrar dispositivo + obrigatório por função) · [x] senha forte · [x] senhas vazadas (HIBP) · [x] integridade do núcleo (checksums do WordPress.org)

### Pendências / limitações conhecidas da Segurança e do 2FA (não bloqueiam)
- [ ] Bloqueio por IPv6 é por endereço, não por /64. Fonte "Cloudflare" não verifica se o REMOTE_ADDR é da Cloudflare; X-Forwarded-For é falsificável se o proxy não sobrescrever o cabeçalho (avisos na tela).
- [ ] "Esqueci a senha" ainda revela "usuário não encontrado" (só os erros do login são mascarados); URLs bonitas de autor (`/author/<slug>/`) ainda expõem o slug.
- [ ] Usuário proibido mostra duas mensagens juntas no login (genérica + bloqueio) — cosmético.
- [ ] 2FA: plugins que autenticam REST com a senha da conta sem `wp_signon` pulam o 2FA (só XML-RPC é coberto); formulários de login por AJAX de terceiros recebem 403 para quem tem 2FA; o token do login é preso ao IP; multisite não tratado; dispositivos lembrados só podem ser esquecidos todos de uma vez.
- [ ] Integridade não verifica `wp-content` nem a raiz; varredura cortada pelo tempo não é retomada.
- [ ] Snippets com escopo "todo lugar" agora também rodam na tela de login com URL customizada (efeito colateral positivo da correção do Utilities) — conferir se algum snippet de cliente assumia o contrário.

## Fora de escopo (documentado)
- **Multisite:** o plugin é single-site. Custom login URL, uninstall e restrição de acesso não foram desenhados pra rede.
- **Instalações não-standard (Bedrock/Composer):** o interceptor de login assume `ABSPATH . 'wp-login.php'`.
