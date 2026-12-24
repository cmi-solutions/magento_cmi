<?php

/**
 * CMI's "ver3" signature, written from CMI's integration specification (V2.0, sections 4.1.4 and
 * 4.2.4) and NOT from the module. The mock signs and verifies with this file only, so a mistake in
 * the module's own signature code shows up as a refused form or a refused callback instead of
 * being reproduced on both sides. Do not replace it with a call to the module.
 *
 * Specification: every posted value, in the alphabetical order (A to Z) of the parameter names,
 * joined with "|", then the store key; "\" written "\\" and "|" written "\|"; "encoding" and
 * "hash" ignored; base64 of the raw SHA-512.
 *
 * Known weakness of ver3, on purpose reproduced here: the parameter NAMES are not signed.
 */

/** @param array<string, scalar> $fields */
function cmi_ver3_plaintext(array $fields, string $storeKey): string
{
    $rows = [];
    foreach ($fields as $name => $value) {
        $key = strtolower((string) $name);
        if ($key !== 'encoding' && $key !== 'hash') {
            $rows[] = [(string) $name, (string) $value];
        }
    }
    usort($rows, static function (array $a, array $b): int {
        return strnatcasecmp($a[0], $b[0]);
    });
    $parts = array_column($rows, 1);
    $parts[] = $storeKey;

    return implode('|', array_map(static function (string $part): string {
        return strtr($part, ['\\' => '\\\\', '|' => '\\|']);
    }, $parts));
}

/** @param array<string, scalar> $fields */
function cmi_ver3_hash(array $fields, string $storeKey): string
{
    return base64_encode(hash('sha512', cmi_ver3_plaintext($fields, $storeKey), true));
}
