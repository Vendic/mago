<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Test\Unit\Controller\Adminhtml\Chat;

use Magento\Backend\App\Action\Context;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\Conversation\ConversationNotWritableException;
use MagoAssistant\Mago\Api\Conversation\ConversationPolicyInterface;
use MagoAssistant\Mago\Controller\Adminhtml\Chat\Stream;
use MagoAssistant\Mago\Logger\DebugLogger;
use MagoAssistant\Mago\Model\Ai\PromptRequestContext;
use MagoAssistant\Mago\Model\Conversation\CompositePolicy;
use MagoAssistant\Mago\Model\Conversation\ConversationNotFoundException;
use MagoAssistant\Mago\Model\Conversation\PageLocationRecorder;
use MagoAssistant\Mago\Service\Ai\Client;
use MagoAssistant\Mago\Service\Command\CommandRunner;
use MagoAssistant\Mago\Service\Conversation\NavigationNoteInjector;
use MagoAssistant\Mago\Service\Conversation\ProposalSuperseder;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Form\PageContextHolder;
use MagoAssistant\Mago\Service\Form\PageContextNormalizer;
use MagoAssistant\Mago\Service\Http\EventStreamHeaders;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeChatService;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConversationPolicy;
use MagoAssistant\Mago\Test\Unit\Fakes\FakeConversationRepository;
use MagoAssistant\Mago\Api\Config\RepositoryInterface as ConfigRepository;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * How the stream controller picks the conversation a turn is written to. The method is private and
 * shared by plain messages and slash commands, and the rest of execute() writes to the output
 * stream, so it is driven here directly.
 */
final class StreamResolveConversationTest extends TestCase
{
    private const ADMIN_USER_ID = 7;

    private FakeConversationRepository $repository;

    protected function setUp(): void
    {
        $this->repository = new FakeConversationRepository();
    }

    #[Test]
    public function itCreatesANewConversation(): void
    {
        self::assertSame(1, $this->resolve(null));
    }

    #[Test]
    public function itContinuesAnExistingConversation(): void
    {
        $id = $this->repository->create(self::ADMIN_USER_ID);

        self::assertSame($id, $this->resolve($id));
    }

    #[Test]
    public function itRefusesAConversationOfAnotherAdmin(): void
    {
        $id = $this->repository->create(8);

        $this->expectException(ConversationNotFoundException::class);

        $this->resolve($id);
    }

    #[Test]
    public function itRefusesAnExistingConversationAPolicyFreezes(): void
    {
        $id = $this->repository->create(self::ADMIN_USER_ID);

        $this->expectException(ConversationNotWritableException::class);
        $this->expectExceptionMessage('This chat is archived.');

        $this->resolve($id, new FakeConversationPolicy(frozen: [$id], message: 'This chat is archived.'));
    }

    #[Test]
    public function itStillCreatesANewConversationWhenAPolicyFreezesOthers(): void
    {
        self::assertSame(1, $this->resolve(null, new FakeConversationPolicy(frozen: [1])));
    }

    private function resolve(?int $conversationId, ConversationPolicyInterface ...$policies): int
    {
        $stream = new Stream(
            $this->createStub(Context::class),
            new FakeChatService(static fn (array $toolCall): array => []),
            $this->repository,
            $this->createStub(ConfigRepository::class),
            $this->createStub(Client::class),
            new Json(),
            $this->createStub(ErrorReporter::class),
            $this->createStub(DebugLogger::class),
            $this->createStub(FormKey::class),
            $this->createStub(CommandRunner::class),
            $this->createStub(PageContextNormalizer::class),
            $this->createStub(PageContextHolder::class),
            $this->createStub(NavigationNoteInjector::class),
            $this->createStub(PageLocationRecorder::class),
            $this->createStub(PrivacyService::class),
            $this->createStub(EventStreamHeaders::class),
            new CompositePolicy($policies),
            new ProposalSuperseder($this->repository, new Json()),
            new PromptRequestContext(),
            new \MagoAssistant\Mago\Service\Media\ImageAttachmentValidator(new Json())
        );

        return (new \ReflectionMethod($stream, 'resolveConversation'))->invoke($stream, $conversationId, self::ADMIN_USER_ID);
    }
}
