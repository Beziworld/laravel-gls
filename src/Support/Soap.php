<?php

declare(strict_types=1);

namespace Beziworld\Gls\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Minimal SOAP 1.1 document/literal serializer and parser.
 *
 * Requests are built from plain arrays: a list under a key becomes repeated
 * elements with that name, booleans become "true"/"false" and nulls are
 * skipped. Every element is qualified with the service namespace, as the
 * ADE schema declares elementFormDefault="qualified". Responses are
 * converted back into arrays keyed by local element names; repeated
 * siblings become lists. ext-soap is not required, and the transport is the
 * Laravel HTTP client, which keeps calls fakeable.
 */
final class Soap
{
    public const string ENVELOPE_NS = 'http://schemas.xmlsoap.org/soap/envelope/';

    private const string PREFIX = 'ns1';

    /**
     * @param array<array-key, mixed> $parameters
     */
    public static function envelope(string $namespace, string $operation, array $parameters): string
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $envelope = $document->createElementNS(self::ENVELOPE_NS, 'soapenv:Envelope');
        $document->appendChild($envelope);
        $envelope->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:' . self::PREFIX, $namespace);
        $body = $document->createElementNS(self::ENVELOPE_NS, 'soapenv:Body');
        $envelope->appendChild($body);

        $root = $document->createElementNS($namespace, self::PREFIX . ':' . $operation);
        $body->appendChild($root);
        self::append($document, $root, $parameters, $namespace);

        return (string) $document->saveXML();
    }

    /**
     * Parses a SOAP response and returns the content of its first body element.
     *
     * @return array{fault: array{code: string, message: string, actor: ?string, detail: ?string}|null, body: array<array-key, mixed>}
     */
    public static function parse(string $xml): array
    {
        $document = new DOMDocument();

        if (trim($xml) === '' || ! @$document->loadXML($xml, LIBXML_NONET)) {
            return ['fault' => ['code' => 'Client', 'message' => 'The response is not valid XML.', 'actor' => null, 'detail' => null], 'body' => []];
        }

        $body = null;

        foreach ($document->getElementsByTagNameNS(self::ENVELOPE_NS, 'Body') as $candidate) {
            $body = $candidate;

            break;
        }

        $content = $body !== null ? self::firstElement($body) : null;

        if ($content === null) {
            return ['fault' => ['code' => 'Client', 'message' => 'The response has no SOAP body.', 'actor' => null, 'detail' => null], 'body' => []];
        }

        if ($content->localName === 'Fault') {
            $fault = self::toArray($content);
            $fault = is_array($fault) ? $fault : [];
            $code = is_string($fault['faultcode'] ?? null) ? trim($fault['faultcode']) : 'Server';

            return [
                'fault' => [
                    'code' => str_contains($code, ':') ? substr($code, (int) strrpos($code, ':') + 1) : $code,
                    'message' => is_string($fault['faultstring'] ?? null) ? trim($fault['faultstring']) : '',
                    'actor' => is_string($fault['faultactor'] ?? null) && trim($fault['faultactor']) !== '' ? trim($fault['faultactor']) : null,
                    'detail' => self::flatten($fault['detail'] ?? null),
                ],
                'body' => [],
            ];
        }

        $value = self::toArray($content);

        return ['fault' => null, 'body' => is_array($value) ? $value : ['value' => $value]];
    }

    /**
     * Normalises a node that may hold one element or a list of repeated elements into a list of arrays.
     *
     * @return list<array<array-key, mixed>>
     */
    public static function items(mixed $node, string $child = 'items'): array
    {
        if (! is_array($node)) {
            return [];
        }

        $items = $node[$child] ?? null;

        if (! is_array($items)) {
            return [];
        }

        $list = array_is_list($items) ? $items : [$items];

        return array_values(array_filter($list, is_array(...)));
    }

    /**
     * Normalises a node that may hold one scalar or a list of scalars into a list of strings.
     *
     * @return list<string>
     */
    public static function strings(mixed $node, string $child = 'items'): array
    {
        $values = is_array($node) ? ($node[$child] ?? []) : [];
        $values = is_array($values) ? $values : [$values];

        return array_values(array_map(strval(...), array_filter($values, static fn(mixed $item): bool => is_scalar($item) && (string) $item !== '')));
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private static function append(DOMDocument $document, DOMElement $parent, array $values, string $namespace): void
    {
        foreach ($values as $name => $value) {
            if ($value === null) {
                continue;
            }

            if (is_array($value) && $value !== [] && array_is_list($value)) {
                foreach ($value as $item) {
                    self::appendOne($document, $parent, (string) $name, $item, $namespace);
                }

                continue;
            }

            self::appendOne($document, $parent, (string) $name, $value, $namespace);
        }
    }

    private static function appendOne(DOMDocument $document, DOMElement $parent, string $name, mixed $value, string $namespace): void
    {
        if ($value === null) {
            return;
        }

        $element = $document->createElementNS($namespace, self::PREFIX . ':' . $name);
        $parent->appendChild($element);

        if (is_array($value)) {
            self::append($document, $element, $value, $namespace);

            return;
        }

        $text = match (true) {
            is_bool($value) => $value ? 'true' : 'false',
            is_float($value) => rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.'),
            is_scalar($value) => (string) $value,
            $value instanceof \Stringable => (string) $value,
            default => '',
        };

        $element->appendChild($document->createTextNode($text));
    }

    private static function firstElement(DOMNode $node): ?DOMElement
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement) {
                return $child;
            }
        }

        return null;
    }

    private static function flatten(mixed $value): ?string
    {
        if (is_string($value)) {
            return trim($value) !== '' ? trim($value) : null;
        }

        if (! is_array($value)) {
            return null;
        }

        $parts = [];

        array_walk_recursive($value, static function (mixed $item) use (&$parts): void {
            if (is_scalar($item) && trim((string) $item) !== '') {
                $parts[] = trim((string) $item);
            }
        });

        return $parts !== [] ? implode('; ', $parts) : null;
    }

    /**
     * @return array<array-key, mixed>|string|null
     */
    private static function toArray(DOMElement $element): array|string|null
    {
        $children = [];

        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement) {
                $children[] = $child;
            }
        }

        if ($children === []) {
            $nil = $element->getAttributeNS('http://www.w3.org/2001/XMLSchema-instance', 'nil');

            return $nil === 'true' ? null : $element->textContent;
        }

        $grouped = [];

        foreach ($children as $child) {
            $grouped[(string) $child->localName][] = self::toArray($child);
        }

        return array_map(static fn(array $values): mixed => count($values) > 1 ? $values : $values[0], $grouped);
    }
}
