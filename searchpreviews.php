<?php
require_once __DIR__."/vendor/autoload.php";
require_once "root.php";
require_once "resources/require.php";
require_once "resources/check_auth.php";
require_once __DIR__ . "/src/WebtextingContacts.php";
require_once __DIR__ . "/src/ThreadLifecycleHelper.php";

header("Content-Type: application/json");

foreach ($_SESSION['user']['extension'] as $ext) {
    if ($ext['extension_uuid'] == $_GET['extension_uuid']) {
        $extension = $ext;
        break;
    }
}

if (!$extension) {
    http_response_code(400);
    echo json_encode(array("error" => "invalid or unauthorized extension"));
    die();
}

$database = new database;
// get user's number
$sql = "SELECT phone_number FROM webtexting_destinations WHERE domain_uuid = :domain_uuid AND extension_uuid = :extension_uuid";
$parameters['domain_uuid'] = $domain_uuid;
$parameters['extension_uuid'] = $extension['extension_uuid'];
$ownNumber = $database->select($sql, $parameters, 'column');
unset($parameters);
if($ownNumber[0]=='+'){
    $ownNumber = subStr($ownNumber,1);
}
if (!$ownNumber) {
    echo "To use Web Texting purchase the service at <a href='https://acceleratenetworks.com/services/'>https://acceleratenetworks.com/services/</a> then <a href='mailto:https://acceleratenetworks.com/support/'>Contact Support</a>";
    echo "<br> No SMS-enabled number for this extension.";
    include_once "footer.php";
    die();
}

//this is for Contact Search
$query_string = '';
if (isset($_GET['query_string']) && $_GET['query_string'] !== null) {
    $query_string = trim((string) $_GET['query_string']);
}

// Strip non-numeric formatting characters when the query looks like a phone number (#103)
$digits_only = preg_replace('/\D/', '', $query_string);
$is_phone_like = ($query_string !== '' && $digits_only !== '' && preg_match('/^[\d\s\-()+.]+$/', $query_string) === 1);
$search_term = $is_phone_like ? $digits_only : $query_string;

$threadPreviews = [];
$deletedAtByIndex = [];
$usedNumbers = [];
$contacts = [];
$view = ThreadLifecycleHelper::normalizeView($_GET['view'] ?? null);
$visibilityWhere = ThreadLifecycleHelper::buildVisibilityWhereSql($view, 'webtexting_threads');

$sql = "SELECT *
FROM webtexting_threads, v_contacts, v_contact_phones
WHERE webtexting_threads.domain_uuid = :domain_uuid
AND webtexting_threads.local_number = :own_number
AND {$visibilityWhere}
AND webtexting_threads.domain_uuid = v_contacts.domain_uuid
AND v_contact_phones.contact_uuid = v_contacts.contact_uuid
AND (
    webtexting_threads.remote_number = v_contact_phones.phone_number
    OR (
        regexp_replace(webtexting_threads.remote_number, '\D', '', 'g') <> ''
        AND regexp_replace(COALESCE(v_contact_phones.phone_country_code::text, '') || v_contact_phones.phone_number, '\D', '', 'g')
            = regexp_replace(webtexting_threads.remote_number, '\D', '', 'g')
    )
    OR (
        COALESCE(regexp_replace(v_contact_phones.phone_country_code::text, '\D', '', 'g'), '') IN ('', '1')
        AND length(regexp_replace(webtexting_threads.remote_number, '\D', '', 'g')) >= 10
        AND length(regexp_replace(v_contact_phones.phone_number, '\D', '', 'g')) >= 10
        AND right(regexp_replace(v_contact_phones.phone_number, '\D', '', 'g'), 10)
            = right(regexp_replace(webtexting_threads.remote_number, '\D', '', 'g'), 10)
    )
)
AND (
    LOWER(CONCAT(v_contacts.contact_organization , ' ' ,v_contacts.contact_name_given , ' ' , v_contacts.contact_name_middle , 
        ' ' , v_contacts.contact_name_family , ' ' , v_contacts.contact_nickname, ' ', v_contacts.contact_title, ' ', 
        v_contacts.contact_role) ) LIKE LOWER('%'||:query_string||'%')
    OR v_contact_phones.phone_number LIKE '%'||:query_string||'%'
    OR webtexting_threads.remote_number LIKE '%'||:query_string||'%'
    OR (:digits_only <> '' AND (
        regexp_replace(COALESCE(v_contact_phones.phone_country_code::text, '') || v_contact_phones.phone_number, '\D', '', 'g') LIKE '%'||:digits_only||'%'
        OR regexp_replace(v_contact_phones.phone_number, '\D', '', 'g') LIKE '%'||:digits_only||'%'
        OR regexp_replace(webtexting_threads.remote_number, '\D', '', 'g') LIKE '%'||:digits_only||'%'
    ))
);";
$parameters['domain_uuid'] = $domain_uuid;
$parameters['own_number'] = $ownNumber;
$parameters['query_string'] = $search_term;
$parameters['digits_only'] = $is_phone_like ? $digits_only : '';
$solo_conversations = $database->select($sql, $parameters, 'all');
unset($parameters);
$z = 0;
if($solo_conversations){
    foreach ($solo_conversations as $solo) {
        if (!empty($usedNumbers[$solo['remote_number']])) {
            continue;
        }
        $usedNumbers[$solo['remote_number']] = true;
        $threadPreviews[$z]['remoteNumber'] = $solo['remote_number'];
        $threadPreviews[$z]['displayName']= $solo['remote_number'];
        $threadPreviews[$z]['contactEditLink'] = WebtextingContacts::editLink($solo['contact_uuid']);
        $threadPreviews[$z]['threadUUID'] = $solo['thread_uuid'];

        $threadPreviews[$z]['link'] = "thread.php?extension_uuid=".$extension['extension_uuid']."&number=".$solo['remote_number'];
        $threadPreviews[$z]['ownNumber'] = $ownNumber;
        $threadPreviews[$z]['timestamp'] = $solo['last_message'];
        $name_parts = array();
        if ($solo['contact_organization']) {
            $name_parts[] = $solo['contact_organization'];
        }
        if ($solo['contact_title']) {
           $name_parts[] = $solo['contact_title'];
        }
        if ($solo['contact_name_prefix']) {
            $name_parts[] = $solo['contact_name_prefix'];
        }
        if ($solo['contact_name_given']) {
            $name_parts[] = $solo['contact_name_given'];
        }
        if ($solo['contact_name_middle']) {
            $name_parts[] = $solo['contact_name_middle'];
        }
        if ($solo['contact_name_family']) {
            $name_parts[] = $solo['contact_name_family'];
        }
        if ($solo['contact_nickname']) {
            $name_parts[] = $solo['contact_nickname'];
        }
        if ($solo['contact_role']) {
            $name_parts[] = $solo['contact_role'];
        }
        if (sizeof($name_parts) > 0) {
            $threadPreviews[$z]['displayName'] = implode(" ", $name_parts);
            $contacts[$solo['remote_number']] = $threadPreviews[$z]['displayName'] ;
        }
        $threadPreviews[$z]['archived'] = !empty($solo['archived_at']);
        $deletedAtByIndex[$z] = !empty($solo['deleted_at']) ? $solo['deleted_at'] : null;
        $z++;
    }
}


//this is for group search
//TODO add group member contact names to member array
$sql = "SELECT * 
from webtexting_groups,webtexting_threads
where webtexting_groups.domain_uuid = :domain_uuid
	AND  webtexting_threads.domain_uuid = :domain_uuid
    AND webtexting_threads.domain_uuid = webtexting_groups.domain_uuid
	AND extension_uuid = :extension_uuid
	AND webtexting_threads.local_number = :own_number
	AND {$visibilityWhere}
	AND webtexting_threads.group_uuid = webtexting_groups.group_uuid
	AND LOWER(webtexting_groups.name)  LIKE  LOWER('%'||:query_string||'%' ) ";
$parameters['extension_uuid'] = $extension['extension_uuid'];
$parameters['domain_uuid'] = $domain_uuid;
$parameters['own_number'] = $ownNumber;
$parameters['query_string'] = $search_term;

$groups = $database->select($sql, $parameters, 'all');
unset($parameters);

if($groups){
    foreach ($groups as $group) {
        $threadPreviews[$z]['groupUUID'] = $group['group_uuid'];
        $threadPreviews[$z]['groupMembers'] = $group['members']; 
        $threadPreviews[$z]['threadUUID'] = $group['thread_uuid'];

        if ($group['name'] != null) {
            $display_name = $group['name'];
        } else {
            $display_name = $group['members'];
        }
        $group_members = explode(",",$group['members']);
        $threadPreviews[$z]['groupMembers'] = explode(",",$group['members']);
        $member_index =0;
        foreach( $group_members as $member ){
            if($contacts[$member] != null){ //we already got the contact name for most numbers might as well cut back on queries
                $threadPreviews[$z]['groupMembers'][$member_index] = $contacts[$member];
            }
            else if($member == $ownNumber){
                $threadPreviews[$z]['groupMembers'][$member_index] = 'Me';
            }
            else{
                $sql = "SELECT v_contacts.contact_uuid, v_contacts.contact_organization, v_contacts.contact_name_given, v_contacts.contact_name_middle, v_contacts.contact_name_family, v_contacts.contact_nickname, v_contacts.contact_title, v_contacts.contact_role FROM v_contact_phones, v_contacts WHERE v_contact_phones.domain_uuid = :domain_uuid AND v_contacts.contact_uuid = v_contact_phones.contact_uuid AND (v_contact_phones.phone_number = :number OR regexp_replace(COALESCE(v_contact_phones.phone_country_code::text, '') || v_contact_phones.phone_number, '\D', '', 'g') = regexp_replace(:number, '\D', '', 'g') OR (length(regexp_replace(:number, '\D', '', 'g')) >= 10 AND length(regexp_replace(v_contact_phones.phone_number, '\D', '', 'g')) >= 10 AND right(regexp_replace(v_contact_phones.phone_number, '\D', '', 'g'), 10) = right(regexp_replace(:number, '\D', '', 'g'), 10))) LIMIT 1;";
                $parameters['number'] = $member;
                $parameters['domain_uuid'] = $domain_uuid;
                $contact = $database->select($sql, $parameters, 'row');
                unset($parameters);

                if ($contact) {
                    $name_parts = array();
                    if ($contact['contact_organization']) {
                        $name_parts[] = $contact['contact_organization'];
                    }
                    if ($contact['contact_title']) {
                        $name_parts[] = $contact['contact_title'];
                    }
                    if ($contact['contact_name_prefix']) {
                        $name_parts[] = $contact['contact_name_prefix'];
                    }
                    if ($contact['contact_name_given']) {
                        $name_parts[] = $contact['contact_name_given'];
                    }
                    if ($contact['contact_name_middle']) {
                        $name_parts[] = $contact['contact_name_middle'];
                    }
                    if ($contact['contact_name_family']) {
                        $name_parts[] = $contact['contact_name_family'];
                    }
                    if ($contact['contact_nickname']) {
                        $name_parts[] = $contact['contact_nickname'];
                    }
                    if ($contact['contact_role']) {
                        $name_parts[] = $contact['contact_role'];
                    }
                    if (sizeof($name_parts) > 0) {
                        $threadPreviews[$z]['groupMembers'][$member_index] = implode(" ", $name_parts);
                    }
                }
                else{
                    $threadPreviews[$z]['groupMembers'][$member_index] = $member;
                }    
            }
            $member_index++;        
        } 
        $threadPreviews[$z]['link'] = "thread.php?extension_uuid=".$extension['extension_uuid']."&group=".$group['group_uuid'];
        $threadPreviews[$z]['ownNumber'] = $ownNumber;
        $threadPreviews[$z]['timestamp'] = $group['last_message'];
        $threadPreviews[$z]['displayName'] = $display_name;
        $threadPreviews[$z]['archived'] = !empty($group['archived_at']);
        $deletedAtByIndex[$z] = !empty($group['deleted_at']) ? $group['deleted_at'] : null;
        $z++;
    }
}
// Also include matching non-contact threads (skipping numbers already returned above)
$sql = "SELECT *
    FROM webtexting_threads
    WHERE webtexting_threads.domain_uuid = :domain_uuid
    AND webtexting_threads.local_number = :own_number
    AND {$visibilityWhere}
    AND webtexting_threads.group_uuid IS NULL
    AND (
        webtexting_threads.remote_number LIKE LOWER('%'||:query_string||'%')
        OR (:digits_only <> '' AND regexp_replace(webtexting_threads.remote_number, '\D', '', 'g') LIKE '%'||:digits_only||'%')
    );";
$parameters['domain_uuid'] = $domain_uuid;
$parameters['own_number'] = $ownNumber;
$parameters['query_string'] = $search_term;
$parameters['digits_only'] = $is_phone_like ? $digits_only : '';
$local_to_remote_conversations = $database->select($sql, $parameters, 'all');
unset($parameters);
if ($local_to_remote_conversations) {
    foreach ($local_to_remote_conversations as $local_to_remote) {
        if (!empty($usedNumbers[$local_to_remote['remote_number']])) {
            continue;
        }
        $usedNumbers[$local_to_remote['remote_number']] = true;
        $threadPreviews[$z]['remoteNumber'] = $local_to_remote['remote_number'];
        $threadPreviews[$z]['displayName'] = $local_to_remote['remote_number'];
        $threadPreviews[$z]['threadUUID'] = $local_to_remote['thread_uuid'];

        $threadPreviews[$z]['contactEditLink'] = WebtextingContacts::editLink($local_to_remote['contact_uuid'] ?? null);
        $threadPreviews[$z]['link'] = "thread.php?extension_uuid=".$extension['extension_uuid']."&number=".$local_to_remote['remote_number'];
        $threadPreviews[$z]['ownNumber'] = $ownNumber;
        $threadPreviews[$z]['timestamp'] = $local_to_remote['last_message'];
        $threadPreviews[$z]['archived'] = !empty($local_to_remote['archived_at']);
        $deletedAtByIndex[$z] = !empty($local_to_remote['deleted_at']) ? $local_to_remote['deleted_at'] : null;
        $z++;
    }
}


//this is where we fetch and attach the bodyPreviews
//we could modify this to provide our initial unread message count as well
$z=0;
foreach($threadPreviews as $preview){
    $deletedAt = $deletedAtByIndex[$z] ?? null;
    $sql = "SELECT * FROM webtexting_messages WHERE extension_uuid = :extension_uuid AND domain_uuid = :domain_uuid AND ";
    if (!empty($preview['groupUUID'])) {
        $sql .= "group_uuid = :group_uuid";
        $parameters['group_uuid'] = $preview['groupUUID'];
    } else {
        $sql .= "(from_number = :number OR to_number = :number) AND group_uuid IS NULL";
        $parameters['number'] = $preview['remoteNumber'];
    }
    if ($deletedAt !== null) {
        $sql .= " AND start_stamp > (:deleted_at::timestamptz)::timestamp";
        $parameters['deleted_at'] = $deletedAt;
    }
    $sql .= " ORDER BY start_stamp DESC LIMIT 1";
    $parameters['extension_uuid'] = $extension['extension_uuid'];
    $parameters['domain_uuid'] = $domain_uuid;
    $last_message = $database->select($sql, $parameters, 'all');
    unset($parameters);
    if (!empty($last_message) && isset($last_message[0])) {
        if ($last_message[0]['content_type'] == 'message/cpim') {
            $threadPreviews[$z]['bodyPreview'] = 'MMS Message.';
        } else {
            $threadPreviews[$z]['bodyPreview'] = $last_message[0]['message'];
        }
    } else {
        $threadPreviews[$z]['bodyPreview'] = '';
    }
    $last_message = false;
    //this is where we find out when the user last accessed each thread
    //If they've opened a thread before they have a thread_uuid 
    //else they haven't and we don't need to calculate unreads
    if(!empty($threadPreviews[$z]['threadUUID'])){
        
        $sql = "SELECT timestamp from webtexting_threads_last_seen WHERE extension_uuid = :extension_uuid AND domain_uuid = :domain_uuid AND thread_uuid = :thread_uuid;";
        $parameters['extension_uuid'] = $extension['extension_uuid'];
        $parameters['domain_uuid'] = $domain_uuid;
        $parameters['thread_uuid'] = $threadPreviews[$z]['threadUUID'];
        $last_seen_stamp = $database->select($sql, $parameters, 'row');
        unset($parameters);

        if(!empty($last_seen_stamp['timestamp'])){
            //here is where we would want to prepare and execute the count since last seen query
            $sql = "SELECT COUNT(*) from webtexting_messages WHERE extension_uuid = :extension_uuid AND domain_uuid = :domain_uuid AND
            (start_stamp BETWEEN :last_seen_stamp AND NOW()) AND ";
            if ($deletedAt !== null) {
                $sql .= "start_stamp > (:deleted_at::timestamptz)::timestamp AND ";
                $parameters['deleted_at'] = $deletedAt;
            }
            if (!empty($preview['groupUUID'])) {
                $sql .= "group_uuid = :group_uuid AND (to_number = :own_number AND NOT (from_number = to_number));";
                $parameters['own_number'] = $ownNumber;
                $parameters['group_uuid'] = $preview['groupUUID'];
            } else {
                $sql .= "(to_number = :own_number AND  from_number = :remote_number AND group_uuid IS NULL)";
                $parameters['own_number'] = $ownNumber;
                $parameters['remote_number'] = $preview['remoteNumber'];
            }
            $parameters['extension_uuid'] = $extension['extension_uuid'];
            $parameters['domain_uuid'] = $domain_uuid;
            $parameters['last_seen_stamp'] = $last_seen_stamp['timestamp'];
            $count_since_last_seen = $database->select($sql, $parameters, 'row');
            unset($parameters);

            if(!empty($count_since_last_seen['count'])){
                $threadPreviews[$z]['newMessages'] = $count_since_last_seen['count'];
            }
            $count_since_last_seen = 0;
        }
        $last_seen_stamp = false;
        
    }
    

    
    $z++;
}
echo(json_encode($threadPreviews));
return json_encode($threadPreviews);
//This handles group and contact search jsut need to add number search
