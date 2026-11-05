# Sessão 19 — 04/11/2026 — Validação manual da v0.7.1 num WordPress real — 5 bugs novos

> **Resumo:** Validação manual da v0.7.1 num WordPress real (Playground) achou 5 bugs novos que lint e reprodução isolada não pegaram, corrigidos numa cópia de teste.
> Root cause principal: mapear meta caps do CPT (`delete_post`) para `manage_options` faz o WP tratar `manage_options` no site todo como meta cap e o admin perde acesso; usar `capability_type` próprio. Outros: ID de metabox igual ao do campo, `localName` vs `tagName` no SVG, TAB dentro de `javascript:`, `$menu` ainda não ordenado no `admin_menu`. Restrição nos AJAX ficou pendente.

## Objetivo
Rodar o checklist de validação manual do ROADMAP num WP rodando de verdade (as correções da v0.7.1 só tinham passado por lint/reprodução isolada).

## Descobertas (armadilhas a não repetir)
- **NUNCA mapear meta caps de CPT (`edit_post`/`read_post`/`delete_post`) para um cap primitivo.** O `register_post_type` grava cada meta cap custom em `$post_type_meta_caps[custom] = core`. Com `'delete_post' => 'manage_options'`, o WP passa a tratar `current_user_can('manage_options')` NO SITE INTEIRO como o meta cap `delete_post` sem post → notice "must always check it against a specific post" + `do_not_allow`. Admin perde Configurações e a página do plugin. Padrão certo: `capability_type => ['x','xs']` (meta caps viram `edit_x`/`read_x`/`delete_x`, nomes únicos) + `map_meta_cap => true` + `capabilities` mapeando SÓ os primitivos (`edit_posts`, `publish_posts`, `create_posts`...) para `manage_options`.
- **Lint e reprodução isolada não pegam bug de integração com o WP.** Os 2 críticos desta sessão (meta cap + XSS SVG) só apareceram num WP rodando. O ambiente de teste que funcionou: `@wp-playground/cli server` com o plugin montado a partir de uma CÓPIA (nunca montar `files/` — o uninstall do WP apagaria o código-fonte) + mu-plugin helper só-local pra trocar de usuário sem senha e inspecionar options/posts.
- **ID de metabox == ID de campo dentro dela = seletor pega a `<div>`.** `add_meta_box('foo', ...)` cria `<div id="foo">`; um `<textarea id="foo">` dentro dela gera ID duplicado e `$('#foo')` retorna a div. Use ID de metabox com sufixo (`foo_box`).
- **DOM do PHP: compare `localName`, não `tagName`.** Elemento com prefixo (`<x:script xmlns:x="http://www.w3.org/2000/svg">`) tem `tagName = "x:script"`, mas o navegador executa como `<script>`. Mesma lógica do `removeAttributeNode` da sessão 18.
- **Navegador ignora TAB/LF/CR no meio do esquema de URL.** `java&#9;script:` vira `javascript:` (o DOM já decodifica a entidade para TAB). Normalizar o valor removendo `[\x00-\x20\x7f]` antes de procurar esquemas perigosos.
- **`$menu` no hook `admin_menu` ainda NÃO está ordenado.** O core insere Posts/Páginas depois de Comentários e só faz `uksort($menu, 'strnatcasecmp')` depois do `do_action('admin_menu')`. Qualquer snapshot/iteração por ordem visual precisa ordenar uma cópia com `strnatcasecmp`.
- **`wpat_menu_editor.enabled` nasce `false` na ativação** e `apply_customizations()` sai cedo sem ele; só o save do editor grava `1`. Qualquer código que escreva na option do Menu Editor de fora (ex.: auto-hide) precisa garantir `enabled = 1`.

## Decisões Tomadas
- Correções feitas numa cópia de teste, validadas no navegador, e só depois propostas pro `files/` — o owner aprova antes de tocar no código-fonte.
- Restrição nos AJAX do Menu Editor/Snippets ficou como pendência (não corrigida): quem está restrito também é admin, então não é fronteira de segurança forte; correção mexe em ~10 handlers.

## Dicas para Próximas Sessões
- `node` existe em `~/.local/node/bin` (não está no PATH padrão do shell). Playground CLI fixado numa versão com 2+ semanas (3.1.59).
- No Playground o site responde em `127.0.0.1:9400`; o `--login` só autentica `localhost` — usar o helper (`/?wpat_test_as=admin`) pra logar.
