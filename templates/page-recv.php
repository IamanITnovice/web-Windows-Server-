<?php
defined('ABSPATH') || exit;
include WD_THEME_DIR . '/templates/partials/layout-open.php';

$recv_root = ABSPATH . 'wp-content/uploads/wdfiles';
$files = [];
if (is_dir($recv_root)) {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($recv_root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $f) {
        if (!$f->isFile()) continue;
        if (strpos($f->getFilename(), '.part_') === 0) continue;   // 正在接收的不算
        if (strpos($f->getFilename(), '.meta_') === 0) continue;
        $rel = ltrim(str_replace($recv_root, '', $f->getPathname()), '/\\');
        $files[] = [
            'rel'   => $rel,
            'name'  => $f->getFilename(),
            'size'  => $f->getSize(),
            'mtime' => $f->getMTime(),
        ];
    }
    usort($files, fn($a, $b) => $b['mtime'] <=> $a['mtime']);
}
function wd_fmt_size(int $n): string {
    if ($n >= 1073741824) return round($n / 1073741824, 2) . ' GB';
    if ($n >= 1048576)    return round($n / 1048576, 2) . ' MB';
    if ($n >= 1024)       return round($n / 1024, 1) . ' KB';
    return $n . ' B';
}
$base_url = content_url('uploads/wdfiles');
?>

<div class="wd-page">
  <div class="wd-page-header">
    <h1 class="wd-page-title">文件接收管理</h1>
    <div class="wd-header-right">
      <span class="wd-sm wd-muted" id="recv-count">共 <?= count($files) ?> 个文件</span>
      <button class="wd-btn wd-btn--ghost" onclick="location.reload()">刷新</button>
    </div>
  </div>

  <!-- 接收进度 -->
  <div class="wd-card" id="recv-progress-card" style="margin-bottom:14px;display:none">
    <div class="wd-card-body" style="padding:12px 16px">
      <div style="font-weight:600;font-size:13px;margin-bottom:8px">📥 正在接收</div>
      <div id="recv-progress-list"></div>
    </div>
  </div>

  <div class="wd-card" style="margin-bottom:14px">
    <div class="wd-card-body" style="padding:10px 16px">
      <p class="wd-sm wd-muted" style="margin:0">
        客户端「备用下载」走 PowerShell 直接上传到这里，服务器不经过 WordPress 表单，大文件也能收。
        默认在 <code>wp-content/uploads/wdfiles/日期/主机名__文件名</code>。
      </p>
    </div>
  </div>

  <div class="wd-card">
    <div class="wd-card-body wd-p0">
      <table class="wd-table wd-table--hover">
        <thead>
          <tr><th>文件名</th><th>来源主机</th><th>大小</th><th>接收时间</th><th>操作</th></tr>
        </thead>
        <tbody id="recv-tbody">
        <?php if (!$files): ?>
          <tr><td colspan="5" class="wd-center wd-muted" id="recv-empty">还没有收到文件</td></tr>
        <?php else: foreach ($files as $f):
            $parts = explode('__', $f['name']);
            $host  = (count($parts) >= 3) ? $parts[1] : '—';
            $shown = (count($parts) >= 3) ? implode('__', array_slice($parts, 2)) : $f['name'];
            $url   = $base_url . '/' . str_replace('\\', '/', $f['rel']);
            $relEsc = esc_attr($f['rel']);
        ?>
          <tr>
            <td><span class="wd-mono wd-sm"><?= esc_html($shown) ?></span></td>
            <td class="wd-sm"><?= esc_html($host) ?></td>
            <td class="wd-sm"><?= esc_html(wd_fmt_size((int)$f['size'])) ?></td>
            <td class="wd-sm wd-muted"><?= esc_html(date('Y-m-d H:i:s', $f['mtime'])) ?></td>
            <td>
              <a class="wd-btn wd-btn--xs wd-btn--primary" href="<?= esc_url($url) ?>" download>下载</a>
              <button class="wd-btn wd-btn--xs wd-btn--danger" onclick="recvDelete('<?= $relEsc ?>')">删除</button>
            </td>
          </tr>
        <?php endforeach; endif; ?>
        </tbody>
      </table>
    </div>
  </div>
</div>

<style>
.recv-bar-wrap { margin-bottom:10px; }
.recv-bar-head { display:flex; justify-content:space-between; font-size:12px; color:#c9d1d9; margin-bottom:4px; }
.recv-bar { height:10px; background:#21262d; border-radius:5px; overflow:hidden; }
.recv-bar > i { display:block; height:100%; width:0; background:linear-gradient(90deg,#1f6feb,#4e9af1); transition:width .3s ease; }
.recv-bar > i.done { background:linear-gradient(90deg,#238636,#3fb950); }
</style>

<script>
async function recvDelete(rel) {
  if (!confirm('确定删除这个文件？')) return;
  const r = await WD.ajax('wd_recv_delete', { rel: rel }, 'POST');
  if (r.success) { WD.toast('已删除'); setTimeout(() => location.reload(), 500); }
  else WD.toast((r.data && r.data.message) || '删除失败', 'error');
}

// ── 接收进度轮询 ──
let _lastDone = null;
async function pollRecv() {
  try {
    const r = await WD.ajax('wd_recv_status', {}, 'GET');
    if (!r || !r.success) return;
    const d = r.data || {};
    const list = d.uploading || [];
    const card = document.getElementById('recv-progress-card');
    const box  = document.getElementById('recv-progress-list');

    if (_lastDone === null) _lastDone = d.done_count;
    else if (d.done_count > _lastDone) { location.reload(); return; }

    if (!list.length) { card.style.display = 'none'; box.innerHTML = ''; return; }
    card.style.display = '';
    box.innerHTML = list.map(u => {
      const pct = u.total > 0 ? Math.min(99, Math.floor(u.got * 100 / u.total)) : 0;
      const sizeTxt = u.total > 0
        ? fmtB(u.got) + ' / ' + fmtB(u.total) + '（' + pct + '%）'
        : fmtB(u.got);
      return `<div class="recv-bar-wrap">
        <div class="recv-bar-head">
          <span>${esc(u.name)} <span style="color:#8b949e">← ${esc(u.host)}</span></span>
          <span>${sizeTxt}${u.speed ? '  ·  ' + fmtB(u.speed) + '/s' : ''}</span>
        </div>
        <div class="recv-bar"><i style="width:${pct}%"></i></div>
      </div>`;
    }).join('');
  } catch (e) { /* 静默 */ }
}
function fmtB(n) {
  n = Number(n) || 0;
  if (n >= 1073741824) return (n/1073741824).toFixed(2) + ' GB';
  if (n >= 1048576) return (n/1048576).toFixed(2) + ' MB';
  if (n >= 1024) return (n/1024).toFixed(1) + ' KB';
  return n + ' B';
}
function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c])); }

pollRecv();
setInterval(pollRecv, 1500);
</script>

<?php include WD_THEME_DIR . '/templates/partials/layout-close.php'; ?>
