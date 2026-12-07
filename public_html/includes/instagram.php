<?php
/**
 * Últimas publicações do Instagram exibidas na Home.
 *
 * Ordem de prioridade das publicações:
 *  1. Instagram API (Instagram Login): busca as últimas publicações de @ars.iluminacao.
 *     Atualiza uma vez por dia (instagram_ttl) pela tarefa agendada do cPanel
 *     (includes/instagram-cron.php) ou, se ela não rodar, na primeira visita após o prazo.
 *     O token de longa duração (60 dias) é renovado sozinho a cada 7 dias e guardado em
 *     private/cache/instagram-token.json.
 *  2. Links colados no painel /admin/instagram.php (sem token).
 *  3. ARS_INSTAGRAM_FALLBACK em includes/site.php.
 *
 * Cada publicação: ['permalink' => 'https://www.instagram.com/reel/…/', 'caption' => '…'].
 * O token fica só no servidor e nunca vai para o HTML.
 */
declare(strict_types=1);

const IG_RENOVAR_TOKEN_APOS = 7 * 86400; // dias entre renovações do token (vale 60 dias)
const IG_ESPERA_APOS_FALHA = 3600;        // após uma falha, a Home só tenta a API de novo depois de 1 hora

function ig_cache_file(string $nome): string
{
    return ars_private_path('cache') . '/' . $nome;
}

function ig_read_json(string $file): ?array
{
    if (!is_file($file)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($file), true);
    return is_array($data) ? $data : null;
}

function ig_write_json(string $file, array $data): void
{
    @file_put_contents($file, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod($file, 0600);
}

/** GET na Graph API do Instagram. Retorna [status, corpo decodificado]. */
function ig_get(string $url): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5, CURLOPT_CONNECTTIMEOUT => 3]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $json = is_string($body) ? json_decode($body, true) : null;
    return [$status, is_array($json) ? $json : []];
}

/** Token em uso: o renovado (cache) tem prioridade sobre o do config.php. */
function ig_token(): array
{
    $saved = ig_read_json(ig_cache_file('instagram-token.json'));
    $config = trim((string) ars_config()['instagram_token']);
    // Se o token do config.php mudou (token novo colado), ele substitui o renovado.
    if ($saved && ($saved['origem'] ?? '') === hash('sha256', $config) && !empty($saved['token'])) {
        return $saved;
    }
    return $config === '' ? [] : ['token' => $config, 'origem' => hash('sha256', $config), 'renovado_em' => 0, 'expira_em' => 0];
}

/** Renova o token de longa duração se a última renovação tiver mais de 7 dias. */
function ig_refresh_token(array $t, bool $force = false): array
{
    if (empty($t['token']) || (!$force && time() - (int) ($t['renovado_em'] ?? 0) < IG_RENOVAR_TOKEN_APOS)) {
        return $t;
    }
    [$status, $json] = ig_get('https://graph.instagram.com/refresh_access_token?' . http_build_query([
        'grant_type' => 'ig_refresh_token', 'access_token' => $t['token'],
    ]));
    if ($status === 200 && !empty($json['access_token'])) {
        $t['token'] = (string) $json['access_token'];
        $t['renovado_em'] = time();
        $t['expira_em'] = time() + (int) ($json['expires_in'] ?? 5184000);
        ig_write_json(ig_cache_file('instagram-token.json'), $t);
    } else {
        // Token com menos de 24 h não pode ser renovado: tenta de novo no próximo ciclo.
        error_log('[ars] Renovação do token do Instagram falhou (HTTP ' . $status . ')');
    }
    return $t;
}

/**
 * Busca as últimas publicações na API e grava o cache.
 * Retorna ['ok' => bool, 'mensagem' => string, 'posts' => array].
 */
function instagram_atualizar(int $limit = 3): array
{
    $t = ig_token();
    if (empty($t['token'])) {
        return ['ok' => false, 'mensagem' => 'Sem token da Instagram API no config.php.', 'posts' => []];
    }
    $t = ig_refresh_token($t);
    [$status, $json] = ig_get('https://graph.instagram.com/me/media?' . http_build_query([
        'fields'       => 'id,caption,media_type,permalink,timestamp',
        'limit'        => $limit,
        'access_token' => $t['token'],
    ]));
    if ($status !== 200) {
        $erro = (string) ($json['error']['message'] ?? 'sem resposta');
        error_log('[ars] Instagram API respondeu ' . $status . ': ' . $erro);
        ig_write_json(ig_cache_file('instagram-falha.json'), ['em' => time(), 'mensagem' => $status . ': ' . $erro]);
        return ['ok' => false, 'mensagem' => 'A Instagram API respondeu ' . $status . ': ' . $erro, 'posts' => []];
    }
    $posts = [];
    foreach ($json['data'] ?? [] as $m) {
        $link = (string) ($m['permalink'] ?? '');
        if (!preg_match('#^https://www\.instagram\.com/(p|reel|tv)/[A-Za-z0-9_-]+/?$#', $link)) {
            continue;
        }
        $posts[] = [
            'permalink' => rtrim($link, '/') . '/',
            'caption'   => excerpt((string) ($m['caption'] ?? '')),
            'data'      => (string) ($m['timestamp'] ?? ''),
        ];
    }
    $posts = array_slice($posts, 0, $limit);
    if (!$posts) {
        return ['ok' => false, 'mensagem' => 'A API não devolveu publicações.', 'posts' => []];
    }
    ig_write_json(ig_cache_file('instagram.json'), ['atualizado_em' => time(), 'posts' => $posts]);
    @unlink(ig_cache_file('instagram-falha.json'));
    return ['ok' => true, 'mensagem' => count($posts) . ' publicações atualizadas.', 'posts' => $posts];
}

/** Publicações para a Home: API (com cache diário) → links do painel → lista fixa. */
function instagram_posts(int $limit = 3): array
{
    $cache = ig_read_json(ig_cache_file('instagram.json'));
    $ttl = max(3600, (int) ars_config()['instagram_ttl']);
    $vencido = !$cache || time() - (int) ($cache['atualizado_em'] ?? 0) >= $ttl;
    $falha = ig_read_json(ig_cache_file('instagram-falha.json'));
    $esperando = $falha && time() - (int) ($falha['em'] ?? 0) < IG_ESPERA_APOS_FALHA;
    if ($vencido && !$esperando && !empty(ig_token()['token'])) {
        $r = instagram_atualizar($limit);
        if ($r['ok']) {
            return $r['posts'];
        }
        // Falha momentânea: mantém o último resultado bom.
    }
    if (!empty($cache['posts'])) {
        return array_slice($cache['posts'], 0, $limit);
    }
    $manual = ig_read_json(ig_cache_file('instagram-manual.json'));
    if (!empty($manual['posts'])) {
        return array_slice($manual['posts'], 0, $limit);
    }
    return array_slice(ARS_INSTAGRAM_FALLBACK, 0, $limit);
}

/** Situação para o painel: de onde vêm as publicações e quando foram atualizadas. */
function instagram_status(): array
{
    $t = ig_token();
    $cache = ig_read_json(ig_cache_file('instagram.json'));
    $manual = ig_read_json(ig_cache_file('instagram-manual.json'));
    $falha = ig_read_json(ig_cache_file('instagram-falha.json'));
    return [
        'falha'         => $falha ? date('d/m/Y H:i', (int) $falha['em']) . ' · ' . ($falha['mensagem'] ?? '') : '',
        'tem_token'     => !empty($t['token']),
        'token_expira'  => (int) ($t['expira_em'] ?? 0),
        'atualizado_em' => (int) ($cache['atualizado_em'] ?? 0),
        'manual_em'     => (int) ($manual['atualizado_em'] ?? 0),
        'fonte'         => !empty($t['token']) && !empty($cache['posts']) ? 'api' : (!empty($manual['posts']) ? 'manual' : 'fixa'),
    ];
}

function excerpt(string $text, int $max = 140): string
{
    $line = trim((string) preg_replace('/\s+/u', ' ', $text));
    return mb_strlen($line) > $max ? rtrim(mb_substr($line, 0, $max)) . '…' : $line;
}
