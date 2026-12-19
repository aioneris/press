<?php

namespace App\Support;

use DOMDocument;
use DOMElement;

/**
 * The two-factor QR code Fortify draws, with everything but plain shapes
 * removed, so it is safe to show inline.
 */
class QrCodeSvg
{
    public static function sanitize(string $svg): string
    {
        $document = new DOMDocument;

        if (! @$document->loadXML($svg, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return '';
        }

        if ($document->documentElement?->tagName !== 'svg') {
            return '';
        }

        $allowedElements = ['svg', 'g', 'path', 'rect', 'circle', 'line', 'polyline', 'polygon'];
        $allowedAttributes = [
            'xmlns',
            'width',
            'height',
            'viewBox',
            'viewbox',
            'fill',
            'fill-rule',
            'clip-rule',
            'stroke',
            'stroke-width',
            'stroke-linecap',
            'stroke-linejoin',
            'd',
            'x',
            'y',
            'x1',
            'y1',
            'x2',
            'y2',
            'rx',
            'ry',
            'cx',
            'cy',
            'r',
            'points',
        ];

        self::sanitizeElement($document->documentElement, $allowedElements, $allowedAttributes);

        return $document->saveXML($document->documentElement) ?: '';
    }

    /**
     * @param  array<int, string>  $allowedElements
     * @param  array<int, string>  $allowedAttributes
     */
    private static function sanitizeElement(DOMElement $element, array $allowedElements, array $allowedAttributes): void
    {
        foreach (iterator_to_array($element->childNodes) as $child) {
            if (! $child instanceof DOMElement) {
                $element->removeChild($child);

                continue;
            }

            if (! in_array($child->tagName, $allowedElements, true)) {
                $element->removeChild($child);

                continue;
            }

            self::sanitizeElement($child, $allowedElements, $allowedAttributes);
        }

        foreach (iterator_to_array($element->attributes) as $attribute) {
            // Scaling and moving only: without them the code is drawn tiny in a corner.
            $placement = $attribute->name === 'transform' && preg_match('/^(\s*(scale|translate)\([\d\s.,-]+\))+\s*$/', $attribute->value) === 1;

            if (! $placement && ! in_array($attribute->name, $allowedAttributes, true)) {
                $element->removeAttributeNode($attribute);
            }
        }
    }
}
