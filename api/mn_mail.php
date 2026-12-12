<?php
/**
 * 共用发信助手（各接口 require 本文件）
 * 说明：本机 Postfix 已配好 DKIM/SPF/DMARC + SRS，直接 mail() 即可。
 *       QQ 邮箱对陌生域名可能进垃圾箱，正文里统一带提醒。
 */
if (!defined('MN_CARD')) { define('MN_CARD', true); }

if (!function_exists('mn_mail')) {
    /**
     * @param string $to      收件人
     * @param string $subject 主题（UTF-8）
     * @param string $body    正文（UTF-8 纯文本）
     * @param string $from    发件地址
     * @param string $name    发件人显示名（UTF-8）
     */
    function mn_mail($to, $subject, $body, $from = 'admin@sunxiaohu.top', $name = '数字名片') {
        if ($to === '' || !preg_match('/^[^,\s<>\r\n]+@[^,\s<>\r\n]+\.[^,\s<>\r\n]+$/', $to)) {
            return false;
        }
        $enc = function ($s) {
            return '=?UTF-8?B?' . base64_encode(mb_convert_encoding($s, 'UTF-8', 'UTF-8')) . '?=';
        };
        $headers  = "From: " . $enc($name) . " <" . $from . ">\r\n";
        $headers .= "Reply-To: " . $from . "\r\n";
        $headers .= "X-Mailer: MN-Card\r\n";
        $headers .= "MIME-Version: 1.0\r\n";
        $headers .= "Content-Type: text/plain; charset=UTF-8\r\n";
        $headers .= "Content-Transfer-Encoding: 8bit\r\n";
        return @mail($to, $enc($subject), $body, $headers);
    }
}

if (!function_exists('mn_is_email')) {
    function mn_is_email($s) {
        $s = trim((string) $s);
        return $s !== '' && strlen($s) <= 120 && filter_var($s, FILTER_VALIDATE_EMAIL) !== false;
    }
}
