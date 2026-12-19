<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class UserList extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'color',
        'simulator_id',
        'user_id',
        'public',
        'hidden',
    ];

    protected function casts(): array
    {
        return [
            'public' => 'boolean',
            'hidden' => 'boolean',
        ];
    }

    /**
     * Public lists and the user's own: the ones they can search with
     */
    #[Scope]
    protected function usableBy(Builder $query, ?User $user): void
    {
        $query->where(fn (Builder $query) => $query->where('public', true)
            ->when($user, fn (Builder $query) => $query->orWhere('user_id', $user->id)));
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function simulator()
    {
        return $this->belongsTo(Simulator::class);
    }

    public function airports()
    {
        return $this->belongsToMany(Airport::class);
    }
}
