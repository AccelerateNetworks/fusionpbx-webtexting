<?php
require_once __DIR__ . '/WebtextingSecrets.php';

final class AccelerateNetworks {
    static function GetInboundSMSRouting(string $number) {
        $client = new GuzzleHttp\Client();
        $res = $client->request(
            'GET', "https://sms.callpipe.com/client?asDialed=".urlencode($number), [
                'headers' => [
                    'Authorization' => "Bearer ".AccelerateNetworks::AccessToken(),
                ],
            ],
        );

        return json_decode($res->getBody()->getContents());
    }

    static function RegisterInboundRouting(string $number, string $url) {
        $client = new GuzzleHttp\Client();
        $res = $client->request(
            'POST', "https://sms.callpipe.com/client/register", [
                'headers' => [
                    'Authorization' => "Bearer ".AccelerateNetworks::AccessToken(),
                ],
                'http_errors' => false,
                'json' => [
                    'dialedNumber' => $number,
                    'callbackUrl' => $url,
                    'clientSecret' => WebtextingSecrets::get('acceleratenetworks_inbound_token'),
                ],
            ],
        );

        return json_decode($res->getBody()->getContents());
    }

    // Kept for existing callers; the token itself now comes from AccessToken().
    static function ValidateAccessToken(){
        AccelerateNetworks::AccessToken();
    }

    //This function hits toms ops.callpipe.com for verifying auth
    // Returns a usable access token: the cached one while it has more than 2 minutes left, else a refreshed
    // one, else a new login with the auth_email/auth_secret default settings. The token is shared by all
    // users through WebtextingSecrets' cache file, not kept in anyone's session.
    static function AccessToken(): string {
        static $token = null;   // once per request
        if ($token !== null) {
            return $token;
        }
        $cached = WebtextingSecrets::readToken();
        if ($cached && (int)($cached['expires'] ?? 0) > time() + 120) {
            return $token = $cached['access'];
        }
        $client = new GuzzleHttp\Client();
        if ($cached && !empty($cached['refresh'])) {
            $res = $client->request(
                'POST', "https://sms.callpipe.com/refresh", [
                    'json' => ['refreshToken' => $cached['refresh']],
                    'http_errors' => false,
                ]
            );
            if ($res->getStatusCode() == 200 && ($access = AccelerateNetworks::saveToken($res)) !== '') {
                return $token = $access;
            }
        }
        //refresh failed or no token yet. hit /login
        $res = $client->request(
            'POST', "https://sms.callpipe.com/login", [
                'json' => [
                    //these are populated in fusionpbx's default setttings
                    'email' => WebtextingSecrets::get('auth_email'),
                    'password' => WebtextingSecrets::get('auth_secret'),
                ],
                'http_errors' => false,
            ]
        );
        if ($res->getStatusCode() == 200 && ($access = AccelerateNetworks::saveToken($res)) !== '') {
            return $token = $access;
        }
        error_log("webtexting: Accelerate Networks API login failed (HTTP ".$res->getStatusCode().")");
        if (self::isHtmlResponse()) {
            echo "<script>alert('Invalid Credentials: Contact support@acceleratenetworks.com');</script>";
        }
        return $token = '';
    }

    private static function isHtmlResponse(): bool {
        if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
            return false;
        }
        foreach (headers_list() as $header) {
            if (stripos($header, 'content-type:') === 0 && stripos($header, 'text/html') === false) {
                return false;
            }
        }
        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        if ($accept !== '' && stripos($accept, 'application/json') !== false && stripos($accept, 'text/html') === false) {
            return false;
        }
        return true;
    }

    private static function saveToken($res): string {
        $responseBody = json_decode($res->getBody()->getContents());
        if (empty($responseBody->accessToken)) {
            return '';
        }
        WebtextingSecrets::writeToken(
            (string)$responseBody->accessToken,
            (string)($responseBody->refreshToken ?? ''),
            time() + (int)($responseBody->expiresIn ?? 0)
        );
        return (string)$responseBody->accessToken;
    }

}
