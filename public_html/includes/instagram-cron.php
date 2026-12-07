<?php
/**
 * Atualiza as últimas publicações do Instagram (e renova o token quando precisar).
 * Rodar UMA vez por dia pela tarefa agendada do cPanel (Cron Jobs), por exemplo às 6h:
 *
 *   0 6 * * *  php /home/USUARIO/public_html/includes/instagram-cron.php >/dev/null 2>&1
 *
 * Só roda pela linha de comando; pela web a pasta includes/ é bloqueada pelo .htaccess.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/bootstrap.php';
require __DIR__ . '/instagram.php';

$r = instagram_atualizar(3);
echo date('Y-m-d H:i') . ' ' . ($r['ok'] ? 'OK ' : 'ERRO ') . $r['mensagem'] . PHP_EOL;
exit($r['ok'] ? 0 : 1);
