<?php

/**
 * -------------------------------------------------------------------------
 * TranslationEditor plugin for GLPI
 * -------------------------------------------------------------------------
 */

function plugin_translationeditor_install()
{
    // No database tables needed - we work with .po/.mo files directly
    return true;
}

function plugin_translationeditor_uninstall()
{
    return true;
}
