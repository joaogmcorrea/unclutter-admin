# Sessão 8 — 19/05/2026 — Restyle Brutalist Dark da settings page — revertido na sessão 11

> **Resumo:** Restyle "Brutalist Dark" da settings page. REVERTIDO na sessão 11 (rollback total); só os aprendizados sobrevivem.
> Lições: ícones de menu precisam continuar dashicons (WP renderiza `$menu[X][6]`), Tabler só para o chrome da UI; tokens CSS devem ficar escopados em `.wpat-app`, nunca em `:root`; inline styles legados em utilities.php resistem a qualquer reskin.

> Implementação descartada na sessão 11. Aprendizados generalizáveis abaixo.

## Descobertas
- **Restrição técnica importante — ícones de menu items NÃO podem virar Tabler**: o WordPress renderiza nativamente `$menu[X][6]` como dashicon no sidebar real. Se mudássemos a iconografia do icon picker pra Tabler, o user picaria `ti-shopping-cart`, ele entraria em `$menu[X][6]`, e o WP renderizaria broken (não conhece classes ti-*). Solução: split de iconografia — **dashicons preservados** no icon picker e nos `menu-item-icon` / `group-icon`; **Tabler (ou qualquer biblioteca alternativa)** em tudo que é UI chrome (drag handles, edit/hide/sort/remove buttons, navegação, toolbar, status).
- **Inline styles legados em utilities.php eram um sumidouro de cores hardcoded** — `color:#888`, `border:1px solid #ddd`, etc. Esses estilos sobreviviam a qualquer reskin porque tinham especificidade máxima. Solução combinada: (a) helper classes substituem os inline styles mais visíveis, (b) CSS de compatibilidade no fim do admin.css força via `!important` para inputs com `style*="border-radius"` ou `style*="border:1px solid #ddd"`.
- **CDN do Tabler precisa carregar em TODAS as páginas admin**, não só na settings page — porque `admin-menu-groups.js` injeta o chevron (Tabler) no sidebar real do WP, que existe em todo admin. Custo: ~50KB de CSS gzipado (~10KB) por page load.
- **Tokens DEVEM ser escopados em `.wpat-app`, nunca em `:root`**: o WP admin tem suas próprias variáveis e schemes (Admin Color Schemes em Perfil de Usuário). Tokens globais vazariam pro chrome do WP e quebrariam outros plugins/temas. Solução: todo CSS do plugin vive sob `.wpat-app .alguma-coisa` ou herda do escopo.
- **`body.toplevel_page_wp-admin-toolkit { background: #000 }` no `#wpcontent` é essencial** — sem isso, o `wp-content` (área que envolve o `.wpat-wrap`) fica branco e cria uma borda branca contornando a "ilha escura" do plugin. Aplicação seletiva pelo body class garante que outras pages do admin não afetadas.

## Padrões Identificados
- **Token escope em `.wpat-app`** é o padrão correto pra plugins WordPress — nunca em `:root`. Pode ser herdado por qualquer page do plugin futura.
- **Iconografia híbrida** é uma necessidade pragmática quando o plugin renderiza dentro do chrome do WordPress: o WP é prescritivo sobre dashicons em alguns pontos (menu items, plugin icons), então é tentador trocar tudo por uma biblioteca uniforme. Resista. Mantenha dashicons APENAS onde o WP renderiza nativamente; o resto pode ser Tabler/Material/qualquer outra.
- **Class-based helpers > inline styles** em templates de plugin WordPress — porque o user pode ativar Admin Color Schemes que injetam CSS variables. Inline styles ignoram esses schemes; classes podem usar tokens que se adaptam.
- **CDN webfont em todo admin é OK** se o plugin já injeta JS/CSS globalmente. ~10KB gzip por page load é trade-off aceitável pra consistência visual entre nossa settings page e nossos elementos no chrome do WP.
