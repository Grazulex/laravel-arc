<?php

declare(strict_types=1);

namespace Tests\Fixtures\Dtos;

use DateTimeImmutable;
use Grazulex\LaravelArc\Support\Traits\Behavioral\HasTimestamps;
use Illuminate\Validation\Rule;
use Tests\Fixtures\Enums\Priority;
use Tests\Fixtures\Enums\Status;
use Tests\Fixtures\Models\LegacyUser;

/**
 * Hand-written DTO with promoted properties, used to test dto:definition-from-class.
 */
final class LegacyUserData
{
    use HasTimestamps;

    public static int $instances = 0;

    public string $source = 'import';

    /**
     * @param  list<string>  $tags
     * @param  array<int, LegacyAddressData>  $addresses
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly ?string $nickname,
        public readonly float $score = 1.5,
        public readonly bool $active = true,
        public readonly Status $status = Status::DRAFT,
        public readonly ?Priority $priority = null,
        public readonly ?DateTimeImmutable $birthday = null,
        public readonly ?LegacyAddressData $address = null,
        public readonly array $tags = [],
        public readonly array $addresses = [],
        public readonly int|string $reference = 0,
        private readonly string $secret = '',
    ) {}

    public static function fromModel(LegacyUser $model): self
    {
        return new self(
            id: (int) $model->getKey(),
            name: (string) $model->getAttribute('name'),
            nickname: null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'name' => 'required|string|min:2|max:100',
            'score' => ['numeric', Rule::in([1, 2])],
            'tags' => ['array', 'max:10'],
            'created_at' => ['nullable', 'date'],
            'unknown' => ['string'],
        ];
    }

    public function secret(): string
    {
        return $this->secret;
    }
}
