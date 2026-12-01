<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

/** A picture an admin uploaded for the centre of the UzQR payment codes (Settings → UzQR); kept as PNG on the private disk. */
class UzqrIcon extends Model
{
    public const MAX = 30;

    protected $fillable = ['name', 'path', 'is_active'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::deleted(fn (self $icon) => $icon->hasSafePath() && Storage::disk('local')->delete($icon->path));
    }

    public function hasSafePath(): bool
    {
        return preg_match('#^uzqr-icons/[A-Za-z0-9]{40}\.png\z#', (string) $this->path) === 1;
    }

    public function contents(): ?string
    {
        return $this->hasSafePath() ? Storage::disk('local')->get($this->path) : null;
    }
}
