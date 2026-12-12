#!/bin/bash
# ============================================================
# health.sh —— 服务器侧健康检查与告警（L5）
#
# 由 cron 每 2 分钟执行：
#   · push_age > 180s          → 本机 push_agent 停了（电脑关机/断网）
#   · 9000 无响应              → SSH 反向隧道断了
#   · adb=down                 → 手机无线 adb 掉了
#   · level < 30 且隧道在      → 低电，自动 /api/stop 并告警
#
# 告警走 postfix 的 /usr/sbin/sendmail（服务器已有通道，不引 webhook）。
# 同类告警 30 分钟内只发一次（logs/alert_state.json）。
# ============================================================
set -u

S=/www/wwwroot/sunxiaohu.top/ai
ST=$S/logs/alert_state.json
TO="<REDACTED-EMAIL>"
FROM="admin@sunxiaohu.top"
NAME="HOK监控"
COOLDOWN=1800

mkdir -p "$S/logs"

# ---- 探针（一次 PHP 调用拿全部状态，避免多次读 JSON） ----
PROBE=$(/usr/bin/php "$S/probe.php" 2>/dev/null)
get() { echo "$PROBE" | grep -m1 "^$1=" | cut -d= -f2-; }

TUNNEL=$(get tunnel);  [ -z "${TUNNEL:-}" ] && TUNNEL=down
ADB=$(get adb);        [ -z "${ADB:-}" ] && ADB=down
LEVEL=$(get level);    [ -z "${LEVEL:-}" ] && LEVEL=-1
AGE=$(get push_age);   [ -z "${AGE:-}" ] && AGE=999999
RUNNING=$(get running);[ -z "${RUNNING:-}" ] && RUNNING=0

NOW=$(date +%s)

# ---- 冷却：同类告警 30 分钟内只发一次 ----
last_of() {
  /usr/bin/php -r '
    $f = $argv[1]; $k = $argv[2];
    $j = @json_decode(@file_get_contents($f), true) ?: [];
    echo isset($j[$k]) ? (int)$j[$k] : 0;
  ' "$ST" "$1" 2>/dev/null
}
mark_of() {
  /usr/bin/php -r '
    $f = $argv[1]; $k = $argv[2]; $t = (int)$argv[3];
    $j = @json_decode(@file_get_contents($f), true) ?: [];
    $j[$k] = $t;
    @file_put_contents($f, json_encode($j));
  ' "$ST" "$1" "$2" 2>/dev/null
}

mail_alert() {
  local key="$1" subj="$2" body="$3"
  local last
  last=$(last_of "$key")
  if [ "$((NOW - last))" -lt "$COOLDOWN" ]; then
    echo "[$(date '+%F %T')] skip $key (cooldown $((NOW - last))s)" >> "$S/logs/health.log"
    return 0
  fi
  {
    printf 'From: =?UTF-8?B?%s?= <%s>\r\n' "$(printf '%s' "$NAME" | base64 -w0)" "$FROM"
    printf 'To: %s\r\n' "$TO"
    printf 'Subject: =?UTF-8?B?%s?=\r\n' "$(printf '%s' "$subj" | base64 -w0)"
    printf 'Content-Type: text/plain; charset=utf-8\r\n'
    printf 'Content-Transfer-Encoding: base64\r\n\r\n'
    printf '%s\n' "$body" | base64 -w0
    printf '\r\n'
  } | /usr/sbin/sendmail -f "$FROM" "$TO" 2>>"$S/logs/health.log"

  if [ $? -eq 0 ]; then
    mark_of "$key" "$NOW"
    echo "[$(date '+%F %T')] ALERT mailed: $key / $subj" >> "$S/logs/health.log"
  else
    echo "[$(date '+%F %T')] mail FAILED: $key" >> "$S/logs/health.log"
  fi
}

# ---- 1. 推送断了（电脑关机 / 本机断网） ----
if [ "$AGE" -gt 180 ]; then
  mail_alert "push_down" \
    "[HOK] 本机推送已停 ${AGE}s（看板将只显示最后一帧）" \
    "本机 push_agent 已经 ${AGE} 秒没有推送。

可能原因：电脑关机 / 睡眠 / 断网 / push_agent 进程退出。
影响：https://sunxiaohu.top/ai/ 仍能打开，画面停在最后一帧。
恢复：本机重新启动 push_agent.py 即可，无需动服务器。

时间：$(date '+%F %T')
"
fi

# ---- 2. 隧道断了（但推送还在 = 隧道自身问题，更该查） ----
if [ "$TUNNEL" = "down" ] && [ "$AGE" -le 180 ]; then
  mail_alert "tunnel_down" \
    "[HOK] 反向隧道断了（9000 无响应，但推送仍在）" \
    "服务器 9000 端口无响应，但本机推送心跳仍新鲜（${AGE}s）。
说明 push_agent 活着、SSH 反向隧道断了。

排查：
  ss -lntp | grep 9000      # 应由 sshd 持有
  本机重启 bridge.py

时间：$(date '+%F %T')
"
fi

# ---- 3. 手机 adb 掉了 ----
if [ "$ADB" = "down" ]; then
  mail_alert "adb_down" \
    "[HOK] 手机 adb 掉了（需重新 adb connect）" \
    "服务器读到的 device.ok 为假：手机无线 adb 已断开。
看板会显示「离线 · empty output」。

恢复：本机执行
  adb connect <手机IP>:5555

时间：$(date '+%F %T')
"
fi

# ---- 4. 低电止损 ----
if [ "$LEVEL" -ge 0 ] && [ "$LEVEL" -lt 30 ]; then
  if [ "$TUNNEL" = "ok" ] && [ "$RUNNING" = "1" ]; then
    curl -s -m 6 -X POST http://127.0.0.1:9000/api/stop > /dev/null 2>&1
    echo "[$(date '+%F %T')] low battery ${LEVEL}% -> sent /api/stop" >> "$S/logs/health.log"
  fi
  mail_alert "low_battery" \
    "[HOK] 手机电量 ${LEVEL}%（已自动停跑）" \
    "手机电量降到 ${LEVEL}%，低于 30% 阈值。
已在隧道可用时调用 /api/stop 停止自动对局。

请接上电源（注意：本机实测充电电流仅 100mA，可能是线或充电头问题）。

时间：$(date '+%F %T')
"
fi

# ---- 5. 正常时也留一行，便于确认 cron 在跑 ----
echo "[$(date '+%F %T')] ok tunnel=$TUNNEL adb=$ADB level=$LEVEL age=${AGE} running=$RUNNING" >> "$S/logs/health.log"

# 日志自截断（保留最后 3000 行）
if [ -f "$S/logs/health.log" ] && [ "$(wc -l < "$S/logs/health.log")" -gt 4000 ]; then
  tail -n 3000 "$S/logs/health.log" > "$S/logs/health.log.tmp" && mv "$S/logs/health.log.tmp" "$S/logs/health.log"
fi

exit 0
