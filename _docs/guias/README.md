# Guias normativos — como usar

Os guias destilam o conhecimento GERAL do projeto: as sessões (`_docs/sessoes/`) são o registro histórico; aqui vive a norma. Nome: `GUIA-<TEMA>.md` (orçamento de 30 KB cada, conferido pelo fiscal). Dois tipos de conteúdo, e a distinção importa:

1. **Invariantes** (marcados com ⚠️): fatos do WordPress/PHP ou do plugin cuja violação quebra algo — quase sempre **em silêncio**. Não são negociáveis. Cada um traz o **porquê** e a sessão de origem — se o porquê não fizer sentido, leia a sessão antes de decidir que a regra não se aplica.
2. **Prática recomendada** (checklists, ordem de trabalho, formatos): o caminho que já funcionou, não uma camisa de força. Use julgamento. O que não se pula: as aprovações do owner e os invariantes.

Arbitragem:
- **O código é a verdade.** Onde um guia divergir do código, o código manda — e o guia se corrige na mesma sessão.
- **Conflito entre pedido do owner e invariante → perguntar**, não escolher sozinho.
- **Aprendizado geral novo** entra no guia do tema, além da sessão.

## Guias

Nenhum ainda. Candidatos (destilar das sessões com o aval do owner — ver `_docs/STATUS.md`):
- armadilhas de WordPress/PHP que já morderam (capabilities de CPT, `wp_slash`, ordem de hooks no login, textdomain cedo, CSS variables circulares);
- teste no Playground (`_dev/playground/`: helper, usuários de teste, o que o PHP em WebAssembly não consegue validar);
- segurança (sanitização por allowlist, nonces + `user_can_access_plugin()` em todo endpoint, nunca copiar código de terceiros).
