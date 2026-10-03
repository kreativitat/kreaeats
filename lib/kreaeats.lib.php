<?php
/* Copyright (C) 2026		Kreativität Works <mail@kreativitat.com>
 * Copyright (C) 2025       Frédéric France         <frederic.france@free.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

function kreaeatsEscape($value)
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function kreaeatsText($key)
{
    global $langs;
    return kreaeatsEscape($langs->transnoentities($key));
}

function kreaeatsError(Throwable $error)
{
    global $langs;
    $key = $error->getMessage();
    if (!preg_match('/^KreaEats[A-Za-z]+$/D', $key)) {
        $key = 'KreaEatsUnexpectedError';
    }
    dol_syslog('KreaEats: '.$key, LOG_WARNING);
    setEventMessages($langs->trans($key), null, 'errors');
}

function kreaeatsHeader($title)
{
    global $user, $mysoc;
    llxHeader('', $title, '', '', 0, 0, array(), array('/kreaeats/css/kreaeats.css?v='.filemtime(__DIR__.'/../css/kreaeats.css')));
    print '<div class="ke-app"><header class="ke-header"><div><span class="ke-eyebrow">'.kreaeatsText('KreaEatsDisplayName').'</span><h1>'.kreaeatsEscape($title).'</h1><p class="ke-context">'.kreaeatsEscape($mysoc->name ?? '').'</p></div></header><nav class="ke-tabs" aria-label="'.kreaeatsText('KreaEatsDisplayName').'">';
    $current = basename($_SERVER['PHP_SELF']);
    $weekly = kreaeatsIsWeekly();
    foreach (array(
        array('kreaeatsindex.php', array('view'=>'weeks'), 'KreaEatsWeeklyDashboard', $current === 'kreaeatsindex.php' && ($weekly || kreaeatsIsSettlement())),
        array('kreaeatsindex.php', array(), 'KreaEatsGeneralDashboard', $current === 'kreaeatsindex.php' && !$weekly && !kreaeatsIsSettlement()),
        array('import.php', array(), 'KreaEatsImport', $current === 'import.php')
    ) as $tab) {
        if ($tab[0] === 'import.php' && !$user->hasRight('kreaeats', 'import')) { continue; }
        print '<a'.($tab[3] ? ' aria-current="page"' : '').' href="'.kreaeatsUrl($tab[1], $tab[0]).'">'.kreaeatsText($tab[2]).'</a>';
    }
    print '</nav>';

}

function kreaeatsFooter()
{
    print '</div>';
    llxFooter();
}

function kreaeatsPostFields($action, $id = 0)
{
    print '<input type="hidden" name="mainmenu" value="billing"><input type="hidden" name="leftmenu" value="kreaeats"><input type="hidden" name="token" value="'.kreaeatsEscape(newToken()).'"><input type="hidden" name="action" value="'.kreaeatsEscape($action).'"><input type="hidden" name="id" value="'.(int) $id.'">';
}

function kreaeatsAdminPrepareHead()
{
    global $langs;
    return array(array(dol_buildpath('/kreaeats/admin/setup.php', 1).'?mainmenu=billing&leftmenu=', $langs->trans('Settings'), 'settings'));
}

/** Build escaped same-module navigation, always retaining native Billing context. */
function kreaeatsUrl(array $params = array(), $page = 'kreaeatsindex.php')
{
    if ($page === 'kreaeatsindex.php' && !empty($params['id']) && empty($params['view'])) { $params['view'] = 'settlement'; }
    if ($page === 'kreaeatsindex.php' && empty($params['id']) && empty($params['view'])) {
        $params['view'] = 'overview';
    }
    return kreaeatsEscape(dol_buildpath('/kreaeats/'.$page, 1).'?'.http_build_query(array('mainmenu'=>'billing', 'leftmenu'=>'kreaeats') + $params));
}

function kreaeatsMoney($cents)
{
    global $langs;
    return kreaeatsEscape(price(((int) $cents) / 100, 0, $langs, 1, 2, 2)).' €';
}

/** Explicit general links remain general; the parent menu opens the latest week. */
function kreaeatsIsWeekly()
{
    if (kreaeatsIsSettlement()) { return false; }
    return GETPOSTINT('id') > 0 || GETPOST('view', 'aZ09') === 'weeks'
        || (GETPOST('leftmenu', 'aZ09') === 'kreaeats' && GETPOST('view', 'aZ09') !== 'overview');
}

/** Preserve legacy document actions while bare historical IDs resolve to their calendar week. */
function kreaeatsIsSettlement()
{
    return GETPOSTINT('id') > 0 && (GETPOST('view', 'aZ09') === 'settlement'
        || GETPOST('kind', 'aZ09') !== '' || GETPOSTINT('orderrow') > 0
        || ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST');
}
