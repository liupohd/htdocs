# MistLand Site C04 — Banco de Login e Registro separado

## Decisão

**Uma única base `mistland_auth` para contas**, independente do banco de gameplay. O cadastro e o login continuam na mesma API PHP `/api/mistland/account.php`, porém utilizam exclusivamente a conexão a `mistland_auth`.

| Base | Dados |
| --- | --- |
| `mistland_auth` | `mistland_account`, `mistland_auth_session`, `mistland_auth_rate` |
| Banco do jogo (existente ou futuro) | Personagens, inventário, equipamentos, progressão, instâncias etc. |

O banco do jogo **não foi criado, renomeado, apagado ou alterado** neste checkpoint. A comunicação entre LoginServer e a identidade web ainda será implementada; não compartilhar senha em texto simples nem dar ao serviço do mundo acesso direto à base de contas.

## Implementação na main

- `sql/migrations/002_accounts.sql`: agora usa `CREATE DATABASE IF NOT EXISTS mistland_auth` e `USE mistland_auth`. Os mesmos três modelos de tabela de autenticação, sem DROP e sem alteração das tabelas de gameplay.
- `api/mistland/accounts.local.example.php`: DSN de exemplo atualizado para `dbname=mistland_auth`.
- `api/mistland/account.php`: só aceita variáveis de ambiente `MISTLAND_AUTH_DB_DSN`, `MISTLAND_AUTH_DB_USER`, `MISTLAND_AUTH_DB_PASSWORD` quando não há arquivo local. Após conectar, checa `SELECT DATABASE()` e bloqueia com HTTP 503/`auth_database_misconfigured` se for outro banco.
- O arquivo real `api/mistland/accounts.local.php` permanece ignorado pelo Git e **precisa ser atualizado manualmente**.

## Instalação no XAMPP

1. Pull na `main` de `liupohd/htdocs`.
2. Em phpMyAdmin, importe a versão atualizada de `sql/migrations/002_accounts.sql` (ou cole e execute o SQL). Confirme que a base `mistland_auth` contém as 3 tabelas.
3. No arquivo local `api/mistland/accounts.local.php`, altere **somente** o `dbname` do DSN para `mistland_auth`; mantenha usuário/senha válidos ou crie credencial SQL específica para essa base.
4. Confirme que Apache e MySQL estão iniciados e então teste Cadastro e Login na tela Unreal C39. Conta válida deve ser persistida em `mistland_auth.mistland_account`. Não há modificações a fazer no cliente Unreal.

Se o banco `mistland` antigo **já tem contas**: antes de usar a nova conexão em produção, faça um backup e planeje cópia de IDs/usuários/hashes para o novo schema. Não execute `DROP` nem `TRUNCATE` nas tabelas antigas. Este commit **não transfere nem elimina registros já cadastrados**; sem migração, contas antigas não aparecerão no novo banco.

## Separação de permissões

Dar ao login PHP um usuário MySQL com acesso somente a `mistland_auth` e privilégios operacionais necessários. O login do jogo deve validar sessões através de um protocolo seguro, em vez de consultar os hashes de senha diretamente de cada servidor do mundo.

## Limites

Este é um checkpoint de código/configuração no GitHub. Não altera o MySQL já instalado, pois não há acesso ao banco privado a partir do Git. Nenhum teste paralelo, branch ou recurso binário Unreal foi gerado. A compilação C39 e o fluxo local de contas dependem do ambiente do usuário.
