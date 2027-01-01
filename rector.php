<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\Php55\Rector\String_\StringClassNameToClassConstantRector;
use Rector\Set\ValueObject\SetList;
use Rector\TypeDeclaration\Rector\ArrowFunction\AddArrowFunctionReturnTypeRector;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
    ])
    ->withPhpSets()
    ->withSets([
        SetList::CODE_QUALITY,
        SetList::DEAD_CODE,
        SetList::TYPE_DECLARATION,
        SetList::PRIVATIZATION,
    ])
    ->withSkip([
        // Class names in strings are fixtures, printed messages or generated code:
        // rewriting them hurts readability and can drop the leading backslash.
        StringClassNameToClassConstantRector::class,
        // Skip specific rules
        // \Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPromotedPropertyRector::class,
        AddArrowFunctionReturnTypeRector::class => [
            __DIR__ . '/tests',
        ],
    ])
    ->withImportNames(removeUnusedImports: false);
