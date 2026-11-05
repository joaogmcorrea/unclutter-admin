# Sessão 11 — 19/05/2026 — v0.5.0 — Rollback do Brutalist Dark, mantendo só accent violeta da paleta DS

> **Resumo:** v0.5.0: rollback total do Brutalist Dark (sessões 8-10, ~720 linhas descartadas) após o dono dizer "ficou bem ruim". Sobrevive só a troca do accent verde por violeta `#4a0ff9`; sidebar legado `inject_custom_interface_css` e fix do menu colapsado mantidos.
> Lições: mostrar mockup/preview antes de restyles globais; adoção parcial de design system é legítima. `php -l` não rodado; `_mockup-restyle-brutalist.html` ficou na raiz.

## Objetivo
Após implementar a expansão Brutalist Dark (sessões 8-10) e tentar refinar com fixes (token shadowing, sidebar width, reload after save), o dono concluiu: "ficou bem ruim, vamos simplificar." Diretrizes: (1) do design system manter SÓ a paleta de cores, (2) remover todo o restante da customização DS, (3) voltar à customização original do sidebar (legacy `inject_custom_interface_css`) — mantendo apenas a correção do menu colapsado e a troca de cores de acentuação (verde → violeta).

## Decisões Tomadas
- **Aceitar loss of work como rollback total** em vez de iterar mais nos fixes. As sessões 8-10 introduziram ~720 linhas de `wp-admin-theme.css`, dual-mode tokens, body class system com whitelist, etc. — tudo descartado. A complexidade não se justificava pra estética que o dono queria.
- **Resgate cirúrgico da paleta DS**: única coisa que sobreviveu do trabalho de sessões 8-10 foi a substituição do accent color verde (`#1abc9c`/`#16a085`) por violeta (`#4a0ff9`/`#3d0dca`). Aplicado em todos os pontos do admin.css + no separator do sidebar colapsado do admin-menu-groups.css. Tudo mais voltou ao estado v0.4.0.
- **Mantida a correção do menu colapsado** (`body.folded` em admin-menu-groups.css) que veio da v0.4.0 — não é nova, mas o user explicitamente mencionou pra preservar.
- **`inject_custom_interface_css` legado restaurado idêntico ao pré-v0.5.0** — incluindo as regras de layout (sidebar 220px, cor `#2d343c`, oculta welcome panel + dashboard site health, padding admin bar 10px, regras ACF específicas).
- **Custom UI On/Off** é o único naming que sobrou do trabalho descartado — o label do toggle ficou (era melhor que o "Custom Interface CSS" original).

## Padrões Identificados
- **Aceitar rollback é trabalho válido** quando a complexidade introduzida não justifica o ganho percebido. Tentar refinar (sessão 10) gastou tokens que poderiam ter sido evitados se o feedback "ficou ruim" viesse mais cedo. Próxima vez: mostrar preview/screenshot a cada fase grande, não só ao final.
- **Sair da identidade Branda branca foi prematuro**: o plugin tem uma identidade visual estabelecida (v0.1 → v0.4.0) que combina bem com o WP admin nativo. Mudar pra Brutalist Dark sem motivação UX clara introduziu fricção sem ganho.
- **Adoção parcial de design system é legítima** — pegar só o accent color de uma paleta DS é uma forma honesta de "manter a identidade visual cooperando com a do DS" sem comprar a estética inteira. Isso ficou registrado como a abordagem que sobreviveu.

## Problemas Conhecidos / Riscos
- **Memória de design system histórico**: o pessoal pode lembrar do "trabalho Brutalist Dark" e tentar reativar no futuro. Documentei o porquê do rollback aqui pra prevenir.
- **`_mockup-restyle-brutalist.html` na raiz do projeto**: arquivo standalone que mostra a tentativa de Brutalist Dark. Pode deletar ou deixar como referência histórica. Não está referenciado em nenhum lugar do código.
- **Documentação `_design-system/` continua existindo na raiz**: design system JC Apps completo, do qual só usamos a paleta. Não tocar — é referência externa do dono.
- **PHP linter não verificado**: WordPress não está local, então não consegui rodar `php -l` nos arquivos modificados. Sintaxe checada visualmente. Se algo quebrar, é candidato pra olhar primeiro.

## Dicas para Próximas Sessões
- **Antes de propor restyles globais grandes** (Brutalist, Material, qualquer paradigma), mostrar mockup visual ANTES de mudar arquivo nenhum. O dono tem opinião forte e preferências bem estabelecidas — vale a confirmação prévia.
- **Quando o accent color do plugin muda**, varrer TODOS os arquivos de CSS pra encontrar instances hardcoded. Verde → violeta neste caso significou substituir #1abc9c, #16a085, e variantes rgba em ~30 lugares (admin.css + admin-menu-groups.css).
- **`inject_custom_interface_css` é o método "Custom UI"**: legado mas funcional. Se for refatorar no futuro, considerar substituir por um arquivo CSS dedicado (`custom-interface.css`) enfileirado condicionalmente pelo toggle. Mas sem precisar bumpar identidade visual.
