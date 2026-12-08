<?php
/**
 * Modelo de credenciais para admin-fotos.php.
 * Copie este arquivo para admin-fotos-auth.php no servidor (não versionar a senha real).
 * Gere o hash com: php -r "echo password_hash('SUA_SENHA_FORTE', PASSWORD_BCRYPT) . PHP_EOL;"
 */
if (!defined('SUPPORT_ADMIN')) {
    http_response_code(403);
    exit('Acesso negado.');
}

return [
    'user' => 'support',
    'hash' => 'COLE_AQUI_O_HASH_BCRYPT_GERADO_COM_PASSWORD_HASH',
];
