<?php
declare(strict_types=1);

$configPath = __DIR__ . '/config.php';
if (!is_file($configPath)) {
    if (defined('DEMONLIST_BOOTSTRAP_API') && DEMONLIST_BOOTSTRAP_API) {
        http_response_code(503);
        header('Content-Type: application/json; charset=UTF-8');
        echo json_encode(['message' => 'Application is not installed.', 'code' => 503]);
        exit;
    }

    header('Location: setup.php');
    exit;
}

$GLOBALS['app_config_path'] = $configPath;
ob_start();
$GLOBALS['app_config'] = require $configPath;
$configAccidentalOutput = ob_get_clean();
if (is_string($configAccidentalOutput) && trim(str_replace("\xEF\xBB\xBF", '', $configAccidentalOutput)) !== '') {
    echo $configAccidentalOutput;
}

$defaultConfigPath = __DIR__ . '/config.example.php';
$defaultConfig = is_file($defaultConfigPath) ? require $defaultConfigPath : null;
if (is_array($GLOBALS['app_config']) && is_array($defaultConfig)) {
    $mergeMissingConfig = static function (array $defaults, array $current) use (&$mergeMissingConfig): array {
        foreach ($defaults as $key => $value) {
            if (!array_key_exists($key, $current)) {
                $current[$key] = $value;
            } elseif (is_array($value) && is_array($current[$key])) {
                $current[$key] = $mergeMissingConfig($value, $current[$key]);
            }
        }
        return $current;
    };
    $mergedConfig = $mergeMissingConfig($defaultConfig, $GLOBALS['app_config']);
    if ($mergedConfig !== $GLOBALS['app_config']) {
        $serializedConfig = "<?php\ndeclare(strict_types=1);\n\nreturn " . var_export($mergedConfig, true) . ";\n";
        $temporaryConfigPath = $configPath . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $writeSucceeded = file_put_contents($temporaryConfigPath, $serializedConfig, LOCK_EX) !== false;
        if ($writeSucceeded) {
            $permissions = @fileperms($configPath);
            if ($permissions !== false) {
                @chmod($temporaryConfigPath, $permissions & 0777);
            }
            $writeSucceeded = @rename($temporaryConfigPath, $configPath);
        }
        if (!$writeSucceeded) {
            @unlink($temporaryConfigPath);
            error_log('config: could not persist newly added default keys to config.php');
        }
        $GLOBALS['app_config'] = $mergedConfig;
    }
}
$timezone = (string) ($GLOBALS['app_config']['app']['timezone'] ?? 'UTC');
date_default_timezone_set($timezone);
$isApiBootstrap = defined('DEMONLIST_BOOTSTRAP_API') && DEMONLIST_BOOTSTRAP_API;

$updateLockPath = __DIR__ . '/.update/maintenance.lock';
if (is_file($updateLockPath)) {
    $updateLockAge = time() - (int) filemtime($updateLockPath);
    if ($updateLockAge >= 0 && $updateLockAge < 600) {
        http_response_code(503);
        header('Retry-After: 30');
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'The site is installing an update. Please try again in a moment.';
        exit;
    }
    @unlink($updateLockPath);
}

$requestHost = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
$browserReportedPlainHttp = false;
foreach (['HTTP_ORIGIN', 'HTTP_REFERER'] as $originHeader) {
    $headerValue = trim((string) ($_SERVER[$originHeader] ?? ''));
    if ($headerValue === '') {
        continue;
    }
    $parsedScheme = strtolower((string) (parse_url($headerValue, PHP_URL_SCHEME) ?: ''));
    $parsedHost = strtolower((string) (parse_url($headerValue, PHP_URL_HOST) ?: ''));
    $parsedPort = parse_url($headerValue, PHP_URL_PORT);
    $parsedAuthority = $parsedHost . ($parsedPort !== null ? ':' . $parsedPort : '');
    if ($parsedScheme === 'http' && $requestHost !== '' && ($parsedAuthority === $requestHost || $parsedHost === $requestHost)) {
        $browserReportedPlainHttp = true;
        break;
    }
}

$trustProxy = (bool) ($GLOBALS['app_config']['security']['trust_proxy'] ?? false);
$proxyReportedHttps = strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
    || stripos((string) ($_SERVER['HTTP_CF_VISITOR'] ?? ''), '"https"') !== false;
$requestIsHttps = !$browserReportedPlainHttp
    && ((!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off')
        || ($trustProxy && $proxyReportedHttps)
        || (string) ($_SERVER['SERVER_PORT'] ?? '') === '443');

if (!headers_sent()) {
    $GLOBALS['app_csp_nonce'] = base64_encode(random_bytes(18));
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header_remove('X-Powered-By');
    if (!$isApiBootstrap) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }

    if ($requestIsHttps) {
        header('Strict-Transport-Security: max-age=15552000; includeSubDomains');
    }

    if ((bool) ($GLOBALS['app_config']['security']['csp_enabled'] ?? true)) {
        $frameSrc = [
            "'self'",
            'https://www.google.com',
            'https://www.gstatic.com',
            'https://www.youtube.com',
            'https://player.twitch.tv',
            'https://clips.twitch.tv',
            'https://player.bilibili.com',
            'https://player.vimeo.com',
            'https://www.dailymotion.com',
            'https://streamable.com',
            'https://drive.google.com',
            'https://discord.com',
        ];

        $widgetUrl = trim((string) ($GLOBALS['app_config']['discord']['server_widget_url'] ?? ''));
        $widgetScheme = is_string(parse_url($widgetUrl, PHP_URL_SCHEME)) ? strtolower((string) parse_url($widgetUrl, PHP_URL_SCHEME)) : '';
        $widgetHost = (string) (parse_url($widgetUrl, PHP_URL_HOST) ?: '');
        if (in_array($widgetScheme, ['http', 'https'], true) && $widgetHost !== '' && !in_array($widgetHost, $frameSrc, true)) {
            $frameSrc[] = 'https://' . $widgetHost;
        }

        $cspDirectives = [
            "default-src 'self'",
            "base-uri 'self'",
            "object-src 'none'",
            "frame-ancestors 'none'",
            "form-action 'self'",
            "script-src 'self' 'nonce-" . $GLOBALS['app_csp_nonce'] . "' https://www.google.com https://www.gstatic.com",
            "style-src 'self' 'unsafe-inline' https://fonts.googleapis.com https://cdnjs.cloudflare.com",
            "font-src 'self' data: https://fonts.gstatic.com https://cdnjs.cloudflare.com",
            "img-src 'self' data: https: http:",
            "media-src 'self' https: http:",
            'frame-src ' . implode(' ', $frameSrc),
            "connect-src 'self' https://www.google.com https://www.gstatic.com",
        ];
        header('Content-Security-Policy: ' . implode('; ', $cspDirectives));
    }
}

if (!$isApiBootstrap && session_status() !== PHP_SESSION_ACTIVE) {
    $sessionConfig = $GLOBALS['app_config'];
    $securityConfig = is_array($sessionConfig['security'] ?? null) ? $sessionConfig['security'] : [];
    $sessionBaseUrl = trim((string) ($sessionConfig['app']['base_url'] ?? ''), '/');
    $sessionNamespace = trim((string) ($sessionConfig['app']['session_namespace'] ?? ''));
    $sessionInstallPath = str_replace('\\', '/', (string) (realpath(__DIR__) ?: __DIR__));
    $sessionSeed = $sessionNamespace !== ''
        ? 'namespace:' . $sessionNamespace
        : implode('|', [
            'base:' . strtolower($sessionBaseUrl),
            'public:' . strtolower(trim((string) ($sessionConfig['app']['public_url'] ?? ''))),
            'path:' . strtolower($sessionInstallPath),
        ]);

    ini_set('session.use_strict_mode', '1');
    session_name('DLSESSID' . substr(hash('sha256', $sessionSeed), 0, 16));

    if (strtolower((string) ini_get('session.save_handler')) === 'files') {
        $rawSavePath = trim((string) session_save_path());
        $savePathParts = $rawSavePath !== '' ? explode(';', $rawSavePath) : [];
        $currentSaveDir = trim((string) end($savePathParts));
        if ($currentSaveDir === '' || !@is_dir($currentSaveDir) || !@is_writable($currentSaveDir)) {
            $fallbackCandidates = [];
            $tempDir = rtrim((string) sys_get_temp_dir(), '/\\');
            if ($tempDir !== '') {
                $fallbackCandidates[] = $tempDir . DIRECTORY_SEPARATOR . 'dl_sessions_' . substr(hash('sha256', $sessionSeed), 0, 12);
            }
            $fallbackCandidates[] = __DIR__ . '/db/.sessions';
            foreach ($fallbackCandidates as $candidateDir) {
                if (!@is_dir($candidateDir)) {
                    @mkdir($candidateDir, 0700, true);
                }
                if (@is_dir($candidateDir) && @is_writable($candidateDir)) {
                    if ($candidateDir === __DIR__ . '/db/.sessions' && !is_file($candidateDir . '/.htaccess')) {
                        @file_put_contents(
                            $candidateDir . '/.htaccess',
                            "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Deny from all\n</IfModule>\n"
                        );
                    }
                    @session_save_path($candidateDir);
                    break;
                }
            }
        }
    }

    // Sessions persist until explicit logout instead of expiring when the browser closes.
    $sessionLifetimeSeconds = 60 * 60 * 24 * 365;
    ini_set('session.gc_maxlifetime', (string) $sessionLifetimeSeconds);

    $cookieSecure = $requestIsHttps
        || ((bool) ($securityConfig['session_cookie_secure'] ?? false)
            && !$browserReportedPlainHttp
            && $proxyReportedHttps);

    $cookieParams = session_get_cookie_params();
    $cookieParams['lifetime'] = $sessionLifetimeSeconds;
    $legacyCookiePath = $sessionBaseUrl === '' ? '/' : '/' . $sessionBaseUrl;
    $cookieParams['path'] = '/';
    $cookieParams['httponly'] = (bool) ($securityConfig['session_cookie_httponly'] ?? true);
    $sameSite = (string) ($securityConfig['session_cookie_samesite'] ?? 'Lax');
    $cookieParams['samesite'] = in_array($sameSite, ['Lax', 'Strict', 'None'], true) ? $sameSite : 'Lax';
    if ($cookieParams['samesite'] === 'None' && !$cookieSecure) {
        $cookieParams['samesite'] = 'Lax';
    }
    $cookieParams['secure'] = $cookieSecure;
    session_set_cookie_params($cookieParams);

    @session_start();

    if ($legacyCookiePath !== '/' && isset($_COOKIE[session_name()]) && !headers_sent()) {
        setcookie(session_name(), '', [
            'expires' => time() - 3600,
            'path' => $legacyCookiePath,
            'secure' => (bool) ($cookieParams['secure'] ?? false),
            'httponly' => (bool) ($cookieParams['httponly'] ?? true),
            'samesite' => (string) ($cookieParams['samesite'] ?? 'Lax'),
        ]);
    }
}

require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/mailer.php';
if (!$isApiBootstrap) {
    csrf_cookie_sync();
}

if (!$isApiBootstrap && isset($_GET['lang']) && is_string($_GET['lang']) && is_supported_language($_GET['lang'])) {
    $_SESSION['language'] = $_GET['lang'];
}
if (!$isApiBootstrap && isset($_GET['theme']) && is_string($_GET['theme']) && is_supported_theme($_GET['theme'])) {
    $_SESSION['theme'] = $_GET['theme'];
}

require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/schema_update.php';

if (!$isApiBootstrap) {
    ensure_schema_updated_on_bootstrap();
    require_once __DIR__ . '/includes/layout.php';
}
