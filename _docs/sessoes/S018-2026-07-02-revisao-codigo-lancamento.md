# Sessão 18 — 02/07/2026 — v0.7.1 — Revisão completa de código para lançamento, 6 bloqueadores corrigidos

> **Resumo:** v0.7.1: revisão completa de código para lançamento com 4 revisores paralelos; 6 bloqueadores corrigidos e docs sincronizados.
> Armadilhas: `eval('return; '.$code)` declara funções antes do return (fatal "redeclare", usar `token_get_all(..., TOKEN_PARSE)`); `removeAttribute` não remove atributos com namespace (XSS via `xlink:href` em SVG); `wp_slash` obrigatório antes de `wp_update_post`; CPT com `show_ui` exige mapear caps.
> Nada validado em WP real ainda.

## Objetivo
Owner pediu `/contexto` + "verificação em pendências e revisão de todo o código do plugin para lançamento". Rodei 4 revisores paralelos (Snippets / Utilities+Admin Panel / Menu Editor / Core+JS), verifiquei cada achado no código (com reprodução em PHP dos dois comportamentos não-óbvios) e corrigi tudo: 6 críticos + importantes + menores + sync de docs. Detalhes de "o que mudou" no CHANGELOG; aqui só o conhecimento generalizável.

## Descobertas (armadilhas de PHP/WP a não repetir)
- **`eval('return; ' . $code)` NÃO é seguro pra validar sintaxe.** O PHP faz early-binding de declarações top-level (`function`/`class`) ANTES do `return` rodar. Reproduzido: `eval("return; function f(){}")` deixa `function_exists('f') === true`. Se `f` já foi declarada no request (snippet ativo), a revalidação dá "Cannot redeclare" — **fatal NÃO capturável por `catch(\Throwable)`** (exit 255). Isso causava WSOD ao salvar. **Use `token_get_all('<?php ' . $code, TOKEN_PARSE)` dentro de `try/catch(\ParseError)`** — só parseia, não declara nem executa. Disponível desde PHP 7.0.
- **`DOMElement::removeAttribute($name)` NÃO remove atributo com namespace.** Pra `xlink:href`, `$attr->name` retorna o **local name** `"href"`, e `removeAttribute('href')` não toca no atributo namespaced → o vetor de XSS mais comum em SVG (`<a xlink:href="javascript:...">`) passava intacto. Reproduzido com o código exato do plugin. **Colete os NÓS `DOMAttr` e use `$element->removeAttributeNode($attr)`** (cobre namespaced). Use `$attr->localName` pra comparar nome.
- **`wp_update_post`/`wp_insert_post` esperam dados COM slashes** — internamente fazem `wp_unslash` antes de gravar. Se você já fez `wp_unslash($_POST[...])` (necessário pra validar/processar), precisa **re-slashar com `wp_slash()`** antes de passar pro update/insert, senão toda `\` do conteúdo é comida (regex, `\n`, namespaces). Vale pro `post_content`, `post_title`, `post_excerpt`.
- **`save_post_<cpt>` é global ao CPT.** Se qualquer código (ex.: o engine de snippets no `init`) faz `wp_update_post` noutro post do mesmo CPT DURANTE um request de save, o hook re-entra com o `$_POST` do post que o usuário editou → clobber. **Guarda mínima: `if ((int)($_POST['post_ID'] ?? 0) !== (int)$post_id) return;`** no topo do handler.
- **`register_post_type` com `show_ui = true` + `capability_type = 'post'` (default) = escalada de privilégio** pra CPTs que executam algo perigoso. Qualquer Author/Editor acessa `post-new.php?post_type=X` por URL direta. **Mapeie TODAS as caps pro cap desejado** via array `capabilities` (mantendo `map_meta_cap = true`) + cheque explicitamente no `save_*`. Endpoints AJAX gated não bastam — o editor nativo é outro caminho.

## Decisões Tomadas (com razão)
- **Sentinel de crash: propriedade de instância, não transient.** `register_shutdown_function([$this, ...])` segura a referência ao objeto, então `$this->executing_snippet_id` sobrevive ao shutdown. Ganhos vs transient: (a) é por-processo → elimina o falso-positivo em que um fatal de OUTRO request lia o sentinel global e desativava snippet saudável; (b) zero write no options table por request (o transient escrevia 2 rows/snippet em todo pageview). Complemento: confirmar `strpos(error['file'], "eval()'d code")` pra garantir que o fatal veio do eval.
- **`capture_menu` só pra `manage_options`.** O transient `wpat_original_menu` é global e era sobrescrito por QUALQUER user logado (com o menu filtrado pela capability DELE). Admin abria o editor vendo um menu incompleto e o save (que serializa do DOM) removia os slugs faltantes dos grupos. Como o snapshot só é consumido por endpoints manage_options, capturar só pra admin corrige a integridade E corta write no hot path.
- **Custom items: mapa id→slug real em runtime.** O slug gravado em `$menu[2]` (`wpat-ext-...` ou a URL) difere do id (`custom_...`) que aparece em `menu_order` e `custom_items[].group`. Sem um mapa, a reordenação nunca achava o item e ele caía no fim. Mapa preenchido em `add_custom_items`, consumido por `apply_flat_order` (traduz) e `apply_group_structure` (injeta no grupo).
- **`token_get_all` em vez de manter a validação por eval** apesar de mudar a técnica testada: o WSOD era pior que qualquer regressão teórica; `token_get_all(TOKEN_PARSE)` cobre o caso real (erro de sintaxe) sem os efeitos colaterais.
- **Whitelist de módulos no `ajax_save_settings`** em vez de `default:` no switch: mais explícito e à prova de futuro. Um `module` desconhecido zerava options existentes (`update_option('wpat_'.$module, [])`).

## Padrões Identificados
- **Validar código não-confiável = parsear, nunca executar.** `token_get_all(..., TOKEN_PARSE)` é a ferramenta certa no PHP (não há `php -l` via API; `php_check_syntax` foi removido). `eval` mesmo com `return` tem efeitos colaterais de parse-time.
- **Remoção de atributo DOM com namespace = por nó.** Sempre `removeAttributeNode`/`removeAttributeNS`, nunca `removeAttribute(localName)` pra atributos prefixados.
- **Slashing roundtrip do WP:** `$_POST` chega slashed → `wp_unslash` pra usar → `wp_slash` pra devolver ao `wp_*_post`. Pular qualquer ponta corrompe dados.
- **Transients globais como sentinel de request são frágeis** em concorrência. Se o consumidor é o mesmo objeto (shutdown handler), prefira propriedade de instância.
- **Revisão paralela por módulo funciona bem** pra codebase deste tamanho: 4 agentes cobriram ~8k linhas, cada um com contexto específico do slice + trade-offs aceitos pré-listados (pra não re-flagar). Verificar cada achado no código antes de aceitar pegou zero falsos-positivos aqui, mas a reprodução dos 2 comportamentos de PHP confirmou que valiam correção.

## Problemas Conhecidos / Riscos
- **Nenhuma correção foi validada num WP real** — só `php -l`, reprodução isolada dos comportamentos de PHP e checagem de sintaxe JS (via `deno`). Checklist de validação manual em [ROADMAP.md](ROADMAP.md). É o gate real antes de bater o martelo no lançamento.
- **Race de single-use** em 2 requests admin concorrentes (ambos passam o check `_wpat_executed` antes de qualquer um gravar) — narrow, single-site/admin-only, deixado como está com nota no roadmap.
- **Constante `TRANSIENT_EXECUTING` ficou órfã na classe** (só usada em `uninstall.php` pra limpar o transient legado de instalações v0.6–0.7.0). Mantida de propósito.

## Dicas para Próximas Sessões
- Ao mexer em qualquer coisa que grave `post_content`/`post_title` via `wp_*_post`, lembrar do `wp_slash`. É invisível no lint e só aparece com conteúdo que tem `\`.
- Ao validar sintaxe de snippet, NUNCA voltar pro `eval` — o comentário no `validate_php_syntax` explica o porquê.
- Ferramentas locais disponíveis neste ambiente: `php 8.5` (lint + reprodução) e `deno` (checagem de sintaxe JS). Não há `node`.
- O contrato de `hidden_items` do Menu Editor é mapa `slug => roles[]`, NÃO lista de slugs. Qualquer código que adicione item oculto (ex.: auto-hide) deve usar `$arr['slug'] = []`, não `$arr[] = 'slug'`.
