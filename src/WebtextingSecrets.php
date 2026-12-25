<?php
/*
 * Credentials for the Accelerate Networks SMS API and the MMS bucket.
 *
 * Read from FusionPBX default settings once per request and kept in memory only. They used to be copied
 * into $_SESSION, which wrote them into the session file of every user who sent a text and exposed them to
 * anything that printed the session. Loading also removes those old session copies.
 *
 * The API access token (shared by all users) is cached in TOKEN_CACHE, readable only by the web server user.
 * Clearing /var/cache/fusionpbx just forces a new login.
 */
final class WebtextingSecrets
{
    private const SETTINGS = [
        'auth_email', 'auth_secret',
        'mms_bucket', 'mms_bucket_endpoint', 'aws_access_key_id', 'aws_secret_key',
        'acceleratenetworks_inbound_token', 'webtexting_sync_token',
    ];
    private const TOKEN_CACHE = '/var/cache/fusionpbx/webtexting-api-token.json';

    private static $values = null;

    public static function get(string $name): string
    {
        if (self::$values === null) {
            self::load();
        }
        return self::$values[$name] ?? '';
    }

    private static function load(): void
    {
        self::$values = [];
        // The inbound token exists in both the 'sms' and 'webtexting' categories; 'webtexting' rows sort last and win.
        $sql = "select default_setting_subcategory, default_setting_value from v_default_settings ";
        $sql .= "where default_setting_category in ('webtexting', 'sms') ";
        $sql .= "and default_setting_subcategory in ('" . implode("', '", self::SETTINGS) . "') ";
        $sql .= "and default_setting_enabled::text = 'true' ";
        $sql .= "order by (default_setting_category = 'webtexting') asc";
        $rows = (new database)->select($sql, null, 'all');
        foreach (is_array($rows) ? $rows : [] as $row) {
            self::$values[$row['default_setting_subcategory']] = (string)$row['default_setting_value'];
        }
        // remove the copies the old code left in this user's session
        if (session_status() === PHP_SESSION_ACTIVE && isset($_SESSION['webtexting'])) {
            unset($_SESSION['webtexting']);
        }
    }

    /** The cached API token as ['access' => ..., 'refresh' => ..., 'expires' => unix time], or null. */
    public static function readToken(): ?array
    {
        $raw = @file_get_contents(self::TOKEN_CACHE);
        $token = $raw ? json_decode($raw, true) : null;
        return is_array($token) && !empty($token['access']) ? $token : null;
    }

    public static function writeToken(string $access, string $refresh, int $expires): void
    {
        $tmp = self::TOKEN_CACHE . '.' . getmypid();
        $umask = umask(0077);
        $written = @file_put_contents($tmp, json_encode(['access' => $access, 'refresh' => $refresh, 'expires' => $expires]));
        umask($umask);
        if ($written === false || !@rename($tmp, self::TOKEN_CACHE)) {
            @unlink($tmp);
            error_log('webtexting: failed to write API token cache ' . self::TOKEN_CACHE);
        }
    }
}
