<?php
declare(strict_types=1);

namespace LiteWaf;

final class BlockPage
{
    private const MESSAGES = [
        403 => ['请求未通过站点安全检查', '当前请求被防火墙拦截。如果您正在正常浏览，可能是链接或提交的内容触发了安全规则。', '访问已拦截'],
        405 => ['请求方法不被允许', '当前操作方式不受支持，请通过页面上的按钮正常访问。', '请求方式受限'],
        413 => ['提交内容过大', '本次提交的数据超过了站点允许的大小，请精简后重试。', '提交内容超限'],
        414 => ['请求地址过长', '访问地址超出了系统限制，请返回首页重新进入。', '请求地址超长'],
        429 => ['请求过于频繁', '操作速度有些快，请稍候片刻再试。', '访问频率受限'],
        503 => ['服务暂时不可用', '安全服务暂时无法响应，请稍后再试。', '服务暂时不可用'],
    ];

    public static function render(int $status, int $retry = 0, string $host = '', string $rule = ''): string
    {
        if (!isset(self::MESSAGES[$status])) $status = 403;
        [$title, $desc, $label] = self::MESSAGES[$status];
        if ($status === 429 && $retry > 0) $desc = '操作速度有些快，请在 '.$retry.' 秒后重试。';

        $site = '站点安全防护';
        if ($host !== '' && strlen($host) <= 260
            && preg_match('/^(?:[a-z0-9](?:[a-z0-9.-]{0,251}[a-z0-9])?)(?::\d{1,5})?$/i', $host)) {
            $site = $host;
        }
        $rule = substr((string)preg_replace('/[^a-z0-9_-]/', '', strtolower($rule)), 0, 24);
        $ruleBadge = $rule !== ''
            ? '<span class="rule-chip">规则 <b>'.htmlspecialchars($rule, ENT_QUOTES, 'UTF-8').'</b></span>'
            : '';

        return strtr(self::TEMPLATE, [
            '{{STATUS}}' => (string)$status,
            '{{TITLE}}' => htmlspecialchars($title, ENT_QUOTES, 'UTF-8'),
            '{{DESC}}' => htmlspecialchars($desc, ENT_QUOTES, 'UTF-8'),
            '{{LABEL}}' => htmlspecialchars($label, ENT_QUOTES, 'UTF-8'),
            '{{HOST}}' => htmlspecialchars($site, ENT_QUOTES, 'UTF-8'),
            '{{RULE_BADGE}}' => $ruleBadge,
        ]);
    }

    private const TEMPLATE = <<<'HTML'
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="color-scheme" content="light dark">
<title>{{STATUS}} · {{TITLE}}</title>
<style>
:root{
  --bg:#eef2fb;--card:#ffffff;--ink:#17233d;--muted:#5f6c85;--line:#e3e9f5;
  --primary:#3155d4;--primary-deep:#2341b0;--soft:#f3f6fe;--soft-line:#e4ebfa;
  --shadow:0 34px 90px rgba(25,42,89,.16),0 6px 18px rgba(25,42,89,.06);
  --btn-ink:#52607a;
}
@media (prefers-color-scheme:dark){
  :root{
    --bg:#080d19;--card:#111a2d;--ink:#eef3ff;--muted:#9aa7c0;--line:#22304d;
    --primary:#7e9bff;--primary-deep:#a9bcff;--soft:#0e1729;--soft-line:#1d2b47;
    --shadow:0 34px 90px rgba(0,0,0,.55),0 6px 18px rgba(0,0,0,.35);
    --btn-ink:#c4cfe6;
  }
}
*{box-sizing:border-box}
html,body{min-height:100%}
body{
  margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:32px 20px;
  background:var(--bg);color:var(--ink);overflow-x:hidden;
  font:15px/1.65 -apple-system,BlinkMacSystemFont,"Segoe UI","PingFang SC","Hiragino Sans GB","Microsoft YaHei","Noto Sans SC",system-ui,sans-serif;
  -webkit-font-smoothing:antialiased;text-rendering:optimizeLegibility;
}
.bg{position:fixed;inset:0;pointer-events:none;overflow:hidden}
.bg::before{content:"";position:absolute;inset:0;background:
  radial-gradient(760px 520px at 8% -8%,rgba(91,140,255,.22),transparent 62%),
  radial-gradient(680px 480px at 96% 4%,rgba(123,108,246,.18),transparent 62%),
  radial-gradient(680px 480px at 50% 112%,rgba(18,184,134,.13),transparent 64%);}
.orb{position:absolute;border-radius:50%;filter:blur(8px);opacity:.55}
.orb-a{width:220px;height:220px;left:6%;top:14%;background:radial-gradient(circle at 35% 35%,rgba(255,255,255,.8),rgba(91,140,255,.15) 62%,transparent 70%)}
.orb-b{width:300px;height:300px;right:2%;bottom:6%;background:radial-gradient(circle at 40% 40%,rgba(255,255,255,.6),rgba(123,108,246,.12) 62%,transparent 72%)}
@media (prefers-color-scheme:dark){
  .bg::before{background:
    radial-gradient(760px 520px at 8% -8%,rgba(64,96,220,.28),transparent 62%),
    radial-gradient(680px 480px at 96% 4%,rgba(103,84,232,.24),transparent 62%),
    radial-gradient(680px 480px at 50% 112%,rgba(18,184,134,.12),transparent 64%);}
  .orb{opacity:.16}
}
.shell{position:relative;width:100%;max-width:900px}
.card{
  display:grid;grid-template-columns:296px minmax(0,1fr);width:100%;overflow:hidden;
  background:var(--card);border:1px solid var(--line);border-radius:28px;box-shadow:var(--shadow);
  animation:rise .55s cubic-bezier(.2,.8,.2,1) both;
}
.visual{
  position:relative;overflow:hidden;display:flex;flex-direction:column;justify-content:space-between;gap:24px;
  padding:32px 28px;color:#fff;
  background:
    radial-gradient(360px 240px at 12% 0%,rgba(255,255,255,.22),transparent 62%),
    radial-gradient(320px 300px at 100% 100%,rgba(110,240,200,.16),transparent 64%),
    linear-gradient(160deg,#1c3a9f 0%,#3155d4 46%,#6554e8 100%);
}
.visual::before{
  content:"";position:absolute;inset:0;opacity:.5;
  background-image:radial-gradient(rgba(255,255,255,.18) 1px,transparent 1px);background-size:18px 18px;
  -webkit-mask-image:linear-gradient(180deg,#000 10%,transparent 78%);mask-image:linear-gradient(180deg,#000 10%,transparent 78%);
}
.visual::after{
  content:"";position:absolute;width:340px;height:340px;left:-130px;bottom:-160px;border-radius:50%;
  border:1px solid rgba(255,255,255,.14);box-shadow:0 0 0 34px rgba(255,255,255,.05),0 0 0 72px rgba(255,255,255,.03);
}
.visual-top,.visual-core,.visual-foot{position:relative;z-index:1}
.visual-top{display:flex;align-items:center;gap:9px;font-size:12.5px;font-weight:600;letter-spacing:.06em;color:rgba(255,255,255,.86)}
.mark{display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:9px;background:rgba(255,255,255,.16);box-shadow:inset 0 0 0 1px rgba(255,255,255,.22)}
.mark svg{width:16px;height:16px}
.visual-core{display:flex;flex-direction:column;align-items:center;text-align:center;gap:8px;padding:6px 0}
.emblem{
  position:relative;display:flex;align-items:center;justify-content:center;width:98px;height:98px;margin-bottom:14px;border-radius:32px;
  background:linear-gradient(145deg,rgba(255,255,255,.26),rgba(255,255,255,.08));
  box-shadow:inset 0 0 0 1px rgba(255,255,255,.28),0 22px 46px rgba(10,24,80,.28);backdrop-filter:blur(6px);
}
.emblem::before,.emblem::after{content:"";position:absolute;border-radius:50%;border:1px solid rgba(255,255,255,.15);pointer-events:none}
.emblem::before{inset:-20px}
.emblem::after{inset:-38px;border-color:rgba(255,255,255,.08);animation:pulse 3.6s ease-out infinite}
.emblem svg{width:46px;height:46px;filter:drop-shadow(0 6px 14px rgba(8,20,70,.28))}
.status-code{
  font:800 70px/1 ui-monospace,SFMono-Regular,Menlo,Consolas,"Liberation Mono",monospace;letter-spacing:.04em;
  text-shadow:0 10px 26px rgba(8,20,70,.3);font-variant-numeric:tabular-nums;
}
.status-label{font-size:13.5px;font-weight:600;letter-spacing:.08em;color:rgba(255,255,255,.88)}
.visual-foot{display:flex;align-items:center;gap:8px;font-size:12px;color:rgba(255,255,255,.76)}
.dot{width:7px;height:7px;border-radius:50%;background:#6ef0c8;box-shadow:0 0 0 4px rgba(110,240,200,.18);animation:blink 2.4s ease-in-out infinite}
.content{display:flex;flex-direction:column;min-width:0;padding:34px 40px 26px}
.content-top{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-bottom:26px}
.host{display:inline-flex;align-items:center;gap:7px;min-width:0;color:var(--muted);font-size:12.5px;font-weight:600;letter-spacing:.02em}
.host svg{flex:none;width:15px;height:15px;color:var(--primary)}
.host span{overflow-wrap:anywhere}
.rule-chip{flex:none;display:inline-flex;align-items:center;gap:5px;padding:4px 10px;border-radius:999px;border:1px solid var(--soft-line);background:var(--soft);color:var(--primary-deep);font-size:11.5px;font-weight:600}
.rule-chip b{font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;font-weight:700;letter-spacing:.02em}
.eyebrow{margin:0 0 10px;color:var(--primary);font-size:11px;font-weight:800;letter-spacing:.16em}
h1{margin:0 0 12px;font-size:clamp(25px,2.6vw,32px);line-height:1.28;font-weight:800;letter-spacing:-.02em;overflow-wrap:anywhere}
.desc{margin:0;max-width:47ch;color:var(--muted);font-size:14.5px;line-height:1.75}
.actions{display:flex;flex-wrap:wrap;gap:12px;margin:26px 0 24px}
.btn{
  appearance:none;display:inline-flex;align-items:center;justify-content:center;gap:8px;min-width:142px;height:46px;padding:0 22px;
  border:1px solid transparent;border-radius:14px;background:none;cursor:pointer;text-decoration:none;
  font:inherit;font-size:14px;font-weight:700;white-space:nowrap;
  transition:transform .16s ease,box-shadow .16s ease,background .16s ease,border-color .16s ease;
}
.btn svg{width:16px;height:16px}
.btn:active{transform:translateY(1px)}
.btn:focus-visible{outline:2px solid var(--primary);outline-offset:2px}
.btn.primary{color:#fff;background:linear-gradient(135deg,#4f7bff,#3155d4);box-shadow:0 12px 26px rgba(49,85,212,.3)}
.btn.primary:hover{transform:translateY(-1px);box-shadow:0 16px 32px rgba(49,85,212,.38)}
.btn.ghost{color:var(--btn-ink);border-color:var(--line);background:var(--card)}
.btn.ghost:hover{transform:translateY(-1px);border-color:var(--soft-line);background:var(--soft);color:var(--primary-deep)}
.help{padding:16px 18px 14px;border:1px solid var(--soft-line);border-radius:18px;background:var(--soft)}
.help-head{display:flex;align-items:baseline;justify-content:space-between;gap:10px;margin-bottom:11px}
.help-title{font-size:13px;font-weight:800;color:var(--ink);letter-spacing:.01em}
.help-sub{font-size:11.5px;color:var(--muted)}
.steps{list-style:none;margin:0;padding:0;display:grid;gap:10px}
.steps li{display:flex;align-items:flex-start;gap:11px}
.step-icon{flex:none;display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:10px;background:var(--card);color:var(--primary);box-shadow:0 1px 2px rgba(25,42,89,.06),inset 0 0 0 1px var(--soft-line)}
.step-icon svg{width:15px;height:15px}
.steps strong{display:block;color:var(--ink);font-size:13px;font-weight:700;line-height:1.45}
.steps small{display:block;color:var(--muted);font-size:12px;line-height:1.55;margin-top:1px}
.foot{display:flex;align-items:center;gap:8px;margin-top:20px;padding-top:15px;border-top:1px solid var(--line);color:var(--muted);font-size:11.5px;letter-spacing:.02em}
.foot-dot{width:3px;height:3px;border-radius:50%;background:currentColor;opacity:.55}
@keyframes rise{from{opacity:0;transform:translateY(14px) scale(.985)}to{opacity:1;transform:none}}
@keyframes pulse{0%{transform:scale(.92);opacity:.65}70%{transform:scale(1.1);opacity:0}100%{opacity:0}}
@keyframes blink{0%,100%{opacity:1}50%{opacity:.45}}
@media (max-width:760px){
  body{padding:16px 12px}
  .shell{max-width:520px}
  .card{grid-template-columns:1fr;border-radius:22px}
  .visual{flex-direction:row;align-items:center;justify-content:space-between;gap:12px;padding:16px 20px}
  .visual-top{gap:8px;font-size:12px}
  .visual-core{flex-direction:row;align-items:center;gap:0;padding:0;margin-left:auto}
  .emblem,.visual-foot{display:none}
  .status-code{font-size:38px;text-shadow:0 6px 16px rgba(8,20,70,.24)}
  .status-label{display:none}
  .content{padding:24px 20px 20px}
  .content-top{margin-bottom:18px;flex-wrap:wrap}
  .actions{margin:20px 0 18px;gap:10px}
  .btn{flex:1 1 140px;min-width:0;height:44px;padding:0 14px}
  .help{padding:14px 14px 13px;border-radius:16px}
  .help-sub{display:none}
  .steps{gap:11px}
  h1{font-size:24px}
  .desc{font-size:14px}
  .foot{margin-top:16px;padding-top:13px}
}
@media (max-width:360px){
  .visual{padding:14px 16px}
  .content{padding:20px 16px 18px}
  .status-code{font-size:34px}
}
@media (prefers-reduced-motion:reduce){
  *{animation:none!important;transition:none!important}
}
</style>
</head>
<body>
<div class="bg" aria-hidden="true"><span class="orb orb-a"></span><span class="orb orb-b"></span></div>
<main class="shell">
  <section class="card" role="alert" aria-live="polite">
    <aside class="visual">
      <div class="visual-top">
        <span class="mark" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l7 3v5.3c0 4.4-2.9 8.1-7 9.7-4.1-1.6-7-5.3-7-9.7V6l7-3z"/><path d="M9 12.1l2.1 2.1 4-4.2"/></svg></span>
        <span>LiteBBS 安全防护</span>
      </div>
      <div class="visual-core">
        <div class="emblem" aria-hidden="true">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.55" stroke-linecap="round" stroke-linejoin="round"><path d="M12 2.8l7.2 3.1v5.5c0 4.6-3 8.5-7.2 10.1-4.2-1.6-7.2-5.5-7.2-10.1V5.9L12 2.8z" fill="rgba(255,255,255,.12)"/><path d="M12 8.5v4.9"/><circle cx="12" cy="16.4" r=".8" fill="currentColor" stroke="none"/></svg>
        </div>
        <div class="status-code">{{STATUS}}</div>
        <div class="status-label">{{LABEL}}</div>
      </div>
      <div class="visual-foot"><span class="dot" aria-hidden="true"></span><span>LiteBBS Firewall</span></div>
    </aside>
    <div class="content">
      <header class="content-top">
        <div class="host">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M3 12h18"/><path d="M12 3c2.4 2.6 3.7 5.6 3.7 9S14.4 18.4 12 21c-2.4-2.6-3.7-5.6-3.7-9S9.6 5.6 12 3z"/></svg>
          <span>{{HOST}}</span>
        </div>
        {{RULE_BADGE}}
      </header>
      <div class="copy">
        <p class="eyebrow">SECURITY NOTICE · 安全提示</p>
        <h1>{{TITLE}}</h1>
        <p class="desc">{{DESC}}</p>
      </div>
      <div class="actions">
        <a class="btn primary" href="/">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M3 10.8L12 3l9 7.8"/><path d="M5.5 9.5V20h13V9.5"/><path d="M9.8 20v-5.4h4.4V20"/></svg>
          <span>返回首页</span>
        </a>
        <button class="btn ghost" type="button" onclick="if(history.length>1){history.back();}else{location.href='/';}">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M19 12H5"/><path d="M11 6l-6 6 6 6"/></svg>
          <span>返回上一页</span>
        </button>
      </div>
      <div class="help">
        <div class="help-head">
          <span class="help-title">如果是误拦截</span>
          <span class="help-sub">可按以下方式排查</span>
        </div>
        <ol class="steps">
          <li>
            <span class="step-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 11a8 8 0 10-2.3 5.7"/><path d="M20 5v6h-6"/></svg></span>
            <div><strong>刷新页面或返回重试</strong><small>返回上一页后再操作一次，避免重复提交相同内容。</small></div>
          </li>
          <li>
            <span class="step-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 7h10"/><path d="M18 7h2"/><circle cx="16" cy="7" r="2"/><path d="M4 17h2"/><path d="M10 17h10"/><circle cx="8" cy="17" r="2"/></svg></span>
            <div><strong>检查链接与浏览器环境</strong><small>确认浏览器扩展、代理或链接中是否夹带了特殊字符。</small></div>
          </li>
          <li>
            <span class="step-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M4 5.5h16v11H9l-4.5 3.5v-3.5H4z"/><path d="M8.5 9.5h7"/><path d="M8.5 12.7h4.5"/></svg></span>
            <div><strong>联系站点管理员</strong><small>请附上本页截图与访问时间，方便管理员快速定位。</small></div>
          </li>
        </ol>
      </div>
      <footer class="foot">
        <span>LiteBBS 防火墙</span>
        <span class="foot-dot" aria-hidden="true"></span>
        <span>状态码 {{STATUS}}</span>
      </footer>
    </div>
  </section>
</main>
</body>
</html>
HTML;
}
