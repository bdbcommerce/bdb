<?php

namespace App\Services\Uzqr;

use App\Models\UzqrIcon;
use App\Models\UzqrSetting;
use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QROptions;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The QR picture of a UzQR payment code: black on white, and — when icons are on (Settings → UzQR) — one of the
 * chosen icons, picked at random, on a white plate in the centre. With an icon the code is drawn with the highest
 * error correction (H, about 30 % may be covered); the icon takes at most 22 % of the code's width.
 */
class UzqrQr
{
    /** Built-in auto-ID icons, drawn here (monochrome). */
    public const BUILTIN = [
        'barcode' => 'Barcode',
        'label' => 'Label',
        'rfid' => 'RFID tag',
        'scanner' => 'Scanner',
        'printer' => 'Label printer',
        'box' => 'Box',
    ];

    /** Uploaded pictures are kept at most this wide / high (pixels). */
    public const ICON_SIZE = 240;

    /** @return string|null PNG bytes; null when it cannot be drawn */
    public function render(string $text, ?UzqrSetting $settings = null): ?string
    {
        $settings ??= UzqrSetting::current();
        $icon = $settings->icons_enabled ? $this->randomIcon($settings) : null;
        try {
            $png = (new QRCode(new QROptions([
                'outputInterface' => QRGdImagePNG::class, 'outputBase64' => false, 'imageTransparent' => false,
                'scale' => $settings->scale(), 'quietzoneSize' => $settings->margin(),
                'eccLevel' => $icon !== null ? EccLevel::H : EccLevel::M,
            ])))->render($text);
            if (! is_string($png) || ! str_starts_with($png, "\x89PNG")) {
                return null;
            }

            return $icon !== null ? ($this->withIcon($png, $icon, $settings->iconPercent(), $settings->scale() * $settings->margin()) ?? $png) : $png;
        } catch (Throwable $e) {
            Log::warning('UzQR: the QR picture could not be drawn', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /** One of the icons switched on, as PNG bytes; null when there is none. */
    public function randomIcon(UzqrSetting $settings): ?string
    {
        $pool = array_map(fn (string $key) => ['builtin', $key], $settings->builtinIcons());
        foreach (UzqrIcon::where('is_active', true)->limit(UzqrIcon::MAX)->pluck('id') as $id) {
            $pool[] = ['upload', $id];
        }
        // A broken upload does not leave the code without an icon: another one is tried.
        shuffle($pool);
        foreach ($pool as [$kind, $ref]) {
            $png = $kind === 'builtin' ? self::builtin($ref) : UzqrIcon::find($ref)?->contents();
            if (is_string($png) && $png !== '') {
                return $png;
            }
        }

        return null;
    }

    /** @param  int  $border  the white border around the code, pixels: the icon's share is of the code, not of the border */
    private function withIcon(string $qr, string $icon, int $percent, int $border = 0): ?string
    {
        $image = @imagecreatefromstring($qr);
        $logo = @imagecreatefromstring($icon);
        if (! $image || ! $logo) {
            return null;
        }
        $size = imagesx($image);
        $box = (int) round(max(1, $size - 2 * $border) * $percent / 100);
        $plate = $box + (int) round($box * 0.16); // white edge around the icon
        $at = intdiv($size - $plate, 2);
        imagefilledrectangle($image, $at, $at, $at + $plate, $at + $plate, imagecolorallocate($image, 255, 255, 255));

        // The icon keeps its shape inside the box.
        [$w, $h] = [imagesx($logo), imagesy($logo)];
        $ratio = min($box / $w, $box / $h);
        [$nw, $nh] = [max(1, (int) round($w * $ratio)), max(1, (int) round($h * $ratio))];
        imagealphablending($image, true);
        imagecopyresampled($image, $logo, intdiv($size - $nw, 2), intdiv($size - $nh, 2), 0, 0, $nw, $nh, $w, $h);

        ob_start();
        imagepng($image);

        return ob_get_clean() ?: null;
    }

    /** An uploaded picture → a clean PNG no larger than ICON_SIZE (also drops anything hidden in the file); null = not a picture. */
    public static function normalise(string $bytes): ?string
    {
        // The size comes from the header first: a tiny file can claim 20000×20000 pixels and take hundreds of MB to decode.
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true) || $info[0] < 16 || $info[1] < 16 || $info[0] > 4000 || $info[1] > 4000) {
            return null;
        }
        $source = @imagecreatefromstring($bytes);
        if (! $source) {
            return null;
        }
        [$w, $h] = [imagesx($source), imagesy($source)];
        $ratio = min(1, self::ICON_SIZE / max($w, $h));
        [$nw, $nh] = [max(1, (int) round($w * $ratio)), max(1, (int) round($h * $ratio))];
        $out = imagecreatetruecolor($nw, $nh);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255)); // transparent parts become white
        imagecopyresampled($out, $source, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start();
        imagepng($out);

        return ob_get_clean() ?: null;
    }

    /** A built-in icon as PNG bytes (black line art on white, 240 px). */
    public static function builtin(string $key): ?string
    {
        if (! isset(self::BUILTIN[$key])) {
            return null;
        }
        $s = self::ICON_SIZE;
        $im = imagecreatetruecolor($s, $s);
        $white = imagecolorallocate($im, 255, 255, 255);
        $black = imagecolorallocate($im, 17, 24, 39);
        imagefill($im, 0, 0, $white);
        imagesetthickness($im, 12);
        $frame = function (int $x1, int $y1, int $x2, int $y2) use ($im, $black) {
            imagerectangle($im, $x1, $y1, $x2, $y2, $black);
        };

        switch ($key) {
            case 'barcode':
                $x = 30;
                foreach ([14, 6, 10, 6, 18, 8, 6, 12, 6, 16, 8, 6] as $i => $width) {
                    if ($i % 2 === 0) {
                        imagefilledrectangle($im, $x, 40, $x + $width, 200, $black);
                    }
                    $x += $width + 4;
                }
                break;
            case 'label':
                imagepolygon($im, [40, 80, 120, 30, 200, 80, 200, 210, 40, 210], $black);
                imagefilledellipse($im, 120, 78, 26, 26, $black);
                imagefilledrectangle($im, 70, 130, 170, 142, $black);
                imagefilledrectangle($im, 70, 164, 140, 176, $black);
                break;
            case 'rfid':
                $frame(40, 60, 200, 180);
                imagefilledrectangle($im, 100, 100, 140, 140, $black);
                // GD draws thick arcs ragged: each wave is a bundle of thin ones.
                imagesetthickness($im, 1);
                foreach ([36, 58] as $r) {
                    for ($d = 0; $d < 20; $d++) {
                        imagearc($im, 120, 120, $r * 2 + $d, $r * 2 + $d, -42, 42, $black);
                        imagearc($im, 120, 120, $r * 2 + $d, $r * 2 + $d, 138, 222, $black);
                    }
                }
                break;
            case 'scanner':
                foreach ([[30, 30, 1, 1], [210, 30, -1, 1], [30, 210, 1, -1], [210, 210, -1, -1]] as [$x, $y, $dx, $dy]) {
                    imagefilledrectangle($im, min($x, $x + 50 * $dx), min($y, $y + 12 * $dy), max($x, $x + 50 * $dx), max($y, $y + 12 * $dy), $black);
                    imagefilledrectangle($im, min($x, $x + 12 * $dx), min($y, $y + 50 * $dy), max($x, $x + 12 * $dx), max($y, $y + 50 * $dy), $black);
                }
                imagefilledrectangle($im, 50, 114, 190, 126, $black);
                break;
            case 'printer':
                $frame(40, 100, 200, 180);
                $frame(75, 40, 165, 100);
                imagefilledrectangle($im, 75, 150, 165, 210, $white);
                $frame(75, 150, 165, 210);
                imagefilledrectangle($im, 95, 172, 145, 180, $black);
                break;
            default: // box
                imagepolygon($im, [120, 30, 205, 75, 205, 170, 120, 215, 35, 170, 35, 75], $black);
                imageline($im, 35, 75, 120, 120, $black);
                imageline($im, 205, 75, 120, 120, $black);
                imageline($im, 120, 120, 120, 215, $black);
        }
        ob_start();
        imagepng($im);

        return ob_get_clean() ?: null;
    }
}
