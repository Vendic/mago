<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Media;

use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Service\Media\ImageAttachmentException;
use MagoAssistant\Mago\Service\Media\ImageAttachmentValidator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ImageAttachmentValidatorTest extends TestCase
{
    private const TINY_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    private ImageAttachmentValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new ImageAttachmentValidator(new Json());
    }

    #[Test]
    public function itReturnsEmptyListWhenNoAttachmentsProvided(): void
    {
        self::assertSame([], $this->validator->validate(null));
        self::assertSame([], $this->validator->validate([]));
    }

    #[Test]
    public function itValidatesReencodesAndNormalizesAValidPngImage(): void
    {
        $result = $this->validator->validate([
            [
                'name' => '../../screenshot (1).png',
                'mime_type' => 'image/jpeg', // spoofed header must be replaced by detected MIME
                'data_url' => 'data:image/jpeg;base64,' . self::TINY_PNG_BASE64,
            ],
        ]);

        self::assertCount(1, $result);
        self::assertSame('screenshot 1.png', $result[0]['name']);
        self::assertSame('image/png', $result[0]['mime_type']);
        self::assertGreaterThan(0, $result[0]['size_bytes']);
        self::assertStringStartsWith('data:image/png;base64,', $result[0]['data_url']);
    }

    #[Test]
    public function itStripsLeadingDotsFromFilenames(): void
    {
        $result = $this->validator->validate([
            [
                'name' => '...hidden.png',
                'data_url' => 'data:image/png;base64,' . self::TINY_PNG_BASE64,
            ],
            [
                'name' => '....',
                'data_url' => 'data:image/png;base64,' . self::TINY_PNG_BASE64,
            ],
        ]);

        self::assertSame('hidden.png', $result[0]['name']);
        self::assertSame('image', $result[1]['name']);
    }

    #[Test]
    public function itStripsAppendedPolyglotPayloadViaGdReencoding(): void
    {
        $polyglotBinary = base64_decode(self::TINY_PNG_BASE64, true) . '<?php system($_GET["cmd"]); ?>';
        $result = $this->validator->validate([
            [
                'name' => 'polyglot.png',
                'data_url' => 'data:image/png;base64,' . base64_encode($polyglotBinary),
            ],
        ]);

        $cleanB64 = substr($result[0]['data_url'], strlen('data:image/png;base64,'));
        $cleanBinary = base64_decode($cleanB64, true);

        self::assertIsString($cleanBinary);
        self::assertStringNotContainsString('<?php', $cleanBinary);
        self::assertStringNotContainsString('system', $cleanBinary);
    }

    #[Test]
    public function itRejectsSvgPayload(): void
    {
        $this->expectException(ImageAttachmentException::class);
        $this->expectExceptionMessage('unsupported type');

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>';
        $this->validator->validate([
            [
                'name' => 'xss.svg',
                'data_url' => 'data:image/svg+xml;base64,' . base64_encode($svg),
            ],
        ]);
    }

    #[Test]
    public function itRejectsNonImagePayloadWithSpoofedHeader(): void
    {
        $this->expectException(ImageAttachmentException::class);
        $this->expectExceptionMessage('unsupported type');

        $this->validator->validate([
            [
                'name' => 'evil.png',
                'data_url' => 'data:image/png;base64,' . base64_encode('<html><script>alert(1)</script></html>'),
            ],
        ]);
    }

    #[Test]
    public function itRejectsDecompressionBombExceedingMaxPixels(): void
    {
        $this->expectException(ImageAttachmentException::class);
        $this->expectExceptionMessage('exceed the maximum allowed size');

        // 3100x3100 = 9,610,000 pixels (under 4096 edge, over 9,000,000 MAX_PIXELS cap)
        $rawPng = (string)base64_decode(self::TINY_PNG_BASE64, true);
        $bombPng = substr($rawPng, 0, 16) . pack('NN', 3100, 3100) . substr($rawPng, 24);

        $this->validator->validate([
            [
                'name' => 'bomb.png',
                'data_url' => 'data:image/png;base64,' . base64_encode($bombPng),
            ],
        ]);
    }

    #[Test]
    public function itDownscalesLargeImagesToMaxEdge(): void
    {
        $img = imagecreatetruecolor(2000, 1000);
        ob_start();
        imagepng($img);
        $largeBinary = (string)ob_get_clean();
        imagedestroy($img);

        $result = $this->validator->validate([
            [
                'name' => 'wide.png',
                'data_url' => 'data:image/png;base64,' . base64_encode($largeBinary),
            ],
        ]);

        $cleanB64 = substr($result[0]['data_url'], strlen('data:image/png;base64,'));
        $info = getimagesizefromstring((string)base64_decode($cleanB64, true));
        self::assertIsArray($info);
        self::assertSame(1600, $info[0]);
        self::assertSame(800, $info[1]);
    }

    #[Test]
    public function itFallsBackToJpegWhenReencodedPngExceedsOutputCap(): void
    {
        // High-entropy noise PNG at 900x900 exceeds 1.5 MB as PNG (while < 5 MB), but compresses well as JPEG
        $state = 42;
        $img = imagecreatetruecolor(900, 900);
        for ($y = 0; $y < 900; $y++) {
            for ($x = 0; $x < 900; $x++) {
                $state = ($state * 1664525 + 1013904223) & 0xFFFFFFFF;
                imagesetpixel($img, $x, $y, $state & 0xFFFFFF);
            }
        }
        ob_start();
        imagepng($img, null, 6);
        $noisyPng = (string)ob_get_clean();
        imagedestroy($img);

        self::assertGreaterThan(ImageAttachmentValidator::MAX_OUTPUT_BYTES_PER_IMAGE, strlen($noisyPng));
        self::assertLessThan(ImageAttachmentValidator::MAX_BYTES_PER_IMAGE, strlen($noisyPng));

        $result = $this->validator->validate([
            [
                'name' => 'noisy.png',
                'data_url' => 'data:image/png;base64,' . base64_encode($noisyPng),
            ],
        ]);

        self::assertCount(1, $result);
        self::assertSame('image/jpeg', $result[0]['mime_type']);
        self::assertStringStartsWith('data:image/jpeg;base64,', $result[0]['data_url']);
        self::assertLessThan(ImageAttachmentValidator::MAX_OUTPUT_BYTES_PER_IMAGE, $result[0]['size_bytes']);
    }

    #[Test]
    public function itRejectsMoreThanMaxAttachments(): void
    {
        $this->expectException(ImageAttachmentException::class);
        $this->expectExceptionMessage('up to 4 images');

        $item = ['name' => 'a.png', 'data_url' => 'data:image/png;base64,' . self::TINY_PNG_BASE64];
        $this->validator->validate([$item, $item, $item, $item, $item]);
    }

    #[Test]
    public function itRejectsSvgDataUrlInDecodeStored(): void
    {
        $stored = json_encode([
            [
                'name' => 'xss.svg',
                'mime_type' => 'image/svg+xml',
                'size_bytes' => 42,
                'data_url' => 'data:image/svg+xml;base64,' . base64_encode('<svg onload="alert(1)"/>'),
            ],
            [
                'name' => 'valid.png',
                'mime_type' => 'image/png',
                'size_bytes' => 68,
                'data_url' => 'data:image/png;base64,' . self::TINY_PNG_BASE64,
            ],
        ], JSON_THROW_ON_ERROR);

        $decoded = $this->validator->decodeStored($stored);

        self::assertCount(1, $decoded);
        self::assertSame('valid.png', $decoded[0]['name']);
    }

    #[Test]
    public function itSummarizesWithoutExposingBase64DataAndCapsAtMaxAttachments(): void
    {
        $item = [
            'name' => 'footer.png',
            'mime_type' => 'image/png',
            'data_url' => 'data:image/png;base64,' . self::TINY_PNG_BASE64,
        ];
        $summary = $this->validator->summarize([$item, $item, $item, $item, $item, $item]);

        self::assertCount(ImageAttachmentValidator::MAX_ATTACHMENTS, $summary);
        self::assertSame('footer.png', $summary[0]['name']);
        self::assertSame('image/png', $summary[0]['mime_type']);
        self::assertGreaterThan(0, $summary[0]['approx_bytes']);
        self::assertArrayNotHasKey('data_url', $summary[0]);
    }
}
