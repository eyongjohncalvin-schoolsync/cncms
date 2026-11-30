<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Company;
use GdImage;
use Illuminate\Support\Facades\Cache;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Throwable;

/**
 * How a company's bills look (owner, 2026-11-30): its own colours taken
 * from its logo (or chosen in Settings → Bill Printing), its logo faded
 * behind each bill, and the short messages printed on every bill — never
 * pay without a receipt, MoMo only to the number on the bill, and the
 * company's own line (greetings, …).
 *
 * The colours are corrected for print: the main colour carries white text
 * (the TOTAL bar), so it is darkened until white reads on it; the accent
 * is darkened until it reads on white.
 *
 * The logo work (colour picking, fading) runs once per logo file and is
 * cached; SVG logos keep the default colours and get no watermark (GD
 * cannot read them).
 */
final class BillBranding
{
    public const string DEFAULT_PRIMARY = '#1e3a8a';

    public const string DEFAULT_ACCENT = '#1a9ad6';

    /** How much of the logo shows through, per watermark setting. */
    private const array WATERMARK_OPACITY = ['very_light' => 0.05, 'light' => 0.08];

    /** @var array<string, array<string, mixed>> */
    private static array $memo = [];

    /**
     * Everything a bill template needs, memoised per company version so a
     * 600-bill run works the logo out once.
     *
     * @return array{primary: string, accent: string, tint: string, soft: string, muted_on_primary: string, watermark: ?string, notes: list<string>, custom_note: ?string, support: ?string}
     */
    public static function for(?Company $company): array
    {
        $media = $company?->getFirstMedia('logo');
        $key = implode(':', [
            (string) (tenant()?->getTenantKey() ?? 'central'),
            (string) ($company?->id ?? 0),
            (string) ($company?->updated_at?->getTimestamp() ?? 0),
            (string) ($company?->tech_number ?? ''),
            (string) ($media?->id ?? 0),
            (string) ($media?->updated_at?->getTimestamp() ?? 0),
        ]);

        return self::$memo[$key] ??= self::build($company, $media instanceof Media ? $media : null);
    }

    public static function flush(): void
    {
        self::$memo = [];
    }

    /**
     * The colours the logo suggests, before any override — shown in
     * Settings next to the colour pickers.
     *
     * @return array{primary: string, accent: string}
     */
    public static function logoColors(?Company $company): array
    {
        $media = $company?->getFirstMedia('logo');

        return $media instanceof Media ? self::cachedLogoColors($media) : ['primary' => self::DEFAULT_PRIMARY, 'accent' => self::DEFAULT_ACCENT];
    }

    /**
     * @return array{primary: string, accent: string, tint: string, soft: string, muted_on_primary: string, watermark: ?string, notes: list<string>, custom_note: ?string, support: ?string}
     */
    private static function build(?Company $company, ?Media $media): array
    {
        $fromLogo = $media !== null ? self::cachedLogoColors($media) : ['primary' => self::DEFAULT_PRIMARY, 'accent' => self::DEFAULT_ACCENT];

        $primary = self::readableOn(self::validHex($company?->bill_color_primary) ?? $fromLogo['primary'], '#ffffff', 4.5);
        $accent = self::readableOn(self::validHex($company?->bill_color_accent) ?? $fromLogo['accent'], '#ffffff', 3.0);

        $watermarkSetting = (string) ($company?->bill_watermark ?? 'light');
        $watermark = $media !== null && isset(self::WATERMARK_OPACITY[$watermarkSetting])
            ? self::cachedWatermark($media, self::WATERMARK_OPACITY[$watermarkSetting])
            : null;

        return [
            'primary' => $primary,
            'accent' => $accent,
            'tint' => self::mix($primary, '#ffffff', 0.90),
            'soft' => self::mix($primary, '#ffffff', 0.95),
            'muted_on_primary' => self::mix($primary, '#ffffff', 0.70),
            'watermark' => $watermark,
            'notes' => self::notes($company),
            'custom_note' => filled($company?->bill_note_custom) ? trim((string) $company->bill_note_custom) : null,
            'support' => filled($company?->tech_number) ? trim((string) $company->tech_number) : null,
        ];
    }

    /**
     * The standing warnings, each switchable in Settings.
     *
     * @return list<string>
     */
    public static function notes(?Company $company): array
    {
        $notes = [];

        if ($company?->bill_note_receipt ?? true) {
            $notes[] = 'Never pay without an official receipt.';
        }

        if (($company?->bill_note_momo ?? true) && filled($company?->momo_number)) {
            $notes[] = 'Send MoMo only to the number on this bill.';
        }

        return $notes;
    }

    /**
     * @return array{primary: string, accent: string}
     */
    private static function cachedLogoColors(Media $media): array
    {
        return Cache::rememberForever(self::mediaKey('bill-colors:v1', $media), function () use ($media): array {
            $image = self::load($media);

            return $image !== null ? self::pickColors($image) : ['primary' => self::DEFAULT_PRIMARY, 'accent' => self::DEFAULT_ACCENT];
        });
    }

    private static function cachedWatermark(Media $media, float $opacity): ?string
    {
        $value = Cache::rememberForever(self::mediaKey('bill-watermark:v1:'.$opacity, $media), function () use ($media, $opacity): string {
            $image = self::load($media);

            return $image !== null ? (self::fade($image, $opacity) ?? '') : '';
        });

        return $value !== '' ? $value : null;
    }

    private static function mediaKey(string $prefix, Media $media): string
    {
        return $prefix.':'.$media->id.':'.($media->updated_at?->getTimestamp() ?? 0);
    }

    private static function load(Media $media): ?GdImage
    {
        if ($media->mime_type === 'image/svg+xml' || ! is_file($media->getPath())) {
            return null;
        }

        try {
            $contents = file_get_contents($media->getPath());
            $image = $contents !== false ? @imagecreatefromstring($contents) : false;
        } catch (Throwable) {
            return null;
        }

        if (! $image instanceof GdImage) {
            return null;
        }

        if (! imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }

        return $image;
    }

    /**
     * The logo's main colour and a second one: sample the pixels, group the
     * coloured ones by hue, weight by how colourful they are, and take the
     * strongest group, then the strongest group with a clearly different
     * hue. White, transparent and near-grey pixels are background, not
     * brand — a black-and-grey logo keeps the default accent.
     *
     * @return array{primary: string, accent: string}
     */
    public static function pickColors(GdImage $image): array
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $step = max(1, (int) floor(max($width, $height) / 80));

        /** @var array<int, array{weight: float, r: float, g: float, b: float, n: int}> $buckets */
        $buckets = [];
        $dark = ['r' => 0, 'g' => 0, 'b' => 0, 'n' => 0];

        for ($x = 0; $x < $width; $x += $step) {
            for ($y = 0; $y < $height; $y += $step) {
                $rgba = imagecolorat($image, $x, $y);
                $alpha = ($rgba >> 24) & 0x7F;

                if ($alpha > 64) {
                    continue;
                }

                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;
                [$hue, $saturation, $lightness] = self::hsl($r, $g, $b);

                if ($lightness > 0.93) {
                    continue;
                }

                if ($saturation < 0.25 || $lightness < 0.08) {
                    if ($lightness < 0.5) {
                        $dark['r'] += $r;
                        $dark['g'] += $g;
                        $dark['b'] += $b;
                        $dark['n']++;
                    }

                    continue;
                }

                $bin = (int) floor($hue / 15) % 24;
                $buckets[$bin] ??= ['weight' => 0.0, 'r' => 0.0, 'g' => 0.0, 'b' => 0.0, 'n' => 0];
                $buckets[$bin]['weight'] += 0.3 + $saturation;
                $buckets[$bin]['r'] += $r;
                $buckets[$bin]['g'] += $g;
                $buckets[$bin]['b'] += $b;
                $buckets[$bin]['n']++;
            }
        }

        $colour = fn (array $bucket): string => self::hex($bucket['r'] / $bucket['n'], $bucket['g'] / $bucket['n'], $bucket['b'] / $bucket['n']);

        if ($buckets === []) {
            return [
                'primary' => $dark['n'] > 0 ? self::hex($dark['r'] / $dark['n'], $dark['g'] / $dark['n'], $dark['b'] / $dark['n']) : self::DEFAULT_PRIMARY,
                'accent' => self::DEFAULT_ACCENT,
            ];
        }

        uasort($buckets, fn (array $a, array $b): int => $b['weight'] <=> $a['weight']);
        $primaryBin = array_key_first($buckets);
        $primary = $buckets[$primaryBin];
        $accent = null;

        foreach ($buckets as $bin => $bucket) {
            $distance = min(abs($bin - $primaryBin), 24 - abs($bin - $primaryBin));

            if ($distance >= 3 && $bucket['weight'] >= $primary['weight'] * 0.08) {
                $accent = $bucket;
                break;
            }
        }

        return [
            'primary' => $colour($primary),
            'accent' => $accent !== null ? $colour($accent) : self::mix($colour($primary), '#ffffff', 0.35),
        ];
    }

    /**
     * The logo at $opacity on a transparent background, as a PNG data URI.
     */
    public static function fade(GdImage $image, float $opacity): ?string
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1.0, 600 / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 255, 255, 255, 127));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        // COLORIZE's alpha is added to every pixel's own, so opaque pixels
        // end at (1 - opacity) and transparent ones stay transparent.
        imagefilter($canvas, IMG_FILTER_COLORIZE, 0, 0, 0, (int) round(127 * (1 - $opacity)));

        ob_start();
        imagepng($canvas);
        $png = (string) ob_get_clean();

        return $png !== '' ? 'data:image/png;base64,'.base64_encode($png) : null;
    }

    public static function validHex(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^#[0-9a-fA-F]{6}$/', $value) === 1 ? strtolower($value) : null;
    }

    /**
     * $colour darkened (mixed with black) until it reaches $ratio contrast
     * against $background.
     */
    public static function readableOn(string $colour, string $background, float $ratio): string
    {
        for ($darken = 0.0; $darken <= 0.9; $darken += 0.05) {
            $candidate = self::mix($colour, '#000000', $darken);

            if (self::contrast($candidate, $background) >= $ratio) {
                return $candidate;
            }
        }

        return self::mix($colour, '#000000', 0.9);
    }

    public static function contrast(string $first, string $second): float
    {
        $a = self::luminance($first);
        $b = self::luminance($second);

        return (max($a, $b) + 0.05) / (min($a, $b) + 0.05);
    }

    /**
     * $from moved $amount (0–1) of the way towards $to.
     */
    public static function mix(string $from, string $to, float $amount): string
    {
        [$r1, $g1, $b1] = self::rgb($from);
        [$r2, $g2, $b2] = self::rgb($to);

        return self::hex($r1 + ($r2 - $r1) * $amount, $g1 + ($g2 - $g1) * $amount, $b1 + ($b2 - $b1) * $amount);
    }

    private static function luminance(string $colour): float
    {
        $channel = function (int $value): float {
            $value /= 255;

            return $value <= 0.03928 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        };

        [$r, $g, $b] = self::rgb($colour);

        return 0.2126 * $channel($r) + 0.7152 * $channel($g) + 0.0722 * $channel($b);
    }

    /**
     * @return array{0: int, 1: int, 2: int}
     */
    private static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');

        return [(int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2))];
    }

    private static function hex(float $r, float $g, float $b): string
    {
        $clamp = fn (float $value): int => (int) max(0, min(255, round($value)));

        return sprintf('#%02x%02x%02x', $clamp($r), $clamp($g), $clamp($b));
    }

    /**
     * @return array{0: float, 1: float, 2: float} hue 0–360, saturation and lightness 0–1
     */
    private static function hsl(int $r, int $g, int $b): array
    {
        $r /= 255;
        $g /= 255;
        $b /= 255;
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $lightness = ($max + $min) / 2;

        if ($max === $min) {
            return [0.0, 0.0, $lightness];
        }

        $delta = $max - $min;
        $saturation = $lightness > 0.5 ? $delta / (2 - $max - $min) : $delta / ($max + $min);

        $hue = match ($max) {
            $r => ($g - $b) / $delta + ($g < $b ? 6 : 0),
            $g => ($b - $r) / $delta + 2,
            default => ($r - $g) / $delta + 4,
        };

        return [$hue * 60, $saturation, $lightness];
    }
}
