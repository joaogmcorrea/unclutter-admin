# Sessão 29 — 08/12/2026 — Revisão do WordPress.org e o nome Unclutter Admin

> **Resumo:** a revisão do diretório (e-mail de 08/12/2026 sobre o "Site Admin Toolkit" 1.0.0) pediu nome menos genérico e correções técnicas. O owner escolheu **Unclutter Admin** e pediu a troca em tudo — docs, arquivos, repositório e a pasta do projeto —, com migração para os sites que rodam o WP Admin Toolkit. Saiu a v1.2.0 (GitHub + diretório).

## Pontos da revisão e o que foi feito

- **Nome genérico.** O owner escolheu "Unclutter Admin", com slug `unclutter-admin` livre e sem plugin de nome parecido no diretório. Vale para as duas edições, não só a do diretório.
- **`<style>`/`<script>` soltos:**
  - Custom Interface e "Ocultar notices" viraram `wp_add_inline_style` num handle vazio, e o logo da admin bar foi para o inline do `admin-bar` do core (só sai com a barra).
  - `wpatSelectedItems` foi para `wp_add_inline_script('wpat-admin', …, 'before')`.
  - A tela própria do 2FA usa `wp_print_inline_script_tag`.
  - As linhas citadas do `class-utilities.php` eram comentários.
- **Sanitização:**
  - O Menu Editor não devolve mais `debug` com o payload cru.
  - `redirect_to` do 2FA passa por `wp_sanitize_redirect`, o cookie de dispositivo por `sanitize_text_field` (a regex e o HMAC continuam).
  - `REQUEST_URI` dos logs passa por `esc_url_raw`, que mantém os `%xx`.
  - As linhas inválidas devolvidas pela aba Segurança saem por `sanitize_text_field`.
- **Phoning home.** O HIBP veio ligado por padrão; agora o default é `false`, com aviso na tela e no readme. Sites que já salvaram a aba Segurança mantêm o valor gravado; quem nunca salvou passa a vir desligado.
- **Apagar o `uninstall.php` de outra cópia.** A defesa foi para `class-legacy-copy-guard.php`, que o `empacotar-wporg.sh` remove. Na edição do diretório, o aviso da tela de Plugins manda apagar a pasta pela hospedagem. O `is_copy` deixou o `WP_PLUGIN_DIR` (usa `get_plugins()`).
- **`set_time_limit`.** Saiu do "Remover tudo", que só apaga arquivos.

## Renomear sem perder os sites

- Arquivo principal `unclutter-admin.php`, pasta e text domain `unclutter-admin`, página `admin.php?page=unclutter-admin`. O prefixo `wpat_`/`WPAT_` ficou: trocar exigiria migrar options, tabela, metas e crons.
- Para o WordPress, o Unclutter Admin é outro plugin. Armadilhas e respostas:
  - **As duas cópias carregadas juntas davam fatal.** O WP Admin Toolkit declara `wpat_init()`, e o arquivo novo não declara nenhuma função dele (usa closure). Se o código já foi carregado pela antiga (`WPAT_VERSION` definido), o novo só registra a desativação da outra e sai.
  - **`wpat_retire_other_copies()` roda na ativação e no `admin_init`.** Desativa a outra cópia em modo silencioso: o hook de desativação da antiga desligaria crons e o bloco do `uploads/.htaccess` que a nova usa.
  - **O `uninstall.php` da 1.1.0 não reconhece o nome novo.** Excluir o WP Admin Toolkit apagaria tudo; o legacy guard impede (edição GitHub).
  - **O Menu Editor guarda o slug da página.** Ordem, renomes, ícones, `pai::filho`: migração única troca o token `wp-admin-toolkit` (flag `wpat_slug_migrated`).
  - **Link antigo.** `page=wp-admin-toolkit` redireciona no fim do `admin_menu`. No WordPress 7.2, a página desconhecida morre com 404 no hook novo `wp_admin_page_not_found`, antes do `admin_init` e do `admin_page_access_denied` (os dois primeiros lugares tentados).
  - **Marcador do `.htaccess`.** O antigo `# BEGIN WP Admin Toolkit` é reconhecido, removido e trocado ao regravar.
  - **Export de snippets.** Aceita `"plugin": "wp-admin-toolkit"`.
- O Plugin Check pediu o prefixo `wpat_` também na função global, que de início se chamava `unclutter_admin_…`.

## Testes

- **Playground `--migration`** (launch novo `wpat-playground-migration`): WP Admin Toolkit 1.1.0 ativo, com rename e ícone do próprio item no Menu Editor.
  - Ativar o Unclutter Admin desativou o antigo, e o item renomeado continuou ("Meu Toolkit" → `page=unclutter-admin`).
  - O link antigo redireciona com a aba.
  - Excluir o antigo manteve as options. O "não foi possível remover" vem do Playground, que não apaga a pasta montada.
- **Bloco do `.htaccess`:** testado por PHP CLI (troca, idempotência, bloco sem END intacto). No Playground o toggle não liga.
- **GitHub + WooCommerce:**
  - Os três estilos inline saem com os handles novos, e o logo também no front.
  - Todas as abas sem erro de console. O `debug.log` só tem o aviso de textdomain do próprio WooCommerce.
  - O "senhas vazadas" vem desligado, linha inválida volta limpa e JSON quebrado no Menu Editor dá erro sem eco.
- **Edição WordPress.org + Plugin Check:** sem achados depois de corrigir:
  - `phpcs:ignore` que não estavam na linha certa (o do `bump_login_failed` desde a Sessão 28);
  - as contagens do 2FA;
  - o `Tested up to` (7.2 é a atual).
- **Não testado ponta a ponta:** a tela própria do 2FA (mudança de uma linha).

## Ambiente

- O cache do Playground tinha um `7.2.zip` de 146 bytes (um 404): apagado. O Playground agora sobe o WordPress 7.2.

## Resposta ao e-mail da revisão (o owner envia, no mesmo fio)

```text
Hi,

Thanks for the review. Version 1.2.0 is uploaded and addresses all the points raised.

Please change the slug to: unclutter-admin (new display name: Unclutter Admin).

Clarification: the breached-password check (Have I Been Pwned) is now off by default and only runs after an administrator enables it. It sends only the first 5 characters of the password's SHA-1 hash (k-anonymity) and is documented under "External services" in the readme.

Thanks,
João
```
