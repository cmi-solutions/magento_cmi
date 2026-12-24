<?php
// Test bench only (read from stdin by install.sh): Magento 2.0 to 2.2 read vendor/composer/installed.json
// with the composer/composer library they ship (1.0 to 1.4), which predates the format Composer 2
// writes ({"packages": [...]}). Composer 1.10 and later read both, so only older libraries need
// the file in Composer 1's format (the plain list of packages).
$file = '/var/www/html/vendor/composer/installed.json';
$data = json_decode(file_get_contents($file), true);
if (!isset($data['packages'])) {
    exit(0);
}
$library = null;
foreach ($data['packages'] as $package) {
    if ($package['name'] === 'composer/composer') {
        $library = $package['version_normalized'];
    }
}
if ($library !== null && version_compare($library, '1.10.0.0', '<')) {
    file_put_contents($file, json_encode($data['packages'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    echo "installed.json in Composer 1's format (composer/composer $library)\n";
}
