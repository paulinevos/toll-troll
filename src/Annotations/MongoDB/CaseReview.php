<?php

declare(strict_types=1);

namespace Vos\TollTroll\Annotations\MongoDB;

use MongoDB\Laravel\Eloquent\DocumentModel;

class CaseReview extends \Vos\TollTroll\Annotations\CaseReview
{
    use DocumentModel;

    protected $keyType = 'string';

    public function newEloquentBuilder($query)
    {
        return new Builder($query);
    }
}
