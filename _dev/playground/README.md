# WordPress de teste local (Playground)

Ambiente para testar o plugin num WordPress real, sem servidor nem banco instalados.

## Subir

```bash
bash _dev/playground/start.sh
```

Ou, no Claude Code, pelo `.claude/launch.json` → `wpat-playground`. O site abre em `http://127.0.0.1:9400`.

**Com WooCommerce** (para o Menu Editor): `bash _dev/playground/start.sh --woo` (launch `wpat-playground-woo`). Usa o `blueprint-woo.json` (instala o WooCommerce) e monta `mu/wpat-test-badges.php`, que cria dois menus com badge aninhado ("Pedidos Teste" 27 e "Avisos Teste" 3) e um com ícone SVG de fill branco ("SVG Teste"). A primeira subida baixa o WooCommerce e demora mais.

**Imagens da página do plugin:** `bash _dev/playground/start.sh --screenshots` (launch `wpat-playground-screenshots`): edição do diretório (sem Snippets) com o WooCommerce e sem menus de teste.

**Migração do nome antigo:** `bash _dev/playground/start.sh --migration` (launch `wpat-playground-migration`). Monta o WP Admin Toolkit 1.1.0 (da tag `v1.1.0`) ativo em `plugins/wp-admin-toolkit/` e o Unclutter Admin inativo — ativar o novo deve desativar o antigo e manter as configurações; excluir o antigo não pode apagá-las. Com `--migration-wporg` (launch `wpat-playground-migration-wporg`) sobe a edição do diretório: ela não desativa o antigo, mostra o aviso com o botão "Desativar".

- **Site efêmero:** cada start é um WordPress zerado (WP mais recente, PHP 8.3, SQLite).
- **Plugin montado a partir de uma cópia** de `files/` em `~/Library/Caches/wpat-playground/plugin` — nunca da pasta real (excluir o plugin no WP de teste apagaria o código-fonte). Rode o start de novo para pegar alterações.
- **Requisitos:** Node em `~/.local/node`, PHP com GD (só para gerar as imagens de teste) e Python 3. O Playground CLI (versão fixa 3.1.59) é baixado pelo `npx` na primeira vez.

## Helper de teste (`mu/wpat-test-helper.php`)

Só responde em `127.0.0.1:9400` / `localhost:9400`.

- `/?wpat_test_as=admin&to=/wp-admin/` — entra como qualquer usuário, sem senha. Use `127.0.0.1:9400`, não `localhost`: o cookie de `localhost` não vai nas chamadas AJAX (o `siteurl` é `127.0.0.1`) e as telas do plugin respondem 403.
- `/?wpat_test_dump=<ação>` — `option&name=`, `post&id=`, `snippets`, `logs&type=`, `att&id=`, `ls&p=`, `debuglog`, `debuglog_early` (lê o log mesmo com o site fora do ar; depois do Plugin Check o Playground quebra por causa do `object-cache.php` que ele apaga: reinicie), `can&cap=`, `set_restrict` / `reset_restrict`, `mkusers` (cria `tfa_admin` e `tfa_editor` com a senha de teste definida no helper), `usermeta&u=`, `htaccess`, `cron`, `mail`, `warn`, `locale&val=pt_BR` (interface em português; sem `val`, inglês).

## Imagens de teste (`testimg/`)

`gen.php` + `mk.py` geram em `~/Library/Caches/wpat-playground/testimg` (servidas em `/wp-content/wpat-testimg/`): foto 3000×2000 com GPS/XMP/comentário, foto com EXIF Orientation 6, PNG, `logo-teste.png`, JPG de 1 KB, GIF estático e GIF animado.
