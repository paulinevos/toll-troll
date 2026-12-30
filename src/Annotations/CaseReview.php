<?php

declare(strict_types=1);

namespace Vos\TollTroll\Annotations;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class CaseReview extends Model
{
    use HasUuids;

    protected $table = 'toll_troll_case_reviews';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['expected' => 'encrypted:array', 'version' => 'integer', 'complete' => 'boolean'];
    }
}
