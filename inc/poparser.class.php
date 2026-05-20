<?php

/**
 * -------------------------------------------------------------------------
 * TranslationEditor plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * PO/MO file parser and writer.
 * Handles reading .po files, writing them back, and compiling to .mo format.
 */

class PluginTranslationeditorPoparser
{
    /**
     * Parse a .po file into an array of translation entries.
     *
     * @param string $filepath Path to .po file
     * @return array Array of entries, each with keys: msgid, msgstr, msgctxt, msgid_plural, msgstr_plural, comments, flags, references, fuzzy
     */
    public static function parseFile($filepath)
    {
        if (!file_exists($filepath)) {
            return [];
        }

        $content = file_get_contents($filepath);
        $lines = explode("\n", $content);
        $entries = [];
        $current = self::newEntry();
        $lastKey = '';
        $pluralIndex = -1;

        foreach ($lines as $line) {
            $line = rtrim($line);

            // Empty line = entry separator
            if ($line === '') {
                if (!empty($current['msgid']) || !empty($current['is_header'])) {
                    $entries[] = $current;
                }
                $current = self::newEntry();
                $lastKey = '';
                $pluralIndex = -1;
                continue;
            }

            // Comments
            if (str_starts_with($line, '#')) {
                if (str_starts_with($line, '#:')) {
                    $current['references'][] = trim(substr($line, 2));
                } elseif (str_starts_with($line, '#,')) {
                    $flags = trim(substr($line, 2));
                    $current['flags'][] = $flags;
                    if (str_contains($flags, 'fuzzy')) {
                        $current['fuzzy'] = true;
                    }
                } elseif (str_starts_with($line, '#.')) {
                    $current['comments'][] = trim(substr($line, 2));
                } elseif (str_starts_with($line, '# ')) {
                    $current['translator_comments'][] = trim(substr($line, 2));
                }
                continue;
            }

            // msgctxt
            if (str_starts_with($line, 'msgctxt ')) {
                $current['msgctxt'] = self::extractString($line, 'msgctxt ');
                $lastKey = 'msgctxt';
                continue;
            }

            // msgid_plural
            if (str_starts_with($line, 'msgid_plural ')) {
                $current['msgid_plural'] = self::extractString($line, 'msgid_plural ');
                $lastKey = 'msgid_plural';
                continue;
            }

            // msgid
            if (str_starts_with($line, 'msgid ')) {
                $current['msgid'] = self::extractString($line, 'msgid ');
                $lastKey = 'msgid';
                if ($current['msgid'] === '') {
                    $current['is_header'] = true;
                }
                continue;
            }

            // msgstr[N] (plural)
            if (preg_match('/^msgstr\[(\d+)\]\s+/', $line, $m)) {
                $pluralIndex = (int)$m[1];
                $current['msgstr_plural'][$pluralIndex] = self::extractString($line, $m[0]);
                $lastKey = 'msgstr_plural';
                continue;
            }

            // msgstr
            if (str_starts_with($line, 'msgstr ')) {
                $current['msgstr'] = self::extractString($line, 'msgstr ');
                $lastKey = 'msgstr';
                continue;
            }

            // Continuation line (starts with ")
            if (str_starts_with($line, '"')) {
                $value = self::unquote($line);
                if ($lastKey === 'msgstr_plural' && $pluralIndex >= 0) {
                    $current['msgstr_plural'][$pluralIndex] .= $value;
                } elseif ($lastKey !== '' && isset($current[$lastKey])) {
                    $current[$lastKey] .= $value;
                }
                continue;
            }
        }

        // Don't forget the last entry
        if (!empty($current['msgid']) || !empty($current['is_header'])) {
            $entries[] = $current;
        }

        return $entries;
    }

    /**
     * Write entries back to a .po file.
     *
     * @param string $filepath Path to write to
     * @param array $entries Array of translation entries
     * @return bool Success
     */
    public static function writeFile($filepath, $entries)
    {
        $output = '';

        foreach ($entries as $i => $entry) {
            // Translator comments
            if (!empty($entry['translator_comments'])) {
                foreach ($entry['translator_comments'] as $comment) {
                    $output .= "# $comment\n";
                }
            }

            // Extracted comments
            if (!empty($entry['comments'])) {
                foreach ($entry['comments'] as $comment) {
                    $output .= "#. $comment\n";
                }
            }

            // References
            if (!empty($entry['references'])) {
                foreach ($entry['references'] as $ref) {
                    $output .= "#: $ref\n";
                }
            }

            // Flags
            if (!empty($entry['flags'])) {
                foreach ($entry['flags'] as $flag) {
                    $output .= "#, $flag\n";
                }
            }

            // msgctxt
            if (!empty($entry['msgctxt'])) {
                $output .= 'msgctxt ' . self::quote($entry['msgctxt']) . "\n";
            }

            // msgid
            $output .= 'msgid ' . self::quote($entry['msgid'] ?? '') . "\n";

            // msgid_plural
            if (!empty($entry['msgid_plural'])) {
                $output .= 'msgid_plural ' . self::quote($entry['msgid_plural']) . "\n";
            }

            // msgstr / msgstr[N]
            if (!empty($entry['msgstr_plural'])) {
                ksort($entry['msgstr_plural']);
                foreach ($entry['msgstr_plural'] as $idx => $str) {
                    $output .= "msgstr[$idx] " . self::quote($str) . "\n";
                }
            } else {
                $output .= 'msgstr ' . self::quote($entry['msgstr'] ?? '') . "\n";
            }

            $output .= "\n";
        }

        $dir = dirname($filepath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return file_put_contents($filepath, $output) !== false;
    }

    /**
     * Compile a .po file to .mo format using msgfmt or pure PHP fallback.
     *
     * @param string $poPath  Path to .po file
     * @param string $moPath  Path to write .mo file (if null, replaces .po extension)
     * @return bool Success
     */
    public static function compileMo($poPath, $moPath = null)
    {
        if ($moPath === null) {
            $moPath = preg_replace('/\.po$/', '.mo', $poPath);
        }

        // Try msgfmt first (fastest, most reliable)
        $cmd = 'msgfmt -o ' . escapeshellarg($moPath) . ' ' . escapeshellarg($poPath) . ' 2>&1';
        exec($cmd, $output, $returnCode);

        if ($returnCode === 0) {
            return true;
        }

        // Fallback: pure PHP .mo compiler
        return self::compileMoPHP($poPath, $moPath);
    }

    /**
     * Pure PHP .mo file compiler (fallback when msgfmt is not available).
     *
     * @param string $poPath
     * @param string $moPath
     * @return bool
     */
    private static function compileMoPHP($poPath, $moPath)
    {
        $entries = self::parseFile($poPath);
        $translations = [];

        foreach ($entries as $entry) {
            if (empty($entry['msgid']) && empty($entry['is_header'])) {
                continue;
            }

            // Build the key (with context if present)
            $key = $entry['msgid'] ?? '';

            if (!empty($entry['msgctxt'])) {
                $key = $entry['msgctxt'] . "\x04" . $key;
            }

            // Build the value
            if (!empty($entry['msgstr_plural'])) {
                $value = implode("\x00", $entry['msgstr_plural']);
                // For plural, key includes singular\0plural
                $key = ($entry['msgid'] ?? '') . "\x00" . ($entry['msgid_plural'] ?? '');
                if (!empty($entry['msgctxt'])) {
                    $key = $entry['msgctxt'] . "\x04" . $key;
                }
            } else {
                $value = $entry['msgstr'] ?? '';
            }

            // Header entry (empty msgid)
            if ($entry['msgid'] === '' && !empty($entry['is_header'])) {
                $key = '';
                $value = $entry['msgstr'] ?? '';
            }

            $translations[$key] = $value;
        }

        // Sort by original string (required by .mo format for binary search)
        ksort($translations);

        $numStrings = count($translations);
        $keyOffset = 28; // Header is 28 bytes
        $valueOffset = $keyOffset + $numStrings * 8;
        $stringOffset = $valueOffset + $numStrings * 8;

        $keys = array_keys($translations);
        $values = array_values($translations);

        // Calculate string table
        $keyTable = '';
        $valueTable = '';
        $keyOffsets = [];
        $valueOffsets = [];

        $currentOffset = $stringOffset;
        foreach ($keys as $key) {
            $keyOffsets[] = [strlen($key), $currentOffset];
            $keyTable .= $key . "\x00";
            $currentOffset += strlen($key) + 1;
        }

        foreach ($values as $value) {
            $valueOffsets[] = [strlen($value), $currentOffset];
            $valueTable .= $value . "\x00";
            $currentOffset += strlen($value) + 1;
        }

        // Build binary .mo file
        $mo = '';

        // Magic number (little-endian)
        $mo .= pack('V', 0x950412de);
        // Revision
        $mo .= pack('V', 0);
        // Number of strings
        $mo .= pack('V', $numStrings);
        // Offset of table with original strings
        $mo .= pack('V', $keyOffset);
        // Offset of table with translated strings
        $mo .= pack('V', $valueOffset);
        // Size of hashing table (0 = no hash)
        $mo .= pack('V', 0);
        // Offset of hashing table
        $mo .= pack('V', 0);

        // Original string table
        foreach ($keyOffsets as $off) {
            $mo .= pack('V', $off[0]); // length
            $mo .= pack('V', $off[1]); // offset
        }

        // Translated string table
        foreach ($valueOffsets as $off) {
            $mo .= pack('V', $off[0]); // length
            $mo .= pack('V', $off[1]); // offset
        }

        // String data
        $mo .= $keyTable;
        $mo .= $valueTable;

        return file_put_contents($moPath, $mo) !== false;
    }

    /**
     * Get list of available locale files for a given scope.
     *
     * @param string $scope 'core' or plugin directory name
     * @return array List of locale codes (e.g. ['lt_LT', 'de_DE', ...])
     */
    public static function getAvailableLocales($scope = 'core')
    {
        $dir = self::getLocaleDir($scope);
        if (!is_dir($dir)) {
            return [];
        }

        $locales = [];
        foreach (glob($dir . '/*.po') as $file) {
            $locale = basename($file, '.po');
            if ($locale !== 'glpi') {
                $locales[] = $locale;
            }
        }

        sort($locales);
        return $locales;
    }

    /**
     * Get the locale directory for a scope.
     *
     * @param string $scope 'core' or plugin directory name
     * @return string Path to locales directory
     */
    public static function getLocaleDir($scope = 'core')
    {
        if ($scope === 'core') {
            return GLPI_ROOT . '/locales';
        }

        // Check marketplace first, then plugins
        $paths = [
            GLPI_ROOT . '/marketplace/' . $scope . '/locales',
            GLPI_ROOT . '/plugins/' . $scope . '/locales',
        ];

        foreach ($paths as $path) {
            if (is_dir($path)) {
                return $path;
            }
        }

        return $paths[0]; // Return first path as default
    }

    /**
     * Get list of available scopes (core + installed plugins).
     *
     * @return array ['core' => 'GLPI Core', 'pluginname' => 'Plugin Name', ...]
     */
    public static function getAvailableScopes()
    {
        $scopes = ['core' => 'GLPI Core'];

        $plugin = new Plugin();
        $plugins = $plugin->find(['state' => Plugin::ACTIVATED]);

        foreach ($plugins as $p) {
            $dir = $p['directory'];
            $localeDir = self::getLocaleDir($dir);
            if (is_dir($localeDir) && count(glob($localeDir . '/*.po')) > 0) {
                $scopes[$dir] = $p['name'];
            }
        }

        return $scopes;
    }

    // ── Private helpers ──

    private static function newEntry()
    {
        return [
            'msgid'               => '',
            'msgstr'              => '',
            'msgctxt'             => '',
            'msgid_plural'        => '',
            'msgstr_plural'       => [],
            'comments'            => [],
            'translator_comments' => [],
            'references'          => [],
            'flags'               => [],
            'fuzzy'               => false,
            'is_header'           => false,
        ];
    }

    private static function extractString($line, $prefix)
    {
        $str = trim(substr($line, strlen($prefix)));
        return self::unquote($str);
    }

    private static function unquote($str)
    {
        $str = trim($str);
        if (str_starts_with($str, '"') && str_ends_with($str, '"')) {
            $str = substr($str, 1, -1);
        }
        // Unescape
        $str = str_replace(['\\n', '\\t', '\\"', '\\\\'], ["\n", "\t", '"', '\\'], $str);
        return $str;
    }

    private static function quote($str)
    {
        // Escape special characters
        $str = str_replace(['\\', '"', "\n", "\t"], ['\\\\', '\\"', '\\n', '\\t'], $str);
        return '"' . $str . '"';
    }
}
