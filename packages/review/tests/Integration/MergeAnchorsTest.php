<?php

declare(strict_types=1);

use Vaulter\EditorPro\Review\Suggestions\ReviewMergeGuard;

it('detects overlap between local edit and remote review suggestion', function (): void {
    $guard = new ReviewMergeGuard;
    $base = ['blocks' => [['id' => 'a', 'text' => 'А'], ['id' => 'b', 'text' => 'Б']]];
    $local = ['blocks' => [['id' => 'a', 'text' => 'Ю'], ['id' => 'b', 'text' => 'Б']]];
    $remote = ['blocks' => [['id' => 'a', 'text' => 'А'], ['id' => 'b', 'text' => 'Б!']], 'suggestions' => [['s', 'a', 0, 1]]];
    $candidate = ['blocks' => [['id' => 'a', 'text' => 'Ю'], ['id' => 'b', 'text' => 'Б!']]];

    $result = $guard->evaluate($base, $local, $remote, $candidate);
    expect($result['ok'])->toBeFalse();
    expect($result['reason'])->toBe('review_overlap');
});

it('allows merge when local edit does not overlap review suggestion', function (): void {
    $guard = new ReviewMergeGuard;
    $base = ['blocks' => [['id' => 'a', 'text' => 'А'], ['id' => 'b', 'text' => 'Б']]];
    $local = ['blocks' => [['id' => 'a', 'text' => 'А!'], ['id' => 'b', 'text' => 'Б']]];
    $remote = ['blocks' => [['id' => 'a', 'text' => 'А'], ['id' => 'b', 'text' => 'Б!']], 'suggestions' => [['s', 'a', 0, 1]]];
    $candidate = ['blocks' => [['id' => 'a', 'text' => 'А!'], ['id' => 'b', 'text' => 'Б!']]];

    $result = $guard->evaluate($base, $local, $remote, $candidate);
    expect($result['ok'])->toBeTrue();
});

it('blocks malformed suggestion ranges and duplicate block identifiers', function (): void {
    $guard = new ReviewMergeGuard;
    $block = ['id' => 'a', 'text' => 'A'];
    $base = ['blocks' => [$block]];
    $local = ['blocks' => [$block, $block]];
    expect($guard->evaluate($base, $local, ['suggestions' => [['s', 'a', 0, 1]]], [])['ok'])->toBeFalse();
    expect($guard->evaluate($base, $base, ['suggestions' => [['s', 'a', 1, 0]]], [])['ok'])->toBeFalse();
});
