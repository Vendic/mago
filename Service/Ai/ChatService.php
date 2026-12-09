<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Service\Ai;

use MageOS\AiBase\Api\AiClientInterface;
use MagoAssistant\Mago\Api\Tool\ValidatingToolInterface;
use MagoAssistant\Mago\Api\Ai\PromptContributorInterface;
use MagoAssistant\Mago\Api\ChatServiceInterface;
use MagoAssistant\Mago\Api\Tool\HighImpactToolInterface;
use MagoAssistant\Mago\Api\Tool\IrreversibleToolInterface;
use MagoAssistant\Mago\Api\Tool\PresentableToolInterface;
use MagoAssistant\Mago\Api\Tool\ExportableToolInterface;
use MagoAssistant\Mago\Api\Tool\ToolInterface;
use MagoAssistant\Mago\Api\Tool\UpfrontGuidanceToolInterface;
use MagoAssistant\Mago\Api\Config\RepositoryInterface as ConfigRepository;
use MagoAssistant\Mago\Logger\DebugLogger;
use MagoAssistant\Mago\Logger\ErrorLogger;
use MagoAssistant\Mago\Service\Error\ErrorReporter;
use MagoAssistant\Mago\Service\Form\PageContextHolder;
use MagoAssistant\Mago\Service\Store\StoreScopeContext;
use MagoAssistant\Mago\Service\Privacy\PrivacyService;
use MagoAssistant\Mago\Service\Tool\ToolCallGate;
use MagoAssistant\Mago\Service\Tool\ToolRegistry;
use MagoAssistant\Mago\Service\Usage\UsageLogger;

class ChatService implements ChatServiceInterface
{
    private const BYTES_PER_TOKEN_ESTIMATE = 4;

    /** A key name is the model's to choose: the warning keeps a few, short ones */
    private const LOGGED_KEY_COUNT = 10;

    private const LOGGED_KEY_LENGTH = 64;

    /** A vault token the response cap may have cut short, at the very end of the kept output */
    private const TRAILING_TOKEN_PATTERN = '#mago://\w*$#';

    /** Marker that opens the store scope section so it is never injected twice */
    private const STORE_SCOPE_MARKER = '[Store scope]';

    /** Marker that opens the tool guidance section so it is never injected twice */
    private const TOOL_GUIDANCE_MARKER = '[Tool usage guidance]';

    /** Marker that opens what prompt contributors add, so it is never injected twice */
    private const CONTRIBUTIONS_MARKER = '[Additional instructions]';

    /**
     * A tool result carrying this key gets its value forwarded to the panel as a form_apply SSE
     * event and stripped from what the provider and the conversation history see. ChatService does
     * not know what the value means; task 006 defines the shape a tool may put there.
     */
    private const CLIENT_DIRECTIVE_KEY = 'client_directive';

    private const FORM_APPLY_EVENT = 'form_apply';

    public function __construct(
        private readonly ConfigRepository $configRepository,
        private readonly Client $client,
        private readonly ToolRegistry $toolRegistry,
        private readonly DebugLogger $debugLogger,
        private readonly ErrorReporter $errorReporter,
        private readonly UsageLogger $usageLogger,
        private readonly StoreScopeContext $storeScopeContext,
        private readonly AnswerWidgets $answerWidgets,
        private readonly PageContextHolder $pageContextHolder,
        private readonly PrivacyService $privacyService,
        private readonly ToolCallGate $toolCallGate,
        private readonly ErrorLogger $errorLogger,
        private readonly PromptContributorInterface $promptContributor
    ) {
    }

    /**
     * Edit links for entities the writes in this request just created or changed, waiting to be
     * appended to the answer that follows. Populated in executeTool and drained when the final
     * answer is returned; scoped to one request (a fresh PHP process, so nothing leaks between them).
     *
     * @var list<array{label: string, url: string}>
     */
    private array $pendingEntityLinks = [];

    /**
     * Past tense for what the stream showed while the call ran: the line stays on screen after
     * the call ended, and "Checking low stock..." reads as if it is still busy.
     */
    private const FINISHED_VERBS = [
        'Adding' => 'Added', 'Calculating' => 'Calculated', 'Cancelling' => 'Cancelled',
        'Checking' => 'Checked', 'Cleaning' => 'Cleaned', 'Creating' => 'Created',
        'Fetching' => 'Fetched', 'Finding' => 'Found', 'Flushing' => 'Flushed', 'Holding' => 'Held',
        'Listing' => 'Listed', 'Looking' => 'Looked', 'Opening' => 'Opened', 'Reading' => 'Read',
        'Reindexing' => 'Reindexed', 'Removing' => 'Removed', 'Running' => 'Ran',
        'Searching' => 'Searched', 'Sending' => 'Sent', 'Staging' => 'Staged', 'Updating' => 'Updated',
    ];

    /**
     * Some models (gpt-4o in particular) answer a tool result with an empty completion, or announce
     * the next step in prose without calling the tool. One follow-up turn recovers both cases.
     */
    private const EMPTY_TURN_NUDGE = [
        'role' => 'user',
        'content' => 'Your previous reply was empty. If a next tool call is required to finish the task, '
            . 'make it now. Otherwise summarise the result for the user.',
    ];

    /**
     * A finished answer that printed raw JSON or XML as text is unreadable to the end user. One
     * follow-up turn asks the model to re-present it — a widget where one fits, otherwise prose —
     * instead of the dump. Applied once per answer so a stubborn model does not loop.
     */
    private const RE_PRESENT_NUDGE = [
        'role' => 'user',
        'content' => 'Your previous reply printed raw structured data (JSON or XML) as text, which the '
            . 'end user cannot read. Send the answer again: put the data in a ```mago widget block '
            . '(record, table, stat, entityList, …) when one fits its shape, otherwise summarise it in '
            . 'short readable prose. Never paste raw JSON or XML into the reply, even alongside other '
            . 'text. Use only data a tool already returned.',
    ];

    public function processMessage(array $messages, ?int $conversationId = null, ?int $adminUserId = null): array
    {
        try {
            $client = $this->client->resolve();
        } catch (\Throwable $e) {
            return ['content' => $this->errorReporter->report('ChatService', $e), 'tool_calls' => []];
        }

        $tools = $this->toolRegistry->getToolDefinitions($adminUserId);
        $maxIterations = $this->configRepository->getMaxToolIterations();

        if ($conversationId !== null) {
            $this->privacyService->beginConversation($conversationId);
        }
        $messages = $this->privacyService->scrubMessages($this->prependSystemMessage($messages, $adminUserId, $conversationId));
        $instructedTools = [];
        $this->injectFollowUpInstructions($messages, $adminUserId, $instructedTools);
        $nudged = false;
        $rePresented = false;

        for ($i = 0; $i < $maxIterations; $i++) {
            try {
                $response = $this->client->chat($client, $messages, $tools);
            } catch (\Throwable $e) {
                return ['content' => $this->errorReporter->report('ChatService', $e), 'tool_calls' => []];
            }

            $this->logUsage($response, $adminUserId, $conversationId, $client, $messages);

            if (empty($response['tool_calls'])) {
                if ($this->needsNudge($response, $messages, $nudged)) {
                    $messages[] = self::EMPTY_TURN_NUDGE;
                    $nudged = true;
                    continue;
                }
                if (!$rePresented && $this->looksLikeRawDataDump((string)($response['content'] ?? ''))) {
                    $messages[] = ['role' => 'assistant', 'content' => $response['content']];
                    $messages[] = self::RE_PRESENT_NUDGE;
                    $rePresented = true;
                    continue;
                }
                $response['content'] = $this->appendMarkdown(
                    (string)($response['content'] ?? ''),
                    $this->takeEntityLinksMarkdown()
                );
                return $response;
            }

            // Check if any tool call requires confirmation (permitted write action).
            // Denied write actions skip the confirm round-trip: they fall through to
            // executeTool(), which returns the denial as a tool result.
            $writes = $this->writesToConfirm($response['tool_calls'], [], $adminUserId);
            if ($this->injectWriteInstructions($writes, $adminUserId, $messages, $instructedTools)) {
                continue;
            }
            if ($writes !== []) {
                // Described like the streaming path, so the stored row and the REST caller carry
                // the irreversible and caution flags a confirm is checked against
                [, $describedCalls] = $this->describedConfirmationCalls($response['tool_calls'], $adminUserId);
                return [
                    'content' => $response['content'],
                    'tool_calls' => $describedCalls,
                    'pending_confirmation' => true,
                ];
            }

            // Execute read-only tool calls and continue the loop
            $messages[] = [
                'role' => 'assistant',
                'content' => $response['content'],
                'tool_calls' => $response['tool_calls'],
            ];

            foreach ($response['tool_calls'] as $toolCall) {
                $result = $this->executeTool($toolCall, $adminUserId);
                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $toolCall['id'],
                    'content' => json_encode(
                        $this->withoutClientDirective($result),
                        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                    ),
                ];

                $this->injectToolInstructions($toolCall, $adminUserId, $messages, $instructedTools);
            }
        }

        return ['content' => 'Maximum tool iterations reached.', 'tool_calls' => []];
    }

    public function processMessageStreaming(array $messages, callable $onChunk, ?int $conversationId = null, ?int $adminUserId = null): array
    {
        // Thrown rather than answered: the Stream and Confirm controllers report it as an error
        // event, where a returned message would be stored as the assistant's answer.
        $client = $this->client->resolve();
        $tools = $this->toolRegistry->getToolDefinitions($adminUserId);
        $maxIterations = $this->configRepository->getMaxToolIterations();

        if ($conversationId !== null) {
            $this->privacyService->beginConversation($conversationId);
        }
        $messages = $this->privacyService->scrubMessages($this->prependSystemMessage($messages, $adminUserId, $conversationId));
        $instructedTools = [];
        $this->injectFollowUpInstructions($messages, $adminUserId, $instructedTools);
        $nudged = false;
        $rePresented = false;
        $allToolCalls = [];

        // The text the admin sees keeps its tokens, with the values beside them, so the panel can put
        // each value in as text after rendering the markdown; a token that splits across chunks is
        // held back until it is whole. Everything stored and replayed to the provider stays tokenised.
        /** @var string $carry */
        $carry = '';
        $flushCarry = function () use ($onChunk, &$carry): void {
            if ($carry !== '') {
                $onChunk('text', $this->displayDelta($carry));
                $carry = '';
            }
        };
        $streamOut = function (string $event, array $data) use ($onChunk, &$carry, $flushCarry): void {
            if ($event !== 'text') {
                $flushCarry();
                $onChunk($event, $data);

                return;
            }
            [$emit, $carry] = $this->privacyService->splitStreamDelta($carry, (string)($data['text'] ?? ''));
            if ($emit !== '') {
                $onChunk('text', $this->displayDelta($emit));
            }
        };

        for ($i = 0; $i < $maxIterations; $i++) {
            // A turn may turn out to be a write proposed before its tool's instructions were read,
            // which is dropped and made again. Its tool tags are held until that is known, and
            // whether it streamed text is noted so the panel can be told to drop what it showed.
            $heldCalls = [];
            $hasStreamedText = false;
            $turnOut = function (string $event, array $data) use ($streamOut, &$heldCalls, &$hasStreamedText): void {
                if ($event === 'tool_call') {
                    $heldCalls[] = $data;

                    return;
                }
                if ($event === 'text' && (string)($data['text'] ?? '') !== '') {
                    $hasStreamedText = true;
                }
                $streamOut($event, $data);
            };
            $response = $this->client->stream($client, $messages, $tools, $turnOut);
            $flushCarry();

            $this->logUsage($response, $adminUserId, $conversationId, $client, $messages);

            if (empty($response['tool_calls'])) {
                if ($this->needsNudge($response, $messages, $nudged)) {
                    $messages[] = self::EMPTY_TURN_NUDGE;
                    $nudged = true;
                    continue;
                }
                if (!$rePresented && $this->looksLikeRawDataDump((string)($response['content'] ?? ''))) {
                    // The raw answer already streamed to the panel; tell it to drop what it showed,
                    // then let the model re-present the data on the next turn, which streams into the
                    // cleared message. The clean re-presentation is what is returned and stored.
                    $onChunk('replace', []);
                    $messages[] = ['role' => 'assistant', 'content' => $response['content']];
                    $messages[] = self::RE_PRESENT_NUDGE;
                    $rePresented = true;
                    continue;
                }
                if (!empty($allToolCalls)) {
                    $response['executed_tool_calls'] = $allToolCalls;
                }
                $linkMd = $this->takeEntityLinksMarkdown();
                if ($linkMd !== '') {
                    $response['content'] = $this->appendMarkdown((string)($response['content'] ?? ''), $linkMd);
                    // The model's own text already streamed; add the link as one more display delta,
                    // carrying the real signed url the same way every other display delta does.
                    $onChunk('text', $this->displayDelta("\n\n" . $linkMd));
                }
                return $response;
            }

            // A write the action already knows it would refuse (no form open, denied form, unknown
            // field) is answered as a tool result right away rather than put to the administrator
            // to confirm first; the confirmation prompt is only shown for writes that can happen.
            $refusals = $this->findRefusals($response['tool_calls'], $adminUserId);

            // Check for permitted write actions needing confirmation (denied ones are
            // executed below and answered with the denial as a tool result)
            $writes = $this->writesToConfirm($response['tool_calls'], $refusals, $adminUserId);
            if ($this->injectWriteInstructions($writes, $adminUserId, $messages, $instructedTools)) {
                // The proposal never reaches the card nor the stored row, so nothing of it may
                // stay on the panel either: the re-proposal streams into a cleared message.
                if ($hasStreamedText) {
                    $onChunk('replace', []);
                }
                continue;
            }
            foreach ($heldCalls as $heldCall) {
                $streamOut('tool_call', $heldCall);
            }
            if ($writes !== []) {
                // Send confirm event with tool details so frontend can show what will happen.
                // The same details go back on the calls themselves: the stored row is what a
                // reloaded conversation rebuilds its card from, and the raw call carries
                // neither the description nor the impact list the card is made of.
                [$confirmTools, $describedCalls] = $this->describedConfirmationCalls(
                    $response['tool_calls'],
                    $adminUserId
                );
                $onChunk('confirm', ['tools' => $confirmTools]);
                return [
                    'content' => $response['content'],
                    'tool_calls' => $describedCalls,
                    'pending_confirmation' => true,
                ];
            }

            // Execute read-only tools and loop
            $messages[] = [
                'role' => 'assistant',
                'content' => $response['content'],
                'tool_calls' => $response['tool_calls'],
            ];

            foreach ($response['tool_calls'] as $toolCall) {
                // A denied call never runs, so do not announce it as running
                $reportStatus = !$this->isToolCallDenied($toolCall, $adminUserId);
                $runningMessage = $this->getToolStatusMessage(
                    $toolCall['name'],
                    $toolCall['input']['action'] ?? '',
                    $toolCall['input'] ?? []
                );
                if ($reportStatus) {
                    $onChunk('tool_status', [
                        'name' => $toolCall['name'],
                        'tool_call_id' => $toolCall['id'],
                        'status' => 'running',
                        'message' => $runningMessage,
                    ]);
                }

                $startedAt = microtime(true);
                $result = $refusals[$toolCall['id']] ?? $this->executeTool($toolCall, $adminUserId);
                $elapsedMs = (int)round((microtime(true) - $startedAt) * 1000);
                $this->emitClientDirective($result, $onChunk);
                $status = $this->withExportability(
                    $toolCall,
                    $this->withFinishedMessage(
                        ['tool_call_id' => $toolCall['id']] + $this->statusAfter($toolCall['name'], $result, $elapsedMs),
                        $runningMessage
                    ),
                    $adminUserId
                );

                if ($reportStatus) {
                    $onChunk('tool_status', $status);
                }

                $allToolCalls[] = $reportStatus
                    ? $this->withStatus($toolCall, $runningMessage, $status, $elapsedMs)
                    : $toolCall;

                $messages[] = [
                    'role' => 'tool',
                    'tool_call_id' => $toolCall['id'],
                    'content' => json_encode(
                        $this->withoutClientDirective($result),
                        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                    ),
                ];

                $this->injectToolInstructions($toolCall, $adminUserId, $messages, $instructedTools);
            }
        }

        // Kept like a finished answer's, so the reads that did run are stored with their lines
        return [
            'content' => 'Maximum tool iterations reached.',
            'tool_calls' => [],
            'executed_tool_calls' => $allToolCalls,
        ];
    }

    /**
     * A text event for the panel: the text with its tokens intact, and the value behind each
     * resolvable token, which the panel inserts as text once the markdown is rendered.
     *
     * @return array{text: string, tokens?: array<string, string>}
     */
    private function displayDelta(string $text): array
    {
        $tokens = $this->privacyService->tokenValues($text);

        return $tokens === [] ? ['text' => $text] : ['text' => $text, 'tokens' => $tokens];
    }

    /**
     * Put a set of write tool calls to the administrator on the confirmation card without a model
     * turn, and return the same pending result the streaming path returns for a write the model
     * proposed. The slash-command write path (/cache flush, /index reindex) uses this so a typed
     * write is confirmed on the same card as one the assistant asked for, instead of running at once.
     *
     * @param array<int, array<string, mixed>> $toolCalls
     * @param callable|null $onChunk fn(string $type, array $data)
     * @param int|null $adminUserId
     * @return array{content: string, tool_calls: array<int, array<string, mixed>>, pending_confirmation: bool}
     */
    public function prepareToolConfirmation(
        array $toolCalls,
        ?callable $onChunk = null,
        ?int $adminUserId = null
    ): array {
        [$confirmTools, $describedCalls] = $this->describedConfirmationCalls($toolCalls, $adminUserId);
        if ($onChunk !== null) {
            $onChunk('confirm', ['tools' => $confirmTools]);
        }

        return [
            'content' => '',
            'tool_calls' => $describedCalls,
            'pending_confirmation' => true,
        ];
    }

    /**
     * The confirmation card's tools[] payload for a set of tool calls, and the same details folded
     * back onto each call so a reloaded conversation rebuilds the card from the stored row. A call
     * that does not require confirmation is carried through undescribed.
     *
     * The described input is a display copy only (#97 decision 5): the admin must see the real
     * values they are approving, not opaque tokens; the persisted tool_calls stay tokenised and are
     * re-checked on the confirm round-trip. describeRisk() reads the same copy, because looking an
     * impact up by mago://order_1 finds nothing and the card then loses its list for precisely the
     * irreversible actions it exists to spell out; the lines it returns echo those rehydrated
     * values, so they are concealed back to tokens before they are folded onto the stored call.
     *
     * @param array<int, array<string, mixed>> $toolCalls
     * @param int|null $adminUserId
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, array<string, mixed>>} [$confirmTools, $describedCalls]
     */
    private function describedConfirmationCalls(array $toolCalls, ?int $adminUserId): array
    {
        $confirmTools = [];
        $describedCalls = [];
        foreach ($toolCalls as $tc) {
            $t = $this->requiresConfirmation($tc, $adminUserId)
                ? $this->toolRegistry->getTool($tc['name'], $adminUserId)
                : null;
            if ($t === null) {
                $describedCalls[] = $tc;
                continue;
            }
            $shownInput = $this->privacyService->rehydrateArguments(
                $this->inputForAction($t, $tc['input'] ?? [])
            );
            $details = [
                'id' => (string)($tc['id'] ?? ''),
                'name' => $tc['name'],
                'description' => $t->getDescription(),
                'input' => $shownInput,
            ] + $this->describeRisk($t, $shownInput, $adminUserId);
            if ($this->privacyService->containsPersonalToken($tc['input'] ?? [])) {
                $details['sensitive'] = true;
            }
            $confirmTools[] = $details;
            $describedCalls[] = $tc + $this->withConcealedImpacts($details);
        }

        return [$confirmTools, $describedCalls];
    }

    /**
     * The details as they may be persisted: the impact and caution lines were built from rehydrated
     * values the admin must see on the card, but the stored tool_calls stay tokenised (#97 decision
     * 1), so any vaulted value in those lines is swapped back to its token first. Load and the panel
     * put the values back when a reloaded conversation rebuilds the card.
     *
     * @param array<string, mixed> $details
     * @return array<string, mixed>
     */
    private function withConcealedImpacts(array $details): array
    {
        if (!isset($details['impacts'])) {
            return $details;
        }

        $details['impacts'] = array_map(
            fn (string $line): string => $this->privacyService->concealText($line),
            $details['impacts']
        );

        return $details;
    }

    /**
     * @param array<int,array<string,mixed>> $toolCalls
     * @return array<string,array<string,mixed>> Refusal results keyed by tool call id
     */
    private function findRefusals(array $toolCalls, ?int $adminUserId): array
    {
        $refusals = [];
        foreach ($toolCalls as $toolCall) {
            $tool = $this->toolRegistry->getTool($toolCall['name'], $adminUserId);
            if (!$tool || $tool->isReadOnlyAction($toolCall['input'] ?? [])) {
                continue;
            }
            // A denied call is answered with its denial when executed; its validation may already
            // reach the service the admin was not granted.
            if ($this->getDenialReason($tool, $toolCall['input'] ?? [], $adminUserId) !== null) {
                continue;
            }
            // Before the card, for every write: the card would look right while a broken character is saved.
            $controlCharacter = $this->toolCallGate->findControlCharacter(
                $this->inputForAction($tool, $toolCall['input'] ?? [])
            );
            if ($controlCharacter !== null) {
                $refusals[$toolCall['id']] = $this->toolCallGate->controlCharacterRefusal($controlCharacter);
                continue;
            }
            if (!$tool instanceof ValidatingToolInterface) {
                continue;
            }
            $refusal = $tool->findRefusal($toolCall['input'] ?? []);
            if ($refusal !== null) {
                $refusals[$toolCall['id']] = $refusal;
            }
        }

        return $refusals;
    }

    /**
     * Execute the confirmed write actions
     *
     * With a bulk confirmation the user can leave calls unticked; those are answered with a
     * "skipped" tool result so the model knows they did not run, and nothing is executed for them.
     *
     * @param array $toolCalls
     * @param int|null $adminUserId
     * @param callable|null $onChunk
     * @param string[]|null $selectedIds
     * @return array Results keyed by tool call ID
     */
    public function executeConfirmedTools(
        array $toolCalls,
        ?int $adminUserId = null,
        ?callable $onChunk = null,
        ?array $selectedIds = null,
        ?int $conversationId = null
    ): array {
        // The confirm round-trip is a fresh request: without binding the vault here the persisted
        // tokenised arguments cannot rehydrate (every confirmed write would be refused) and tokens
        // minted while filtering the results would collide with earlier turns' persisted ones.
        if ($conversationId !== null) {
            $this->privacyService->beginConversation($conversationId);
        }
        $results = [];
        foreach ($toolCalls as $toolCall) {
            if ($selectedIds !== null && !in_array((string)($toolCall['id'] ?? ''), $selectedIds, true)) {
                $results[$toolCall['id']] = [
                    'skipped' => true,
                    'reason' => 'The user chose not to run this action.',
                ];
                continue;
            }

            $reportStatus = $onChunk !== null && !$this->isToolCallDenied($toolCall, $adminUserId);
            if ($reportStatus) {
                $this->reportToolStatus($onChunk, [
                    'name' => $toolCall['name'],
                    'status' => 'running',
                    'message' => $this->getToolStatusMessage(
                        $toolCall['name'],
                        $toolCall['input']['action'] ?? '',
                        $toolCall['input'] ?? []
                    ),
                ]);
            }

            $startedAt = microtime(true);
            $result = $this->executeTool($toolCall, $adminUserId);
            $elapsedMs = (int)round((microtime(true) - $startedAt) * 1000);
            $this->emitClientDirective($result, $onChunk);
            $results[$toolCall['id']] = $this->withoutClientDirective($result);

            if ($reportStatus) {
                $this->reportToolStatus(
                    $onChunk,
                    $this->statusAfter($toolCall['name'], $results[$toolCall['id']], $elapsedMs)
                );
            }
        }
        return $results;
    }

    /**
     * The tool call as it should be stored: what ran, and how it ended.
     *
     * A reloaded conversation has only this row to work from, so the line the live stream drew
     * while the tool ran is kept with the call rather than rebuilt from the tool name alone.
     *
     * @param array<string, mixed> $toolCall
     * @param string $runningMessage
     * @param array<string, mixed> $status
     * @param int $elapsedMs
     * @return array<string, mixed>
     */
    private function withStatus(array $toolCall, string $runningMessage, array $status, int $elapsedMs): array
    {
        $toolCall['status'] = $status['status'];
        $toolCall['status_message'] = $runningMessage;
        $toolCall['status_duration_ms'] = $elapsedMs;
        if (isset($status['message'])) {
            $toolCall['status_error'] = $status['message'];
        }
        foreach (['done_message' => 'status_done_message', 'exportable' => 'exportable', 'export_title' => 'export_title', 'export_row_count' => 'export_row_count'] as $from => $to) {
            if (isset($status[$from])) {
                $toolCall[$to] = $status[$from];
            }
        }

        return $toolCall;
    }

    /**
     * @param array<string, mixed> $status
     * @return array<string, mixed>
     */
    private function withFinishedMessage(array $status, string $runningMessage): array
    {
        if ($status['status'] !== 'done') {
            return $status;
        }

        $message = (string)preg_replace('/\s*(\.\.\.|…)\s*$/u', '', $runningMessage);
        [$verb, $rest] = array_pad(explode(' ', $message, 2), 2, '');
        if (isset(self::FINISHED_VERBS[$verb])) {
            $message = trim(self::FINISHED_VERBS[$verb] . ' ' . $rest);
        }

        return $status + ['done_message' => $message];
    }

    /**
     * Marks a successful call whose full result the admin can download (#298), with what the download
     * is called and how many rows it holds, so the panel offers it under the answer, live and after a
     * reload. Decided on the arguments the call
     * ran with; the export checks the call again before it runs.
     *
     * @param array<string, mixed> $toolCall
     * @param array<string, mixed> $status
     * @return array<string, mixed>
     */
    private function withExportability(array $toolCall, array $status, ?int $adminUserId): array
    {
        if ($status['status'] !== 'done') {
            return $status;
        }

        $tool = $this->toolRegistry->getTool((string)$toolCall['name'], $adminUserId);
        $input = $tool ? $this->inputForAction($tool, $toolCall['input'] ?? []) : [];
        if (!$tool instanceof ExportableToolInterface || !$tool->isReadOnlyAction($input) || !$tool->isExportableAction($input)) {
            return $status;
        }

        $input = $this->privacyService->rehydrateArguments($input);
        $input['_admin_user_id'] = $adminUserId;
        $status['exportable'] = true;
        $status['export_title'] = $tool->getExportTitle($input);
        try {
            $status['export_row_count'] = $tool->countExportRows($input);
        } catch (\Throwable $e) {
            // The download works without the count; only its tooltip is vaguer
            $this->errorReporter->log('Tool Export Count ' . $tool->getName(), $e);
        }

        return $status;
    }

    /**
     * The tool_status event that closes a call: "done", or "failed" with the tool's own error text
     *
     * @param string $toolName
     * @param array<string, mixed> $result
     * @param int $elapsedMs
     * @return array<string, mixed>
     */
    private function statusAfter(string $toolName, array $result, int $elapsedMs): array
    {
        if (isset($result['error'])) {
            return [
                'name' => $toolName,
                'status' => 'failed',
                'message' => (string)$result['error'],
                'duration_ms' => $elapsedMs,
            ];
        }

        return ['name' => $toolName, 'status' => 'done', 'duration_ms' => $elapsedMs];
    }

    /**
     * Irreversibility flag and impact list for the confirmation card, empty for a reversible write
     *
     * @param ToolInterface $tool
     * @param array<string, mixed> $input
     * @param int|null $adminUserId
     * @return array{irreversible?: bool, caution?: bool, impacts?: string[]}
     */
    private function describeRisk(ToolInterface $tool, array $input, ?int $adminUserId): array
    {
        if (!$tool instanceof IrreversibleToolInterface || !$tool->isIrreversibleAction($input)) {
            return $this->describeCaution($tool, $input, $adminUserId);
        }

        try {
            $impacts = $tool->getImpacts($input, (int)$adminUserId);
        } catch (\Throwable $e) {
            // The card still warns without the list; a broken impact lookup must not block the ask
            $this->errorReporter->log('Tool Impacts ' . $tool->getName(), $e);
            $impacts = [];
        }

        return ['irreversible' => true, 'impacts' => array_values(array_map('strval', $impacts))];
    }

    /**
     * Caution flag and lines for a reversible write that changes something the admin should weigh
     * (#245), empty when the tool names none
     *
     * @param ToolInterface $tool
     * @param array<string, mixed> $input
     * @param int|null $adminUserId
     * @return array{caution?: bool, impacts?: string[]}
     */
    private function describeCaution(ToolInterface $tool, array $input, ?int $adminUserId): array
    {
        if (!$tool instanceof HighImpactToolInterface) {
            return [];
        }

        try {
            $cautions = array_values(array_map('strval', $tool->getCautions($input, (int)$adminUserId)));
        } catch (\Throwable $e) {
            // A broken lookup must not block the ask, nor drop the acknowledgement it would have asked for
            $this->errorReporter->log('Tool Cautions ' . $tool->getName(), $e);
            $cautions = ['Could not work out what this changes. Check it before you allow it.'];
        }

        return $cautions === [] ? [] : ['caution' => true, 'impacts' => $cautions];
    }

    private function logUsage(
        array $response,
        ?int $adminUserId,
        ?int $conversationId,
        AiClientInterface $client,
        ?array $messages = null
    ): void {
        $inputTokens = (int)($response['usage']['input_tokens'] ?? 0);
        $outputTokens = (int)($response['usage']['output_tokens'] ?? 0);

        if ($inputTokens === 0 && $outputTokens === 0) {
            return;
        }

        try {
            $logMessages = $messages === null ? null : $this->stripAttachmentPayloads($messages);
            $this->usageLogger->log(
                $adminUserId ?? 0,
                $conversationId,
                $client->getServiceCode(),
                $client->getModel(),
                $inputTokens,
                $outputTokens,
                array_column($response['tool_calls'] ?? [], 'name'),
                $logMessages,
                [
                    'content' => $response['content'] ?? '',
                    'tool_calls' => $response['tool_calls'] ?? [],
                ],
                $this->nullableInt($response['usage']['cache_read_tokens'] ?? null),
                $this->nullableInt($response['usage']['cache_write_tokens'] ?? null)
            );
        } catch (\Throwable $e) {
            $this->errorReporter->log('UsageLogger', $e);
        }
    }

    /**
     * Strip base64 image data URLs before writing debug request payloads to usage logs.
     *
     * @param array<int, array<string, mixed>> $messages
     * @return array<int, array<string, mixed>>
     */
    private function stripAttachmentPayloads(array $messages): array
    {
        foreach ($messages as $idx => $message) {
            if (empty($message['attachments']) || !is_array($message['attachments'])) {
                continue;
            }
            $messages[$idx]['attachments'] = array_map(
                static fn (mixed $att): array => [
                    'name' => is_array($att) ? (string)($att['name'] ?? 'image') : 'image',
                    'mime_type' => is_array($att) ? (string)($att['mime_type'] ?? 'unknown') : 'unknown',
                ],
                $message['attachments']
            );
        }

        return $messages;
    }

    private function nullableInt(mixed $value): ?int
    {
        return $value === null ? null : (int)$value;
    }

    /**
     * @param array<string, mixed> $status
     */
    private function reportToolStatus(?callable $onChunk, array $status): void
    {
        if ($onChunk === null) {
            return;
        }

        $onChunk('tool_status', $status);
    }

    /**
     * Forwards a tool result's client_directive, untouched, to the panel. Neither the presence of
     * this key nor its shape is domain knowledge ChatService holds; only json_encode-ability of the
     * value into the onChunk('type', array $data) contract is checked.
     */
    private function emitClientDirective(array $result, ?callable $onChunk): void
    {
        if ($onChunk === null || !is_array($result[self::CLIENT_DIRECTIVE_KEY] ?? null)) {
            return;
        }

        $onChunk(self::FORM_APPLY_EVENT, $result[self::CLIENT_DIRECTIVE_KEY]);
    }

    /**
     * A client_directive is transport to the browser, not something the provider should reason
     * about or the conversation history should keep replaying on every later turn.
     */
    private function withoutClientDirective(array $result): array
    {
        unset($result[self::CLIENT_DIRECTIVE_KEY]);

        return $result;
    }

    /**
     * The part of a tool result that only the browser reads, if the tool sent one
     *
     * @param array<string, mixed> $result
     * @return array<string, mixed>|null
     */
    private function clientDirectiveOf(array $result): ?array
    {
        return is_array($result[self::CLIENT_DIRECTIVE_KEY] ?? null) ? $result[self::CLIENT_DIRECTIVE_KEY] : null;
    }

    /**
     * Pull the admin edit link out of a write result and hold it for the answer that follows. The
     * url is already tokenised (mago://url_n) by the privacy filter, so it is safe to carry into the
     * stored content and is swapped back to the signed url only on the display copy. A read result,
     * and a per-row link nested inside a list (not at the top level), are left untouched.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function collectEntityLinks(ToolInterface $tool, array $input, array $result): array
    {
        if (isset($result['error']) || $tool->isReadOnlyAction($input)) {
            return $result;
        }

        if (is_array($result['_links'] ?? null)) {
            foreach ($result['_links'] as $link) {
                if (is_array($link) && is_string($link['url'] ?? null) && $link['url'] !== '') {
                    $this->pendingEntityLinks[] = [
                        'label' => (string)($link['label'] ?? ''),
                        'url' => $link['url'],
                    ];
                }
            }
            unset($result['_links']);
        }

        if (is_string($result['admin_url'] ?? null) && $result['admin_url'] !== '') {
            $this->pendingEntityLinks[] = ['label' => '', 'url' => $result['admin_url']];
            unset($result['admin_url']);
        }

        return $result;
    }

    /**
     * The held edit links as markdown, in the same token form the answer is stored in, drained so a
     * link is appended once. Deduplicated by url, since a bulk write can hand back the same link
     * more than once.
     */
    private function takeEntityLinksMarkdown(): string
    {
        if ($this->pendingEntityLinks === []) {
            return '';
        }

        $lines = [];
        $seen = [];
        foreach ($this->pendingEntityLinks as $link) {
            $url = $link['url'];
            if ($url === '' || isset($seen[$url])) {
                continue;
            }
            $seen[$url] = true;
            $lines[] = '[' . $this->linkLabel($link['label']) . '](' . $url . ')';
        }
        $this->pendingEntityLinks = [];

        return implode("\n\n", $lines);
    }

    /**
     * A safe markdown link label: never empty, and without the brackets that would close the label
     * early and break the link.
     */
    private function linkLabel(string $label): string
    {
        $label = trim($label);
        if ($label === '') {
            return 'Open in admin';
        }

        return str_replace(['[', ']'], ['(', ')'], $label);
    }

    /**
     * Append server-generated markdown to an answer, on its own paragraph, or return the answer
     * unchanged when there is nothing to add.
     */
    private function appendMarkdown(string $content, string $markdown): string
    {
        if ($markdown === '') {
            return $content;
        }

        return $content === '' ? $markdown : rtrim($content) . "\n\n" . $markdown;
    }

    private function executeTool(array $toolCall, ?int $adminUserId = null): array
    {
        $tool = $this->toolRegistry->getTool($toolCall['name'], $adminUserId);
        if (!$tool) {
            return ['error' => 'Tool not found: ' . $toolCall['name']];
        }

        // Only what the action declares runs, which is also all the confirmation card shows: a key
        // the model added beyond the schema would otherwise reach the save without the admin seeing it.
        $input = $this->inputForAction($tool, $toolCall['input'] ?? []);
        $this->logDroppedArguments($tool, $toolCall, $input);
        $denial = $this->getDenialReason($tool, $input, $adminUserId);
        if ($denial !== null) {
            return ['error' => $denial];
        }

        // The tool's own declaration of how the invoked action's output crosses to the LLM (#97).
        $classes = $tool->getFieldClassification((string)($input['action'] ?? ''));

        try {
            $this->debugLogger->addLog('Tool Execute', [
                'tool' => $toolCall['name'],
                'action' => $input['action'] ?? null,
                'input_keys' => array_keys($input),
            ]);
            // An admin URL token never rehydrates into a write, resolvable or not: it embeds the
            // admin secret key. Nor does text a customer wrote. Other masked values do rehydrate
            // (#114); the confirmation card shows them in plain text with a warning instead.
            // Checked BEFORE rehydration.
            if (!$tool->isReadOnlyAction($input) && $this->privacyService->containsSensitiveToken($input)) {
                return ['error' => 'This action would write an admin URL into data. Ask the '
                    . 'administrator to enter it directly on the form or in the request.'];
            }
            // Also on the paths without a pre-card refusal (REST, a confirmed call).
            $controlCharacter = $tool->isReadOnlyAction($input)
                ? null
                : $this->toolCallGate->findControlCharacter($input);
            if ($controlCharacter !== null) {
                return $this->toolCallGate->controlCharacterRefusal($controlCharacter);
            }
            if (!$tool->isReadOnlyAction($input) && $this->privacyService->containsCustomerWrittenToken($input)) {
                return ['error' => 'This action would copy text a customer wrote (a review, its title or '
                    . 'the reviewer\'s nickname) into store data, which is never done. Ask the administrator '
                    . 'to enter the text directly on the form or in the request.'];
            }
            // The model only ever saw tokens for scrubbed values, so swap them back to real values on
            // every execution path (read, stream, confirm); the persistent vault resolves tokens from
            // earlier turns and across the confirm round-trip. A token the vault cannot resolve
            // (forged, or minted in another conversation) must never reach a write: it would persist
            // "[order_1]" verbatim into real data. Refuse instead.
            $input = $this->privacyService->rehydrateArguments($input);
            if (!$tool->isReadOnlyAction($input) && $this->privacyService->containsToken($input)) {
                return ['error' => 'This action refers to a value that is masked for privacy. Ask the '
                    . 'administrator to enter it directly on the form or in the request.'];
            }
            if ($adminUserId !== null) {
                $input['_admin_user_id'] = $adminUserId;
            }
            return $this->presentToolResult($tool, $input, $tool->execute($input), $classes, $toolCall['name']);
        } catch (\Throwable $e) {
            $error = $this->errorReporter->reportToolFailure('Tool Error ' . $toolCall['name'], $e);
            // The exception message can embed a rehydrated argument, so it goes through the filter
            // (its "error" envelope is re-scrubbed) rather than straight to the LLM.
            return $this->privacyService->filterToolResult($classes, ['error' => $error]);
        }
    }

    /**
     * The tool result as it leaves for the model: filtered, its edit links taken out, capped. The
     * vault holds the tokens the filter mints until the cap has cut the result, then keeps only
     * the ones the model or the panel actually got.
     *
     * @param array<string,array{0:string,1?:string}> $classes
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function presentToolResult(
        ToolInterface $tool,
        array $input,
        array $result,
        array $classes,
        string $toolName
    ): array {
        $linksBefore = count($this->pendingEntityLinks);
        $presented = [];
        $this->privacyService->holdNewTokens();
        try {
            // Privacy filter runs here, before the result is capped and sent to the LLM. The
            // client_directive bypasses it: it only ever goes to the browser, which checks the real
            // entity id against the open form and stages the real values, so a token there makes
            // every form write fail the identity check.
            $directive = $this->clientDirectiveOf($result);
            $result = $this->privacyService->filterToolResult($classes, $this->withoutClientDirective($result));
            // An entity a write just created or changed carries an edit link; hold it for the answer
            // that follows and take it out of what the model sees, so the panel shows the link
            // deterministically instead of relying on the model to copy the token into its prose.
            $result = $this->collectEntityLinks($tool, $input, $result);
            $this->debugLogger->addLog('Tool Result', [
                'tool' => $toolName,
                'is_error' => isset($result['error']),
                'field_count' => count($result),
            ]);
            $presented = $this->capToolResult($this->withClientDirective($result, $directive), $toolName);

            return $presented;
        } finally {
            $this->privacyService->releaseHeldTokens((string)json_encode(
                [$presented, array_slice($this->pendingEntityLinks, $linksBefore)],
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            ));
        }
    }

    /**
     * Cap tool output so one large result cannot crowd out the conversation context
     *
     * @param array<string, mixed> $result
     * @param string $toolName
     * @return array<string, mixed>
     */
    private function capToolResult(array $result, string $toolName): array
    {
        // A client_directive is stripped again before the tool message is built, so it never
        // spends context: it neither counts towards the cap nor may be truncated away with the
        // rest, or a confirmed write would be staged nowhere with nothing said about it.
        $directive = $this->clientDirectiveOf($result);
        $result = $this->withoutClientDirective($result);

        $maxBytes = $this->configRepository->getMaxResponseTokens() * self::BYTES_PER_TOKEN_ESTIMATE;
        $json = json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === false || strlen($json) <= $maxBytes) {
            return $this->withClientDirective($result, $directive);
        }

        $this->debugLogger->addLog('Tool Result truncated', [
            'tool' => $toolName,
            'bytes' => strlen($json),
            'max_bytes' => $maxBytes,
        ]);

        // A token cut in half would read as another: mago://email_12 cut after the 1 is email_1.
        $output = (string)preg_replace(self::TRAILING_TOKEN_PATTERN, '', mb_strcut($json, 0, $maxBytes));

        return $this->withClientDirective([
            '_truncated' => true,
            'output' => $output,
            'total_bytes' => strlen($json),
            'returned_bytes' => strlen($output),
            'note' => 'Tool output exceeded the configured limit and was truncated. The output field holds the '
                . 'beginning of the JSON result and may stop mid-value. Do not retry the same call; ask the user '
                . 'to narrow the query (filters, pagination, fewer fields) or use a more specific action.',
        ], $directive);
    }

    /**
     * Put back what only the browser reads, after the model's copy has been measured and capped
     *
     * @param array<string, mixed> $result
     * @param array<string, mixed>|null $directive
     * @return array<string, mixed>
     */
    private function withClientDirective(array $result, ?array $directive): array
    {
        if ($directive === null) {
            return $result;
        }

        $result[self::CLIENT_DIRECTIVE_KEY] = $directive;

        return $result;
    }

    /**
     * Whether a tool call is a write action the user is permitted to perform, and
     * therefore needs the merchant's confirmation before execution. Read actions
     * and denied calls return false: both are executed directly (a denied call
     * yields the denial as its tool result instead of a confirm round-trip).
     *
     * @param array<string, mixed> $toolCall
     * @param int|null $adminUserId
     * @return bool
     */
    private function requiresConfirmation(array $toolCall, ?int $adminUserId): bool
    {
        $tool = $this->toolRegistry->getTool($toolCall['name'], $adminUserId);
        if (!$tool) {
            return false;
        }
        $input = $this->inputForAction($tool, $toolCall['input'] ?? []);
        if ($tool->isReadOnlyAction($input)) {
            return false;
        }
        return $this->getDenialReason($tool, $input, $adminUserId) === null;
    }

    /**
     * Whether executeTool() would refuse this call: unknown/unavailable tool or a denied invocation
     *
     * @param array<string, mixed> $toolCall
     * @param int|null $adminUserId
     * @return bool
     */
    private function isToolCallDenied(array $toolCall, ?int $adminUserId): bool
    {
        $tool = $this->toolRegistry->getTool($toolCall['name'], $adminUserId);

        return !$tool || $this->getDenialReason($tool, $toolCall['input'] ?? [], $adminUserId) !== null;
    }

    /**
     * Why the admin user may not perform this invocation, or null when allowed. ToolCallGate
     * decides, the same way it does for an export of the call.
     *
     * @param ToolInterface $tool
     * @param array<string, mixed> $input
     * @param int|null $adminUserId
     * @return string|null
     */
    private function getDenialReason(ToolInterface $tool, array $input, ?int $adminUserId): ?string
    {
        return $this->toolCallGate->denialReason($tool, $input, $adminUserId);
    }

    /**
     * Inject tool instructions once per tool per turn (JIT).
     * Skipped when the call was denied: the tool did not run, so its usage
     * instructions would only add prompt text the model cannot act on.
     *
     * @param array<string, mixed> $toolCall
     * @param int|null $adminUserId
     * @param array<int, array<string, mixed>> $messages
     * @param array<string, bool> $instructedTools
     */
    private function injectToolInstructions(
        array $toolCall,
        ?int $adminUserId,
        array &$messages,
        array &$instructedTools
    ): void {
        $toolName = (string)$toolCall['name'];
        if (isset($instructedTools[$toolName])) {
            return;
        }

        if ($this->isToolCallDenied($toolCall, $adminUserId)) {
            return;
        }

        $tool = $this->toolRegistry->getTool($toolName, $adminUserId);
        if ($tool === null) {
            return;
        }

        $instructions = $tool->getInstructions();
        if ($instructions && $this->configRepository->isAnswerWidgetsEnabled()) {
            // A tool's instructions describe its results in words; without this line the model
            // tends to follow that wording and answer with a markdown list instead of a widget.
            $instructions .= "\n" . $this->answerWidgets->toToolReminder();
        }
        if ($instructions) {
            $messages[] = [
                'role' => 'system',
                'content' => "[Instructions for {$toolName}]\n{$instructions}",
            ];
            $this->debugLogger->addLog('JIT Instructions', ['tool' => $toolName]);
        }
        $instructedTools[$toolName] = true;
    }

    /**
     * The calls of a proposal that go to the confirmation card: permitted writes the action does
     * not already refuse.
     *
     * @param array<int, array<string, mixed>> $toolCalls
     * @param array<string, array<string, mixed>> $refusals Refusal results keyed by tool call id
     * @param int|null $adminUserId
     * @return list<array<string, mixed>>
     */
    private function writesToConfirm(array $toolCalls, array $refusals, ?int $adminUserId): array
    {
        return array_values(array_filter(
            $toolCalls,
            fn (array $toolCall): bool => !isset($refusals[(string)($toolCall['id'] ?? '')])
                && $this->requiresConfirmation($toolCall, $adminUserId)
        ));
    }

    /**
     * Give the model the instructions of each write it proposed before it had read them (#173).
     *
     * For a read the instructions arriving with the result is soon enough, but a write's first call
     * is the action itself, and it would go to the confirmation card with the parameters those
     * instructions were meant to shape. When anything is added the proposal is dropped and the
     * model proposes again. A tool is instructed once per turn, so the next proposal of the same
     * write adds nothing and goes to the card: at most one extra round trip per write tool.
     *
     * @param list<array<string, mixed>> $writes
     * @param int|null $adminUserId
     * @param array<int, array<string, mixed>> $messages
     * @param array<string, bool> $instructedTools
     * @return bool Whether instructions were added, so the proposal is to be made again
     */
    private function injectWriteInstructions(
        array $writes,
        ?int $adminUserId,
        array &$messages,
        array &$instructedTools
    ): bool {
        $messageCount = count($messages);
        foreach ($writes as $toolCall) {
            $this->injectToolInstructions($toolCall, $adminUserId, $messages, $instructedTools);
        }

        return count($messages) > $messageCount;
    }

    /**
     * A conversation that ends in tool results is the follow-up to calls that ran outside this
     * loop: the writes the administrator just confirmed. Their instructions have not reached the
     * model in this request, so they go in before it answers about them (#173). A call the
     * administrator left unticked did not run and gets none.
     *
     * @param array<int, array<string, mixed>> $messages
     * @param int|null $adminUserId
     * @param array<string, bool> $instructedTools
     */
    private function injectFollowUpInstructions(array &$messages, ?int $adminUserId, array &$instructedTools): void
    {
        $messages = array_values($messages);
        $results = [];
        $index = count($messages) - 1;
        while ($index >= 0 && ($messages[$index]['role'] ?? '') === 'tool') {
            $results[(string)($messages[$index]['tool_call_id'] ?? '')] = (string)($messages[$index]['content'] ?? '');
            $index--;
        }

        $toolCalls = $index >= 0 ? ($messages[$index]['tool_calls'] ?? []) : [];
        if ($results === [] || !is_array($toolCalls)) {
            return;
        }

        foreach ($toolCalls as $toolCall) {
            $result = $results[(string)($toolCall['id'] ?? '')] ?? null;
            if ($result === null || $this->isSkippedResult($result)) {
                continue;
            }
            $this->injectToolInstructions($toolCall, $adminUserId, $messages, $instructedTools);
        }
    }

    /**
     * Whether a stored tool result is the "skipped" answer for a call the administrator left unticked
     */
    private function isSkippedResult(string $result): bool
    {
        $decoded = json_decode($result, true);

        return is_array($decoded) && ($decoded['skipped'] ?? false) === true;
    }

    private function getToolStatusMessage(string $toolName, string $action, array $input): string
    {
        $tool = $this->toolRegistry->getToolByName($toolName);
        if ($tool instanceof PresentableToolInterface) {
            $own = $tool->getStatusMessage($action, $input);
            if ($own !== null && $own !== '') {
                return $own;
            }
        }

        $messages = [
            'sales_data.revenue_summary' => 'Calculating revenue...',
            'product_data.search' => 'Searching products...',
            'product_data.low_stock' => 'Checking low stock...',
            'product_data.missing_images' => 'Finding products without images...',
            'product_data.get_by_sku' => 'Fetching product...',
            'product_data.attribute_fill_rate' => 'Checking attribute fill rates...',
            'category_data.empty_categories' => 'Finding empty categories...',
            'category_data.uncategorized_products' => 'Finding products without a category...',
            'category_data.search_categories' => 'Searching categories...',
            'product_links.get_links' => 'Reading product links...',
            'product_links.add_links' => 'Adding product links...',
            'product_links.remove_links' => 'Removing product links...',
            'product_links.set_positions' => 'Reordering product links...',
            'stock_level' => 'Checking stock...',
            'stock_level_msi' => 'Checking stock per source...',
            'dead_stock.obsolete' => 'Finding obsolete inventory...',
            'dead_stock.slow_moving' => 'Finding slow-moving inventory...',
            'customer_data.lookup_customer' => 'Searching for customer...',
            'customer_data.recent_customers' => 'Fetching recent customers...',
            'cms_data.create_page' => 'Creating CMS page...',
            'cms_data.update_page' => 'Updating CMS page...',
            'cms_data.list_pages' => 'Listing CMS pages...',
            'cms_data.create_block' => 'Creating CMS block...',
            'cms_data.update_block' => 'Updating CMS block...',
            'cms_data.list_blocks' => 'Listing CMS blocks...',
            'config_reader' => 'Reading configuration...',
            'config_writer' => 'Updating configuration...',
            'cache_manager.flush' => 'Flushing cache...',
            'cache_manager.flush_type' => 'Cleaning cache type...',
            'cache_manager.status' => 'Checking cache status...',
            'indexer_manager.reindex' => 'Reindexing...',
            'indexer_manager.reindex_all' => 'Reindexing all indexers...',
            'indexer_manager.status' => 'Checking indexer status...',
            'order_manager.get_document' => 'Looking up the document...',
            'order_manager.list_documents' => 'Listing documents...',
            'order_manager.create_shipment' => 'Creating shipment...',
            'order_manager.create_invoice' => 'Creating invoice...',
            'order_manager.create_creditmemo' => 'Creating credit memo...',
            'order_manager.add_comment' => 'Adding order comment...',
            'order_manager.cancel' => 'Cancelling order...',
            'order_manager.resend_confirmation' => 'Sending order confirmation...',
            'order_manager.hold' => 'Holding order...',
            'order_manager.unhold' => 'Removing hold from order...',
            'page_form.describe_form' => 'Reading the form on screen...',
            'page_form.read_fields' => 'Reading field values from the form on screen...',
            'page_form.write_fields' => 'Staging field changes on the form on screen...',
        ];

        $key = $action ? "{$toolName}.{$action}" : $toolName;

        // Try exact match first
        if (isset($messages[$key])) {
            $msg = $messages[$key];

            // Add context from input
            if ($action === 'get_document' && !empty($input['document_number'])) {
                $documentType = $input['document_type'] ?? 'order';
                $documentLabel = str_replace('_', ' ', $documentType);
                $documentNumber = $input['document_number'];
                return 'Looking up ' . $documentLabel . ' ' . $documentNumber . '...';
            }
            if ($action === 'get_by_sku' && !empty($input['query'])) {
                return 'Fetching product ' . $input['query'] . '...';
            }
            if ($action === 'lookup_customer' && !empty($input['search'])) {
                return 'Searching for customer ' . $input['search'] . '...';
            }

            return $msg;
        }

        // Try tool-level match (no action)
        if (isset($messages[$toolName])) {
            return $messages[$toolName];
        }

        return 'Running ' . $toolName . '...';
    }

    /**
     * Put the configured system prompt first and make sure the store scope summary and the answer
     * widget guide are in it.
     *
     * The scope summary is rebuilt on every request, so the assistant always checks a request
     * against the current website / store view layout before it decides whether an action belongs
     * on the default scope or on a specific website or store view. The widget guide tells it which
     * ```mago blocks the panel can render; it is skipped when answer widgets are switched off.
     */
    private function prependSystemMessage(array $messages, ?int $adminUserId = null, ?int $conversationId = null): array
    {
        $systemPrompt = $this->configRepository->getSystemPrompt();
        $pageContextLine = $this->pageContextHolder->get()?->toPromptLine();
        $firstSystemIndex = null;
        $hasStoreScope = false;
        $hasWidgetGuide = false;
        $hasToolGuidance = false;
        $hasContributions = false;
        foreach ($messages as $index => $msg) {
            if (($msg['role'] ?? '') !== 'system') {
                continue;
            }
            $firstSystemIndex ??= (int)$index;
            $content = (string)($msg['content'] ?? '');
            if (str_contains($content, self::STORE_SCOPE_MARKER)) {
                $hasStoreScope = true;
            }
            if (str_contains($content, AnswerWidgets::MARKER)) {
                $hasWidgetGuide = true;
            }
            if (str_contains($content, self::TOOL_GUIDANCE_MARKER)) {
                $hasToolGuidance = true;
            }
            if (str_contains($content, self::CONTRIBUTIONS_MARKER)) {
                $hasContributions = true;
            }
        }

        $sections = [];
        if (!$hasStoreScope) {
            $sections[] = $this->getStoreScopeSection();
        }
        if (!$hasWidgetGuide && $this->configRepository->isAnswerWidgetsEnabled()) {
            $sections[] = $this->answerWidgets->toPromptSection();
        }
        if (!$hasToolGuidance) {
            $sections[] = $this->getToolGuidanceSection($adminUserId);
        }
        // Last, so everything above stays a stable prefix for the provider's prompt cache
        if (!$hasContributions && $adminUserId !== null) {
            $contributions = $this->promptContributor->contribute($conversationId, $adminUserId);
            if ($contributions !== '') {
                $sections[] = self::CONTRIBUTIONS_MARKER . "\n" . $contributions;
            }
        }
        $extra = implode("\n\n", array_filter($sections, static fn (string $section): bool => $section !== ''));

        if ($firstSystemIndex === null) {
            $content = $systemPrompt;
            if ($pageContextLine !== null) {
                $content .= "\n\n" . $pageContextLine;
            }
            if ($extra !== '') {
                $content .= "\n\n" . $extra;
            }
            array_unshift($messages, ['role' => 'system', 'content' => $content]);

            return $messages;
        }

        if ($pageContextLine !== null) {
            $messages[$firstSystemIndex]['content'] = rtrim((string)$messages[$firstSystemIndex]['content'])
                . "\n\n" . $pageContextLine;
        }

        if ($extra !== '') {
            array_splice($messages, $firstSystemIndex + 1, 0, [['role' => 'system', 'content' => $extra]]);
        }

        return $messages;
    }

    /**
     * One system section gathering the upfront guidance of the tools this admin may use, so the
     * model reads it before its first call — where it can still narrow a "flush everything" or ask
     * which index is meant. It stays off the confirmation card, which is built from getDescription().
     * Empty when no available tool carries guidance.
     */
    private function getToolGuidanceSection(?int $adminUserId): string
    {
        $lines = [];
        foreach ($this->toolRegistry->getEnabledTools($adminUserId) as $tool) {
            if (!$tool instanceof UpfrontGuidanceToolInterface) {
                continue;
            }
            $guidance = trim($tool->getUpfrontGuidance());
            if ($guidance !== '') {
                $lines[] = '- ' . $tool->getName() . ': ' . $guidance;
            }
        }

        if ($lines === []) {
            return '';
        }

        return self::TOOL_GUIDANCE_MARKER . "\n" . implode("\n", $lines);
    }

    /**
     * An empty completion straight after a tool result is worth exactly one retry.
     */
    private function needsNudge(array $response, array $messages, bool $nudged): bool
    {
        if ($nudged || trim((string)($response['content'] ?? '')) !== '') {
            return false;
        }
        // Instructions injected after the result are system messages; the result is still what
        // the empty completion answered.
        $conversation = array_filter(
            $messages,
            static fn (array $message): bool => ($message['role'] ?? '') !== 'system'
        );
        $last = end($conversation);

        return is_array($last) && ($last['role'] ?? '') === 'tool';
    }

    /**
     * Whether a finished answer printed raw JSON or XML data as text — an object/array, or an XML
     * fragment, that the model should have put in a ```mago widget (or summarised in prose) instead
     * of pasting in. Prose around the blob is fine; a blob the model deliberately fenced or inlined
     * as code is not a leak, so fenced and inline code are removed before the check.
     */
    private function looksLikeRawDataDump(string $content): bool
    {
        $content = trim($content);
        if ($content === '') {
            return false;
        }
        $stripped = (string)preg_replace('/```.*?```/s', '', $content);
        $stripped = (string)preg_replace('/`[^`]*`/', '', $stripped);

        // Raw XML: an "<?xml" declaration, or a matching open/close tag pair.
        if (preg_match('/<\?xml\b/i', $stripped) === 1
            || preg_match('#<([a-zA-Z][\w:.\-]*)\b[^>]*>[\s\S]*?</\1\s*>#', $stripped) === 1) {
            return true;
        }

        // Raw JSON: a balanced object or array anywhere in the text that decodes to a structure with
        // more than one member. A single-key object or a lone value (e.g. "{"total":"€39"}") is not a
        // dump; a record, a table or a list of orders is. A malformed candidate simply does not decode.
        if (preg_match_all('/\{(?:[^{}]|(?R))*\}|\[(?:[^\[\]]|(?R))*\]/', $stripped, $matches) > 0) {
            foreach ($matches[0] as $candidate) {
                $decoded = json_decode($candidate, true);
                if (is_array($decoded) && count($decoded) >= 2) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Store layout and scope rules; a failure to load the stores must never take the chat down.
     */
    private function getStoreScopeSection(): string
    {
        try {
            return $this->storeScopeContext->toPromptSection();
        } catch (\Throwable $e) {
            $this->errorReporter->log('StoreScopeContext', $e);
            return '';
        }
    }

    /**
     * Names the keys inputForAction() cut, never their values. A key another action of the tool
     * declares is routine (the model fills in every key it is shown), so it only reaches the debug
     * log. A key the tool never offered is not: the model was told about it somewhere else, most
     * likely by an add-on whose action reads a key it does not declare, so that one is always logged.
     *
     * @param array<string, mixed> $toolCall
     * @param array<array-key, mixed> $input
     */
    private function logDroppedArguments(ToolInterface $tool, array $toolCall, array $input): void
    {
        $dropped = array_map('strval', array_keys(array_diff_key($toolCall['input'] ?? [], $input)));
        if ($dropped === []) {
            return;
        }

        $context = ['tool' => $toolCall['name'], 'action' => $input['action'] ?? null];
        $this->debugLogger->addLog('Tool Arguments Dropped', $context + ['undeclared_keys' => $dropped]);

        $neverOffered = array_values(array_diff(
            $dropped,
            array_map('strval', array_keys($tool->getParameterSchema()['properties'] ?? []))
        ));
        if ($neverOffered === []) {
            return;
        }
        $this->errorLogger->addWarning('Tool Arguments Never Declared', $context + [
            'keys' => array_map(
                static fn (string $key): string => mb_substr($key, 0, self::LOGGED_KEY_LENGTH),
                array_slice($neverOffered, 0, self::LOGGED_KEY_COUNT)
            ),
        ]);
    }

    /**
     * The parameters the chosen action actually takes (see ToolCallGate::inputForAction()).
     * executeTool() runs the same cut, so the card and the save never see different arguments.
     *
     * @param array<array-key,mixed> $input
     * @return array<array-key,mixed>
     */
    private function inputForAction(object $tool, array $input): array
    {
        return $this->toolCallGate->inputForAction($tool, $input);
    }
}
