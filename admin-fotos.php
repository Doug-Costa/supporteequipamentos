<?php
declare(strict_types=1);

/**
 * Support Equipamentos — Gerenciador Seguro de Fotos de Obras
 * Permite enviar, mover entre as 3 pastas e excluir fotos com autenticação.
 */

define('SUPPORT_ADMIN', true);

header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store, no-cache, must-revalidate');

$isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['SERVER_PORT'] ?? null) == 443)
    || (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

session_name('SUPPORT_FOTOS_SESS');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => $isHttps,
    'httponly' => true,
    'samesite' => 'Strict',
]);
ini_set('session.use_strict_mode', '1');
session_start();

$authFile = __DIR__ . DIRECTORY_SEPARATOR . 'admin-fotos-auth.php';
if (!is_file($authFile)) {
    http_response_code(503);
    exit('Configuração de acesso (admin-fotos-auth.php) não encontrada. Copie admin-fotos-auth.example.php para admin-fotos-auth.php e defina o hash da senha.');
}
$auth = require $authFile;

$categories = [
    'industrial'          => 'Industrial',
    'hospitalar'          => 'Hospitalar',
    'construcao-retrofit' => 'Construção e Retrofit de Fachadas Comerciais e Residenciais',
];

$baseDir    = __DIR__ . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'img' . DIRECTORY_SEPARATOR . 'obras';
$allowedExt = ['webp', 'jpg', 'jpeg', 'png'];
$maxBytes   = 10 * 1024 * 1024; // 10 MB por foto
$sessionTtl = 7200; // 2 horas de inatividade

foreach (array_keys($categories) as $slug) {
    $dir = $baseDir . DIRECTORY_SEPARATOR . $slug;
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
}

function h(string $s): string {
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function getCsrfToken(): string {
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function verifyCsrf(?string $token): bool {
    return is_string($token)
        && isset($_SESSION['csrf_token'])
        && is_string($_SESSION['csrf_token'])
        && hash_equals($_SESSION['csrf_token'], $token);
}

function getClientIp(): string {
    return $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
}

function getRateLimitFile(): string {
    return rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'support_admin_rl_' . md5(__DIR__ . '|' . getClientIp()) . '.json';
}

function checkRateLimit(): int {
    $file = getRateLimitFile();
    if (!is_file($file)) {
        return 0;
    }
    $data = json_decode((string) @file_get_contents($file), true);
    if (!is_array($data)) {
        return 0;
    }
    $now = time();
    $window = 900; // 15 min
    $attempts = array_values(array_filter($data['attempts'] ?? [], static function ($t) use ($now, $window) {
        return is_int($t) && ($now - $t) < $window;
    }));
    if (count($attempts) >= 5) {
        $oldest = min($attempts);
        return max(1, ($oldest + $window) - $now);
    }
    return 0;
}

function recordFailedLogin(): void {
    $file = getRateLimitFile();
    $now = time();
    $window = 900;
    $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : [];
    $attempts = array_values(array_filter($data['attempts'] ?? [], static function ($t) use ($now, $window) {
        return is_int($t) && ($now - $t) < $window;
    }));
    $attempts[] = $now;
    @file_put_contents($file, json_encode(['attempts' => $attempts]), LOCK_EX);
}

function clearRateLimit(): void {
    $file = getRateLimitFile();
    if (is_file($file)) {
        @unlink($file);
    }
}

function safeFileInCategory(string $baseDir, string $cat, string $filename, array $categories, array $allowedExt): ?string {
    if (!isset($categories[$cat])) {
        return null;
    }
    if ($filename === '' || basename($filename) !== $filename) {
        return null;
    }
    if (!preg_match('/^[a-zA-Z0-9._-]+$/', $filename)) {
        return null;
    }
    $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
    if (!in_array($ext, $allowedExt, true)) {
        return null;
    }
    $dirReal = realpath($baseDir . DIRECTORY_SEPARATOR . $cat);
    $fileReal = realpath($baseDir . DIRECTORY_SEPARATOR . $cat . DIRECTORY_SEPARATOR . $filename);
    if ($dirReal === false || $fileReal === false) {
        return null;
    }
    if (strpos($fileReal, $dirReal . DIRECTORY_SEPARATOR) !== 0 || !is_file($fileReal)) {
        return null;
    }
    return $fileReal;
}

function uniqueFilename(string $dir, string $baseName, string $ext): string {
    $clean = preg_replace('/[^a-zA-Z0-9_-]+/', '-', strtolower($baseName));
    $clean = trim((string) $clean, '-_');
    if ($clean === '') {
        $clean = 'foto-' . date('Ymd-His');
    }
    $clean = substr($clean, 0, 60);
    $candidate = $clean . '.' . $ext;
    $n = 1;
    while (file_exists($dir . DIRECTORY_SEPARATOR . $candidate)) {
        $candidate = $clean . '-' . $n . '.' . $ext;
        $n++;
    }
    return $candidate;
}

function saveOptimizedImage(string $tmpPath, string $destDir, string $origName, string $mime): ?string {
    $baseName = pathinfo($origName, PATHINFO_FILENAME);
    $extMap = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];
    if (!isset($extMap[$mime])) {
        return null;
    }

    $maxDim = 1600;
    $hasGd  = extension_loaded('gd') && function_exists('imagecreatetruecolor');

    if ($hasGd) {
        $srcImg = null;
        if ($mime === 'image/jpeg' && function_exists('imagecreatefromjpeg')) {
            $srcImg = @imagecreatefromjpeg($tmpPath);
            if ($srcImg && function_exists('exif_read_data')) {
                $exif = @exif_read_data($tmpPath);
                $orient = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
                if ($orient === 3) {
                    $srcImg = imagerotate($srcImg, 180, 0);
                } elseif ($orient === 6) {
                    $srcImg = imagerotate($srcImg, -90, 0);
                } elseif ($orient === 8) {
                    $srcImg = imagerotate($srcImg, 90, 0);
                }
            }
        } elseif ($mime === 'image/png' && function_exists('imagecreatefrompng')) {
            $srcImg = @imagecreatefrompng($tmpPath);
        } elseif ($mime === 'image/webp' && function_exists('imagecreatefromwebp')) {
            $srcImg = @imagecreatefromwebp($tmpPath);
        }

        if ($srcImg) {
            $w = imagesx($srcImg);
            $h = imagesy($srcImg);
            $outImg = $srcImg;

            if ($w > $maxDim || $h > $maxDim) {
                $ratio = min($maxDim / $w, $maxDim / $h);
                $nw = max(1, (int) round($w * $ratio));
                $nh = max(1, (int) round($h * $ratio));
                $resized = imagecreatetruecolor($nw, $nh);
                if ($mime === 'image/png' || $mime === 'image/webp') {
                    imagealphablending($resized, false);
                    imagesavealpha($resized, true);
                }
                imagecopyresampled($resized, $srcImg, 0, 0, 0, 0, $nw, $nh, $w, $h);
                imagedestroy($srcImg);
                $outImg = $resized;
            }

            if (function_exists('imagewebp')) {
                $filename = uniqueFilename($destDir, $baseName, 'webp');
                $destPath = $destDir . DIRECTORY_SEPARATOR . $filename;
                if (@imagewebp($outImg, $destPath, 84)) {
                    imagedestroy($outImg);
                    return $filename;
                }
            }

            $ext = $extMap[$mime];
            $filename = uniqueFilename($destDir, $baseName, $ext);
            $destPath = $destDir . DIRECTORY_SEPARATOR . $filename;
            $saved = false;
            if ($ext === 'jpg' && function_exists('imagejpeg')) {
                $saved = @imagejpeg($outImg, $destPath, 86);
            } elseif ($ext === 'png' && function_exists('imagepng')) {
                $saved = @imagepng($outImg, $destPath, 6);
            }
            imagedestroy($outImg);
            if ($saved) {
                return $filename;
            }
        }
    }

    // Fallback seguro sem GD: grava o arquivo validado diretamente
    $ext = $extMap[$mime];
    $filename = uniqueFilename($destDir, $baseName, $ext);
    $destPath = $destDir . DIRECTORY_SEPARATOR . $filename;
    if (@move_uploaded_file($tmpPath, $destPath)) {
        return $filename;
    }
    return null;
}

function listPhotos(string $baseDir, string $cat, array $allowedExt): array {
    $dir = $baseDir . DIRECTORY_SEPARATOR . $cat;
    if (!is_dir($dir)) {
        return [];
    }
    $entries = @scandir($dir);
    if (!is_array($entries)) {
        return [];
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

    $out = [];
    foreach ($files as $file) {
        $full = $dir . DIRECTORY_SEPARATOR . $file;
        $info = @getimagesize($full);
        $out[] = [
            'file' => $file,
            'src'  => 'assets/img/obras/' . $cat . '/' . rawurlencode($file),
            'size' => (int) (@filesize($full) ?: 0),
            'w'    => is_array($info) ? (int) $info[0] : 0,
            'h'    => is_array($info) ? (int) $info[1] : 0,
        ];
    }
    return $out;
}

function formatBytes(int $bytes): string {
    if ($bytes >= 1048576) {
        return number_format($bytes / 1048576, 1, ',', '.') . ' MB';
    }
    return number_format(max(1, (int) round($bytes / 1024)), 0, ',', '.') . ' KB';
}

// Expiração de sessão por inatividade
if (!empty($_SESSION['logged_in'])) {
    $last = (int) ($_SESSION['last_activity'] ?? 0);
    if (time() - $last > $sessionTtl) {
        $_SESSION = [];
        session_destroy();
        session_start();
    } else {
        $_SESSION['last_activity'] = time();
    }
}

$flash = $_SESSION['flash'] ?? null;
unset($_SESSION['flash']);

$activeCat = $_GET['cat'] ?? 'industrial';
if (!isset($categories[$activeCat])) {
    $activeCat = 'industrial';
}

// Processamento de ações POST
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $action = (string) ($_POST['action'] ?? '');

    if (!verifyCsrf($_POST['csrf'] ?? null)) {
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Sessão expirada ou token inválido. Tente novamente.'];
        header('Location: admin-fotos.php?cat=' . urlencode($activeCat));
        exit;
    }

    if ($action === 'login') {
        $wait = checkRateLimit();
        if ($wait > 0) {
            $mins = (int) ceil($wait / 60);
            $_SESSION['flash'] = ['type' => 'error', 'msg' => "Muitas tentativas inválidas. Aguarde {$mins} minuto(s) e tente novamente."];
            header('Location: admin-fotos.php');
            exit;
        }
        $user = trim((string) ($_POST['user'] ?? ''));
        $pass = (string) ($_POST['pass'] ?? '');
        if (hash_equals((string) $auth['user'], $user) && password_verify($pass, (string) $auth['hash'])) {
            clearRateLimit();
            session_regenerate_id(true);
            $_SESSION['logged_in'] = true;
            $_SESSION['username'] = $user;
            $_SESSION['last_activity'] = time();
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
            header('Location: admin-fotos.php');
            exit;
        }
        recordFailedLogin();
        $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Usuário ou senha incorretos.'];
        header('Location: admin-fotos.php');
        exit;
    }

    if (empty($_SESSION['logged_in'])) {
        header('Location: admin-fotos.php');
        exit;
    }

    if ($action === 'logout') {
        $_SESSION = [];
        session_destroy();
        header('Location: admin-fotos.php');
        exit;
    }

    if ($action === 'upload') {
        $targetCat = (string) ($_POST['cat'] ?? 'industrial');
        if (!isset($categories[$targetCat])) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Categoria inválida.'];
            header('Location: admin-fotos.php');
            exit;
        }
        $destDir = $baseDir . DIRECTORY_SEPARATOR . $targetCat;
        if (!is_dir($destDir)) {
            @mkdir($destDir, 0755, true);
        }

        $uploaded = 0;
        $errors = 0;
        $files = $_FILES['photos'] ?? null;

        if (is_array($files) && isset($files['name']) && is_array($files['name'])) {
            $finfo = function_exists('finfo_open') ? finfo_open(FILEINFO_MIME_TYPE) : null;
            $count = count($files['name']);
            for ($i = 0; $i < $count; $i++) {
                if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                        $errors++;
                    }
                    continue;
                }
                $tmp = (string) $files['tmp_name'][$i];
                $size = (int) ($files['size'][$i] ?? 0);
                $orig = (string) ($files['name'][$i] ?? 'foto.jpg');

                if ($size <= 0 || $size > $maxBytes || !is_uploaded_file($tmp)) {
                    $errors++;
                    continue;
                }
                $imgInfo = @getimagesize($tmp);
                $mime = $finfo ? (string) finfo_file($finfo, $tmp) : (is_array($imgInfo) ? (string) ($imgInfo['mime'] ?? '') : '');
                if (!is_array($imgInfo) || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
                    $errors++;
                    continue;
                }
                $saved = saveOptimizedImage($tmp, $destDir, $orig, $mime);
                if ($saved !== null) {
                    $uploaded++;
                } else {
                    $errors++;
                }
            }
            if ($finfo) {
                finfo_close($finfo);
            }
        }

        if ($uploaded > 0 && $errors === 0) {
            $_SESSION['flash'] = ['type' => 'ok', 'msg' => "{$uploaded} foto(s) adicionada(s) em {$categories[$targetCat]}."];
        } elseif ($uploaded > 0) {
            $_SESSION['flash'] = ['type' => 'ok', 'msg' => "{$uploaded} foto(s) enviada(s); {$errors} arquivo(s) ignorado(s) (use JPG, PNG ou WebP até 10 MB)."];
        } else {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Nenhuma foto válida foi enviada. Use JPG, PNG ou WebP até 10 MB.'];
        }
        header('Location: admin-fotos.php?cat=' . urlencode($targetCat));
        exit;
    }

    if ($action === 'move') {
        $fromCat = (string) ($_POST['from_cat'] ?? '');
        $toCat   = (string) ($_POST['to_cat'] ?? '');
        $file    = (string) ($_POST['file'] ?? '');

        $srcPath = safeFileInCategory($baseDir, $fromCat, $file, $categories, $allowedExt);
        if ($srcPath === null || !isset($categories[$toCat]) || $fromCat === $toCat) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Não foi possível mover a foto selecionada.'];
            header('Location: admin-fotos.php?cat=' . urlencode(isset($categories[$fromCat]) ? $fromCat : 'industrial'));
            exit;
        }
        $destDir = $baseDir . DIRECTORY_SEPARATOR . $toCat;
        if (!is_dir($destDir)) {
            @mkdir($destDir, 0755, true);
        }
        $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        $newName = file_exists($destDir . DIRECTORY_SEPARATOR . $file)
            ? uniqueFilename($destDir, pathinfo($file, PATHINFO_FILENAME), $ext)
            : $file;

        if (@rename($srcPath, $destDir . DIRECTORY_SEPARATOR . $newName)) {
            $_SESSION['flash'] = ['type' => 'ok', 'msg' => "Foto movida para {$categories[$toCat]}."];
        } else {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Erro de permissão ao mover a foto no servidor.'];
        }
        header('Location: admin-fotos.php?cat=' . urlencode($fromCat));
        exit;
    }

    if ($action === 'delete') {
        $cat  = (string) ($_POST['cat'] ?? '');
        $file = (string) ($_POST['file'] ?? '');
        $srcPath = safeFileInCategory($baseDir, $cat, $file, $categories, $allowedExt);
        if ($srcPath !== null && @unlink($srcPath)) {
            $_SESSION['flash'] = ['type' => 'ok', 'msg' => 'Foto removida com sucesso.'];
        } else {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Não foi possível excluir a foto.'];
        }
        header('Location: admin-fotos.php?cat=' . urlencode(isset($categories[$cat]) ? $cat : 'industrial'));
        exit;
    }

    if ($action === 'change_pass') {
        $curr = (string) ($_POST['current_pass'] ?? '');
        $new1 = (string) ($_POST['new_pass'] ?? '');
        $new2 = (string) ($_POST['confirm_pass'] ?? '');

        if (!password_verify($curr, (string) $auth['hash'])) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Senha atual incorreta.'];
        } elseif (strlen($new1) < 8) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'A nova senha deve ter pelo menos 8 caracteres.'];
        } elseif ($new1 !== $new2) {
            $_SESSION['flash'] = ['type' => 'error', 'msg' => 'A confirmação da nova senha não confere.'];
        } else {
            $newHash = password_hash($new1, PASSWORD_BCRYPT, ['cost' => 10]);
            $code = "<?php\n"
                . "if (!defined('SUPPORT_ADMIN')) {\n"
                . "    http_response_code(403);\n"
                . "    exit('Acesso negado.');\n"
                . "}\n\n"
                . "return [\n"
                . "    'user' => " . var_export((string) $auth['user'], true) . ",\n"
                . "    'hash' => " . var_export($newHash, true) . ",\n"
                . "];\n";
            if (@file_put_contents($authFile, $code, LOCK_EX) !== false) {
                $_SESSION['flash'] = ['type' => 'ok', 'msg' => 'Senha alterada com sucesso!'];
            } else {
                $_SESSION['flash'] = ['type' => 'error', 'msg' => 'Não foi possível salvar admin-fotos-auth.php (verifique permissões do arquivo).'];
            }
        }
        header('Location: admin-fotos.php?cat=' . urlencode($activeCat));
        exit;
    }
}

$loggedIn = !empty($_SESSION['logged_in']);
$csrf = getCsrfToken();

$allCounts = [];
$photos = [];
if ($loggedIn) {
    foreach (array_keys($categories) as $slug) {
        $list = listPhotos($baseDir, $slug, $allowedExt);
        $allCounts[$slug] = count($list);
        if ($slug === $activeCat) {
            $photos = $list;
        }
    }
}
?>
<!doctype html>
<html lang="pt-BR">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Gerenciador de Fotos | Support Equipamentos</title>
  <link rel="icon" href="favicon.ico" sizes="any">
  <style>
    :root {
      --red: #ed1c24; --red-dark: #c4141b; --ink: #1c1c23; --ink-2: #282832;
      --gray: #f4f5f8; --border: #e2e4ec; --muted: #626472; --ok: #137a3c;
      --radius: 14px;
    }
    * { box-sizing: border-box; }
    body {
      margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
      background: var(--gray); color: var(--ink); line-height: 1.5;
    }
    a { color: var(--red); text-decoration: none; }
    .topbar {
      background: var(--ink); color: #fff; padding: 14px 20px;
      display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 14px;
    }
    .topbar__brand { display: flex; align-items: center; gap: 12px; font-weight: 700; }
    .topbar__brand span { color: var(--red); }
    .topbar__actions { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; }
    .wrap { max-width: 1220px; margin: 28px auto; padding: 0 18px 48px; }
    .card {
      background: #fff; border: 1px solid var(--border); border-radius: var(--radius);
      padding: 22px; box-shadow: 0 8px 24px -18px rgba(0,0,0,.2);
    }
    .login-box { max-width: 420px; margin: 72px auto; }
    .login-box h1 { margin: 0 0 6px; font-size: 1.4rem; }
    .login-box p { margin: 0 0 20px; color: var(--muted); font-size: .92rem; }
    label { display: block; font-weight: 600; font-size: .88rem; margin-bottom: 6px; }
    input[type="text"], input[type="password"], select, input[type="file"] {
      width: 100%; padding: 11px 13px; border: 1.5px solid var(--border); border-radius: 10px;
      font: inherit; background: #fff; color: var(--ink);
    }
    input:focus, select:focus { outline: none; border-color: var(--red); }
    .field { margin-bottom: 14px; }
    .btn {
      display: inline-flex; align-items: center; justify-content: center; gap: 8px;
      padding: 10px 16px; border: 0; border-radius: 10px; font: inherit; font-weight: 700;
      font-size: .88rem; cursor: pointer; transition: background-color .2s, opacity .2s;
    }
    .btn--red { background: var(--red); color: #fff; }
    .btn--red:hover { background: var(--red-dark); }
    .btn--dark { background: var(--ink); color: #fff; }
    .btn--dark:hover { background: var(--ink-2); }
    .btn--ghost { background: rgba(255,255,255,.12); color: #fff; }
    .btn--ghost:hover { background: rgba(255,255,255,.22); }
    .btn--outline { background: #fff; color: var(--ink); border: 1.5px solid var(--border); }
    .btn--outline:hover { border-color: var(--red); color: var(--red); }
    .btn--danger { background: #fdecec; color: var(--red-dark); }
    .btn--danger:hover { background: var(--red); color: #fff; }
    .btn--sm { padding: 7px 11px; font-size: .8rem; border-radius: 8px; }
    .alert {
      padding: 13px 16px; border-radius: 10px; margin-bottom: 18px; font-weight: 600; font-size: .92rem;
    }
    .alert--ok { background: #e8f8ee; color: var(--ok); border: 1px solid #bce8cb; }
    .alert--error { background: #fdecec; color: var(--red-dark); border: 1px solid #f5c2c4; }
    .tabs { display: flex; flex-wrap: wrap; gap: 10px; margin-bottom: 20px; }
    .tab {
      display: inline-flex; align-items: center; gap: 8px; padding: 10px 16px;
      border-radius: 999px; background: #fff; border: 1.5px solid var(--border);
      color: var(--ink); font-weight: 700; font-size: .88rem;
    }
    .tab:hover { border-color: var(--red); color: var(--red); }
    .tab.is-active { background: var(--red); border-color: var(--red); color: #fff; }
    .badge {
      padding: 2px 8px; border-radius: 999px; font-size: .76rem; background: var(--gray); color: var(--ink);
    }
    .tab.is-active .badge { background: rgba(255,255,255,.22); color: #fff; }
    .upload-grid {
      display: grid; grid-template-columns: 1fr 1fr auto; gap: 12px; align-items: end;
    }
    @media (max-width: 760px) { .upload-grid { grid-template-columns: 1fr; } }
    .photos {
      display: grid; grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
      gap: 16px; margin-top: 22px;
    }
    .photo-card {
      background: #fff; border: 1px solid var(--border); border-radius: var(--radius);
      overflow: hidden; display: flex; flex-direction: column;
    }
    .photo-card__img {
      aspect-ratio: 4 / 3; background: #18181f; overflow: hidden; display: block;
    }
    .photo-card__img img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .photo-card__body { padding: 12px; display: grid; gap: 10px; flex: 1; }
    .photo-card__name {
      font-weight: 700; font-size: .84rem; word-break: break-all; margin: 0;
    }
    .photo-card__meta { font-size: .78rem; color: var(--muted); margin: -6px 0 0; }
    .photo-card__move { display: flex; gap: 6px; }
    .photo-card__move select { padding: 7px 9px; font-size: .8rem; flex: 1; min-width: 0; }
    .photo-card__foot { display: flex; justify-content: space-between; align-items: center; gap: 8px; }
    details.panel-extra { margin-top: 18px; }
    details.panel-extra summary {
      cursor: pointer; font-weight: 700; font-size: .9rem; color: var(--ink);
    }
    .paths-list {
      margin: 12px 0 0; padding-left: 18px; font-size: .88rem; color: var(--muted);
    }
    .paths-list code {
      background: var(--gray); color: var(--ink); padding: 2px 6px; border-radius: 6px;
    }
    .pass-grid {
      display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
      gap: 12px; margin-top: 14px; align-items: end;
    }
  </style>
</head>
<body>
  <header class="topbar">
    <div class="topbar__brand">
      Support <span>Equipamentos</span> — Gerenciador de Fotos
    </div>
    <div class="topbar__actions">
      <a class="btn btn--ghost btn--sm" href="./#obras" target="_blank" rel="noopener">Ver galeria no site</a>
      <?php if ($loggedIn): ?>
        <form method="post" style="margin:0">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
          <input type="hidden" name="action" value="logout">
          <button type="submit" class="btn btn--red btn--sm">Sair</button>
        </form>
      <?php endif; ?>
    </div>
  </header>

  <main class="wrap">
    <?php if (!$loggedIn): ?>
      <section class="card login-box">
        <h1>Acesso restrito</h1>
        <p>Entre com usuário e senha para enviar, organizar ou remover fotos das obras.</p>
        <?php if ($flash): ?>
          <div class="alert alert--<?= h($flash['type']) ?>"><?= h($flash['msg']) ?></div>
        <?php endif; ?>
        <form method="post" autocomplete="on">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
          <input type="hidden" name="action" value="login">
          <div class="field">
            <label for="u">Usuário</label>
            <input id="u" name="user" type="text" required autofocus autocomplete="username">
          </div>
          <div class="field">
            <label for="p">Senha</label>
            <input id="p" name="pass" type="password" required autocomplete="current-password">
          </div>
          <button type="submit" class="btn btn--red" style="width:100%">Entrar</button>
        </form>
      </section>
    <?php else: ?>
      <?php if ($flash): ?>
        <div class="alert alert--<?= h($flash['type']) ?>"><?= h($flash['msg']) ?></div>
      <?php endif; ?>

      <nav class="tabs" aria-label="Pastas de obras">
        <?php foreach ($categories as $slug => $label): ?>
          <a class="tab <?= $slug === $activeCat ? 'is-active' : '' ?>" href="?cat=<?= urlencode($slug) ?>">
            <?= h($label) ?>
            <span class="badge"><?= (int) ($allCounts[$slug] ?? 0) ?></span>
          </a>
        <?php endforeach; ?>
      </nav>

      <section class="card">
        <h2 style="margin:0 0 12px; font-size:1.1rem">Adicionar novas fotos</h2>
        <form method="post" enctype="multipart/form-data" class="upload-grid">
          <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
          <input type="hidden" name="action" value="upload">
          <div>
            <label for="up-cat">Pasta de destino</label>
            <select id="up-cat" name="cat">
              <?php foreach ($categories as $slug => $label): ?>
                <option value="<?= h($slug) ?>" <?= $slug === $activeCat ? 'selected' : '' ?>><?= h($label) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label for="up-files">Selecione uma ou várias fotos (JPG, PNG ou WebP, até 10 MB)</label>
            <input id="up-files" name="photos[]" type="file" accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp" multiple required>
          </div>
          <button type="submit" class="btn btn--red">Enviar fotos</button>
        </form>

        <details class="panel-extra">
          <summary>Caminho das 3 pastas no servidor (cPanel / FTP)</summary>
          <ul class="paths-list">
            <li><strong>Industrial:</strong> <code>public_html/assets/img/obras/industrial/</code></li>
            <li><strong>Hospitalar:</strong> <code>public_html/assets/img/obras/hospitalar/</code></li>
            <li><strong>Construção e Retrofit de Fachadas Comerciais e Residenciais:</strong> <code>public_html/assets/img/obras/construcao-retrofit/</code></li>
          </ul>
          <p style="margin:8px 0 0; font-size:.84rem; color:var(--muted)">Qualquer foto adicionada, movida ou apagada por este painel ou direto pelo cPanel/FTP atualiza automaticamente a galeria do site.</p>
        </details>

        <details class="panel-extra">
          <summary>Alterar senha de acesso</summary>
          <form method="post" class="pass-grid">
            <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
            <input type="hidden" name="action" value="change_pass">
            <div>
              <label for="cp">Senha atual</label>
              <input id="cp" name="current_pass" type="password" required>
            </div>
            <div>
              <label for="np">Nova senha (mín. 8 caracteres)</label>
              <input id="np" name="new_pass" type="password" minlength="8" required>
            </div>
            <div>
              <label for="np2">Confirmar nova senha</label>
              <input id="np2" name="confirm_pass" type="password" minlength="8" required>
            </div>
            <button type="submit" class="btn btn--dark">Salvar nova senha</button>
          </form>
        </details>
      </section>

      <h2 style="margin:26px 0 4px; font-size:1.15rem">
        <?= h($categories[$activeCat]) ?> (<?= count($photos) ?> foto<?= count($photos) === 1 ? '' : 's' ?>)
      </h2>

      <?php if (!$photos): ?>
        <div class="card" style="margin-top:12px; color:var(--muted)">
          Nenhuma foto nesta pasta ainda. Use o formulário acima para enviar.
        </div>
      <?php else: ?>
        <div class="photos">
          <?php foreach ($photos as $p): ?>
            <article class="photo-card">
              <a class="photo-card__img" href="<?= h($p['src']) ?>" target="_blank" rel="noopener">
                <img src="<?= h($p['src']) ?>" alt="<?= h($p['file']) ?>" loading="lazy">
              </a>
              <div class="photo-card__body">
                <p class="photo-card__name"><?= h($p['file']) ?></p>
                <p class="photo-card__meta">
                  <?= $p['w'] && $p['h'] ? ($p['w'] . '×' . $p['h'] . ' px · ') : '' ?><?= h(formatBytes($p['size'])) ?>
                </p>
                <form method="post" class="photo-card__move">
                  <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                  <input type="hidden" name="action" value="move">
                  <input type="hidden" name="from_cat" value="<?= h($activeCat) ?>">
                  <input type="hidden" name="file" value="<?= h($p['file']) ?>">
                  <select name="to_cat" aria-label="Mover para outra pasta">
                    <?php foreach ($categories as $slug => $label): ?>
                      <?php if ($slug === $activeCat) continue; ?>
                      <option value="<?= h($slug) ?>"><?= h($label) ?></option>
                    <?php endforeach; ?>
                  </select>
                  <button type="submit" class="btn btn--outline btn--sm">Mover</button>
                </form>
                <div class="photo-card__foot">
                  <a class="btn btn--outline btn--sm" href="<?= h($p['src']) ?>" target="_blank" rel="noopener">Abrir</a>
                  <form method="post" style="margin:0" onsubmit="return confirm('Tem certeza que deseja excluir esta foto?');">
                    <input type="hidden" name="csrf" value="<?= h($csrf) ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="cat" value="<?= h($activeCat) ?>">
                    <input type="hidden" name="file" value="<?= h($p['file']) ?>">
                    <button type="submit" class="btn btn--danger btn--sm">Excluir</button>
                  </form>
                </div>
              </div>
            </article>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    <?php endif; ?>
  </main>
</body>
</html>
