/**
 * js/helpers.js —— 前台公共小工具（重构 Wave3 · 2026-11-08）
 * 目前只收敛一件东西：10 个页面里逐字节相同的 esc()。
 * 定义体与收敛前完全一致（DOM 转义），全局函数声明，同步加载后立即可用。
 */
function esc(s){return String(s==null?'':s).replace(/[&<>"]/g,function(c){return{'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c];});}
