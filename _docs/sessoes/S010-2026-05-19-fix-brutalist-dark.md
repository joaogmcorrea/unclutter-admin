# Sessão 10 — 19/05/2026 — Tentativa de fix do Brutalist Dark — revertida na sessão 11

> **Resumo:** Tentativa de fix do Brutalist Dark. REVERTIDA por completo na sessão 11.
> Root cause do bug: tokens declarados em `body.wp-admin, .wpat-app` — declaração no próprio elemento vence a herança, então a settings page ficava sempre light. Solução: defaults em `:root`. Também: body class é server-side, então o toggle exige reload; `:not(.folded)` protege o colapso do sidebar.

> Implementação descartada por completo na sessão 11. Mantido aqui apenas pelos aprendizados generalizáveis que sobrevivem ao rollback.

## Descobertas
- **Bug crítico de shadowing de tokens em `.wpat-app`**: declarar tokens em `body.wp-admin, .wpat-app` significa que `.wpat-app` declara os tokens **no próprio elemento**. Isso faz com que, mesmo quando `body.wpat-themed` define tokens dark via herança, `.wpat-app` use SEU PRÓPRIO valor declarado (que é o light/WP-friendly). Resultado: settings page sempre ficava light independente do toggle. CSS Custom Properties não são "smart" — declaração own-element ganha de inheritance. Solução: mover defaults pra `:root` (apenas html, herdado por todos sem shadowing).
- **Body class é server-side — toggle precisa de reload pra aplicar**: o filter `admin_body_class` corre no PHP no momento do request. Toggling o checkbox via JS só altera DOM e dispara AJAX save — não rerenderiza o body class. Sem reload, a UI continua no estado anterior até o próximo page load.

## Padrões Identificados
- **Nunca declarar tokens custom no mesmo elemento + ancestral overrideador.** Se você tem `body.theme-dark { --foo: dark }` planejando override, NÃO declare `--foo` em `body, .descendant` — porque `.descendant` (sendo o elemento próprio) declarações ganham de inherit. O padrão correto: declarar default em `:root` (raiz), override condicional em `body.tema-X`.
- **Reload é uma resposta legítima a toggles que dependem de body class server-side.** Não tente espelhar a lógica server-side no JS — é frágil e duplica regras de detecção (whitelist core, etc.).
- **`:not(.folded)` é o gatekeeper correto pra customizações de sidebar layout** — preserva o comportamento de colapso do WP que muitos users dependem.
