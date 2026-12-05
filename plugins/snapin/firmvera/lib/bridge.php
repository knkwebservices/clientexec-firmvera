<?php
/**
 * FirmVera for Clientexec: connects the sync engine to Clientexec (database, addresses,
 * staff check, encryption) and builds the admin page.
 *
 * Admin forms post to api.php, not through Clientexec's plugin route. Each form carries a
 * token signed with FirmVera's own secret that names the staff member and expires after
 * two hours; api.php checks it and that they are still staff before doing anything.
 *
 * @copyright Copyright (c) 2026, K & K Web Services LLC
 * @license MIT
 * @link https://knkws.com
 */
if (!defined('FIRMVERA_CE')) {
    define('FIRMVERA_CE', '1.0.0');
}
require_once __DIR__ . DIRECTORY_SEPARATOR . 'Sync.php';

final class FirmveraCe
{
    const VERSION = '1.0.0';
    const ADMIN_TTL = 7200;

    private static $config = null;
    private static $pdo = null;
    private static $settings = [];
    private static $sync = null;

    /** Clientexec install folder (plugins/snapin/firmvera/lib is four levels down) */
    public static function root()
    {
        return dirname(__DIR__, 4) . DIRECTORY_SEPARATOR;
    }

    /** Database settings and SALT from Clientexec's config.php, read rather than included */
    private static function config()
    {
        if (self::$config !== null) {
            return self::$config;
        }
        $file = self::root() . 'config.php';
        if (!is_file($file)) {
            throw new \RuntimeException('Clientexec config.php not found.');
        }
        $code = (string)file_get_contents($file);
        $var = function ($name) use ($code) {
            if (preg_match('/\$' . $name . '\s*=\s*([\'"])((?:\\\\.|(?!\1).)*)\1\s*;/s', $code, $m)) {
                return stripcslashes($m[2]);
            }
            return '';
        };
        $salt = defined('SALT') ? (string)constant('SALT') : '';
        if ($salt === '' && preg_match('/define\(\s*[\'"]SALT[\'"]\s*,\s*([\'"])((?:\\\\.|(?!\1).)*)\1/s', $code, $m)) {
            $salt = stripcslashes($m[2]);
        }
        return self::$config = ['hostname' => $var('hostname'), 'dbuser' => $var('dbuser'), 'dbpass' => $var('dbpass'),
            'database' => $var('database'), 'salt' => $salt];
    }

    public static function pdo()
    {
        if (self::$pdo) {
            return self::$pdo;
        }
        $c = self::config();
        $host = $c['hostname'] !== '' ? $c['hostname'] : 'localhost';
        $port = null;
        $socket = null;
        if (strpos($host, ':') !== false) {
            list($host, $extra) = explode(':', $host, 2);
            if (ctype_digit($extra)) {
                $port = (int)$extra;
            } else {
                $socket = $extra;
            }
        }
        $dsn = 'mysql:' . ($socket ? 'unix_socket=' . $socket : 'host=' . $host . ($port ? ';port=' . $port : ''))
            . ';dbname=' . $c['database'] . ';charset=utf8mb4';
        return self::$pdo = new \PDO($dsn, $c['dbuser'], $c['dbpass'], [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
    }

    /** A Clientexec setting (ClientExec URL, Default Currency...) */
    public static function setting($name, $default = '')
    {
        if (!array_key_exists($name, self::$settings)) {
            try {
                $st = self::pdo()->prepare('SELECT value FROM setting WHERE name = ? ORDER BY company_id ASC LIMIT 1');
                $st->execute([$name]);
                $v = $st->fetchColumn();
                self::$settings[$name] = $v === false ? null : (string)$v;
            } catch (\Throwable $e) {
                self::$settings[$name] = null;
            }
        }
        $v = self::$settings[$name];
        return ($v === null || $v === '') ? $default : $v;
    }

    public static function sync()
    {
        if (self::$sync === null) {
            self::$sync = new FirmveraCeSync();
            self::$sync->install();
        }
        return self::$sync;
    }

    // ------------------------------------------------------------ encryption

    private static function key()
    {
        $c = self::config();
        return hash('sha256', 'firmvera-for-clientexec|' . $c['salt'] . '|' . $c['database'], true);
    }

    public static function encrypt($value)
    {
        $iv = random_bytes(16);
        $cipher = openssl_encrypt($value, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv);
        $mac = hash_hmac('sha256', $iv . $cipher, self::key(), true);
        return 'fv1:' . base64_encode($iv . $mac . $cipher);
    }

    public static function decrypt($value)
    {
        if (strpos($value, 'fv1:') !== 0) {
            return '';
        }
        $raw = base64_decode(substr($value, 4), true);
        if ($raw === false || strlen($raw) < 49) {
            return '';
        }
        $iv = substr($raw, 0, 16);
        $mac = substr($raw, 16, 32);
        $cipher = substr($raw, 48);
        if (!hash_equals(hash_hmac('sha256', $iv . $cipher, self::key(), true), $mac)) {
            return '';
        }
        $plain = openssl_decrypt($cipher, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv);
        return $plain === false ? '' : $plain;
    }

    // ------------------------------------------------------------- addresses

    /** Clientexec's address: from the current request, else the "ClientExec URL" setting */
    public static function baseUrl()
    {
        static $url = null;
        if ($url !== null) {
            return $url;
        }
        $host = (string)($_SERVER['HTTP_HOST'] ?? '');
        if ($host !== '' && preg_match('/^[A-Za-z0-9.:\[\]-]+$/', $host)) {
            $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
                || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https'
                || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
            $path = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/index.php')));
            $path = preg_replace('#/(admin|plugins/snapin/firmvera)$#', '', rtrim($path, '/'));
            return $url = ($https ? 'https' : 'http') . '://' . $host . rtrim($path, '/') . '/';
        }
        return $url = rtrim(self::setting('ClientExec URL', 'https://localhost'), '/') . '/';
    }

    /** The admin page (Billing > FirmVera, the snapin's first top menu entry) */
    public static function pageUrl(array $params = [])
    {
        return self::baseUrl() . 'admin/index.php?' . http_build_query(array_merge([
            'fuse' => 'admin', 'view' => 'viewsnapin', 'controller' => 'snapins', 'plugin' => 'firmvera',
            'h' => base64_encode('topmenu:0')], $params));
    }

    public static function apiUrl()
    {
        return self::baseUrl() . 'plugins/snapin/firmvera/api.php';
    }

    // ----------------------------------------------------------------- staff

    private static function secret()
    {
        $sync = self::sync();
        $s = (string)$sync->state('secret', '');
        if (strlen($s) < 32) {
            $s = bin2hex(random_bytes(32));
            $sync->setState('secret', $s);
        }
        return $s;
    }

    private static function sign($payload)
    {
        return hash_hmac('sha256', 'firmvera-admin|' . $payload, self::secret());
    }

    public static function adminToken($uid)
    {
        $exp = time() + self::ADMIN_TTL;
        return (int)$uid . '.' . $exp . '.' . self::sign((int)$uid . '.' . $exp);
    }

    /** The staff user a token was issued to, or 0 when it is missing, expired, forged or they are no longer staff */
    private static function staffFromToken($token)
    {
        $p = explode('.', (string)$token);
        if (count($p) !== 3 || !ctype_digit($p[0]) || !ctype_digit($p[1]) || (int)$p[1] < time()
            || !hash_equals(self::sign($p[0] . '.' . $p[1]), $p[2])) {
            return 0;
        }
        return self::isStaffId((int)$p[0]) ? (int)$p[0] : 0;
    }

    private static function isStaffId($uid)
    {
        if ($uid <= 0) {
            return false;
        }
        $st = self::pdo()->prepare('SELECT u.id FROM users u JOIN `groups` g ON g.id = u.groupid WHERE u.id = ? AND g.isadmin = 1');
        $st->execute([$uid]);
        return (bool)$st->fetchColumn();
    }

    private static function userId($user)
    {
        if (!is_object($user) || (method_exists($user, 'isAnonymous') && $user->isAnonymous()) || !method_exists($user, 'getId')) {
            return 0;
        }
        return (int)$user->getId();
    }

    // ------------------------------------------------------------------ pages

    /** Admin page */
    public static function adminPage($user)
    {
        try {
            $uid = self::userId($user);
            if (!(is_object($user) && method_exists($user, 'isAdmin') && $user->isAdmin()) || !self::isStaffId($uid)) {
                return '<div class="alert alert-danger">Staff only.</div>';
            }
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'Admin.php';
            return FirmveraCeAdmin::render(self::sync(), self::adminToken($uid), self::apiUrl(), $uid);
        } catch (\Throwable $e) {
            error_log('FirmVera: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            return '<div class="alert alert-danger">FirmVera could not load this page. The error was written to the PHP error log.</div>';
        }
    }

    /** api.php: an admin form post. Anything else goes back to the admin page. */
    public static function api()
    {
        try {
            if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
                self::redirect(self::pageUrl());
            }
            $uid = self::staffFromToken((string)($_POST['_fv_token'] ?? ''));
            if (!$uid) {
                self::redirect(self::pageUrl(['fvmsg' => 'expired']));
            }
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'Admin.php';
            $params = FirmveraCeAdmin::handle(self::sync(), $uid);
            self::redirect(self::pageUrl($params));
        } catch (\Throwable $e) {
            error_log('FirmVera api: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
            http_response_code(500);
            header('Content-Type: text/plain; charset=UTF-8');
            echo "FirmVera could not handle this request. The error was written to the PHP error log.\n";
            exit;
        }
    }

    public static function redirect($url)
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Location: ' . $url, true, 303);
        exit;
    }

    /** One run of the FirmVera Sync service */
    public static function serviceRun()
    {
        try {
            $r = self::sync()->cronRun();
            if (isset($r['skipped'])) {
                return ['FirmVera Sync: skipped (' . $r['skipped'] . ')'];
            }
            return ['FirmVera Sync: sent ' . (int)$r['done'] . ' item(s), ' . (int)$r['writes'] . ' API write(s)'
                . ((int)$r['failed'] ? ', ' . (int)$r['failed'] . ' need attention' : '') . ($r['paused'] ? ', paused by FirmVera' : '')];
        } catch (\Throwable $e) {
            error_log('FirmVera: ' . $e->getMessage());
            return ['FirmVera Sync failed: ' . $e->getMessage()];
        }
    }
}
