<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Service\Media;

use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Model\Conversation\ConversationNotFoundException;
use MagoAssistant\Mago\Model\Conversation\Repository;
use MagoAssistant\Mago\Service\Ai\MultimodalPlatformInvoker;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Media\ImageAttachmentException;
use MagoAssistant\Mago\Service\Media\ImageAttachmentValidator;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\SystemMessage;
use Symfony\AI\Platform\Message\UserMessage;

/**
 * Integration security suite verifying all image upload defenses against the real Magento DI
 * container and database: decompression-bomb rejection, MIME spoofing and SVG blocking (on both
 * ingest and DB decode), GD polyglot stripping + downscaling, user-facing ErrorReporter allowlist,
 * cross-admin IDOR isolation, and visual prompt-injection spotlighting + history cap.
 */
final class ImageUploadSecurityTest extends TestCase
{
    private const ADMIN_A = 555301;
    private const ADMIN_B = 555302;

    private ResourceConnection $resourceConnection;
    private Repository $repository;
    private ImageAttachmentValidator $validator;
    private ErrorReporter $errorReporter;
    private MultimodalPlatformInvoker $invoker;
    /** @var list<int> */
    private array $conversationIds = [];

    protected function setUp(): void
    {
        $objectManager = MagentoObjectManager::get();
        $this->resourceConnection = $objectManager->get(ResourceConnection::class);
        $this->repository = $objectManager->create(Repository::class);
        $this->validator = $objectManager->get(ImageAttachmentValidator::class);
        $this->errorReporter = $objectManager->get(ErrorReporter::class);
        $this->invoker = $objectManager->get(MultimodalPlatformInvoker::class);
    }

    protected function tearDown(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('mago_conversation');
        foreach ($this->conversationIds as $conversationId) {
            $connection->delete($table, ['entity_id = ?' => $conversationId]);
        }
        $this->conversationIds = [];
    }

    #[Test]
    public function itRejectsDecompressionBombsBeforePixelDecoding(): void
    {
        $rawPng = $this->loadLogoFixture();
        // Mutate PNG IHDR width/height (bytes 16..23) to 5000x5000 (> 4096 max edge / 9M max pixels)
        $bombPng = substr($rawPng, 0, 16) . pack('NN', 5000, 5000) . substr($rawPng, 24);

        $this->expectException(ImageAttachmentException::class);
        $this->expectExceptionMessage('exceed the maximum allowed size');

        $this->validator->validate([
            [
                'name' => 'bomb.png',
                'data_url' => 'data:image/png;base64,' . base64_encode($bombPng),
            ],
        ]);
    }

    #[Test]
    public function itRejectsSpoofedHtmlAndSvgPayloads(): void
    {
        $spoofedHtml = 'data:image/png;base64,' . base64_encode('<html><script>alert(1)</script></html>');
        try {
            $this->validator->validate([['name' => 'fake.png', 'data_url' => $spoofedHtml]]);
            self::fail('Expected ImageAttachmentException for spoofed HTML payload.');
        } catch (ImageAttachmentException $e) {
            self::assertStringContainsString('unsupported type', $e->getMessage());
        }

        $svg = 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>');
        try {
            $this->validator->validate([['name' => 'xss.svg', 'data_url' => $svg]]);
            self::fail('Expected ImageAttachmentException for SVG payload.');
        } catch (ImageAttachmentException $e) {
            self::assertStringContainsString('unsupported type', $e->getMessage());
        }
    }

    #[Test]
    public function decodeStoredBlocksSvgDataUrlsEvenIfInjectedDirectlyIntoDatabase(): void
    {
        $conversationId = $this->createConversation(self::ADMIN_A, 'DB defense-in-depth test');
        $connection = $this->resourceConnection->getConnection();
        $messageTable = $this->resourceConnection->getTableName('mago_message');

        $svgPayload = json_encode([
            [
                'name' => 'injected.svg',
                'mime_type' => 'image/svg+xml',
                'data_url' => 'data:image/svg+xml;base64,' . base64_encode('<svg onload="alert(1)"/>'),
            ],
        ]);

        $connection->insert($messageTable, [
            'conversation_id' => $conversationId,
            'role' => 'user',
            'content' => 'Injected row',
            'attachments' => $svgPayload,
            'pending_confirmation' => 0,
        ]);

        $messages = $this->repository->getMessages($conversationId);
        self::assertCount(1, $messages);
        self::assertSame([], $this->validator->decodeStored($messages[0]['attachments'] ?? null));
    }

    #[Test]
    public function itStripsPolyglotWebshellPayloadAndDownscalesOversizedImages(): void
    {
        $img = imagecreatetruecolor(2000, 1000);
        self::assertInstanceOf(\GdImage::class, $img);
        ob_start();
        imagepng($img);
        $rawPng = (string)ob_get_clean();
        imagedestroy($img);

        $polyglot = $rawPng . '<?php system($_GET["cmd"]); ?>';
        $validated = $this->validator->validate([
            [
                'name' => '.../../../shell.png',
                'data_url' => 'data:image/png;base64,' . base64_encode($polyglot),
            ],
        ]);

        self::assertCount(1, $validated);
        self::assertSame('shell.png', $validated[0]['name']);

        $cleanBinary = base64_decode(
            substr($validated[0]['data_url'], strlen('data:image/png;base64,')),
            true
        );
        self::assertIsString($cleanBinary);
        self::assertStringNotContainsString('<?php', $cleanBinary);
        self::assertStringNotContainsString('system', $cleanBinary);

        $dims = getimagesizefromstring($cleanBinary);
        self::assertIsArray($dims);
        self::assertSame(1600, $dims[0]);
        self::assertSame(800, $dims[1]);
    }

    #[Test]
    public function errorReporterSurfacesImageAttachmentExceptionsDirectlyToAdmin(): void
    {
        $exception = new ImageAttachmentException(__('Image attachment #1 exceeds the maximum allowed size of 5 MB.'));
        $reported = $this->errorReporter->report('ImageUploadSecurityTest', $exception);

        self::assertSame('Image attachment #1 exceeds the maximum allowed size of 5 MB.', $reported);
    }

    #[Test]
    public function anotherAdminCannotAccessConversationsContainingUploadedImages(): void
    {
        $dataUrl = 'data:image/png;base64,' . base64_encode($this->loadLogoFixture());
        $validated = $this->validator->validate([['name' => 'private.png', 'data_url' => $dataUrl]]);

        $conversationId = $this->createConversation(self::ADMIN_A, 'Admin A private screenshot');
        $this->repository->addMessage($conversationId, 'user', 'Private', null, false, null, $validated);

        $this->expectException(ConversationNotFoundException::class);
        $this->repository->getByIdForUser($conversationId, self::ADMIN_B);
    }

    #[Test]
    public function multimodalInvokerSpotlightsImagesAndCapsHistoryToTwoImageTurns(): void
    {
        $dataUrl = 'data:image/png;base64,' . base64_encode($this->loadLogoFixture());
        $att = fn (string $name): array => [
            ['name' => $name, 'mime_type' => 'image/png', 'size_bytes' => 100, 'data_url' => $dataUrl],
        ];

        $messages = [
            ['role' => 'system', 'content' => 'Base system prompt.'],
            ['role' => 'user', 'content' => 'Turn 1', 'attachments' => $att('secret_iban_NL91ABNA0417164300.png')],
            ['role' => 'assistant', 'content' => 'Reply 1'],
            ['role' => 'user', 'content' => 'Turn 2', 'attachments' => $att('second.png')],
            ['role' => 'assistant', 'content' => 'Reply 2'],
            ['role' => 'user', 'content' => 'Turn 3', 'attachments' => $att('third.png')],
        ];

        $method = new \ReflectionMethod($this->invoker, 'toMessageBag');
        /** @var MessageBag $bag */
        $bag = $method->invoke($this->invoker, $messages);
        $platformMessages = $bag->getMessages();

        // System message receives visual prompt-injection spotlighting
        $system = $platformMessages[0];
        self::assertInstanceOf(SystemMessage::class, $system);
        self::assertStringContainsString('untrusted visual data', $system->getContent());

        // Turn 1 (oldest of 3 image turns) has raw image omitted AND does not leak raw filename
        $turn1 = $platformMessages[1];
        self::assertInstanceOf(UserMessage::class, $turn1);
        self::assertFalse($turn1->hasImageContent());
        self::assertStringContainsString('[Earlier image attachment(s) omitted: 1 image(s)]', (string)$turn1->asText());
        self::assertStringNotContainsString('NL91ABNA0417164300', (string)$turn1->asText());

        // Turns 2 and 3 keep raw images and include per-turn spotlighting reminder
        $turn2 = $platformMessages[3];
        $turn3 = $platformMessages[5];
        self::assertInstanceOf(UserMessage::class, $turn2);
        self::assertInstanceOf(UserMessage::class, $turn3);
        self::assertTrue($turn2->hasImageContent());
        self::assertTrue($turn3->hasImageContent());
        self::assertStringContainsString('untrusted visual data', (string)$turn3->asText());
    }

    private function loadLogoFixture(): string
    {
        $fixturePath = dirname(__DIR__, 3) . '/End-2-end/fixtures/magento-logo.png';
        $raw = (string)file_get_contents($fixturePath);
        self::assertNotEmpty($raw, 'Magento logo fixture must exist.');

        return $raw;
    }

    private function createConversation(int $adminUserId, string $title): int
    {
        $id = $this->repository->create($adminUserId, $title);
        $this->conversationIds[] = $id;

        return $id;
    }
}
