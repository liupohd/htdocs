# MistLand Site C05 — login automático com renovação, sem guardar senha

A API original `api/mistland/account.php` continua sendo a mesma, usando somente o banco `mistland_auth`. Não criamos serviço paralelo. O banco de gameplay permanece isolado.

## Contrato

- Login normal: POST `?action=login` com `identifier`, `password` e `remember: true|false`. Se a senha estiver correta e `remember=true`, HTTP 200 retorna os campos web `username`, `scope=web-account`, `session_token`, `expires_in_seconds=3600`, mais `refresh_token` (64 hex) e `refresh_expires_in_seconds=2592000` (30 dias).
- Auto login: POST `?action=refresh` com JSON `{"refresh_token":"..."}`. Se a credencial de 30 dias for válida, responde HTTP 200 com uma sessão web nova e **uma nova credencial refresh**. A credencial anterior é excluída na mesma transação e protegida por `SELECT FOR UPDATE`. Se expirada ou inválida: HTTP 401 `invalid_refresh`.
- Logout: POST `?action=logout` com JSON `{"refresh_token":"..."}`; remove a credencial específica (idempotente). Quando o site estiver offline, o cliente também apaga a credencial local; a expiração continua sendo uma proteção remota.
- Tokens de refresh são guardados no MySQL **somente como SHA-256**; os valores em texto bruto são emitidos ao cliente uma única vez. O cliente Windows C42 usa o Gerenciador de Credenciais do usuário, em vez de gravar senha/refresh em `Game.ini`, logs ou `Saved`.
- Uso de `https://` externo é obrigatório; `http://127.0.0.1` é exceção local para desenvolvimento. Não usar servidores de produção em HTTP.
- A sessão com `scope=web-account` ainda **não** dá autorização para entrar no Unreal Dedicated World, nem lista de personagens. O LoginServer nativo precisa validar e fazer handoff protegido antes de autorizar gameplay.

## Como ativar sem apagar contas existentes

1. Pull na main de `liupohd/htdocs`.
2. phpMyAdmin / MySQL: **execute somente a nova migração `sql/migrations/003_auth_refresh.sql`**. Ela cria a nova tabela dentro de `mistland_auth` e não altera as contas, a tabela de sessão existente ou qualquer dado de gameplay.
3. Confirme que `api/mistland/accounts.local.php` usa `dbname=mistland_auth`. Apache + MySQL precisam estar ativos.
4. Pull do cliente C42, compilar Unreal 5.8, autenticar uma vez com opção Manter conectado marcada. Em seguida encerrar e abrir o jogo: depois da atualização, a API `refresh` recupera a conta automaticamente.
5. Para trocar de conta, desmarcar Manter conectado antes de entrar ou usar Sair/Trocar conta na interface de seleção; a credencial anterior precisa ser removida.
6. Falha de rede e HTTP 503 não significam credencial inválida: cliente mantém a credencial no Windows para tentar na próxima abertura. HTTP 401 com `invalid_refresh` permite limpar a credencial local e mostrar login manual.

## Segurança operacional e limitações

O refresh dura até 30 dias desde o uso mais recente, renovado a cada uso. Use HTTPS com certificado válido em produção, monitore tentativas e limpeza de tokens expirados; a política anti-abuso do C03 continua valendo. Uma credencial roubada pode ser usada por um atacante enquanto válida — o Windows Credential Manager reduz o risco no PC local, mas não elimina outros riscos. Não copiar tokens ou senhas para logs.

Migração SQL exige aplicação manual no seu MySQL local; o GitHub sozinho não aplica o banco. O código ainda requer compilação e validação no ambiente real.

## C05 FIX — Diagnóstico para login com "Manter conectado"

Quando `remember=true`, a tabela `mistland_auth_refresh` deve existir. Se faltar, o site devolve HTTP 503 com `{"ok":false,"code":"auth_migration_required"}`, sem expor SQL, e antes de criar uma nova sessão web. Para resolver: importar **somente `sql/migrations/003_auth_refresh.sql`** na instalação MySQL da máquina. Não apagar nenhuma tabela já existente.

Corrigida também a expressão de validação de refresh tokens para `/^[a-f0-9]{64}$/D`. A versão anterior tinha barras duplicadas e poderia rejeitar credenciais geradas corretamente, causando falha no login automático. O contrato de credenciais e o prazo de 30 dias permanecem inalterados.

Diagnóstico: no cliente Unreal, desmarcar `Manter conectado` e testar login. Se autenticar desmarcado e retornar 503 marcado, conferir primeiro a migração 003. Se falhar com ambos, conferir `accounts.local.php`, MySQL/Apache e o log PHP. Não executar `DROP` nem reinstalar o banco inteiro.

Revisão estática e publicação GitHub não substituem o teste em XAMPP/Unreal local.
