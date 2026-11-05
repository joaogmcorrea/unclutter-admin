# Sessão 14 — 19/05/2026 — v0.5.2 — Accent color condicional ao Custom UI toggle

> **Resumo:** Accent violeta `#4a0ff9` tornado condicional ao toggle `custom_interface_enabled`; com ele OFF o plugin usa o azul do WP (`#2271b1`). Foram 43 hardcodes em `admin.css`.
> Decisão: 3 variáveis (`--wpat-accent`, `-hover`, `-tint`) escopadas em `.wpat-wrap`, com override via classe `wpat-custom-ui-active` (filtro `admin_body_class`). A troca só vale após reload. (A implementação gerou o bug tratado na sessão 15.)

## Objetivo
Tornar a violeta `#4a0ff9` condicional ao toggle `custom_interface_enabled` em vez de sempre aplicada. Quando OFF, plugin deve usar WP blue padrão (`#2271b1`).

## Descobertas
- **43 hardcodes da violeta** em `admin.css` (incluindo `#4a0ff9`, `#3d0dca` darker hover, `rgba(74, 15, 249, 0.2)` tint pra focus rings) — todos os pontos onde o accent aparecia: botões primários, indicador de tab ativa, toggle ON, checkbox ON, A-Z pill ativo, focus de inputs, borders de placeholders sortable, status "Salvo", custom-item left border, links da configuração, hover de range slider, indicador wpat-status do header, etc.
- **CSS variables são a forma idiomática de fazer accent condicional** — uma vez declarado em `.wpat-wrap`, herda pra tudo. Override de classe ancestral (`body.wpat-custom-ui-active`) ganha por specificity adequada e source order. Sem necessidade de duplicar CSS ou usar !important.
- **WP blue oficial é `#2271b1`** (light) / `#135e96` (darker) — esses são os valores do "Modern" admin color scheme do WordPress core. Servem bem de fallback neutro.

## Decisões Tomadas
- **3 variables em vez de 1**: declarado `--wpat-accent` (cor sólida), `--wpat-accent-hover` (darker pra hover), `--wpat-accent-tint` (rgba pra focus rings). Cada uso semântico recebe a variável certa. Alternativa rejeitada: usar `color-mix()` ou outras funções CSS pra derivar — não amplamente suportadas em 100% dos browsers que o WP admin suporta.
- **Scope no `.wpat-wrap` (não no `:root` ou `body`)**: as variables vivem dentro do escopo do plugin, não vazam pro WP. Override em `body.wpat-custom-ui-active .wpat-wrap` mantém o escopo. Cleanup natural.
- **Body class via `admin_body_class` filter**: padrão idiomático WordPress. Filter roda em todas as pages admin. Quando `custom_interface_enabled = true`, adiciona `wpat-custom-ui-active`. Quando OFF, retorna classes sem mudança. Lightweight.

## Padrões Identificados
- **CSS variables + body class é o pattern certo pra theme switching de plugin WP**: zero JS, zero recarrego, override condicional via cascade puro. O WP já tem padrões similares com `admin_body_class` filter.
- **Hardcode hex em arquivos CSS é antipattern quando o valor pode mudar**: cada um vira um ponto de manutenção. Mover pra variables logo no início da feature evita refactor depois.

## Problemas Conhecidos / Riscos
- O accent mostrado depende do estado salvo de `wpat_admin_panel.custom_interface_enabled`. Se o user mudar o toggle, o body class só atualiza no próximo page load (não em runtime). Aceitável — o user já espera reload nesse tipo de mudança.

## Dicas para Próximas Sessões
- **Pra adicionar nova cor variável condicional**: declarar default no `.wpat-wrap`, override em `body.wpat-custom-ui-active .wpat-wrap`. Use no CSS via `var(--wpat-XXX)`.
- **Pra debugar accent não trocando**: inspecionar `<body>` no devtools — confirmar se `wpat-custom-ui-active` está na class list. Se ausente, o filter `admin_body_class` não está rodando ou o toggle está OFF.
