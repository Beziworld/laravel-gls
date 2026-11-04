<?php

declare(strict_types=1);

arch('every source file declares strict types')
    ->expect('Beziworld\Gls')
    ->toUseStrictTypes();

arch('no debugging statements are left behind')
    ->expect(['dd', 'dump', 'ray', 'var_dump', 'print_r', 'die'])
    ->not->toBeUsed();

arch('data objects are immutable')
    ->expect('Beziworld\Gls\Data')
    ->toBeReadonly();

arch('exceptions share the package base exception')
    ->expect('Beziworld\Gls\Exceptions')
    ->toExtend('Beziworld\Gls\Exceptions\GlsException')
    ->ignoring('Beziworld\Gls\Exceptions\GlsException');
