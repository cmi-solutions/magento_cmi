<?php
// Validates every XML file of a module against the schemas of the Magento it runs in.
// Run by run.sh in each shop: php /cmi-tests/xml-check.php /var/www/html/app/code/CMI/Payment
// An invalid acl.xml (for example) makes Magento unable to sign any admin in, in developer mode.
require '/var/www/html/app/bootstrap.php';
$resolver = new \Magento\Framework\Config\Dom\UrnResolver();
libxml_set_external_entity_loader([$resolver, "registerEntityLoader"]);
$root = rtrim($argv[1], '/');
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$problems = 0;
foreach ($it as $file) {
    $path = $file->getPathname();
    if (substr($path, -4) !== '.xml' || preg_match('#/(tests|tools|\.git)/#', $path)) {
        continue;
    }
    $dom = new DOMDocument();
    $dom->load($path);
    $schema = $dom->documentElement->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'noNamespaceSchemaLocation');
    $rel = substr($path, strlen($root) + 1);
    if ($schema === '') {
        echo "  (no schema) $rel\n";
        continue;
    }
    try {
        $xsd = strpos($schema, 'urn:') === 0 ? $resolver->getRealPath($schema) : $schema;
    } catch (\Exception $e) {
        echo "  FAIL $rel: schema $schema not found in this Magento\n";
        $problems++;
        continue;
    }
    libxml_use_internal_errors(true);
    libxml_clear_errors();
    $checked = isset($checked) ? $checked + 1 : 1;
    if (!$dom->schemaValidate($xsd)) {
        foreach (libxml_get_errors() as $error) {
            echo "  FAIL $rel:{$error->line}: " . trim($error->message) . "\n";
            $problems++;
        }
    }
}
echo "XML files valid against this Magento's schemas: " . ($problems ? "$problems problem(s)" : (isset($checked) ? $checked : 0) . ' files') . "\n";
exit($problems ? 1 : 0);
