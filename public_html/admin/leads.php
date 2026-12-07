<?php
/** Exportação dos contatos em CSV (abre no Excel). Protegida por usuário e senha da configuração privada. */
declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';

require dirname(__DIR__) . '/includes/admin-auth.php';
admin_require_auth('Contatos ARS');

$file = ars_private_dir() . '/leads/leads.jsonl';
$rows = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];

function csv_cell(mixed $value): string
{
    $s = (string) ($value ?? '');
    if ($s !== '' && str_contains("=+-@\t\r", $s[0])) {
        $s = "'" . $s; // evita fórmulas ao abrir no Excel
    }
    return '"' . str_replace('"', '""', $s) . '"';
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="contatos-ars-' . date('Y-m-d') . '.csv"');
echo "\xEF\xBB\xBF" . implode(';', ['data', 'origem', 'nome', 'whatsapp', 'email', 'empresa', 'cnpj', 'cidade', 'uf', 'perfil', 'mensagem', 'consentimento']) . "\r\n";
foreach ($rows as $line) {
    $l = json_decode($line, true);
    if (!is_array($l)) {
        continue;
    }
    echo implode(';', array_map('csv_cell', [
        $l['criadoEm'] ?? '', $l['origem'] ?? '', $l['nome'] ?? '', $l['whatsapp'] ?? '',
        $l['email'] ?? '', $l['empresa'] ?? '', $l['cnpj'] ?? '', $l['cidade'] ?? '', $l['uf'] ?? '',
        $l['perfil'] ?? '', $l['mensagem'] ?? '', $l['consentimento']['em'] ?? '',
    ])) . "\r\n";
}
