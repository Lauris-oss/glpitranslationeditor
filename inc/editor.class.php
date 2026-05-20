<?php

/**
 * -------------------------------------------------------------------------
 * TranslationEditor plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * Main editor class. Handles the translation editing interface,
 * loading/saving translations, and compiling .mo files.
 */

use Glpi\Application\View\TemplateRenderer;

class PluginTranslationeditorEditor extends CommonGLPI
{
    public static $rightname = 'config';

    public static function getTypeName($nb = 0)
    {
        return 'Translation Editor';
    }

    public static function getIcon()
    {
        return 'ti ti-language';
    }

    public static function getMenuName()
    {
        return 'Translation Editor';
    }

    public static function getMenuContent()
    {
        $menu = [
            'title' => self::getMenuName(),
            'page'  => '/plugins/translationeditor/front/editor.php',
            'icon'  => self::getIcon(),
        ];

        return $menu;
    }

    /**
     * Display the main translation editor page.
     */
    public static function showEditor()
    {
        // Get parameters
        $scope  = $_GET['scope'] ?? $_POST['scope'] ?? 'core';
        $locale = $_GET['locale'] ?? $_POST['locale'] ?? '';
        $filter = $_GET['filter'] ?? $_POST['filter'] ?? 'all';
        $search = $_GET['search'] ?? $_POST['search'] ?? '';
        $page   = max(1, (int)($_GET['page'] ?? $_POST['page'] ?? 1));
        $perPage = 50;

        // Get available scopes and locales
        $scopes = PluginTranslationeditorPoparser::getAvailableScopes();
        $locales = PluginTranslationeditorPoparser::getAvailableLocales($scope);

        // Auto-select first locale if not set
        if (empty($locale) && !empty($locales)) {
            $locale = $locales[0];
        }

        // Load translations if locale is selected
        $entries = [];
        $totalEntries = 0;
        $untranslatedCount = 0;
        $fuzzyCount = 0;
        $translatedCount = 0;
        $poFileWritable = false;

        if (!empty($locale)) {
            $poFile = PluginTranslationeditorPoparser::getLocaleDir($scope) . '/' . $locale . '.po';
            $allEntries = PluginTranslationeditorPoparser::parseFile($poFile);
            $poFileWritable = is_writable(dirname($poFile)) || (file_exists($poFile) && is_writable($poFile));

            // Filter out header entry
            $allEntries = array_filter($allEntries, function ($e) {
                return !($e['msgid'] === '' && !empty($e['is_header']));
            });
            $allEntries = array_values($allEntries);

            // Count stats
            foreach ($allEntries as $entry) {
                if (empty($entry['msgstr']) && empty($entry['msgstr_plural'])) {
                    $untranslatedCount++;
                } elseif (!empty($entry['fuzzy'])) {
                    $fuzzyCount++;
                } else {
                    $translatedCount++;
                }
            }

            // Apply filter
            if ($filter === 'untranslated') {
                $allEntries = array_values(array_filter($allEntries, function ($e) {
                    return empty($e['msgstr']) && empty($e['msgstr_plural']);
                }));
            } elseif ($filter === 'fuzzy') {
                $allEntries = array_values(array_filter($allEntries, function ($e) {
                    return !empty($e['fuzzy']);
                }));
            } elseif ($filter === 'translated') {
                $allEntries = array_values(array_filter($allEntries, function ($e) {
                    return !empty($e['msgstr']) || !empty($e['msgstr_plural']);
                }));
            }

            // Apply search
            if (!empty($search)) {
                $searchLower = mb_strtolower($search);
                $allEntries = array_values(array_filter($allEntries, function ($e) use ($searchLower) {
                    return str_contains(mb_strtolower($e['msgid'] ?? ''), $searchLower)
                        || str_contains(mb_strtolower($e['msgstr'] ?? ''), $searchLower)
                        || str_contains(mb_strtolower($e['msgctxt'] ?? ''), $searchLower);
                }));
            }

            $totalEntries = count($allEntries);

            // Paginate
            $entries = array_slice($allEntries, ($page - 1) * $perPage, $perPage);
        }

        $totalPages = max(1, (int)ceil($totalEntries / $perPage));

        TemplateRenderer::getInstance()->display(
            '@translationeditor/editor.html.twig',
            [
                'scopes'             => $scopes,
                'locales'            => $locales,
                'current_scope'      => $scope,
                'current_locale'     => $locale,
                'current_filter'     => $filter,
                'current_search'     => $search,
                'current_page'       => $page,
                'total_pages'        => $totalPages,
                'total_entries'      => $totalEntries,
                'untranslated_count' => $untranslatedCount,
                'fuzzy_count'        => $fuzzyCount,
                'translated_count'   => $translatedCount,
                'entries'            => $entries,
                'po_writable'        => $poFileWritable,
                'action'             => Plugin::getWebDir('translationeditor') . '/front/editor.php',
            ],
        );
    }

    /**
     * Handle saving translations.
     */
    public static function handleSave()
    {
        Session::checkRight('config', UPDATE);

        $scope  = $_POST['scope'] ?? 'core';
        $locale = $_POST['locale'] ?? '';

        if (empty($locale)) {
            Session::addMessageAfterRedirect(__('No locale selected.'), false, ERROR);
            return false;
        }

        $poFile = PluginTranslationeditorPoparser::getLocaleDir($scope) . '/' . $locale . '.po';
        $moFile = preg_replace('/\.po$/', '.mo', $poFile);

        // Load current .po file
        $entries = PluginTranslationeditorPoparser::parseFile($poFile);

        // Build a lookup by msgid+msgctxt
        $lookup = [];
        foreach ($entries as $idx => $entry) {
            $key = $entry['msgid'];
            if (!empty($entry['msgctxt'])) {
                $key = $entry['msgctxt'] . "\x04" . $key;
            }
            $lookup[$key] = $idx;
        }

        // Apply changes from POST
        $translations = $_POST['translations'] ?? [];
        $changeCount = 0;

        foreach ($translations as $hash => $newTranslation) {
            $newTranslation = trim($newTranslation);
            $msgid = $_POST['msgids'][$hash] ?? '';
            $msgctxt = $_POST['msgctxts'][$hash] ?? '';

            $key = $msgid;
            if (!empty($msgctxt)) {
                $key = $msgctxt . "\x04" . $msgid;
            }

            if (isset($lookup[$key])) {
                $idx = $lookup[$key];
                if ($entries[$idx]['msgstr'] !== $newTranslation) {
                    $entries[$idx]['msgstr'] = $newTranslation;
                    // Remove fuzzy flag if translation was updated
                    if (!empty($newTranslation)) {
                        $entries[$idx]['fuzzy'] = false;
                        $entries[$idx]['flags'] = array_filter($entries[$idx]['flags'] ?? [], function ($f) {
                            return !str_contains($f, 'fuzzy');
                        });
                    }
                    $changeCount++;
                }
            } else if (!empty($newTranslation)) {
                // New entry not in .po file yet
                $entries[] = [
                    'msgid'               => $msgid,
                    'msgstr'              => $newTranslation,
                    'msgctxt'             => $msgctxt,
                    'msgid_plural'        => '',
                    'msgstr_plural'       => [],
                    'comments'            => [],
                    'translator_comments' => ['Added via Translation Editor'],
                    'references'          => [],
                    'flags'               => [],
                    'fuzzy'               => false,
                    'is_header'           => false,
                ];
                $changeCount++;
            }
        }

        if ($changeCount === 0) {
            Session::addMessageAfterRedirect(__('No changes to save.'), true);
            return true;
        }

        // Write .po file
        if (!PluginTranslationeditorPoparser::writeFile($poFile, $entries)) {
            Session::addMessageAfterRedirect(
                sprintf(__('Failed to write %s. Check file permissions.'), $poFile),
                false,
                ERROR,
            );
            return false;
        }

        // Compile .mo file
        if (!PluginTranslationeditorPoparser::compileMo($poFile, $moFile)) {
            Session::addMessageAfterRedirect(
                __('Translation saved to .po but .mo compilation failed. Install gettext package for best results.'),
                false,
                WARNING,
            );
            return true;
        }

        Session::addMessageAfterRedirect(
            sprintf(__('%d translation(s) saved and compiled successfully.'), $changeCount),
            true,
        );

        return true;
    }

    /**
     * Handle scanning for new untranslated strings and adding them to the .po file.
     */
    public static function handleScan()
    {
        Session::checkRight('config', UPDATE);

        $scope  = $_POST['scope'] ?? 'core';
        $locale = $_POST['locale'] ?? '';

        if (empty($locale)) {
            Session::addMessageAfterRedirect(__('No locale selected.'), false, ERROR);
            return false;
        }

        $poFile = PluginTranslationeditorPoparser::getLocaleDir($scope) . '/' . $locale . '.po';

        // Load current entries
        $entries = PluginTranslationeditorPoparser::parseFile($poFile);

        // Find missing strings
        $missing = PluginTranslationeditorScanner::findMissingStrings($scope, $locale);

        if (empty($missing)) {
            Session::addMessageAfterRedirect(
                __('No new untranslated strings found.'),
                true,
            );
            return true;
        }

        // Add missing strings to entries
        foreach ($missing as $str) {
            $newEntry = [
                'msgid'               => $str['msgid'],
                'msgstr'              => '',
                'msgctxt'             => $str['msgctxt'] ?? '',
                'msgid_plural'        => $str['msgid_plural'] ?? '',
                'msgstr_plural'       => [],
                'comments'            => [],
                'translator_comments' => ['Found by Translation Editor scanner'],
                'references'          => $str['references'] ?? [],
                'flags'               => [],
                'fuzzy'               => false,
                'is_header'           => false,
            ];

            if (!empty($str['msgid_plural'])) {
                $newEntry['msgstr_plural'] = [0 => '', 1 => '', 2 => ''];
            }

            $entries[] = $newEntry;
        }

        // Write back
        if (!PluginTranslationeditorPoparser::writeFile($poFile, $entries)) {
            Session::addMessageAfterRedirect(
                sprintf(__('Failed to write %s. Check file permissions.'), $poFile),
                false,
                ERROR,
            );
            return false;
        }

        Session::addMessageAfterRedirect(
            sprintf(__('%d new string(s) added to the translation file.'), count($missing)),
            true,
        );

        return true;
    }
}
