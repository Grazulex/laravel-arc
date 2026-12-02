<?php

declare(strict_types=1);

namespace Grazulex\LaravelArc\Support\Export;

use SimpleXMLElement;

/**
 * Escaping helpers for the text export formats (XML, YAML, TOML).
 *
 * Keys and values of a DTO may come from user input (array fields), so they are
 * never written raw into the structure of the exported document.
 */
final class FormatEscaper
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    /**
     * Add a child element named after an array key.
     *
     * Numeric keys become <item>; keys that are not valid XML names become
     * <item key="..."> so they cannot alter the document structure.
     */
    public static function addXmlChild(SimpleXMLElement $parent, int|string $key, ?string $value = null): SimpleXMLElement
    {
        $key = (string) $key;
        $isName = preg_match('/^[A-Za-z_][A-Za-z0-9._-]*$/', $key) === 1;

        $child = $parent->addChild($isName ? $key : 'item', $value);

        if (! $isName && ! ctype_digit($key)) {
            $child->addAttribute('key', $key);
        }

        return $child;
    }

    /**
     * Quote a YAML mapping key unless it is a plain identifier-like key.
     */
    public static function yamlKey(int|string $key): string
    {
        $key = (string) $key;

        return preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.-]*$/', $key) === 1 ? $key : self::doubleQuoted($key);
    }

    /**
     * Render a string as a YAML double-quoted scalar.
     */
    public static function yamlString(string $value): string
    {
        return self::doubleQuoted($value);
    }

    /**
     * Quote a TOML key unless it is a bare key.
     */
    public static function tomlKey(int|string $key): string
    {
        $key = (string) $key;

        return preg_match('/^[A-Za-z0-9_-]+$/', $key) === 1 ? $key : self::doubleQuoted($key);
    }

    /**
     * Render a string as a TOML basic string.
     */
    public static function tomlString(string $value): string
    {
        return self::doubleQuoted($value);
    }

    /**
     * JSON string escaping is valid for YAML double-quoted scalars and TOML basic strings.
     */
    private static function doubleQuoted(string $value): string
    {
        return str_replace("\x7F", '\u007F', (string) json_encode($value, self::JSON_FLAGS));
    }
}
