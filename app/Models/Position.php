<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Position extends MasterRecord
{
    use HasFactory;

    protected $fillable = ['code', 'name', 'category', 'level', 'parent_id', 'active'];

    protected static function booted(): void
    {
        parent::booted();
        static::saving(function (self $position): void {
            $position->validateHierarchy('parent_id');
            $position->validateActiveReference('parent_id', self::class);
            if (! $position->exists || $position->isDirty('parent_id')) {
                $position->level = $position->hierarchyDepth();
            }
        });
        static::saved(function (self $position): void {
            if (! $position->wasChanged('parent_id')) {
                return;
            }
            $queue = [$position->id];
            $visited = [];
            while ($queue !== []) {
                $id = array_shift($queue);
                if (isset($visited[$id])) {
                    continue;
                }
                $visited[$id] = true;
                foreach (self::where('parent_id', $id)->get() as $child) {
                    self::whereKey($child->id)->update(['level' => $child->hierarchyDepth()]);
                    $queue[] = $child->id;
                }
            }
        });
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function hierarchyDepth(): int
    {
        $depth = 1;
        $ancestor = $this->parent_id;
        $seen = [$this->getKey() => true];
        while ($ancestor !== null && ! isset($seen[$ancestor])) {
            $seen[$ancestor] = true;
            $depth++;
            $ancestor = self::whereKey($ancestor)->value('parent_id');
        }

        return $depth;
    }
}
