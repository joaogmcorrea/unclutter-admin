# Unclutter Admin — Toolkit WordPress de customização de UX administrativo

> **Para Agentes de IA:** este documento diz o que o produto é e quais regras valem **hoje** — editado no lugar, sem narrativa de datas. O estado (última release, pendências, decisões em aberto) está no `_docs/STATUS.md`; o que cada arquivo faz e os contratos (options, hooks, AJAX), no `_docs/SCRIPTS-LOGIC.md`; a história, em `_docs/sessoes/` (índice no `_docs/MEMORIA.md`). Onde cada fato mora: `_docs/REGRAS_CONDUTA.md` §7.

## Contexto do Projeto

### O que é
Unclutter Admin (antes "WP Admin Toolkit"; slug, pasta e text domain `unclutter-admin`) é um plugin WordPress que consolida, numa única ferramenta, as customizações de UX do painel administrativo aplicadas em toda entrega de projeto para clientes. Substitui plugins avulsos e código solto no `functions.php`. O usuário final são os sites de clientes finalizados pelo João; o operador da ferramenta é o próprio desenvolvedor durante a entrega.

### Motivação
- Padronizar o "kit de finalização" de sites entregues, eliminando retrabalho a cada projeto.
- Unificar funcionalidades dispersas (CSS no admin, logo na admin bar, ocultação de menus por role, imagens otimizadas, segurança do login etc.) numa arquitetura modular única.
- Interface limpa e profissional, no padrão de plugins consagrados como o Branda, com salvamento em tempo real.

### Fluxo Principal
1. **Desenvolvedor (João):** instala o plugin no site do cliente e configura cada módulo pela página de administração com abas.
2. **Plugin:** aplica as customizações via hooks do WordPress e persiste as opções no banco por AJAX, com auto-save (sem botão "Salvar").
3. **Ciclo de vida:** opções em `options`, logs numa tabela própria, cache em transients; o `uninstall.php` limpa tudo, inclusive as versões WebP/AVIF geradas e a tabela de logs — menos quando há outra cópia do plugin instalada (os dados são os mesmos para todas as cópias).

### Módulos (abas)
- **Admin Panel:** Custom UI (CSS do admin, accent do plugin), logo na admin bar, ocultar itens da admin bar por role.
- **Menu Editor:** reordenar, renomear, ocultar por role e trocar ícone dos itens do menu; links customizados; modo Smart Rename (grupos SITE/LOJA/BLOG/PLUGINS/CONFIGURAÇÕES, recolhíveis, A-Z opcional por grupo; itens novos entram no grupo certo sozinhos) ou modo flat.
- **Utilities:** upload de SVG com sanitização por allowlist, ocultar avisos do admin por role, desabilitar comentários, visibilidade em buscadores, URL de login customizada, restringir o acesso ao próprio plugin.
- **Snippets:** PHP, CSS e JS por escopo (todo lugar, frontend, admin, uso único), com validação de sintaxe, proteção contra fatal, safe mode e import/export JSON.
- **Imagens:** versões WebP/AVIF paralelas (o original nunca muda) entregues por `<picture>`, remoção de EXIF, exclusões, GIF animado, conversão em lote com desfazer.
- **Logs:** atividades por usuário, e-mails (com corpo) e erros do PHP, com filtros, CSV e retenção.
- **Segurança:** força bruta por IP, erros de login genéricos, descoberta de usuários, XML-RPC, senhas de aplicativo, PHP em uploads, integridade do núcleo, senha forte, senhas vazadas, alertas por e-mail.
- **2FA:** app autenticador (TOTP), códigos de recuperação, lembrar dispositivo, obrigatório por função com carência.

---

## Decisões Técnicas

### Stack
- **Core:** PHP 7.4+ com classes e módulos; WordPress 6.0+ (`Requires at least`; `wp_content_img_tag` e `wp_mail_succeeded` exigem), testado no WP 7.1 / PHP 8.3 (Playground).
- **Banco:** API de `options`, `transients`, post/user/attachment meta e a tabela `{prefix}wpat_logs`.
- **Frontend:** CSS puro e jQuery (jQuery UI Sortable no Menu Editor, CodeMirror do core nos Snippets). Sem build, sem dependências externas; QR code do 2FA gerado por código próprio.

### Versionamento e Distribuição
- **Git** (branch `main`): cada release é um commit `release: vX.Y.Z — título` com tag anotada `vX.Y.Z` (skill `versionamento`).
- **Duas edições do mesmo código:** a do GitHub (`bash _docs/empacotar.sh X.Y.Z` → `files/unclutter-admin-X.Y.Z.zip`, com Snippets) e a do diretório do WordPress.org (`bash _docs/empacotar-wporg.sh X.Y.Z` → `files/unclutter-admin-wporg-X.Y.Z.zip`, sem Snippets, sem o legacy guard e sem desativar outras cópias: só avisa, com o botão "Desativar"). A do GitHub leva o header `Update URI`, que impede o WordPress de trocá-la pela do diretório (mesmo slug, sem Snippets); a do diretório sai sem ele, porque se atualiza por lá. As duas saem da tag, ficam fora do git e do Playground, e têm tudo dentro da pasta `unclutter-admin/` — sem ela o WordPress usaria o nome do zip como pasta e cada versão viraria um plugin duplicado.
- **Atualizar um site:** subir o zip em Plugins → Adicionar → Enviar; o WordPress oferece "Substituir o atual pelo enviado" quando a pasta instalada é `unclutter-admin/`.
- **Site que ainda roda o WP Admin Toolkit** (nome antigo, pasta `wp-admin-toolkit/`): o Unclutter Admin entra como plugin novo. Enviar o zip e ativar — a ativação desativa o WP Admin Toolkit sozinha e as configurações continuam (mesmas options `wpat_*`). Depois, excluir o WP Admin Toolkit pelo link "Excluir": com o Unclutter Admin (edição GitHub) ativo, a exclusão não apaga os dados. O mesmo vale para uma cópia em `Archive-…/` (zip sem a pasta).
- **Nomes internos que ficaram:** prefixo `wpat_`/`WPAT_` (options, tabela, hooks, classes, CSS) e o marcador antigo do `.htaccess` (reconhecido e trocado) — trocar o prefixo apagaria as configurações dos sites.
- Cache-busting dos assets por `filemtime()` (`asset_version`).

### Idiomas
- **O texto do código é em inglês** (`__('Save', 'unclutter-admin')`); o português do Brasil é tradução embutida em `files/languages/` (`.pot`, `.po`, `.mo`), carregada no `init` prioridade 0. String nova: em inglês no código, `bash _docs/traducao.sh`, traduzir no `.po` o que ele listar e rodar de novo. Comentários do código e docs continuam em português.
- Texto do JS vem do PHP (`wp_localize_script`), com fallback em inglês; nada de texto fixo no JS ou no CSS.
- ⚠️ Não chamar `__()` antes do `init` nem usar texto traduzido como chave ou em comparação: ids e valores gravados (`loja`, `wpat-outros`, `painel`) não mudam com o idioma. O que é gravado no banco (nomes do Smart, mensagens dos Logs) fica no idioma de quem gravou.

### Design / UI
- Padrão Branda: fundo branco, layout em duas colunas (descrição à esquerda, controles à direita), seções separadas por linhas sutis, toggles e checkboxes estilizados, Dashicons em todo lugar (sem webfont externa).
- **Accent condicional:** azul do WP (`#2271b1`) com o Custom UI desligado; violeta da marca (`#4a0ff9`, hover `#3d0dca`) com ele ligado, via variáveis `--wpat-accent*` escopadas em `.wpat-wrap` e a classe `wpat-custom-ui-active` no `<body>`.
- O restyle "Brutalist Dark" foi descartado pelo owner — não reintroduzir (Sessão 11).

---

## Dados no Banco

Nomes abaixo; esquema, padrões e quem lê/escreve no `SCRIPTS-LOGIC.md` ("Contrato de opções completo").

- **Options:** `wpat_admin_panel`, `wpat_utilities`, `wpat_menu_editor`, `wpat_menu_editor_smart`, `wpat_smart_rename_enabled`, `wpat_images`, `wpat_images_log`, `wpat_images_stats`, `wpat_logs`, `wpat_logs_db_version`, `wpat_security`, `wpat_security_lockouts`, `wpat_security_integrity`, `wpat_2fa`, `wpat_su_lock_<id>` (trava do snippet de uso único).
- **Tabela:** `{prefix}wpat_logs`.
- **Snippets:** CPT `wpat_snippet`, taxonomia `wpat_snippet_tag`, status `wpat-error`; meta `_wpat_scope`, `_wpat_type`, `_wpat_priority`, `_wpat_executed`, `_wpat_last_error`.
- **Anexos:** `_wpat_img_optimized`, `_wpat_img_exclude`. **Usuários:** `_wpat_2fa_*`, `_wpat_security_login_ips`, `_wpat_security_breached`.
- **Transients:** cache do menu e da admin bar, sentinela de execução de snippet, último crash, erro de sintaxe por post, e os do módulo Segurança.

## Regras de Negócio Core
- **Não quebrar o site:** customizações via hooks degradam graciosamente; itens de menu de plugins instalados depois são tratados sem quebrar o menu.
- **Nomes de ação AJAX** batem exatamente entre o JS e o PHP (causa histórica de falhas).
- **Permissões por role:** ocultações e visibilidades respeitam as roles escolhidas; o acesso ao próprio plugin passa por `WPAT_Core::user_can_access_plugin()` em todas as telas e endpoints.
- **Menu Editor:** toda leitura/escrita respeita `wpat_smart_rename_enabled` para escolher entre `wpat_menu_editor_smart` e `wpat_menu_editor` — errar em um único ponto faz o recurso falhar em silêncio.
- **Imagens:** o arquivo original e as miniaturas do WordPress nunca são alterados; tudo o que o plugin gera é paralelo e removível.
- **Segurança:** só o essencial e útil, reimplementado — nada de WAF, scanner de malware, bloqueio por país ou serviço proprietário.
- **Consolidar > complexificar:** menos funcionalidades confiáveis em vez de muitas opções frágeis.

## Fora de Escopo
- **Multisite:** o plugin é single-site (URL de login, uninstall, restrição de acesso e 2FA não foram desenhados para rede).
- **Instalações não-standard (Bedrock/Composer):** o interceptor de login assume `ABSPATH . 'wp-login.php'`.

---

## Estrutura de Pastas

> **Convenção:** código do plugin em `files/` (é o que vai no zip); documentação para agentes em `_docs/`.

```text
Unclutter Admin/
├── files/                    # ← CÓDIGO DO PLUGIN (mapa arquivo a arquivo no SCRIPTS-LOGIC.md)
│   ├── unclutter-admin-X.Y.Z.zip  # zips da última release (GitHub e -wporg; gerados, fora do git)
│   ├── unclutter-admin.php   # arquivo principal (header, constantes, autoloader, migração)
│   ├── uninstall.php
│   ├── includes/             # class-core.php + modules/ (um arquivo por módulo)
│   ├── templates/            # admin-page.php + partials/ (uma aba por arquivo)
│   ├── languages/            # tradução pt_BR (gerada por _docs/traducao.sh)
│   └── assets/               # css/ e js/
├── _docs/                    # documentação (tabela abaixo)
│   ├── sessoes/  guias/  plans/  arquivo/
│   ├── docs-check.py         # fiscal dos docs
│   ├── empacotar.sh          # gera o zip a partir da tag
│   ├── traducao.sh           # atualiza e confere a tradução pt_BR
│   ├── empacotar-wporg.sh    # edição WordPress.org (sem Snippets)
│   └── wporg/                # readme.txt do diretório e assets/ (ícone, banner, screenshots)
├── _dev/playground/          # WordPress de teste local (ver README; fora do pacote)
├── .claude/skills/           # contexto, versionamento, fechar-sessao
├── .agent/                   # workflows antigos do Antigravity (não usados pelo Claude Code)
├── versions/                 # snapshots legados, antes do git (fora do git)
└── _design-system            # symlink local para o design system JC Apps (fora do git)
```

## Documentação do Projeto

| Arquivo | Para que serve |
|---|---|
| `_docs/CONTEXTO.md` | Este arquivo: o que o produto é e as regras vigentes. |
| `_docs/STATUS.md` | Estado: última release, pendências, decisões em aberto, dívida técnica. Reescrito a cada sessão. |
| `_docs/SCRIPTS-LOGIC.md` | Mapa: uma linha por arquivo + contratos (options, hooks, AJAX) e invariantes ⚠️. |
| `_docs/MEMORIA.md` | Índice das sessões, gerado pelo fiscal. |
| `_docs/sessoes/` | Uma sessão por arquivo: objetivo, descobertas, decisões, armadilhas. |
| `_docs/guias/` | Regras gerais que todo trabalho novo respeita (ver README). |
| `_docs/CHANGELOG.md` | O que mudou em cada versão, para quem usa (~1 KB por versão). |
| `_docs/REGRAS_CONDUTA.md` | Como trabalhar neste projeto. |
| `_docs/plans/` | Planos em andamento; os concluídos vão para `_docs/arquivo/<era>/plans/`. |
| `_docs/arquivo/` | Proveniência: o que saiu dos docs vivos (nada se apaga). |

---

## Sobre o Usuário (Owner)

- **Nome:** João Corrêa — desenvolvedor WordPress que entrega sites para clientes; usa a IA para revisão de arquitetura, debugging metódico e implementação incremental.
- **Ambiente:** Mac; projeto dentro do Dropbox.
- **Preferências:**
  - Código limpo e vanilla (PHP/jQuery) antes de adotar dependências.
  - Poucas features confiáveis em vez de muitas opções frágeis.
  - Análise e revisão de arquitetura **antes** de implementar.
  - Debugging metódico e correções incrementais — evitar reescritas completas.
  - Consistência visual entre módulos (padrão Branda, accent violeta, duas colunas).
  - Salvamento em tempo real em vez de botões "Salvar".
  - Economia de tokens: confirmar antes de tarefas longas ou custosas.
