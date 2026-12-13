<?php
/**
 * Connexion GitHub du CMS du comité (Sveltia), portage PHP du protocole de
 * `sveltia-cms-auth` (cf. docs/cms-comite.md, section 4).
 *
 * Un seul point d'entrée, trois cas :
 *   GET sans code       -> redirection vers l'autorisation GitHub, state en cookie
 *   GET avec code       -> échange du code, page qui remet le jeton à /admin
 *   POST JSON           -> rafraîchissement du jeton relayé à GitHub
 *
 * Le secret client ne quitte jamais le serveur ; rien n'est stocké. Le jeton
 * n'est posté qu'à l'origine autorisée, jamais à '*'. Le transport HTTP est
 * injectable (même schéma que GitHubClient) : les tests ne sortent pas.
 *
 * handle() renvoie la réponse sans l'émettre : {status, headers, body}.
 *
 * @package PDC_API
 */

if (basename($_SERVER['SCRIPT_FILENAME']) === basename(__FILE__)) {
    http_response_code(403);
    exit('Forbidden');
}

class CmsAuth {

    const AUTHORIZE_URL = 'https://github.com/login/oauth/authorize';
    const TOKEN_URL     = 'https://github.com/login/oauth/access_token';
    const COOKIE        = 'pdc_cms_state';
    const PROVIDER      = 'github';

    /** @var string|null */
    private $client_id;
    /** @var string|null */
    private $client_secret;
    /** @var string ex. https://pauperduelcommander.fr, sans barre finale */
    private $origin;
    /** @var callable fn(string $url, array $fields): array{status:int, body:array} */
    private $http;

    public function __construct($client_id, $client_secret, $origin, ?callable $http = null) {
        $this->client_id     = $client_id;
        $this->client_secret = $client_secret;
        $this->origin        = rtrim((string) $origin, '/');
        $this->http          = $http ?? array($this, 'curl_transport');
    }

    /**
     * @param string      $method   Méthode HTTP
     * @param array       $query    $_GET
     * @param array       $cookies  $_COOKIE
     * @param string|null $origin   En-tête Origin, s'il y en a un
     * @param string      $body     Corps brut (POST)
     * @return array{status:int, headers:string[], body:string}
     */
    public function handle($method, array $query, array $cookies, $origin, $body = '') {
        if (!$this->client_id || !$this->client_secret) {
            return $this->json(503, array('error' => 'not_configured'));
        }
        // Même origine que /admin : un Origin présent et différent n'a rien à faire ici.
        if ($origin !== null && $origin !== '' && rtrim($origin, '/') !== $this->origin) {
            return $this->json(403, array('error' => 'unsupported_origin'));
        }
        if ($method === 'POST') {
            return $this->refresh($body);
        }
        if ($method !== 'GET') {
            return $this->json(405, array('error' => 'method_not_allowed'));
        }
        if (isset($query['code']) || isset($query['error'])) {
            return $this->callback($query, $cookies);
        }
        return $this->authorize($query);
    }

    // -------------------------------------------------------------------------

    private function authorize(array $query) {
        // Sveltia envoie site_id = location.hostname. Absent, on redirige quand
        // même : la remise du jeton reste bornée à l'origine autorisée.
        if (isset($query['site_id']) && $query['site_id'] !== parse_url($this->origin, PHP_URL_HOST)) {
            return $this->json(403, array('error' => 'unsupported_domain'));
        }
        $state = bin2hex(random_bytes(16));
        $url = self::AUTHORIZE_URL . '?' . http_build_query(array(
            'client_id' => $this->client_id,
            'state'     => $state,
        ));
        return array(
            'status'  => 302,
            'headers' => array_merge($this->base_headers(), array(
                'Location: ' . $url,
                'Set-Cookie: ' . $this->cookie($state, 600),
            )),
            'body'    => '',
        );
    }

    private function callback(array $query, array $cookies) {
        $state  = isset($query['state']) && is_string($query['state']) ? $query['state'] : '';
        $cookie = isset($cookies[self::COOKIE]) && is_string($cookies[self::COOKIE]) ? $cookies[self::COOKIE] : '';
        if ($state === '' || $cookie === '' || !hash_equals($cookie, $state)) {
            return $this->json(400, array('error' => 'invalid_state'));
        }

        if (isset($query['error'])) {
            return $this->page('error', array('error' => 'Autorisation refusée.', 'errorCode' => 'ACCESS_DENIED'));
        }
        $code = is_string($query['code']) ? $query['code'] : '';
        $res  = $this->request_token(array('code' => $code));
        $body = $res['body'];
        if (empty($body['access_token'])) {
            error_log('PDC cms-auth: échange refusé (' . (isset($body['error']) ? $body['error'] : $res['status']) . ')');
            return $this->page('error', array('error' => "L'échange avec GitHub a échoué.", 'errorCode' => 'TOKEN_REQUEST_FAILED'));
        }
        return $this->page('success', array(
            'token'        => $body['access_token'],
            'refreshToken' => isset($body['refresh_token']) ? $body['refresh_token'] : null,
        ));
    }

    private function refresh($raw) {
        $params = json_decode((string) $raw, true);
        if (!is_array($params)
            || (isset($params['grant_type']) ? $params['grant_type'] : null) !== 'refresh_token'
            || empty($params['refresh_token']) || !is_string($params['refresh_token'])) {
            return $this->json(400, array('error' => 'invalid_request'));
        }
        $res = $this->request_token(array(
            'grant_type'    => 'refresh_token',
            'refresh_token' => $params['refresh_token'],
        ));
        if ($res['status'] === 0) {
            return $this->json(502, array('error' => 'token_request_failed'));
        }
        // Relayé tel quel, comme le Worker officiel : Sveltia lit la réponse de GitHub.
        return $this->json($res['status'], $res['body']);
    }

    // -------------------------------------------------------------------------

    private function request_token(array $fields) {
        $fields['client_id']     = $this->client_id;
        $fields['client_secret'] = $this->client_secret;
        $res = call_user_func($this->http, self::TOKEN_URL, $fields);
        return array(
            'status' => isset($res['status']) ? (int) $res['status'] : 0,
            'body'   => isset($res['body']) && is_array($res['body']) ? $res['body'] : array(),
        );
    }

    /**
     * Page de rappel : annonce `authorizing:github` à /admin, attend sa
     * réponse, et n'envoie le message (jeton compris) qu'à l'origine autorisée.
     */
    private function page($result, array $content) {
        $content = array('provider' => self::PROVIDER) + $content;
        $flags   = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES;
        $message = 'authorization:' . self::PROVIDER . ':' . $result . ':' . json_encode($content, JSON_UNESCAPED_SLASHES);
        $nonce   = bin2hex(random_bytes(16));
        $html = '<!doctype html><html><head><meta charset="utf-8"><title>Connexion</title></head><body>'
            . '<script nonce="' . $nonce . '">(function () {'
            . 'var origin = ' . json_encode($this->origin, $flags) . ';'
            . 'var handshake = ' . json_encode('authorizing:' . self::PROVIDER, $flags) . ';'
            . 'var message = ' . json_encode($message, $flags) . ';'
            . 'if (!window.opener) return;'
            . 'window.addEventListener("message", function (e) {'
            . 'if (e.origin !== origin || e.data !== handshake) return;'
            . 'window.opener.postMessage(message, origin);'
            . '});'
            . 'window.opener.postMessage(handshake, origin);'
            . '})();</script></body></html>';

        return array(
            'status'  => 200,
            'headers' => array(
                'Content-Type: text/html; charset=utf-8',
                'Cache-Control: no-store',
                'Referrer-Policy: no-referrer',
                'X-Frame-Options: DENY',
                "Content-Security-Policy: default-src 'none'; script-src 'nonce-{$nonce}'; frame-ancestors 'none'",
                'Set-Cookie: ' . $this->cookie('deleted', 0),
            ),
            'body'    => $html,
        );
    }

    private function json($status, array $body) {
        return array(
            'status'  => $status,
            'headers' => array_merge($this->base_headers(), array('Content-Type: application/json; charset=utf-8')),
            'body'    => json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }

    private function base_headers() {
        return array(
            'Cache-Control: no-store',
            'Referrer-Policy: no-referrer',
            'X-Frame-Options: DENY',
            "Content-Security-Policy: default-src 'none'; frame-ancestors 'none'",
        );
    }

    private function cookie($value, $max_age) {
        return self::COOKIE . '=' . $value . '; Max-Age=' . $max_age . '; Path=/api/; HttpOnly; Secure; SameSite=Lax';
    }

    /**
     * Transport cURL par défaut : POST JSON, réponse JSON.
     *
     * @return array{status:int, body:array}
     */
    private function curl_transport($url, array $fields) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($fields));
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Accept: application/json',
            'Content-Type: application/json',
            'User-Agent: PDC-CMS-Auth/1.0',
        ));
        $raw    = curl_exec($ch);
        $status = $raw === false ? 0 : (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $body = $raw === false ? array() : json_decode($raw, true);
        return array('status' => $status, 'body' => is_array($body) ? $body : array());
    }
}
