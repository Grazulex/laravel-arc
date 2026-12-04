<?php

declare(strict_types=1);

namespace Tests\Fixtures\Models;

use Illuminate\Database\Eloquent\Model;

final class LegacyUser extends Model
{
    protected $table = 'legacy_users';
}
