# Sessão 22 — 05/11/2026 — v0.9.0 lançada — Pacote de Segurança + 2FA, a partir da análise do Wordfence

> **Resumo:** v0.9.0 lançada: Pacote de Segurança + 2FA (força bruta, XML-RPC, enumeração, senha forte/vazada, integridade do núcleo, TOTP com QR próprio) a partir da análise do Wordfence (só ideias, código próprio).
> Armadilhas: incluir `wp-login.php` no `plugins_loaded` quebra scripts e traduções (carregar no `wp_loaded`); `__()` no construtor dispara just-in-time textdomain no WP 6.7+; `authenticate` @1 é sobrescrito pelo core @20.
> Padrão: ligar só o que é seguro; ambiente de teste permanente em `_dev/playground/`.

## Objetivo
Owner pediu para analisar o Wordfence 9.0.2 (com REA) e incorporar só recursos essenciais e realmente úteis. Escolheu os "Pacotes 1 e 2": força bruta, erros mascarados, descoberta de usuários, XML-RPC, senhas de aplicativo, PHP em uploads, alertas, 2FA, senha forte, senhas vazadas, integridade do núcleo.

## Descobertas (armadilhas a não repetir)
- **Incluir o `wp-login.php` no `plugins_loaded` (antes do `init`) quebra coisas de forma silenciosa:** a tela simples de login "funciona", mas qualquer tela que enfileire scripts dá fatal (`AUTOSAVE_INTERVAL` indefinida em `script-loader.php`), traduções disparam "loading too early", e módulos criados depois não registram hooks de login. Padrão certo (WPS Hide Login): identificar o slug cedo, carregar o `wp-login.php` no `wp_loaded`, declarando `global $error, $interim_login, $action, $user_login`.
- **Página de erro com o mesmo `<title>` engana teste:** o `wp_die` do 2FA tinha o título "Verificação em duas etapas" — conferir o CONTEÚDO (form presente?) e não só o título.
- **`__()` no construtor de módulo (via `get_settings()`/sanitize) dispara `_load_textdomain_just_in_time` no WP 6.7+.** Sanitização de settings deve usar listas de chaves, nunca arrays com rótulos traduzidos. Para achar a origem: `add_action('doing_it_wrong_run', ...)` + `debug_backtrace`.
- **O Wordfence (free) depende dos servidores dele para o que é "pesado":** regras do WAF, assinaturas de malware, rede de reputação, e até a checagem de senha vazada e os hashes do núcleo. Os equivalentes públicos: API Pwned Passwords (mesmo formato de anonimato k) e `get_core_checksums()` do WordPress.org.
- **`authenticate` @1 retornando WP_Error é sobrescrito pelo core @20** — para bloquear de verdade um IP é preciso remover os autenticadores do core e reforçar o erro @PHP_INT_MAX.
- **A página de configurações salva TODAS as chaves com o que está na tela:** mudar uma option pelo helper e depois clicar num toggle da aba sobrescreve o valor. Em teste, mudar pela UI ou recarregar a aba antes.
- **A pasta temporária da sessão pode ser apagada pelo sistema** (perdemos o ambiente de teste 2×). Ambiente agora permanente em `_dev/playground/` (scripts no projeto; cópia do plugin e imagens em `~/Library/Caches/wpat-playground`).

## Decisões Tomadas
- **Padrões das opções novas:** liga o que é seguro (força bruta, mascarar erros, enumeração, senha forte, senha vazada p/ admins, integridade, alerta de bloqueio); desliga o que pode afetar um site existente ao atualizar (XML-RPC, senhas de aplicativo, PHP em uploads, alerta de login de admin, 2FA obrigatório).
- **Bloqueio por força bruta só no login** (não no site inteiro) — menos risco de travar visitante legítimo atrás do mesmo IP.
- **QR code do 2FA com encoder próprio** (sem biblioteca/download), validado decodificando com `BarcodeDetector` no navegador e CoreImage no macOS. Chave em texto sempre visível como alternativa.
- **Códigos de recuperação com `wp_hash_password`** (não HMAC com salt): trocar os salts do wp-config inutiliza os segredos TOTP, mas os códigos de recuperação continuam valendo para o usuário reconfigurar.
- **Wordfence analisado só para ideias** — reimplementado com código próprio (Wordfence é GPLv3).

## Dicas para Próximas Sessões
- Gerar código TOTP no navegador para testar login: WebCrypto HMAC-SHA1 sobre a chave Base32 mostrada no cadastro (função `wpatTotp` usada nesta sessão; `crypto.subtle` funciona em 127.0.0.1).
- Helper: `mkusers` cria `tfa_admin`/`tfa_editor` com a senha de teste do próprio helper; `testpass` entrega essa senha ao script do navegador (nunca digitar a senha nos comandos); `setopt` ajusta uma chave de option `wpat_*`; `plant`/`unplant` testam a integridade.
