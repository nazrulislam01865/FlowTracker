<?php

namespace App\Support;

/** Sample-email attachment policy. Keep this identical in both bridge applications. */
final class SampleAttachment
{
    public const MAX_KILOBYTES = 10240;

    public const IMAGE_MIMES = [
        'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'jpe' => ['image/jpeg'], 'jfif' => ['image/jpeg'],
        'png' => ['image/png'], 'gif' => ['image/gif'], 'webp' => ['image/webp'],
        'bmp' => ['image/bmp', 'image/x-ms-bmp', 'image/x-bmp'],
        'tif' => ['image/tiff', 'image/x-tiff'], 'tiff' => ['image/tiff', 'image/x-tiff'],
        'ico' => ['image/vnd.microsoft.icon', 'image/x-icon'],
        'avif' => ['image/avif', 'image/avif-sequence'],
        'heic' => ['image/heic', 'image/heic-sequence', 'image/heif', 'image/heif-sequence'],
        'heif' => ['image/heif', 'image/heif-sequence', 'image/heic', 'image/heic-sequence'],
    ];

    public const DOCUMENT_MIMES = [
        'pdf' => ['application/pdf'],
        'doc' => ['application/msword', 'application/vnd.ms-word'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
    ];

    private const BROWSER_IMAGES = ['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/bmp', 'image/x-ms-bmp', 'image/x-bmp', 'image/vnd.microsoft.icon', 'image/x-icon', 'image/avif'];

    public static function extensions(): array
    {
        return array_keys(self::IMAGE_MIMES + self::DOCUMENT_MIMES);
    }

    public static function accept(): string
    {
        return implode(',', array_merge(
            array_map(static fn (string $extension): string => '.'.$extension, self::extensions()),
            ['application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        ));
    }

    public static function matches(string $extension, string $mime): bool
    {
        $extension = strtolower($extension);
        $mime = strtolower(trim($mime));
        // Preserve normalization of verified common raster conversions with stale extensions.
        if (in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)
            && in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) return true;
        $types = (self::IMAGE_MIMES + self::DOCUMENT_MIMES)[$extension] ?? [];
        return in_array($mime, $types, true);
    }

    /** Some Fileinfo versions report valid Office/PDF files as generic containers.
     * Only use a content-verified fallback; never trust the browser MIME or extension alone.
     */
    public static function matchesFile(string $extension, string $mime, string $path): bool
    {
        if (self::matches($extension, $mime)) return true;
        $extension = strtolower($extension);
        $mime = strtolower(trim($mime));
        if (! is_file($path) || ! is_readable($path)) return false;

        if ($extension === 'pdf' && in_array($mime, ['application/x-pdf', 'application/octet-stream', 'text/plain'], true)) {
            $prefix = file_get_contents($path, false, null, 0, 1024);
            return is_string($prefix)
                && preg_match('/\A(?:\xEF\xBB\xBF)?[\x00\x09\x0A\x0C\x0D\x20]*%PDF-[0-9]\.[0-9]/', $prefix) === 1;
        }

        if ($extension === 'doc' && in_array($mime, ['application/x-ole-storage', 'application/cdfv2', 'application/vnd.ms-office', 'application/octet-stream', 'application/x-cdf'], true)) {
            $bytes = file_get_contents($path, false, null, 0, self::MAX_KILOBYTES * 1024 + 1);
            if (! is_string($bytes) || strlen($bytes) > self::MAX_KILOBYTES * 1024) return false;
            // Legacy Word compound documents contain a WordDocument directory entry.
            return str_starts_with($bytes, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")
                && str_contains($bytes, "W\0o\0r\0d\0D\0o\0c\0u\0m\0e\0n\0t\0\0\0");
        }

        if ($extension === 'docx' && in_array($mime, ['application/zip', 'application/x-zip', 'application/x-zip-compressed', 'application/octet-stream'], true)) {
            // Inspect package entry names only; do not extract or execute any content.
            try {
                if (class_exists(\ZipArchive::class)) {
                    $zip = new \ZipArchive();
                    if ($zip->open($path, \ZipArchive::RDONLY) !== true) return false;
                    try {
                        return $zip->locateName('[Content_Types].xml') !== false
                            && $zip->locateName('word/document.xml') !== false
                            && $zip->locateName('word/vbaProject.bin', \ZipArchive::FL_NOCASE) === false;
                    } finally {
                        $zip->close();
                    }
                }
                $zip = new \PharData($path);
                return isset($zip['[Content_Types].xml'], $zip['word/document.xml'])
                    && ! isset($zip['word/vbaProject.bin']);
            } catch (\Throwable) {
                return false;
            }
        }

        return false;
    }

    public static function inlineImage(string $mime): bool
    {
        return in_array(strtolower(trim($mime)), self::BROWSER_IMAGES, true);
    }

    public static function rules(): array
    {
        return ['required', 'file', 'max:'.self::MAX_KILOBYTES,
            static function (string $attribute, mixed $value, \Closure $fail): void {
                if (! $value instanceof \Illuminate\Http\UploadedFile) return;
                $extension = strtolower($value->getClientOriginalExtension());
                $mime = (string) $value->getMimeType();
                if (! self::matchesFile($extension, $mime, (string) $value->getRealPath())) {
                    $fail('Choose a valid supported image, PDF or Word document.');
                }
            },
        ];
    }
}
