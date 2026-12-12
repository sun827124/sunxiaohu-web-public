<?php
/**
 * 后台共享样式模块（Wave5 建，Wave6 全量统一 · 2026-11-09）
 * 每个函数原样返回对应页面收敛前的 <style> 内容（var_export 字节保真）。
 * 改这里 = 同时影响引用该函数的页面。
 */
function adm_style_files() {
    return '
input[type=number]{width:96px}
.tabs{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:10px}
.tab{font-size:12px;padding:4px 11px;border-radius:99px;border:1px solid var(--l);background:var(--s);cursor:pointer;color:var(--ink)}
.tab.on{background:var(--b);border-color:var(--b);color:#fff;font-weight:600}
.grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(172px,1fr));gap:10px}
.card .th{display:block;width:100%;height:112px;object-fit:cover;background:var(--s2);cursor:zoom-in;border:0}
.card .ph{display:flex;align-items:center;justify-content:center;height:112px;background:var(--s2);font-size:34px;cursor:pointer;text-decoration:none}
.card .in{padding:7px 8px}
.card .nm{font-size:11.5px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.card .mt{font-size:10.5px;color:var(--m);margin-top:2px}
.card .ac{display:flex;gap:4px;margin-top:6px}
.card .ac button{flex:1}
.badge{position:absolute;top:6px;left:6px;font-size:10px;padding:1px 6px;border-radius:99px;background:rgba(18,161,80,.9);color:#fff}
.badge.exp{background:rgba(180,83,9,.9)}
.badge.tp{top:6px;left:auto;right:6px;background:rgba(38,37,31,.75)}
.stat{display:flex;gap:14px;flex-wrap:wrap;font-size:12.5px;color:var(--m);margin-bottom:10px}
.stat b{color:var(--ink);font-variant-numeric:tabular-nums}
.lb{position:fixed;inset:0;background:rgba(20,18,14,.86);display:none;align-items:center;justify-content:center;z-index:99;padding:20px}
.lb.on{display:flex}
.lb iframe{width:92%;height:92%;background:var(--s);border:0;border-radius:8px}
.warn{background:var(--s)beb;border:1px solid #fde68a;color:#92400e;padding:10px 12px;border-radius:9px;font-size:12.5px;line-height:1.7}
code.inl{background:var(--s2);padding:1px 5px;border-radius:4px;font-size:11.5px}
';
}
function adm_style_mini() {
    return '
.tagline{display:flex;gap:6px;flex-wrap:wrap}
';
}
function adm_style_alert_rules() {
    return '
.mut{color:var(--m);font-size:12.5px}
input[type=number]{width:74px;padding:5px 7px;border:1px solid var(--l);border-radius:7px;font:13px inherit}
label.sw{display:inline-flex;align-items:center;gap:5px;cursor:pointer}
.sev{display:inline-block;padding:1px 8px;border-radius:99px;font-size:11px;color:#fff}
.on{color:#166534;background:#dcfce7}.off{color:var(--m);background:#f3f4f6}
.hist{font-size:11.5px;color:var(--m)}
.msg{background:#eff6ff;border:1px solid #bfdbfe;color:#1e40af;border-radius:8px;padding:9px 12px;margin-top:12px;font-size:13px}
@media(max-width:640px){td,th{padding:6px 3px;font-size:11.5px}.wrap{padding:12px 8px}}
';
}
function adm_style_cockpit() {
    return '
.mut{color:var(--m);font-size:12.5px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px;margin:16px 0}
.kpi{background:var(--s);border:1px solid var(--l);border-radius:12px;padding:13px 15px}
.kpi .v{font-size:22px;font-weight:700;line-height:1.2}
.kpi .l{font-size:12px;color:var(--m);margin-top:2px}
.kpi.good .v{color:#0a7d3b}.kpi.bad .v{color:#b91c1c}.kpi.warn .v{color:#92400e}
.sec{background:var(--s);border:1px solid var(--l);border-radius:12px;padding:15px 17px;margin-top:14px}
.sec h2{font-size:14.5px;margin:0 0 10px;display:flex;align-items:center;gap:8px}
.sec h2 a{margin-left:auto;font-size:12px;color:#2563eb;text-decoration:none;font-weight:400}
.chart{display:flex;align-items:flex-end;gap:2px;height:64px}
.chart i{flex:1;background:linear-gradient(180deg,#f6c177,#dc2626);border-radius:2px 2px 0 0;min-height:2px;opacity:.85}
.chart i:hover{opacity:1}
code{font:12px ui-monospace,Consolas,monospace;background:#f8fafc;padding:1px 5px;border-radius:5px}
.pill.red{background:#fee2e2;color:#b91c1c}.pill.amber{background:#fef3c7;color:#92400e}.pill.green{background:#dcfce7;color:#166534}
.dot{display:inline-block;width:9px;height:9px;border-radius:50%;margin-right:6px;vertical-align:1px}
.dot.g{background:#10b981}.dot.r{background:#ef4444}.dot.y{background:#f59e0b}
.nav{display:flex;gap:8px;flex-wrap:wrap;margin-top:14px}
.nav a{background:var(--s);border:1px solid var(--l);border-radius:10px;padding:9px 14px;text-decoration:none;color:#1f2328;font-size:13px}
.nav a:hover{border-color:#2563eb;color:#2563eb}
.fails{font-size:12px;color:#b91c1c;margin-top:6px}
.story{background:var(--s);border:1px solid #eee4d0;border-radius:9px;padding:9px 12px;margin-top:7px;font-size:12.5px;line-height:1.7}
@media (max-width:640px){.grid{grid-template-columns:1fr 1fr}}
';
}
function adm_style_friends() {
    return '
.tabs{display:flex;gap:8px;flex-wrap:wrap;margin-bottom:14px}
.tabs a{padding:5px 13px;border-radius:999px;border:1px solid #e5e3da;text-decoration:none;color:#26251f;font-size:13px;background:var(--s)}
.tabs a.on{border-color:#12a150;background:#e9f7ef;color:#0a7d3b;font-weight:600}
.badge{display:inline-block;padding:1px 9px;border-radius:999px;font-size:11.5px;border:1px solid currentColor}
button,.btn{border:1px solid #d0ecd9;background:#e9f7ef;color:#0a7d3b;border-radius:7px;padding:3px 10px;font-size:12px;cursor:pointer;text-decoration:none;display:inline-block}
.msg{background:#e9f7ef;border:1px solid #d0ecd9;color:#0a7d3b;padding:8px 12px;border-radius:8px;margin-bottom:12px;font-size:13px}
.small{font-size:11.5px;color:var(--m)}
pre{white-space:pre-wrap;word-break:break-all;font-size:11.5px;margin:0;font-family:inherit}
';
}
function adm_style_honeypot() {
    return '
h3{font-size:15px;margin:14px 0 6px}h4{font-size:13.5px;margin:12px 0 5px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:10px}
.kpi{border:1px solid var(--l);border-radius:10px;padding:10px 12px}
.kpi b{display:block;font-size:21px;font-variant-numeric:tabular-nums}
.kpi span{font-size:11.5px;color:var(--m)}
tr:last-child td{border-bottom:0}
code,.mono{font-family:ui-monospace,Consolas,monospace;font-size:11.5px;word-break:break-all}
.tag{display:inline-block;padding:1px 8px;border-radius:99px;font-size:11px;border:1px solid currentColor;white-space:nowrap}
.tag.on{color:var(--bd);background:var(--b50)}
.tag.off{color:var(--bad);background:var(--bad50)}
.tag.am{color:var(--am);background:var(--am50)}
.tag.gray{color:var(--m)}
button,input,select,textarea{font:inherit;font-size:12.5px;padding:6px 10px;border:1px solid var(--l);border-radius:8px;background:var(--s);color:var(--ink)}
button.am{background:var(--am50);border-color:var(--am100);color:var(--am)}
label{font-size:12px;color:var(--m)}
.flash{background:var(--b50);border:1px solid var(--b100);color:var(--bd);padding:8px 12px;border-radius:8px;margin-bottom:12px;font-size:13px}
.warn{background:var(--am50);border:1px solid var(--am100);color:var(--am);padding:9px 12px;border-radius:9px;font-size:12.5px;line-height:1.6;margin-bottom:12px}
canvas{width:100%;height:88px;display:block}
.bar{height:5px;background:var(--s2);border-radius:99px;overflow:hidden;min-width:50px}
.bar i{display:block;height:100%;background:var(--b);border-radius:99px}
.ai{background:linear-gradient(180deg,var(--s),var(--s2));border:1px solid var(--am100);border-radius:12px;padding:14px 16px;margin-bottom:12px}
.ai h2{display:flex;align-items:center;gap:7px}
.ai .body{font-size:13.5px;line-height:1.75}
.ai .body p{margin:0 0 9px}
.ai .body ul{margin:0 0 9px;padding-left:20px}
.ai .body li{margin:3px 0}
.ai .body code{background:var(--s2);padding:1px 5px;border-radius:4px;font-size:12px}
.ai .body b{color:var(--am)}
.ai .meta{font-size:11px;color:var(--m);margin-top:10px;padding-top:8px;border-top:1px dashed var(--am100)}
details{border:1px solid var(--l);border-radius:10px;margin-bottom:9px;background:var(--s);overflow:hidden}
details summary{cursor:pointer;padding:10px 12px;font-size:13px;display:flex;align-items:center;gap:8px;flex-wrap:wrap;list-style:none}
details summary::-webkit-details-marker{display:none}
details summary::before{content:\'▸\';color:var(--m);font-size:11px}
details[open] summary::before{content:\'▾\'}
details summary:hover{background:var(--s2)}
.dbox{padding:0 12px 12px;border-top:1px dashed var(--l)}
.atk{border:1px solid var(--am100);border-left:3px solid var(--am);border-radius:8px;padding:9px 11px;margin-top:8px;background:var(--s)}
.atk .t{font-weight:600;font-size:12.5px;display:flex;align-items:center;gap:7px;flex-wrap:wrap}
.atk .r{margin-top:5px;font-size:12px;line-height:1.6}
.atk .r b{color:var(--am);font-weight:600}
.sev5{background:var(--bad);color:#fff}.sev4{background:#ea580c;color:#fff}.sev3{background:#ca8a04;color:#fff}
.sev2{background:#65a30d;color:#fff}.sev1{background:var(--m);color:#fff}
.sev0{background:#cbd5e1;color:#334155}
.loghd{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:10px}
.logrow{border:1px solid var(--l);border-radius:9px;padding:9px 11px;margin-bottom:7px;font-size:12px;background:var(--s)}
.logrow .l1{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.logrow .m{font-weight:700;min-width:44px}
.logrow .m.POST{color:var(--bad)}.logrow .m.GET{color:var(--bd)}
.logrow .kv{margin-top:5px;font-size:11.5px;color:var(--m);line-height:1.7}
.logrow pre{margin:6px 0 0;padding:7px 9px;background:#26251f;color:#ecead9;border-radius:6px;font-size:11px;white-space:pre-wrap;word-break:break-all;max-height:150px;overflow:auto}
.badge{font-size:10.5px;padding:1px 6px;border-radius:4px;background:var(--am50);color:var(--am)}

/* ===== 精简视图（手机友好）===== */
body.simple-mode .sec:not([data-keep]) { display: none !important; }
body.simple-mode .sec[data-keep] { border-color: #a7f3d0; box-shadow: 0 0 0 1px #a7f3d0 inset; }
body.simple-mode .sec[data-keep] > h2 { font-size: 15px; }
.simple-toggle {
  position: fixed !important; top: 10px !important; right: 10px !important;
  left: auto !important; float: none !important; z-index: 9999 !important;
  display: inline-flex; align-items: center; gap: 6px;
  padding: 8px 14px; border-radius: 999px; border: 1px solid #d1d5db;
  background: rgba(255,255,255,.97); color: #1f2328; font-size: 13px;
  box-shadow: 0 2px 10px rgba(0,0,0,.10); cursor: pointer; user-select: none;
}
.simple-toggle.on { background: #0a7d3b; color: #fff; border-color: #0a7d3b; }
@media (max-width: 700px) {
  body.simple-mode .adm-nav { display: none; }
  .simple-toggle { padding: 7px 12px; font-size: 12px; }
}
/* 精简模式：表格只留前 8 行 */
body.simple-mode table tr:nth-child(n+9) { display: none !important; }
body.simple-mode .sec table { font-size: 11.5px; }

/* ===== 手机横向溢出修复（面板表格宽 493px 会撑破视口）===== */
@media (max-width: 700px) {
  body { overflow-x: hidden; }
  table { display: block; width: 100%; max-width: 100%; overflow-x: auto;
          -webkit-overflow-scrolling: touch; white-space: nowrap; }
  table td, table th { white-space: nowrap; }
  pre, code { word-break: break-all; }
}
';
}
function adm_style_mail() {
    return '
.tbl{width:100%;border-collapse:collapse;font-size:13px}
.tbl th{text-align:left;color:var(--m);font-weight:500;padding:6px 7px;border-bottom:1px solid var(--l);font-size:11.5px}
.tbl td{padding:9px 7px;border-bottom:1px solid #f4f2ea;vertical-align:top}
.tbl tr:hover td{background:rgba(18,161,80,.035)}
.badge{display:inline-block;padding:0 7px;border-radius:99px;font-size:11px;border:1px solid rgba(18,161,80,.3);color:#0a7d3b;background:#e9f7ef}
';
}
function adm_style_system() {
    return '
.hd{display:flex;align-items:flex-end;justify-content:space-between;flex-wrap:wrap;gap:8px}
.ctrl{display:flex;gap:8px;align-items:center}
select,button{font:inherit;font-size:12.5px;padding:5px 10px;border:1px solid var(--line);border-radius:8px;background:var(--surface);color:var(--ink);cursor:pointer}
button.pri{background:var(--brand);border-color:var(--brand);color:#fff}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:10px;margin-bottom:12px}
.card
.big{font-size:24px;font-weight:700;font-variant-numeric:tabular-nums;line-height:1.1}
.big small{font-size:12px;font-weight:400;color:var(--muted)}
.bar{height:6px;background:var(--s2);border-radius:99px;margin-top:8px;overflow:hidden}
.bar i{display:block;height:100%;border-radius:99px;background:var(--brand);transition:width .4s}
.bar i.w{background:#f59e0b}.bar i.b{background:var(--bad)}
.mono{font-variant-numeric:tabular-nums}
.kv{display:flex;justify-content:space-between;gap:10px;font-size:12.5px;padding:3px 0}
.kv span:first-child{color:var(--muted)}
.sec h3{font-size:13.5px;margin:0 0 10px;display:flex;align-items:center;gap:8px}
tr:last-child td{border-bottom:0}
.tag{display:inline-block;padding:1px 8px;border-radius:99px;font-size:11px;border:1px solid currentColor}
.tag.on{color:var(--brand7);background:var(--brand50)}
.tag.off{color:var(--bad);background:#fef2f2}
canvas{width:100%;height:120px;display:block}
.two{display:grid;grid-template-columns:1fr 1fr;gap:10px}
@media(max-width:640px){.two{grid-template-columns:1fr}}
.stale{background:#fef2f2;border-color:#fecaca;color:var(--bad)}
.err{background:#fef2f2;border:1px solid #fecaca;color:var(--bad);padding:10px 12px;border-radius:10px;font-size:13px}
.spark{font-size:11px;color:var(--muted);margin-top:4px}
';
}
function adm_style_tfa_setup() {
    return '
.mut{color:var(--m);font-size:12.5px}
.badge{display:inline-block;padding:2px 10px;border-radius:99px;font-size:12px;font-weight:600}
.on{background:#dcfce7;color:#166534}.off{background:#f3f4f6;color:var(--m)}
input{padding:8px 10px;border:1px solid var(--l);border-radius:8px;font:14px inherit;width:100%}
.g{background:#6b7280}.k{font:13px ui-monospace,Consolas,monospace;word-break:break-all;background:#f8fafc;border:1px solid var(--l);border-radius:8px;padding:10px;margin:6px 0}
.msg{background:#eff6ff;border:1px solid #bfdbfe;color:#1e40af;border-radius:8px;padding:10px 12px;margin-top:12px;font-size:13px}
.err{background:#fef2f2;border:1px solid #fecaca;color:#b91c1c;border-radius:8px;padding:10px 12px;margin-top:12px;font-size:13px}
table.rec{width:100%;border-collapse:collapse;font:13px ui-monospace,Consolas,monospace}
table.rec td{padding:5px 8px;border-bottom:1px solid #f3f4f6}
.used{color:#cbd5e1;text-decoration:line-through}
';
}
