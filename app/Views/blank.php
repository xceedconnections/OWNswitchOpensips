<?php
/** Minimal chrome for popups (spy webphone). @var string $content @var string $title @var list<string> $pageScripts */
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e((string) ($title ?? 'Ownswitch')) ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" crossorigin="anonymous">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet" crossorigin="anonymous">
    <link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
    <style>
        body.os-blank { margin: 0; background: #0f1720; color: #e8eef5; min-height: 100vh; }
        .os-spy-dock { max-width: 22rem; margin: 0 auto; padding: .75rem; }
        .os-spy-card {
            background: linear-gradient(180deg, #1a2430, #121a22);
            border: 1px solid rgba(255,255,255,.08);
            border-radius: .75rem;
            box-shadow: 0 12px 40px rgba(0,0,0,.35);
            overflow: hidden;
        }
        .os-spy-card.is-min .os-spy-body { display: none; }
        .os-spy-head {
            display: flex; align-items: center; justify-content: space-between; gap: .5rem;
            padding: .65rem .85rem; border-bottom: 1px solid rgba(255,255,255,.06);
        }
        .os-spy-title { font-weight: 600; font-size: .95rem; }
        .os-spy-link[data-state="online"] { color: #3ddc97; }
        .os-spy-link[data-state="connecting"] { color: #f0c14b; }
        .os-spy-link[data-state="offline"] { color: #9aa7b5; }
        .os-spy-link[data-state="listening"] { color: #6cb6ff; }
        .os-spy-body { padding: .85rem; }
        .os-spy-status { font-size: .85rem; color: #9aa7b5; min-height: 1.25rem; margin-bottom: .5rem; }
        .os-spy-timer { font-family: ui-monospace, monospace; font-size: 1.35rem; margin-bottom: .5rem; }
        .os-spy-actions { display: flex; gap: .5rem; flex-wrap: wrap; }
    </style>
</head>
<body class="os-blank">
<?= $content ?? '' ?>
<?php foreach (($pageScripts ?? []) as $src): ?>
<script src="<?= e(asset((string) $src)) ?>"></script>
<?php endforeach; ?>
</body>
</html>
