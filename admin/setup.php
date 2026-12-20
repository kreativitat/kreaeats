<?php
/* Copyright (C) 2026 Kreativität Works <mail@kreativitat.com>
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License,
 * or (at your option) any later version.
 */
require dirname(__DIR__).'/lib/bootstrap.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
if (!$user->admin || !$user->hasRight('banque', 'lire')) {
    accessforbidden();
}
$form = new Form($db);
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = GETPOST('action', 'aZ09');
        if ($action === 'property') {
            $service->saveUberProperty(GETPOSTINT('property'));
        } elseif ($action === 'paymentmethod') {
            $service->saveUberPaymentMethod(GETPOSTINT('paymentmethod'));
        } elseif ($action === 'store' && GETPOSTINT('verified') === 1) {
            $service->addStore(strtolower(GETPOST('uuid', 'alphanohtml')), GETPOST('label', 'alphanohtml'), GETPOSTINT('account'), GETPOSTINT('supplier'));
        } else {
            throw new RuntimeException('KreaEatsInvalidStore');
        }
        setEventMessages($langs->trans('KreaEatsSaved'), null, 'mesgs');
        header('Location: '.dol_buildpath('/kreaeats/admin/setup.php', 1).'?mainmenu=billing&leftmenu=');
        exit;
    }
} catch (Throwable $e) {
    kreaeatsError($e);
}
kreaeatsHeader($langs->transnoentities('KreaEatsSetup'));
print '<p class="ke-notice">'.kreaeatsText('KreaEatsSetupHelp').'</p>';
print '<section class="ke-panel"><h2>'.kreaeatsText('KreaEatsUberPaymentMethod').'</h2><p>'.kreaeatsText('KreaEatsUberPaymentMethodHelp').'</p><form method="post" class="ke-toolbar">';
kreaeatsPostFields('paymentmethod');
print '<label>'.kreaeatsText('KreaEatsUberPaymentMethod');
$form->select_types_paiements(getDolGlobalInt('KREAEATS_UBER_PAYMENT_METHOD_ID'), 'paymentmethod', '', 0, 1, 0, 0, 1);
print '</label><button>'.kreaeatsText('Save').'</button></form></section>';
print '<section class="ke-panel"><h2>'.kreaeatsText('KreaEatsUberProperty').'</h2><p>'.kreaeatsText('KreaEatsUberPropertyHelp').'</p>';
if (isModEnabled('dolizsynch')) {
    try {
        $properties = $service->propertyOptions();
        print '<form method="post" class="ke-toolbar">';
        kreaeatsPostFields('property');
        print '<label>'.kreaeatsText('KreaEatsUberProperty').' <select name="property"><option value="0">'.kreaeatsText('KreaEatsPropertyDisabled').'</option>';
        $selectedProperty = getDolGlobalInt('KREAEATS_UBER_PROPERTY_ID');
        if ($selectedProperty > 0 && !isset($properties[$selectedProperty])) {
            print '<option value="'.$selectedProperty.'" selected disabled>'.kreaeatsEscape($selectedProperty).' — '.kreaeatsText('KreaEatsPropertyListUnavailable').'</option>';
        }
        foreach ($properties as $property) {
            print '<option value="'.(int) $property['id'].'"'.(getDolGlobalInt('KREAEATS_UBER_PROPERTY_ID') === (int) $property['id'] ? ' selected' : '').'>'.kreaeatsEscape($property['id'].' — '.$property['nome']).'</option>';
        }
        print '</select></label><button>'.kreaeatsText('Save').'</button></form>';
    } catch (Throwable $e) {
        print '<p class="ke-warning">'.kreaeatsText('KreaEatsPropertyListUnavailable').'</p>';
    }
} else {
    print '<p>'.kreaeatsText('KreaEatsDoliZSynchInactive').'</p>';
}
print '</section>';
try {
    new KreaEatsConnector($conf->entity);
    print '<p>'.kreaeatsText('KreaEatsSecretConfigured').'</p>';
} catch (Throwable $e) {
    print '<p class="ke-warning">'.kreaeatsText('KreaEatsConnectorNotConfigured').'</p>';
}
try {
    print '<section class="ke-panel"><h2>'.kreaeatsText('KreaEatsRestaurants').'</h2><table><tr><th>'.kreaeatsText('Label').'</th><th>'.kreaeatsText('KreaEatsStoreUUID').'</th><th>'.kreaeatsText('KreaEatsBankAccount').'</th><th>'.kreaeatsText('Supplier').'</th></tr>';
    foreach ($service->stores() as $store) {
        print '<tr><td>'.kreaeatsEscape($store['label']).'</td><td>'.kreaeatsEscape($store['store_uuid']).'</td><td>#'.(int) $store['fk_account'].'</td><td>#'.(int) $store['fk_supplier'].'</td></tr>';
    }
    print '</table></section>';
} catch (Throwable $e) {
    kreaeatsError($e);
}
print '<section class="ke-panel"><h2>'.kreaeatsText('KreaEatsAddRestaurant').'</h2><form method="post">';
kreaeatsPostFields('store');
print '<div class="ke-form"><label>'.kreaeatsText('Label').'<input name="label" required maxlength="128"></label><label>'.kreaeatsText('KreaEatsStoreUUID').'<input name="uuid" required maxlength="36"></label><label>'.kreaeatsText('KreaEatsBankAccount');
$form->select_comptes('', 'account', 0, "(courant:<>:2) AND (currency_code:=:'EUR') AND (entity:=:".(int) $conf->entity.")", 1);
print '</label><label>'.kreaeatsText('Supplier');
print $form->select_company('', 'supplier', '(s.fournisseur:=:1) AND (s.entity:in:'.implode(',', $service->supplierEntities()).')', 'SelectThirdParty', 0, 0, array(), 0, 'minwidth200');
print '</label></div><p><label><input type="checkbox" name="verified" value="1" required> '.kreaeatsText('KreaEatsOwnershipVerified').'</label></p><button>'.kreaeatsText('Add').'</button></form></section>';
kreaeatsFooter();
