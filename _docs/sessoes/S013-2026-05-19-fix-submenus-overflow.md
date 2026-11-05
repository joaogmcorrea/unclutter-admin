# Sessão 13 — 19/05/2026 — v0.5.1 — Fix: submenus do sidebar quebrados por overflow no admin-menu-groups.css

> **Resumo:** v0.5.1: bug em que submenus não apareciam no hover com Smart Rename ativo. Root cause: regras de `overflow` em `#adminmenuwrap` no `admin-menu-groups.css` criam clipping nos DOIS eixos e cortam o `.wp-submenu`.
> Decisão: remover as 4 regras e voltar ao comportamento nativo do WP (sidebar rola com a página). Bug só aparecia com Smart Rename ON porque esse CSS só carrega então.

## Objetivo
Bug reportado pelo user: "o smart rename está causando um bug que não deixa os submenus aparecerem quando :hover". Investigar e corrigir antes do versionamento.

## Descobertas
- **Root cause**: as regras de overflow no `#adminmenuwrap` no `admin-menu-groups.css` (`overflow-y: auto !important; overflow-x: hidden !important; max-height: calc(100vh - 32px) !important;`) criavam um **clipping context CSS** que cortava o `.wp-submenu` que aparece à direita dos items no hover. Mesmo com tentativas de `#adminmenu { overflow: visible !important }` e `#adminmenumain { overflow: visible !important }`, o parent (`#adminmenuwrap`) já clipava antes — não dá pra escapar de um clipping context filho a partir de overflow:visible.
- **Por que só com Smart Rename ON?** Porque o `admin-menu-groups.css` só carrega quando o Menu Editor tem `enabled = true` e `groups` configurados (via `WPAT_Core::enqueue_menu_groups_assets`). Smart Rename é o que liga `enabled` e popula `groups`. OFF → CSS não carrega → submenus funcionam normalmente. ON → CSS carrega → submenus quebram.
- **Intenção original do overflow rule**: tentativa de fazer o sidebar ter scroll independente do body (mais útil quando há muitos items). Mas o CSS clássico não permite "auto em y, visible em x" — browsers tratam ambos como `auto` quando um eixo é `auto`/`scroll`. Resultado: clipping em ambos os eixos.

## Decisões Tomadas
- **Remover as 4 regras de overflow** (incluindo `body.folded #adminmenuwrap`) em vez de tentar reposicionar submenus via JS. Voltar ao comportamento nativo do WP — sidebar rola junto com a página. Trade-off aceito: sites com muitos plugins onde o sidebar excede a viewport precisam rolar a página inteira pra acessar items embaixo. Esse é o comportamento padrão do WordPress, e sempre foi assim.

## Padrões Identificados
- **`overflow-y: auto` + `overflow-x: hidden` cria clipping em AMBOS os eixos** — não importa o que filhos definam. Lição: nunca aplicar overflow numa direção sem aceitar que a outra também vai clipar (a menos que esteja certo de que o conteúdo nunca sai pela outra direção).
- **Bugs causados por features condicionais (Smart Rename ON) são mais difíceis de notar em dev**: a feature precisa estar configurada pra trigger o bug. Em testes manuais com Smart Rename OFF, tudo funciona.
- **Aceitar trade-offs nativos do WP > inventar workarounds**: o sidebar rolar junto com a página é a forma como o WP foi desenhado. Toda tentativa de "melhorar" isso tem efeitos colaterais.

## Problemas Conhecidos / Riscos
- Em sites com sidebar muito grande (muitos plugins) e viewport pequena, o user precisa rolar a página pra acessar items embaixo. Comportamento idêntico ao WP nativo — mas vale lembrar.

## Dicas para Próximas Sessões
- Antes de aplicar overflow no sidebar do WP, lembrar do trade-off com submenus.
- Se quiser scroll independente do sidebar no futuro, a solução é JS-based: detectar quando submenu vai aparecer, mover ele pra fora do clipping context (ex.: anexar ao `<body>` temporariamente), reposicionar com `getBoundingClientRect()`. Complexo mas funcional.
