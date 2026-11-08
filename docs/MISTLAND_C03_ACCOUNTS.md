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
2. No phpMyAdmin da instância MySQL/MariaDB que o site usa, importar `sql/migrations/002_accounts.sql`. O script cria o schema `mistland` quando necessário e adiciona 3 tabelas sem excluir nenhuma outra.
3. Copiar `api/mistland/accounts.local.example.php` para `api/mistland/accounts.local.php`; configurar usuário e senha **reais**, sem commitar o arquivo local. O `.gitignore` existente protege arquivos `*.local.php`. Alternativamente, usar as variáveis de ambiente de servidor `MISTLAND_DB_DSN`, `MISTLAND_DB_USER`, `MISTLAND_DB_PASSWORD`.
4. Iniciar Apache **e MySQL** no XAMPP. Verificar `pdo_mysql` na instalação PHP.
5. O endpoint é `POST`, não será possível testá-lo colando apenas a URL no navegador (GET retorna 405). O formulário C39 Unreal usa POST JSON quando a atualização de cliente estiver confirmada.

## Segurança / estágio

A migração SQL não é executada por um commit GitHub. Sem ela ou sem configurações reais do MySQL, a API retorna `503`. O site também não está automaticamente implantado em hospedagem externa: sincronizar diretório servido por Apache.

Este C03 implementa **registro/login web persistentes**, não e-mail verificado, recuperação de senha, logout, controle de sessões de jogo ou autenticação no C++ LoginServer. O endpoint não deve ser aberto a jogadores na internet antes de revisão operacional (TLS, rate-limit por proxy, SMTP e anti-abuso).

Não inclui suíte de testes, branches, senhas, dumps reais nem arquivos de dados gerados.
