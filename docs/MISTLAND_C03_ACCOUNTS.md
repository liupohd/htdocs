# Site C03 — API real de cadastro e login de conta MistLand

## Contrato

- `POST /api/mistland/account.php?action=register`, JSON `{"username":"...", "email":"...", "password":"..."}`. Resposta `201 {"ok":true,"code":"registered"}` somente após INSERT em MySQL. Respostas 422/409/429/503 não significam cadastro realizado.
- `POST /api/mistland/account.php?action=login`, JSON `{"identifier":"usuario-ou-email","password":"..."}`. Resposta `200` com `code=authenticated`, `username`, `scope=web-account`, `session_token` temporário aleatório e `expires_in_seconds=3600`. Resposta 401 não distingue usuário inexistente de senha incorreta ou conta desabilitada.
- `session_token` é retornado uma vez, armazenado no DB somente como SHA-256 e expira em 1 hora. **Não serve para autorizar jogo, personagens, world server ou inventário** até o LoginServer verificar sessão e emitir autorização própria.
- Usa `PDO` com prepared statements, `password_hash/password_verify`, limites de tamanho e de tentativas por IP (12 tentativas por 15 minutos), headers sem cache. Password nunca é salva em texto simples.
- HTTP só para cliente na própria máquina (`REMOTE_ADDR` loopback). Para outras máquinas, TLS/HTTPS é obrigatório. Configure a terminação HTTPS corretamente se houver proxy.
- A conta exige username 3–24 caracteres ASCII (letras, números, underline), e-mail válido e senha de 8–72 bytes. Registro de e-mail/recuperação/validação, MFA, anti-bot distribuído e controles avançados ainda não foram implementados.
- Não copia o PHP antigo que recebia credenciais em query strings, nem código Lua de canais antigos.

## Instalar no XAMPP existente (sem criar projeto paralelo)

1. Git Pull no repositório `liupohd/htdocs`; confirmar que ele está publicado no diretório real servido pelo Apache. Manter a API C02 de atualização intacta.
2. No phpMyAdmin da instância MySQL/MariaDB que o site usa, importar `sql/migrations/002_accounts.sql`. O script cria **`mistland_auth`**, banco exclusivo para Login + Registro + sessões + controle de tentativas. Não cria nem modifica tabelas do banco de gameplay.
3. Copiar `api/mistland/accounts.local.example.php` para `api/mistland/accounts.local.php`; configurar usuário e senha **reais**, sem commitar o arquivo local. O `.gitignore` existente protege arquivos `*.local.php`. Alternativamente, usar as variáveis de ambiente exclusivas de autenticação `MISTLAND_AUTH_DB_DSN`, `MISTLAND_AUTH_DB_USER`, `MISTLAND_AUTH_DB_PASSWORD`. O DSN deve conter `dbname=mistland_auth`.
4. Iniciar Apache **e MySQL** no XAMPP. Verificar `pdo_mysql` na instalação PHP.
5. O endpoint é `POST`, não será possível testá-lo colando apenas a URL no navegador (GET retorna 405). O formulário C39 Unreal usa POST JSON quando a atualização de cliente estiver confirmada.

## Segurança / estágio

A migração SQL não é executada por um commit GitHub. Sem ela ou sem configurações reais do MySQL, a API retorna `503`. O site também não está automaticamente implantado em hospedagem externa: sincronizar diretório servido por Apache.

Este C03 implementa **registro/login web persistentes**, não e-mail verificado, recuperação de senha, logout, controle de sessões de jogo ou autenticação no C++ LoginServer. O endpoint não deve ser aberto a jogadores na internet antes de revisão operacional (TLS, rate-limit por proxy, SMTP e anti-abuso).

Não inclui suíte de testes, branches, senhas, dumps reais nem arquivos de dados gerados.

## C04 — Banco exclusivo de autenticação

O SQL e o exemplo da configuração foram corrigidos para utilizar `mistland_auth` no lugar de `mistland`. Login e Registro compartilham **um banco só**, diferente do banco usado ou planejado para personagens, inventário, instâncias e progressão.

O endpoint `account.php` valida com `SELECT DATABASE()` que sua conexão ativa aponta **exatamente** para `mistland_auth`; configuração antiga (`dbname=mistland`) devolve HTTP 503 com código `auth_database_misconfigured`, em vez de gravar dados de contas no banco de gameplay. Variáveis genéricas `MISTLAND_DB_*` deixam de ser consideradas nesse endpoint para evitar ligação acidental ao banco errado.

Se você ainda **não executou** a migração anterior, basta executar a versão atualizada de `sql/migrations/002_accounts.sql` e configurar `accounts.local.php` com `dbname=mistland_auth`.

Se você **já executou** a versão antiga no banco `mistland` e tem contas registradas, **não apague essas tabelas**. Primeiro faça backup, crie `mistland_auth` com a migração atual e transfira os registros da tabela `mistland_account` de forma controlada, preservando ID, username e o hash existente de senha; as sessões web anteriores devem ser expiradas/revinculadas conscientemente. Não há migração automática de dados entre bancos neste checkpoint porque não podemos presumir a situação do MySQL local. Após validar todos os dados e logins, a limpeza da origem pode ser decidida separadamente.

O usuário SQL da API deve ter privilégios **somente em `mistland_auth`** (SELECT, INSERT, UPDATE e DELETE necessários), não na base de gameplay. O usuário de administração aplica a migração SQL; não usar sua conta administrativa como credencial do PHP em produção.

O cliente Unreal C39 continua chamando a mesma API; a separação é interna ao site e **não requer alterar a Unreal ou o LoginServer C++**. O GitHub contém configuração e SQL, mas a mudança real no MySQL e no `accounts.local.php` exige aplicação na máquina do desenvolvedor.
