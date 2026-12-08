<?php
declare(strict_types=1);

/**
 * Support Equipamentos — API somente leitura da galeria de obras.
 * Lê automaticamente as imagens nas 3 pastas oficiais dentro de assets/img/obras/.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
header('X-Content-Type-Options: nosniff');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Método não permitido.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$categories = [
    'industrial'          => 'Industrial',
    'hospitalar'          => 'Hospitalar',
    'construcao-retrofit' => 'Construção e Retrofit de Fachadas Comerciais e Residenciais',
];

$allowedExt = ['webp', 'jpg', 'jpeg', 'png', 'avif'];
$baseDir    = __DIR__ . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'img' . DIRECTORY_SEPARATOR . 'obras';

$items  = [];
$counts = ['todas' => 0];

foreach ($categories as $slug => $label) {
    $counts[$slug] = 0;
    $dir = $baseDir . DIRECTORY_SEPARATOR . $slug;
    if (!is_dir($dir)) {
        continue;
    }

    $entries = @scandir($dir);
    if (!is_array($entries)) {
        continue;
    }

    $files = [];
    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..' || $entry[0] === '.') {
            continue;
        }
        $full = $dir . DIRECTORY_SEPARATOR . $entry;
        if (!is_file($full)) {
            continue;
        }
        $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
        if (!in_array($ext, $allowedExt, true)) {
            continue;
        }
        if (preg_match('/-thumb\.[a-z0-9]+$/i', $entry)) {
            continue;
        }
        $files[] = $entry;
    }

    natsort($files);
    $idx = 0;

    foreach ($files as $file) {
        $full = $dir . DIRECTORY_SEPARATOR . $file;
        $info = @getimagesize($full);
        $w    = is_array($info) ? (int) $info[0] : 0;
        $h    = is_array($info) ? (int) $info[1] : 0;
        $idx++;

        $items[] = [
            'cat'  => $slug,
            'file' => $file,
            'src'  => 'assets/img/obras/' . $slug . '/' . rawurlencode($file),
            'w'    => $w,
            'h'    => $h,
            'alt'  => $label . ' – Support Equipamentos, foto ' . $idx,
        ];
        $counts[$slug]++;
        $counts['todas']++;
    }
}

echo json_encode([
    'ok'         => true,
    'categories' => $categories,
    'counts'     => $counts,
    'items'      => $items,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
