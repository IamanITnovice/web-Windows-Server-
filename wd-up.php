<?php
/**
 * WatchDog 备用下载接收端（分片上传 + 实时进度）
 *
 *  POST /wd-up.php?key=..&name_b64=..&host_b64=..[&chunk=1&offset=..&total=..]
 *
 *  - 不带 chunk：一次性上传（小文件）
 *  - chunk=1：按 offset 追加到同一个 .part_ 文件，收满 total 后改名
 *  - 后台 wd_recv_status 轮询 .part_ 大小 → 进度条
 */
declare(strict_types=1);

$ROOT  = __DIR__;
$KEYF  = $ROOT . '/wd-up-key.txt';
$STORE = $ROOT . '/wp-content/uploads/wdfiles';

header('Content-Type: application/json; charset=utf-8');

function b64url_decode_str(string $s): string {
    $s = strtr($s, '-_', '+/');
    $pad = strlen($s) % 4;
    if ($pad) $s .= str_repeat('=', 4 - $pad);
    $d = base64_decode($s, true);
    return $d === false ? '' : $d;
}

function safe_name(string $n): string {
    $n = str_replace(['\\', '/', ':', '*', '?', '"', '<', '>', '|', "\0"], '_', $n);
    $n = trim($n);
    if ($n === '' || $n === '.' || $n === '..') $n = 'file.bin';
    if (function_exists('mb_substr')) $n = mb_substr($n, 0, 120, 'UTF-8');
    else $n = substr($n, 0, 120);
    return $n;
}

/* ---- 鉴权 ---- */
$key    = isset($_GET['key']) ? trim((string)$_GET['key']) : '';
$expect = is_file($KEYF) ? trim((string)file_get_contents($KEYF)) : '';
if ($key === '' || $expect === '' || !hash_equals($expect, $key)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'forbidden'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (strtoupper($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'POST only'], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---- 参数 ---- */
$name = isset($_GET['name_b64']) ? b64url_decode_str((string)$_GET['name_b64']) : 'upload.bin';
$host = isset($_GET['host_b64']) ? b64url_decode_str((string)$_GET['host_b64']) : '';
$name = safe_name($name !== '' ? $name : 'upload.bin');
$host = safe_name($host !== '' ? $host : 'unknown');

$is_chunk = isset($_GET['chunk']) && (string)$_GET['chunk'] === '1';
$offset   = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;
$total    = isset($_GET['total']) ? (int)$_GET['total'] : (int)($_SERVER['CONTENT_LENGTH'] ?? 0);

$day = date('Ymd');
$dir = $STORE . '/' . $day;
if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'mkdir failed'], JSON_UNESCAPED_UNICODE);
    exit;
}

/* 分片用固定会话名（同一文件的所有分片写同一个 .part），单发用时间戳 */
if ($is_chunk) {
    $sid  = substr(md5($host . '|' . $name), 0, 6);
    $base = $sid . '__' . $host . '__' . $name;
} else {
    $base = date('His') . '_' . bin2hex(random_bytes(3)) . '__' . $host . '__' . $name;
}

$part  = $dir . '/.part_' . $base;
$meta  = $dir . '/.meta_' . $base . '.json';
$final = $dir . '/' . $base;

if ($offset === 0) {
    @file_put_contents($meta, json_encode([
        'name' => $name, 'host' => $host, 'total' => $total, 'start' => time(),
    ], JSON_UNESCAPED_UNICODE));
}

/* ---- 落盘（追加 or 覆盖） ---- */
$mode = ($is_chunk && $offset > 0) ? 'ab' : 'wb';
$in   = fopen('php://input', 'rb');
$out  = fopen($part, $mode);
if (!$in || !$out) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'open failed'], JSON_UNESCAPED_UNICODE);
    exit;
}

$bytes = 0;
while (!feof($in)) {
    $chunk = fread($in, 1048576);
    if ($chunk === false || $chunk === '') break;
    $w = fwrite($out, $chunk);
    if ($w === false) break;
    $bytes += $w;
    fflush($out);
}
fclose($in);
fclose($out);

if ($bytes <= 0 && $offset === 0) {
    @unlink($part);
    @unlink($meta);
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'empty body'], JSON_UNESCAPED_UNICODE);
    exit;
}

clearstatcache(true, $part);
$now = (int)@filesize($part);

if ($is_chunk && ($total <= 0 || $now < $total)) {
    echo json_encode([
        'ok' => true, 'chunk' => true, 'got' => $now, 'total' => $total,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

@rename($part, $final);
@unlink($meta);
clearstatcache(true, $final);

echo json_encode([
    'ok'   => true,
    'file' => basename($final),
    'size' => (int)@filesize($final),
    'day'  => $day,
], JSON_UNESCAPED_UNICODE);
