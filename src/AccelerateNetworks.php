<?php
require_once __DIR__ . '/WebtextingSecrets.php';

final class AccelerateNetworks {
    static function GetInboundSMSRouting(string $number) {
        $client = new GuzzleHttp\Client([
            'timeout' => 15,
            'connect_timeout' => 5,
        ]);
        $res = $client->request(
            'GET', "https://sms.callpipe.com/client?asDialed=".urlencode($number), [
                'headers' => [
                    'Authorization' => "Bearer ".AccelerateNetworks::AccessToken(),
                ],
                'connect_timeout' => 5,
                'timeout' => 15,
            ],
        );

        return json_decode($res->getBody()->getContents());
    }

    static function RegisterInboundRoutingWithStatus(string $number, string $url): array {
        try {
            $client = new GuzzleHttp\Client([
            'timeout' => 15,
            'connect_timeout' => 5,
        ]);
            $res = $client->request(
                'POST', "https://sms.callpipe.com/client/register", [
                    'headers' => [
                        'Authorization' => "Bearer ".AccelerateNetworks::AccessToken(),
                    ],
                    'connect_timeout' => 5,
                    'timeout' => 15,
                    'http_errors' => false,
                    'json' => [
                        'dialedNumber' => $number,
                        'callbackUrl' => $url,
                        'clientSecret' => WebtextingSecrets::get('acceleratenetworks_inbound_token'),
                    ],
                ],
            );
            $status = $res->getStatusCode();
            $raw = $res->getBody()->getContents();
            $decoded = json_decode($raw);
            $ok = ($status >= 200 && $status < 300);
            $error = null;
            if (!$ok) {
                $detail = is_object($decoded) && !empty($decoded->message)
                    ? (string)$decoded->message
                    : (is_object($decoded) && !empty($decoded->error)
                        ? (string)$decoded->error
                        : trim(strip_tags($raw)));
                $detail = preg_replace('/\s+/', ' ', $detail) ?? $detail;
                if (strlen($detail) > 200) {
                    $detail = substr($detail, 0, 200) . '...';
                }
                $error = "HTTP " . $status . ($detail !== '' ? ": " . $detail : "");
            }
            return [
                'ok' => $ok,
                'status' => $status,
                'body' => $decoded,
                'raw' => $raw,
                'error' => $error,
            ];
        } catch (Throwable $e) {
            return [
                'ok' => false,
                'status' => 0,
                'body' => null,
                'raw' => '',
                'error' => $e->getMessage(),
            ];
        }
    }

    static function RegisterInboundRouting(string $number, string $url) {
        $result = self::RegisterInboundRoutingWithStatus($number, $url);
        return $result['body'];
    }

    /**
     * Evaluates an inbound routing response object from sms.callpipe.com against expected config (#14).
     * Never reports success when callbackUrl, clientSecret (including unset expected secret),
     * dialed number, or upstream carrier routing is missing or mismatched.
     */
    static function EvaluateInboundRoutingStatus($routing, string $expectedNumber, string $expectedWebhookURL, string $expectedSecret): array {
        $configProblems = [];
        $pendingProvisioning = false;
        $pendingMessage = '';

        if (!is_object($routing)) {
            return [
                'ok' => false,
                'pendingProvisioning' => false,
                'problems' => ['Carrier did not return a valid routing status response.'],
                'bannerMood' => 'negative',
                'bannerMessage' => 'Inbound routing check failed for ' . $expectedNumber . ': empty carrier response.',
            ];
        }

        $callbackUrl = (string)($routing->callbackUrl ?? '');
        if ($callbackUrl !== $expectedWebhookURL) {
            $configProblems[] = "Webhook URL mismatch: registered '" . $callbackUrl . "', expected '" . $expectedWebhookURL . "'.";
        }

        if ($expectedSecret === '') {
            $configProblems[] = "Inbound token (acceleratenetworks_inbound_token) is not configured in FusionPBX Default Settings.";
        } else {
            $clientSecret = (string)($routing->clientSecret ?? '');
            if (!hash_equals($expectedSecret, $clientSecret)) {
                $configProblems[] = "Client secret registered with the carrier does not match the acceleratenetworks_inbound_token default setting.";
            }
        }

        $asDialed = (string)($routing->asDialed ?? '');
        if ($asDialed !== $expectedNumber) {
            $configProblems[] = "Number formatting disagreement: carrier has '" . $asDialed . "', expected '" . $expectedNumber . "'.";
        }

        if (empty($routing->registeredUpstream)) {
            $pendingProvisioning = true;
            $desc = trim((string)($routing->upstreamStatusDescription ?? ''));
            $pendingMessage = "Routing is pending provisioning for " . $expectedNumber
                . " (not routed by upstream carrier" . ($desc !== '' ? ": " . $desc : "")
                . "). Check status again within the next 24 hours.";
        }

        $problems = $configProblems;
        if ($pendingProvisioning) {
            $problems[] = $pendingMessage;
        }

        if ($pendingProvisioning && count($configProblems) > 0) {
            // Surface BOTH pending provisioning AND config mismatches so admin does not wait 24h on a broken URL/secret
            return [
                'ok' => false,
                'pendingProvisioning' => true,
                'problems' => $problems,
                'bannerMood' => 'negative',
                'bannerMessage' => $pendingMessage . " Additional configuration issues: " . implode(" ", $configProblems),
            ];
        }

        if ($pendingProvisioning) {
            return [
                'ok' => false,
                'pendingProvisioning' => true,
                'problems' => $problems,
                'bannerMood' => 'negative',
                'bannerMessage' => $pendingMessage,
            ];
        }

        if (count($configProblems) > 0) {
            return [
                'ok' => false,
                'pendingProvisioning' => false,
                'problems' => $problems,
                'bannerMood' => 'negative',
                'bannerMessage' => "Inbound routing for " . $expectedNumber . " has configuration issues: " . implode(" ", $configProblems),
            ];
        }

        return [
            'ok' => true,
            'pendingProvisioning' => false,
            'problems' => [],
            'bannerMood' => 'positive',
            'bannerMessage' => "SMS enabled and inbound routing verified for " . $expectedNumber . ".",
        ];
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
        $client = new GuzzleHttp\Client([
            'timeout' => 15,
            'connect_timeout' => 5,
        ]);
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
