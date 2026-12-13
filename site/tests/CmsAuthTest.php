<?php

use PHPUnit\Framework\TestCase;

/**
 * api/cms-auth.php (connexion GitHub du CMS). Transport GitHub simulé : aucun
 * appel réseau.
 */
class CmsAuthTest extends TestCase
{
    const ORIGIN = 'https://pauperduelcommander.fr';

    private $calls;
    private $reply;

    protected function setUp(): void
    {
        $this->calls = array();
        $this->reply = array('status' => 200, 'body' => array('access_token' => 'ghu_tok', 'refresh_token' => 'ghr_ref'));
    }

    private function auth($id = 'cid', $secret = 'csecret'): CmsAuth
    {
        $calls =& $this->calls;
        $reply =& $this->reply;
        return new CmsAuth($id, $secret, self::ORIGIN, function ($url, $fields) use (&$calls, &$reply) {
            $calls[] = array('url' => $url, 'fields' => $fields);
            return $reply;
        });
    }

    private static function header(array $res, string $name): ?string
    {
        foreach ($res['headers'] as $h) {
            if (stripos($h, $name . ':') === 0) {
                return trim(substr($h, strlen($name) + 1));
            }
        }
        return null;
    }

    private function assertFrameHeaders(array $res): void
    {
        $this->assertSame('DENY', self::header($res, 'X-Frame-Options'));
        $this->assertStringContainsString("frame-ancestors 'none'", self::header($res, 'Content-Security-Policy'));
    }

    public function test_missing_secrets_answer_503(): void
    {
        foreach (array(array(null, 's'), array('id', null), array('', '')) as $pair) {
            $res = $this->auth($pair[0], $pair[1])->handle('GET', array(), array(), null);
            $this->assertSame(503, $res['status']);
            $this->assertFrameHeaders($res);
        }
        $this->assertSame(array(), $this->calls);
    }

    public function test_authorize_redirects_to_github_with_state_cookie(): void
    {
        $res = $this->auth()->handle('GET', array('provider' => 'github', 'site_id' => 'pauperduelcommander.fr'), array(), null);

        $this->assertSame(302, $res['status']);
        $location = self::header($res, 'Location');
        $this->assertStringStartsWith('https://github.com/login/oauth/authorize?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $q);
        $this->assertSame('cid', $q['client_id']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $q['state']);
        $this->assertStringNotContainsString('csecret', $location);

        $cookie = self::header($res, 'Set-Cookie');
        $this->assertStringStartsWith('pdc_cms_state=' . $q['state'] . ';', $cookie);
        foreach (array('HttpOnly', 'Secure', 'SameSite=Lax', 'Path=/api/', 'Max-Age=600') as $attr) {
            $this->assertStringContainsString($attr, $cookie);
        }
        $this->assertFrameHeaders($res);
    }

    public function test_foreign_site_id_is_refused(): void
    {
        $res = $this->auth()->handle('GET', array('site_id' => 'evil.example'), array(), null);
        $this->assertSame(403, $res['status']);
        $this->assertNull(self::header($res, 'Location'));
    }

    public function test_foreign_origin_is_refused(): void
    {
        $res = $this->auth()->handle('POST', array(), array(), 'https://evil.example',
            '{"grant_type":"refresh_token","refresh_token":"ghr_ref"}');
        $this->assertSame(403, $res['status']);
        $this->assertSame(array(), $this->calls);
        $this->assertNull(self::header($res, 'Access-Control-Allow-Origin'));
    }

    public function test_callback_without_or_with_wrong_state_is_400(): void
    {
        $cases = array(
            array(array('code' => 'c'), array('pdc_cms_state' => 'abc')),            // state absent
            array(array('code' => 'c', 'state' => 'abc'), array()),                  // cookie absent
            array(array('code' => 'c', 'state' => 'abc'), array('pdc_cms_state' => 'abd')), // faux
        );
        foreach ($cases as $case) {
            $res = $this->auth()->handle('GET', $case[0], $case[1], null);
            $this->assertSame(400, $res['status']);
            $this->assertStringNotContainsString('ghu_tok', $res['body']);
        }
        $this->assertSame(array(), $this->calls);
    }

    public function test_callback_posts_token_to_allowed_origin_only(): void
    {
        $res = $this->auth()->handle('GET', array('code' => 'the-code', 'state' => 'abc'), array('pdc_cms_state' => 'abc'), null);

        $this->assertSame(200, $res['status']);
        $this->assertSame('https://github.com/login/oauth/access_token', $this->calls[0]['url']);
        $this->assertSame(array('code' => 'the-code', 'client_id' => 'cid', 'client_secret' => 'csecret'), $this->calls[0]['fields']);

        $html = $res['body'];
        $this->assertStringContainsString('ghu_tok', $html);
        $this->assertStringContainsString('ghr_ref', $html);
        $this->assertStringNotContainsString('csecret', $html);
        $this->assertStringContainsString('authorization:github:success:', $html);
        $this->assertStringContainsString('var origin = "https://pauperduelcommander.fr";', $html);
        $this->assertStringContainsString('postMessage(message, origin)', $html);
        $this->assertStringContainsString('e.origin !== origin', $html);
        $this->assertDoesNotMatchRegularExpression('/[\'"]\*[\'"]/', $html, "jamais '*'");

        $this->assertSame('no-store', self::header($res, 'Cache-Control'));
        $this->assertStringStartsWith('pdc_cms_state=deleted; Max-Age=0', self::header($res, 'Set-Cookie'));
        $this->assertFrameHeaders($res);
        // Le script inline passe par un nonce, rien d'autre n'est permis.
        preg_match('/<script nonce="([0-9a-f]+)">/', $html, $m);
        $this->assertStringContainsString("script-src 'nonce-{$m[1]}'", self::header($res, 'Content-Security-Policy'));
    }

    public function test_callback_escapes_values_inside_script(): void
    {
        $this->reply = array('status' => 200, 'body' => array('access_token' => '</script><script>alert(1)</script>'));
        $res = $this->auth()->handle('GET', array('code' => 'c', 'state' => 's'), array('pdc_cms_state' => 's'), null);
        $this->assertSame(1, substr_count($res['body'], '</script>'));
    }

    public function test_failed_exchange_reports_error_without_token(): void
    {
        $this->reply = array('status' => 200, 'body' => array('error' => 'bad_verification_code'));
        $log = ini_set('error_log', '/dev/null');
        $res = $this->auth()->handle('GET', array('code' => 'c', 'state' => 's'), array('pdc_cms_state' => 's'), null);
        $this->assertSame(200, $res['status']);
        ini_set('error_log', $log);
        $this->assertStringContainsString('authorization:github:error:', $res['body']);
        $this->assertStringNotContainsString('"token"', $res['body']);
    }

    public function test_refresh_without_token_is_400(): void
    {
        foreach (array('', 'pas du json', '{"grant_type":"refresh_token"}', '{"refresh_token":"r"}',
                       '{"grant_type":"refresh_token","refresh_token":""}') as $body) {
            $res = $this->auth()->handle('POST', array(), array(), self::ORIGIN, $body);
            $this->assertSame(400, $res['status'], $body);
        }
        $this->assertSame(array(), $this->calls);
    }

    public function test_refresh_is_relayed_as_no_store_json(): void
    {
        $this->reply = array('status' => 200, 'body' => array('access_token' => 'ghu_new', 'refresh_token' => 'ghr_new', 'expires_in' => 28800));
        $res = $this->auth()->handle('POST', array(), array(), self::ORIGIN,
            '{"grant_type":"refresh_token","refresh_token":"ghr_old","client_id":"ignored"}');

        $this->assertSame(200, $res['status']);
        $this->assertSame(
            array('grant_type' => 'refresh_token', 'refresh_token' => 'ghr_old', 'client_id' => 'cid', 'client_secret' => 'csecret'),
            $this->calls[0]['fields']
        );
        $this->assertSame($this->reply['body'], json_decode($res['body'], true));
        $this->assertStringStartsWith('application/json', self::header($res, 'Content-Type'));
        $this->assertSame('no-store', self::header($res, 'Cache-Control'));
        $this->assertNull(self::header($res, 'Access-Control-Allow-Origin'));
        $this->assertFrameHeaders($res);
    }

    public function test_refresh_without_origin_header_is_accepted(): void
    {
        $res = $this->auth()->handle('POST', array(), array(), null, '{"grant_type":"refresh_token","refresh_token":"r"}');
        $this->assertSame(200, $res['status']);
    }

    public function test_refresh_transport_failure_is_502(): void
    {
        $this->reply = array('status' => 0, 'body' => array());
        $res = $this->auth()->handle('POST', array(), array(), self::ORIGIN, '{"grant_type":"refresh_token","refresh_token":"r"}');
        $this->assertSame(502, $res['status']);
    }

    public function test_other_methods_are_405(): void
    {
        $this->assertSame(405, $this->auth()->handle('PUT', array(), array(), null)['status']);
    }
}
