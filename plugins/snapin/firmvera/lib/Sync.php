<?php
defined('FIRMVERA_CE') or exit('Direct access not allowed');
/**
 * FirmVera for Clientexec: settings, queue, change scan and the records sent to FirmVera.
 *
 * Clientexec raises no events a plugin can hook, so the "FirmVera Sync" service scans
 * for changes on every run: new clients, invoices, payments, refunds, voids, services,
 * tickets and orders. Every external ID is built from the Clientexec record ID, so it
 * never changes when names or emails change: {prefix}-client-12, {prefix}-invoice-1042 ...
 *
 * @copyright Copyright (c) 2026, K & K Web Services LLC
 * @license MIT
 * @link https://knkws.com
 */
class FirmveraCeSync
{
    const PRIORITY = [
        'company' => 10,
        'contact' => 20,
        'service' => 30,
        'renewal' => 35,
        'invoice' => 40,
        'payment' => 50,
        'refund' => 60,
        'event_ticket' => 70,
        'event_order' => 71,
    ];

    const MAX_ATTEMPTS = 8;
    const WRITE_GAP_US = 2200000; // about 27 writes a minute

    const ZERO_DECIMAL = ['BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'UYI', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];
    const THREE_DECIMAL = ['BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND'];

    /** Clientexec invoice statuses: -1 draft, 0 unpaid, 1 paid, 2 void, 3 refunded, others (partly paid, pending, credited) */
    const INV_DRAFT = -1;
    const INV_PAID = 1;
    const INV_VOID = 2;
    const INV_REFUNDED = 3;

    /** Clientexec package statuses */
    const PKG_PENDING = 0;
    const PKG_ACTIVE = 1;
    const PKG_SUSPENDED = 2;
    const PKG_CANCELLED = 3;
    const PKG_PENDING_CANCEL = 4;
    const PKG_EXPIRED = 5;

    const DEFAULTS = [
        'workspace_host' => '',
        'api_key' => '',
        'sync_clients' => '1',
        'sync_invoices' => '1',
        'sync_payments' => '1',
        'sync_services' => '1',
        'sync_renewals' => '1',
        'sync_timeline' => '0',
        'id_prefix' => 'clientexec',
        'invoice_prefix' => '',
        'debug_log' => '0',
    ];

    /** @var PDO */
    private $pdo;
    private $prefix = 'clientexec';
    /** @var FirmveraCeApiClient|null */
    private $api = null;
    private $writes = 0;
    private $settingsCache = null;
    private $errors = [];
    private $phoneField = null;

    public function __construct()
    {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'ApiClient.php';
        $this->pdo = FirmveraCe::pdo();
    }

    // ================================================================ database

    /**
     * Runs a prepared statement. Rows come back as objects.
     */
    private function q($sql, array $params = [])
    {
        $st = $this->pdo->prepare($sql);
        $st->setFetchMode(PDO::FETCH_OBJ);
        $i = 1;
        foreach ($params as $v) {
            if ($v === null) {
                $st->bindValue($i, null, PDO::PARAM_NULL);
            } elseif (is_int($v) || is_bool($v)) {
                $st->bindValue($i, (int)$v, PDO::PARAM_INT);
            } else {
                $st->bindValue($i, (string)$v);
            }
            $i++;
        }
        $st->execute();
        return $st;
    }

    private function one($sql, array $params = [])
    {
        $row = $this->q($sql, $params)->fetch();
        return $row ?: null;
    }

    private function all($sql, array $params = [])
    {
        return $this->q($sql, $params)->fetchAll();
    }

    public static function tables()
    {
        $e = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        return [
            'CREATE TABLE IF NOT EXISTS `firmvera_settings` (
                `setting_key` varchar(64) NOT NULL,
                `setting_value` text NULL,
                `encrypted` tinyint(1) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`setting_key`)
            )' . $e,
            'CREATE TABLE IF NOT EXISTS `firmvera_queue` (
                `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                `entity` varchar(32) NOT NULL,
                `local_key` varchar(64) NOT NULL,
                `priority` smallint(5) unsigned NOT NULL DEFAULT 50,
                `status` varchar(16) NOT NULL DEFAULT \'pending\',
                `attempts` smallint(5) unsigned NOT NULL DEFAULT 0,
                `last_error` text NULL,
                `link_id` varchar(80) NULL DEFAULT NULL,
                `available_at` int(10) unsigned NOT NULL DEFAULT 0,
                `created_at` int(10) unsigned NOT NULL DEFAULT 0,
                `updated_at` int(10) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `fv_queue_item` (`entity`, `local_key`),
                KEY `fv_queue_next` (`status`, `available_at`, `priority`)
            )' . $e,
            'CREATE TABLE IF NOT EXISTS `firmvera_map` (
                `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                `entity` varchar(32) NOT NULL,
                `local_key` varchar(64) NOT NULL,
                `external_id` varchar(128) NOT NULL,
                `remote_id` varchar(80) NULL DEFAULT NULL,
                `remote_state` varchar(32) NULL DEFAULT NULL,
                `payload_hash` char(40) NULL DEFAULT NULL,
                `parent_key` varchar(64) NULL DEFAULT NULL,
                `amount_cents` bigint(20) NOT NULL DEFAULT 0,
                `synced_at` int(10) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `fv_map_item` (`entity`, `local_key`),
                KEY `fv_map_parent` (`entity`, `parent_key`)
            )' . $e,
            'CREATE TABLE IF NOT EXISTS `firmvera_log` (
                `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
                `level` varchar(10) NOT NULL,
                `entity` varchar(32) NULL DEFAULT NULL,
                `local_key` varchar(64) NULL DEFAULT NULL,
                `message` text NOT NULL,
                `created_at` int(10) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                KEY `fv_log_time` (`created_at`)
            )' . $e,
        ];
    }

    /** Creates the tables the first time and remembers where "new" starts. Safe to call often. */
    public function install()
    {
        try {
            if ($this->state('installed') !== null) {
                return;
            }
        } catch (\Throwable $e) {
            // tables not created yet
        }
        foreach (self::tables() as $sql) {
            $this->pdo->exec($sql);
        }
        // New invoices and payments are sent from today. Older ones use the backfill buttons.
        $this->setState('start_date', date('Y-m-d H:i:s'));
        $row = $this->one('SELECT MAX(id) AS m FROM invoice');
        $this->setState('start_invoice_id', $row ? (int)$row->m : 0);
        $this->setState('installed', time());
    }

    /** Invoices with a higher ID than this were created after FirmVera was set up. */
    private function startInvoiceId()
    {
        return (int)$this->state('start_invoice_id', 0);
    }

    public static function uninstall(PDO $pdo)
    {
        foreach (['firmvera_queue', 'firmvera_map', 'firmvera_log', 'firmvera_settings'] as $t) {
            $pdo->exec('DROP TABLE IF EXISTS `' . $t . '`');
        }
    }

    // ================================================================ settings

    public function getSettings()
    {
        if ($this->settingsCache !== null) {
            return $this->settingsCache;
        }
        $out = self::DEFAULTS;
        foreach ($this->all('SELECT setting_key, setting_value, encrypted FROM firmvera_settings') as $row) {
            if (substr($row->setting_key, 0, 1) === '_') {
                continue;
            }
            $value = (string)$row->setting_value;
            if ($row->encrypted && $value !== '') {
                $value = FirmveraCe::decrypt($value);
            }
            $out[$row->setting_key] = $value;
        }
        if ($out['id_prefix'] === '') {
            $out['id_prefix'] = 'clientexec';
        }
        return $this->settingsCache = $out;
    }

    private function setSetting($key, $value, $encrypt = false)
    {
        $value = (string)$value;
        $stored = ($encrypt && $value !== '') ? FirmveraCe::encrypt($value) : $value;
        $this->q(
            'INSERT INTO firmvera_settings (setting_key, setting_value, encrypted) VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), encrypted = VALUES(encrypted)',
            [$key, $stored, $encrypt ? 1 : 0]
        );
        $this->settingsCache = null;
    }

    public function errors()
    {
        return $this->errors;
    }

    /**
     * Save the settings form. A blank API key keeps the saved one.
     */
    public function saveSettings(array $vars)
    {
        $this->errors = [];
        $host = strtolower(trim((string)($vars['workspace_host'] ?? '')));
        $host = rtrim(preg_replace('#^https?://#i', '', $host), '/');
        if ($host !== '' && !FirmveraCeApiClient::validHost($host)) {
            $this->errors[] = 'Enter just the workspace address, for example yourcompany.firmvera.com';
        }
        $prefix = strtolower(trim((string)($vars['id_prefix'] ?? '')));
        if ($prefix !== '' && !preg_match('/^[a-z0-9_.:@-]{1,30}$/', $prefix)) {
            $this->errors[] = 'The external ID prefix can use lowercase letters, numbers and . _ : @ - (up to 30 characters).';
        }
        $inv_prefix = trim((string)($vars['invoice_prefix'] ?? ''));
        if ($inv_prefix !== '' && !preg_match('/^[A-Za-z0-9_.\/#-]{1,20}$/', $inv_prefix)) {
            $this->errors[] = 'The invoice number prefix can use letters, numbers and . _ - / # (up to 20 characters).';
        }
        if ($this->errors) {
            return false;
        }

        $this->setSetting('workspace_host', $host);
        $key = trim((string)($vars['api_key'] ?? ''));
        if ($key !== '') {
            if (strlen($key) > 500 || preg_match('/\s/', $key)) {
                $this->errors[] = 'That API key does not look right. Copy it again from FirmVera.';
                return false;
            }
            $this->setSetting('api_key', $key, true);
        }
        if ($prefix !== '') {
            $this->setSetting('id_prefix', $prefix);
        }
        $this->setSetting('invoice_prefix', $inv_prefix);
        foreach (['sync_clients', 'sync_invoices', 'sync_payments', 'sync_services', 'sync_renewals', 'sync_timeline', 'debug_log'] as $k) {
            $this->setSetting($k, !empty($vars[$k]) ? '1' : '0');
        }
        return true;
    }

    public function hasApiKey()
    {
        return $this->getSettings()['api_key'] !== '';
    }

    private function enabled($key)
    {
        return ($this->getSettings()[$key] ?? '0') === '1';
    }

    private function settingOn($key)
    {
        return $this->enabled($key) && $this->getSettings()['workspace_host'] !== '';
    }

    public function state($key, $default = null)
    {
        $row = $this->one('SELECT setting_value FROM firmvera_settings WHERE setting_key = ?', ['_' . $key]);
        return $row ? $row->setting_value : $default;
    }

    public function setState($key, $value)
    {
        $this->q(
            'INSERT INTO firmvera_settings (setting_key, setting_value, encrypted) VALUES (?, ?, 0)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)',
            ['_' . $key, (string)$value]
        );
    }

    public function api()
    {
        $s = $this->getSettings();
        return new FirmveraCeApiClient($s['workspace_host'], $s['api_key']);
    }

    private function boot()
    {
        $this->prefix = $this->getSettings()['id_prefix'];
        $this->api = $this->api();
    }

    // =================================================================== queue

    public function add($entity, $key, $delay = 0)
    {
        $key = (string)$key;
        if (!isset(self::PRIORITY[$entity]) || $key === '' || $key === '0') {
            return;
        }
        $now = time();
        try {
            $row = $this->one('SELECT id, status FROM firmvera_queue WHERE entity = ? AND local_key = ?', [$entity, $key]);
            if ($row) {
                if ($row->status === 'failed') {
                    $this->q(
                        'UPDATE firmvera_queue SET status = \'pending\', attempts = 0, available_at = ?, updated_at = ? WHERE id = ?',
                        [$now + $delay, $now, (int)$row->id]
                    );
                }
                return;
            }
            $this->q(
                'INSERT INTO firmvera_queue (entity, local_key, priority, status, attempts, available_at, created_at, updated_at)
                 VALUES (?, ?, ?, \'pending\', 0, ?, ?, ?)',
                [$entity, $key, self::PRIORITY[$entity], $now + $delay, $now, $now]
            );
        } catch (\Throwable $e) {
            $this->log('error', 'Could not queue ' . $entity . ' #' . $key . ': ' . $e->getMessage());
        }
    }

    public function counts()
    {
        $out = ['pending' => 0, 'failed' => 0, 'needs_link' => 0];
        foreach ($this->all('SELECT status, COUNT(*) AS n FROM firmvera_queue GROUP BY status') as $r) {
            $out[$r->status] = (int)$r->n;
        }
        return $out;
    }

    public function syncedCount()
    {
        $row = $this->one('SELECT COUNT(*) AS n FROM firmvera_map');
        return $row ? (int)$row->n : 0;
    }

    /**
     * Send queued work.
     *
     * @return array writes, done, failed, paused
     */
    public function run($max_writes = 25, $throttle = false, $max_seconds = 50)
    {
        $summary = ['writes' => 0, 'done' => 0, 'failed' => 0, 'paused' => false];
        $this->boot();
        if (!$this->api->isConfigured()) {
            return $summary;
        }

        $this->scan();

        if ((int)$this->state('pause_until', 0) > time()) {
            $summary['paused'] = true;
            return $summary;
        }
        if ((int)$this->state('lock', 0) > time() - 600) {
            return $summary;
        }
        $this->setState('lock', time());

        $started = time();
        try {
            while ($summary['writes'] < $max_writes && (time() - $started) < $max_seconds) {
                $row = $this->one(
                    'SELECT * FROM firmvera_queue WHERE status = \'pending\' AND available_at <= ?
                     ORDER BY priority ASC, id ASC LIMIT 1',
                    [time()]
                );
                if (!$row) {
                    break;
                }

                $res = $this->runOne($row->entity, $row->local_key, $row->link_id);
                $summary['writes'] += $res['writes'];
                $now = time();

                switch ($res['result']) {
                    case 'done':
                    case 'skip':
                        $this->q('DELETE FROM firmvera_queue WHERE id = ?', [(int)$row->id]);
                        $summary['done']++;
                        break;

                    case 'paused':
                        $wait = max(60, (int)$res['retryAfter']);
                        $this->setState('pause_until', $now + $wait);
                        $this->q('UPDATE firmvera_queue SET available_at = ?, updated_at = ? WHERE id = ?', [$now + $wait, $now, (int)$row->id]);
                        $this->log('info', 'FirmVera rate limit reached. Pausing for ' . $wait . ' seconds.');
                        $summary['paused'] = true;
                        break 2;

                    case 'needs_link':
                        $this->q(
                            'UPDATE firmvera_queue SET status = \'needs_link\', last_error = ?, updated_at = ? WHERE id = ?',
                            [$res['error'], $now, (int)$row->id]
                        );
                        $summary['failed']++;
                        break;

                    case 'retry':
                        $attempts = (int)$row->attempts + 1;
                        $failed = $attempts >= self::MAX_ATTEMPTS;
                        $this->q(
                            'UPDATE firmvera_queue SET status = ?, attempts = ?, last_error = ?, available_at = ?, updated_at = ? WHERE id = ?',
                            [$failed ? 'failed' : 'pending', $attempts, $res['error'], $now + min(21600, 60 * (1 << min($attempts, 9))), $now, (int)$row->id]
                        );
                        if ($failed) {
                            $summary['failed']++;
                        }
                        break;

                    default:
                        $this->q(
                            'UPDATE firmvera_queue SET status = \'failed\', attempts = attempts + 1, last_error = ?, updated_at = ? WHERE id = ?',
                            [$res['error'], $now, (int)$row->id]
                        );
                        $summary['failed']++;
                }

                if ($throttle && $res['writes'] > 0) {
                    usleep(self::WRITE_GAP_US * $res['writes']);
                }
                $this->setState('lock', time());
            }
        } finally {
            $this->setState('lock', 0);
            $this->setState('last_run', time());
        }
        return $summary;
    }

    /**
     * Called by the "FirmVera Sync" service (every 2 minutes by default). Sends 25 records
     * at a time, which stays under FirmVera's 30 writes a minute.
     *
     * @return array A short summary for Clientexec's service log
     */
    public function cronRun()
    {
        $this->boot();
        if (!$this->api->isConfigured()) {
            return ['skipped' => 'not-configured'];
        }
        if ((int)$this->state('last_run', 0) > time() - 100) {
            return ['skipped' => 'too-soon'];
        }

        // Once a day: refresh clients and services (unchanged ones are skipped
        // without an API call) and prune the log.
        $today = date('Y-m-d');
        if ($this->state('last_daily') !== $today) {
            $this->setState('last_daily', $today);
            $this->backfill('clients');
            $this->backfill('services');
            $this->q('DELETE FROM firmvera_log WHERE created_at < ?', [time() - 30 * 86400]);
        }

        return $this->run(25, false, 50);
    }

    // ================================================================= queueing

    public function queueClient($user_id)
    {
        if ($this->settingOn('sync_clients') && $this->clientRow($user_id)) {
            $this->add('company', $user_id);
            $this->add('contact', $user_id);
        }
    }

    public function queueService($service_id)
    {
        if ($this->settingOn('sync_services')) {
            $this->add('service', $service_id);
        }
        if ($this->settingOn('sync_renewals')) {
            $this->add('renewal', $service_id);
        }
    }

    /**
     * Find what changed since the last run. Only looks at records from the start date or
     * already sent, so it never starts an unwanted backfill. Records already in the
     * queue are left alone: one that FirmVera rejected stays failed until staff click Retry.
     */
    public function scan()
    {
        $s = $this->getSettings();
        try {
            if ($s['sync_clients'] === '1') {
                $this->scanNew('users', 'last_user_id', 'company');
                // Profile changes: unchanged ones are skipped without an API call
                $since = $this->state('last_user_change');
                $now = date('Y-m-d H:i:s');
                if ($since !== null) {
                    $rows = $this->all(
                        "SELECT u.id FROM users u INNER JOIN firmvera_map m ON m.entity = 'company' AND m.local_key = u.id
                         WHERE u.updated_at >= ? LIMIT 500",
                        [$since]
                    );
                    foreach ($rows as $r) {
                        $this->queueClient($r->id);
                    }
                    $rows = $this->all(
                        "SELECT DISTINCT f.userid AS id FROM user_customuserfields f
                         INNER JOIN firmvera_map m ON m.entity = 'company' AND m.local_key = f.userid
                         WHERE f.updated_at >= ? LIMIT 500",
                        [$since]
                    );
                    foreach ($rows as $r) {
                        $this->queueClient($r->id);
                    }
                }
                $this->setState('last_user_change', $now);
            }

            // Package and client changes Clientexec writes to its event log
            $last = $this->state('last_event_id');
            $max = $this->one('SELECT MAX(id) AS m FROM events_log');
            $max = $max ? (int)$max->m : 0;
            if ($last === null) {
                $this->setState('last_event_id', $max);
            } elseif ($max > (int)$last) {
                $rows = $this->all(
                    "SELECT entity_type, entity_id, subject FROM events_log WHERE id > ? AND entity_type IN ('Package','Client') ORDER BY id ASC LIMIT 500",
                    [(int)$last]
                );
                foreach ($rows as $r) {
                    if ($r->entity_type === 'Package' && (int)$r->entity_id > 0) {
                        $this->queueService((int)$r->entity_id);
                    } elseif ($r->entity_type === 'Client') {
                        $id = (int)$r->entity_id > 0 ? (int)$r->entity_id : (int)$r->subject;
                        if ($id > 0 && $this->map('company', $id)) {
                            $this->queueClient($id);
                        }
                    }
                }
                $this->setState('last_event_id', $max);
            }

            if ($s['sync_services'] === '1' || $s['sync_renewals'] === '1') {
                $last = $this->state('last_package_id');
                $max = $this->one('SELECT MAX(id) AS m FROM domains');
                $max = $max ? (int)$max->m : 0;
                if ($last === null) {
                    $this->setState('last_package_id', $max);
                } elseif ($max > (int)$last) {
                    foreach ($this->all('SELECT id FROM domains WHERE id > ? ORDER BY id ASC LIMIT 200', [(int)$last]) as $r) {
                        $this->queueService($r->id);
                    }
                    $this->setState('last_package_id', $max);
                }
            }

            if ($s['sync_invoices'] === '1') {
                // New real invoices, including drafts that have since been issued
                $rows = $this->all(
                    "SELECT i.id FROM invoice i
                     LEFT JOIN firmvera_map m ON m.entity = 'invoice' AND m.local_key = i.id
                     LEFT JOIN firmvera_queue q ON q.entity = 'invoice' AND q.local_key = i.id
                     WHERE i.status NOT IN (?, ?) AND i.id > ? AND m.id IS NULL AND q.id IS NULL
                     LIMIT 500",
                    [self::INV_DRAFT, self::INV_VOID, $this->startInvoiceId()]
                );
                foreach ($rows as $r) {
                    $this->add('invoice', $r->id);
                }

                // Voided after being sent
                $rows = $this->all(
                    "SELECT i.id FROM invoice i
                     INNER JOIN firmvera_map m ON m.entity = 'invoice' AND m.local_key = i.id
                     LEFT JOIN firmvera_queue q ON q.entity = 'invoice' AND q.local_key = i.id
                     WHERE i.status = ? AND m.remote_state = 'issued' AND q.id IS NULL",
                    [self::INV_VOID]
                );
                foreach ($rows as $r) {
                    $this->add('invoice', $r->id);
                }
            }

            if ($s['sync_invoices'] === '1' && $s['sync_payments'] === '1') {
                // Payments and refunds on invoices already in FirmVera
                $rows = $this->all(
                    "SELECT t.id, t.action FROM invoicetransaction t
                     INNER JOIN firmvera_map inv ON inv.entity = 'invoice' AND inv.local_key = t.invoiceid AND inv.remote_state = 'issued'
                     LEFT JOIN firmvera_map pm ON pm.entity IN ('payment','refund') AND pm.local_key = t.id
                     LEFT JOIN firmvera_queue q ON q.entity IN ('payment','refund') AND q.local_key = t.id
                     WHERE t.accepted = 1 AND t.amount > 0 AND pm.id IS NULL AND q.id IS NULL
                     LIMIT 500"
                );
                foreach ($rows as $r) {
                    $this->add(self::isRefund($r->action) ? 'refund' : 'payment', $r->id);
                }

                // Paid or refunded invoices with no transaction behind them
                $rows = $this->all(
                    "SELECT i.id, i.status FROM invoice i
                     INNER JOIN firmvera_map m ON m.entity = 'invoice' AND m.local_key = i.id AND m.remote_state = 'issued'
                     LEFT JOIN firmvera_map pm ON pm.entity = 'payment' AND pm.local_key = CONCAT('inv', i.id)
                     LEFT JOIN firmvera_map rm ON rm.entity = 'refund' AND rm.local_key = CONCAT('inv', i.id)
                     LEFT JOIN firmvera_queue pq ON pq.entity = 'payment' AND pq.local_key = CONCAT('inv', i.id)
                     LEFT JOIN firmvera_queue rq ON rq.entity = 'refund' AND rq.local_key = CONCAT('inv', i.id)
                     WHERE (i.status = ? AND pm.id IS NULL AND pq.id IS NULL) OR (i.status = ? AND rm.id IS NULL AND rq.id IS NULL)
                     LIMIT 500",
                    [self::INV_PAID, self::INV_REFUNDED]
                );
                foreach ($rows as $r) {
                    $refund = (int)$r->status === self::INV_REFUNDED;
                    $tx = $this->one(
                        "SELECT COUNT(*) AS n FROM invoicetransaction WHERE invoiceid = ? AND accepted = 1 AND amount > 0 AND "
                        . ($refund ? "action = 'refund'" : "action <> 'refund'"),
                        [(int)$r->id]
                    );
                    if ($tx && (int)$tx->n === 0) {
                        $this->add($refund ? 'refund' : 'payment', 'inv' . $r->id);
                    }
                }
            }

            if ($s['sync_timeline'] === '1') {
                $this->scanNew('troubleticket', 'last_ticket_id', 'event_ticket');
                $this->scanNew('orders', 'last_order_id', 'event_order');
            }
        } catch (\Throwable $e) {
            $this->log('error', 'Scan for changes failed: ' . $e->getMessage());
        }
    }

    private static function isRefund($action)
    {
        return strtolower(trim((string)$action)) === 'refund';
    }

    /** New rows since the last scan. The first scan only records where to start. */
    private function scanNew($table, $stateKey, $entity)
    {
        $max = $this->one('SELECT MAX(id) AS m FROM `' . $table . '`');
        $max = $max ? (int)$max->m : 0;
        $last = $this->state($stateKey);
        if ($last === null) {
            $this->setState($stateKey, $max);
            return;
        }
        if ($max > (int)$last) {
            $rows = $this->all('SELECT id FROM `' . $table . '` WHERE id > ? ORDER BY id ASC LIMIT 200', [(int)$last]);
            foreach ($rows as $r) {
                if ($entity === 'company') {
                    $this->queueClient($r->id);
                } else {
                    $this->add($entity, $r->id);
                }
            }
            $this->setState($stateKey, $max);
        }
    }

    /**
     * Queue existing records once.
     *
     * @param string $type clients, services or invoices
     * @param string|null $since Y-m-d, invoices only
     * @return int number of records queued
     */
    public function backfill($type, $since = null)
    {
        $s = $this->getSettings();
        $n = 0;

        if ($type === 'clients' && $s['sync_clients'] === '1') {
            foreach ($this->all('SELECT u.id FROM users u LEFT JOIN `groups` g ON g.id = u.groupid WHERE COALESCE(g.isadmin, 0) = 0') as $r) {
                $this->add('company', $r->id);
                $this->add('contact', $r->id);
                $n++;
            }
        }

        if ($type === 'services') {
            $rows = $this->all('SELECT id FROM domains WHERE status IN (?, ?, ?)', [self::PKG_ACTIVE, self::PKG_SUSPENDED, self::PKG_PENDING_CANCEL]);
            // Plus anything sent before that has closed since
            $closed = $this->all("SELECT local_key AS id FROM firmvera_map WHERE entity IN ('service','renewal')");
            foreach (array_merge($rows, $closed) as $r) {
                if ($s['sync_services'] === '1') {
                    $this->add('service', $r->id);
                }
                if ($s['sync_renewals'] === '1') {
                    $this->add('renewal', $r->id);
                }
                $n++;
            }
        }

        if ($type === 'invoices' && $s['sync_invoices'] === '1') {
            $since = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$since) ? $since : '1970-01-01';
            $rows = $this->all(
                'SELECT id FROM invoice WHERE status NOT IN (?, ?) AND billdate >= ? ORDER BY id ASC',
                [self::INV_DRAFT, self::INV_VOID, $since]
            );
            foreach ($rows as $r) {
                $this->add('invoice', $r->id);
                $n++;
            }
        }
        return $n;
    }

    // ======================================================= admin page helpers

    public function attention()
    {
        return $this->all("SELECT * FROM firmvera_queue WHERE status IN ('failed','needs_link') ORDER BY updated_at DESC LIMIT 100");
    }

    public function logs($limit = 100)
    {
        return $this->all('SELECT * FROM firmvera_log ORDER BY id DESC LIMIT ' . max(1, min(500, (int)$limit)));
    }

    public function retryAll()
    {
        $this->q("UPDATE firmvera_queue SET status = 'pending', attempts = 0, available_at = ?, updated_at = ? WHERE status = 'failed'", [time(), time()]);
    }

    public function retryItem($id)
    {
        $this->q("UPDATE firmvera_queue SET status = 'pending', attempts = 0, available_at = ?, updated_at = ? WHERE id = ?", [time(), time(), (int)$id]);
    }

    public function removeItem($id)
    {
        $this->q('DELETE FROM firmvera_queue WHERE id = ?', [(int)$id]);
    }

    public function linkItem($id, $link_id)
    {
        $link_id = trim((string)$link_id);
        if (!preg_match('/^(?!\.{1,2}$)[A-Za-z0-9_.:@-]{1,80}$/', $link_id)) {
            $this->errors = ['Enter the FirmVera ID exactly as FirmVera shows it.'];
            return false;
        }
        $this->q(
            "UPDATE firmvera_queue SET status = 'pending', link_id = ?, attempts = 0, available_at = ?, updated_at = ? WHERE id = ?",
            [$link_id, time(), time(), (int)$id]
        );
        // Records that were waiting on this one can go straight away
        $this->q("UPDATE firmvera_queue SET attempts = 0, available_at = ? WHERE status = 'pending'", [time()]);
        return true;
    }

    public function log($level, $message, $entity = null, $key = null)
    {
        if ($level === 'debug' && !$this->enabled('debug_log')) {
            return;
        }
        try {
            $this->q(
                'INSERT INTO firmvera_log (level, entity, local_key, message, created_at) VALUES (?, ?, ?, ?, ?)',
                [$level, $entity, $key === null ? null : (string)$key, mb_substr((string)$message, 0, 4000), time()]
            );
        } catch (\Throwable $e) {
            // Logging must never break a page or the cron
        }
    }

    // ================================================================ records

    private function runOne($entity, $key, $link_id = null)
    {
        $this->writes = 0;
        try {
            switch ($entity) {
                case 'company':
                    $r = $this->company((int)$key, $link_id);
                    break;
                case 'contact':
                    $r = $this->contact((int)$key, $link_id);
                    break;
                case 'invoice':
                    $r = $this->invoice((int)$key);
                    break;
                case 'payment':
                    $r = $this->payment((string)$key);
                    break;
                case 'refund':
                    $r = $this->refund((string)$key);
                    break;
                case 'service':
                    $r = $this->service((int)$key);
                    break;
                case 'renewal':
                    $r = $this->renewal((int)$key);
                    break;
                case 'event_ticket':
                    $r = $this->ticketEvent((int)$key);
                    break;
                case 'event_order':
                    $r = $this->orderEvent((int)$key);
                    break;
                default:
                    $r = $this->res('skip');
            }
        } catch (\Throwable $e) {
            $this->log('error', 'Internal error: ' . $e->getMessage(), $entity, $key);
            $r = $this->res('retry', 'Internal error: ' . $e->getMessage());
        }
        $r['writes'] = $this->writes;
        return $r;
    }

    /** A client: a user that is not in a staff group */
    private function clientRow($user_id)
    {
        return $this->one(
            'SELECT u.* FROM users u LEFT JOIN `groups` g ON g.id = u.groupid WHERE u.id = ? AND COALESCE(g.isadmin, 0) = 0',
            [(int)$user_id]
        );
    }

    /** The client's phone number from Clientexec's custom profile fields */
    private function clientPhone($user_id)
    {
        if ($this->phoneField === null) {
            $row = $this->one('SELECT id FROM customuserfields WHERE type = 7 ORDER BY id ASC LIMIT 1');
            $this->phoneField = $row ? (int)$row->id : 0;
        }
        if (!$this->phoneField) {
            return null;
        }
        $row = $this->one('SELECT value FROM user_customuserfields WHERE userid = ? AND customid = ?', [(int)$user_id, $this->phoneField]);
        return $row ? $this->phone($row->value) : null;
    }

    private function company($user_id, $link_id = null)
    {
        $u = $this->clientRow($user_id);
        if (!$u) {
            return $this->res('skip');
        }
        $person = trim($u->firstname . ' ' . $u->lastname);
        $companyName = trim((string)$u->organization);
        $name = $companyName !== '' ? $companyName : $person;
        if (mb_strlen($name) < 2) {
            $name = 'Client ' . $user_id;
        }
        $body = [
            'name' => $this->cut($name, 160),
            'legalName' => $companyName !== '' ? $this->cut($companyName, 160) : null,
            'email' => $this->email($u->email, 200),
            'phone' => $this->clientPhone($user_id),
            'status' => 'customer',
        ];
        if ($link_id) {
            $body['linkId'] = $link_id;
        }
        return $this->send('companies', 'company', $user_id, $this->ext('client', $user_id), $body);
    }

    /** The client's own login is their main contact */
    private function contact($user_id, $link_id = null)
    {
        $u = $this->clientRow($user_id);
        if (!$u) {
            return $this->res('skip');
        }
        $first = trim((string)$u->firstname);
        $last = trim((string)$u->lastname);
        if ($first === '') {
            return $this->res('skip');
        }
        $dep = $this->ensureCompany($user_id);
        if ($dep !== true) {
            return $dep;
        }
        $body = [
            'companyExternalId' => $this->ext('client', $user_id),
            'firstName' => $this->cut($first, 80),
            'lastName' => $this->nullIfEmpty($this->cut($last, 80)),
            'email' => $this->email($u->email, 200),
            'workPhone' => $this->clientPhone($user_id),
        ];
        if ($link_id) {
            $body['linkId'] = $link_id;
        }
        return $this->send('contacts', 'contact', $user_id, $this->ext('client', $user_id) . '-primary', $body);
    }

    private function invoice($invoice_id)
    {
        $inv = $this->one('SELECT * FROM invoice WHERE id = ?', [(int)$invoice_id]);
        if (!$inv || !$this->clientRow($inv->customerid)) {
            return $this->res('skip');
        }
        $status = (int)$inv->status;
        $map = $this->map('invoice', $invoice_id);

        if ($status === self::INV_VOID) {
            if (!$map || $map->remote_state !== 'issued') {
                return $this->res('skip');
            }
            $r = $this->call('invoices', $map->external_id, ['status' => 'cancelled']);
            if ($r['ok']) {
                $this->saveMap('invoice', $invoice_id, $map->external_id, $map->remote_id, 'cancelled', $map->payload_hash, $map->amount_cents);
                $this->log('debug', 'Cancelled invoices/' . $map->external_id, 'invoice', $invoice_id);
                return $this->res('done');
            }
            return $this->fromError($r, 'invoice', $invoice_id);
        }

        if ($status === self::INV_DRAFT) {
            return $this->res('skip'); // sent once it is issued
        }
        if ($map && $map->remote_state === 'issued') {
            $this->queuePaymentsFor($invoice_id);
            return $this->res('skip');
        }

        $dep = $this->ensureCompany($inv->customerid);
        if ($dep !== true) {
            return $dep;
        }

        $currency = $this->currencyCode($inv->currency, $inv->customerid);
        $raw = [];
        $items = $this->all('SELECT * FROM invoiceentry WHERE invoiceid = ? ORDER BY id ASC', [(int)$invoice_id]);
        foreach ($items as $it) {
            $qty = (float)$it->quantity > 0 ? (float)$it->quantity : 1;
            $desc = trim((string)$it->description);
            $detail = trim(strip_tags((string)$it->detail));
            if ($detail !== '' && $detail !== $desc) {
                $desc .= ' - ' . $detail;
            }
            if ($qty != 1) {
                $desc .= ' (x' . rtrim(rtrim(number_format($qty, 3, '.', ''), '0'), '.') . ')';
            }
            $raw[] = ['description' => $desc, 'cents' => $this->cents((float)$it->price * $qty, $currency)];
        }
        $lines = $this->foldDiscounts($raw);
        if ($lines === null) {
            return $this->res('failed', 'Invoice lines add up to less than zero, so FirmVera cannot accept them.');
        }

        $lineTotal = 0;
        foreach ($lines as $l) {
            $lineTotal += $l['unitPriceCents'];
        }
        $total = $this->cents($inv->amount, $currency);
        $tax = max(0, $total - $lineTotal);
        $bps = ($tax > 0 && $lineTotal > 0) ? (int)min(10000, round($tax / $lineTotal * 10000)) : 0;

        $issued = $this->ts($inv->datecreated) ?: $this->ts($inv->billdate);
        $body = [
            'status' => 'issued',
            'companyExternalId' => $this->ext('client', $inv->customerid),
            'number' => $this->cut($this->getSettings()['invoice_prefix'] . (string)$inv->id, 80),
            'currency' => $currency,
            'issuedAt' => $issued ? min($issued, time()) : time(),
            'dueDate' => $this->ts($inv->billdate),
            'recipientEmail' => $this->clientEmail($inv->customerid),
            'notes' => $this->nullIfEmpty($this->cut(strip_tags((string)$inv->note), 2000)),
            'taxRateBps' => $bps,
            'lines' => $lines,
        ];

        $ext = $this->ext('invoice', $invoice_id);
        $r = $this->call('invoices', $ext, $body);
        if (!$r['ok']) {
            return $this->fromError($r, 'invoice', $invoice_id);
        }
        $data = $this->data($r);
        $remote_total = isset($data['totalCents']) ? (int)$data['totalCents'] : $total;
        $this->saveMap('invoice', $invoice_id, $ext, $data['id'] ?? null, 'issued', self::hash($body), $remote_total);
        $this->log('debug', 'Created invoices/' . $ext . ' (total ' . $remote_total . ')', 'invoice', $invoice_id);
        if (abs($remote_total - $total) > 1) {
            $this->log('info', 'Invoice total differs: Clientexec ' . $total . ', FirmVera ' . $remote_total
                . ' (minor units). Usually a tax rounding difference.', 'invoice', $invoice_id);
        }
        $this->queuePaymentsFor($invoice_id);
        return $this->res('done');
    }

    private function queuePaymentsFor($invoice_id)
    {
        if (!$this->enabled('sync_payments')) {
            return;
        }
        $rows = $this->all('SELECT id, action FROM invoicetransaction WHERE invoiceid = ? AND accepted = 1 AND amount > 0 ORDER BY id ASC', [(int)$invoice_id]);
        $hasIn = false;
        $hasOut = false;
        foreach ($rows as $r) {
            if (self::isRefund($r->action)) {
                $this->add('refund', $r->id);
                $hasOut = true;
            } else {
                $this->add('payment', $r->id);
                $hasIn = true;
            }
        }
        $inv = $this->one('SELECT status FROM invoice WHERE id = ?', [(int)$invoice_id]);
        $status = $inv ? (int)$inv->status : null;
        if ($inv && !$hasIn && in_array($status, [self::INV_PAID, self::INV_REFUNDED], true)) {
            $this->add('payment', 'inv' . (int)$invoice_id);
        }
        if ($inv && !$hasOut && $status === self::INV_REFUNDED) {
            $this->add('refund', 'inv' . (int)$invoice_id);
        }
    }

    /**
     * FirmVera lines can't be negative, so each discount is taken off the item
     * above it (or the largest items).
     */
    private function foldDiscounts(array $raw)
    {
        $lines = [];
        $negatives = [];
        foreach ($raw as $l) {
            if ($l['cents'] < 0) {
                $negatives[] = ['at' => count($lines) - 1, 'cents' => -$l['cents'], 'description' => $l['description']];
            } else {
                $lines[] = $l;
            }
        }
        foreach ($negatives as $neg) {
            $left = $neg['cents'];
            $order = $neg['at'] >= 0 ? [$neg['at']] : [];
            $byAmount = array_keys($lines);
            usort($byAmount, function ($a, $b) use ($lines) {
                return $lines[$b]['cents'] <=> $lines[$a]['cents'];
            });
            foreach ($byAmount as $i) {
                if (!in_array($i, $order, true)) {
                    $order[] = $i;
                }
            }
            foreach ($order as $i) {
                if ($left <= 0) {
                    break;
                }
                $take = min($left, $lines[$i]['cents']);
                if ($take <= 0) {
                    continue;
                }
                $lines[$i]['cents'] -= $take;
                $left -= $take;
                $label = trim(preg_replace('/\s+/', ' ', $neg['description']));
                $lines[$i]['description'] .= ' (less ' . ($label !== '' ? $label : 'discount') . ')';
            }
            if ($left > 0) {
                return null;
            }
        }
        if (!$lines) {
            $lines[] = ['description' => 'Invoice total', 'cents' => 0];
        }
        if (count($lines) > 100) {
            $extra = array_splice($lines, 99);
            $sum = 0;
            foreach ($extra as $e) {
                $sum += $e['cents'];
            }
            $lines[] = ['description' => count($extra) . ' more items', 'cents' => $sum];
        }
        $out = [];
        foreach ($lines as $l) {
            $desc = trim(preg_replace('/\s+/', ' ', strip_tags((string)$l['description'])));
            $out[] = [
                'description' => $this->cut($desc !== '' ? $desc : 'Item', 500),
                'quantity' => 1,
                'unitPriceCents' => max(0, min(100000000, (int)$l['cents'])),
            ];
        }
        return $out;
    }

    /**
     * A payment: an accepted Clientexec invoice transaction (local key is its ID), or
     * "inv{id}" for an invoice marked paid with no transaction behind it.
     */
    private function payment($key)
    {
        if ($this->map('payment', $key)) {
            return $this->res('skip');
        }
        if (strpos($key, 'inv') === 0) {
            $invoice_id = (int)substr($key, 3);
            $inv = $this->one('SELECT * FROM invoice WHERE id = ?', [$invoice_id]);
            if (!$inv || !in_array((int)$inv->status, [self::INV_PAID, self::INV_REFUNDED], true)) {
                return $this->res('skip');
            }
            $amountRaw = (float)$inv->amount;
            $settledRaw = $inv->datepaid;
            $txRef = (string)$inv->checknum;
        } else {
            $t = $this->one('SELECT * FROM invoicetransaction WHERE id = ?', [(int)$key]);
            if (!$t || (int)$t->accepted !== 1 || (float)$t->amount <= 0 || self::isRefund($t->action)) {
                return $this->res('skip');
            }
            $invoice_id = (int)$t->invoiceid;
            $inv = $this->one('SELECT * FROM invoice WHERE id = ?', [$invoice_id]);
            if (!$inv) {
                return $this->res('skip');
            }
            $amountRaw = (float)$t->amount;
            $settledRaw = $t->transactiondate;
            $txRef = (string)$t->transactionid === 'NA' ? '' : (string)$t->transactionid;
        }
        if (!$this->clientRow($inv->customerid)) {
            return $this->res('skip');
        }
        $dep = $this->ensureInvoice($invoice_id);
        if ($dep !== true) {
            return $dep;
        }
        $currency = $this->currencyCode($inv->currency, $inv->customerid);
        $amount = $this->cents($amountRaw, $currency);
        $remaining = $this->remaining($invoice_id);
        if ($remaining <= 0) {
            $this->log('info', 'Payment not sent: the FirmVera invoice is already fully paid.', 'payment', $key);
            return $this->res('skip');
        }
        if ($amount > $remaining) {
            $amount = $remaining;
        }
        if ($amount <= 0) {
            return $this->res('skip');
        }
        $ref = $this->prefix . '-pay-' . $key;
        $txRef = preg_replace('/\s+/', '-', trim($txRef));
        if ($txRef !== '') {
            $ref .= ':' . $txRef;
        }
        $settled = $this->ts($settledRaw) ?: time();
        $ext = $this->ext('payment', $key);
        $body = [
            'invoiceExternalId' => $this->ext('invoice', $invoice_id),
            'status' => 'settled',
            'transactionReference' => $this->cut($ref, 160),
            'settledAt' => min($settled, time()),
            'amountCents' => $amount,
            'currency' => $currency,
        ];
        $r = $this->call('payments', $ext, $body);
        if (!$r['ok']) {
            return $this->fromError($r, 'payment', $key);
        }
        $data = $this->data($r);
        $this->saveMap('payment', $key, $ext, $data['id'] ?? null, 'settled', null, $amount, (string)$invoice_id);
        $this->log('debug', 'Recorded payments/' . $ext . ' (' . $amount . ')', 'payment', $key);
        return $this->res('done');
    }

    /**
     * A refund: an accepted "refund" transaction (local key is its ID), or "inv{id}" for an
     * invoice marked refunded with no refund transaction. It is linked to the invoice's last
     * payment and never refunds more than was paid.
     */
    private function refund($key)
    {
        if ($this->map('refund', $key)) {
            return $this->res('skip');
        }
        if (strpos($key, 'inv') === 0) {
            $invoice_id = (int)substr($key, 3);
            $inv = $this->one('SELECT * FROM invoice WHERE id = ?', [$invoice_id]);
            if (!$inv || (int)$inv->status !== self::INV_REFUNDED) {
                return $this->res('skip');
            }
            $amountRaw = null; // everything that was paid
            $when = null;
            $ref = $this->prefix . '-refund-inv' . $invoice_id;
        } else {
            $t = $this->one('SELECT * FROM invoicetransaction WHERE id = ?', [(int)$key]);
            if (!$t || (int)$t->accepted !== 1 || (float)$t->amount <= 0 || !self::isRefund($t->action)) {
                return $this->res('skip');
            }
            $invoice_id = (int)$t->invoiceid;
            $inv = $this->one('SELECT * FROM invoice WHERE id = ?', [$invoice_id]);
            if (!$inv) {
                return $this->res('skip');
            }
            $amountRaw = (float)$t->amount;
            $when = $t->transactiondate;
            $txid = (string)$t->transactionid === 'NA' ? '' : preg_replace('/\s+/', '', (string)$t->transactionid);
            $ref = $this->prefix . '-refund-' . $key . ($txid !== '' ? ':' . $txid : '');
        }

        // Make sure its payments went first
        $this->queuePaymentsFor($invoice_id);
        $payments = $this->all(
            "SELECT * FROM firmvera_map WHERE entity = 'payment' AND parent_key = ? ORDER BY id DESC",
            [(string)$invoice_id]
        );
        if (!$payments) {
            $pending = $this->one(
                "SELECT q.id FROM firmvera_queue q WHERE q.entity = 'payment' AND q.status = 'pending'
                 AND (q.local_key = ? OR q.local_key IN (SELECT CAST(id AS CHAR) FROM invoicetransaction WHERE invoiceid = ?))",
                ['inv' . $invoice_id, $invoice_id]
            );
            return $pending ? $this->res('retry', 'Waiting for the payment on invoice #' . $invoice_id . ' to be sent first.')
                : $this->res('skip');
        }
        $currency = $this->currencyCode($inv->currency, $inv->customerid);

        // A FirmVera refund belongs to one payment and can't be larger than it, so a refund
        // of an invoice paid in parts is split across its payments, newest first.
        $left = 0;
        $room = [];
        foreach ($payments as $p) {
            $done = $this->one(
                "SELECT SUM(amount_cents) AS s FROM firmvera_map WHERE entity = 'refund' AND parent_key = ? AND local_key LIKE ?",
                [(string)$invoice_id, '%@' . $p->local_key]
            );
            $room[$p->local_key] = max(0, (int)$p->amount_cents - (int)($done ? $done->s : 0));
            $left += $room[$p->local_key];
        }
        $want = $amountRaw === null ? $left : min($left, $this->cents($amountRaw, $currency));
        // parts of this refund already sent (a retry after a failure)
        $sent = $this->one("SELECT SUM(amount_cents) AS s FROM firmvera_map WHERE entity = 'refund' AND local_key LIKE ?", [$key . '@%']);
        $sent = (int)($sent ? $sent->s : 0);
        if ($amountRaw !== null) {
            $want = min($left, $this->cents($amountRaw, $currency) - $sent);
        }
        if ($want <= 0 && $sent === 0) {
            $this->log('info', 'Refund not sent: everything paid on this invoice has already been refunded in FirmVera.', 'refund', $key);
            return $this->res('skip');
        }

        foreach ($payments as $p) {
            if ($want <= 0) {
                break;
            }
            $part = min($want, $room[$p->local_key]);
            if ($part <= 0) {
                continue;
            }
            $partKey = $key . '@' . $p->local_key;
            $suffix = count($payments) > 1 ? '-' . preg_replace('/[^A-Za-z0-9]/', '', $p->local_key) : '';
            $ext = $this->ext('refund', $key) . $suffix;
            $body = [
                'invoiceExternalId' => $this->ext('invoice', $invoice_id),
                'paymentExternalId' => $p->external_id,
                'status' => 'settled',
                'transactionReference' => $this->cut($ref . $suffix, 160),
                'settledAt' => min($this->ts($when) ?: time(), time()),
                'amountCents' => $part,
                'currency' => $currency,
                'reason' => 'Refunded in Clientexec',
            ];
            $r = $this->call('refunds', $ext, $body);
            if (!$r['ok']) {
                return $this->fromError($r, 'refund', $key);
            }
            $data = $this->data($r);
            $this->saveMap('refund', $partKey, $ext, $data['id'] ?? null, 'settled', null, $part, (string)$invoice_id);
            $this->log('debug', 'Recorded refunds/' . $ext . ' (' . $part . ')', 'refund', $key);
            $want -= $part;
        }
        // the refund itself, so it is not sent again (its amounts are on the parts)
        $this->saveMap('refund', $key, $this->ext('refund', $key), null, 'settled', null, 0, (string)$invoice_id);
        return $this->res('done');
    }

    /** A client's package (Clientexec keeps them in the "domains" table) with its name, group type and price */
    private function serviceRow($service_id)
    {
        $s = $this->one(
            'SELECT d.*, p.planname, g.name AS group_name, g.type AS group_type
             FROM domains d LEFT JOIN package p ON p.id = d.Plan LEFT JOIN promotion g ON g.id = p.planid
             WHERE d.id = ?',
            [(int)$service_id]
        );
        if (!$s || !$this->clientRow($s->CustomerID)) {
            return null;
        }
        $fee = $this->one(
            'SELECT amount, paymentterm, nextbilldate, quantity FROM recurringfee
             WHERE appliestoid = ? AND billingtypeid = -1 ORDER BY id ASC LIMIT 1',
            [(int)$service_id]
        );
        $s->term = $fee ? (int)$fee->paymentterm : 0;
        $s->nextbill = $fee ? $fee->nextbilldate : null;
        $s->price = ((int)$s->use_custom_price === 1) ? (float)$s->custom_price : ($fee ? (float)$fee->amount : 0.0);
        // add-ons on this package are part of what it costs each month
        $addons = $this->all(
            'SELECT amount, quantity, paymentterm FROM recurringfee
             WHERE appliestoid = ? AND billingtypeid = -4 AND recurring = 1',
            [(int)$service_id]
        );
        $s->addons = $addons;

        $plan = trim((string)$s->planname) !== '' ? trim((string)$s->planname) : 'Package ' . $s->id;
        $domain = trim((string)$s->DomainName);
        if ((int)$s->group_type === 3) {
            $s->display_name = 'Domain renewal - ' . ($domain !== '' ? $domain : $plan);
        } else {
            $s->display_name = ($domain !== '' && stripos($plan, $domain) === false) ? $plan . ' - ' . $domain : $plan;
        }
        return $s;
    }

    /** Price per month, in minor units. Clientexec billing terms are in months; 0 is one time. */
    private function monthlyCents($s, $currency)
    {
        $cents = 0;
        if ($s->term > 0) {
            $cents += $this->cents($s->price, $currency) / $s->term;
        }
        foreach ($s->addons as $a) {
            $term = (int)$a->paymentterm;
            if ($term > 0) {
                $cents += $this->cents((float)$a->amount * max(1, (float)$a->quantity), $currency) / $term;
            }
        }
        return (int)round($cents);
    }

    private function service($service_id)
    {
        $s = $this->serviceRow($service_id);
        if (!$s) {
            return $this->res('skip');
        }
        $map = $this->map('service', $service_id);
        $statuses = [
            self::PKG_ACTIVE => 'active',
            self::PKG_PENDING_CANCEL => 'active',
            self::PKG_SUSPENDED => 'paused',
            self::PKG_CANCELLED => 'cancelled',
            self::PKG_EXPIRED => 'cancelled',
        ];
        $status = $statuses[(int)$s->status] ?? null;
        if ($status === null || ($status === 'cancelled' && !$map)) {
            return $this->res('skip'); // pending, or closed before it was ever sent
        }
        $dep = $this->ensureCompany($s->CustomerID);
        if ($dep !== true) {
            return $dep;
        }
        $currency = $this->currencyCode(null, $s->CustomerID);
        $type = (int)$s->group_type;
        $name = strtolower($s->planname . ' ' . $s->group_name);
        if (preg_match('/vps|virtual|dedicated|server/', $name)) {
            $category = 'server';
        } elseif ($type === 1 && strpos($name, 'reseller') !== false) {
            $category = 'reseller_hosting';
        } elseif ($type === 1) {
            $category = 'hosting';
        } else {
            $category = 'managed_service';
        }
        $body = [
            'companyExternalId' => $this->ext('client', $s->CustomerID),
            'name' => $this->cut($s->display_name, 180),
            'category' => $category,
            'currency' => $currency,
            'quantity' => 1,
            'unitPriceCents' => $this->monthlyCents($s, $currency),
            'status' => $status,
            'startedAt' => $this->ts($s->dateActivated),
            'endedAt' => null,
        ];
        if ($status === 'cancelled') {
            // remember when it was first seen closed, so an unchanged cancelled service is not sent again
            $ended = $this->state('ended_' . (int)$service_id);
            if ($ended === null) {
                $ended = time();
                $this->setState('ended_' . (int)$service_id, $ended);
            }
            $body['endedAt'] = (int)$ended;
        }
        return $this->send('services', 'service', $service_id, $this->ext('service', $service_id), $body);
    }

    private function renewal($service_id)
    {
        $s = $this->serviceRow($service_id);
        if (!$s || $s->term <= 0 || !$this->ts($s->nextbill)) {
            return $this->res('skip');
        }
        $map = $this->map('renewal', $service_id);
        $closed = in_array((int)$s->status, [self::PKG_CANCELLED, self::PKG_EXPIRED], true);
        if (!in_array((int)$s->status, [self::PKG_ACTIVE, self::PKG_SUSPENDED, self::PKG_PENDING_CANCEL], true) && !($closed && $map)) {
            return $this->res('skip');
        }
        $dep = $this->ensureCompany($s->CustomerID);
        if ($dep !== true) {
            return $dep;
        }
        $currency = $this->currencyCode(null, $s->CustomerID);
        $body = [
            'companyExternalId' => $this->ext('client', $s->CustomerID),
            'contractName' => $this->cut($s->display_name, 180),
            'renewalDate' => $this->ts($s->nextbill),
            'currency' => $currency,
            'currentMrrCents' => $this->monthlyCents($s, $currency),
        ];
        if ($closed || (int)$s->status === self::PKG_PENDING_CANCEL) {
            $body['stage'] = 'cancelled';
        }
        return $this->send('renewals', 'renewal', $service_id, $this->ext('renewal', $service_id), $body);
    }

    private function ticketEvent($ticket_id)
    {
        if ($this->map('event_ticket', $ticket_id)) {
            return $this->res('skip');
        }
        $t = $this->one('SELECT id, userid, subject, datesubmitted FROM troubleticket WHERE id = ?', [(int)$ticket_id]);
        if (!$t || (int)$t->userid <= 0 || !$this->clientRow($t->userid)) {
            return $this->res('skip');
        }
        $dep = $this->ensureCompany($t->userid);
        if ($dep !== true) {
            return $dep;
        }
        $body = [
            'companyExternalId' => $this->ext('client', $t->userid),
            'eventType' => 'clientexec.ticket_opened',
            'subject' => $this->cut('Ticket #' . $t->id . ' opened: ' . $t->subject, 200),
            'occurredAt' => min($this->ts($t->datesubmitted) ?: time(), time()),
        ];
        return $this->send('timeline-events', 'event_ticket', $ticket_id, $this->ext('ticket', $ticket_id), $body);
    }

    private function orderEvent($order_id)
    {
        if ($this->map('event_order', $order_id)) {
            return $this->res('skip');
        }
        $o = $this->one('SELECT id, client_id, invoice_id, order_date FROM orders WHERE id = ?', [(int)$order_id]);
        if (!$o || !$this->clientRow($o->client_id)) {
            return $this->res('skip');
        }
        $dep = $this->ensureCompany($o->client_id);
        if ($dep !== true) {
            return $dep;
        }
        $subject = 'Order #' . $o->id . ' placed';
        if ((int)$o->invoice_id > 0) {
            $inv = $this->one('SELECT amount, currency FROM invoice WHERE id = ?', [(int)$o->invoice_id]);
            if ($inv) {
                $subject .= ' (' . number_format((float)$inv->amount, 2) . ' ' . $this->currencyCode($inv->currency, $o->client_id) . ')';
            }
        }
        $body = [
            'companyExternalId' => $this->ext('client', $o->client_id),
            'eventType' => 'clientexec.order_placed',
            'subject' => $this->cut($subject, 200),
            'occurredAt' => min($this->ts($o->order_date) ?: time(), time()),
        ];
        return $this->send('timeline-events', 'event_order', $order_id, $this->ext('order', $order_id), $body);
    }

    // ================================================================ helpers

    private function ensureCompany($user_id)
    {
        if ($this->map('company', $user_id)) {
            return true;
        }
        // Already waiting for the admin to link it: don't ask FirmVera again
        $waiting = $this->one(
            "SELECT id FROM firmvera_queue WHERE entity = 'company' AND local_key = ? AND status = 'needs_link'",
            [(string)$user_id]
        );
        if ($waiting) {
            return $this->res('retry', 'Waiting for client #' . $user_id . ' to be linked in FirmVera.');
        }
        $r = $this->company($user_id);
        if ($this->map('company', $user_id)) {
            return true;
        }
        if ($r['result'] === 'needs_link') {
            $this->add('company', $user_id);
            $this->q(
                "UPDATE firmvera_queue SET status = 'needs_link', last_error = ?, updated_at = ? WHERE entity = 'company' AND local_key = ?",
                [$r['error'], time(), (string)$user_id]
            );
            return $this->res('retry', 'Waiting for client #' . $user_id . ' to be linked in FirmVera.');
        }
        return $r['result'] === 'skip' ? $this->res('skip') : $r;
    }

    private function ensureInvoice($invoice_id)
    {
        $map = $this->map('invoice', $invoice_id);
        if ($map && $map->remote_state === 'issued') {
            return true;
        }
        if ($map) {
            return $this->res('skip');
        }
        $r = $this->invoice($invoice_id);
        $map = $this->map('invoice', $invoice_id);
        if ($map && $map->remote_state === 'issued') {
            return true;
        }
        return $r['result'] === 'skip' ? $this->res('skip') : $r;
    }

    private function remaining($invoice_id)
    {
        $map = $this->map('invoice', $invoice_id);
        $total = $map ? (int)$map->amount_cents : 0;
        $paid = $this->one("SELECT SUM(amount_cents) AS s FROM firmvera_map WHERE entity = 'payment' AND parent_key = ?", [(string)$invoice_id]);
        return $total - (int)($paid ? $paid->s : 0);
    }

    private function send($resource, $entity, $key, $external_id, array $body)
    {
        $hash = self::hash($body);
        $map = $this->map($entity, $key);
        if ($map && $map->payload_hash === $hash) {
            return $this->res('skip');
        }
        $r = $this->call($resource, $external_id, $body);
        if (!$r['ok']) {
            return $this->fromError($r, $entity, $key);
        }
        $data = $this->data($r);
        $this->saveMap($entity, $key, $external_id, $data['id'] ?? ($map ? $map->remote_id : null), 'synced', $hash, 0);
        $this->log('debug', ($r['status'] === 201 ? 'Created ' : 'Updated ') . $resource . '/' . $external_id, $entity, $key);
        return $this->res('done');
    }

    private function call($resource, $external_id, array $body)
    {
        $this->writes++;
        return $this->api->sync($resource, $external_id, $body);
    }

    private function fromError(array $r, $entity, $key)
    {
        $msg = 'HTTP ' . $r['status'] . ': ' . $r['error'] . ($r['code'] !== '' ? ' (' . $r['code'] . ')' : '');
        if ($r['status'] === 429) {
            $out = $this->res('paused', $msg);
            $out['retryAfter'] = $r['retryAfter'];
            return $out;
        }
        if ($r['status'] === 409 && stripos($r['error'], 'bound to another external ID') !== false) {
            $this->log('error', 'That FirmVera record is already linked to a different record on this API key. ' . $msg, $entity, $key);
            return $this->res('needs_link', 'That FirmVera record is already linked to a different record on this API key. '
                . 'Use a separate FirmVera API key for each install, or link a different FirmVera record. ' . $msg);
        }
        if ($r['status'] === 409 && $entity === 'invoice' && stripos($r['error'], 'invoice number') !== false) {
            $this->log('error', $msg, $entity, $key);
            return $this->res('failed', 'Another invoice in FirmVera already uses this number. If another billing system '
                . 'also sends invoices to this workspace, set an invoice number prefix in Settings, then click Retry. ' . $msg);
        }
        if ($r['status'] === 409 && in_array($entity, ['company', 'contact'], true)) {
            $this->log('info', 'Possible match already in FirmVera. Link it on the FirmVera page. ' . $msg, $entity, $key);
            return $this->res('needs_link', 'FirmVera already has a matching record. Enter its FirmVera ID to link it, or remove it. ' . $msg);
        }
        $this->log('error', $msg, $entity, $key);
        if ($r['status'] === 0 || $r['status'] >= 500 || $r['status'] === 401 || $r['status'] === 403) {
            return $this->res('retry', $msg);
        }
        return $this->res('failed', $msg);
    }

    private function res($result, $error = '')
    {
        return ['result' => $result, 'writes' => 0, 'error' => $error, 'retryAfter' => 0];
    }

    private function data(array $r)
    {
        return (is_array($r['body']) && isset($r['body']['data']) && is_array($r['body']['data'])) ? $r['body']['data'] : [];
    }

    private function map($entity, $key)
    {
        return $this->one('SELECT * FROM firmvera_map WHERE entity = ? AND local_key = ?', [$entity, (string)$key]);
    }

    private function saveMap($entity, $key, $external_id, $remote_id, $state, $hash, $amount, $parent = null)
    {
        $this->q(
            'INSERT INTO firmvera_map (entity, local_key, external_id, remote_id, remote_state, payload_hash, parent_key, amount_cents, synced_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE external_id = VALUES(external_id), remote_id = VALUES(remote_id), remote_state = VALUES(remote_state),
                payload_hash = VALUES(payload_hash), parent_key = VALUES(parent_key), amount_cents = VALUES(amount_cents), synced_at = VALUES(synced_at)',
            [$entity, (string)$key, $external_id, $remote_id, $state, $hash, $parent, (int)$amount, time()]
        );
    }

    private static function hash(array $body)
    {
        return substr(hash('sha256', (string)json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE)), 0, 40);
    }

    private function ext($type, $id)
    {
        return $this->prefix . '-' . $type . '-' . $id;
    }

    private function clientEmail($user_id)
    {
        $u = $this->clientRow($user_id);
        return $u ? $this->email($u->email, 254) : null;
    }

    /**
     * Clientexec saves currency codes ("USD") on invoices and clients. An empty or "0"
     * code means the default currency.
     */
    private function currencyCode($code, $user_id = null)
    {
        $code = strtoupper(trim((string)$code));
        if (!preg_match('/^[A-Z]{3}$/', $code) && $user_id) {
            $u = $this->one('SELECT currency FROM users WHERE id = ?', [(int)$user_id]);
            $code = $u ? strtoupper(trim((string)$u->currency)) : '';
        }
        if (!preg_match('/^[A-Z]{3}$/', $code)) {
            $code = strtoupper(trim((string)FirmveraCe::setting('Default Currency', '')));
        }
        return preg_match('/^[A-Z]{3}$/', $code) ? $code : 'USD';
    }

    private function cents($amount, $currency)
    {
        $decimals = 2;
        if (in_array($currency, self::ZERO_DECIMAL, true)) {
            $decimals = 0;
        } elseif (in_array($currency, self::THREE_DECIMAL, true)) {
            $decimals = 3;
        }
        return (int)round((float)$amount * (10 ** $decimals));
    }

    /** Clientexec stores dates in its own timezone. Empty and zero dates return null. */
    private function ts($date)
    {
        $date = trim((string)$date);
        if ($date === '' || strpos($date, '0000-00-00') === 0 || strpos($date, '1970-01-01') === 0) {
            return null;
        }
        $t = strtotime($date);
        return ($t && $t > 0) ? $t : null;
    }

    private function phone($value)
    {
        $value = trim(strip_tags((string)$value));
        return $value === '' ? null : $this->cut($value, 50);
    }

    private function email($value, $max)
    {
        $value = trim((string)$value);
        if ($value === '' || strlen($value) > $max || !filter_var($value, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        return $value;
    }

    private function cut($value, $max)
    {
        $value = trim(html_entity_decode((string)$value, ENT_QUOTES, 'UTF-8'));
        return mb_strlen($value) > $max ? mb_substr($value, 0, $max) : $value;
    }

    private function nullIfEmpty($value)
    {
        return ($value === null || $value === '') ? null : $value;
    }
}
