<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Controller\Adminhtml\Chat;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Response\Http as HttpResponse;
use Magento\Framework\Controller\ResultInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\ChatServiceInterface;
use MagoAssistant\Mago\Api\Config\RepositoryInterface as ConfigRepository;
use MagoAssistant\Mago\Api\Conversation\ConversationPolicyInterface;
use MagoAssistant\Mago\Api\ConversationRepositoryInterface;
use MagoAssistant\Mago\Logger\DebugLogger;
use MagoAssistant\Mago\Model\Ai\PromptRequestContext;
use MagoAssistant\Mago\Model\Conversation\PageLocationRecorder;
use MagoAssistant\Mago\Service\Ai\Client;
use MagoAssistant\Mago\Service\Command\CommandRunner;
use MagoAssistant\Mago\Service\Conversation\NavigationNoteInjector;
use MagoAssistant\Mago\Service\Conversation\ProposalSuperseder;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Form\PageContextHolder;
use MagoAssistant\Mago\Service\Form\PageContextNormalizer;
use MagoAssistant\Mago\Service\Http\EventStreamHeaders;
use MagoAssistant\Mago\Service\Media\ImageAttachmentValidator;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;

class Stream extends Action implements HttpPostActionInterface
{
    use FormKeyJsonValidation;
    use FinishesStreamedResponse;
    use HoldsConfirmEvent;
    use ReleasesSessionLock;

    public const ADMIN_RESOURCE = 'MagoAssistant_Mago::assistant_read';

    public function __construct(
        Context $context,
        private readonly ChatServiceInterface $chatService,
        private readonly ConversationRepositoryInterface $conversationRepository,
        private readonly ConfigRepository $configRepository,
        private readonly Client $client,
        private readonly Json $json,
        private readonly ErrorReporter $errorReporter,
        private readonly DebugLogger $debugLogger,
        private readonly FormKey $formKey,
        private readonly CommandRunner $commandRunner,
        private readonly PageContextNormalizer $pageContextNormalizer,
        private readonly PageContextHolder $pageContextHolder,
        private readonly NavigationNoteInjector $navigationNoteInjector,
        private readonly PageLocationRecorder $pageLocationRecorder,
        private readonly PrivacyService $privacyService,
        private readonly EventStreamHeaders $eventStreamHeaders,
        private readonly ConversationPolicyInterface $conversationPolicy,
        private readonly ProposalSuperseder $proposalSuperseder,
        private readonly PromptRequestContext $promptRequestContext,
        private readonly ImageAttachmentValidator $imageAttachmentValidator
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        /** @var HttpResponse $response */
        $response = $this->getResponse();
        $this->eventStreamHeaders->send($response);

        // Disable all output buffering for SSE
        while (ob_get_level()) {
            ob_end_clean();
        }
        ob_implicit_flush(true);
        $this->releaseSessionLock();

        try {
            $user = $this->_auth->getUser();
            if (!$user) {
                $this->debugLogger->addLog('Stream', 'No admin user in session');
                $this->sendSse('error', ['error' => 'Admin user session not found']);
                $this->sendSse('done', []);
                return $this->finishResponse();
            }

            if (!$this->configRepository->isEnabled()) {
                $this->sendSse('error', ['error' => 'The assistant is currently disabled. Enable it in Stores > Configuration > Mago Assistant.']);
                $this->sendSse('done', []);
                return $this->finishResponse();
            }

            $rawBody = $this->getRequest()->getContent();
            $postData = (array)$this->json->unserialize($rawBody);

            $rawPageContext = $postData['page_context'] ?? null;
            $pageContext = $this->pageContextNormalizer->normalize($rawPageContext);
            $this->pageContextHolder->set($pageContext, $this->pageContextNormalizer->isDenied($rawPageContext));
            // What the host sent under requestContext, for the prompt contributors that ask for it
            $this->promptRequestContext->set($postData['context'] ?? null);

            // Debug-gated AND masked: the raw typed message is exactly what decision 1 keeps out of
            // persistence, and this log has no conversation to tokenise into, so values are masked
            // irreversibly by class. The page context is still summarised so the entry stays readable.
            if ($this->configRepository->isDebugEnabled()) {
                $this->debugLogger->addLog('Stream Request', [
                    'masked_request' => $this->maskedPostData($this->redactedPostData($postData)),
                ]);
            }

            $message = is_string($postData['message'] ?? null) ? trim($postData['message']) : '';
            $rawAttachments = $postData['attachments'] ?? null;
            if (!empty($rawAttachments) && !$this->configRepository->isImageUploadsEnabled()) {
                $this->sendSse('error', ['error' => 'Image uploads are disabled in Stores > Configuration > Mago Assistant > Chat Settings.']);
                $this->sendSse('done', []);
                return $this->finishResponse();
            }
            $attachments = $this->imageAttachmentValidator->validate($rawAttachments);
            $conversationId = !empty($postData['conversation_id']) ? (int)$postData['conversation_id'] : null;

            if ($message === '' && $attachments === []) {
                $this->sendSse('error', ['error' => 'Message or image attachment is required']);
                $this->sendSse('done', []);
                return $this->finishResponse();
            }

            $adminUserId = (int)$user->getId();
            $adminName = $user->getFirstName() ?: $user->getUserName();

            // Slash commands run against Magento directly and need no AI provider
            if ($this->commandRunner->isCommand($message)) {
                return $this->runCommand($message, $conversationId, $adminUserId, $adminName);
            }

            // Before the conversation row exists: an unconfigured store would otherwise persist the
            // question and then fail, leaving a conversation nobody ever got an answer to.
            try {
                $this->client->resolve();
            } catch (\Throwable $e) {
                $this->sendSse('error', ['error' => $this->errorReporter->report('Stream Controller', $e)]);
                $this->sendSse('done', []);
                return $this->finishResponse();
            }

            $isNewConversation = $conversationId === null;
            $conversationId = $this->resolveConversation($conversationId, $adminUserId);

            // The stored copy is tokenised, not raw (#97 decision 1). The vault is bound first so the
            // tokens persist and later turns and the history view resolve them; the title is derived
            // from the scrubbed text for the same reason.
            $this->privacyService->beginConversation($conversationId);
            $message = $message !== '' ? $this->privacyService->scrubText($message) : '';
            if ($isNewConversation) {
                $titleSource = $message !== ''
                    ? $message
                    : ('Image: ' . ($attachments[0]['name'] ?? 'attachment'));
                $this->conversationRepository->updateTitle($conversationId, $this->privacyService->safeTitle($titleSource));
            }
            // A new message moves past every open proposal: retired here, before it is stored, so
            // an older card can never run what a newer turn proposed (#332)
            if (!$isNewConversation) {
                $this->proposalSuperseder->supersedePendingProposals($conversationId, $adminUserId);
            }
            $messageId = $this->conversationRepository->addMessage(
                $conversationId,
                'user',
                $message,
                null,
                false,
                null,
                $attachments !== [] ? $attachments : null
            );
            if ($pageContext !== null) {
                $this->pageLocationRecorder->record($messageId, $pageContext->toLocation());
            }

            $messages = $this->navigationNoteInjector->annotate($this->conversationRepository->getMessages($conversationId));
            $formattedMessages = [];

            // Collect all tool response IDs to validate tool_call chains
            $toolResponseIds = [];
            foreach ($messages as $msg) {
                if (($msg['role'] ?? '') === 'tool' && !empty($msg['tool_call_id'])) {
                    $toolResponseIds[$msg['tool_call_id']] = true;
                }
            }

            foreach ($messages as $msg) {
                $role = $msg['role'] ?? 'user';
                $content = $msg['content'] ?? '';

                if (!empty($msg['tool_calls'])) {
                    $tc = $msg['tool_calls'];
                    if (is_string($tc)) {
                        try {
                            $tc = json_decode($tc, true, 512, JSON_THROW_ON_ERROR);
                        } catch (\Throwable $e) {
                            $tc = [];
                        }
                    }
                    // Only include tool_calls if all responses exist (prevents API errors)
                    $allResolved = true;
                    foreach ($tc as $call) {
                        if (!isset($toolResponseIds[$call['id'] ?? ''])) {
                            $allResolved = false;
                            break;
                        }
                    }
                    if ($allResolved && !empty($tc)) {
                        $entry = ['role' => $role, 'content' => $content, 'tool_calls' => $tc];
                    } else {
                        // Tool calls without responses (rejected/abandoned confirmation) —
                        // skip this message entirely if it has no text content
                        if (empty(trim($content))) {
                            continue;
                        }
                        $entry = ['role' => $role, 'content' => $content];
                    }
                } elseif ($role === 'tool') {
                    // Only include tool responses if they have matching tool_calls already included
                    $toolCallId = $msg['tool_call_id'] ?? '';
                    if ($toolCallId && !isset($toolResponseIds[$toolCallId])) {
                        continue;
                    }
                    $entry = ['role' => $role, 'content' => $content];
                    if ($toolCallId) {
                        $entry['tool_call_id'] = $toolCallId;
                    }
                } else {
                    $entry = ['role' => $role, 'content' => $content];
                    if (!empty($msg['tool_call_id'])) {
                        $entry['tool_call_id'] = $msg['tool_call_id'];
                    }
                    if (
                        $role === 'user'
                        && !empty($msg['attachments'])
                        && $this->configRepository->isImageUploadsEnabled()
                    ) {
                        $decodedAttachments = $this->imageAttachmentValidator->decodeStored($msg['attachments']);
                        if ($decodedAttachments !== []) {
                            $entry['attachments'] = $decodedAttachments;
                        }
                    }
                }

                $formattedMessages[] = $entry;
            }

            $this->sendSse('conversation', [
                'conversation_id' => $conversationId,
                'admin_user' => $adminName,
            ]);

            $this->debugLogger->addLog('Stream', [
                'conversation_id' => $conversationId,
                'message_count' => count($formattedMessages),
                'admin_user_id' => $adminUserId,
            ]);

            $heldConfirm = null;
            $result = $this->chatService->processMessageStreaming(
                $formattedMessages,
                $this->sendingSseHoldingConfirm($heldConfirm),
                $conversationId,
                $adminUserId
            );

            $this->debugLogger->addLog('Stream Result', [
                'content_length' => strlen($result['content'] ?? ''),
                'tool_calls_count' => count($result['tool_calls'] ?? []),
            ]);

            $content = $result['content'] ?? '';
            $pendingConfirmation = !empty($result['pending_confirmation']);

            $toolCalls = $result['tool_calls'] ?? null;
            if (empty($toolCalls) && !empty($result['executed_tool_calls'])) {
                $toolCalls = $result['executed_tool_calls'];
            }

            $messageId = $this->conversationRepository->addMessage(
                $conversationId,
                'assistant',
                $content,
                $toolCalls,
                $pendingConfirmation
            );

            $this->sendHeldConfirm($heldConfirm, $messageId, $conversationId);
            $this->sendSse('done', [
                'message_id' => $messageId,
                'conversation_id' => $conversationId,
                'pending_confirmation' => $pendingConfirmation,
            ], true);
        } catch (\Throwable $e) {
            $this->sendSse('error', ['error' => $this->errorReporter->report('Stream Controller', $e)]);
            $this->sendSse('done', [], true);
        }

        return $this->finishResponse();
    }

    /**
     * Answer a slash command: persist the exchange like a normal turn, then stream the reply as one
     * text chunk. The command's tool_status events pass straight through to the panel.
     */
    private function runCommand(string $message, ?int $conversationId, int $adminUserId, string $adminName): ResultInterface
    {
        $isNewConversation = $conversationId === null;
        $conversationId = $this->resolveConversation($conversationId, $adminUserId);

        // The command itself runs on the raw text (a token would corrupt its arguments); only the
        // stored copy is tokenised (#97 decision 1).
        $this->privacyService->beginConversation($conversationId);
        $storedMessage = $this->privacyService->scrubText($message);
        if ($isNewConversation) {
            $this->conversationRepository->updateTitle($conversationId, $this->privacyService->safeTitle($storedMessage));
        }
        // A new message moves past every open proposal, slash command or not (#332)
        if (!$isNewConversation) {
            $this->proposalSuperseder->supersedePendingProposals($conversationId, $adminUserId);
        }
        $this->conversationRepository->addMessage($conversationId, 'user', $storedMessage);

        $this->sendSse('conversation', [
            'conversation_id' => $conversationId,
            'admin_user' => $adminName,
        ]);

        // A permitted write subcommand (/cache flush, /index reindex, /cache clean) is put to the
        // administrator on the same confirmation card as a write the model proposes, instead of
        // running at once. The Confirm controller runs the calls once approved. Everything else —
        // reads, /help, usage prompts and denials — keeps running directly through run() below.
        // A call its tool already refuses (an indexer or cache type this store does not have) gets
        // no card at all: nothing runs and the administrator reads why, exactly as the model would.
        $confirmableToolCalls = $this->commandRunner->confirmableToolCalls($message, $adminUserId);
        if ($confirmableToolCalls !== []) {
            $refusal = $this->commandRunner->findRefusal($confirmableToolCalls, $adminUserId);
            if ($refusal !== null) {
                return $this->answerCommand($refusal, $conversationId);
            }
            return $this->confirmCommand($confirmableToolCalls, $conversationId);
        }

        $content = $this->commandRunner->run(
            $message,
            $adminUserId,
            function (string $type, array $data) {
                $this->sendSse($type, $data);
            }
        );
        if ($this->configRepository->isDebugEnabled()) {
            $this->debugLogger->addLog('Slash Command', [
                'message' => $this->privacyService->maskText($message),
                'content_length' => strlen($content),
            ]);
        }

        return $this->answerCommand($content, $conversationId);
    }

    /**
     * Stream a slash command's reply as one text chunk, store it, and finish the response
     */
    private function answerCommand(string $content, int $conversationId): ResultInterface
    {
        $this->sendSse('text', ['text' => $content]);
        $messageId = $this->conversationRepository->addMessage($conversationId, 'assistant', $content);
        $this->sendSse('done', [
            'message_id' => $messageId,
            'conversation_id' => $conversationId,
            'pending_confirmation' => false,
        ], true);
        return $this->finishResponse();
    }

    /**
     * Stage a permitted write slash command as a pending confirmation and stop. This persists the
     * assistant message with its tool_calls and pending_confirmation flag, then emits the confirm
     * and done events, exactly as the model-write path does; the Confirm controller runs the calls
     * when the administrator approves the card.
     *
     * @param array<int, array{id: string, name: string, input: array<string, mixed>}> $toolCalls
     */
    private function confirmCommand(array $toolCalls, int $conversationId): ResultInterface
    {
        $adminUserId = (int)($this->_auth->getUser()?->getId() ?? 0);
        $heldConfirm = null;
        $result = $this->chatService->prepareToolConfirmation(
            $toolCalls,
            $this->sendingSseHoldingConfirm($heldConfirm),
            $adminUserId
        );

        $messageId = $this->conversationRepository->addMessage(
            $conversationId,
            'assistant',
            (string)($result['content'] ?? ''),
            $result['tool_calls'] ?? $toolCalls,
            true
        );

        $this->sendHeldConfirm($heldConfirm, $messageId, $conversationId);
        $this->sendSse('done', [
            'message_id' => $messageId,
            'conversation_id' => $conversationId,
            'pending_confirmation' => true,
        ], true);
        return $this->finishResponse();
    }

    /**
     * Existing conversation of this admin, or a new one (titled by the caller after scrubbing)
     */
    private function resolveConversation(?int $conversationId, int $adminUserId): int
    {
        if (!$conversationId) {
            // Created with the default title; the caller sets the real one from the scrubbed message
            // once the vault is bound (the id has to exist before text can be tokenised into it).
            return $this->conversationRepository->create($adminUserId);
        }

        // Reject posting into another admin's conversation
        $this->conversationRepository->getByIdForUser($conversationId, $adminUserId);

        // Before any write: a refused turn adds no message and changes no title. Slash commands
        // pass through here too, so they are held to the same rule.
        $this->conversationPolicy->assertWritable($conversationId, $adminUserId);

        return $conversationId;
    }

    /**
     * A full form snapshot can be hundreds of kilobytes of field labels and values per message;
     * logging it verbatim would put untrusted client data into the debug log untouched. Only the
     * namespace, entity id and field count are worth keeping here. The form key is a CSRF secret
     * and never belongs in a log.
     *
     * @param array<array-key, mixed> $postData
     * @return array<array-key, mixed>
     */
    private function redactedPostData(array $postData): array
    {
        unset($postData['form_key']);

        if (isset($postData['attachments'])) {
            $postData['attachments'] = $this->imageAttachmentValidator->summarize($postData['attachments']);
        }

        if (!isset($postData['page_context'])) {
            return $postData;
        }

        $postData['page_context'] = $this->summarizePageContext($postData['page_context']);

        return $postData;
    }

    /**
     * Mask every string in the request, leaving its structure as is. Masking the serialized body
     * instead would log it as one escaped JSON string, which nobody reading the log can scan.
     *
     * @param array<array-key, mixed> $postData
     * @return array<array-key, mixed>
     */
    private function maskedPostData(array $postData): array
    {
        array_walk_recursive($postData, function (mixed &$value): void {
            if (is_string($value)) {
                $value = $this->privacyService->maskText($value);
            }
        });

        return $postData;
    }

    private function summarizePageContext(mixed $pageContext): mixed
    {
        if (!is_array($pageContext) || array_is_list($pageContext)) {
            return $pageContext;
        }

        return [
            'namespace' => $pageContext['namespace'] ?? null,
            'entityId' => $pageContext['entityId'] ?? null,
            'fieldCount' => is_array($pageContext['fields'] ?? null)
                ? count($pageContext['fields'])
                : ($pageContext['fieldCount'] ?? null),
        ];
    }

    private function sendSse(string $event, array $data, bool $pad = false): void
    {
        // phpcs:ignore Magento2.Security.LanguageConstruct.DirectOutput
        $payload = "event: {$event}\ndata: " . json_encode($data) . "\n\n";
        if ($pad || $event === 'tool_status') {
            // Add SSE comment padding to push data through network/proxy buffers (4KB)
            $payload .= str_repeat(": \n", max(0, (int)ceil((8192 - strlen($payload)) / 3)));
        }
        echo $payload;
        flush();
    }
}
