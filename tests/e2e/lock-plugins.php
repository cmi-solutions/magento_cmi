<?php
// Test bench only: lets the composer.lock of an old Magento release install with Composer 2.
// Its Composer plugins (magento-composer-installer...) declare composer-plugin-api ^1.0 only; the
// bench installs with --no-plugins, so they never run, and their requirement is widened to
// Composer 2's plugin API. Every other package stays exactly as Magento released it.
$file = isset($argv[1]) ? $argv[1] : 'composer.lock';
$lock = json_decode(file_get_contents($file), true);
foreach (array('packages', 'packages-dev') as $section) {
    if (!isset($lock[$section])) {
        continue;
    }
    foreach ($lock[$section] as $i => $package) {
        if (isset($package['type']) && $package['type'] === 'composer-plugin' && isset($package['require']['composer-plugin-api'])) {
            $lock[$section][$i]['require']['composer-plugin-api'] = $package['require']['composer-plugin-api'] . ' || ^2.0';
            echo $package['name'], ' ', $package['version'], ": composer-plugin-api ", $lock[$section][$i]['require']['composer-plugin-api'], "\n";
        }
    }
}
file_put_contents($file, json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
