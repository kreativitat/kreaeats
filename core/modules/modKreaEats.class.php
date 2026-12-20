<?php
/* Copyright (C) 2004-2018	Laurent Destailleur			<eldy@users.sourceforge.net>
 * Copyright (C) 2018-2019	Nicolas ZABOURI				<info@inovea-conseil.com>
 * Copyright (C) 2019-2024	Frédéric France				<frederic.france@free.fr>
 * Copyright (C) 2026		Kreativität Works <mail@kreativitat.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

require_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/** KreaEats evidence reconciliation module. */
class modKreaEats extends DolibarrModules
{
    public function __construct($db)
    {
        $this->db = $db;
        // ID 156550-156599 is allocated to Kreativität Works in the Dolibarr registry.
        $this->numero = 156570;
        $this->rights_class = 'kreaeats';
        $this->family = 'Kreativität Works';
        $this->module_position = '65';
        $this->name = 'KreaEats';
        $this->description = 'KreaEatsDescription';
        $this->editor_name = 'Kreativität Works';
        $this->editor_url = 'https://kreativitat.com';
        $this->version = '1.20.0';
        $this->const_name = 'MAIN_MODULE_KREAEATS';
        $this->picto = 'fa-utensils';
        $this->module_parts = array();
        $this->dirs = array();
        $this->config_page_url = array('setup.php@kreaeats');
        $this->depends = array('modFacture', 'modFournisseur', 'modBanque');
        $this->requiredby = array();
        $this->conflictwith = array();
        $this->langfiles = array('kreaeats@kreaeats');
        $this->phpmin = array(8, 1);
        $this->need_dolibarr_version = array(23, 0);
        $this->const = array();
        $this->tabs = array();
        $this->boxes = array();
        $this->cronjobs = array();
        $this->rights = array();
        foreach (array('read' => 'Read Uber settlement evidence', 'import' => 'Import completed Uber reports', 'reconcile' => 'Allocate and review Uber reconciliation evidence') as $code => $label) {
            $this->rights[] = array($this->numero * 10 + count($this->rights) + 1, $label, 0, 0, $code);
        }
        $this->menu = array(array(
            'fk_menu' => 'fk_mainmenu=billing', 'type' => 'left', 'titre' => 'KreaEatsDisplayName',
            'prefix' => img_picto('', $this->picto, 'class="paddingright pictofixedwidth"'),
            'mainmenu' => 'billing', 'leftmenu' => 'kreaeats', 'url' => '/kreaeats/kreaeatsindex.php?mainmenu=billing&leftmenu=kreaeats&view=weeks',
            'langs' => 'kreaeats@kreaeats', 'position' => 1065,
            'enabled' => "isModEnabled('kreaeats')", 'perms' => '$user->hasRight("kreaeats", "read")',
            'target' => '', 'user' => 0
        ));
        $this->menu[] = array_replace($this->menu[0], array(
            'fk_menu'=>'fk_mainmenu=billing,fk_leftmenu=kreaeats',
            'titre'=>'KreaEatsGeneralPeriodMenu', 'leftmenu'=>'kreaeatsoverview', 'prefix'=>'',
            'url'=>'/kreaeats/kreaeatsindex.php?mainmenu=billing&leftmenu=kreaeats&view=overview', 'position'=>1066
        ));
    }

    public function init($options = '')
    {
        if ($this->_load_tables('/kreaeats/sql/') <= 0) {
            return -1;
        }
        require_once __DIR__.'/../../class/kreaeatsupgrade.class.php';
        if (KreaEatsUpgrade::run($this->db) < 0) { return -1; }
        return $this->_init(array(), $options);
    }

    /** Replace this module's old menu entries inside the native activation transaction. */
    public function insert_menus()
    {
        $errors = $this->delete_menus();
        return $errors ? $errors : parent::insert_menus();
    }

    public function remove($options = '')
    {
        return $this->_remove(array(), $options);
    }
}
