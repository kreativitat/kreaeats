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
    llxHeader('', $title, '', '', 0, 0, array(), array('/kreaeats/css/kreaeats.css'));
    print '<div class="ke-app"><header class="ke-header"><div><span class="ke-eyebrow">KreaEats</span><h1>'.kreaeatsEscape($title).'</h1></div><nav>';
    foreach (array('kreaeatsindex.php' => 'KreaEatsWorkspace', 'import.php' => 'KreaEatsImport') as $path => $label) {
        print '<a class="butAction" href="'.kreaeatsEscape(dol_buildpath('/kreaeats/'.$path, 1).'?mainmenu=billing&leftmenu=').'">'.kreaeatsText($label).'</a>';
    }
    print '</nav></header>';
}

function kreaeatsFooter()
{
    print '</div>';
    llxFooter();
}

function kreaeatsPostFields($action, $id = 0)
{
    print '<input type="hidden" name="mainmenu" value="billing"><input type="hidden" name="leftmenu" value=""><input type="hidden" name="token" value="'.kreaeatsEscape(newToken()).'"><input type="hidden" name="action" value="'.kreaeatsEscape($action).'"><input type="hidden" name="id" value="'.(int) $id.'">';
}

function kreaeatsAdminPrepareHead()
{
    global $langs;
    return array(array(dol_buildpath('/kreaeats/admin/setup.php', 1).'?mainmenu=billing&leftmenu=', $langs->trans('Settings'), 'settings'));
}
