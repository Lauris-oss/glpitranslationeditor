<?php

/**
 * -------------------------------------------------------------------------
 * TranslationEditor plugin for GLPI
 * -------------------------------------------------------------------------
 */

include(__DIR__ . '/../../../inc/includes.php');

Session::checkRight('config', UPDATE);

Html::header(
    PluginTranslationeditorEditor::getTypeName(),
    $_SERVER['PHP_SELF'],
    'config',
    'PluginTranslationeditorEditor',
);

// Handle POST actions
$editorUrl = Plugin::getWebDir('translationeditor') . '/front/editor.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['save_translations'])) {
        PluginTranslationeditorEditor::handleSave();
        // Redirect to GET to avoid resubmit
        $params = [
            'scope'  => $_POST['scope'] ?? 'core',
            'locale' => $_POST['locale'] ?? '',
            'filter' => $_POST['filter'] ?? 'all',
            'search' => $_POST['search'] ?? '',
            'page'   => $_POST['page'] ?? 1,
        ];
        Html::redirect($editorUrl . '?' . http_build_query($params));
    }

    if (isset($_POST['scan_strings'])) {
        PluginTranslationeditorEditor::handleScan();
        $params = [
            'scope'  => $_POST['scope'] ?? 'core',
            'locale' => $_POST['locale'] ?? '',
            'filter' => 'untranslated',
        ];
        Html::redirect($editorUrl . '?' . http_build_query($params));
    }
}

// Display editor
PluginTranslationeditorEditor::showEditor();

Html::footer();
