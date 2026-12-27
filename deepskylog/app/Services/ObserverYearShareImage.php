<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Storage;

/**
 * The picture social media show for a shared link to a year in review
 * (og:image): the year, the name, the totals and the first drawing, over star
 * trails. Facebook takes only a link, so this is what a shared page looks like
 * there. Made on the first request and kept next to the SharePreviewImage ones.
 */
class ObserverYearShareImage
{
    public const WIDTH = 1200;

    public const HEIGHT = 630;

    /** Drawn larger and scaled down: GD does not smooth arcs. */
    private const SCALE = 2;

    /** Raise when the picture looks different, so sites fetch it again. */
    private const VERSION = 1;

    public function __construct(private readonly User $observer, private readonly int $year, private readonly array $summary)
    {
    }

    public static function url(User $observer, int $year, array $summary): string
    {
        return route('observer.year.share-image', [
            'observer' => $observer->slug,
            'year'     => $year,
            'v'        => (new self($observer, $year, $summary))->version(),
        ]);
    }

    /**
     * What the picture shows, hashed: another address when it changes.
     */
    public function version(): string
    {
        return substr(sha1(json_encode([
            self::VERSION, $this->observer->name, $this->year, $this->summary['totals'], $this->summary['new_objects']['count'],
            $this->summary['drawing_ids'][0] ?? null, app()->getLocale(),
        ])), 0, 12);
    }

    /**
     * The JPEG file.
     *
     * @param  string|null  $drawing  the drawing's URL
     */
    public function render(?string $drawing): string
    {
        $disk   = Storage::disk('local');
        $target = SharePreviewImage::DIRECTORY . '/year-' . $this->observer->id . '-' . $this->year . '-' . app()->getLocale() . '-' . $this->version() . '.jpg';
        if (! $disk->exists($target)) {
            $temporary = $target . '.' . bin2hex(random_bytes(4)) . '.tmp';
            $disk->put($temporary, $this->draw($drawing));
            $disk->move($temporary, $target);
        }

        return $disk->path($target);
    }

    private function draw(?string $drawing): string
    {
        $s     = self::SCALE;
        $image = imagecreatetruecolor(self::WIDTH * $s, self::HEIGHT * $s);
        for ($y = 0; $y < self::HEIGHT * $s; $y++) {
            $f = $y / (self::HEIGHT * $s);
            imageline($image, 0, $y, self::WIDTH * $s, $y, imagecolorallocate($image, (int) (7 + 22 * $f), (int) (11 + 32 * $f), (int) (32 + 52 * $f)));
        }
        $this->trails($image);

        $file      = $this->drawingFile($drawing);
        $textWidth = $file !== null ? 640 : self::WIDTH - 128;
        if ($file !== null) {
            $this->drawing($image, $file);
        }

        $white = imagecolorallocate($image, 255, 255, 255);
        $soft  = imagecolorallocate($image, 190, 203, 228);
        $amber = imagecolorallocate($image, 255, 201, 112);

        $this->text($image, __('Year in review'), 64, 104, 26, $amber, $textWidth, true);
        $this->text($image, (string) $this->year, 56, 262, 118, $white, $textWidth, true);
        $this->text($image, (string) $this->observer->name, 64, 330, 36, $white, $textWidth, true);

        $totals = $this->summary['totals'];
        $facts  = array_slice(array_filter([
            __('Observations')      => $totals['observations'],
            __('Nights')            => $totals['nights'],
            __('Different objects') => $totals['objects'],
        ]), 0, 3, true);
        $column = $textWidth / max(1, count($facts));
        $x      = 64;
        foreach ($facts as $label => $value) {
            $this->text($image, (string) $value, $x, 452, 50, $white, $column - 24, true);
            $this->text($image, $label, $x, 492, 19, $soft, $column - 24);
            $x += $column;
        }
        $this->text($image, 'DeepskyLog', 64, 572, 22, $amber, $textWidth, true);

        $result = imagecreatetruecolor(self::WIDTH, self::HEIGHT);
        imagecopyresampled($result, $image, 0, 0, 0, 0, self::WIDTH, self::HEIGHT, self::WIDTH * $s, self::HEIGHT * $s);
        ob_start();
        imagejpeg($result, null, 86);

        return (string) ob_get_clean();
    }

    /**
     * Star trails around a pole, the same for everyone.
     */
    private function trails(\GdImage $image): void
    {
        $s      = self::SCALE;
        $random = new \Random\Randomizer(new \Random\Engine\Mt19937(20));
        imagesetthickness($image, 2);
        for ($i = 0; $i < 210; $i++) {
            $radius      = $random->getInt(20, 1150) * $s;
            $start       = $random->getInt(0, 359);
            [$r, $g, $b] = [[190, 210, 255], [255, 255, 255], [255, 226, 180]][$random->getInt(0, 2)];
            $colour      = imagecolorallocatealpha($image, $r, $g, $b, $random->getInt(78, 116));
            imagearc($image, 760 * $s, 120 * $s, 2 * $radius, 2 * $radius, $start, $start + $random->getInt(8, 26), $colour);
        }
        imagesetthickness($image, 1);
    }

    private function drawingFile(?string $drawing): ?string
    {
        $relative = $drawing !== null ? SharePreviewImage::relativePath($drawing) : null;

        return $relative !== null ? SharePreviewImage::render($relative) : null;
    }

    /**
     * The middle of the drawing as a square on the right.
     */
    private function drawing(\GdImage $image, string $file): void
    {
        $source = @imagecreatefromstring((string) file_get_contents($file));
        if ($source === false) {
            return;
        }

        $s    = self::SCALE;
        $side = min(imagesx($source), imagesy($source));
        imagecopyresampled(
            $image,
            $source,
            738 * $s,
            100 * $s,
            intdiv(imagesx($source) - $side, 2),
            intdiv(imagesy($source) - $side, 2),
            400 * $s,
            400 * $s,
            $side,
            $side,
        );
    }

    /**
     * A line of text with its baseline at $y, made smaller until it fits.
     */
    private function text(\GdImage $image, string $text, float $x, float $y, float $size, int $colour, float $width, bool $bold = false): void
    {
        $font = $this->font($text, $bold);
        while ($size > 10) {
            $box = imagettfbbox($size, 0, $font, $text);
            if ($box[2] - $box[0] <= $width) {
                break;
            }
            $size--;
        }
        imagettftext($image, $size * self::SCALE, 0, (int) ($x * self::SCALE), (int) ($y * self::SCALE), $colour, $font, $text);
    }

    /**
     * The Nunito files hold the Latin letters only; DejaVu, which dompdf
     * brings, has Greek and Cyrillic too.
     */
    private function font(string $text, bool $bold): string
    {
        if (preg_match('/[^\x{0020}-\x{017F}\x{2010}-\x{2026}]/u', $text)) {
            return base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans' . ($bold ? '-Bold' : '') . '.ttf');
        }

        return resource_path('fonts/Nunito-' . ($bold ? 'Bold' : 'Regular') . '.ttf');
    }
}
