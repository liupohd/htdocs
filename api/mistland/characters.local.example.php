<?php
// Copy to characters.local.php (git-ignored) and configure a restricted user.
// Separate from the credentials used for mistland_auth.
return [
    'dsn' => 'mysql:host=127.0.0.1;port=3306;dbname=mistland;charset=utf8mb4',
    'user' => 'USUARIO_DO_BANCO_DE_JOGO',
    'password' => 'SENHA_DO_BANCO_DE_JOGO',
];
