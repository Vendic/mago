<?php
/**
 * Copyright © Mago Assistant
 */
declare(strict_types=1);

namespace MagoAssistant\Mago\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Backend\Model\Auth\Session as AdminSession;
use Magento\Framework\Serialize\Serializer\Json;
use MagoAssistant\Mago\Api\Config\RepositoryInterface as ConfigRepository;
use MagoAssistant\Mago\Api\Tool\PresentableToolInterface;
use MagoAssistant\Mago\Model\Voice\PanelConfig as VoicePanelConfig;
use MagoAssistant\Mago\Service\Command\CommandRegistry;
use MagoAssistant\Mago\Service\Command\CommandRunner;
use MagoAssistant\Mago\Service\Form\BlockedFormFields;
use MagoAssistant\Mago\Service\Form\FormPolicy;
use MagoAssistant\Mago\Service\Skills\ResultLimit;
use MagoAssistant\Mago\Service\Tool\ToolRegistry;
use MagoAssistant\Mago\Service\Url\AdminPath;
use MagoAssistant\Mago\Service\Welcome\ExampleQuestions;

class ChatPanel extends Template
{
    /**
     * Maximum number of fields the form bridge includes in a single page snapshot.
     *
     * A stock Magento product form registers 204 field components, so the previous 200 truncated
     * every product page by a handful of fields and dropped whichever happened to register last.
     * FORM_BYTE_CAP is what actually bounds the payload; this only needs enough headroom that a
     * normal form is described in full.
     */
    public const FORM_FIELD_CAP = 600;

    /**
     * Maximum character length of a single field's value in a page snapshot.
     */
    public const FORM_VALUE_LENGTH_CAP = 500;

    /**
     * Maximum number of options a single select/multiselect field contributes to a snapshot.
     */
    public const FORM_OPTION_CAP = 50;

    /**
     * Maximum serialized byte size of a page snapshot, kept well under typical proxy POST limits.
     */
    public const FORM_BYTE_CAP = 200000;

    private const ACL_ASSISTANT = 'MagoAssistant_Mago::assistant_read';

    protected $_template = 'MagoAssistant_Mago::chat/panel.phtml';

    public function __construct(
        Context $context,
        private readonly ConfigRepository $configRepository,
        private readonly AdminSession $adminSession,
        private readonly Json $json,
        private readonly ToolRegistry $toolRegistry,
        private readonly CommandRegistry $commandRegistry,
        private readonly CommandRunner $commandRunner,
        private readonly FormPolicy $formPolicy,
        private readonly BlockedFormFields $blockedFormFields,
        private readonly ExampleQuestions $exampleQuestions,
        private readonly VoicePanelConfig $voicePanelConfig,
        private readonly AdminPath $adminPath,
        private readonly array $panelConfigProviders = [],
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function isVisible(): bool
    {
        if (!$this->configRepository->isEnabled()) {
            return false;
        }

        // Only show when admin user is logged in
        return $this->adminSession->isLoggedIn();
    }

    /**
     * The chat controllers require assistant_read; without it the panel shows a notice rather
     * than wiring a chat whose every call would 403 (#159).
     */
    public function canUseAssistant(): bool
    {
        return $this->_authorization->isAllowed(self::ACL_ASSISTANT);
    }

    public function isImageUploadsEnabled(): bool
    {
        return $this->configRepository->isImageUploadsEnabled();
    }

    public function getJsConfig(): string
    {
        // Core keys come first and win: a provider can add keys, never replace one of ours
        return (string)$this->json->serialize($this->getCoreJsConfig() + $this->getProvidedJsConfig());
    }

    /**
     * @return array<string, mixed>
     */
    private function getProvidedJsConfig(): array
    {
        $provided = [];
        foreach ($this->panelConfigProviders as $provider) {
            $provided = array_merge($provided, $provider->getConfig());
        }

        return $provided;
    }

    /**
     * @return array<string, mixed>
     */
    private function getCoreJsConfig(): array
    {
        return array_merge([
            'streamUrl' => $this->getUrl('mago/chat/stream'),
            'historyUrl' => $this->getUrl('mago/chat/history'),
            'loadUrl' => $this->getUrl('mago/chat/load'),
            'deleteUrl' => $this->getUrl('mago/chat/delete'),
            'confirmUrl' => $this->getUrl('mago/chat/confirm'),
            'rejectUrl' => $this->getUrl('mago/chat/reject'),
            'addonsUrl' => $this->configRepository->isAddonFeedEnabled()
                ? $this->getUrl('mago/chat/addons')
                : '',
            'flagUrl' => $this->getUrl('mago/chat/flag'),
            'statusUrl' => $this->getUrl('mago/chat/status'),
            'exportUrl' => $this->getUrl('mago/chat/export'),
            'exportMaxRows' => ResultLimit::EXPORT_MAX,
            'apiBaseUrl' => $this->getUrl('rest/V1/assistant'),
            'adminPath' => $this->adminPath->get(),
            'isStreamingEnabled' => $this->configRepository->isStreamingEnabled(),
            'imageUploadsEnabled' => $this->configRepository->isImageUploadsEnabled(),
            'formFieldCap' => self::FORM_FIELD_CAP,
            'formValueLengthCap' => self::FORM_VALUE_LENGTH_CAP,
            'formOptionCap' => self::FORM_OPTION_CAP,
            'formByteCap' => self::FORM_BYTE_CAP,
            'formDenyNamespaces' => $this->formPolicy->getDeniedNamespacePatterns(),
            'formDenyRoutes' => $this->formPolicy->getDeniedRoutePatterns(),
            'formBlockedFields' => $this->blockedFormFields->getBlockedFieldPaths(),
            'i18n' => $this->getPanelTranslations(),
        ], $this->voicePanelConfig->getJsConfig());
    }

    /**
     * Every sentence chat-panel.js shows the administrator, keyed by its English source so the
     * script reads naturally and a translation pack can supply the rest through the usual
     * i18n csv files. %1, %2 are the placeholders chat-panel.js substitutes.
     *
     * @return array<string,string>
     */
    private function getPanelTranslations(): array
    {
        $sentences = [
            'I want to perform the following action:',
            'I want to perform an action. Allow this?',
            'Allow this?',
            'Confirm',
            'Reject',
            '%1 field',
            '%1 fields',
            'Stage %1 on %2:',
            'Open %1 and stage %2 there:',
            'the form on screen',
            'store view %1',
            'a new %1',
            'a new, unsaved %1',
            '%1 #%2',
            'You will leave this page.',
            'Unsaved edits on %1 will be lost.',
            'Nothing is saved until you click Save on the page.',
            'Show full value',
            'Show all arguments',
            '(hidden)',
            'Staged %1 of %2 %3. Not saved yet: click Save on the page to keep %4.',
            'this change',
            'these changes',
            'Could not set: %1.',
            'Could not stage %1. Nothing was changed.',
            'Remove %1',
            'You can attach up to %1 images per message.',
            'Unsupported image type. Please use PNG, JPEG, WebP or GIF.',
            'Image "%1" is too large (maximum 5 MB).',
            'Could not read image "%1".',
            '1 image attached (%1, %2)',
            '%1 images attached (%2)',
            'Attached image',
            'That change was meant for %1, but a different form is open now. Nothing was changed. Go back to that page and ask me again.',
            'Navigated to %1, but its form did not load in time. Nothing was changed. Ask me again now that the page is open.',
            'Opening %1...',
            'Waiting for the form on %1...',
            'Action rejected. No changes were made.',
            'This writes values that were masked for privacy: personal or customer data, such as a name, an email address or an order number. Check them before you allow it.',
            'I understand what this changes',
            'I understand what these change',
            'I understand what these change, and that some cannot be undone',
            'Check these before you run them, and run only what you asked for yourself:',
            'CMS page',
            'CMS block',
            'Delete conversation: %1',
            '%1 suggestions. Use up and down to choose, Enter to insert.',
            '1 suggestion. Press Enter to insert.',
            '%1 skills. Use up and down to choose, Tab to insert.',
            '1 skill. Press Tab to insert.',
            'Table',
            '%1 replied: %2',
            'Waiting for your confirmation.',
            '%1 is working…',
            'New available add-ons',
            'All add-ons',
            'Rate this answer',
            'Good answer',
            'Bad answer',
            'What was wrong with this answer? (optional)',
            'What was helpful about this answer? (optional)',
            'It said the order was shipped, but it was not',
            'It found the right orders straight away',
            'Send',
            'Price',
            'Stock',
            'Weight',
            'Description',
            'Short description',
            'Category',
            'Website',
            'required',
            'Fill in what you know, the rest can wait.',
            'Wrong information',
            'Did not do what I asked',
            'Missing something',
            'Thanks for your feedback.',
            'This feedback was already resolved, so the note was not added.',
            'Feedback removed.',
            'Could not save your feedback.',
            'This feedback can only be removed under Answer Feedback.',
            'Speak your message',
            'Stop listening',
            'Voice input',
            'Speech is turned into text by your browser\'s own speech service (for example Google for Chrome). The audio goes to that vendor, not to %1 or the AI provider, and %1 has no control over how it is handled there. Only the resulting text reaches the assistant, and it is treated exactly like typed text.',
            'Avoid speaking customer details aloud.',
            'I understand, turn on the microphone',
            'Not now',
            'Microphone access was denied. Allow it in the browser to use voice input.',
            'Speech recognition stopped (%1). Press the microphone to try again.',
            'Could not start the microphone. Please try again.',
            'Full result',
            'Download',
            'Download %1 as CSV',
            'Download %1 as an Excel file',
            'Every row as CSV, not only the ones shown',
            'Every row as an Excel file, not only the ones shown',
            'All %1 rows as CSV',
            'All %1 rows as an Excel file',
            'The 1 row as CSV',
            'The 1 row as an Excel file',
            'The first %1 of %2 rows as CSV',
            'The first %1 of %2 rows as an Excel file',
            'Could not download the file.',
            'All %1 rows',
            'The 1 row',
            'The first %1 of %2 rows',
            '+%1',
            '…and %1 more tool calls',
            'Show less',
        ];

        return array_combine($sentences, array_map(static fn (string $sentence): string => (string)__($sentence), $sentences));
    }

    public function getStreamUrl(): string
    {
        return $this->getUrl('mago/chat/stream');
    }

    public function getFormKey(): string
    {
        return $this->formKey->getFormKey();
    }

    /**
     * Skills for the slash-command legend: only those the current admin may invoke,
     * described as that admin sees them (write actions omitted for a read-only grant).
     */
    public function getSkillsJson(): string
    {
        $adminUserId = $this->getAdminUserId();
        $skills = [];
        foreach ($this->toolRegistry->getEnabledTools($adminUserId) as $tool) {
            if (!$this->toolRegistry->isGranted($tool, $adminUserId)) {
                continue;
            }
            $definition = $this->toolRegistry->getToolDefinition($tool, $adminUserId);
            $skills[] = [
                'name' => $definition['name'],
                // The panel's card title; without one it derives a title from the name
                'title' => $tool instanceof PresentableToolInterface ? $tool->getDisplayName() : null,
                'description' => $definition['description'],
                'readOnly' => $tool->isReadOnly() || !$this->toolRegistry->hasWriteAccess($tool, $adminUserId),
            ];
        }
        return (string)$this->json->serialize($skills);
    }

    /**
     * Slash commands for the menu: only the subcommands the current admin may run.
     */
    public function getCommandsJson(): string
    {
        $adminUserId = $this->getAdminUserId();
        $commands = [];
        foreach ($this->commandRegistry->getAvailable($adminUserId) as $command) {
            $subcommands = [];
            foreach ($this->commandRunner->getAvailableSubcommands($command, $adminUserId) as $name => $definition) {
                $subcommands[] = [
                    'name' => $name,
                    'args' => $definition['args'],
                    'description' => $definition['description'],
                    'readOnly' => $definition['readOnly'],
                ];
            }
            if ($subcommands === []) {
                continue;
            }
            $commands[] = [
                'name' => $command->getName(),
                'description' => $command->getDescription(),
                'subcommands' => $subcommands,
            ];
        }
        return (string)$this->json->serialize($commands);
    }

    /**
     * @return list<array{question: string, icon: string}>
     */
    public function getExampleQuestions(): array
    {
        return $this->exampleQuestions->getForAdmin($this->getAdminUserId());
    }

    private function getAdminUserId(): ?int
    {
        $user = $this->adminSession->getUser();
        return $user && $user->getId() ? (int)$user->getId() : null;
    }

    public function getAdminFirstName(): string
    {
        $user = $this->adminSession->getUser();
        if (!$user) {
            return '';
        }
        return $user->getFirstName() ?: $user->getUserName();
    }

    /**
     * Whether to show the chat bar at the bottom of admin pages (Chat Settings > Display Mode)
     */
    public function isChatBarEnabled(): bool
    {
        return $this->configRepository->getDisplayMode() !== ConfigRepository::DISPLAY_MODE_BUTTON;
    }

    /**
     * Whether to show the button in the admin header (Chat Settings > Display Mode)
     */
    public function isHeaderButtonEnabled(): bool
    {
        return $this->configRepository->getDisplayMode() !== ConfigRepository::DISPLAY_MODE_CHAT_BAR;
    }

    public function getAccentColor(): string
    {
        return $this->configRepository->getAccentColor();
    }

    public function getTextColor(): string
    {
        return $this->configRepository->getTextColor();
    }

    public function getAssistantName(): string
    {
        return $this->configRepository->getAssistantName();
    }
}
