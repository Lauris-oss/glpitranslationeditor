<?php

/**
 * -------------------------------------------------------------------------
 * TranslationEditor plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of TranslationEditor.
 *
 * TranslationEditor is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * TranslationEditor is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with TranslationEditor. If not, see <http://www.gnu.org/licenses/>.
 * -------------------------------------------------------------------------
 * @license   GPLv3 https://www.gnu.org/licenses/gpl-3.0.html
 * -------------------------------------------------------------------------
 */

use Glpi\Plugin\Hooks;

define('PLUGIN_TRANSLATIONEDITOR_VERSION', '1.0.0');
define('PLUGIN_TRANSLATIONEDITOR_MIN_GLPI', '11.0.0');
define('PLUGIN_TRANSLATIONEDITOR_MAX_GLPI', '11.0.99');

function plugin_init_translationeditor()
{
    /** @var array $PLUGIN_HOOKS */
    global $PLUGIN_HOOKS;

    $PLUGIN_HOOKS['csrf_compliant']['translationeditor'] = true;

    $plugin = new Plugin();

    if (Session::getLoginUserID() && $plugin->isActivated('translationeditor')) {
        if (Session::haveRight('config', UPDATE)) {
            // Add to Setup menu
            $PLUGIN_HOOKS['menu_toadd']['translationeditor'] = ['config' => 'PluginTranslationeditorEditor'];
        }
    }
}

function plugin_translationeditor_check_prerequisites()
{
    return true;
}

function plugin_version_translationeditor()
{
    return [
        'name'         => 'Translation Editor',
        'version'      => PLUGIN_TRANSLATIONEDITOR_VERSION,
        'author'       => 'Custom',
        'license'      => 'GPLv3',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_TRANSLATIONEDITOR_MIN_GLPI,
                'max' => PLUGIN_TRANSLATIONEDITOR_MAX_GLPI,
            ],
        ],
    ];
}
