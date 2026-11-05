# CHANGELOG — entrada integral da v0.9.0

> A entrada do `_docs/CHANGELOG.md` foi condensada para o orçamento de ~1 KB por versão. Esta é a versão completa. Contratos e fluxos: `_docs/SCRIPTS-LOGIC.md`; decisões e armadilhas: Sessão 22.

## [0.9.0] - 05/11/2026

> Pacote de segurança inspirado na análise do Wordfence 9.0.2 (só as ideias essenciais, reimplementadas — nenhum código copiado). Testado de ponta a ponta no WordPress Playground (login real, 2FA real) em 05/11/2026.

### Adicionado
- **Nova aba "Segurança" (módulo `WPAT_Security`):**
  - **Proteção contra força bruta:** bloqueio temporário do IP após N falhas em X minutos (padrão 10 em 30 min → 60 min), contando login, "esqueci a senha", XML-RPC, senhas de aplicativo e códigos 2FA; usuários proibidos (`admin`, `administrator`, `root` — bloqueiam na hora, só se não existirem no site); lista de IPs/CIDR nunca bloqueados; origem do IP configurável (REMOTE_ADDR, Cloudflare, X-Forwarded-For, X-Real-IP) mostrando o valor detectado; lista de bloqueios com "Desbloquear"/"Limpar todos". Bloqueia só o login — o site segue navegável.
  - **Exposição de dados:** mensagem genérica de erro no login (não revela se o usuário existe); bloqueio da descoberta de usuários (`/?author=N`, REST `/wp/v2/users` para anônimos, autor no oEmbed, sitemap de usuários); desligar XML-RPC (com aviso de Jetpack); desligar senhas de aplicativo.
  - **Arquivos:** bloqueio de execução de PHP em `uploads` via bloco marcado no `.htaccess` (Apache/LiteSpeed; regra equivalente exibida para Nginx); verificação diária de integridade do núcleo pela API oficial de checksums do WordPress.org (arquivos alterados, ausentes e `.php` desconhecidos em `wp-admin`/`wp-includes`), com "Verificar agora".
  - **Senhas:** senha forte obrigatória (12+ caracteres, sem palavras óbvias/sequências/repetições, 3 de 4 classes) para quem publica; bloqueio de senhas vazadas via Have I Been Pwned (anonimato k — só 5 caracteres do hash saem do servidor; falha aberta sem rede) para administradores, e aviso no painel se a senha atual de um admin aparecer em vazamentos.
  - **Alertas por e-mail:** IP bloqueado, login de administrador (opcional, só IP novo) e problemas de integridade; destinatários configuráveis; e-mail de teste.
- **Autenticação em duas etapas (módulo `WPAT_Two_Factor`):** app autenticador (TOTP RFC 6238, ±30 s, sem reuso do mesmo código); segredo cifrado no banco (libsodium, ou AES-256-GCM); 10 códigos de recuperação de uso único; "Lembrar este dispositivo" (padrão 30 dias); 2FA obrigatório por função com dias de carência — depois disso o cadastro do app é exigido na própria tela de login; redefinição pelo admin no perfil do usuário; coluna "2FA" na lista de usuários; XML-RPC recusa login por senha para quem tem 2FA; constante `WPAT_DISABLE_2FA` para emergência. QR code gerado por código próprio (sem biblioteca), validado com o leitor nativo do navegador.
- Rótulos dos novos eventos de segurança/2FA na aba Logs; `wpat_security` e `wpat_2fa` monitoradas no log de configurações.
- **Ambiente de teste permanente** em `_dev/playground/` (fora do pacote do plugin).

### Corrigido
- **URL de login customizada (Utilities) carregava o `wp-login.php` cedo demais** (no `plugins_loaded`, antes do `init`): telas de login que enfileiram scripts davam erro fatal (`AUTOSAVE_INTERVAL` indefinida), traduções eram carregadas antes da hora e módulos criados depois do Utilities não registravam seus hooks de login. Agora o slug é identificado cedo, mas o `wp-login.php` só é carregado no `wp_loaded` (com as variáveis globais que ele espera), como fazem os plugins consagrados de URL de login.

---
