<?php
declare(strict_types=1);

require_once __DIR__ . '/Canonical.php';
require_once __DIR__ . '/ThreadLifecycleHelper.php';

/**
 * Pure helper routines and HTML renderer for the FusionPBX Web Texting dashboard widget (#49),
 * plus shared unread-message watermark SQL used by both the dashboard widget and loadpreviews.php.
 */
class DashboardHelper
{
    public const UNSEEN_THREAD_WINDOW_DAYS = 7;
    public const MAX_UNREAD_LOOKBACK_DAYS = 90;

    /**
     * Extract unique extensions assigned to the logged-in user from the session.
     * Does NOT filter on user_context (which can differ from domain_name on custom contexts);
     * tenant isolation is enforced by joining against webtexting_destinations.domain_uuid.
     *
     * @param mixed $sessionExtensions Usually $_SESSION['user']['extension'] ?? null
     * @return array<int, array{extension_uuid: string, user: string, description: string}>
     */
    public static function assignedExtensions($sessionExtensions): array
    {
        if (!is_array($sessionExtensions)) {
            return [];
        }
        $seen = [];
        $result = [];
        foreach ($sessionExtensions as $ext) {
            if (!is_array($ext)) {
                continue;
            }
            $uuid = isset($ext['extension_uuid']) && is_string($ext['extension_uuid']) ? trim($ext['extension_uuid']) : '';
            if ($uuid === '' || isset($seen[$uuid])) {
                continue;
            }
            $seen[$uuid] = true;
            $result[] = [
                'extension_uuid' => $uuid,
                'user' => isset($ext['user']) && is_string($ext['user']) ? $ext['user'] : '',
                'description' => isset($ext['description']) && is_string($ext['description']) ? $ext['description'] : '',
            ];
        }
        return $result;
    }

    /**
     * Normalize a stored webtexting_destinations.phone_number for matching against
     * webtexting_threads.local_number (canonicalizes NANP and always strips leading '+',
     * matching loadpreviews.php even for international numbers like +447700900123).
     */
    public static function normalizeDestinationNumber(string $raw): string
    {
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }
        $canonical = Canonical::wire($trimmed);
        return ltrim($canonical !== null ? $canonical : $trimmed, '+');
    }

    /**
     * Format a 10/11-digit NANP phone number as "(NXX) NXX-XXXX" for compact dashboard display,
     * preserving short codes and non-NANP strings verbatim.
     */
    public static function formatPhoneDisplay(string $raw): string
    {
        $digits = preg_replace('/\D+/', '', $raw);
        if (is_string($digits)) {
            if (strlen($digits) === 11 && $digits[0] === '1') {
                $digits = substr($digits, 1);
            }
            if (strlen($digits) === 10 && preg_match('/^[2-9]\d{2}[2-9]\d{6}$/', $digits)) {
                return sprintf('(%s) %s-%s', substr($digits, 0, 3), substr($digits, 3, 3), substr($digits, 6, 4));
            }
        }
        return trim($raw);
    }

    /**
     * Choose the primary one-click target URL for the dashboard widget title/badge:
     * - If the user has exactly 1 SMS-enabled extension, go directly to its threadlist
     * - If the user has multiple extensions and exactly 1 has unread texts, deep-link straight to it
     * - Otherwise go to /app/webtexting/index.php
     *
     * @param array<int, array{extension_uuid: string, unread?: int|null}> $smsExtensions
     */
    public static function primaryTargetUrl(string $projectPath, array $smsExtensions): string
    {
        $base = rtrim($projectPath, '/');
        if (count($smsExtensions) === 1 && !empty($smsExtensions[0]['extension_uuid'])) {
            return $base . '/app/webtexting/threadlist.php?extension_uuid=' . rawurlencode($smsExtensions[0]['extension_uuid']);
        }
        $withUnread = [];
        foreach ($smsExtensions as $ext) {
            if (isset($ext['unread']) && is_int($ext['unread']) && $ext['unread'] > 0 && !empty($ext['extension_uuid'])) {
                $withUnread[] = $ext['extension_uuid'];
            }
        }
        if (count($withUnread) === 1) {
            return $base . '/app/webtexting/threadlist.php?extension_uuid=' . rawurlencode($withUnread[0]);
        }
        return $base . '/app/webtexting/index.php';
    }

    /**
     * Shared parameterized PostgreSQL query that counts unread incoming messages across one
     * SMS-enabled extension's active (non-archived, non-soft-deleted) threads.
     *
     * Unread watermark per thread = GREATEST(
     *   COALESCE(MAX(last_seen.timestamp)::timestamp, (NOW() - 7 days)::timestamp),
     *   COALESCE(MAX(outgoing.start_stamp), (NOW() - 90 days)::timestamp),
     *   COALESCE(t.deleted_at::timestamp, (NOW() - 90 days)::timestamp),
     *   (NOW() - 90 days)::timestamp
     * )
     *
     * So replying from mobile/email/web clears unread immediately, opening in web clears unread,
     * soft-deleting clears unread, brand-new never-seen texts surface immediately for 7 days,
     * duplicate thread/last_seen rows cannot double-count (COUNT(DISTINCT ...)), and the 90-day
     * floor keeps the scan bounded.
     *
     * Placeholders: :domain_uuid, :extension_uuid, :local_number
     */
    public static function buildUnreadCountSql(): string
    {
        $visibility = ThreadLifecycleHelper::buildVisibilityWhereSql('active', 't');
        $unseenDays = self::UNSEEN_THREAD_WINDOW_DAYS;
        $floorDays = self::MAX_UNREAD_LOOKBACK_DAYS;

        return "SELECT COUNT(DISTINCT m.message_uuid) AS unread_count
FROM webtexting_threads t
LEFT JOIN (
    SELECT thread_uuid, MAX(timestamp) AS last_seen
    FROM webtexting_threads_last_seen
    WHERE domain_uuid = :domain_uuid
      AND extension_uuid = :extension_uuid
    GROUP BY thread_uuid
) ls ON ls.thread_uuid = t.thread_uuid
LEFT JOIN LATERAL (
    SELECT MAX(o.start_stamp) AS last_outgoing
    FROM webtexting_messages o
    WHERE o.domain_uuid = :domain_uuid
      AND o.extension_uuid = :extension_uuid
      AND o.direction = 'outgoing'
      AND o.start_stamp >= (NOW() - INTERVAL '{$floorDays} days')::timestamp
      AND (
           (t.group_uuid IS NOT NULL AND o.group_uuid = t.group_uuid)
        OR (t.group_uuid IS NULL AND o.group_uuid IS NULL AND o.from_number = :local_number AND o.to_number = t.remote_number)
      )
) lo ON TRUE
INNER JOIN webtexting_messages m
  ON m.domain_uuid = :domain_uuid
 AND m.extension_uuid = :extension_uuid
 AND m.direction = 'incoming'
 AND m.start_stamp >= (NOW() - INTERVAL '{$floorDays} days')::timestamp
 AND m.start_stamp <= NOW()::timestamp
 AND (
      (t.group_uuid IS NOT NULL AND m.group_uuid = t.group_uuid AND m.to_number = :local_number AND m.from_number <> m.to_number)
   OR (t.group_uuid IS NULL AND m.group_uuid IS NULL AND m.to_number = :local_number AND m.from_number = t.remote_number)
 )
 AND m.start_stamp > GREATEST(
      COALESCE(ls.last_seen::timestamp, (NOW() - INTERVAL '{$unseenDays} days')::timestamp),
      COALESCE(lo.last_outgoing, (NOW() - INTERVAL '{$floorDays} days')::timestamp),
      COALESCE(t.deleted_at::timestamp, (NOW() - INTERVAL '{$floorDays} days')::timestamp),
      (NOW() - INTERVAL '{$floorDays} days')::timestamp
 )
WHERE t.domain_uuid = :domain_uuid
  AND t.local_number = :local_number
  AND {$visibility}";
    }

    /**
     * Per-thread unread count SQL sharing the exact same watermark rule as buildUnreadCountSql()
     * so loadpreviews.php thread badges always agree with the FusionPBX dashboard badge.
     *
     * Placeholders:
     *   - always: :domain_uuid, :extension_uuid, :thread_uuid, :own_number
     *   - group:  :group_uuid
     *   - 1:1:    :remote_number
     *   - if $hasDeletedAt: :deleted_at
     */
    public static function buildThreadUnreadSql(bool $isGroup, bool $hasDeletedAt): string
    {
        $unseenDays = self::UNSEEN_THREAD_WINDOW_DAYS;
        $floorDays = self::MAX_UNREAD_LOOKBACK_DAYS;

        $inMatch = $isGroup
            ? "m.group_uuid = :group_uuid AND m.to_number = :own_number AND m.from_number <> m.to_number"
            : "m.group_uuid IS NULL AND m.to_number = :own_number AND m.from_number = :remote_number";
        $outMatch = $isGroup
            ? "o.group_uuid = :group_uuid"
            : "o.group_uuid IS NULL AND o.from_number = :own_number AND o.to_number = :remote_number";
        $deletedExpr = $hasDeletedAt
            ? "(:deleted_at::timestamptz)::timestamp"
            : "(NOW() - INTERVAL '{$floorDays} days')::timestamp";

        return "SELECT COUNT(DISTINCT m.message_uuid) AS count
FROM webtexting_messages m
WHERE m.domain_uuid = :domain_uuid
  AND m.extension_uuid = :extension_uuid
  AND m.direction = 'incoming'
  AND m.start_stamp >= (NOW() - INTERVAL '{$floorDays} days')::timestamp
  AND m.start_stamp <= NOW()::timestamp
  AND ({$inMatch})
  AND m.start_stamp > GREATEST(
      COALESCE(
          (SELECT MAX(ls.timestamp)::timestamp
           FROM webtexting_threads_last_seen ls
           WHERE ls.domain_uuid = :domain_uuid
             AND ls.extension_uuid = :extension_uuid
             AND ls.thread_uuid = :thread_uuid),
          (NOW() - INTERVAL '{$unseenDays} days')::timestamp
      ),
      COALESCE(
          (SELECT MAX(o.start_stamp)
           FROM webtexting_messages o
           WHERE o.domain_uuid = :domain_uuid
             AND o.extension_uuid = :extension_uuid
             AND o.direction = 'outgoing'
             AND o.start_stamp >= (NOW() - INTERVAL '{$floorDays} days')::timestamp
             AND ({$outMatch})),
          (NOW() - INTERVAL '{$floorDays} days')::timestamp
      ),
      {$deletedExpr},
      (NOW() - INTERVAL '{$floorDays} days')::timestamp
  )";
    }

    /**
     * Validate a CSS hex color (#RGB, #RGBA, #RRGGBB, #RRGGBBAA), rejecting trailing newlines,
     * invalid lengths (like #12345), non-strings, and injection payloads.
     *
     * @param mixed $raw
     */
    public static function sanitizeHexColor($raw, string $default): string
    {
        if (!is_string($raw)) {
            return $default;
        }
        if (preg_match('/[\r\n\0]/', $raw)) {
            return $default;
        }
        $trimmed = trim($raw);
        if (preg_match('/\A#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})\z/', $trimmed)) {
            return $trimmed;
        }
        return $default;
    }

    /**
     * Normalize a FontAwesome icon class so core FusionPBX `.hud_stat .fas` selectors always match.
     */
    public static function normalizeIconClass(string $raw): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_\-\s]/', '', $raw);
        $tokens = array_values(array_filter(preg_split('/\s+/', trim((string)$clean)) ?: []));
        if (empty($tokens)) {
            return 'fas fa-comments';
        }
        if (!in_array('fas', $tokens, true)) {
            array_unshift($tokens, 'fas');
        }
        return implode(' ', $tokens);
    }

    /**
     * Render the complete FusionPBX HUD widget HTML cleanly with strict escaping.
     *
     * @param array<string, mixed> $view
     */
    public static function renderWidget(array $view): string
    {
        $esc = static function (string $val): string {
            if (function_exists('escape')) {
                return (string)escape($val);
            }
            return htmlspecialchars($val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        };

        $label = (string)($view['label'] ?? 'Web Texting');
        $iconClass = self::normalizeIconClass((string)($view['icon'] ?? 'fa-comments'));
        $chartType = (string)($view['chart_type'] ?? 'icon');
        $detailsState = (string)($view['details_state'] ?? 'hidden');
        $numBg = self::sanitizeHexColor($view['number_background_color'] ?? null, '#0292ff');
        $numFg = self::sanitizeHexColor($view['number_text_color'] ?? null, '#ffffff');
        $primaryUrl = (string)($view['primary_url'] ?? '/app/webtexting/index.php');
        $hasError = !empty($view['has_error']);
        $totalUnread = isset($view['total_unread']) ? max(0, (int)$view['total_unread']) : 0;
        $badgeText = $hasError ? '–' : (string)$totalUnread;
        $extensions = is_array($view['extensions'] ?? null) ? $view['extensions'] : [];
        $mainColor = self::sanitizeHexColor($view['chart_main_color'] ?? null, '#0292ff');
        $subColor = self::sanitizeHexColor($view['chart_sub_color'] ?? null, '#d4d4d4');
        $borderColor = is_string($view['chart_border_color'] ?? null) ? $view['chart_border_color'] : '';
        $borderWidth = is_string($view['chart_border_width'] ?? null) || is_numeric($view['chart_border_width'] ?? null)
            ? (string)$view['chart_border_width']
            : '0';

        $out = "<div class='hud_box'>\n";
        $toggleAttr = $detailsState === 'disabled'
            ? ''
            : " onclick=\"$('#hud_webtexting_details').slideToggle('fast');\"";
        $out .= "	<div class='hud_content'{$toggleAttr}>\n";
        $out .= "		<span class='hud_title'><a href='" . $esc($primaryUrl) . "' onclick=\"event.stopPropagation();\">" . $esc($label) . "</a></span>\n";

        if ($chartType === 'doughnut') {
            $chartId = 'webtexting_new_messages_chart';
            $out .= "		<div class='hud_chart'><canvas id='{$chartId}'></canvas></div>\n";
            $out .= "		<script>\n";
            $out .= "			if (typeof Chart !== 'undefined' && document.getElementById('{$chartId}')) {\n";
            $out .= "				window.webtexting_new_messages_chart = new Chart(\n";
            $out .= "					document.getElementById('{$chartId}').getContext('2d'),\n";
            $out .= "					{\n";
            $out .= "						type: 'doughnut',\n";
            $out .= "						data: {\n";
            $out .= "							datasets: [{\n";
            $out .= "								data: [" . ($hasError ? 0 : $totalUnread) . ", 0.00001],\n";
            $out .= "								backgroundColor: [" . json_encode($mainColor) . ", " . json_encode($subColor) . "],\n";
            $out .= "								borderColor: " . json_encode($borderColor) . ",\n";
            $out .= "								borderWidth: " . json_encode($borderWidth) . ",\n";
            $out .= "							}]\n";
            $out .= "						},\n";
            $out .= "						options: { plugins: { chart_number: { text: " . json_encode($badgeText) . " } } },\n";
            $out .= "						plugins: [{\n";
            $out .= "							id: 'chart_number',\n";
            $out .= "							beforeDraw(chart, args, options) {\n";
            $out .= "								const {ctx, chartArea: {top, width, height}} = chart;\n";
            $out .= "								ctx.font = (typeof chart_text_size !== 'undefined' ? chart_text_size : '20px') + ' ' + (typeof chart_text_font !== 'undefined' ? chart_text_font : 'sans-serif');\n";
            $out .= "								ctx.textBaseline = 'middle';\n";
            $out .= "								ctx.textAlign = 'center';\n";
            $out .= "								ctx.fillStyle = " . json_encode($numFg) . ";\n";
            $out .= "								ctx.fillText(options.text, width / 2, top + (height / 2));\n";
            $out .= "								ctx.save();\n";
            $out .= "							}\n";
            $out .= "						}]\n";
            $out .= "					}\n";
            $out .= "				);\n";
            $out .= "			}\n";
            $out .= "		</script>\n";
        } elseif ($chartType === 'number') {
            $out .= "		<span class='hud_stat'><a href='" . $esc($primaryUrl) . "' onclick=\"event.stopPropagation();\" style='color: inherit; text-decoration: none;'>" . $esc($badgeText) . "</a></span>\n";
        } else {
            // Native FusionPBX icon mode: `<span class='hud_stat'><i class="fas ..."></i></span>`
            $out .= "		<a href='" . $esc($primaryUrl) . "' onclick=\"event.stopPropagation();\" style='position: relative; display: inline-block; color: inherit; text-decoration: none;' title='Open Web Texting'>\n";
            $out .= "			<span class='hud_stat'><i class=\"" . $esc($iconClass) . "\"></i></span>\n";
            $out .= "			<span style=\"background-color: " . $esc($numBg) . "; color: " . $esc($numFg) . "; font-size: 12px; font-weight: bold; text-align: center; position: absolute; top: 23px; left: 24.5px; padding: 2px 7px 1px 7px; border-radius: 10px; white-space: nowrap;\">" . $esc($badgeText) . "</span>\n";
            $out .= "		</a>\n";
        }

        $out .= "	</div>\n";

        if ($detailsState !== 'disabled') {
            $out .= "	<div class='hud_details hud_box' id='hud_webtexting_details'>\n";
            if (!empty($extensions)) {
                $out .= "		<table class='tr_hover' cellpadding='2' cellspacing='0' border='0' width='100%'>\n";
                $out .= "			<tr>\n";
                $out .= "				<th class='hud_heading' width='18%'>Extension</th>\n";
                $out .= "				<th class='hud_heading' width='32%'>Phone Number</th>\n";
                $out .= "				<th class='hud_heading' width='22%' style='text-align: center;'>New</th>\n";
                $out .= "				<th class='hud_heading' width='28%' style='text-align: right;'>Action</th>\n";
                $out .= "			</tr>\n";

                $rowStyle = [0 => 'row_style0', 1 => 'row_style1'];
                $c = 0;
                foreach ($extensions as $item) {
                    $href = $esc((string)($item['url'] ?? $primaryUrl));
                    $user = $esc((string)($item['user'] ?? ''));
                    $phone = $esc((string)($item['phone_display'] ?? ''));
                    $desc = $esc((string)($item['description'] ?? ''));
                    $unreadCell = !empty($item['unread_error']) ? '–' : (string)max(0, (int)($item['unread'] ?? 0));
                    $out .= "			<tr href='" . $href . "' style='cursor: pointer;' title='" . $desc . "'>\n";
                    $out .= "				<td class='" . $rowStyle[$c] . " hud_text'><a href='" . $href . "'>" . $user . "</a></td>\n";
                    $out .= "				<td class='" . $rowStyle[$c] . " hud_text'><a href='" . $href . "'>" . $phone . "</a></td>\n";
                    $out .= "				<td class='" . $rowStyle[$c] . " hud_text' style='text-align: center;'>" . $esc($unreadCell) . "</td>\n";
                    $out .= "				<td class='" . $rowStyle[$c] . " hud_text' style='text-align: right;'><a class='btn btn-default btn-xs' href='" . $href . "'>Open</a></td>\n";
                    $out .= "			</tr>\n";
                    $c = $c ? 0 : 1;
                }
                $out .= "		</table>\n";
            } elseif ($hasError) {
                $out .= "		<div class='hud_text' style='padding: 8px;'>Unable to load Web Texting status right now. <a href='" . $esc($primaryUrl) . "'>Open Web Texting</a></div>\n";
            } else {
                $out .= "		<div class='hud_text' style='padding: 8px;'>No SMS-enabled extensions assigned to your user. Contact <a href='mailto:support@acceleratenetworks.com'>support@acceleratenetworks.com</a> or call <a href='tel:+12068588757'>(206) 858-8757</a> to get started.</div>\n";
            }
            $out .= "	</div>\n";
            $out .= "	<span class='hud_expander' onclick=\"$('#hud_webtexting_details').slideToggle('fast');\"><span class='fas fa-ellipsis-h'></span></span>\n";
        }

        $out .= "</div>\n";
        return $out;
    }
}
