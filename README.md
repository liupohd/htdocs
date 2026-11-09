# MistLand Site — Web/API

**Checkpoint C01 — 2026-11-06: referencia original e integracao prevista.**

- Site, API e painel administrativo do novo MistLand.
- Integracao planejada com `MistLand_Server` para contas, autenticacao, administracao e dados do jogo.
- Referencia original (somente leitura): [MistLand_site no Drive](https://drive.google.com/drive/folders/1lNZt5LVW_LCDcNGboiV5j082x1jZ7Y1n), com `www/admin`, `www/gm`, `www/api`, `www/gw_api` e scripts SQL em `database`.
- Antes de reaproveitar scripts ou SQL, revisar compatibilidade, seguranca, dados sensiveis e integracao com o novo backend.

## Regras de desenvolvimento
- Trabalhar diretamente na branch `main` com commits usados como checkpoints.
- Implementar no projeto definitivo; nao criar projetos, branches ou sistemas de teste paralelos.
- Compilar e testar na maquina de desenvolvimento antes de declarar um sistema funcional.
- Preservar os projetos originais apenas como referencia, evitando importar dependencias Unity/Lua diretamente para Unreal sem adaptacao.
- Checkpoint documental: nao significa que integracao, compilacao ou gameplay estejam validados.

## Estado deste checkpoint
Repositorio web preparado; aplicacao e integracoes originais ainda nao foram migradas nem validadas.

## C02 — API real de manifestos para o Boot do cliente Unreal
A rota `/api/mistland/manifest.php?platform=windows` (ou `android`, `ios`) responde o manifesto `api/mistland/releases.json`, com tipo de plataforma, versões mínima/mais recente do aplicativo e conteúdo, e lista de arquivos. Retorna erro HTTP se o manifesto não existir/for inválido, em vez de simular sucesso.

**Uso local:** copiar/puxar os arquivos para `C:\\xampp\\htdocs`, ligar Apache e abrir `http://127.0.0.1/api/mistland/manifest.php?platform=windows`. A resposta deve incluir `"service":"mistland-updates"` e `"files":[]`.

**Primeira publicação:** versões de desenvolvimento `0.1.0`, conteúdo `0` e arquivos vazios. São dados de publicação iniciais, não significam que um patch foi baixado. Para liberar outra versão, publicar novo manifesto e os artefatos por HTTPS, com verificação de hash/assinatura e mecanismo de instalação antes de inserir arquivos.

**Produção:** servir esta API via HTTPS; manter release-manifest confiável e sem dados secretos. O cliente rejeita HTTP fora de localhost; builds Shipping exigem HTTPS. Não executar código remoto recebido do site antigo. Ainda não há downloads nem atualizações de executável no C02.

## C03 — Cadastro e login web persistente
[C03 — API de contas](docs/MISTLAND_C03_ACCOUNTS.md): POST JSON em `/api/mistland/account.php?action=register|login` com PDO/MySQL, hashes de senha, rate-limit e sessão web transitória. SQL em `sql/migrations/002_accounts.sql`; credenciais em arquivo local Git-ignorado. Ainda não é login autorizado no Game/WorldServer.

## C04 — Database própria para Login + Registro
[C04 — banco `mistland_auth` separado do gameplay](docs/MISTLAND_C04_DATABASE_AUTH_SEPARADA.md): migração `002_accounts.sql`, DSN PHP e validação do banco selecionado atualizados. Login e Registro continuam na mesma base, independente das tabelas de personagens e itens. Se houve contas anteriores em `mistland`, fazer backup/migração controlada; Git não executa SQL local.

## C05 — Login automático com refresh por 30 dias
[C05 — renovação de sessão e credencial rotativa](docs/MISTLAND_C05_AUTOLOGIN.md): o mesmo account.php aceita remember=true, refresh e logout; refresh é hash SHA-256 em nova tabela mistland_auth_refresh, rotacionado em transação. Migração incremental 003. Cliente deve proteger o token localmente, nunca a senha. Não concede acesso ao GameServer.

## C05 FIX — Mensagem específica para migration 003 ausente
Se o login com "Manter conectado" receber 503, a API informa `auth_migration_required` quando falta `mistland_auth_refresh`; regex do refresh token corrigida. Execute `sql/migrations/003_auth_refresh.sql` apenas se a tabela ainda não existir.

## C06 — API de personagens no banco do jogo
[C06 — list/create com sessao web real](docs/MISTLAND_C06_CHARACTERS.md): valida token web no mistland_auth e grava personagens no mistland, 4 slots livres + 3 VIP sob controle de backend. Exige migration do MistLand_Server/sql/migrations/002_characters.sql e arquivo local characters.local.php. WorldServer não autorizado por token web.

## C06 FIX — Diagnóstico específico da migração de personagens
[Diagnóstico para criação/lista após erro 503](docs/MISTLAND_C06_CHARACTERS.md): distingue configuração do banco do jogo, schema errado, conexão e ausência de tabelas. A API não cria contas/personagens fictícios e mantém transações/limites VIP.
