# Sessão 31 — 17/12/2026 — Segunda revisão automática do WordPress.org

> **Resumo:** a segunda revisão automática do WordPress.org (sobre a 1.2.0) confirmou o slug `unclutter-admin` e pediu: não desativar outros plugins, sanitizar entradas na leitura, integridade opt-in e serviços externos completos no readme. O owner aprovou corrigir tudo e lançar a 1.3.1. Decisão: só a edição do diretório deixa de desativar a outra cópia (fica em espera e avisa, com botão); a do GitHub continua automática, pela migração dos clientes. Armadilhas que valem: o WP Admin Toolkit não confere se o código já foi carregado, então quem cede a vez é o Unclutter Admin; e o Playground quebra depois do Plugin Check (`object-cache.php`), sem culpa do plugin.

O e-mail de 17/12/2026 (AUTO, T2, sobre a edição do diretório 1.2.0) confirmou o slug `unclutter-admin` e apontou quatro pontos automáticos, antes da revisão por um voluntário. Todos valiam também para a 1.3.0.

## Pontos e decisões

- **Desativar outros plugins.** `wpat_retire_other_copies()` desativava a outra cópia sem perguntar. Decisão: a edição do GitHub continua desativando sozinha (migração dos sites de clientes); a do diretório só avisa, com o link "Desativar" do próprio WordPress. A função foi para `retire-other-copies.php`, que o `empacotar-wporg.sh` remove — e o script recusa o pacote se sobrar `activate_plugin(`/`deactivate_plugins(`.
- **Quem cede a vez.** Com as duas ativas, o Unclutter Admin carrega primeiro (ordem alfabética), e o WP Admin Toolkit não confere se o código já está carregado: redefiniria as constantes, com aviso do PHP em toda página. Por isso a edição do diretório fica em espera enquanto o antigo estiver ativo. Entre duas cópias `unclutter-admin.php`, vale a que carregar primeiro; ceder sempre travaria as duas.
- **Sanitização.** Login tentado, `PHP_AUTH_USER`, cabeçalhos de IP, códigos do 2FA e `redirect_to` são sanitizados na leitura. A senha não: sanitizar a alteraria. O payload do Menu Editor passa inteiro por `sanitize_menu_payload()` logo após o `json_decode` (os campos já eram sanitizados, mas espalhados, e a ferramenta não reconhecia).
- **Integridade ligada por padrão.** Agora é opt-in, como o HIBP na Sessão 29. Quem já salvou a aba Segurança mantém o valor; quem nunca salvou passa a ter a verificação diária desligada.
- **Readme.** Dizia que só versão e idioma iam para o WordPress.org, mas o user agent padrão do WordPress leva também a URL do site. O WordPress.org não publica termos de serviço para a API (endereços prováveis dão 404): o readme diz isso e aponta a política de privacidade.

## Testes (Playground, WordPress 7.2, PHP 8.3, `WP_DEBUG`)

- **Diretório com o WP Admin Toolkit ativo** (`--migration-wporg`, novo): ativar não desativa nada, o aviso aparece, o botão desativa o antigo e o novo assume com as options. `debug.log` vazio.
- **Diretório em site limpo:** ativação sem erro e sem cron de integridade; ligar e desligar o toggle cria e remove o cron; "Verificar agora" conferiu 3.538 arquivos; HTML no login tentado sai limpo; Menu Editor salva e recusa JSON inválido. Plugin Check: nenhum achado nas cinco categorias.
- **GitHub** (`--migration`): o antigo é desativado sozinho; todas as abas abrem; `debug.log` vazio.
- **Não testado:** o login completo com 2FA e duas cópias `unclutter-admin.php` ativas ao mesmo tempo.

## Armadilha do ambiente

- Depois de rodar o Plugin Check, o Playground dá erro crítico em todas as páginas: o Plugin Check cria e apaga um `object-cache.php`, e o servidor ainda tenta carregá-lo. Não é o plugin; reinicie o servidor. `?wpat_test_dump=debuglog_early` lê o log mesmo com o site fora do ar.
