<?php

/**
 * Checks that every text of the module is translated in i18n/fr_FR.csv and i18n/ar_SA.csv,
 * with the same placeholders (%1, %2...), and that no translation is left unused.
 *
 *   php tools/i18n-check.php           check (exit 1 on a problem)
 *   php tools/i18n-check.php --missing print the missing texts as CSV lines
 */
$root = dirname(__DIR__);
// No escape character in the CSV files (backslashes are plain text). PHP before 7.4 needs one: the
// translations hold no backslash, so its default reads them the same.
const CSV_ESCAPE = PHP_VERSION_ID >= 70400 ? '' : '\\';
$texts = [];

$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($iterator as $file) {
    $path = str_replace('\\', '/', $file->getPathname());
    if (preg_match('#/(\.git|tests|tools|vendor|docs)/#', $path)) {
        continue;
    }
    $source = (string) file_get_contents($path);
    $extension = $file->getExtension();
    if (in_array($extension, ['php', 'phtml'], true)) {
        // __('...') with single or double quotes, also $this->t('...') of the services.
        preg_match_all('/(?:\b__|->t)\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'/s', $source, $single);
        foreach ($single[1] as $text) {
            $texts[stripcslashes(str_replace("\\'", "'", $text))] = true;
        }
        preg_match_all('/(?:\b__|->t)\(\s*"((?:[^"\\\\]|\\\\.)*)"/s', $source, $double);
        foreach ($double[1] as $text) {
            $texts[stripcslashes($text)] = true;
        }
    } elseif ($extension === 'html') {
        preg_match_all('/i18n:\s*\'((?:[^\'\\\\]|\\\\.)*)\'/', $source, $i18n);
        preg_match_all('/\$t\(\'((?:[^\'\\\\]|\\\\.)*)\'\)/', $source, $t);
        foreach (array_merge($i18n[1], $t[1]) as $text) {
            $texts[str_replace("\\'", "'", $text)] = true;
        }
    } elseif ($extension === 'xml') {
        $document = new DOMDocument();
        if (!@$document->loadXML($source)) {
            continue;
        }
        $xpath = new DOMXPath($document);
        // system.xml: label/comment of elements with translate="..."; ui components and acl: translate attributes.
        foreach ($xpath->query('//*[@translate]') as $node) {
            /** @var DOMElement $node */
            foreach (preg_split('/\s+/', trim($node->getAttribute('translate'))) as $name) {
                if ($node->hasAttribute($name)) {
                    $texts[$node->getAttribute($name)] = true;
                }
                foreach ($node->childNodes as $child) {
                    if ($child instanceof DOMElement && $child->tagName === $name && trim($child->textContent) !== '') {
                        $texts[trim($child->textContent)] = true;
                    }
                }
                if ($node->getAttribute('translate') === 'true' && trim($node->textContent) !== '') {
                    $texts[trim($node->textContent)] = true;
                }
            }
        }
        // acl.xml: the titles of the module's resources (Magento 2.0's schema has no translate attribute).
        if (substr($path, -8) === '/acl.xml') {
            foreach ($xpath->query('//resource[starts-with(@id, "CMI_Payment::")][@title]') as $node) {
                $texts[$node->getAttribute('title')] = true;
            }
        }
    }
}
// Status labels written by the data patch and by the setting "Order status after capture".
foreach (['Awaiting CMI payment', 'CMI payment declined', 'CMI payment authorized (to confirm)', 'Waiting CMI validation'] as $label) {
    $texts[$label] = true;
}
unset($texts['%1'], $texts['']);
// Magento's own texts, translated by Magento's language packs: the module must not override them.
foreach (['Place Order', 'Processing', 'Paid', 'Delivered', 'Back', 'Order', 'Refund', 'Confirm', 'Void', 'Cancel'] as $core) {
    unset($texts[$core]);
}
ksort($texts);

if (in_array('--missing', $argv, true)) {
    $known = read($root . '/i18n/fr_FR.csv');
    $out = fopen('php://stdout', 'w');
    foreach (array_keys($texts) as $text) {
        if (!isset($known[$text])) {
            fputcsv($out, [$text, ''], ',', '"', CSV_ESCAPE);
        }
    }
    exit(0);
}

$problems = [];
foreach (['fr_FR', 'ar_SA'] as $locale) {
    $file = $root . '/i18n/' . $locale . '.csv';
    $translations = read($file);
    foreach (array_keys($texts) as $text) {
        if (!isset($translations[$text]) || trim($translations[$text]) === '') {
            $problems[] = "$locale: missing \"$text\"";
        } elseif (placeholders($text) !== placeholders($translations[$text])) {
            $problems[] = "$locale: placeholders differ in \"$text\"";
        }
    }
    foreach (array_keys($translations) as $text) {
        if (!isset($texts[$text])) {
            $problems[] = "$locale: unused \"$text\"";
        }
    }
}
echo sprintf("%d texts, %d problem(s).\n", count($texts), count($problems));
foreach ($problems as $problem) {
    echo '  ' . $problem . "\n";
}
exit($problems ? 1 : 0);

/**
 * @return array<string, string>
 * @param string $file
 */
function read($file)
{
    $file = (string) $file;
    $rows = [];
    if (!is_file($file)) {
        return $rows;
    }
    $handle = fopen($file, 'r');
    while (($row = fgetcsv($handle, 0, ',', '"', CSV_ESCAPE)) !== false) {
        if (count($row) >= 2) {
            $rows[$row[0]] = $row[1];
        }
    }
    fclose($handle);

    return $rows;
}

/**
 * @return string[]
 * @param string $text
 */
function placeholders($text)
{
    $text = (string) $text;
    preg_match_all('/%\d+/', $text, $matches);
    $found = array_unique($matches[0]);
    sort($found);

    return $found;
}
