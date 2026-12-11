<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Minimal Google Calendar API v3 client for one calendar, signed in as a Google service account.
 *
 * Deliberately small and dependency-free (curl + openssl, both in the official PHP images) so the
 * fork does not have to carry google/apiclient. The service account needs the calendar shared with
 * its email address ("Make changes to events"); no domain-wide delegation is used.
 *
 * Used by the Gcalsync CLI controller. Not reachable from the web.
 */
class Gcal_api
{
    private const SCOPE = 'https://www.googleapis.com/auth/calendar.events';
    private const API = 'https://www.googleapis.com/calendar/v3';

    private array $key;
    private string $calendarId;
    private string $api;
    private ?string $token = null;
    private int $tokenExpires = 0;
    /** @var int number of HTTP calls made (for the run summary) */
    public int $calls = 0;

    /**
     * @param array{key_file:string, calendar_id:string} $params
     */
    public function __construct(array $params = [])
    {
        if (empty($params['key_file']) || empty($params['calendar_id'])) {
            throw new RuntimeException('Gcal_api: key_file and calendar_id are required');
        }
        $json = @file_get_contents($params['key_file']);
        $key = $json === false ? null : json_decode($json, true);
        if (!is_array($key) || empty($key['client_email']) || empty($key['private_key'])) {
            throw new RuntimeException('Gcal_api: cannot read a service account key from ' . $params['key_file']);
        }
        $this->key = $key;
        $this->calendarId = $params['calendar_id'];
        $this->api = $params['api_base'] ?? self::API;   // overridable for tests only
    }

    public function serviceAccountEmail(): string
    {
        return $this->key['client_email'];
    }

    private static function b64url(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    /** OAuth2 access token from a signed JWT (RFC 7523), cached until shortly before expiry. */
    private function accessToken(): string
    {
        if ($this->token !== null && time() < $this->tokenExpires - 60) {
            return $this->token;
        }
        $now = time();
        $tokenUri = $this->key['token_uri'] ?? 'https://oauth2.googleapis.com/token';
        $header = self::b64url(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = self::b64url(json_encode([
            'iss' => $this->key['client_email'],
            'scope' => self::SCOPE,
            'aud' => $tokenUri,
            'iat' => $now,
            'exp' => $now + 3600,
        ]));
        $signature = '';
        if (!openssl_sign("$header.$claims", $signature, $this->key['private_key'], 'sha256WithRSAEncryption')) {
            throw new RuntimeException('Gcal_api: could not sign the token request');
        }
        $assertion = "$header.$claims." . self::b64url($signature);
        [$code, $body] = $this->http('POST', $tokenUri, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $assertion,
        ], null, false);
        if ($code !== 200 || empty($body['access_token'])) {
            throw new RuntimeException('Gcal_api: token request failed (HTTP ' . $code . '): ' . json_encode($body));
        }
        $this->token = $body['access_token'];
        $this->tokenExpires = $now + (int)($body['expires_in'] ?? 3600);
        return $this->token;
    }

    /**
     * One HTTP call. Retries rate limits and server errors with exponential backoff.
     * @return array{0:int,1:mixed} [HTTP status, decoded JSON body or null]
     */
    private function http(string $method, string $url, ?array $form, ?array $json, bool $auth = true): array
    {
        for ($attempt = 0; ; $attempt++) {
            $this->calls++;
            $ch = curl_init($url);
            $headers = [];
            if ($auth) {
                $headers[] = 'Authorization: Bearer ' . $this->accessToken();
            }
            curl_setopt_array($ch, [
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 30,
            ]);
            if ($form !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
                $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            } elseif ($json !== null) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($json));
                $headers[] = 'Content-Type: application/json';
            }
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            $raw = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($raw === false) {
                $code = 0;
            }
            $body = ($raw === false || $raw === '') ? null : json_decode($raw, true);
            $rateLimited = $code === 429 || ($code === 403 && is_string($raw)
                && preg_match('/rateLimitExceeded|userRateLimitExceeded/', $raw));
            if (($rateLimited || $code === 0 || $code >= 500) && $attempt < 5) {
                sleep(2 ** $attempt);
                continue;
            }
            if ($code === 0) {
                throw new RuntimeException("Gcal_api: $method $url failed: $err");
            }
            return [$code, $body];
        }
    }

    private function eventsUrl(string $suffix = ''): string
    {
        return $this->api . '/calendars/' . rawurlencode($this->calendarId) . '/events' . $suffix;
    }

    /**
     * Every live event in the calendar (cancelled/deleted ones are not returned).
     * @return array<string, array> keyed by event id
     */
    public function listEvents(): array
    {
        $events = [];
        $pageToken = null;
        do {
            $q = ['maxResults' => 2500, 'showDeleted' => 'false',
                'fields' => 'nextPageToken,items(id,status,summary,extendedProperties)'];
            if ($pageToken) {
                $q['pageToken'] = $pageToken;
            }
            [$code, $body] = $this->http('GET', $this->eventsUrl('?' . http_build_query($q)), null, null);
            if ($code !== 200) {
                throw new RuntimeException('Gcal_api: listing events failed (HTTP ' . $code . '): ' . json_encode($body));
            }
            foreach ($body['items'] ?? [] as $item) {
                if (($item['status'] ?? '') !== 'cancelled') {
                    $events[$item['id']] = $item;
                }
            }
            $pageToken = $body['nextPageToken'] ?? null;
        } while ($pageToken);
        return $events;
    }

    /** Create the event with its own id; if the id already exists (e.g. in the bin) replace it instead. */
    public function create(array $event): void
    {
        [$code, $body] = $this->http('POST', $this->eventsUrl(), null, $event);
        if ($code === 409) {
            $this->replace($event['id'], $event);
            return;
        }
        if ($code !== 200) {
            throw new RuntimeException('Gcal_api: creating ' . $event['id'] . ' failed (HTTP ' . $code . '): ' . json_encode($body));
        }
    }

    public function replace(string $id, array $event): void
    {
        [$code, $body] = $this->http('PUT', $this->eventsUrl('/' . rawurlencode($id)), null, $event);
        if ($code !== 200) {
            throw new RuntimeException('Gcal_api: updating ' . $id . ' failed (HTTP ' . $code . '): ' . json_encode($body));
        }
    }

    public function delete(string $id): void
    {
        [$code, $body] = $this->http('DELETE', $this->eventsUrl('/' . rawurlencode($id)), null, null);
        if (!in_array($code, [200, 204, 404, 410], true)) {
            throw new RuntimeException('Gcal_api: deleting ' . $id . ' failed (HTTP ' . $code . '): ' . json_encode($body));
        }
    }
}
