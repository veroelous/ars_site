<?php
/**
 * Painel do Instagram da Home (protegido como /admin/leads.php).
 * - "Atualizar agora": busca as últimas publicações na Instagram API (com token).
 * - Sem token: permite colar os links das 3 publicações que devem aparecer no site.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/includes/bootstrap.php';
require dirname(__DIR__) . '/includes/admin-auth.php';
require dirname(__DIR__) . '/includes/leads.php';
require dirname(__DIR__) . '/includes/instagram.php';

admin_require_auth('Painel ARS');

$msg = '';
$ok = true;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Exige Origin/Referer do próprio site (same_origin() sozinho aceita envio sem cabeçalho).
    if (($_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '') === '' || !same_origin()) {
        http_response_code(403);
        exit('Origem inválida.');
    }
    if (($_POST['acao'] ?? '') === 'atualizar') {
        $r = instagram_atualizar(3);
        [$ok, $msg] = [$r['ok'], $r['mensagem']];
    } elseif (($_POST['acao'] ?? '') === 'manual') {
        $posts = [];
        foreach ((array) ($_POST['link'] ?? []) as $i => $link) {
            $link = trim((string) $link);
            if ($link === '') {
                continue;
            }
            // Aceita https://www.instagram.com/p|reel|tv/CODIGO/ (com ou sem parâmetros no fim).
            if (!preg_match('#^https://(www\.)?instagram\.com/(p|reel|tv)/([A-Za-z0-9_-]+)#', $link, $m)) {
                $ok = false;
                $msg = 'Link inválido: ' . $link;
                break;
            }
            $posts[] = [
                'permalink' => 'https://www.instagram.com/' . $m[2] . '/' . $m[3] . '/',
                'caption'   => excerpt(clean_line($_POST['legenda'][$i] ?? '', 200)),
            ];
        }
        if ($ok && $posts) {
            ig_write_json(ig_cache_file('instagram-manual.json'), ['atualizado_em' => time(), 'posts' => array_slice($posts, 0, 3)]);
            $msg = 'Links salvos. A Home já mostra as novas publicações.';
        } elseif ($ok) {
            $ok = false;
            $msg = 'Cole pelo menos um link.';
        }
    }
}

$st = instagram_status();
$atuais = instagram_posts(3);
$fonte = ['api' => 'Instagram API (automático, todo dia)', 'manual' => 'links colados neste painel', 'fixa' => 'lista fixa do site'][$st['fonte']];
$quando = static fn(int $t): string => $t ? date('d/m/Y H:i', $t) : '—';
?><!doctype html>
<html lang="pt-BR">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Instagram da Home | Painel ARS</title>
<style>
  body { margin: 0; font: 15px/1.5 system-ui, sans-serif; color: #17174b; background: #f7f7fb; }
  main { max-width: 760px; margin: 0 auto; padding: 32px 16px; }
  section { background: #fff; border: 1px solid #e7e7f0; border-radius: 14px; padding: 20px; margin: 0 0 20px; }
  h1 { font-size: 24px; } h2 { font-size: 18px; margin-top: 0; }
  dl { display: grid; grid-template-columns: max-content 1fr; gap: 6px 16px; margin: 0; } dt { color: #666b86; }
  label { display: block; font-weight: 600; margin: 12px 0 4px; }
  input { width: 100%; box-sizing: border-box; padding: 10px; border: 1px solid #d5d5e3; border-radius: 8px; font: inherit; }
  button { margin-top: 14px; padding: 10px 18px; border: 0; border-radius: 999px; background: #ef6b32; color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
  .msg { padding: 12px 16px; border-radius: 10px; } .msg--ok { background: #e6f6ec; } .msg--erro { background: #fdeaea; }
  ol { padding-left: 20px; } li { margin: 4px 0; word-break: break-all; } .nota { color: #666b86; font-size: 13px; }
</style>
</head>
<body>
<main>
  <h1>Instagram da página inicial</h1>
  <?php if ($msg !== ''): ?><p class="msg <?= $ok ? 'msg--ok' : 'msg--erro' ?>" role="status"><?= e($msg) ?></p><?php endif; ?>

  <section>
    <h2>Situação</h2>
    <dl>
      <dt>Origem das publicações</dt><dd><?= e($fonte) ?></dd>
      <dt>Token da API</dt><dd><?= $st['tem_token'] ? 'configurado' . ($st['token_expira'] ? ' · vence em ' . e($quando($st['token_expira'])) . ' (renova sozinho)' : '') : 'não configurado' ?></dd>
      <dt>Última atualização automática</dt><dd><?= e($quando($st['atualizado_em'])) ?></dd>
      <?php if ($st['falha'] !== ''): ?><dt>Último erro da API</dt><dd><?= e($st['falha']) ?></dd><?php endif; ?>
      <dt>Links colados</dt><dd><?= e($quando($st['manual_em'])) ?></dd>
    </dl>
    <h2 style="margin-top:18px">No site agora</h2>
    <ol>
      <?php foreach ($atuais as $p): ?><li><a href="<?= e($p['permalink']) ?>" target="_blank" rel="noreferrer"><?= e($p['permalink']) ?></a><?= $p['caption'] !== '' ? ' · ' . e($p['caption']) : '' ?></li><?php endforeach; ?>
    </ol>
  </section>

  <?php if ($st['tem_token']): ?>
  <section>
    <h2>Atualizar agora</h2>
    <p>O site já atualiza sozinho todo dia. Use o botão para mostrar uma publicação nova na hora.</p>
    <form method="post"><input type="hidden" name="acao" value="atualizar"><button type="submit">Buscar últimas publicações</button></form>
  </section>
  <?php endif; ?>

  <section>
    <h2>Escolher as publicações manualmente</h2>
    <p>Sem token da API, cole aqui os links das 3 publicações (no Instagram: ⋯ → Copiar link). <?= $st['tem_token'] ? 'Com o token ativo, a lista automática tem prioridade.' : '' ?></p>
    <form method="post">
      <input type="hidden" name="acao" value="manual">
      <?php for ($i = 0; $i < 3; $i++): ?>
        <label for="l<?= $i ?>">Publicação <?= $i + 1 ?></label>
        <input id="l<?= $i ?>" name="link[]" type="url" placeholder="https://www.instagram.com/reel/…/" maxlength="300">
        <input name="legenda[]" type="text" placeholder="Legenda curta (opcional)" maxlength="200" aria-label="Legenda da publicação <?= $i + 1 ?>" style="margin-top:6px">
      <?php endfor; ?>
      <button type="submit">Salvar links</button>
    </form>
    <p class="nota">Os links salvos substituem a lista fixa do site.</p>
  </section>
</main>
</body>
</html>
