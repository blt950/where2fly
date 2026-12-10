<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Runway extends Model
{
    use HasFactory;

    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'lighted' => 'boolean',
            'closed' => 'boolean',
        ];
    }

    public function airport()
    {
        return $this->belongsTo(Airport::class);
    }

    /**
     * Open runways with a known length and both idents — what the airport card lists.
     */
    #[Scope]
    protected function usable(Builder $query): void
    {
        $query->where('closed', false)
            ->whereNotNull('length_ft')
            ->whereNot('le_ident', '')->whereNot('he_ident', '');
    }
}
