<?php
require_once "root.php";
require_once "resources/require.php";
require_once "resources/check_auth.php";
require_once "resources/header.php";
require_once "resources/paging.php";
require_once __DIR__."/vendor/autoload.php";
require_once __DIR__ . '/src/Canonical.php';
require_once __DIR__ . '/src/WebtextingSecrets.php';

if(!if_group('superadmin')) {
    echo "access denied";
    require "footer.php";
    die();
}

$desiredWebhookURL = "https://".$_SESSION['domain_name']."/app/webtexting/inbound-hook.php?provider=accelerate-networks";
$expectedSecret = (string) WebtextingSecrets::get('acceleratenetworks_inbound_token');

function webtexting_admin_h(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function webtexting_admin_banner(string $text, string $mood = 'positive'): void {
    message::add(webtexting_admin_h($text), $mood);
}

/**
 * Registers inbound routing with sms.callpipe.com and emits an accurate escaped positive/negative
 * FusionPBX banner based on the real upstream HTTP and carrier routing status (#14).
 */
function webtexting_register_and_report_routing(string $canonicalNumber, string $desiredWebhookURL, string $expectedSecret, string $localPrefix = ''): void {
    $regResult = AccelerateNetworks::RegisterInboundRoutingWithStatus($canonicalNumber, $desiredWebhookURL);
    if (!$regResult['ok']) {
        $prefix = $localPrefix !== '' ? $localPrefix . ' However, ' : '';
        webtexting_admin_banner(
            $prefix . "upstream SMS registration failed for " . $canonicalNumber . " (" . ($regResult['error'] ?? 'unknown error') . ").",
            'negative'
        );
        return;
    }

    // Re-query carrier status via GET /client so we never evaluate a mismatched POST response shape
    // or show a false green success banner while carrier routing is pending provisioning.
    try {
        $routingStatus = AccelerateNetworks::GetInboundSMSRouting($canonicalNumber);
    } catch (Throwable $e) {
        $prefix = $localPrefix !== '' ? $localPrefix . ' However, ' : '';
        webtexting_admin_banner(
            $prefix . "inbound webhook registered for " . $canonicalNumber . ", but status verification failed (" . $e->getMessage() . "). Check status again shortly.",
            'negative'
        );
        return;
    }

    $eval = AccelerateNetworks::EvaluateInboundRoutingStatus($routingStatus, $canonicalNumber, $desiredWebhookURL, $expectedSecret);
    if ($eval['ok']) {
        webtexting_admin_banner($eval['bannerMessage'], 'positive');
    } else {
        $prefix = $localPrefix !== '' ? $localPrefix . ' ' : '';
        webtexting_admin_banner($prefix . $eval['bannerMessage'], 'negative');
    }
}

$database = new database;
$fixAction = isset($_POST['fix']) && is_string($_POST['fix']) ? $_POST['fix'] : '';

switch($fixAction) {
    case "inbound_webhook_url":
        $rawInbound = isset($_POST['number']) && is_string($_POST['number']) ? $_POST['number'] : null;
        $inboundNumber = Canonical::wire($rawInbound);
        if (!is_string($inboundNumber) || preg_match('/^1[2-9]\d{2}[2-9]\d{6}$/', $inboundNumber) !== 1) {
            webtexting_admin_banner("Cannot register inbound routing: invalid 11-digit NANP phone number.", 'negative');
            break;
        }
        webtexting_register_and_report_routing($inboundNumber, $desiredWebhookURL, $expectedSecret);
        break;
    case "sms_enable":
        $rawPhone = isset($_POST['phone_number']) && is_string($_POST['phone_number']) ? $_POST['phone_number'] : '';
        $canonicalNumber = Canonical::wire($rawPhone);
        if (!is_string($canonicalNumber) || preg_match('/^1[2-9]\d{2}[2-9]\d{6}$/', $canonicalNumber) !== 1) {
            webtexting_admin_banner("Invalid SMS phone number '" . $rawPhone . "'. Enter a 10 or 11-digit US/Canada number.", 'negative');
            break;
        }
        $extUuid = isset($_POST['extension_uuid']) && is_string($_POST['extension_uuid']) ? $_POST['extension_uuid'] : '';
        $extCheck = $database->select(
            "SELECT extension_uuid FROM v_extensions WHERE extension_uuid = :extension_uuid AND domain_uuid = :domain_uuid LIMIT 1",
            ['extension_uuid' => $extUuid, 'domain_uuid' => $domain_uuid],
            'column'
        );
        if (!$extCheck) {
            webtexting_admin_banner("Invalid extension for this domain.", 'negative');
            break;
        }

        // Cross-extension & cross-domain conflict guard: never let a typo hijack another customer's number upstream
        $conflict = $database->select(
            "SELECT d.extension_uuid, d.domain_uuid, e.extension, dm.domain_name
             FROM webtexting_destinations d
             LEFT JOIN v_extensions e ON e.extension_uuid = d.extension_uuid
             LEFT JOIN v_domains dm ON dm.domain_uuid = d.domain_uuid
             WHERE (d.phone_number = :phone_number OR regexp_replace(d.phone_number, '\D', '', 'g') = :phone_number)
               AND NOT (d.extension_uuid = :extension_uuid AND d.domain_uuid = :domain_uuid)
             LIMIT 1",
            [
                'phone_number' => $canonicalNumber,
                'extension_uuid' => $extUuid,
                'domain_uuid' => $domain_uuid,
            ],
            'row'
        );
        if ($conflict) {
            $ownerExt = (string) ($conflict['extension'] ?? $conflict['extension_uuid'] ?? 'another extension');
            $ownerDomain = (string) ($conflict['domain_name'] ?? $conflict['domain_uuid'] ?? 'another domain');
            webtexting_admin_banner(
                "Phone number " . $canonicalNumber . " is already assigned to extension " . $ownerExt
                . " on " . $ownerDomain . ". Disable SMS on that extension first before reassigning.",
                'negative'
            );
            break;
        }

        $sql = "UPDATE webtexting_destinations SET phone_number = :phone_number WHERE extension_uuid = :extension_uuid AND domain_uuid = :domain_uuid RETURNING *";
        $parameters = [
            'phone_number' => $canonicalNumber,
            'extension_uuid' => $extUuid,
            'domain_uuid' => $domain_uuid,
        ];
        $savedOk = false;
        if ($database->select($sql, $parameters, 'row')) {
            $savedOk = true;
        } else {
            $sql = "INSERT INTO webtexting_destinations (phone_number, extension_uuid, domain_uuid) VALUES (:phone_number, :extension_uuid, :domain_uuid)";
            if ($database->execute($sql, $parameters) !== false) {
                $savedOk = true;
            }
        }
        unset($parameters);

        if (!$savedOk) {
            webtexting_admin_banner("Error saving SMS destination for " . $canonicalNumber . ".", 'negative');
            break;
        }

        // Merged workflow (#14): saving SMS enablement immediately registers & verifies inbound routing.
        webtexting_register_and_report_routing(
            $canonicalNumber,
            $desiredWebhookURL,
            $expectedSecret,
            "Saved SMS destination " . $canonicalNumber . " locally."
        );
        break;
    case "sms_disable":
        $extUuid = isset($_POST['extension_uuid']) && is_string($_POST['extension_uuid']) ? $_POST['extension_uuid'] : '';
        $sql = "DELETE FROM webtexting_destinations WHERE extension_uuid = :extension_uuid AND domain_uuid = :domain_uuid";
        $parameters = [
            'extension_uuid' => $extUuid,
            'domain_uuid' => $domain_uuid,
        ];
        if($database->execute($sql, $parameters) !== false) {
            webtexting_admin_banner("Disabled SMS for extension.");
        } else {
            webtexting_admin_banner("Error disabling SMS.", 'negative');
        }
        unset($parameters);
        break;
    default:
        if($fixAction !== '') {
            webtexting_admin_banner("Unknown action: ".$fixAction, 'negative');
        }
        break;
}

?>
<style type="text/css">
    .error {
        background-color: #fcc;
    }

    .success {
        background-color: #cfc;
    }
</style>
<?php

function fixbutton(array $params, string $label="update"): string {
    $out = "<form method='post'>";
    foreach($params as $k=>$v) {
        $opts = $v;
        if (is_string($v)) {
            $opts = [
                "type" => "hidden",
                "value" => $v,
            ];
        }

        $u = uuid();
        $safeKey = webtexting_admin_h((string)$k);
        $safeType = webtexting_admin_h((string)($opts['type'] ?? 'hidden'));
        $safeVal = webtexting_admin_h((string)($opts['value'] ?? ''));

        if($safeType !== "hidden") {
            $labelText = webtexting_admin_h((string)($opts['label'] ?? $k));
            $out .= "<label for='".$u."'>".$labelText.": ";
        }

        $out .= "<input type='".$safeType."' name='".$safeKey."' value='".$safeVal."' id='".$u."' />";

        if($safeType !== "hidden") {
            $out .= "</label><br />";
        }
    }
    $out .= "<input type='submit' class='btn' value='".webtexting_admin_h($label)."' />";
    $out .= "</form>";
    return $out;
}


echo "<div class='action_bar' id='action_bar'>\n";
echo "	<div class='heading'><b>WebTexting Administration</b></div>\n";
echo "	<div style='clear: both;'></div>\n";
echo "</div>\n";

$sql = "SELECT * FROM v_extensions WHERE domain_uuid = :domain_uuid";
$parameters['domain_uuid'] = $domain_uuid;
$extensions = $database->select($sql, $parameters, 'all') ?: [];
unset($parameters);

$smsenabled_extensions = [];
$sql = "SELECT extension_uuid, phone_number FROM webtexting_destinations WHERE domain_uuid = :domain_uuid";
$parameters['domain_uuid'] = $domain_uuid;
foreach(($database->select($sql, $parameters, 'all') ?: []) as $d) {
    $smsenabled_extensions[$d['extension_uuid']] = $d;
}
unset($parameters);

echo "<table class='table'>\n";
echo "<tr>";
echo "<th>Extension</th>";
echo "<th>SMS-enabled</th>";
echo "<th>Inbound Routing</th>";
echo "</tr>";
foreach($extensions as $extension) {
    $extUuid = (string) ($extension['extension_uuid'] ?? '');
    $isEnabled = isset($smsenabled_extensions[$extUuid]);
    echo "<tr>";
    echo "<td>".webtexting_admin_h((string)($extension['extension'] ?? ''))."</td>";
    $sms_number = (string) ($extension['outbound_caller_id_number'] ?? '');
    if($isEnabled) {
        $sms_number = (string) $smsenabled_extensions[$extUuid]['phone_number'];
        echo "<td class='success'>";
    } else {
        echo "<td>";
    }
    echo fixbutton(
        [
            'fix' => 'sms_enable',
            'extension_uuid' => $extUuid,
            'phone_number' => [
                'type' => 'text',
                'label' => 'SMS Number',
                'value' => $sms_number,
            ],
        ],
        $isEnabled ? "Update & Register SMS" : "Enable & Register SMS"
    );

    if($isEnabled) {
        echo "<br />";
        echo fixbutton(['fix' => 'sms_disable', 'extension_uuid' => $extUuid], "Disable SMS");
    }
    echo "</td>";

    if($isEnabled) {
        $problems = array();
        $normalizedNumber = ltrim($sms_number, '+');
        $isValidNanp11 = (strlen($normalizedNumber) === 11 && preg_match('/^1[2-9]\d{2}[2-9]\d{6}$/', $normalizedNumber) === 1);

        if(!$isValidNanp11) {
            $problems[] = "Stored number '" . $sms_number . "' is not in 11-digit NANP format (1NXXNXXXXXX). Click 'Update & Register SMS' on the left to normalize and register it.";
        } else {
            try {
                $inboundRouting = AccelerateNetworks::GetInboundSMSRouting($normalizedNumber);
                $eval = AccelerateNetworks::EvaluateInboundRoutingStatus($inboundRouting, $normalizedNumber, $desiredWebhookURL, $expectedSecret);
                $problems = $eval['problems'];
            } catch(GuzzleHttp\Exception\ClientException $e) {
                $problems[] = GuzzleHttp\Psr7\Message::toString($e->getResponse());
            } catch(Throwable $e) {
                $problems[] = "Unable to query carrier routing status: " . $e->getMessage();
            }
        }

        if(count($problems) > 0) {
            echo "<td class='error'><ul>";
            foreach($problems as $problem) {
                echo "<li>".webtexting_admin_h($problem)."</li>";
            }
            echo "</ul>";
        } else {
            echo "<td class='success'>Configured &amp; routed<br />";
        }

        if($isValidNanp11) {
            echo fixbutton(['fix' => 'inbound_webhook_url', 'number' => $normalizedNumber], "Re-register / Check Status");
        }
        echo "</td>";
    } else {
        echo "<td>Not routed</td>";
    }

    unset($sms_number);
    echo "</tr>";
}

echo "</table>";

require "footer.php";
