# Memória do Projeto — WP Admin Toolkit

> **Para Agentes de IA:** Este documento atua como o **Cérebro Secundário** do projeto. Aqui você acumula CONHECIMENTOS, PADRÕES ARQUITETURAIS e DECISÕES (com a razão por trás) descobertas durante o desenvolvimento. **NÃO é changelog** — histórico de releases (versões, listas de arquivos modificados, "Adicionado/Alterado/Removido/Corrigido") vai em [`_docs/CHANGELOG.md`](CHANGELOG.md).
> 
> **MANDATÓRIO:** 
> 1. **Consulte este documento no início de qualquer nova task** para entender o histórico e não repetir erros passados.
> 2. **Atualize este documento ao final de cada sessão/task** com novas descobertas, decisões e problemas em aberto.
> 3. **NÃO duplique conteúdo de changelog aqui** — ver "NÃO INCLUIR" no template abaixo. Regra detalhada em [REGRAS_CONDUTA.md](REGRAS_CONDUTA.md) §5.

---

<!--
=========================================
TEMPLATE PARA NOVAS SESSÕES (COPIE ESTE BLOCO E COLOQUE NO TOPO)
=========================================

## Sessão [X] — [DD/MM/AAAA] ([Breve resumo do que foi feito])

### Objetivo
- [O que o usuário pediu — uma linha de contexto, não enumeração de features]

### Descobertas
- [Peculiaridades do ambiente, libs externas ou código base que a IA não sabia]
- [Root cause de bugs investigados]

### Decisões Tomadas
- [Decisões de design COM A RAZÃO — "preferido X por causa de Y", não "fez X, Y, Z"]

### Padrões Identificados
- [Padrões generalizáveis aplicáveis em futuras sessões]

### Problemas Conhecidos ou Riscos Futuros
- [Algo que ficou pendente, com bug menor ou hardcoded que precisa de refatoração no futuro]

### Dicas para Próximas Sessões
- [Anotação direta de "IA para IA"]

NÃO INCLUIR (vai pra _docs/CHANGELOG.md):
- ❌ Lista de "Arquivos Modificados/Criados/Deletados/Restaurados"
- ❌ Bullets tipo "Adicionado: X" / "Alterado: Y" / "Removido: Z" / "Corrigido: W"
- ❌ Resumo de "o que foi feito nessa release" em formato de release notes
- ❌ Sumário por feature do que entrou na versão
=========================================
-->

## Sessão 22 — 05/11/2026 (v0.9.0 lançada — Pacote de Segurança + 2FA, a partir da análise do Wordfence)

### Objetivo
Owner pediu para analisar o Wordfence 9.0.2 (com REA) e incorporar só recursos essenciais e realmente úteis. Escolheu os "Pacotes 1 e 2": força bruta, erros mascarados, descoberta de usuários, XML-RPC, senhas de aplicativo, PHP em uploads, alertas, 2FA, senha forte, senhas vazadas, integridade do núcleo.

### Descobertas (armadilhas a não repetir)
- **Incluir o `wp-login.php` no `plugins_loaded` (antes do `init`) quebra coisas de forma silenciosa:** a tela simples de login "funciona", mas qualquer tela que enfileire scripts dá fatal (`AUTOSAVE_INTERVAL` indefinida em `script-loader.php`), traduções disparam "loading too early", e módulos criados depois não registram hooks de login. Padrão certo (WPS Hide Login): identificar o slug cedo, carregar o `wp-login.php` no `wp_loaded`, declarando `global $error, $interim_login, $action, $user_login`.
- **Página de erro com o mesmo `<title>` engana teste:** o `wp_die` do 2FA tinha o título "Verificação em duas etapas" — conferir o CONTEÚDO (form presente?) e não só o título.
- **`__()` no construtor de módulo (via `get_settings()`/sanitize) dispara `_load_textdomain_just_in_time` no WP 6.7+.** Sanitização de settings deve usar listas de chaves, nunca arrays com rótulos traduzidos. Para achar a origem: `add_action('doing_it_wrong_run', ...)` + `debug_backtrace`.
- **O Wordfence (free) depende dos servidores dele para o que é "pesado":** regras do WAF, assinaturas de malware, rede de reputação, e até a checagem de senha vazada e os hashes do núcleo. Os equivalentes públicos: API Pwned Passwords (mesmo formato de anonimato k) e `get_core_checksums()` do WordPress.org.
- **`authenticate` @1 retornando WP_Error é sobrescrito pelo core @20** — para bloquear de verdade um IP é preciso remover os autenticadores do core e reforçar o erro @PHP_INT_MAX.
- **A página de configurações salva TODAS as chaves com o que está na tela:** mudar uma option pelo helper e depois clicar num toggle da aba sobrescreve o valor. Em teste, mudar pela UI ou recarregar a aba antes.
- **A pasta temporária da sessão pode ser apagada pelo sistema** (perdemos o ambiente de teste 2×). Ambiente agora permanente em `_dev/playground/` (scripts no projeto; cópia do plugin e imagens em `~/Library/Caches/wpat-playground`).

### Decisões Tomadas
- **Padrões das opções novas:** liga o que é seguro (força bruta, mascarar erros, enumeração, senha forte, senha vazada p/ admins, integridade, alerta de bloqueio); desliga o que pode afetar um site existente ao atualizar (XML-RPC, senhas de aplicativo, PHP em uploads, alerta de login de admin, 2FA obrigatório).
- **Bloqueio por força bruta só no login** (não no site inteiro) — menos risco de travar visitante legítimo atrás do mesmo IP.
- **QR code do 2FA com encoder próprio** (sem biblioteca/download), validado decodificando com `BarcodeDetector` no navegador e CoreImage no macOS. Chave em texto sempre visível como alternativa.
- **Códigos de recuperação com `wp_hash_password`** (não HMAC com salt): trocar os salts do wp-config inutiliza os segredos TOTP, mas os códigos de recuperação continuam valendo para o usuário reconfigurar.
- **Wordfence analisado só para ideias** — reimplementado com código próprio (Wordfence é GPLv3).

### Dicas para Próximas Sessões
- Gerar código TOTP no navegador para testar login: WebCrypto HMAC-SHA1 sobre a chave Base32 mostrada no cadastro (função `wpatTotp` usada nesta sessão; `crypto.subtle` funciona em 127.0.0.1).
- Helper: `mkusers` cria `tfa_admin`/`tfa_editor` com a senha de teste do próprio helper; `testpass` entrega essa senha ao script do navegador (nunca digitar a senha nos comandos); `setopt` ajusta uma chave de option `wpat_*`; `plant`/`unplant` testam a integridade.

---

## Sessão 21 — 05/11/2026 (v0.8.0 lançada — Fase 2: módulos Imagens e Logs)

### Objetivo
Implementar a otimização de imagens do roadmap e, a pedido do owner no meio da fase, logs do sistema (atividades por usuário, e-mails, erros). Owner escolheu: arquitetura de "versões paralelas" (sidecars + `<picture>`), os 4 grupos de atividades, e guardar o corpo dos e-mails.

### Descobertas (armadilhas a não repetir)
- **`WP_Image_Editor_Imagick::strip_meta()` preserva EXIF/IPTC/XMP de propósito** (e só roda ao redimensionar). Para gerar arquivo sem GPS é preciso um editor próprio que faça `stripImage()` (mantendo só ICC).
- **GD não grava WebP/AVIF de imagem com paleta** ("Palette image not supported by webp"), e o editor GD do core não converte. Todo GIF e PNG de 8 bits caem nisso → `imagepalettetotruecolor()` + `imagesavealpha()` antes de salvar.
- **Não reaproveitar um `WP_Image_Editor` depois de `save()`:** ele passa a tratar o arquivo recém-gravado como "o arquivo" (o `set_quality` do GD chama `wp_get_webp_info` nele). Se esse arquivo for apagado ("sem ganho"), o próximo save lê arquivo inexistente.
- **Codificador pode "dar certo" e gravar 0 byte** (AVIF do GD no Playground). Sempre conferir `filesize > 0`; 0 byte passava no teste "menor que o original" e inflava a estatística.
- **`Imagick::writeImages()` pode retornar true sem criar o arquivo** (Playground/WASM) e há builds que gravam WebP animado com 1 quadro só. Gravar via `getImagesBlob()` + `file_put_contents` e exigir o bloco `ANIM` — nunca servir um WebP estático no lugar de um GIF animado.
- **`<source srcset>` incompleto rebaixa a qualidade:** o navegador escolhe dentro da PRIMEIRA fonte compatível. Solução: srcset completo com cadeia por candidato AVIF → WebP → URL original (o `type` só decide se a fonte é considerada; o arquivo é decodificado pelo conteúdo).
- **Em tema de blocos a imagem destacada passa de novo pelo filtro de conteúdo SEM id de anexo** → caminho "checar o disco". Esse caminho precisa exigir arquivo > 0 byte.
- **Item flex não encolhe abaixo do conteúdo sem `min-width: 0`:** tabelas largas nas abas novas empurravam a página toda para fora da tela em 1024px.
- **No painel do navegador do app, `window.confirm()` é recusado automaticamente** — botões com confirmação parecem "não fazer nada". Para testar: `window.confirm = () => true`.
- **`wp_login_failed` não dispara quando o `sanitize_user` deixa o usuário vazio** (ex.: só tags HTML) — comportamento do core, não do log.
- **O log de erros novo serviu de ferramenta de diagnóstico** durante os próprios testes (pegou o fatal de um script de teste, os avisos de AVIF e o warning do arquivo apagado). Vale usar a aba Erros ao investigar sites de clientes.

### Decisões Tomadas
- **Sidecars em vez de substituir o arquivo:** lote funciona na biblioteca antiga sem reescrever URLs nos posts; desligar é reversível; o `<picture>` tem fallback real.
- **Logs em tabela própria** (não options/CPT): volume alto, filtros e retenção. Erros do PHP bufferizados e gravados no shutdown (gravar no meio de uma query do `$wpdb` corromperia o estado dela).
- **Módulo Logs foi feito só com arquivos novos, em paralelo ao de Imagens;** a ligação nos arquivos compartilhados (core, admin-page, uninstall) ficou para o agente principal depois que ambos terminaram — evitou conflito de edição.

### Dicas para Próximas Sessões
- Ambiente: `.claude/launch.json` → `wpat-playground` também monta `testimg/` (fotos com GPS, rotação 6, PNG, GIF animado) em `/wp-content/wpat-testimg/` para upload real via `async-upload.php`. Helper ganhou `att` (arquivos + EXIF de um anexo), `ls`, `imgcaps`, `mkpost`, `mail`, `warn`, `logs`, `backdate`, `legacy_webp`.
- O Playground informa `PHP_VERSION` 8.5 mesmo com `--php=8.3` no banner — não confiar no banner.

---

## Sessão 20 — 04/11/2026 (Fase 1 da v0.8.0 — UX/arquitetura + Snippets CSS/JS)

### Objetivo
Owner pediu "implemente todos os recursos listados como pendentes". Combinado: 2 fases (Fase 1 = UX/arquitetura + Snippets CSS/JS; Fase 2 = imagens), sem versionar a 0.7.2 separada, SVG por allowlist própria (sem lib), separadores nativos preservados no modo flat.

### Descobertas (armadilhas a não repetir)
- **`?>` dentro de comentário `//` FECHA o modo PHP.** Escrever `<?xml-stylesheet?>` num comentário de linha quebrou o arquivo ("Unclosed '{'"). Em comentários, nunca escrever `?>` literal.
- **`add_option` NÃO é trava atômica.** Faz `get_option` e depois `INSERT ... ON DUPLICATE KEY UPDATE` — dois requests passam juntos e os dois "ganham". Trava de verdade: `$wpdb->query("INSERT IGNORE INTO {$wpdb->options} ...")` (1 = pegou, 0 = já existia), como o core faz em `WP_Upgrader::create_lock()`. Funciona no SQLite do Playground.
- **Slug de item de menu não é único.** Um custom item que aponta pra `edit.php` tem o mesmo slug de Posts; casar por slug fazia o link sumir. Identificar custom items pelo id HTML (`menu-custom-<id>` em `$menu[5]`).
- **Itens de grupo recolhido no sidebar parecem "ocultos por CSS".** O editor media visibilidade no DOM do sidebar real; com o grupo recolhido os itens sumiam do editor e o auto-save os apagava de `groups[].items`. Ao medir, tirar a classe `collapsed` e devolver no mesmo tick.
- **Snippet de admin (CSS/JS) pode travar a própria tela de correção.** Decidido não imprimir CSS/JS de snippet na página do plugin nem no edit screen do CPT.
- **Sanitizador SVG por allowlist precisa tratar a raiz à parte** — o walker só percorria filhos e deixou passar `<svg onload>` no primeiro teste. Também remover DOCTYPE (entidades internas viram `<script>` no navegador sem aparecer no DOM do PHP) e PIs (`xml-stylesheet` → XSLT).

### Decisões Tomadas
- **Trabalho dividido por módulo em agentes paralelos** (Snippets / Menu Editor), cada um com lista explícita de arquivos permitidos; a peça compartilhada (helper de restrição no Core) foi feita ANTES de dividir. Funcionou sem conflito. Teste de ponta a ponta feito depois, no Playground, pelo agente principal.
- **`<style>` volta a ser aceito no SVG** (com CSS filtrado) porque exports do Illustrator dependem de classes `.st0` — removê-lo (v0.7.1) quebrava as cores.
- **Single-use que dá erro mantém `wpat-error`** em vez de virar draft — o usuário precisa ver o erro.

### Dicas para Próximas Sessões
- Ambiente de teste: `.claude/launch.json` → `wpat-playground` (Playground CLI 3.1.59, PHP 8.3). Monta uma CÓPIA de `files/` (sincronizar com `rsync -a --delete files/ <scratch>/wpat-plugin/`) + mu-plugin helper com `?wpat_test_as=<login>`, `?wpat_test_dump=option|post|snippets|can|debuglog|locks|set_restrict|reset_restrict|revisions`. Os caminhos apontam pro scratchpad da sessão — recriar se a pasta temporária sumir.
- Ao editar a função `neutralize_js` (class-snippets.php), conferir que os escapes `s`/`S` continuam literais (`grep -n 'u00' includes/modules/class-snippets.php`) — algumas ferramentas convertem `\uXXXX` no caractere.

---

## Sessão 19 — 04/11/2026 (Validação manual da v0.7.1 num WordPress real — 5 bugs novos)

### Objetivo
Rodar o checklist de validação manual do ROADMAP num WP rodando de verdade (as correções da v0.7.1 só tinham passado por lint/reprodução isolada).

### Descobertas (armadilhas a não repetir)
- **NUNCA mapear meta caps de CPT (`edit_post`/`read_post`/`delete_post`) para um cap primitivo.** O `register_post_type` grava cada meta cap custom em `$post_type_meta_caps[custom] = core`. Com `'delete_post' => 'manage_options'`, o WP passa a tratar `current_user_can('manage_options')` NO SITE INTEIRO como o meta cap `delete_post` sem post → notice "must always check it against a specific post" + `do_not_allow`. Admin perde Configurações e a página do plugin. Padrão certo: `capability_type => ['x','xs']` (meta caps viram `edit_x`/`read_x`/`delete_x`, nomes únicos) + `map_meta_cap => true` + `capabilities` mapeando SÓ os primitivos (`edit_posts`, `publish_posts`, `create_posts`...) para `manage_options`.
- **Lint e reprodução isolada não pegam bug de integração com o WP.** Os 2 críticos desta sessão (meta cap + XSS SVG) só apareceram num WP rodando. O ambiente de teste que funcionou: `@wp-playground/cli server` com o plugin montado a partir de uma CÓPIA (nunca montar `files/` — o uninstall do WP apagaria o código-fonte) + mu-plugin helper só-local pra trocar de usuário sem senha e inspecionar options/posts.
- **ID de metabox == ID de campo dentro dela = seletor pega a `<div>`.** `add_meta_box('foo', ...)` cria `<div id="foo">`; um `<textarea id="foo">` dentro dela gera ID duplicado e `$('#foo')` retorna a div. Use ID de metabox com sufixo (`foo_box`).
- **DOM do PHP: compare `localName`, não `tagName`.** Elemento com prefixo (`<x:script xmlns:x="http://www.w3.org/2000/svg">`) tem `tagName = "x:script"`, mas o navegador executa como `<script>`. Mesma lógica do `removeAttributeNode` da sessão 18.
- **Navegador ignora TAB/LF/CR no meio do esquema de URL.** `java&#9;script:` vira `javascript:` (o DOM já decodifica a entidade para TAB). Normalizar o valor removendo `[\x00-\x20\x7f]` antes de procurar esquemas perigosos.
- **`$menu` no hook `admin_menu` ainda NÃO está ordenado.** O core insere Posts/Páginas depois de Comentários e só faz `uksort($menu, 'strnatcasecmp')` depois do `do_action('admin_menu')`. Qualquer snapshot/iteração por ordem visual precisa ordenar uma cópia com `strnatcasecmp`.
- **`wpat_menu_editor.enabled` nasce `false` na ativação** e `apply_customizations()` sai cedo sem ele; só o save do editor grava `1`. Qualquer código que escreva na option do Menu Editor de fora (ex.: auto-hide) precisa garantir `enabled = 1`.

### Decisões Tomadas
- Correções feitas numa cópia de teste, validadas no navegador, e só depois propostas pro `files/` — o owner aprova antes de tocar no código-fonte.
- Restrição nos AJAX do Menu Editor/Snippets ficou como pendência (não corrigida): quem está restrito também é admin, então não é fronteira de segurança forte; correção mexe em ~10 handlers.

### Dicas para Próximas Sessões
- `node` existe em `~/.local/node/bin` (não está no PATH padrão do shell). Playground CLI fixado numa versão com 2+ semanas (3.1.59).
- No Playground o site responde em `127.0.0.1:9400`; o `--login` só autentica `localhost` — usar o helper (`/?wpat_test_as=admin`) pra logar.

---

## Sessão 18 — 02/07/2026 (v0.7.1 — Revisão completa de código para lançamento, 6 bloqueadores corrigidos)

### Objetivo
Owner pediu `/contexto` + "verificação em pendências e revisão de todo o código do plugin para lançamento". Rodei 4 revisores paralelos (Snippets / Utilities+Admin Panel / Menu Editor / Core+JS), verifiquei cada achado no código (com reprodução em PHP dos dois comportamentos não-óbvios) e corrigi tudo: 6 críticos + importantes + menores + sync de docs. Detalhes de "o que mudou" no CHANGELOG; aqui só o conhecimento generalizável.

### Descobertas (armadilhas de PHP/WP a não repetir)
- **`eval('return; ' . $code)` NÃO é seguro pra validar sintaxe.** O PHP faz early-binding de declarações top-level (`function`/`class`) ANTES do `return` rodar. Reproduzido: `eval("return; function f(){}")` deixa `function_exists('f') === true`. Se `f` já foi declarada no request (snippet ativo), a revalidação dá "Cannot redeclare" — **fatal NÃO capturável por `catch(\Throwable)`** (exit 255). Isso causava WSOD ao salvar. **Use `token_get_all('<?php ' . $code, TOKEN_PARSE)` dentro de `try/catch(\ParseError)`** — só parseia, não declara nem executa. Disponível desde PHP 7.0.
- **`DOMElement::removeAttribute($name)` NÃO remove atributo com namespace.** Pra `xlink:href`, `$attr->name` retorna o **local name** `"href"`, e `removeAttribute('href')` não toca no atributo namespaced → o vetor de XSS mais comum em SVG (`<a xlink:href="javascript:...">`) passava intacto. Reproduzido com o código exato do plugin. **Colete os NÓS `DOMAttr` e use `$element->removeAttributeNode($attr)`** (cobre namespaced). Use `$attr->localName` pra comparar nome.
- **`wp_update_post`/`wp_insert_post` esperam dados COM slashes** — internamente fazem `wp_unslash` antes de gravar. Se você já fez `wp_unslash($_POST[...])` (necessário pra validar/processar), precisa **re-slashar com `wp_slash()`** antes de passar pro update/insert, senão toda `\` do conteúdo é comida (regex, `\n`, namespaces). Vale pro `post_content`, `post_title`, `post_excerpt`.
- **`save_post_<cpt>` é global ao CPT.** Se qualquer código (ex.: o engine de snippets no `init`) faz `wp_update_post` noutro post do mesmo CPT DURANTE um request de save, o hook re-entra com o `$_POST` do post que o usuário editou → clobber. **Guarda mínima: `if ((int)($_POST['post_ID'] ?? 0) !== (int)$post_id) return;`** no topo do handler.
- **`register_post_type` com `show_ui = true` + `capability_type = 'post'` (default) = escalada de privilégio** pra CPTs que executam algo perigoso. Qualquer Author/Editor acessa `post-new.php?post_type=X` por URL direta. **Mapeie TODAS as caps pro cap desejado** via array `capabilities` (mantendo `map_meta_cap = true`) + cheque explicitamente no `save_*`. Endpoints AJAX gated não bastam — o editor nativo é outro caminho.

### Decisões Tomadas (com razão)
- **Sentinel de crash: propriedade de instância, não transient.** `register_shutdown_function([$this, ...])` segura a referência ao objeto, então `$this->executing_snippet_id` sobrevive ao shutdown. Ganhos vs transient: (a) é por-processo → elimina o falso-positivo em que um fatal de OUTRO request lia o sentinel global e desativava snippet saudável; (b) zero write no options table por request (o transient escrevia 2 rows/snippet em todo pageview). Complemento: confirmar `strpos(error['file'], "eval()'d code")` pra garantir que o fatal veio do eval.
- **`capture_menu` só pra `manage_options`.** O transient `wpat_original_menu` é global e era sobrescrito por QUALQUER user logado (com o menu filtrado pela capability DELE). Admin abria o editor vendo um menu incompleto e o save (que serializa do DOM) removia os slugs faltantes dos grupos. Como o snapshot só é consumido por endpoints manage_options, capturar só pra admin corrige a integridade E corta write no hot path.
- **Custom items: mapa id→slug real em runtime.** O slug gravado em `$menu[2]` (`wpat-ext-...` ou a URL) difere do id (`custom_...`) que aparece em `menu_order` e `custom_items[].group`. Sem um mapa, a reordenação nunca achava o item e ele caía no fim. Mapa preenchido em `add_custom_items`, consumido por `apply_flat_order` (traduz) e `apply_group_structure` (injeta no grupo).
- **`token_get_all` em vez de manter a validação por eval** apesar de mudar a técnica testada: o WSOD era pior que qualquer regressão teórica; `token_get_all(TOKEN_PARSE)` cobre o caso real (erro de sintaxe) sem os efeitos colaterais.
- **Whitelist de módulos no `ajax_save_settings`** em vez de `default:` no switch: mais explícito e à prova de futuro. Um `module` desconhecido zerava options existentes (`update_option('wpat_'.$module, [])`).

### Padrões Identificados
- **Validar código não-confiável = parsear, nunca executar.** `token_get_all(..., TOKEN_PARSE)` é a ferramenta certa no PHP (não há `php -l` via API; `php_check_syntax` foi removido). `eval` mesmo com `return` tem efeitos colaterais de parse-time.
- **Remoção de atributo DOM com namespace = por nó.** Sempre `removeAttributeNode`/`removeAttributeNS`, nunca `removeAttribute(localName)` pra atributos prefixados.
- **Slashing roundtrip do WP:** `$_POST` chega slashed → `wp_unslash` pra usar → `wp_slash` pra devolver ao `wp_*_post`. Pular qualquer ponta corrompe dados.
- **Transients globais como sentinel de request são frágeis** em concorrência. Se o consumidor é o mesmo objeto (shutdown handler), prefira propriedade de instância.
- **Revisão paralela por módulo funciona bem** pra codebase deste tamanho: 4 agentes cobriram ~8k linhas, cada um com contexto específico do slice + trade-offs aceitos pré-listados (pra não re-flagar). Verificar cada achado no código antes de aceitar pegou zero falsos-positivos aqui, mas a reprodução dos 2 comportamentos de PHP confirmou que valiam correção.

### Problemas Conhecidos / Riscos
- **Nenhuma correção foi validada num WP real** — só `php -l`, reprodução isolada dos comportamentos de PHP e checagem de sintaxe JS (via `deno`). Checklist de validação manual em [ROADMAP.md](ROADMAP.md). É o gate real antes de bater o martelo no lançamento.
- **Race de single-use** em 2 requests admin concorrentes (ambos passam o check `_wpat_executed` antes de qualquer um gravar) — narrow, single-site/admin-only, deixado como está com nota no roadmap.
- **Constante `TRANSIENT_EXECUTING` ficou órfã na classe** (só usada em `uninstall.php` pra limpar o transient legado de instalações v0.6–0.7.0). Mantida de propósito.

### Dicas para Próximas Sessões
- Ao mexer em qualquer coisa que grave `post_content`/`post_title` via `wp_*_post`, lembrar do `wp_slash`. É invisível no lint e só aparece com conteúdo que tem `\`.
- Ao validar sintaxe de snippet, NUNCA voltar pro `eval` — o comentário no `validate_php_syntax` explica o porquê.
- Ferramentas locais disponíveis neste ambiente: `php 8.5` (lint + reprodução) e `deno` (checagem de sintaxe JS). Não há `node`.
- O contrato de `hidden_items` do Menu Editor é mapa `slug => roles[]`, NÃO lista de slugs. Qualquer código que adicione item oculto (ex.: auto-hide) deve usar `$arr['slug'] = []`, não `$arr[] = 'slug'`.

---

## Sessão 17 — 22/05/2026 (v0.7.0 — Refactor UX dos Snippets para o editor nativo WP)

### Objetivo
Owner reclamou que (a) a subpágina hidden + padrão de salvamento próprio (dois botões "Salvar" e "Salvar e Ativar") gerou confusão; (b) UI deveria ser próxima do editor de posts padrão do WP. Mudança: passar a edição para o editor nativo do WP via `show_ui = true` no CPT + metaboxes custom, mantendo a lista custom no tab Snippets.

### Descobertas
- **`show_ui = true` + `show_in_menu = false`** é o combo certo pra "CPT que tem edit screen nativo mas não polui o menu". URL ainda funciona via `post-new.php?post_type=X` e `get_edit_post_link()`.
- **`gettext_with_context` filter pra trocar labels nativos**: o WP usa traduções por contexto, então pra trocar "Excerpt"/"Trecho" pra "Descrição" precisa interceptar e checar `$screen->post_type`. Filter dispara muito (todas as strings do edit screen), então retorno cedo (`if domain !== 'default'`) e checagem de screen são cruciais pra performance.
- **`post_updated_messages` filter** customiza as mensagens "Post updated" do WP. Array indexado por post_type, com 11 estados (0=vazio, 1=updated, 4=updated (idêntico), 6=published, 7=saved, etc.). Subbing por "Snippet atualizado" / "publicado (ativo)" deixou a UX bem mais clara.
- **`save_post_<cpt>` hook recebe `$post_id, $post`** (não só id como `save_post`). Permite checar `post_status` final sem nova query.
- **Re-update dentro do save_post**: pra forçar `post_status = 'draft'` quando há erro de sintaxe, precisamos chamar `wp_update_post` MAS desconectar nosso próprio hook antes (`remove_action` + `add_action`) — senão recurseia infinitamente.
- **`redirect_post_location` + transient + query var + admin_notices**: o padrão WP de feedback pós-save. Mais "natural" que AJAX errors — o user vê o page reload normal do WP com nosso notice em cima. Trade-off: feedback não é instantâneo (precisa reload).
- **`wp_enqueue_code_editor` retorna settings**: o JS recebe esse settings via inline script (`wp_add_inline_script('code-editor', ...)`) que chama `wp.codeEditor.initialize($('#textarea_id'), settings)`. Mais simples que arquivo JS separado.
- **`display_post_states` filter** permite injetar estados custom na coluna de status da list table do WP. Útil pra mostrar "Erro" em snippets `wpat-error` se algum dia a list table nativa for usada (atualmente não — usamos a nossa).

### Decisões Tomadas
- **Manter nossa lista custom no tab Snippets** (não migrar pra list table nativa do WP): a nossa tem features (toggle inline, busca live, filtros, bulk com export/import) que a nativa não oferece. Migrar perderia valor. Trade-off: o usuário tem 2 padrões diferentes de UI (lista custom + edit screen nativo) — aceito porque a divisão é clara (listar vs editar).
- **Save AJAX descartado** em vez de mantido pra compatibilidade: o ponto da migração era eliminar o "padrão de salvamento próprio". Manter AJAX confundiria de novo. Save é via save_post nativo e ponto.
- **Metabox de erro condicional**: `register_metaboxes()` checa o status do snippet e só registra a metabox de erro se for `wpat-error`. Evita renderizar uma metabox vazia ou com placeholder em snippets saudáveis.
- **Excerpt do WP reutilizado pra descrição** em vez de metabox custom: o WP já tem essa metabox prontíssima, com sanitize correto. Renomeamos só o label via `gettext` filter.
- **Validação de sintaxe MANTIDA** apesar de não ter AJAX feedback instantâneo: o valor de rejeitar código sintaticamente inválido vale o pequeno atrito do reload (que é o que o user já esperava do WP nativo).
- **`single-use` reset no save**: salvar um snippet (mesmo sem mudar nada) zera o flag `_wpat_executed`. Assim, re-publicar um snippet single-use que já rodou faz ele rodar de novo. Decisão alternativa rejeitada: pedir explicitamente "Re-executar este snippet" — mais cliques, sem ganho.
- **Wp_nonce_field na metabox de código** (não nas outras): nonce único cobre todo o save_metaboxes. Mais simples.

### Padrões Identificados
- **`show_ui` + `show_in_menu = false`** = "CPT com edit screen nativo invisível no menu". Combo útil pra plugins que querem reutilizar UI do WP sem comprometer organização do menu lateral.
- **`save_post_<cpt>` em vez de `save_post`** + `init` registra CPT: hook por CPT só dispara pra esse tipo, evita checagem condicional dentro do callback.
- **Self-removing hook pra evitar recursão** no `save_post`: `remove_action` antes do `wp_update_post`, `add_action` depois. Pattern padrão pra updates programáticos dentro do save hook.
- **`wp_add_inline_script` pra config server-side em JS**: mais limpo que `wp_localize_script` quando os dados são consumidos uma vez na init. Não polui o global namespace.
- **Validação no `save_post` com transient + redirect + admin_notice**: o jeito idiomático do WP de mostrar erro de save sem AJAX. Substitui o padrão SPA. Aceitável quando o save em si é raro (não auto-save).

### Problemas Conhecidos / Riscos
- **Snippets `wpat-error` no edit screen do WP**: o WP não conhece esse status nativamente. Provavelmente a caixa "Publicar" mostra fallback ("Rascunho" ou estranho). Aceitável — a metabox de Erro deixa o status claro pro user. Se virar fricção real, considerar registrar como `register_post_status` com fallback público pra UI.
- **Erro de sintaxe força draft mas mantém o code**: o user salvou código quebrado, ficou em draft com erro mostrado. Próximo save com sintaxe OK volta pra publish. OK, mas se o user clicar "Publicar" novamente sem corrigir, fica num loop de draft. Aceitável.
- **`gettext` filter roda muito por request**: minha implementação tem 2 early returns rápidos (`$domain !== 'default'` e `! is_admin()`), mas mesmo assim corre por toda string do edit screen. Performance OK, mas vale lembrar se algum dia houver lentidão no edit screen.
- **Snippets criados na v0.6.0 funcionam normalmente**: schema de meta/CPT/status idêntico. Sem migration necessária.

### Dicas para Próximas Sessões
- **Pra adicionar uma metabox nova no edit screen**: criar método `render_<nome>_metabox`, registrar em `register_metaboxes` com `add_meta_box`, salvar em `save_metaboxes` checando `$_POST`. O nonce já está renderizado pela metabox de código — reusa.
- **Pra adicionar status custom novo**: `register_post_status` no `init` priority 0, mais filter `display_post_states` pra label, mais ajustes em `get_posts` queries onde fizer sentido (ex.: a engine só executa `publish`).
- **Pra debugar erro de sintaxe no save**: o transient `wpat_syntax_error_<post_id>` (60s) tem a mensagem do `ParseError`. Inspect na DB ou via WP-CLI: `wp transient get wpat_syntax_error_123`.
- **Lista nativa do WP do CPT está disponível em `edit.php?post_type=wpat_snippet`**: como `show_ui = true`, o WP renderiza essa página automaticamente. Não temos link pra ela, mas se quiser explorar, é via URL direta. Útil pra ver lixeira nativa, revisions, etc.

---

## Sessão 16 — 22/05/2026 (v0.6.0 — Módulo Snippets, Fase 4 completa)

### Objetivo
Implementar o módulo Snippets, último placeholder do plugin. Owner pediu editor livre estilo Code Snippets plugin, PHP apenas, CPT privado, 4 escopos, safe mode, tags, import/export JSON. Fluxo completo `/contexto → brainstorming → design doc → plano → execução`.

### Descobertas
- **`wp_enqueue_code_editor( ['type' => 'application/x-httpd-php'] )` é a forma canônica de ter CodeMirror no admin WP** — built-in desde 4.9. Retorna settings que o JS usa via `wp.codeEditor.initialize(textarea, settings)`. Zero CDN externo, segue color scheme do usuário. Necessário enfileirar manualmente `jquery` antes do código JS que usa, porque `code-editor` não declara essa dep.
- **`register_post_status()` precisa rodar em `init`** — mesmo com `'internal' => true`. Se rodar mais cedo (ex.: `plugins_loaded`), `wp_insert_post` rejeita o status como inválido em algumas versões do WP.
- **`eval('return; ' . $code)` é técnica válida pra detectar `ParseError` sem executar** — o `return` faz early-exit antes de qualquer side-effect runtime, mas a fase de parsing do PHP roda antes do return, então erros de sintaxe são lançados como `\ParseError` capturável via try/catch.
- **`register_shutdown_function` + transient sentinel** é o padrão consagrado pra detectar fatal errors em código user-supplied. Transient `wpat_executing_snippet` setada antes de `eval()` e deletada depois. Se shutdown handler ver `error_get_last()` com E_ERROR/E_PARSE/E_CORE_ERROR/E_COMPILE_ERROR E o transient existir, sabe qual snippet causou — try/catch sozinho não pega E_ERROR.
- **`wp_doing_ajax()` e `wp_doing_cron()` são essenciais pra resolução do escopo "frontend"** — sem essas checagens, AJAX requests e cron jobs (que rodam com `!is_admin()`) executariam snippets marcados como "frontend" indevidamente.
- **`add_submenu_page(null, ...)` registra rota admin sem entrada em menu nenhum**. O hook resultante é `admin_page_<slug>` (não `toplevel_page_<slug>`), o que afeta o check do `enqueue_admin_assets`. Detectar é via `if ($hook === 'admin_page_wp-admin-toolkit-snippet-edit')`.
- **Subpágina hidden não recebe automaticamente os assets gerais da settings page principal** — `enqueue_admin_assets($hook)` precisa cobrir explicitamente os dois hooks (`toplevel_page_wp-admin-toolkit` E `admin_page_wp-admin-toolkit-snippet-edit`).

### Decisões Tomadas
- **CPT privado em vez de option array**: snippets podem crescer pra dezenas e cada um tem código grande. `wp_posts` escala melhor que option serializada. Bônus: revisions nativas, busca nativa, `WP_Query` funcional. Aceita-se a leve complexidade adicional (sanitize de meta, taxonomy) em troca de escala.
- **Status customizado `wpat-error`** em vez de meta `is_broken`: aproveita o sistema nativo de post_status do WP. Filtrar execução via `post_status = 'publish'` no `get_posts` da engine é automático (snippets com erro não rodam). Permite restaurar pra publish ao "limpar erro" via toggle.
- **Save manual em vez de auto-save com debounce** (diferente dos outros módulos): PHP é arriscado demais pra auto-save em cada keystroke. Botão "Salvar" + "Salvar e Ativar" explícito + `ParseError` check antes de persistir. Ctrl+S como atalho mantém produtividade. Padrão diferente do resto do plugin, mas justificado.
- **Import sempre como `draft`**: segurança. Usuário revisa antes de ativar snippets importados de outras fontes, mesmo se exportou do próprio site. Reduz risco de re-importar e ativar acidentalmente algo que estava inativo de propósito.
- **Fail-soft em crash protection**: se `wp_update_post` falhar dentro do shutdown handler (DB já corrompido), a transient `wpat_last_crash` ainda persiste a info pra mostrar notice. Defense-in-depth.
- **Safe mode com 2 camadas**: query string `?wpat_safe_mode=1` (recovery rápido, "estou em pânico, abre o admin"), constante `WPAT_SAFE_MODE = true` em `wp-config.php` (recovery permanente, "deixa desligado até eu consertar"). Query string é UX; constante é o "freio de mão".
- **Nonce dual** (`wpat_nonce` para lista, `wpat_snippet_edit_nonce` para editor): limita blast radius. Se um nonce vazar via CSRF improvável, o atacante só consegue o subset de ações daquele contexto. `ajax_delete_snippet` aceita ambos porque delete acontece de duas origens (linha da lista vs. botão do editor).
- **Subpágina hidden via `add_submenu_page(null, ...)`** em vez de tab adicional dentro do mesmo URL: edição de PHP merece tela cheia e URL própria. Padrão familiar de "Editar X" no WordPress.

### Padrões Identificados
- **Sentinel transient + shutdown handler** é o padrão certo pra capturar fatal errors em código não-confiável executado server-side. Try/catch sozinho não pega E_ERROR — só `Throwable` em PHP 7+, e mesmo assim só erros que o engine deixa ser interceptados.
- **CPTs privados (sem UI nativa) com `add_submenu_page(null, ...)`** são úteis quando o plugin quer rotas dedicadas no admin sem poluir o menu WP. Funcionam como subpáginas normais, só não aparecem em menu nenhum — acesso via URL direta ou link interno.
- **Nonce dedicado por contexto** (lista vs. editor) é mais defensivo que nonce único global. Combina bem com o padrão "endpoint específico, contexto específico, nonce específico".
- **Hook name diferente para subpáginas hidden**: `admin_page_<slug>` em vez de `toplevel_page_<slug>` ou `<parent>_page_<slug>`. Não confiar em string interpolation — checar via var_dump uma vez ou consultar o source do WP.
- **`eval('return; ' . $code)` em closure isolado** é a forma idiomática (entre as não-ideais) de detectar parse errors no PHP runtime sem executar. PHP não tem `php -l` nativo via API; `php_check_syntax()` foi removido em 5.0.5.

### Problemas Conhecidos / Riscos
- **eval() tem reputation problem**: justificado por capability check (`manage_options`) + safe mode + crash protection. Pra usuário admin que já tem acesso a `edit_themes` / `edit_plugins`, eval não é privilege escalation. Mas qualquer log de auditoria que escaneie por `eval(` vai reclamar — documentar.
- **Single-site only**: não testado em multisite; `register_post_type` por network não foi configurado. Documentar como tal.
- **`validate_php_syntax` em closure isolado** previne uso de `$this` ou variáveis locais, mas não previne side effects parse-time como `class Foo {}` ou `function bar() {}` — declarações são processadas durante o parse. Mitigação prática: closure scope previne acesso a variáveis externas; aceitar que se o código define funções globais, elas vão ficar definidas durante o save. Pra uso real isso é ok (admin já tinha capability de fazer isso).
- **Hook `register_post_status` no `init` cria janela** onde o status existe mas o user pode fazer get_posts pra outras prioridades de init que vieram antes. Aceitável — no ciclo normal nenhum código tenta read antes de priority 1.
- **Auto-hide do tab Snippets via Restrict Access**: o `current_user_can_access_plugin` do Core já cobre — quem é restringido não vê o tab. Mas a subpágina de edição também checa via `render_snippet_edit_page` — defense-in-depth duplicada (intencional).

### Dicas para Próximas Sessões
- **Pra debugar snippet quebrado**: adicionar `?wpat_safe_mode=1` na URL admin → snippets param de rodar nesse request. Snippet com fatal já vai estar em `wpat-error` automaticamente; vai pra lista, religa (clique no toggle), edita e corrige.
- **Pra testar single-use sem rebuild**: criar snippet single-use, ativar, recarregar admin → snippet rodou, meta `_wpat_executed=1`, status virou `draft`. Pra rodar de novo, editar e salvar (reset do meta no save).
- **Se for adicionar suporte a CSS/JS no futuro**: criar campo meta `_wpat_type` (php/css/js) e bifurcar o `execute_snippet` por tipo. Estrutura atual está preparada — CSS injetaria via `admin_head`/`wp_head`, JS via `admin_footer`/`wp_footer`, ambos respeitando o escopo já configurado.
- **CodeMirror pode falhar de inicializar** se outro plugin enfileira uma versão conflitante ou se `wp.codeEditor` não estiver definido. O fallback no `snippets-edit.js` adiciona classe `.fallback` no wrap e mantém o textarea funcional.
- **Brainstorming + plano + executing-plans em sequência foi efetivo aqui** — owner pré-autorizou execução, o que permitiu pular as checkpoints intermediárias do executing-plans (review entre batches). Em features mais arriscadas, manter os checkpoints.

---

## Sessão 15 — 19/05/2026 (v0.5.3 — Fix urgente: replace_all gerou referência circular no accent)

### Descoberta crítica
Usar `Edit replace_all` em arquivos CSS é PERIGOSO quando o valor sendo substituído pode aparecer nas próprias DECLARAÇÕES de variáveis CSS (não só em usos).

### O bug
No commit da v0.5.2, fiz:
1. Adicionei no topo do admin.css o bloco de override:
   ```css
   body.wpat-custom-ui-active .wpat-wrap {
       --wpat-accent: #4a0ff9; ...
   }
   ```
2. Em seguida rodei `Edit replace_all` substituindo `#4a0ff9` → `var(--wpat-accent)` em todo o arquivo.
3. O replace_all não distingue contexto — substituiu também os `#4a0ff9` dentro do bloco de override, gerando:
   ```css
   body.wpat-custom-ui-active .wpat-wrap {
       --wpat-accent: var(--wpat-accent); ← referência circular
   }
   ```

CSS detecta esse cycle e descarta o valor (variable cycle invalid). `var(--wpat-accent)` em usos passa a resolver pro initial value. Pra `background`, initial é `transparent` → botões `.active` ficavam sem fundo, com texto branco em fundo branco → "invisíveis".

### Padrão pra evitar (Dica permanente)
**SEMPRE faça `replace_all` ANTES de adicionar as declarações com os mesmos valores literais.** Ou faça os Edits individualmente com contexto suficiente pra não pegar declarações por engano. Ou comente a declaração antes do replace_all e depois reescreva.

Fluxo correto teria sido:
1. Identificar todos os usos
2. `replace_all #4a0ff9 → var(--wpat-accent)` ANTES de adicionar qualquer bloco contendo `#4a0ff9`
3. Adicionar os blocos de declaração depois

### Padrão arquitetural (também útil)
Quando o valor literal precisa aparecer em DECLARAÇÕES de variáveis CSS (não só em usos), uma abordagem mais robusta é **separar em arquivos**: tokens.css com as declarações limpas, components.css com os usos. Aí cada arquivo tem responsabilidade clara e replace_all não pode causar conflito.

---

## Sessão 14 — 19/05/2026 (v0.5.2 — Accent color condicional ao Custom UI toggle)

### Objetivo
Tornar a violeta `#4a0ff9` condicional ao toggle `custom_interface_enabled` em vez de sempre aplicada. Quando OFF, plugin deve usar WP blue padrão (`#2271b1`).

### Descobertas
- **43 hardcodes da violeta** em `admin.css` (incluindo `#4a0ff9`, `#3d0dca` darker hover, `rgba(74, 15, 249, 0.2)` tint pra focus rings) — todos os pontos onde o accent aparecia: botões primários, indicador de tab ativa, toggle ON, checkbox ON, A-Z pill ativo, focus de inputs, borders de placeholders sortable, status "Salvo", custom-item left border, links da configuração, hover de range slider, indicador wpat-status do header, etc.
- **CSS variables são a forma idiomática de fazer accent condicional** — uma vez declarado em `.wpat-wrap`, herda pra tudo. Override de classe ancestral (`body.wpat-custom-ui-active`) ganha por specificity adequada e source order. Sem necessidade de duplicar CSS ou usar !important.
- **WP blue oficial é `#2271b1`** (light) / `#135e96` (darker) — esses são os valores do "Modern" admin color scheme do WordPress core. Servem bem de fallback neutro.

### Decisões Tomadas
- **3 variables em vez de 1**: declarado `--wpat-accent` (cor sólida), `--wpat-accent-hover` (darker pra hover), `--wpat-accent-tint` (rgba pra focus rings). Cada uso semântico recebe a variável certa. Alternativa rejeitada: usar `color-mix()` ou outras funções CSS pra derivar — não amplamente suportadas em 100% dos browsers que o WP admin suporta.
- **Scope no `.wpat-wrap` (não no `:root` ou `body`)**: as variables vivem dentro do escopo do plugin, não vazam pro WP. Override em `body.wpat-custom-ui-active .wpat-wrap` mantém o escopo. Cleanup natural.
- **Body class via `admin_body_class` filter**: padrão idiomático WordPress. Filter roda em todas as pages admin. Quando `custom_interface_enabled = true`, adiciona `wpat-custom-ui-active`. Quando OFF, retorna classes sem mudança. Lightweight.

### Padrões Identificados
- **CSS variables + body class é o pattern certo pra theme switching de plugin WP**: zero JS, zero recarrego, override condicional via cascade puro. O WP já tem padrões similares com `admin_body_class` filter.
- **Hardcode hex em arquivos CSS é antipattern quando o valor pode mudar**: cada um vira um ponto de manutenção. Mover pra variables logo no início da feature evita refactor depois.

### Problemas Conhecidos / Riscos
- O accent mostrado depende do estado salvo de `wpat_admin_panel.custom_interface_enabled`. Se o user mudar o toggle, o body class só atualiza no próximo page load (não em runtime). Aceitável — o user já espera reload nesse tipo de mudança.

### Dicas para Próximas Sessões
- **Pra adicionar nova cor variável condicional**: declarar default no `.wpat-wrap`, override em `body.wpat-custom-ui-active .wpat-wrap`. Use no CSS via `var(--wpat-XXX)`.
- **Pra debugar accent não trocando**: inspecionar `<body>` no devtools — confirmar se `wpat-custom-ui-active` está na class list. Se ausente, o filter `admin_body_class` não está rodando ou o toggle está OFF.

---

## Sessão 13 — 19/05/2026 (v0.5.1 — Fix: submenus do sidebar quebrados por overflow no admin-menu-groups.css)

### Objetivo
Bug reportado pelo user: "o smart rename está causando um bug que não deixa os submenus aparecerem quando :hover". Investigar e corrigir antes do versionamento.

### Descobertas
- **Root cause**: as regras de overflow no `#adminmenuwrap` no `admin-menu-groups.css` (`overflow-y: auto !important; overflow-x: hidden !important; max-height: calc(100vh - 32px) !important;`) criavam um **clipping context CSS** que cortava o `.wp-submenu` que aparece à direita dos items no hover. Mesmo com tentativas de `#adminmenu { overflow: visible !important }` e `#adminmenumain { overflow: visible !important }`, o parent (`#adminmenuwrap`) já clipava antes — não dá pra escapar de um clipping context filho a partir de overflow:visible.
- **Por que só com Smart Rename ON?** Porque o `admin-menu-groups.css` só carrega quando o Menu Editor tem `enabled = true` e `groups` configurados (via `WPAT_Core::enqueue_menu_groups_assets`). Smart Rename é o que liga `enabled` e popula `groups`. OFF → CSS não carrega → submenus funcionam normalmente. ON → CSS carrega → submenus quebram.
- **Intenção original do overflow rule**: tentativa de fazer o sidebar ter scroll independente do body (mais útil quando há muitos items). Mas o CSS clássico não permite "auto em y, visible em x" — browsers tratam ambos como `auto` quando um eixo é `auto`/`scroll`. Resultado: clipping em ambos os eixos.

### Decisões Tomadas
- **Remover as 4 regras de overflow** (incluindo `body.folded #adminmenuwrap`) em vez de tentar reposicionar submenus via JS. Voltar ao comportamento nativo do WP — sidebar rola junto com a página. Trade-off aceito: sites com muitos plugins onde o sidebar excede a viewport precisam rolar a página inteira pra acessar items embaixo. Esse é o comportamento padrão do WordPress, e sempre foi assim.

### Padrões Identificados
- **`overflow-y: auto` + `overflow-x: hidden` cria clipping em AMBOS os eixos** — não importa o que filhos definam. Lição: nunca aplicar overflow numa direção sem aceitar que a outra também vai clipar (a menos que esteja certo de que o conteúdo nunca sai pela outra direção).
- **Bugs causados por features condicionais (Smart Rename ON) são mais difíceis de notar em dev**: a feature precisa estar configurada pra trigger o bug. Em testes manuais com Smart Rename OFF, tudo funciona.
- **Aceitar trade-offs nativos do WP > inventar workarounds**: o sidebar rolar junto com a página é a forma como o WP foi desenhado. Toda tentativa de "melhorar" isso tem efeitos colaterais.

### Problemas Conhecidos / Riscos
- Em sites com sidebar muito grande (muitos plugins) e viewport pequena, o user precisa rolar a página pra acessar items embaixo. Comportamento idêntico ao WP nativo — mas vale lembrar.

### Dicas para Próximas Sessões
- Antes de aplicar overflow no sidebar do WP, lembrar do trade-off com submenus.
- Se quiser scroll independente do sidebar no futuro, a solução é JS-based: detectar quando submenu vai aparecer, mover ele pra fora do clipping context (ex.: anexar ao `<body>` temporariamente), reposicionar com `getBoundingClientRect()`. Complexo mas funcional.

---

## Sessão 12 — 19/05/2026 (v0.5.0 — Auto-hide Comments + remove separadores + Restringir Acesso ao Plugin)

### Objetivo
Três pedidos do user pós-rollback:
1. Quando `disable_comments_enabled` ativar, ocultar página Comentários do sidebar (mas ficar disponível pra deixar visível via Menu Editor).
2. Remover separadores que aparecem após cada grupo do Smart Rename no sidebar (linhas violetas no folded e os wp-menu-separator no expanded).
3. Nova opção em Utilities: ocultar acesso ao plugin para tipos de usuário (roles) + bônus de poder ser visível **apenas** para o usuário logado no momento da configuração.

### Decisões Tomadas
- **Auto-hide do Comments via hook `update_option_wpat_utilities` em vez de admin_menu**: o hook só dispara no save real da option (transição OFF → ON), não em todo request. Mais barato que checar em todo admin_menu. Trade-off: se o user já tinha `disable_comments_enabled = true` antes desta versão e nunca re-salvar, o Comments não aparece em `hidden_items`. Decisão: aceitar o trade-off — o user que quiser pode re-salvar o toggle pra disparar o hook.
- **`hidden_items` em vez de filter runtime**: já existe o mecanismo de hide do Menu Editor que respeita `hidden_items`. Reutilizar isso significa que o Menu Editor automaticamente mostra Comments na lista de itens ocultos e o user pode removê-lo via UI. Mecanismo simples, descobrível, reversível.
- **Separadores removidos do PHP, não via CSS `display:none`**: single source of truth — não tem mais separator algum entre grupos.
- **Restringir Acesso: hierarquia explícita** (mais restritivo primeiro):
  1. only_current_user ON → só passa quem tem user_id salvo
  2. lista de roles preenchida → bloqueia quem tem alguma dessas roles
  3. fallback → libera
  Fail-open quando user_id = 0 (configuração corrompida não tranca user fora).
- **Defense-in-depth no `render_admin_page`**: além de não registrar via `add_menu_page` quando o user não tem acesso, `render_admin_page` chama `wp_die(403)` se for invocado mesmo assim. Cobre o caso de alguém colar a URL direta `/wp-admin/admin.php?page=wp-admin-toolkit`.
- **Capture do user_id no save em vez de toggle**: `restrict_access_user_id = get_current_user_id()` é salvo sempre que `only_current_user` está marcado no save. Quando desligado, preserva o user_id antigo (não força clear) — assim re-ligar não exige re-save.
- **Aviso visível no UI sobre lock-out**: o template tem um `wpat-field-note.warning` explicando que se o user ativar "apenas usuário atual" e perder acesso (ex.: trocar conta), precisará reverter via banco/WP-CLI. Risk-aware UX.

### Padrões Identificados
- **`update_option_*` hook é ideal pra reagir a mudanças de option** — dispara só quando a option realmente muda, recebe old + new value como argumentos. Melhor que escutar `admin_init` ou checar em runtime.
- **`hidden_items[]` no Menu Editor é o ponto natural pra "default-hide" features**: qualquer feature que queira ocultar um item por default pode adicionar ao array. O Menu Editor já tem UI pra reverter — não precisa criar segunda camada de override.
- **Fail-open em config de restrição é mais seguro que fail-closed**: se `user_id = 0` (algo deu errado), liberar o acesso é melhor que prender o user fora. O custo do fail-open é baixo (uma checagem extra falhou) vs alto (user travado precisando ir no banco).
- **Defense-in-depth com 2 camadas (`add_menu_page` + `render_admin_page`)**: registrar a página condicionalmente esconde do menu, mas alguém pode salvar URL e tentar acesso direto. Adicionar `wp_die` no render fecha o vetor.

### Problemas Conhecidos / Riscos
- **Auto-hide só dispara em transição OFF → ON via update_option**: se o user já tinha `disable_comments_enabled = true` antes desta sessão, Comments não vai pro hidden_items automaticamente. Precisa re-salvar pra disparar. Documentar isso visivelmente em release notes ou colocar uma migration no register_activation_hook seria opção futura.
- **Sem migration pra restrict_access_user_id**: se o site já está em prod com `restrict_access_enabled = true` E `only_current_user = true` E user_id não foi capturado (porque é uma feature nova), o helper retorna true (fail-open) e o plugin aparece pra todo mundo. Não é regressão — é primeiro uso da feature.
- **Lock-out risk não tem auto-recovery**: se o user marca "apenas eu" e depois perde acesso à conta, precisa intervir manualmente. Já tem aviso warning no UI, mas pode ser perdido. Em uma iteração futura, considerar: (a) backup admin account override, (b) auto-unlock após N dias sem login do user_id, (c) link "esqueci como recuperar" que mostra instruções de banco.
- **`render_admin_page` retorna `wp_die(403)`**: WP-Plugin admin standards podem preferir `current_user_can()` retornando bool. Funciona, mas talvez verbose. Trade-off por mensagem clara.

### Dicas para Próximas Sessões
- **Pra testar auto-hide do Comments**: ir em Utilities, ativar "Desabilitar Comentários do WordPress", salvar. Recarregar página → Comments deve sumir do sidebar (e aparecer como oculto no Menu Editor). Pra testar override: ir no Menu Editor, mover Comments de "ocultos" pra "visíveis", salvar → Comments volta no sidebar.
- **Pra testar Restringir Acesso por role**: ativar a feature, marcar a role do user de teste (ex.: author), salvar. Logar como user com aquela role → o item "WP Admin Toolkit" não aparece no menu. Tentar URL direta `/wp-admin/admin.php?page=wp-admin-toolkit` → wp_die 403.
- **Pra testar Restringir Acesso "apenas usuário atual"**: ativar a feature, marcar "Mostrar apenas para o usuário logado neste momento", salvar. Logar como outro user (mesmo admin) → plugin não aparece. Voltar ao user original → plugin reaparece.
- **Pra reverter Lock-out**: editar `wp_options` no banco SQL, achar `wpat_utilities`, dentro do array unserialized colocar `restrict_access_enabled = false` (ou remover `restrict_access_user_id`). Via WP-CLI: `wp option patch update wpat_utilities restrict_access_enabled false`.

---

## Sessão 11 — 19/05/2026 (v0.5.0 — Rollback do Brutalist Dark, mantendo só accent violeta da paleta DS)

### Objetivo
Após implementar a expansão Brutalist Dark (sessões 8-10) e tentar refinar com fixes (token shadowing, sidebar width, reload after save), o dono concluiu: "ficou bem ruim, vamos simplificar." Diretrizes: (1) do design system manter SÓ a paleta de cores, (2) remover todo o restante da customização DS, (3) voltar à customização original do sidebar (legacy `inject_custom_interface_css`) — mantendo apenas a correção do menu colapsado e a troca de cores de acentuação (verde → violeta).

### Decisões Tomadas
- **Aceitar loss of work como rollback total** em vez de iterar mais nos fixes. As sessões 8-10 introduziram ~720 linhas de `wp-admin-theme.css`, dual-mode tokens, body class system com whitelist, etc. — tudo descartado. A complexidade não se justificava pra estética que o dono queria.
- **Resgate cirúrgico da paleta DS**: única coisa que sobreviveu do trabalho de sessões 8-10 foi a substituição do accent color verde (`#1abc9c`/`#16a085`) por violeta (`#4a0ff9`/`#3d0dca`). Aplicado em todos os pontos do admin.css + no separator do sidebar colapsado do admin-menu-groups.css. Tudo mais voltou ao estado v0.4.0.
- **Mantida a correção do menu colapsado** (`body.folded` em admin-menu-groups.css) que veio da v0.4.0 — não é nova, mas o user explicitamente mencionou pra preservar.
- **`inject_custom_interface_css` legado restaurado idêntico ao pré-v0.5.0** — incluindo as regras de layout (sidebar 220px, cor `#2d343c`, oculta welcome panel + dashboard site health, padding admin bar 10px, regras ACF específicas).
- **Custom UI On/Off** é o único naming que sobrou do trabalho descartado — o label do toggle ficou (era melhor que o "Custom Interface CSS" original).

### Padrões Identificados
- **Aceitar rollback é trabalho válido** quando a complexidade introduzida não justifica o ganho percebido. Tentar refinar (sessão 10) gastou tokens que poderiam ter sido evitados se o feedback "ficou ruim" viesse mais cedo. Próxima vez: mostrar preview/screenshot a cada fase grande, não só ao final.
- **Sair da identidade Branda branca foi prematuro**: o plugin tem uma identidade visual estabelecida (v0.1 → v0.4.0) que combina bem com o WP admin nativo. Mudar pra Brutalist Dark sem motivação UX clara introduziu fricção sem ganho.
- **Adoção parcial de design system é legítima** — pegar só o accent color de uma paleta DS é uma forma honesta de "manter a identidade visual cooperando com a do DS" sem comprar a estética inteira. Isso ficou registrado como a abordagem que sobreviveu.

### Problemas Conhecidos / Riscos
- **Memória de design system histórico**: o pessoal pode lembrar do "trabalho Brutalist Dark" e tentar reativar no futuro. Documentei o porquê do rollback aqui pra prevenir.
- **`_mockup-restyle-brutalist.html` na raiz do projeto**: arquivo standalone que mostra a tentativa de Brutalist Dark. Pode deletar ou deixar como referência histórica. Não está referenciado em nenhum lugar do código.
- **Documentação `_design-system/` continua existindo na raiz**: design system JC Apps completo, do qual só usamos a paleta. Não tocar — é referência externa do dono.
- **PHP linter não verificado**: WordPress não está local, então não consegui rodar `php -l` nos arquivos modificados. Sintaxe checada visualmente. Se algo quebrar, é candidato pra olhar primeiro.

### Dicas para Próximas Sessões
- **Antes de propor restyles globais grandes** (Brutalist, Material, qualquer paradigma), mostrar mockup visual ANTES de mudar arquivo nenhum. O dono tem opinião forte e preferências bem estabelecidas — vale a confirmação prévia.
- **Quando o accent color do plugin muda**, varrer TODOS os arquivos de CSS pra encontrar instances hardcoded. Verde → violeta neste caso significou substituir #1abc9c, #16a085, e variantes rgba em ~30 lugares (admin.css + admin-menu-groups.css).
- **`inject_custom_interface_css` é o método "Custom UI"**: legado mas funcional. Se for refatorar no futuro, considerar substituir por um arquivo CSS dedicado (`custom-interface.css`) enfileirado condicionalmente pelo toggle. Mas sem precisar bumpar identidade visual.

---

## Sessão 10 — 19/05/2026 (Tentativa de fix do Brutalist Dark — revertida na sessão 11)

> Implementação descartada por completo na sessão 11. Mantido aqui apenas pelos aprendizados generalizáveis que sobrevivem ao rollback.

### Descobertas
- **Bug crítico de shadowing de tokens em `.wpat-app`**: declarar tokens em `body.wp-admin, .wpat-app` significa que `.wpat-app` declara os tokens **no próprio elemento**. Isso faz com que, mesmo quando `body.wpat-themed` define tokens dark via herança, `.wpat-app` use SEU PRÓPRIO valor declarado (que é o light/WP-friendly). Resultado: settings page sempre ficava light independente do toggle. CSS Custom Properties não são "smart" — declaração own-element ganha de inheritance. Solução: mover defaults pra `:root` (apenas html, herdado por todos sem shadowing).
- **Body class é server-side — toggle precisa de reload pra aplicar**: o filter `admin_body_class` corre no PHP no momento do request. Toggling o checkbox via JS só altera DOM e dispara AJAX save — não rerenderiza o body class. Sem reload, a UI continua no estado anterior até o próximo page load.

### Padrões Identificados
- **Nunca declarar tokens custom no mesmo elemento + ancestral overrideador.** Se você tem `body.theme-dark { --foo: dark }` planejando override, NÃO declare `--foo` em `body, .descendant` — porque `.descendant` (sendo o elemento próprio) declarações ganham de inherit. O padrão correto: declarar default em `:root` (raiz), override condicional em `body.tema-X`.
- **Reload é uma resposta legítima a toggles que dependem de body class server-side.** Não tente espelhar a lógica server-side no JS — é frágil e duplica regras de detecção (whitelist core, etc.).
- **`:not(.folded)` é o gatekeeper correto pra customizações de sidebar layout** — preserva o comportamento de colapso do WP que muitos users dependem.

---

## Sessão 9 — 19/05/2026 (Vinculação do Custom Interface toggle ao design system global — revertida na sessão 11)

> Implementação descartada na sessão 11. Mantido aqui pelos aprendizados que sobrevivem.

### Descobertas
- **O `inject_custom_interface_css` legado já fazia algo SEMI-relacionado**: injetava CSS hardcoded em `admin_head` com regras Branda-style (sidebar 220px, cor `#2d343c`, ocultava welcome panel + site health widget, regras ACF específicas).
- **Detecção de "page core do WP" vs "page de plugin terceiro" é via `$pagenow` + `$_GET['page']`**: pages do core sempre rodam em arquivos PHP nativos (`index.php`, `edit.php`, `themes.php`, etc.) que vão pra `$pagenow`; pages de plugins quase sempre são `admin.php?page=X` onde X é o slug da page. Estratégia: whitelist explícita de `$pagenow` core + nossa slug (`wp-admin-toolkit*`). Qualquer outro `admin.php?page=*` = plugin terceiro = não aplica tema.
- **Tokens DEVEM ficar disponíveis em `body.wp-admin` (não só `.wpat-app`)** quando o tema precisa cobrir o WP chrome inteiro. Senão `wp-admin-theme.css` não consegue usar `var(--wpat-*)`.
- **WP usa CSS color scheme vars próprias** (`--wp-admin-theme-color`, `--wp-admin-theme-color-darker-10/20`) que afetam botões focus, links e outros elementos nativos. Sobrescrever essas vars dentro de `body.wpat-themed` é uma jogada limpa — afeta componentes do core que herdam, sem precisar de override individual.
- **Dual-mode tokens é mais simples que parece**: declarar default em `body.wp-admin, .wpat-app` (sempre presente) e override em `body.wpat-themed` (condicional). Specificity = (0,0,1,1) em ambos, source order define o vencedor (themed declarado depois ganha). Qualquer CSS pode usar `var(--wpat-*)` sem se preocupar com qual tema está ativo.
- **`enqueue_global_assets()` com priority 1 é importante**: o hook `admin_enqueue_scripts` roda múltiplas vezes (em prioridades diferentes) e nossos assets globais precisam estar disponíveis ANTES dos hooks específicos (que rodam priority padrão = 10). Sem isso, `wp-admin-theme.css` poderia carregar depois de outros CSS e perder a guerra de specificity.

### Padrões Identificados
- **Dual-mode tokens** é o padrão certo pra plugins que querem oferecer tema opcional. Declare base, override condicional. Não precisa de !important nem JS — CSS source order resolve.
- **Filter `admin_body_class`** é a forma idiomática de aplicar/desaplicar features visuais globais condicionalmente. Performático (avaliado uma vez por request), declarativo, fácil de inspecionar via devtools.
- **Whitelist > blacklist** em qualquer sistema que precisa diferenciar "nosso" vs "terceiros" no admin. Listas curtas mantíveis vencem listas infinitas dinâmicas.
- **Override de CSS vars do core WP** (`--wp-admin-theme-color` etc.) é uma forma elegante de afetar componentes nativos sem reescrever cada selector individual.

---

## Sessão 8 — 19/05/2026 (Restyle Brutalist Dark da settings page — revertido na sessão 11)

> Implementação descartada na sessão 11. Aprendizados generalizáveis abaixo.

### Descobertas
- **Restrição técnica importante — ícones de menu items NÃO podem virar Tabler**: o WordPress renderiza nativamente `$menu[X][6]` como dashicon no sidebar real. Se mudássemos a iconografia do icon picker pra Tabler, o user picaria `ti-shopping-cart`, ele entraria em `$menu[X][6]`, e o WP renderizaria broken (não conhece classes ti-*). Solução: split de iconografia — **dashicons preservados** no icon picker e nos `menu-item-icon` / `group-icon`; **Tabler (ou qualquer biblioteca alternativa)** em tudo que é UI chrome (drag handles, edit/hide/sort/remove buttons, navegação, toolbar, status).
- **Inline styles legados em utilities.php eram um sumidouro de cores hardcoded** — `color:#888`, `border:1px solid #ddd`, etc. Esses estilos sobreviviam a qualquer reskin porque tinham especificidade máxima. Solução combinada: (a) helper classes substituem os inline styles mais visíveis, (b) CSS de compatibilidade no fim do admin.css força via `!important` para inputs com `style*="border-radius"` ou `style*="border:1px solid #ddd"`.
- **CDN do Tabler precisa carregar em TODAS as páginas admin**, não só na settings page — porque `admin-menu-groups.js` injeta o chevron (Tabler) no sidebar real do WP, que existe em todo admin. Custo: ~50KB de CSS gzipado (~10KB) por page load.
- **Tokens DEVEM ser escopados em `.wpat-app`, nunca em `:root`**: o WP admin tem suas próprias variáveis e schemes (Admin Color Schemes em Perfil de Usuário). Tokens globais vazariam pro chrome do WP e quebrariam outros plugins/temas. Solução: todo CSS do plugin vive sob `.wpat-app .alguma-coisa` ou herda do escopo.
- **`body.toplevel_page_wp-admin-toolkit { background: #000 }` no `#wpcontent` é essencial** — sem isso, o `wp-content` (área que envolve o `.wpat-wrap`) fica branco e cria uma borda branca contornando a "ilha escura" do plugin. Aplicação seletiva pelo body class garante que outras pages do admin não afetadas.

### Padrões Identificados
- **Token escope em `.wpat-app`** é o padrão correto pra plugins WordPress — nunca em `:root`. Pode ser herdado por qualquer page do plugin futura.
- **Iconografia híbrida** é uma necessidade pragmática quando o plugin renderiza dentro do chrome do WordPress: o WP é prescritivo sobre dashicons em alguns pontos (menu items, plugin icons), então é tentador trocar tudo por uma biblioteca uniforme. Resista. Mantenha dashicons APENAS onde o WP renderiza nativamente; o resto pode ser Tabler/Material/qualquer outra.
- **Class-based helpers > inline styles** em templates de plugin WordPress — porque o user pode ativar Admin Color Schemes que injetam CSS variables. Inline styles ignoram esses schemes; classes podem usar tokens que se adaptam.
- **CDN webfont em todo admin é OK** se o plugin já injeta JS/CSS globalmente. ~10KB gzip por page load é trade-off aceitável pra consistência visual entre nossa settings page e nossos elementos no chrome do WP.

---

## Sessão 7 — 19/05/2026 (Utilities: desabilitar comentários + search visibility + custom login URL)

### Objetivo
Adicionar 3 funcionalidades na aba Utilities: (1) desabilitar comentários do WP (força fechado + close old posts + 1 dia); (2) atalho ON/OFF de "visibilidade em motores de busca" (sincroniza com `blog_public`); (3) URL de login customizada (default `painel`, /wp-login.php direto → 404, validação de slugs reservados).

### Decisões Tomadas
- **Disable Comments via `pre_option_*` em vez de `update_option`**: os 3 filtros (`pre_option_default_comment_status`, `pre_option_close_comments_for_old_posts`, `pre_option_close_comments_days_old`) interceptam a leitura e retornam o valor forçado, deixando a option original intocada no banco. Desligar o toggle restaura comportamento imediatamente sem precisar de "undo" — diferente de uma migração que regravaria as options nativas.
- **Search Engine Visibility lê/escreve `blog_public` direto**: não armazenar duplicado em `wpat_utilities` evita a classe de bug "estado da UI dessincronizado da option do WP" caso o user mexa no toggle nativo em Configurações → Leitura. O template lê `get_option('blog_public', 1)` no render e o sanitize de `case 'utilities'` faz `update_option('blog_public', ...)` quando o payload contém `search_engine_visible`. Trade-off: o campo NÃO aparece no array `wpat_utilities` salvo no banco — é UI-only no payload AJAX.
- **Custom Login URL: interceptor no constructor + filter único de URL + gate no `login_init`**: três camadas que cobrem todos os caminhos. (a) Constructor (`plugins_loaded` p10) faz `parse_url(REQUEST_URI)`, normaliza removendo `home_path`, compara com slug → match faz `require_once ABSPATH . 'wp-login.php'` + `exit` setando `$pagenow` antes. (b) Um único callback `replace_login_in_url` aplicado em 7 filtros (`site_url`, `network_site_url`, `wp_redirect`, `login_url`, `logout_url`, `lostpassword_url`, `register_url`) reescreve qualquer URL gerada pelo WP que contenha `wp-login.php` — cobre auth_redirect, emails de senha esquecida, etc. (c) Hook `login_init` priority 0 fecha o caso edge de `/wp-login.php` direto: se a flag `is_custom_login_request` não foi setada (interceptor não viu o slug → o request original era pra wp-login.php), envia 404.
- **Slugs reservados rejeitados no sanitize**: `login`, `wp-login`, `admin`, `wp-admin`, `dashboard`, `wp-content`, `wp-includes`, `wp-json`, `feed`, `wp`, `wordpress` — qualquer um deles ou string vazia volta pra `painel` no `sanitize_login_slug`.
- **404 com fallback duplo**: `send_404_and_exit()` tenta `get_404_template()` do tema (preserva visual do site); se o template não existir/não for arquivo, cai pra `wp_die` com status 404. Setamos também `$wp_query->set_404()` antes de `status_header(404)` pra cookies/headers ficarem coerentes.

### Descobertas
- **Auto-save vs Manual save em Utilities**: o padrão da página separa: toggles principais (`.wpat-main-toggle[data-has-suboptions="true"]`) auto-salvam no `change`, mas qualquer suboption sob `.wpat-suboptions` exige clique no botão "Salvar" da própria seção. Para o Custom Login URL precisei reutilizar o mesmo mecanismo de `manualSave` que estava hardcoded pra 2 seções (`webp` ou `nags`). Refatorado para detectar a section via `hasClass('wpat-<key>-options')` com um fallback default — escala pra qualquer nova seção sem mais `if/else`.
- **`collectFormData` ignorava `input[type="text"]`**: até então só havia checkbox/range/number/hidden. O slug do custom login é text, então adicionei o `each` de text inputs — sem isso o valor nunca chegava ao AJAX.
- **`require_once ABSPATH . 'wp-login.php'` num site WP já carregado funciona**: `wp-login.php` faz `require( __DIR__ . '/wp-load.php' )` na primeira linha, mas o `require_once` interno previne re-execução. O WP segue normalmente com `$pagenow = 'wp-login.php'` (que setamos antes), `$_GET['action']` intacto, etc. O `exit` logo depois evita que qualquer template/index.php continue.

### Padrões Identificados
- **Atalhos de options WP em features do plugin**: quando uma feature é só um atalho de UI pra uma option nativa do WP (`blog_public`, `default_comment_status`, etc.), prefira NÃO armazenar o estado duplicado em `wpat_*`. Lê direto no render, escreve direto no save. Evita classe inteira de bugs de dessincronia.
- **Filtros `pre_option_*` para "forçar valor sem regravar"**: ideal pra features que devem ser reversíveis sem mexer no banco do cliente. Diferente de `update_option` que persiste, `pre_option_*` interceptam só a leitura.
- **3 camadas pra interceptar URLs do core**: (a) interceptor no constructor pra capturar request do slug e servir login, (b) filters de URL gerada pra reescrever todos os links que iriam pra wp-login.php, (c) hook no login_init pra fechar o caso de `/wp-login.php` direto. Cada camada cobre um caminho diferente; sem qualquer uma delas, há vazamento.

### Problemas Conhecidos / Riscos
- **Validação manual pendente**: precisa testar no site cliente: (a) ativar Custom Login URL com slug `painel` → acessar /wp-login.php → conferir 404; acessar /painel → conferir tela de login funcional; (b) logout, lostpassword, reset password via email — todos devem usar /painel; (c) WooCommerce/Elementor/outros plugins que linkam pra wp-login.php — devem ser reescritos pelo filtro `site_url`; (d) cookies de login devem funcionar normalmente.
- **Multisite não testado**: o `network_site_url` filter está aplicado, mas o flow do interceptor não foi pensado pra multisite com paths por subsite. Provavelmente quebra em multisite — feature documentada como single-site.
- **`block_direct_login_access` depende de `login_init` disparar**: se algum plugin de segurança ou customização interrompe wp-login.php antes do `do_action('login_init')`, o 404 não roda. Mitigação: priority 0 (cedo na fila). Trade-off aceitável.
- **`require_once ABSPATH . 'wp-login.php'` é um path absoluto**: assume estrutura padrão do WP. Em algumas instalações não-standard (Bedrock, Composer-based) o `wp-login.php` pode estar em outro local. Não cobrimos.

### Dicas para Próximas Sessões
- Pra validar Custom Login URL manualmente: abrir aba anônima, acessar /wp-login.php → esperar 404; acessar /painel → tela de login; logar → admin normal; fazer logout → volta pra /painel (não /wp-login.php); pedir senha esquecida → email chega com link `/painel?action=rp&...`.
- Se for adicionar uma 4ª seção em Utilities com botão Salvar manual, o JS já está pronto pra detectar via classe `.wpat-<key>-options` no `manualSave`. Só adicionar `this.initialValues.<key> = this.getSectionValues('.wpat-<key>-options')` em `captureInitialValues` e o respectivo `else if` no handler de change.
- Se o user perguntar como reverter a feature de comments sem perder dados: explicar que as options nativas do WP NÃO foram alteradas — só os filtros estão ativos. Basta desligar o toggle e tudo volta ao que era.
- Não fazer nada que dependa de `is_admin()` antes de `plugins_loaded` p10 (que é quando WPAT_Utilities é instanciado); a função existe mas o flag de admin nem sempre está confiável até `wp_loaded`.

---

## Sessão 6 — 19/05/2026 (Menu Editor v0.4.0: vários fixes e features consolidados)

### Padrões consolidados
- **Sentinel pattern para "hide condicional"**: ausência da chave (`hidden_items[slug]` ou `groups[].hidden_roles`) = item/grupo visível; chave presente com array vazio = ocultar pra todos; chave com array de roles = ocultar pra users com uma dessas roles. Espelhado entre items e groups via `should_hide_group($group)`.
- **Modal compartilhado com dispatch por hidden input**: o modal `modal-hide-roles` agora tem dois inputs (`hide-roles-item-slug` e `hide-roles-group-id`) que são mutuamente exclusivos — o `confirm-hide-roles` dispatcha pra `saveHideRoles()` ou `saveHideGroupRoles()` baseado em qual está preenchido. Permite reusar UI sem duplicar markup.
- **Auto-save + page reload como par**: reload reflete sidebar real (renderizado server-side); 600ms de buffer entre success e reload permite ver "Salvo" antes do refresh; reload é skipped se outra alteração foi enfileirada (`self.autoSaveTimer != null`).
- **Detecção de DOM-hidden via getComputedStyle()**: server-side não dá pra saber se inline CSS está escondendo um item — só o cliente sabe, após render. Padrão pra resolver: JS lê o DOM no momento do render do editor e filtra slugs identificados pelas 4 heurísticas (page param, file base, `toplevel_page_X`, `menu-posts-X`).

### Problemas Conhecidos / Riscos
- **Botão "Separador" do editor virou código morto**: o template removeu o botão `#add-separator` mas o handler `MenuEditor.addSeparator()` em admin.js ainda existe. Harmless mas é dead code — limpar em release futura.
- **Re-ativar Smart Renaming regenera estrutura**: `applySmartRename` chama `ajax_apply_smart_rename` que reconstrói os groups via `intelligent_structure`. Se o user havia customizado grupos antes, perde no toggle off→on. Trade-off aceitável; pode evoluir pra "preservar quando já há dados" em release futura.

### Dicas para Próximas Sessões
- Pra adotar o design system Brutalist Dark, sessão dedicada: já tentado em sessões 8-10 e revertido na sessão 11. Adiar até decisão de UX intencional.
- Quando aparecer o próximo bug "x não aparece no menu", primeiro checar: (a) capability do user (Bug #2 da sessão 4); (b) plugin terceiro escondendo via CSS (Bug rodada 2 da sessão 4); (c) `findMenuItemBySlug` falhando pra slug não-builtin (Bug rodada 2 da sessão 5).

---

## Sessão 5 — 18/05/2026 (Menu Editor: rename Smart Renaming, editor sempre ativo, A-Z por grupo, auto-save, fix collapsed)

### Objetivo
Quatro mudanças no Menu Editor: (1) renomear "Intelligent Renaming" → "Smart Renaming" e desacoplar o editor do toggle (hoje só era editável com Smart on); (2) auto-save com debounce de 2s em vez de botão "Salvar"; (3) toggle de ordenação alfabética por grupo; (4) corrigir CSS dos group headers no estado colapsado do sidebar (estavam virando retângulos vazios 36×41).

### Descobertas
- **Schema flat vs grouped já era separado, mas faltava `menu_order` no flat**: a option `wpat_menu_editor` armazenava hidden/renamed/icon_changes mas não tinha campo de ordem. Como `apply_customizations` só reordenava via grupos (Smart mode), o modo flat literalmente não conseguia persistir ordem alguma — daí o bug "só consigo editar a ordem se Smart estiver ligado". Solução: adicionar `menu_order` em `wpat_menu_editor`, novo `apply_flat_order()` que aceita lista de slugs e reordena `$menu` direto.
- **`sort_alpha` aplica em runtime no PHP, não no save**: ordenação A-Z precisa rodar a cada `admin_menu` porque o título mostrado depende de `renamed_items` (também aplicado em runtime). Salvar uma "ordem fixa A-Z" daria stale assim que o usuário renomeasse. Solução: `apply_group_structure` usa `usort` com `clean_title` toda vez que monta o menu.
- **Header colapsado virava bloco vazio porque a label era escondida com `display:none` sem nada no lugar**: `admin-menu-groups.js` só injetava `<span class="group-label">`. Quando WP folda o menu pra 36px, o CSS escondia o label e sobrava um retângulo dark sem conteúdo. Solução: injetar também `<span class="group-icon-wrap">` com a dashicon do grupo, e mostrar via CSS só quando `body.folded`.
- **`disableMenuEditor` antigo era destrutivo**: chamava `wpat_reset_menu` que `delete_option` em AMBAS as options (smart e flat) + transient. Desligar Smart Renaming apagava tudo. Substituído por `disableSmartRename` que só dá toggle (via `wpat_toggle_smart_rename` com `enabled=false`), preservando o que o user fez em ambos os modos.

### Decisões Tomadas
- **Auto-save: sem reload após save**: original fazia `location.reload()` 1s depois de salvar. Com auto-save isso quebraria a UX (toda mudança de cada 2s recarregava). Removi o reload — o status indicator "Salvo" basta. O sidebar real só atualiza num refresh manual, mas isso é aceitável porque o user está no editor focado no editor.
- **Status indicator com 4 estados**: `idle`/`pending` (cinza)/`saving` (com spinner)/`saved` (verde, dashicon ✓)/`error` (vermelho). Acessível via `aria-live="polite"`.
- **Renomeação total do código, não só user-facing**: AJAX action `wpat_apply_intelligent_renaming` → `wpat_apply_smart_rename`, método PHP `ajax_apply_intelligent_renaming` → `ajax_apply_smart_rename`, prop `$intelligent_structure` → `$smart_rename_structure`, ID HTML `intelligent_renaming_enabled` → `smart_rename_enabled`, JS `applyIntelligentRenaming` → `applySmartRename`. Menos confusão pra próximo dev.
- **A-Z toggle por grupo (não global)**: cada `.menu-group-header` ganha `<button class="btn-sort-alpha">`. Estado `is-active` indica on/off. Persistido em `group.sort_alpha` (bool). Em JS o sort é reversível (guarda ordem original em `data('original-order')` na primeira chamada). No PHP é runtime via `usort + clean_title`.
- **CSS do collapsed: dividers em vez de ícones**. Primeira tentativa foi mostrar o dashicon do grupo centralizado no header de 36px — mas isso CRIA RUÍDO porque o ícone do header (ex: pin de BLOG = `dashicons-admin-post`) compete com o ícone do primeiro item do grupo (Posts, mesmo pin). Em 36px de largura não cabe mais um símbolo. Decisão final: no folded, esconder o header LI por completo (`display: none !important`) e re-estilizar o próprio `wp-menu-separator` (que `apply_group_structure` já injeta após cada grupo) como linha verde de 1px com 8px de margem vertical = 17px de respiro entre seções, sem ícones competindo.

### Padrões Identificados
- **Auto-save = remover reload**: salvamento via debounce é incompatível com `location.reload` no success — quebra continuidade de edição. Para refletir mudanças no sidebar real (grupos visuais), confiar em refresh manual quando o user sair da page de settings, ou usar `wp_localize_script` pra atualizar `wpatMenuGroups.groups` in-place num futuro.
- **`menu_order` em flat mode é o que falta pra reordenar**: o módulo já tinha hide/rename/icon como features universais; só não tinha "reorder em flat". Padrão pra extender features no plugin: campo no option + helper em PHP + JS coleta + persistência + sanitize.
- **Toggle data-attr é a forma honesta de armazenar estado UI temporário antes do save**: `$group.attr('data-sort-alpha', '1')` é lido tanto pra controlar CSS (sem JS extra) quanto pra `collectData` pegar o estado real.

### Problemas Conhecidos / Riscos
- **Auto-save dispara muitos saves se o user fizer várias mudanças rápidas**: debounce de 2s mitiga, mas se cada drag enfileira um setTimeout, o usuário pode acabar fazendo 4-5 saves seguidos. Trade-off aceitável vs UX de "salvar manual sempre".
- **Re-ativar Smart Renaming sobrescreve customizações no `wpat_menu_editor_smart`**: `applySmartRename` sempre regenera a estrutura via `ajax_apply_smart_rename`. Se o user havia personalizado grupos antes, perde. Melhoria futura: toggle só usa `wpat_toggle_smart_rename` (que preserva) e só reaplica se houver botão explícito "Regenerar grupos".
- **Botão "Separador" foi removido do template mas o handler `addSeparator()` no JS ficou**: harmless (nunca dispara), mas é código morto. Remover em uma sessão futura.

### Dicas para Próximas Sessões
- Pra validar manualmente os 4 fixes: (a) carregar editor com Smart OFF e arrastar item → mudança deve persistir no `wpat_menu_editor.menu_order` após 2s, sidebar real refletir no próximo reload; (b) Smart ON, clicar A-Z num grupo → ícone fica verde, items reordenam no DOM, salvar em 2s, sidebar real refletir; (c) qualquer mudança → status "Salvando" → "Salvo" sem reload; (d) colapsar sidebar → ver ícones dos grupos centralizados, hover state suave.
- Caso `wpat_menu_editor_smart` esteja vazio quando o user ativar Smart Renaming pela primeira vez, `ajax_apply_smart_rename` popula via `intelligent_structure` predefinida + `include_all_plugins`. Comportamento esperado.

---

## Sessão 4 — 18/05/2026 (Fix: editor vs sidebar fora de sincronia — separators phantom, capability ignorada, match fuzzy, CSS-hidden items)

✅ Validada em produção — integrada em v0.4.0.

### Objetivo
Investigar por que itens apareciam no editor de Menu mas não no sidebar real ("Links", "Modelos"), e por que separators não desapareciam quando deletados.

### Descobertas
- **Bug fundamental do `capture_menu`**: a checagem de separator usava `empty($item[0]) && empty($item[2])`, mas os separators nativos do WP (`separator1`, `separator2`, `separator-last`) têm `$item[0]=''` mas `$item[2]='separator1'` (slug preenchido). Resultado: WP separators eram capturados como `type:'menu'` com title vazio, entravam em `groups[].items[]` via `include_all_plugins`, renderizavam como itens fantasma. Detecção correta é pela classe CSS `wp-menu-separator` em `$item[4]`.
- **Plugins escondem seus próprios itens via CSS inline (caso Elementor)**: Elementor registra `edit.php?post_type=elementor_library` ("Modelos") e `admin.php?page=elementor` (2º "Elementor") em `$menu` normalmente, mas injeta `<style>` no `admin_print_styles` com `#menu-posts-elementor_library{display:none!important}` e `#toplevel_page_elementor{display:none!important}`. `capture_menu` não vê isso (CSS é renderizado depois) e o filtro `current_user_can` também passa. Resultado: itens vivem no `$menu` (e no editor) mas o usuário nunca os vê no sidebar real. Não dá pra detectar server-side de forma confiável — a solução é JS-side, lendo `getComputedStyle()` dos `<li>` em `#adminmenu`.
- **`capture_menu` ignorava o filtro de capability do WP**: o capture roda no hook `admin_menu` (priority 9999), mas o filtro `current_user_can($item[1])` que WP aplica em `wp-admin/includes/menu.php` roda DEPOIS de todos os hooks `admin_menu`. Resultado: o transient capturava itens que o usuário não consegue acessar (no caso, `edit-tags.php?taxonomy=link_category` com cap `manage_links` que o admin não tinha — confirmado por HTTP 403 ao acessar a URL). Editor mostra, sidebar real filtra.
- **Match fuzzy do intelligent_renaming gerava falsos positivos**: o duplo `strpos` (`$avail ⊃ $slug` OU `$slug ⊃ $avail`) casava `edit.php` com `edit.php?post_type=wp_template`, renomeando Posts como "Templates" e duplicando `edit.php` em BLOG e SITE.
- **Bug sintoma "divider não apaga"**: ao deletar um phantom separator do grupo, o save removia o slug de `groups[].items[]`, mas no reload o `renderEditor` ([admin.js:701](files/assets/js/admin.js#L701)) achava o item em `menuData` com `type='menu'` (porque o capture errou), não tinha mais o slug em `usedSlugs`, e plopava o phantom no "Itens Não Agrupados". Divider parecia voltar.

### Decisões Tomadas
- **PHP cobre tudo exceto CSS-hidden** — `class-menu-editor.php` resolve phantom seps, cap filter, match fuzzy, dedup. AJAX `get_menu_structure` higieniza groups antes de enviar, então o editor vê dado limpo mesmo com options sujas no banco.
- **JS filtra CSS-hidden** — adicionado `getDomHiddenSlugs()` em admin.js que lê `#adminmenu > li.menu-top`, detecta `display:none`/`visibility:hidden` via `$.css()`, e extrai o slug por 4 caminhos (page param, file+query, `toplevel_page_X` id, `menu-posts-X` id). `renderEditor` pula esses slugs em grupos e em ungrouped. Funciona pra qualquer plugin que use esse padrão de "registrar e esconder via CSS".
- **Auto-cura via save** — `sanitize_groups` filtra slugs phantom e dedup entre grupos. Próximo save da UI persiste o dado limpo sem migration explícita. Itens CSS-hidden também somem do option no próximo save porque `collectData` itera o DOM já filtrado.
- **Manter o botão "Separador" decorativo** — fora do escopo desta sessão consertar a persistência do botão. Auto-separators entre grupos (gerados por `apply_group_structure`) já cobrem o caso real.
- **Match fuzzy: cortar o `strpos` inteiro** — manter só match exato + match por `?page=` (com `path=` opcional para wc-admin). Mais conservador, sem falso positivo. Trade-off: slugs que mudaram (ex: `edit.php?post_type=wp_template` que vira `edit.php?post_type=foo` por algum motivo) não pegam mais — mas isso era buggy mesmo.

### Padrões Identificados
- **Capture-time != render-time**: WP aplica `current_user_can()` em momentos diferentes do pipeline. Qualquer captura do `$menu` precisa replicar esse filtro ou ficará dessincronizada com o que o usuário realmente vê.
- **Separator nativo do WP tem slug não-vazio**: a forma canônica de detectá-lo é via classe `wp-menu-separator` em `$item[4]`, não pela ausência de title/slug.
- **Auto-cura > migration**: filtrar no read-side + filtrar no write-side é mais robusto que escrever migration version-gated. Dado bom mesmo com option sujo, e próximo save persiste limpo.
- **CSS-hidden é JS territory**: plugins terceiros podem registrar em `$menu` e injetar inline CSS pra esconder. Server-side não tem como saber. Detecção honesta é via `getComputedStyle()`/`$.css()` no DOM já renderizado. O editor do WPAT está numa página admin → o sidebar já está renderizado → JS lê e filtra.
- **4 caminhos pra extrair slug do DOM**: `?page=X` no href, file+query no href (builtins), `id="toplevel_page_X"`, `id="menu-posts-X"` → `edit.php?post_type=X`. Cobrir os 4 e usar `indexOf` no consumidor (dedup natural).

### Problemas Conhecidos / Riscos
- **Botão "Separador" continua decorativo**: ele cria DOM mas `collectData` descarta no save (slug `separator_xxx` cai na branch custom, mas `self.customItems` não tem o item). UX confusa que ficou fora do escopo.
- **`addSeparator()` na JS pushaa nada em `self.customItems`** ([admin.js:1007](files/assets/js/admin.js#L1007)) — quando alguém pedir pra consertar isso, lembrar de adicionar suporte a `type='separator'` em `add_custom_items()` PHP também (hoje pula).

### Dicas para Próximas Sessões
- Para validar o fix: visitar `/wp-admin/admin.php?page=wp-admin-toolkit&tab=menu-editor`, abrir console, rodar `fetch(wpatAdmin.ajaxUrl, {method:'POST',body:'action=wpat_get_menu_structure&nonce='+wpatAdmin.nonce})` e conferir que `groups[].items[]` não contém slugs no padrão `separatorN/separator-last`, e que itens com cap o usuário não tem somem do `menu[]`.
- Se aparecer outro item fantasma no futuro, primeiro suspeitar de: (a) item registrado em `$menu` mas com cap que o usuário não tem; (b) plugin que registra slug fora-do-padrão. O `current_user_can()` no capture já resolve (a); para (b) pode precisar de allowlist.

---

## Sessão 3 — 18/05/2026 (Fix: grupos do Smart Rename não apareciam na sidebar)

### Objetivo
Investigar por que, após ativar o toggle "Intelligent Renaming" no painel, os grupos colapsáveis (LOJA, BLOG, SITE, PLUGINS, CONFIGURAÇÕES) não apareciam na sidebar admin do WordPress.

### Descobertas
- **Root cause:** `WPAT_Core::enqueue_menu_groups_assets()` em `class-core.php` lia **apenas** `wpat_menu_editor`, ignorando o split de options entre modo padrão e Smart Rename. Quando Smart Rename estava ativo, todos os dados (`enabled`, `groups`, etc.) viviam em `wpat_menu_editor_smart` — então o early `return` por `empty($menu_options['groups'])` sempre disparava e os assets nunca eram enfileirados.
- O resto do código já fazia a leitura condicional certa: o constructor de `WPAT_Menu_Editor`, o `ajax_get_menu_structure`, o `ajax_save_menu` e o `templates/partials/menu-editor.php` todos checam `wpat_smart_rename_enabled` antes de escolher a option. Só o Core ficou de fora dessa convenção.
- O `register_activation_hook` em `wp-admin-toolkit.php` cria `wpat_menu_editor` com um schema antigo (`menu_structure`, `hidden_items`) que não bate com o contrato esperado (`enabled`, `groups`, `renamed_items`, etc.). Não causou o sintoma reportado mas é inconsistência a corrigir.

### Decisões Tomadas
- Fix mínimo: replicar inline em `enqueue_menu_groups_assets()` a mesma lógica `$is_smart ? 'wpat_menu_editor_smart' : 'wpat_menu_editor'` que o resto do código usa. Não criei helper compartilhado — o padrão se repete em ~4 lugares mas extrair agora seria abstração prematura.
- Mantida a UX opt-in: usuário ainda precisa acessar o painel e ligar o toggle. Auto-ativação no `register_activation_hook` foi descartada nessa sessão (pode entrar em sessão futura).

### Padrões Identificados
- **Convenção de leitura do Menu Editor:** em qualquer ponto do código que precise ler as options do Menu Editor, primeiro checar `get_option('wpat_smart_rename_enabled', false)` e só então escolher entre `wpat_menu_editor_smart` (Smart Rename ON) e `wpat_menu_editor` (modo padrão). Quebrar essa convenção em um único lugar é suficiente para o feature falhar silenciosamente.

### Problemas Conhecidos / Riscos
- O default de `wpat_menu_editor` em `register_activation_hook` (`menu_structure`, `hidden_items`) está com schema antigo — não quebra nada agora porque o código usa coalescência (`?? []`), mas vale alinhar com o contrato real numa próxima sessão.
- O padrão "split de option por modo" se repete em ~4 lugares e tende a se espalhar. Se aparecer um 5º ponto, considerar extrair helper `get_menu_editor_options()` numa próxima refatoração.

### Dicas para Próximas Sessões
- Antes de tocar em qualquer leitura/escrita de option do Menu Editor, busque `wpat_smart_rename_enabled` no projeto e replique o pattern exato — não invente variação.
- Para validar manualmente o fix: ativar plugin em instalação limpa → ir em Menu Editor → ligar toggle "Intelligent Renaming" → aguardar reload automático → conferir se headers `<li class="menu-group-header">` foram injetados em `#adminmenu`.

---

## Sessão 2 — 18/05/2026 (Revisão completa do plugin: rename, boas práticas, segurança)

### Objetivo
Revisão de todos os arquivos em `files/` com foco em: renomeação para o nome oficial do projeto, boas práticas, simplificação de código e revisão de segurança.

### Descobertas
- O projeto veio de codinome `etapa1` → `etapa2` e não tinha o nome oficial aplicado no código — todos os prefixos ainda usavam `etapa2_*`, `etapa1_*`, `starter-kit-` e `StarterKit`.
- `_docs/SCRIPTS-LOGIC.md` estava completamente errado — continha o conteúdo de outro projeto ("Aprova pra Mim") e foi reescrito do zero.
- **Vulnerabilidade XXE no SVG sanitizer:** `LIBXML_NOENT` estava ativo, o que expande entidades externas e abre XXE. Corrigido para `LIBXML_NONET`.
- A variável JS injetada por `wp_localize_script` estava como `'wp-admin-toolkit'` — hífens são inválidos em identificadores JS. Corrigido para `'wpatAdmin'`.
- Cast booleano no toggle endpoint usava coerção de string (`(bool) $_POST['enabled']`) — string `"false"` vira `true`. Corrigido para `filter_var(FILTER_VALIDATE_BOOLEAN)`.
- Endpoint genérico `wpat_save_settings` passava dados do `menu_editor` sem sanitização adequada — bloqueado para forçar uso do endpoint dedicado.

### Decisões Tomadas
- Helper `asset_version()` extraído em `WPAT_Core` para evitar duplicação do pattern `filemtime`/`WPAT_VERSION`.
- `wp_localize_script` usa `'wpatAdmin'` (objeto JS principal) e `'wpatMenuGroups'` (grupos).
- Classes CSS com prefixo `.wpat-` em todos os templates e CSS.
- Notice isentas de hide_nags: `.wpat-notice` (era `.starter-kit-notice`).

### Padrões Identificados
- **Verificação de versionamento:** sempre rodar `grep -rn "VERSAO_ANTIGA" files/ _docs/` antes de fechar uma release para detectar strings esquecidas.
- **Bool de POST:** sempre usar `filter_var($val, FILTER_VALIDATE_BOOLEAN)` para opções booleanas vindas de `$_POST` — nunca cast direto ou `!empty()` para strings.
- **SVG + DOMDocument:** usar sempre `LIBXML_NONET` (jamais `LIBXML_NOENT`). Converter NodeList para array antes de iterar para evitar problemas com live collections.

### Problemas Conhecidos / Riscos
- Sites que tinham dados salvos com keys `etapa2_*` / `etapa1_*` precisarão de migração manual (ou script de migration) — os dados antigos ficam orphans no banco.

### Dicas para Próximas Sessões
- O `WPAT_Menu_Editor` tem dois modes de options: `wpat_menu_editor` (modo padrão) e `wpat_menu_editor_smart` (Smart Rename). Verificar qual está ativo via `wpat_smart_rename_enabled` antes de ler as options.
- O `capture_menu()` roda em prioridade 9999 e `apply_customizations()` em 99999 — nunca adicionar hooks de menu com prioridade maior sem verificar interação.

---

## Sessão 1 — 18/05/2026 (Configuração Inicial do Projeto)

### Visão Geral Capturada
- **Nome formal:** WP Admin Toolkit (codinome interno: etapa2, anteriormente etapa1)
- **O que é:** Plugin WordPress que consolida todas as customizações de UX do painel administrativo numa única ferramenta modular. Substitui múltiplos plugins avulsos ou código solto no `functions.php`.
- **Operador:** João Corrêa — desenvolvedor WordPress que entrega sites para clientes. O plugin é instalado por ele durante a fase de entrega de cada projeto.
- **Stack:** PHP 7.4+, WordPress 5.8+, jQuery, CSS puro, AJAX, jQuery UI Sortable, API de `options` do WordPress.
- **Estética:** Minimalista estilo Branda — fundo branco, indicador verde `#1abc9c`, layout duas colunas, salvamento em tempo real (sem botão "Salvar").

### Módulos do Plugin
- **Admin Panel:** Custom Interface CSS, Admin Bar Logo, ocultação de itens da Admin Bar por role.
- **Menu Editor (em simplificação):** Smart Rename + Custom Order. Escopo reduzido intencionalmente para priorizar confiabilidade.
- **Utilities:** SVG Upload, conversão WebP, Hide Admin Nags por role.
- **Snippets:** placeholder para fase futura.

### Regras Fundamentais
- Consistência obrigatória de nomes de ação AJAX entre JS e PHP (causa histórica de falhas).
- Consolidar > complexificar: preferir menos features confiáveis a muitas opções frágeis.
- Customizações via hooks devem degradar graciosamente (não quebrar o site).

---

## Sessão Inicial — 18/05/2026 (Setup de Gen AI)

### Padrões Identificados
- **Zero-knowledge loss:** Nenhuma decisão arquitetural deve ficar apenas no prompt. Se foi decidido, deve vir para a `MEMORIA.md`.
- **Arquivos imutáveis:** O comportamento raiz do sistema fica em `CONTEXTO.md`. A `MEMORIA.md` é estritamente incremental/aditiva.

### Dicas para Próximas Sessões
- Sempre que houver dúvidas sobre o estado atual do sistema, leia o `CONTEXTO.md`.
- Ao encontrar bugs repetitivos, anote o *root cause* em "Descobertas" para que outras sessões não o cometam.
