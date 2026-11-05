# Sessão 24 — 05/11/2026 — Bug: atualização virou plugin duplicado e excluir a cópia antiga apagou os ajustes

> **Resumo:** O owner subiu o zip novo num site e o WordPress instalou um SEGUNDO plugin em vez de oferecer a substituição; o novo veio sem os ajustes.
> Causa 1: a instalação antiga veio de um zip do Finder (arquivos na raiz) → o WordPress cria a pasta com o nome do zip (`Archive-<aleatório>/`); o zip oficial tem `wp-admin-toolkit/` → pastas diferentes = plugins diferentes.
> Causa 2 (a perda): options, snippets e logs são os mesmos para todas as cópias, e o `uninstall.php` de QUALQUER cópia apaga tudo — excluir a antiga zerou a ativa.
> Correção (`[Unreleased]`): `WPAT_Duplicate_Guard` — o `uninstall.php` não limpa se há outra cópia; a cópia ativa remove o `uninstall.php` da outra no `pre_uninstall_plugin`; aviso na tela de Plugins.
> Limite: excluir a cópia antiga ANTES de ativar a nova ainda perde os dados (o código antigo é que roda). Ordem segura no CONTEXTO.

## Objetivo
Investigar por que a nova versão subiu como plugin novo e não herdou os ajustes da anterior; depois, com o aval do owner, aplicar a proteção.

## Descobertas
- **O WordPress reconhece a atualização pela PASTA.** Desde o 5.5, enviar um zip cuja pasta já existe mostra "Este plugin já está instalado" + "Substituir o atual pelo enviado". Zip sem pasta raiz → o `WP_Upgrader` usa a pasta temporária de extração, com o nome do zip + sufixo aleatório (no teste: `Archive-RnkqNdFaEFKschcX/`). Cada site instalado assim vira duplicata na primeira atualização com o zip oficial.
- **A ativação nunca sobrescreve ajustes** (`add_option` só quando a option não existe) e as options não dependem da pasta: desativar a antiga e ativar a nova preserva tudo.
- **A perda vem do `uninstall.php`:** reproduzido no Playground — com uma cópia ativa e ajustes ligados, excluir a cópia inativa pelo botão "Excluir" apagou `wpat_admin_panel` e `wpat_utilities` (e, pelo código, snippets, tabela de logs e sidecars de imagem). Os dados do site do owner só voltam por backup do banco.
- **Ordem no core:** `delete_plugins()` → `uninstall_plugin()` dispara `pre_uninstall_plugin` e só DEPOIS confere `file_exists(uninstall.php)` e o inclui; em seguida apaga a pasta. Um plugin ativo pode, portanto, impedir o uninstall de outro apagando o arquivo nesse hook.
- Na exclusão da cópia antiga roda o `uninstall.php` DELA — uma guarda só no `uninstall.php` novo não protege a transição dos sites antigos; por isso a defesa no plugin ativo.

## Decisões
- Identificar "cópia" por arquivo principal `wp-admin-toolkit.php` numa pasta + `Plugin Name: WP Admin Toolkit` — o nome da pasta é justamente o que varia.
- `uninstall.php` sai com `return` (não `exit`), para o WordPress terminar de apagar a pasta.
- Sem conseguir apagar o `uninstall.php` da outra cópia → interrompe a exclusão com mensagem (fail closed) em vez de deixar apagar os dados.
- Aviso no `pre_current_active_plugins` (só na tela de Plugins), porque o "Ocultar Admin Notices" do Utilities esvazia o `admin_notices`.
- "Manter os dados ao excluir, salvo opt-in" ficou como decisão do owner (STATUS).

## Verificado (Playground, código novo ativo)
1. Cópia antiga (zip do Finder da v0.8.0) instalada ao lado da nova ativa → aviso na tela de Plugins com a pasta e a versão; excluir a antiga → ajustes mantidos, pasta removida.
2. Duas cópias do código novo, ambas inativas; excluir uma → a guarda do `uninstall.php` dela manteve os ajustes.
3. Uma cópia só, inativa; excluir → limpeza completa (options de Admin Panel, Utilities e Segurança apagadas).
- `debug.log` sem entradas novas nos testes. Não testado: o caminho fail closed (o Playground não permite tirar a permissão de escrita da pasta).

## Dicas para próximas sessões
- Simular a instalação de um cliente antigo: `git archive --format=zip -o <testimg>/Archive.zip v0.8.0:files` (sem `--prefix`) e enviar pela tela de upload — ver a dica da Sessão 23 para subir zip no Playground.
- Excluir plugin no Playground pelo AJAX `delete-plugin` (nonce `ajax_nonce` do `_wpUpdatesSettings` da tela de Plugins). Excluir o `wp-admin-toolkit/` montado apaga os arquivos do cache: rode o rsync do `start.sh` de novo.
