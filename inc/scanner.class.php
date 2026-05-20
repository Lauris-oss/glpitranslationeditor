<?php

/**
 * -------------------------------------------------------------------------
 * TranslationEditor plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * Source code scanner for translatable strings.
 * Scans PHP and Twig files for __(), _n(), _x(), __s(), etc. calls.
 */

class PluginTranslationeditorScanner
{
    /**
     * Scan a directory for translatable strings.
     *
     * @param string $dir       Directory to scan
     * @param string $domain    Translation domain (for filtering plugin-specific strings)
     * @return array Array of unique strings found, with source file references
     */
    public static function scanDirectory($dir, $domain = 'glpi')
    {
        $strings = [];

        if (!is_dir($dir)) {
            return $strings;
        }

        $extensions = ['php', 'twig'];
        $excludeDirs = ['vendor', 'node_modules', '.git', 'lib', 'tests'];

        $iterator = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
                function ($current, $key, $iterator) use ($excludeDirs) {
                    if ($current->isDir()) {
                        return !in_array($current->getFilename(), $excludeDirs, true);
                    }
                    return true;
                }
            )
        );

        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }

            $ext = strtolower($file->getExtension());
            if (!in_array($ext, $extensions, true)) {
                continue;
            }

            $filepath = $file->getPathname();
            $relPath = str_replace($dir . '/', '', $filepath);
            $content = file_get_contents($filepath);

            $found = self::extractStrings($content, $domain);

            foreach ($found as $str) {
                $key = $str['msgid'];
                if (!empty($str['msgctxt'])) {
                    $key = $str['msgctxt'] . "\x04" . $key;
                }

                if (!isset($strings[$key])) {
                    $strings[$key] = $str;
                    $strings[$key]['references'] = [];
                }
                $strings[$key]['references'][] = $relPath;
            }
        }

        return array_values($strings);
    }

    /**
     * Extract translatable strings from file content.
     *
     * @param string $content File content
     * @param string $domain  Translation domain to filter by
     * @return array Array of found strings
     */
    private static function extractStrings($content, $domain = 'glpi')
    {
        $results = [];

        // Pattern for: __('string'), __s('string'), __('string', 'domain')
        // Also matches: _x('context', 'string'), _sx('context', 'string')
        $patterns = [
            // __('string') or __('string', 'domain') or __s('string') or __s('string', 'domain')
            '/__s?\(\s*[\'"](.+?)[\'"]\s*(?:,\s*[\'"]([^\'"]*)[\'"])?\s*\)/',

            // _x('context', 'string') or _sx('context', 'string') or _x('context', 'string', 'domain')
            '/_s?x\(\s*[\'"](.+?)[\'"]\s*,\s*[\'"](.+?)[\'"]\s*(?:,\s*[\'"]([^\'"]*)[\'"])?\s*\)/',

            // _n('singular', 'plural', ...) or _sn('singular', 'plural', ...)
            '/_s?n\(\s*[\'"](.+?)[\'"]\s*,\s*[\'"](.+?)[\'"]\s*,/',

            // _nx('context', 'singular', 'plural', ...)
            '/_n?x\(\s*[\'"](.+?)[\'"]\s*,\s*[\'"](.+?)[\'"]\s*,\s*[\'"](.+?)[\'"]\s*,/',
        ];

        // Simple __ and __s calls
        if (preg_match_all('/__s?\(\s*[\'"](.+?)[\'"]\s*(?:,\s*[\'"]([^\'"]*)[\'"])?\s*\)/', $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $msgid = $match[1];
                $matchDomain = $match[2] ?? 'glpi';

                // For core scanning, include strings with 'glpi' domain or no domain
                // For plugin scanning, include strings with the plugin domain
                if ($domain === 'core') {
                    if (!empty($matchDomain) && $matchDomain !== 'glpi') {
                        continue;
                    }
                } else {
                    if ($matchDomain !== $domain) {
                        continue;
                    }
                }

                $results[] = [
                    'msgid'    => $msgid,
                    'msgctxt'  => '',
                    'msgid_plural' => '',
                ];
            }
        }

        // _x and _sx calls: _x('context', 'string', 'domain')
        if (preg_match_all('/_s?x\(\s*[\'"](.+?)[\'"]\s*,\s*[\'"](.+?)[\'"]\s*(?:,\s*[\'"]([^\'"]*)[\'"])?\s*\)/', $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $msgctxt = $match[1];
                $msgid = $match[2];
                $matchDomain = $match[3] ?? 'glpi';

                if ($domain === 'core') {
                    if (!empty($matchDomain) && $matchDomain !== 'glpi') {
                        continue;
                    }
                } else {
                    if ($matchDomain !== $domain) {
                        continue;
                    }
                }

                $results[] = [
                    'msgid'    => $msgid,
                    'msgctxt'  => $msgctxt,
                    'msgid_plural' => '',
                ];
            }
        }

        // _n and _sn calls: _n('singular', 'plural', $count)
        if (preg_match_all('/_s?n\(\s*[\'"](.+?)[\'"]\s*,\s*[\'"](.+?)[\'"]\s*,/', $content, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $results[] = [
                    'msgid'        => $match[1],
                    'msgctxt'      => '',
                    'msgid_plural' => $match[2],
                ];
            }
        }

        return $results;
    }

    /**
     * Find strings that exist in source code but not in the .po file.
     *
     * @param string $scope  'core' or plugin directory name
     * @param string $locale Locale code (e.g. 'lt_LT')
     * @return array Array of missing strings
     */
    public static function findMissingStrings($scope, $locale)
    {
        // Determine scan directory
        if ($scope === 'core') {
            $scanDir = GLPI_ROOT;
            $domain = 'core';
        } else {
            $scanDir = PluginTranslationeditorPoparser::getLocaleDir($scope);
            $scanDir = dirname($scanDir); // Go up from locales/ to plugin root
            $domain = $scope;
        }

        // Get strings from source
        $sourceStrings = self::scanDirectory($scanDir, $domain);

        // Get strings from .po file
        $poFile = PluginTranslationeditorPoparser::getLocaleDir($scope) . '/' . $locale . '.po';
        $poEntries = PluginTranslationeditorPoparser::parseFile($poFile);

        // Build lookup of existing msgids
        $existing = [];
        foreach ($poEntries as $entry) {
            $key = $entry['msgid'];
            if (!empty($entry['msgctxt'])) {
                $key = $entry['msgctxt'] . "\x04" . $key;
            }
            $existing[$key] = true;
        }

        // Find missing
        $missing = [];
        foreach ($sourceStrings as $str) {
            $key = $str['msgid'];
            if (!empty($str['msgctxt'])) {
                $key = $str['msgctxt'] . "\x04" . $key;
            }
            if (!isset($existing[$key])) {
                $missing[] = $str;
            }
        }

        return $missing;
    }
}
