# Sessão 15 — 19/05/2026 — v0.5.3 — Fix urgente: replace_all gerou referência circular no accent

> **Resumo:** Fix de bug introduzido na v0.5.2: botões ativos ficavam invisíveis porque `Edit replace_all` de `#4a0ff9` para `var(--wpat-accent)` também trocou o valor dentro da declaração da variável, criando referência circular que o CSS descarta.
> Regra: fazer `replace_all` ANTES de adicionar blocos com o literal, ou separar em tokens.css e components.css.

## Descoberta crítica
Usar `Edit replace_all` em arquivos CSS é PERIGOSO quando o valor sendo substituído pode aparecer nas próprias DECLARAÇÕES de variáveis CSS (não só em usos).

## O bug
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

## Padrão pra evitar (Dica permanente)
**SEMPRE faça `replace_all` ANTES de adicionar as declarações com os mesmos valores literais.** Ou faça os Edits individualmente com contexto suficiente pra não pegar declarações por engano. Ou comente a declaração antes do replace_all e depois reescreva.

Fluxo correto teria sido:
1. Identificar todos os usos
2. `replace_all #4a0ff9 → var(--wpat-accent)` ANTES de adicionar qualquer bloco contendo `#4a0ff9`
3. Adicionar os blocos de declaração depois

## Padrão arquitetural (também útil)
Quando o valor literal precisa aparecer em DECLARAÇÕES de variáveis CSS (não só em usos), uma abordagem mais robusta é **separar em arquivos**: tokens.css com as declarações limpas, components.css com os usos. Aí cada arquivo tem responsabilidade clara e replace_all não pode causar conflito.
