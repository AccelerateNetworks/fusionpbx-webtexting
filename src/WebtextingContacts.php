<?php
/*
 * Links into the FusionPBX Contacts app. FusionPBX 5.6 moved it from app/contacts to core/contacts,
 * so use whichever this install has.
 */
final class WebtextingContacts
{
    /** contact_edit.php for an existing contact, or for a new one when $contact_uuid is empty. */
    public static function editLink(?string $contact_uuid = null): string
    {
        static $dir = null;
        if ($dir === null) {
            $dir = is_dir(dirname(__DIR__, 3) . '/core/contacts') ? '/core/contacts' : '/app/contacts';
        }
        return $dir . '/contact_edit.php' . (empty($contact_uuid) ? '' : '?id=' . urlencode($contact_uuid));
    }
}
