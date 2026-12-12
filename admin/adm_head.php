<?php
/**
 * 后台公共 HTML 头（Wave4 建，Wave6 参数化 · 2026-11-09）
 *
 * adm_head($title, $style=null, $styleAfter=null, $robots='noindex')
 *   $style      —— <style> 在 admin.css 之前（多数页）
 *   $styleAfter —— <style> 在 admin.css 之后（mail 的历史顺序，保留其级联语义）
 *   $robots=''  —— 不输出 robots meta（friends）；'noindex,nofollow'（cockpit）
 * 输出到 <div class="wrap"> 为止；nav/back 行留在各页。
 */
function adm_head($title, $style = null, $styleAfter = null, $robots = 'noindex') {
    echo '<!doctype html>' . "\n"
       . '<html lang="zh-CN"><head>' . "\n"
       . '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">' . "\n"
       . '<title>' . $title . '</title>';
    if ($robots !== '') {
        echo '<meta name="robots" content="' . $robots . '">';
    }
    echo "\n";
    if ($style !== null && $style !== '') {
        echo '<style>' . $style . '</style>' . "\n";
    }
    echo '<link rel="stylesheet" href="admin.css">' . "\n";
    // 设计升级层：统一前台的「信笺·夜读」语言 + 修好深色模式（2026-11-17）
    echo '<link rel="stylesheet" href="theme2.css">' . "\n";
    if ($styleAfter !== null && $styleAfter !== '') {
        echo '<style>' . $styleAfter . '</style>' . "\n";
    }
    echo '</head><body><div class="wrap">' . "\n";
}
