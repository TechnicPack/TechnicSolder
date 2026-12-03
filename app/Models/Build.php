<?php

namespace App\Models;

use App\Http\ApiAuthContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $modpack_id
 * @property string $version
 * @property Carbon $created_at
 * @property Carbon $updated_at
 * @property string $minecraft
 * @property string|null $forge
 * @property bool $is_published
 * @property bool $private
 * @property string|null $min_java
 * @property string|null $java_runtime
 * @property int|null $min_memory
 * @property-read Modpack|null $modpack
 * @property-read Collection<int, Modversion> $modversions
 * @property-read int|null $modversions_count
 *
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Build newModelQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Build newQuery()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Build query()
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Build whereCreatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Build whereForge($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Build whereId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Build whereIsPublished($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Build whereMinJava($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Build whereMinMemory($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Build whereMinecraft($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Build whereModpackId($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Build wherePrivate($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Build whereUpdatedAt($value)
 * @method static \Illuminate\Database\Eloquent\Builder<static>|Build whereVersion($value)
 *
 * @mixin \Eloquent
 */
class Build extends Model
{
    const NOT_FOUND_CACHE_VALUE = 'not_found';

    protected $fillable = [
        'modpack_id',
        'version',
        'minecraft',
        'forge',
        'is_published',
        'private',
        'min_java',
        'java_runtime',
        'min_memory',
    ];

    public function modpack(): BelongsTo
    {
        return $this->belongsTo(Modpack::class);
    }

    /** @return BelongsToMany<Modversion, $this> */
    public function modversions(): BelongsToMany
    {
        return $this->belongsToMany(Modversion::class)->withTimestamps();
    }

    public function isAccessibleBy(ApiAuthContext $auth): bool
    {
        $modpack = $this->modpack;

        if (! $modpack || ! $this->is_published) {
            return false;
        }

        return (! $modpack->private && ! $this->private) || $modpack->isAccessibleBy($auth);
    }

    public function isLive(): bool
    {
        return $this->is_published && ! $this->private;
    }
}
