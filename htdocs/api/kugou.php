<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

/**
 * 酷狗音乐概念版（platform=lite, AppID=3116）纯 PHP 接入与 5 层防封号保护接口
 * 对齐 2026 MakcRe/KuGouMusicApi (platform=lite) 协议：
 *  - 固定设备指纹注册（r_register_dev，AES+RSA）与持久化
 *  - 扫码登录 + v5/login_by_token Token 续期
 *  - 我的歌单 / 我喜欢（v7/get_all_list + pubsongs/v2/get_other_list_file_nofilt）
 *  - 收藏与同步（cloudlist.service/v6/add_song + v4/delete_songs + 一键入库站内歌单）
 *  - 在线搜歌（complexsearch）+ 音频取链（v5/url）+ KRC/LRC 歌词解密
 */

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$action = (string)($_GET['action'] ?? 'status');

const KG_LITE_APPID     = 3116;
const KG_LITE_CLIENTVER = 11440;
const KG_SRC_APPID      = 2919;
const KG_WEB_SALT       = 'NVPh5oo715z5DIWAeQlhMDsWXXQV4hwt';
const KG_LITE_SIGN_SALT = 'LnT6xpN3khm36zse0QzvmgTZ3waWdRSA';
const KG_LITE_KEY_SALT  = '185672dd44712f60bb1736df5a377e82';

const KG_LITE_TOKEN_KEY = 'c24f74ca2820225badc01946dba4fdf7';
const KG_LITE_TOKEN_IV  = 'adc01946dba4fdf7';
const KG_LITE_T1_KEY    = '5e4ef500e9597fe004bd09a46d8add98';
const KG_LITE_T1_IV     = '04bd09a46d8add98';
const KG_LITE_T2_KEY    = 'fd14b35e3f81af3817a20ae7adae7020';
const KG_LITE_T2_IV     = '17a20ae7adae7020';

const KG_PUBLIC_LITE_RSA = "-----BEGIN PUBLIC KEY-----\n"
    . "MIGfMA0GCSqGSIb3DQEBAQUAA4GNADCBiQKBgQDECi0Np2UR87scwrvTr72L6oO0\n"
    . "1rBbbBPriSDFPxr3Z5syug0O24QyQO8bg27+0+4kBzTBTBOZ/WWU0WryL1JSXRTX\n"
    . "LgFVxtzIY41Pe7lPOgsfTCn5kZcvKhYKJesKnnJDNr5/abvTGf+rHG3YRwsCHcQ0\n"
    . "8/q6ifSioBszvb3QiwIDAQAB\n"
    . "-----END PUBLIC KEY-----";

const KG_KEY_DEVICE       = 'kugou_device';
const KG_KEY_CRED         = 'kugou_credential';
const KG_KEY_GUARD        = 'kugou_guard_config';
const KG_KEY_CACHE_SEARCH = 'kugou_cache_search';
const KG_KEY_CACHE_URL    = 'kugou_cache_url';
const KG_KEY_CACHE_LIST   = 'kugou_cache_list';
const KG_KEY_RATELIMIT    = 'kugou_ratelimit_state';

/* ==================== 基础加密与签名工具（零外部依赖） ==================== */

function kg_random_hex_guid(): string
{
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
}

function kg_random_str(int $len = 6): string
{
    $chars = 'abcdefghijklmnopqrstuvwxyz0123456789';
    $out = '';
    for ($i = 0; $i < $len; $i++) {
        $out .= $chars[random_int(0, strlen($chars) - 1)];
    }
    return $out;
}

function kg_random_mac(): string
{
    $parts = [];
    for ($i = 0; $i < 6; $i++) {
        $parts[] = strtoupper(bin2hex(random_bytes(1)));
    }
    return implode(':', $parts);
}

function kg_hex_to_dec(string $hex): string
{
    $hex = strtolower(ltrim($hex, '0'));
    if ($hex === '') return '0';
    $dec = '0';
    $len = strlen($hex);
    for ($i = 0; $i < $len; $i++) {
        $carry = hexdec($hex[$i]);
        $next = '';
        for ($j = strlen($dec) - 1; $j >= 0; $j--) {
            $val = ((int)$dec[$j]) * 16 + $carry;
            $next = (string)($val % 10) . $next;
            $carry = intdiv($val, 10);
        }
        while ($carry > 0) {
            $next = (string)($carry % 10) . $next;
            $carry = intdiv($carry, 10);
        }
        $dec = $next;
    }
    return $dec;
}

function kg_calculate_mid(string $guid): string
{
    return kg_hex_to_dec(md5($guid));
}

function kg_sign_web(array $params, string $data = ''): string
{
    $items = [];
    foreach ($params as $k => $v) {
        $items[] = $k . '=' . (is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string)$v);
    }
    sort($items, SORT_STRING);
    return md5(KG_WEB_SALT . implode('', $items) . $data . KG_WEB_SALT);
}

function kg_sign_android_lite(array $params, string $data = ''): string
{
    ksort($params, SORT_STRING);
    $parts = [];
    foreach ($params as $k => $v) {
        $parts[] = $k . '=' . (is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string)$v);
    }
    return md5(KG_LITE_SIGN_SALT . implode('', $parts) . $data . KG_LITE_SIGN_SALT);
}

function kg_sign_key_lite(string $hash, string $mid, string $userid): string
{
    return md5($hash . KG_LITE_KEY_SALT . KG_LITE_APPID . $mid . ($userid !== '' ? $userid : '0'));
}

function kg_aes_encrypt(array $data): array
{
    if (!function_exists('openssl_encrypt')) {
        throw new RuntimeException('服务器 PHP 未启用 OpenSSL 扩展');
    }
    $key = kg_random_str(6);
    $md5 = md5($key);
    $encKey = substr($md5, 0, 16);
    $iv = substr($md5, 16, 16);
    $plain = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $cipher = openssl_encrypt((string)$plain, 'AES-128-CBC', $encKey, OPENSSL_RAW_DATA, $iv);
    if ($cipher === false) {
        throw new RuntimeException('AES 加密失败');
    }
    return ['key' => $key, 'str' => base64_encode($cipher)];
}

function kg_aes_decrypt(string $rawOrBase64, string $key, bool $isRawBytes = true)
{
    $md5 = md5($key);
    $encKey = substr($md5, 0, 16);
    $iv = substr($md5, 16, 16);
    $bytes = $isRawBytes ? $rawOrBase64 : base64_decode($rawOrBase64, true);
    if (!is_string($bytes) || $bytes === '') return null;
    $plain = openssl_decrypt($bytes, 'AES-128-CBC', $encKey, OPENSSL_RAW_DATA, $iv);
    if ($plain === false) return null;
    $decoded = json_decode($plain, true);
    return is_array($decoded) ? $decoded : $plain;
}

/**
 * Hex 模式 AES-256-CBC / AES-128-CBC 加解密（对齐 util/crypto.js cryptoAesEncrypt / cryptoAesDecrypt）
 */
function kg_hex_aes_encrypt($data, ?string $customKey = null, ?string $customIv = null)
{
    $plain = is_array($data) ? (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (string)$data;
    if ($customKey !== null && $customIv !== null) {
        $cipher = openssl_encrypt($plain, 'AES-256-CBC', $customKey, OPENSSL_RAW_DATA, $customIv);
        if ($cipher === false) {
            throw new RuntimeException('AES-Hex 加密失败');
        }
        return bin2hex($cipher);
    }
    $tempKey = kg_random_str(16);
    $key32 = md5($tempKey);
    $iv16 = substr($key32, 16, 16);
    $cipher = openssl_encrypt($plain, 'AES-256-CBC', $key32, OPENSSL_RAW_DATA, $iv16);
    if ($cipher === false) {
        throw new RuntimeException('AES-Hex 临时密钥加密失败');
    }
    return ['str' => bin2hex($cipher), 'key' => $tempKey];
}

function kg_hex_aes_decrypt(string $hexData, string $keySeed)
{
    $bytes = @hex2bin(trim($hexData));
    if (!is_string($bytes) || $bytes === '') return null;
    $key32 = md5($keySeed);
    $iv16 = substr($key32, 16, 16);
    $plain = openssl_decrypt($bytes, 'AES-256-CBC', $key32, OPENSSL_RAW_DATA, $iv16);
    if ($plain === false) return null;
    $decoded = json_decode($plain, true);
    return is_array($decoded) ? $decoded : $plain;
}

function kg_rsa_encrypt_lite(array $data): string
{
    $plain = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $encrypted = '';
    if (!openssl_public_encrypt((string)$plain, $encrypted, KG_PUBLIC_LITE_RSA, OPENSSL_PKCS1_PADDING)) {
        throw new RuntimeException('RSA PKCS1 加密失败');
    }
    return bin2hex($encrypted);
}

function kg_rsa_raw_encrypt_lite(array $data): string
{
    $plain = (string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $keyLen = 128; // 1024-bit publicLiteRasKey
    if (strlen($plain) > $keyLen) {
        throw new RuntimeException('RSA 载荷超出密钥长度');
    }
    $padded = str_pad($plain, $keyLen, "\0", STR_PAD_RIGHT);
    $encrypted = '';
    if (!openssl_public_encrypt($padded, $encrypted, KG_PUBLIC_LITE_RSA, OPENSSL_NO_PADDING)) {
        throw new RuntimeException('RSA Raw 加密失败');
    }
    return bin2hex($encrypted);
}

function kg_decode_krc_to_lrc(string $base64Content, string $fmt = 'krc'): string
{
    $raw = base64_decode($base64Content, true);
    if (!is_string($raw) || $raw === '') return '';
    if ($fmt === 'lrc' || substr($raw, 0, 4) !== 'krc1') {
        return str_replace(["\r\n", "\r"], "\n", trim($raw));
    }

    $enKey = [64, 71, 97, 119, 94, 50, 116, 71, 81, 54, 49, 45, 206, 210, 110, 105];
    $enc = substr($raw, 4);
    $len = strlen($enc);
    $dec = '';
    for ($i = 0; $i < $len; $i++) {
        $dec .= chr(ord($enc[$i]) ^ $enKey[$i % 16]);
    }

    $krcText = function_exists('zlib_decode') ? @zlib_decode($dec) : @gzuncompress($dec);
    if (!is_string($krcText) || $krcText === '') return '';

    $lines = preg_split('/\r?\n/', $krcText) ?: [];
    $lrcOut = [];
    foreach ($lines as $line) {
        if (preg_match('/^\[(\d+),\d+\](.*)$/', $line, $m)) {
            $startMs = (int)$m[1];
            $cleanText = trim((string)preg_replace('/<\d+,\d+,\d+>/', '', $m[2]));
            if ($cleanText === '') continue;
            $totalSec = $startMs / 1000.0;
            $min = (int)floor($totalSec / 60);
            $sec = $totalSec - $min * 60;
            $lrcOut[] = sprintf('[%02d:%05.2f]%s', $min, $sec, $cleanText);
        }
    }
    return implode("\n", $lrcOut);
}

/* ==================== 5 层防封号 / 防风控引擎 ==================== */

function kg_get_guard_config(): array
{
    $settings = get_all_settings();
    $saved = json_decode((string)($settings[KG_KEY_GUARD] ?? '{}'), true);
    if (!is_array($saved)) $saved = [];
    return array_merge([
        'allow_guest_search'    => true,
        'allow_guest_play'      => true,
        'allow_guest_playlists' => true, // 是否允许前台展示我的酷狗歌单与收藏列表
        'ip_rpm_limit'          => 8,
        'global_rpm_limit'      => 25,
        'circuit_until'         => 0,
        'circuit_reason'        => '',
        'consecutive_failures'  => 0,
        'today_play_calls'      => 0,
        'today_date'            => date('Y-m-d'),
    ], $saved);
}

function kg_save_guard_config(array $cfg): void
{
    upsert_setting(KG_KEY_GUARD, json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function kg_check_circuit_breaker(): void
{
    $guard = kg_get_guard_config();
    $until = (int)($guard['circuit_until'] ?? 0);
    if ($until > time()) {
        $remainMin = max(1, (int)ceil(($until - time()) / 60));
        json_error(
            "防封号熔断保护生效中（原因：{$guard['circuit_reason']}），约 {$remainMin} 分钟后自动恢复，可在后台 [04] 手动解除。",
            503,
            'CIRCUIT_OPEN'
        );
    }
}

function kg_record_risk_event(string $reason, bool $immediateTrip = false): void
{
    $guard = kg_get_guard_config();
    $guard['consecutive_failures'] = (int)($guard['consecutive_failures'] ?? 0) + 1;
    if ($immediateTrip || $guard['consecutive_failures'] >= 3) {
        $guard['circuit_until'] = time() + 1800;
        $guard['circuit_reason'] = mb_substr($reason, 0, 120, 'UTF-8');
        $guard['consecutive_failures'] = 0;
    }
    kg_save_guard_config($guard);
}

function kg_record_healthy_call(bool $isPlayCall = false): void
{
    $guard = kg_get_guard_config();
    $today = date('Y-m-d');
    if (($guard['today_date'] ?? '') !== $today) {
        $guard['today_date'] = $today;
        $guard['today_play_calls'] = 0;
    }
    if ($isPlayCall) {
        $guard['today_play_calls'] = (int)$guard['today_play_calls'] + 1;
    }
    $guard['consecutive_failures'] = 0;
    kg_save_guard_config($guard);
}

function kg_enforce_rate_limit(string $bucket, int $ipLimit, int $globalLimit): void
{
    $settings = get_all_settings();
    $state = json_decode((string)($settings[KG_KEY_RATELIMIT] ?? '{}'), true);
    if (!is_array($state)) $state = [];

    $now = time();
    $window = 60;
    $salt = (string)(app_config()['security']['ip_salt'] ?? 'kugou_rl');
    $ipKey = substr(hash('sha256', $salt . '|' . (string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0')), 0, 16);

    $globalArr = array_values(array_filter($state['global'] ?? [], static fn($t) => is_int($t) && ($now - $t) < $window));
    if (count($globalArr) >= $globalLimit) {
        json_error('全站酷狗接口触发防封号全局频控，请 1 分钟后再试', 429, 'GLOBAL_RATE_LIMITED');
    }

    $ipMap = is_array($state['ips'] ?? null) ? $state['ips'] : [];
    foreach ($ipMap as $k => $tsList) {
        $kept = array_values(array_filter(is_array($tsList) ? $tsList : [], static fn($t) => is_int($t) && ($now - $t) < $window));
        if (empty($kept)) unset($ipMap[$k]);
        else $ipMap[$k] = $kept;
    }

    $bucketKey = $bucket . ':' . $ipKey;
    $myList = $ipMap[$bucketKey] ?? [];
    if (count($myList) >= $ipLimit) {
        json_error('请求过于频繁，防封号限流已拦截，请稍候再试', 429, 'IP_RATE_LIMITED');
    }

    $globalArr[] = $now;
    $myList[] = $now;
    $ipMap[$bucketKey] = $myList;
    upsert_setting(KG_KEY_RATELIMIT, json_encode(['global' => $globalArr, 'ips' => $ipMap], JSON_UNESCAPED_SLASHES));
}

function kg_cache_get(string $settingKey, string $cacheKey)
{
    $settings = get_all_settings();
    $map = json_decode((string)($settings[$settingKey] ?? '{}'), true);
    if (!is_array($map) || !isset($map[$cacheKey])) return null;
    $entry = $map[$cacheKey];
    if (!is_array($entry) || (int)($entry['exp'] ?? 0) < time()) return null;
    return $entry['val'] ?? null;
}

function kg_cache_set(string $settingKey, string $cacheKey, $value, int $ttlSec, int $maxEntries = 50): void
{
    $settings = get_all_settings();
    $map = json_decode((string)($settings[$settingKey] ?? '{}'), true);
    if (!is_array($map)) $map = [];
    $now = time();
    foreach ($map as $k => $v) {
        if (!is_array($v) || (int)($v['exp'] ?? 0) < $now) unset($map[$k]);
    }
    $map[$cacheKey] = ['exp' => $now + $ttlSec, 'val' => $value];
    if (count($map) > $maxEntries) {
        $map = array_slice($map, -$maxEntries, null, true);
    }
    upsert_setting($settingKey, json_encode($map, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function kg_clear_list_cache(): void
{
    upsert_setting(KG_KEY_CACHE_LIST, '{}');
}

/* ==================== 酷狗 HTTP 客户端与固定设备指纹管理 ==================== */

function kg_http_request(array $opts): array
{
    if (!function_exists('curl_init')) {
        throw new RuntimeException('服务器 PHP 未启用 cURL 扩展');
    }

    $baseUrl = rtrim((string)($opts['base_url'] ?? 'https://gateway.kugou.com'), '/');
    $path = '/' . ltrim((string)($opts['path'] ?? ''), '/');
    $method = strtoupper((string)($opts['method'] ?? 'GET'));
    $encryptType = (string)($opts['encrypt_type'] ?? 'android');
    $device = $opts['device'] ?? ['dfid' => '-', 'mid' => '0', 'guid' => ''];
    $cred = $opts['cred'] ?? null;
    $clearDefaults = !empty($opts['clear_defaults']);
    $notSign = !empty($opts['not_sign']);

    $clienttime = time();
    $dfid = (string)($device['dfid'] ?? '-');
    $mid = (string)($device['mid'] ?? '0');

    $defaultParams = [
        'dfid'       => $dfid,
        'mid'        => $mid,
        'uuid'       => '-',
        'appid'      => KG_LITE_APPID,
        'clientver'  => KG_LITE_CLIENTVER,
        'clienttime' => $clienttime,
    ];
    if (is_array($cred) && !empty($cred['token'])) {
        $defaultParams['token'] = (string)$cred['token'];
    }
    if (is_array($cred) && !empty($cred['userid'])) {
        $defaultParams['userid'] = (string)$cred['userid'];
    }

    $params = $clearDefaults
        ? ($opts['params'] ?? [])
        : array_merge($defaultParams, $opts['params'] ?? []);

    if (!empty($opts['encrypt_key']) && !empty($params['hash'])) {
        $params['key'] = kg_sign_key_lite((string)$params['hash'], (string)($params['mid'] ?? $mid), (string)($params['userid'] ?? '0'));
    }

    $bodyStr = '';
    if (isset($opts['data'])) {
        $bodyStr = is_array($opts['data'])
            ? (string)json_encode($opts['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : (string)$opts['data'];
    }

    if (!$notSign) {
        if ($encryptType === 'web') {
            $params['signature'] = kg_sign_web($params, $bodyStr);
        } elseif ($encryptType === 'android') {
            $params['signature'] = kg_sign_android_lite($params, $bodyStr);
        }
    }

    $url = $baseUrl . $path;
    if (!empty($params)) {
        $url .= '?' . http_build_query($params);
    }

    $headers = [
        'dfid: ' . $dfid,
        'mid: ' . $mid,
        'clienttime: ' . (string)($params['clienttime'] ?? $clienttime),
        'kg-rc: 1',
        'kg-thash: 5d816a0',
        'kg-rec: 1',
        'kg-rf: B9EDA08A64250DEFFBCADDEE00F8F25F',
        'User-Agent: Android15-1070-11440-130-0-NetMusic-wifi',
    ];
    if ($bodyStr !== '' && is_array($opts['data'] ?? null)) {
        $headers[] = 'Content-Type: application/json; charset=utf-8';
    }
    if (!empty($opts['router'])) {
        $headers[] = 'x-router: ' . $opts['router'];
    }
    if (!empty($opts['headers']) && is_array($opts['headers'])) {
        $headers = array_merge($headers, $opts['headers']);
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_ENCODING       => '',
        CURLOPT_TIMEOUT        => (int)($opts['timeout'] ?? 12),
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $bodyStr);
    }

    $rawBody = curl_exec($ch);
    $err = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($err !== '') {
        throw new RuntimeException('连接酷狗服务器失败: ' . $err);
    }

    $raw = is_string($rawBody) ? $rawBody : '';
    $json = !empty($opts['raw_response']) ? null : json_decode($raw, true);

    return [
        'http_code' => $httpCode,
        'raw'       => $raw,
        'json'      => is_array($json) ? $json : null,
    ];
}

function kg_ensure_device(bool $forceRegister = false): array
{
    $settings = get_all_settings();
    $dev = json_decode((string)($settings[KG_KEY_DEVICE] ?? '{}'), true);
    if (!$forceRegister && is_array($dev) && !empty($dev['dfid']) && $dev['dfid'] !== '-' && !empty($dev['mid'])) {
        // 补齐后续新增的 mac/dev 字段（保持原 guid/mid/dfid 不变）
        $changed = false;
        if (empty($dev['mac'])) {
            $dev['mac'] = kg_random_mac();
            $changed = true;
        }
        if (empty($dev['dev'])) {
            $dev['dev'] = strtoupper(substr(md5((string)$dev['guid']), 0, 10));
            $changed = true;
        }
        if ($changed) {
            upsert_setting(KG_KEY_DEVICE, json_encode($dev, JSON_UNESCAPED_SLASHES));
        }
        return $dev;
    }

    $guid = (is_array($dev) && !empty($dev['guid'])) ? (string)$dev['guid'] : kg_random_hex_guid();
    $mid = kg_calculate_mid($guid);
    $mac = (is_array($dev) && !empty($dev['mac'])) ? (string)$dev['mac'] : kg_random_mac();
    $devCode = (is_array($dev) && !empty($dev['dev'])) ? (string)$dev['dev'] : strtoupper(substr(md5($guid), 0, 10));
    $devBase = ['guid' => $guid, 'mid' => $mid, 'mac' => $mac, 'dev' => $devCode, 'dfid' => '-'];

    $payload = [
        'availableRamSize'   => 4983533568,
        'availableRomSize'   => 48114719,
        'availableSDSize'    => 48114717,
        'basebandVer'        => '',
        'batteryLevel'       => 100,
        'batteryStatus'      => 3,
        'brand'              => 'Redmi',
        'buildSerial'        => 'unknown',
        'device'             => 'marble',
        'imei'               => $guid,
        'imsi'               => '',
        'manufacturer'       => 'Xiaomi',
        'uuid'               => $guid,
        'accelerometer'      => false,
        'accelerometerValue' => '',
        'gravity'            => false,
        'gravityValue'       => '',
        'gyroscope'          => false,
        'gyroscopeValue'     => '',
        'light'              => false,
        'lightValue'         => '',
        'magnetic'           => false,
        'magneticValue'      => '',
        'orientation'        => false,
        'orientationValue'   => '',
        'pressure'           => false,
        'pressureValue'      => '',
        'step_counter'       => false,
        'step_counterValue'  => '',
        'temperature'        => false,
        'temperatureValue'   => '',
    ];

    $aes = kg_aes_encrypt($payload);
    $p = kg_rsa_encrypt_lite(['aes' => $aes['key'], 'uid' => 0, 'token' => '']);

    $res = kg_http_request([
        'base_url'     => 'https://userservice.kugou.com',
        'path'         => '/risk/v3/r_register_dev',
        'method'       => 'POST',
        'params'       => ['part' => 1, 'platid' => 1, 'p' => $p],
        'data'         => $aes['str'],
        'encrypt_type' => 'android',
        'device'       => $devBase,
        'raw_response' => true,
        'timeout'      => 12,
    ]);

    $dfid = '-';
    if ($res['raw'] !== '') {
        $dec = kg_aes_decrypt($res['raw'], $aes['key'], true);
        if (is_array($dec) && !empty($dec['data']['dfid'])) {
            $dfid = (string)$dec['data']['dfid'];
        }
    }

    $finalDev = [
        'guid'          => $guid,
        'mid'           => $mid,
        'mac'           => $mac,
        'dev'           => $devCode,
        'dfid'          => $dfid,
        'registered_at' => date('Y-m-d H:i:s'),
    ];
    upsert_setting(KG_KEY_DEVICE, json_encode($finalDev, JSON_UNESCAPED_SLASHES));
    return $finalDev;
}

function kg_load_credential(): ?array
{
    $settings = get_all_settings();
    $cred = json_decode((string)($settings[KG_KEY_CRED] ?? '{}'), true);
    if (!is_array($cred) || empty($cred['token']) || empty($cred['userid'])) {
        return null;
    }
    return $cred;
}

/**
 * 通过 /v5/login_by_token 续期并持久化概念版 Token（静默降级，不破坏现存有效凭据）
 */
function kg_refresh_credential(array $cred, array $device): ?array
{
    $nowMs = (int)(microtime(true) * 1000);
    $nowSec = (int)floor($nowMs / 1000);
    $p3 = kg_hex_aes_encrypt(['clienttime' => $nowSec, 'token' => (string)$cred['token']], KG_LITE_TOKEN_KEY, KG_LITE_TOKEN_IV);
    $encParams = kg_hex_aes_encrypt([]);
    $pk = kg_rsa_raw_encrypt_lite(['clienttime_ms' => $nowMs, 'key' => $encParams['key']]);

    $t2Plain = implode('|', [
        (string)($device['guid'] ?? ''),
        '0f607264fc6318a92b9e13c65db7cd3c',
        (string)($device['mac'] ?? ''),
        (string)($device['dev'] ?? ''),
        $nowMs,
    ]);
    $t2 = kg_hex_aes_encrypt($t2Plain, KG_LITE_T2_KEY, KG_LITE_T2_IV);
    $prevT1 = (string)($cred['t1'] ?? '');
    $t1Plain = ($prevT1 !== '' ? $prevT1 : '') . '|' . $nowMs;
    $t1 = kg_hex_aes_encrypt($t1Plain, KG_LITE_T1_KEY, KG_LITE_T1_IV);

    $dataMap = [
        'dfid'          => (string)($device['dfid'] ?? '-'),
        'p3'            => $p3,
        'plat'          => 1,
        't1'            => $t1,
        't2'            => $t2,
        't3'            => 'MCwwLDAsMCwwLDAsMCwwLDA=',
        'pk'            => $pk,
        'params'        => $encParams['str'],
        'userid'        => (string)$cred['userid'],
        'clienttime_ms' => $nowMs,
        'dev'           => (string)($device['dev'] ?? ''),
    ];

    $res = kg_http_request([
        'base_url'     => 'http://login.user.kugou.com',
        'path'         => '/v5/login_by_token',
        'method'       => 'POST',
        'data'         => $dataMap,
        'encrypt_type' => 'android',
        'device'       => $device,
        'cred'         => $cred,
    ]);

    $body = $res['json'] ?? [];
    if ((int)($body['status'] ?? 0) === 1 && !empty($body['data'])) {
        $d = $body['data'];
        if (!empty($d['secu_params'])) {
            $sec = kg_hex_aes_decrypt((string)$d['secu_params'], $encParams['key']);
            if (is_array($sec)) {
                $d = array_merge($d, $sec);
            } elseif (is_string($sec) && $sec !== '') {
                $d['token'] = $sec;
            }
        }
        $nextCred = [
            'userid'       => (string)($d['userid'] ?? $cred['userid']),
            'token'        => (string)($d['token'] ?? $cred['token']),
            't1'           => (string)($d['t1'] ?? $prevT1),
            'nickname'     => (string)($d['nickname'] ?? ($cred['nickname'] ?? '酷狗概念版用户')),
            'pic'          => (string)($d['pic'] ?? ($cred['pic'] ?? '')),
            'vip_type'     => (int)($d['vip_type'] ?? ($cred['vip_type'] ?? 0)),
            'updated_at'   => date('Y-m-d H:i:s'),
            'refreshed_at' => time(),
        ];
        upsert_setting(KG_KEY_CRED, json_encode($nextCred, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        return $nextCred;
    }

    return null;
}

function kg_get_active_credential(array $device, bool $autoRefresh = true): ?array
{
    $cred = kg_load_credential();
    if ($cred === null) return null;
    $lastRefresh = (int)($cred['refreshed_at'] ?? 0);
    // 超过 24 小时静默尝试自动续期一次
    if ($autoRefresh && (time() - $lastRefresh) > 86400) {
        try {
            $refreshed = kg_refresh_credential($cred, $device);
            if ($refreshed !== null) {
                return $refreshed;
            }
        } catch (Throwable $e) {
            // 续期失败不破坏既有可用 token，记录时间戳避免每次请求都重试
            $cred['refreshed_at'] = time() - 82800;
            upsert_setting(KG_KEY_CRED, json_encode($cred, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }
    return $cred;
}

function kg_mask_userid(string $uid): string
{
    $len = strlen($uid);
    if ($len <= 4) return $uid;
    return substr($uid, 0, 2) . str_repeat('*', max(2, $len - 4)) . substr($uid, -2);
}

function kg_fetch_lyric(string $hash, string $keyword, int $durationMs, array $device): string
{
    $searchRes = kg_http_request([
        'base_url'       => 'https://lyrics.kugou.com',
        'path'           => '/search',
        'method'         => 'GET',
        'params'         => [
            'ver'      => 1,
            'man'      => 'yes',
            'client'   => 'pc',
            'duration' => max(0, $durationMs),
            'hash'     => $hash,
            'keyword'  => $keyword,
        ],
        'clear_defaults' => true,
        'not_sign'       => true,
        'device'         => $device,
    ]);

    $cand = $searchRes['json']['candidates'][0] ?? null;
    if (!is_array($cand) || empty($cand['id']) || empty($cand['accesskey'])) {
        return '';
    }

    // 优先直接下载明文 LRC，失败再回退 KRC 解密
    foreach (['lrc', 'krc'] as $fmtTry) {
        $dlRes = kg_http_request([
            'base_url'       => 'https://lyrics.kugou.com',
            'path'           => '/download',
            'method'         => 'GET',
            'params'         => [
                'ver'       => 1,
                'client'    => 'pc',
                'id'        => (string)$cand['id'],
                'accesskey' => (string)$cand['accesskey'],
                'fmt'       => $fmtTry,
                'charset'   => 'utf8',
            ],
            'clear_defaults' => true,
            'not_sign'       => true,
            'device'         => $device,
        ]);

        $content = (string)($dlRes['json']['content'] ?? '');
        if ($content !== '') {
            $actualFmt = ($fmtTry === 'lrc' || (int)($dlRes['json']['contenttype'] ?? 0) !== 0) ? 'lrc' : 'krc';
            $decoded = kg_decode_krc_to_lrc($content, $actualFmt);
            if ($decoded !== '') {
                return $decoded;
            }
        }
    }
    return '';
}

function kg_fetch_user_playlists(array $cred, array $device, bool $bypassCache = false): array
{
    $cacheKey = 'pl_' . (string)$cred['userid'];
    if (!$bypassCache) {
        $cached = kg_cache_get(KG_KEY_CACHE_LIST, $cacheKey);
        if (is_array($cached)) {
            return ['items' => $cached, 'cached' => true];
        }
    }

    kg_check_circuit_breaker();
    $res = kg_http_request([
        'base_url'     => 'https://gateway.kugou.com',
        'path'         => '/v7/get_all_list',
        'method'       => 'POST',
        'router'       => 'cloudlist.service.kugou.com',
        'params'       => [
            'plat'   => 1,
            'userid' => (int)$cred['userid'],
            'token'  => (string)$cred['token'],
        ],
        'data'         => [
            'userid'    => (string)$cred['userid'],
            'token'     => (string)$cred['token'],
            'total_ver' => 979,
            'type'      => 2,
            'page'      => 1,
            'pagesize'  => 50,
        ],
        'encrypt_type' => 'android',
        'device'       => $device,
        'cred'         => $cred,
    ]);

    $j = $res['json'] ?? [];
    $errCode = (int)($j['error_code'] ?? ($j['err_code'] ?? 0));
    if (in_array($errCode, [20017, 20018, 20028], true)) {
        kg_record_risk_event("获取歌单触发风控码 {$errCode}", true);
        json_error("触发酷狗风控码 ({$errCode})，防封号熔断保护已自动启动（冷却30分钟）", 503, 'RISK_CIRCUIT_TRIPPED');
    }

    $rawList = $j['data']['info'] ?? [];
    $items = [];
    foreach ($rawList as $pl) {
        $listid = (int)($pl['listid'] ?? 0);
        $gid = (string)($pl['global_collection_id'] ?? '');
        if ($listid <= 0 && $gid === '') continue;
        $name = (string)($pl['name'] ?? '未命名歌单');
        $pic = str_replace('{size}', '240', (string)($pl['pic'] ?? ''));
        $isFav = ($listid === 2 || stripos($name, '我喜欢') !== false || stripos($name, '默认收藏') !== false);
        $items[] = [
            'listid'               => $listid,
            'global_collection_id' => $gid,
            'name'                 => $name,
            'count'                => (int)($pl['count'] ?? 0),
            'pic'                  => is_safe_http_url($pic) ? $pic : '',
            'is_mine'              => ((string)($pl['list_create_userid'] ?? '') === (string)$cred['userid']) || $listid <= 10,
            'is_fav'               => $isFav,
        ];
    }

    // 把「我喜欢」排到最前面
    usort($items, static function ($a, $b) {
        if ($a['is_fav'] !== $b['is_fav']) return $a['is_fav'] ? -1 : 1;
        if ($a['is_mine'] !== $b['is_mine']) return $a['is_mine'] ? -1 : 1;
        return $a['listid'] <=> $b['listid'];
    });

    if (!empty($items)) {
        kg_cache_set(KG_KEY_CACHE_LIST, $cacheKey, $items, 300, 30);
        kg_record_healthy_call(false);
    }
    return ['items' => $items, 'cached' => false];
}

function kg_fetch_playlist_tracks(string $gid, int $page, int $pagesize, ?array $cred, array $device): array
{
    $cacheKey = 'tr_' . md5($gid . "|{$page}|{$pagesize}");
    $cached = kg_cache_get(KG_KEY_CACHE_LIST, $cacheKey);
    if (is_array($cached)) {
        return ['items' => $cached, 'cached' => true];
    }

    kg_check_circuit_breaker();
    $res = kg_http_request([
        'base_url'     => 'https://gateway.kugou.com',
        'path'         => '/pubsongs/v2/get_other_list_file_nofilt',
        'method'       => 'GET',
        'params'       => [
            'area_code'            => 1,
            'begin_idx'            => ($page - 1) * $pagesize,
            'plat'                 => 1,
            'type'                 => 1,
            'mode'                 => 1,
            'personal_switch'      => 1,
            'extend_fields'        => 'abtags,hot_cmt,popularization',
            'pagesize'             => $pagesize,
            'global_collection_id' => $gid,
        ],
        'encrypt_type' => 'android',
        'device'       => $device,
        'cred'         => $cred,
    ]);

    $j = $res['json'] ?? [];
    $rawSongs = $j['data']['songs'] ?? ($j['data']['info'] ?? []);
    $items = [];
    foreach ($rawSongs as $s) {
        $hash = strtolower((string)($s['hash'] ?? ($s['audio_info']['hash'] ?? '')));
        if ($hash === '') continue;
        $rawName = (string)($s['name'] ?? ($s['filename'] ?? ''));
        $artist = (string)($s['singername'] ?? '');
        $title = $rawName;
        if ($artist === '' && strpos($rawName, ' - ') !== false) {
            [$artist, $title] = explode(' - ', $rawName, 2);
        }
        $cover = str_replace('{size}', '400', (string)($s['cover'] ?? ($s['trans_param']['union_cover'] ?? '')));
        $dur = (int)($s['timelen'] ?? 0);
        if ($dur > 1000) $dur = (int)round($dur / 1000);
        $items[] = [
            'hash'           => $hash,
            'fileid'         => (int)($s['fileid'] ?? 0),
            'album_id'       => (string)($s['album_id'] ?? '0'),
            'album_audio_id' => (int)($s['mixsongid'] ?? ($s['album_audio_id'] ?? 0)),
            'title'          => trim($title) ?: $rawName,
            'artist'         => trim($artist) ?: 'Unknown',
            'album'          => (string)($s['albuminfo']['name'] ?? ''),
            'cover'          => is_safe_http_url($cover) ? $cover : '',
            'duration'       => $dur,
            'is_vip'         => ((int)($s['privilege'] ?? 0)) >= 8,
        ];
    }

    if (!empty($items)) {
        kg_cache_set(KG_KEY_CACHE_LIST, $cacheKey, $items, 300, 40);
    }
    return ['items' => $items, 'cached' => false];
}

/* ==================== 接口路由分发 ==================== */

try {
    start_secure_session();

    // 1. 公开状态查询（绝不暴露 token / userid / dfid 原文）
    if ($method === 'GET' && $action === 'status') {
        $cred = kg_load_credential();
        $guard = kg_get_guard_config();
        $settings = get_all_settings();
        $dev = json_decode((string)($settings[KG_KEY_DEVICE] ?? '{}'), true);
        $circuitActive = (int)($guard['circuit_until'] ?? 0) > time();

        json_ok([
            'connected'          => $cred !== null,
            'nickname'           => $cred['nickname'] ?? '',
            'userid_masked'      => $cred ? kg_mask_userid((string)$cred['userid']) : '',
            'vip_type'           => (int)($cred['vip_type'] ?? 0),
            'updated_at'         => $cred['updated_at'] ?? '',
            'device_registered'  => (is_array($dev) && !empty($dev['dfid']) && $dev['dfid'] !== '-'),
            'is_admin'           => is_admin_logged_in(),
            'guard'              => [
                'allow_guest_search'    => (bool)$guard['allow_guest_search'],
                'allow_guest_play'      => (bool)$guard['allow_guest_play'],
                'allow_guest_playlists' => (bool)$guard['allow_guest_playlists'],
                'ip_rpm_limit'          => (int)$guard['ip_rpm_limit'],
                'global_rpm_limit'      => (int)$guard['global_rpm_limit'],
                'circuit_active'        => $circuitActive,
                'circuit_remain_sec'    => $circuitActive ? max(0, (int)$guard['circuit_until'] - time()) : 0,
                'circuit_reason'        => $circuitActive ? (string)$guard['circuit_reason'] : '',
                'today_play_calls'      => ($guard['today_date'] === date('Y-m-d')) ? (int)$guard['today_play_calls'] : 0,
            ],
        ]);
    }

    // 2. 管理员更新防封号配置 / 手动解除熔断
    if ($method === 'POST' && $action === 'guard_config') {
        require_admin(true);
        $body = get_json_body();
        $guard = kg_get_guard_config();

        if (array_key_exists('allow_guest_search', $body)) {
            $guard['allow_guest_search'] = (bool)$body['allow_guest_search'];
        }
        if (array_key_exists('allow_guest_play', $body)) {
            $guard['allow_guest_play'] = (bool)$body['allow_guest_play'];
        }
        if (array_key_exists('allow_guest_playlists', $body)) {
            $guard['allow_guest_playlists'] = (bool)$body['allow_guest_playlists'];
        }
        if (isset($body['ip_rpm_limit'])) {
            $guard['ip_rpm_limit'] = max(2, min(30, (int)$body['ip_rpm_limit']));
        }
        if (isset($body['global_rpm_limit'])) {
            $guard['global_rpm_limit'] = max(5, min(60, (int)$body['global_rpm_limit']));
        }
        if (!empty($body['reset_circuit'])) {
            $guard['circuit_until'] = 0;
            $guard['circuit_reason'] = '';
            $guard['consecutive_failures'] = 0;
        }
        kg_save_guard_config($guard);
        json_ok(['saved' => true, 'guard' => $guard]);
    }

    // 3. 管理员手动触发 Token 续期
    if ($method === 'POST' && $action === 'refresh_token') {
        require_admin(true);
        $device = kg_ensure_device(false);
        $cred = kg_load_credential();
        if (!$cred) {
            json_error('尚未绑定酷狗概念版账号', 400);
        }
        $next = kg_refresh_credential($cred, $device);
        if (!$next) {
            json_error('Token 续期未返回新凭据，若已过期请重新扫码', 502);
        }
        json_ok([
            'refreshed'     => true,
            'nickname'      => $next['nickname'],
            'userid_masked' => kg_mask_userid($next['userid']),
            'updated_at'    => $next['updated_at'],
        ]);
    }

    // 4. 管理员发起酷狗概念版扫码二维码生成
    if ($method === 'POST' && $action === 'qr_create') {
        require_admin(true);
        $device = kg_ensure_device(false);

        $res = kg_http_request([
            'base_url'     => 'https://login-user.kugou.com',
            'path'         => '/v2/qrcode',
            'method'       => 'GET',
            'params'       => [
                'appid'      => 1001,
                'type'       => 1,
                'plat'       => 4,
                'qrcode_txt' => 'https://h5.kugou.com/apps/loginQRCode/html/index.html?appid=' . KG_LITE_APPID . '&',
                'srcappid'   => KG_SRC_APPID,
            ],
            'encrypt_type' => 'web',
            'device'       => $device,
        ]);

        $data = $res['json']['data'] ?? [];
        $qrcode = (string)($data['qrcode'] ?? '');
        $qrImg = (string)($data['qrcode_img'] ?? '');
        if ($qrcode === '') {
            $errMsg = (string)($res['json']['data'] ?? ($res['json']['error_code'] ?? '获取失败'));
            json_error('获取酷狗概念版二维码失败：' . $errMsg, 502);
        }

        $qrBase64 = '';
        if ($qrImg !== '' && is_safe_http_url($qrImg)) {
            $ch = curl_init($qrImg);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT        => 10,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
            ]);
            $png = curl_exec($ch);
            curl_close($ch);
            if (is_string($png) && strlen($png) > 100) {
                $qrBase64 = 'data:image/png;base64,' . base64_encode($png);
            }
        }

        $_SESSION['kg_qr_session'] = [
            'qrcode'     => $qrcode,
            'created_at' => time(),
            'last_poll'  => 0,
        ];

        json_ok([
            'qrcode'          => $qrcode,
            'qr_image_base64' => $qrBase64,
            'qr_image_url'    => $qrImg,
            'qr_scan_url'     => 'https://h5.kugou.com/apps/loginQRCode/html/index.html?appid=' . KG_LITE_APPID . '&qrcode=' . rawurlencode($qrcode),
            'dfid_ready'      => ($device['dfid'] !== '-'),
        ]);
    }

    // 5. 管理员轮询扫码状态
    if ($method === 'GET' && $action === 'qr_check') {
        require_admin(false);
        $qr = $_SESSION['kg_qr_session'] ?? null;
        if (!is_array($qr) || empty($qr['qrcode'])) {
            json_ok(['state' => 'expired', 'message' => '二维码会话已过期，请重新生成']);
        }
        if (time() - (int)($qr['created_at'] ?? 0) > 180) {
            unset($_SESSION['kg_qr_session']);
            json_ok(['state' => 'expired', 'message' => '二维码已超时失效，请重新生成']);
        }
        $nowF = microtime(true);
        if (($nowF - (float)($qr['last_poll'] ?? 0)) < 2.2) {
            json_ok(['state' => 'waiting', 'message' => '等待手机酷狗概念版 App 扫码...']);
        }
        $_SESSION['kg_qr_session']['last_poll'] = $nowF;

        $device = kg_ensure_device(false);
        $res = kg_http_request([
            'base_url'     => 'https://login-user.kugou.com',
            'path'         => '/v2/get_userinfo_qrcode',
            'method'       => 'GET',
            'params'       => [
                'plat'     => 4,
                'appid'    => KG_LITE_APPID,
                'srcappid' => KG_SRC_APPID,
                'qrcode'   => (string)$qr['qrcode'],
            ],
            'encrypt_type' => 'web',
            'device'       => $device,
        ]);

        $d = $res['json']['data'] ?? [];
        $status = (int)($d['status'] ?? 1);

        if ($status === 0) {
            unset($_SESSION['kg_qr_session']);
            json_ok(['state' => 'expired', 'message' => '二维码已失效，请重新获取']);
        }
        if ($status === 1) {
            json_ok(['state' => 'waiting', 'message' => '请打开手机「酷狗概念版」App 扫码']);
        }
        if ($status === 2) {
            $nick = (string)($d['nickname'] ?? '');
            json_ok(['state' => 'scanned', 'message' => ($nick !== '' ? "「{$nick}」已扫码，" : '已扫码，') . '请在手机上点击「确认登录」']);
        }
        if ($status === 4 && !empty($d['token']) && !empty($d['userid'])) {
            $cred = [
                'userid'       => (string)$d['userid'],
                'token'        => (string)$d['token'],
                't1'           => (string)($d['t1'] ?? ''),
                'nickname'     => (string)($d['nickname'] ?? '酷狗概念版用户'),
                'pic'          => (string)($d['pic'] ?? ''),
                'vip_type'     => (int)($d['vip_type'] ?? 0),
                'updated_at'   => date('Y-m-d H:i:s'),
                'refreshed_at' => time(),
            ];
            upsert_setting(KG_KEY_CRED, json_encode($cred, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            unset($_SESSION['kg_qr_session']);
            kg_clear_list_cache();

            $guard = kg_get_guard_config();
            $guard['circuit_until'] = 0;
            $guard['circuit_reason'] = '';
            $guard['consecutive_failures'] = 0;
            kg_save_guard_config($guard);

            json_ok([
                'state'         => 'confirmed',
                'message'       => '酷狗概念版扫码绑定并持久化成功！',
                'nickname'      => $cred['nickname'],
                'userid_masked' => kg_mask_userid($cred['userid']),
                'vip_type'      => $cred['vip_type'],
            ]);
        }

        json_ok(['state' => 'waiting', 'message' => '等待手机确认登录...']);
    }

    // 6. 管理员一键解绑酷狗账号
    if ($method === 'POST' && $action === 'logout') {
        require_admin(true);
        unset($_SESSION['kg_qr_session']);
        upsert_setting(KG_KEY_CRED, '');
        upsert_setting(KG_KEY_CACHE_URL, '{}');
        kg_clear_list_cache();
        json_ok(['disconnected' => true]);
    }

    // 7. 获取我的酷狗概念版歌单列表（自建歌单 + 我喜欢 + 收藏歌单，5 分钟缓存 + 权限保护）
    if ($method === 'GET' && $action === 'playlists') {
        $guard = kg_get_guard_config();
        $isAdmin = is_admin_logged_in();
        if (!$isAdmin && empty($guard['allow_guest_playlists'])) {
            json_error('管理员已开启「仅管理员查看酷狗云歌单」隐私保护', 403, 'GUEST_PLAYLISTS_DISABLED');
        }
        $device = kg_ensure_device(false);
        $cred = kg_get_active_credential($device, true);
        if (!$cred) {
            json_ok(['connected' => false, 'items' => []]);
        }
        $bypass = !empty($_GET['refresh']) && $isAdmin;
        $data = kg_fetch_user_playlists($cred, $device, $bypass);
        json_ok(array_merge(['connected' => true], $data));
    }

    // 8. 获取指定酷狗歌单内所有歌曲
    if ($method === 'GET' && $action === 'playlist_tracks') {
        $guard = kg_get_guard_config();
        $isAdmin = is_admin_logged_in();
        if (!$isAdmin && empty($guard['allow_guest_playlists'])) {
            json_error('管理员已关闭访客查看酷狗云歌单', 403, 'GUEST_PLAYLISTS_DISABLED');
        }
        $gid = trim((string)($_GET['id'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_\-]{6,120}$/', $gid)) {
            json_error('无效的歌单 global_collection_id', 422);
        }
        $page = max(1, (int)($_GET['page'] ?? 1));
        $pagesize = min(60, max(1, (int)($_GET['pagesize'] ?? 40)));
        $device = kg_ensure_device(false);
        $cred = kg_get_active_credential($device, false);
        $data = kg_fetch_playlist_tracks($gid, $page, $pagesize, $cred, $device);
        json_ok($data);
    }

    // 9. 搜歌接口（零 Token 暴露 + 10 分钟缓存 + 限流）
    if ($method === 'GET' && $action === 'search') {
        $guard = kg_get_guard_config();
        $isAdmin = is_admin_logged_in();
        if (!$isAdmin && empty($guard['allow_guest_search'])) {
            json_error('管理员已关闭访客搜歌权限', 403, 'GUEST_SEARCH_DISABLED');
        }

        $q = trim((string)($_GET['q'] ?? ''));
        if ($q === '') {
            json_ok(['items' => [], 'cached' => false]);
        }
        $page = max(1, (int)($_GET['page'] ?? 1));
        $pagesize = min(20, max(1, (int)($_GET['num'] ?? 15)));

        $cacheKey = md5(mb_strtolower($q, 'UTF-8') . "|{$page}|{$pagesize}");
        $cached = kg_cache_get(KG_KEY_CACHE_SEARCH, $cacheKey);
        if (is_array($cached)) {
            json_ok(['items' => $cached, 'cached' => true]);
        }

        kg_enforce_rate_limit('search', max(12, (int)$guard['ip_rpm_limit'] + 4), max(30, (int)$guard['global_rpm_limit']));
        $device = kg_ensure_device(false);

        $res = kg_http_request([
            'base_url'     => 'https://gateway.kugou.com',
            'path'         => '/v2/search/song',
            'method'       => 'GET',
            'router'       => 'complexsearch.kugou.com',
            'params'       => [
                'keyword'         => $q,
                'page'            => $page,
                'pagesize'        => $pagesize,
                'platform'        => 'AndroidFilter',
                'iscorrection'    => 1,
                'privilegefilter' => 0,
                'area_code'       => 1,
                'dopicfull'       => 1,
                'clientver'       => 201,
            ],
            'encrypt_type' => 'android',
            'device'       => $device,
            'cred'         => null,
        ]);

        $lists = $res['json']['data']['lists'] ?? [];
        $items = [];
        foreach ($lists as $s) {
            $hash = strtolower((string)($s['FileHash'] ?? ($s['SQFileHash'] ?? '')));
            if ($hash === '') continue;
            $title = strip_tags((string)($s['SongName'] ?? ($s['OriSongName'] ?? '')));
            $artist = strip_tags((string)($s['SingerName'] ?? 'Unknown'));
            $album = strip_tags((string)($s['AlbumName'] ?? ''));
            $cover = str_replace('{size}', '400', (string)($s['Image'] ?? ''));
            $items[] = [
                'hash'           => $hash,
                'album_id'       => (string)($s['AlbumID'] ?? '0'),
                'album_audio_id' => (int)($s['MixSongID'] ?? ($s['ID'] ?? 0)),
                'title'          => $title,
                'artist'         => $artist,
                'album'          => $album,
                'cover'          => is_safe_http_url($cover) ? $cover : '',
                'duration'       => (int)($s['Duration'] ?? 0),
                'is_vip'         => ((int)($s['Privilege'] ?? 0)) >= 8,
            ];
        }

        if (!empty($items)) {
            kg_cache_set(KG_KEY_CACHE_SEARCH, $cacheKey, $items, 600, 35);
        }
        json_ok(['items' => $items, 'cached' => false]);
    }

    // 10. 音频直链 + LRC 歌词解析
    if ($method === 'GET' && $action === 'play_url') {
        $guard = kg_get_guard_config();
        $isAdmin = is_admin_logged_in();
        if (!$isAdmin && empty($guard['allow_guest_play'])) {
            json_error('管理员已开启「仅管理员播放酷狗音源」防封号模式', 403, 'GUEST_PLAY_DISABLED');
        }

        $hash = strtolower(trim((string)($_GET['hash'] ?? '')));
        $albumId = preg_replace('/\D+/', '', (string)($_GET['album_id'] ?? '0')) ?: '0';
        $albumAudioId = max(0, (int)($_GET['album_audio_id'] ?? 0));
        $keyword = trim((string)($_GET['keyword'] ?? ''));
        $duration = max(0, (int)($_GET['duration'] ?? 0));

        if (!preg_match('/^[a-f0-9]{32}$/', $hash)) {
            json_error('无效的酷狗歌曲 hash', 422);
        }

        $cached = kg_cache_get(KG_KEY_CACHE_URL, $hash);
        if (is_array($cached) && !empty($cached['audio_url'])) {
            if (empty($cached['lrc_content']) && $keyword !== '') {
                $lrcFill = kg_fetch_lyric($hash, $keyword, $duration * 1000, kg_ensure_device(false));
                if ($lrcFill !== '') {
                    $cached['lrc_content'] = $lrcFill;
                    kg_cache_set(KG_KEY_CACHE_URL, $hash, $cached, 1200, 60);
                }
            }
            json_ok(array_merge($cached, ['cached' => true]));
        }

        kg_check_circuit_breaker();
        kg_enforce_rate_limit('play', (int)$guard['ip_rpm_limit'], (int)$guard['global_rpm_limit']);

        $device = kg_ensure_device(false);
        $cred = kg_get_active_credential($device, true);

        $callV5Url = static function (int $freePart) use ($albumId, $hash, $albumAudioId, $device, $cred): array {
            return kg_http_request([
                'base_url'     => 'https://gateway.kugou.com',
                'path'         => '/v5/url',
                'method'       => 'GET',
                'router'       => 'trackercdn.kugou.com',
                'params'       => [
                    'album_id'       => (int)$albumId,
                    'area_code'      => 1,
                    'hash'           => $hash,
                    'ssa_flag'       => 'is_fromtrack',
                    'version'        => 11430,
                    'page_id'        => 967177915,
                    'quality'        => 128,
                    'album_audio_id' => $albumAudioId,
                    'behavior'       => 'play',
                    'pid'            => 411,
                    'cmd'            => 26,
                    'pidversion'     => 3001,
                    'IsFreePart'     => $freePart,
                    'ppage_id'       => '356753938,823673182,967485191',
                    'cdnBackup'      => 1,
                    'module'         => '',
                    'clientver'      => 11430,
                ],
                'encrypt_type' => 'android',
                'encrypt_key'  => true,
                'device'       => $device,
                'cred'         => $cred,
            ]);
        };

        $extractAudioUrl = static function (array $j): string {
            $candidates = [];
            foreach (['url', 'backupUrl', 'backup_url'] as $k) {
                if (!empty($j[$k]) && is_array($j[$k])) {
                    $candidates = array_merge($candidates, $j[$k]);
                }
            }
            if (!empty($j['data']['goods']) && is_array($j['data']['goods'])) {
                foreach ($j['data']['goods'] as $g) {
                    foreach ((array)($g['info']['tracker_url'] ?? []) as $u) {
                        $candidates[] = $u;
                    }
                }
            }
            foreach ($candidates as $u) {
                $u = trim((string)$u);
                if (is_safe_http_url($u)) {
                    return $u;
                }
            }
            return '';
        };

        $res = $callV5Url($cred ? 0 : 1);
        $j = $res['json'] ?? [];
        $errCode = (int)($j['err_code'] ?? ($j['error_code'] ?? 0));
        if (in_array($errCode, [20017, 20018, 20028, 10002], true) || $res['http_code'] === 403) {
            kg_record_risk_event("酷狗返回风控/鉴权异常码 {$errCode} (HTTP {$res['http_code']})", true);
            json_error("触发酷狗风控异常码 ({$errCode})，防封号熔断保护已自动启动（冷却30分钟）", 503, 'RISK_CIRCUIT_TRIPPED');
        }

        $audioUrl = $extractAudioUrl($j);
        $isPreview = false;

        // 兜底1：尝试概念版 /v6/priv_url
        if ($audioUrl === '' && $cred !== null) {
            $nowMs = (int)(microtime(true) * 1000);
            $privRes = kg_http_request([
                'base_url'     => 'http://gateway.kugou.com',
                'path'         => '/v6/priv_url',
                'method'       => 'POST',
                'router'       => 'tracker.kugou.com',
                'data'         => [
                    'area_code' => '1',
                    'behavior'  => 'play',
                    'qualities' => ['128', '320'],
                    'resource'  => [
                        'album_audio_id' => $albumAudioId,
                        'collect_list_id' => '3',
                        'collect_time'   => $nowMs,
                        'hash'           => $hash,
                        'id'             => 0,
                        'page_id'        => 1,
                        'type'           => 'audio',
                    ],
                    'token'         => (string)$cred['token'],
                    'tracker_param' => [
                        'all_m'         => 1,
                        'auth'          => '',
                        'is_free_part'  => 0,
                        'key'           => kg_sign_key_lite($hash, (string)$device['mid'], (string)$cred['userid']),
                        'module_id'     => 0,
                        'need_climax'   => 1,
                        'need_xcdn'     => 1,
                        'open_time'     => '',
                        'pid'           => '411',
                        'pidversion'    => '3001',
                        'priv_vip_type' => '6',
                        'viptoken'      => '',
                    ],
                    'userid' => (string)$cred['userid'],
                    'vip'    => (int)($cred['vip_type'] ?? 0),
                ],
                'encrypt_type' => 'android',
                'device'       => $device,
                'cred'         => $cred,
            ]);
            $pj = $privRes['json'] ?? [];
            $audioUrl = $extractAudioUrl($pj);
        }

        // 兜底2：允许尝试试听片段（IsFreePart = 1），避免无绿钻歌曲直接 404
        if ($audioUrl === '' && $cred !== null) {
            $freeRes = $callV5Url(1);
            $fj = $freeRes['json'] ?? [];
            $audioUrl = $extractAudioUrl($fj);
            if ($audioUrl !== '') {
                $isPreview = true;
            }
        }

        if ($audioUrl === '') {
            $statusVal = (int)($j['status'] ?? 0);
            json_error(
                $cred
                    ? "未能获取到该曲目播放直链 (status={$statusVal}, err={$errCode})"
                    : '该曲目需先在后台 [04] 扫码绑定酷狗概念版账号后播放',
                404,
                'PLAY_URL_UNAVAILABLE'
            );
        }

        kg_record_healthy_call(true);
        $lrc = kg_fetch_lyric($hash, $keyword, $duration * 1000, $device);
        $payload = [
            'hash'        => $hash,
            'audio_url'   => $audioUrl,
            'ext'         => (string)($j['extName'] ?? 'mp3'),
            'lrc_content' => $lrc,
            'is_preview'  => $isPreview || (!empty($j['priv_status']) && !$cred),
        ];
        kg_cache_set(KG_KEY_CACHE_URL, $hash, $payload, 1200, 60);
        json_ok(array_merge($payload, ['cached' => false]));
    }

    // 11. 收藏歌曲（支持存入博客站内歌单 site、同步收藏到酷狗账号云歌单 kugou、或双端同时收藏 both）
    if ($method === 'POST' && ($action === 'collect' || $action === 'import_track')) {
        require_admin(true);
        $body = get_json_body();
        $target = ($action === 'import_track') ? 'site' : (string)($body['target'] ?? 'both');
        $hash = strtolower(trim((string)($body['hash'] ?? '')));
        $albumId = preg_replace('/\D+/', '', (string)($body['album_id'] ?? '0')) ?: '0';
        $albumAudioId = max(0, (int)($body['album_audio_id'] ?? 0));
        $title = trim((string)($body['title'] ?? ''));
        $artist = trim((string)($body['artist'] ?? 'Unknown'));
        $cover = trim((string)($body['cover'] ?? ''));
        $duration = max(0, (int)($body['duration'] ?? 0));
        $listId = (int)($body['listid'] ?? 0);

        if (!preg_match('/^[a-f0-9]{32}$/', $hash) || $title === '') {
            json_error('歌曲参数无效', 422);
        }
        if ($cover !== '' && !is_safe_http_url($cover)) {
            $cover = '';
        }

        $device = kg_ensure_device(false);
        $siteSaved = false;
        $siteId = 0;
        $kugouSaved = false;
        $kugouMsg = '';

        // 写入博客站内歌单（music_tracks）
        if ($target === 'site' || $target === 'both') {
            $pdo = db();
            $exists = $pdo->prepare('SELECT id FROM music_tracks WHERE audio_url LIKE ? LIMIT 1');
            $exists->execute(["kugou://{$hash}%"]);
            $existId = (int)$exists->fetchColumn();
            if ($existId > 0) {
                $siteId = $existId;
                $siteSaved = true;
            } else {
                $lrc = kg_fetch_lyric($hash, "{$artist} - {$title}", $duration * 1000, $device);
                $marker = "kugou://{$hash}?album_id={$albumId}&album_audio_id={$albumAudioId}";
                $maxSort = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) FROM music_tracks')->fetchColumn();
                $ins = $pdo->prepare(
                    "INSERT INTO music_tracks
                     (title, artist, source_type, audio_url, audio_path, cover_url, cover_path, lrc_content, duration_sec, file_size, mime_type, sort_order)
                     VALUES (?, ?, 'url', ?, '', ?, '', ?, ?, 0, 'audio/kugou', ?)"
                );
                $ins->execute([
                    mb_substr($title, 0, 120, 'UTF-8'),
                    mb_substr($artist ?: 'Unknown', 0, 120, 'UTF-8'),
                    $marker,
                    $cover,
                    $lrc,
                    $duration,
                    $maxSort + 1,
                ]);
                $siteId = (int)$pdo->lastInsertId();
                $siteSaved = true;
            }
        }

        // 同步收藏到酷狗概念版云歌单（默认找「我喜欢」歌单）
        if ($target === 'kugou' || $target === 'both') {
            $cred = kg_get_active_credential($device, true);
            if ($cred) {
                kg_check_circuit_breaker();
                if ($listId <= 0) {
                    $plRes = kg_fetch_user_playlists($cred, $device, false);
                    foreach ($plRes['items'] as $pl) {
                        if (!empty($pl['is_fav']) && $pl['listid'] > 0) {
                            $listId = (int)$pl['listid'];
                            break;
                        }
                    }
                    if ($listId <= 0 && !empty($plRes['items'][0]['listid'])) {
                        $listId = (int)$plRes['items'][0]['listid'];
                    }
                }
                if ($listId > 0) {
                    $songNameFormatted = ($artist && $artist !== 'Unknown') ? "{$artist} - {$title}" : $title;
                    $addRes = kg_http_request([
                        'base_url'     => 'https://gateway.kugou.com',
                        'path'         => '/cloudlist.service/v6/add_song',
                        'method'       => 'POST',
                        'params'       => [
                            'last_time' => time(),
                            'last_area' => 'gztx',
                            'userid'    => (string)$cred['userid'],
                            'token'     => (string)$cred['token'],
                        ],
                        'data'         => [
                            'userid'      => (string)$cred['userid'],
                            'token'       => (string)$cred['token'],
                            'listid'      => $listId,
                            'list_ver'    => 0,
                            'type'        => 0,
                            'slow_upload' => 1,
                            'scene'       => 'false;null',
                            'data'        => [[
                                'number'    => 1,
                                'name'      => $songNameFormatted,
                                'hash'      => $hash,
                                'size'      => 0,
                                'sort'      => 0,
                                'timelen'   => 0,
                                'bitrate'   => 0,
                                'album_id'  => (int)$albumId,
                                'mixsongid' => $albumAudioId,
                            ]],
                        ],
                        'encrypt_type' => 'android',
                        'device'       => $device,
                        'cred'         => $cred,
                    ]);
                    $aj = $addRes['json'] ?? [];
                    if ((int)($aj['status'] ?? 0) === 1 || (int)($aj['error_code'] ?? -1) === 0) {
                        $kugouSaved = true;
                        kg_clear_list_cache();
                    } else {
                        $kugouMsg = (string)($aj['error_msg'] ?? ($aj['err_msg'] ?? '酷狗云歌单同步未返回成功'));
                    }
                }
            } else {
                $kugouMsg = '未绑定酷狗账号，仅保存至博客站内歌单';
            }
        }

        json_ok([
            'site_saved'  => $siteSaved,
            'site_id'     => $siteId,
            'kugou_saved' => $kugouSaved,
            'kugou_msg'   => $kugouMsg,
            'title'       => $title,
        ], 201);
    }

    // 12. 管理员将酷狗歌单批量同步进博客站内歌单（零占用主机空间）
    if ($method === 'POST' && $action === 'sync_playlist') {
        require_admin(true);
        $body = get_json_body();
        $gid = trim((string)($body['global_collection_id'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_\-]{6,120}$/', $gid)) {
            json_error('无效的歌单 global_collection_id', 422);
        }

        $device = kg_ensure_device(false);
        $cred = kg_get_active_credential($device, false);
        $trRes = kg_fetch_playlist_tracks($gid, 1, 50, $cred, $device);
        $songs = $trRes['items'] ?? [];
        if (empty($songs)) {
            json_error('该歌单暂无可同步的曲目', 404);
        }

        $pdo = db();
        $existingRows = $pdo->query("SELECT audio_url FROM music_tracks WHERE audio_url LIKE 'kugou://%'")->fetchAll(PDO::FETCH_COLUMN);
        $existingHashes = [];
        foreach ($existingRows as $u) {
            if (preg_match('#^kugou://([a-f0-9]{32})#i', (string)$u, $hm)) {
                $existingHashes[strtolower($hm[1])] = true;
            }
        }

        $maxSort = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) FROM music_tracks')->fetchColumn();
        $ins = $pdo->prepare(
            "INSERT INTO music_tracks
             (title, artist, source_type, audio_url, audio_path, cover_url, cover_path, lrc_content, duration_sec, file_size, mime_type, sort_order)
             VALUES (?, ?, 'url', ?, '', ?, '', '', ?, 0, 'audio/kugou', ?)"
        );

        $added = 0;
        $skipped = 0;
        foreach ($songs as $s) {
            $h = strtolower((string)$s['hash']);
            if (isset($existingHashes[$h])) {
                $skipped++;
                continue;
            }
            $maxSort++;
            $marker = "kugou://{$h}?album_id={$s['album_id']}&album_audio_id={$s['album_audio_id']}";
            $ins->execute([
                mb_substr((string)$s['title'], 0, 120, 'UTF-8'),
                mb_substr((string)$s['artist'] ?: 'Unknown', 0, 120, 'UTF-8'),
                $marker,
                (string)$s['cover'],
                (int)$s['duration'],
                $maxSort,
            ]);
            $existingHashes[$h] = true;
            $added++;
        }

        json_ok(['added' => $added, 'skipped' => $skipped, 'total' => count($songs)]);
    }

    // 13. 从酷狗云歌单移除歌曲
    if ($method === 'POST' && $action === 'uncollect_kugou') {
        require_admin(true);
        $body = get_json_body();
        $listId = (int)($body['listid'] ?? 0);
        $fileId = (int)($body['fileid'] ?? 0);
        if ($listId <= 0 || $fileId <= 0) {
            json_error('缺少 listid 或 fileid', 422);
        }
        $device = kg_ensure_device(false);
        $cred = kg_get_active_credential($device, true);
        if (!$cred) {
            json_error('尚未绑定酷狗账号', 401);
        }
        $res = kg_http_request([
            'base_url'     => 'https://gateway.kugou.com',
            'path'         => '/v4/delete_songs',
            'method'       => 'POST',
            'router'       => 'cloudlist.service.kugou.com',
            'data'         => [
                'listid'   => $listId,
                'userid'   => (string)$cred['userid'],
                'data'     => [['fileid' => $fileId]],
                'type'     => 0,
                'token'    => (string)$cred['token'],
                'list_ver' => 0,
            ],
            'encrypt_type' => 'android',
            'device'       => $device,
            'cred'         => $cred,
        ]);
        kg_clear_list_cache();
        json_ok(['deleted' => ((int)($res['json']['status'] ?? 0) === 1)]);
    }

    json_error('不支持的酷狗接口操作', 400);
} catch (Throwable $e) {
    $debug = !empty(app_config()['site']['debug']);
    json_error($debug ? $e->getMessage() : ('酷狗音乐服务异常：' . $e->getMessage()), 500);
}
