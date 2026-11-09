# MistLand Site — C06: API de personagem real ligada à sessão da conta

## Separação das bases

- `mistland_auth`: `accounts.local.php`, tokens de sessão, contas, senhas e login automático. Nunca gravar personagens neste banco.
- `mistland`: `characters.local.php`, personagens, slots VIP do gameplay e futuramente itens/equipamentos. O SQL das tabelas está **no repositório MistLand_Server**, arquivo `sql/migrations/002_characters.sql`.

São duas conexões PHP diferentes e configuráveis, cada uma rejeitando DSN que aponta para um banco diferente do previsto. O PHP identifica o `account_id` exclusivamente com a sessão web válida, nunca com um campo arbitrário do cliente.

## API

`POST /api/mistland/character.php?action=list`, JSON `{"session_token":"64-hex"}`:
- HTTP 200: `{"ok":true,"code":"characters","free_slots":4,"vip_slots_unlocked":0,"characters":[...]}` (o VIP pode ser 0..3 se houver concessão já feita na tabela).
- HTTP 401: sessão inválida/expirada.
- HTTP 503: configuração/DB indisponível.

`POST /api/mistland/character.php?action=create`, JSON `{"session_token":"64-hex","slot":0,"name":"HeroiTeste","class_id":0,"body_type":1}`:
- HTTP 201: `{"ok":true,"code":"created","character":{"role_id":"...","slot":0,"name":"...","class_id":0,"body_type":1,"level":1}}`.
- Nome de 3 a 24 caracteres ASCII (inicia com letra, depois alfanuméricos e underscore); classe 0-4, corpo 0-1; os tipos são validados no servidor.
- O jogador tem direito a 4 slots normais e somente a VIPs previamente concedidos. O cliente não pode conceder privilégios. Transaction InnoDB e UNIQUE por conta/slot/nome impedem duplicação e race.
- HTTP 403: slot VIP bloqueado; 409: slot/nome ocupado; 422: entrada inválida.

O bearer nunca vai na URL. HTTP é permitido apenas em loopback durante o desenvolvimento; acesso remoto requer HTTPS. Não abrir esta API à internet antes de endurecer controles de abuso, rastreamento de sessões, autorização LoginServer e revisão operacional.

## Instalação

1. Pull de `MistLand_Server`, `htdocs` e `MistLand_Client`.
2. Importar **`MistLand_Server/sql/migrations/002_characters.sql`** pelo phpMyAdmin no MySQL. Não repetir a migração `002_accounts.sql` do banco auth por engano.
3. Copiar `htdocs/api/mistland/characters.local.example.php` para `characters.local.php` na mesma pasta; configurar o DB do jogo **`mistland`**, usuário e senha próprios. A conexão `accounts.local.php` continua apontando para `mistland_auth`.
4. Apache + MySQL ativos. A UI do cliente consulta a lista e cria o primeiro personagem de teste no banco do jogo.

## Segurança / escopo

`list/create` têm validação de sessão web no servidor e persistência real; contudo **não são uma autorização de entrada no WorldServer**. Até integrar `LoginServer` com a identidade web, o botão de entrar no mundo é visível **somente em build não-Shipping**, usando Manny para desenvolvimento. Em Shipping, ninguém entra no mundo por esse atalho.

O banco `mistland` pode já conter os inventários atuais, que são preservados. O PHP não altera servidores C++, não executa SQL automaticamente e não publica credenciais.

## C06 FIX — Criação de personagem visível após erro na lista

O cliente mostrou a seleção com os quatro slots cinza após um 503: isto **não significa que os slots estão ocupados**, mas que o PHP não conseguiu consultar `mistland`. A API diferencia agora:

- `game_database_not_configured`: criar/configurar `api/mistland/characters.local.php` com `dbname=mistland`;
- `game_database_wrong_schema`: a conexão aponta para outro banco, como `mistland_auth`;
- `game_database_connection_failed`: falha de conexão/autorização MySQL do banco `mistland`;
- `character_migration_required`: importar `MistLand_Server/sql/migrations/002_characters.sql` no MySQL;
- `auth_database_not_configured`/`auth_database_wrong_schema`: conferir `accounts.local.php` (identidade continua separada).

A consulta prévia verifica os dois modelos de tabela **sem realizar alterações**; não executa `CREATE`, `DROP` ou seed de personagem. A criação continua validada pelo token web e pelas regras/índices do banco e pode ser tentada mesmo que uma listagem anterior tenha falhado, porque o banco é o responsável final por garantir que o slot esteja livre. Um 503 nunca pode ser tratado como criação bem-sucedida.

Na tela do cliente há o botão de carregar novamente e os slots gratuitos podem abrir o formulário de criação; os VIP permanecem bloqueados pelo servidor. O arquivo SQL original não foi alterado nem executado remotamente.
