<?php
defined('FIRMVERA_CE') or exit('Direct access not allowed');
/**
 * FirmVera Billing API client.
 *
 * Talks to https://{workspace}/api/billing/v1 with the X-FirmVera-Key header.
 * Returns a normalised result array instead of throwing, so the queue can
 * decide what to do with each status code.
 */
class FirmveraCeApiClient
{
    const USER_AGENT = 'FirmVera-Clientexec/1.0.1';

    private $host;
    private $key;
    private $invalidHost = false;

    /**
     * Only a public DNS hostname is accepted: no paths, ports, credentials, IP
     * addresses or local names. This keeps the API key from being sent anywhere
     * but a real FirmVera workspace address.
     */
    public static function validHost($host)
    {
        if (!preg_match('/^(?=.{4,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $host)) {
            return false;
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return false;
        }
        foreach (['.local', '.localhost', '.internal', '.lan', '.home', '.test', '.invalid'] as $bad) {
            if (substr($host, -strlen($bad)) === $bad) {
                return false;
            }
        }
        return true;
    }

    public function hasInvalidHost()
    {
        return $this->invalidHost;
    }

    public function __construct($host, $key)
    {
        $host = trim((string) $host);
        $host = preg_replace('#^https?://#i', '', $host);
        $host = strtolower(rtrim($host, '/'));
        $this->host = self::validHost($host) ? $host : '';
        $this->invalidHost = $host !== '' && $this->host === '';
        $this->key = trim((string) $key);
    }

    public function isConfigured()
    {
        return $this->host !== '' && $this->key !== '';
    }

    public function baseUrl()
    {
        return 'https://' . $this->host . '/api/billing/v1';
    }

    /** Connection test: an empty list still counts as success. */
    public function test()
    {
        return $this->request('GET', '/customers?limit=1');
    }

    /** Sync routes: resource is one of companies, contacts, invoices, services, renewals, timeline-events, payments, refunds. */
    public function sync($resource, $externalId, array $body)
    {
        return $this->request('PUT', '/sync/' . $resource . '/' . rawurlencode($externalId), $body);
    }

    /**
     * @return array{ok:bool,status:int,body:mixed,error:string,code:string,retryAfter:int}
     */
    public function request($method, $path, array $body = null)
    {
        $result = [
            'ok' => false,
            'status' => 0,
            'body' => null,
            'error' => '',
            'code' => '',
            'retryAfter' => 0,
        ];

        if (!$this->isConfigured()) {
            $result['error'] = $this->invalidHost
                ? 'The workspace address is not valid. Enter just the address, for example yourcompany.firmvera.com'
                : 'Workspace address or API key is not set.';
            $result['code'] = 'not_configured';
            return $result;
        }

        $headers = [
            'X-FirmVera-Key: ' . $this->key,
            'Accept: application/json',
        ];
        $payload = null;
        if ($body !== null) {
            $payload = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            if ($payload === false) {
                $result['error'] = 'Could not encode the request: ' . json_last_error_msg();
                $result['code'] = 'encode';
                return $result;
            }
            $headers[] = 'Content-Type: application/json';
        }

        // Refuse workspace addresses that resolve to private or reserved networks,
        // and pin the connection to the address that was checked.
        $ips = @gethostbynamel($this->host);
        if (!$ips) {
            $result['error'] = 'Could not find the workspace address ' . $this->host . '.';
            $result['code'] = 'dns';
            return $result;
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                $result['error'] = 'The workspace address points to a private network address, so the request was not sent.';
                $result['code'] = 'private_address';
                return $result;
            }
        }

        $responseHeaders = [];
        $ch = curl_init($this->baseUrl() . $path);
        curl_setopt($ch, CURLOPT_RESOLVE, [$this->host . ':443:' . $ips[0]]);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_USERAGENT => self::USER_AGENT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_MAXFILESIZE => 5242880,
            CURLOPT_HEADERFUNCTION => function ($ch, $line) use (&$responseHeaders) {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            },
        ]);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        }

        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $errstr = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($errno) {
            $result['error'] = 'Connection failed: ' . $errstr;
            $result['code'] = 'network';
            return $result;
        }

        $decoded = json_decode((string) $raw, true);
        $result['status'] = $status;
        $result['body'] = $decoded;
        $result['ok'] = $status >= 200 && $status < 300;

        if (!$result['ok']) {
            if (is_array($decoded)) {
                $result['error'] = isset($decoded['error']) ? (string) $decoded['error'] : 'HTTP ' . $status;
                $result['code'] = isset($decoded['code']) ? (string) $decoded['code'] : '';
            } else {
                $result['error'] = 'HTTP ' . $status;
            }
            if ($status === 429) {
                $retry = isset($responseHeaders['retry-after']) ? (int) $responseHeaders['retry-after'] : 60;
                $result['retryAfter'] = $retry > 0 ? $retry : 60;
            }
        }

        return $result;
    }
}
