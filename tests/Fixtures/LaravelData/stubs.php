<?php

declare(strict_types=1);

/*
 * Minimal stand-ins for the spatie/laravel-data classes used by the test fixtures.
 * spatie/laravel-data is not a dependency: these are only declared when the real classes are missing.
 * Attributes do not need stubs, Reflection reads them without loading their class.
 */

namespace Spatie\LaravelData;

use ArrayIterator;
use IteratorAggregate;
use Traversable;

if (! class_exists(Data::class)) {
    abstract class Data {}
}

if (! class_exists(Optional::class)) {
    final class Optional {}
}

if (! class_exists(Lazy::class)) {
    abstract class Lazy {}
}

if (! class_exists(DataCollection::class)) {
    /**
     * @implements IteratorAggregate<int, mixed>
     */
    final class DataCollection implements IteratorAggregate
    {
        public function getIterator(): Traversable
        {
            return new ArrayIterator([]);
        }
    }
}
