<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Media;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Validates, sanitizes, and re-encodes image attachments sent with chat messages.
 *
 * Security hardening pipeline:
 * 1. Strict allowlist of raster image types (PNG, JPEG, WebP, GIF — never SVG/HTML).
 * 2. Magic-byte verification via finfo + header check via getimagesizefromstring().
 * 3. Decompression-bomb guard: rejects images exceeding 4096px on either edge or 16M pixels
 *    BEFORE decoding into memory.
 * 4. Full GD pixel re-encoding (plus downscaling to max 1600px longest edge), which strips
 *    EXIF/GPS metadata, comments, ICC quirks, and any appended polyglot/malware payloads.
 */
class ImageAttachmentValidator
{
    public const MAX_ATTACHMENTS = 4;
    public const MAX_BYTES_PER_IMAGE = 5 * 1024 * 1024; // 5 MB raw upload cap
    public const MAX_DIMENSION = 4096;
    public const MAX_PIXELS = 16_000_000;
    public const RESIZE_MAX_EDGE = 1600;

    /**
     * @var list<string>
     */
    public const ALLOWED_MIME_TYPES = [
        'image/png',
        'image/jpeg',
        'image/webp',
        'image/gif',
    ];

    public function __construct(
        private readonly Json $json
    ) {
    }

    /**
     * Validate, sanitize, and re-encode incoming attachments from a chat request.
     *
     * @param mixed $rawAttachments
     * @return list<array{name: string, mime_type: string, size_bytes: int, data_url: string}>
     * @throws LocalizedException
     */
    public function validate(mixed $rawAttachments): array
    {
        if ($rawAttachments === null || $rawAttachments === []) {
            return [];
        }

        if (!is_array($rawAttachments) || !array_is_list($rawAttachments)) {
            throw new LocalizedException(__('Invalid attachments format.'));
        }

        if (count($rawAttachments) > self::MAX_ATTACHMENTS) {
            throw new LocalizedException(
                __('You can attach up to %1 images per message.', self::MAX_ATTACHMENTS)
            );
        }

        $validated = [];
        foreach ($rawAttachments as $index => $item) {
            if (!is_array($item)) {
                throw new LocalizedException(__('Invalid image attachment at position %1.', $index + 1));
            }
            $validated[] = $this->validateSingle($item, $index + 1);
        }

        return $validated;
    }

    /**
     * Decode stored JSON attachments from a mago_message row.
     *
     * @param mixed $raw
     * @return list<array{name: string, mime_type: string, size_bytes: int, data_url: string}>
     */
    public function decodeStored(mixed $raw): array
    {
        if (is_array($raw)) {
            return $this->filterValidStored($raw);
        }

        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }

        try {
            $decoded = $this->json->unserialize($raw);
        } catch (\Throwable) {
            return [];
        }

        return is_array($decoded) ? $this->filterValidStored($decoded) : [];
    }

    /**
     * Produce a log-safe summary without raw base64 bytes.
     *
     * @param mixed $attachments
     * @return list<array{name: string, mime_type: string, approx_bytes: int}>
     */
    public function summarize(mixed $attachments): array
    {
        if (!is_array($attachments)) {
            return [];
        }

        $summary = [];
        foreach ($attachments as $item) {
            if (!is_array($item)) {
                continue;
            }
            $dataUrl = is_string($item['data_url'] ?? null) ? $item['data_url'] : '';
            $commaPos = strpos($dataUrl, ',');
            $b64Len = $commaPos !== false ? strlen($dataUrl) - $commaPos - 1 : 0;
            $summary[] = [
                'name' => $this->sanitizeName((string)($item['name'] ?? 'image')),
                'mime_type' => (string)($item['mime_type'] ?? 'unknown'),
                'approx_bytes' => is_int($item['size_bytes'] ?? null)
                    ? $item['size_bytes']
                    : (int)floor(($b64Len * 3) / 4),
            ];
        }

        return $summary;
    }

    /**
     * @param array<string, mixed> $item
     * @param int $position
     * @return array{name: string, mime_type: string, size_bytes: int, data_url: string}
     * @throws LocalizedException
     */
    private function validateSingle(array $item, int $position): array
    {
        $dataUrl = $item['data_url'] ?? '';
        if (!is_string($dataUrl) || $dataUrl === '') {
            throw new LocalizedException(__('Image attachment #%1 is empty.', $position));
        }

        if (!preg_match('/^data:([a-zA-Z0-9.+\/-]+);base64,([A-Za-z0-9+\/=\r\n]+)$/', $dataUrl, $matches)) {
            throw new LocalizedException(__('Image attachment #%1 must be a valid base64 data URL.', $position));
        }

        $base64Body = preg_replace('/\s+/', '', $matches[2]) ?? '';
        if ((int)floor((strlen($base64Body) * 3) / 4) > self::MAX_BYTES_PER_IMAGE + 16) {
            throw new LocalizedException(
                __('Image attachment #%1 exceeds the maximum allowed size of 5 MB.', $position)
            );
        }

        $binary = base64_decode($base64Body, true);
        if ($binary === false || $binary === '') {
            throw new LocalizedException(__('Image attachment #%1 contains invalid base64 data.', $position));
        }

        if (strlen($binary) > self::MAX_BYTES_PER_IMAGE) {
            throw new LocalizedException(
                __('Image attachment #%1 exceeds the maximum allowed size of 5 MB.', $position)
            );
        }

        $detectedMime = $this->detectMimeType($binary);
        if (!in_array($detectedMime, self::ALLOWED_MIME_TYPES, true)) {
            throw new LocalizedException(
                __(
                    'Image attachment #%1 has unsupported type "%2". Allowed types: PNG, JPEG, WebP, GIF.',
                    $position,
                    $detectedMime ?: 'unknown'
                )
            );
        }

        // Decompression-bomb & header consistency check BEFORE pixel decoding
        $imageInfo = @getimagesizefromstring($binary);
        if (!is_array($imageInfo)) {
            throw new LocalizedException(__('Image attachment #%1 is corrupted or unreadable.', $position));
        }

        $width = (int)($imageInfo[0] ?? 0);
        $height = (int)($imageInfo[1] ?? 0);
        $headerMime = strtolower(trim((string)($imageInfo['mime'] ?? '')));

        if ($headerMime !== $detectedMime) {
            throw new LocalizedException(__('Image attachment #%1 has inconsistent image headers.', $position));
        }

        if ($width <= 0 || $height <= 0) {
            throw new LocalizedException(__('Image attachment #%1 has invalid dimensions.', $position));
        }

        if (
            $width > self::MAX_DIMENSION
            || $height > self::MAX_DIMENSION
            || ($width * $height) > self::MAX_PIXELS
        ) {
            throw new LocalizedException(
                __(
                    'Image attachment #%1 dimensions (%2x%3) exceed the maximum allowed size (%4x%4).',
                    $position,
                    $width,
                    $height,
                    self::MAX_DIMENSION
                )
            );
        }

        [$cleanBinary, $outputMime] = $this->reencodeAndResize($binary, $detectedMime, $width, $height, $position);
        $name = $this->sanitizeName((string)($item['name'] ?? ('image-' . $position)));

        return [
            'name' => $name,
            'mime_type' => $outputMime,
            'size_bytes' => strlen($cleanBinary),
            'data_url' => 'data:' . $outputMime . ';base64,' . base64_encode($cleanBinary),
        ];
    }

    /**
     * Re-encode via GD (and downscale if needed) to strip EXIF/GPS metadata, comments,
     * and any appended polyglot/malware payloads.
     *
     * @return array{0: string, 1: string} [cleanBinary, outputMime]
     * @throws LocalizedException
     */
    private function reencodeAndResize(
        string $binary,
        string $mime,
        int $width,
        int $height,
        int $position
    ): array {
        if (!function_exists('imagecreatefromstring')) {
            throw new LocalizedException(
                __('PHP GD extension is required to safely process image attachments.')
            );
        }

        $src = @imagecreatefromstring($binary);
        if (!$src instanceof \GdImage) {
            throw new LocalizedException(__('Image attachment #%1 could not be decoded.', $position));
        }

        $target = $src;
        $maxEdge = max($width, $height);
        if ($maxEdge > self::RESIZE_MAX_EDGE) {
            $scale = self::RESIZE_MAX_EDGE / $maxEdge;
            $newW = max(1, (int)round($width * $scale));
            $newH = max(1, (int)round($height * $scale));
            $resized = imagecreatetruecolor($newW, $newH);
            if ($resized instanceof \GdImage) {
                if ($mime !== 'image/jpeg') {
                    imagealphablending($resized, false);
                    imagesavealpha($resized, true);
                    $transparent = imagecolorallocatealpha($resized, 0, 0, 0, 127);
                    if ($transparent !== false) {
                        imagefilledrectangle($resized, 0, 0, $newW, $newH, $transparent);
                    }
                }
                imagecopyresampled($resized, $src, 0, 0, 0, 0, $newW, $newH, $width, $height);
                imagedestroy($src);
                $target = $resized;
            }
        } elseif ($mime !== 'image/jpeg') {
            imagesavealpha($target, true);
        }

        ob_start();
        $outputMime = $mime;
        $ok = match ($mime) {
            'image/jpeg' => imagejpeg($target, null, 85),
            'image/webp' => function_exists('imagewebp')
                ? imagewebp($target, null, 85)
                : (($outputMime = 'image/png') && imagepng($target, null, 6)),
            default => (($outputMime = 'image/png') && imagepng($target, null, 6)),
        };
        $cleanBinary = ob_get_clean();
        imagedestroy($target);

        if (!$ok || !is_string($cleanBinary) || $cleanBinary === '') {
            throw new LocalizedException(__('Image attachment #%1 could not be sanitized.', $position));
        }

        return [$cleanBinary, $outputMime];
    }

    private function detectMimeType(string $binary): string
    {
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = $finfo->buffer($binary);

        return is_string($mime) ? strtolower(trim($mime)) : '';
    }

    private function sanitizeName(string $name): string
    {
        $base = basename(str_replace('\\', '/', trim($name)));
        $clean = preg_replace('/[^\p{L}\p{N}._\- ]/u', '', $base) ?? '';
        $clean = trim($clean);
        if ($clean === '') {
            return 'image';
        }

        return mb_substr($clean, 0, 120);
    }

    /**
     * @param array<mixed> $rows
     * @return list<array{name: string, mime_type: string, size_bytes: int, data_url: string}>
     */
    private function filterValidStored(array $rows): array
    {
        $result = [];
        foreach ($rows as $row) {
            if (
                is_array($row)
                && is_string($row['data_url'] ?? null)
                && str_starts_with($row['data_url'], 'data:image/')
            ) {
                $dataUrl = $row['data_url'];
                $commaPos = strpos($dataUrl, ',');
                $approxBytes = $commaPos !== false
                    ? (int)floor(((strlen($dataUrl) - $commaPos - 1) * 3) / 4)
                    : 0;
                $result[] = [
                    'name' => is_string($row['name'] ?? null) ? $row['name'] : 'image',
                    'mime_type' => is_string($row['mime_type'] ?? null) ? $row['mime_type'] : 'image/png',
                    'size_bytes' => is_int($row['size_bytes'] ?? null) ? $row['size_bytes'] : $approxBytes,
                    'data_url' => $dataUrl,
                ];
            }
        }

        return $result;
    }
}
