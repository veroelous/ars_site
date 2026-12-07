<?php
/** Acesso às páginas /admin/ por HTTP Basic, com usuário e hash de senha da configuração privada. */
declare(strict_types=1);

function admin_require_auth(string $realm): void
{
    header('X-Robots-Tag: noindex');
    header('Cache-Control: no-store');
    $config = ars_config();
    if ($config['admin_user'] === '' || $config['admin_pass_hash'] === '') {
        http_response_code(404);
        exit('Não encontrado.');
    }
    // Em alguns servidores o cabeçalho chega por HTTP_AUTHORIZATION.
    $user = $_SERVER['PHP_AUTH_USER'] ?? '';
    $pass = $_SERVER['PHP_AUTH_PW'] ?? '';
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    if ($user === '' && str_starts_with($auth, 'Basic ')) {
        [$user, $pass] = array_pad(explode(':', (string) base64_decode(substr($auth, 6)), 2), 2, '');
    }
    if (!hash_equals((string) $config['admin_user'], (string) $user) || !password_verify((string) $pass, (string) $config['admin_pass_hash'])) {
        usleep(500000);
        header('WWW-Authenticate: Basic realm="' . $realm . '", charset="UTF-8"');
        http_response_code(401);
        exit('Autenticação necessária.');
    }
}
