<?php
declare(strict_types=1);

require __DIR__ . '/../lib/autoload.php';

use CNA\App\Http;

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');

$boot = ['apiBase' => '../api.php', 'csrfToken' => Http::csrfToken(), 'version' => '0.1.0', 'rommelIconUrl' => 'images/rommel.png'];

$dist = __DIR__ . '/dist';
$manifest = json_decode((string) @file_get_contents($dist . '/.vite/manifest.json'), true);
$entry = is_array($manifest) ? ($manifest['index.html'] ?? []) : [];
$script = (string) ($entry['file'] ?? 'assets/app.js');
$styles = (array) ($entry['css'] ?? ['assets/app.css']);
$built = is_file($dist . '/' . $script);

// File names stay the same between builds, so the modified time refreshes cached copies.
$asset = static fn (string $file): string => htmlspecialchars(
    'dist/' . $file . '?v=' . (int) @filemtime($dist . '/' . $file),
    ENT_QUOTES
);
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="color-scheme" content="light">
  <title>CNA Operations Room</title>
  <link rel="icon" type="image/png" href="images/rommel.png">
<?php if ($built): ?>
<?php foreach ($styles as $style): ?>
  <link rel="stylesheet" href="<?= $asset((string) $style) ?>">
<?php endforeach; ?>
  <script>window.__CNA_BOOT__ = <?= json_encode($boot, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?>;</script>
  <script type="module" src="<?= $asset($script) ?>"></script>
<?php endif; ?>
</head>
<body>
<?php if ($built): ?>
  <div id="app"></div>
  <noscript>The Operations Room needs JavaScript.</noscript>
<?php else: ?>
  <p>The Operations Room has not been built. Run <code>npm install</code> and <code>npm run build</code> in <code>ui-src/</code>, then reload this page.</p>
<?php endif; ?>
</body>
</html>
