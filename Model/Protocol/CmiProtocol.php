<?php

declare(strict_types=1);

/**
 * CMI payment module for Magento 2.
 *
 * @author    CMI
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0 (AFL-3.0)
 */

namespace CMI\Payment\Model\Protocol;

/**
 * CMI message formats: request and callback signatures, XML API requests, cleaned values.
 *
 * No Magento call in here, so the unit tests run this exact code.
 */
class CmiProtocol
{
    public const OID_MAX_LENGTH = 64;

    /**
     * Fields a CMI result must carry, each exactly once and under its own name, with exactly the
     * value the shop put in the form it answers. See bindingError().
     */
    public const BOUND_FIELDS = ['oid', 'amount', 'currency', 'clientid', 'okUrl', 'failUrl', 'callbackUrl', 'shopurl', 'AutoRedirect', 'CallbackResponse'];

    /**
     * Signature of the payment form sent to CMI (hashAlgorithm "ver3"), as in CMI's PHP example:
     * fields in natural case-insensitive order, values HTML-decoded and trimmed, "hash" and
     * "encoding" left out, the store key appended, SHA-512, base64.
     *
     * @param array<string, scalar> $fields
     */
    public static function requestHash(array $fields, string $storeKey): string
    {
        // Explicit flags: PHP 8.1 changed html_entity_decode()'s defaults, and the signature
        // must be the same on every PHP version (these are the PHP 8.1+ defaults).
        $flags = ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401;

        return self::hash($fields, $storeKey, static function ($value) use ($flags): string {
            return trim(html_entity_decode(html_entity_decode((string) $value, $flags, 'UTF-8'), $flags, 'UTF-8'));
        });
    }

    /**
     * Whether the amount CMI approved is the amount sent. A payment started with version 1.x
     * may have been converted with slightly different rounding: 1% tolerance for those.
     */
    public static function amountMatches(float $approved, float $sent, bool $legacy = false): bool
    {
        if ($sent <= 0) {
            return false;
        }
        $tolerance = $legacy ? max(0.01, round($sent * 0.01, 2)) : 0.009;

        return abs(round($approved, 2) - round($sent, 2)) <= $tolerance;
    }

    /**
     * Signature CMI puts on a server callback or a browser return, as in CMI's callback example:
     * one trailing line break removed and HTML entities decoded, nothing trimmed.
     *
     * @param array<string, scalar> $fields every POST field received
     */
    public static function callbackHash(array $fields, string $storeKey): string
    {
        return self::hash(self::signedValues($fields), $storeKey, static function ($value): string {
            return (string) $value;
        });
    }

    /**
     * The values of a callback exactly as its signature covers them (one trailing line break
     * removed, HTML entities decoded). The module must act on these, never on the raw values:
     * "&#51;" and "3" give the same signature.
     *
     * @param array<string, scalar> $fields
     *
     * @return array<string, string>
     */
    public static function signedValues(array $fields): array
    {
        $values = [];
        foreach ($fields as $name => $value) {
            $values[(string) $name] = html_entity_decode((string) preg_replace("/\n$/", '', (string) $value), ENT_QUOTES, 'UTF-8');
        }

        return $values;
    }

    /**
     * The values of the fields called $name in any letter case ("oid", "OID"...): a name sent
     * twice in two cases must never let one copy be checked and the other one used.
     *
     * @param array<string, string> $fields
     *
     * @return string[]
     */
    public static function valuesNamed(array $fields, string $name): array
    {
        $values = [];
        foreach ($fields as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                $values[] = (string) $value;
            }
        }

        return $values;
    }

    /** The value of a field present exactly once (any letter case), else null. */
    public static function single(array $fields, string $name): ?string
    {
        $values = self::valuesNamed($fields, $name);

        return count($values) === 1 ? $values[0] : null;
    }

    /**
     * Why a CMI result signed with the store key is not CMI's answer to the form it names ('' when it is).
     *
     * CMI's "ver3" signature covers the values in the order of the field names, never the names
     * themselves, and the shop's own form is signed the same way with the same key. A valid
     * signature alone therefore does not prove that "ProcReturnCode" or "amount" hold what their
     * names say: the fields of the shop's form, or of another CMI result, can be renamed into an
     * approval without changing the signature. A result is only accepted for a form when each of
     * BOUND_FIELDS is present once, under its own name, with exactly the value sent. Renaming
     * keeps the values in their order, so these fields stay where they are: the customer's values
     * (name, address, phone, e-mail, cardholder name) can neither take their places nor
     * reproduce shopurl, which holds the form's random nonce. AutoRedirect and CallbackResponse
     * ("true") are bound too, and no customer value is "true" (customerValue()), so that no value
     * between "amount" and "callbackUrl" can be renamed into CMI's callbackCall=true.
     *
     * @param array<string, string> $signed   signed values of the result (signedValues())
     * @param array<string, string> $expected BOUND_FIELDS => the value sent in the form
     */
    public static function bindingError(array $signed, array $expected): string
    {
        foreach (self::BOUND_FIELDS as $name) {
            $value = self::single($signed, $name);
            if ($value === null) {
                return 'missing_or_repeated_' . strtolower($name);
            }
            $sent = (string) ($expected[$name] ?? '');
            $same = $name === 'amount' ? self::sameAmount($value, $sent) : ($sent !== '' && hash_equals($sent, trim($value)));
            if (!$same) {
                return 'different_' . strtolower($name);
            }
        }
        $returnOids = self::valuesNamed($signed, 'ReturnOid');
        if (count($returnOids) > 1 || ($returnOids && trim($returnOids[0]) !== '' && trim($returnOids[0]) !== (string) $expected['oid'])) {
            return 'different_returnoid';
        }

        return '';
    }

    /**
     * Whether a bound result reports an approved payment: ProcReturnCode 00, Response Approved and
     * CMI's TransId, each once. CMI sends all three with every approval.
     */
    public static function isApproval(array $signed): bool
    {
        return self::single($signed, 'ProcReturnCode') === '00'
            && strcasecmp(trim((string) self::single($signed, 'Response')), 'Approved') === 0
            && trim((string) self::single($signed, 'TransId')) !== '';
    }

    /** Two amounts written as CMI writes them ("170.00"), equal to the centime. No tolerance. */
    public static function sameAmount(string $received, string $sent): bool
    {
        $minor = static function (string $amount): ?int {
            $amount = trim($amount);
            if (!preg_match('/^(\d{1,12})(?:\.(\d{1,2}))?$/', $amount, $parts)) {
                return null;
            }

            return (int) $parts[1] * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
        };
        $a = $minor($received);
        $b = $minor($sent);

        return $a !== null && $b !== null && $a > 0 && $a === $b;
    }

    /**
     * A customer value sent to CMI, prefixed with a label when it could stand for one of CMI's
     * values.
     *
     * The form's names are not signed either: renamed before it reaches CMI, any field sorted
     * before "clientid" could stand for "amount" (the customer's city "1", for example) and CMI
     * would charge that; renamed in CMI's result, a value "true" could stand for CMI's
     * callbackCall. None of the customer's values may therefore look like a number or be
     * "true" / "false".
     */
    public static function customerValue(string $value, string $label): string
    {
        return preg_match('/^\s*([+-]?(\d|\.\d|0x|(nan|inf|infinity)\b)|(true|false)\s*$)/i', $value) ? $label . ' ' . $value : $value;
    }

    /** Whether a received OrderId is well-formed: letters, digits, "-" and "_", 64 at most. */
    public static function isWellFormedOid(string $oid): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9_-]{1,' . self::OID_MAX_LENGTH . '}$/', $oid);
    }

    /** Whether a received signature matches, compared in constant time. */
    public static function isValidCallback(array $fields, string $storeKey): bool
    {
        $received = '';
        foreach ($fields as $name => $value) {
            if (strtolower((string) $name) === 'hash') {
                $received = (string) $value;
            }
        }
        if ($received === '' || $storeKey === '') {
            return false;
        }

        return hash_equals(self::callbackHash($fields, $storeKey), $received);
    }

    private static function hash(array $fields, string $storeKey, callable $prepare): string
    {
        $names = array_map('strval', array_keys($fields));
        natcasesort($names);
        $plain = '';
        foreach ($names as $name) {
            if (in_array(strtolower($name), ['hash', 'encoding'], true)) {
                continue;
            }
            $plain .= self::escape($prepare($fields[$name])) . '|';
        }
        $plain .= self::escape($storeKey);

        return base64_encode((string) pack('H*', hash('sha512', $plain)));
    }

    private static function escape(string $value): string
    {
        return str_replace('|', '\\|', str_replace('\\', '\\\\', $value));
    }

    /**
     * Remove accents and keep only [a-zA-Z0-9_ -], as CMI's PHP example does for names and
     * addresses. Text without Latin letters (for example Arabic) comes out empty.
     */
    public static function withoutAccents(string $text): string
    {
        $text = htmlentities($text, ENT_NOQUOTES, 'UTF-8');
        $text = (string) preg_replace('#&([A-Za-z])(?:acute|cedil|caron|circ|grave|orn|ring|slash|th|tilde|uml);#', '\1', $text);
        $text = (string) preg_replace('#&([A-Za-z]{2})(?:lig);#', '\1', $text);
        $text = (string) preg_replace('#&[^;]+;#', '', $text);
        $text = (string) preg_replace('/[^a-zA-Z0-9_ -]/', '', $text);

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    /** Phone number for CMI: digits, spaces and a leading "+" kept. */
    public static function cleanPhone(string $phone): string
    {
        $phone = trim($phone);
        $plus = strpos($phone, '+') === 0 ? '+' : '';

        return $plus . trim((string) preg_replace('/[^0-9 ]/', '', $phone));
    }

    /** Whether a customer name still has Latin letters once cleaned for CMI. */
    public static function hasLatinName(string $name): bool
    {
        return trim(self::withoutAccents($name), ' -_') !== '';
    }

    /** An order identifier CMI accepts: letters, digits, "-" and "_", 64 characters at most. */
    public static function sanitizeOid(string $rawOid): string
    {
        return substr((string) preg_replace('/[^a-zA-Z0-9_-]/', '', self::withoutAccents($rawOid)), 0, self::OID_MAX_LENGTH);
    }

    /**
     * XML request for CMI's API, every value escaped.
     *
     * @param string $type PostAuth, Void, Credit, ORDERSTATUS or ORDERHISTORY
     * @param string|null $total amount ("150.00"): partial PostAuth, Credit (required)
     * @param string|null $currency ISO 4217 numeric code, for Credit ("504")
     *
     * @return string|null the XML, or null for an unknown type
     */
    public static function xmlRequest(string $type, string $username, string $password, string $clientId, string $orderId, ?string $total = null, ?string $currency = null): ?string
    {
        $e = static function (string $value): string {
            return htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        };
        $head = '<?xml version="1.0" encoding="UTF-8"?><CC5Request>'
            . '<Name>' . $e($username) . '</Name>'
            . '<Password>' . $e($password) . '</Password>'
            . '<ClientId>' . $e($clientId) . '</ClientId>';
        $oid = '<OrderId>' . $e($orderId) . '</OrderId>';

        switch ($type) {
            case 'Void':
                return $head . '<Type>Void</Type>' . $oid . '</CC5Request>';
            case 'PostAuth':
                return $head . '<Type>PostAuth</Type>' . $oid
                    . ($total !== null ? '<Total>' . $e($total) . '</Total>' : '')
                    . '</CC5Request>';
            case 'Credit':
                return $head . '<Type>Credit</Type>'
                    . '<Total>' . $e((string) $total) . '</Total>'
                    . '<Currency>' . $e((string) $currency) . '</Currency>'
                    . $oid . '</CC5Request>';
            case 'ORDERSTATUS':
            case 'ORDERHISTORY':
                return $head . $oid . '<Extra><' . $type . '>QUERY</' . $type . '></Extra></CC5Request>';
        }

        return null;
    }

    /** Amount as CMI expects it: two decimals, dot separator, no thousands separator. */
    public static function formatAmount(float $amount): string
    {
        return number_format(round($amount, 2), 2, '.', '');
    }
}
