<?php

declare(strict_types=1);

use Packman\DevTools\Rector\PackmanRectorSet;
use Packman\DevTools\Rector\Rules\Boundaries\BoundarySafeStringClassRector;
use Rector\CodeQuality\Rector\Catch_\ThrowWithPreviousExceptionRector;
use Rector\CodeQuality\Rector\Concat\DirnameDirConcatStringToDirectStringPathRector;
use Rector\CodeQuality\Rector\Identical\SimplifyBoolIdenticalTrueRector;
use Rector\CodeQuality\Rector\If_\ExplicitNullableObjectInstanceRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveEmptyClassMethodRector;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPublicMethodParameterRector;
use Rector\DeadCode\Rector\FunctionLike\NarrowWideUnionReturnTypeRector;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\TypeDeclaration\Rector\ClassMethod\NarrowObjectReturnTypeRector;

return static function (RectorConfig $rectorConfig): void {
    $rectorConfig->disableParallel();
    $rectorConfig->paths([
        __DIR__.'/packages/contracts/src',
        __DIR__.'/packages/review/src',
        __DIR__.'/packages/review/config',
        __DIR__.'/packages/review/database',
        __DIR__.'/packages/review/routes',
        __DIR__.'/packages/exchange/src',
        __DIR__.'/packages/exchange/config',
        __DIR__.'/packages/exchange/database',
        __DIR__.'/packages/exchange/routes',
    ]);
    $rectorConfig->importNames(importDocBlockNames: false);
    $rectorConfig->removeUnusedImports();

    PackmanRectorSet::configure($rectorConfig, [
        ExplicitNullableObjectInstanceRector::class,
        RemoveEmptyClassMethodRector::class,
        RemoveUnusedPublicMethodParameterRector::class,
        NarrowObjectReturnTypeRector::class,
        NarrowWideUnionReturnTypeRector::class,
        ThrowWithPreviousExceptionRector::class,
        SimplifyBoolIdenticalTrueRector::class,
        // PluginManifest::resourceRoot rejects paths containing '..' segments.
        DirnameDirConcatStringToDirectStringPathRector::class,
    ]);

    $rectorConfig->ruleWithConfiguration(ClassPropertyAssignToConstructorPromotionRector::class, [
        ClassPropertyAssignToConstructorPromotionRector::RENAME_PROPERTY => false,
    ]);

    $rectorConfig->skip([
        '*/Fixtures/*',
        '*/Stubs/*',
        // Optional sibling Sheets integration intentionally references Sheets classes as strings.
        BoundarySafeStringClassRector::class => [
            __DIR__.'/packages/review/src/Approvals/WorkbookApprovalSourceVerifier.php',
        ],
    ]);
};
