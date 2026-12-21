<?php

if (!defined("_PS_VERSION_")) {
    exit;
}

/**
 * From 1.1.7, every admin action checks the employee's permissions on the "PostNord Shipments" tab.
 *
 * Gives view, add and edit on the tab to the profiles that could already use the module:
 * - view on the module itself: PrestaShop only runs the module's back office hooks (the order page buttons and the
 *   bulk action) for these profiles
 * - view on the tab: the shipment list and its edit links
 * Other profiles get nothing.
 *
 * Also deletes the hidden AdminVGPostnordBookingController tab, which PrestaShop created from an old route and nothing
 * uses.
 *
 * Also names the tab in each language where it still has the name "Postnord Shipments" that PrestaShop saved at
 * install for every language: the translated name, or "PostNord Shipments" in a language without one. A name the
 * merchant has changed is kept. The tab gets the wording PrestaShop uses to name it in languages added later.
 *
 * @noinspection PhpUnused
 */
function upgrade_module_1_1_7(Vg_postnord $module): bool
{
    $db = Db::getInstance();
    $prefix = _DB_PREFIX_;
    $tab_role = 'ROLE_MOD_TAB_VGPOSTNORDBOOKINGCONTROLLER_';

    $profiles = $db->executeS("
        SELECT ma.id_profile
        FROM `{$prefix}module_access` ma
        JOIN `{$prefix}authorization_role` r ON r.id_authorization_role = ma.id_authorization_role
        WHERE r.slug = 'ROLE_MOD_MODULE_VG_POSTNORD_READ'
        UNION
        SELECT a.id_profile
        FROM `{$prefix}access` a
        JOIN `{$prefix}authorization_role` r ON r.id_authorization_role = a.id_authorization_role
        WHERE r.slug = '{$tab_role}READ'
    ");
    if ($profiles === false) {
        return false;
    }

    $success = true;
    foreach (array_column($profiles, 'id_profile') as $id_profile) {
        $success = $success && $db->execute("
            INSERT IGNORE INTO `{$prefix}access` (`id_profile`, `id_authorization_role`)
            SELECT " . (int) $id_profile . ", id_authorization_role
            FROM `{$prefix}authorization_role`
            WHERE slug IN ('{$tab_role}READ', '{$tab_role}CREATE', '{$tab_role}UPDATE')
        ");
    }

    $id_old_tab = (int) Tab::getIdFromClassName('AdminVGPostnordBookingController');
    if ($id_old_tab) {
        // Tab::delete() deletes the tab's roles but not the profiles' permissions that point to them
        $old_role = 'ROLE_MOD_TAB_ADMINVGPOSTNORDBOOKINGCONTROLLER_';
        $success = $success
            && $db->execute("
                DELETE a
                FROM `{$prefix}access` a
                JOIN `{$prefix}authorization_role` r ON r.id_authorization_role = a.id_authorization_role
                WHERE r.slug IN ('{$old_role}CREATE', '{$old_role}READ', '{$old_role}UPDATE', '{$old_role}DELETE')
            ")
            && (new Tab($id_old_tab))->delete();
    }

    $id_tab = (int) Tab::getIdFromClassName('VgPostnordBookingController');
    if ($id_tab) {
        $success = $success && $db->update(
            'tab',
            ['wording' => 'PostNord Shipments', 'wording_domain' => 'Modules.Vgpostnord.Admin'],
            'id_tab = ' . $id_tab
        );
        $names = $module->getShipmentsTabNames();
        foreach (Language::getLanguages(false) as $language) {
            $name = $names[$language['locale']] ?? '';
            if ($name === '') {
                continue;
            }
            $success = $success && $db->update(
                'tab_lang',
                ['name' => pSQL($name)],
                'id_tab = ' . $id_tab . ' AND id_lang = ' . (int) $language['id_lang'] . " AND BINARY name = 'Postnord Shipments'"
            );
        }
    }

    return $success;
}
