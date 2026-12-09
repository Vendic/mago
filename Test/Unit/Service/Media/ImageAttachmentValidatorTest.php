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
    public function itValidatesAndNormalizesAValidPngImage(): void
    {
        $result = $this->validator->validate([
            [
                'name' => '../../screenshot (1).png',
                'mime_type' => 'image/jpeg', // spoofed header should be replaced by detected MIME
                'data_url' => 'data:image/jpeg;base64,' . self::TINY_PNG_BASE64,
            ],
        ]);

        self::assertCount(1, $result);
        self::assertSame('screenshot 1.png', $result[0]['name']);
        self::assertSame('image/png', $result[0]['mime_type']);
        self::assertSame('data:image/png;base64,' . self::TINY_PNG_BASE64, $result[0]['data_url']);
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
