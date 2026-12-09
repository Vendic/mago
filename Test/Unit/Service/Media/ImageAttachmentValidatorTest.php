<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Service\Media;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Serialize\Serializer\Json;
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
        $this->expectException(LocalizedException::class);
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
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('unsupported type');

        $this->validator->validate([
            [
                'name' => 'evil.png',
                'data_url' => 'data:image/png;base64,' . base64_encode('<html><script>alert(1)</script></html>'),
            ],
        ]);
    }

    #[Test]
    public function itRejectsDecompressionBombExceedingMaxDimensions(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('exceed the maximum allowed size');

        // Craft a valid PNG IHDR claiming 5000x5000 dimensions (above 4096x4096 cap)
        $rawPng = base64_decode(self::TINY_PNG_BASE64, true);
        // PNG IHDR width is at bytes 16..19, height at 20..23
        $bombPng = substr($rawPng, 0, 16) . pack('NN', 5000, 5000) . substr($rawPng, 24);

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
    public function itRejectsMoreThanMaxAttachments(): void
    {
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('up to 4 images');

        $item = ['name' => 'a.png', 'data_url' => 'data:image/png;base64,' . self::TINY_PNG_BASE64];
        $this->validator->validate([$item, $item, $item, $item, $item]);
    }

    #[Test]
    public function itSummarizesWithoutExposingBase64Data(): void
    {
        $summary = $this->validator->summarize([
            ['name' => 'footer.png', 'mime_type' => 'image/png', 'data_url' => 'data:image/png;base64,' . self::TINY_PNG_BASE64],
        ]);

        self::assertCount(1, $summary);
        self::assertSame('footer.png', $summary[0]['name']);
        self::assertSame('image/png', $summary[0]['mime_type']);
        self::assertGreaterThan(0, $summary[0]['approx_bytes']);
        self::assertArrayNotHasKey('data_url', $summary[0]);
    }
}
