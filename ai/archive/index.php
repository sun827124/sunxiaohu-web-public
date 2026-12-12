<?php
/**
 * archive/index.php —— 工程档案只读浏览（L4）。
 *
 * 只列 archive/ 下的文件，不执行、不解析、不提供写入口。
 * 源码用 highlight_string 高亮（纯 PHP 内置，不引外链，CSP 友好）。
 *
 * 安全：本文件由 nginx 的 `location = /ai/archive/index.php` 走 FastCGI，
 * 且该 location 带 auth_basic。上传目录里放 PHP 是危险模式，
 * 因此这里**只读**，并且 archive 目录本身不允许写 PHP 文件。
 */
declare(strict_types=1);

require dirname(__DIR__) . '/lib.php';

const AR_ROOT = __DIR__;

/** 相对路径白名单校验：禁止 .. / 绝对路径 / 隐藏文件。 */
function safe_rel(string $rel): bool
{
    if ($rel === '' || $rel === '.' || $rel === '/') {
        return true;
    }
    if (strpos($rel, "\0") !== false) {
        return false;
    }
    if ($rel[0] === '/' || preg_match('/^[A-Za-z]:/', $rel)) {
        return false;
    }
    foreach (explode('/', $rel) as $seg) {
        if ($seg === '' || $seg === '.' || $seg === '..') {
            return false;
        }
        if ($seg[0] === '.') {
            return false;
        }
    }
    return true;
}

function fmt_size(int $n): string
{
    if ($n >= 1048576) {
        return round($n / 1048576, 2) . ' MB';
    }
    if ($n >= 1024) {
        return round($n / 1024, 1) . ' KB';
    }
    return $n . ' B';
}

function fmt_time(int $t): string
{
    return date('Y-m-d H:i', $t);
}

$rel = isset($_GET['p']) ? (string)$_GET['p'] : '';
$rel = rtrim($rel, '/');

if (!safe_rel($rel)) {
    http_response_code(400);
    exit('bad path');
}

/* ---------- 文件预览 ---------- */
if (isset($_GET['f'])) {
    $f = (string)$_GET['f'];
    if (!safe_rel($f) || $f === '') {
        http_response_code(400);
        exit('bad file');
    }
    $abs = AR_ROOT . '/' . $f;
    $real = realpath($abs);
    if ($real === false || strpos($real, AR_ROOT . '/') !== 0 || !is_file($real)) {
        http_response_code(404);
        exit('not found');
    }
    $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
    $size = (int)filesize($real);
    $isText = in_array($ext, ['py', 'md', 'json', 'txt', 'php', 'js', 'css', 'html',
        'bat', 'ps1', 'sh', 'yml', 'yaml', 'csv', 'log', 'ini', 'cfg'], true);

    if (!$isText) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($real) . '"');
        header('Content-Length: ' . $size);
        header('X-Robots-Tag: noindex, nofollow');
        readfile($real);
        exit;
    }

    $max = 2 * 1024 * 1024;
    $truncated = $size > $max;
    $body = $truncated ? (string)@file_get_contents($real, false, null, 0, $max)
                       : (string)@file_get_contents($real);

    hok_html_head('档案 · ' . basename($real));
    hok_html_style();
    // 源码字号也跟着统一：原来 11.5px，手机上读不动。
    echo '<style>pre{background:#080b10;border-radius:8px;padding:14px;'
        . 'overflow:auto;-webkit-overflow-scrolling:touch;'
        . 'font-family:ui-monospace,Consolas,monospace;'
        . 'font-size:clamp(12px,0.5vw + 10.5px,14px);line-height:1.65;'
        . 'color:#e6edf3;white-space:pre}</style></head><body>';
    echo '<h1>' . htmlspecialchars($f, ENT_QUOTES, 'UTF-8') . '</h1>';
    echo '<div class="sub">' . fmt_size($size) . ' · ' . fmt_time((int)filemtime($real))
        . ' · <a href="index.php?p=' . urlencode(dirname($f)) . '">&larr; 返回目录</a>'
        . ' · <a href="/ai/">&larr; 看板</a></div>';
    if ($truncated) {
        echo '<div class="card c-warn">文件超过 2 MB，仅显示前 2 MB。</div>';
    }
    echo '<div class="card"><pre>';
    if (in_array($ext, ['php', 'js', 'css', 'html'], true)) {
        echo highlight_string($body, true);
    } elseif ($ext === 'json') {
        $j = json_decode($body, true);
        $body = ($j !== null)
            ? (string)json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : $body;
        echo htmlspecialchars($body, ENT_QUOTES, 'UTF-8');
    } else {
        echo htmlspecialchars($body, ENT_QUOTES, 'UTF-8');
    }
    echo '</pre></div>';
    echo '<script src="/ai/nav.js"></script>';
    echo '</body></html>';
    exit;
}

/* ---------- 目录列表 ---------- */
$abs = $rel === '' ? AR_ROOT : AR_ROOT . '/' . $rel;
if (!is_dir($abs)) {
    http_response_code(404);
    exit('not found');
}

$manifest = hok_read_json(AR_ROOT . '/manifest.json');
$items = [];
foreach (scandir($abs) ?: [] as $e) {
    if ($e === '.' || $e === '..') {
        continue;
    }
    $p = $abs . '/' . $e;
    $items[] = [
        'name' => $e,
        'dir'  => is_dir($p),
        'size' => is_dir($p) ? 0 : (int)@filesize($p),
        'mtime' => (int)@filemtime($p),
    ];
}
usort($items, fn($a, $b) => ($b['dir'] <=> $a['dir']) ?: strcmp($a['name'], $b['name']));

hok_html_head('工程档案');
hok_html_style();
echo '</head><body><h1>HOK 工程档案</h1><div class="sub">';
echo '本页是只读镜像。生成时间：<b>'
    . htmlspecialchars((string)($manifest['generated_at'] ?? '—')) . '</b>'
    . ' · 文件数：<b>' . (int)($manifest['count'] ?? 0) . '</b>'
    . ' · <a href="/ai/">&larr; 看板</a> · <a href="/ai/report.php">报表</a>'
    . ' · <a href="/ai/replay.php">回放</a>';
echo '</div>';

if ($rel !== '') {
    $up = dirname($rel);
    if ($up === '.' || $up === '/') {
        $up = '';
    }
    echo '<div class="card"><a href="index.php?p=' . urlencode($up) . '">&uarr; 上一级</a></div>';
}

echo '<div class="card"><h2>' . ($rel === '' ? '/' : '/' . htmlspecialchars($rel, ENT_QUOTES, 'UTF-8')) . '</h2>';
echo '<div class="tablewrap">';
echo '<table><thead><tr><th>名称</th><th>大小</th><th>修改时间</th></tr></thead><tbody>';
if (!$items) {
    echo '<tr><td colspan="3" class="c-dim">空目录（等本机 push_agent 同步）</td></tr>';
}
foreach ($items as $it) {
    if ($it['dir']) {
        $href = 'index.php?p=' . urlencode($rel === '' ? $it['name'] : $rel . '/' . $it['name']);
        $label = '📁 ' . htmlspecialchars($it['name'], ENT_QUOTES, 'UTF-8');
        $size = '—';
    } else {
        $href = 'index.php?f=' . urlencode($rel === '' ? $it['name'] : $rel . '/' . $it['name']);
        $label = '📄 ' . htmlspecialchars($it['name'], ENT_QUOTES, 'UTF-8');
        $size = fmt_size($it['size']);
    }
    echo '<tr><td><a href="' . $href . '">' . $label . '</a></td>'
        . '<td>' . $size . '</td>'
        . '<td class="c-dim">' . fmt_time($it['mtime']) . '</td></tr>';
}
echo '</tbody></table></div></div>';

echo '<div class="card"><div class="note">'
    . '同步白名单：<code>*.py *.md *.json *.pt</code> 与训练报告、电量日志（截尾）。<br>'
    . '明确排除：<code>bridge.py</code>（含服务器 root 明文密码）、'
    . '所有 <code>ds*</code> 截图目录、<code>.venv-offline</code>、<code>wheelhouse</code>、'
    . '<code>*.mp4</code>。<br>'
    . '每个文件的 sha256 见 <code>manifest.json</code>。'
    . '</div></div>';
echo '<script src="/ai/nav.js"></script>';
echo '</body></html>';
