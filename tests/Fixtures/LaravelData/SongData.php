<?php

declare(strict_types=1);

namespace Tests\Fixtures\LaravelData;

use Spatie\LaravelData\Data;

require_once __DIR__.'/stubs.php';

/**
 * spatie/laravel-data class used to test dto:definition-from-class.
 */
final class SongData extends Data
{
    public function __construct(
        public string $title,
        public int $duration,
    ) {}
}
