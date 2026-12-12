<?php
/**
 * 文件库 · 上传端（直传，一次请求传完）
 *
 * POST multipart: files[]（或 file），可一次多个
 *   可选：exp_days（0=永久）、name（备注名）、pv（pub/link/hide，仅号主有效）
 * 管理员：?secret= 或后台登录 Cookie
 * 访客：file_config.json 里 allow_public 不为 0 即开放（默认开放、不需要令牌），
 *       访客文件一律 pv=link（不进公开列表），并按 IP 限次 + 限单文件体积。
 *
 * 【2026-11-29】本文件已瘦身成薄封装：
 *   · 嗅探 / GD 重编码 / 索引写入 / 配额全部搬到 api/file_store.php，
 *     与分块上传（api/file_chunk.php）共用同一套逻辑，避免两条路产出不同的索引条目。
 *   · 浏览器端（upload.html / files.html / admin/files.php）已全部改走分块上传，
 *     只有**外部脚本**（如 D:\王者荣耀AI训练\server\upload_doc.py）还在直接 POST 这里，
 *     所以这个端点必须保留且行为不变。
 *
 * 与图床的区别：图片仍走 GD 重编码剥 EXIF/GPS，其它类型按内容嗅探后原样存盘（不转码、不解压、不执行）。
 * 危险扩展名（php/html/svg/exe…）照样收 —— 存盘名由服务端随机生成，取回时强制 attachment + nosniff，
 * 浏览器只能下载，不会被本站解析执行；文件也在站点目录外（/home/files），nginx 不直出。
 */
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/file_store.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

$admin = fstore_auth();
$cfg   = fstore_cfg();

$deny = fstore_gate($cfg, $admin);
if ($deny) { fstore_json(array('ok' => false, 'error' => $deny['error']), $deny['status']); }

$bad = fstore_storage_ok($cfg);
if ($bad) { fstore_json(array('ok' => false, 'error' => $bad), 507); }

/* 收集文件：files[] 与 file 两种字段名都认，数组/单值都认 */
$files = array();
foreach (array('files', 'file') as $key) {
    if (empty($_FILES[$key])) { continue; }
    if (is_array($_FILES[$key]['name'])) {
        foreach (array_keys($_FILES[$key]['name']) as $i) {
            if (($_FILES[$key]['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) { continue; }
            $files[] = array('name' => $_FILES[$key]['name'][$i], 'tmp_name' => $_FILES[$key]['tmp_name'][$i],
                             'size' => $_FILES[$key]['size'][$i], 'error' => $_FILES[$key]['error'][$i]);
        }
    } else {
        if (($_FILES[$key]['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) { continue; }
        $files[] = $_FILES[$key];
    }
}
if (!$files) {
    $err = (isset($_FILES['files']['error']) && is_array($_FILES['files']['error'])) ? reset($_FILES['files']['error']) : 0;
    fstore_json(array('ok' => false,
        'error' => $err === UPLOAD_ERR_INI_SIZE ? '超过 PHP 上传上限（检查 nginx/PHP 配置）' : '没有收到文件'));
}

$exp_days = isset($_POST['exp_days']) ? max(0, (int) $_POST['exp_days']) : 0;
$note = isset($_POST['name']) ? clean_text($_POST['name'], 80) : '';
$pv_in = (string) ($_POST['pv'] ?? 'pub');   /* 只取一次值，判断和取值用同一个变量 */
/* 【2026-12-09】四库归属 + 自定义短链：lib=self|relay|run|doc|auto（默认 auto 按扩展名归类） */
$lib_in  = (string) ($_POST['lib'] ?? 'auto');
$code_in = (string) ($_POST['code'] ?? '');
$extra   = array('lib' => $lib_in, 'code' => $code_in);

/* 【2026-12-02】原地覆盖：传 keep=<短码> 时，把内容写回那条已有条目，
   短码/令牌/可见性全部保持不动。文档里写死的"上传地址"就不会因为重新同步而失效。
   ⚠ 只有号主可用（覆盖别人的条目等于改写人家的文件）；keep 必须在索引里真实存在。 */
$keep = preg_replace('/[^a-z0-9]/', '', strtolower((string) ($_POST['keep'] ?? '')));
if ($keep !== '' && !$admin) {
    fstore_json(array('ok' => false, 'error' => '只有号主可以覆盖已有文件'), 403);
}
if ($keep !== '' && count($files) > 1) {
    fstore_json(array('ok' => false, 'error' => 'keep 模式一次只能传一个文件'), 400);
}

$results = array(); $errs = array();
foreach ($files as $f) {
    if (!isset($f['error']) || $f['error'] !== UPLOAD_ERR_OK) {
        $why = isset($f['error']) && $f['error'] === UPLOAD_ERR_INI_SIZE ? '超过 PHP 上传上限' : '上传失败';
        $errs[] = ((isset($f['name']) ? $f['name'] : '?') . '：' . $why);
        continue;
    }
    if ($keep !== '') {
        $r = fstore_replace($keep, $f['tmp_name'], (string) $f['name'], (int) $f['size'], $cfg);
    } else {
        /* 访客不许挑库也不许挑短码：走默认 self + 随机码 */
        $ex = $admin ? $extra : array('lib' => 'self', 'code' => '');
        $r = fstore_ingest($f['tmp_name'], (string) $f['name'], $note, $exp_days, $admin, $pv_in,
                           (int) $f['size'], $cfg, $ex);
    }
    if (!empty($r['ok'])) { $results[] = $r['item']; }
    else { $errs[] = $f['name'] . '：' . (isset($r['error']) ? $r['error'] : '保存失败'); }
}

/* 至少成功一个才扣配额（旧版在解析文件之前就扣，空请求/失败上传照样吃次数） */
if ($results && !$admin) { fstore_quota_bump(fstore_ip()); }

fstore_json(array('ok' => (count($results) > 0), 'list' => $results, 'errors' => $errs,
    'count' => count($results), 'total' => count(fstore_load())));
