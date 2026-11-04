<?php

declare(strict_types=1);

arch('every source file declares strict types')
    ->expect('Beziworld\Ksef')
    ->toUseStrictTypes();

arch('no debugging statements are left behind')
    ->expect(['dd', 'dump', 'ray', 'var_dump', 'print_r', 'die'])
    ->not->toBeUsed();

arch('data objects are immutable')
    ->expect('Beziworld\Ksef\Data')
    ->toBeReadonly();

arch('exceptions share the package base exception')
    ->expect('Beziworld\Ksef\Exceptions')
    ->toExtend('Beziworld\Ksef\Exceptions\KsefException')
    ->ignoring('Beziworld\Ksef\Exceptions\KsefException');
