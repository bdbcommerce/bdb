<?php

namespace App\Models;

use App\Models\Concerns\FlushesChatKnowledge;
use Illuminate\Database\Eloquent\Model;
use Spatie\Translatable\HasTranslations;

class CompanyInfo extends Model
{
    use FlushesChatKnowledge, HasTranslations;

    protected $table = 'company_info';

    public array $translatable = ['address', 'slogan', 'about'];

    protected $fillable = [
        'address', 'slogan', 'about',
        'phone', 'email',
        'telegram', 'telegram_bot', 'instagram', 'facebook', 'youtube', 'linkedin',
        'map_embed', 'google_analytics', 'yandex_metrika',
        'shop_url',
    ];

    /**
     * Social networks: label, accepted hosts (regex), how a bare @handle becomes a URL and what a
     * handle may look like. Admins may type a full link, a link without https://, or just a handle.
     */
    public const SOCIALS = [
        'telegram' => [
            'label' => 'Telegram', 'hosts' => '/^(t\.me|telegram\.me)$/',
            'handle' => 'https://t.me/%s', 'handle_pattern' => '/^[A-Za-z0-9_]{5,32}$/',
            'example' => 'https://t.me/bdb_uz or @bdb_uz',
        ],
        'instagram' => [
            'label' => 'Instagram', 'hosts' => '/^((www\.)?instagram\.com|instagr\.am)$/',
            'handle' => 'https://www.instagram.com/%s', 'handle_pattern' => '/^[A-Za-z0-9._]{1,30}$/',
            'example' => 'https://www.instagram.com/bdb.uz or @bdb.uz',
        ],
        'facebook' => [
            'label' => 'Facebook', 'hosts' => '/^(((www|m|web|mbasic|business)\.)?facebook\.com|fb\.com|fb\.me)$/',
            'handle' => 'https://www.facebook.com/%s', 'handle_pattern' => '/^[A-Za-z0-9.-]{2,50}$/',
            'example' => 'https://www.facebook.com/bdb.uz',
        ],
        'linkedin' => [
            'label' => 'LinkedIn', 'hosts' => '/^(((www|[a-z]{2})\.)?linkedin\.com|lnkd\.in)$/',
            'handle' => 'https://www.linkedin.com/company/%s', 'handle_pattern' => '/^[A-Za-z0-9_-]{2,100}$/',
            'example' => 'https://www.linkedin.com/company/bdb-uz (a username means a company page)',
        ],
        'youtube' => [
            'label' => 'YouTube', 'hosts' => '/^(((www|m|music)\.)?youtube\.com|youtu\.be)$/',
            'handle' => 'https://www.youtube.com/@%s', 'handle_pattern' => '/^[A-Za-z0-9._-]{3,30}$/',
            'example' => 'https://www.youtube.com/@bdbuz or @bdbuz',
        ],
    ];

    /** Longest URL that fits the database column. */
    public const SOCIAL_MAX = 255;

    public static function instance(): self
    {
        return static::firstOrCreate(['id' => 1]);
    }

    /**
     * A safe https URL for the network, or null when the value is empty or not a link to that network.
     * "@bdb_uz" / "bdb_uz" → handle URL; "t.me/bdb_uz" → "https://t.me/bdb_uz".
     */
    public static function socialUrl(string $network, ?string $value): ?string
    {
        $config = self::SOCIALS[$network] ?? null;
        $value = trim((string) $value);
        if (! $config || $value === '') {
            return null;
        }

        // Control characters, spaces, quotes (single and double), angle brackets and backslashes are never part of a valid link.
        if (preg_match('/[\x00-\x20\x7F<>"\'\\\\]/', $value)) {
            return null;
        }

        // A handle: "@bdb.uz", or "bdb_uz" without dots or slashes (with a dot it could be a domain).
        if (str_starts_with($value, '@') || ! preg_match('#[./:]#', $value)) {
            $handle = substr($value, str_starts_with($value, '@') ? 1 : 0);

            return preg_match($config['handle_pattern'], $handle) ? sprintf($config['handle'], $handle) : null;
        }

        if (! preg_match('#^[a-z][a-z0-9+.-]*://#i', $value)) {
            $value = 'https://'.$value;
        }

        $parts = parse_url($value);
        $host = strtolower($parts['host'] ?? '');
        $path = $parts['path'] ?? '';

        if (! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || ! preg_match($config['hosts'], $host)
            || isset($parts['user']) || isset($parts['pass'])
            // Must point at a page or profile, not just the network's home page.
            || trim($path, '/') === '') {
            return null;
        }

        $url = 'https://'.$host.$path.(isset($parts['query']) ? '?'.$parts['query'] : '');

        return strlen($url) <= self::SOCIAL_MAX ? $url : null;
    }

    /** A public http(s) shop link with a dotted host (also used by the admin validation). */
    public static function isValidShopUrl(?string $url): bool
    {
        // /u with \p{Z}\p{C}: no Unicode spaces, line separators (U+2028, U+0085) or control characters.
        return (bool) preg_match('#^https?://[^\s\p{Z}\p{C}/?\#:@]+\.[^\s\p{Z}\p{C}/?\#:@]+([:/?\#][^\s\p{Z}\p{C}]*)?$#iu', trim((string) $url));
    }

    /**
     * The online shop link (default https://mylabel.uz) with UTM tags so the shop's analytics can
     * tell which block a visitor came from; null when no valid http(s) link is set.
     */
    public function shopUrl(string $placement = 'site'): ?string
    {
        return self::withUtm($this->shop_url, $placement);
    }

    /** A shop link with the site's UTM tags; null when it is not a valid http(s) link. */
    public static function withUtm(?string $url, string $placement): ?string
    {
        $url = trim((string) $url);
        if (! self::isValidShopUrl($url)) {
            return null;
        }

        // UTM tags go in the query, before any #fragment.
        [$base, $fragment] = array_pad(explode('#', $url, 2), 2, null);
        $utm = http_build_query(['utm_source' => 'bdb_site', 'utm_medium' => 'referral', 'utm_campaign' => $placement]);

        return $base.(str_contains($base, '?') ? '&' : '?').$utm.($fragment !== null ? '#'.$fragment : '');
    }

    /** Yandex Maps URL parameters kept from a link or embed code (everything else is dropped). */
    private const YANDEX_MAP_PARAMS = ['ll', 'z', 'pt', 'pl', 'oid', 'ol', 'um', 'mode', 'whatshere', 'text', 'l', 'spn', 'sll', 'sspn', 'source', 'll_type'];

    /** Map languages the Yandex widget supports, per site locale. */
    private const YANDEX_MAP_LANG = ['uz' => 'uz_UZ', 'ru' => 'ru_RU', 'en' => 'en_US'];

    /**
     * The map location as Yandex Maps query parameters, from whatever the admin pasted:
     * a yandex.uz/maps link, the "Share → Embed" iframe code, a Map Constructor script, or
     * "latitude, longitude". Null when it is not a usable Yandex Maps location.
     * Short links (yandex.uz/maps/-/…) carry no location and are not accepted.
     */
    public static function yandexMapQuery(?string $input): ?string
    {
        $input = trim((string) $input);
        if ($input === '' || strlen($input) > 4000) {
            return null;
        }

        // "41.311081, 69.240562" or "41,311081; 69,240562" (latitude, longitude)
        $coords = '(-?\d{1,3}(?:[.,]\d+)?)';
        if (preg_match('/^'.$coords.'\s*(?:;|\s|,\s)\s*'.$coords.'$/', $input, $m) || preg_match('/^(-?\d{1,3}\.\d+),(-?\d{1,3}\.\d+)$/', $input, $m)) {
            [$lat, $lng] = [(float) str_replace(',', '.', $m[1]), (float) str_replace(',', '.', $m[2])];
            if (abs($lat) > 90 || abs($lng) > 180) {
                return null;
            }
            $point = $lng.','.$lat;

            return http_build_query(['ll' => $point, 'z' => '16', 'pt' => $point.',pm2rdm']);
        }

        // A plain link is taken whole (an unencoded search text may contain spaces); in an embed
        // code every URL is tried, the widget (iframe src) first — company codes start with <a> links.
        $text = html_entity_decode($input, ENT_QUOTES | ENT_HTML5);
        $urls = ! str_contains($text, '<') && preg_match('#^https?://#i', $text)
            ? [$text]
            : (preg_match_all('#https?://[^\s"\'<>]+#i', $text, $found) ? $found[0] : []);
        usort($urls, fn ($a, $b) => str_contains($b, '/map-widget/') <=> str_contains($a, '/map-widget/'));

        foreach ($urls as $url) {
            if (($query = self::yandexUrlQuery($url)) !== null) {
                return $query;
            }
        }

        return null;
    }

    /** Query parameters for one Yandex Maps URL, or null. */
    private static function yandexUrlQuery(string $url): ?string
    {
        $parts = parse_url($url);
        if ($parts === false) {
            return null;
        }
        $host = strtolower($parts['host'] ?? '');
        $path = strtolower($parts['path'] ?? '/');
        $yandex = (preg_match('/^(www\.)?yandex\.(uz|ru|com|kz|by|com\.tr)$/', $host) && (str_starts_with($path, '/maps') || str_starts_with($path, '/map-widget/')))
            || $host === 'maps.yandex.ru';
        $constructor = $host === 'api-maps.yandex.ru' && str_starts_with($path, '/services/constructor/');
        if ((! $yandex && ! $constructor) || preg_match('#/(maps|map-widget/v1)/-/#', $path)) {
            return null;
        }

        parse_str($parts['query'] ?? '', $query);
        $query = array_filter(
            array_intersect_key($query, array_flip(self::YANDEX_MAP_PARAMS)),
            fn ($v) => is_string($v) ? strlen($v) <= 1000 : is_array($v) && count($v) <= 5 && array_filter($v, 'is_string') === $v,
        );

        // A company card: /maps/org/<name>/<id>/ (optionally after a city prefix) → show that organisation.
        if (! isset($query['oid']) && preg_match('#/org/(?:[^/]+/)?(\d{5,20})(?:/|$)#', $path, $org)) {
            $query = ['oid' => $org[1], 'ol' => 'biz', 'z' => $query['z'] ?? '16'] + $query;
        }

        // A map needs a place: coordinates, an organisation, a constructor map or a search.
        return array_intersect_key($query, array_flip(['ll', 'pt', 'oid', 'um', 'text', 'whatshere'])) ? http_build_query($query) : null;
    }

    /** True when the pasted value is a Yandex short link (they hold no location). */
    public static function isYandexShortLink(?string $input): bool
    {
        return (bool) preg_match('#https?://(www\.)?yandex\.[a-z.]+/(maps|map-widget/v1)/-/#i', (string) $input)
            && self::yandexMapQuery($input) === null;
    }

    /** The Yandex Maps widget to embed on the contact page, in the visitor's language. */
    public function yandexMapEmbedUrl(?string $locale = null): ?string
    {
        $query = self::yandexMapQuery($this->map_embed);
        $lang = self::YANDEX_MAP_LANG[$locale ?? app()->getLocale()] ?? 'ru_RU';

        return $query === null ? null : 'https://yandex.uz/map-widget/v1/?'.$query.'&lang='.$lang;
    }

    /** The office location [latitude, longitude] from the map setting (pin first, else map centre). */
    public function mapPoint(): ?array
    {
        parse_str((string) self::yandexMapQuery($this->map_embed), $query);
        foreach (['pt', 'll'] as $key) {
            if (is_string($query[$key] ?? null) && preg_match('/^(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/', $query[$key], $m)
                && abs((float) $m[2]) <= 90 && abs((float) $m[1]) <= 180) {
                return [(float) $m[2], (float) $m[1]];
            }
        }

        return null;
    }

    /**
     * The office itself [latitude, longitude], for a pin sent to a customer: only a marked point (pasted coordinates,
     * a pin, "what's here"), never the centre of the map view, which may be streets away.
     */
    public function officePoint(): ?array
    {
        parse_str((string) self::yandexMapQuery($this->map_embed), $query);
        foreach ([$query['pt'] ?? null, $query['whatshere']['point'] ?? null] as $point) {
            if (is_string($point) && preg_match('/^(-?\d+(?:\.\d+)?),(-?\d+(?:\.\d+)?)/', $point, $m) && abs((float) $m[2]) <= 90 && abs((float) $m[1]) <= 180) {
                return [(float) $m[2], (float) $m[1]];
            }
        }

        return null;
    }

    /** The same place opened in Yandex Maps (route planning, the mobile app…). */
    public function yandexMapLink(): ?string
    {
        $query = self::yandexMapQuery($this->map_embed);

        return $query === null ? null : 'https://yandex.uz/maps/?'.$query;
    }

    /**
     * A bot username from "@name", "name" or a t.me link; null when it is not a valid one
     * (Telegram bot usernames are 5–32 letters, digits or _ and end with "bot").
     */
    public static function botUsername(?string $input): ?string
    {
        $value = trim((string) $input);
        if (preg_match('#^(?:https?://)?(?:t\.me|telegram\.me)/([A-Za-z0-9_]+)/?(?:\?.*)?$#i', $value, $m)) {
            $value = $m[1];
        }
        $value = ltrim($value, '@');

        return preg_match('/^[A-Za-z][A-Za-z0-9_]{1,28}bot$/i', $value) ? $value : null;
    }

    /** The Telegram bot contact: ['handle' => '@name_bot', 'url' => 'https://t.me/name_bot'], or null. */
    public function telegramBot(): ?array
    {
        $name = self::botUsername($this->telegram_bot) ?? self::botUsername(config('services.telegram.bot_username'));

        return $name ? ['handle' => '@'.$name, 'url' => 'https://t.me/'.$name] : null;
    }

    /** The shop's host for display, e.g. "mylabel.uz". */
    public function shopHost(): ?string
    {
        $host = parse_url(trim((string) $this->shop_url), PHP_URL_HOST);

        return $host ? preg_replace('/^www\./i', '', $host) : null;
    }

    /** @return array<string, string> label => URL, only the valid ones */
    public function socialLinks(): array
    {
        $links = [];
        foreach (self::SOCIALS as $network => $config) {
            if ($url = self::socialUrl($network, $this->{$network})) {
                $links[$config['label']] = $url;
            }
        }

        return $links;
    }
}
