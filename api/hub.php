<?php
/**
 * 文件库中枢 · 四库统一接口（2026-12-09）
 *
 * 号主把站点改成自用，文件库从「一个大杂烩列表」拆成四个库：
 *   self  自传      —— 我主动上传的文件（原 upload.html / files.html 那条路）
 *   relay 中转      —— 服务器替我抓下来的（/root/bin/relay.py 那条路）
 *   run   可运行    —— 脚本本体（Python / PHP / Node / Shell / Ruby / Perl / Lua），可编辑、可执行
 *   doc   对接文档  —— 专门放交接文档，短码固定、不对外、同步脚本认这个库
 *
 * 短链全部可自定义（a=setcode）：改短码会连磁盘文件名一起原子改名，
 * 老短码立刻失效，新短码立刻可用；命中交接文档映射表时一并回写。
 *
 * 鉴权：全部动作仅号主（后台 Cookie / ?secret= / X-Admin-Secret）。
 *       站点已转为自用，所以这里刻意不给访客留只读后门。
 *
 * 端点（GET/POST 同义，取 $_REQUEST）：
 *   a=list   [lib=self|relay|run|doc|all] [tag=标签]  → {ok, libs, counts, tags, list[]}
 *   a=stats                                  → {ok, counts, bytes, disk}
 *   a=setcode c=<旧码> new=<新码>            → {ok, code}
 *   a=setlib  c=<码> lib=<库>                → {ok, lib}
 *   a=setname c=<码> name=<显示名>           → {ok, name}
 *   a=setags  c=<码> tags=<逗号分隔>          → {ok, tags}   （A8 库内标签分组）
 *   a=del     c=<码>                         → {ok, deleted}
 *   a=raw     c=<码>                         → {ok, text, ext, size}（仅文本类，≤256KB）
 *   a=save    c=<码> text=<内容>             → {ok, size}（原地覆盖脚本内容，短码不变）
 */
require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/file_store.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

/* ---------------- 常量 ---------------- */

function hub_libs() {
    return array(
        'self'  => array('t' => '自传',    'icon' => '📤', 'desc' => '我主动传上来的普通文件'),
        'relay' => array('t' => '中转',    'icon' => '🛰', 'desc' => '服务器替我抓下来的'),
        'run'   => array('t' => '可预览',  'icon' => '⚙️', 'desc' => '网页 / 脚本，能在浏览器里直接跑'),
        'doc'   => array('t' => '文档 MD', 'icon' => '📜', 'desc' => '所有 Markdown 文档，短码可自定义'),
    );
}

/** 脚本类扩展名 → 运行时。没列进来的一律不可执行。 */
function hub_runtimes() {
    return array(
        'py' => 'python3', 'pyw' => 'python3',
        'php' => 'php', 'phtml' => 'php',
        'js' => 'node', 'mjs' => 'node', 'cjs' => 'node',
        'sh' => 'bash', 'bash' => 'bash',
        'rb' => 'ruby',
        'pl' => 'perl', 'pm' => 'perl',
        'lua' => 'luajit',
    );
}

/** 能在浏览器里直接渲染预览的（网页三件套 + SVG），不需要跑服务端运行时 */
function hub_web_ext() {
    return array('html' => 1, 'htm' => 1, 'svg' => 1, 'xhtml' => 1,
                 'css' => 1, 'js' => 1, 'mjs' => 1);
}

/** Markdown 家族：全部归「文档 MD」库 */
function hub_md_ext() {
    return array('md' => 1, 'markdown' => 1, 'mdown' => 1, 'mkd' => 1, 'mkdn' => 1);
}

/** 可以当文本读/改的扩展名 */
function hub_text_ext() {
    return array('py','pyw','php','phtml','js','mjs','cjs','sh','bash','rb','pl','pm','lua',
        'txt','md','markdown','mdown','csv','log','json','nfo','yml','yaml','ini','conf','toml','sql','html','htm','css','xml','ts','tsx','vue');
}

/** 短码黑名单：与站点顶层路径 / 路由前缀撞车的词一律不给 */
function hub_reserved() {
    return array('api','admin','d','v','relay','ai','c','manage','private','css','js','data',
        'uploads','ace','files','index','article','search','stats','status','games','message',
        'music','gallery','notes','links','upload','explore','analytics','changelog','sitemap',
        'robots','sw','manifest','favicon','feed','tags','archive','ranking','offline','404');
}

/**
 * 推断条目属于哪个库（老条目没有 lib 字段）。
 * 判定顺序：显式 lib → relay 痕迹 → 扩展名（md/网页/脚本）→ 交接文档映射 → 自传
 *
 * 【2026-12-09 号主澄清后的规则】
 *   · 所有 .md（含 .markdown/.mdown/.mkd/.mkdn）一律归「文档 MD」库 ——
 *     "对接文档库"不是只给三份交接文档用的，是**全部 MD** 的存放处
 *   · .html/.htm/.svg/.css/.js 归「可预览」库 —— 号主要的是"传上去能在浏览器里看"
 *   · .py/.php/.sh/... 也归「可预览」库（同一页里既能跑也能看）
 *   ⚠ 历史条目的 pv=hide 不动：库归属只影响分类展示，不影响访问权限。
 */
function hub_lib_of($code, $it) {
    if (isset($it['lib']) && $it['lib'] !== '') { return (string) $it['lib']; }
    if (isset($it['rl_run']) || isset($it['rl_st'])) { return 'relay'; }
    $e = strtolower((string) (isset($it['e']) ? $it['e'] : ''));
    if (isset(hub_md_ext()[$e])) { return 'doc'; }
    if (isset(hub_web_ext()[$e])) { return 'run'; }
    if (isset(hub_runtimes()[$e])) { return 'run'; }
    return 'self';
}

/** 归一化短码：小写字母/数字/连字符，2~24 位，首尾不能是 '-'（2026-12-09 放宽） */
function hub_code($raw) {
    $s = preg_replace('/[^a-z0-9-]/', '', strtolower((string) $raw));
    $s = trim($s, '-');
    $s = preg_replace('/-{2,}/', '-', $s);
    return (strlen($s) >= 2 && strlen($s) <= 24) ? $s : '';
}

/* ---------------- 鉴权 ---------------- */

if (!fstore_auth()) {
    fstore_json(array('ok' => false, 'error' => '仅号主可用，请先登录', 'need_login' => true), 403);
}

$act = '';
foreach (array('a', 'action') as $k) {
    if (isset($_REQUEST[$k])) { $act = (string) $_REQUEST[$k]; break; }
}
if ($act === '') { $act = 'list'; }

/* ---------------- 列表 ---------------- */

if ($act === 'list' || $act === 'stats') {
    $idx = fstore_load();
    $LIB = hub_libs();
    $RT  = hub_runtimes();
    $want = isset($_REQUEST['lib']) ? (string) $_REQUEST['lib'] : 'all';
    if (!isset($LIB[$want]) && $want !== 'all') { $want = 'all'; }

    $counts = array('self' => 0, 'relay' => 0, 'run' => 0, 'doc' => 0);
    $bytes  = array('self' => 0, 'relay' => 0, 'run' => 0, 'doc' => 0);
    $rows   = array();

    foreach ($idx as $code => $it) {
        if (!is_array($it)) { continue; }
        $lib = hub_lib_of($code, $it);
        if (!isset($counts[$lib])) { $counts[$lib] = 0; $bytes[$lib] = 0; }
        $sz = (int) (isset($it['s']) ? $it['s'] : 0);
        $counts[$lib]++;
        $bytes[$lib] += $sz;

        if ($want !== 'all' && $want !== $lib) { continue; }

        $ext = strtolower((string) (isset($it['e']) ? $it['e'] : ''));
        $tk  = isset($it['tk']) ? (string) $it['tk'] : '';
        $pv  = isset($it['pv']) ? (string) $it['pv'] : 'pub';
        if ($pv === '') { $pv = 'hide'; }
        $suf = ($pv === 'hide' && $tk !== '') ? ('?k=' . $tk) : '';

        $rl = null;
        if (isset($it['rl_st'])) {
            $rl = array(
                'st'  => (string) $it['rl_st'],
                'pct' => (int) (isset($it['rl_pct']) ? $it['rl_pct'] : 0),
                'sz'  => (int) (isset($it['rl_sz']) ? $it['rl_sz'] : 0),
                'tot' => (int) (isset($it['rl_tot']) ? $it['rl_tot'] : 0),
                'err' => (string) (isset($it['rl_err']) ? $it['rl_err'] : ''),
                'run' => (string) (isset($it['rl_run']) ? $it['rl_run'] : ''),
            );
        }

        /* A8：标签是条目自带的字符串数组；老条目没有就是空数组 */
        $tags = array();
        if (isset($it['tags']) && is_array($it['tags'])) {
            foreach ($it['tags'] as $tg) {
                $tg = trim((string) $tg);
                if ($tg !== '') { $tags[] = $tg; }
            }
        }
        /* ?tag=xxx 过滤（在库里再分一层） */
        $wantTag = isset($_REQUEST['tag']) ? trim((string) $_REQUEST['tag']) : '';
        if ($wantTag !== '' && !in_array($wantTag, $tags, true)) { continue; }

        $rows[] = array(
            'c'    => (string) $code,
            'tags' => $tags,
            'n'    => (string) (isset($it['n']) ? $it['n'] : (isset($it['on']) ? $it['on'] : '')),
            'on'   => (string) (isset($it['on']) ? $it['on'] : ''),
            'e'    => $ext,
            's'    => $sz,
            'os'   => (int) (isset($it['os']) ? $it['os'] : 0),
            'w'    => (int) (isset($it['w']) ? $it['w'] : 0),
            'h'    => (int) (isset($it['h']) ? $it['h'] : 0),
            'at'   => (int) (isset($it['at']) ? $it['at'] : 0),
            'v'    => (int) (isset($it['v']) ? $it['v'] : 0),
            'up'   => (int) (isset($it['up']) ? $it['up'] : 0),
            'pv'   => $pv,
            'tk'   => $tk,
            'lib'  => $lib,
            'thumb'=> !empty($it['t']),
            'run'  => isset($RT[$ext]) ? $RT[$ext] : '',
            'web'  => isset(hub_web_ext()[$ext]),
            'md'   => isset(hub_md_ext()[$ext]),
            'text' => in_array($ext, hub_text_ext(), true),
            'rl'   => $rl,
            'url'  => '/d/' . $code . $suf,
            'view' => '/v/' . $code . $suf,
            /* 网页条目额外给一个「直接渲染」地址：/p/<code> 用 text/html 直出，
               适合纯静态页面（带相对资源的话把同目录文件一起传上来即可）。 */
            'page' => isset(hub_web_ext()[$ext]) ? ('/p/' . $code . $suf) : '',
        );
    }

    /* 排序：占位/下载中永远在最前（要看得见进度），其余按时间倒序 */
    usort($rows, function ($a, $b) {
        $pa = ($a['rl'] && in_array($a['rl']['st'], array('pending', 'running'), true)) ? 1 : 0;
        $pb = ($b['rl'] && in_array($b['rl']['st'], array('pending', 'running'), true)) ? 1 : 0;
        if ($pa !== $pb) { return $pb - $pa; }
        return $b['at'] - $a['at'];
    });

    /* A8：当前库的标签清单（带计数），前端据此渲染筛选条 */
    $tagCount = array();
    foreach ($idx as $code => $it) {
        if (!is_array($it)) { continue; }
        if (isset($it['tags']) && is_array($it['tags'])) {
            foreach ($it['tags'] as $tg) {
                $tg = trim((string) $tg);
                if ($tg !== '') { $tagCount[$tg] = (isset($tagCount[$tg]) ? $tagCount[$tg] + 1 : 1); }
            }
        }
    }
    arsort($tagCount);

    /* D5：每库限额与用量，前端画进度条 + 上传前预检 */
    $quota = array();
    foreach (array('self', 'relay', 'run', 'doc') as $lk) {
        $cap = fstore_lib_cap($lk, fstore_cfg());
        $quota[$lk] = array(
            'used' => isset($bytes[$lk]) ? (int) $bytes[$lk] : 0,
            'max'  => (int) $cap['max_bytes'],
            'file_max' => (int) $cap['file_bytes'],
        );
    }

    $free = @disk_free_space(FS_DIR);
    $out = array(
        'ok'     => true,
        'libs'   => $LIB,
        'tags'   => $tagCount,
        'quota'  => $quota,
        'counts' => $counts,
        'bytes'  => $bytes,
        'total'  => count($idx),
        'disk_free' => (int) ($free === false ? 0 : $free),
        'runtimes'  => $RT,
    );
    if ($act === 'stats') { fstore_json($out); }
    $out['lib']  = $want;
    $out['list'] = $rows;
    fstore_json($out);
}

/* ---------------- D5 上传前预检 ----------------
   前端在真正开始分块上传之前问一次，超限就直接提示，
   不用等 2GB 传完才失败（也省流量）。 */
if ($act === 'check') {
    $lib = (string) (isset($_REQUEST['lib']) ? $_REQUEST['lib'] : 'auto');
    $size = (int) (isset($_REQUEST['size']) ? $_REQUEST['size'] : 0);
    $ext = preg_replace('/[^a-z0-9]/', '', strtolower((string) (isset($_REQUEST['ext']) ? $_REQUEST['ext'] : '')));
    if ($lib === 'auto') {
        static $md_q = array('md' => 1, 'markdown' => 1, 'mdown' => 1, 'mkd' => 1, 'mkdn' => 1);
        static $run_q = array('html' => 1, 'htm' => 1, 'xhtml' => 1, 'svg' => 1, 'css' => 1,
            'js' => 1, 'mjs' => 1, 'cjs' => 1, 'py' => 1, 'pyw' => 1, 'php' => 1, 'phtml' => 1,
            'sh' => 1, 'bash' => 1, 'rb' => 1, 'pl' => 1, 'pm' => 1, 'lua' => 1);
        $lib = isset($md_q[$ext]) ? 'doc' : (isset($run_q[$ext]) ? 'run' : 'self');
    }
    $cfg = fstore_cfg();
    $err = fstore_lib_check($lib, $size, $cfg);
    $free = @disk_free_space(FS_DIR);
    if ($err === null && $free !== false && $free < (int) $cfg['min_free_mb'] * 1048576) {
        $err = '磁盘剩余不足（保留 ' . (int) $cfg['min_free_mb'] . 'MB），暂不收新文件';
    }
    $cap = fstore_lib_cap($lib, $cfg);
    fstore_json(array('ok' => ($err === null), 'lib' => $lib, 'size' => $size,
        'error' => $err === null ? '' : $err,
        'used' => fstore_lib_used($lib), 'max' => $cap['max_bytes'],
        'file_max' => $cap['file_bytes'], 'disk_free' => (int) ($free === false ? 0 : $free)));
}

/* ---------------- 改短码（自定义短链） ---------------- */

if ($act === 'setcode') {
    $old = hub_code(isset($_REQUEST['c']) ? $_REQUEST['c'] : '');
    $new = hub_code(isset($_REQUEST['new']) ? $_REQUEST['new'] : '');
    if ($old === '') { fstore_json(array('ok' => false, 'error' => '原短码不合法'), 400); }
    if ($new === '') { fstore_json(array('ok' => false, 'error' => '新短码只能是 2~24 位小写字母数字'), 400); }
    if (in_array($new, hub_reserved(), true)) { fstore_json(array('ok' => false, 'error' => '「' . $new . '」是保留词，换一个'), 400); }
    if ($old === $new) { fstore_json(array('ok' => true, 'code' => $new, 'unchanged' => true)); }

    $idx = fstore_load();
    if (!isset($idx[$old])) { fstore_json(array('ok' => false, 'error' => '原短码不存在'), 404); }
    if (isset($idx[$new])) { fstore_json(array('ok' => false, 'error' => '新短码已被占用'), 409); }

    $it  = $idx[$old];
    $ext = preg_replace('/[^a-z0-9-]/', '', strtolower((string) (isset($it['e']) ? $it['e'] : 'bin')));
    if ($ext === '') { $ext = 'bin'; }

    /* 数据文件先改名：失败就不动索引，避免索引指向不存在的文件（那会 404 一片） */
    $src = FS_DIR . '/' . $old . '.' . $ext;
    $dst = FS_DIR . '/' . $new . '.' . $ext;
    if (is_file($src)) {
        if (!@rename($src, $dst)) {
            /* 跨设备/权限异常时退化为复制 + 删除，仍然失败就报错退出 */
            if (!(@copy($src, $dst) && @unlink($src))) {
                fstore_json(array('ok' => false, 'error' => '数据文件改名失败（检查 /home/files 权限）'), 500);
            }
        }
        @chmod($dst, 0640);
    }
    /* 缩略图跟着改（存在才改） */
    $ts = FS_DIR . '/' . $old . '_t.webp';
    if (is_file($ts)) { @rename($ts, FS_DIR . '/' . $new . '_t.webp'); }

    $moved = fstore_tx(function (&$x) use ($old, $new, $it) {
        if (!isset($x[$old])) { return false; }
        unset($x[$old]);
        $x[$new] = $it;
        return true;
    });
    if (!$moved) { fstore_json(array('ok' => false, 'error' => '索引写入失败'), 500); }

    /* 改短码后同步内容索引：把 hash 下的旧码换成新码，否则秒传会指向已失效的码 */
    $sha = (string) (isset($it['h']) ? $it['h'] : '');
    if ($sha !== '') { fstore_hash_del($sha, $old); fstore_hash_add($sha, $new); }

    /* 交接文档映射表里若引用旧短码，顺手回写，免得 sync-handover.py 指着已失效的码 */
    $hp = FS_BASE . '/private/handover_codes.json';
    if (is_readable($hp)) {
        $m = json_decode((string) @file_get_contents($hp), true);
        if (is_array($m)) {
            $hit = false;
            foreach ($m as $k => $v) {
                if ((string) $v === $old) { $m[$k] = $new; $hit = true; }
            }
            if ($hit) {
                @file_put_contents($hp, json_encode($m, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
                @chmod($hp, 0640);
                $hc = FS_BASE . '/private/handover_code.txt';
                if (is_readable($hc) && trim((string) @file_get_contents($hc)) === $old) {
                    @file_put_contents($hc, $new, LOCK_EX);
                    @chmod($hc, 0640);
                }
            }
        }
    }

    fstore_json(array('ok' => true, 'code' => $new, 'from' => $old));
}

/* ---------------- 换库 ---------------- */

if ($act === 'setlib') {
    $c   = hub_code(isset($_REQUEST['c']) ? $_REQUEST['c'] : '');
    $lib = (string) (isset($_REQUEST['lib']) ? $_REQUEST['lib'] : '');
    $LIB = hub_libs();
    if ($c === '') { fstore_json(array('ok' => false, 'error' => '短码不合法'), 400); }
    if (!isset($LIB[$lib])) { fstore_json(array('ok' => false, 'error' => '库必须是 ' . implode('/', array_keys($LIB))), 400); }
    $r = fstore_tx(function (&$x) use ($c, $lib) {
        if (!isset($x[$c])) { return false; }
        $x[$c]['lib'] = $lib;
        return true;
    });
    if (!$r) { fstore_json(array('ok' => false, 'error' => '短码不存在'), 404); }
    fstore_json(array('ok' => true, 'code' => $c, 'lib' => $lib));
}

/* ---------------- A8 设置标签 ---------------- */

if ($act === 'setags') {
    $c = hub_code(isset($_REQUEST['c']) ? $_REQUEST['c'] : '');
    if ($c === '') { fstore_json(array('ok' => false, 'error' => '短码不合法'), 400); }
    $raw = isset($_REQUEST['tags']) ? (string) $_REQUEST['tags'] : '';
    /* 支持逗号/中文逗号/空格分隔；去重、去空、每个最长 20 字、最多 12 个 */
    $parts = preg_split('/[,，\s]+/u', $raw);
    $tags = array();
    foreach ((array) $parts as $t) {
        $t = trim((string) $t);
        if ($t === '') { continue; }
        if (function_exists('mb_substr')) { $t = mb_substr($t, 0, 20, 'UTF-8'); }
        if (!in_array($t, $tags, true)) { $tags[] = $t; }
        if (count($tags) >= 12) { break; }
    }
    $r = fstore_tx(function (&$x) use ($c, $tags) {
        if (!isset($x[$c])) { return false; }
        if ($tags) { $x[$c]['tags'] = $tags; }
        else { unset($x[$c]['tags']); }
        return true;
    });
    if (!$r) { fstore_json(array('ok' => false, 'error' => '短码不存在'), 404); }
    fstore_json(array('ok' => true, 'c' => $c, 'tags' => $tags));
}

/* ---------------- 改显示名 ---------------- */

if ($act === 'setname') {
    $c = hub_code(isset($_REQUEST['c']) ? $_REQUEST['c'] : '');
    $n = clean_text(isset($_REQUEST['name']) ? $_REQUEST['name'] : '', 80);
    if ($c === '') { fstore_json(array('ok' => false, 'error' => '短码不合法'), 400); }
    if ($n === '') { fstore_json(array('ok' => false, 'error' => '名字不能为空'), 400); }
    $r = fstore_tx(function (&$x) use ($c, $n) {
        if (!isset($x[$c])) { return false; }
        $x[$c]['n'] = $n;
        return true;
    });
    if (!$r) { fstore_json(array('ok' => false, 'error' => '短码不存在'), 404); }
    fstore_json(array('ok' => true, 'code' => $c, 'name' => $n));
}

/* ---------------- 删除 ---------------- */

if ($act === 'del') {
    $c = hub_code(isset($_REQUEST['c']) ? $_REQUEST['c'] : '');
    if ($c === '') { fstore_json(array('ok' => false, 'error' => '短码不合法'), 400); }
    $idx = fstore_load();
    if (!isset($idx[$c])) { fstore_json(array('ok' => false, 'error' => '短码不存在'), 404); }
    $ext = preg_replace('/[^a-z0-9-]/', '', strtolower((string) (isset($idx[$c]['e']) ? $idx[$c]['e'] : 'bin')));
    if ($ext === '') { $ext = 'bin'; }
    $sha = (string) (isset($idx[$c]['h']) ? $idx[$c]['h'] : '');
    @unlink(FS_DIR . '/' . $c . '.' . $ext);
    @unlink(FS_DIR . '/' . $c . '_t.webp');
    @unlink(FS_DIR . '/' . $c . '_t.' . $ext);
    fstore_tx(function (&$x) use ($c) { unset($x[$c]); return true; });
    /* A4：从内容索引里摘掉这个短码。同一份内容若还被别的短码引用（硬链接 links>1），
       文件本体其实还在，其余短码照常可访问 —— unlink 只掉一个链接。 */
    if ($sha !== '') { fstore_hash_del($sha, $c); }
    fstore_json(array('ok' => true, 'deleted' => $c));
}

/* ---------------- 读/写脚本内容（可运行库用） ---------------- */

if ($act === 'raw') {
    $c = hub_code(isset($_REQUEST['c']) ? $_REQUEST['c'] : '');
    if ($c === '') { fstore_json(array('ok' => false, 'error' => '短码不合法'), 400); }
    $idx = fstore_load();
    if (!isset($idx[$c])) { fstore_json(array('ok' => false, 'error' => '短码不存在'), 404); }
    $ext = strtolower((string) (isset($idx[$c]['e']) ? $idx[$c]['e'] : ''));
    if (!in_array($ext, hub_text_ext(), true)) {
        fstore_json(array('ok' => false, 'error' => '该类型不支持文本编辑（' . $ext . '）'), 415);
    }
    $p = FS_DIR . '/' . $c . '.' . preg_replace('/[^a-z0-9-]/', '', $ext);
    if (!is_readable($p)) { fstore_json(array('ok' => false, 'error' => '文件不存在'), 404); }
    $sz = (int) @filesize($p);
    $fp = @fopen($p, 'rb');
    $text = $fp ? (string) fread($fp, 262144) : '';
    if ($fp) { fclose($fp); }
    if (function_exists('mb_check_encoding') && !mb_check_encoding($text, 'UTF-8')) {
        $text = (string) @mb_convert_encoding($text, 'UTF-8', 'GB18030,UTF-8');
    }
    fstore_json(array('ok' => true, 'c' => $c, 'e' => $ext, 'size' => $sz,
        'truncated' => $sz > 262144, 'text' => $text));
}

if ($act === 'save') {
    $c = hub_code(isset($_REQUEST['c']) ? $_REQUEST['c'] : '');
    $text = isset($_REQUEST['text']) ? (string) $_REQUEST['text'] : '';
    if ($c === '') { fstore_json(array('ok' => false, 'error' => '短码不合法'), 400); }
    $idx = fstore_load();
    if (!isset($idx[$c])) { fstore_json(array('ok' => false, 'error' => '短码不存在'), 404); }
    $ext = strtolower((string) (isset($idx[$c]['e']) ? $idx[$c]['e'] : ''));
    if (!in_array($ext, hub_text_ext(), true)) {
        fstore_json(array('ok' => false, 'error' => '该类型不支持文本编辑'), 415);
    }
    $ext = preg_replace('/[^a-z0-9-]/', '', $ext);
    $p = FS_DIR . '/' . $c . '.' . $ext;
    $tmp = $p . '.save';
    if (@file_put_contents($tmp, $text) === false) { fstore_json(array('ok' => false, 'error' => '写入失败'), 500); }
    @chmod($tmp, 0640);
    if (!@rename($tmp, $p)) { @unlink($tmp); fstore_json(array('ok' => false, 'error' => '替换失败'), 500); }
    clearstatcache(true, $p);
    $sz = (int) @filesize($p);
    fstore_tx(function (&$x) use ($c, $sz) {
        if (!isset($x[$c])) { return false; }
        $x[$c]['s'] = $sz;
        $x[$c]['at'] = time();
        return true;
    });
    fstore_json(array('ok' => true, 'c' => $c, 'size' => $sz));
}

fstore_json(array('ok' => false, 'error' => '未知动作 a=' . $act), 400);
