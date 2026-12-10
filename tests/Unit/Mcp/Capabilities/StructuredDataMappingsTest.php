<?php

use digitalastronaut\craftcoreseogeo\mcp\capabilities\StructuredDataMappings;

/**
 * `_serialize()` reads attributes off a real `StructuredDataMappingRecord` (an
 * `ActiveRecord`), which needs a booted app even for a freshly-constructed, unsaved instance -
 * `ActiveRecord::getDb()` reaches for `Yii::$app` just to resolve its table schema, the same
 * reason `StructuredDataServiceTest` excludes `renderProperties()` from this pure suite. Covered
 * here instead: the one genuinely pure piece, `_keyProperties()` - the bridge from the MCP tool
 * schemas' `list<{property, template}>` to the service's `array<property, {template}>` shape,
 * needed because a PHP array keyed by arbitrary property names has no clean fixed JSON Schema.
 */
function invokeStructuredDataMappingsMethod(string $method, array $args): mixed {
    return (new ReflectionMethod(StructuredDataMappings::class, $method))->invoke(new StructuredDataMappings(), ...$args);
}

function keyProperties(array $properties): array {
    return invokeStructuredDataMappingsMethod('_keyProperties', [$properties]);
}

it('keys a list of property/template pairs by property name', function() {
    $result = keyProperties([
        ['property' => 'name', 'template' => '{{ entry.title }}'],
        ['property' => 'offers', 'template' => "{{ craft.coreSeoGeo.createSchema('Offer') }}"],
    ]);

    expect($result)->toBe([
        'name' => ['template' => '{{ entry.title }}'],
        'offers' => ['template' => "{{ craft.coreSeoGeo.createSchema('Offer') }}"],
    ]);
});

it('keys an empty list to an empty array', function() {
    expect(keyProperties([]))->toBe([]);
});

it('lets a later duplicate property name overwrite an earlier one, keeping insertion order', function() {
    $result = keyProperties([
        ['property' => 'name', 'template' => 'first'],
        ['property' => 'name', 'template' => 'second'],
    ]);

    expect($result)->toBe(['name' => ['template' => 'second']]);
});
