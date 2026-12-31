<?php

namespace App\Builders;

class FormLayerBuilder
{
    const LAYER_TYPE_TEXT = 'text';

    const LAYER_TYPE_IMAGE = 'image';

    const LAYER_TYPE_EMPTY = 'empty';

    const LAYER_TYPE_QR_CODE = 'qr_code';

    const LAYER_TYPE_BARCODE = 'barcode';

    public function __construct(
        private array $layer
    ) {}

    /**
     * The property that holds the content of each layer type. The order is the
     * order in which typeOf() looks for a property.
     */
    private const CONTENT_PROPERTIES = [
        self::LAYER_TYPE_TEXT => 'textContent',
        self::LAYER_TYPE_IMAGE => 'backgroundImage',
        self::LAYER_TYPE_EMPTY => 'backgroundColor',
        self::LAYER_TYPE_QR_CODE => 'qrContent',
        self::LAYER_TYPE_BARCODE => 'barcodeContent',
    ];

    /**
     * The type of a layer for a form. The API accepts a layer with no `type`,
     * and the renderer draws it from its properties. So the properties also
     * give the type here. A layer with no known property has no form field.
     *
     * A QR code or a barcode always needs its `type`, because the renderer
     * does not draw a code without it.
     */
    public static function typeOf(array $layer): ?string
    {
        if (isset($layer['type'])) {
            return $layer['type'];
        }

        foreach ([self::LAYER_TYPE_TEXT, self::LAYER_TYPE_IMAGE, self::LAYER_TYPE_EMPTY] as $type) {
            if (self::propertyValue($layer, self::CONTENT_PROPERTIES[$type]) !== null) {
                return $type;
            }
        }

        return null;
    }

    public function parse()
    {
        $type = self::typeOf($this->layer);
        $property = self::CONTENT_PROPERTIES[$type] ?? null;

        return [
            'key' => $this->layer['key'],
            'type' => $type,
            'default_value' => $property ? self::propertyValue($this->layer, $property) : null,
            'content_type' => $type === self::LAYER_TYPE_QR_CODE
                ? self::propertyValue($this->layer, 'qrContentType')
                : null,
        ];
    }

    private static function propertyValue(array $layer, string $name): mixed
    {
        return collect($layer['properties'] ?? [])->firstWhere('name', $name)['value'] ?? null;
    }
}
