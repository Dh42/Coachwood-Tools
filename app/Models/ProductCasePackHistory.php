<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['asin', 'case_pack', 'effective_from', 'created_by'])]
class ProductCasePackHistory extends Model
{
    protected $table = 'product_case_pack_history';

    const UPDATED_AT = null;

    protected function casts(): array
    {
        return [
            'effective_from' => 'date:Y-m-d',
        ];
    }
}
