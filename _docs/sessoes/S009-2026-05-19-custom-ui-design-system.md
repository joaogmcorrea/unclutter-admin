# Sessão 9 — 19/05/2026 — Vinculação do Custom Interface toggle ao design system global — revertida na sessão 11

> **Resumo:** Vinculação do toggle Custom Interface a um design system global (tema dark em todo o admin). REVERTIDA na sessão 11; mantidos só os aprendizados.
> Lições: distinguir page core vs plugin terceiro por whitelist de `$pagenow`; tokens dual-mode (default + override em `body.wpat-themed`); override das vars `--wp-admin-theme-color`; `admin_body_class` como forma idiomática; assets globais em priority 1.

> Implementação descartada na sessão 11. Mantido aqui pelos aprendizados que sobrevivem.

## Descobertas
- **O `inject_custom_interface_css` legado já fazia algo SEMI-relacionado**: injetava CSS hardcoded em `admin_head` com regras Branda-style (sidebar 220px, cor `#2d343c`, ocultava welcome panel + site health widget, regras ACF específicas).
- **Detecção de "page core do WP" vs "page de plugin terceiro" é via `$pagenow` + `$_GET['page']`**: pages do core sempre rodam em arquivos PHP nativos (`index.php`, `edit.php`, `themes.php`, etc.) que vão pra `$pagenow`; pages de plugins quase sempre são `admin.php?page=X` onde X é o slug da page. Estratégia: whitelist explícita de `$pagenow` core + nossa slug (`wp-admin-toolkit*`). Qualquer outro `admin.php?page=*` = plugin terceiro = não aplica tema.
- **Tokens DEVEM ficar disponíveis em `body.wp-admin` (não só `.wpat-app`)** quando o tema precisa cobrir o WP chrome inteiro. Senão `wp-admin-theme.css` não consegue usar `var(--wpat-*)`.
- **WP usa CSS color scheme vars próprias** (`--wp-admin-theme-color`, `--wp-admin-theme-color-darker-10/20`) que afetam botões focus, links e outros elementos nativos. Sobrescrever essas vars dentro de `body.wpat-themed` é uma jogada limpa — afeta componentes do core que herdam, sem precisar de override individual.
- **Dual-mode tokens é mais simples que parece**: declarar default em `body.wp-admin, .wpat-app` (sempre presente) e override em `body.wpat-themed` (condicional). Specificity = (0,0,1,1) em ambos, source order define o vencedor (themed declarado depois ganha). Qualquer CSS pode usar `var(--wpat-*)` sem se preocupar com qual tema está ativo.
- **`enqueue_global_assets()` com priority 1 é importante**: o hook `admin_enqueue_scripts` roda múltiplas vezes (em prioridades diferentes) e nossos assets globais precisam estar disponíveis ANTES dos hooks específicos (que rodam priority padrão = 10). Sem isso, `wp-admin-theme.css` poderia carregar depois de outros CSS e perder a guerra de specificity.

## Padrões Identificados
- **Dual-mode tokens** é o padrão certo pra plugins que querem oferecer tema opcional. Declare base, override condicional. Não precisa de !important nem JS — CSS source order resolve.
- **Filter `admin_body_class`** é a forma idiomática de aplicar/desaplicar features visuais globais condicionalmente. Performático (avaliado uma vez por request), declarativo, fácil de inspecionar via devtools.
- **Whitelist > blacklist** em qualquer sistema que precisa diferenciar "nosso" vs "terceiros" no admin. Listas curtas mantíveis vencem listas infinitas dinâmicas.
- **Override de CSS vars do core WP** (`--wp-admin-theme-color` etc.) é uma forma elegante de afetar componentes nativos sem reescrever cada selector individual.
