<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One missed session on a training (Daniël, 6 Dec). Counted while removed_at is null.
 */
class VatssaNoShow extends Model
{
    protected $table = 'vatssa_no_shows';

    protected $fillable = ['training_id', 'session_on', 'note', 'request_id', 'created_by'];

    protected $casts = ['session_on' => 'date', 'removed_at' => 'datetime'];

    /** @var array<int, int>|null counts of every training with a no-show, read once per request */
    private static ?array $counts = null;

    public function scopeCounted(Builder $query): Builder
    {
        return $query->whereNull('removed_at');
    }

    public function training(): BelongsTo
    {
        return $this->belongsTo(Training::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function remover(): BelongsTo
    {
        return $this->belongsTo(User::class, 'removed_by');
    }

    /** How many no-shows count on this training. One query for the whole page, so lists stay cheap. */
    public static function countFor(int $trainingId): int
    {
        if (self::$counts === null) {
            self::$counts = self::counted()->selectRaw('training_id, count(*) as n')->groupBy('training_id')->pluck('n', 'training_id')
                ->map(fn ($n) => (int) $n)->all();
        }

        return self::$counts[$trainingId] ?? 0;
    }

    public static function forgetCounts(): void
    {
        self::$counts = null;
    }

    /** The pill tone for a count: grey for none, amber for any (Daniël, 10 Dec: a plain count, no limit). */
    public static function tone(int $count): string
    {
        return $count > 0 ? 'warn' : 'muted';
    }

    /** "1 no-show", "2 no-shows". */
    public static function words(int $count): string
    {
        return $count . ' no-show' . ($count === 1 ? '' : 's');
    }
}
