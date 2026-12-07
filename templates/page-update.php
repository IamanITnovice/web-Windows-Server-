<?php
/**
 * 远程更新：上传安装包 → 选择主机 → 下发升级
 */
if (!defined('ABSPATH')) exit;
if (!wd_is_logged_in()) { wp_redirect(home_url('/wd-login/')); exit; }

global $wpdb;
$hosts = $wpdb->get_results("SELECT id,name,status,os_info FROM {$wpdb->prefix}watchdog_hosts ORDER BY last_seen DESC", ARRAY_A) ?: [];
$dir   = WP_CONTENT_DIR . '/uploads/wd-updates';
wp_mkdir_p($dir);
$files = [];
foreach (glob($dir . '/*') ?: [] as $p) {
    if (!is_file($p)) continue;
    $files[] = [
        'file' => basename($p),
        'size' => filesize($p),
        'time' => date('Y-m-d H:i', filemtime($p)),
        'url'  => content_url('uploads/wd-updates/' . basename($p)),
        'md5'  => md5_file($p),
    ];
}
usort($files, fn($a, $b) => strcmp($b['time'], $a['time']));
?>
<div class="wd-page">
  <div class="wd-page-head">
    <h1 class="wd-page-title">⬆ 远程更新</h1>
    <p class="wd-page-sub">上传安装包 → 选中主机 → 一键下发升级（目标机自动下载、替换、重启）</p>
  </div>

  <!-- 上传 -->
  <div class="wd-card">
    <div class="wd-card-head"><h2>1. 上传安装包</h2></div>
    <div class="wd-card-body">
      <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
        <input type="file" id="upd-file" class="wd-input" style="max-width:420px" accept=".exe,.zip,.msi,.7z">
        <button class="wd-btn wd-btn--primary" id="upd-btn" onclick="updUpload()">上传</button>
        <span class="wd-sm wd-muted" id="upd-msg"></span>
      </div>
      <p class="wd-sm wd-muted" style="margin:10px 0 0">
        支持 exe / zip / msi / 7z；上传后出现在下面的版本列表里。
      </p>
    </div>
  </div>

  <!-- 版本列表 -->
  <div class="wd-card" style="margin-top:14px">
    <div class="wd-card-head"><h2>2. 选择版本</h2></div>
    <div class="wd-card-body" style="padding:0">
      <table class="wd-table">
        <thead><tr>
          <th style="width:50px"></th><th>文件名</th><th style="width:100px">大小</th>
          <th style="width:150px">上传时间</th><th style="width:220px">MD5</th><th style="width:160px">操作</th>
        </tr></thead>
        <tbody id="upd-list">
        <?php if (!$files): ?>
          <tr><td colspan="6" class="wd-center wd-muted" style="padding:20px">还没有上传过安装包</td></tr>
        <?php else: foreach ($files as $i => $f): ?>
          <tr>
            <td><input type="radio" name="upd-pick" value="<?= esc_attr($f['file']) ?>" <?= $i === 0 ? 'checked' : '' ?>></td>
            <td class="wd-mono wd-sm"><?= esc_html($f['file']) ?></td>
            <td class="wd-sm"><?= esc_html(number_format($f['size'] / 1024, 1)) ?> KB</td>
            <td class="wd-sm wd-muted"><?= esc_html($f['time']) ?></td>
            <td class="wd-mono wd-sm wd-muted"><?= esc_html(substr($f['md5'], 0, 16)) ?>…</td>
            <td>
              <a class="wd-btn wd-btn--sm wd-btn--ghost" href="<?= esc_url($f['url']) ?>" target="_blank">下载</a>
              <button class="wd-btn wd-btn--sm wd-btn--danger" onclick="updDelete('<?= esc_js($f['file']) ?>')">删除</button>
            </td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <!-- 主机选择 -->
  <div class="wd-card" style="margin-top:14px">
    <div class="wd-card-head">
      <h2>3. 选择主机</h2>
      <div style="margin-left:auto;display:flex;gap:8px">
        <button class="wd-btn wd-btn--sm wd-btn--ghost" onclick="updSelectAll(true)">全选</button>
        <button class="wd-btn wd-btn--sm wd-btn--ghost" onclick="updSelectAll(false)">全不选</button>
        <button class="wd-btn wd-btn--sm wd-btn--ghost" onclick="updSelectOnline()">只选在线</button>
      </div>
    </div>
    <div class="wd-card-body" style="padding:0;max-height:420px;overflow:auto">
      <table class="wd-table">
        <thead><tr><th style="width:50px"></th><th>主机名</th><th style="width:100px">状态</th><th>系统</th></tr></thead>
        <tbody>
        <?php if (!$hosts): ?>
          <tr><td colspan="4" class="wd-center wd-muted" style="padding:20px">还没有主机上线</td></tr>
        <?php else: foreach ($hosts as $h): ?>
          <tr>
            <td><input type="checkbox" class="upd-host" value="<?= (int)$h['id'] ?>" data-online="<?= $h['status'] === 'online' ? '1' : '0' ?>"></td>
            <td><strong><?= esc_html($h['name']) ?></strong> <span class="wd-sm wd-muted">#<?= (int)$h['id'] ?></span></td>
            <td><span class="wd-badge wd-badge--<?= $h['status'] === 'online' ? 'green' : 'gray' ?>"><?= $h['status'] === 'online' ? '在线' : '离线' ?></span></td>
            <td class="wd-sm wd-muted"><?= esc_html($h['os_info']) ?></td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <!-- 下发 -->
  <div class="wd-card" style="margin-top:14px">
    <div class="wd-card-body" style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
      <button class="wd-btn wd-btn--primary" onclick="updDispatch()">🚀 下发更新到选中主机</button>
      <span class="wd-sm wd-muted" id="upd-disp-msg"></span>
    </div>
  </div>

  <!-- 进度 -->
  <div class="wd-card" style="margin-top:14px">
    <div class="wd-card-head"><h2>4. 更新进度</h2>
      <button class="wd-btn wd-btn--sm wd-btn--ghost" style="margin-left:auto" onclick="updProgress()">刷新</button>
    </div>
    <div class="wd-card-body" style="padding:0">
      <table class="wd-table">
        <thead><tr><th style="width:70px">主机</th><th style="width:120px">状态</th><th>结果</th><th style="width:160px">时间</th></tr></thead>
        <tbody id="upd-progress"><tr><td colspan="4" class="wd-center wd-muted" style="padding:16px">点「刷新」查看</td></tr></tbody>
      </table>
    </div>
  </div>
</div>

<script>
function updMsg(el, text, color) {
  const e = document.getElementById(el);
  if (e) { e.textContent = text; e.style.color = color || '#8b949e'; }
}
function updUpload() {
  const f = document.getElementById('upd-file').files[0];
  if (!f) return updMsg('upd-msg', '请先选文件', '#f85149');
  const fd = new FormData();
  fd.append('action', 'wd_update_upload');
  fd.append('nonce', WD.nonce);
  fd.append('file', f);
  updMsg('upd-msg', '上传中…');
  fetch(WD.ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
    .then(r => r.json())
    .then(d => {
      if (d.success) { updMsg('upd-msg', '上传成功，正在刷新…', '#3fb950'); setTimeout(() => location.reload(), 800); }
      else updMsg('upd-msg', (d.data && d.data.message) || '上传失败', '#f85149');
    })
    .catch(e => updMsg('upd-msg', '上传失败: ' + e.message, '#f85149'));
}
function updDelete(file) {
  if (!confirm('删除 ' + file + ' ?')) return;
  const fd = new FormData();
  fd.append('action', 'wd_update_delete');
  fd.append('nonce', WD.nonce);
  fd.append('file', file);
  fetch(WD.ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
    .then(r => r.json()).then(d => { if (d.success) location.reload(); else alert('删除失败'); });
}
function updSelectAll(on) {
  document.querySelectorAll('.upd-host').forEach(c => c.checked = on);
}
function updSelectOnline() {
  document.querySelectorAll('.upd-host').forEach(c => c.checked = c.dataset.online === '1');
}
function updDispatch() {
  const file = (document.querySelector('input[name=upd-pick]:checked') || {}).value;
  const hosts = Array.from(document.querySelectorAll('.upd-host:checked')).map(c => c.value);
  if (!file) return updMsg('upd-disp-msg', '先选一个版本', '#f85149');
  if (!hosts.length) return updMsg('upd-disp-msg', '先选主机', '#f85149');
  if (!confirm('确认把 ' + file + ' 下发给 ' + hosts.length + ' 台主机？')) return;
  const fd = new FormData();
  fd.append('action', 'wd_update_dispatch');
  fd.append('nonce', WD.nonce);
  fd.append('file', file);
  hosts.forEach(h => fd.append('hosts[]', h));
  updMsg('upd-disp-msg', '下发中…');
  fetch(WD.ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
    .then(r => r.json())
    .then(d => {
      if (d.success) { updMsg('upd-disp-msg', '已下发 ' + d.data.count + ' 台', '#3fb950'); updProgress(); }
      else updMsg('upd-disp-msg', (d.data && d.data.message) || '下发失败', '#f85149');
    })
    .catch(e => updMsg('upd-disp-msg', '下发失败: ' + e.message, '#f85149'));
}
function updProgress() {
  const fd = new FormData();
  fd.append('action', 'wd_update_progress');
  fd.append('nonce', WD.nonce);
  fetch(WD.ajax, { method: 'POST', body: fd, credentials: 'same-origin' })
    .then(r => r.json())
    .then(d => {
      const tb = document.getElementById('upd-progress');
      if (!d.success || !d.data.items.length) { tb.innerHTML = '<tr><td colspan="4" class="wd-center wd-muted" style="padding:16px">暂无记录</td></tr>'; return; }
      tb.innerHTML = d.data.items.map(it => {
        const color = it.status === 'ack' ? '#3fb950' : (it.status === 'failed' ? '#f85149' : '#8b949e');
        return `<tr><td>#${it.host_id}</td><td style="color:${color}">${it.status}</td>
                <td class="wd-sm">${(it.result || '').toString().slice(0, 160)}</td>
                <td class="wd-sm wd-muted">${it.time || ''}</td></tr>`;
      }).join('');
    });
}
setTimeout(updProgress, 600);
</script>
