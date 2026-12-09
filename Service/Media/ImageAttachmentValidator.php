<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Media;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;

/**
 * Validates and normalizes image attachments sent with chat messages.
 *
 * Images arrive as base64 data URLs in the chat JSON payload. Validation decodes the payload,
 * enforces size and count limits, and inspects the actual binary bytes with finfo so spoofed
 * MIME types or non-image files are rejected before anything is stored or sent to an AI provider.
 */
class ImageAttachmentValidator
{
    public const MAX_ATTACHMENTS = 4;
    public const MAX_BYTES_PER_IMAGE = 5 * 1024 * 1024; // 5 MB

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
     * Validate and normalize incoming attachments from a chat request.
     *
     * @param mixed $rawAttachments
     * @return list<array{name: string, mime_type: string, data_url: string}>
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
     * @return list<array{name: string, mime_type: string, data_url: string}>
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
                'approx_bytes' => (int)floor(($b64Len * 3) / 4),
            ];
        }

        return $summary;
    }

    /**
     * @param array<string, mixed> $item
     * @param int $position
     * @return array{name: string, mime_type: string, data_url: string}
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
        // Fast upper-bound check before allocating decoded binary in memory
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

        $name = $this->sanitizeName((string)($item['name'] ?? ('image-' . $position)));

        return [
            'name' => $name,
            'mime_type' => $detectedMime,
            'data_url' => 'data:' . $detectedMime . ';base64,' . base64_encode($binary),
        ];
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
     * @return list<array{name: string, mime_type: string, data_url: string}>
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
                $result[] = [
                    'name' => is_string($row['name'] ?? null) ? $row['name'] : 'image',
                    'mime_type' => is_string($row['mime_type'] ?? null) ? $row['mime_type'] : 'image/png',
                    'data_url' => $row['data_url'],
                ];
            }
        }

        return $result;
    }
}
