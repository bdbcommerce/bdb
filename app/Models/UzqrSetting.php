<?php

namespace App\Models;

use App\Services\Uzqr\UzqrQr;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Settings → UzQR (singleton, id 1): the connection to UzQR (what is empty here comes from .env), the comment under
 * the payment code, the look of the QR picture and the limits.
 */
class UzqrSetting extends Model
{
    protected $fillable = ['enabled', 'base_url', 'inn', 'fiscal_module', 'comment', 'icons_enabled', 'builtin_icons', 'icon_percent', 'scale', 'margin',
        'min_amount', 'max_amount', 'daily_limit'];

    protected $hidden = ['api_key'];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'icons_enabled' => 'boolean', 'builtin_icons' => 'array', 'api_key' => 'encrypted'];
    }

    public static function current(): self
    {
        $settings = static::firstOrCreate(['id' => 1]);

        // A row made just now has only its ID in memory: the column defaults are read back.
        return $settings->wasRecentlyCreated ? $settings->refresh() : $settings;
    }

    /** The connection details .env may hold: name => its .env line. */
    public const ENV = ['base_url' => 'UZQR_BASE_URL', 'inn' => 'UZQR_INN', 'key' => 'UZQR_API_KEY', 'fiscal_module' => 'UZQR_FISCAL_MODULE'];

    /** A value set in .env is the one in use: the form shows it and cannot change it. */
    public static function fromEnv(string $name): bool
    {
        return isset(self::ENV[$name]) && filled(config('services.uzqr.'.$name));
    }

    /** base_url | inn | key | fiscal_module: the one in .env, else the value saved here. */
    public function credential(string $name): string
    {
        if (self::fromEnv($name)) {
            return (string) config('services.uzqr.'.$name);
        }

        return (string) match ($name) {
            'key' => $this->storedKey(),
            default => $this->{$name},
        };
    }

    /** The key saved here (null when none, or when it cannot be decrypted after an APP_KEY change). */
    public function storedKey(): ?string
    {
        try {
            return filled($this->api_key) ? (string) $this->api_key : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** Where the key in use comes from: settings | env | null. */
    public function keySource(): ?string
    {
        return self::fromEnv('key') ? 'env' : ($this->storedKey() !== null ? 'settings' : null);
    }

    /** Built-in icons switched on (null in the database = all of them). @return list<string> */
    public function builtinIcons(): array
    {
        $all = array_keys(UzqrQr::BUILTIN);

        return is_array($this->builtin_icons) ? array_values(array_intersect($all, $this->builtin_icons)) : $all;
    }

    public function iconPercent(): int
    {
        return max(10, min(22, (int) ($this->icon_percent ?: 20)));
    }

    public function scale(): int
    {
        return max(5, min(16, (int) ($this->scale ?: 10)));
    }

    public function margin(): int
    {
        return max(2, min(8, (int) ($this->margin ?: 4)));
    }
}
