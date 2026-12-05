<?php

declare(strict_types=1);

namespace Tests\Fixtures\LaravelData;

use DateTimeImmutable;
use Spatie\LaravelData\Attributes\DataCollectionOf;
use Spatie\LaravelData\Attributes\MapInputName;
use Spatie\LaravelData\Attributes\MapName;
use Spatie\LaravelData\Attributes\Validation\Email;
use Spatie\LaravelData\Attributes\Validation\Exists;
use Spatie\LaravelData\Attributes\Validation\In;
use Spatie\LaravelData\Attributes\Validation\Max;
use Spatie\LaravelData\Attributes\Validation\Min;
use Spatie\LaravelData\Attributes\Validation\Regex;
use Spatie\LaravelData\Attributes\Validation\Required;
use Spatie\LaravelData\Attributes\Validation\Rule;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\DataCollection;
use Spatie\LaravelData\Lazy;
use Spatie\LaravelData\Optional;

require_once __DIR__.'/stubs.php';

/**
 * spatie/laravel-data class used to test dto:definition-from-class.
 */
#[MapName('snake_case')]
final class AlbumData extends Data
{
    /**
     * @param  DataCollection<int, SongData>  $covers
     */
    public function __construct(
        #[Required, Max(120)]
        public string $title,
        #[Min(1900), Max(2100)]
        public int $year,
        public string|Optional $label,
        #[Email]
        public string|Optional|null $contactEmail,
        #[In(['lp', 'ep', 'single'])]
        public string $format,
        #[Regex('/^[A-Z]{2}-\d{3}$/')]
        public string $catalogNumber,
        #[Rule('alpha_dash|max:30')]
        public string $slug,
        #[MapInputName('artist_name'), Max(80)]
        public string $artist,
        #[DataCollectionOf(SongData::class)]
        public DataCollection $songs,
        #[DataCollectionOf(SongData::class)]
        public array $bonusTracks,
        public DataCollection $covers,
        public Lazy|SongData $highlight,
        #[Exists('albums', 'id')]
        public ?int $parentId = null,
        public ?DateTimeImmutable $releasedAt = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public static function rules(mixed $context): array
    {
        return ['title' => ['string']];
    }
}
