<?php
/**
 * 后台统一导航条（2026-11-08 v3：改用 admin.css 的类，不再写内联 style）
 * 用法：include 前设置 $ADM_NAV_CUR = 'index' 等键名
 */
if (!isset($ADM_NAV_CUR)) { $ADM_NAV_CUR = ''; }

$nav_groups = array(
    '内容' => array(
        'notes'    => array('notes.php',     '📝 随手记'),
        'media'    => array('media.php',     '🖼 相册'),
        'files'    => array('files.php',     '🗂 文件库'),
        'music'    => array('music.php',     '🎵 音乐'),
    ),
    '四库（2026-12-09）' => array(
        'hub_self'  => array('../files.html?lib=self',  '📤 自传'),
        'hub_relay' => array('../files.html?lib=relay', '🛰 中转'),
        'hub_run'   => array('../files.html?lib=run',   '⚙️ 可预览'),
        'hub_doc'   => array('../files.html?lib=doc',   '📜 文档 MD'),
    ),
    '互动' => array(
        'announce' => array('announce.php',  '📢 公告'),
        'linkreq'  => array('linkreq.php',   '🔗 友链'),
        'friends'  => array('friends.php',   '🙋 加好友'),
        'game'     => array('game.php',      '🎮 游戏'),
    ),
    '系统' => array(
        'index'    => array('index.php',     '📋 主后台'),
        'cockpit'  => array('cockpit.php',   '🛡 蜜罐驾驶舱'),
        'dash'     => array('../dashboard.html','🎛 站点驾驶舱'),
        'honeypot' => array('honeypot.php',  '🍯 蜜罐'),
        'ace'      => array('../ace/ace.php', '🎯 ACE 监控'),
        'arules'   => array('alert_rules.php','🔔 告警'),
        'system'   => array('system.php',    '🖥 服务器'),
        'api'      => array('api.php',       '🔌 接口'),
        'fs'       => array('fs.php',        '📦 闪送'),
        'tfa'      => array('tfa_setup.php', '🔐 2FA'),
        'mail'     => array('mail.php',      '📧 邮箱'),
    ),
);
?>
<div class="adm-nav">
<?php foreach ($nav_groups as $label => $items): ?>
  <div class="adm-grp">
    <span class="adm-glb"><?php echo $label; ?></span>
    <?php foreach ($items as $k => $v): ?>
      <a href="<?php echo $v[0]; ?>"<?php echo $k === $ADM_NAV_CUR ? ' class="on"' : ''; ?>><?php echo $v[1]; ?></a>
    <?php endforeach; ?>
  </div>
<?php endforeach; ?>
  <div class="adm-grp">
    <span class="adm-glb">外部</span>
    <a class="out" href="../" target="_blank" rel="noopener">🌐 看前台</a>
  </div>
</div>

<?php /* RT-BAR 实时刷新组件（所有后台页共享） */ include __DIR__ . '/rt.php'; ?>
