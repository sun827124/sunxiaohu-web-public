<?php
/**
 * 图床 · 上传端（兼容层 —— 已合并进文件库）
 *
 * 2026-11-01 起上传统一走 api/file_upload.php（存 /home/files，图片同样剥 EXIF/GPS）。
 * 这里把「同一份请求」原样转交给统一上传端：PHP 已经把 multipart 解析进 $_FILES/$_POST 了，
 * 所以直接 include 即可 —— 老的调用方（无论用 Cookie 还是 POST secret=）行为完全不变。
 *
 *   POST /api/img_upload.php?secret=…  （或后台 Cookie）
 *     files[] / file、exp_days、name   → 与 api/file_upload.php 完全一致
 */
require __DIR__ . '/bootstrap.php';

require __DIR__ . '/file_upload.php';