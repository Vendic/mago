<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Controller\Adminhtml\Chat;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\ConversationRepositoryInterface;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Flag\FlagRepository;
use MagoAssistant\Mago\Service\Media\ImageAttachmentValidator;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;

class Load extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MagoAssistant_Mago::assistant_read';

    public function __construct(
        Context $context,
        private readonly ConversationRepositoryInterface $conversationRepository,
        private readonly JsonFactory $jsonFactory,
        private readonly PrivacyService $privacyService,
        private readonly FlagRepository $flagRepository,
        private readonly ErrorReporter $errorReporter,
        private readonly Json $json,
        private readonly ImageAttachmentValidator $imageAttachmentValidator
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        $result = $this->jsonFactory->create();

        try {
            $conversationId = (int)$this->getRequest()->getParam('conversation_id', 0);

            if (!$conversationId) {
                return $result->setData(['error' => 'Conversation ID is required']);
            }

            $user = $this->_auth->getUser();
            $adminUserId = $user ? (int)$user->getId() : 0;
            if (!$adminUserId) {
                return $result->setData(['error' => 'Not authorized']);
            }

            $conversation = $this->conversationRepository->getByIdForUser($conversationId, $adminUserId);
            $messages = $this->conversationRepository->getMessages($conversationId);

            // Stored messages are tokenised and go out that way, with the conversation's own vault
            // values beside them: the panel renders each message first and only then puts the
            // values in, as text, so a value can never become markup.
            $this->privacyService->beginConversation($conversationId);

            // How answers were already rated, so a reloaded conversation shows its thumbs instead of
            // offering to rate them again.
            $ratings = $this->flagRepository->ratingsAmong(array_column($messages, 'entity_id'));
            foreach ($messages as $index => $message) {
                $messages[$index]['rating'] = $ratings[(int)($message['entity_id'] ?? 0)] ?? null;
                $messages[$index]['attachments'] = $this->imageAttachmentValidator->decodeStored(
                    $message['attachments'] ?? null
                );
            }

            return $result->setData([
                'entity_id' => $conversation['entity_id'],
                'title' => $this->privacyService->displayText((string)$conversation['title']),
                'messages' => $messages,
                'tokens' => $this->tokenValuesOf($messages),
            ]);
        } catch (\Throwable $e) {
            return $result->setData(['error' => $this->errorReporter->report('Load Controller', $e)]);
        }
    }

    /**
     * @param array<int, array<string, mixed>> $messages
     * @return array<string, string>
     */
    private function tokenValuesOf(array $messages): array
    {
        return $this->privacyService->tokenValues(implode("\n", array_merge(
            array_filter(array_column($messages, 'content'), 'is_string'),
            $this->impactLinesOf($messages)
        )));
    }

    /**
     * The impact and caution lines stored on a confirmation row are tokenised like message content
     * (#97 decision 1), so their values have to ride along for the panel to put back when it
     * rebuilds the card.
     *
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, string>
     */
    private function impactLinesOf(array $messages): array
    {
        $lines = [];
        foreach ($messages as $message) {
            foreach ($this->toolCallsOf($message) as $toolCall) {
                $lines = array_merge(
                    $lines,
                    array_filter((array)($toolCall['impacts'] ?? []), 'is_string')
                );
            }
        }

        return $lines;
    }

    /**
     * @param array<string, mixed> $message
     * @return array<int, array<string, mixed>>
     */
    private function toolCallsOf(array $message): array
    {
        if (!is_string($message['tool_calls'] ?? null) || $message['tool_calls'] === '') {
            return [];
        }

        try {
            $decoded = $this->json->unserialize($message['tool_calls']);
        } catch (\InvalidArgumentException $e) {
            // A half-written or legacy row must not take the whole conversation load down.
            return [];
        }

        return is_array($decoded) ? array_filter($decoded, 'is_array') : [];
    }
}
