<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Integration\Model\Conversation;

use Magento\Framework\App\ResourceConnection;
use MagoAssistant\Mago\Api\ConversationRepositoryInterface;
use MagoAssistant\Mago\Controller\Adminhtml\Chat\Confirm;
use MagoAssistant\Mago\Controller\Adminhtml\Chat\Load;
use MagoAssistant\Mago\Controller\Adminhtml\Chat\Stream;
use MagoAssistant\Mago\Model\Conversation\Repository;
use MagoAssistant\Mago\Service\Ai\Client;
use MagoAssistant\Mago\Service\Ai\MultimodalPlatformInvoker;
use MagoAssistant\Mago\Service\Media\ImageAttachmentException;
use MagoAssistant\Mago\Service\Media\ImageAttachmentValidator;
use MagoAssistant\Mago\Test\Integration\MagentoObjectManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Verifies the image attachment pipeline against the real Magento database and DI container:
 * validation + GD sanitization, persistence in mago_message.attachments, cascade cleanup on
 * conversation deletion, and DI instantiation of the multimodal chat services.
 */
final class ImageAttachmentPersistenceTest extends TestCase
{
    private const ADMIN_USER_ID = 555299;

    private ResourceConnection $resourceConnection;
    private ConversationRepositoryInterface $repository;
    private ImageAttachmentValidator $validator;
    /** @var list<int> */
    private array $conversationIds = [];

    protected function setUp(): void
    {
        $objectManager = MagentoObjectManager::get();
        $this->resourceConnection = $objectManager->get(ResourceConnection::class);
        $this->repository = $objectManager->create(Repository::class);
        $this->validator = $objectManager->get(ImageAttachmentValidator::class);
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
    public function itValidatesReencodesPersistsAndReloadsAnUploadedPngImage(): void
    {
        $fixturePath = dirname(__DIR__, 3) . '/End-2-end/fixtures/magento-logo.png';
        $rawPng = (string)file_get_contents($fixturePath);
        self::assertNotEmpty($rawPng, 'Magento logo fixture must exist.');

        // Append a polyglot PHP trailer to confirm GD re-encoding strips it before DB storage
        $polyglotDataUrl = 'data:image/png;base64,' . base64_encode($rawPng . '<?php echo "evil"; ?>');

        $validated = $this->validator->validate([
            [
                'name' => '../magento-logo.png',
                'mime_type' => 'image/png',
                'data_url' => $polyglotDataUrl,
            ],
        ]);

        self::assertCount(1, $validated);
        self::assertSame('magento-logo.png', $validated[0]['name']);
        self::assertSame('image/png', $validated[0]['mime_type']);
        self::assertGreaterThan(0, $validated[0]['size_bytes']);

        $conversationId = $this->createConversation('Image upload integration test');
        $messageId = $this->repository->addMessage(
            $conversationId,
            'user',
            'How do I customize this logo?',
            null,
            false,
            null,
            $validated
        );

        self::assertGreaterThan(0, $messageId);

        $messages = $this->repository->getMessages($conversationId);
        self::assertCount(1, $messages);
        self::assertSame('How do I customize this logo?', $messages[0]['content']);

        $decoded = $this->validator->decodeStored($messages[0]['attachments'] ?? null);
        self::assertCount(1, $decoded);
        self::assertSame('magento-logo.png', $decoded[0]['name']);
        self::assertSame('image/png', $decoded[0]['mime_type']);
        self::assertStringStartsWith('data:image/png;base64,', $decoded[0]['data_url']);

        $storedBytes = base64_decode(
            substr($decoded[0]['data_url'], strlen('data:image/png;base64,')),
            true
        );
        self::assertIsString($storedBytes);
        self::assertStringNotContainsString('<?php', $storedBytes);
    }

    #[Test]
    public function deletingAConversationCascadesStoredImageAttachments(): void
    {
        $fixturePath = dirname(__DIR__, 3) . '/End-2-end/fixtures/magento-logo.png';
        $dataUrl = 'data:image/png;base64,' . base64_encode((string)file_get_contents($fixturePath));
        $validated = $this->validator->validate([['name' => 'logo.png', 'data_url' => $dataUrl]]);

        $conversationId = $this->createConversation('Cascade delete image test');
        $messageId = $this->repository->addMessage(
            $conversationId,
            'user',
            '',
            null,
            false,
            null,
            $validated
        );

        $this->repository->delete($conversationId, self::ADMIN_USER_ID);

        $connection = $this->resourceConnection->getConnection();
        $messageTable = $this->resourceConnection->getTableName('mago_message');
        $remaining = (int)$connection->fetchOne(
            $connection->select()
                ->from($messageTable, ['COUNT(*)'])
                ->where('entity_id = ?', $messageId)
        );

        self::assertSame(0, $remaining);
    }

    #[Test]
    public function itRejectsSvgPayloadsWithUserFacingImageAttachmentException(): void
    {
        $this->expectException(ImageAttachmentException::class);

        $svgDataUrl = 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg"></svg>');
        $this->validator->validate([['name' => 'logo.svg', 'data_url' => $svgDataUrl]]);
    }

    #[Test]
    public function diContainerWiresMultimodalServicesAndControllers(): void
    {
        $objectManager = MagentoObjectManager::get();

        self::assertInstanceOf(ImageAttachmentValidator::class, $objectManager->get(ImageAttachmentValidator::class));
        self::assertInstanceOf(MultimodalPlatformInvoker::class, $objectManager->get(MultimodalPlatformInvoker::class));
        self::assertInstanceOf(Client::class, $objectManager->get(Client::class));
        self::assertInstanceOf(Stream::class, $objectManager->get(Stream::class));
        self::assertInstanceOf(Confirm::class, $objectManager->get(Confirm::class));
        self::assertInstanceOf(Load::class, $objectManager->get(Load::class));
    }

    private function createConversation(string $title): int
    {
        $id = $this->repository->create(self::ADMIN_USER_ID, $title);
        $this->conversationIds[] = $id;

        return $id;
    }
}
