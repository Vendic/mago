<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Model\WebApi;

use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\Conversation\ConversationPolicyInterface;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Model\Conversation\CompositePolicy;
use MagoAssistant\Mago\Model\WebApi\ChatManagement;
use MagoAssistant\Mago\Service\Conversation\ConfirmationClaim;
use MagoAssistant\Mago\Service\Conversation\ListedConversations;
use MagoAssistant\Mago\Service\Conversation\ProposalSuperseder;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Media\ImageAttachmentValidator;
use MagoAssistant\Mago\Service\Privacy\ConversationVault;
use MagoAssistant\Mago\Service\Privacy\PiiHeuristic;
use MagoAssistant\Mago\Service\Privacy\PrivacyFilter;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeChatService;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConversationPolicy;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConversationRepository;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeLogger;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeUserContext;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The list of conversations the REST API returns.
 */
final class ChatManagementListTest extends TestCase
{
    private const ADMIN_USER_ID = 7;

    private FakeConversationRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new FakeConversationRepository();
        $this->repository->create(self::ADMIN_USER_ID, 'First');
        $this->repository->create(self::ADMIN_USER_ID, 'Second');
        $this->repository->create(8, 'Someone else');
        $this->repository->create(self::ADMIN_USER_ID, 'Third');
    }

    #[Test]
    public function itListsTheConversationsOfTheAdminUserWithTheirRows(): void
    {
        $response = json_decode($this->chatManagement()->getConversations(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame([
            'conversations' => [
                ['entity_id' => 1, 'admin_user_id' => self::ADMIN_USER_ID, 'title' => 'First'],
                ['entity_id' => 2, 'admin_user_id' => self::ADMIN_USER_ID, 'title' => 'Second'],
                ['entity_id' => 4, 'admin_user_id' => self::ADMIN_USER_ID, 'title' => 'Third'],
            ],
        ], $response);
    }

    #[Test]
    public function itLeavesOutWhatAPolicyHides(): void
    {
        $response = json_decode(
            $this->chatManagement(new FakeConversationPolicy(hidden: [2]))->getConversations(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        self::assertSame([1, 4], array_column($response['conversations'], 'entity_id'));
        self::assertSame('Third', $response['conversations'][1]['title']);
    }

    private function chatManagement(ConversationPolicyInterface ...$policies): ChatManagement
    {
        $vault = new ConversationVault();

        return new ChatManagement(
            new FakeChatService(static fn (array $toolCall): array => ['success' => true]),
            $this->repository,
            new FakeUserContext(self::ADMIN_USER_ID),
            new Json(),
            new ErrorReporter(new ErrorLogger(new FakeLogger(), new Json()), new PiiHeuristic()),
            new PrivacyService(new PrivacyFilter($vault, new PiiHeuristic()), $vault, new PiiHeuristic()),
            new ConfirmationClaim($this->repository, new Json(), new CompositePolicy($policies)),
            new ListedConversations($this->repository, new CompositePolicy($policies)),
            new CompositePolicy($policies),
            new ProposalSuperseder($this->repository, new Json()),
            new ImageAttachmentValidator(new Json())
        );
    }
}
