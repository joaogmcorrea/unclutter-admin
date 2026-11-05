# Sessão 1 — 18/05/2026 — Configuração Inicial do Projeto

> **Resumo:** Captura da visão geral do projeto: WP Admin Toolkit é um plugin modular de UX do admin WordPress (Admin Panel, Menu Editor, Utilities, Snippets placeholder), usado pelo João em entregas a clientes.
> Regras fundamentais: nomes de ação AJAX idênticos entre JS e PHP (causa histórica de falhas), consolidar > complexificar, hooks devem degradar graciosamente.

## Visão Geral Capturada
- **Nome formal:** WP Admin Toolkit (codinome interno: etapa2, anteriormente etapa1)
- **O que é:** Plugin WordPress que consolida todas as customizações de UX do painel administrativo numa única ferramenta modular. Substitui múltiplos plugins avulsos ou código solto no `functions.php`.
- **Operador:** João Corrêa — desenvolvedor WordPress que entrega sites para clientes. O plugin é instalado por ele durante a fase de entrega de cada projeto.
- **Stack:** PHP 7.4+, WordPress 5.8+, jQuery, CSS puro, AJAX, jQuery UI Sortable, API de `options` do WordPress.
- **Estética:** Minimalista estilo Branda — fundo branco, indicador verde `#1abc9c`, layout duas colunas, salvamento em tempo real (sem botão "Salvar").

## Módulos do Plugin
- **Admin Panel:** Custom Interface CSS, Admin Bar Logo, ocultação de itens da Admin Bar por role.
- **Menu Editor (em simplificação):** Smart Rename + Custom Order. Escopo reduzido intencionalmente para priorizar confiabilidade.
- **Utilities:** SVG Upload, conversão WebP, Hide Admin Nags por role.
- **Snippets:** placeholder para fase futura.

## Regras Fundamentais
- Consistência obrigatória de nomes de ação AJAX entre JS e PHP (causa histórica de falhas).
- Consolidar > complexificar: preferir menos features confiáveis a muitas opções frágeis.
- Customizações via hooks devem degradar graciosamente (não quebrar o site).
